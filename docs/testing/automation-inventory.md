# Automation coverage inventory

Generated from checked-in test/story mappings, registered PHPUnit datasets and Selenium story markers. A mapped test represents partial coverage, not complete story acceptance. This is not a test execution report.

| Classification | Stories |
| --- | ---: |
| Partial automated checks | 286 |
| Not automated | 32 |
| Requires product implementation | 8 |

## Scenarios needing additional implementation or prerequisites

Unmapped scenarios below have no automated assertion yet. Some need absent product features, policy decisions, real PostgreSQL concurrency/failure injection, external infrastructure, or human usability review. They must not be counted as passing or silently skipped.

| Story | Scenario | Classification |
| --- | --- | --- |
| SCOPE-007 | Multiple roles | Not automated |
| ORG-006 | Foreign manager | Not automated |
| ORG-009 | Referenced organization row | Not automated |
| EMP-006 | Manager hierarchy | Not automated |
| SERVICE-005 | Repeated termination | Not automated |
| ATT-008 | Inactive employee | Not automated |
| COR-007 | Concurrent decisions | Not automated |
| COR-008 | Changed source record | Not automated |
| LEAVE-004 | Overlap | Not automated |
| LEAVE-009 | Concurrent approvals | Not automated |
| LEAVE-013 | Non-annual leave types | Not automated |
| BAL-004 | Six-month boundary | Not automated |
| SICK-005 | Annual ceiling | Not automated |
| SICK-013 | Work injury | Not automated |
| SICK-014 | Rounding | Not automated |
| CAL-011 | Crowded day | Not automated |
| PAY-013 | Concurrent run | Not automated |
| COMP-003 | Below minimum | Not automated |
| COMP-004 | More generous policy | Not automated |
| GRAT-009 | Nonstandard eligibility | Not automated |
| EMIR-008 | Period boundary | Not automated |
| EMIR-011 | Manual review | Not automated |
| GOV-005 | Delete referenced establishment | Not automated |
| PROOF-005 | Duplicate verification | Not automated |
| PROOF-009 | Platform risk | Not automated |
| TEMP-011 | Concurrent payments | Not automated |
| BILL-006 | Foreign invoice | Not automated |
| BILL-007 | Subscription state | Not automated |
| OPS-004 | Migration failure | Not automated |
| OPS-010 | Production errors | Not automated |
| OPS-011 | HTTPS and cookies | Not automated |
| OPS-012 | Backup recovery | Not automated |
| FUT-001 | Invitation lifecycle | Requires product implementation |
| FUT-002 | Role editor | Requires product implementation |
| FUT-003 | Approval workflow configuration | Requires product implementation |
| FUT-004 | Leave encashment | Requires product implementation |
| FUT-005 | Maternity and other statutory rules | Requires product implementation |
| FUT-006 | Work-injury leave | Requires product implementation |
| FUT-007 | PWA/offline | Requires product implementation |
| FUT-008 | Accounting and POS | Requires product implementation |

Regenerate from `automation/` with `.venv/bin/python -m hrm_automation.inventory`. The JSON file retains each story’s full Given/When/Then and implemented test references.
