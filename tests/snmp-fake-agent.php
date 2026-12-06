<?php
declare(strict_types=1);
/** Test helper: a tiny SNMP v2c agent on 127.0.0.1:<port> that answers GET for a fixed set of values and only for the community "zt-community". Started and stopped by tests/run.php. */
require __DIR__ . '/../vendor/autoload.php';

use Saip\Snmp;

$port = (int)($argv[1] ?? 16161);
$data = ['1.3.6.1.2.1.1.1.0' => [4, 'Cisco IOS Software, Catalyst L3 Switch'], '1.3.6.1.2.1.1.2.0' => [6, '1.3.6.1.4.1.9.1.516'], '1.3.6.1.2.1.1.3.0' => [0x43, 8640000 * 3],
    '1.3.6.1.2.1.1.5.0' => [4, 'zt-sw1.example.test'], '1.3.6.1.2.1.1.6.0' => [4, 'Rack 4'], '1.3.6.1.2.1.2.1.0' => [2, 52], '1.3.6.1.2.1.47.1.1.1.1.11.1' => [4, 'FOC1234ABCD']];
$sock = stream_socket_server("udp://127.0.0.1:$port", $en, $es, STREAM_SERVER_BIND);
if (!$sock) { fwrite(STDERR, "bind failed: $es\n"); exit(1); }
$len = fn (int $n) => $n < 128 ? chr($n) : "\x81" . chr($n);
$tlv = fn (int $tag, string $v) => chr($tag) . $len(strlen($v)) . $v;
$num = function (int $n) { $b = ''; do { $b = chr($n & 255) . $b; $n >>= 8; } while ($n > 0); return (ord($b[0]) & 0x80) ? "\x00" . $b : $b; };
$start = time();
while (time() - $start < 120) {
    $r = [$sock]; $w = $e = null;
    if (!stream_select($r, $w, $e, 1)) continue;
    $pkt = stream_socket_recvfrom($sock, 65535, 0, $peer);
    $req = Snmp::parse($pkt);
    if (!$req || $req['community'] !== 'zt-community') continue;      // wrong community: silence, like a real agent
    $vb = '';
    foreach (array_keys($req['values']) as $oid) {
        $val = !isset($data[$oid]) ? "\x80\x00" : match ($data[$oid][0]) { 4 => $tlv(4, $data[$oid][1]), 6 => substr(Snmp::oid($data[$oid][1]), 0), default => $tlv($data[$oid][0], $num($data[$oid][1])) };
        $vb .= $tlv(0x30, Snmp::oid($oid) . $val);
    }
    $resp = $tlv(0x30, $tlv(2, "\x01") . $tlv(4, $req['community']) . $tlv(0xA2, $tlv(2, $num($req['id'])) . $tlv(2, "\x00") . $tlv(2, "\x00") . $tlv(0x30, $vb)));
    stream_socket_sendto($sock, $resp, 0, $peer);
}
