<?php
declare(strict_types=1);
/**
 * Sends "contract.renewal" events (SIEM & Webhooks) for contracts that reached a reminder stage:
 *   notice  - the renewal notice date (end date minus the notice days) was reached
 *   d30     - the contract ends within 30 days
 *   ended   - the contract ended in the last 30 days and was not renewed (not sent for auto-renewing contracts)
 * Each stage of each end date alerts once; renewing a contract (new end date) starts fresh reminders. Contracts marked renewed or cancelled are skipped.
 * Nothing is sent, and nothing is marked as sent, for a company that has no active integration or API token.
 * Run daily (Task Scheduler / cron):  php tools/contract-alerts.php [--dry-run]
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, EventBus, Renewals};

$dry = in_array('--dry-run', $argv, true); $sent = 0;
foreach (Db::all("SELECT id, name FROM tenants WHERE status = 'active'") as $t) {
    $tid = (int)$t['id'];
    if (!EventBus::active($tid)) { echo "{$t['name']}: no active integration, skipped\n"; continue; }
    $done = array_flip(array_column(Db::all('SELECT alert_key FROM contract_alerts_sent WHERE tenant_id = ?', [$tid]), 'alert_key'));
    $n = 0;
    foreach (Renewals::dueAlerts(Renewals::calendar($tid, 60)) as $a) {
        if (isset($done[$a['key']])) continue;
        $r = $a['row'];
        if (!$dry) {
            EventBus::emit($tid, 'contract.renewal', ['stage' => $a['stage'], 'title' => $r['title'], 'contract_type' => $r['contract_type'], 'contract_number' => $r['contract_number'], 'supplier' => $r['supplier_name'], 'end_date' => $r['end_date'], 'notice_date' => $r['notice_date'], 'days_left' => $r['days_left'], 'auto_renew' => (bool)$r['auto_renew']]);
            Db::run('INSERT IGNORE INTO contract_alerts_sent (tenant_id, alert_key) VALUES (?,?)', [$tid, $a['key']]);
        }
        $n++; $sent++;
    }
    echo "{$t['name']}: $n alert(s)" . ($dry ? ' (dry run)' : '') . "\n";
}
echo "Total $sent\n";
