<?php
declare(strict_types=1);

namespace Saip;

/**
 * The asset register: one row per device. An agent (collector) is attached to an asset; AI activity is only observed on assets that have one.
 * New agents always arrive as Discovered; an administrator adopts them (Phase 2). Nothing here ever merges two assets on its own.
 */
final class Assets
{
    /** Makes sure the collector has an asset: reuses an unattached agent asset with the same host name, otherwise creates a Discovered one. Idempotent. */
    public static function ensureForCollector(int $collectorId): void
    {
        $c = Db::one('SELECT id, tenant_id, computer_name, mac_address, serial_number, machine_guid FROM collectors WHERE id = ?', [$collectorId]);
        if (!$c) return;
        if (Db::val('SELECT 1 FROM assets WHERE collector_id = ?', [$collectorId])) {
            self::fillIdentity($c);
            return;
        }
        $free = Db::val("SELECT id FROM assets WHERE tenant_id = ? AND hostname = ? AND collector_id IS NULL AND source = 'agent' AND state <> 'ignored' ORDER BY id LIMIT 1",
            [$c['tenant_id'], $c['computer_name']]);
        if ($free) {
            Db::run('UPDATE assets SET collector_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$collectorId, $free]);
        } else {
            Db::run("INSERT INTO assets (tenant_id, hostname, mac_address, serial_number, machine_guid, state, source, collector_id) VALUES (?,?,?,?,?, 'discovered', 'agent', ?)",
                [$c['tenant_id'], $c['computer_name'], $c['mac_address'], $c['serial_number'], $c['machine_guid'], $collectorId]);
        }
        self::fillIdentity($c);
    }

    /** Creates the missing assets for every collector of a company (covers agents registered before the register existed). */
    public static function syncTenant(int $tenant): void
    {
        foreach (Db::all('SELECT c.id FROM collectors c WHERE c.tenant_id = ? AND NOT EXISTS (SELECT 1 FROM assets a WHERE a.collector_id = c.id)', [$tenant]) as $r) {
            self::ensureForCollector((int)$r['id']);
        }
    }

    /** Copies serial, GUID and MAC from the agent onto its asset, only where the asset has no value yet (an administrator's edits are never overwritten). */
    private static function fillIdentity(array $c): void
    {
        Db::run('UPDATE assets SET serial_number = COALESCE(serial_number, ?), machine_guid = COALESCE(machine_guid, ?), mac_address = COALESCE(mac_address, ?)
                 WHERE collector_id = ? AND (serial_number IS NULL OR machine_guid IS NULL OR mac_address IS NULL)',
            [$c['serial_number'], $c['machine_guid'], $c['mac_address'], $c['id']]);
    }
}
