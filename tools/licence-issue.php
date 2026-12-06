<?php
declare(strict_types=1);
/**
 * Issues a signed licence file for one company:
 *   php tools/licence-issue.php --key=<private key file> --company="Company name" --id=LIC-2027-001 --modules=assets,services,reports
 *       [--assets=500] [--expires=2027-12-31] [--grace=14] [--note="text"] [--out=licence.json]
 * Modules: see config/modules.php. Without --assets there is no asset limit; without --expires the licence does not expire.
 * The company name must equal the company's name in the console exactly (case is ignored). Install the file under Companies > Modules.
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\Licence;

$o = []; foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z]+)=(.*)$/s', $a, $m)) $o[$m[1]] = $m[2];
foreach (['key', 'company', 'id', 'modules'] as $r) if (empty($o[$r])) { fwrite(STDERR, "Missing --$r. See the comment at the top of this file.\n"); exit(1); }
$secret = base64_decode(trim((string)@file_get_contents($o['key'])), true);
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) { fwrite(STDERR, "The private key file could not be read.\n"); exit(1); }
$payload = ['licence_id' => $o['id'], 'company' => $o['company'], 'modules' => array_values(array_unique(array_filter(array_map('trim', explode(',', $o['modules']))))),
    'asset_limit' => isset($o['assets']) ? (int)$o['assets'] : null, 'issued_at' => gmdate('Y-m-d'), 'expires_at' => $o['expires'] ?? null, 'grace_days' => (int)($o['grace'] ?? 0)];
if (isset($o['note'])) $payload['note'] = $o['note'];
$file = Licence::sign($payload, $secret);
try { Licence::verify($file, sodium_crypto_sign_publickey_from_secretkey($secret)); } catch (Throwable $e) { fwrite(STDERR, 'Not issued: ' . $e->getMessage() . "\n"); exit(1); }
if (isset($o['out'])) { file_put_contents($o['out'], $file . "\n"); echo "Licence written to {$o['out']}\n"; } else echo $file . "\n";
