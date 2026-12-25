# Remediation results

**NO-GO for production.** This branch has local implementation and regression evidence. Production promotion also requires completed full acceptance, isolated staging, and disposition of dependency advisories and unsupported workflows.

Initial GitHub `main`: `4993e81aa727df8eb1971bfc64589561968da4f2`. Implementation branch: `fix/hrm-complete-remediation`. The final candidate and exact-SHA acceptance evidence will be recorded when available. No production changes were made.

## Collected implementation evidence

| Scope | Passed | Failed | Skipped | Blocked | Evidence scope |
| --- | ---: | ---: | ---: | ---: | --- |
| Integrated SQLite during implementation | 665 | 0 | 30 | 0 | 695 collected, 4,701 assertions. Tests added afterward require the exact candidate rerun. |
| Targeted SQLite after the settlement and audit changes | 88 | 0 | 1 | 0 | 89 collected, 453 assertions. |
| Targeted PostgreSQL | 22 | 0 | 0 | 0 | 198 assertions covering real subprocess races, recurring proration and directory cases. |
| Frontend unit | 38 | 0 | 0 | 0 | Includes API client transport. |
| Frontend typecheck | 1 | 0 | 0 | 0 | Nuxt generated projects and Vue checker. |
| Frontend lint | 1 | 0 | 0 | 0 | 36 HTML self-closing style warnings and zero errors at the focused check. |
| Python automation units | 23 | 0 | 0 | 0 | Isolated automation checkout command. |
| Python QA reporting | 6 | 0 | 0 | 0 | Includes evidence sanitization. |
| Early focused Playwright | 16 | 4 | 0 | 0 | Seven leaked fixtures affected four employee list cases. |
| Focused Playwright after cleanup hardening | 22 | 1 | 0 | 0 | The four exact-list failures passed. A new money-input test started before Nuxt hydration and timed out. The corrected case requires a repeat. |

The PostgreSQL WPS tests synchronize independent application processes against the same disposable tenant. Conflicting batch decisions produce one 200 and one 422. Conflicting proof decisions produce one 200 and one 409. Both verify the persisted transition and a single audit event. The real private storage provider was not exercised in this evidence.

## Release gates

- Run full SQLite, PostgreSQL, Nuxt, Python, Selenium and three complete Playwright passes on one clean candidate.
- Run GitHub Actions and the production-equivalent staging rehearsal, including approved Nginx/secure sessions, private object storage, compatible migration and backup/restore proofs.
- Review and resolve the applicable Composer runtime advisories before commercial promotion. The local triage identified remaining critical/high advisories; no production upgrade has been executed.
- Resolve statutory interpretation, provider contracts, and unimplemented or unspecific scenarios against the approved scope. See [remaining business decisions](../../docs/remediation/remaining-business-decisions.md) and the [scenario matrix](scenario-coverage-matrix.csv).

[Implementation summary](../../docs/remediation/implementation-summary.md) · [Task tracker](../../docs/remediation/master-remediation-tracker.md) · [Staging rehearsal](../../docs/staging-verification.md) · [Backup and recovery](../../docs/backup-and-recovery.md).
