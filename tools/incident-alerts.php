<?php
declare(strict_types=1);
/**
 * Sends "privacy.incident" events (SIEM & Webhooks) when an open incident's NPC notification deadline is within 24 hours or has passed.
 * Each stage of each incident alerts once. Nothing is sent to the NPC: this only reminds your team. A company with no active integration
 * or API token is skipped and nothing is marked as sent.
 * Run hourly or daily (Task Scheduler / cron):  php tools/incident-alerts.php [--dry-run]
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, EventBus, Incidents};

$dry = in_array('--dry-run', $argv, true); $total = 0;
foreach (Db::all("SELECT id, name FROM tenants WHERE status = 'active'") as $t) {
    $tid = (int)$t['id'];
    if (!EventBus::active($tid)) { echo "{$t['name']}: no active integration, skipped\n"; continue; }
    $a = Incidents::alerts($tid, $dry);
    foreach ($a as $x) echo "  {$t['name']}: {$x['reference']} {$x['stage']}\n";
    echo "{$t['name']}: " . count($a) . ' alert(s)' . ($dry ? ' (dry run)' : '') . "\n";
    $total += count($a);
}
echo "Total $total\n";
