<?php
declare(strict_types=1);
/**
 * Test helper: a fake vSphere Automation REST API, run with "php -S 127.0.0.1:<port> tests/vcenter-fake.php" by tests/run.php.
 * Login: user "zt-svc", password "zt-pass-1". Env VCFAKE_STATE names a file; when it holds "drop", VM vm-101 is gone. Env VCFAKE_LOG receives one line per request.
 */
$m = $_SERVER['REQUEST_METHOD']; $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); $q = $_GET;
if ($log = getenv('VCFAKE_LOG')) file_put_contents($log, "$m $path" . ($q ? '?' . http_build_query($q) : '') . "\n", FILE_APPEND);
header('Content-Type: application/json');
$out = static function ($v, int $code = 200) { http_response_code($code); echo json_encode($v); exit; };
if ($path === '/api/session' && $m === 'POST') {
    if (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'zt-svc' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'zt-pass-1') $out(['error_type' => 'UNAUTHENTICATED'], 401);
    $out('zt-session-1', 201);
}
if (($_SERVER['HTTP_VMWARE_API_SESSION_ID'] ?? '') !== 'zt-session-1') $out(['error_type' => 'UNAUTHENTICATED'], 401);
if ($path === '/api/session' && $m === 'DELETE') $out(null, 204);
if ($m !== 'GET') $out(['error_type' => 'METHOD_NOT_ALLOWED'], 405);
$drop = ($f = getenv('VCFAKE_STATE')) && is_file($f) && trim((string)file_get_contents($f)) === 'drop';
$vms = ['vm-100' => ['ZT-WEB1', 'POWERED_ON', 4, 8192, ['00:50:56:AA:00:01'], 'WINDOWS_SERVER_2022_64', 'host-10', '10.9.0.21'],
        'vm-101' => ['ZT-DB1', 'POWERED_OFF', 8, 16384, ['00:50:56:AA:00:02'], 'RHEL_9_64', 'host-10', null],
        'vm-102' => ['ZT-APP1', 'POWERED_ON', 2, 4096, ['00:50:56:AA:00:03', '00:50:56:AA:00:13'], 'UBUNTU_64', 'host-11', '10.9.0.23'],
        'vm-103' => ['ZT-ORPHAN1', 'POWERED_ON', 1, 2048, ['00:50:56:AA:00:04'], 'OTHER_64', null, null]];
if ($drop) unset($vms['vm-101']);
if ($path === '/api/vcenter/host') $out([['host' => 'host-10', 'name' => 'zt-esx1.example.test', 'connection_state' => 'CONNECTED', 'power_state' => 'POWERED_ON'], ['host' => 'host-11', 'name' => 'zt-esx2.example.test', 'connection_state' => 'CONNECTED', 'power_state' => 'POWERED_ON']]);
if ($path === '/api/vcenter/vm') {
    $rows = [];
    foreach ($vms as $id => $v) { if (isset($q['hosts']) && $v[6] !== $q['hosts']) continue; $rows[] = ['vm' => $id, 'name' => $v[0], 'power_state' => $v[1], 'cpu_count' => $v[2], 'memory_size_MiB' => $v[3]]; }
    $out($rows);
}
if (preg_match('~^/api/vcenter/vm/(vm-\d+)(/guest/identity)?$~', $path, $x)) {
    $v = $vms[$x[1]] ?? null; if (!$v) $out(['error_type' => 'NOT_FOUND'], 404);
    if (!empty($x[2])) { if ($v[7] === null) $out(['error_type' => 'NOT_FOUND'], 404); $out(['ip_address' => $v[7], 'full_name' => ['default_message' => 'Guest ' . $v[0]]]); }
    $nics = []; foreach ($v[4] as $i => $mac) $nics[(string)(4000 + $i)] = ['mac_address' => $mac, 'label' => 'Network adapter ' . ($i + 1)];
    $out(['name' => $v[0], 'guest_OS' => $v[5], 'nics' => $nics]);
}
$out(['error_type' => 'NOT_FOUND'], 404);
