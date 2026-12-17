<?php
declare(strict_types=1);

namespace Saip;

/** Append-only audit trail. The request context (client IP, request id) is attached automatically by RequestContext. */
final class Audit
{
    public static ?string $ip = null;
    public static ?string $requestId = null;

    /** SHA-256 over the previous entry's hash and every recorded field of this entry. */
    public static function hash(string $prev, array $row, string $ts): string
    {
        return hash('sha256', $prev . "\n" . json_encode(array_merge($row, [$ts]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Checks one chain (a company, or null for platform events). Entries written before 2.4.0 have no hash and are skipped.
     * The oldest entry still present is the starting point, so retention purging does not break the chain; deleting or changing
     * anything after it does.
     * @return array{ok:bool,checked:int,broken_at:?int,reason:?string}
     */
    public static function verify(?int $tenantId): array
    {
        $prev = null; $n = 0;
        foreach (Db::all('SELECT id, tenant_id, administrator, action, affected_record, details, before_json, after_json, ip_address, request_id, timestamp, prev_hash, entry_hash FROM audit_logs WHERE tenant_id <=> ? AND entry_hash IS NOT NULL ORDER BY id', [$tenantId]) as $r) {
            $row = [$r['tenant_id'] === null ? null : (int)$r['tenant_id'], $r['administrator'], $r['action'], $r['affected_record'], $r['details'], $r['before_json'], $r['after_json'], $r['ip_address'], $r['request_id']];
            if ($prev !== null && $r['prev_hash'] !== $prev) return ['ok' => false, 'checked' => $n, 'broken_at' => (int)$r['id'], 'reason' => 'an entry before this one was removed or changed'];
            if (!hash_equals(self::hash((string)$r['prev_hash'], $row, (string)$r['timestamp']), (string)$r['entry_hash'])) return ['ok' => false, 'checked' => $n, 'broken_at' => (int)$r['id'], 'reason' => 'this entry was changed'];
            $prev = $r['entry_hash']; $n++;
        }
        return ['ok' => true, 'checked' => $n, 'broken_at' => null, 'reason' => null];
    }

    public static function log(string $actor, string $action, ?string $record = null, array|string|null $details = null, ?int $tenantId = null,
                               ?array $before = null, ?array $after = null): void
    {
        if (is_array($details)) {
            $details = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $enc = static fn (?array $a): ?string => $a === null ? null : json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $row = [$tenantId, mb_substr($actor, 0, 100), $action, $record === null ? null : mb_substr($record, 0, 255), $details, $enc($before), $enc($after), self::$ip, self::$requestId];
        $ts = gmdate('Y-m-d H:i:s');
        $lock = (bool)Db::val('SELECT GET_LOCK(?, 5)', ['saip_audit_chain']);   // entries of one chain must be written one after the other
        try {
            $prev = (string)(Db::val('SELECT entry_hash FROM audit_logs WHERE tenant_id <=> ? AND entry_hash IS NOT NULL ORDER BY id DESC LIMIT 1', [$tenantId]) ?? str_repeat('0', 64));
            Db::run('INSERT INTO audit_logs (tenant_id, administrator, action, affected_record, details, before_json, after_json, ip_address, request_id, timestamp, prev_hash, entry_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                array_merge($row, [$ts, $prev, self::hash($prev, $row, $ts)]));
        } finally { if ($lock) Db::val('SELECT RELEASE_LOCK(?)', ['saip_audit_chain']); }
        if ($tenantId !== null) {   // stream to SIEM / webhook integrations (no-op when the company has none)
            EventBus::emit($tenantId, 'audit.event', ['actor' => $actor, 'action' => $action, 'record' => $record, 'details' => $details, 'ip' => self::$ip, 'request_id' => self::$requestId]);
        }
    }
}
