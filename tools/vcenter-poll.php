<?php
declare(strict_types=1);
/**
 * Reads every enabled VMware vCenter target (read-only REST API) and updates hosts, virtual machines and their links.
 * Run daily or nightly (Task Scheduler / cron):  php tools/vcenter-poll.php [--dry-run]   (dry run lists what is reported and stores nothing)
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, Vcenter, VcenterImport};

$dry = in_array('--dry-run', $argv, true);
foreach (Db::all("SELECT g.*, t.name AS company FROM vcenter_targets g JOIN tenants t ON t.id = g.tenant_id WHERE g.enabled = 1 AND t.status = 'active' ORDER BY g.tenant_id, g.id") as $tg) {
    if ($dry) {
        try { $d = Vcenter::fetch($tg); } catch (\Throwable $e) { echo "{$tg['company']} / {$tg['name']}: failed ({$e->getMessage()})\n"; continue; }
        foreach ($d['hosts'] as $h) echo "  host {$h['name']}\n";
        foreach ($d['vms'] as $v) echo "  vm   {$v['name']}  " . ($v['power_state'] ?? '?') . '  ' . implode(',', $v['macs']) . "\n";
        echo "{$tg['company']} / {$tg['name']}: " . count($d['hosts']) . ' hosts, ' . count($d['vms']) . " VMs (dry run)\n"; continue;
    }
    $r = VcenterImport::run((int)$tg['tenant_id'], $tg);
    echo "{$tg['company']} / {$tg['name']}: " . ($r['ok'] ? "{$r['hosts']} hosts, {$r['vms']} VMs, new {$r['created']}, links {$r['linked']}, removed {$r['removed']}" : 'failed (' . $r['error'] . ')') . "\n";
}
