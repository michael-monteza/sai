<?php
declare(strict_types=1);
/**
 * Upgrade rehearsal on a COPY of the live database (the live one is only read).
 *   php tools/upgrade-rehearsal.php --from=043 --yes
 * Copies the database into saip_rehearsal, rolls back every migration from --from onwards (the state of the previous release), applies them again,
 * and checks: the rollback removed what it should, older tables kept their rows, the schema after down-then-up is identical, a second run is a no-op.
 * Then drops the copy. Rolling back drops the data of the tables those migrations created, so always take a backup before a real rollback.
 * Needs mysqldump and mysql (set MYSQLDUMP / MYSQL to their paths when they are not on the PATH; XAMPP on Windows is found automatically).
 */
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
use Saip\Config;

$from = null; foreach ($argv as $a) if (str_starts_with($a, '--from=')) $from = substr($a, 7);
if ($from === null || !preg_match('/^\d{3}$/', $from) || !in_array('--yes', $argv, true)) { echo "Usage: php tools/upgrade-rehearsal.php --from=NNN --yes\n"; exit(2); }
$win = DIRECTORY_SEPARATOR === '\\';
$dump = getenv('MYSQLDUMP') ?: ($win ? 'C:\xampp\mysql\bin\mysqldump.exe' : 'mysqldump'); $mysql = getenv('MYSQL') ?: ($win ? 'C:\xampp\mysql\bin\mysql.exe' : 'mysql');
$h = (string)Config::get('db.host'); $po = (int)Config::get('db.port'); $u = (string)Config::get('db.user'); $pw = (string)Config::get('db.password'); $src = (string)Config::get('db.name'); $dst = 'saip_rehearsal';
$wrap = __DIR__ . '/upgrade-rehearsal-migrate.php'; putenv("REHEARSAL_DB=$dst");
$run = static fn (string $a): string => trim((string)shell_exec('"' . PHP_BINARY . '" "' . $wrap . '" ' . $a . ' 2>&1'));
$srv = new PDO("mysql:host=$h;port=$po;charset=utf8mb4", $u, $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try { $srv->exec("DROP DATABASE IF EXISTS `$dst`"); $srv->exec("CREATE DATABASE `$dst` CHARACTER SET utf8mb4"); } catch (Throwable $e) { echo "Cannot create the rehearsal database: {$e->getMessage()}\n"; exit(2); }
$cmd = sprintf('"%s" -h %s -P %d -u %s --password=%s --single-transaction --routines --skip-lock-tables %s | "%s" -h %s -P %d -u %s --password=%s %s 2>&1', $dump, escapeshellarg($h), $po, escapeshellarg($u), escapeshellarg($pw), escapeshellarg($src), $mysql, escapeshellarg($h), $po, escapeshellarg($u), escapeshellarg($pw), escapeshellarg($dst));
exec($cmd, $o, $rc);
$ok = true; $say = static function (string $label, bool $pass, string $detail = '') use (&$ok): void { if (!$pass) $ok = false; echo ($pass ? '  ok   ' : '  FAIL ') . $label . ($detail !== '' ? "  -> $detail" : '') . "\n"; };
$say('copy of the live database (restore from backup path)', $rc === 0);
$db = new PDO("mysql:host=$h;port=$po;dbname=$dst;charset=utf8mb4", $u, $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$snap = static function () use ($db): array {
    $s = [];
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $c = $db->query("SHOW CREATE TABLE `$t`")->fetch()['Create Table'] ?? '';
        $s[$t] = ['ddl' => preg_replace('/ AUTO_INCREMENT=\d+/', '', $c), 'rows' => (int)$db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn()];
    }
    ksort($s); return $s;
};
$s0 = $snap();
$applied = $db->query("SELECT name FROM schema_migrations WHERE name >= " . $db->quote($from) . " ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$say('migrations to roll back found', count($applied) > 0, (string)count($applied));
foreach ($applied as $_) echo '       ', $run('down'), "\n";
$s1 = $snap();
$say('rolled back to the previous release without touching older tables', array_keys(array_filter($s1, fn ($v, $t) => isset($s0[$t]) && $s0[$t]['rows'] !== $v['rows'] && $t !== 'schema_migrations', ARRAY_FILTER_USE_BOTH)) === [], implode(', ', array_diff(array_keys($s0), array_keys($s1))) . ' removed');
echo '       ', str_replace("\n", ' ', $run('')), "\n";
$s2 = $snap(); $ddl = []; foreach ($s0 as $t => $v) if (!isset($s2[$t]) || $s2[$t]['ddl'] !== $v['ddl']) $ddl[] = $t;
$say('schema identical after rollback then upgrade', $ddl === [], implode(', ', $ddl));
$say('a second upgrade is a no-op', str_contains($run(''), 'Up to date'));
$lost = []; foreach ($s0 as $t => $v) if (isset($s2[$t]) && $s2[$t]['rows'] < $v['rows']) $lost[] = "$t {$v['rows']}->{$s2[$t]['rows']}";
echo '  note ' . ($lost ? 'rows dropped by the rollback (expected for tables the migrations created): ' . implode(', ', $lost) : 'no rows lost') . "\n";
$srv->exec("DROP DATABASE `$dst`"); echo "  rehearsal copy dropped\n";
exit($ok ? 0 : 1);
