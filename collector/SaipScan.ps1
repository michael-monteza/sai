# Argus shared scan module (collector 2.3.0). Dot-sourced by Collect-AiUsage.ps1 (daily, headless) and Scan-Inventory.ps1 (one-off), so a scan is written once.
#
# Categories:  identity (always)  hardware  software  security  network  services  certificates  ports
# Presets:     Quick    = identity, hardware, software
#              Security = identity, security, services, certificates, ports
#              Full     = every category above except accounts and roles (accounts and roles are opt-in: add them by name, -IncludeAccounts, or collectAccounts in the collector config)
#              Custom   = a comma or plus separated list of presets and/or categories, for example "Quick,Services" or "hardware+software"
# Never collected: Windows user names, private keys, passwords, file contents, browsing data.
# A category that cannot run (for example BitLocker without administrator rights) is reported as skipped with a reason; that is not a failure.

$script:SaipScanVersion = '2.3.0'
$script:SaipAllCategories = @('identity', 'hardware', 'software', 'security', 'network', 'services', 'certificates', 'ports', 'connections', 'accounts', 'roles')
$script:SaipPresets = @{
    quick    = @('identity', 'hardware', 'software')
    security = @('identity', 'security', 'services', 'certificates', 'ports')
    full     = @('identity', 'hardware', 'software', 'security', 'network', 'services', 'certificates', 'ports', 'connections')
}
# Row caps keep one slow or huge category from producing a giant upload.
$script:SaipCaps = @{ software = 3000; patches = 1500; services = 1500; certificates = 500; ports = 300; connections = 500; accounts = 200; roles = 600 }

function Resolve-SaipScanCategories {
    <# Turns "Quick", "Full", "hardware,software" or "Quick+Services" into the list of categories to run. Throws on an unknown word. #>
    param([string]$Scan = 'Full')
    $set = New-Object System.Collections.Generic.HashSet[string]
    [void]$set.Add('identity')
    foreach ($w in ($Scan -split '[,+;\s]+' | Where-Object { $_ })) {
        $k = $w.ToLower()
        if ($script:SaipPresets.ContainsKey($k)) { foreach ($c in $script:SaipPresets[$k]) { [void]$set.Add($c) } }
        elseif ($script:SaipAllCategories -contains $k) { [void]$set.Add($k) }
        else { throw "Unknown scan '$w'. Use Quick, Security, Full, or a list of: $($script:SaipAllCategories -join ', ')." }
    }
    return @($script:SaipAllCategories | Where-Object { $set.Contains($_) })
}

function Test-SaipIsAdmin {
    try { return ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator) } catch { return $false }
}

# Serial number (BIOS) and machine GUID let the server recognise the same device across re-installs and spreadsheet imports. Neither is a user identity.
function Get-SaipDeviceIdentity {
    $id = @{}
    try {
        $sn = ([string](Get-CimInstance -ClassName Win32_BIOS -ErrorAction Stop).SerialNumber).Trim()
        if ($sn.Length -ge 1 -and $sn.Length -le 64 -and $sn -match '^[A-Za-z0-9][A-Za-z0-9._/ -]*$' -and
            $sn -notmatch '^(0+|default string|to be filled by o\.e\.m\.?|system serial number|none|n/a|123456789|unknown)$') { $id.serial_number = $sn }
    } catch { }
    try {
        $g = [string](Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Cryptography' -Name MachineGuid -ErrorAction Stop).MachineGuid
        if ($g -match '^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$') { $id.machine_guid = $g.ToLower() }
    } catch { }
    return $id
}

# ---- one function per category. Each returns @{ Data = @{snapshot keys}; Items = n; Reason = 'text or $null' }; throw = failed. ----
function Invoke-SaipScanIdentity($o) {
    $s = @{ hostname = $env:COMPUTERNAME }
    if ($o.CollectDeviceIdentity -ne $false) { foreach ($kv in (Get-SaipDeviceIdentity).GetEnumerator()) { $s[$kv.Key] = $kv.Value } }
    return @{ Data = @{ system = $s }; Items = 1 }
}
function Invoke-SaipScanHardware($o) {
    $s = @{}; $why = @()
    $cs = Get-CimInstance Win32_ComputerSystem -ErrorAction Stop; $os = Get-CimInstance Win32_OperatingSystem -ErrorAction Stop
    $bios = Get-CimInstance Win32_BIOS -ErrorAction Stop; $cpu = Get-CimInstance Win32_Processor -ErrorAction Stop | Select-Object -First 1
    $s.manufacturer = [string]$cs.Manufacturer; $s.model = [string]$cs.Model; $s.domain = [string]$cs.Domain; $s.ram_mb = [int]($cs.TotalPhysicalMemory / 1MB)
    $s.bios_version = [string]$bios.SMBIOSBIOSVersion; $s.os_name = [string]$os.Caption; $s.os_version = [string]$os.Version; $s.os_build = [string]$os.BuildNumber
    $s.cpu = [string]$cpu.Name; $s.cpu_cores = [int]$cpu.NumberOfCores
    $s.machine_type = switch ([int]$cs.PCSystemType) { 2 { 'laptop' } 1 { 'desktop' } 4 { 'server' } 5 { 'server' } default { 'other' } }
    try { $s.tpm_present = [bool](Get-Tpm -ErrorAction Stop).TpmPresent } catch { $why += 'TPM state needs administrator' }
    try { $s.secure_boot_enabled = [bool](Confirm-SecureBootUEFI -ErrorAction Stop) } catch { $why += 'Secure Boot state not available' }
    $disks = @(Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=3' -ErrorAction Stop | ForEach-Object {
        @{ drive_letter = [string]$_.DeviceID; label = [string]$_.VolumeName; total_gb = [math]::Round($_.Size / 1GB, 1); free_gb = [math]::Round($_.FreeSpace / 1GB, 1); file_system = [string]$_.FileSystem } })
    return @{ Data = @{ system = $s; disks = $disks }; Items = 1 + $disks.Count; Reason = ($why -join '; ') }
}
function Invoke-SaipScanSoftware($o) {
    $keys = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*', 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*'
    $sw = @(Get-ItemProperty $keys -ErrorAction SilentlyContinue | Where-Object { $_.DisplayName -and -not $_.SystemComponent } |
        Select-Object @{n='name';e={$_.DisplayName}}, @{n='version';e={$_.DisplayVersion}}, @{n='publisher';e={$_.Publisher}}, @{n='install_date';e={$_.InstallDate}} -Unique | Select-Object -First $script:SaipCaps.software)
    $patches = @()
    try {
        $patches = @(Get-HotFix -ErrorAction Stop | Select-Object -First $script:SaipCaps.patches | ForEach-Object {
            @{ hotfix_id = [string]$_.HotFixID; description = [string]$_.Description; installed_on = $(if ($_.InstalledOn) { ([datetime]$_.InstalledOn).ToString('yyyy-MM-dd') } else { $null }) } })
    } catch { }
    return @{ Data = @{ software = $sw; patches = $patches }; Items = $sw.Count + $patches.Count }
}
function Invoke-SaipScanSecurity($o) {
    $d = @{}; $why = @()
    try { $d.bitlocker = @(Get-BitLockerVolume -ErrorAction Stop | ForEach-Object { @{ mount_point = [string]$_.MountPoint; protection_status = [string]$_.ProtectionStatus; encryption_percent = [int]$_.EncryptionPercentage } }) } catch { $why += 'BitLocker needs administrator' }
    try { $d.antivirus = @(Get-CimInstance -Namespace 'root/SecurityCenter2' -ClassName AntiVirusProduct -ErrorAction Stop | ForEach-Object { @{ name = [string]$_.displayName; state = [string]$_.productState } }) } catch { $why += 'antivirus status not available (servers have no Security Center)' }
    try { $d.firewall = @(Get-NetFirewallProfile -ErrorAction Stop | ForEach-Object { @{ profile = [string]$_.Name; enabled = [bool]$_.Enabled } }) } catch { $why += 'firewall profiles not available' }
    if ($o.IncludeLocalAdmins) {
        try { $d.local_admins = @(Get-LocalGroupMember -SID 'S-1-5-32-544' -ErrorAction Stop | ForEach-Object { @{ name = [string]$_.Name; object_type = [string]$_.ObjectClass } }) } catch { $why += 'local administrators not available' }
    }
    $n = 0; foreach ($k in $d.Keys) { $n += @($d[$k]).Count }
    if (-not $d.Count) { throw 'No security information could be read.' }
    return @{ Data = $d; Items = $n; Reason = ($why -join '; ') }
}
function Invoke-SaipScanNetwork($o) {
    $nics = @(Get-CimInstance Win32_NetworkAdapterConfiguration -Filter 'IPEnabled=True' -ErrorAction Stop | ForEach-Object {
        @{ adapter_name = [string]$_.Description; mac_address = $(if ($o.CollectMacAddress -eq $false) { $null } else { ([string]$_.MACAddress -replace '-', ':') }); ip_address = (@($_.IPAddress) -join ', '); gateway = (@($_.DefaultIPGateway) -join ', ') } })
    return @{ Data = @{ network = $nics }; Items = $nics.Count }
}
function Invoke-SaipScanServices($o) {
    # Name, state, start mode and the account the service runs as. No command lines, no paths, no credentials.
    $svc = @(Get-CimInstance Win32_Service -ErrorAction Stop | Select-Object -First $script:SaipCaps.services | ForEach-Object {
        @{ name = [string]$_.Name; display_name = [string]$_.DisplayName; state = [string]$_.State; start_mode = [string]$_.StartMode; run_as = [string]$_.StartName } })
    return @{ Data = @{ services = $svc }; Items = $svc.Count }
}
function Invoke-SaipScanCertificates($o) {
    # Public certificate details from the machine stores only. Private keys are never opened, exported or measured.
    $out = @(); $why = @()
    foreach ($store in 'My', 'WebHosting', 'CA', 'Root') {
        try {
            foreach ($c in (Get-ChildItem -LiteralPath "Cert:\LocalMachine\$store" -ErrorAction Stop)) {
                if ($out.Count -ge $script:SaipCaps.certificates) { break }
                $size = $null; try { $k = [System.Security.Cryptography.X509Certificates.RSACertificateExtensions]::GetRSAPublicKey($c); if ($k) { $size = $k.KeySize } } catch { }
                $out += @{ store = "LocalMachine\$store"; thumbprint = [string]$c.Thumbprint; subject = [string]$c.Subject; issuer = [string]$c.Issuer
                           not_before = $c.NotBefore.ToString('yyyy-MM-dd'); not_after = $c.NotAfter.ToString('yyyy-MM-dd'); key_size = $size; self_signed = ($c.Subject -eq $c.Issuer) }
            }
        } catch { $why += "store $store not readable" }
    }
    if (-not $out.Count -and $why.Count -eq 4) { throw 'No certificate store could be read.' }
    return @{ Data = @{ certificates = $out }; Items = $out.Count; Reason = ($why -join '; ') }
}
function Invoke-SaipScanPorts($o) {
    $procs = @{}; Get-Process -ErrorAction SilentlyContinue | ForEach-Object { $procs[[int]$_.Id] = $_.ProcessName }
    $p = @(Get-NetTCPConnection -State Listen -ErrorAction Stop | Select-Object -First $script:SaipCaps.ports | ForEach-Object {
        @{ protocol = 'TCP'; local_address = [string]$_.LocalAddress; local_port = [int]$_.LocalPort; process_name = [string]$procs[[int]$_.OwningProcess] } })
    return @{ Data = @{ listening_ports = $p }; Items = $p.Count }
}

function Invoke-SaipScanAccounts($o) {
    # Opt-in. Local user accounts: name, enabled, whether a password is required, last logon date, and administrators-group membership.
    # No passwords, no hashes, no profile paths. The server stores them only when the company has switched account collection on.
    $admins = @{}; $why = @()
    try { foreach ($m in (Get-LocalGroupMember -SID 'S-1-5-32-544' -ErrorAction Stop)) { $admins[([string]$m.Name).ToLower()] = $true; $admins[([string]$m.Name).Split([char]92)[-1].ToLower()] = $true } } catch { $why += 'administrators group not readable' }
    $out = @()
    try {
        foreach ($u in (Get-LocalUser -ErrorAction Stop | Select-Object -First $script:SaipCaps.accounts)) {
            $n = [string]$u.Name
            $out += @{ name = $n; account_type = 'local'; enabled = [bool]$u.Enabled; is_admin = [bool]$admins.ContainsKey($n.ToLower()); password_required = [bool]$u.PasswordRequired; last_logon = $(if ($u.LastLogon) { ([datetime]$u.LastLogon).ToString('yyyy-MM-dd') } else { $null }) }
        }
    } catch { throw 'Local accounts could not be read (LocalAccounts module not available).' }
    # Domain or group members of the administrators group that are not local users (listed as administrators only).
    foreach ($k in @($admins.Keys | Where-Object { ([string]$_).Contains([string][char]92) })) {
        $short = ([string]$k).Split([char]92)[-1].ToLower(); if (-not ($out | Where-Object { $_.name.ToLower() -eq $short })) { $out += @{ name = $k; account_type = 'domain'; is_admin = $true } }
    }
    return @{ Data = @{ accounts = $out }; Items = $out.Count; Reason = ($why -join '; ') }
}
function Invoke-SaipTimed {
    <# Runs a script block in a background job and gives up after $Seconds, so one hung role query cannot stall the whole scan. #>
    param([scriptblock]$Script, [int]$Seconds = 45)
    $j = Start-Job -ScriptBlock $Script
    try {
        if (-not (Wait-Job $j -Timeout $Seconds)) { Stop-Job $j; throw "timed out after $Seconds s" }
        return @(Receive-Job $j -ErrorAction Stop)
    } finally { Remove-Job $j -Force -ErrorAction SilentlyContinue }
}
function Invoke-SaipScanRoles($o) {
    # Opt-in. What a server does: installed Windows features, IIS sites (name, state, bindings), share NAMES (not paths or permissions), DHCP scopes and DNS zones.
    # Each part has its own timeout and cap; a part that does not apply to this device (a workstation has no DHCP) is simply skipped. The server stores the
    # result only when the company has switched role collection on.
    $out = New-Object System.Collections.ArrayList; $why = @(); $cap = $script:SaipCaps.roles
    $add = { param($k, $n, $d) if ($out.Count -lt $cap -and $n) { [void]$out.Add(@{ kind = $k; name = ([string]$n); detail = $(if ($d) { ([string]$d) } else { '' }) }) } }
    $parts = @(
        @{ Name = 'features'; Run = { if (Get-Command Get-WindowsFeature -ErrorAction SilentlyContinue) { Get-WindowsFeature | Where-Object { $_.Installed } | ForEach-Object { @{ kind = 'feature'; name = [string]$_.Name; detail = '' } } } } },
        @{ Name = 'iis'; Run = { if (Get-Service W3SVC -ErrorAction SilentlyContinue) { Import-Module WebAdministration -ErrorAction Stop; Get-Website | ForEach-Object { @{ kind = 'iis_site'; name = [string]$_.Name; detail = ([string]$_.State + ' ' + (($_.Bindings.Collection | ForEach-Object { $_.protocol + ':' + $_.bindingInformation }) -join ', ')) } } } } },
        @{ Name = 'shares'; Run = { if (Get-Command Get-SmbShare -ErrorAction SilentlyContinue) { Get-SmbShare -ErrorAction Stop | Where-Object { -not $_.Special } | ForEach-Object { @{ kind = 'share'; name = [string]$_.Name; detail = '' } } } } },
        @{ Name = 'dhcp'; Run = { if (Get-Service DHCPServer -ErrorAction SilentlyContinue) { Get-DhcpServerv4Scope -ErrorAction Stop | ForEach-Object { @{ kind = 'dhcp_scope'; name = [string]$_.ScopeId; detail = ([string]$_.StartRange + '-' + [string]$_.EndRange + ' ' + [string]$_.State) } } } } },
        @{ Name = 'vms'; Run = { if (Get-Service vmms -ErrorAction SilentlyContinue) { Get-VM -ErrorAction Stop | ForEach-Object { $vm = $_; $m = @($vm.NetworkAdapters | ForEach-Object { [string]$_.MacAddress } | Where-Object { $_ -and $_ -ne '000000000000' }) -join ','; @{ kind = 'vm'; name = [string]$vm.Name; detail = ([string]$vm.State + '|' + [string]$vm.ProcessorCount + '|' + [string][math]::Round($vm.MemoryStartup / 1MB) + '|' + $m) } } } } },
        @{ Name = 'containers'; Run = { if (Get-Command docker -ErrorAction SilentlyContinue) { $lines = & docker ps -a --format '{{.Names}}|{{.State}}|{{.Image}}|{{.Ports}}' 2>$null; if ($LASTEXITCODE -ne 0) { throw 'docker did not answer' }; foreach ($l in @($lines)) { $p = ([string]$l).Split('|', 4); if ($p.Count -ge 3 -and $p[0]) { @{ kind = 'container'; name = [string]$p[0]; detail = ($p[1] + '|' + $p[2] + '|' + $(if ($p.Count -ge 4) { $p[3] } else { '' })) } } } } } },
        @{ Name = 'dns'; Run = { if (Get-Service DNS -ErrorAction SilentlyContinue) { Get-DnsServerZone -ErrorAction Stop | Where-Object { -not $_.IsAutoCreated } | ForEach-Object { @{ kind = 'dns_zone'; name = [string]$_.ZoneName; detail = [string]$_.ZoneType } } } } }
    )
    foreach ($p in $parts) {
        try { foreach ($r in (Invoke-SaipTimed -Script $p.Run -Seconds 45)) { & $add $r.kind $r.name $r.detail } }
        catch { $why += ("{0}: {1}" -f $p.Name, ([string]$_.Exception.Message).Substring(0, [math]::Min(80, ([string]$_.Exception.Message).Length))) }
    }
    return @{ Data = @{ server_roles = @($out) }; Items = $out.Count; Reason = ($why -join '; ') }
}
function Invoke-SaipScanConnections($o) {
    # Established TCP connections, summarised per (process, remote address, port). No payload, no URLs, no user names.
    # A single look by default. With SampleMinutes the connections are sampled every 30 seconds and merged, so short-lived ones are seen too.
    $procs = @{}; Get-Process -ErrorAction SilentlyContinue | ForEach-Object { $procs[[int]$_.Id] = $_.ProcessName }
    $acc = @{}
    $samples = if ($o.SampleMinutes -gt 0) { [int][math]::Max(1, [math]::Ceiling($o.SampleMinutes * 2)) } else { 1 }
    for ($k = 1; $k -le $samples; $k++) {
        if ($samples -gt 1 -and $o.Say) { & $o.Say ("      sampling {0}/{1} (about {2} s left)" -f $k, $samples, (($samples - $k) * 30)) }
        foreach ($c in @(Get-NetTCPConnection -State Established -ErrorAction Stop)) {
            $ra = [string]$c.RemoteAddress
            if ($ra -match '^(127\.|169\.254\.|0\.0\.0\.0|::1$|::$|fe80:)') { continue }
            $name = [string]$procs[[int]$c.OwningProcess]; $key = "$name|$ra|$($c.RemotePort)"
            if ($acc.ContainsKey($key)) { $acc[$key].count++ } else { $acc[$key] = @{ process_name = $name; remote_address = $ra; remote_port = [int]$c.RemotePort; protocol = 'TCP'; count = 1 } }
        }
        if ($k -lt $samples) { Start-Sleep -Seconds 30 }
    }
    $rows = @($acc.Values | Sort-Object { $_.count } -Descending | Select-Object -First $script:SaipCaps.connections)
    return @{ Data = @{ connections = $rows }; Items = $rows.Count }
}

function Invoke-SaipScan {
    <#
    .SYNOPSIS  Runs the chosen categories one at a time and returns the snapshot plus a per-category report.
    .PARAMETER Categories  From Resolve-SaipScanCategories.
    .PARAMETER Agent       'collector' or 'standalone' (recorded on the server).
    .PARAMETER Line        Optional scriptblock called with one text line per event (progress, results). Lines carry counts and reasons only.
    .OUTPUTS   @{ Snapshot = hashtable (what the API takes, including the scan report); Report = the same report; Status = complete|partial|failed }
    #>
    param(
        [Parameter(Mandatory)][string[]]$Categories, [string]$Preset = '', [string]$Agent = 'standalone', [hashtable]$Options = @{},
        [scriptblock]$Line, [switch]$Progress
    )
    $VerbosePreference = 'SilentlyContinue'   # the caller's -Verbose is about OUR progress lines, not the noise of every cmdlet we call
    $say = { param($t) if ($Line) { & $Line $t } }
    $Options.Say = $say
    $snap = @{}; $rep = New-Object System.Collections.ArrayList; $total = Get-Date; $i = 0
    $isAdmin = Test-SaipIsAdmin
    & $say ("Scan '{0}' ({1} categories){2}" -f $Preset, $Categories.Count, $(if ($isAdmin) { '' } else { ' - not elevated: some checks will be skipped' }))
    foreach ($cat in $Categories) {
        $i++
        if ($Progress) { Write-Progress -Activity 'Argus scan' -Status "$cat ($i of $($Categories.Count))" -PercentComplete ([int](100 * ($i - 1) / $Categories.Count)) }
        & $say ("[{0}/{1}] {2} ..." -f $i, $Categories.Count, $cat)
        $sw = [Diagnostics.Stopwatch]::StartNew(); $entry = @{ name = $cat; status = 'ok'; items = 0; ms = 0 }
        try {
            $fn = 'Invoke-SaipScan' + (Get-Culture).TextInfo.ToTitleCase($cat)
            $r = & $fn $Options
            foreach ($kv in $r.Data.GetEnumerator()) {
                if ($kv.Key -eq 'system') { if (-not $snap.system) { $snap.system = @{} }; foreach ($s in $kv.Value.GetEnumerator()) { $snap.system[$s.Key] = $s.Value } } else { $snap[$kv.Key] = $kv.Value }
            }
            $entry.items = [int]$r.Items
            if ($r.Reason) { $entry.reason = [string]$r.Reason }
        } catch {
            $entry.status = 'failed'; $entry.reason = ([string]$_.Exception.Message).Substring(0, [math]::Min(180, ([string]$_.Exception.Message).Length))
        }
        $sw.Stop(); $entry.ms = [int]$sw.ElapsedMilliseconds
        [void]$rep.Add($entry)
        & $say ("      {0}: {1} item(s) in {2} ms{3}" -f $entry.status.ToUpper(), $entry.items, $entry.ms, $(if ($entry.reason) { ' - ' + $entry.reason } else { '' }))
    }
    if ($Progress) { Write-Progress -Activity 'Argus scan' -Completed }
    $bad = @($rep | Where-Object { $_.status -eq 'failed' }).Count; $ok = @($rep | Where-Object { $_.status -eq 'ok' }).Count
    $status = if (-not $bad) { 'complete' } elseif ($ok) { 'partial' } else { 'failed' }
    $report = @{ agent = $Agent; version = $script:SaipScanVersion; preset = $Preset; duration_ms = [int]((Get-Date) - $total).TotalMilliseconds; categories = @($rep) }
    $snap.scan = $report
    return @{ Snapshot = $snap; Report = $report; Status = $status }
}

function Write-SaipScanSummary {
    <# The plain table shown after a verbose scan and used by -DryRun. #>
    param([hashtable]$Result, [string]$Json)
    $rows = $Result.Report.categories | ForEach-Object { [pscustomobject]@{ Category = $_.name; Result = $_.status; Items = $_.items; Ms = $_.ms; Note = $_.reason } }
    ($rows | Format-Table -AutoSize | Out-String).TrimEnd()
    "Status: {0}. Payload {1:N0} KB." -f $Result.Status.ToUpper(), ([Text.Encoding]::UTF8.GetByteCount($Json) / 1KB)
}
