<#
.SYNOPSIS
  Argus network discovery agent. Run from ONE designated host. Finds devices that have no collector and reports them as Discovered assets.

.DESCRIPTION
  Pulls the address ranges an administrator approved in the console (Assets > Network discovery), looks for live hosts in those ranges only, and
  uploads what it found: address, MAC address, DNS name, a short list of open TCP ports and, for HTTPS ports, the public certificate details.
  It never logs in anywhere, never sends passwords or payloads, never reads banners and never touches an address outside an approved range.
  Workstation collectors do not scan the network; only this script does, and only where it was authorised.

  Probes:  ICMP echo (ping), the local neighbour (ARP) table, reverse DNS, a TCP connect to a short port list, and the TLS certificate on 443 and 8443.
  Rate:    at most the rate approved for each range (default 20 probes per second); -RatePerSecond can only lower it.

.PARAMETER ServerUrl   Console address, for example https://saip.example.com/saip (no trailing slash).
.PARAMETER Token       A network discovery token created in Integrations > API tokens. Or set SAIP_NET_TOKEN.
.PARAMETER ScopeId     Scan only this approved range (default: every enabled range).
.PARAMETER DryRun      Show which ranges would be scanned and how many addresses. Probes nothing, uploads nothing.
.PARAMETER Ports       TCP ports to test on live hosts. Default: 22,80,135,139,443,445,3389,8080,8443,1433,3306,5432
.PARAMETER SkipPorts   Do not test TCP ports.
.PARAMETER SkipTls     Do not read TLS certificates.
.PARAMETER TimeoutMs   Per-probe timeout (default 800).
.PARAMETER RatePerSecond  Lower the approved probe rate (never raises it).
.EXAMPLE
  .\Discover-Network.ps1 -ServerUrl https://saip.example.com/saip -Token saip_net_... -DryRun
.NOTES
  Exit codes: 0 done, 1 some ranges failed, 2 could not start (bad arguments, no access, nothing approved).
#>
param(
    [string]$ServerUrl,
    [string]$Token = $env:SAIP_NET_TOKEN,
    [int]$ScopeId = 0,
    [switch]$DryRun,
    [int[]]$Ports = @(22, 80, 135, 139, 443, 445, 3389, 8080, 8443, 1433, 3306, 5432),
    [switch]$SkipPorts,
    [switch]$SkipTls,
    [int]$TimeoutMs = 800,
    [int]$RatePerSecond = 0,
    [string]$LogDir = (Join-Path $env:LOCALAPPDATA 'SaipScan\logs')
)
$ErrorActionPreference = 'Stop'
$VerbosePreference = 'SilentlyContinue'
# A ready-to-connect download carries saip.connection.json next to this script (site address and a network-discovery token), so nothing has to be typed.
$conn = Join-Path $PSScriptRoot 'saip.connection.json'
if ((-not $ServerUrl -or -not $Token) -and (Test-Path -LiteralPath $conn)) {
    try { $c = Get-Content -LiteralPath $conn -Raw | ConvertFrom-Json; if (-not $ServerUrl) { $ServerUrl = [string]$c.siteUrl }; if (-not $Token) { $Token = [string]$c.networkToken } } catch { Write-Warning 'saip.connection.json could not be read; give -ServerUrl and -Token.' }
}
if (-not $ServerUrl -or -not $Token) { Write-Error 'Give -ServerUrl and -Token (or set SAIP_NET_TOKEN).'; exit 2 }
$ServerUrl = $ServerUrl.TrimEnd('/')

$logFile = $null
try { New-Item -ItemType Directory -Force -Path $LogDir | Out-Null; $logFile = Join-Path $LogDir ('discover-{0:yyyyMMdd-HHmmss}.log' -f (Get-Date)) } catch { }
function Say([string]$t) {
    Write-Host $t
    if ($logFile) { try { Add-Content -LiteralPath $logFile -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $t) } catch { } }
}

function ConvertTo-Uint([string]$ip) { $b = ([System.Net.IPAddress]::Parse($ip)).GetAddressBytes(); return ([uint32]$b[0] * 16777216) + ([uint32]$b[1] * 65536) + ([uint32]$b[2] * 256) + [uint32]$b[3] }
function ConvertFrom-Uint([uint32]$n) { return '{0}.{1}.{2}.{3}' -f ([math]::Floor($n / 16777216) % 256), ([math]::Floor($n / 65536) % 256), ([math]::Floor($n / 256) % 256), ($n % 256) }

# Same rule as the server: private ranges only, /20 to /30, written as the network address.
function Get-ScopeAddresses([string]$cidr) {
    if ($cidr -notmatch '^(\d{1,3}(\.\d{1,3}){3})/(\d{1,2})$') { return $null }
    $bits = [int]$Matches[3]; if ($bits -lt 20 -or $bits -gt 30) { return $null }
    try { $base = ConvertTo-Uint $Matches[1] } catch { return $null }
    $size = [math]::Pow(2, 32 - $bits); if (($base % $size) -ne 0) { return $null }
    $last = $base + $size - 1
    $ok = ($base -ge 167772160 -and $last -le 184549375) -or ($base -ge 2886729728 -and $last -le 2887778303) -or ($base -ge 3232235520 -and $last -le 3232301055) -or ($base -ge 1681915904 -and $last -le 1686110207)
    if (-not $ok) { return $null }
    $list = New-Object System.Collections.Generic.List[string]
    for ($n = $base + 1; $n -lt $last; $n++) { $list.Add((ConvertFrom-Uint ([uint32]$n))) }   # skip network and broadcast addresses
    return , $list
}

function Invoke-Api([string]$method, [string]$path, $body) {
    $h = @{ Authorization = "Bearer $Token"; Accept = 'application/json' }
    if ($method -eq 'GET') { return Invoke-RestMethod -Method Get -Uri "$ServerUrl/api/v1/$path" -Headers $h -TimeoutSec 60 }
    $json = $body | ConvertTo-Json -Depth 6 -Compress
    return Invoke-RestMethod -Method Post -Uri "$ServerUrl/api/v1/$path" -Headers $h -ContentType 'application/json; charset=utf-8' -Body ([Text.Encoding]::UTF8.GetBytes($json)) -TimeoutSec 120
}

function Get-NeighbourMacs {
    $m = @{}
    try { foreach ($n in (Get-NetNeighbor -AddressFamily IPv4 -ErrorAction Stop)) { if ($n.LinkLayerAddress -and $n.LinkLayerAddress -notmatch '^(00-00-00-00-00-00|FF-FF-FF-FF-FF-FF)$' -and $n.State -notin 'Unreachable', 'Incomplete') { $m[[string]$n.IPAddress] = ([string]$n.LinkLayerAddress -replace '-', ':').ToLower() } } }
    catch { foreach ($l in (arp -a)) { if ($l -match '^\s*(\d+\.\d+\.\d+\.\d+)\s+([0-9a-f]{2}(-[0-9a-f]{2}){5})\s+dynamic') { $m[$Matches[1]] = ($Matches[2] -replace '-', ':').ToLower() } } }
    return $m
}

function Test-TcpPort([string]$ip, [int]$port, [int]$timeout) {
    $c = New-Object System.Net.Sockets.TcpClient
    try { $t = $c.ConnectAsync($ip, $port); return ($t.Wait($timeout) -and $c.Connected) } catch { return $false } finally { $c.Close() }
}

function Get-TlsCertificate([string]$ip, [int]$port, [int]$timeout) {
    # Public certificate details only. The certificate is not validated and no data is sent beyond the handshake.
    $c = New-Object System.Net.Sockets.TcpClient
    try {
        $t = $c.ConnectAsync($ip, $port); if (-not ($t.Wait($timeout) -and $c.Connected)) { return $null }
        $ssl = New-Object System.Net.Security.SslStream($c.GetStream(), $false, ([System.Net.Security.RemoteCertificateValidationCallback] { $true }))
        $ssl.ReadTimeout = $timeout; $ssl.WriteTimeout = $timeout
        $ssl.AuthenticateAsClient($ip)
        $x = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2($ssl.RemoteCertificate)
        return @{ port = $port; subject = [string]$x.Subject; issuer = [string]$x.Issuer; not_after = $x.NotAfter.ToString('yyyy-MM-dd') }
    } catch { return $null } finally { $c.Close() }
}

# ---- 1. approved ranges ----
try { $sc = Invoke-Api 'GET' 'network/scopes' $null } catch { Say "Could not read the approved ranges: $($_.Exception.Message)"; exit 2 }
$scopes = @($sc.data | Where-Object { $ScopeId -eq 0 -or [int]$_.id -eq $ScopeId })
if (-not $scopes.Count) { Say 'No approved range to scan. Approve one in the console (Assets > Network discovery) first.'; exit 2 }
Say ("{0} approved range(s): {1}" -f $scopes.Count, (($scopes | ForEach-Object { $_.cidr }) -join ', '))

$failed = 0
foreach ($s in $scopes) {
    $addrs = Get-ScopeAddresses ([string]$s.cidr)
    if (-not $addrs) { Say "Range $($s.cidr) is not an acceptable private range; skipped."; $failed++; continue }
    $rate = [int]$s.rate_per_sec; if ($RatePerSecond -gt 0 -and $RatePerSecond -lt $rate) { $rate = $RatePerSecond }
    if ($rate -lt 1) { $rate = 1 }
    if ($DryRun) { Say ("[dry run] {0} '{1}': {2} addresses, up to {3} probes/second, about {4} s for the ping sweep. Nothing probed." -f $s.cidr, $s.name, $addrs.Count, $rate, [math]::Ceiling($addrs.Count / $rate)); continue }

    Say ("Range {0} ({1} addresses, {2} probes/second)" -f $s.cidr, $addrs.Count, $rate)
    $sw = [Diagnostics.Stopwatch]::StartNew(); $alive = @{}
    # 2. ping sweep in batches: one batch per second keeps to the approved rate
    for ($i = 0; $i -lt $addrs.Count; $i += $rate) {
        $tick = [Diagnostics.Stopwatch]::StartNew()
        $batch = $addrs.GetRange($i, [math]::Min($rate, $addrs.Count - $i)); $jobs = @()
        foreach ($ip in $batch) { $p = New-Object System.Net.NetworkInformation.Ping; $jobs += , @($ip, $p, $p.SendPingAsync($ip, $TimeoutMs)) }
        foreach ($j in $jobs) { try { if ($j[2].Wait($TimeoutMs + 500) -and $j[2].Result.Status -eq 'Success') { $alive[$j[0]] = $true } } catch { }; $j[1].Dispose() }
        $left = 1000 - [int]$tick.ElapsedMilliseconds; if ($left -gt 0) { Start-Sleep -Milliseconds $left }
    }
    $macs = Get-NeighbourMacs
    foreach ($ip in $addrs) { if ($macs.ContainsKey($ip)) { $alive[$ip] = $true } }   # hosts that block ping but answered ARP
    Say ("  {0} live host(s) after {1:N0} s" -f $alive.Count, $sw.Elapsed.TotalSeconds)

    # 3. details for live hosts only
    $hosts = New-Object System.Collections.ArrayList; $probes = 0
    foreach ($ip in ($alive.Keys | Sort-Object { ConvertTo-Uint $_ })) {
        $h = @{ ip = $ip }
        if ($macs.ContainsKey($ip)) { $h.mac = $macs[$ip] }
        try { $h.hostname = ([System.Net.Dns]::GetHostEntry($ip)).HostName } catch { }
        if (-not $SkipPorts) {
            $open = @()
            foreach ($p in $Ports) {
                if (Test-TcpPort $ip $p $TimeoutMs) { $open += @{ port = $p; protocol = 'TCP' } }
                $probes++; if ($probes % $rate -eq 0) { Start-Sleep -Seconds 1 }
            }
            $h.ports = $open
            if (-not $SkipTls) { $certs = @(); foreach ($o in $open) { if ($o.port -in 443, 8443) { $c = Get-TlsCertificate $ip $o.port $TimeoutMs; if ($c) { $certs += $c } } }; if ($certs.Count) { $h.tls = $certs } }
        }
        [void]$hosts.Add($h)
    }

    # 4. upload in batches of 100
    $sent = @{ received = 0; matched = 0; created = 0; outside_scope = 0 }
    try {
        for ($i = 0; $i -lt $hosts.Count; $i += 100) {
            $chunk = @($hosts.GetRange($i, [math]::Min(100, $hosts.Count - $i)))
            $r = Invoke-Api 'POST' 'network/results' @{ scope_id = [int]$s.id; hosts = $chunk }
            foreach ($k in 'received', 'matched', 'created', 'outside_scope') { $sent[$k] += [int]$r.$k }
        }
        Say ("  uploaded: {0} host(s), {1} matched a known device, {2} new Discovered, {3} rejected as outside the range" -f $sent.received, $sent.matched, $sent.created, $sent.outside_scope)
    } catch { Say "  upload failed: $($_.Exception.Message)"; $failed++ }
}
if ($DryRun) { Say 'Dry run: nothing was probed or uploaded.' }
exit $(if ($failed) { 1 } else { 0 })
