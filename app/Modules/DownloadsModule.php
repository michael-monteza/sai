<?php
declare(strict_types=1);

namespace Saip\Modules;

use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Saip\{ApiException, Audit, Db, EventBus, Tenants, Xlsx};
use Saip\Http\Controller;
use Saip\Middleware\RequirePermission as Need;
use Saip\Security\{Rbac, Secrets};
use Slim\Routing\RouteCollectorProxy as Group;

/**
 * Downloads: the collector, the one-off scanner, the network discovery agent and the Active Directory export, as zip files.
 * "Ready to connect" bundles also carry this server's address and a NEW key of the right kind, so nothing has to be typed on the device:
 *   collector  -> collector.config.json with the company enrollment key
 *   scan       -> saip.connection.json with an inventory-upload token
 *   network    -> saip.connection.json with a network-discovery token
 * Keys are created at download time, named after the download, audited and revocable under SIEM & Webhooks. Plain downloads contain no key.
 */
final class DownloadsModule extends Controller
{
    private const TOOLS = [
        'collector' => ['title' => 'Collector (agent for workstations)', 'dir' => 'SaipCollector', 'files' => null, 'key' => 'enrollment', 'perm' => 'collectors.write',
            'what' => 'Runs on each Windows workstation: installs Sysmon, reports AI-related DNS activity and a daily hardware and software scan. Install with Install-Collector.ps1 as Administrator.'],
        'scan' => ['title' => 'Scan-Inventory (one-off scanner)', 'dir' => 'SaipScanner', 'files' => ['Scan-Inventory.ps1', 'SaipScan.ps1'], 'key' => 'inventory', 'perm' => 'integrations.write',
            'what' => 'Scans one device that cannot run the collector (a server, a lab PC) and uploads the result. Run it once, or save the scan to a file.'],
        'network' => ['title' => 'Discover-Network (network discovery agent)', 'dir' => 'SaipNetworkDiscovery', 'files' => ['Discover-Network.ps1'], 'key' => 'network', 'perm' => 'assets.network.scan',
            'what' => 'Run from ONE designated host. Finds devices that have no agent, only inside the address ranges approved under Network Discovery.'],
        'ad' => ['title' => 'Export-AdComputers (Active Directory export)', 'dir' => 'SaipAdExport', 'files' => ['Export-AdComputers.ps1'], 'key' => null, 'perm' => null,
            'what' => 'Writes the computers in Active Directory to a CSV you upload under Import Assets. Reads AD as the user who runs it; needs no key and no service account.'],
    ];

    public static function register(Group $g): void
    {
        $g->get('/downloads', [self::class, 'catalog'])->add(new Need('collectors.read'));
        $g->post('/downloads/ready', [self::class, 'ready'])->add(new Need('integrations.write'));
        $g->get('/downloads/{tool:[a-z]+}', [self::class, 'plain'])->add(new Need('collectors.read'));
    }

    private function apiUrl(Request $req): string
    {
        $uri = $req->getUri(); $port = $uri->getPort();
        $api = preg_replace('#/console/downloads(/.*)?$#', '', $uri->getPath());
        return ($b = \Saip\Config::get('base_url')) ? rtrim((string)$b, '/') . '/api/v1' : $uri->getScheme() . '://' . $uri->getHost() . ($port && !in_array($port, [80, 443], true) ? ":$port" : '') . $api;
    }

    /** @return list<string> names of the tools this role may get a ready-to-connect bundle for */
    private function allowedKeyTools(Request $req): array
    {
        $role = (string)$this->user($req)['role']; $out = [];
        foreach (self::TOOLS as $id => $t) if ($t['key'] !== null && Rbac::can($role, 'integrations.write') && Rbac::can($role, (string)$t['perm'])) $out[] = $id;
        return $out;
    }

    public function catalog(Request $req, Response $res): Response
    {
        $ok = $this->allowedKeyTools($req); $out = [];
        foreach (self::TOOLS as $id => $t) $out[] = ['id' => $id, 'title' => $t['title'], 'what' => $t['what'], 'files' => $t['files'] ?? ['Everything in the collector package'], 'key' => $t['key'], 'ready' => in_array($id, $ok, true)];
        return $this->json($res, ['data' => $out, 'api_url' => $this->apiUrl($req), 'keys_hint' => 'A ready-to-connect download creates a new key each time. Revoke it under SIEM & Webhooks if the file is lost.']);
    }

    /** @return array<string,string> file name => contents of the scripts of one tool (or of all of them) */
    private function scripts(string $tool): array
    {
        $dir = SAIP_ROOT . '/collector'; $want = $tool === 'all' ? null : self::TOOLS[$tool]['files'];
        $files = [];
        foreach (glob($dir . '/*') ?: [] as $f) {
            $n = basename($f);
            if (!is_file($f) || !preg_match('/\.(ps1|xml|json)$/i', $n) || $n === 'saip.connection.json') continue;
            if ($want !== null && !in_array($n, $want, true)) continue;
            $files[$n] = (string)file_get_contents($f);
        }
        if ($want !== null && count($files) !== count($want)) throw new ApiException(500, 'package_missing', 'Some scripts are not installed on the server.');
        if (!$files) throw new ApiException(500, 'package_missing', 'The collector scripts are not installed on the server.');
        return $files;
    }

    private function collectorConfig(string $json, string $apiUrl, string $key): string
    {
        $c = json_decode($json, true) ?: [];
        $c['serverUrl'] = $apiUrl; $c['enrollmentKey'] = $key; $c['allowInsecureHttp'] = str_starts_with($apiUrl, 'http://');
        return json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function noStore(Response $res): Response { return $res->withHeader('Cache-Control', 'no-store')->withHeader('X-Content-Type-Options', 'nosniff'); }

    /** GET downloads/{tool}: scripts only, no key. {tool} is collector, scan, network, ad or all. */
    public function plain(Request $req, Response $res, array $a): Response
    {
        $tool = (string)$a['tool'];
        if ($tool !== 'all' && !isset(self::TOOLS[$tool])) throw new ApiException(404, 'not_found', 'Unknown download.');
        $files = $this->scripts($tool); $url = $this->apiUrl($req);
        if (isset($files['collector.config.json'])) $files['collector.config.json'] = $this->collectorConfig($files['collector.config.json'], $url, 'CHANGE-ME-enrollment-key');
        Audit::log($this->actor($req), 'download_scripts', $tool, ['files' => count($files), 'keys' => false], $this->tid($req));
        if ($tool === 'ad') return $this->noStore($this->raw($res, $files['Export-AdComputers.ps1'], 'text/plain; charset=utf-8', 'Export-AdComputers.ps1'));
        $dir = $tool === 'all' ? 'SaipTools' : self::TOOLS[$tool]['dir'];
        $zip = []; foreach ($files as $n => $c) $zip["$dir/$n"] = $c;
        return $this->noStore($this->raw($res, Xlsx::zip($zip), 'application/zip', "$dir.zip"));
    }

    /** POST downloads/ready {tools: ["scan","network", ...] | "all"}: scripts plus this server's address and a new key for each tool that needs one. */
    public function ready(Request $req, Response $res): Response
    {
        $t = $this->tid($req); $b = $this->body($req); $actor = $this->actor($req);
        $allowed = $this->allowedKeyTools($req);
        $want = $b['tools'] ?? 'all';
        $tools = $want === 'all' ? $allowed : array_values(array_unique(array_filter((array)$want, 'is_string')));
        foreach ($tools as $x) {
            if (!isset(self::TOOLS[$x]) || self::TOOLS[$x]['key'] === null) throw new ApiException(422, 'validation_failed', 'Choose collector, scan or network.', ['tools' => 'invalid']);
            if (!in_array($x, $allowed, true)) throw new ApiException(403, 'forbidden', 'Your role may not create the key for ' . $x . '.');
        }
        if (!$tools) throw new ApiException(422, 'validation_failed', 'Nothing to prepare: your role may not create any of these keys.', ['tools' => 'empty']);

        $url = $this->apiUrl($req);
        $multi = count($tools) > 1;
        $files = []; $conn = ['apiUrl' => $url, 'siteUrl' => preg_replace('#/api/v1$#', '', $url), 'createdAt' => gmdate('c'), 'createdBy' => $actor]; $made = []; $rotated = false; $tokens = 0;
        $read = ['collector' => 'enrollmentKey (collector.config.json)', 'scan' => 'inventoryToken', 'network' => 'networkToken'];
        $keys = [];

        foreach ($tools as $x) {
            $kind = self::TOOLS[$x]['key'];
            if ($kind === 'enrollment') {
                $k = Secrets::decrypt(Db::val('SELECT enrollment_key_enc FROM tenants WHERE id = ?', [$t]) ?: null);
                if ($k === null || !hash_equals((string)Db::val('SELECT enrollment_key_hash FROM tenants WHERE id = ?', [$t]), hash('sha256', $k))) {
                    $k = Tenants::newEnrollmentKey();   // no usable stored copy: the one issued earlier can no longer be read, so a new one is created
                    Db::run('UPDATE tenants SET enrollment_key_hash = ?, enrollment_key_enc = ? WHERE id = ?', [hash('sha256', $k), Secrets::encrypt($k), $t]);
                    Audit::log($actor, 'enrollment_key_regenerated', null, ['via' => 'download'], $t);
                    $rotated = true;
                }
                $keys[$x] = $k;
            } else {
                $scope = $kind === 'network' ? 'network.discover' : 'inventory.upload';
                $tok = ($kind === 'network' ? 'saip_net_' : 'saip_inv_') . bin2hex(random_bytes(24));
                $name = mb_substr('Download ' . $x . ' ' . gmdate('Y-m-d H:i') . ' by ' . $actor, 0, 100);
                Db::run('INSERT INTO api_tokens (tenant_id, name, token_hash, scope, created_by) VALUES (?,?,?,?,?)', [$t, $name, hash('sha256', $tok), $scope, $actor]);
                Audit::log($actor, 'api_token_created', $name, ['scope' => $scope, 'via' => 'download'], $t);
                $keys[$x] = $tok; $tokens++;
            }
            $made[] = $x;
        }
        EventBus::reset();

        $scripts = $this->scripts($multi || in_array('collector', $tools, true) ? 'all' : $tools[0]);
        if (isset($keys['scan'])) $conn['inventoryToken'] = $keys['scan'];
        if (isset($keys['network'])) $conn['networkToken'] = $keys['network'];
        if (isset($keys['collector']) && isset($scripts['collector.config.json'])) $scripts['collector.config.json'] = $this->collectorConfig($scripts['collector.config.json'], $url, $keys['collector']);
        $dir = $multi ? 'SaipTools' : self::TOOLS[$tools[0]]['dir'];
        foreach ($scripts as $n => $c) $files["$dir/$n"] = $c;
        if (isset($keys['scan']) || isset($keys['network'])) $files["$dir/saip.connection.json"] = json_encode($conn, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $files["$dir/START-HERE.txt"] = $this->startHere($tools, $url, $rotated, isset($scripts['Export-AdComputers.ps1']));

        Audit::log($actor, 'download_ready_bundle', implode(', ', $made), ['tools' => $made, 'tokens_created' => $tokens, 'enrollment_key_replaced' => $rotated], $t);
        return $this->noStore($this->raw($res, Xlsx::zip($files), 'application/zip', "$dir-ready.zip"));
    }

    private function startHere(array $tools, string $url, bool $rotated, bool $withAd): string
    {
        $o = "Argus ready-to-connect download\r\n==============================\r\n\r\n"
           . "This folder contains a key for $url. Treat it like a password: keep it on the device or admin PC that needs it, do not email it or commit it to a repository,\r\n"
           . "and delete the folder when you are done. If it is ever lost, revoke the key (see the end of this file).\r\n\r\n";
        if (in_array('collector', $tools, true)) $o .= "COLLECTOR (workstations)\r\n  Copy this folder to the workstation, open PowerShell as Administrator in it and run:\r\n    Set-ExecutionPolicy -Scope Process Bypass -Force\r\n    .\\Install-Collector.ps1\r\n  The server address and enrollment key are already in collector.config.json.\r\n\r\n";
        if (in_array('scan', $tools, true)) $o .= "SCAN-INVENTORY (one device)\r\n  Run:  .\\Scan-Inventory.ps1\r\n  It reads saip.connection.json next to it, so no -ServerUrl or -Token is needed. Add -DryRun first to see what would be sent.\r\n\r\n";
        if (in_array('network', $tools, true)) $o .= "DISCOVER-NETWORK (run from ONE host)\r\n  Run:  .\\Discover-Network.ps1 -DryRun    then    .\\Discover-Network.ps1\r\n  Ranges must be approved first under Network Discovery in the console.\r\n\r\n";
        if ($withAd) $o .= "ACTIVE DIRECTORY EXPORT (no key needed)\r\n  Run:  .\\Export-AdComputers.ps1   then upload the CSV under Import Assets.\r\n\r\n";
        if ($rotated) $o .= "NOTE: this company had no stored enrollment key, so a new one was created for this download. An enrollment key copied earlier no longer works (collectors that are already installed are not affected).\r\n\r\n";
        $o .= "REVOKE: console > SIEM & Webhooks > API tokens (tokens named \"Download ...\"). The enrollment key is replaced under Collectors & Monitoring > New enrollment key.\r\n";
        return $o;
    }
}
