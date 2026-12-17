# Argus 2.4.0 execution plan

This file is the working plan for 2.4.0. Read it at the start of every session on this project, work from it, and keep it current.

## How to work from this file

1. Work **one phase at a time**, and only when the user says "Start Phase N". Do not start the next phase on your own.
2. At the start of a phase, set its status to `in progress`. Tick each task (`[x]`) as it is finished and verified, and write what changed in the phase's "Result" line.
3. Every phase ends with: tests added and passing (`/c/xampp/php/php.exe tests/run.php http://127.0.0.1:81/2026/saip`), admin guide and README updated, then a wrap-up that says what is not verified (for example, anything not opened in a browser).
4. Run the migration tool after adding a migration: `/c/xampp/php/php.exe tools/migrate.php`. New migrations start at **048** and always come with a `.down.sql`.
5. Keep the plan honest: if a decision changes or a task turns out wrong, edit this file and tell the user.

## Standing constraints (never break these)

- Never touch `/var/www/html/inventory` (mention only).
- **No git commands unless the user asks.** Do not commit `.mock-tmp/`. Never commit secrets (`config/app.key`, `config/installed.lock`, licence private keys).
- The user types passwords. Never enter the user's credentials. For automated browser tests only, use throwaway `zt-` test users created by the test suite on the local dev site.
- No real users, companies, tokens, integrations, licences or documents on real data. Tests create and delete their own.
- No new libraries or stack change (PHP 8.2, MariaDB, Slim 4, the hash-routed JavaScript front end).
- The licence private key never goes on a server or into the repository. Only the public key is deployed.
- Do not rename system identifiers: database name, namespace `Saip`, `X-SAIP-*` headers, CEF vendor field, `SAIP_ENV`, `SaipCollector` paths and zip, `Saip*.ps1` names, the `SAIP-AI-Usage-Collector` scheduled task.
- Do not read CoreView secrets.
- Customer health checks, Ivanti, cloud connectors, assistant, flows and agentless SSH/WinRM stay deferred.
- Wording: "readiness aid" and "aligned", never "NPC compliant" or "certified". The customer's data protection officer or counsel validates legal wording.
- Commit messages end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.
- Dev site: `http://127.0.0.1:81/2026/saip` (Apache on port 81). Python is not installed: use PHP scripts, `sed` and the Edit tool. After editing with a script, check that the edit applied.
- After a `VERSION` bump the app shows "Upgrade in progress" until `config/installed.lock` has the same version. Update the dev lock and run the migrations.
- Scratch files go in the session scratchpad, not in the project.

## Status

| Item | State |
|---|---|
| 2.3.0 compliance readiness (NIST AI RMF, CSF 2.0, NPC, privacy registers, incidents, risk register, evidence packs; migrations 043-047) | Done, committed locally as `7bad570`, **not pushed**, tests 1161 passed, **not browser-verified, no release built** |
| 2.4.0 | P1, P2 done; P3 to P9 partly done with carry-overs (see each). Not committed. |

## Accepted decisions

### Licensing model
- **Foundation (always on):** dashboard, sign-in, basic user management, companies, audit log, settings, licence page, agent enrollment and downloads, the agent's device record with the minimum identity (hostname, serial, MAC, machine GUID, IP), and a read-only list of agent devices. **Shadow AI always includes agent discovery.**
- **Bundles are presets only, inside the issuer tool.** The signed licence (v2) lists every module explicitly, so each module is individually controllable. The server never needs to know the presets.
- **New companies with no licence file get Foundation only.** Server setting `licence_required`: on by default for new installs, off for upgrades so existing companies see no change.
- **Operator module switches stay but can only narrow** what the licence grants. A licence file alone grants modules.
- **One expiry date per licence.** Limits enforced first: managed assets, agents (collectors), users. API tokens when Integrations is sold. Discovered and ignored assets stay free.
- Old module names and v1 licence files keep working through a mapping (`assets` maps to `asset_discovery` + `asset_management`; `asset_limit` maps to `managed_assets`). Shadow AI files automatically include agent discovery.
- **Downgrades never delete data.** A module that is off is hidden and no longer collected; its data returns on renewal.
- No phone-home. Licence checks use the signed file and the server clock.

### Packs, modules and presets

| Module key | Pack | Covers |
|---|---|---|
| `core` (implicit) | Foundation | as above |
| `ai_shadow` | AI+ | AI register, domain discovery, adoption, risk matrix and scoring method, AI usage, AI Fleet Inventory |
| `ai_governance` | AI+ | Policies, access requests, ISO 42001 |
| `asset_discovery` | Discovery+ | Discovered assets, review queue and matching, ignore/unignore |
| `network_mapping` | Discovery+ | Network Discovery, SNMP, vCenter, IP address management, Asset Map, dependencies |
| `detail_hardware`, `detail_software`, `detail_identity`, `detail_connections` | Discovery+ | The matching scan categories and pages |
| `business_services` | Discovery+ | Business Services and their dependencies |
| `asset_management` | Assets+ | Managed register, adopt, tags, types, import, sites and racks, baselines and deviations |
| `asset_lifecycle` | Assets+ | Lifecycle documents, warranty and end of life, purchasing, renewals, financial data |
| `detail_security` | Security+ | Posture, patches, certificates, exposed ports, privileged services |
| `detail_services` | Security+ | Discovered services, server roles and shares |
| `detail_accounts` | **Accounts add-on** | Local accounts and administrators |
| `compliance` | Compliance+ | Features: `frameworks`, `privacy`, `incidents`, `risks`, `evidence_packs` |
| `integrations` | Add-on | SIEM, webhooks, API tokens |
| `reports_plus` | Add-on | Report Builder, My Board, scheduled and bulk exports (each module keeps its own basic reports) |
| `enterprise_access` | Enterprise controls | Features: `sso`, `mfa_enforcement`, `custom_roles`, `access_review` |

- Modules can declare `depends` (adopting a device needs `asset_discovery` and `asset_management`), `includes` (`ai_shadow` includes agent discovery) and `features`.
- **Compliance features by edition:** Professional gets `frameworks` + `risks`; Enterprise gets all five.
- **Presets:** `ai-plus`, `discovery-plus`, `assets-plus`, `security-plus`, `compliance-plus`, `integrations-plus`, `reports-plus`, `accounts-plus`, and editions `starter` (Foundation + one pack), `professional` (three packs + reports_plus), `enterprise` (everything + enterprise_access), `trial`.
- **Detail modules follow agent scan categories** (`identity, hardware, software, security, network, services, certificates, ports, connections, accounts, roles`): the server tells the agent which categories to run; ingest drops unlicensed ones (stored data of other categories is untouched); reads, reports, exports and Dashboard lines hide them.
- Known overlaps to resolve in P2: `local_admin` belongs to Accounts (today it is stored under `security`); patches/hotfixes belong to Security; services that show a run-as account stay in Services.

### Licence file v2 (signed, Ed25519, as today)
`licence_id`, `company` (must match), `edition` (label only), `issued_at`, `expires_at`, `grace_days` (default 14 paying, 0 trial), `after_expiry` (`read_only` then `lock`), `trial` (days), `modules` (final explicit list), optional `features` per module (omitted = all), `limits` (`managed_assets`, `discovered_assets`, `collectors`, `users`, `api_tokens`; null = unlimited), lineage (`trial_of`, `extended`, `converted_from`), `note`.

### Issuer tool (`tools/licence-issue.php`, signing on the operator's machine only)
`--list-modules`, `--list-presets`; `--preset=` plus `--add=` / `--remove=`; `--modules=`; `--features=module:f1,f2`; `--limits=k=v,...`; `--expires`, `--grace`, `--after-expiry`; `--trial=30`; `--extend-from=<file>` (one extension of up to 14 days, override flag for more); `--convert-from=<trial file>`; `--from=<file>` for renewals and upgrades; `--dry-run` and `--sheet=file.md` (entitlement sheet shown before signing, with dependencies the tool added); `--verify <file>`. Refuses unknown modules, missing dependencies, missing company, impossible dates.

### RBAC
- **Effective permission = role permission AND licensed permission.** Platform administrators are subject to the company's licence when working inside a company (company and licence management pages stay available).
- Permission registry: every permission string is registered to a module (and feature). A build test fails on a route with an unregistered permission or a module route with no permission.
- Finer permission names per module (read, write, export, delete for sensitive ones). **Old names (`assets.read`, `assets.security.read`, `assets.identity.read`, `assets.financial.read`) stay as aliases for one release and are retired in 2.5.0;** log use of an alias.
- Role defaults: IT administrator read/write on every licensed module; Auditor read on every licensed module; Management viewer excludes security detail, accounts, services detail and financial data. New role templates (hidden when modules are unlicensed): Data protection officer, Compliance manager, Security analyst, Service desk.
- Custom roles (with `enterprise_access`): only from permissions the company is licensed for; dormant permissions kept but never offered; a role cannot exceed its creator.
- Customer admins see their licence and effective permissions read-only. Permission matrix and access review report (who has what, last sign-in, disabled accounts).

### Trial lifecycle
- 30 days; one extension of up to 14 days (override flag for more); 0 grace; then read-only 30 days, then lock; retention 60 days after lock; **deletion is never automatic** (platform administrator confirms, audit-logged with counts).
- **Default end path is convert in place** (issue a production licence for the same company). Other paths: extend, clean start (keep setup), export and close. A brand-new company is a manual operator task.
- Trial wrap-up screen from 14 days before expiry (platform administrator, plus a read-only version for the customer admin). Convert runs a production readiness checklist: remove test users and tokens, revoke unknown collectors and regenerate the enrollment key, force manual collector approval, review roles and MFA, confirm Data Privacy Act role and DPO details, delete marked sample data, take an automatic start-of-production compliance snapshot.
- Export package (customer admin may self-serve while read-only; platform administrator always): assets and inventory (licensed modules), AI register and usage summaries, compliance answers and evidence notes, privacy/incident/risk registers, snapshots with fingerprints, users (names and roles only), audit log for the period, manifest with counts and hash. **Never included:** password hashes, API keys and tokens, enrollment keys, integration secrets. Download is audit-logged, permission-checked, link expires.
- Clean start: operator chooses categories to clear; always keeps company, users and roles, settings, licence and the **audit log**; a full export is taken first and held 30 days; operator types the company name to confirm; audit-logged with counts. Agents stay enrolled and repopulate.
- Trial profile: Foundation + `ai-plus` + `discovery-plus`, 25 managed assets, 5 users, 5 collectors, no integrations, no reports_plus, exports row-limited.

### Agent enrollment and security
- Short-lived enrollment tokens (7 days, use count) replace the long-lived company key as the main path; the old key keeps working during a transition period. Optional binding of a token to an expected hostname, serial or machine GUID.
- **Forced manual approval of new collectors**, recording who approved. Company marker checked on every submission. Server pinning (public key fingerprint, not the certificate) and signed packages. Package build id recorded at enrollment, revoke-by-package, "who enrolled this" view. Alerts: new enrollment, unexpected IP range, duplicate machine GUID, enrollment spike. Optional per-company agent IP allow-list.
- Sign-in: OIDC with Microsoft Entra ID first (SAML only on request), group-to-role mapping, per-company switch to disable local passwords. MFA (authenticator app, recovery codes) required for administrators, optional per company for others. NIST 800-63B password guidance (keep 12 minimum, breached-password check, no forced rotation). Invitations, password reset, session list with revoke, rate limiting on console sign-in and all API routes.
- Isolation: logical isolation (company id on every row) with an automated isolation sweep as a build gate. **No site/department scoping in 2.4.0.** Evidence: links in 2.4.0, uploads later. Workflow and scheduled reports are 2.5.0. External penetration test before the first enterprise customer.

## Phases

Status values: `not started`, `in progress`, `done`.

### P0. 2.3.0 release housekeeping (prerequisite, user-driven)
Status: not started
- [ ] User walks through every new page (Compliance, Privacy registers, Breach & incident register, Risk register, Evidence packs) as admin, auditor and viewer; fix anything found.
- [ ] Build the 2.3.0 release only when the user asks: `php tools/make-release.php`.
- [ ] Deploy to the Ubuntu server only when the user asks.
- [ ] Push the local commit only when the user asks.

### P1. Verification gates (blocks everything)
Status: **done**
- [x] P1.1 Route inventory: `app/RouteInventory.php` reads the real Slim application; `php tools/route-inventory.php` (`--md`, `--perms`, `--check`) and the reviewed table with findings in `docs/module-inventory.md`. The `--check` rules also run in the test suite.
- [x] P1.2 Isolation sweep in `tests/run.php` ("Route inventory, isolation and licence-gating sweeps"): every console id route probed as company B against company A's ids (GET and POST), and every list route checked for A's records in B's answers.
- [x] P1.3 Gating sweep: for each current module switched off, every route that module alone owns must answer 403 `module_not_licensed` (241 routes), and the Dashboard must still load.
- [x] P1.4 Browser smoke test with a throwaway company and user on the local dev site: 54 pages, plus the Dashboard with all modules off and with each module off alone. Procedure in `tests/browser-smoke.md`.
- [x] P1.5 Upgrade rehearsal: `php tools/upgrade-rehearsal.php --from=043 --yes` copies the live database, rolls 043-047 back, applies them again, and compares schema and row counts; documented in `docs/DEPLOYMENT.md` section 8.
- Result (tests: **1168 passed, 0 failed**; the suite now takes about 3.5 minutes):
  - **Defect found and fixed by the isolation sweep:** `POST /assets/import/{id}/cancel` did not check the company, so company B could clear the preview data of company A's import batch. It now answers 404 for another company's batch (`app/Modules/AssetImportModule.php`).
  - **Defect found and fixed by the browser smoke test:** with no module licensed the Dashboard failed ("Cannot set properties of null"), because `setBadges` assumed menu badges that do not exist when a module is off. This matters for "Foundation only" companies (`assets/app.js`).
  - The 54 pages including the new compliance pages load without errors; the earlier Dashboard error (`at is not defined`) is confirmed fixed.
  - Rehearsal: rolling back 043-047 removes 7 tables and `tenants.privacy_role` and leaves older tables untouched; applying again restores an identical schema; a second run is a no-op. **A rollback drops the data of the tables those migrations created** (for example the compliance answers the user entered), so back up first.
  - Findings that drive P2 and P3 are listed at the top of `docs/module-inventory.md` (for example `assets.*` covers 134 routes with one read and one write permission for both discovered and managed assets; `audit.read`, `monitoring.write` and `collectors.*` are mis-owned).
- Not covered yet (carry into later phases): saved routes with two id parameters and non-numeric parameters in the isolation sweep (only the gating sweep handles them); browser smoke runs as `it_admin` only (auditor and viewer pages not yet browsed); collector-key endpoints are covered by their own tests, not by the sweep.

### P2. Module registry, permission registry, licence v2, issuer tool
Status: **done** (with the carry-overs listed below)
- [x] P2.1 `config/modules.php` is the single registry: Foundation (core areas) plus 18 modules, each with pack, legacy name, permission patterns (`area.action`, `area.sub.*`, `area.*`; the most specific wins; several owners = any one grants), `depends`, `needs_any`, `features`, `scan` categories; presets (packs), editions (Starter, Professional, Enterprise, Trial) and the limit keys. `Licensing` is rewritten on top of it (`modulesFor`, `isCore`, `expand`, `feature`, dependency resolution).
- [x] P2.2 Build test: every permission in use is Foundation or owned by a module (`RouteInventory::problems()`, in the suite and `tools/route-inventory.php --check`); registry, presets and editions are validated in the suite. `docs/module-inventory.md` regenerated.
- [x] P2.3 Licence v2 (`v:2`: edition, features, limits, trial, after_expiry) and v1 compatibility (2.3.x names expand; a v2 file with an old name works). Migration 048 adds `tenants.licence_required` (default 0, so upgraded companies are unchanged) and converts the old module switches to the new module keys (down migration reverses it). Companies can be created or edited with "Licence required" (Foundation only until a licence file is installed).
- [~] P2.4 Overlaps: ownership is resolved in the registry (accounts = `assets.identity.*` -> `detail_accounts`; `services.*` is granted by either `business_services` or `detail_services`; patches/security detail -> `detail_security`). **Not done, moved to P3:** splitting the stored data itself (`local_admin` items vs identity, patches vs security, service run-as vs services) and the state-aware asset routes.
- [x] P2.5 Issuer tool: `--list`, `--edition`, `--packs`, `--modules`, `--without` (refuses to remove a dependency), `--features`, `--limits`, `--assets`, `--trial`, `--after-expiry`, `--dry-run` (entitlement sheet), `--verify`. Renew, extend and convert are done by issuing again with the same `--id`; there is no separate command.
- [x] P2.6 Customer-visible Licence page: the Modules page shows each module with its pack, and the licence card shows edition, trial, restricted features, limits and state; a "licence required" notice. **Not done:** a read-only version for company administrators (today only platform administrators open it), and showing the licence on the company's own menu.
- Result (tests: **1187 passed, 0 failed**): v1 and v2 files install and behave as documented; tampered, unknown-module, unknown-limit, bad-feature files fail; Foundation-only for licence-required companies; packs resolve to the documented modules; the existing gating sweep covers all 18 modules.
- Carry-overs: enforcement of features, counted limits (collectors, users, api_tokens, discovered_assets) and `after_expiry=read_only` is P3; the agent configuration still ignores the `scan` categories (P3.3); the licence is not yet shown to company administrators (P3/P6).

### P3. Enforcement and the asset split
Status: **partly done** (core enforcement in; the items under "Not done" remain)
- [x] P3.1 Enforcement in `RequirePermission`: `read_only` expiry (`Licence::readOnly`; modules stay on for reads, every non-GET on a module permission returns 403 `licence_read_only`); feature gating by route (`Licensing::featureForPath`, 403 `feature_not_licensed`; used for the five Compliance features). Expired without read-only still turns modules off as before.
- [x] P3.2 Asset split by state: discovered and ignored assets belong to `asset_discovery`, managed to `asset_management`. The list shows only licensed states, any `/assets/{id}...` route refuses an asset whose state is unlicensed (403), adopting needs both modules. (`Licensing::visibleStates/stateAllowed`.)
- [~] P3.3 Scan categories: each module lists the categories it owns; ingest stores only licensed categories and never wipes stored data of the others; asset detail hides data of unlicensed detail modules; the heartbeat answer carries `scan_categories`. **Not done:** the PowerShell collector does not read `scan_categories` yet (presets and "Scan now" are not filtered on the agent; the server drops the extra data), and the old `local_admin` item still travels with the `security` category (only its display is gated by `detail_accounts`).
- [~] P3.4 Followed the registry: menu (by permission), Dashboard "needs attention" security and accounts lines. **Not done:** global search, report catalogue and builder bases, saved reports with an unlicensed column, exports, scheduled jobs, in-app guide, and showing only licensed tabs on the Assets page.
- [x] P3.5 Compliance facts whose source module is off show "Not available" (neither pass nor fail).
- [~] P3.6 Limits `collectors`, `users` and `api_tokens` are enforced on new records (409 `licence_limit`; existing records untouched), plus the existing managed-assets limit. **Not done:** the `discovered_assets` limit, warnings before the limit, grace, and the API tokens created by download bundles.
- Result (tests: **1206 passed, 0 failed**): asset split, read-only expiry, feature gating, scan categories, limits and compliance facts are covered.
- Not verified: Shadow AI only end to end with a real agent (registers, sends usage and heartbeat, device read-only, cannot be adopted). Adoption is refused and the list is read-only by state, but "Scan now" is still allowed because AI+ includes asset discovery by decision.

### P4. RBAC for modules
Status: **partly done** (templates, effective permissions, access review, separation of duties; custom roles and aliases deferred)
- [~] P4.1 Finer permission names and the alias layer: **not done, deliberately.** Permission names did not change in P2/P3 (the registry maps the existing ones to modules by pattern), so no alias layer was needed yet.
- [x] P4.2 Effective permissions = role AND licence: routes (`RequirePermission`), the menu and the browser `can()` list (`Licensing::filter`) already work this way; the access review shows each user's effective and dormant permissions. Permissions of an unlicensed module stay dormant and activate when the module is licensed.
- [x] P4.3 Four role templates (migration 049, `config/rbac.php`): Asset manager, Security analyst, Compliance officer, AI governance lead (rank 2, cannot manage users, companies or integrations). Existing roles are unchanged.
- [ ] P4.4 Custom roles: **not done** (needs a per-company roles table, role assignment on users, the rule "cannot exceed the creator" and UI). Carry into a later phase if wanted.
- [~] P4.5 Access review: `GET /console/access-review` (users.read) lists every user with role, effective and dormant permission counts, modules reached, sign-in age and flags, plus platform-administrator access to the company in the last 90 days (`tenant_switched` is audited under the company). The existing role-by-module matrix covers the 8 roles. **Not done:** a page in the console and a downloadable report for the access review (API only).
- [~] P4.6 Separation of duties: per-company switch (`tenants.separation_of_duties`, off by default, set on the company form by a platform administrator). On: the person who took a snapshot cannot sign it off (409 `separation_of_duties`), and the person who recorded a risk cannot accept it. Tested for snapshots; the risk rule is implemented but not covered by a test.
- Result (tests: **1219 passed, 0 failed**; the upgrade rehearsal of 049 passed).

### P5. Trial mode and lifecycle
Status: **partly done** (issuer lineage, banner data and banner, readiness, conversion snapshot, export, clean start; the screens and reminders below are not built)
- [x] P5.1 Lineage in the licence (`extended`, `trial_of`, `converted_from`) and issuer flags: `--trial=N`, `--extend-from=<trial file>` (one extension, 14 days by default, `--days` and `--override` for more), `--convert-from=<trial file>` (production licence for the same company, trial limits not carried over). Checked by hand with the tool and by the suite (lineage fields and a bad reference).
- [~] P5.2 Trial data for the customer: `Licence::trial()` (days left, limits used, warning level 14/7/1) is in `GET /console/me` and shown as a banner above every page; after the end it says read-only and exportable. **Not done:** locked-feature screens and Dashboard warning lines (only the banner warns).
- [~] P5.3 `GET /console/trial` returns the trial state and the production readiness checklist (users, tokens, agents, enrollment/auto-approval, administrators, privacy role, snapshot). Installing a licence that converts a trial takes a "Start of production" snapshot and audits `trial_converted`. **Not done:** the wrap-up screen with the four actions (API only); the checklist items are advice, not enforced steps.
- [x] P5.4 `GET /console/company-export` (IT administrator, audited): a zip with a manifest (rows and SHA-256 per file) and one JSON file per table for the company; users as names and roles only; secrets, tokens, enrollment keys, integrations and licence files are excluded (checked by test). It keeps working after the licence has expired. **Not done:** an expiring link (it is an authenticated direct download), a console button for it, and exports limited to licensed modules.
- [x] P5.5 `tools/clean-start.php`: categories (assets, ai_usage, compliance, requests, network), counts without `--yes`, exact company name required, safety export to `config/exports/` (blocked from the web, purged after 30 days by `tools/purge.php`), audit log, users, settings and licence kept, run audited with counts. Tested for the chosen category only.
- [ ] P5.6 Retention and expired-trial reminders; deletion only on platform-administrator confirmation: **not done** (companies already delete only through the existing typed-confirmation flow).
- [ ] P5.7 Expiry emails: **not done** (no mail delivery in the application).
- Result (tests: **1241 passed, 0 failed**).

### P6. Account security
Status: **partly done** (rate limit, MFA, sessions, IP allow-list, password rules; invitation/reset mail, idle disable and OIDC not built)
- [x] P6.1 Console sign-in already had an address limit (10 a minute) and account lockout (5 failures, 15 minutes); added a per-account limit on every console API route (`limits.rate_console_user`, default 1500 a minute, 429). Note: the sign-in limit is per address, so scripts that sign in more than 10 times a minute (such as the test suite) are limited too.
- [x] P6.2 Two-step sign-in with an authenticator app (RFC 6238, verified against the RFC test vector), ten hashed one-time recovery codes, secret stored encrypted, replay of a used code refused, wrong codes count towards the account lockout. Setup and turn-off on a new account page (Security button in the top bar); administrators can reset a locked-out user (audited). Per-company "require two-step sign-in": users without it can only reach their account page. Google sign-in does not ask for the second step (Google handles it).
- [~] P6.3 Password history (last 5) and a built-in common-password list are enforced when a password is changed or reset. **Not done:** invitations, self-service password reset and forced reset (they need mail delivery, which the application does not have), breached-password lookup against an external list (offline list only), auto-disable of idle accounts.
- [x] P6.4 Session list with sign-out of one or all others, per-company concurrent-session limit (oldest is signed out), per-company IP allow-list (addresses and IPv4 ranges; platform administrators exempt). Sessions that existed before the upgrade have no row and stay valid until they end.
- [ ] P6.5 OIDC sign-in with Microsoft Entra ID, group mapping, disabling local passwords: **not done** (needs the fake identity provider for tests; carry into its own step).
- Result (tests: **1267 passed, 0 failed**; upgrade rehearsal of migration 050 passed). Migration 050 adds the MFA columns, `user_sessions`, `password_history`, and `tenants.mfa_required`, `ip_allowlist`, `max_sessions`.

### P7. Agent enrollment hardening
Status: **partly done** (server side complete; console screens, package signing and server pinning not built)
- [x] P7.1 Enrollment tokens `saip_enr_...`: expire (default 7 days, at most 30), use count, optionally tied to one host name, serial or machine GUID; shown once, stored hashed. The old company key keeps working by default and can be switched off or given a transition period (`/enrollment/settings`).
- [~] P7.2 Per-company forced approval (overrides the global auto-authorize), approver and time recorded on every authorize, "who enrolled this" list (`GET /enrollment/enrolled`: token or company key, package build, address, approver), revoke by token (optionally with its agents) and revoke by package build. **API only: no console screen yet.**
- [~] P7.3 Company marker: every agent gets one at enrollment and sends `X-SAIP-Company`; a wrong marker is refused (403 `company_mismatch`) and audited, a missing one (older agents) is allowed. Package build id recorded (collector sends `packageBuild` from its config when the package builder sets it). **Not done:** the package builder does not yet write a build id, server pinning, signed scripts.
- [x] P7.4 Alerts as audit entries (usable by SIEM export): `enrollment_duplicate_machine` (held pending), `enrollment_spike` (default 20 an hour, `limits.enroll_spike_per_hour`), `enrollment_refused`, `agent_ip_not_allowed`, `company_marker_mismatch`. Per-company agent IP allow-list enforced at enrollment and on every collector call. "Unexpected IP range" is the allow-list only; no learning of usual ranges.
- [~] P7.5 Heartbeat returns `min_version` (`min_collector_version`, default 2.0.0) and `outdated`. Older agents keep working; unlicensed data is dropped by the server (P3). The collector does not act on `outdated` yet.
- Result (tests: **1296 passed, 0 failed**; upgrade rehearsal of migration 051 passed). Migration 051 adds `enrollment_tokens`, tenant settings (`force_approval`, `legacy_key_enabled`, `legacy_key_until`, `agent_ip_allowlist`, `company_marker`) and collector fields (`enrolled_via`, `enrollment_token_id`, `package_build`, `enrolled_ip`, `approved_by`, `approved_at`).

### P8. Platform security, audit and tenant lifecycle
Status: **partly done** (audit chain, token lifetime/rotation, key rotation tool; caps, tenant lifecycle and evidence links not built)
- [x] P8.1 Hash-chained audit log: one chain per company and one for platform events (SHA-256 over the previous hash and every field). `GET /console/audit/verify` and `php tools/audit-verify.php [--tenant=ID|--platform]` (exit 1 when broken) name the first bad entry. Entries from before 2.4.0 have no hash and are skipped; the oldest entry present is the starting point, so retention purging does not break the chain, but removing the **newest** entries is not detectable unless the last hash is also kept elsewhere. **Not done:** per-company retention setting for the audit log, full SIEM export of the whole log (the existing `audit.event` stream and CSV export remain).
- [x] P8.2 Secrets: stored with libsodium secretbox under `config/app.key` (or `SAIP_APP_KEY`); `php tools/rotate-app-key.php` checks every `*_enc` value decrypts and, with `--yes`, re-encrypts all of them under a new key in one transaction and keeps the old key file. The dry run was run on the dev database (it holds no secrets at rest); **the `--yes` path was not run**: test it on a copy first. Not written into the deployment guides yet.
- [x] P8.3 API tokens: expire (default 365 days, at most 730), expiry shown in the list and enforced on SIEM, inventory-upload and network-discovery tokens, rotation (`POST /integration-tokens/{id}/rotate`: new token, old one revoked). `last used` existed already. Scopes remain the three existing ones.
- [ ] P8.4 Per-company fair-use caps on imports and reports: **not done.**
- [ ] P8.5 Tenant lifecycle: **not done** (a suspended company is blocked from signing in, not read-only; company deletion is immediate with typed confirmation; no grace period). The company export exists from P5.
- [ ] P8.6 Evidence links on controls, incidents and risks: **not done.**
- Result (tests: **1308 passed, 0 failed**; upgrade rehearsal of migration 052 passed). Migration 052 adds `audit_logs.prev_hash/entry_hash` and `api_tokens.expires_at/rotated_from`.

### P9. Documentation, release and hardening
Status: **partly done** (documents written; release, penetration test and wording review wait for the user)
- [x] P9.1 `docs/ADMIN-GUIDE-2.4.md`: module map and bundle table, licence issuing, trial/convert/export/clean-start runbook, roles and separation of duties, account security, agent enrollment, audit/token/key operations, upgrade steps. **Not done:** the in-app Getting Started guide was not updated for 2.4.0 screens.
- [x] P9.2 `docs/SECURITY-WHITEPAPER.md`, `docs/DPA-TEMPLATE.md` (draft for legal review), `docs/SUBPROCESSORS.md` (template to complete), and `php tools/sbom.php` (CycloneDX, PHP packages from composer.lock plus the CDN-loaded browser libraries). Documents describe only what is built and list known limits; a lawyer must review the DPA.
- [~] P9.3 VERSION is 2.4.0 (collector scripts too); `dist/saip-2.4.0.zip`, `dist/SaipCollector-2.4.0.zip`, `dist/SHA256SUMS-2.4.0.txt` built; suite 1308 passed and upgrade rehearsal from 048 passed on the dev copy. **Not done:** deployment to any server, Ubuntu upgrade run, 2.3.0 was never built (2.4.0 upgrades straight from 2.2.0/2.3.0 code), nothing pushed. The package carries the dev licence public key in `config/licence-public.key`: replace it with the production issuer's before shipping.
- [ ] P9.4 External penetration test: **the user commissions it.**
- [ ] P9.5 DPO or counsel review of the NPC wording: **the user arranges it; reviewer and date to be recorded here.**
- Result: documentation only plus `tools/sbom.php`; the suite was not changed (last run 1308 passed, 0 failed).

## Business inputs still needed from the user
- Limit numbers per edition (managed assets, agents, users, API tokens).
- Pricing and the mapping of editions to packs.
- Trial lengths beyond the 30-day default, and any different preset contents.
- Who reviews the NPC wording at the customer, and by when.
- Whether a mail relay exists for invitations, resets and expiry emails.

## Deferred (do not start)
Customer health checks, Ivanti, cloud connectors, assistant, flows, agentless SSH/WinRM, site/department scoped access, database per company, SAML (unless requested), workflow and approvals, scheduled report email (2.5.0), retiring the old permission aliases (2.5.0).
