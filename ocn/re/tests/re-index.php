<?php
// php ocn/re/tests/re-index.php. No database or filesystem writes.
declare(strict_types=1);

use Opencart\System\Library\ReIndex;

require dirname(__DIR__, 3) . '/upload/system/library/re_index.php';

function checkIndex(bool $test, string $why): void {
	if (!$test) throw new RuntimeException($why);
}

function refused(callable $action, string $message): void {
	try {
		$action();
	} catch (RuntimeException|InvalidArgumentException $error) {
		checkIndex($message === $error->getMessage(), $error->getMessage());
		return;
	}
	throw new RuntimeException('Expected refusal: ' . $message);
}

const PART = ['Key_name'=>'custom', 'Seq_in_index'=>'1', 'Column_name'=>'path_id', 'Sub_part'=>null,
	'Non_unique'=>'1', 'Index_type'=>'BTREE', 'Index_comment'=>'', 'Collation'=>'A'];
const MANAGED = ['Key_name'=>'ocn_re_path_id'] + PART;

$db = new class {
	public array $rows = [];
	public int $changes = 0;
	public int $locks = 0;
	public bool $busy = false;
	public int $wait = 42;
	public bool $interrupt = false;

	public function query(string $sql): object {
		if ($sql === 'SHOW INDEX FROM `shop_category_path`') return (object)['rows'=>$this->rows];
		if ($sql === 'SELECT DATABASE() AS db') return (object)['row'=>['db'=>'fixture']];
		$lock = hash('sha256', 'fixture:shop_ocn_updater');
		if ($sql === "SELECT GET_LOCK('$lock',0) AS acquired") {
			if (!$this->busy) $this->locks++;
			return (object)['row'=>['acquired'=>$this->busy ? '0' : '1']];
		}
		if ($sql === "SELECT RELEASE_LOCK('$lock')") {
			$this->locks--;
		} elseif ($sql === 'SELECT @@SESSION.lock_wait_timeout AS seconds_wait') {
			return (object)['row'=>['seconds_wait'=>$this->wait]];
		} elseif (preg_match('/^SET SESSION lock_wait_timeout = (\d+)$/D', $sql, $matches)) {
			$this->wait = (int)$matches[1];
		} elseif (str_starts_with($sql, 'ALTER TABLE `shop_category_path` ')) {
			checkIndex($this->locks > 0 && $this->wait === 5, 'Unprotected ALTER');
			if (preg_match("/ADD INDEX `ocn_re_path_id` \(`path_id`\) COMMENT '(OCN RE2 category_path [0-9a-f]{32})'$/D", $sql, $matches)) {
				$this->rows[] = ['Index_comment'=>$matches[1]] + MANAGED;
			} elseif (str_ends_with($sql, 'DROP INDEX `ocn_re_path_id`')) {
				$this->rows = array_filter($this->rows, static fn($row) => $row['Key_name'] !== 'ocn_re_path_id');
			} else {
				throw new RuntimeException('Unexpected DDL');
			}
			$this->changes++;
			if ($this->interrupt) throw new RuntimeException('Lost reply');
		} else {
			throw new RuntimeException($sql);
		}
		return (object)[];
	}
};

$index = new ReIndex($db, 'shop_');
$tag = str_repeat('a', 32);
refused(fn() => new ReIndex($db, 'bad-prefix'), 'Invalid table prefix');
refused(fn() => $index->set(false, 'bad'), 'Invalid index operation');
$db->busy = true;
refused(fn() => $index->set(true), 'Update in progress');
$db->busy = false;
foreach ([
	[PART],
	[['Non_unique'=>'0'] + PART],
	[PART, ['Seq_in_index'=>'2', 'Column_name'=>'category_id'] + PART],
	[['Key_name'=>'ocn_re_category_path', 'Index_comment'=>'OCN RE indexes v1'] + PART],
	[MANAGED],
	[['Non_unique'=>'0', 'Index_comment'=>'OCN RE2 category_path ' . $tag] + MANAGED],
	[['Index_comment'=>'OCN RE2 category_path ' . $tag] + MANAGED, ['Seq_in_index'=>'2', 'Column_name'=>'level'] + MANAGED],
] as $existing) {
	$db->rows = $existing;
	checkIndex($index->set(true) === 'external' && $index->set(false) === 'external', 'Foreign key was claimed');
	checkIndex($db->rows === $existing && $db->changes === 0, 'Foreign key changed');
}
foreach ([['Visible'=>'NO'], ['Ignored'=>'YES'], ['Sub_part'=>2], ['Column_name'=>'level'], ['Index_type'=>'HASH']] as $invalid) {
	$db->rows = [$invalid + PART];
	checkIndex($index->state() === 'missing', 'Unusable key');
	$db->rows = [$invalid + MANAGED];
	refused(fn() => $index->set(true), 'Reserved index name is occupied');
	checkIndex($index->set(false) === 'conflict' && !$db->changes, 'Reserved name conflict');
}

$db->rows = [];
$db->interrupt = true;
refused(fn() => $index->set(true, $tag), 'Lost reply');
checkIndex($index->state() === 'managed' && !$db->locks && $db->wait === 42, 'Recover after ADD');
$db->interrupt = false;
checkIndex($index->set(true, $tag) === 'managed' && $db->changes === 1, 'Retry added duplicate');
checkIndex($index->set(false, str_repeat('b', 32)) === 'managed', 'Wrong operation');
$db->interrupt = true;
refused(fn() => $index->set(false, $tag), 'Lost reply');
$db->interrupt = false;
checkIndex($index->set(false, $tag) === 'missing' && $db->changes === 2, 'Retry after DROP');
checkIndex($index->set(true) === 'managed' && $index->set(false, $tag) === 'managed', 'New owner was dropped');
checkIndex($index->set(false) === 'missing' && $db->changes === 4 && !$db->locks && $db->wait === 42, 'Manual rollback');
echo "OK category_path: prefix, existing keys, collisions, lock, interruption and exact rollback\n";
