<?php
declare(strict_types=1);

namespace Saip;

/** Health rules and alerts (Release C3). evaluate() is run by tools/monitor-run.php and by "Run now"; it never changes assets. */
final class Monitor
{
    public const METRICS = [
        'silent_hours' => ['Device silent', 'hours', 'A managed device with an agent or scans has not been heard from for this many hours.'],
        'disk_free_percent' => ['Low disk space', '% free', 'A disk reported by a scan has less than this percentage free.'],
        'subnet_used_percent' => ['Subnet filling up', '% used', 'A subnet (IP Addresses) has this percentage of its usable addresses seen or reserved.'],
        'scan_failed' => ['Failed scan categories', 'categories', 'A device has at least this many scan categories whose last run failed.'],
    ];
    public const SEVERITY = ['info' => 'Info', 'warning' => 'Warning', 'critical' => 'Critical'];
    private const LIVE = "a.state = 'managed' AND a.lifecycle_status NOT IN ('disposed','retired')";
    private const CAP = 500;

    /** What a company gets from "Create suggested rules". @return list<array{string,string,int,string}> name, metric, threshold, severity */
    public static function defaults(): array
    {
        return [['Device silent for 3 days', 'silent_hours', 72, 'warning'], ['Disk almost full', 'disk_free_percent', 10, 'critical'], ['Subnet 90% full', 'subnet_used_percent', 90, 'warning'], ['Device with failed scans', 'scan_failed', 3, 'info']];
    }

    /** The offenders of one rule: [subject_key, label, message], at most CAP. @return list<array{0:string,1:string,2:string}> */
    public static function violations(int $t, array $rule): array
    {
        $th = (int)$rule['threshold']; $tk = $rule['type_key'] ?: null; $out = []; $live = self::LIVE;
        $tf = $tk ? ' AND a.type_key = ?' : ''; $ta = $tk ? [$t, $tk] : [$t];
        switch ($rule['metric']) {
            case 'silent_hours':
                $rows = Db::all("SELECT a.id, a.hostname, TIMESTAMPDIFF(HOUR, x.seen, UTC_TIMESTAMP()) AS hrs FROM assets a JOIN (
                        SELECT a2.id, GREATEST(COALESCE(c.last_seen, '1970-01-01'), COALESCE((SELECT MAX(s.last_run_at) FROM asset_scan_status s WHERE s.asset_id = a2.id), '1970-01-01')) AS seen FROM assets a2 LEFT JOIN collectors c ON c.id = a2.collector_id WHERE a2.tenant_id = ?) x ON x.id = a.id
                        WHERE a.tenant_id = ? AND $live$tf AND x.seen > '1970-01-02' AND x.seen < UTC_TIMESTAMP() - INTERVAL ? HOUR ORDER BY x.seen LIMIT " . self::CAP, array_merge([$t], $ta, [$th]));
                foreach ($rows as $r) $out[] = ['asset:' . $r['id'], $r['hostname'], "Not heard from for {$r['hrs']} hours (limit $th)."];
                break;
            case 'disk_free_percent':
                foreach (Db::all("SELECT a.id, a.hostname, i.name, i.detail FROM asset_inventory_items i JOIN assets a ON a.id = i.asset_id WHERE a.tenant_id = ? AND $live$tf AND i.kind = 'disk'" . ' ORDER BY a.hostname, i.name', $ta) as $r) {
                    $d = json_decode((string)$r['detail'], true); $tot = (float)($d[1] ?? 0); $free = $d[2] ?? null;
                    if ($tot > 0 && $free !== null && ($p = (float)$free * 100 / $tot) < $th) { $out[] = ["disk:{$r['id']}:{$r['name']}", "{$r['hostname']} {$r['name']}", sprintf('%.1f%% free (%s of %s GB), limit %d%%.', $p, $free, $d[1], $th)]; if (count($out) >= self::CAP) break; }
                }
                break;
            case 'subnet_used_percent':
                foreach (Ipam::subnets($t) as $s) if ($s['percent'] >= $th) $out[] = ['subnet:' . $s['id'], $s['name'] . ' ' . $s['cidr'], "{$s['percent']}% of usable addresses in use or reserved (limit $th%)."];
                break;
            case 'scan_failed':
                foreach (Db::all("SELECT a.id, a.hostname, COUNT(*) n FROM asset_scan_status s JOIN assets a ON a.id = s.asset_id WHERE a.tenant_id = ? AND $live$tf AND s.status = 'failed' GROUP BY a.id, a.hostname HAVING n >= ? ORDER BY n DESC LIMIT " . self::CAP, array_merge($ta, [$th])) as $r) $out[] = ['asset:' . $r['id'], $r['hostname'], "{$r['n']} scan categories failed on their last run (limit $th)."];
                break;
        }
        return $out;
    }

    /** Opens, refreshes and resolves alerts for every enabled rule of the company. New alerts are sent to integrations as monitor.alert. @return array{opened:int,resolved:int,open:int} */
    public static function evaluate(int $t, bool $emit = true): array
    {
        $opened = 0; $resolved = 0;
        foreach (Db::all('SELECT * FROM monitor_rules WHERE tenant_id = ? AND enabled = 1', [$t]) as $rule) {
            $viol = []; foreach (self::violations($t, $rule) as $v) $viol[$v[0]] = $v;
            $have = []; foreach (Db::all("SELECT id, subject_key FROM monitor_alerts WHERE tenant_id = ? AND rule_id = ? AND status <> 'resolved'", [$t, $rule['id']]) as $a) $have[$a['subject_key']] = (int)$a['id'];
            foreach ($viol as $k => [, $label, $msg]) {
                if (isset($have[$k])) { Db::run('UPDATE monitor_alerts SET last_seen = UTC_TIMESTAMP(), message = ?, subject_label = ?, severity = ?, rule_name = ? WHERE id = ?', [$msg, $label, $rule['severity'], $rule['name'], $have[$k]]); continue; }
                Db::run('INSERT INTO monitor_alerts (tenant_id, rule_id, rule_name, subject_key, subject_label, message, severity, first_seen, last_seen) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())', [$t, $rule['id'], $rule['name'], $k, mb_substr($label, 0, 190), mb_substr($msg, 0, 300), $rule['severity']]);
                $opened++;
                if ($emit) EventBus::emit($t, 'monitor.alert', ['rule' => $rule['name'], 'metric' => $rule['metric'], 'severity' => $rule['severity'], 'subject' => $label, 'message' => $msg]);
            }
            foreach ($have as $k => $id) if (!isset($viol[$k])) { Db::run("UPDATE monitor_alerts SET status = 'resolved', resolved_at = UTC_TIMESTAMP() WHERE id = ?", [$id]); $resolved++; }
        }
        // alerts of rules that were turned off or deleted resolve too: a rule that is not watching cannot keep an alert open
        $resolved += Db::run("UPDATE monitor_alerts a LEFT JOIN monitor_rules r ON r.id = a.rule_id SET a.status = 'resolved', a.resolved_at = UTC_TIMESTAMP() WHERE a.tenant_id = ? AND a.status <> 'resolved' AND (r.id IS NULL OR r.enabled = 0)", [$t]);
        return ['opened' => $opened, 'resolved' => $resolved, 'open' => self::openCount($t)];
    }

    public static function openCount(int $t): int { return (int)Db::val("SELECT COUNT(*) FROM monitor_alerts WHERE tenant_id = ? AND status = 'open'", [$t]); }
}
