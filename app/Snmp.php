<?php
declare(strict_types=1);

namespace Saip;

/** A small read-only SNMP v2c client (GET only) over UDP, so discovery needs no extension. Never sets values, never walks. */
final class Snmp
{
    public const OIDS = [
        'descr' => '1.3.6.1.2.1.1.1.0', 'object_id' => '1.3.6.1.2.1.1.2.0', 'uptime' => '1.3.6.1.2.1.1.3.0', 'name' => '1.3.6.1.2.1.1.5.0', 'location' => '1.3.6.1.2.1.1.6.0',
        'if_count' => '1.3.6.1.2.1.2.1.0', 'serial' => '1.3.6.1.2.1.47.1.1.1.1.11.1', 'mfg' => '1.3.6.1.2.1.47.1.1.1.1.12.1', 'model' => '1.3.6.1.2.1.47.1.1.1.1.13.1',
    ];
    /** Enterprise numbers (the arc after 1.3.6.1.4.1) of common network, printer, power and storage vendors. */
    public const VENDORS = [9 => 'Cisco', 11 => 'HP', 232 => 'HPE', 674 => 'Dell', 2636 => 'Juniper', 14988 => 'MikroTik', 41112 => 'Ubiquiti', 25506 => 'H3C', 12356 => 'Fortinet', 25461 => 'Palo Alto',
        2435 => 'Brother', 1602 => 'Canon', 1248 => 'Epson', 367 => 'Ricoh', 253 => 'Xerox', 641 => 'Lexmark', 1347 => 'Kyocera', 318 => 'APC', 534 => 'Eaton', 6574 => 'Synology', 24681 => 'QNAP',
        14823 => 'Aruba', 11863 => 'TP-Link', 4526 => 'Netgear', 890 => 'Zyxel', 2021 => 'net-snmp', 8072 => 'net-snmp', 311 => 'Microsoft', 6876 => 'VMware'];

    // ---- BER ---------------------------------------------------------------------------------------------------------------------------------------------
    private static function len(int $n): string { return $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . chr($n >> 8) . chr($n & 255)); }
    private static function tlv(int $tag, string $v): string { return chr($tag) . self::len(strlen($v)) . $v; }
    private static function int(int $n): string
    {
        $b = ''; do { $b = chr($n & 255) . $b; $n >>= 8; } while ($n > 0);
        return self::tlv(0x02, (ord($b[0]) & 0x80) ? "\x00" . $b : $b);
    }
    public static function oid(string $o): string
    {
        $a = array_map('intval', explode('.', $o)); $b = chr(40 * $a[0] + $a[1]);
        foreach (array_slice($a, 2) as $n) { $s = chr($n & 127); $n >>= 7; while ($n > 0) { $s = chr(($n & 127) | 128) . $s; $n >>= 7; } $b .= $s; }
        return self::tlv(0x06, $b);
    }

    /** A GetRequest for the given OIDs. */
    public static function request(string $community, int $reqId, array $oids): string
    {
        $vb = ''; foreach ($oids as $o) $vb .= self::tlv(0x30, self::oid($o) . "\x05\x00");
        $pdu = self::tlv(0xA0, self::int($reqId) . self::int(0) . self::int(0) . self::tlv(0x30, $vb));
        return self::tlv(0x30, self::int(1) . self::tlv(0x04, $community) . $pdu);
    }

    /** @return array{0:int,1:int,2:int} tag, value offset, value length; the offset after the value is [1] + [2] */
    private static function read(string $d, int $p): array
    {
        if ($p + 2 > strlen($d)) throw new \RuntimeException('short');
        $tag = ord($d[$p]); $l = ord($d[$p + 1]); $p += 2;
        if ($l & 0x80) { $n = $l & 0x7F; if ($n < 1 || $n > 2 || $p + $n > strlen($d)) throw new \RuntimeException('len'); $l = 0; for ($i = 0; $i < $n; $i++) $l = ($l << 8) | ord($d[$p++]); }
        if ($p + $l > strlen($d)) throw new \RuntimeException('trunc');
        return [$tag, $p, $l];
    }

    private static function value(int $tag, string $v): mixed
    {
        switch ($tag) {
            case 0x02: $n = 0; $l = strlen($v); for ($i = 0; $i < $l; $i++) $n = ($n << 8) | ord($v[$i]); return $l && (ord($v[0]) & 0x80) && $l < 8 ? $n - (1 << (8 * $l)) : $n;
            case 0x41: case 0x42: case 0x43: case 0x46: $n = 0; for ($i = 0, $l = strlen($v); $i < $l; $i++) $n = ($n << 8) | ord($v[$i]); return $n;
            case 0x04: return $v;
            case 0x40: return strlen($v) === 4 ? implode('.', array_map('ord', str_split($v))) : null;
            case 0x06:
                if ($v === '') return null; $o = [intdiv(ord($v[0]), 40), ord($v[0]) % 40]; $n = 0;
                for ($i = 1, $l = strlen($v); $i < $l; $i++) { $c = ord($v[$i]); $n = ($n << 7) | ($c & 127); if (!($c & 128)) { $o[] = $n; $n = 0; } }
                return implode('.', $o);
            default: return null;   // null, noSuchObject, noSuchInstance, endOfMibView
        }
    }

    /** Parse a GetResponse (or a GetRequest, whose values are all null). @return array{id:int,error:int,community:string,values:array<string,mixed>}|null null when it is not a valid message */
    public static function parse(string $d): ?array
    {
        try {
            [$t, $p] = self::read($d, 0); if ($t !== 0x30) return null;
            [$t, $p, $l] = self::read($d, $p); if ($t !== 0x02) return null; $p += $l;            // version
            [$t, $p, $l] = self::read($d, $p); if ($t !== 0x04) return null; $comm = substr($d, $p, $l); $p += $l;   // community
            [$t, $p] = self::read($d, $p); if ($t !== 0xA2 && $t !== 0xA0) return null;          // GetResponse or GetRequest
            [$t, $q, $l] = self::read($d, $p); $id = self::value($t, substr($d, $q, $l)); $p = $q + $l;
            [$t, $q, $l] = self::read($d, $p); $err = (int)self::value($t, substr($d, $q, $l)); $p = $q + $l;
            [$t, $q, $l] = self::read($d, $p); $p = $q + $l;                                      // error index
            [$t, $p, $end] = self::read($d, $p); if ($t !== 0x30) return null; $end += $p; $vals = [];
            while ($p < $end) {
                [$t, $q, $l] = self::read($d, $p); $next = $q + $l; if ($t !== 0x30) return null;
                [$t, $a, $al] = self::read($d, $q); $name = self::value($t, substr($d, $a, $al));
                [$t, $b, $bl] = self::read($d, $a + $al); $vals[(string)$name] = self::value($t, substr($d, $b, $bl));
                $p = $next;
            }
            return ['id' => (int)$id, 'error' => $err, 'community' => $comm, 'values' => $vals];
        } catch (\Throwable) { return null; }
    }

    // ---- sweep -------------------------------------------------------------------------------------------------------------------------------------------
    /**
     * Ask every address the same GET and collect the answers. One socket, sent at a limited rate, one retry for silent addresses.
     * @param list<string> $ips @param array<string,string> $oids name => oid
     * @return array<string,array<string,mixed>> ip => name => value, only for addresses that answered
     */
    public static function sweep(array $ips, string $community, int $port = 161, array $oids = self::OIDS, int $perSec = 100, float $wait = 2.0): array
    {
        $sock = @stream_socket_server('udp://0.0.0.0:0', $en, $es, STREAM_SERVER_BIND);
        if (!$sock) throw new \RuntimeException('Cannot open a UDP socket: ' . $es);
        stream_set_blocking($sock, false);
        $byOid = array_flip($oids); $found = []; $pending = array_values(array_unique($ips)); $list = array_values($oids);
        for ($pass = 0; $pass < 2 && $pending; $pass++) {
            $ids = []; $sent = 0; $t0 = microtime(true);
            foreach ($pending as $i => $ip) {
                $id = $i + 1; $ids[$id] = $ip;
                @stream_socket_sendto($sock, self::request($community, $id, $list), 0, "$ip:$port");
                if (++$sent % max(1, $perSec) === 0) { self::drain($sock, $ids, $found, $byOid); $el = microtime(true) - $t0; if ($el < $sent / $perSec) usleep((int)((($sent / $perSec) - $el) * 1e6)); }
            }
            $until = microtime(true) + $wait;
            while (microtime(true) < $until) { self::drain($sock, $ids, $found, $byOid); if (count($found) >= count($ips)) break; usleep(20000); }
            $pending = array_values(array_filter($pending, static fn ($ip) => !isset($found[$ip])));
        }
        fclose($sock);
        return $found;
    }

    private static function drain($sock, array $ids, array &$found, array $byOid): void
    {
        while (($pkt = @stream_socket_recvfrom($sock, 65535, 0, $peer)) !== false && $pkt !== '') {
            $r = self::parse($pkt); $ip = explode(':', (string)$peer)[0];
            if (!$r || $r['error'] !== 0 || ($ids[$r['id']] ?? null) !== $ip) continue;   // answers from an address we did not ask are ignored
            $o = []; foreach ($r['values'] as $oid => $v) if (isset($byOid[$oid]) && $v !== null) $o[$byOid[$oid]] = $v;
            if ($o) $found[$ip] = $o;
        }
    }
}
