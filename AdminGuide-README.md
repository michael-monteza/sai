# Argus Administrator Guide

*See everything. Miss nothing.*

Argus: installation, production go-live checklist, daily operations and recovery.
Stack: PHP 8.2 or newer (developed on 8.4), MariaDB/MySQL, Apache (mod_rewrite, mod_headers), Slim 4, Sysmon + PowerShell collector on Windows workstations.

---

## 1. Read this first: production go-live notes

Do these **before** real users or workstations touch the system.

| # | Item | Why |
|---|------|-----|
| 1 | Set `'env' => 'production'` (or env var `SAIP_ENV=production`) in `config/config.php`. | Turns off development behaviour and verbose errors. |
| 2 | Serve over **HTTPS only** (valid certificate) and redirect HTTP to HTTPS. | Session cookies become `__Host-` + `Secure`; collectors send keys and data. Never run production on plain `http://`. |
| 3 | Set `'auto_authorize' => false`. | Each new workstation stays *Pending* until an administrator authorizes it. |
| 4 | Create a **least-privilege database account** and stop using `root`: `php tools\db-grants.php saip_app` (section 4). | Limits the damage of an application bug; makes `audit_logs` append-only. |
| 5 | **Delete `config/initial-admin.txt`** after first login and change that password. | It holds the first admin credentials in clear text. |
| 6 | **Back up `config/app.key` separately and securely.** | Encrypts stored secrets (Google client secret, webhook/SIEM tokens). If it is lost those secrets cannot be recovered and must be re-entered. If it leaks, rotate every stored secret. |
| 7 | Remove the unused folders `legacy/`, `legacy-v1/`, `sidebar-component.html` and `tests/` from the production server (keep `dist/` only if you want the zip on disk). | Smaller attack surface. `.htaccess` already blocks web access to `app config sql tools tests vendor legacy legacy-v1 src dist`, but do not rely on that alone. |
| 8 | Prefer an Apache document root where **only** `index.php` and `assets/` are public; otherwise keep the shipped `.htaccess` and confirm `AllowOverride All`. | See the lock-down check in section 3. |
| 9 | Set `trusted_proxies` only if Argus sits behind a reverse proxy/load balancer; leave it empty otherwise. | Otherwise client IPs in audit/lockout can be spoofed via `X-Forwarded-For`. |
| 10 | Keep `integrations.allow_private` and `allow_http` **false**. | Blocks SSRF to internal addresses from webhooks/SIEM. Enable only for a named internal SIEM, knowingly. |
| 11 | Do **not** load demo data (`loaddemodata.php`) in production. If it was loaded: `php tools\cleandemo.php <slug> --demo-only --yes`. | Demo workstations/events pollute reports. |
| 12 | Create the scheduled jobs: retention purge, integration dispatcher, IP-map refresh, database backup (section 7). | Without them logs grow without limit and SIEM delivery is not retried. |
| 13 | Run `php tests\run.php` **against a staging copy**, never production. | The suite writes and removes data. |
| 14 | Keep the server and workstations on NTP. Times are stored in UTC and shown in each user's browser time zone. | Correct event ordering and reports. |

---

## 2. Requirements

- **Server:** PHP 8.2+ (8.2, 8.3 and 8.4 are supported) with `pdo_mysql`, `sodium`, `mbstring`, `openssl`, `curl`; MariaDB 10.6+ or MySQL 8; Apache 2.4 with `mod_rewrite` and `mod_headers`; Composer (build step only); outbound HTTPS if you use Google sign-in or SIEM/webhooks.
- **Workstations:** Windows 10/11 or Server 2016+, PowerShell 5.1+, local Administrator for installation, network access to the Argus address.
- **Sizing:** each monitored workstation produces tens to a few thousand DNS events per day. Plan database disk accordingly and set retention (section 7).

---

## 3. Install on the production server (web installer)

1. **Get the package.** Build it once with `php tools/make-release.php` (creates `dist/saip-<version>.zip`, already containing `vendor/`; it never includes `config.php`, `app.key` or your data). The ordered build, deployment, upgrade and rollback procedure is in `docs/DEPLOYMENT.md`.
2. **Extract** it into the web folder (for example `/var/www/html/saip`). Make the `config/` folder writable by the web server user:
   `sudo chown -R www-data:www-data /var/www/html/saip/config` (you can tighten it again afterwards: `chmod 750 config`).
3. Make sure Apache has `mod_rewrite` and `mod_headers` and `AllowOverride All` for the folder, and that the site has a valid HTTPS certificate.
4. **Browse to `https://your-host/saip/install.php`.** (Any other page redirects there until installation is done.) The wizard has five steps:
   - **Requirements:** PHP version and extensions, `vendor/`, writable `config/`. Fix anything marked MISSING and reload.
   - **Site:** the address people will browse to (pre-filled; used for collector download links and Google sign-in), environment, optional trusted proxy IPs.
   - **Database:** either *create the database and a restricted application account for me* (enter a MySQL/MariaDB administrator login once; it is **not stored**), or *use a database and account I already created*. **Test connection** shows the server version and whether a Argus database is already there.
   - **Data:** *Fresh install*, *Fresh install with demo data* (not for production), or *Use existing data (upgrade / migrate)* when the database already holds an earlier Argus install. Nothing is erased unless you type the database name to confirm a fresh install over existing tables.
   - **Company and administrator:** company name and the first platform administrator (password policy enforced).
5. The wizard creates the database, tables, template catalogue and all migrations, applies least-privilege grants, writes `config/config.php` and `config/app.key`, creates the company and administrator, optionally loads the Top-100 and well-known AI registry (or demo data), and locks itself (`config/installed.lock`).
6. The last page shows the **collector enrollment key once**. Copy it. Then sign in.

**While the wizard is open anyone who can reach the URL can run it.** Install on a private network or restrict `install.php` by IP in Apache until it finishes. After the lock it only offers the upgrade page (which needs a super administrator login). Tick *Delete install.php* if you do not want even that.

Manual alternative (no browser): `config/config.example.php` to `config/config.php`, then the CLI tools (`php tools/migrate.php`, `provision-tenant.php`, `create-admin.php`, `load-top100.php`, `load-known-ai.php`, `db-grants.php`), and create `config/installed.lock` containing the JSON `{"version":"<contents of VERSION>"}`.

**What the wizard writes to `config/config.php`** (`env`, `base_url`, database host/port/name/user/password/`ssl_ca`, `auto_authorize=false`, `integrations` SSRF guard, `trusted_proxies`). It is mode 640; never commit it.

**Apache checklist**
- Virtual host with TLS; HSTS once HTTPS works everywhere: `Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"`.
- If Argus is in a sub-path, the collector `serverUrl` must include it (the downloaded package already does, from the address you entered).
- Open the Argus port in the firewall for workstation subnets only.

**Verify the lock-down.** Each of these must return 404/403, never content:
`/config/config.php`, `/config/app.key`, `/app/Kernel.php`, `/sql/schema.sql`, `/composer.json`, `/README.md`, `/AdminGuide-README.md`, `/tools/migrate.php`.

## 4. Database least privilege

The web installer does this for you when you choose *create the database and a restricted application account*. The commands below are for manual setups or to repair grants.

```
CREATE USER 'saip_app'@'localhost' IDENTIFIED BY '<long random password>';
GRANT SELECT, INSERT, UPDATE, DELETE ON saip.* TO 'saip_app'@'localhost';   -- temporary; db-grants narrows it
php tools\db-grants.php saip_app localhost        (run with the admin DB account configured)
```
Result: normal tables get select/insert/update/delete, `audit_logs` becomes **select + insert only** (append-only), `schema_migrations` is read-only, and the account cannot alter the schema.
Re-run `db-grants.php` after every upgrade that adds tables. Run `migrate.php` with the **admin** account, not `saip_app`.

---

## 5. First-day configuration (in the console)

1. **Sign in** as `admin`, change the password, delete `config/initial-admin.txt`.
2. **User Management**: create named accounts. Roles:
   - `super_admin`: platform owner (all companies, settings, integrations, user admin)
   - `it_admin`: full control of one company
   - `auditor`: reads everything including the audit log, changes nothing
   - `viewer`: dashboards and reports only

   Give each person the lowest role that works; avoid shared accounts. Accounts lock out after repeated failures.
3. **Companies**: add each customer. Each has its own enrollment key, data, users and registry; cross-company access is blocked by design.
4. **AI Services & DNS Registry** / **Inventory**: review the loaded services, **Sanction** the tools the company allows, set owners, data class and risk. Anything detected and not sanctioned is reported as Shadow AI.
5. **Settings, Google authentication** (if used): create an OAuth client in Google Cloud, set the redirect URI exactly as shown in the console (HTTPS), enter the client ID/secret, and make sure each person's Argus account email matches their Google email. Keep a local `super_admin` password account as break-glass.
6. **Integrations (SIEM / webhooks)**: add destinations, use *Test*, check the delivery log. Webhooks are HMAC-signed (`X-SAIP-Signature`); store the secret at the receiver.
7. **Settings, Retention**: set `retention_events_days`, `retention_discovery_days`, `retention_heartbeat_days` (0 = keep forever; heartbeats default to 90).
8. **Collectors & Monitoring**: create the enrollment key (shown once) and use **Download collector package** for deployment.
9. **Assets & Workstations**: as collectors enroll they appear as *Discovered*. Decide for each: **Adopt** (managed), **Link** (it is a device you already have, see the Asset Review Queue) or **Ignore** (hidden, not deleted). Authorize the agent from the row if it is still pending.
10. **Import Assets** (optional): download the template, fill in your device list, upload, check the preview, then confirm. Use **Lifecycle Documents** to issue allocation, transfer, return, turnover, pull-out and disposal forms.

---

## 6. Deploying collectors to workstations

The full step-by-step is in the in-app **Getting Started, Install the collector on workstations**. Summary:

1. Console, **Collectors & Monitoring, Download collector package** (`SaipCollector.zip`; it contains the server address, never the key).
2. On each workstation: extract, open PowerShell **as Administrator** in the folder, then
   ```
   Set-ExecutionPolicy -Scope Process Bypass -Force
   .\Install-Collector.ps1 -ServerUrl https://your-host/api/v1 -EnrollmentKey <key>
   ```
   (`-AllowInsecureHttp` is for labs only, never production.)
3. The installer copies itself to `C:\Tools\SaipCollector`, installs/repairs Sysmon (and proves it logs DNS), sets Chrome/Edge/Brave/Firefox machine policies so browser lookups become visible, enrolls the PC and schedules the collector every 5 minutes as SYSTEM. It ends with an OK/ATTENTION summary.
4. Console, **Collectors & Monitoring**: **Authorize** the PC (Pending to Authorized).
5. Verify on the PC: `C:\Tools\SaipCollector\Show-SysmonDns.ps1 -Match 'chrome|msedge'`. In Argus the workstation appears under **Workstations** within a few minutes.
6. Mass rollout: GPO startup script, Intune or SCCM running the same command as SYSTEM. Use a pilot group first.

Notes for IT:
- Browser policy changes take effect when the browser next starts (`-RestartBrowsers` forces it; unsaved browser work is lost).
- The policies disable the browser's built-in DNS / DNS-over-HTTPS on managed PCs. Tell your security and network teams. `Uninstall-Collector.ps1` restores the previous values.
- ChatGPT and Gemini share CDN IP ranges with other sites, so they are detected by DNS only. The optional network-connection mode (`-EnableNetwork`) helps only for services on dedicated IPs.
- The enrollment key only registers a PC; each PC then gets its own private key. If a PC is lost or retired, delete/revoke it in the console.
- Collector 2.2.0 also sends a daily hardware/software snapshot and the BIOS serial and machine GUID. Switches in `collector.config.json`: `collectInventory`, `collectListeningPorts`, `collectDeviceIdentity` (default on) and `collectLocalAdmins` (default off).
- Devices that cannot run the collector: copy `Scan-Inventory.ps1` from the package and run it there (`-ServerUrl` + `-Token` to upload, or `-OutFile` to produce a file for the console's *Upload scan file*). It does not install anything or run in the background.
- Update by running `Install-Collector.ps1` from a newer package (the existing config is kept). Remove with `Uninstall-Collector.ps1 [-RemoveSysmon] [-RemoveData]`.

---

### 6a. Asset register, lifecycle and inventory (2.2.0)

- **Roles.** IT administrators manage assets, imports and lifecycle documents. Auditors and viewers can read assets and documents. Employee names and emails (`assets.pii.read`) and listening ports / local administrators (`assets.security.read`) are shown to administrators only.
- **Agents stay Discovered until you adopt them.** Use *Adopt as managed*, *Link* (Review Queue) or *Ignore*. Coverage on the dashboard counts only Managed devices with an authorized agent.
- **Collector 2.2.0** sends a daily hardware and software snapshot. In `collector.config.json`: `collectInventory` (default true), `collectListeningPorts` (default true), `collectLocalAdmins` (default **false**: it records account names; enable only if your policy allows).
- **Devices without a collector** can post scan files: create a token under SIEM & Webhooks with *Upload hardware & software scans only*, then `POST /api/v1/inventory/upload` with `Authorization: Bearer saip_inv_...` and the JSON scan as the body. The token cannot read anything, only add scans to assets of its own company; revoke it from the same page. Large files may also need `upload_max_filesize` raised for browser uploads.
- **One-time import of the old Inventory app:** `php tools\import-inventory.php --tenant=ID --source-db=NAME --dry-run`, then without `--dry-run`. The old data contains real employee records: import into the right company only and keep the dump out of source control.

### 6b. Asset record, scans, discovery and navigation

- **New roles and permissions.** `assets.financial.read` (cost, PO, invoice, book value), `assets.identity.read` (local account names), `assets.security.read` (ports, connections, local administrators), `assets.network.scan` (Network Discovery) and `assets.pii.read` (employee names and emails) are given to IT administrators and platform administrators. Auditors and viewers do not receive them. Tabs a role cannot read are hidden.
- **Upgrade.** Migrations 015 to 024 only add columns and tables. Back up first, then run the installer's upgrade step. Roll out collector package 2.3.0 for services, certificates and connection summaries.
- **Collector switches** (`collector.config.json`): `scanPreset` (`Quick,Security`), `scanIntervalHours` (24), `collectConnections` (true), `connectionIntervalMinutes` (15), `collectAccounts` (**false**, records account names: enable only with a data-protection review).
- **Network Discovery.** Under *Network Discovery* record who authorised the scan and approve each address range (set a probe-rate cap). Create an API token of the network discovery type, then on ONE designated host run `Discover-Network.ps1 -ServerUrl <url> -Token saip_net_... -DryRun`, and again without `-DryRun`. It never goes outside approved ranges. Found devices appear as **Discovered** assets (source *network*), never as Managed, until you adopt them.
- **Suppliers & Contracts.** Enter suppliers and contracts, then link them to assets. Dashboard *Needs attention* warns 90 days before warranties and contracts end.
- **Navigation.** Records and forms are pages with a Back link, and a page with unsaved edits asks "Discard changes?" before you leave. Only deletions and that prompt use a pop-up. Show-once secrets (API token, signing secret, collector API key, enrollment key) appear on their own page: copy before leaving, they cannot be shown again. Asset and service pages have addresses you can bookmark or send to a colleague (`#asset/12/security`, `#service/5/events`).
- **Day to day.** Failed or stale scans appear on the Dashboard and on the asset's *Scans* tab; open *Scan now* on the asset to request a fresh scan.

### 6c. Branding

The console uses the Service IT+ brand (blue `#2d307a`, orange `#f16a21`, grey `#979897`, Poppins). Colours are tokens at the top of `assets/app.css`; the logo is `assets/logo.png`. To change the logo, replace that file (transparent PNG, about 329 x 61 px). No restart or migration is needed; hard-refresh the browser after a change. See [branding.md](branding.md).

### 6c-2. Downloads (agents, scanners, Active Directory export)

Open **Downloads** (Integrations). *Download* gives the scripts with no key. *Download, ready to connect* creates a new key and puts it in the file with this server's address, so the agent needs nothing typed: run `Install-Collector.ps1` for the collector, `Scan-Inventory.ps1` for a one-off scan, `Discover-Network.ps1` for discovery (from one host). The file is a secret: keep it only where it is used and delete it afterwards. Lost it? Revoke the token named "Download ..." under SIEM & Webhooks; the enrollment key is replaced under Collectors & Monitoring. The Active Directory export needs no key.

### 6c-3. Module licence per company

Platform administrators decide which modules each company may use: **Companies > Modules** (Assets & Workstations, Shadow AI, Services discovery, Governance & Compliance, Integrations, Security posture, Reports). A module that is off disappears from the menu and its API answers `403 module_not_licensed`; the data is kept. An optional last day switches the module off automatically. Existing and new companies start with every module on. Users, Companies, Audit Log, Settings and the dashboard are always on. Roles still apply on top: a user needs the module licensed **and** the role permission. The page also shows a read-only role-by-module table. Changes are audited (`tenant_modules_updated`).

### 6c-4. Asset types

Every asset has one **type** from a fixed list of 12 categories and 38 types (Computers, Mobile devices, Network, Storage, Printing and scanning, Peripherals, Telephony, Security devices, Power and environment, IoT and OT, Software and cloud, Other). The Assets page shows an icon and the type name, category buttons with counts, a Type filter column and a bulk **Set type**. **Asset Types** (menu) lists every type with its count; the Overview shows assets by category. Older free-text types are classified automatically (for example Desktop becomes Workstation); text that matches nothing stays **Unclassified** with its old text until you set a type. Import Assets accepts type names and aliases (for example Notebook, Wi-Fi AP). Edit the list in `config/asset_types.php`.

### 6c-5. Automatic type detection

After every device scan and network discovery run, each asset whose type was not chosen by a person gets the type of the best matching rule (model, manufacturer, machine type, operating system, MAC address start, host name word, open port). These show as **(guess)** with the rule as a tooltip. Choosing a type on the asset (or **Set type**) locks it; detection never overwrites it. **Asset Types > Detection rules** lists the built-in rules and lets an administrator add, turn off or delete the company's own (priority 100 and up wins over built-in) and **Run detection now**. Imported assets that already have a type are not changed. Built-in rules are in `config/type_rules.php`. There is no built-in MAC vendor list: add the vendor prefixes you know as MAC rules.

### 6c-6. Discovered services

**Discovered Services** (menu) lists services recognised on devices: a library of 35 rules reads what scans already collect (Windows service names, listening ports with their process, installed software). Each suggestion shows its evidence and a confidence (**high** = a service or role, **medium** = software or a port with its process, **low** = a bare port; two kinds of evidence raise it one level). Review them: **Accept**, **Dismiss** or bulk; a dismissed one stays dismissed, an accepted one that is no longer seen is kept and marked NOT SEEN. Detection runs after every scan, or **Run detection now**.

An opt-in scan category, **roles**, also reads installed Windows features, IIS sites (name, state, bindings), **share names** (not paths), DHCP scopes and DNS zones, each with its own timeout and cap. It is off by default at two levels: the agent must ask for it (`"collectRoles": true` in the collector config, or `Scan-Inventory.ps1 -IncludeRoles`) and the company must switch on **Store server roles, shares and zones** on the same page. Switching it off deletes the stored data. The module can be licensed per company (Companies > Modules: Services discovery).

### 6c-7. Business services and the service map

**Business Services** (menu) holds the services the business runs, the applications and components inside them (**Part of**), an owner and a criticality. Open a service to bind devices to it with a **role** (web, application, database, cache, messaging, storage, directory, network, backup, other), optionally with port and process, or use **Accept and add to a business service** on Discovered Services to accept detected services and bind their devices in one step (the role comes from the service type). The service page draws a map (roles and devices; observed dependencies as dashed lines). A device that is the **only one in its role** within a service (including its applications) is marked **single point of failure**. Each asset has a **Business services** tab (Operations group) showing what it runs and **If this device is down**: *outage* (it is the only device in a role), *degraded* (others remain) or *indirect* (a device that depends on it runs the service). **Export CSV** gives service, device, role, port, process and single point of failure. Part of the Services discovery module licence.

### 6c-8. Warranty and end-of-life

**Warranty & End-of-life** (menu) shows tiles and lists for managed devices: warranty ended or ending, hardware past its end-of-life date (set on the asset, or in-service date plus useful life), and devices running an **operating system or software past end of support**. Operating-system and software dates come from a bundled reference list (Windows 7, 8.1, 10, Server 2008 to 2025, SQL Server 2012 to 2019, Office 2013/2016/2019, Exchange 2013/2016/2019) and from your own entries on the **Reference dates** tab, which win over the bundled ones. **The bundled dates are reference values: verify them on the vendor's lifecycle page, they differ by edition and vendors change them.** The Overview shows an attention item, and the report **Operating systems and software past or near end of support** exports the list.

**Alerts:** the daily job `php tools/lifecycle-alerts.php` (add `--dry-run` to preview) sends a `lifecycle.expiring` event to your SIEM / webhooks when a stage is reached (warranty 30 days and ended, device end of life 90 days and ended, OS or software 180 days and ended); each stage of each item alerts once. A company with no active integration or API token is skipped and nothing is marked as sent, so alerts start when one is added.

### 6c-9. Contract renewals and vendors

**Suppliers & Contracts** (menu) has three tabs. **Contracts** lists every contract; open one to set its end date, **renewal notice (days)**, **renewal status** (Active, Renewing, Renewed, Cancelled), whether it **renews automatically** and who handles it (a name or team, not a login). **Renewals** is the calendar: tiles for contracts that ended without renewal, reached their notice date (end date minus notice days), end within 30 days or within 31-90 days, then the contracts grouped by the month they end. Use the look-ahead list for 90 days to 2 years. On each row: **Renew** (enter the new end date, and the new cost if your role may see money; the status goes back to Active and reminders start again for the new date), **Mark renewing**, or **Not renewing** (marks it Cancelled, which takes it off the calendar and stops reminders). **Vendors** is the vendor register: category, status (Active, Under review, Inactive), risk (Low, Medium, High), next review date with an overdue / due-soon mark, and the next contract end per vendor.

**Reminders:** the daily job `php tools/contract-alerts.php` (add `--dry-run` to preview) sends a `contract.renewal` event to your SIEM / webhooks when a contract reaches its notice date, when it ends within 30 days, and when it ended in the last 30 days without being renewed (not for automatically renewing contracts). Each stage of each end date is sent once, and a company without an active integration or API token is skipped. The dashboard's "contracts ending within 90 days" item ignores cancelled contracts. Needs `assets.read` to view and `assets.write` to change; amounts need `assets.financial.read`.

### 6c-10. Purchasing: requests, orders and receiving

**Purchasing** (menu) follows hardware from need to shelf. **Requests:** anyone who can edit assets submits a request (what, type, quantity, needed-by date, justification, estimated cost per unit for roles that may see money). A person with the lifecycle permission approves or rejects it, with a note; **nobody can decide on their own request**. **Purchase orders:** create one from an approved request (its details fill the first line) or from scratch with up to 50 lines (item, type, manufacturer, model, quantity, unit cost), a supplier from the Suppliers & Contracts vendor list and an expected delivery date. The PO number is generated (PO-00001) unless you type your own. **Place order** makes it waiting for delivery; an order with nothing received can be cancelled, which puts its request back to Approved. **Receive:** choose the line, the quantity that arrived, the date and, optionally, one serial number per line. Every unit received becomes a managed asset **in stock**, tagged, typed, with the supplier, PO number, purchase date and unit cost filled in (its name is its tag until a scan or a person renames it) and shown as PURCHASED in the register. Serial numbers already in the register are refused. Receiving the last unit marks the order Received and the request Fulfilled. Open an order to see its lines, receipts and the assets it created. Needs `assets.read` to view, `assets.write` to request, order and receive, `assets.lifecycle` to decide on requests; amounts need `assets.financial.read`. Stock levels, leases, audits and disposal follow in Phase 5.

### 6c-11. Stock, leases, audits and disposal

**Stock & Audit** (menu) has four tabs. **Stock** shows, per asset type, how many managed assets are in stock against a **minimum** you set (assigned, returned and disposed assets do not count as stock); a type below its minimum shows how many are short, and the dashboard lists the count. **Leases** lists contracts of the type Lease with the devices they cover, the days left, what happens **at the end** (return, buy out, extend; set on the contract, with the buy-out cost for roles that may see money) and a NOT DECIDED mark until someone chooses. **Audits** are physical stocktakes: *Start an audit* takes a snapshot of the managed assets in a location and/or department (not disposed or retired, up to 5000); open it and mark items **Found**, **Found elsewhere** (say where) or **Missing**, in bulk. Closing an audit needs the lifecycle permission; unchecked items stop the close unless you confirm they count as missing. An audit never changes the assets: act on the missing and moved items with a lifecycle document or by editing the asset. **Disposals** lists every asset marked Disposed (by a disposal document) with its disposal record: method (recycled, sold, donated, destroyed, returned to vendor), date, whether data was wiped, certificate or receipt reference, and sale proceeds for money roles. A device cannot be recorded as sold without confirming the data wipe, and disposed assets with no record are listed first and counted on the dashboard. Needs `assets.read` to view, `assets.write` for minimums and audit checks, `assets.lifecycle` to close audits and record disposals.

### 6c-12. Signed licence file and asset limit

A company can be tied to a **signed licence file**. Without one nothing changes: the company uses only the module switches of *Companies > Modules* and has no asset limit. With one, the file says which modules the company may use, how many **managed assets** it may have (managed, not disposed or retired; discovered and ignored assets are free), when it expires and how many **grace days** follow the expiry. Only the platform administrator installs it: *Companies > Modules > Licence file > paste the file > Install licence*. The company name inside the file must equal the company name exactly (case is ignored), the signature must verify and the file must not be expired.

- **While active or in grace:** only the licensed modules work (the switches can still restrict further; a module that is off because of the file shows NOT IN LICENCE FILE). The asset limit refuses *new* managed assets (adopting from Discovered, importing, receiving purchased hardware) with a message that says how many are licensed and in use; existing assets are never touched, and ignoring or disposing still works at the limit.
- **After expiry and grace:** every licensed module is off. Users, companies, audit and settings stay reachable so a new file can be installed over the old one.
- **Dashboard:** *Needs attention* warns 60 days before expiry and when the limit is 90% used.
- **No verification key, or a different one:** the stored file is shown as CANNOT BE VERIFIED and has no effect.

**Issuing (by whoever sells the licences, on their own machine, not on a customer server):** run `php tools/licence-keygen.php <path>` once. It writes the private key to that path (keep it safe: it is the only thing that can create licences, and `.gitignore` already skips `licence-private*.key`) and the public key to `config/licence-public.key`; copy that public key file, or set the `SAIP_LICENCE_PUBLIC_KEY` environment variable, on every server. Then for each customer: `php tools/licence-issue.php --key=<private key file> --company="Company name" --id=LIC-2027-001 --modules=assets,services,reports --assets=500 --expires=2027-12-31 --grace=14 --out=company.licence.json`. Modules are listed in `config/modules.php`; leave out `--assets` for no limit and `--expires` for no expiry. Replace a licence by installing a new file; remove one with the Remove button. Installing and removing are audited (licence id, modules, limit and expiry; never the file).

### 6c-13. Sites, rooms and racks

**Sites & Racks** (menu) records where equipment is. Create **sites** (name, address), **rooms** in a site (name, floor) and **racks** in a room (name, 1-60 units, 42 by default). Open a rack to see it drawn from the top unit down, **Place a device** (choose the device, its lowest unit and its height in units) and **Remove** a device from the rack. A device must fit inside the rack and cannot overlap another; the message names the device in the way. Placing a device in a rack also puts it in that rack's room. **Put assets here** on a room assigns assets to the room by a checklist (a device that was in a rack of another room leaves that rack). **Create from asset text** turns the free-text *site* and *room* already written on assets into site and room records and links those assets; running it again changes nothing and it never renames or deletes. Deleting is refused while something is inside: a site with rooms, a room with racks. Deleting a rack leaves its devices in the room; deleting a room leaves its assets in the register without a room. A rack cannot be made smaller than its highest mounted unit. Needs `assets.read` to view and `assets.write` to change.

### 6c-14. IP address management

**IP Addresses** (menu) lists the **subnets** of the company and what is known about the addresses in them. Add a subnet with its network in CIDR form (an IPv4 network from /16 to /30 written with its network address, for example `10.1.2.0/24`), a name, an optional site (from Sites & Racks), VLAN, gateway, DHCP range (both ends) and purpose. Subnets of one company cannot overlap; the message names the one in the way. Nothing here scans the network: the addresses come from the **adapters reported by device scans** and from **network discovery** hosts, read when you open the page. For each subnet the list shows how many addresses are seen, how many are reserved, the share of usable addresses, and **conflicts** (one address claimed by two or more different devices). Open a subnet to see every address seen or reserved (state *In use*, *Conflict* or *Reserved*, the device, what saw it) and the **free ranges**: the network address, the broadcast address and the gateway are never offered, and the DHCP pool is shown as its own range. **Reserve an address** documents a static or held address with a label and an optional device; it is refused when a scan sees a different device using it. **Release** removes a reservation. **Addresses in no subnet** lists addresses seen by scans or discovery that fall in none of your subnets, grouped by /24, with *Create subnet* prefilled; self-assigned 169.254 addresses are left out. The dashboard warns about address conflicts and about subnets 90% full or more. Deleting a subnet removes its reservations only. Needs `assets.read` to view and `assets.write` to change.

### 6c-15. Health & Alerts

**Health & Alerts** (menu) turns what scans and discovery already collected into alerts. Nothing probes a device. A **rule** watches one thing against a threshold:

| Watches | Threshold | Meaning |
|---|---|---|
| Device silent | hours | A managed device has not been heard from (collector check-in or latest scan) for that many hours. Devices never scanned are not counted. |
| Low disk space | % free | A disk reported by a scan has less than that percentage free. |
| Subnet filling up | % used | A subnet on **IP Addresses** has that share of its usable addresses seen or reserved. |
| Failed scan categories | count | A device has at least that many scan categories whose last run failed. |

A rule can be limited to one asset type, has a severity (info, warning, critical) and can be switched off. **Create suggested rules** adds one rule per watch (3 days silent, 10% free, 90% used, 3 failed categories) for a company that has none.

**Run now** (or the scheduled job) evaluates every enabled rule: each offender gets one alert, an alert stays open while the problem lasts, and it **resolves by itself** when the problem clears. A problem that comes back opens a new alert. **Acknowledge** marks that someone is on it; it does not hide the alert and it still resolves on its own. Turning a rule off or deleting it resolves its alerts. Resolved alerts stay listed for 14 days.

New alerts are sent to **SIEM & Webhooks** as the `monitor.alert` event (rule, metric, severity, subject, message). The dashboard shows the number of open alerts. Role permissions: everyone with `assets.read` sees the page; `assets.write` (IT administrator) creates rules, runs them and acknowledges or resolves alerts.
### 6c-16. Report Builder and My Board

**Report Builder** (menu, under Dashboard) keeps your own versions of the catalogue reports from **Reports & Analytics**. A saved report is built on one catalogue report and stores:

- the **columns** to keep (by key, comma separated; the form lists the keys available for the report),
- up to five **filters**, one per line as `column | condition | value`, with the conditions `contains`, `equals`, `not_equals`, `gt` (is more than), `lt` (is less than), `empty`, `not_empty`,
- a **sort** column and direction, the **days** the report covers and the **most rows** to keep (up to 1000).

Click a saved report to run it; export it as CSV or Excel (exports are audited). A saved report reads exactly the rows of the report it is built on, so it never shows more than that report: a role that may not run the base report (security detail, identity, financial) cannot list or run a saved report built on it and sees a "your role may not see this report" tile. Saved reports are shared with the whole company.

**My Board** shows figures **pinned** from saved reports: the number of rows, the total of a numeric column, or the first five rows. Tiles are worked out each time the page opens (nothing is stored), are the same for everyone in the company, and can be moved or removed. A board holds up to 24 tiles; deleting a saved report removes its tiles.

Permissions: `reports.read` (every role) sees, runs and exports; `reports.write` (IT administrator) creates, edits and deletes saved reports and pins or removes tiles. Saving, deleting, pinning and unpinning are audited.
### 6c-17. SNMP discovery

**SNMP Devices** (menu, next to Network Discovery) finds switches, routers, firewalls, printers, UPS units and storage boxes that answer SNMP. It needs no PHP extension and changes nothing on a device: it sends **SNMP v2c GET** requests for a few standard values (name, description, object ID, uptime, location, interface count and, where the device supports it, serial and model).

1. **New target:** a private IPv4 range (/20 to /30, written with its network address), the **read-only community** and **who authorised** polling that range. The community is stored encrypted, is never shown again and never appears in the audit log; leave it empty when editing to keep the stored one. Public, loopback and link-local ranges are refused.
2. **Poll now** polls a target of up to a /24 immediately. Larger ranges, and the regular run, use the scheduled job `php tools/snmp-poll.php` (`--dry-run` lists what answers and stores nothing).
3. **What happens to an answer:** it is matched to an existing asset by an address that belongs to exactly one asset, then by serial number; otherwise a **Discovered** asset is created (source "network") for review, named from the SNMP name or the address. Vendor comes from the device's enterprise number (for example 9 is Cisco) and the asset type from the existing detection rules. Empty fields of a matched asset (manufacturer, model, serial) are filled; nothing already filled is overwritten.

Not covered: SNMP v1 and v3, traps, and walking tables (such as the full interface list or ARP table). Devices with SNMP disabled, or with a different community, simply do not answer. Role permission: `assets.network.scan`, the same as Network Discovery.
### 6c-18. Asset Map and Network Map

**Asset Map** (menu) shows your sites on a world map. Each marker is a site; its number is the assets placed in that site's rooms, and its colour shows open **Health & Alerts** for those assets (green none, amber some, red critical). Click a marker for the site's rooms, racks, subnets and alerts. A site gets a position from its **Latitude / Longitude** (Sites & Racks > edit site) or, for sites not yet placed, the **Place** button on this page and a click on the map. **Remove position** clears it. Positions are optional and only used for the map.

The map pictures are plain tiles that **your browser** loads from OpenStreetMap by default; only the tile positions and this console's address (as the referrer, which OpenStreetMap requires) are sent there, never site names, addresses or assets. To use another tile server (for example one inside your network) set `map.tile_url` in the configuration to an address with `{z}`, `{x}` and `{y}`. If tiles cannot load, the markers still work on a plain background.

**Network Map** (menu) draws each **subnet** from IP Addresses as a hub (its percentage is how full it is; red outline: address conflict, amber: 90% full or more) with the **devices** seen in it around it. Devices come from scans, network discovery and SNMP; a device in two subnets is drawn in the first and joined to the second by a dotted line. Lines between devices are the **observed dependencies** (blue, with the port in the tooltip) and **manual "depends on" links** (purple, dashed). Click a device to dim everything except it and what it depends on or is depended on by, with the lists in the side panel and a link to its Impact tab. Use the subnet filter (or `#netmap?site=ID` from the Asset Map), **Find a device** by name or address, and the links switch. Drag to pan, scroll to zoom. A device with an open alert has a red outline; dashed outline means Discovered and not yet adopted. Up to 300 devices are drawn. The page only draws what other pages already store and never scans the network. Permission: `assets.read`.
### 6c-19. Menu groups, licensing and roles

The menu is grouped by what each page belongs to, so it lines up with the **modules** a company is licensed for (Companies > Modules) and the **roles** that use them:

| Group | Pages | Licensed module |
|---|---|---|
| Overview | Dashboard | always on |
| Shadow AI | AI Fleet Inventory, Domain Discovery, AI Services & DNS Registry, Risk Matrix & Engine, AI Adoption | Shadow AI |
| Assets | Assets & Workstations, Asset Review Queue, Asset Types, Import Assets, Lifecycle Documents | Assets & Workstations |
| Infrastructure & Network | Sites & Racks, Asset Map, Network Map, IP Addresses, Network Discovery, SNMP Devices | Assets & Workstations |
| Lifecycle & Procurement | Warranty & End-of-life, Suppliers & Contracts, Purchasing, Stock & Audit | Assets & Workstations |
| Services | Discovered Services, Business Services | Services discovery |
| Security | Security Posture, Patches, Certificates, Exposed Ports, Privileged Services, Local Administrators | Security posture |
| Monitoring | Health & Alerts, Collectors & Monitoring | Assets & Workstations |
| Reports | Reports & Analytics, Report Builder, My Board | Reports |
| Governance & Audit | Governance & Requests, ISO 42001 Readiness, Compliance (NIST, DPA), Privacy registers, Breach & incident register, Risk register, Evidence packs, Audit Log | Governance & Compliance (Audit Log always on) |
| Integrations | SIEM & Webhooks, Downloads | Integrations |
| Administration | User Management, Companies, Authentication | always on |

A page shows only when the company is licensed for its module **and** the signed-in role holds the page's permission; a group with no visible page disappears. Switching a module off hides its pages and makes its API answer `403 module_not_licensed`; the data is kept.

The roles: **Management viewer** reads most pages but not Security, SNMP/Network Discovery or any account, certificate or financial detail. **Auditor** also reads the Security pages and the Audit Log. **IT administrator** can do everything in the company. **Platform administrator** manages companies and licences. The role-by-module matrix on Companies shows exactly which role gets which permission in which module.

### 6c-20. Security pages

The **Security** group answers "which devices are exposed?" from what scans already stored; nothing is probed. **Security Posture** lists each scanned managed device with TPM, Secure Boot, firewall (on, partly or off by profile), antivirus, BitLocker, the newest patch and a list of findings (No TPM, Secure Boot off, Firewall off or partly off, No antivirus reported, BitLocker not protecting, No patch for more than 60 days). The tiles count each finding and filter the list when clicked. A device that reports a value as unknown (for example TPM state without administrator rights) is never counted as a finding. **Patches** shows the newest patch per device and the hotfixes installed across the fleet. **Certificates**, **Exposed Ports**, **Privileged Services** and **Local Administrators** are the matching reports shown as pages; they keep their own permissions (security detail, and the identity permission for account names). Click a device name to open its Security tab.

Permission: the two fleet pages need `security.read` (IT administrator and Auditor); the report-backed pages need `assets.security.read` or, for Local Administrators, `assets.identity.read`, which the Auditor does not hold.

### 6c-21. Virtual machines on Hyper-V hosts

With role collection switched on (Services discovery), the **roles scan** also reads the guests of a Hyper-V host (`Get-VM`, only when the Hyper-V service exists): name, state, virtual CPUs, memory and the guests' MAC addresses. The server links the host to each guest that matches exactly one other asset by MAC address (the asset's own MAC, or an adapter reported by its scan) as **parent of** that asset, labelled Hyper-V. A MAC that matches nothing, or more than one asset, links nothing. Links drop when a guest is no longer reported; links added by a person are never removed. The links appear in the host's **Impact** check (the guests are its children) and on the **Network Map** as green dotted lines. VMware and cloud platforms are not read.
### 6c-22. VMware vCenter import

Open **VMware** (Infrastructure & Network) and add a **vCenter**: its address (`https://` on a private network address), a **read-only** account, who authorised reading it, and whether to check its certificate. The password is stored encrypted and is never shown again. **Import now** logs in to the vCenter REST API (vSphere 7.0 or later), lists the hosts and virtual machines, and logs out; nothing is changed in vCenter. The scheduled job `php tools/vcenter-poll.php` does the same for every enabled vCenter (`--dry-run` lists what is reported and stores nothing).

Each machine is matched to an existing asset by its MAC address (the asset's own, or a scanned adapter), then by its address, then by a unique host name. A MAC that belongs to more than one asset is not guessed: a new Discovered asset is created instead. Hosts become **Server** assets, machines **Virtual machine** assets, and each host is linked as the **parent of** its machines (labelled VMware; see Dependencies and the Asset Map). Links disappear when a machine is no longer reported; links added by a person are never removed, and no asset is ever deleted by an import. A machine missing from the last import is marked *Not in last import*.

The address must be https on a private network address; public, loopback and link-local addresses (including the cloud metadata address) are refused, redirects are not followed, and the resolved address is fixed for the whole import. Guest addresses and operating systems are read only when VMware Tools reports them. The page needs the permission to run network scans.

### 6c-23. Docker containers on a host

With role collection switched on (Services discovery), the **roles scan** also lists the containers of a host where the `docker` command exists: name, state, image and published ports (`docker ps -a`). Nothing else is read: no environment variables, no `docker inspect`, no commands run inside containers. The containers appear on the host's asset record under **Operations > Containers**, and are replaced at every scan, so a container that is gone disappears. Containers are not assets of their own, because they come and go; the host is the asset. The scan runs as the account of the collector, which must be allowed to use Docker (for example a member of the docker-users group). Docker on Linux hosts is not covered, because the collector is a Windows PowerShell script.

### 6c-24. Compliance readiness (NIST, ISO 42001, Data Privacy Act)

**Governance & Audit > Compliance (NIST, DPA)** (permission `compliance.read`; changes need `compliance.write`, held by the IT administrator) shows readiness against three working checklists beside the ISO/IEC 42001 register: **NIST AI RMF 1.0** (Govern, Map, Measure, Manage), **NIST CSF 2.0** (Govern, Identify, Protect, Detect, Respond, Recover) and a **Philippine NPC / Data Privacy Act (RA 10173)** checklist. The same score appears as a row on the Dashboard.

- **Status per control:** not started, partial, implemented or evidenced, with an owner, the evidence (required for *evidenced*), last review and next review dates, and notes. Score weights are 0, 40, 70 and 100 percent. A review date in the past, or evidence older than a year, is flagged. Every change is audit-logged.
- **Platform facts:** where the product can support a control (policies, request decisions, AI register, classification, risk scores, collectors, asset coverage, audit log, retention) the line is shown beside it. It supports the answer; it never sets the status.
- **Controller or processor:** chosen when a company is added (**Companies > Add company**, editable later) and shown on the Compliance page.
- **Export:** **Export (CSV)** per framework, audit-logged.
- **Limits:** the checklists are working summaries written in plain words, not the official texts, and this is not legal advice. The company's data protection officer or counsel must confirm the NPC wording, applicability (including registration and breach notification rules) and the current circulars. The product records and evidences; appointing a DPO, running privacy impact assessments and notifying the NPC remain the company's own tasks. Privacy impact assessments and vendors are kept in section 6c-25; the breach and incident register is section 6c-26 and the risk register is section 6c-27; evidence packs and snapshots are section 6c-28.
- **Upgrade:** migration 043 adds the table `tenant_control_status` and the company column `privacy_role` (default controller). Nothing existing changes.

### 6c-25. Privacy registers (Data Privacy Act)

**Governance & Audit > Privacy registers** (same permissions as the Compliance page: `compliance.read` to view, `compliance.write` to edit) keeps the paperwork behind the NPC checklist. Three tabs:

- **AI services:** for each AI service, whether it receives personal data, the types of data, whether any is sensitive, whose data it is, the purpose, the lawful basis, retention, whether data goes outside the Philippines (and where), the vendor, and the **privacy impact assessment** (status, date, outcome, reviewer, next review, reference). A service counts as handling personal data when you mark it so, or while its data class is Restricted / PII and you have not recorded otherwise. A completed assessment needs its date and a reference to the document; one past its review date is flagged overdue.
- **Vendors:** the companies that process personal data for you, their country and the written agreement: none, requested, signed (with the date it was signed) or expired. A signed agreement past its end date counts as expired.
- **Company:** the data protection officer's name and email, the NPC registration number and its renewal date. The officer's details are personal data: only people who can edit see them, and the audit log records that they changed but not the values.

The tiles show personal-data services, those without a completed assessment, overdue reviews, services without a signed vendor agreement, and agreements expired or ending within 90 days. The same figures feed the NPC checklist (the "Platform" line on its controls) and one line on the Dashboard. Three reports are added under Reports: **Personal data in AI services**, **Privacy impact assessment status** and **Vendors and data processing agreements** (CSV, XLSX and JSON like the others; they need `compliance.read`). The registers record what the company states; they cannot see what data is actually sent to an AI service. Confirm what is required with the company's data protection officer or counsel.

Upgrade: migration 044 adds two tables (`privacy_processors`, `privacy_profiles`); nothing existing changes. Setting up a company's role as controller or processor is under **Companies**.

### 6c-26. Breach and incident register

**Governance & Audit > Breach & incident register** records security incidents and personal data breaches (same permissions as the Compliance page). For each: kind, severity, when it occurred, was detected and **when the company became aware** (this starts the notification clock), people affected (a **count only**, never names or details), data categories, whether sensitive information was involved, the AI service involved, the decision on notifying the NPC and why, when the NPC and the affected individuals were notified, root cause and corrective actions. A timeline is kept automatically (recording, status changes, notices) and notes can be added.

- **The clock:** the notice period is 72 hours from the time the company became aware, for a breach that needs notice. A personal data breach whose decision is still "not decided" is on the clock until the data protection officer decides; a plain security incident has no clock unless you mark notice as needed. The page shows time left, "due within 24 hours", "deadline passed", and "notified on time / late". The 72-hour period and when notice is needed are the data protection officer's and counsel's call: confirm them against the current NPC rules.
- **Nothing is sent to the NPC.** The register is the record and the reminders. It rejects a notice dated before awareness, a "no notice needed" decision without a reason, and closing a breach before the decision, the NPC notification (if needed) and the root cause are recorded.
- **Never deleted:** incidents are closed, not removed, and every change is audit-logged.
- **Reminders:** the job `php tools/incident-alerts.php` (add `--dry-run` to preview) sends one `privacy.incident` event to your SIEM / webhooks when an open incident's deadline is within 24 hours and one when it has passed. Run it hourly (or at least daily). A past-deadline incident also appears in the Dashboard's **Needs attention** list and as a line in the compliance summary.
- **Annual report:** **Annual report** shows counts for a calendar year (by the date the company became aware): breaches and incidents, severity, status, people affected, on-time and late notices, with a printable page and a sign-off line, plus **Export CSV**. It is a working summary, not an official NPC filing.
- **Upgrade:** migration 045 adds two tables (`privacy_incidents`, `privacy_incident_events`); nothing existing changes.

### 6c-27. Risk register and scoring method

**Governance & Audit > Risk register** (same permissions as the Compliance page) has three tabs.

- **Register:** each risk has a category, an optional AI service, **likelihood** and **impact** (1 to 5 each, so a score of 1 to 25), a treatment decision (mitigate, accept, transfer, avoid), a plan, owner, due date, and the **residual** likelihood and impact after treatment. Levels: low 1 to 4, medium 5 to 9, high 10 to 16, critical 17 to 25. A risk being treated needs a treatment, an owner and a due date. **Accepting** a risk needs the accept decision, who accepted it, the date and a review date. Closing needs a residual score. Treatments past their due date, acceptance reviews past their date and risks accepted at a high level are flagged, and overdue treatments appear in the Dashboard's **Needs attention** list. AI services scoring High or above with no open risk are offered as one-click starting points. Risks are closed, never deleted, and every change is audit-logged.
- **Heat map:** open risks on a 5 by 5 grid, current (residual where set) or before treatment.
- **Scoring method:** the 0 to 100 score of each AI service uses five weights (data sensitivity, training exposure, vendor, identity, usage; built-in 30, 20, 20, 15, 15, adding up to 100) and three level thresholds (built-in Medium from 25, High from 50, Critical from 75). A company can change them, add a note on why, and **Save and rescore**, which rescores every AI service and records the review date (flagged after a year). **Restore built-in method** returns the original values and scores; the built-in method uses the same arithmetic as before, so no existing score changes until you edit it. The choice of weights is a judgement for your risk owner: the platform records it.

A **Risk register** report, a CSV export and a Dashboard line are included. Upgrade: migration 046 adds the table `risks`; the scoring method uses the existing settings table.

### 6c-28. Evidence packs, snapshots and compliance reports

**Governance & Audit > Evidence packs** (same permissions as the Compliance page) keeps frozen copies of the compliance position for audits and board reports.

- **Snapshot:** **Take snapshot now** freezes the scores and every control answer of NIST AI RMF, NIST CSF 2.0 and the NPC checklist, the ISO 42001 register, the privacy, incident and risk summaries, the scoring method and the limitations, with the date, the Argus version and a **SHA-256 fingerprint**. A snapshot cannot be edited or deleted from the console. Opening it re-checks the fingerprint: a copy that no longer matches is marked and cannot be signed off. Nothing personal is stored: the data protection officer's details are left out and incidents and risks are counted, not listed.
- **Sign-off:** a named reviewer (for example the data protection officer or compliance owner) can sign a snapshot **once**; the name, time and note are kept and audit-logged.
- **Pack:** **Open pack** shows the snapshot as a printable document (cover with as-of date, version, role under the Data Privacy Act and fingerprint; summary; every control with status, owner, evidence and dates; ISO register; limitations; sign-off block) with **Print / Save as PDF**. **JSON** downloads the same content with the fingerprint for an auditor.
- **Compare to now:** score movement and every control whose status changed since the snapshot.
- **Trend:** the chart shows each framework's score across snapshots.
- **Scheduled snapshots:** `php tools/compliance-snapshot.php` (add `--dry-run` to preview, `--force` to take one regardless) takes a snapshot for each company whose last scheduled one is older than 28 days. Run it daily or weekly. It never deletes anything.
- **Compliance reports** (Reports menu, and usable as a base in the Report Builder): **Control status by framework**, **Control crosswalk to ISO 42001**, **Evidence freshness** (reviews overdue, evidence over a year old, evidence without a review date) and **Incident log**, joining the privacy, vendor and risk reports of the earlier sections. All need `compliance.read`.
- **Limits:** a pack records what the company stated on that date. It is a readiness aid, not a certification, an audit opinion or legal advice; the data protection officer or counsel confirms the NPC content.
- **Upgrade:** migration 047 adds the table `compliance_snapshots`.

### 6d. Managed baseline and deviations

Open a device, then *Overview > Managed vs Discovered*. Use **Create baseline from the last scan** once per device (after confirming it is in its approved state), then adjust under **Edit managed values**. From then on every scan is compared with the baseline and any difference raises a deviation flag (device page, asset list, dashboard, audit trail and SIEM). To resolve a flag either restore the device, or, if the change was authorised, click **Accept discovered** and enter the change ticket number. Every baseline change needs a change reference and a reason and is kept in the change log; nothing the scanner reports can alter a managed value. Do not enter licence keys in the licensed software list, only the product, licence type and a contract or licence reference.

## 7. Scheduled jobs (Windows Task Scheduler; use cron on Linux)

| Job | Command | Frequency |
|-----|---------|-----------|
| Retention purge | `php C:\path\saip\tools\purge.php` | Daily 02:00 |
| SIEM/webhook dispatcher (retries) | `php C:\path\saip\tools\dispatch-integrations.php` | Every 1-5 minutes |
| IP ownership map | `php C:\path\saip\tools\refresh-ip-map.php` | Weekly |
| Warranty / end-of-life alerts | `php C:\path\saip\tools\lifecycle-alerts.php` | Daily |
| Incident notification reminders | `php C:\path\saip\tools\incident-alerts.php` | Hourly (at least daily) |
| Compliance evidence snapshots | `php C:\path\saip\tools\compliance-snapshot.php` | Daily or weekly (one per company every 28 days) |
| Contract renewal reminders | `php C:\path\saip\tools\contract-alerts.php` | Daily |
| SNMP discovery poll | `php C:\path\saip\tools\snmp-poll.php` (`--dry-run` lists answers only) | Nightly |
| VMware vCenter import | `php C:\path\saip\tools\vcenter-poll.php` (`--dry-run` lists what is reported only) | Nightly |
| Health rule evaluation (alerts) | `php C:\path\saip\tools\monitor-run.php` (`--dry-run` lists offenders only) | Every few hours |
| Database backup | `mysqldump --single-transaction -u backup -p saip > saip-YYYYMMDD.sql` | Daily, copy offsite, test restores |

Run `php tools\purge.php --dry-run` first to see what retention would delete.

---

## 8. Backup, restore and upgrade

**Back up:** (1) the database, (2) `config/config.php`, (3) `config/app.key`, stored apart from the database dump (the dump alone cannot decrypt secrets). The audit log lives in the database, so it is covered.

**Restore:** install the code, restore `config.php`, `installed.lock` and the **same** `app.key`, import the dump, then open the site (if it redirects to the upgrade page, run it).

**Upgrade to a newer release (web):**
1. Back up the database and the `config/` folder.
2. Extract the new package over the existing folder **without deleting `config/`** (the package contains no `config.php`/`app.key`, so they are kept).
3. Browse to the site. Because the files are newer than the database, you are sent to `install.php` (collectors receive a temporary 503 and retry; nothing is lost).
4. The upgrade page lists the installed version, the new version and the pending database migrations. Sign in as a **platform administrator (super_admin)**, tick the backup box, optionally enter an administrative database login (needed when new tables are created, it also refreshes least-privilege grants; never stored), and click **Upgrade now**.
5. Smoke-test: sign in, open Dashboard, Inventory and Collectors; confirm a collector heartbeat arrives.

**Upgrade from an older install that predates the installer:** copy the new files over it, add `config/installed.lock` with `{"version":"0.0.0"}`, and open the site: the upgrade page applies every migration it is missing. Or run the wizard against the old database and choose *Use existing data*.

**Upgrade (CLI):** `php tools/migrate.php` (admin DB account), `php tools/db-grants.php saip_app`, then set the `version` in `config/installed.lock` to the new `VERSION`.

Rollback: restore the backup; `php tools/migrate.php down` reverts the latest migration if needed. Releases add numbered migrations in `sql/migrations`; they are applied in order and recorded, so any older version upgrades straight to the newest.

## 9. Day-to-day operations

- **Dashboard / Reports:** sanctioned vs unsanctioned trend, department adoption, coverage; CSV/XLSX exports.
- **Inventory:** shows only services that were *detected* or added manually/sanctioned; the full registry is under **AI Services & DNS Registry**.
- **Discovery:** unknown AI-looking domains seen on workstations; classify them into a service, mark under review, or exclude.
- **Assets & Workstations:** triage *Discovered* devices (Adopt / Link / Ignore) and clear the **Asset Review Queue**. The dashboard's *Asset scan coverage* is the share of Managed devices with an authorized agent; the *Managed assets not scanned* report lists the rest.
- **Lifecycle Documents:** issue numbered forms; a document is never edited, only cancelled with a reason (issue a corrective document to fix an asset). PDFs are created on demand.
- **Computers from Active Directory:** run `Export-AdComputers.ps1` (in the collector package) as any domain user on a PC with the ActiveDirectory module. It writes a CSV of enabled, recently used computers (no owners or other personal data) that you upload in Import Assets. No service account is needed; to repeat it on a schedule, run it as SYSTEM on a domain-joined server.
- **Import Assets:** every import has a preview and can be undone from the history. The template also takes asset tag, supplier, PO number, invoice number, cost and contract number; suppliers and contracts must already exist under Procurement (an unknown one is shown as a note on the preview row), and the money columns are read only for roles that may see financial data. Scan files can be attached to assets here too.
- **Collectors & Monitoring:** watch for *offline* collectors (no heartbeat for 15 minutes) and *pending* approvals.
- **Audit log:** every administrative action with user, IP and request id; export for compliance. The application account cannot edit or delete it.
- **Deleting data:** console deletions show an impact preview first. Deleting a service removes its domains and events; deleting a workstation removes its history.
- **Clean test data:** `php tools\cleandemo.php <slug>` previews; add `--yes` to delete all events, workstations and discovery data (AI services and the registry are kept); `--demo-only` limits it to `DEMO-*` machines.

---

## 10. Security reference

CSRF token + Origin check on every state-changing console call; `SameSite=Strict`, `HttpOnly`, `__Host-` + `Secure` session cookies on HTTPS; Argon2id passwords with lockout and rate limits; strict Content-Security-Policy and security headers; parameterised SQL only; tenant scoping on every query; secrets encrypted with libsodium (`config/app.key`); SSRF guard on outbound integrations; CSV formula-injection neutralised in exports; append-only audit trail.

Review periodically: role assignments (quarterly), Google-linked accounts, integration destinations, who holds enrollment keys.

---

## 11. Troubleshooting

| Symptom | Check |
|---------|-------|
| Blank page / 500 | PHP error log; DB credentials in `config/config.php`; `php tools\migrate.php status`. |
| 404 on every page | `mod_rewrite` enabled, `AllowOverride All`, correct sub-path. |
| Cannot log in after moving to HTTPS | Clear cookies (the name changes to `__Host-saip_sid`); confirm the app sees HTTPS (proxy scheme and `trusted_proxies`). |
| Locked out | Wait for the lockout to expire, or create a new break-glass admin: `php tools\create-admin.php <newname> "<password>" super_admin`. |
| Google "state mismatch" / redirect error | Redirect URI in Google Cloud must match exactly (HTTPS); server clock correct; the user's email exists in Argus. |
| Collector installs but nothing appears | PC still **Pending**: authorize it. Wrong `serverUrl` (placeholder or `localhost`); firewall; run `Show-SysmonDns.ps1`; read `C:\ProgramData\SaipCollector\collector-error.log`. |
| Sysmon error 32 / file in use | Restart Windows and run `Install-Collector.ps1` again (it self-repairs). |
| Browser lookups missing | Browser not restarted since install, or another management tool overrides the policy (`edge://policy`, `chrome://policy`). |
| Webhook/SIEM not delivering | Integrations delivery log; dispatcher job running; destination allowed (`allow_private` / `allow_http`); secret/token correct. |
| Secrets cannot be decrypted | `config/app.key` differs from the key used when they were saved: restore the original key or re-enter the secrets. |
| Hardware & software tab says "Nothing reported yet" | The collector is older than 2.2.0 (redeploy the package), has `collectInventory` set to false, or has not run for 24 hours. Check `C:\ProgramData\SaipCollector` logs for "Inventory not sent". Or upload a scan file. |
| Import says the file is too large | Browser uploads are also limited by PHP `upload_max_filesize` / `post_max_size`; raise them in `php.ini` and restart Apache. |
| Lifecycle document refused (409) | The asset is not Managed, or its status does not allow that document (for example allocating an asset that is already Assigned). The message names the assets. |
| Scan upload with a token returns 401 / 404 | 401: wrong or revoked token, or it is not an *Upload hardware & software scans only* token. 404: no asset matches the scan's serial number, machine GUID or host name. |
| Database growing fast | Set retention days and schedule `purge.php`. |

---

## 12. Limits to communicate to the business

A device without an approved agent is **not scanned**: it shows no AI activity because it is not observed, not because it is clean. Hardware and software inventory is the *current state* (plus software marked removed), not a change history. Counts are *observed DNS lookups*, not sessions or minutes; no page content, prompts or user names are read. Windows endpoints only. Services on shared CDNs are detected through DNS only. Unmanaged devices and PCs without the collector are invisible. Argus shows usage; it does not block it.

---

## 13. Pre-launch sign-off checklist

- [ ] HTTPS valid, HTTP redirects, HSTS set
- [ ] Installed with the web wizard (`config/installed.lock` present); `env=production`, `auto_authorize=false`
- [ ] `install.php` restricted or deleted; wizard was not exposed to the internet while open
- [ ] `saip_app` DB account in use, `db-grants.php` run, `root` not used
- [ ] `initial-admin.txt` deleted, admin password changed, named accounts created
- [ ] `app.key` and `config.php` backed up offline
- [ ] Lock-down URLs (section 3) return 404/403
- [ ] Legacy folders, tests and demo data removed
- [ ] Scheduled jobs and DB backups created; one restore tested
- [ ] Pilot collector installed, authorized and visible in Workstations
- [ ] Assets triaged (Adopt / Link / Ignore); Review Queue empty; coverage figure understood by the data owner
- [ ] Collector 2.2.0 rolled out where inventory is wanted; `collectLocalAdmins` decision recorded
- [ ] Roles checked: employee names (`assets.pii.read`) and ports / local administrators (`assets.security.read`) are administrator-only
- [ ] Google sign-in tested (if used) and a local break-glass admin retained
- [ ] SIEM/webhook test delivery succeeded (if used)
- [ ] Retention configured and approved by the data owner
