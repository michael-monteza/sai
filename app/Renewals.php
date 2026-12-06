<?php
declare(strict_types=1);

namespace Saip;

/** Contract renewal calendar and reminders (Phase 3). Contracts and suppliers themselves are managed by ProcurementModule. */
final class Renewals
{
    public const STATUS = ['active' => 'Active', 'renewing' => 'Renewing', 'renewed' => 'Renewed', 'cancelled' => 'Cancelled'];
    public const CATEGORIES = ['hardware' => 'Hardware', 'software' => 'Software', 'cloud' => 'Cloud / SaaS', 'services' => 'Services', 'telecom' => 'Telecom', 'other' => 'Other'];

    private static function days(string $date): int { return (int)floor((strtotime($date . ' 00:00:00 UTC') - strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC')) / 86400); }

    /**
     * Contracts with an end date that still need a decision: active or renewing, ended within the last 90 days or ending within the horizon.
     * Cost is left out here; the page asks the contracts list for it only when the role may see money.
     * @return list<array<string,mixed>>
     */
    public static function calendar(int $tenant, int $horizon = 365): array
    {
        $out = [];
        $rows = Db::all("SELECT c.id, c.title, c.contract_type, c.contract_number, c.end_date, c.renewal_notice_days, c.renewal_status, c.auto_renew, c.renewal_owner, c.supplier_id, s.name AS supplier_name,
                                (SELECT COUNT(*) FROM contract_assets x WHERE x.contract_id = c.id) AS asset_count
                         FROM contracts c LEFT JOIN suppliers s ON s.id = c.supplier_id
                         WHERE c.tenant_id = ? AND c.end_date IS NOT NULL AND c.renewal_status IN ('active','renewing')
                           AND c.end_date >= CURDATE() - INTERVAL 90 DAY AND c.end_date <= CURDATE() + INTERVAL ? DAY ORDER BY c.end_date", [$tenant, $horizon]);
        foreach ($rows as $r) {
            $left = self::days($r['end_date']); $n = $r['renewal_notice_days'];
            $notice = $n === null ? null : gmdate('Y-m-d', strtotime($r['end_date'] . ' UTC') - (int)$n * 86400);
            $nl = $notice === null ? null : self::days($notice);
            $r['id'] = (int)$r['id']; $r['asset_count'] = (int)$r['asset_count']; $r['auto_renew'] = (int)$r['auto_renew'];
            $r['days_left'] = $left; $r['notice_date'] = $notice; $r['notice_days_left'] = $nl;
            $r['stage'] = $left < 0 ? 'ended' : ($nl !== null && $nl <= 0 ? 'notice' : ($left <= 30 ? 'd30' : ($left <= 90 ? 'd90' : 'later')));
            $out[] = $r;
        }
        return $out;
    }

    /** @return array{ended:int,notice:int,d30:int,d90:int,later:int,review_due:int} */
    public static function summary(int $tenant, array $cal): array
    {
        $s = ['ended' => 0, 'notice' => 0, 'd30' => 0, 'd90' => 0, 'later' => 0];
        foreach ($cal as $r) $s[$r['stage']]++;
        $s['review_due'] = (int)Db::val("SELECT COUNT(*) FROM suppliers WHERE tenant_id = ? AND status <> 'inactive' AND next_review IS NOT NULL AND next_review <= CURDATE() + INTERVAL 30 DAY", [$tenant]);
        return $s;
    }

    /**
     * Reminders due now: the notice date was reached, the contract ends within 30 days, or it ended in the last 30 days without being renewed.
     * The key carries the end date, so a renewed contract (new end date) gets fresh reminders. Auto-renewing contracts do not alert as "ended".
     * @return list<array{key:string,stage:string,row:array}>
     */
    public static function dueAlerts(array $cal): array
    {
        $out = [];
        foreach ($cal as $r) {
            $st = [];
            if ($r['days_left'] < 0) { if ($r['days_left'] >= -30 && !$r['auto_renew']) $st[] = 'ended'; }
            else {
                if ($r['notice_days_left'] !== null && $r['notice_days_left'] <= 0) $st[] = 'notice';
                if ($r['days_left'] <= 30) $st[] = 'd30';
            }
            foreach ($st as $x) $out[] = ['key' => "contract:{$r['id']}:{$r['end_date']}:$x", 'stage' => $x, 'row' => $r];
        }
        return $out;
    }

    /** New end date for a renewed contract; the status goes back to active and the renewal is dated. */
    public static function renew(int $tenant, int $id, string $newEnd, ?string $cost, bool $withCost): void
    {
        $sets = "end_date = ?, renewal_status = 'active', renewed_on = CURDATE()"; $args = [$newEnd];
        if ($withCost) { $sets .= ', cost = ?'; $args[] = $cost; }
        Db::run("UPDATE contracts SET $sets WHERE id = ? AND tenant_id = ?", [...$args, $id, $tenant]);
    }
}
