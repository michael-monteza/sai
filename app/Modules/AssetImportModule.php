<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, AssetImport, Audit, Db, Xlsx};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\Rbac;
use Slim\Routing\RouteCollectorProxy as Group;

/** Spreadsheet import of assets: upload, preview, confirm, undo. Every call is scoped to the signed-in company. */
final class AssetImportModule extends Controller
{
    public static function register(Group $g): void
    {
        $g->get('/assets/import/template', [self::class, 'template'])->add(new Need('assets.import'));
        $g->get('/assets/import', [self::class, 'history'])->add(new Need('assets.import'));
        $g->post('/assets/import', [self::class, 'upload'])->add(new Need('assets.import'));
        $g->post('/assets/import/{id:\d+}/confirm', [self::class, 'confirm'])->add(new Need('assets.import'));
        $g->post('/assets/import/{id:\d+}/undo', [self::class, 'undo'])->add(new Need('assets.import'));
        $g->post('/assets/import/{id:\d+}/cancel', [self::class, 'cancel'])->add(new Need('assets.import'));
    }

    public function template(Request $req, Response $res): Response
    {
        [$h, $rows] = AssetImport::template();
        if ($this->q($req, 'format') === 'xlsx') return $this->raw($res, Xlsx::build('Assets', $h, $rows), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'asset-import-template.xlsx');
        return $this->raw($res, $this->csv($h, $rows), 'text/csv; charset=utf-8', 'asset-import-template.csv');
    }

    public function history(Request $req, Response $res): Response
    {
        $rows = Db::all("SELECT id, filename, status, rows_total, rows_new, rows_update, rows_skip, rows_error, created_by, created_at, applied_at, undone_at, undone_by
                         FROM asset_import_batches WHERE tenant_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 100", [$this->tid($req)]);
        return $this->json($res, ['data' => $rows]);
    }

    /** POST multipart/form-data with a "file" part. */
    public function upload(Request $req, Response $res): Response
    {
        $f = $req->getUploadedFiles()['file'] ?? null;
        if ($f && in_array($f->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new ApiException(413, 'payload_too_large', 'The file is larger than the server allows (' . ini_get('upload_max_filesize') . '). Split it or raise upload_max_filesize in php.ini.');
        if (!$f || $f->getError() !== UPLOAD_ERR_OK) throw new ApiException(422, 'invalid_file', 'Choose a .csv or .xlsx file to upload.');
        if ((int)$f->getSize() > AssetImport::MAX_BYTES) throw new ApiException(413, 'payload_too_large', 'The file is larger than ' . (AssetImport::MAX_BYTES / 1000000) . ' MB.');
        $p = AssetImport::preview($this->tid($req), (string)$f->getStream(), (string)$f->getClientFilename(), $this->actor($req), Rbac::can((string)$this->user($req)['role'], 'assets.pii.read'), Rbac::can((string)$this->user($req)['role'], 'assets.financial.read'));
        Audit::log($this->actor($req), 'asset_import_previewed', $p['batch']['filename'], ['batch' => $p['batch']['id'], 'rows' => $p['batch']['rows']], $this->tid($req));
        return $this->json($res, ['data' => $p], 201);
    }

    public function confirm(Request $req, Response $res, array $a): Response
    {
        return $this->json($res, ['data' => AssetImport::apply($this->tid($req), (int)$a['id'], $this->actor($req))]);
    }

    public function undo(Request $req, Response $res, array $a): Response
    {
        return $this->json($res, ['data' => AssetImport::undo($this->tid($req), (int)$a['id'], $this->actor($req))]);
    }

    public function cancel(Request $req, Response $res, array $a): Response
    {
        $t = $this->tid($req);
        if (!Db::val('SELECT 1 FROM asset_import_batches WHERE id = ? AND tenant_id = ?', [(int)$a['id'], $t])) throw new ApiException(404, 'not_found', 'Unknown import.');   // never touch another company's batch
        $n = Db::run("UPDATE asset_import_batches SET status = 'cancelled' WHERE id = ? AND tenant_id = ? AND status = 'preview'", [(int)$a['id'], $t]);
        Db::run('UPDATE asset_import_rows SET data = NULL WHERE batch_id = ?', [(int)$a['id']]);
        return $this->json($res, ['data' => ['cancelled' => (int)$n]]);
    }
}
