# Staging release verification

Run this rehearsal for the exact candidate SHA in a separate staging environment. Use synthetic users and sanitized backups in an isolated platform database and at least two independent tenant databases. Give both tenants overlapping employee IDs and different record values. Use staging-only storage, sessions, cache, provisioner credentials and subscription settings. Record the operator, SHA, environment versions, UTC timestamps and linked evidence for each step.

## Entry checks

1. Confirm the deployment target, database hosts and names, tenant identity UUIDs, cache namespace, cookie domains and S3 bucket/account are staging values. Check that staging cannot reach production databases or write to a production bucket. Disable outbound delivery or route it to staging recipients.
2. Record the current and candidate commits, platform and tenant migration batches, current maintenance flags, storage configuration and service versions. Save row counts and selected fixture totals, including payroll and the storage key for an already uploaded synthetic document. Run `php artisan cache:preflight`, `php artisan schema:preflight` and `php artisan clients:databases` from the staging backend.
3. Back up the staging platform, every staging tenant database, deployment settings and document objects. Encrypt the backup, restrict access and verify its manifest and checksums. Restore a copy into separate disposable staging targets first. Confirm tenant identities and sample records against the pre-backup evidence. Record elapsed restore time and the recoverable point.

## Upgrade and rollback

1. Put staging into application maintenance and drain requests and workers. Pause scheduled tasks. Preserve one tenant that was already paused and record its session version.
2. Deploy the candidate using the normal staging equivalent of [the deployment script](../scripts/deploy-production.sh). Run platform migrations, then `php artisan clients:upgrade --force`. Verify the expected migrations for each tenant, application schema isolation and the existing paused tenant flag. Keep staging paused if any migration fails.
3. Reconcile employee IDs and values, payroll counts and totals, tenant identity and document metadata against the inventory. Verify a current employee version can be saved and that resubmitting the older version yields HTTP 409 with no state or audit change. Check that sessions issued before the migration are revoked where expected.
4. Rehearse rollback while staging is paused. Restore the prior application release and its compatible platform, tenant and storage snapshots together if schema changes prevent a code-only rollback. Rebuild caches, restart services, then verify both tenants and the previously paused tenant again. Check that the restored document bytes match and unrelated tenant data is unchanged. Record the rollback time and any writes lost between snapshot and restore. Reapply the candidate before completing the remaining checks.

## Sessions and S3

1. In separate browser profiles, sign into tenants A and B over HTTPS, including the company selector if identifiers overlap. Check `/api/me` and identical employee URLs retain their own tenant and data. Alternate requests several times, then log out tenant A and confirm tenant B is still signed in. Verify expired and revoked cookies fail, writes without CSRF are rejected and proxy/session/cache layers do not serve one tenant's authenticated response to another.
2. Upload distinct synthetic PDFs to each tenant through the normal UI or API. Verify persistence in the designated private S3 bucket with independent object identifiers and compare authorized downloads by SHA-256. Check anonymous access and access using the other tenant's session. Confirm S3 Public Access Block and IAM limits independently of application authorization. Verify signed-link expiry if the deployment uses signed links. Delete one test document through the application and verify the remaining document is still available to its owner only.

## Concurrent and scheduled operations

1. Use separate authenticated clients to submit two employee updates with one version and assert one commit, one conflict and one corresponding audit record. Repeat with overlapping IDs across two tenants and verify both authorized writes reach their own databases. Run the reporting hierarchy, leave approval, attendance correction and payroll race checks. Reconcile versions, balances, payslips and audit rows after each race. Record worker and database identifiers from QA diagnostics without cookies or credentials.
2. Check the actual staging schedule with `php artisan schedule:list`. Run `php artisan wps:monitor-deadlines` twice on a seeded overdue case, verifying the expected alerts, no duplicate alerts on rerun, and no changes in the other tenant. Confirm scheduler timezone and execution cadence, verify supported jobs in the configured queue and check that paused clients remain isolated. Re-enable scheduling only after successful checks.
3. Rehearse supported subscription and invoice lifecycle operations using the staging ledger or a verified vendor sandbox. Reconcile plan linkage, invoice amounts and statuses, tenant access, permissions and audit history. Check unsupported renewal, webhook, refund and subscription suspension behaviors against the agreed release scope. Leave any required unsupported behavior open.

## Exit decision

Record each check as passed, failed, blocked or out of scope with evidence. The release owner must review staging restore and rollback evidence, tenant isolation, private storage, concurrency and open priority scenarios before authorizing a deployment. Use [the release certification report](../reports/qa/release-certification.md) for the current decision. A local QA pass does not establish a staging result.
