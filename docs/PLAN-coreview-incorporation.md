# Plan: incorporating CoreView ideas into Argus

Status: Phase 0, 0b, 1b, 6b and 7b built, so Release A is complete; Release B Phases 2 (warranty and end-of-life, migration 031) and 3 (contract renewals and vendor register, migration 032), 4 (purchasing: requests, orders, receiving, migration 033) and 5 (stock, leases, audits, disposal, migration 034) built, so Release B's hardware lifecycle is complete, and Phase 1 (signed licence file and asset metering, migration 035) is built, so Release B is complete, and Release C has started with C1 (sites, rooms and racks, migration 036), C2 (IP addresses, migration 037) and C3 (health rules and alerts, migration 038) and C4 (report builder and board, migration 039), so Release C is complete (C4: `ReportBuilder`, Report Builder and My Board pages; C3: `Monitor`, Health & Alerts page, `tools/monitor-run.php`; C2: `Ipam`, IP Addresses page; C1: `Locations`, Sites & Racks page; 1: `Licence`, licence card on Companies > Modules, `tools/licence-issue.php`; 5: `Hardware`, `HardwareModule`, Stock & Audit page; 4: `Purchasing`, `PurchasingModule`, Purchasing page; 3: `Renewals`, Renewals and Vendors tabs, `tools/contract-alerts.php`; 7b: migration 030, `BusinessServices`, Business Services page and asset tab; 6b: migration 029, `ServiceDiscovery`, `roles` scan, Discovered Services page; 1b: migration 028, `TypeRules`, Detection rules; 0b: migration 027, `config/asset_types.php`, Asset Types page; 2026-12-05: migration 026, `config/modules.php`, `app/Licensing.php`, Companies > Modules; 630 tests pass); later phases planned. Companion to `PLAN-itam-and-discovery.md`.

## Stack: unchanged

PHP 8.2, MariaDB, Slim, the Bootstrap single-page console, the PowerShell collector, and command-line jobs run by the scheduler. Nothing from CoreView's stack comes over.

**Adopted from CoreView**
- Ideas: a two-gate check (licensed module, then role permission); evidence and confidence on discovered links; an honest Supported / Partial / Planned label on each capability.
- Data and scripts: the service rules library; PowerShell collectors for Windows features, SQL instances and Docker; end-of-life lists (later).
- Documentation: the guide's layout.

**Left out:** Python and FastAPI, Celery and Redis, React, PostgreSQL and SQL Server, edge probes, GraphQL, the licensing authority service, agentless SSH/WinRM/SNMP jobs.

## What counts as critical

Licence and role control, asset types and their presentation, services discovery, and service-to-device mapping. Everything else is later.

## Rules for every phase

One migration, tests (synthetic data only), updated guides, its own role permissions. Existing companies keep every feature they have today.

## Release A: critical

| Phase | Goal | Main deliverables | Effort |
|---|---|---|---|
| 0 | Licence and role control | `config/modules.php` module list; per-company `tenant_modules` table with optional expiry; licence gate on menu, API ("module not licensed") and the permission list sent to the browser; "Modules" switch on Companies for the platform administrator; role packs and a read-only role-by-module matrix; existing companies start with everything on | M |
| 0b | Asset types and presentation | Category and type tables (12 categories, 38 types, icons, licensed-node flag); free-text types migrated (old column kept until verified); Import accepts type names and aliases; type chip, category tabs with counts, list filters; dashboard "by category" and "by type", Unclassified tile; Asset types page | M |
| 1b | Automatic type detection | Editable rules table (port, OS, model, MAC vendor, host name) run after each scan and network discovery; guesses labelled "(guess)"; a manual choice is locked | S-M |
| 6b | Services discovery | New scan category: Windows roles and features, IIS sites, shares, DHCP, DNS (heavy ones opt-in, with caps and timeouts); service rules library (~30 rules); suggestions queue to accept or dismiss; page with bulk actions | M |
| 7b | Service-to-device mapping | Business services, applications and components bound to devices by role, port and process; one-click accept of a suggestion or manual add from either side; service map graph; "Services" tab on the asset; impact check with single points of failure; CSV export | M-L |

0b and 6b can run side by side after Phase 0. 7b needs 6b.

## Release B: next, when needed

| Phase | Goal |
|---|---|
| 1 | Signed licence file and asset metering (built) |
| 2 | Warranty and end-of-life dashboards and alerts; bundled end-of-life lists (dates to be checked) |
| 3 | Contract renewal calendar, reminders, vendor register (built: builds on the existing suppliers and contracts of migration 017) |
| 4 | Hardware lifecycle, first half: requests with approval, purchase orders, receiving (built) |
| 5 | Hardware lifecycle, second half: stock levels, leases, audit, disposal (built) |

## Release C: later

| Phase | Goal |
|---|---|
| C1 | Sites, rooms and racks: location records, rack contents by unit, assets placed in rooms and racks, creation from the free-text site and room already on assets (built, migration 036) |
| C2 | IPAM and subnets: subnet records with CIDR, address use from scans and network discovery, conflicts and free ranges (built, migration 037) |
| C3 | Monitoring and alerts: availability from scan and discovery recency, threshold rules, alerts to the SIEM / webhook channel (built, migration 038) |
| C4 | Report builder and widget dashboards: saved report definitions over the existing data, pinned tiles (built, migration 039) |

Each follows the rules for every phase. C2 builds on C1 (a subnet can belong to a site) and on the network discovery already in place.

## Release D: maps

Asset Map (site positions on a map) and Network Map (subnets, devices, dependency links), after CoreView's site map and topology pages but with no map or graph library (built, migration 041).

## Menu, security and virtual machines

The menu is regrouped by licensable module (Shadow AI, Assets, Infrastructure & Network, Lifecycle & Procurement, Services, Security, Monitoring, Reports, Governance & Audit, Integrations, Administration). A new licensable module Security posture holds the fleet security pages. Hyper-V guests are read by the roles scan and linked to their host (built).

## Customer health checks: planned, deferred

Status: planned and deferred on purpose; nothing is built. Not a CoreView item: it comes from running health checks of customers' servers.

**Goal:** scan the servers of customers during a health check, understand what they have and its status, and keep it apart from the company's own assets.

**Approach:** one company per customer (for example "Customer - Acme (health check)"). Companies already isolate assets, scans, reports, users, licences and audit logs, so nothing mixes with the Service IT Plus company. The customer runs only `Scan-Inventory.ps1` once per server as administrator (no installation, no AI collector, no Sysmon, read-only); the scan files come back to us and our staff upload them into the customer's company. Accounts and the roles scan stay off unless the customer agrees. Customers never sign in.

**H1, operating model (no code):** create the customer company with only the modules it needs and a licence end date; a one-page run sheet; a "what the scan reads" note that states the retention rule; a naming rule; a trial run. Today the Assets list, Security Posture, Patches, Warranty & End-of-life, Certificates, Exposed Ports, Health & Alerts and exports already work for it.

**H2, additions (code, about 2 to 3 days plus half a day for retention):**
- a company type "customer health check" with the visit date, kept out of our own totals;
- bulk upload of many scan files labelled with the visit;
- a server-only view ordered by findings;
- one branded PDF/Excel health-check report per customer (servers, operating system and end of support, patch age, disks nearly full, TPM, firewall, antivirus, BitLocker, expiring certificates, risky ports, roles found, summary of findings);
- "since last visit" comparison;
- retention (below).

**Retention (decided):** keep a customer's scan data for **1 year** after the report is delivered. **No automatic deletion, ever**: the purge job never touches these companies. A platform administrator can **archive** a customer company instead of deleting it: hidden from the company switcher and lists, read-only (stored data and exports still work), no uploads, skipped by scheduled jobs, and it can be un-archived and fully restored. This needs an "archived" company status. **Delete** stays manual (platform administrator, typed-name confirmation, audit history kept), with a warning when the company is under 1 year old. After 12 months the Companies list shows "Due for review: archive or delete" as a reminder only. Archive, un-archive and delete need a reason and are written to the audit log.

**H3, later if wanted:** a customer upload portal and recurring health-check reminders.

**Open decisions (suggested answers):** one company per customer (yes); uploads by our staff only (yes); roles scan off by default (yes); PDF/Excel delivery only, no customer sign-in to the console (yes).
## Parked

SNMP discovery is built (v2c GET, migration 040). VMware vCenter import is built (REST API, migration 042; tested against a fake server only). Docker containers are built (collector roles scan, shown on the host record). Cloud connectors, the assistant, agentless SSH/WinRM discovery, flows.

## Ivanti Neurons for ITSM: deferred

Not built now. The design supports both cloud and on-premises.
- Connection settings: deployment type (cloud or on-premises), base URL, API key stored encrypted, TLS verification on. On-premises only: private addresses and a custom certificate authority.
- Prerequisites: Phase 0 (module licence), Phase 0b (asset types), the existing deviations feature.
- Steps: I1 connection, test, field mapping, dry run. I2 CI push. I3 pull-back of owner and classification. I4 tickets from unauthorised deviations. I5 (optional) check baseline change references against Ivanti Change numbers.
- Before the first live run: confirm Ivanti object and field names on a real tenant (CoreView's adapter was never live-tested).

## Risks

- Existing data: migrating free-text types in 0b must lose none; keep the old column until verified.
- Privacy: services scripts read sensitive details (shares, DHCP scopes). Opt-in, role-restricted, audited.
- Scope creep: each phase has the end point above; new ideas go to Release B or C.
