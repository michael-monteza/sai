<?php
declare(strict_types=1);
/**
 * Polls every enabled SNMP target with its read-only community (SNMP v2c GET only) and stores the devices that answer.
 * Run daily or nightly (Task Scheduler / cron):  php tools/snmp-poll.php [--dry-run]   (dry run lists what answers and stores nothing)
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, SnmpDiscovery};

$dry = in_array('--dry-run', $argv, true);
foreach (Db::all("SELECT g.*, t.name AS company FROM snmp_targets g JOIN tenants t ON t.id = g.tenant_id WHERE g.enabled = 1 AND t.status = 'active' ORDER BY g.tenant_id, g.id") as $tg) {
    try { $a = SnmpDiscovery::poll($tg); } catch (\Throwable $e) { echo "{$tg['company']} / {$tg['name']}: failed ({$e->getMessage()})\n"; continue; }
    if ($dry) { foreach ($a as $ip => $v) echo "  $ip  " . ($v['name'] ?? '?') . '  ' . mb_substr((string)($v['descr'] ?? ''), 0, 70) . "\n"; echo "{$tg['company']} / {$tg['name']}: " . count($a) . " answered (dry run)\n"; continue; }
    $r = SnmpDiscovery::ingest((int)$tg['tenant_id'], $tg, $a);
    echo "{$tg['company']} / {$tg['name']}: found {$r['found']}, matched {$r['matched']}, new {$r['created']}\n";
}
