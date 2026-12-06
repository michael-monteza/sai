<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Slim\Routing\RouteCollectorProxy as Group;

/** The asset record page: one asset, its relationships, document links and change history. Scoped to the signed-in company. */
final class AssetRecordModule extends Controller
{
    public const KINDS = ['invoice' => 'Invoice', 'purchase_order' => 'Purchase order', 'warranty' => 'Warranty certificate', 'manual' => 'Manual', 'other' => 'Other'];

    public static function register(Group $g): void
    {
        $g->get('/assets/{id:\d+}/relationships', [self::class, 'relationships'])->add(new Need('assets.read'));
        $g->post('/assets/{id:\d+}/relationships', [self::class, 'addRelationship'])->add(new Need('assets.write'));
        $g->delete('/assets/{id:\d+}/relationships/{rid:\d+}', [self::class, 'deleteRelationship'])->add(new Need('assets.write'));
        $g->get('/assets/{id:\d+}/attachments', [self::class, 'attachments'])->add(new Need('assets.read'));
        $g->post('/assets/{id:\d+}/attachments', [self::class, 'addAttachment'])->add(new Need('assets.write'));
        $g->delete('/assets/{id:\d+}/attachments/{aid:\d+}', [self::class, 'deleteAttachment'])->add(new Need('assets.write'));
        $g->get('/assets/{id:\d+}/history', [self::class, 'history'])->add(new Need('audit.read'));
    }

    /** @return array<string,mixed> */
    private function asset(Request $req, int $id): array
    {
        $a = Db::one('SELECT id, hostname, asset_tag, state FROM assets WHERE id = ? AND tenant_id = ?', [$id, $this->tid($req)]);
        if (!$a) throw new ApiException(404, 'not_found', 'Unknown asset.');
        return $a;
    }

    // ---------------- relationships ----------------
    public function relationships(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $id = (int)$a['id']; $this->asset($req, $id);
        $rows = Db::all('SELECT r.id, r.from_asset_id, r.to_asset_id, r.rel_type, r.source, r.notes,
                                f.hostname AS from_host, f.asset_tag AS from_tag, o.hostname AS to_host, o.asset_tag AS to_tag
                         FROM asset_relationships r JOIN assets f ON f.id = r.from_asset_id JOIN assets o ON o.id = r.to_asset_id
                         WHERE r.tenant_id = ? AND (r.from_asset_id = ? OR r.to_asset_id = ?) ORDER BY r.rel_type, o.hostname', [$t, $id, $id]);
        $out = [];
        foreach ($rows as $r) {
            $mine = (int)$r['from_asset_id'] === $id;
            $label = $r['rel_type'] === 'parent_of' ? ($mine ? 'Parent of' : 'Child of') : ($mine ? 'Depends on' : 'Required by');
            $out[] = ['id' => (int)$r['id'], 'label' => $label, 'source' => $r['source'], 'notes' => $r['notes'],
                      'asset_id' => (int)($mine ? $r['to_asset_id'] : $r['from_asset_id']), 'hostname' => $mine ? $r['to_host'] : $r['from_host'], 'asset_tag' => $mine ? $r['to_tag'] : $r['from_tag']];
        }
        return $this->json($res, ['data' => $out]);
    }

    /** POST assets/{id}/relationships {other_id, type: parent_of|child_of|depends_on|required_by, notes}. The four labels are stored as two directed types. */
    public function addRelationship(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $id = (int)$a['id']; $me = $this->asset($req, $id);
        $other = (int)($b['other_id'] ?? 0); $type = (string)($b['type'] ?? '');
        if (!in_array($type, ['parent_of', 'child_of', 'depends_on', 'required_by'], true)) throw new ApiException(422, 'validation_failed', 'Unknown relationship type.', ['type' => 'invalid']);
        if ($other === $id) throw new ApiException(409, 'invalid_target', 'An asset cannot be related to itself.');
        $them = $this->asset($req, $other);
        [$from, $to] = in_array($type, ['parent_of', 'depends_on'], true) ? [$id, $other] : [$other, $id];
        $rel = in_array($type, ['parent_of', 'child_of'], true) ? 'parent_of' : 'depends_on';
        if (Db::val('SELECT 1 FROM asset_relationships WHERE from_asset_id = ? AND to_asset_id = ? AND rel_type = ?', [$from, $to, $rel])) throw new ApiException(409, 'duplicate', 'This relationship already exists.');
        if ($rel === 'parent_of' && $this->reaches($t, $to, $from)) throw new ApiException(409, 'cycle', 'That would make an asset its own ancestor.');
        Db::run("INSERT INTO asset_relationships (tenant_id, from_asset_id, to_asset_id, rel_type, source, notes, created_by) VALUES (?,?,?,?, 'manual', ?, ?)",
            [$t, $from, $to, $rel, $this->str($b, 'notes', 255), mb_substr($this->actor($req), 0, 100)]);
        $newId = (int)Db::insertId();
        Audit::log($this->actor($req), 'asset_relationship_added', $me['hostname'], ['type' => $type, 'other' => $them['hostname']], $t);
        return $this->json($res, ['status' => 'ok', 'id' => $newId], 201);
    }

    /** True when walking "parent_of" edges down from $start reaches $target. Bounded so a bad data set cannot loop. */
    private function reaches(int $tenant, int $start, int $target): bool
    {
        $seen = [$start => true]; $queue = [$start];
        for ($n = 0; $queue && $n < 5000; $n++) {
            $cur = array_shift($queue);
            foreach (Db::all("SELECT to_asset_id FROM asset_relationships WHERE tenant_id = ? AND from_asset_id = ? AND rel_type = 'parent_of'", [$tenant, $cur]) as $r) {
                $x = (int)$r['to_asset_id']; if ($x === $target) return true;
                if (!isset($seen[$x])) { $seen[$x] = true; $queue[] = $x; }
            }
        }
        return false;
    }

    public function deleteRelationship(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $me = $this->asset($req, (int)$a['id']);
        $n = Db::run('DELETE FROM asset_relationships WHERE id = ? AND tenant_id = ? AND (from_asset_id = ? OR to_asset_id = ?)', [(int)$a['rid'], $t, $me['id'], $me['id']]);
        if (!$n) throw new ApiException(404, 'not_found', 'Unknown relationship.');
        Audit::log($this->actor($req), 'asset_relationship_removed', $me['hostname'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    // ---------------- attachments (links only) ----------------
    public function attachments(Request $req, Response $res, array $a): Response
    {
        $this->asset($req, (int)$a['id']);
        return $this->json($res, ['data' => Db::all('SELECT id, kind, label, url, created_by, created_at FROM asset_attachments WHERE tenant_id = ? AND asset_id = ? ORDER BY created_at DESC', [$this->tid($req), (int)$a['id']]), 'kinds' => self::KINDS]);
    }

    public function addAttachment(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $me = $this->asset($req, (int)$a['id']);
        $kind = (string)($b['kind'] ?? 'other'); if (!isset(self::KINDS[$kind])) throw new ApiException(422, 'validation_failed', 'Unknown document kind.', ['kind' => 'invalid']);
        $url = $this->str($b, 'url', 500, true);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', (string)$url)) throw new ApiException(422, 'validation_failed', 'The link must start with http:// or https://.', ['url' => 'invalid']);
        if ((int)Db::val('SELECT COUNT(*) FROM asset_attachments WHERE asset_id = ?', [$me['id']]) >= 50) throw new ApiException(409, 'limit', 'An asset can have 50 document links at most.');
        Db::run('INSERT INTO asset_attachments (tenant_id, asset_id, kind, label, url, created_by) VALUES (?,?,?,?,?,?)', [$t, $me['id'], $kind, $this->str($b, 'label', 150, true), $url, mb_substr($this->actor($req), 0, 100)]);
        $newId = (int)Db::insertId();
        Audit::log($this->actor($req), 'asset_attachment_added', $me['hostname'], ['kind' => $kind], $t);
        return $this->json($res, ['status' => 'ok', 'id' => $newId], 201);
    }

    public function deleteAttachment(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $me = $this->asset($req, (int)$a['id']);
        if (!Db::run('DELETE FROM asset_attachments WHERE id = ? AND asset_id = ? AND tenant_id = ?', [(int)$a['aid'], $me['id'], $t])) throw new ApiException(404, 'not_found', 'Unknown document link.');
        Audit::log($this->actor($req), 'asset_attachment_removed', $me['hostname'], [], $t);
        return $this->json($res, ['status' => 'ok']);
    }

    // ---------------- history ----------------
    /**
     * Who changed what and when: the audit trail of this asset plus its lifecycle documents, newest first.
     * Field names only. The audit trail deliberately never stores personal values or amounts, so none can appear here.
     */
    public function history(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req); $me = $this->asset($req, (int)$a['id']);
        $events = [];
        foreach (Db::all("SELECT `timestamp` AS at, administrator AS who, action, details FROM audit_logs
                          WHERE tenant_id = ? AND affected_record = ? AND (action LIKE 'asset\\_%' OR action LIKE 'contract\\_%') ORDER BY id DESC LIMIT 200", [$t, $me['hostname']]) as $r) {
            $d = json_decode((string)$r['details'], true);
            $events[] = ['at' => $r['at'], 'who' => $r['who'], 'what' => str_replace('_', ' ', (string)$r['action']), 'detail' => is_array($d) ? implode(', ', array_map(static fn ($k, $v) => $k . ': ' . (is_array($v) ? implode('/', $v) : (string)$v), array_keys($d), $d)) : (string)($r['details'] ?? '')];
        }
        foreach (Db::all('SELECT d.created_at AS at, d.document_number, d.doc_type, d.status, i.prev_status, i.new_status FROM lifecycle_document_items i JOIN lifecycle_documents d ON d.id = i.document_id
                          WHERE d.tenant_id = ? AND i.asset_id = ? ORDER BY d.id DESC LIMIT 100', [$t, $me['id']]) as $r) {
            $events[] = ['at' => $r['at'], 'who' => '', 'what' => 'lifecycle document ' . $r['document_number'], 'detail' => str_replace('_', ' ', $r['doc_type']) . ': ' . $r['prev_status'] . ' to ' . $r['new_status'] . ($r['status'] === 'cancelled' ? ' (cancelled)' : '')];
        }
        usort($events, static fn ($x, $y) => strcmp((string)$y['at'], (string)$x['at']));
        return $this->json($res, ['data' => array_slice($events, 0, 250)]);
    }
}
