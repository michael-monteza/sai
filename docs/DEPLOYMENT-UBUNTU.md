# Argus: deploying to an Ubuntu server

*See everything. Miss nothing.*

For Ubuntu 22.04 LTS or 24.04 LTS, Apache, MariaDB, PHP 8.2 or newer, HTTPS. Commands run as a sudo user. Replace `argus.example.com` with your host name. The general procedure (upgrade, rollback, collectors) is in `DEPLOYMENT.md`; this file is the Ubuntu-specific walk-through.

## 0. What you need

- A server with 2 vCPU, 4 GB RAM and enough disk for the database (each monitored PC adds tens to thousands of DNS events a day; set retention).
- A DNS name pointing at it, and ports 80 and 443 reachable from the admin network and the workstation subnets.
- From the build machine: `saip-2.3.0.zip`, `SHA256SUMS-2.3.0.txt` (built by `php tools\make-release.php`).

## 0b. Rule: do not disturb what is already on the server

This server may already run other sites, databases or services. Argus is installed **beside** them. Follow these rules in every step:

- **Look before you change** (section 1). Write down what exists; every later step has a "skip if" condition.
- **Never** run `apt upgrade`, `mysql_secure_installation`, `ufw reset`, `ufw enable` on a firewall you did not inspect, `a2dissite` on someone else's site, or `a2dismod`. Do not change the default PHP version, `php.ini`, the MariaDB configuration or the existing Apache sites.
- Argus gets **its own** virtual host, folder, database, database users, cron file, log files and (if needed) PHP-FPM pool. Nothing is shared except the packages that are already installed.
- Install only the packages that are missing, with `apt install` (never `apt dist-upgrade`). Read the list apt shows; stop if it wants to remove or upgrade something that is in use.
- Back up every file you are about to edit (`sudo cp -a file file.pre-argus`) and take the snapshot in section 1b.
- Change one thing, test it, then move on. Reload Apache with `configtest` first; reload, do not restart, so existing sites keep serving.

## 1. Pre-flight audit (read-only, changes nothing)

Do not assume what the server has. This step finds out. It only reads; it prints no passwords. Run it first, keep the output, and use the verdict lines at the end to choose your path.

```bash
echo "== OS ==";            lsb_release -ds; uname -r
echo "== Disk / memory =="; df -h /var/www /var /tmp 2>/dev/null; free -h | head -2
echo "== Services ==";      systemctl list-units --type=service --state=running --no-pager 2>/dev/null | grep -E "apache|nginx|php|maria|mysql|postgres|docker" || echo "none of these running"
echo "== Ports 80/443/3306 =="; sudo ss -ltnp 2>/dev/null | grep -E ":(80|443|3306)\b" || echo "nothing listening"
echo "== Apache ==";        (apache2 -v 2>/dev/null | head -1) || echo "NOT INSTALLED"
sudo apache2ctl -S 2>&1 | head -20
apache2ctl -M 2>/dev/null | grep -E "rewrite|headers|ssl|php|proxy_fcgi|mpm"
echo "== PHP ==";           (php -v 2>/dev/null | head -1) || echo "NO PHP on the command line"
ls /etc/php 2>/dev/null; php -m 2>/dev/null | grep -E "sodium|pdo_mysql|mbstring|openssl|curl"
echo "== Database ==";      (mariadb --version 2>/dev/null || mysql --version 2>/dev/null) || echo "NO DATABASE client"
echo "== Firewall ==";      sudo ufw status verbose 2>/dev/null | head -12
echo "== Sites / folders =="; ls /etc/apache2/sites-enabled /var/www 2>/dev/null
echo "== Cron files ==";    ls /etc/cron.d 2>/dev/null
echo "== Certificates ==";  sudo certbot certificates 2>/dev/null | grep -E "Certificate Name|Domains|Expiry" || echo "none, or certbot not installed"
echo
echo "================ VERDICT ================"
. /etc/os-release; echo "Ubuntu: $VERSION_ID"; [ "$VERSION_ID" = "24.04" ] || [ "$VERSION_ID" = "22.04" ] || echo "  -> not 22.04/24.04: stop and review before continuing"
command -v apache2 >/dev/null && echo "Apache: installed" || echo "Apache: MISSING   -> install in section 2"
systemctl is-active --quiet nginx && echo "nginx: RUNNING   -> read the nginx row below before installing Apache"
V=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null); echo "PHP: ${V:-MISSING}"
if [ -n "$V" ]; then php -r 'exit(version_compare(PHP_VERSION,"8.2.0",">=")?0:1);' && echo "  PHP is new enough" || echo "  PHP TOO OLD -> section 2b, do not replace it"; fi
for e in sodium pdo_mysql mbstring openssl curl; do php -m 2>/dev/null | grep -qix "$e" && echo "  ext $e: ok" || echo "  ext $e: MISSING"; done
apache2ctl -M 2>/dev/null | grep -q rewrite_module && echo "mod_rewrite: on" || echo "mod_rewrite: OFF -> a2enmod rewrite"
apache2ctl -M 2>/dev/null | grep -q headers_module && echo "mod_headers: on" || echo "mod_headers: OFF -> a2enmod headers"
if command -v mariadb >/dev/null || command -v mysql >/dev/null; then echo "Database: present (use it; do not upgrade it)"; else echo "Database: MISSING -> install MariaDB in section 2"; fi
sudo ufw status 2>/dev/null | grep -q "Status: active" && echo "ufw: ACTIVE -> only add rules" || echo "ufw: inactive or not installed -> leave it"
echo "========================================="
```

Paste the **VERDICT** block into your notes. If you are asked for help, send that block and the "Apache" and "Sites" parts above it (remove host names you consider private).

### Which path am I on?

| Verdict | Path |
|---|---|
| Ubuntu 24.04, Apache installed, PHP 8.3 (or any 8.2+) with all five extensions ok, `mod_rewrite` and `mod_headers` on, a database present | **Path A, nothing to install.** Skip section 2 (and 2a, 2b). Go to 3, then 4 to 15. |
| The same, but an extension is MISSING | **Path B.** Install only that extension: `sudo apt install php8.3-mysql` (or `-mbstring`, `-curl`; `sodium` and `openssl` come with PHP itself, so MISSING there means a broken or non-standard PHP: stop and ask). |
| Apache MISSING, PHP 8.2+ present | **Path C.** Install Apache only (section 2), then the PHP-FPM variant in 2b so it uses the PHP that exists. |
| PHP MISSING or TOO OLD, nothing else depends on it | **Path D.** Install PHP 8.3 with Apache (section 2a). |
| PHP TOO OLD and other sites use it | **Path E.** Install PHP 8.3 beside it with its own FPM pool (section 2b). Never replace the old one. |
| Database MISSING | **Path F.** Install MariaDB (section 2). |
| nginx RUNNING on 80/443 | **Path G.** Stop and use the nginx row below; do not install Apache on those ports. |
| Ubuntu is neither 22.04 nor 24.04 | Stop; the package names and PHP versions in this guide may differ. |

Paths combine: for example a fresh Ubuntu 24.04 with nothing installed is C, D and F together (install Apache, PHP 8.3 and MariaDB from section 2), and a server that already runs Apache and PHP 8.3 with a database is Path A.
Decide from the results:

| Finding | What to do |
|---|---|
| Apache not installed | Install it (section 2). |
| Apache already serves other sites | Keep it. Add only the Argus vhost (section 7). Use a different `ServerName`; if you only have one IP and name, use a sub-domain. |
| nginx owns ports 80 and 443 | Do not install Apache on those ports. Either run Argus behind nginx with PHP-FPM (ask for an nginx variant of the vhost, the `.htaccess` rules then must be recreated as nginx `location` blocks), or give Apache another port. |
| Existing PHP is 8.2 or newer with the needed extensions | Use it. Install nothing. |
| Existing PHP is older than 8.2 and other sites depend on it | Do **not** replace it. Install PHP 8.3 **beside it** with PHP-FPM (section 2b) and point only the Argus vhost to it. |
| Apache uses `mod_php` for an older PHP | Keep it for the other sites. Use PHP-FPM only for Argus (section 2b); `mod_php` and `proxy_fcgi` can coexist per virtual host. |
| MariaDB or MySQL already running | Use that server. Do not touch its configuration or its other databases (section 4). Version must be MariaDB 10.6+ or MySQL 8. |
| MariaDB older than 10.6 | Do not upgrade it in place. Use a separate MariaDB instance or another host for Argus. |
| `ufw` active | Add only the rules you need; never reset or re-enable it. |
| Another application already on `/var/www/argus` or the same database name `saip` | Choose different names (section 4 and 6). |

### 1b. Snapshot so you can undo everything

```bash
sudo mkdir -p /root/pre-argus
sudo cp -a /etc/apache2 /root/pre-argus/apache2
sudo cp -a /etc/php /root/pre-argus/php 2>/dev/null
sudo cp -a /etc/mysql /root/pre-argus/mysql 2>/dev/null
sudo cp -a /etc/cron.d /root/pre-argus/cron.d
sudo ufw status numbered > /root/pre-argus/ufw.txt
sudo mysqldump --all-databases --single-transaction --routines 2>/dev/null | gzip > /root/pre-argus/all-databases.sql.gz
```

Also take a hypervisor or cloud snapshot of the machine if you can. Skip the full database dump only if the existing databases are very large; then dump the ones you cannot lose.

## 2. Install only what is missing

```bash
sudo apt update                                  # refreshes the package list only
apt-get -s install apache2 mariadb-server unzip curl certbot python3-certbot-apache | head -40     # -s = simulate, read the plan
```

Install, one line each, **only the ones the audit showed missing**:

```bash
sudo apt -y install apache2
sudo apt -y install mariadb-server           # skip if any MySQL/MariaDB already runs
sudo apt -y install unzip curl
sudo apt -y install certbot python3-certbot-apache      # skip if you use another certificate source
```

### 2a. PHP: only if no suitable PHP exists

Ubuntu 24.04 ships PHP 8.3; Ubuntu 22.04 ships 8.1 (too old). If you need a new PHP and the server has no other PHP, install it with Apache:

```bash
# 22.04 only: add the repository first
sudo apt -y install software-properties-common && sudo add-apt-repository -y ppa:ondrej/php && sudo apt update
sudo apt -y install php8.3 php8.3-cli php8.3-mysql php8.3-mbstring php8.3-curl php8.3-xml libapache2-mod-php8.3
```

If an older `libapache2-mod-php` is already enabled for other sites, **do not** run this line: `libapache2-mod-php8.3` would replace it. Use 2b instead.

### 2b. PHP-FPM beside the existing PHP (no impact on other sites)

```bash
sudo apt -y install php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-curl php8.3-xml
sudo a2enmod proxy_fcgi setenvif
```

Create a dedicated pool so Argus runs as its own user and its limits are separate:

```bash
sudo tee /etc/php/8.3/fpm/pool.d/argus.conf >/dev/null <<'EOF'
[argus]
user = www-data
group = www-data
listen = /run/php/php8.3-fpm-argus.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 30s
php_admin_value[upload_max_filesize] = 20M
php_admin_value[post_max_size] = 24M
EOF
sudo php-fpm8.3 -t && sudo systemctl reload php8.3-fpm
```

Then use the FPM variant of the virtual host in section 7. With FPM, in `/etc/cron.d/argus` call `/usr/bin/php8.3` instead of `php`, so the jobs use the right version whatever the system default is.

### 2c. Check, and enable only the missing Apache modules

```bash
/usr/bin/php8.3 -v; /usr/bin/php8.3 -m | grep -E "sodium|pdo_mysql|mbstring|openssl|curl"     # or plain php if you use the system one
apache2ctl -M | grep -E "rewrite|headers|ssl"
sudo a2enmod rewrite headers ssl                  # harmless if already enabled
sudo apache2ctl configtest && sudo systemctl reload apache2
```

## 3. Firewall: add, never reset

```bash
sudo ufw status verbose
```

- If `ufw` is **inactive** and the server is protected by something else (cloud security group, network firewall), leave it alone and open 80/443 there.
- If `ufw` is **active**, add only what is missing: `sudo ufw allow from <admin and workstation subnets> to any port 443 proto tcp` (and 80 if you use HTTP for certbot).
- Never `ufw enable` on a server where you have not verified the SSH rule exists (`sudo ufw allow OpenSSH` first), or you will lock yourself out.

## 4. Database: separate database, separate accounts

Use the existing server; do not change its settings or other databases. Argus needs its own database (`saip` by default; pick another name in the installer if `saip` exists) and its own accounts.

Do **not** run `mysql_secure_installation` on a server that already holds data; run it only on a database you just installed yourself.

The web installer needs an account that can create a database and users. Do not reuse an application account. Create a temporary one:

```bash
sudo mariadb
```
```sql
CREATE USER 'argus_admin'@'localhost' IDENTIFIED BY '<long random password>';
GRANT ALL PRIVILEGES ON `saip`.* TO 'argus_admin'@'localhost' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'argus_admin'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

This lets it create and manage only the `saip` database plus the `saip_app` account; it has no access to the other databases. If the installer says it needs more, grant the one missing privilege, not `ALL ON *.*`. If you chose a different database name, use it in the `GRANT`. After installing, remove it (`DROP USER 'argus_admin'@'localhost';`) and recreate it only for upgrades that add tables.

If the database runs on another host, create the accounts for the web server's address instead of `localhost`, and let only that address connect.

## 5. Copy and verify the package

From your Windows build machine:

```powershell
scp dist\saip-2.3.0.zip dist\SHA256SUMS-2.3.0.txt youruser@argus.example.com:/tmp/
```

On the server:

```bash
cd /tmp
grep saip-2.3.0.zip SHA256SUMS-2.3.0.txt | sha256sum -c -     # must print: saip-2.3.0.zip: OK
```

## 6. Put the files in place

The zip's top folder is `saip/`. Serve it as the web root of its own host name, so the address is `https://argus.example.com/`.

Extract into an empty temporary folder first. Never extract straight into `/var/www`: the zip's `saip/` folder could land on top of an existing application of that name.

```bash
ls -d /var/www/argus 2>/dev/null && echo "EXISTS: choose another folder name" || echo free
sudo mkdir -p /var/www /root/argus-unpack
sudo unzip -q /tmp/saip-2.3.0.zip -d /root/argus-unpack
sudo mv /root/argus-unpack/saip /var/www/argus   # any unused folder name works
sudo rmdir /root/argus-unpack
sudo chown -R root:www-data /var/www/argus
sudo find /var/www/argus -type d -exec chmod 750 {} \;
sudo find /var/www/argus -type f -exec chmod 640 {} \;
sudo chown -R www-data:www-data /var/www/argus/config
sudo chmod 770 /var/www/argus/config               # writable only until the installer finishes
```

The web server needs read access to the code and write access to `config/` only.

If other sites on this server also run as `www-data`, they can read `config/config.php` (it holds the database password). Where that matters, run Argus in its own PHP-FPM pool under its own user (set `user`/`group` in the pool of section 2b to a new account, for example `argus`, and use `chown root:argus` instead of `root:www-data` in this section).

## 7. Apache virtual host

Add a **new** site file. Do not edit, disable or replace the existing sites (`000-default` stays as it is). The new site answers only for its own `ServerName`.

Plain `mod_php` (or the system PHP already enabled in Apache):

```bash
sudo tee /etc/apache2/sites-available/argus.conf >/dev/null <<'EOF'
<VirtualHost *:80>
    ServerName argus.example.com
    DocumentRoot /var/www/argus
    <Directory /var/www/argus>
        AllowOverride All
        Options -Indexes
        Require all granted
    </Directory>
    ErrorLog ${APACHE_LOG_DIR}/argus-error.log
    CustomLog ${APACHE_LOG_DIR}/argus-access.log combined
</VirtualHost>
EOF
```

With the separate PHP-FPM pool of section 2b, add this block inside the `<VirtualHost>` (before `</VirtualHost>`) so only Argus uses PHP 8.3:

```apache
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.3-fpm-argus.sock|fcgi://localhost"
    </FilesMatch>
```

Then enable it and test before reloading:

```bash
sudo a2ensite argus
sudo apache2ctl configtest && sudo apache2ctl -S      # the output must still list every old site, and argus.example.com
sudo systemctl reload apache2                         # reload, not restart: existing sites keep serving
curl -sI -H "Host: argus.example.com" http://127.0.0.1/ | head -3
```

If `configtest` fails, run `sudo a2dissite argus` and fix it; the other sites were never touched. If the host name does not exist in DNS yet, test with the `curl -H "Host: ..."` line above and add the DNS record later.

`AllowOverride All` is required: the package's `.htaccess` blocks `config/`, `app/`, `sql/`, `tools/`, `vendor/` and `*.md`, and routes everything else to `index.php`. If Apache already sets a global `AllowOverride None` for `/var/www`, the `<Directory /var/www/argus>` block above overrides it for this folder only.

If you can only use a sub-path of an existing site (for example `https://site/argus/`) instead of its own name, plan for extra work: the collector `serverUrl` and the `base_url` setting must then include the sub-path, and an `Alias` plus a `RewriteBase` is needed. A separate host name is strongly preferred.

## 8. HTTPS

```bash
sudo certbot certificates                       # what already exists and renews
sudo certbot --apache -d argus.example.com      # adds a certificate and a *:443 block for this name only
```

Certbot edits only the virtual host of the name you give it. Choose the redirect from HTTP to HTTPS for that name. Existing certificates and their renewal are not changed. If the server already has a wildcard certificate that covers `argus.example.com`, point the new `*:443` block at it instead. Test renewal: `sudo certbot renew --dry-run`. Once HTTPS works for every user, add HSTS in the 443 virtual host:

```apache
Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
```

For an internal-only server with no public name, use your organisation's certificate authority instead of certbot and set `SSLCertificateFile` and `SSLCertificateKeyFile` in a `*:443` virtual host.

## 9. Run the web installer

1. While the wizard is open, anyone who can reach the URL can run it. Limit it to your own address in the virtual host until you finish, for example inside `<Directory>`: `<Files install.php>` / `Require ip 203.0.113.10` / `</Files>`, then reload Apache.
2. Browse to `https://argus.example.com/install.php`.
3. **Change the defaults on a shared server.** The wizard pre-fills database `saip` and application account `saip_app`. If another app on the server already uses those (an older install of this product, for example), leave them alone and type your own, such as database `argus` and account `argus_app`. Accepting the defaults can point Argus at the wrong database and leave the new one empty (symptom: `Table 'argus.admin_users' doesn't exist`). After the install, `grep -n "'name'\|'user'" config/config.php` must show your names.
4. Database step: host `localhost`, port `3306`, the `argus_admin` account, a database name that does **not** exist yet (`saip` by default; check with `sudo mariadb -e "SHOW DATABASES"`), and choose **create the database and a restricted application account**.
5. Data step: **Fresh install**. Do not choose demo data in production.
6. Enter the company name, administrator and password, and the base URL `https://argus.example.com`.
7. Finish. The wizard writes `config/config.php` and `config/app.key`, applies migrations, creates the administrator and writes `config/installed.lock`.

Then lock down:

```bash
sudo chmod 750 /var/www/argus/config
sudo chmod 640 /var/www/argus/config/config.php /var/www/argus/config/app.key
sudo rm -f /var/www/argus/config/initial-admin.txt     # after you have read it
```

Remove the `install.php` IP rule or, better, tick **Delete install.php** in the wizard. Back up `config/app.key` now, apart from any database dump (see section 13).

## 10. Verify

```bash
for p in config/config.php config/app.key app/Kernel.php sql/schema.sql composer.json README.md tools/migrate.php; do
  printf "%-24s " $p; curl -s -o /dev/null -w "%{http_code}\n" https://argus.example.com/$p; done
```

Every line must be 403 or 404. Then in a browser: the sign-in page shows "Argus" and the tagline, and you can sign in. Confirm the database has no schema work waiting:

```bash
cd /var/www/argus && sudo -u www-data php tools/migrate.php        # needs the admin DB account in config; if it refuses, use the upgrade page instead
```

## 11. Scheduled jobs (cron)

The jobs read `config/config.php`, so run them as `www-data`. They go in their own file, `/etc/cron.d/argus`; existing crontabs and cron files are not edited. If you used PHP 8.3 beside another PHP (section 2b), replace `php ` with `/usr/bin/php8.3 ` in every line.

```bash
ls /etc/cron.d/argus 2>/dev/null && echo "EXISTS: review before overwriting"
sudo tee /etc/cron.d/argus >/dev/null <<'EOF'
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# m h dom mon dow user command
*/2 * * * *  www-data php /var/www/argus/tools/dispatch-integrations.php >> /var/log/argus-jobs.log 2>&1
0 2 * * *    www-data php /var/www/argus/tools/purge.php                 >> /var/log/argus-jobs.log 2>&1
30 2 * * 0   www-data php /var/www/argus/tools/refresh-ip-map.php         >> /var/log/argus-jobs.log 2>&1
0 6 * * *    www-data php /var/www/argus/tools/lifecycle-alerts.php      >> /var/log/argus-jobs.log 2>&1
0 * * * *    www-data php /var/www/argus/tools/incident-alerts.php       >> /var/log/argus-jobs.log 2>&1
30 6 * * *   www-data php /var/www/argus/tools/compliance-snapshot.php   >> /var/log/argus-jobs.log 2>&1
10 6 * * *   www-data php /var/www/argus/tools/contract-alerts.php       >> /var/log/argus-jobs.log 2>&1
0 1 * * *    www-data php /var/www/argus/tools/snmp-poll.php             >> /var/log/argus-jobs.log 2>&1
30 1 * * *   www-data php /var/www/argus/tools/vcenter-poll.php          >> /var/log/argus-jobs.log 2>&1
15 */4 * * * www-data php /var/www/argus/tools/monitor-run.php           >> /var/log/argus-jobs.log 2>&1
EOF
sudo touch /var/log/argus-jobs.log && sudo chown www-data /var/log/argus-jobs.log
```

Try `purge.php --dry-run` and the other `--dry-run` jobs by hand first. Add a logrotate entry for `/var/log/argus-jobs.log` if it grows.

## 12. Collectors

In the console: **Collectors & Monitoring** > create the enrollment key (shown once) > **Download collector package**. The package already carries `https://argus.example.com/api/v1`. Install on a pilot PC as local Administrator:

```powershell
Set-ExecutionPolicy -Scope Process Bypass
.\Install-Collector.ps1 -ServerUrl https://argus.example.com/api/v1 -EnrollmentKey <key>
```

The PC must trust the server certificate (a public certificate or your internal CA). Authorize it in the console, then roll out in waves (`DEPLOYMENT.md` section 7).

## 13. Backups

Create a credentials file so the password is not on the command line:

```bash
sudo tee /root/.argus-backup.cnf >/dev/null <<'EOF'
[client]
user=argus_backup
password=<password>
EOF
sudo chmod 600 /root/.argus-backup.cnf
```
```sql
CREATE USER 'argus_backup'@'localhost' IDENTIFIED BY '<password>';
GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT ON saip.* TO 'argus_backup'@'localhost';
```

Nightly dump with 14 days kept, and a separate copy of `config/`:

```bash
sudo mkdir -p /var/backups/argus && sudo chmod 700 /var/backups/argus
sudo tee /etc/cron.d/argus-backup >/dev/null <<'EOF'
0 3 * * * root mysqldump --defaults-extra-file=/root/.argus-backup.cnf --single-transaction --routines saip | gzip > /var/backups/argus/saip-$(date +\%F).sql.gz && tar czf /var/backups/argus/config-$(date +\%F).tgz -C /var/www/argus config && find /var/backups/argus -type f -mtime +14 -delete
EOF
```

Copy `/var/backups/argus` off the server. Store `config-*.tgz` (it holds `app.key`) in a different place from the SQL dumps. Test one full restore on a spare machine: install the code, restore `config/`, import the dump, open the site.

## 14. Upgrade an existing installation

Use this when an earlier Argus (or SAIP) version already runs on the server. Set `DIR` to the folder it runs from (find it with `sudo apache2ctl -S`, or `grep -r DocumentRoot /etc/apache2/sites-enabled`). The package contains no instance files, and the steps below never overwrite `config/config.php`, `config/app.key` or `config/installed.lock`.

**Important:** `config/` also holds application files that change between releases (`rbac.php`, `modules.php`, `asset_types.php`, `type_rules.php`, `service_rules.php`, `eol.php`, `shared_ip_ranges.php`). They must be replaced by the new ones. Never exclude the whole `config/` folder; exclude only the four instance files, as below.

```bash
export DIR=/var/www/argus
export NEW=2.3.0
cd /tmp && grep saip-$NEW.zip SHA256SUMS-$NEW.txt | sha256sum -c -        # must print OK

# 1. Know what is installed and how the app connects (no passwords are printed)
cat $DIR/VERSION; sudo cat $DIR/config/installed.lock; echo
sudo grep -E "'(host|port|name|user)'" $DIR/config/config.php
export DBNAME=$(sudo php -r "echo (include '$DIR/config/config.php')['db']['name'];")

# 2. Back up: database, config folder, and the old code
sudo mkdir -p /var/backups/argus && sudo chmod 700 /var/backups/argus
sudo mysqldump --single-transaction --routines "$DBNAME" | gzip > /var/backups/argus/pre-$NEW-$(date +%F).sql.gz
sudo tar czf /var/backups/argus/pre-$NEW-config-$(date +%F).tgz -C $DIR config
sudo tar czf /var/backups/argus/pre-$NEW-code-$(date +%F).tgz -C $(dirname $DIR) $(basename $DIR) --exclude="*/config"
ls -lh /var/backups/argus/pre-$NEW-*            # all three files must exist and not be empty

# 3. Unpack the new release beside the old one and copy it over, keeping only the instance files
sudo rm -rf /root/argus-new && sudo mkdir /root/argus-new
sudo unzip -q /tmp/saip-$NEW.zip -d /root/argus-new
sudo rsync -a --exclude=/config/config.php --exclude=/config/app.key --exclude=/config/installed.lock --exclude=/config/initial-admin.txt /root/argus-new/saip/ $DIR/
sudo chown -R root:www-data $DIR
sudo find $DIR -type d -exec chmod 750 {} \; ; sudo find $DIR -type f -exec chmod 640 {} \;
sudo chown -R www-data:www-data $DIR/config && sudo chmod 770 $DIR/config      # writable during the upgrade, so installed.lock can be updated
sudo chmod 640 $DIR/config/config.php $DIR/config/app.key
cat $DIR/VERSION                                   # must show the new version

# 4. If you edited any of these lists, re-apply your edits (compare with the backup)
mkdir -p /tmp/oldcfg && sudo tar xzf /var/backups/argus/pre-$NEW-config-$(date +%F).tgz -C /tmp/oldcfg
for f in shared_ip_ranges asset_types type_rules service_rules eol modules rbac; do sudo diff -q /tmp/oldcfg/config/$f.php $DIR/config/$f.php >/dev/null || echo "changed in the new release: $f.php (only a problem if you had edited it)"; done

# 5. Reload PHP so the new code is used
sudo systemctl reload php8.3-fpm 2>/dev/null; sudo systemctl reload apache2
```

**6. Run the database upgrade.** The new release adds tables (the upgrade page lists them), so the upgrade page needs an administrative database login once. Create a temporary one limited to the Argus database:

```bash
export ADMINPW=$(openssl rand -base64 24 | tr -d '/+=')
sudo mariadb <<EOF
CREATE USER IF NOT EXISTS 'argus_admin'@'localhost' IDENTIFIED BY '$ADMINPW';
GRANT ALL PRIVILEGES ON \`$DBNAME\`.* TO 'argus_admin'@'localhost' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'argus_admin'@'localhost';
FLUSH PRIVILEGES;
EOF
echo "Upgrade DB login: argus_admin / $ADMINPW"
```

Then allow only your own IP to open the upgrade page while you work (`install.php` is the upgrade page; the package restores it even if you deleted it earlier):

```bash
export ADMIN_IP=203.0.113.10        # your IP
sudo tee /etc/apache2/conf-available/argus-install.conf >/dev/null <<EOF
<Directory $DIR>
    <Files install.php>
        Require ip $ADMIN_IP
    </Files>
</Directory>
EOF
sudo a2enconf argus-install && sudo apache2ctl configtest && sudo systemctl reload apache2
```

In the browser: open `https://your-host/` (it redirects to `install.php`). The page shows the installed version, the new version and the pending migrations. Sign in as a `super_admin`, tick the backup confirmation, enter the `argus_admin` login and password, and click **Upgrade now**. The log should end with the migrations applied and no errors. Collectors get a short 503 during this and retry on their own.

**7. Clean up after the upgrade:**

```bash
sudo chmod 750 $DIR/config
sudo a2disconf argus-install && sudo systemctl reload apache2
sudo mariadb -e "DROP USER 'argus_admin'@'localhost';"
sudo rm -rf /root/argus-new /tmp/oldcfg
sudo mariadb -e "SELECT COUNT(*) AS migrations FROM \`$DBNAME\`.schema_migrations"        # 47 after upgrading to 2.3.0
sudo cat $DIR/config/installed.lock; echo
```

**8. Make sure the scheduled jobs of this release exist.** 2.2.0 added jobs. Check the file and add any line that is missing (section 11 has the full list):

```bash
sudo cat /etc/cron.d/argus 2>/dev/null || echo "no /etc/cron.d/argus yet"
grep -c "" /etc/cron.d/argus; grep -E "snmp-poll|vcenter-poll|monitor-run|contract-alerts|lifecycle-alerts|incident-alerts|compliance-snapshot" /etc/cron.d/argus
```

**9. Verify.** Sign in; the sidebar should show **Argus** and the tagline; **Assets & Workstations**, **Network Discovery**, **VMware** (if you have the permission) and the new menu items load. Run the lock-down check from section 10 again (every line 403 or 404). Check `sudo tail -50 /var/log/apache2/argus-error.log` for errors.

**10. Collectors.** Existing collectors keep working. To get the 2.2.0 features (hardware and software inventory, Docker containers, server roles), download the new collector package from the console and run `Install-Collector.ps1` again on the PCs (the existing configuration is kept). Do a pilot first.

**Rollback** (if the upgrade page fails or the site misbehaves):

```bash
# restore the database from the pre-upgrade dump
sudo mariadb -e "DROP DATABASE \`$DBNAME\`; CREATE DATABASE \`$DBNAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
zcat /var/backups/argus/pre-$NEW-$(date +%F).sql.gz | sudo mariadb "$DBNAME"
# restore the old code and config
sudo tar xzf /var/backups/argus/pre-$NEW-code-$(date +%F).tgz -C $(dirname $DIR)
sudo tar xzf /var/backups/argus/pre-$NEW-config-$(date +%F).tgz -C $DIR
sudo chown -R root:www-data $DIR && sudo chown -R www-data:www-data $DIR/config
sudo systemctl reload php8.3-fpm 2>/dev/null; sudo systemctl reload apache2
```

Restoring the dump is safer than `php tools/migrate.php down`, which reverts one migration at a time. Use the dump taken in step 2 (the file name has that day's date; adjust it if you restore on another day). The database accounts live outside the dump and are kept. If the application cannot write after a restore, re-apply its grants with `php tools/db-grants.php saip_app localhost` (needs the administrative login in the configuration, or run it with the temporary `argus_admin` account).
## 15. Troubleshooting

| Symptom | Check |
|---|---|
| Blank page or 500 | `sudo tail -50 /var/log/apache2/argus-error.log`; missing PHP extension (`php -m`). |
| 404 on every page except `/` | `a2enmod rewrite` and `AllowOverride All`. |
| Installer cannot write config | `config/` must be owned by `www-data` and writable during the install. |
| Installer cannot connect | Use `argus_admin`, not the socket `root`; `systemctl status mariadb`. |
| Collectors get 503 | The site is waiting for an upgrade (run the upgrade page). |
| Collector cannot reach the server | Firewall, DNS name, certificate trusted by the PC, `serverUrl` in `C:\ProgramData\SaipCollector`. |
| Integrations never deliver | Is `dispatch-integrations.php` in cron? `tail /var/log/argus-jobs.log`. |
| Installer or sign-in says "Session expired" | Fixed in the current release (browsers sent `Origin: null` because of `Referrer-Policy: no-referrer`). On an older copy set `Referrer-Policy: same-origin` in `install.php`. Also check that `session.save_path` is writable by the PHP-FPM user and that another app on the same host is not using the same cookie names. |
| `.htaccess` has no effect, no rewrites | `/var/www` is often `AllowOverride None`. Add a `<Directory>` block with `AllowOverride All` for the Argus folder only (for example in `conf-available/argus.conf`, then `a2enconf argus`). |
| `php_value` lines in Apache config do nothing | PHP runs through PHP-FPM (`php8.2-fpm`), so Apache's `php_value` is ignored. Put per-site settings in a `.user.ini` in the Argus folder, or in the FPM pool file. |
| `ERROR 1045 Access denied` for root | On Ubuntu root may need a password: use `mariadb -u root -p`, not `sudo mariadb`. A backup made with `2>/dev/null` and `sudo mysqldump` can be empty; check its size. |
| `Table '...admin_users' doesn't exist` after install | The installer used a different database from the one you are looking at (defaults `saip`/`saip_app`). Check `config/config.php`, then reinstall with your own names (section 9, step 3). |
| Collector: `ServerUrl uses plain http://` | `C:\Tools\SaipCollector\collector.config.json` is kept between installs. Run `.\Install-Collector.ps1 -ServerUrl https://…/api/v1 -EnrollmentKey <key>`; never use `-AllowInsecureHttp` outside a lab. |
| Collector: HTTP 401 on heartbeat after install | An old `credential.dat` and `state.json` in `C:\ProgramData\SaipCollector` belong to another server. Delete both and run `Collect-AiUsage.ps1` once; the PC registers as pending, then authorize it. |
| PC listed but no hardware or software details | Needs collector 2.2.0 built after the `//` comment fix (commit 323517e). Check `collector-error.log` for `'//' is not recognized`; update the installed `Collect-AiUsage.ps1`. |
| Time looks wrong | `timedatectl` and NTP; times are stored in UTC and shown in the user's time zone. |

## 16. Removing Argus without affecting the rest of the server

Everything Argus adds is separate, so it can be removed cleanly. Back up first (section 13), then:

```bash
sudo a2dissite argus && sudo apache2ctl configtest && sudo systemctl reload apache2
sudo rm -f /etc/apache2/sites-available/argus.conf /etc/cron.d/argus /etc/cron.d/argus-backup /var/log/argus-jobs.log
sudo rm -f /etc/php/8.3/fpm/pool.d/argus.conf && sudo systemctl reload php8.3-fpm     # only if you created the pool
sudo mariadb -e "DROP DATABASE saip; DROP USER IF EXISTS 'saip_app'@'localhost'; DROP USER IF EXISTS 'argus_admin'@'localhost'; DROP USER IF EXISTS 'argus_backup'@'localhost';"
sudo rm -rf /var/www/argus
sudo certbot delete --cert-name argus.example.com
```

Use the database name you chose in the installer in the `DROP DATABASE` line. Packages that were installed for Argus (PHP-FPM, extensions) can stay; other sites are not affected by them. To return the web server configuration to how it was, compare with the copies in `/root/pre-argus`.
