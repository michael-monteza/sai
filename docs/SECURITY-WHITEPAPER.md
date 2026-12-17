# Argus: security overview

Describes how Argus 2.4.0 protects customer data. It is a description of the product, not a certification. A customer's own security and privacy officers decide whether it meets their requirements.

## 1. Architecture and data flow

- **Server:** PHP 8.2 application (Slim 4) on Apache or nginx with MariaDB. Single deployment serves many companies ("tenants").
- **Agents:** a PowerShell collector on Windows endpoints registers with an enrollment token or company key, then sends AI-service usage, network connection events and hardware/software inventory over HTTPS. Agents authenticate with a per-agent key; only its SHA-256 is stored.
- **Console:** browser single-page application. Sign-in uses a server session with CSRF protection, optional two-step sign-in and optional Google sign-in.
- **Outbound:** optional SIEM/webhook integrations pushed by the server to destinations the customer configures. The browser loads Bootstrap, Chart.js, Font Awesome and the Poppins font from public CDNs.

## 2. Isolation

Every row of customer data carries a company id and every query is scoped by it. An automated sweep in the test suite checks every route against a second company. Agents are bound to one company; a company marker is checked on every agent call. There is one database for all companies (logical isolation); a database per company is not offered. Platform administrators can switch company and every switch is audited.

## 3. Access control

Role-based permissions on every route (8 roles, area.action permissions). Licensed modules gate routes and data on the server, not only in the interface. Separation of duties can be enforced per company. Accounts: 12+ character passwords checked against a common-password list and history, lockout, rate limits, authenticator-app two-step sign-in with one-time recovery codes (enforceable per company), session list with revoke, concurrent session limit, per-company IP allow-list.

## 4. Encryption

- In transit: HTTPS (customer-provided certificate; the installer warns on plain HTTP).
- At rest: stored secrets (integration secrets, enrollment keys, two-step secrets) use libsodium secretbox under a key outside the database (`config/app.key` or environment). Passwords use bcrypt/argon hashes; agent and API tokens are stored as SHA-256. The key can be rotated with a supplied tool. Database and disk encryption are the operator's choice.

## 5. Audit

Security-relevant actions are written to an audit log with actor, address, request id and before/after values. Entries are hash-chained per company and can be verified; a changed or removed entry is detected (removal of only the newest entries needs an external copy of the last hash). The log can be streamed to a SIEM and exported.

## 6. Retention and deletion

Retention periods are set per company for events and snapshots and enforced by `tools/purge.php`. A company can be exported (zip with manifest) and deleted with typed confirmation. Grace-period deletion is not available yet.

## 7. Known limits

No external penetration test has been done yet. Agent package signing and server certificate pinning are not implemented. Single sign-in through an identity provider (OIDC/SAML) and mail-based invitations/password reset are not implemented. Audit log retention is not configurable separately.

## 8. Software bill of materials

`php tools/sbom.php` produces a CycloneDX list of PHP packages and browser libraries for the installed release.
