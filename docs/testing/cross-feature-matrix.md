# Reusable cross-feature test matrix

Apply each applicable check to every feature group in [feature-stories.md](feature-stories.md). These are additional test dimensions, not claims that every combination is meaningful or automated. Use a separate execution row per feature, check and variant (for example `EMP-X-003`, variant `foreign detail ID`). Copy the execution-log columns and use the feature code plus check ID as the story ID. Document N/A where the feature has no relevant read, write, file, state transition or UI.

| Check | Given / variant | When | Expected result |
| --- | --- | --- | --- |
| X-001 | No authenticated session | Call each protected list/detail/write endpoint | Authentication required; no private response or side effect |
| X-002 | Authenticated account without the exact permission | Call API directly, bypassing hidden UI controls | Server denies access independently of navigation |
| X-003 | Another client's IDs, including overlapping local IDs | Substitute URL, query, nested and body references individually | No foreign reads, writes, counts, filenames or existence disclosure |
| X-004 | Same company, unauthorized branch/department | Request rows, nested relations, actions, exports and counts | Scope applies to every returned field and action |
| X-005 | Self-only role with a linked employee | Supply colleague IDs and forged company/scope selectors | Only own supported resources are accessible |
| X-006 | Missing, null, blank and whitespace-only required values | Submit each field variant separately | Clear field validation; no partial mutation |
| X-007 | Wrong types: array/object for string, string for number, null for required ID | Submit malformed JSON values | Validation error, no 500 and no loose-coercion bypass |
| X-008 | Documented field maximum/minimum | Test min−1, min, min+1, max−1, max, max+1 | Exact allowed boundaries enforced in UI and backend |
| X-009 | Unknown fields or protected fields such as company_id, created_by, status, salary | Add to otherwise valid payload | Validated allowlist prevents mass assignment and privilege escalation |
| X-010 | Deleted, nonexistent, inactive or foreign reference | Submit each reference variant | Explicit safe rejection; no orphan relationship |
| X-011 | HTML/script, SQL-like text, quotes, Arabic and emoji | Save, search, render and export supported text | Stored/rendered safely with preserved valid text; no execution or injection |
| X-012 | Empty result set, one row and multiple pages | Load, filter, paginate and clear filters | Stable ordering and accurate scoped totals; safe empty state |
| X-013 | Invalid pagination/filter values and unsupported sort keys | Call API with each variant | Validation or documented normalization; no unbounded query or SQL error |
| X-014 | Two consecutive identical write submissions | Double-click or retry after a lost response | Defined duplicate behavior; no duplicate financial or lifecycle effect |
| X-015 | Two concurrent conflicting writes | Release requests at the same barrier | Transaction/locking behavior preserves constraints and correct totals |
| X-016 | A stale detail/edit screen | Another user changes or deletes the record before save | Explicit documented conflict policy; no unnoticed loss of critical data |
| X-017 | Failure midway through multi-row write or file persistence | Inject failure using test doubles or controlled test infrastructure | Atomic rollback or documented recoverable state; no false success |
| X-018 | Successful sensitive mutation | Inspect audit list/detail as authorized and restricted viewers | Correct actor, subject and change; sensitive values redacted by permission |
| X-019 | Denied or invalid write | Compare rows, balances, files and state before/after | Business state unchanged; no misleading successful-change event |
| X-020 | Standard success, validation, auth and unexpected error | Inspect response status, headers and JSON | Contract envelope and correct HTTP semantics; no stack trace, SQL or secrets |
| X-021 | Network latency, timeout, offline failure and 5xx | Load page and submit supported action | Visible loading/error/retry states; no endless spinner or success toast after failure |
| X-022 | Form with unsaved valid/invalid input | Cancel, save successfully, then submit invalid input | Cancel performs no write; successful inline editor closes; errors keep editor open and usable |
| X-023 | Narrow phone, tablet and desktop widths | Use tables, calendar, menus, forms and modal dialogs | Actions and data remain reachable without clipped controls |
| X-024 | Keyboard-only navigation and assistive technology | Tab through controls, submit invalid form and open/close dialog | Labels, focus, errors and status are accessible; focus returns sensibly |
| X-025 | User A logs out, then user B/client B signs in on same browser | Navigate back and reload previously opened pages | Sensitive cached A data is not displayed to B; stores and scope refresh |
| X-026 | Rapid filter/company/branch changes with responses arriving out of order | Change selection before first response returns | Final view and pending action target current scope; stale response cannot replace it |
| X-027 | Date fixtures at local midnight, month/year end and leap day | Run date-sensitive calculation or filter | Company timezone and inclusive/exclusive boundaries match specification |
| X-028 | Money fixtures with zero, fractional cents, high allowed amounts and rounding ties | Calculate, serialize, export and sum | Decimal arithmetic/defined rounding preserve totals without float drift |
| X-029 | Permission/scope revoked or client paused after page load | Submit pending action and reload | Backend enforces current access and UI handles loss of access |
| X-030 | Large synthetic dataset with pagination and nested relations | Measure list/detail/report/export using agreed target | Query count, response size and latency meet recorded project targets; no arbitrary pass threshold |
| X-031 | File or report download authorization changes | Reuse a prior link after logout/revocation/deletion | Private bytes remain protected according to documented link lifetime and access rules |
| X-032 | Supported lifecycle's complete transition graph | Attempt every allowed and disallowed edge, including same-state repetition | Only documented transitions succeed and terminal states do not gain duplicate side effects |

## Data-driven variants

For every write request, enumerate the actual Form Request fields and allowed enum values. Test each enum and one unknown value, each required/nullable combination, each numeric/text boundary, and each conditional dependency. Use the actual maximum and precision from the implementation; do not assume universal limits.

For permissions, execute each supported action with: no session; authenticated without permission; permission in correct company; permission in another company; matching branch; other branch; matching department; other department; self; linked colleague; unlinked employee; platform support; tenant-local super admin. Expect success only when both the action permission and resource scope permit it. Some company-wide actions intentionally remain unavailable under a selected branch.

For transitions, derive the actual graph from services/controllers before running X-032. Record an edge table containing source, action, destination, required permission, side effects and expected error for invalid edges. If the intended graph is absent, create a requirement instead of inferring that any currently accepted edge is correct.

For calculations, freeze the business date and rule version; assert exact inputs, per-line output, totals, rule snapshot and downstream payroll effect. Include retry and concurrency variants. Keep legal-rule fixtures separate from any claim that the values are currently approved law.

## End-to-end journeys

| Journey | Setup and steps | Acceptance |
| --- | --- | --- |
| J-001 Hire to first released pay | Create client and organization → draft employee → onboarding tasks → account → active employee → salary → attendance → leave → payroll run/approval → self pay history | IDs, scope, balances and financial totals reconcile; employee sees only released own statement; audits connect sensitive actions |
| J-002 Sick leave to WPS | Eligible employee with certificate and known prior sick usage → request → approval → payroll deduction → approval → WPS export → proof upload/verification | Tier amounts reconcile through payroll and WPS; no double deduction; proof is traceable without claiming an unverified transfer |
| J-003 Termination and rehire | Active service → termination calculation → payroll settlement/approval → rehire → new gratuity preview | Settlement paid once; old history preserved; new service basis correct; post-termination leave/attendance limits enforced |
| J-004 Temporary-worker settlement | Create worker → fractional work → rate change → further work → partial payment → correction/void → final settlement → inactive | Rate snapshots, totals and balance reconcile; void history remains; no employee/payslip/account created |
| J-005 Multi-client support and restore | Create A/B → reuse usernames/IDs → support edit A → switch B → backup/restore A in disposable environment → sign in again | No cross-client data, scope or connection leakage; only A restored; central billing and B unchanged |
| J-006 Scope and privacy regression | Company admin → branch-scoped manager → employee → user with revoked permissions → platform support | All list/detail/nested/export/audit/dashboard paths honor each account's current scope and sensitive-data grants |
| J-007 Failure and retry | Interrupt upload, provisioning, payroll or WPS request at controlled failure point → inspect persisted state → retry through supported action | Recoverable state is clear and retries do not duplicate business effects or create false success |

## Release execution guidance

Run P0 authorization, isolation and financial stories first. Then run feature P1 stories, applicable matrix checks and the end-to-end journeys. Record all blockers and N/A reasons. A catalogue entry or existing test name is not execution evidence. Product owners must resolve missing acceptance rules; release owners must explicitly assess outstanding defects and blocked critical stories. Operational restore/provisioning stories require a suitable disposable PostgreSQL environment; browser stories require a running frontend and backend.
