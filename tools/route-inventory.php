<?php
declare(strict_types=1);
/**
 * Route inventory: every registered route with its guard, permission and owning licence module (config/modules.php).
 *   php tools/route-inventory.php            summary counts
 *   php tools/route-inventory.php --md       markdown table of routes
 *   php tools/route-inventory.php --perms    markdown table of permissions in use
 *   php tools/route-inventory.php --check    exit 1 when an unreviewed open route or an unowned permission exists (also run by the test suite)
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\RouteInventory;

$rows = RouteInventory::all(); $bad = RouteInventory::problems($rows);
$mods = static fn (array $r) => implode(', ', $r['mods']) ?: ($r['perm'] !== '' ? 'core' : '-');
if (in_array('--perms', $argv, true)) {
    $pc = []; foreach ($rows as $r) if ($r['perm'] !== '') { $pc[$r['perm']]['n'] = ($pc[$r['perm']]['n'] ?? 0) + 1; $pc[$r['perm']]['m'] = $mods($r); }
    ksort($pc); echo "| Permission | Routes | Module today |\n|---|---|---|\n";
    foreach ($pc as $k => $v) echo "| $k | {$v['n']} | {$v['m']} |\n";
} elseif (in_array('--md', $argv, true)) {
    echo "| Method | Route | Handler | Guard | Permission | Module today |\n|---|---|---|---|---|---|\n";
    foreach ($rows as $r) echo "| {$r['method']} | `" . preg_replace('#^/api/v1#', '', $r['pattern']) . "` | {$r['owner']} | {$r['kind']} | " . ($r['perm'] ?: '-') . " | {$mods($r)} |\n";
} else {
    $by = []; foreach ($rows as $r) { $k = $mods($r) . ' / ' . $r['kind']; $by[$k] = ($by[$k] ?? 0) + 1; }
    ksort($by); foreach ($by as $k => $n) echo str_pad((string)$n, 5), $k, "\n";
    echo count($rows), " routes\n";
}
if ($bad) { fwrite(STDERR, implode("\n", $bad) . "\n"); if (in_array('--check', $argv, true)) exit(1); }
