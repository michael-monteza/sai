<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, AssetInventory, Assets, Audit, Config, Db, DomainRegistry, EventBus, IpIntel, RateLimiter, Validator};
use Saip\Http\Controller;
use Saip\Middleware\CollectorAuth;
use Slim\Routing\RouteCollectorProxy as Group;

/** Machine API used by workstation collectors: register, heartbeat, config, ingest. No browser session; per-collector keys. */
final class CollectorApiModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->post('/collector/register', [self::class, 'enroll']);
        $auth = new CollectorAuth();
        $g->post('/collector/heartbeat', [self::class, 'heartbeat'])->add($auth);
        $g->post('/inventory/upload', [self::class, 'tokenUpload']);
        $g->post('/collector/inventory', [self::class, 'inventory'])->add($auth);
        $g->get('/collector/domains', [self::class, 'domains'])->add($auth);   // legacy v1.0.0 collectors
        $g->get('/collector/config', [self::class, 'config'])->add($auth);
        $g->post('/events/ingest', [self::class, 'ingest'])->add($auth);
    }

    /** The enrollment key identifies the company (tenant). */
    public function enroll(Request $req, Response $res): Response
    {
        $ip = (string)$req->getAttribute('client_ip');
        RateLimiter::hit('register:' . $ip, (int)Config::get('limits.rate_register_ip', 10));
        $given = $req->getHeaderLine('X-Enrollment-Key'); $token = null; $via = 'legacy_key';
        if (str_starts_with($given, 'saip_enr_')) {   // short-lived token: one company, expires, limited uses, optionally tied to one machine
            $token = Db::one('SELECT * FROM enrollment_tokens WHERE token_hash = ? AND revoked = 0 AND expires_at > UTC_TIMESTAMP() AND uses < max_uses', [hash('sha256', $given)]);
            $tenant = $token ? Db::one("SELECT * FROM tenants WHERE id = ? AND status = 'active'", [$token['tenant_id']]) : null; $via = 'token';
        } else {
            $tenant = $given === '' ? null : Db::one("SELECT * FROM tenants WHERE enrollment_key_hash = ? AND status = 'active'", [hash('sha256', $given)]);
            if ($tenant && (!(int)$tenant['legacy_key_enabled'] || ($tenant['legacy_key_until'] && strtotime($tenant['legacy_key_until'] . ' UTC') < time()))) {
                Audit::log('system:register', 'enrollment_refused', null, ['reason' => 'company key switched off', 'ip' => $ip], (int)$tenant['id']);
                $tenant = null;
            }
        }
        if (!$tenant) {
            RateLimiter::hit('authfail:' . $ip, (int)Config::get('limits.rate_auth_fail_ip', 30));
            throw new ApiException(401, 'unauthorized', 'Invalid enrollment key.');
        }
        if (!\Saip\Security\Auth::ipAllowed($tenant['agent_ip_allowlist'], $ip)) {
            Audit::log('system:register', 'enrollment_refused', null, ['reason' => 'network address not allowed', 'ip' => $ip], (int)$tenant['id']);
            throw new ApiException(403, 'agent_ip_not_allowed', 'This network address is not allowed to enrol agents for this company.');
        }
        $b = $this->body($req);
        $name = Validator::computerName($b['computer_name'] ?? null);
        $uuid = Validator::uuid($b['collector_uuid'] ?? null);
        $mac = isset($b['mac_address']) && $b['mac_address'] !== '' ? Validator::mac($b['mac_address']) : null;
        $ver = Validator::version($b['collector_version'] ?? '1.0.0');
        $serial = Validator::serial($b['serial_number'] ?? null);          // optional; improves asset matching
        $guid = Validator::uuid($b['machine_guid'] ?? null);
        $errors = [];
        if ($name === null) $errors['computer_name'] = 'invalid';
        if ($uuid === null) $errors['collector_uuid'] = 'invalid';
        if (isset($b['mac_address']) && $b['mac_address'] !== '' && $mac === null) $errors['mac_address'] = 'invalid';
        if ($ver === null) $errors['collector_version'] = 'invalid';
        if ($errors) throw new ApiException(422, 'validation_failed', 'Invalid registration data.', $errors);
        if (Db::val('SELECT id FROM collectors WHERE collector_uuid = ?', [$uuid])) {
            throw new ApiException(409, 'already_registered', 'This collector is already registered. Ask an administrator to rotate its credential.');
        }
        if ($token) {
            $bad = ($token['bind_hostname'] && strcasecmp((string)$token['bind_hostname'], (string)$name) !== 0) || ($token['bind_serial'] && strcasecmp((string)$token['bind_serial'], (string)$serial) !== 0) || ($token['bind_guid'] && strcasecmp((string)$token['bind_guid'], (string)$guid) !== 0);
            if ($bad) { Audit::log('system:register', 'enrollment_refused', $uuid, ['reason' => 'token is tied to another machine', 'token' => $token['name'], 'computer_name' => $name, 'ip' => $ip], (int)$tenant['id']); throw new ApiException(403, 'token_bound', 'This enrollment token is tied to another machine.'); }
        }
        \Saip\Licence::assertCount((int)$tenant['id'], 'collectors', (int)Db::val("SELECT COUNT(*) FROM collectors WHERE tenant_id = ? AND status <> 'revoked'", [$tenant['id']]), 1, 'agents');
        $key = CollectorAuth::newApiKey();
        $status = Config::get('auto_authorize', false) && !(int)$tenant['force_approval'] ? 'authorized' : 'pending';
        $dup = $guid !== null && Db::val("SELECT 1 FROM collectors WHERE tenant_id = ? AND machine_guid = ? AND status <> 'revoked'", [$tenant['id'], $guid]);
        if ($dup) { $status = 'pending'; Audit::log('system:register', 'enrollment_duplicate_machine', $uuid, ['computer_name' => $name, 'ip' => $ip, 'machine_guid' => $guid], (int)$tenant['id']); }
        if ($token) {
            if (Db::run('UPDATE enrollment_tokens SET uses = uses + 1 WHERE id = ? AND uses < max_uses AND revoked = 0 AND expires_at > UTC_TIMESTAMP()', [$token['id']]) < 1) throw new ApiException(401, 'unauthorized', 'Invalid enrollment key.');
        }
        $build = isset($b['package_build']) && is_string($b['package_build']) && preg_match('/^[A-Za-z0-9._-]{1,40}$/', $b['package_build']) ? $b['package_build'] : null;
        Db::run('INSERT INTO collectors (tenant_id, computer_name, mac_address, serial_number, machine_guid, collector_uuid, api_key_hash, status, collector_version, last_seen, enrolled_via, enrollment_token_id, package_build, enrolled_ip, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?)',
            [$tenant['id'], $name, $mac, $serial, $guid, $uuid, CollectorAuth::hashKey($key), $status, $ver, $via, $token['id'] ?? null, $build, $ip, $status === 'authorized' ? 'auto' : null, $status === 'authorized' ? gmdate('Y-m-d H:i:s') : null]);
        if ((int)Db::val("SELECT COUNT(*) FROM collectors WHERE tenant_id = ? AND registered_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR", [$tenant['id']]) === (int)Config::get('limits.enroll_spike_per_hour', 20)) {
            Audit::log('system:register', 'enrollment_spike', null, ['per_hour' => (int)Config::get('limits.enroll_spike_per_hour', 20), 'ip' => $ip], (int)$tenant['id']);
        }
        Assets::ensureForCollector(Db::insertId());
        Audit::log('system:register', 'collector_registered', $uuid, ['computer_name' => $name, 'status' => $status], (int)$tenant['id']);
        return $this->json($res, [
            'status' => $status, 'company' => $tenant['name'], 'collector_uuid' => $uuid, 'company_marker' => $this->marker((int)$tenant['id']),
            'api_key' => $key,   // shown ONCE; only its hash is stored
            'message' => $status === 'pending' ? 'Registered. Awaiting administrator authorization.' : 'Registered and authorized.',
        ], 201);
    }

    private function marker(int $t): string
    {
        $m = Db::val('SELECT company_marker FROM tenants WHERE id = ?', [$t]);
        if (!$m) { $m = substr(bin2hex(random_bytes(12)), 0, 24); Db::run('UPDATE tenants SET company_marker = ? WHERE id = ?', [$m, $t]); }
        return (string)$m;
    }

    public function heartbeat(Request $req, Response $res): Response
    {
        $c = $req->getAttribute('collector'); $b = $this->body($req);
        $ver = Validator::version($b['collector_version'] ?? null) ?? $c['collector_version'];
        $status = in_array($b['status'] ?? 'ok', ['ok', 'degraded', 'error'], true) ? ($b['status'] ?? 'ok') : 'ok';
        $int = static fn (string $k) => isset($b[$k]) && is_int($b[$k]) && $b[$k] >= 0 ? $b[$k] : null;
        $cfg = $int('config_version'); $spool = $int('spool_depth'); $failed = $int('failed_submissions');
        $err = isset($b['last_error']) && is_string($b['last_error']) && $b['last_error'] !== '' ? mb_substr($b['last_error'], 0, 300) : null;
        $ip = isset($b['workstation_ip']) && is_string($b['workstation_ip']) && filter_var($b['workstation_ip'], FILTER_VALIDATE_IP) ? $b['workstation_ip'] : null;
        Db::run('INSERT INTO collector_heartbeats (collector_id, collector_version, status, config_version, spool_depth, failed_submissions, last_error) VALUES (?,?,?,?,?,?,?)',
            [$c['id'], $ver, $status, $cfg, $spool, $failed, $err]);
        $serial = Validator::serial($b['serial_number'] ?? null); $guid = Validator::uuid($b['machine_guid'] ?? null);
        Db::run('UPDATE collectors SET collector_version = ?, last_seen = UTC_TIMESTAMP(), config_version_applied = COALESCE(?, config_version_applied),
                 spool_depth = COALESCE(?, spool_depth), failed_submissions = COALESCE(?, failed_submissions), last_error = ?, workstation_ip = COALESCE(?, workstation_ip),
                 serial_number = COALESCE(?, serial_number), machine_guid = COALESCE(?, machine_guid) WHERE id = ?',
            [$ver, $cfg, $spool, $failed, $err, $ip, $serial, $guid, $c['id']]);
        Assets::ensureForCollector((int)$c['id']);   // agents registered before the asset register existed get their asset here
        $scan = Db::val('SELECT scan_requested_at FROM collectors WHERE id = ?', [$c['id']]) !== null;   // "Scan now" from the console
        return $this->json($res, ['status' => 'ok', 'server_time_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'config_version' => DomainRegistry::version((int)$c['tenant_id']), 'scan_requested' => $scan, 'min_version' => (string)Config::get('min_collector_version', '2.0.0'), 'outdated' => version_compare((string)$ver, (string)Config::get('min_collector_version', '2.0.0'), '<'), 'scan_categories' => \Saip\Licensing::scanCategories((int)$c['tenant_id'])]);
    }

    /** Daily hardware/software snapshot from the collector. It always belongs to the asset of the calling collector. */
    public function inventory(Request $req, Response $res): Response
    {
        $c = $req->getAttribute('collector'); $t = (int)$c['tenant_id'];
        $n = AssetInventory::normalize($this->body($req));
        Assets::ensureForCollector((int)$c['id']);
        $asset = Db::val('SELECT id FROM assets WHERE collector_id = ?', [$c['id']]);
        if (!$asset) throw new ApiException(409, 'no_asset', 'No asset is linked to this collector.');
        $r = AssetInventory::store($t, (int)$asset, $n, 'collector');
        Db::run('UPDATE collectors SET scan_requested_at = NULL, scan_requested_by = NULL WHERE id = ?', [$c['id']]);   // a scan arrived: the request is answered
        return $this->json($res, ['status' => 'ok'] + $r);
    }

    /**
     * Unattended scan upload for devices without a collector (servers, network gear scripts). Needs a per-company token with scope
     * inventory.upload: "Authorization: Bearer saip_inv_...". The token only allows this call; the scan is matched to an asset of the token's company.
     */
    public function tokenUpload(Request $req, Response $res): Response
    {
        $ip = (string)$req->getAttribute('client_ip');
        $tok = preg_match('/^Bearer\s+(saip_inv_[a-f0-9]{48})$/', $req->getHeaderLine('Authorization'), $m) ? $m[1] : null;
        $row = $tok ? Db::one("SELECT id, tenant_id, name FROM api_tokens WHERE token_hash = ? AND revoked = 0 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) AND scope = 'inventory.upload'", [hash('sha256', $tok)]) : null;
        if (!$row) {
            RateLimiter::hit('authfail:' . $ip, (int)Config::get('limits.rate_auth_fail_ip', 30));
            throw new ApiException(401, 'unauthorized', 'A valid inventory upload token is required.');
        }
        RateLimiter::hit('invtoken:' . $row['id'], 120);
        $t = (int)$row['tenant_id'];
        $n = AssetInventory::normalize($this->body($req));
        $a = AssetInventory::match($t, $n['system']);
        if (!$a) throw new ApiException(404, 'no_match', 'No asset in the register matches this scan (serial number, machine GUID or host name).');
        Db::run('UPDATE api_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);
        $r = AssetInventory::store($t, (int)$a['id'], $n, 'upload');
        Audit::log('token:' . $row['name'], 'inventory_uploaded', $a['hostname'], ['matched_by' => $a['by']] + $r, $t);
        return $this->json($res, ['status' => 'ok', 'asset' => $a['hostname'], 'matched_by' => $a['by']] + $r, 201);
    }

    /** Central registry rules + monitoring options; collectors cache this and re-sync when the version changes. */
    public function config(Request $req, Response $res): Response
    {
        $c = $req->getAttribute('collector'); $t = (int)$c['tenant_id'];
        $version = DomainRegistry::version($t);
        $s = $this->q($req, 'since');
        $since = $s !== null && ctype_digit((string)$s) ? (int)$s : null;
        Db::run('UPDATE collectors SET last_config_sync = UTC_TIMESTAMP(), config_version_applied = ? WHERE id = ?', [$version, $c['id']]);
        if ($since !== null && $since === $version) return $this->json($res, ['config_version' => $version, 'unchanged' => true]);
        $rules = Db::all('SELECT d.domain, d.matching_rule, d.domain_type, s.id service_id, s.service_name service, s.sanction_status classification
             FROM ai_domains d JOIN ai_services s ON s.id = d.ai_service_id
             WHERE d.tenant_id = ? AND d.active = 1 AND s.active = 1 AND s.archived = 0 ORDER BY d.domain', [$t]);
        foreach ($rules as &$r) $r['service_id'] = (int)$r['service_id'];
        $mon = DomainRegistry::monitoring($t);
        $out = ['config_version' => $version, 'rules' => $rules, 'monitoring' => $mon];
        if ($mon['network_events']) $out['ip_rules'] = IpIntel::rules($t);   // dedicated addresses only; lets the collector keep EID 3 events that have no host name
        return $this->json($res, $out);
    }

    public function domains(Request $req, Response $res): Response
    {
        $c = $req->getAttribute('collector');
        return $this->json($res, ['domains' => Db::all('SELECT d.domain, s.service_name AS service FROM ai_domains d JOIN ai_services s ON s.id = d.ai_service_id
             WHERE d.tenant_id = ? AND d.active = 1 AND s.active = 1 AND s.archived = 0 AND s.sanction_status <> "excluded" ORDER BY d.domain', [$c['tenant_id']])]);
    }

    public function ingest(Request $req, Response $res): Response
    {
        $c = $req->getAttribute('collector'); $b = $this->body($req);
        $events = $b['events'] ?? null;
        $max = (int)Config::get('limits.max_events_per_call', 500);
        if (!is_array($events) || !array_is_list($events) || $events === []) throw new ApiException(422, 'validation_failed', '"events" must be a non-empty array.');
        if (count($events) > $max) throw new ApiException(413, 'too_many_events', "At most $max events per request.");

        $pdo = Db::pdo(); $tenantId = (int)$c['tenant_id'];
        $map = DomainRegistry::load($tenantId);
        $wsIp = isset($b['workstation_ip']) && is_string($b['workstation_ip']) && filter_var($b['workstation_ip'], FILTER_VALIDATE_IP) ? $b['workstation_ip'] : null;

        $insert = $pdo->prepare('INSERT IGNORE INTO ai_usage_events (tenant_id, collector_id, computer_name, ai_service_id, query_domain, process_image, process_id,
              sysmon_record_id, event_timestamp, received_timestamp, event_type, query_status, process_guid, workstation_ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(3), ?, ?, ?, ?)');
        $net = $pdo->prepare('INSERT IGNORE INTO network_connection_events (tenant_id, collector_id, computer_name, ai_service_id, destination_host, destination_ip, destination_port, protocol,
              process_image, process_guid, sysmon_record_id, event_timestamp, match_basis) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $disc = $pdo->prepare('INSERT INTO discovered_domains (tenant_id, domain, hit_count, first_seen, last_seen) VALUES (?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), hit_count = hit_count + 1, first_seen = LEAST(first_seen, VALUES(first_seen)), last_seen = GREATEST(last_seen, VALUES(last_seen))');
        $discHost = $pdo->prepare('INSERT INTO discovered_domain_hosts (discovered_id, computer_name, hit_count, first_seen, last_seen) VALUES (?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE hit_count = hit_count + 1, first_seen = LEAST(first_seen, VALUES(first_seen)), last_seen = GREATEST(last_seen, VALUES(last_seen))');
        $seen = $pdo->prepare('UPDATE ai_domains SET first_observed = COALESCE(LEAST(first_observed, ?), ?), last_observed = GREATEST(COALESCE(last_observed, ?), ?) WHERE tenant_id = ? AND domain = ?');

        $accepted = $duplicates = $unmatched = $excluded = $ambiguous = 0; $rejected = []; $alerts = []; $svcInfo = []; $pairSeen = [];
        $watch = EventBus::active($tenantId);
        $pdo->beginTransaction();
        try {
            foreach ($events as $i => $e) {
                if (!is_array($e)) { $rejected[] = ['index' => $i, 'reason' => 'not an object']; continue; }
                $type = $e['event_type'] ?? 'dns_query';
                $isNet = $type === 'network_connection';
                $domain = Validator::hostname($isNet ? ($e['destination_host'] ?? null) : ($e['query_domain'] ?? null));
                $ts = Validator::utcTimestamp($e['event_timestamp'] ?? null);
                $rid = $e['sysmon_record_id'] ?? null; $pid = $e['process_id'] ?? null; $img = $e['process_image'] ?? null;
                $guid = $e['process_guid'] ?? null; $status = $e['query_status'] ?? null; $dip = $e['destination_ip'] ?? null; $dport = $e['destination_port'] ?? null;

                $why = null;
                if (!in_array($type, ['dns_query', 'network_connection'], true)) $why = 'invalid event_type';
                elseif (!$isNet && $domain === null) $why = 'invalid query_domain';
                elseif ($isNet && ($dip === null || !is_string($dip) || !filter_var($dip, FILTER_VALIDATE_IP))) $why = 'invalid destination_ip';
                elseif ($isNet && $dport !== null && (!is_int($dport) || $dport < 0 || $dport > 65535)) $why = 'invalid destination_port';
                elseif ($ts === null) $why = 'invalid event_timestamp';
                elseif (!is_int($rid) || $rid < 1) $why = 'invalid sysmon_record_id';
                elseif ($pid !== null && (!is_int($pid) || $pid < 0)) $why = 'invalid process_id';
                elseif ($img !== null && !is_string($img)) $why = 'invalid process_image';
                elseif ($guid !== null && (!is_string($guid) || !preg_match('/^\{?[0-9a-fA-F-]{36}\}?$/', $guid))) $why = 'invalid process_guid';
                elseif ($status !== null && (!is_string($status) || !preg_match('/^[A-Za-z0-9_ ()-]{1,40}$/', $status))) $why = 'invalid query_status';
                if ($why !== null) { $rejected[] = ['index' => $i, 'reason' => $why]; continue; }
                $guid = $guid === null ? null : trim($guid, '{}');
                $img = $img === null ? null : mb_substr($img, 0, 512);

                $m = $domain === null ? null : DomainRegistry::match($domain, $map);
                if ($m !== null && $m[1]) { $excluded++; continue; }          // registry says this is a known non-AI domain
                if ($isNet) {
                    $basis = 'host';
                    if ($m === null) {                                       // no usable host name: try the address, which only counts when it is dedicated to one service
                        $hit = IpIntel::lookup($tenantId, $dip);
                        if ($hit === null) { $unmatched++; continue; }
                        if ($hit['shared']) { $ambiguous++; continue; }        // CDN / shared address: cannot show which site was visited
                        $m = [$hit['service_id'], false]; $basis = 'ip';
                    }
                    $net->execute([$tenantId, $c['id'], $c['computer_name'], $m[0], $domain, $dip, $dport, isset($e['protocol']) && is_string($e['protocol']) ? mb_substr($e['protocol'], 0, 10) : null, $img, $guid, $rid, $ts, $basis]);
                    $net->rowCount() === 1 ? $accepted++ : $duplicates++;
                    continue;
                }
                if ($m === null) {
                    // Not in the registry: keep for the discovery workflow, never as usage.
                    $known = Db::val('SELECT status FROM discovered_domains WHERE tenant_id = ? AND domain = ?', [$tenantId, $domain]);
                    if ($known !== 'excluded') {
                        $disc->execute([$tenantId, $domain, $ts, $ts]);
                        if ($watch && $disc->rowCount() === 1) $alerts[] = ['discovery.new_domain', ['domain' => $domain, 'computer' => $c['computer_name'], 'first_seen' => $ts]];
                        $discHost->execute([(int)$pdo->lastInsertId(), $c['computer_name'], $ts, $ts]);
                    }
                    $unmatched++;
                    continue;
                }
                // computer_name comes from the authenticated collector record, not the payload.
                if ($watch) {   // first time this unsanctioned service is seen on this computer?
                    $svcInfo[$m[0]] ??= Db::one('SELECT service_name, sanction_status FROM ai_services WHERE id = ?', [$m[0]]);
                    $pk = $m[0] . '|' . $c['computer_name'];
                    $pairSeen[$pk] ??= (bool)Db::val('SELECT 1 FROM ai_usage_events WHERE tenant_id = ? AND ai_service_id = ? AND computer_name = ? LIMIT 1', [$tenantId, $m[0], $c['computer_name']]);
                    if (!$pairSeen[$pk] && ($svcInfo[$m[0]]['sanction_status'] ?? 'sanctioned') !== 'sanctioned') {
                        $alerts[] = ['shadow_ai.detected', ['service' => $svcInfo[$m[0]]['service_name'], 'classification' => $svcInfo[$m[0]]['sanction_status'], 'computer' => $c['computer_name'], 'host' => $domain, 'process' => $img, 'time' => $ts]];
                        $pairSeen[$pk] = true;
                    }
                }
                $insert->execute([$tenantId, $c['id'], $c['computer_name'], $m[0], $domain, $img, $pid, $rid, $ts, $type, $status, $guid, $wsIp]);
                if ($insert->rowCount() === 1) { $accepted++; $seen->execute([$ts, $ts, $ts, $ts, $tenantId, $domain]); } else { $duplicates++; }
            }
            $pdo->commit();
        } catch (\Throwable $t) { $pdo->rollBack(); throw $t; }
        foreach ($alerts as [$type, $data]) EventBus::emit($tenantId, $type, $data);
        if ($rejected) Audit::log('system:ingest', 'ingest_rejected_events', $c['collector_uuid'], ['count' => count($rejected)], $tenantId);
        return $this->json($res, ['status' => 'ok', 'received' => count($events), 'accepted' => $accepted, 'duplicates' => $duplicates, 'unmatched' => $unmatched,
            'ambiguous' => $ambiguous, 'excluded' => $excluded, 'rejected' => array_slice($rejected, 0, 50), 'config_version' => DomainRegistry::version($tenantId)]);
    }
}
