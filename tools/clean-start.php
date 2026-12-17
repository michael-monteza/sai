<?php
declare(strict_types=1);
/**
 * Clean start for one company: clears chosen categories of data and keeps the company, its users and roles, settings, licence and the audit log. Agents stay enrolled and repopulate.
 *   php tools/clean-start.php --company=<short name> --categories=assets,ai_usage,compliance,requests,network [--confirm="Company name"] [--yes]
 * Without --yes it only shows what would be removed (row counts). With --yes it first writes a full export to config/exports/ (kept 30 days, see tools/purge.php) and refuses to run unless
 * --confirm equals the company name exactly. The audit log is never touched, and the run itself is recorded in it with the counts.
 */
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

use Saip\{Audit, CompanyExport, Db};

$CATS = [
    'assets'     => ['label' => 'Assets and everything attached to them (inventory, software, services, certificates, relationships, baselines, lifecycle documents, import batches)',
                     'sql' => ['DELETE FROM lifecycle_documents WHERE tenant_id = ?', 'DELETE FROM asset_import_batches WHERE tenant_id = ?', 'DELETE FROM assets WHERE tenant_id = ?'],
                     'count' => ['SELECT COUNT(*) FROM assets WHERE tenant_id = ?']],
    'ai_usage'   => ['label' => 'AI usage events and discovered domains', 'sql' => ['DELETE FROM ai_usage_events WHERE tenant_id = ?', 'DELETE FROM discovered_domain_hosts WHERE discovered_id IN (SELECT id FROM discovered_domains WHERE tenant_id = ?)', 'DELETE FROM discovered_domains WHERE tenant_id = ?', 'DELETE FROM unknown_domains WHERE tenant_id = ?'],
                     'count' => ['SELECT COUNT(*) FROM ai_usage_events WHERE tenant_id = ?', 'SELECT COUNT(*) FROM discovered_domains WHERE tenant_id = ?']],
    'compliance' => ['label' => 'Compliance answers, privacy and incident registers, risks and snapshots', 'sql' => ['DELETE FROM tenant_control_status WHERE tenant_id = ?', 'DELETE FROM privacy_incident_events WHERE tenant_id = ?', 'DELETE FROM privacy_incidents WHERE tenant_id = ?', 'DELETE FROM privacy_processors WHERE tenant_id = ?', 'DELETE FROM privacy_profiles WHERE tenant_id = ?', 'DELETE FROM risks WHERE tenant_id = ?', 'DELETE FROM compliance_snapshots WHERE tenant_id = ?'],
                     'count' => ['SELECT COUNT(*) FROM tenant_control_status WHERE tenant_id = ?', 'SELECT COUNT(*) FROM privacy_incidents WHERE tenant_id = ?', 'SELECT COUNT(*) FROM risks WHERE tenant_id = ?', 'SELECT COUNT(*) FROM compliance_snapshots WHERE tenant_id = ?']],
    'requests'   => ['label' => 'AI access requests', 'sql' => ['DELETE FROM access_requests WHERE tenant_id = ?'], 'count' => ['SELECT COUNT(*) FROM access_requests WHERE tenant_id = ?']],
    'network'    => ['label' => 'Network discovery results, address map, scopes and dependencies', 'sql' => ['DELETE FROM network_connection_events WHERE tenant_id = ?', 'DELETE FROM network_hosts WHERE tenant_id = ?', 'DELETE FROM dependency_edges WHERE tenant_id = ?', 'DELETE FROM ip_map WHERE tenant_id = ?'],
                     'count' => ['SELECT COUNT(*) FROM network_hosts WHERE tenant_id = ?', 'SELECT COUNT(*) FROM ip_map WHERE tenant_id = ?']],
];
$o = []; foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) $o[$m[1]] = $m[2] ?? '1';
if (empty($o['company']) || empty($o['categories'])) { echo "Usage: php tools/clean-start.php --company=<short name> --categories=" . implode(',', array_keys($CATS)) . " [--confirm=\"Company name\"] [--yes]\n"; foreach ($CATS as $k => $c) echo "  $k: {$c['label']}\n"; exit(2); }
$t = Db::one('SELECT id, name, slug FROM tenants WHERE slug = ?', [$o['company']]); if (!$t) { echo "Unknown company.\n"; exit(2); }
$chosen = array_values(array_unique(array_filter(array_map('trim', explode(',', $o['categories']))))); if ($bad = array_diff($chosen, array_keys($CATS))) { echo 'Unknown category: ' . implode(', ', $bad) . "\n"; exit(2); }
$tid = (int)$t['id']; $counts = [];
foreach ($chosen as $k) { $counts[$k] = 0; foreach ($CATS[$k]['count'] as $q) $counts[$k] += (int)Db::val($q, [$tid]); echo "  $k: {$counts[$k]} row(s) would be removed\n"; }
if (!isset($o['yes'])) { echo "Nothing changed. Add --yes and --confirm=\"{$t['name']}\" to run.\n"; exit(0); }
if (($o['confirm'] ?? '') !== $t['name']) { echo "Refused: --confirm must equal the company name exactly (\"{$t['name']}\").\n"; exit(1); }
$dir = SAIP_ROOT . '/config/exports'; if (!is_dir($dir) && !mkdir($dir, 0750, true)) { echo "Cannot create config/exports.\n"; exit(1); }
$x = CompanyExport::build($tid, 'cli:clean-start'); $file = $dir . '/safety-' . $t['slug'] . '-' . gmdate('Ymd-His') . '.zip';
if (file_put_contents($file, $x['zip']) === false) { echo "Cannot write the safety export; nothing was removed.\n"; exit(1); }
echo "Safety export written: $file (keep it 30 days)\n";
$pdo = Db::pdo(); $pdo->beginTransaction();
try { foreach ($chosen as $k) foreach ($CATS[$k]['sql'] as $q) Db::run($q, [$tid]); $pdo->commit(); } catch (Throwable $e) { $pdo->rollBack(); echo 'Failed, nothing removed: ' . $e->getMessage() . "\n"; exit(1); }
Audit::log('cli:clean-start', 'company_clean_start', $t['name'], ['categories' => $chosen, 'rows' => $counts, 'safety_export' => basename($file)], $tid);
echo "Done. The audit log, users, settings and licence were kept.\n";
