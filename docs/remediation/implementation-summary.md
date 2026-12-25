# Remediation implementation summary

The initial remote commit was `4993e81aa727df8eb1971bfc64589561968da4f2`. Changes are grouped as local commits on `fix/hrm-complete-remediation`. No production systems were changed.

- Payroll prorates recurring earnings and deductions over the covered employment and assignment window, using exact decimal arithmetic before rounding. Final settlement generation accounts for earlier payments, and approval blocks stale draft amounts.
- The employee directory uses bounded pagination, backed by scoped database queries. Employee creation and editing use searchable manager options and retain server-side reporting hierarchy and version checks. The compatibility path remains for existing full-list callers.
- API changes cover money precision, shared sign-in throttling, production frontend origins, explicit trusted proxies, scoped audit snapshots and recoverable response handling.
- Private file operations use controlled extensions, occurrence-specific response handling and a durable tenant cleanup table. WPS writers use a consistent period-before-batch lock order.
- Manual subscription replacement and payment recording are atomic. Tenant invoices can be downloaded in a private printable format. Provider integration and entitlement policies remain gated.
- Deployment now packages an exact verified commit, requires manual promotion, and has discrete staging and production environment boundaries. The local QA runtime validates its dependencies, loopback sockets and dedicated PostgreSQL role.

The platform migration adds the optional invoice payment reference. The client migration creates private object cleanup tasks. Apply both through the documented staging deployment and rehearse backup and rollback before production. Finalized payroll remains subject to the controlled operational correction process.

See the [master tracker](master-remediation-tracker.md), [business decisions](remaining-business-decisions.md), and [staging verification](../staging-verification.md).
