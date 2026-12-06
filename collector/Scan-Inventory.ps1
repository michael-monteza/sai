<#
.SYNOPSIS
  Standalone device scan for devices that do NOT run the Argus collector (and for one-off checks on ones that do).
.DESCRIPTION
  Uses the same scan module as the collector (SaipScan.ps1, keep the two files together). Choose what to scan with -Scan:
    Quick     identity, hardware, installed software and updates
    Security  security posture (BitLocker, antivirus, firewall), services, certificates, listening ports
    Full      everything above plus network adapters and active connections   (default)
    or a list, e.g.  -Scan Hardware,Software   -Scan Quick,Services   -Scan certificates
  Categories: identity (always), hardware, software, security, network, services, certificates, ports, connections.
  -SampleMinutes N  samples established connections every 30 seconds for N minutes (default: one look), for dependency mapping.
  No Windows user names, private keys or passwords are collected. A check that cannot run (for example BitLocker when not elevated)
  is reported as skipped with a reason; that is not a failure.
  Either uploads the result with an "Upload hardware & software scans only" token (created on the SIEM & Webhooks page),
  or saves it to a .json file that you upload in the console (Assets & Workstations > Upload scan file).
  The scan attaches to an existing asset by serial number, machine GUID or host name; it never creates a device.
  Add -Verbose for a progress bar, one line per category and a summary table. Without it you get a single summary line.
  Each run writes a log (no tokens, no account names) to -LogDir, kept for 30 days.
  Exit code: 0 complete, 1 partial (some category failed), 2 failed or not uploaded.
.PARAMETER DryRun
  Runs the scan, shows what would be sent (categories, item counts, size) and uploads or saves nothing.
.EXAMPLE
  .\Scan-Inventory.ps1 -ServerUrl https://saip.example.com/api/v1 -Token saip_inv_xxxxxxxx
  .\Scan-Inventory.ps1 -Scan Security -Verbose -OutFile "$env:COMPUTERNAME.json"   # offline: upload the file in the console later
  .\Scan-Inventory.ps1 -Scan Full -DryRun -Verbose                                   # see what a full scan would send
#>
[CmdletBinding()]
param(
    [string]$ServerUrl,
    [string]$Token = $env:SAIP_INV_TOKEN,
    [string]$OutFile,
    [string]$Scan = 'Full',
    [switch]$IncludeLocalAdmins,
    [switch]$IncludeAccounts,
    [switch]$IncludeRoles,
    [switch]$SkipPorts,
    [switch]$DryRun,
    [double]$SampleMinutes = 0,
    [string]$LogDir = (Join-Path $env:LOCALAPPDATA 'SaipScan\logs')
)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'SaipScan.ps1')
# A ready-to-connect download carries saip.connection.json next to this script (server address and an upload token), so nothing has to be typed.
$conn = Join-Path $PSScriptRoot 'saip.connection.json'
if (-not ($ServerUrl -and $Token) -and (Test-Path -LiteralPath $conn)) {
    try { $c = Get-Content -LiteralPath $conn -Raw | ConvertFrom-Json; if (-not $ServerUrl) { $ServerUrl = [string]$c.apiUrl }; if (-not $Token) { $Token = [string]$c.inventoryToken } } catch { Write-Warning 'saip.connection.json could not be read; give -ServerUrl and -Token.' }
}
if (-not $DryRun -and -not $OutFile -and -not ($ServerUrl -and $Token)) {
    Write-Error 'Give -ServerUrl and -Token (or set SAIP_INV_TOKEN), or give -OutFile to save the scan to a file, or use -DryRun to just look.'; exit 2
}
try { $cats = @(Resolve-SaipScanCategories $Scan) } catch { Write-Error $_.Exception.Message; exit 2 }
if ($IncludeRoles -and $cats -notcontains 'roles') { $cats += 'roles' }   # opt-in: Windows features, IIS sites, share names, DHCP scopes and DNS zones; stored only if the company allows it
if ($IncludeAccounts -and $cats -notcontains 'accounts') { $cats += 'accounts' }   # opt-in: local account names go to the server only when asked, and only stored if the company allows it
if ($SkipPorts) { $cats = @($cats | Where-Object { $_ -ne 'ports' }) }

# Log file: one per run, old ones removed after 30 days. Lines hold categories, counts and reasons only.
$logFile = $null
try {
    New-Item -ItemType Directory -Force -Path $LogDir | Out-Null
    Get-ChildItem -LiteralPath $LogDir -Filter 'scan-*.log' -ErrorAction SilentlyContinue | Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-30) } | Remove-Item -Force -ErrorAction SilentlyContinue
    $logFile = Join-Path $LogDir ('scan-{0:yyyyMMdd-HHmmss}.log' -f (Get-Date))
} catch { }
$verbose = $VerbosePreference -eq 'Continue'
$VerbosePreference = 'SilentlyContinue'   # -Verbose is about our own progress lines; keep the engine's module-loading chatter out of them
$line = {
    param($t)
    if ($logFile) { try { Add-Content -LiteralPath $logFile -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $t) } catch { } }
    if ($verbose) { Write-Host $t }
}

$res = Invoke-SaipScan -Categories $cats -Preset $Scan -Agent 'standalone' -Options @{ IncludeLocalAdmins = [bool]$IncludeLocalAdmins; SampleMinutes = $SampleMinutes } -Line $line -Progress:($verbose -and [Environment]::UserInteractive)
$json = $res.Snapshot | ConvertTo-Json -Depth 6 -Compress
$summary = Write-SaipScanSummary $res $json
if ($verbose -or $DryRun) { $summary | ForEach-Object { Write-Host $_ } }
if ($logFile) { try { Add-Content -LiteralPath $logFile -Value ($summary -join "`n") } catch { } }
$code = switch ($res.Status) { 'complete' { 0 } 'partial' { 1 } default { 2 } }

if ($DryRun) { Write-Host 'Dry run: nothing was uploaded or saved.'; exit $code }
if (-not $verbose) {
    $c = $res.Report.categories
    Write-Host ("{0}: {1}. {2} category(ies), {3} failed, {4} skipped.{5}" -f $env:COMPUTERNAME, $res.Status, $c.Count, @($c | Where-Object { $_.status -eq 'failed' }).Count, @($c | Where-Object { $_.status -eq 'skipped' }).Count,
        $(if (@($c | Where-Object { $_.reason }).Count) { ' Run with -Verbose for details.' } else { '' }))
}
if ($res.Status -eq 'failed') { Write-Error 'Every category failed; nothing was sent.'; exit 2 }
if ($OutFile) {
    [IO.File]::WriteAllText($OutFile, $json, (New-Object Text.UTF8Encoding $false))   # no byte-order mark
    Write-Host "Saved to $OutFile. Upload it in the console: Assets & Workstations > Upload scan file."
}
if ($ServerUrl -and $Token) {
    try {
        & $line ("Uploading {0:N0} KB" -f ([Text.Encoding]::UTF8.GetByteCount($json) / 1KB))
        $r = Invoke-RestMethod -Uri ($ServerUrl.TrimEnd('/') + '/inventory/upload') -Method Post -TimeoutSec 60 -UseBasicParsing `
            -Headers @{ Authorization = "Bearer $Token" } -ContentType 'application/json' -Body ([Text.Encoding]::UTF8.GetBytes($json))
        Write-Host ("Uploaded. Matched by {0}; software={1} patches={2}." -f $r.matched_by, $r.software, $r.patches)
        & $line ("Server accepted the scan (matched by {0})" -f $r.matched_by)
    } catch {
        $code2 = 0; if ($_.Exception.Response) { $code2 = [int]$_.Exception.Response.StatusCode }
        $msg = switch ($code2) { 401 { 'Token refused (wrong, revoked, or not an inventory-upload token).' } 404 { 'No asset matches this device (serial number, machine GUID or host name). Add or import the asset first.' } 413 { 'The scan is too large for the server.' } 429 { 'Too many uploads; try again later.' } default { 'Server not reachable or returned an error.' } }
        & $line ("Upload failed (HTTP {0}): {1}" -f $code2, $msg)
        Write-Error "Upload failed (HTTP $code2): $msg"; exit 2
    }
}
exit $code
