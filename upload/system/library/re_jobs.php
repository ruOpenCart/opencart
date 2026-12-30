<?php
namespace Opencart\System\Library;

use Opencart\System\Engine\Registry;
use Opencart\System\Engine\Config;

/** The worker accepts no URLs, filenames or executable actions from the browser. */
final class ReJobs {
	private const TABLE = DB_PREFIX . 're6_job';
	private const EXTRA = 4294967296;
	private DB $db;
	private Config $config;
	private string $lock;
	private Registry $registry;

	public function __construct(Registry $registry) {
		$this->registry = $registry;
		$this->db = $registry->get('db');
		$this->config = $registry->get('config');
		$this->lock = 're6_' . sha1(DB_DATABASE . DB_PREFIX);
	}

	private function prepare(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
			id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
			kind VARCHAR(12) NOT NULL, state VARCHAR(12) NOT NULL,
			author INT UNSIGNED NOT NULL, store_id INT UNSIGNED NOT NULL DEFAULT 0,
			position_id BIGINT UNSIGNED NOT NULL DEFAULT 0, maximum_id BIGINT UNSIGNED NOT NULL,
			total INT UNSIGNED NOT NULL, processed INT UNSIGNED NOT NULL DEFAULT 0,
			attempts INT UNSIGNED NOT NULL DEFAULT 0, heartbeat BIGINT NOT NULL,
			errors MEDIUMTEXT NOT NULL, retry_list MEDIUMTEXT NOT NULL,
			INDEX(state,id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function recent(): array {
		$this->prepare();
		return $this->db->query("SELECT id,kind,state,author,store_id,total,processed,attempts,heartbeat,errors FROM " . self::TABLE . " ORDER BY id DESC LIMIT 30")->rows;
	}

	public function run(string $op, int $id = 0, int $author = 0): void {
		if ((int)$this->db->query("SELECT GET_LOCK('$this->lock',0) AS held")->row['held'] !== 1) {
			if ($op === 'cron') return;
			throw new \RuntimeException('busy');
		}
		try {
			$this->prepare();
			$table = self::TABLE;
			if ($op === 'cron') {
				foreach ($this->db->query("SELECT `key`,value FROM " . DB_PREFIX . "setting WHERE store_id=0 AND (`key` LIKE 'config_image_%' OR `key` IN ('other_admin_status','other_admin_thumbnail_format','other_admin_thumbnail_quality','re_report_enabled','config_language'))")->rows as $setting) {
					$this->config->set($setting['key'],$setting['value']);
				}
				$this->summary();
				$id = (int)($this->db->query("SELECT id FROM $table WHERE state IN ('queued','running') ORDER BY heartbeat,id LIMIT 1")->row['id'] ?? 0);
				if (!$id) return;
			}
			if (in_array($op, ['images','warm'], true)) {
				if ($this->db->query("SELECT id FROM $table WHERE kind='$op' AND state IN ('queued','running','paused')")->num_rows) throw new \RuntimeException('duplicate');
				if ($op === 'images' && PHP_INT_SIZE < 8) throw new \RuntimeException('64-bit PHP required');
				$limit = $op === 'images' ? PHP_INT_MAX : 100;
				$stats = $this->db->query("SELECT COUNT(*) AS qty,COALESCE(MAX(n),0) AS last_id FROM (" . $this->source($op, 0, PHP_INT_MAX, $limit) . ") items")->row;
				$this->db->query("INSERT INTO $table SET author=$author, kind='$op', state='queued', maximum_id=" . (int)$stats['last_id'] . ",total=" . (int)$stats['qty'] . ",heartbeat=UNIX_TIMESTAMP(),errors='{}',retry_list='[]'");
				return;
			}
			$job = $this->db->query("SELECT * FROM $table WHERE id=$id AND store_id=0")->row;
			if (!$job) throw new \RuntimeException('missing');
			$state = $job['state'];
			$errors = json_decode($job['errors'], true, 8, JSON_THROW_ON_ERROR);
			$retry = json_decode($job['retry_list'], true, 8, JSON_THROW_ON_ERROR);
			$edit = fn(string $set) => $this->db->query("UPDATE $table SET $set,heartbeat=UNIX_TIMESTAMP() WHERE id=$id");
			$active = in_array($state, ['queued','running'], true);
			if ($op === 'cancel' && ($active || $state === 'paused')) {
				$edit("state='cancelled'");
			} elseif ($op === 'pause' && $active) {
				$edit("state='paused'");
			} elseif ($op === 'resume' && $state === 'paused') {
				$edit("state='queued',attempts=0");
			} elseif ($op === 'retry' && $state === 'failed' && $errors) {
				$list = json_encode(array_map('intval', array_keys($errors)));
				$edit("state='queued',retry_list='$list',errors='{}',processed=0,total=" . count($errors) . ",attempts=0");
			} elseif (in_array($op, ['cron','step'], true) && $active) {
				if ($op === 'cron' && (int)$job['heartbeat'] < time()-900) $this->notify("RE6 #$id", 'Cron · >15 min');
				if ((int)$job['attempts'] >= 3) {
					$edit("state='paused'");
					$this->notify("RE6 #$id", '⚠ 3 ×');
					return;
				}
				$edit("state='running',attempts=attempts+1");
				$pos = (int)$job['position_id'];
				$kind = $job['kind'];
				$max = (int)$job['maximum_id'];
				$batch = $kind === 'warm' ? 2 : 10;
				$start = microtime(true);
				$repeat = (bool)$retry;
				$rows = $repeat ? [] : $this->db->query($this->source($kind,$pos,$max,$batch))->rows;
				$count = 0;
				while (($repeat ? $retry : $rows) && microtime(true)-$start < 6 && $count < $batch) {
					if ($repeat) {
						$n = (int)array_shift($retry);
						$row = $this->db->query($this->source($kind,$n-1,$n,1))->row;
					} else {
						$row = array_shift($rows);
						$n = $pos = (int)$row['n'];
					}
					try {
						if ($count) $edit("attempts=1");
						if (!$row) throw new \RuntimeException('missing');
						if ($kind === 'images') $this->thumbnail($row['src']);
						else $this->warm($n);
					} catch (\Throwable $e) {
						$errors[$n] = in_array($e->getMessage(), ['missing','format','memory','write','http'], true) ? $e->getMessage() : 'failed';
					}
					$count++;
					// Checkpoint after each idempotent unit. Never advance on a fatal error.
					$edit("position_id=$pos,processed=processed+1,attempts=0,errors='" . json_encode($errors) . "',retry_list='" . json_encode($retry) . "'");
					if (count($errors) && count($errors) % 1000 === 0 && !$repeat && $pos < $max && isset($errors[$n])) {
						$edit("state='paused'");
						$this->notify("RE6 #$id", '⚠ ' . count($errors));
						return;
					}
				}
				$done = $repeat ? !$retry : (!$count || $pos >= $max);
				$next = !$done ? 'queued' : ($errors ? 'failed' : 'done');
				$edit("state='$next',attempts=0");
				if ($next === 'failed') $this->notify("RE6 #$id", '⚠ ' . count($errors));
			} else {
				throw new \RuntimeException('state');
			}
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$this->lock')");
		}
	}

	private function source(string $kind, int $pos, int $max, int $limit): string {
		$p = DB_PREFIX;
		if ($kind === 'warm') {
			$sql = "SELECT 1 n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT c.category_id+4 FROM {$p}category c JOIN {$p}category_to_store s ON s.category_id=c.category_id WHERE s.store_id=0 AND c.status=1";
			return "SELECT n FROM ($sql) pages WHERE n>$pos AND n<=$max ORDER BY n LIMIT $limit";
		}
		$extra = self::EXTRA;
		$lo = max(0,$pos-$extra);
		$hi = max(0,$max-$extra);
		return "(SELECT product_id n,image src FROM {$p}product WHERE product_id>$pos AND product_id<=$max AND image<>'' ORDER BY product_id LIMIT $limit)
			UNION ALL (SELECT product_image_id+$extra n,image src FROM {$p}product_image WHERE product_image_id>$lo AND product_image_id<=$hi AND image<>'' ORDER BY product_image_id LIMIT $limit) ORDER BY n LIMIT $limit";
	}

	private function warm(int $n): void {
		$base = defined('HTTP_CATALOG') ? HTTP_CATALOG : HTTP_SERVER;
		$route = [1=>'common/home',2=>'product/special',3=>'product/manufacturer',4=>'information/sitemap'][$n] ?? 'product/category&path=' . ($n-4);
		$base = rtrim($base,'/') . '/';
		$url = $base . 'index.php?route=' . $route;
		// RE normalises index.php routes to canonical SEO paths. Never follow an arbitrary Location.
		for ($hop = 0; $hop <= 2; $hop++) {
			$ch = curl_init($url);
			curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>12, CURLOPT_WRITEFUNCTION=>static fn($h,$body)=>strlen($body)]);
			if (!curl_exec($ch)) break;
			$status = curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
			if ($status === 200) return;
			$next = (string)curl_getinfo($ch,CURLINFO_REDIRECT_URL);
			if (!in_array($status, [301,302,307,308], true) || !self::canonicalPath($base, $next) || $next === $url) break;
			$url = $next;
		}
		throw new \RuntimeException('http');
	}

	private static function canonicalPath(string $base, string $url): bool {
		if (!str_starts_with($url, $base)) return false;
		$path = rawurldecode(substr($url, strlen($base)));
		return !preg_match('~[\x00-\x20\x7f?#%\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $path)
			&& !str_starts_with($path, '/') && !preg_match('~^(?:admin|install|system|extension)(?:/|$)~i', $path);
	}

	private function thumbnail(string $file): void {
		if (!preg_match('~^catalog/[^\\\\:]+\.(jpe?g|gif|png|webp)$~iD', $file) || str_contains($file,'..')) throw new \RuntimeException('format');
		$src = realpath(DIR_IMAGE . $file);
		if (!$src || !str_starts_with($src, realpath(DIR_IMAGE . 'catalog') . DIRECTORY_SEPARATOR)) throw new \RuntimeException('missing');
		$info = @getimagesize($src);
		if (!$info || !in_array($info[2],[1,2,3,18],true) || !in_array(strtolower(pathinfo($file,PATHINFO_EXTENSION)),[1=>['gif'],2=>['jpg','jpeg'],3=>['png'],18=>['webp']][$info[2]],true)) throw new \RuntimeException('format');
		$limit = ini_get('memory_limit');
		$bytes = (int)$limit * (['g'=>1073741824,'m'=>1048576,'k'=>1024][strtolower(substr($limit,-1))] ?? 1);
		if ($info[0]*$info[1] > 24000000) throw new \RuntimeException('memory');
		foreach (['product','thumb','popup','additional'] as $kind) {
			$w = (int)$this->config->get("config_image_{$kind}_width");
			$h = (int)$this->config->get("config_image_{$kind}_height");
			if (min($w,$h)<1 || max($w,$h)>4096) continue;
			if ($bytes>0 && memory_get_usage(true)+($info[0]*$info[1]+$w*$h)*10+8388608>$bytes) throw new \RuntimeException('memory');
			$target = DIR_IMAGE . 'cache/' . substr($file,0,strrpos($file,'.')) . "-{$w}x{$h}." . pathinfo($file, PATHINFO_EXTENSION);
			$dir = dirname($target);
			$base = rtrim(DIR_IMAGE,'/');
			foreach (explode('/', substr($dir,strlen($base)+1)) as $part) {
				$base .= '/' . $part;
				if (is_link($base) || (!is_dir($base) && !@mkdir($base,0755) && !is_dir($base))) throw new \RuntimeException('write');
			}
			if (!str_starts_with(realpath($dir),realpath(DIR_IMAGE . 'cache') . DIRECTORY_SEPARATOR) || is_link($target)) throw new \RuntimeException('write');
			$tmp = $target . '.' . bin2hex(random_bytes(8)) . '.' . pathinfo($file,PATHINFO_EXTENSION);
			try {
				$image = new Image($src);
				$image->resize($w,$h);
				$image->save($tmp);
				unset($image);
				if (!@getimagesize($tmp) || !@rename($tmp,$target)) throw new \RuntimeException('write');
			} finally {
				if (is_file($tmp)) @unlink($tmp);
			}
			$format = (string)$this->config->get('other_admin_thumbnail_format');
			if ($this->config->get('other_admin_status') && in_array($format,['webp','avif'],true)) {
				ReThumbnail::convert($src,$target,$format,(int)$this->config->get('other_admin_thumbnail_quality'));
			}
		}
	}

	private function notify(string $title, string $text): void {
		$this->db->query("INSERT INTO " . DB_PREFIX . "notification SET title='" . $this->db->escape($title) . "',text='" . $this->db->escape($text) . "', status=0,date_added=NOW()");
	}

	private function summary(): void {
		$table = self::TABLE;
		$this->db->query("DELETE FROM $table WHERE state IN ('done','cancelled','failed') AND heartbeat < UNIX_TIMESTAMP()-2592000");
		if (!$this->config->get('re_report_enabled')) return;
		$day = intdiv(time(),86400);
		if ($this->db->query("SELECT id FROM $table WHERE kind='report' AND maximum_id=$day")->num_rows) return;
		$stats = $this->db->query("SELECT COUNT(*) qty,SUM(state='failed') failures FROM $table WHERE kind<>'report' AND heartbeat>=UNIX_TIMESTAMP()-86400")->row;
		$ru = str_starts_with((string)$this->config->get('config_language'),'ru');
		$overview = (new ReScheduler($this->registry))->overview();
		$issues = $late = 0;
		$backup = '—';
		foreach ($overview['jobs'] as $job) {
			if ($job['code'] === 'ocn_backup') $backup = $job['state'] ?? '—';
			if (in_array($job['state'] ?? '', ['error','stuck'], true)) $issues++;
		}
		$late = (int)$this->db->query("SELECT COUNT(*) qty FROM $table WHERE state IN ('queued','running') AND heartbeat<UNIX_TIMESTAMP()-900")->row['qty'];
		$message = ($ru ? 'Заданий за сутки / с ошибками / без прогресса' : 'Jobs today / failed / stalled') . ' · ' . (int)$stats['qty'] . ' / ' . (int)$stats['failures'] . ' / ' . $late;
		$message .= ($ru ? '. Ошибки cron' : '. Cron issues') . ' · ' . $issues . '. Backup cron · ' . $backup;
		$this->notify($ru ? 'RE6 · Обслуживание' : 'RE6 · Maintenance', $message);
		$this->db->query("INSERT INTO $table SET author=0,kind='report',state='done',maximum_id=$day,heartbeat=UNIX_TIMESTAMP(),errors='{}',retry_list='[]'");
	}
}
