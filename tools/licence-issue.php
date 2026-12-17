<?php
declare(strict_types=1);
/**
 * Issues a signed licence file for one company (run it on the issuer's own machine; the private key never goes to a server).
 *
 *   php tools/licence-issue.php --key=<private key file> --company="Company name" --id=LIC-2027-001 --edition=professional --packs=ai-plus,discovery-plus
 *       [--modules=a,b] [--without=a,b] [--features=compliance:frameworks+risks] [--limits=managed_assets=500,collectors=50] [--assets=500]
 *       [--expires=2027-12-31] [--grace=14] [--trial] [--after-expiry=read_only|off] [--note="text"] [--out=licence.json]
 *   php tools/licence-issue.php --list         shows the editions, packs and modules the issuer can grant
 *   php tools/licence-issue.php --verify=licence.json --key=<private key file>    checks a file and prints what it grants (entitlement sheet)
 *   add --dry-run to any issue command to print the entitlement sheet without writing a file. To renew, extend or convert a licence, issue it again with the same --id and the new options.
 *
 * --edition  starter | professional | enterprise | trial: a starting set of packs, limits and (for trial) an expiry. Starter and Professional need --packs.
 * --packs    comma list of packs (see --list). A pack's modules, and the modules they depend on, are included.
 * --modules  extra modules by name (the 2.3.x names assets, shadow_ai, services, governance, integrations, security, reports also work and expand to the modules that replaced them).
 * --without  modules to take out again (a module another granted module depends on cannot be removed).
 * --features restrict features inside a module: module:feature+feature (several separated by ;). Omitted = every feature of the module.
 * --limits   counted limits (managed_assets, discovered_assets, collectors, users, api_tokens); --assets=N is the same as managed_assets=N. Omitted = unlimited.
 * Trial lifecycle: --trial=30 makes a 30-day trial; --extend-from=<trial file> extends it once (default 14 days, --days=N, more than 14 needs --override); --convert-from=<trial file> issues the
 *   production licence for the same company (give the production --edition/--packs; the limits of the trial are not carried over). Both record where the file came from.
 * The company name must equal the company's name in the console exactly (case is ignored). Install the file under Companies > Licence.
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\Licence;
use Saip\Licensing;

$o = []; foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) $o[$m[1]] = $m[2] ?? '1';
$fail = static function (string $m): never { fwrite(STDERR, $m . "\n"); exit(1); };
$csv = static fn (string $s): array => array_values(array_unique(array_filter(array_map('trim', explode(',', $s)))));

$sheet = static function (array $p): string {
    $t = sprintf("Licence %s for %s%s\n  Issued %s; %s%s; asset limit: %s\n", $p['licence_id'], $p['company'], $p['trial'] ? ' (TRIAL)' : '', $p['issued_at'], $p['expires_at'] ? 'expires ' . $p['expires_at'] : 'no expiry', $p['grace_days'] ? ", grace {$p['grace_days']} days" : '', $p['limits']['managed_assets'] ?? 'none');
    $t .= "  Edition: " . ($p['edition'] ?? '-') . "; after expiry: {$p['after_expiry']}\n  Limits: " . (array_filter($p['limits'], 'is_int') ? json_encode(array_filter($p['limits'], 'is_int')) : 'none') . "\n  Modules:\n";
    foreach ($p['modules'] as $m) { $d = Licensing::modules()[$m]; $t .= sprintf("    %-20s %-16s %s%s\n", $m, $d['pack'], $d['label'], isset($p['features'][$m]) ? ' [features: ' . implode(', ', $p['features'][$m]) . ']' : ($d['features'] ? ' [all features]' : '')); }
    return $t . '  Foundation (always on): ' . Licensing::core()['label'] . "\n";
};
if (isset($o['verify'])) {
    $secret = base64_decode(trim((string)@file_get_contents($o['key'] ?? '')), true);
    if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) { fwrite(STDERR, "--verify needs --key=<private key file> (only its public half is used).\n"); exit(1); }
    try { echo $sheet(Licence::verify(trim((string)@file_get_contents($o['verify'])), sodium_crypto_sign_publickey_from_secretkey($secret))); } catch (Throwable $e) { fwrite(STDERR, 'Not valid: ' . $e->getMessage() . "\n"); exit(1); }
    exit(0);
}
if (isset($o['list'])) {
    echo "Editions:\n"; foreach (Licensing::editions() as $k => $e) echo sprintf("  %-13s %s\n", $k, $e['about']);
    echo "\nPacks (use with --packs):\n"; foreach (Licensing::presets() as $k => $p) echo sprintf("  %-18s %-16s %s\n", $k, $p['label'], implode(', ', $p['modules']));
    echo "\nModules:\n"; foreach (Licensing::modules() as $k => $m) echo sprintf("  %-20s %-16s %s%s\n", $k, $m['pack'], $m['label'], $m['features'] ? '  [features: ' . implode(', ', $m['features']) . ']' : '');
    echo "\nLimits: " . implode(', ', Licensing::limitKeys()) . "\n";
    exit(0);
}
foreach (['key', 'company', 'id'] as $r) if (empty($o[$r])) $fail("Missing --$r. Run with --list to see what can be granted; the comment at the top of this file explains the options.");
$secret = base64_decode(trim((string)@file_get_contents($o['key'])), true);
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) $fail('The private key file could not be read.');
$pubk = sodium_crypto_sign_publickey_from_secretkey($secret); $lineage = []; $oldEdition = null;
$loadTrial = static function (string $f) use ($pubk, $fail): array { try { $old = Licence::verify(trim((string)@file_get_contents($f)), $pubk); } catch (Throwable $e) { $fail('The trial file is not valid: ' . $e->getMessage()); } if (!$old['trial']) $fail('That file is not a trial licence.'); return $old; };
if (isset($o['extend-from'])) {
    $old = $loadTrial($o['extend-from']);
    if ($old['extended']) $fail('This trial was already extended once. Convert it to a production licence instead.');
    if (mb_strtolower($old['company']) !== mb_strtolower($o['company'])) $fail('The company does not match the trial file.');
    $days = (int)($o['days'] ?? 14); if ($days < 1 || ($days > 14 && !isset($o['override']))) $fail('An extension is at most 14 days (add --override to give more).');
    $o['modules'] = implode(',', $old['modules']); $o['expires'] = gmdate('Y-m-d', strtotime(($old['expires_at'] ?? gmdate('Y-m-d')) . ' UTC') + 86400 * $days);
    $o['limits'] = implode(',', array_map(static fn ($k, $v) => "$k=$v", array_keys(array_filter($old['limits'], 'is_int')), array_filter($old['limits'], 'is_int')));
    if ($old['features']) $o['features'] = implode(';', array_map(static fn ($m, $f) => $m . ':' . implode('+', $f), array_keys($old['features']), $old['features']));
    $o['trial'] = '1'; $o['after-expiry'] ??= $old['after_expiry']; $o['grace'] ??= (string)$old['grace_days']; unset($o['edition']); $oldEdition = $old['edition'];
    $lineage = ['extended' => true, 'trial_of' => $old['trial_of'] ?? $old['licence_id']];
} elseif (isset($o['convert-from'])) {
    $old = $loadTrial($o['convert-from']);
    if (mb_strtolower($old['company']) !== mb_strtolower($o['company'])) $fail('The company does not match the trial file.');
    if (isset($o['trial'])) $fail('A converted licence is a production licence: do not use --trial.');
    $lineage = ['converted_from' => $old['licence_id'], 'trial_of' => $old['trial_of'] ?? $old['licence_id']];
}
if (empty($o['edition']) && empty($o['packs']) && empty($o['modules'])) $fail('Say what is licensed: --edition, --packs or --modules.');

$mods = []; $limits = []; $edition = null; $trial = isset($o['trial']); $after = $o['after-expiry'] ?? null; $expires = $o['expires'] ?? null; $grace = isset($o['grace']) ? (int)$o['grace'] : null;
if (!empty($o['edition'])) {
    $edition = $o['edition']; $e = Licensing::editions()[$edition] ?? $fail("Unknown edition '$edition'. Run with --list.");
    foreach ($e['packs'] as $p) $mods = array_merge($mods, Licensing::presets()[$p]['modules']);
    foreach ($e['extra'] as $p) $mods = array_merge($mods, Licensing::presets()[$p]['modules']);
    $mods = array_merge($mods, $e['modules'] ?? []);
    $limits = $e['limits'] ?? [];
    if ($edition === 'trial') { $trial = true; $after ??= $e['after_expiry']; $grace ??= $e['grace_days']; if ($expires === null) $expires = gmdate('Y-m-d', time() + 86400 * (int)$e['trial_days']); }
    if ($e['max_packs'] !== null && empty($o['packs'])) $fail("Edition '$edition' needs --packs (up to {$e['max_packs']}).");
    if ($e['max_packs'] !== null && count($csv($o['packs'] ?? '')) > $e['max_packs']) $fail("Edition '$edition' allows at most {$e['max_packs']} pack(s).");
}
foreach ($csv($o['packs'] ?? '') as $p) { $mods = array_merge($mods, (Licensing::presets()[$p] ?? $fail("Unknown pack '$p'. Run with --list."))['modules']); }
$unknown = []; $mods = array_merge($mods, Licensing::expand($csv($o['modules'] ?? ''), $unknown)); if ($unknown) $fail('Unknown module: ' . implode(', ', $unknown));
$mods = Licensing::expand(array_values(array_unique($mods)));   // adds what the modules depend on
if (!empty($o['without'])) {
    $out = Licensing::expand($csv($o['without']), $unknown); if ($unknown) $fail('Unknown module in --without: ' . implode(', ', $unknown));
    $left = array_values(array_diff($mods, $out));
    foreach ($left as $k) foreach (Licensing::modules()[$k]['depends'] as $d) if (in_array($d, $out, true)) $fail("Cannot remove $d: $k depends on it.");
    $mods = $left;
}
if (!$mods) $fail('The licence would grant no module.');
$order = array_keys(Licensing::modules()); usort($mods, static fn ($a, $b) => array_search($a, $order, true) <=> array_search($b, $order, true));

foreach ($csv($o['limits'] ?? '') as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); if (!in_array($k, Licensing::limitKeys(), true) || !ctype_digit($v)) $fail("Invalid limit '$kv'."); $limits[$k] = (int)$v; }
if (isset($o['assets'])) { if (!ctype_digit($o['assets'])) $fail('--assets must be a number.'); $limits['managed_assets'] = (int)$o['assets']; }
$features = [];
if (!empty($o['features'])) foreach (explode(';', $o['features']) as $spec) {
    [$m, $f] = array_pad(explode(':', trim($spec), 2), 2, ''); $features[$m] = array_values(array_filter(explode('+', $f)));
    if (!in_array($m, $mods, true) || !$features[$m]) $fail("Invalid --features entry '$spec'.");
}
if ($edition !== null && !$features && isset(Licensing::editionFeatures()[$edition])) foreach (Licensing::editionFeatures()[$edition] as $m => $f) if (in_array($m, $mods, true)) $features[$m] = $f;

$payload = ['licence_id' => $o['id'], 'company' => $o['company'], 'modules' => $mods, 'asset_limit' => $limits['managed_assets'] ?? null, 'issued_at' => gmdate('Y-m-d'), 'expires_at' => $expires, 'grace_days' => $grace ?? 0];
if ($edition !== null) $payload['edition'] = $edition;
if ($features) $payload['features'] = $features;
if ($limits) $payload['limits'] = $limits;
if ($trial) $payload['trial'] = true;
if ($oldEdition !== null) $payload['edition'] = $oldEdition;
if (isset($o['trial']) && ctype_digit($o['trial']) && $o['trial'] !== '1' && $expires === null) { $expires = gmdate('Y-m-d', time() + 86400 * (int)$o['trial']); $payload['expires_at'] = $expires; }
$payload += $lineage;
if ($after !== null) $payload['after_expiry'] = $after;
if (isset($o['note'])) $payload['note'] = $o['note'];
$file = Licence::sign($payload, $secret);
try { $p = Licence::verify($file, sodium_crypto_sign_publickey_from_secretkey($secret)); } catch (Throwable $e) { $fail('Not issued: ' . $e->getMessage()); }
if (isset($o['dry-run'])) { echo $sheet($p); exit(0); }
if (isset($o['out'])) { file_put_contents($o['out'], $file . "\n"); echo "Licence written to {$o['out']}\n"; } else echo $file . "\n";
fwrite(STDERR, sprintf("Granted to %s: %d module(s)%s%s%s%s\n", $p['company'], count($p['modules']), $edition ? ", edition $edition" : '', $p['expires_at'] ? ", expires {$p['expires_at']}" : ', no expiry',
    $p['trial'] ? ', TRIAL' : '', array_filter($p['limits']) ? ', limits ' . json_encode(array_filter($p['limits'])) : ''));
fwrite(STDERR, '  ' . implode(', ', $p['modules']) . "\n");
