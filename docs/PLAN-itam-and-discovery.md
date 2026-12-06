# Plan: full ITAM asset record, security and dependency scans, scan options and progress

Status: **built** (checked against the code on 2026-12-04). Phases 9 to 19 are implemented; the gaps are listed below. Phase 8 (lifecycle documents, hardware and software inventory) is done. Migrations 016 to 023 cover this plan; 024 (managed baseline, not in this plan) was added after it.

### Build status

| Phase | State | Where |
|---|---|---|
| 9a to 9c asset record, suppliers, contracts, financial, relationships, attachments | Done | migrations 016 to 018, `AssetRecordModule`, `ProcurementModule`, `assets.financial.read` |
| 10 scan module, presets, dry run, scan runs | Done | `SaipScan.ps1`, `Scan-Inventory.ps1`, migration 019 |
| 11 connections, dependency engine, Dependencies tab | Done | migration 020, `Dependencies.php` |
| 12 accounts (opt-in, restricted) | Done | migration 021, `AccountsModule`, `assets.identity.read`. Directory connectors still to do |
| 13 network discovery agent | Done | migration 022, `NetworkDiscovery.php`, `Discover-Network.ps1` |
| 14 dashboard, reports, import, Scan now | Mostly done | see gaps below |
| 15 to 19 pages instead of modals | Done | `formPage`, `#asset/{id}/{tab}`, discard guard, test "no screen opens a modal directly" |

### Open gaps

1. ~~Dashboard item for unexpected local administrators~~ **Done:** count on the dashboard (identity permission only), a "Local administrators" report, built-in Administrator excluded, covered by tests.
2. ~~Import fields~~ **Done:** Import Assets now takes asset tag, supplier (linked by name), PO, invoice, cost (financial permission) and contract number (linked to an existing contract), with undo and tests. The old-app importer already carried tag and cost.
3. The collector's own log has no stated retention; only `Scan-Inventory.ps1` keeps logs for 30 days.
4. Directory connectors (Entra ID, Active Directory, Google) and per-category scan timeouts are not built.
5. A real-network test of `Discover-Network.ps1` has not been done.

## 1. Goals

1. Every asset has a complete ITAM record: identity, ownership, classification, lifecycle, warranty, contracts and financials, like a CMDB asset form.
2. Status, assigned user and location are **controlled by the lifecycle documents**, not typed over.
3. The scanner and the collector gather services, certificates, ports, active connections and (opt-in) accounts, with selectable scan options and visible progress.
4. The observed data builds a **service and device dependency map** with impact checks.
5. Privacy first: no new personal data by default, restricted fields behind permissions, everything audit-logged.

## 2. Where we are

- `assets` already has manufacturer, model, purchase_date, warranty_expiry, vendor and cost (migration 014), but **no screen or import can set them**.
- Hardware, software, updates, disks, network, BitLocker, antivirus, firewall, listening ports and local administrators (opt-in) arrive in the daily snapshot (collector 2.2.0, `Scan-Inventory.ps1`, token upload).
- Lifecycle documents (allocation, transfer, return, turnover, pull-out, disposal) exist and set the lifecycle status.
- Asset source enum already includes `network`. Sysmon event 3 (connections) is an optional collector feature.
- Promise to keep unless you decide otherwise: no Windows user names are collected.

## 3. Asset record (ITAM details)

An **asset record page** (`#asset/{id}`) replaces the device window. Tabs: Details, Lifecycle, Contracts & Financial, Hardware & software, Scans, Services, Certificates, Ports & connections, Accounts (restricted), Dependencies, Relationships, AI usage, Attachments, History.

### 3.1 Details tab fields (new columns on `assets` unless noted)

| Section | Fields |
|---|---|
| Identification | asset tag (unique per company, auto-generated with optional prefix), barcode, RFID, subtype, catalog item, part number, manufacturer, model, serial number, machine GUID (existing) |
| Ownership | **owner** (accountable person or department), **assigned user** (custodian, existing employee fields), cost center, business unit, department (existing), location (existing) plus site and room |
| Classification | environment (Production, Test, Dev, DR), use policy (Office, Home, Shared, Kiosk), service level, sensitivity (aligned with AI data classes), security risk, regulatory risk, under change control |
| Lifecycle | status (existing), purchase date, in-service date, useful life (months), end-of-life date, retired date, asset age (calculated) |
| Warranty | warranty start, term (months), expiry (existing, calculated when start and term are set) |
| Notes | notes (existing) |

### 3.2 Fields controlled by the lifecycle

**Status, assigned user and location are read-only on the record.** They change only by issuing a lifecycle document:

- Assign User: allocation or transfer document
- Assign Location: transfer document
- Transfer Stock: transfer document

Every change is numbered, audited and shown in the Lifecycle tab timeline. Owner, cost center and classification are editable (audited).

### 3.3 Contracts, suppliers and financial

- **Suppliers:** name, contact, account number, website.
- **Contracts:** type (warranty, support, maintenance, lease, software license), supplier, contract number, start, end, cost, renewal notice days, document link. Linked to assets many-to-many.
- **Financial:** cost, currency (one per company), PO number, invoice number, salvage value, depreciation method (straight-line), GL code. **Book value is calculated, not stored.**
- Financial fields need the new permission `assets.financial.read` (administrators first).

### 3.4 Relationships and attachments

- **Relationships:** parent, child, depends-on, manual or observed (shared with the dependency map in section 6).
- **Attachments:** links with a label (invoice, PO, warranty certificate). Links only in the first version, no file storage; same http(s)-only validation as policy document links.
- **History tab:** every change to the asset from the audit log, with old and new values.

## 4. Scans

### 4.1 Categories

| Category | Collected | Notes |
|---|---|---|
| Identity | serial number, machine GUID | always on, tiny, needed for matching |
| Hardware | system, CPU, memory, BIOS, disks | exists |
| Software | installed programs, updates | exists |
| Security posture | BitLocker, antivirus, firewall, TPM, Secure Boot | exists |
| Network | adapters, addresses, gateways | exists |
| Services | name, display name, state, start type, run-as account, program publisher | new |
| Certificates | machine store: subject, issuer, thumbprint, validity, key size, self-signed. **Private keys never read.** | new |
| Ports and connections | listening ports with owning program (exists); established connections with owning process, **summarised** | connections new |
| Accounts | local accounts and administrators | opt-in, restricted |
| AI usage | observed AI-related DNS activity | collector is the real source |

### 4.2 Where each scan runs

| Capability | Collector (always on) | `Scan-Inventory.ps1` (one-off) | Network discovery agent (optional) |
|---|---|---|---|
| Services, certificates | daily | at run time | no |
| Accounts | if enabled | if asked (`-IncludeAccounts`) | no |
| Listening ports with program | yes | yes | open ports only |
| Active connections | sampled every 15 min, history | sampling window (`-SampleMinutes`) | no |
| TLS certificate on a port | yes | yes | yes |
| AI usage | continuous (Sysmon DNS) | Sysmon log for last N days, else DNS cache, labelled "limited" | no |
| Finds devices with no agent | no | no | yes, source `network`, state Discovered |

**One shared scan module** (in `SaipCommon.ps1`) is loaded by the collector and the standalone scanner, so a scan is written once. The **network discovery agent is a separate script** (`Discover-Network.ps1`) run from one designated host, so workstation collectors stay least-privileged and never scan the network. It needs an approved scope (address ranges), a rate limit and a recorded authorization.

### 4.3 Scan options

- Presets: **Quick** (identity, hardware, software), **Security** (posture, services, certificates, ports), **Full** (everything except accounts and AI usage), **AI usage only**, **Custom** (comma list).
- Standalone: `-Scan Quick|Hardware,Software|Full`, `-IncludeAccounts`, `-SampleMinutes`, `-TimeoutSeconds` per category, `-DryRun` (lists what would be collected and sent, counts and sizes, uploads nothing).
- Collector: the same categories in `collector.config.json`, each with its own schedule (daily heavy scans, 15-minute connections).
- Safety: low priority, row caps per category (for example 3,000 programs), per-category timeouts so one slow scan cannot hang the run.

### 4.4 Progress and status

- **Verbose on:** progress bar plus one line per category (started, items found, duration, result ok / skipped with reason / failed), connection-sampling countdown, upload size and server reply, summary table. **Verbose off:** one summary line.
- Skips such as "needs administrator" or "BitLocker not available" are **skipped with a reason, not failures**.
- Log file per run, with no tokens, passwords or account names. Exit codes: 0 complete, 1 partial, 2 failed.
- Collector runs headless: same lines go to its existing log.
- **Server:** a `asset_scan_runs` table (asset, agent type and version, categories requested, per-category status, item count, duration). The scan report travels with each upload.
- **Console:** a Scans panel on the asset record (last scan per category, stale and error indicators); Dashboard "Needs attention" items for failed or stale scans; optional **Scan now** (the collector picks up the request on its next check-in and reports queued, running, done).

## 5. Data model and migrations

| Migration | Content |
|---|---|
| 016 | new `assets` columns (section 3.1), asset tag uniqueness and sequence |
| 017 | `suppliers`, `contracts`, `contract_assets`, financial columns, `assets.financial.read` |
| 018 | `asset_relationships`, `asset_attachments`, `asset_scan_runs` |
| 019 | `asset_services`, `asset_certificates` (current state, removed flag) |
| 020 | `asset_connections` (one row per distinct device, process, remote address and port, with first seen, last seen, count; expiring by retention), `dependency_edges` |
| 021 | `asset_accounts` (restricted), `network_scan_scopes` |

Current-state tables follow the existing hardware snapshot pattern. Connection rows are summarised so a busy PC never produces millions of rows.

## 6. Dependency mapping

- **Nodes:** devices, services on them, AI services, external endpoints, identities, certificates.
- **Edges built automatically:** listening port plus process becomes "service runs on device"; a connection to an address belonging to another known device becomes "A depends on B (port, process)"; a connection matching an AI service domain links to the AI register; a service run-as account becomes "runs as"; a certificate on a listening port becomes "uses certificate".
- Each edge shows source (observed, inferred, manual), confidence and last seen. Edges that stop appearing become **stale, not deleted**. Anything ambiguous stays **unmatched**, never guessed (same rule as the asset Review Queue; addresses are matched within one company only).
- **Views:** Dependencies tab per asset (talks to / talked to by), graph view, **impact check** ("what is affected if this device is down or this certificate expires").
- Manual edges and corrections share the Relationships tab.

## 7. Security, privacy and permissions

- New permissions: `assets.financial.read`, `assets.identity.read` (account names, directory identities); ports, connections and accounts keep `assets.security.read`; employee names keep `assets.pii.read`.
- **Accounts are off by default and administrator-only**; the guides state it. Directory identities (Entra ID, Active Directory, Google) come later from connectors, not from each PC.
- Minimisation: user-profile folders are stripped from paths so a user name cannot leak; no command lines or file contents; remote internet addresses kept as addresses only.
- All changes audit-logged; link fields accept only http(s); uploads continue to use scoped tokens; the network scan requires a recorded authorization and approved ranges.
- A data-protection review is advisable before switching account scanning on for staff PCs.

## 8. Dashboard, reports, import

- **Dashboard "Needs attention":** warranties and contracts expiring within 90 days, certificates expiring within 30 days, risky listening ports, unexpected local administrators, failed or stale scans. Same filtered click-through as the other counts.
- **Reports:** warranty expiry, contracts ending, asset value by department, assets by supplier, refresh forecast, certificate expiry, services running as privileged accounts, exposed ports, device-to-device dependencies.
- **Import Assets** template and the one-time old-app import gain the new fields (asset tag, purchase, warranty, supplier, contracts).

## 9. Phases

| Phase | Deliverable | Depends on |
|---|---|---|
| **9a** | migration 016, Details tab and form, asset tag, lifecycle-locked fields, the six existing fields exposed | none |
| **9b** | suppliers, contracts, financial, depreciation and book value, financial permission | 9a |
| **9c** | asset record page shell (existing hardware, AI and lifecycle moved in), History, relationships, attachments | 9a |
| **10** | shared scan module, categories and presets, `-DryRun`, progress and logging, scan-run status (server and Scans panel), collector 2.3.0 with services and certificates | independent of 9 |
| **11** | connections and ports, retention, dependency engine, Dependencies tab, graph and impact check | 10 |
| **12** | accounts (opt-in), identity permission, directory connectors | 10 |
| **13** | network discovery agent, scopes and authorization | 10 |
| **14** | dashboard items, reports, import fields, Scan now, tests and guides | 9 to 13 |

Phase 9 and phase 10 touch different files and can be built side by side. Each phase ends with tests (synthetic data only), updated guides and a release package.

## 10. Risks

- **Connection volume:** mitigated by summarising and expiring old rows.
- **Wrong matches** (private addresses repeat across sites): match within a company, keep unclear ones unmatched.
- **Privacy:** accounts and connections are sensitive; defaults off, restricted, audited.
- **Scanner load on user PCs:** low priority, caps and timeouts.
- **Scope creep in ITAM:** depreciation and contracts are kept simple first (straight-line, links not files).

## 11. Decisions needed (recommended default first)

1. **Asset tag:** auto-generate with an optional prefix per company (recommended), or type by hand?
2. **Owner and assigned user:** keep both (recommended: owner is accountable, assigned user is the custodian)?
3. **Currency and depreciation:** one currency per company, straight-line only (recommended)?
4. **Contracts scope:** warranty and support now (recommended), lease and software licenses later?
5. **Attachments:** links only (recommended) or uploaded files?
6. **Old Inventory app:** does it hold purchase, warranty or cost data to import?
7. **Accounts and identity:** opt-in and administrator-only (recommended), or skipped?
8. **Network discovery agent:** separate script on one host (recommended), or built into the collector?
9. **Collector daily preset:** Quick plus Security (recommended), or Quick only?
10. **Scan now:** remote trigger from the console (needs collector command support), or scheduled scans only?
11. **Log location and retention** for scan logs (for example `C:\ProgramData\SaipCollector\logs`, 30 days).

## 12. Console navigation: pages instead of modals (phases 15 to 19)

Decision: a modal is only for a yes/no decision (confirm a delete, revoke, undo or switch-off, and "Discard changes?"). Records, editing, forms, read-only views and show-once secrets move to pages, tabs or inline panels. This is a console UI change only: no server, database or collector change, and the existing tests (server side) are unaffected.

### 12.1 Why

- The asset record has 14+ tabs that wrap in a modal, blocks the list, has no link of its own, and is a second code path next to the full record page (`#asset/{id}`), so Accounts, History and Lifecycle only exist on the page.
- `formModal()` in `ui.js` has 25 callers; swapping that one helper converts most forms without touching their field definitions.

### 12.2 Inventory of what uses a modal today

| Kind | Examples | Replacement |
|---|---|---|
| Standard forms (`formModal`, 25 callers) | users, companies, policies, requests, service domain, FQDN, integrations, API token, approved range, supplier, contract, financial details, lifecycle document, cancel document, asset edit, relationship, document link, exclude hostnames | routed form view (12.3) |
| Hand-built forms (about 8) | Register AI System, service detail, adoption thresholds, control evidence, classify (single and bulk), import services and FQDNs, DNS domains | routed form view; bulk ones use an inline action panel |
| Read-only viewers (about 10) | event log, delivery log, registry history, workstations per service, readiness report, "what this data cannot tell you", Sysmon capabilities, audit entry detail, lifecycle of an asset, contracts covering assets | existing record tabs, pages with a Back link, or a collapsible note |
| Show-once secrets (3) | enrollment key, collector API key, token secret | result view with Copy and a leave warning |
| Confirmations | delete, revoke, undo, link, import, switch off | stay as modals |

### 12.3 Design

- **Records open on a target tab:** `#asset/{id}/{tab}` (for example `#asset/20/security`). Links choose the tab that matches why the user clicked: certificate report and alert to Certificates, exposed ports to Security, warranty to Contracts and financial, scan problems and failed-scan pills to Scans, dependency rows to Dependencies, Review Queue and plain row click to Details. Switching tabs replaces the URL (no history entry per tab). A tab the role cannot see falls back to Details.
- **List state:** search, filters, sort and page are saved before navigating and restored on Back.
- **Record page:** sticky header with title, state pills and actions (Scan now, Upload scan file, Edit); tabs grouped as Overview, Hardware and Software, Security, Operations, AI, Records.
- **Form view:** `formModal` becomes `formPage` with the same options (`title`, `fields`, `save`, `done`). Routed (`#procurement/supplier/new`, `#users/edit/7`), breadcrumb, sticky Save/Cancel, same validation messages.
- **Unsaved-change guard:** dirty tracking; Cancel, Back, a menu click or closing the tab asks "Discard changes?" in the confirmation modal. Untouched forms and saved forms leave silently. One hash-change interception point.
- **Return target:** each form remembers where it was opened from and returns there after Save or Cancel (for example add relationship returns to the Relationships tab); never hard-coded.
- **Bulk actions** (classify or exclude many, import services) use an inline action panel above the list so the row selection is not lost.
- **Show-once secrets:** result view with the value, a Copy button and a warning; leaving asks "Have you stored it?". The value is never placed in the URL.
- **Guard:** after conversion `modal()` is internal to `confirmModal`; a check fails if any other file calls `modal(` directly.

### 12.4 Phases

| Phase | Deliverable | Depends on |
|---|---|---|
| **15** | Foundation and the asset record page: `#asset/{id}/{tab}` routing and role fallback, list-state restore on Back, form view with dirty guard and return target, record as a page only with grouped tabs, sticky header and inline edit, every record link names its target tab | none |
| **16** | Assets-area forms: assets.js, record.js, procurement.js, netdisc.js (lifecycle document issue and cancel, relationship, document link, supplier, contract, financial details, approved range); viewers: lifecycle of an asset, contracts covering assets | 15 |
| **17** | Administration forms: admin.js and integrations.js (users, change password, companies, delete company, integrations, API token); show-once secrets (enrollment key, token secret) as result view; audit entry detail and delivery log as pages | 15 |
| **18** | Monitoring and registry forms: registry.js, fqdn.js, app.js (single and bulk classify, exclude hostnames, DNS domains, import services and FQDNs, FQDN, policy, request, service domain, Register AI System, service detail, adoption thresholds, control evidence); viewers: registry history, workstations per service, readiness report, event log, Sysmon capabilities, "what this data cannot tell you" | 15 |
| **19** | Clean-up and guard: `modal()` made internal to `confirmModal`, no-direct-modal check, keyboard focus on open and leave, phone width, Cancel behaviour of every form, guides updated for the new navigation | 16, 17, 18 |

Phases 16, 17 and 18 are independent of each other and can be reordered. A form not yet converted keeps its modal until its phase, so the app works between phases. Each phase ends with the suite green, a browser check list for every converted form (renders, validation errors, Save returns to the right place, Cancel on an untouched form is silent, Cancel on a changed form asks) and a short report.

### 12.5 Risks

- The Back button and menu clicks while a form is dirty need one interception point (hash-change guard) that must not loop.
- Several forms are reached from more than one place, so the return target must come from the opener.
- The change touches nearly every JS file; forms that need data the environment lacks (integrations, tokens) are checked with synthetic records created and deleted during the check.
- Restoring list state on Back is the fiddly part, because the grid keeps its state in memory.
