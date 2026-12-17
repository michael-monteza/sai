# Argus: build and deployment procedure

*See everything. Miss nothing.*

Version 2.4.0. This is the short, ordered procedure. The reasons and the day-to-day operation are in `AdminGuide-README.md` (section numbers below point there).

## 1. Packages

| Package | File | Used for |
|---|---|---|
| Server | `dist/saip-2.4.0.zip` | The web application, with `vendor/`. Extract on the web server. |
| Collector (offline) | `dist/SaipCollector-2.4.0.zip` | Scripts for workstations when you deploy by GPO, Intune or a file share. |
| Checksums | `dist/SHA256SUMS-2.4.0.txt` | Proves the copy on the server is the one that was built. |

The console also builds a collector package with the server's address already filled in (**Collectors & Monitoring > Download collector package**, or **Downloads > Download, ready to connect**). Prefer that one when workstations can reach the console; use the offline package only when you must edit `collector.config.json` yourself.

The packages never contain `config/config.php`, `config/app.key`, `config/installed.lock`, enrollment keys, the licence private key, tests or legacy code. The zip's top folder is `saip/` (the folder name is kept so existing installs and paths keep working).

## 2. Build (on the build machine)

Needs PHP 8.2+ with Composer dependencies already installed in `vendor/`.

```powershell
cd C:\xampp\htdocs\2026\saip
php tests\run.php http://localhost:81/2026/saip   # against a staging copy, never production: expect "0 failed"
php tools\make-release.php                        # builds the three files above in dist\
Get-Content dist\SHA256SUMS-2.4.0.txt
```

Release checklist: `VERSION` holds the number you are shipping; the suite shows 0 failed; the sums file was produced by this build; the zip has no `config.php`, `app.key` or `.mock-tmp`.

## 3. Prepare the target server (once)

1. PHP 8.2 to 8.4 with `pdo_mysql`, `sodium`, `mbstring`, `openssl`, `curl`; MariaDB 10.6+ or MySQL 8; Apache 2.4 with `mod_rewrite` and `mod_headers` (`AllowOverride All` for the folder). A valid HTTPS certificate on the site (guide section 2 and 3).
2. A database administrator login the installer can use (it creates the database and a restricted `saip_app` account).
3. Copy the three files to the server, then verify them:

```powershell
Get-FileHash saip-2.4.0.zip -Algorithm SHA256        # must equal the line in SHA256SUMS-2.4.0.txt
```
```bash
sha256sum -c SHA256SUMS-2.4.0.txt
```

## 4. Fresh installation

1. Extract into the web root, for example `/var/www/html/saip` (Windows: `C:\xampp\htdocs\saip`).
2. Make `config/` writable by the web user: `sudo chown -R www-data:www-data /var/www/html/saip/config`.
3. Restrict `install.php` to your admin network while the wizard is open.
4. Browse to `https://your-host/saip/install.php` and complete the five steps. Choose **Fresh install** (never *with demo data* in production) and **create the database and a restricted application account**.
5. The wizard writes `config/config.php` and `config/app.key`, creates the company and administrator, and locks itself. Sign in, change the admin password, delete `config/initial-admin.txt`.
6. Tighten `config/` again (`chmod 750 config`), and tick **Delete install.php** in the wizard if you do not want the upgrade page reachable from outside.
7. **Back up `config/app.key` separately from the database dump.** Without it, stored secrets (vCenter and SNMP credentials, integration secrets) cannot be decrypted.

Manual alternative with no browser: guide section 3, last paragraph.

## 5. Verify the deployment

| Check | Expected |
|---|---|
| `https://host/saip/config/config.php`, `/config/app.key`, `/app/Kernel.php`, `/sql/schema.sql`, `/composer.json`, `/README.md`, `/tools/migrate.php` | 404 or 403, never content |
| Sign in page | Shows "Argus" and the tagline |
| `php tools/migrate.php` (admin DB account) | Reports nothing pending |
| Settings: `env=production`, `auto_authorize=false` | Confirmed |
| Pilot collector installed and authorized | Visible in Workstations within 5 minutes |
| Audit log | Shows the sign-in |

The full go-live checklist is the last section of the guide.

## 6. Scheduled jobs

Create these once (guide section 7; Task Scheduler on Windows, cron on Linux). Run the CLI as the account that can read `config/config.php`.

| Job | Command | When |
|---|---|---|
| Retention purge | `php tools/purge.php` (try `--dry-run` first) | Daily 02:00 |
| Integration dispatcher | `php tools/dispatch-integrations.php` | Every 1-5 minutes |
| IP ownership map | `php tools/refresh-ip-map.php` | Weekly |
| Warranty and end-of-life alerts | `php tools/lifecycle-alerts.php` | Daily |
| Incident notification reminders | `php tools/incident-alerts.php` | Hourly (at least daily) |
| Compliance evidence snapshots | `php tools/compliance-snapshot.php` | Daily or weekly |
| Contract renewal reminders | `php tools/contract-alerts.php` | Daily |
| SNMP discovery | `php tools/snmp-poll.php` | Nightly |
| VMware vCenter import | `php tools/vcenter-poll.php` | Nightly |
| Health rules | `php tools/monitor-run.php` | Every few hours |
| Database backup | `mysqldump` of the Argus database | Daily, test one restore |

## 7. Roll out the collector

1. In the console create the enrollment key (shown once) and download the collector package.
2. Pilot on one or two PCs, as local Administrator:
   ```powershell
   Set-ExecutionPolicy -Scope Process Bypass
   .\Install-Collector.ps1 -ServerUrl https://your-host/saip/api/v1 -EnrollmentKey <key>
   ```
   It installs under `C:\Tools\SaipCollector`, installs or repairs Sysmon, sets browser DNS policies, enrolls the PC and schedules a run every 5 minutes as SYSTEM. It ends with an OK or ATTENTION summary.
3. Authorize the PC in the console (or leave `auto_authorize` off and approve each one).
4. Mass deployment: put the extracted folder on a share and run the same command from a GPO startup script, Intune script or your software-distribution tool. The enrollment key is a secret; deliver it the same way you deliver other secrets and revoke it after the rollout if you wish.
5. Tell security and network teams first: the browser policies turn off built-in DNS and DNS-over-HTTPS on managed PCs. `Uninstall-Collector.ps1 [-RemoveSysmon] [-RemoveData]` reverses them.
6. Devices that cannot run the collector: `Scan-Inventory.ps1` runs once, installs nothing, and uploads or writes a file for **Upload scan file**.

Optional collector features (Docker containers, server roles) need no extra package; roles must also be enabled for the company.

## 8. Upgrade an existing installation

1. Back up the database and the whole `config/` folder (`config.php`, `app.key`, `installed.lock`).
2. Put the site in a quiet period (collectors get a temporary 503 and retry; nothing is lost).
3. Extract the new package **over** the existing folder. Do not delete `config/`; the package has no instance files, so yours are kept.
4. Browse to the site. You are sent to the upgrade page, which lists the installed version, the new version and the pending migrations.
5. Sign in as a platform administrator (`super_admin`), tick the backup box, optionally enter an administrative database login (needed when new tables are created, and refreshes least-privilege grants; never stored), and click **Upgrade now**.
6. CLI alternative: `php tools/migrate.php` (admin DB account), `php tools/db-grants.php saip_app`, then set `version` in `config/installed.lock` to the new `VERSION`.
7. Repeat the checks in section 5. Redeploy the collector package only when the release notes say the collector changed (2.2.0 added hardware and software inventory, Docker containers and server roles).

Releases only add numbered migrations in `sql/migrations`; any older version upgrades straight to the newest.

**Rehearse first.** On a staging copy (or the same server), run `php tools/upgrade-rehearsal.php --from=NNN --yes`, where NNN is the first migration of the release. It copies the live database into a temporary `saip_rehearsal` database (the live one is only read), rolls the release's migrations back, applies them again, checks that older tables kept their rows and that the schema is identical afterwards, then drops the copy. It needs `mysqldump` and `mysql` (set `MYSQLDUMP` and `MYSQL` when they are not on the PATH). A rollback drops the data held in the tables a release created, so take a backup before any real rollback.

## 9. Rollback

1. Restore the database from the backup taken in step 1 of the upgrade.
2. Restore the previous release files and the saved `config/` folder (same `app.key`).
3. `php tools/migrate.php down` reverts the latest migration if you cannot restore the dump.

## 10. Compatibility identifiers (do not rename)

Argus is the product name everywhere users read it. These technical names keep the old prefix so existing installs, collectors and integrations continue to work: the database and its tables, the PHP namespace `Saip`, the `saip` folder and zip folder, `SAIP_ENV`, `X-SAIP-Signature` and other `X-SAIP-*` webhook headers, the CEF vendor field, the `SaipCollector` folders and zip, the `Saip*.ps1` script names and the `SAIP-AI-Usage-Collector` scheduled task. Renaming any of them needs its own migration plan and a collector redeployment.
