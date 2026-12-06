<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, AssetInventory, Audit, Db};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/** Hardware and software inventory of an asset: read it, or attach an uploaded scan file. Scoped to the signed-in company. */
final class AssetInventoryModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->post('/assets/{id:\d+}/scan-now', [self::class, 'scanNow'])->add(new Need('assets.write'));
        $g->get('/assets/{id:\d+}/inventory', [self::class, 'show'])->add(new Need('assets.read'));
        $g->post('/assets/inventory/upload', [self::class, 'upload'])->add(new Need('assets.write'));
    }

    /** Asks the agent on this device for a scan at its next check-in. Only devices with an authorized agent can be asked. */
    public function scanNow(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req);
        $r = Db::one('SELECT a.hostname, c.id cid, c.status, c.scan_requested_at FROM assets a LEFT JOIN collectors c ON c.id = a.collector_id WHERE a.id = ? AND a.tenant_id = ?', [(int)$a['id'], $t]);
        if (!$r) throw new ApiException(404, 'not_found', 'Unknown asset.');
        if (!$r['cid'] || $r['status'] !== 'authorized') throw new ApiException(409, 'no_agent', 'This device has no authorized agent to ask. Upload a scan file or run Scan-Inventory.ps1 on it.');
        if ($r['scan_requested_at'] === null) {
            Db::run('UPDATE collectors SET scan_requested_at = UTC_TIMESTAMP(), scan_requested_by = ? WHERE id = ?', [$this->actor($req), $r['cid']]);
            Audit::log($this->actor($req), 'scan_requested', $r['hostname'], null, $t);
        }
        return $this->json($res, ['status' => 'queued']);
    }

    public function show(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req);
        if (!Db::val('SELECT 1 FROM assets WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t])) throw new ApiException(404, 'not_found', 'Unknown asset.');
        $d = AssetInventory::get($t, (int)$a['id'], Rbac::can((string)$this->user($req)['role'], 'assets.security.read'), Rbac::can((string)$this->user($req)['role'], 'assets.identity.read'));
        $d['scan_requested_at'] = Db::val('SELECT c.scan_requested_at FROM assets a JOIN collectors c ON c.id = a.collector_id WHERE a.id = ?', [(int)$a['id']]);
        return $this->json($res, ['data' => $d]);
    }

    /** POST multipart: file = scan .json; asset_id (optional) forces the target, otherwise matched by serial, machine GUID, then host name. */
    public function upload(Request $req, Response $res): Response
    {
        $t = $this->tid($req);
        $f = $req->getUploadedFiles()['file'] ?? null;
        if ($f && in_array($f->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new ApiException(413, 'payload_too_large', 'The file is larger than the server allows (' . ini_get('upload_max_filesize') . ').');
        if (!$f || $f->getError() !== UPLOAD_ERR_OK) throw new ApiException(422, 'invalid_file', 'Choose a scan file (.json).');
        if ((int)$f->getSize() > 5000000) throw new ApiException(413, 'payload_too_large', 'The file is larger than 5 MB.');
        $j = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string)$f->getStream()), true, 12);   // Windows PowerShell 5.1 writes a byte-order mark
        if (!is_array($j)) throw new ApiException(422, 'invalid_file', 'This is not a valid JSON scan file.');
        $n = AssetInventory::normalize($j);
        $post = (array)$req->getParsedBody();
        if (!empty($post['asset_id'])) {
            $m = Db::one("SELECT id, hostname FROM assets WHERE id = ? AND tenant_id = ? AND state <> 'ignored'", [(int)$post['asset_id'], $t]);
            if (!$m) throw new ApiException(404, 'not_found', 'Unknown asset.');
            $m['by'] = 'selection';
        } else {
            $m = AssetInventory::match($t, $n['system']);
            if (!$m) throw new ApiException(404, 'no_match', 'No asset in the register matches this scan (serial number, machine GUID or host name). Import or adopt the asset first, or choose it explicitly.');
        }
        $r = AssetInventory::store($t, (int)$m['id'], $n, 'upload');
        Audit::log($this->actor($req), 'inventory_uploaded', $m['hostname'], ['matched_by' => $m['by']] + $r, $t);
        return $this->json($res, ['data' => ['asset_id' => (int)$m['id'], 'hostname' => $m['hostname'], 'matched_by' => $m['by']] + $r], 201);
    }
}
