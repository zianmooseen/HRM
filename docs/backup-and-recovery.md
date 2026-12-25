# Backup and Recovery Runbook

## Scope

The UAE HRM Platform uses a **database-per-client** PostgreSQL topology plus private object storage (S3-compatible in staging/production). Backups and restores must preserve alignment across:

1. Central platform database (`platform_clients`, `companies`, `users`, `user_roles`, billing, global audit logs)
2. Every individual client database (`hrm_client_<hex32>`)
3. Private object storage (employee documents and WPS transfer proofs)
4. Deployment configuration (`.env` files, Nginx/systemd/supervisor configs — stored encrypted outside the repository)

## Scheduled Backups

1. **PostgreSQL:** Enable automated daily backups and verify PITR retention on the selected plan. For self-hosted PostgreSQL, provision continuous WAL archiving with a verified restore tool and separate encrypted storage. Alert when base backups or WAL archive delivery fall behind. DigitalOcean Managed PostgreSQL restores to a new cluster, where operators can identify and verify the requested recovery point before extracting tenant data. [DigitalOcean PostgreSQL restore procedure](https://docs.digitalocean.com/products/databases/postgresql/how-to/restore-from-backups/).
2. **Object Storage:** Enable bucket versioning and cross-region/offline encrypted backup replication with strict Public Access Block.
3. **Manifest:** Record UTC timestamp, candidate release SHA, central migration batch, per-client migration batches, `platform_clients.session_version`, and checksums for every backup artifact.

## Tenant-Specific Restore Procedure

1. Put the single tenant into maintenance mode (revokes active sessions via `session_version`):
   ```bash
   cd /path/to/current/backend
   php artisan clients:maintenance <client_code>
   ```
2. Drain in-flight requests and scheduled jobs touching that tenant.
3. Restore the tenant database dump into a **new disposable database** first and verify:
   - `tenant_identity.uuid` matches `platform_clients.uuid`
   - Sample employee counts, payroll totals, and document metadata match expected pre-incident records
4. Swap/restore the verified database under the managed name `hrm_client_<hex32>` and confirm role ownership matches the template runtime role.
5. Restore matching private object versions and compare SHA-256 hashes, content types and tenant ownership. Check pending `storage_cleanup_tasks` against restored metadata so scheduled recovery cannot delete an object that the restored version still references.
6. If the recovered tenant schema is older, run `php artisan clients:migrate --client=<client_code> --force` and then `php artisan clients:sync-logins --client=<client_code>` before resuming. Resume the tenant (users must sign in again):
   ```bash
   php artisan clients:maintenance <client_code> --resume
   ```

## Coordinated Full Release Rollback

If a migration prevents code-only rollback:

1. Keep application maintenance enabled (`php artisan down`).
2. Restore the central platform database, every affected tenant database, and the previous release directory together.
3. Rebuild Laravel caches (`config:cache`, `route:cache`, `view:cache`) and restart `php8.5-fpm` and `hrm-frontend`.
4. Verify `/api/me`, overlapping employee IDs across two tenants, document SHA-256 integrity, and previously paused tenants before running `php artisan up`.

## Verification Cadence

Rehearse restore and rollback on disposable staging targets before every production release (see [staging-verification.md](staging-verification.md)).
