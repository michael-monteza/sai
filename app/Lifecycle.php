<?php
declare(strict_types=1);

namespace Saip;

/**
 * Asset lifecycle documents. Issuing a document changes the lifecycle status (and holder) of every asset on it in one transaction;
 * a document is never edited afterwards, only cancelled (cancelling records why and does not undo the status change).
 * Holder name and email are personal data: callers without assets.pii.read neither store nor receive them.
 */
final class Lifecycle
{
    public const STATUSES = ['in_stock' => 'In stock', 'assigned' => 'Assigned', 'transferred' => 'Transferred', 'returned' => 'Returned', 'pullout_approved' => 'Pull-out approved', 'disposed' => 'Disposed', 'retired' => 'Retired'];
    public const TYPES = [
        'allocation' => ['ALC', 'Asset Allocation', ['in_stock', 'returned'], 'assigned'],
        'transfer' => ['TRF', 'Asset Transfer', ['assigned', 'transferred'], 'transferred'],
        'return' => ['RET', 'Asset Return', ['assigned', 'transferred'], 'returned'],
        'turnover_single' => ['TVS', 'Turnover (single asset)', ['assigned', 'transferred'], 'returned'],
        'turnover_offboarding' => ['TVO', 'Turnover (offboarding, all assets)', ['assigned', 'transferred'], 'returned'],
        'pullout' => ['PLO', 'Asset Pull-out Authorization', ['in_stock', 'assigned', 'transferred', 'returned'], 'pullout_approved'],
        'disposal' => ['DIS', 'Asset Disposal', ['in_stock', 'returned', 'pullout_approved'], 'disposed'],
    ];
    private const PII = ['from_name', 'from_email', 'to_name', 'to_email'];

    private static function text(array $b, string $k, int $max): ?string
    {
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') return null;
        if (!is_string($v)) throw new ApiException(422, 'validation_failed', "$k must be text.", [$k => 'invalid']);
        $v = trim($v);
        if ($v === '') return null;
        if (mb_strlen($v) > $max) throw new ApiException(422, 'validation_failed', "$k is longer than $max characters.", [$k => 'too_long']);
        return $v;
    }

    private static function date(array $b, string $k, bool $required = false): ?string
    {
        $v = self::text($b, $k, 10);
        if ($v === null) { if ($required) throw new ApiException(422, 'validation_failed', "$k is required.", [$k => 'required']); return null; }
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new ApiException(422, 'validation_failed', "$k must be a date (YYYY-MM-DD).", [$k => 'invalid']);
        return $v;
    }

    /** @return array{id:int, document_number:string, assets:int} */
    public static function issue(int $tenant, string $actor, bool $pii, array $b): array
    {
        $type = (string)($b['doc_type'] ?? '');
        if (!isset(self::TYPES[$type])) throw new ApiException(422, 'validation_failed', 'Choose a valid document type.', ['doc_type' => 'invalid']);
        [$prefix, , $allowed, $newStatus] = self::TYPES[$type];
        $f = [
            'event_date' => self::date($b, 'event_date') ?? gmdate('Y-m-d'),
            'to_reference' => self::text($b, 'to_reference', 100), 'to_name' => $pii ? self::text($b, 'to_name', 150) : null, 'to_email' => $pii ? self::text($b, 'to_email', 190) : null,
            'from_location' => null, 'to_location' => self::text($b, 'to_location', 100),
            'condition_rating' => self::text($b, 'condition_rating', 30), 'accessories' => self::text($b, 'accessories', 500), 'notes' => self::text($b, 'notes', 1000),
            'pullout_valid_from' => self::date($b, 'pullout_valid_from'), 'pullout_valid_to' => self::date($b, 'pullout_valid_to'),
            'disposal_reason' => self::text($b, 'disposal_reason', 150), 'salvage_value' => null,
            'releasing_officer' => self::text($b, 'releasing_officer', 150), 'approving_officer' => self::text($b, 'approving_officer', 150), 'security_officer' => self::text($b, 'security_officer', 150),
        ];
        if ($f['to_email'] !== null && !filter_var($f['to_email'], FILTER_VALIDATE_EMAIL)) throw new ApiException(422, 'validation_failed', 'Enter a valid email address.', ['to_email' => 'invalid']);
        if (isset($b['salvage_value']) && $b['salvage_value'] !== '') {
            if (!is_numeric($b['salvage_value']) || (float)$b['salvage_value'] < 0 || (float)$b['salvage_value'] > 999999999) throw new ApiException(422, 'validation_failed', 'salvage_value must be a positive amount.', ['salvage_value' => 'invalid']);
            $f['salvage_value'] = round((float)$b['salvage_value'], 2);
        }
        $hasTo = $f['to_reference'] !== null || $f['to_name'] !== null;
        if (in_array($type, ['allocation', 'transfer'], true) && !$hasTo) throw new ApiException(422, 'validation_failed', 'Enter who receives the asset (employee reference' . ($pii ? ', or name' : '') . ').', ['to_reference' => 'required']);
        if ($type === 'pullout' && (!$f['pullout_valid_from'] || !$f['pullout_valid_to'] || $f['pullout_valid_to'] < $f['pullout_valid_from'])) throw new ApiException(422, 'validation_failed', 'Enter the pull-out validity dates (from, then to).', ['pullout_valid_from' => 'required']);
        if ($type === 'disposal' && $f['disposal_reason'] === null) throw new ApiException(422, 'validation_failed', 'Enter the reason for disposal.', ['disposal_reason' => 'required']);
        if ($type === 'disposal' && ($b['outcome'] ?? 'disposed') === 'retired') $newStatus = 'retired';
        elseif ($type === 'disposal' && ($b['outcome'] ?? 'disposed') !== 'disposed') throw new ApiException(422, 'validation_failed', 'outcome must be disposed or retired.', ['outcome' => 'invalid']);

        $pdo = Db::pdo(); $pdo->beginTransaction();
        try {
            if ($type === 'turnover_offboarding') {
                $ref = self::text($b, 'from_reference', 100);
                if ($ref === null) throw new ApiException(422, 'validation_failed', 'Enter the employee reference of the person leaving.', ['from_reference' => 'required']);
                $rows = Db::all("SELECT * FROM assets WHERE tenant_id = ? AND employee_reference = ? AND state = 'managed' AND lifecycle_status IN ('assigned','transferred') ORDER BY hostname FOR UPDATE", [$tenant, $ref]);
                if (!$rows) throw new ApiException(422, 'validation_failed', 'No assigned, managed assets carry that employee reference.', ['from_reference' => 'unknown']);
            } else {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($b['asset_ids'] ?? [])), static fn ($i) => $i > 0)));
                if (!$ids) throw new ApiException(422, 'validation_failed', 'Select at least one asset.', ['asset_ids' => 'required']);
                if (count($ids) > 50) throw new ApiException(422, 'validation_failed', 'At most 50 assets per document.', ['asset_ids' => 'too_many']);
                $rows = Db::all('SELECT * FROM assets WHERE tenant_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY hostname FOR UPDATE', [$tenant, ...$ids]);
                if (count($rows) !== count($ids)) throw new ApiException(404, 'not_found', 'One or more assets do not exist.');
            }
            $bad = [];
            foreach ($rows as $a) {
                if ($a['state'] !== 'managed') $bad[] = $a['hostname'] . ' (adopt it as managed first)';
                elseif (!in_array($a['lifecycle_status'], $allowed, true)) $bad[] = $a['hostname'] . ' is ' . strtolower(self::STATUSES[$a['lifecycle_status']]);
            }
            if ($bad) throw new ApiException(409, 'invalid_transition', self::TYPES[$type][1] . ' is not possible for: ' . implode('; ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? '; and ' . (count($bad) - 5) . ' more' : '') . '.', ['assets' => $bad]);

            $year = (int)gmdate('Y');
            $seq = (int)Db::val('SELECT COALESCE(MAX(seq),0) + 1 FROM lifecycle_documents WHERE tenant_id = ? AND doc_type = ? AND doc_year = ? FOR UPDATE', [$tenant, $type, $year]);
            $number = sprintf('%s-%d-%04d', $prefix, $year, $seq);
            $first = $rows[0]; $same = count(array_unique(array_map(static fn ($a) => (string)$a['employee_reference'] . '|' . (string)$a['employee_name'], $rows))) === 1;
            $f['from_location'] = $first['location'];
            Db::run('INSERT INTO lifecycle_documents (tenant_id, doc_type, doc_year, seq, document_number, event_date, from_reference, from_name, from_email, to_reference, to_name, to_email, from_location, to_location,
                        condition_rating, accessories, notes, pullout_valid_from, pullout_valid_to, disposal_reason, salvage_value, releasing_officer, approving_officer, security_officer, created_by)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$tenant, $type, $year, $seq, $number, $f['event_date'], $same ? $first['employee_reference'] : null, $same ? $first['employee_name'] : null, $same ? $first['employee_email'] : null,
                 $f['to_reference'], $f['to_name'], $f['to_email'], $f['from_location'], $f['to_location'], $f['condition_rating'], $f['accessories'], $f['notes'],
                 $f['pullout_valid_from'], $f['pullout_valid_to'], $f['disposal_reason'], $f['salvage_value'], $f['releasing_officer'], $f['approving_officer'], $f['security_officer'], $actor]);
            $docId = Db::insertId();
            $item = $pdo->prepare('INSERT INTO lifecycle_document_items (document_id, asset_id, hostname, serial_number, asset_type, prev_status, new_status, item_condition) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($rows as $a) {
                $item->execute([$docId, $a['id'], $a['hostname'], $a['serial_number'], $a['asset_type'], $a['lifecycle_status'], $newStatus, $f['condition_rating']]);
                $set = ['lifecycle_status = ?']; $args = [$newStatus];
                if (in_array($newStatus, ['disposed', 'retired'], true)) $set[] = 'retired_date = COALESCE(retired_date, CURDATE())';
                if (in_array($type, ['allocation', 'transfer'], true)) {
                    array_push($set, 'employee_reference = ?', 'employee_name = ?', 'employee_email = ?'); array_push($args, $f['to_reference'], $f['to_name'], $f['to_email']);
                } elseif (in_array($type, ['return', 'turnover_single', 'turnover_offboarding'], true)) {
                    array_push($set, 'employee_reference = NULL', 'employee_name = NULL', 'employee_email = NULL');
                }
                if ($f['to_location'] !== null && in_array($type, ['allocation', 'transfer', 'return', 'turnover_single', 'turnover_offboarding'], true)) { $set[] = 'location = ?'; $args[] = $f['to_location']; }
                Db::run('UPDATE assets SET ' . implode(', ', $set) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', [...$args, $a['id']]);
                AssetImport::mirror((int)$a['id'], $tenant);
            }
            $pdo->commit();
        } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
        Audit::log($actor, 'lifecycle_issued', $number, ['type' => $type, 'assets' => count($rows), 'new_status' => $newStatus], $tenant);
        return ['id' => $docId, 'document_number' => $number, 'assets' => count($rows)];
    }

    public static function cancel(int $tenant, int $id, string $actor, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 300) throw new ApiException(422, 'validation_failed', 'Give a reason (up to 300 characters).', ['reason' => 'required']);
        $n = Db::run("UPDATE lifecycle_documents SET status = 'cancelled', cancel_reason = ?, cancelled_by = ?, cancelled_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ? AND status = 'issued'", [$reason, $actor, $id, $tenant]);
        if (!$n) throw new ApiException(404, 'not_found', 'This document does not exist or is already cancelled.');
        Audit::log($actor, 'lifecycle_cancelled', (string)Db::val('SELECT document_number FROM lifecycle_documents WHERE id = ?', [$id]), ['reason_length' => mb_strlen($reason)], $tenant);
    }

    private static function strip(array $d, bool $pii): array
    {
        if (!$pii) foreach (self::PII as $k) $d[$k] = null;
        return $d;
    }

    /** @return list<array<string,mixed>> */
    public static function listing(int $tenant, bool $pii, ?int $assetId = null, ?string $type = null): array
    {
        $w = 'd.tenant_id = ?'; $a = [$tenant];
        if ($assetId) { $w .= ' AND d.id IN (SELECT document_id FROM lifecycle_document_items WHERE asset_id = ?)'; $a[] = $assetId; }
        if ($type && isset(self::TYPES[$type])) { $w .= ' AND d.doc_type = ?'; $a[] = $type; }
        $rows = Db::all("SELECT d.*, (SELECT COUNT(*) FROM lifecycle_document_items i WHERE i.document_id = d.id) asset_count,
                    (SELECT GROUP_CONCAT(i.hostname ORDER BY i.id SEPARATOR ', ') FROM lifecycle_document_items i WHERE i.document_id = d.id) hostnames
                 FROM lifecycle_documents d WHERE $w ORDER BY d.id DESC LIMIT 500", $a);
        return array_map(fn ($r) => self::strip($r, $pii), $rows);
    }

    /** @return array<string,mixed>|null the document with its items */
    public static function find(int $tenant, int $id, bool $pii): ?array
    {
        $d = Db::one('SELECT * FROM lifecycle_documents WHERE id = ? AND tenant_id = ?', [$id, $tenant]);
        if (!$d) return null;
        $d = self::strip($d, $pii);
        $d['items'] = Db::all('SELECT hostname, serial_number, asset_type, prev_status, new_status, item_condition FROM lifecycle_document_items WHERE document_id = ? ORDER BY id', [$id]);
        $d['title'] = self::TYPES[$d['doc_type']][1];
        return $d;
    }
}
