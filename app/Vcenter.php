<?php
declare(strict_types=1);

namespace Saip;

/**
 * Read-only client for the vSphere Automation REST API (vCenter 7.0 and later, /api/...).
 * Only GET requests are made after the login. The address must be https on a private network; the resolved address is pinned for the whole run.
 * $testMode exists only for the test suite's fake server (plain http on loopback).
 */
final class Vcenter
{
    public static bool $testMode = false;
    private const MAX_BODY = 8_000_000;
    private const MAX_VMS = 2000;
    private const MAX_SECONDS = 100;      // a whole import gives up after this long, so a slow vCenter cannot hold a request or job for hours
    private static float $deadline = 0.0;

    /** Checks the address and returns [scheme, host, port, ip]. */
    public static function validateUrl(string $url): array
    {
        $p = parse_url(trim($url));
        if (!$p || empty($p['host']) || empty($p['scheme'])) throw new \InvalidArgumentException('Enter the vCenter address, for example https://vcenter.corp.local.');
        if (isset($p['user']) || isset($p['pass']) || (!empty($p['path']) && $p['path'] !== '/') || isset($p['query']) || isset($p['fragment'])) throw new \InvalidArgumentException('Enter only the address of the vCenter, without a path, query or credentials.');
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'https' && !(self::$testMode && $scheme === 'http')) throw new \InvalidArgumentException('The vCenter address must start with https://.');
        $host = $p['host']; $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) throw new \InvalidArgumentException('Invalid port.');
        $ip = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $host : gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ($ip === $host && !filter_var($host, FILTER_VALIDATE_IP))) throw new \InvalidArgumentException('The vCenter name does not resolve to an IPv4 address.');
        if (!self::isPrivate($ip) && !(self::$testMode && str_starts_with($ip, '127.'))) throw new \InvalidArgumentException('The vCenter must be on a private network address (10.x, 172.16-31.x, 192.168.x or 100.64-127.x).');
        return [$scheme, $host, $port, $ip];
    }

    private static function isPrivate(string $ip): bool
    {
        $n = ip2long($ip); if ($n === false) return false;
        foreach ([[0x0A000000, 0x0AFFFFFF], [0xAC100000, 0xAC1FFFFF], [0xC0A80000, 0xC0A8FFFF], [0x64400000, 0x647FFFFF]] as [$a, $b]) if ($n >= $a && $n <= $b) return true;
        return false;
    }

    /** @return array{hosts:list<array>,vms:list<array>} */
    public static function fetch(array $target): array
    {
        [$scheme, $host, $port, $ip] = self::validateUrl((string)$target['url']); self::$deadline = microtime(true) + self::MAX_SECONDS;
        $c = ['base' => "$scheme://$host:$port", 'resolve' => ["$host:$port:$ip"], 'verify' => (bool)$target['verify_tls']];
        $pw = \Saip\Security\Secrets::decrypt((string)$target['password_enc']);
        $sid = self::req($c, 'POST', '/api/session', ['Authorization: Basic ' . base64_encode($target['username'] . ':' . $pw)]);
        if (!is_string($sid) || $sid === '') throw new \RuntimeException('vCenter did not return a session.');
        $h = ['vmware-api-session-id: ' . $sid];
        try {
            $hosts = []; $hostOf = [];
            foreach ((array)self::req($c, 'GET', '/api/vcenter/host', $h) as $r) {
                if (!is_array($r) || !isset($r['host'])) continue;
                $hosts[] = ['moid' => (string)$r['host'], 'name' => (string)($r['name'] ?? $r['host']), 'power_state' => $r['power_state'] ?? ($r['connection_state'] ?? null)];
            }
            foreach ($hosts as $hh) foreach ((array)self::req($c, 'GET', '/api/vcenter/vm?hosts=' . rawurlencode($hh['moid']), $h) as $v) if (is_array($v) && isset($v['vm'])) $hostOf[(string)$v['vm']] = $hh['moid'];
            $vms = [];
            foreach (array_slice((array)self::req($c, 'GET', '/api/vcenter/vm', $h), 0, self::MAX_VMS) as $v) {
                if (!is_array($v) || !isset($v['vm'])) continue;
                $moid = (string)$v['vm']; $macs = []; $os = null; $addr = null;
                try {
                    $d = self::req($c, 'GET', '/api/vcenter/vm/' . rawurlencode($moid), $h);
                    foreach ((array)($d['nics'] ?? []) as $n) if (is_array($n) && !empty($n['mac_address'])) $macs[] = (string)$n['mac_address'];
                    $os = isset($d['guest_OS']) ? (string)$d['guest_OS'] : null;
                } catch (\RuntimeException $e) { /* detail unavailable for this VM: keep the list data */ }
                try {
                    $g = self::req($c, 'GET', '/api/vcenter/vm/' . rawurlencode($moid) . '/guest/identity', $h);      // needs VMware Tools running
                    $addr = isset($g['ip_address']) ? (string)$g['ip_address'] : null;
                    if (!empty($g['full_name']['default_message'])) $os = (string)$g['full_name']['default_message'];
                } catch (\RuntimeException $e) { /* tools not running */ }
                $vms[] = ['moid' => $moid, 'name' => (string)($v['name'] ?? $moid), 'power_state' => $v['power_state'] ?? null, 'cpu' => isset($v['cpu_count']) ? (int)$v['cpu_count'] : null,
                          'memory_mb' => isset($v['memory_size_MiB']) ? (int)$v['memory_size_MiB'] : null, 'os' => $os, 'ip' => $addr, 'macs' => $macs, 'host_moid' => $hostOf[$moid] ?? null];
            }
        } finally {
            try { self::req($c, 'DELETE', '/api/session', $h); } catch (\Throwable $e) { /* best effort */ }
        }
        return ['hosts' => $hosts, 'vms' => $vms];
    }

    /** One request; returns the decoded JSON. Redirects are never followed. */
    private static function req(array $c, string $method, string $path, array $headers)
    {
        if ($method !== 'DELETE' && microtime(true) > self::$deadline) throw new \RuntimeException('The import took too long and was stopped. Try again, or ask for a smaller vCenter scope.');
        $ch = curl_init($c['base'] . $path); $body = '';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers), CURLOPT_RESOLVE => $c['resolve'],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30, CURLOPT_SSL_VERIFYPEER => $c['verify'], CURLOPT_SSL_VERIFYHOST => $c['verify'] ? 2 : 0,
            CURLOPT_PROTOCOLS => self::$testMode ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($ch, $d) use (&$body) { $body .= $d; return strlen($body) > self::MAX_BODY ? 0 : strlen($d); },
        ]);
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch); curl_close($ch);
        if ($ok === false) throw new \RuntimeException('Could not reach the vCenter: ' . ($err !== '' ? $err : 'no answer'));
        if ($code === 401 || $code === 403) throw new \RuntimeException($path === '/api/session' ? 'The vCenter refused the user name or password.' : 'The vCenter account is not allowed to read this.');
        if ($code < 200 || $code >= 300) throw new \RuntimeException("The vCenter answered HTTP $code for $path.");
        if ($method === 'DELETE' || $body === '') return null;
        $j = json_decode($body, true);
        if ($j === null && trim($body) !== 'null') throw new \RuntimeException('The vCenter answer was not JSON. This needs vCenter 7.0 or later.');
        return $j;
    }
}
