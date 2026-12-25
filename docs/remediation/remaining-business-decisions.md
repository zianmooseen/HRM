# Remaining Business Decisions & External Dependencies

Updated: 2026-12-25 on branch `fix/hrm-complete-remediation`.

Items below require **product/legal sign-off or external provider credentials** and must not be guessed or fabricated in code.

## 1. Payment Provider & Subscription Lifecycle

- **Status:** `REQUIRES_BUSINESS_DECISION` / `BLOCKED_EXTERNAL`
- **Decisions needed:**
  - Select payment gateway (e.g., Stripe, Telr, Network International) for automated renewals, webhooks, and refunds.
  - Define exact grace-period duration after failed payment, suspension read-only vs. lockout policy, and proration rules for mid-cycle plan upgrades/downgrades.
  - Confirm the applicable VAT treatment, whether the printable ledger invoice may be used for tax purposes, and the invoice numbering policy.
- **Current implementation:** Manual central platform administration (plans, subscriptions, invoices, mark-paid) is implemented and audited.

## 2. WPS Bank/Exchange Provider Integration (`WPS-004`, `WPS-006`, `WPS-008`–`WPS-010`)

- **Status:** `BLOCKED_EXTERNAL`
- **Dependencies needed:**
  - Official SIF format specs and sandbox credentials from target UAE banks/exchange houses.
  - Exact automated acknowledgement/rejection polling or webhook specs.
- **Current implementation:** Generic, Emirates NBD, and FAB exporters, batch locking, transfer proof uploads/verification, and deadline monitoring are implemented locally without live provider submission.

## 3. UAE Statutory & Legal Policy Confirmations

- **Status:** `REQUIRES_BUSINESS_DECISION`
- **Decisions needed:**
  - Confirm applicability scope of Emiratisation cumulative skilled-worker targets and contribution rates per company classification (free zone vs. mainland, headcount thresholds).
  - Confirm sick-leave allowance continuation policy per contract type (guaranteed full wage vs. basic-only edge cases).
  - Confirm rounding policy for recurring salary proration across multi-month periods (currently `HalfUp` to 2 decimals using `Brick\Math\BigRational` once per combined period).
  - Confirm overtime, night overtime, rest-day, and public-holiday pay multipliers and loan-deduction statutory caps before implementing automated rules.

## 4. Custom Role Management

- **Status:** `REQUIRES_BUSINESS_DECISION`
- **Decisions needed:**
  - Confirm whether tenant company admins should be permitted to create arbitrary custom roles or stay within the seeded system role set with scoped assignments.
  - Confirm last-company-administrator lockout policy and whether platform support can always recover access.

## 5. Leave & Offboarding Policy Gaps

- **Status:** `REQUIRES_BUSINESS_DECISION`
- **Decisions needed:**
  - Part-time annual leave proration method, carry-forward forfeiture/encashment timing, probation notice variations, and statutory final-settlement deadline enforcement.

## 6. External Infrastructure Gates

- **Status:** `BLOCKED_EXTERNAL`
- Dedicated DigitalOcean staging host, private S3-compatible bucket with Public Access Block, pinned SSH host keys, GitHub Environment protections, and an isolated k6 load-test host.

## Authorities reviewed on December 25, 2026

- UAE Federal Decree-Law No. 33 of 2021 covers overtime, deductions, sick leave and end-of-employment payments. Implementation needs confirmed jurisdiction, approved overtime events paired to effective-dated schedules, contractual wage data, and verified employment dates. [Official UAE legislation](https://uaelegislation.gov.ae/en/legislations/1541/download).
- The executive regulation describes part-time annual leave based on contracted hours. The current data does not establish the contracted hours and effective dates needed to automate these cases reliably. [UAE executive regulation](https://uaelegislation.gov.ae/en/legislations/1547/download).
- MoHRE documents the authorized WPS channel. The relevant agent must provide approved file formats and reconciliation contracts with a test environment. [MoHRE WPS guidance](https://www.mohre.gov.ae/en/guidance-and-awareness-portal-new/wages-protection-system.aspx).
