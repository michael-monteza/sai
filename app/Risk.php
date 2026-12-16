<?php
declare(strict_types=1);

namespace Saip;

/** Argus risk engine: weighted 0-100 score from data sensitivity, training exposure, vendor, identity and usage. */
final class Risk
{
    public const SENSITIVITY = ['Public' => 10, 'Internal' => 40, 'Confidential' => 75, 'Restricted / PII' => 95];

    /** Built-in method: weights in percent (they add up to 100) and the lowest score of each level. */
    public const DEFAULTS = ['w_data' => 30, 'w_training' => 20, 'w_vendor' => 20, 'w_identity' => 15, 'w_usage' => 15, 'band_medium' => 25, 'band_high' => 50, 'band_critical' => 75];
    private static array $cfg = [];

    /** The company's scoring method (settings risk_*), or the built-in one. Reviewed and recorded on the Risk register page. */
    public static function config(?int $tenant): array
    {
        if ($tenant === null) return self::DEFAULTS;
        if (isset(self::$cfg[$tenant])) return self::$cfg[$tenant];
        $c = self::DEFAULTS;
        foreach (Db::all("SELECT setting_key, setting_value FROM settings WHERE tenant_id = ? AND setting_key LIKE 'risk\\_%'", [$tenant]) as $r) {
            $k = substr($r['setting_key'], 5);
            if (isset($c[$k]) && is_numeric($r['setting_value'])) $c[$k] = (int)$r['setting_value'];
        }
        if ($c['w_data'] + $c['w_training'] + $c['w_vendor'] + $c['w_identity'] + $c['w_usage'] !== 100 || !($c['band_medium'] < $c['band_high'] && $c['band_high'] < $c['band_critical'])) $c = self::DEFAULTS;
        return self::$cfg[$tenant] = $c;
    }

    public static function forget(): void { self::$cfg = []; }

    public static function score(string $dataClass, int $training, int $vendor, int $identity, int $usage, ?int $tenant = null): int
    {
        $c = self::config($tenant);
        if ($c === self::DEFAULTS) {   // the built-in method keeps its exact arithmetic, so no existing score moves
            $s = (self::SENSITIVITY[$dataClass] ?? 40) * 0.30 + $training * 0.20 + $vendor * 0.20 + $identity * 0.15 + $usage * 0.15;
            return (int)max(0, min(100, round($s)));
        }
        $s = ((self::SENSITIVITY[$dataClass] ?? 40) * $c['w_data'] + $training * $c['w_training'] + $vendor * $c['w_vendor'] + $identity * $c['w_identity'] + $usage * $c['w_usage']) / 100;
        return (int)max(0, min(100, round($s)));
    }

    public static function level(int $score, ?int $tenant = null): string
    {
        $c = self::config($tenant);
        return $score >= $c['band_critical'] ? 'Critical' : ($score >= $c['band_high'] ? 'High' : ($score >= $c['band_medium'] ? 'Medium' : 'Low'));
    }

    /** Usage volume (0-100) from the last 30 days: 10 per distinct workstation + 1 per 20 observed events. */
    public static function usageVolume(int $workstations, int $events): int
    {
        return min(100, $workstations * 10 + intdiv($events, 20));
    }

    /** Recomputes usage_volume and risk_score for every service of a tenant. Returns count updated. */
    public static function recalculate(int $tenantId): int
    {
        $usage = [];
        foreach (Db::all(
            'SELECT ai_service_id, COUNT(*) ev, COUNT(DISTINCT computer_name) ws FROM ai_usage_events
             WHERE tenant_id = ? AND event_timestamp >= UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY ai_service_id', [$tenantId]) as $r) {
            $usage[(int)$r['ai_service_id']] = self::usageVolume((int)$r['ws'], (int)$r['ev']);
        }
        $n = 0;
        foreach (Db::all('SELECT * FROM ai_services WHERE tenant_id = ?', [$tenantId]) as $s) {
            $uv = $usage[(int)$s['id']] ?? 0;
            $score = self::score($s['data_class'], (int)$s['training_exposure'], (int)$s['vendor_risk'], (int)$s['identity_risk'], $uv, $tenantId);
            Db::run('UPDATE ai_services SET usage_volume = ?, risk_score = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$uv, $score, $s['id']]);
            $n++;
        }
        return $n;
    }
}
