<?php
declare(strict_types=1);
/**
 * Takes a monthly compliance evidence snapshot for each active company (when its last scheduled snapshot is older than 28 days).
 * Snapshots are frozen, hashed copies of the compliance position; they are never deleted by this job.
 * Run daily or weekly (Task Scheduler / cron):  php tools/compliance-snapshot.php [--force] [--dry-run]
 */
define('SAIP_ROOT', dirname(__DIR__));
require SAIP_ROOT . '/vendor/autoload.php';

use Saip\{Db, Licensing, Snapshots};

$force = in_array('--force', $argv, true); $dry = in_array('--dry-run', $argv, true); $n = 0;
foreach (Db::all("SELECT id, name FROM tenants WHERE status = 'active'") as $t) {
    $tid = (int)$t['id'];
    if (!Licensing::allows($tid, 'compliance.read')) { echo "{$t['name']}: compliance module not licensed, skipped\n"; continue; }
    if ($dry) { echo "{$t['name']}: would check\n"; continue; }
    $id = Snapshots::scheduled($tid, 28, $force);
    echo "{$t['name']}: " . ($id ? "snapshot #$id taken" : 'recent snapshot exists') . "\n";
    if ($id) $n++;
}
echo "Total $n\n";
