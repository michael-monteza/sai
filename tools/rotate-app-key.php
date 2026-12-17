<?php
declare(strict_types=1);
/**
 * Replaces config/app.key and re-encrypts every stored secret (all columns named *_enc: integration secrets, enrollment keys,
 * two-step sign-in secrets and so on) under the new key.
 *   php tools/rotate-app-key.php           shows what would be re-encrypted and checks that every value decrypts with the current key
 *   php tools/rotate-app-key.php --yes     does it: takes a copy of the old key (config/app.key.old-DATE), re-encrypts in one transaction, writes the new key
 * Not for use when the key comes from the SAIP_APP_KEY environment variable: change that variable yourself after running with --yes --key-only-db.
 * Take a database backup first. Keep the old key file until the new one is confirmed working.
 */
require __DIR__ . '/../app/bootstrap.php';
use Saip\Db;
use Saip\Security\Secrets;

$yes = in_array('--yes', $argv, true);
$cols = Db::all("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE '%\\_enc' AND DATA_TYPE IN ('text','varchar','mediumtext','longtext','blob')");
$new = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
$plan = []; $bad = 0; $total = 0;
foreach ($cols as $x) {
    $pk = Db::val("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' LIMIT 1", [$x['t']]) ?: 'id';
    foreach (Db::all("SELECT `$pk` AS k, `{$x['c']}` AS v FROM `{$x['t']}` WHERE `{$x['c']}` IS NOT NULL AND `{$x['c']}` <> ''") as $r) {
        $total++; $plain = Secrets::decrypt((string)$r['v']);
        if ($plain === null) { $bad++; echo "cannot decrypt {$x['t']}.{$x['c']} row {$r['k']}\n"; continue; }
        $plan[] = [$x['t'], $x['c'], $pk, $r['k'], $plain];
    }
}
echo count($cols) . " encrypted columns, $total values, $bad that do not decrypt with the current key.\n";
if (!$yes) { echo "Nothing changed. Run with --yes to rotate.\n"; exit($bad ? 1 : 0); }
if ($bad) { echo "Refusing to rotate while some values cannot be decrypted.\n"; exit(1); }
$file = SAIP_ROOT . '/config/app.key';
if (getenv('SAIP_APP_KEY')) { echo "The key comes from SAIP_APP_KEY; rotate it there.\n"; exit(1); }
copy($file, $file . '.old-' . gmdate('Ymd-His'));
$ref = new ReflectionProperty(Secrets::class, 'key'); $ref->setAccessible(true);
$pdo = Db::pdo(); $pdo->beginTransaction();
try {
    $ref->setValue(null, $new);
    foreach ($plan as [$t, $c, $pk, $k, $plain]) Db::run("UPDATE `$t` SET `$c` = ? WHERE `$pk` = ?", [Secrets::encrypt($plain), $k]);
    file_put_contents($file, base64_encode($new)); @chmod($file, 0600);
    $pdo->commit();
} catch (Throwable $e) { $pdo->rollBack(); echo 'Failed, nothing changed: ' . $e->getMessage() . "\n"; exit(1); }
echo "Rotated $total values. The previous key is kept as {$file}.old-*; delete it once the system is confirmed working.\n";
