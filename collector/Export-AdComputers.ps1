<#
.SYNOPSIS
  Exports the computers in Active Directory to a CSV file that Argus "Import Assets" accepts.

.DESCRIPTION
  Reads computer accounts from Active Directory as the user who runs it (any normal domain user can read them; no service account and no
  stored password). It writes a CSV with the columns hostname, asset_type, os_name, location, department, notes. Upload the file in the
  console under Assets > Import Assets, check the preview and confirm. Nothing is sent anywhere by this script.

  Personal data is not exported: the ManagedBy owner is left out on purpose. Disabled accounts and accounts that have not signed in to the
  domain for a long time are skipped by default (old, forgotten accounts are common in AD and would clutter the register).

  Needs the ActiveDirectory PowerShell module (RSAT: "Add-WindowsCapability -Online -Name Rsat.ActiveDirectory.DS-LDS.Tools~~~~0.0.1.0",
  or it is already present on a domain controller).

.PARAMETER OutFile        Where to write the CSV. Default: ad-computers.csv in the current folder.
.PARAMETER SearchBase     Only read this OU, for example "OU=Finance,DC=example,DC=com". Default: the whole domain.
.PARAMETER StaleDays      Skip computers that have not logged on to the domain for this many days (default 90, 0 = do not skip).
.PARAMETER IncludeDisabled  Also export disabled accounts.
.PARAMETER DepartmentFromOu Use the name of the OU that holds the computer as its department (for example Finance).
.PARAMETER Server         A specific domain controller or domain name to query.
.EXAMPLE
  .\Export-AdComputers.ps1
.EXAMPLE
  .\Export-AdComputers.ps1 -SearchBase "OU=Workstations,DC=example,DC=com" -DepartmentFromOu -OutFile C:\Temp\ad.csv
.NOTES
  To run it on a schedule without any account of your own, register a task on a domain-joined server that runs as SYSTEM (the computer
  account can read AD). Upload the resulting file in Import Assets; the import never overwrites values that are already in the register.
  Exit codes: 0 done, 2 could not start (module missing, no access).
#>
param(
    [string]$OutFile = (Join-Path (Get-Location) 'ad-computers.csv'),
    [string]$SearchBase,
    [int]$StaleDays = 90,
    [switch]$IncludeDisabled,
    [switch]$DepartmentFromOu,
    [string]$Server
)

$ErrorActionPreference = 'Stop'

if (-not (Get-Module -ListAvailable -Name ActiveDirectory)) {
    Write-Error 'The ActiveDirectory PowerShell module is not installed. Install RSAT (Add-WindowsCapability -Online -Name Rsat.ActiveDirectory.DS-LDS.Tools~~~~0.0.1.0) or run this on a domain controller.'
    exit 2
}
Import-Module ActiveDirectory

$q = @{ Filter = '*'; Properties = @('OperatingSystem', 'Description', 'Location', 'Enabled', 'LastLogonDate', 'DistinguishedName') }
if ($SearchBase) { $q.SearchBase = $SearchBase }
if ($Server)     { $q.Server = $Server }

try { $all = @(Get-ADComputer @q) }
catch { Write-Error "Could not read Active Directory: $($_.Exception.Message)"; exit 2 }

$cut = if ($StaleDays -gt 0) { (Get-Date).AddDays(-$StaleDays) } else { $null }
$skipDisabled = 0; $skipStale = 0; $skipName = 0; $seen = @{}; $rows = New-Object System.Collections.Generic.List[object]

foreach ($c in $all) {
    if (-not $IncludeDisabled -and $c.Enabled -eq $false) { $skipDisabled++; continue }
    if ($cut -and $c.LastLogonDate -and $c.LastLogonDate -lt $cut) { $skipStale++; continue }
    $name = [string]$c.Name
    # Argus accepts letters, digits, dot, underscore and hyphen, up to 63 characters.
    if ($name -notmatch '^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$' -or $seen.ContainsKey($name.ToUpperInvariant())) { $skipName++; continue }
    $seen[$name.ToUpperInvariant()] = $true

    $os = [string]$c.OperatingSystem
    $type = if ($os -like '*Server*') { 'Server' } else { 'Laptop' }   # a guess: edit the column in the CSV for desktops and other types

    $dept = ''
    if ($DepartmentFromOu -and $c.DistinguishedName -match '^CN=[^,]+(?:\\,[^,]*)*,OU=([^,]+),') { $dept = $Matches[1] }

    $note = ([string]$c.Description) -replace '[\r\n]+', ' '
    # Cells that start with = + - @ are refused by the importer (spreadsheet formula protection): keep descriptions harmless.
    if ($note -match '^[=@+\-]') { $note = "'" + $note }
    if ($note.Length -gt 500) { $note = $note.Substring(0, 500) }

    $rows.Add([pscustomobject]@{
        hostname   = $name
        asset_type = $type
        os_name    = $os
        location   = ([string]$c.Location)
        department = $dept
        notes      = $note
    })
}

$rows | Sort-Object hostname | Export-Csv -Path $OutFile -NoTypeInformation -Encoding UTF8

Write-Host ("Exported {0} computer(s) to {1}" -f $rows.Count, $OutFile)
if ($skipDisabled) { Write-Host ("  skipped {0} disabled account(s) (use -IncludeDisabled to keep them)" -f $skipDisabled) }
if ($skipStale)    { Write-Host ("  skipped {0} computer(s) with no domain logon for {1} days or more (use -StaleDays 0 to keep them)" -f $skipStale, $StaleDays) }
if ($skipName)     { Write-Host ("  skipped {0} computer(s) with a name Argus cannot accept or a repeated name" -f $skipName) }
Write-Host 'Next: console > Assets > Import Assets > upload this file > check the preview > confirm.'
exit 0
