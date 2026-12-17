# Argus

*See everything. Miss nothing.*

Find out which AI services your people really use, decide which are approved, and keep the evidence for ISO/IEC 42001.

Argus is a multi-company web console (PHP / MariaDB) plus a small Windows collector. The collector reads **Sysmon DNS events** on workstations, keeps only hostnames that match your AI registry, and sends them to the console. The console turns that into an AI inventory, shadow-AI alerts, risk scores, department adoption, reports and an audit trail.

> It shows *who looked up which AI service and when*. It does not read page content, prompts, passwords or Windows user names, and it does not block anything.

## Contents
1. [Features](#features) 2. [How it works](#how-it-works) 3. [Requirements](#requirements) 4. [Install the server](#install-the-server) 5. [Configuration](#configuration-database-secrets-keys-and-sign-in) 5b. [First steps in the console](#first-steps-in-the-console) 6. [Install the collector on workstations](#install-the-collector-on-workstations) 7. [Upgrade](#upgrade) 8. [Operations](#operations) 9. [Security](#security) 10. [Development and tests](#development-and-tests) 11. [Troubleshooting](#troubleshooting) 12. [Repository layout](#repository-layout)

## Where the documentation is

| You want | Open |
|---|---|
| **The user guide** (what Argus is, feature tour, quick start, collector install, day-to-day use) | The **in-app Getting Started page**: sign in, click the **?** (help) button at the bottom of the sidebar, or browse to `https://your-host/#guide`. It is built into the console (`assets/app.js`, function `guide()`), so it always matches the installed version. There is no separate HTML file to host. |
| Production go-live checklist, backups, scheduled jobs, troubleshooting | [AdminGuide-README.md](AdminGuide-README.md) |
| Build, deploy, upgrade and roll back | [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) |
| Enterprise controls (modules, trials, accounts, enrollment, audit) | [docs/ADMIN-GUIDE-2.4.md](docs/ADMIN-GUIDE-2.4.md) |
| Security overview, DPA template, sub-processors | [docs/SECURITY-WHITEPAPER.md](docs/SECURITY-WHITEPAPER.md), [docs/DPA-TEMPLATE.md](docs/DPA-TEMPLATE.md), [docs/SUBPROCESSORS.md](docs/SUBPROCESSORS.md) |
| Step-by-step on an Ubuntu server that already runs other things | [docs/DEPLOYMENT-UBUNTU.md](docs/DEPLOYMENT-UBUNTU.md) |
| API, roles and permissions, SIEM/webhooks, Sysmon reference | [docs/REFERENCE.md](docs/REFERENCE.md) |
| Everything you must configure (database, secrets, keys, sign-in) | [Configuration](#configuration-database-secrets-keys-and-sign-in) below |

---

## Features

- **Multi-company**: every customer (tenant) has its own registry, workstations, events, users and enrollment key.
- **AI inventory and registry**: services and DNS names with registrar, purpose, category, data class and risk; ships with the Top-100 AI services and about 54 well-known ones. Inventory shows what was *detected* or added by hand; the full registry is managed separately.
- **Discovery**: unknown AI-looking domains seen on workstations, ready to classify or exclude.
- **Assets & Workstations**: one register of every device (Managed, Discovered or Ignored), with observed AI activity for devices that have an agent, a Review Queue for possible duplicates, and scan-coverage figures on the dashboard. See [Asset register](#asset-register).
- **Import Assets**: bring devices in from a `.csv` or `.xlsx` file with a preview, and undo a whole import.
- **Lifecycle Documents**: numbered allocation, transfer, return, turnover, pull-out and disposal forms with a PDF; each one updates the asset's lifecycle status.
- **Hardware & software inventory**: per-device hardware, installed software, updates and security posture, from the collector (daily) or scan files; an *Installed software* report.
- **Asset record page**: each device opens on its own page (`#asset/{id}`) with tabs for details (owner, classification, warranty, asset tag), lifecycle, contracts and financial, hardware and software, security, services, certificates, ports and connections, dependencies, relationships, links and history.
- **Suppliers & Contracts**: suppliers, warranty/support/lease/licence contracts linked to assets, and calculated book value (financial figures need `assets.financial.read`).
- **Scans and dependencies**: collector 2.4.0 and `Scan-Inventory.ps1` share one scan module (services, certificates, listening ports, summarised connections); Argus builds a dependency map and an impact check from what it observes. Optional local-account scanning is off by default and restricted.
- **Network Discovery**: an optional agent script finds devices that have no collector, only inside address ranges an administrator approved and recorded.
- **Pages, not pop-ups**: records, forms and viewers open as pages with a Back link; windows are kept for confirming a deletion and for "Discard changes?".
- **Workstations and events**: per-computer history, per-service workstation lists, searchable, filterable, server-paged event log, local-time display.
- **Governance**: sanction / review / block decisions, policies, access-request queue, ISO 42001 control assessment and score.
- **Reports and exports**: sanctioned vs unsanctioned trend, department adoption, coverage; CSV and XLSX.
- **Integrations**: Google sign-in, SIEM/webhooks (HMAC-signed JSON, CEF, Splunk HEC, syslog), pull API with bearer tokens.
- **Security**: RBAC (super_admin, it_admin, auditor, viewer), Argon2id, lockout, CSRF, CSP, tenant scoping, append-only audit log, least-privilege database account.
- **Web installer and upgrader**: extract, browse to `/install.php`, done.

## How it works

```
 Workstation (Windows)                              Server (PHP + MariaDB)
 ┌──────────────────────────────┐   HTTPS / JSON   ┌───────────────────────────────┐
 │ Sysmon  (DNS event ID 22)    │                  │ /api/v1/events/ingest         │
 │   ↓                          │  ───────────────▶│ match against registry        │
 │ Collect-AiUsage.ps1 (5 min)  │                  │ inventory · risk · reports    │
 │  · downloads rules from Argus │ ◀─────────────── │ Console (Slim 4 + Bootstrap)  │
 │  · caches + spools offline   │   rules/config   │ SIEM · webhooks · audit       │
 └──────────────────────────────┘                  └───────────────────────────────┘
```
Chrome, Edge, Brave and Firefox can bypass the Windows DNS client that Sysmon watches. The installer therefore sets browser machine policies (built-in resolver and DNS-over-HTTPS off) so their lookups become visible. They are reversible with the uninstaller.

## Requirements

| | |
|---|---|
| Server | PHP **8.2+** (`pdo_mysql`, `sodium`, `mbstring`, `openssl`, `curl`), MariaDB 10.6+ / MySQL 8, Apache 2.4 with `mod_rewrite` + `mod_headers` (XAMPP works), Composer (only when installing from source) |
| Workstations | Windows 10/11 or Server 2016+, PowerShell 5.1+, local Administrator once, network access to the server, internet to `live.sysinternals.com` (or copy `Sysmon64.exe` beside the scripts) |
| Network | Workstations must reach the server address. Use HTTPS in production |

---

## Install the server

### Option A: web installer (recommended)

1. **Get the code.** Either download a release package, or build one from source:
   ```bash
   git clone <this-repo-url> saip && cd saip
   composer install --no-dev --optimize-autoloader
   php tools/make-release.php          # creates dist/saip-<version>.zip (includes vendor/)
   ```
   You can also use the cloned folder directly after `composer install`.
2. **Extract** the package into your web folder (XAMPP: `C:\xampp\htdocs\saip`; Ubuntu: `/var/www/html/saip`). On Linux make `config/` writable by the web user: `sudo chown -R www-data:www-data config`.
3. **Browse to** `http://your-server/saip/install.php` (any page redirects there until installed).
4. Follow the wizard:
   | Step | What you enter |
   |---|---|
   | Requirements | nothing; fix anything marked MISSING |
   | Site | the address people will use (pre-filled), environment, optional trusted proxy IPs |
   | Database | host/port/name and either an **administrator login** (the wizard creates the database and a restricted `saip_app` account; the login is not stored) or an existing database account. **Test connection** checks it |
   | Data | **Fresh install**, **Fresh with demo data**, or **Use existing data** (migrate an earlier install; nothing is deleted) |
   | Company and admin | company name, first platform administrator and password |
5. Copy the **collector enrollment key** shown once on the last page, then sign in.

The wizard writes `config/config.php` and `config/app.key`, creates all tables and migrations, applies least-privilege grants, optionally loads the AI registry or demo data, and locks itself. *While it is open anyone who can reach the URL can run it: install on a private network or restrict it by IP until it finishes.*

### Option B: command line

```bash
cp config/config.example.php config/config.php        # edit database settings, env=production
mysql -u root -p -e "CREATE DATABASE saip CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p saip < sql/schema.sql
mysql -u root -p saip < sql/catalog_seed.sql
php tools/migrate.php
php tools/provision-tenant.php "Your Company" yourslug       # prints the enrollment key once
php tools/create-admin.php admin "<12+ char password>" super_admin
php tools/load-top100.php yourslug                           # optional registry
php tools/load-known-ai.php yourslug
php tools/db-grants.php saip_app                             # optional least-privilege account
echo '{"version":"'$(cat VERSION)'"}' > config/installed.lock
```

### Apache

Enable `mod_rewrite` and `mod_headers` and allow overrides (`AllowOverride All`); the shipped `.htaccess` sends everything to `index.php` and blocks `app/ config/ sql/ tools/ vendor/` and `.md/.sql/.log` files. Verify `/config/config.php` and `/composer.json` return 404/403. For production serve HTTPS and read [AdminGuide-README.md](AdminGuide-README.md).

### Demo data

Choose *Fresh install with demo data* in the wizard, or run `php tools/loaddemodata.php <slug>`. Remove it later with `php tools/cleandemo.php <slug> --demo-only --yes` (or without `--demo-only` to clear **all** events and workstations while keeping the AI services and registry). Never load demo data in production.

---

## Configuration: database, secrets, keys and sign-in

The web installer does all of this for you. Use this section to understand what it wrote, to configure by hand (Option B), or to change something later. **Nothing in the list below is committed to the repository.** `config/config.php`, `config/app.key`, `config/installed.lock` and `config/initial-admin.txt` are in `.gitignore`.

### What lives where

| Item | Where it is stored | Who can read it |
|---|---|---|
| Database host, name, user, password | `config/config.php` (or environment variables, below) | Web server user only (mode 640) |
| **Application key** (encrypts stored secrets) | `config/app.key`, or the `SAIP_APP_KEY` environment variable | Web server user only; back it up separately |
| Google client secret, SIEM/webhook tokens, SNMP and vCenter passwords | Database, encrypted with the application key (libsodium) | Never shown again after saving |
| Console user passwords | Database, Argon2id hashes | Nobody |
| Collector enrollment key | Shown **once** at creation; only its hash is stored | Whoever created it |
| API tokens (SIEM pull API) | Shown **once**; only the hash is stored | Whoever created it |
| Licence **public** key | `config/licence-public.key` or `SAIP_LICENCE_PUBLIC_KEY` | Public by design |
| Licence **private** key | Only on the machine that issues licences. **Never on a server and never in the repository** | The issuer |

### 1. Database connection

Create the database and a least-privilege account (the installer does this when you give it an administrator login):

```sql
CREATE DATABASE saip CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'saip_app'@'localhost' IDENTIFIED BY '<long random password>';
GRANT SELECT, INSERT, UPDATE, DELETE ON saip.* TO 'saip_app'@'localhost';
```
```bash
php tools/db-grants.php saip_app localhost     # narrows it: audit_logs becomes select+insert only, schema cannot be altered
```

Then set the connection in `config/config.php` (copy `config/config.example.php`):

```php
'db' => [
    'host' => '127.0.0.1', 'port' => 3306, 'name' => 'saip',
    'user' => 'saip_app', 'password' => '<the password>',
    'ssl_ca' => null,      // path to the CA bundle when the database is on another host (TLS is verified)
],
```

Or leave `config.php` free of secrets and set environment variables instead (Apache `SetEnv`, php-fpm `env[...]`, systemd, or Windows system variables):

| Variable | Meaning |
|---|---|
| `SAIP_ENV` | `development` or `production` |
| `SAIP_DB_HOST`, `SAIP_DB_PORT`, `SAIP_DB_NAME`, `SAIP_DB_USER`, `SAIP_DB_PASS` | Database connection |
| `SAIP_DB_SSL_CA` | CA bundle for a TLS database connection |
| `SAIP_APP_KEY` | Application key, base64 of 32 random bytes (otherwise `config/app.key` is used) |
| `SAIP_LICENCE_PUBLIC_KEY` | Licence public key, instead of `config/licence-public.key` |
| `SAIP_ALLOW_PRIVATE_WEBHOOKS` | `1` lets integrations call private addresses (leave unset in production) |

Use the **administrator** database account only for `php tools/migrate.php` and upgrades. The web application runs as `saip_app`. Re-run `db-grants.php` after any upgrade that adds tables.

### 2. Application key (secrets encryption)

The installer creates `config/app.key` on first use (32 random bytes, base64). To create your own:

```bash
php -r "echo base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), PHP_EOL;"     # put the output in SAIP_APP_KEY, or in config/app.key
```

- **Back it up separately from database dumps.** A dump without the key cannot be decrypted, and a dump stored with the key gives an attacker everything.
- If it is lost, stored secrets (Google client secret, SIEM/webhook tokens, SNMP and vCenter passwords) cannot be recovered and must be entered again.
- If it leaks, change it, then re-enter every stored secret.
- Restore a server with the **same** key.

### 3. Main settings in `config/config.php`

| Key | Production value | Notes |
|---|---|---|
| `env` | `production` | Labels the instance; set it to `production` on live servers (the go-live checklist checks it). Cookie security follows HTTPS, not this value |
| `base_url` | `https://argus.example.com` | The address people use; written by the installer. Used for collector download links and the Google redirect URI |
| `auto_authorize` | `false` | A new collector must be authorized by an administrator. `true` is for development only |
| `integrations.allow_private` / `allow_http` | `false` / `false` | Blocks outbound calls to loopback and private addresses and to plain http |
| `trusted_proxies` | `[]`, or your proxy IPs | `X-Forwarded-For` is trusted only from these addresses |
| `limits` | defaults | Request size and rate limits for collector calls |
| `collector_offline_after_minutes` | `15` | When a collector is shown as offline |

The `enrollment_key` and `admin_api_key` entries in `config.example.php` are only development placeholders. Real enrollment keys are created in the console and stored hashed.

### 4. Administrator account and user roles

- The installer creates the first platform administrator (`super_admin`). By hand: `php tools/create-admin.php admin "<12+ character password>" super_admin`.
- Delete `config/initial-admin.txt` after reading it.
- Create **named** accounts under **User Management**. Roles: `super_admin` (all companies and settings), `it_admin` (full control of one company), `auditor` (reads everything including the audit log), `viewer` (dashboards and reports). Give each person the lowest role that works. Accounts lock after repeated failures.

### 5. Google sign-in (optional)

1. In Google Cloud Console create an **OAuth 2.0 Client ID** of type *Web application*.
2. In Argus open **Authentication** (sidebar, needs the `settings.auth` permission). It shows the **Authorized redirect URI**; copy it. It is `<base_url>/auth/google/callback`.
3. Paste that exact URI (scheme, host, port, path) into the Google client's *Authorized redirect URIs*.
4. Back in Argus enter the **OAuth client ID** and **Client secret**, the **allowed email domains**, the **default role** and **default company** for new accounts, and save. Use the page's test button to check it.
5. Each person's Argus account email must match their Google email. Keep a local `super_admin` password account as a break-glass login.

Behind a reverse proxy, set the **Redirect URI override** on the same page. Google requires HTTPS. The client secret is stored encrypted and is never shown again.

### 6. Collectors (workstation agents)

1. **Collectors & Monitoring** > create an **enrollment key**. It is shown once.
2. Download the collector package from the same page (it already carries your server address) or from **Downloads**. *Download, ready to connect* creates a fresh key inside the file; treat that file as a secret and delete it after use.
3. On each workstation, as local Administrator:
   ```powershell
   Set-ExecutionPolicy -Scope Process Bypass
   .\Install-Collector.ps1 -ServerUrl https://argus.example.com/api/v1 -EnrollmentKey <key>
   ```
4. Authorize the workstation in the console. Revoke or replace the key when the rollout ends, if you wish.

The server address must be HTTPS in production, and the workstation must trust the certificate.

### 7. SIEM, webhooks and API tokens (optional)

- **SIEM & Webhooks**: add a destination (JSON, CEF, Splunk HEC or syslog), press *Test*, and read the delivery log. Webhook bodies are signed with an HMAC (`X-SAIP-Signature`); store the signing secret at the receiver. Tokens and secrets are encrypted at rest.
- **API tokens** give read-only pull access. A token is shown once; revoke it under the same page.

### 8. Scheduled jobs, retention and backups

- Set the retention days in **Reports & Analytics** (events, discovery, heartbeats; `0` keeps forever). Schedule `php tools/purge.php` daily.
- Schedule the other jobs listed under [Operations](#operations) and in [AdminGuide-README.md](AdminGuide-README.md) section 7.
- Back up the database and `config/` (**with `app.key` stored apart from the dump**) and test a restore.

### 9. Licence file (optional)

Without a licence file a company uses only its module switches and has no asset limit. To restrict modules or asset counts, the licence issuer runs `php tools/licence-keygen.php <private key path>` once on **their own machine** (the private key never goes to a customer server), copies the resulting public key to `config/licence-public.key` (or sets `SAIP_LICENCE_PUBLIC_KEY`) on each server, and issues files with `php tools/licence-issue.php`. The platform administrator installs a file under Companies > Modules. Details in the Administrator Guide.

**Modules, packs and editions (2.4.0).** What can be licensed is defined in one place, `config/modules.php`: a Foundation that is always on (dashboard, sign-in, users, companies, audit, settings, agent enrollment) and 18 modules sold as packs (AI+, Discovery+, Assets+, Security+, Accounts, Compliance+, Integrations+, Reports+). Run `php tools/licence-issue.php --list` to see the editions (Starter, Professional, Enterprise, Trial), packs and modules, then for example:

```
php tools/licence-issue.php --key=issuer.key --company="Acme Ltd" --id=LIC-2027-014 --edition=professional --packs=ai-plus,compliance-plus --expires=2027-12-31 --dry-run
```

`--dry-run` prints the entitlement sheet (what the file grants) without writing it; `--verify=file.json --key=issuer.key` checks a finished file. Modules a pack depends on are added automatically (AI+ always brings agent asset discovery). `--without`, `--features` (for example `compliance:frameworks+risks`) and `--limits` (managed_assets, discovered_assets, collectors, users, api_tokens) fine-tune a file; a trial is `--edition=trial` (30 days, small limits). Files from 2.3.x (v1, naming `assets`, `shadow_ai`, `services`, `governance`, `integrations`, `security`, `reports`) keep working: each old name expands to the modules that replaced it. A company created with **Licence required** has Foundation only until a licence file is installed; companies that already existed are not changed. The Modules page shows each module with its pack and the licence's edition, limits and restricted features.

### 10. Production checklist

- [ ] HTTPS with a valid certificate; `env` is `production`; `auto_authorize` is `false`
- [ ] The application runs as `saip_app`, not an administrator account
- [ ] `config/config.php` and `config/app.key` are mode 640 and owned by the web user; both are backed up (key stored apart)
- [ ] `install.php` deleted or restricted; `config/initial-admin.txt` deleted
- [ ] `/config/config.php`, `/config/app.key`, `/app/Kernel.php`, `/tools/migrate.php` and `/README.md` return 403 or 404
- [ ] Named users created with least privilege; a local break-glass `super_admin` kept
- [ ] Scheduled jobs and backups running; one restore tested
- [ ] Pilot collector enrolled, authorized and visible

---

## First steps in the console

1. Sign in with the administrator you created (change the password; create named users under **User Management**).
2. **AI Services & DNS Registry / Inventory**: review the loaded services and **Sanction** the tools your company allows. Anything detected and not sanctioned is reported as *Shadow*.
3. **Collectors & Monitoring** → **New enrollment key** (if you need another) and **Download collector package**.
4. Install the collector on a pilot workstation (next section), then **Authorize** it in Collectors & Monitoring.
5. Open **Assets & Workstations**: *Adopt* the devices you manage (or *Link* them in the **Asset Review Queue** when they match a device you already know), *Ignore* the ones you do not, and map devices to departments. Optionally bring in your existing device list with **Import Assets**. Then work through **ISO 42001 Readiness**.
6. Optional: Google sign-in (Administration → Authentication), SIEM/webhooks (Integrations), retention (Settings).

---

## Install the collector on workstations

**Get the package.** In the console open **Collectors & Monitoring → Download collector package**: `SaipCollector.zip` containing the scripts, the Sysmon configurations and `collector.config.json` already pointing at your server. (From source: the `collector/` folder is the same content.) You also need the **enrollment key** (shown once when it was created; create a new one under Collectors & Monitoring if needed).

**On each target workstation:**

1. Copy `SaipCollector.zip` to the PC, right-click → **Extract All** (for example to `C:\Temp\SaipCollector`).
2. Open **PowerShell as Administrator** and go to that folder:
   ```powershell
   cd C:\Temp\SaipCollector
   Set-ExecutionPolicy -Scope Process Bypass -Force
   .\Install-Collector.ps1 -ServerUrl https://your-server/saip/api/v1 -EnrollmentKey enr_xxxxxxxxxxxx
   ```
   Use the address workstations can reach (not `localhost`). For a lab with plain `http://` add `-AllowInsecureHttp`.
3. The installer is hands-off and prints an **OK / ATTENTION** summary. It:
   1. copies the collector to `C:\Tools\SaipCollector` (an existing `collector.config.json` is kept on re-runs),
   2. writes and locks down the configuration,
   3. checks the server is reachable,
   4. installs or repairs **Sysmon** and proves it logs DNS with a test lookup,
   5. sets the browser machine policies so Chrome/Edge/Brave/Firefox lookups are visible,
   6. enrolls the PC and runs the collector once,
   7. schedules `SAIP-AI-Usage-Collector` every 5 minutes as SYSTEM.
4. In the console, **Collectors & Monitoring → Authorize** the PC (status Pending → Authorized). The PC then appears under **Assets & Workstations** (state *Discovered*) within minutes.
5. **Verify** on the PC (browse to an AI site first, then):
   ```powershell
   C:\Tools\SaipCollector\Show-SysmonDns.ps1 -Match 'chrome|msedge' -Minutes 10
   ```
   Browser lookups should be listed. Browsers pick up the policy at their **next start** (fully quit and reopen; `-RestartBrowsers` does it for you but loses unsaved browser work).

**Registry and browser settings (set automatically by the installer)**

Chromium browsers can resolve names with their own DNS client or DNS-over-HTTPS, which bypasses Windows and Sysmon event 22, so the AI site would never be seen. Step 5 of `Install-Collector.ps1` therefore writes these machine policies (skipped with `-SkipBrowserPolicy`):

| Browser | Key under `HKLM:\SOFTWARE\Policies` | Values |
|---|---|---|
| Chrome | `Google\Chrome` | `BuiltInDnsClientEnabled=0` (DWord), `DnsOverHttpsMode="off"` (String) |
| Edge | `Microsoft\Edge` | `BuiltInDnsClientEnabled=0`, `DnsOverHttpsMode="off"` |
| Brave | `BraveSoftware\Brave` | `BuiltInDnsClientEnabled=0`, `DnsOverHttpsMode="off"` |
| Firefox | `Mozilla\Firefox\DNSOverHTTPS` | `Enabled=0`, `Locked=1` |

The previous values are saved to `C:\ProgramData\SaipCollector\browser-policy.json` and restored by `Uninstall-Collector.ps1` (unless `-KeepBrowserPolicy`). Browsers read policies at start-up, so restart them. Nothing else on the PC is changed (no firewall or security settings). If group policy forces DNS-over-HTTPS in your domain, it conflicts with these values and must be adjusted there. Sysmon itself is installed by `Install-Sysmon.ps1` (event 22 log: `Microsoft-Windows-Sysmon/Operational`).

**Installer options**

| Option | Meaning |
|---|---|
| `-InstallDir` | default `C:\Tools\SaipCollector` |
| `-IntervalMinutes` | how often it runs (default 5) |
| `-EnableNetwork` | also log outbound HTTPS connections (Sysmon event 3) for services on dedicated IPs; ChatGPT/Gemini sit on shared CDNs and are detected by DNS only |
| `-SkipSysmon` | Sysmon already installed |
| `-SkipBrowserPolicy` | leave browser settings alone (browsers using their own resolver will then be invisible) |
| `-RestartBrowsers` | close open browsers so the policy applies now |
| `-AllowInsecureHttp` | allow plain http (lab only) |

**Roll out to many PCs.** Use the same command from a GPO startup script, Intune or SCCM running as SYSTEM, or PowerShell remoting:
```powershell
$pcs = 'PC01','PC02'
foreach ($pc in $pcs) {
  Copy-Item .\SaipCollector -Destination "\\$pc\C$\Temp\" -Recurse -Force
  Invoke-Command -ComputerName $pc -ScriptBlock {
    Set-ExecutionPolicy -Scope Process Bypass -Force
    & C:\Temp\SaipCollector\Install-Collector.ps1 -ServerUrl 'https://your-server/saip/api/v1' -EnrollmentKey 'enr_xxxx'
  }
}
```
Always pilot on one or two machines first. Authorize collectors in the console (or set `auto_authorize` only in a lab).

**Update:** run `Install-Collector.ps1` again from a newer package (settings are kept). **Remove:** `C:\Tools\SaipCollector\Uninstall-Collector.ps1 [-RemoveSysmon] [-RemoveData]`; it restores the browser policies it changed.

**Re-enrolling a PC after deleting it in the console.** Deleting a workstation also deletes its API key on the server. The PC keeps sending the old key and gets `HTTP 401 events/ingest: Invalid collector credentials` in `C:\ProgramData\SaipCollector\collector-error.log`. To monitor it again, on that PC (PowerShell as Administrator):
```powershell
Remove-Item C:\ProgramData\SaipCollector\credential.dat, C:\ProgramData\SaipCollector\state.json -Force -ErrorAction SilentlyContinue
cd C:\Tools\SaipCollector
.\Install-Collector.ps1 -EnrollmentKey "<current enrollment key>"
```
Then authorize the PC again in **Collectors & Monitoring**. If the log says `Invalid enrollment key`, the key in `collector.config.json` is wrong or was regenerated: use *Regenerate enrollment key* in the console and pass the new one. Run the collector by hand with `.\Collect-AiUsage.ps1 -Verbose` (add `-DryRun` to send nothing); the scheduled task is `SAIP-AI-Usage-Collector`.

**Collector troubleshooting**

| Symptom | Fix |
|---|---|
| Nothing appears in Argus | PC still *Pending*: authorize it. Check `serverUrl` is not the placeholder or `localhost`; firewall; `C:\ProgramData\SaipCollector\collector-error.log` |
| "ServerUrl is not set" | pass `-ServerUrl` or edit `collector.config.json` in the folder you run from |
| Sysmon error 32 / file in use | restart Windows and run the installer again (it self-repairs) |
| Browser lookups missing | restart the browser; check `edge://policy` / `chrome://policy` are not overridden by another tool |
| Execution policy error | `Set-ExecutionPolicy -Scope Process Bypass -Force` in the same window |
| ChatGPT/Gemini not on network view | expected: shared CDN addresses; DNS detection is used |

---

### What the collector also reports (version 2.2.0)

Besides AI-related DNS events, collector 2.2.0 sends the device's BIOS serial number and machine GUID with every heartbeat, and a hardware and software snapshot once a day (installed software, updates, disks, network adapters, BitLocker, antivirus, firewall, listening ports). View it under **Assets & Workstations**, row menu **Hardware & software**. In `collector.config.json`: `collectDeviceIdentity`, `collectInventory`, `collectListeningPorts` (all default `true`) and `collectLocalAdmins` (default `false`). No Windows user names are collected. Collectors on older versions keep working and send neither.

**Devices without the collector:** run `Scan-Inventory.ps1` (in the collector package) on the device. With `-ServerUrl <https://host/.../api/v1> -Token saip_inv_...` it uploads the scan directly (create an *Upload hardware & software scans only* token on the SIEM & Webhooks page); with `-OutFile name.json` it saves the scan so you can upload it under **Assets & Workstations > Upload scan file**. Optional switches: `-IncludeLocalAdmins`, `-SkipPorts`. The device must already exist as an asset (matched by serial number, machine GUID or host name).

---

## Asset register

**Assets & Workstations** replaces the former Workstations page and keeps all of its features (history, event log, department mapping, clear data, delete agent).

- **One row per device.** A device that has an agent shows its AI activity for the last 30 days. A device without one shows "no agent": AI use on it is **not observed**.
- **States.** A newly registered agent arrives as **Discovered**, and so did every existing collector when version 2.1.0 was installed. An administrator then decides: **Adopt** it into **Managed** (your official register), **Ignore** it (hidden, kept, and recoverable from the Ignored tab), or **Link** it to an asset that is already recorded.
- **Review Queue.** When a Discovered agent device looks like an asset already in the register, it appears under **Asset Review Queue**, matched by serial number, machine GUID, MAC address, then host name (weakest). Nothing is ever merged automatically: you choose *Same device, link them* or *Different device, keep separate*. Linking keeps the register entry's details, attaches the agent and its AI activity, and makes it Managed.
- **Downloads.** *Downloads* (under Integrations) offers the collector, `Scan-Inventory.ps1`, `Discover-Network.ps1` and `Export-AdComputers.ps1` as zip files with no key. **Ready to connect** downloads (`integrations.write` plus the tool's own permission) also carry this server's address and a freshly created key, so nothing is typed on the device: the collector gets its enrollment key in `collector.config.json` (the key is also kept encrypted, migration 025, so it is reused, not replaced; a company with no stored copy gets a new one the first time), `Scan-Inventory.ps1` and `Discover-Network.ps1` read `saip.connection.json` (an inventory-upload or network-discovery token named "Download ... by user", revocable under SIEM & Webhooks). Each bundle has a `START-HERE.txt`, the response is never cached, and every download is audited without the key.
- **Computers from Active Directory.** `collector/Export-AdComputers.ps1` reads computer accounts as the user running it (no service account) and writes a CSV for Import Assets: hostname, asset type (Server or Laptop, a guess), OS, location, optional department from the OU, and description. Disabled and long-unused (default 90 days) computers are skipped; the ManagedBy owner is never exported.
- **Import Assets.** Administrators (`assets.import`) can bring in devices that have no agent from a `.csv` or `.xlsx` file (up to 5,000 rows, 5 MB; download the template from the page). Only `hostname` is required; common header names such as `serial`, `dept` or `email` are recognised. The file is checked first and shown as a preview (new, update, skip, error per row); nothing is saved until you confirm. Rules: a value already in the register is never overwritten (empty fields are filled, differences are reported); a device already found by an agent is left alone and shows in the Review Queue instead; ignored assets are skipped; the same host name with a different serial number is an error; cells starting with `=`, `@` or `+`/`-` followed by a letter are refused. Imported devices are Managed with source "imported". An import can be **undone** as a whole from the history: devices it added are removed (unless they have since received an agent) and fields it filled are restored (unless someone changed them afterwards). Procurement columns: `asset_tag` (must be unique in the company; an asset without one gets the next automatic tag), `supplier` (matched by name to an existing supplier; an unknown name is only a note and the text is kept as the vendor), `po_number`, `invoice_number` and `cost` (dropped for roles without `assets.financial.read`), and `contract_number` (links the asset to an existing contract; an unknown number is a note). Undo removes only the contract links that import created. The header `asset_tag` used to fill the employee reference: it now fills the asset tag. Employee name and email columns are dropped for roles without `assets.pii.read`; the cleaned file contents are erased from the database once the import is applied, undone or cancelled, and unconfirmed previews expire after a day.
- **Coverage.** The Dashboard shows **asset scan coverage**: the share of Managed devices with an authorized agent (ignored assets are left out), how many are not scanned, and how many agents have been silent for 7+ days. The **Managed assets not scanned** report (Reports & Analytics, CSV/Excel) lists the devices behind that number, and ISO 42001 evidence includes the same figure.
- **Lifecycle status and documents.** Every asset has a lifecycle status (In stock, Assigned, Transferred, Returned, Pull-out approved, Disposed, Retired). Administrators (`assets.lifecycle`) issue numbered documents under **Lifecycle Documents**, or from the register (select assets, *Issue lifecycle document*): allocation `ALC`, transfer `TRF`, return `RET`, turnover single `TVS` and offboarding `TVO` (all assets of one employee reference), pull-out `PLO` (with validity dates) and disposal `DIS` (reason, optional salvage value, final status Disposed or Retired). Numbers run per company, type and year (`ALC-2026-0001`). Issuing updates every asset on the document in one step (status, holder, location) and refuses invalid moves, for example allocating an asset that is already assigned, or using an asset that is still Discovered. A document is never edited; it can be cancelled with a reason (which does not undo the status change, issue a corrective document instead). Each document has a PDF, created on demand and never stored. Holder names and emails are only stored from, and shown to, roles with `assets.pii.read`; other roles see the employee reference. Disposed and Retired assets are left out of the scan-coverage figures. Migration 013 adds this.
- **Hardware & software inventory.** Each asset can hold hardware details (manufacturer, model, CPU, memory, BIOS, OS build, TPM, Secure Boot), installed software, installed updates, disks, network adapters, BitLocker, antivirus, firewall profiles, listening ports and (optionally) local administrators, shown from the row action **Hardware & software**. Two sources feed it: **collector 2.2.0** sends one snapshot a day (switch off with `"collectInventory": false`; local administrator names are off unless `"collectLocalAdmins": true`; listening ports can be dropped with `"collectListeningPorts": false`), and **scan files** (.json, same layout: `system`, `software`, `patches`, `disks`, `network`, ...) uploaded from the asset or from Import Assets, matched by serial number, machine GUID, then host name (never to an ignored asset). Software that disappears is kept and marked removed. No Windows user names are stored (a `last_logged_user` field in a scan is ignored). Migration 014 adds this.
- **Unattended scan upload.** Devices without a collector can post a scan: create an API token with *Upload hardware & software scans only* (SIEM & Webhooks page), then `POST /api/v1/inventory/upload` with `Authorization: Bearer saip_inv_...` and the JSON scan as the body. The token is stored as a hash, shown once, limited to this one call and to its own company, rate-limited, revocable, and each upload is audit-logged as `token:<name>`. SIEM tokens cannot upload and upload tokens cannot read events. Listening ports and local administrators are only returned to roles with `assets.security.read` (IT and platform administrators). Extra reports: *Lifecycle documents*, *Assets by lifecycle status*, *Installed software*.
- **Import from the old Inventory app (one time).** Restore its dump into the same MariaDB server (`mysql -u root < serviceit_inventory.sql`), then run `php tools\import-inventory.php --tenant=ID --source-db=serviceit_inventory --dry-run` and, when the counts look right, again without `--dry-run`. It imports machines and IT assets as Managed assets with their holder, inventory and lifecycle documents (original numbers kept), reuses assets that already exist (same host name or serial number), skips documents that already exist, and refuses a second run unless `--force`. `--no-admins` leaves out local administrator lists. The old database is only read. It contains real employee data: run it for the right company only, and never commit the dump.
- **Scanning rule.** AI use is only observed on devices with an approved agent. A device without one shows "no agent", meaning it is not scanned, not that it is clean. You can authorize a pending agent from its row.
- **Identity.** Collector 2.1.0 also reports the BIOS **serial number** and Windows **machine GUID**, used to recognise the same device later. They are not user identities. Set `"collectDeviceIdentity": false` in `collector.config.json` to stop sending them. Older collectors keep working and simply report neither.
- **Personal data.** Each asset can hold an employee reference, department, and optionally an employee **name and email**. Name and email are only shown to roles holding `assets.pii.read` (IT administrators and platform administrators; auditors and viewers never receive them). They are entered by an administrator, never collected from the PC, and the audit log records which fields changed but not the values. Windows usernames are still not collected.
- **Compliance readiness (2.3.0).** A Compliance page tracks NIST AI RMF, NIST CSF 2.0 and a Philippine Data Privacy Act (NPC) checklist beside the ISO/IEC 42001 register, with status, owner, evidence and review dates per control, live platform facts as support, CSV export and a Dashboard row. A company is recorded as a personal information controller or processor when it is added. Readiness aid only: not a certification or legal advice. Privacy registers record personal data per AI service, privacy impact assessments, vendors and the data protection officer. A breach and incident register tracks the 72-hour NPC notification clock, with a timeline, reminders and an annual report. A risk register (likelihood x impact, treatment, residual score, acceptance, heat map) and a documented, adjustable scoring method for AI service risk (the built-in weights stay unless changed). Evidence packs freeze the compliance position with a SHA-256 fingerprint, a one-time reviewer sign-off, a printable pack and a trend, and there are compliance, crosswalk, evidence-freshness and incident reports. Migrations 043 to 047 add seven tables and one company column; nothing existing changes. See AdminGuide sections 6c-24 to 6c-28.
- **Upgrading to 2.2.0.** Migrations 011 to 025 only add columns and tables (existing collectors are turned into Discovered assets; nothing is deleted). Roll out the new collector package (2.2.0) to report serial number, machine GUID and the daily inventory snapshot; older collectors keep working. Sizing: imports are limited by PHP `upload_max_filesize` as well as the 5 MB cap.
- **Rollback switch.** Set `'features' => ['assets' => false]` in `config/config.php` to show the old Workstations page again. The data is not changed.

### Asset record, contracts, scans and dependencies (migrations 015 to 025)

- **Asset record page.** Click a device to open `#asset/{id}`. Tabs are grouped: *Overview* (Details, Lifecycle), *Hardware & software*, *Security* (Scans, Services, Certificates, Ports & connections, Accounts), *Operations* (Contracts & Financial, Dependencies, Relationships), *AI*, *Records* (links, History). Tabs you may not see (financial, accounts, security) fall back to Details. Edit at `#asset/{id}/edit`.
- **Details.** Asset tag (unique per company, auto-numbered, optional prefix), manufacturer, model, owner, cost centre, site and room, environment, use policy, sensitivity, risk, purchase, in-service and end-of-life dates, useful life, warranty (expiry is calculated from start and term). **Status, assigned user and location change only through a lifecycle document**, so every change is numbered and audited.
- **Suppliers & Contracts.** Suppliers, contracts (warranty, support, maintenance, lease, software licence) with renewal notice and document link, linked to assets many-to-many. Financial fields (cost, PO, invoice, salvage, depreciation, GL code) need `assets.financial.read`; **book value is calculated**, not stored.
- **Relationships and links.** Parent, child and depends-on relationships (manual or observed) and http(s) links with a label (invoice, PO, warranty certificate). No files are stored.
- **Scans.** Categories: identity, hardware, software, security posture, network, services, certificates, ports, connections, accounts (opt-in). `collector.config.json` keys: `scanPreset` (default `Quick,Security`), `scanIntervalHours` (24), `collectConnections` (true), `connectionIntervalMinutes` (15), `collectAccounts` (**false**). `Scan-Inventory.ps1` accepts `-Scan Quick|Security|Full|<list>`, `-SampleMinutes`, `-IncludeAccounts` and `-DryRun`; add `-Verbose` for progress. A skipped check (for example BitLocker without elevation) is reported with its reason and is not a failure. Private keys, passwords and command lines are never read. **Scan now** on an asset asks the collector to scan at its next check-in.
- **Dependencies.** Listening ports plus owning program become "service runs on device"; connections to another known device become "depends on"; connections to an AI service domain link to the AI register. Edges that stop appearing become stale, not deleted; anything ambiguous stays unmatched. The **impact check** answers "what is affected if this device is down or this certificate expires".
- **Accounts.** Local accounts and administrators are collected only if `collectAccounts` or `-IncludeAccounts` is on, and shown only to roles with `assets.identity.read`. Get a data-protection review before enabling this on staff PCs.
- **Managed vs Discovered** (migration 024). The *Managed vs Discovered* tab on the asset record shows, side by side, the **managed** (authorised) configuration and what the scanner **discovered**: memory, storage, processor, cores, network adapters (MAC), BIOS, OS and version, domain, antivirus, and whether disk encryption, TPM, Secure Boot and the firewall are on, plus a per-device **licensed software** list. Discovered values are read-only; they come only from the collector or an uploaded scan. Managed values change only through a form that requires a **change reference** and a **reason**; each change is stored in the baseline change log (old value, new value, who, when) and in the audit trail. After every scan the platform compares the two: each difference is a flagged **deviation** (severity high, medium or low), audited at once (so it also reaches SIEM and webhook integrations), shown as a red banner on the device, a *Managed state* column on the asset list and a *Needs attention* item on the dashboard. A deviation clears when the device matches again, or when an administrator uses **Accept discovered** (with a change reference) because the change was authorised. Fields left empty in the baseline are not compared; memory and storage allow a small tolerance. Expired licences are always flagged; with *Flag unlicensed software* on, any installed software not in the licensed list is flagged too (a product named `*` with a publisher covers everything from that publisher). Setting the baseline needs the `assets.baseline.write` permission (administrators); everyone with `assets.read` can see it.
- **Network Discovery** (`assets.network.scan`). Administrators record an authorization and approve address ranges (with a probe-rate cap) under *Network Discovery*. From one designated host run `Discover-Network.ps1 -ServerUrl ... -Token saip_net_... [-DryRun]`. It uses ping, the neighbour table, reverse DNS, a short TCP port list and TLS certificate details, only inside approved ranges, and reports devices as **Discovered** assets with source *network*. It never logs in, sends payloads or reads banners.
- **Dashboard and reports.** *Needs attention* gains warranties and contracts expiring in 90 days, certificates expiring in 30 days, risky ports, unexpected local administrators and failed or stale scans. New reports: warranty expiry, refresh forecast, certificate expiry, privileged services, exposed ports, scan problems.
- **Not built yet.** Directory connectors (Entra ID, Active Directory, Google), per-category scan timeouts, a company currency and asset-tag-prefix screen.

## Upgrade

Extract the new release over the old folder **keeping `config/`** (the package contains no config or key), then browse to the site. Because the files are newer than the database, it redirects to `install.php`, which lists the pending migrations; sign in as a super_admin, tick the backup box and click **Upgrade now**. Collectors receive a temporary 503 and retry. Releases add numbered, reversible migrations in `sql/migrations`, so any older install upgrades straight to the newest. CLI: `php tools/migrate.php`. Details in [AdminGuide-README.md](AdminGuide-README.md).

## Operations

| Task | Command |
|---|---|
| Retention purge (daily) | `php tools/purge.php [--dry-run]` |
| SIEM/webhook retries (every few minutes) | `php tools/dispatch-integrations.php` |
| IP ownership map (weekly) | `php tools/refresh-ip-map.php` |
| Add a company | Companies → *Add company*, or `php tools/provision-tenant.php "Name" slug` |
| Reset/clean test data | `php tools/cleandemo.php <slug> [--demo-only] [--yes]` |
| Build a package | `php tools/make-release.php` |

**Back up** the database, `config/config.php` and `config/app.key` (store the key apart from database dumps; it encrypts Google and webhook secrets).

## Security

OWASP-aligned: deny-by-default RBAC, tenant scoping on every query, prepared statements only, CSRF token + Origin check, strict CSP and security headers, Argon2id with lockout and rate limits, `__Host-` HTTPS cookies, secrets encrypted with libsodium, SSRF guard on outbound integrations, formula-injection-safe exports, append-only audit log, least-privilege DB account. Production checklist: HTTPS, `env=production`, `auto_authorize=false`, restricted DB account, delete `config/initial-admin.txt` if present, protect `install.php`. See [AdminGuide-README.md](AdminGuide-README.md) §1 and §10. Report vulnerabilities privately to the maintainers rather than opening a public issue.

## Development and tests

```bash
composer install
php -S 127.0.0.1:8099 index.php          # quick local server (or use XAMPP/Apache)
php tests/run.php                        # regression + security suite (writes test data: use a dev database)
php -l app/Kernel.php                    # lint any file
```
The suite covers ingest, RBAC, tenant isolation, CSRF, injection and audit behaviour. Run it against a development copy, never production.

## Troubleshooting (server)

| Symptom | Check |
|---|---|
| Redirected to `install.php` | not installed, or files newer than the database (upgrade page) |
| `{"error":{"code":"server_error"...}}` | the request id is in the PHP/Apache error log (`[Argus <id>]`) with the real cause |
| 404 on every page | `mod_rewrite` / `AllowOverride All`, correct sub-path |
| Cannot sign in after enabling HTTPS | clear cookies (name becomes `__Host-saip_sid`); make sure PHP sees HTTPS behind a proxy (`trusted_proxies`) |
| Google "state mismatch" | redirect URI in Google Cloud must match exactly; correct server clock; user's email exists in Argus |
| `/auth/google` shows `server_error` | fixed in 2.0.0 (missing `Config` import in `GoogleAuth.php`); if you see it on an older copy, update the files. The real cause is always in the error log under the request id |
| Google `redirect_uri_mismatch` | the redirect URI is `<base_url>/auth/google/callback`, using `base_url` from `config/config.php` (set by the installer) unless overridden in Administration → Authentication. Register exactly that URI in Google Cloud Console (scheme, host, port and path); if you later change the site address, update `base_url` and the Google console |
| Secrets cannot be decrypted | `config/app.key` differs from the one used when they were saved |

## Branding and theme

The console and login page follow the **Service IT+ brand guidelines (2024)**, defined in [branding.md](branding.md). All colours and the font come from CSS custom properties at the top of `assets/app.css`:

| Token | Value | Use |
|---|---|---|
| `--sit-blue` | `#2d307a` | sidebar, login background, buttons, links, headings, tab text |
| `--sit-orange` | `#f16a21` | active menu item, tab underline, link hover, accents |
| `--sit-grey` | `#979897` | neutral and chart series |
| `--sit-gradient` | lavender `#b9b6dd` to blue to orange to amber `#f79021` | login mark and highlights |
| `--font-primary` | Poppins, Arial fallback | all text |

The logo is `assets/logo.png` (transparent PNG). It appears on the login page and, on a white plate, in the sidebar; the collapsed icon rail shows a small orange badge instead. Green and red status colours are kept on purpose because they mean OK and failed. To retheme, change the tokens only; do not hard-code colours elsewhere.

## Repository layout

```
index.php            front controller (Slim 4) and install/upgrade gate
install.php          web installer and upgrader
VERSION              release version (compared with config/installed.lock)
app/                 Kernel, Modules/*Module.php, Middleware, Security, domain services, Installer
assets/              console UI (grid, registry, reports, admin, integrations), app.css brand tokens, logo.png
branding.md          Service IT+ brand and theme standard
config/              config.example.php, rbac.php (instance files are git-ignored)
collector/           Windows collector, Sysmon installer and configs, uninstaller
sql/                 schema.sql, catalog_seed.sql, migrations/, AI service data
tools/               CLI: migrate, create-admin, load-*, cleandemo, purge, make-release ...
tests/               run.php (server suite), Test-Ingest.ps1
docs/REFERENCE.md    API, RBAC, SIEM/webhooks, Sysmon reference
AdminGuide-README.md production go-live and administration guide
```

## Licence

No licence has been chosen yet. Add a `LICENSE` file before publishing publicly.
