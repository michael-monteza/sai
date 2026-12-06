<?php
declare(strict_types=1);
/**
 * Sends "lifecycle.expiring" events (SIEM & Webhooks) for warranties, device end-of-life and OS / software end-of-support that reached a new stage:
 *   warranty 30 days / ended, device end-of-life 90 days / ended, OS or software 180 days / ended.
 * Each stage of each item alerts once. Nothing is sent, and nothing is marked as sent, for a company that has no active integration or API token.
 * Run daily (Task Scheduler / cron):  php tools/lifecycle-alerts.php [--dry-run]
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, Eol, EventBus};

$dry = in_array('--dry-run', $argv, true); $sent = 0; $held = 0;
foreach (Db::all("SELECT id, name FROM tenants WHERE status = 'active'") as $t) {
    $tid = (int)$t['id'];
    if (!EventBus::active($tid)) { echo "{$t['name']}: no active integration, skipped\n"; continue; }
    $done = array_flip(array_column(Db::all('SELECT alert_key FROM eol_alerts_sent WHERE tenant_id = ?', [$tid]), 'alert_key'));
    $n = 0;
    foreach (Eol::dueAlerts(Eol::overview($tid)) as $a) {
        if (isset($done[$a['key']])) continue;
        if ($n >= 500) { $held++; continue; }   // a first run on a big estate is spread over several days
        $r = $a['row'];
        if (!$dry) {
            EventBus::emit($tid, 'lifecycle.expiring', ['kind' => $a['kind'], 'stage' => $a['stage'], 'hostname' => $r['hostname'], 'asset_tag' => $r['asset_tag'], 'product' => $r['product'] ?? null, 'date' => $r['date'], 'days_left' => $r['days_left']]);
            Db::run('INSERT IGNORE INTO eol_alerts_sent (tenant_id, alert_key) VALUES (?,?)', [$tid, $a['key']]);
        }
        $n++; $sent++;
    }
    echo "{$t['name']}: $n alert(s)" . ($dry ? ' (dry run)' : '') . "\n";
}
echo "Total $sent" . ($held ? ", $held held for the next run" : '') . "\n";
