<?php
declare(strict_types=1);
/**
 * Evaluates every company's health rules: opens alerts for new offenders, resolves alerts that cleared, and sends "monitor.alert" events
 * (SIEM & Webhooks) for newly opened alerts. Nothing is sent for a company without an active integration or API token; the alerts still show on Health & Alerts.
 * Run every few hours (Task Scheduler / cron):  php tools/monitor-run.php [--dry-run]   (dry run lists current offenders and changes nothing)
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, Monitor};

$dry = in_array('--dry-run', $argv, true);
foreach (Db::all("SELECT id, name FROM tenants WHERE status = 'active'") as $t) {
    $tid = (int)$t['id'];
    if ($dry) {
        $n = 0; foreach (Db::all('SELECT * FROM monitor_rules WHERE tenant_id = ? AND enabled = 1', [$tid]) as $r) { $v = Monitor::violations($tid, $r); $n += count($v); foreach ($v as $x) echo "  [{$r['name']}] {$x[1]}: {$x[2]}\n"; }
        echo "{$t['name']}: $n offender(s) (dry run)\n"; continue;
    }
    $r = Monitor::evaluate($tid);
    echo "{$t['name']}: opened {$r['opened']}, resolved {$r['resolved']}, open {$r['open']}\n";
}
