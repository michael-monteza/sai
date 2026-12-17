# Argus 2.4.0: administrator guide (enterprise controls)

For the platform operator. Customer-facing screens are described in the in-app Getting Started guide. API paths are under `/api/v1/console`. Everything here is covered by `tests/run.php`.

## 1. Modules, packs and editions

A licence names an edition and the modules it switches on. **Foundation** is always on: dashboard, users, companies, audit log, monitoring, retention, settings and agent enrollment/downloads. Everything else is a module. A module that depends on another switches it on too (Shadow AI needs Asset discovery; Lifecycle needs Asset management).

| Pack | Modules |
|---|---|
| AI+ | Shadow AI, AI governance |
| Discovery+ | Asset discovery, Network mapping, Hardware, Software, Identity, Connections, Business services |
| Assets+ | Asset management, Lifecycle and procurement |
| Security+ | Asset discovery, Security details, Services details |
| Accounts | Asset discovery, Accounts |
| Compliance+ | Compliance (frameworks, privacy, incidents, risks, evidence packs) |
| Integrations+ | Integrations |
| Reports+ | Reports and analytics |
| Enterprise | Enterprise access controls |

| Edition | Contents |
|---|---|
| Starter | Foundation plus one pack |
| Professional | Foundation, up to three packs, Reports+ |
| Enterprise | Every pack |
| Trial | AI+ and Discovery+, 30 days, 25 managed assets, 5 agents, 5 users, read-only after expiry |

Limits (managed assets, discovered assets, agents, users, API tokens) are set per licence. The exact numbers per edition are a business decision still open. Reference lists: `docs/module-inventory.md` (every route, its permission and module).

## 2. Issuing a licence

The private key stays on the issuer's machine; only `config/licence-public.key` is deployed.
```
php tools/licence-issue.php --list
php tools/licence-issue.php --company "Acme" --edition professional --packs ai-plus,discovery-plus --limits agents=50 --out acme.licence
php tools/licence-issue.php --verify acme.licence
```
Options: `--modules`, `--without`, `--features`, `--assets`, `--dry-run`, `--trial=N`, `--after-expiry`. Install the file in the console (Companies > Licence).

## 3. Trial runbook

1. **Start:** issue with `--edition trial` (or `--trial=N`). The customer sees a banner with days left.
2. **Extend:** `--extend-from old.licence --days 14` (one extension; longer needs `--override`).
3. **Convert to production:** `--convert-from trial.licence --edition ...`. Installing it takes a "Start of production" snapshot and audits `trial_converted`. Check `GET /trial` (readiness checklist): remove test users and tokens, check agents, approval settings, administrators.
4. **Export:** `GET /company-export` (zip with manifest and per-file SHA-256; secrets excluded).
5. **Clean start:** `php tools/clean-start.php --company "Acme"` shows counts; add `--confirm "Acme" --yes` and a category list to clear assets, AI usage, compliance, requests or network data. A safety export is written to `config/exports/` first and removed after 30 days by `tools/purge.php`.
6. **After expiry:** read-only; data stays; nothing is deleted automatically.

## 4. Roles and separation of duties

Roles: super_admin, it_admin, auditor, viewer, plus asset_manager, security_analyst, compliance_officer, ai_governance_lead. `GET /access-review` lists users, roles and last sign-in. A company can turn on **separation of duties** so the person who prepares a compliance snapshot or risk acceptance cannot also approve it.

## 5. Account security

Per company (Companies > Edit): require two-step sign-in, allowed network addresses, concurrent session limit. Users manage two-step sign-in and sessions under the shield button. Locked-out users: an administrator resets two-step sign-in (`POST /users/{id}/mfa-reset`). Passwords: 12+ characters, no common passwords, last 5 not reusable. Sign-in is limited per address and per account; five failures lock the account for 15 minutes.

## 6. Agent enrollment

Prefer **enrollment tokens** (7 days, use count, optionally tied to one machine) to the company key. Turn on **forced approval** if agents must never authorize themselves. Settings: `/enrollment/settings`; list: `/enrollment/enrolled`; revoke a leaked token or package: `/enrollment/tokens/{id}/revoke`, `/enrollment/builds/revoke`. Switch the company key off once every package uses tokens. Alerts appear in the audit log: `enrollment_duplicate_machine`, `enrollment_spike`, `enrollment_refused`, `agent_ip_not_allowed`, `company_marker_mismatch`.

## 7. Audit, tokens and keys

- Audit log is hash-chained. Check: `php tools/audit-verify.php` (exit 1 if broken) or `GET /audit/verify`. Schedule it daily and keep the output. Keep the last hash somewhere else to also detect removal of the newest entries.
- API tokens expire (default 365 days); rotate with `POST /integration-tokens/{id}/rotate`.
- Key rotation: back up the database, `php tools/rotate-app-key.php` (dry run), then with `--yes`. Keep the old key file until everything works. Test on a copy first.

## 8. Upgrading to 2.4.0

Back up database and `config/`. Run `php tools/upgrade-rehearsal.php --from=048 --yes` on a copy of production, then deploy and run `php tools/migrate.php` (migrations 048 to 052; each has a `.down.sql`). Existing tenant module switches are converted to the new module keys; companies with no licence keep working unless "licence required" is set on them.
