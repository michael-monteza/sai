<?php
declare(strict_types=1);
/**
 * Checks the audit log's hash chain: php tools/audit-verify.php [--tenant=ID | --platform]. With no option every company and the platform chain are checked.
 * Exit code 1 when a chain is broken. Run it from cron and keep the output; a copy of the last hash kept elsewhere also catches removal of the newest entries.
 */
require __DIR__ . '/../app/bootstrap.php';
use Saip\{Audit, Db};
$only = null; $platform = false;
foreach (array_slice($argv, 1) as $a) { if (str_starts_with($a, '--tenant=')) $only = (int)substr($a, 9); elseif ($a === '--platform') $platform = true; }
$targets = $platform ? [null] : ($only !== null ? [$only] : array_merge([null], array_map('intval', Db::all('SELECT DISTINCT tenant_id FROM audit_logs WHERE tenant_id IS NOT NULL ORDER BY tenant_id') ? array_column(Db::all('SELECT DISTINCT tenant_id FROM audit_logs WHERE tenant_id IS NOT NULL ORDER BY tenant_id'), 'tenant_id') : [])));
$bad = 0;
foreach ($targets as $t) {
    $r = Audit::verify($t); $label = $t === null ? 'platform' : "company $t";
    if ($r['ok']) echo "ok      $label ({$r['checked']} entries)\n"; else { $bad++; echo "BROKEN  $label at entry {$r['broken_at']}: {$r['reason']}\n"; }
}
exit($bad ? 1 : 0);
