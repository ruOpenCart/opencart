<?php
// php ocn/re/tests/queue.php [directory containing the extracted extension packages]
// Real event dispatcher, loader and extension installers, with in-memory DB and package handlers.
declare(strict_types=1);

use Opencart\System\Engine\{Registry, Controller, Model, Event, Action, Loader, Factory};
use Opencart\System\Library\{Response, Language, Url};

$root = dirname(__DIR__, 3) . '/upload/';
define('DIR_EXTENSION', rtrim($argv[1] ?? $root . 'extension', '/\\') . '/');
define('DB_PREFIX', 'test_');
define('DB_DATABASE', 'test');

foreach (['registry', 'controller', 'model', 'event', 'action', 'loader', 'factory', 'proxy'] as $file) {
	require $root . 'system/engine/' . $file . '.php';
}

foreach (['response', 'language', 'url'] as $file) {
	require $root . 'system/library/' . $file . '.php';
}

require $root . 'admin/controller/ocn/install.php';

foreach (['module', 'other', 'captcha'] as $type) {
	require $root . 'admin/controller/extension/' . $type . '.php';
}

function verify(bool $ok, string $message): void {
	if (!$ok) {
		throw new LogicException($message);
	}
}

class QueueStore extends Model {
	public array $queue = [
		['extension' => 'ocn_wall', 'type' => 'module', 'code' => 'wall'],
		['extension' => 'ocn_search', 'type' => 'other', 'code' => 'search'],
		['extension' => 'ocn_captcha_yandex', 'type' => 'captcha', 'code' => 'yandex']
	];
	public bool $locked = false;
	public bool $eventActive = true;
	public bool $allowed = true;
	public array $calls = [];
	public array $owners = [];
	public array $permissions = [];
	public array $handlers = [];
	public array $errors = [];
	public string $fail = 'search';

	public function query(string $sql): object {
		$row = [];

		if (str_starts_with($sql, 'SELECT GET_LOCK')) {
			$row['acquired'] = (int)!$this->locked;
			$this->locked = true;
		} elseif (str_starts_with($sql, 'SELECT RELEASE_LOCK')) {
			$this->locked = false;
		} elseif (str_starts_with($sql, 'SELECT `value`')) {
			$row = $this->queue ? ['value' => json_encode($this->queue)] : [];
		} elseif (preg_match("~SET `value` = '(.*)' WHERE~", $sql, $m)) {
			$this->queue = json_decode($m[1], true, 16, JSON_THROW_ON_ERROR);
		} elseif (str_starts_with($sql, 'SELECT MAX')) {
			$row['last_id'] = count($this->handlers);
		} elseif (str_starts_with($sql, 'DELETE FROM `test_setting`')) {
			$this->queue = [];
		} elseif (preg_match("~DELETE FROM `test_extension` .* `code` = '([^']+)'~", $sql, $m)) {
			unset($this->owners[$m[1]]);
		} elseif (preg_match("~LOCATE\\('extension/([^/]+)/'~", $sql, $m)) {
			unset($this->handlers[$m[1]]);
		} else {
			throw new LogicException('Unexpected query ' . $sql);
		}

		return (object)['row' => $row];
	}

	public function escape(string $s): string { return $s; }
	public function countAffected(): int { return 1; }
	public function getExtensionByCode($type, $code): array { return $this->owners[$code] ?? []; }
	public function install($type, $package, $code): void { $this->owners[$code] = ['extension' => $package]; }
	public function getUserGroup($group): array { return ['permission' => $this->permissions]; }
	public function addPermission($group, $type, $route): void { $this->permissions[$type][] = $route; }
	public function removePermission($group, $type, $route): void { $this->permissions[$type] = array_diff($this->permissions[$type] ?? [], [$route]); }
	public function deleteEventByCode($code): void { $this->eventActive = false; }
	public function hasPermission($type, $route): bool { return $this->allowed; }
	public function getGroupId(): int { return 1; }
	public function isLogged(): bool { return true; }
	public function write($msg): void { $this->errors[] = $msg; }
}

class PackageHandler extends Controller {
	public function install(): void {
		$code = $this->request->get['code'];
		$type = ['wall' => 'module', 'search' => 'other', 'yandex' => 'captcha'][$code];
		verify($this->request->get['route'] === 'extension/' . $type . '.install', 'Wrong installer route');
		$db = $this->db;
		$db->calls[] = $code;
		$db->handlers[$this->request->get['extension']] = true;

		if ($db->fail === $code) {
			$db->addPermission(1, 'access', 'extension/ocn_search/extra');
			$db->addPermission(1, 'modify', 'extension/ocn_search/extra');
			throw new RuntimeException('private error detail');
		}
	}
}

function dashboard(QueueStore $db, string $retry = '', string $token = 'test', string $lang = 'en-gb', bool $missing = false): string {
	global $root;
	$r = new Registry();
	$r->set('event', new Event($r));
	$r->set('load', new Loader($r));
	$r->set('factory', new Factory($r));
	$r->set('language', new Language($lang));
	$r->get('language')->addPath($root . 'admin/language/');
	$r->set('url', new Url('https://shop.invalid/admin/'));
	$r->set('request', (object)['get' => ['user_token' => $token], 'post' => ['ocn_retry' => $retry], 'server' => ['REQUEST_METHOD' => $retry ? 'POST' : 'GET']]);
	$r->set('session', (object)['data' => ['user_token' => 'test']]);
	$response = new class extends Response {
		public bool $redirected = false;
		public function redirect(string $url, int $status = 302): void { $this->redirected = true; }
	};
	$r->set('response', $response);
	$paths = new class {
		public function get($key) { return 'Admin'; }
		public function register(...$args) {}
		public function addPath(...$args) {}
	};

	foreach (['config', 'template', 'autoloader'] as $key) {
		$r->set($key, $paths);
	}

	foreach (['db', 'log', 'user', 'fallback_model_setting_event', 'fallback_model_setting_extension', 'fallback_model_user_user_group'] as $key) {
		$r->set($key, $db);
	}

	foreach (['ocn_wall_module_wall', 'ocn_search_other_search', 'ocn_captcha_yandex_captcha_yandex'] as $id) {
		$r->set('fallback_controller_extension_' . $id, $missing ? new Controller($r) : new PackageHandler($r));
	}

	$event = $r->get('event');
	$event->register('controller/common/dashboard/before', new Action('ocn/install'));
	$route = 'common/dashboard';
	$args = [];
	$event->trigger('controller/common/dashboard/before', [&$route, &$args]);
	verify($r->get('response') === $response && !$response->getHeaders(), 'Response leaked');
	verify($r->get('request')->get === ['user_token' => $token], 'Request leaked');
	$html = '<div id="content"></div>';
	$event->trigger('view/common/dashboard/after', [&$route, &$args, &$html]);
	return $response->redirected ? 'redirect' : $html;
}

$db = new QueueStore(new Registry());
$db->permissions['access'] = ['extension/ocn_search/existing', 'extension/another/extra'];

foreach ($db->queue as $item) {
	verify(is_file(DIR_EXTENSION . $item['extension'] . '/admin/controller/' . $item['type'] . '/' . $item['code'] . '.php'), 'Pass the extracted RE upload/extension directory');
}

$db->locked = true;
verify(str_contains(dashboard($db), 'already being installed') && $db->locked && !$db->calls, 'Concurrent entry');
$db->locked = false;
$db->allowed = false;
verify(str_contains(dashboard($db), 'permissions') && !$db->calls, 'Permission denied');
$db->allowed = true;
dashboard($db, '', 'bad');
verify(!$db->calls, 'Bad token');
verify(dashboard($db) === 'redirect', 'Redirect after first pass');
verify($db->calls === ['wall', 'search', 'yandex'], 'All packages attempted once');
verify(array_keys($db->owners) === ['wall', 'yandex'] && !isset($db->handlers['ocn_search']), 'Failed registration removed');
verify(!in_array('extension/ocn_search/other/search', $db->permissions['modify']), 'Failed permission removed');
verify(!in_array('extension/ocn_search/extra', $db->permissions['modify']) && !in_array('extension/ocn_search/extra', $db->permissions['access']), 'Additional permissions removed');
verify(!array_diff(['extension/ocn_search/existing', 'extension/another/extra'], $db->permissions['access']), 'Existing permissions preserved');
verify(!str_contains(implode(' ', $db->errors), 'private error detail'), 'Sensitive data in log');
$failure = dashboard($db, '', 'test', 'ru-ru');
verify(str_contains($failure, 'Осталось установить: ocn_search') && str_contains($failure, 'name="ocn_retry"'), 'Visible retry');
$attempt = $db->queue['attempt'];
dashboard($db, 'wrong');
dashboard($db, $attempt, 'bad');
$db->allowed = false;
dashboard($db, $attempt);
$db->allowed = true;
verify(count($db->calls) === 3, 'Unauthorized or automatic retry');
verify(dashboard($db, $attempt, 'test', 'en-gb', true) === 'redirect' && !isset($db->owners['search']), 'Core success without callable install');
verify(dashboard($db, $attempt) !== 'redirect', 'Stale retry');
$db->fail = '';
verify(dashboard($db, $db->queue['attempt']) === 'redirect', 'Retry');
verify($db->calls === ['wall', 'search', 'yandex', 'search'], 'Only pending packages retried');
verify(str_contains(dashboard($db), 'All selected extensions') && !$db->queue && !$db->eventActive, 'Successful cleanup');
verify(dashboard($db) !== 'redirect', 'No redirect loop');

$db = new QueueStore(new Registry());
$pending = $db->queue[1];
$db->queue = [
	'pending' => [$pending],
	'done' => ['ocn_wall'],
	'attempt' => 'interrupted',
	'running' => $pending + ['group' => 1, 'added' => ['modify'], 'last_event' => 0]
];
$db->owners['search'] = ['extension' => 'ocn_search'];
$db->handlers['ocn_search'] = true;
$db->permissions = ['access' => ['extension/ocn_search/other/search'], 'modify' => ['extension/ocn_search/other/search']];
verify(str_contains(dashboard($db), 'Still to install: ocn_search') && !$db->calls, 'Interrupted installation needs explicit retry');
verify(!$db->owners && !$db->handlers && !$db->permissions['modify'] && $db->permissions['access'], 'Interrupted registration removed, original permissions retained');
$db->owners['search'] = ['extension' => 'third_party'];
dashboard($db, 'interrupted');
verify($db->owners['search']['extension'] === 'third_party' && !$db->calls && $db->queue['pending'], 'Code conflict');
$db->owners['search'] = ['extension' => 'ocn_search'];
dashboard($db, $db->queue['attempt']);
verify(!$db->calls && !$db->queue['pending'], 'Previously installed package');

$db = new QueueStore(new Registry());
$db->fail = '';
verify(dashboard($db) === 'redirect' && str_contains(dashboard($db), 'All selected extensions'), 'Normal installation');
verify(count($db->calls) === 3 && !$db->queue && !$db->eventActive, 'Normal installation cleanup');
echo "Queue tests passed\n";
