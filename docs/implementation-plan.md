# Implementation Plan

## Phase 1 - Foundation

- Create monorepo structure.
- Add environment examples and Docker infrastructure.
- Add API, schema, and product documentation.
- Add shared TypeScript contracts.

## Phase 2 - Backend API

- Initialize Laravel dependencies.
- Install Sanctum.
- Add migrations for core company, identity, employee, onboarding, compliance, leave, payroll, and audit tables.
- Add models, policies, Form Requests, API Resources, and seeders.
- Add tests for auth, permissions, and compliance calculations.

## Phase 3 - Frontend App

- Initialize Nuxt dependencies.
- Add dashboard shell, auth pages, protected middleware, Pinia store, and API client.
- Build company and employee management screens.
- Add leave, attendance, payroll, and compliance settings screens.

## Phase 4 - Compliance

- Implement sick leave, annual leave, gratuity, and Emiratisation service classes.
- Store calculation snapshots for auditability.
- Add admin screens for policy configuration and reports.


## Feature testing backlog

- [Feature testing stories](testing/feature-stories.md): 326 Given/When/Then scenarios across 27 feature groups, including explicit planned-feature gaps.
- [Cross-feature matrix](testing/cross-feature-matrix.md): 32 reusable checks, data-driven boundary/permission variants, and seven end-to-end journeys.
- [Execution log](testing/execution-log.csv): one row per feature story, initially Not run; add rows for matrix checks, journeys and individual variants when executing.

These documents define testing work; they do not indicate that the scenarios have been executed or passed.

## Automated testing foundation

The [Selenium automation framework](../automation/README.md) adds role-parameterized browser/session/access checks, fixture-backed resource scope checks, two optional UI write journeys, existing Laravel JUnit import and Excel reporting. Unimplemented catalogue coverage remains visible; missing credentials and fixture oracles are blocked rather than passed. Complete the dedicated branch/custom/unlinked fixtures and expand feature automation before claiming full story or role coverage.

## Expanded automation coverage

Dedicated backend story suites now exercise validation, all user-level fixtures, calculation boundaries, file privacy, payroll rollback, onboarding/leave transitions, service periods, self-pay, WPS, and ledgers. Browser tests add module screen/API checks, settings-editor cancellation, identification filtering and menu coverage. See [coverage inventory](testing/automation-inventory.md) for exact implemented references and remaining scenarios. Known regression failures remain visible; future features and undefined policies are not certified by these tests.
