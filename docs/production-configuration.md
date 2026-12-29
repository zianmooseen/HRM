# Production Configuration Guide

## Required Environment Settings

Validate configuration before every deployment with:

```bash
php artisan config:deployment-preflight --expected-environment=production
php artisan cache:preflight
php artisan schema:preflight
php artisan storage:preflight
```

### Core Laravel Settings (`shared/backend.env`)

- `APP_ENV=production` (`staging` on staging)
- `APP_DEBUG=false`
- `APP_URL=https://api.example.com`
- `APP_MAINTENANCE_DRIVER=file` (required for single-Droplet deploy scripts)
- `FRONTEND_URL=https://hrm.example.com` (must be an exact HTTPS origin; localhost is rejected outside `local`/`testing`)
- `SANCTUM_STATEFUL_DOMAINS=hrm.example.com`
- `SESSION_DOMAIN=.example.com`
- `SESSION_SECURE_COOKIE=true`
- `CACHE_DRIVER=file` and `SESSION_DRIVER=file` share the installed storage on one Droplet. For multiple application instances, choose separate environment-specific Redis cache and session stores and rehearse shared locking and session revocation before rollout. The release activation script uses shared file maintenance on a single host.
- `FILESYSTEM_DISK=s3` uses a private bucket with public access blocked and least-privilege object credentials.
- `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` (or provider-supported workload credentials). For private DigitalOcean Spaces, configure `AWS_ENDPOINT` and `AWS_USE_PATH_STYLE_ENDPOINT` for the provider. For Backblaze B2, follow the [B2 staging setup](backblaze-b2-setup.md): use the bucket S3 endpoint, its region, and a bucket-scoped key with Read and Write access. The Composer lock includes Laravel's required S3 adapter. [Laravel filesystem configuration](https://laravel.com/docs/13.x/filesystem#s3-driver-configuration).
- Verify private storage with `php artisan storage:preflight --probe`. It checks configuration, private upload, data integrity, anonymous denial and deletion. Use `php artisan storage:preflight` for a read-only configuration check.
- Use separate database roles for platform runtime, tenant runtime and tenant provisioning. For PostgreSQL on the same server, set `TENANT_TEMPLATE_CONNECTION=pgsql_tenant` with `TENANT_DB_USERNAME` and `TENANT_DB_PASSWORD`. Set `TENANT_PROVISIONING_CONNECTION=pgsql_provisioner` with `TENANT_PROVISIONER_DB_USERNAME` and `TENANT_PROVISIONER_DB_PASSWORD`. The provisioning connection opens the `postgres` maintenance database by default. Follow the privilege requirements in [client database operations](client-databases.md).

### Trusted Proxies (`TRUSTED_PROXIES`)

Configure explicit IP addresses or bounded CIDR ranges — **never `0.0.0.0/0` or `*`**:

- **Single Droplet with direct FastCGI:** leave `TRUSTED_PROXIES` empty and have Nginx pass the actual remote address and TLS state in the FastCGI parameters.
- **Behind a DigitalOcean load balancer:** set `TRUSTED_PROXIES` to the observed dedicated proxy peers or bounded ranges controlled by the operator. Block direct traffic to the origin where possible. Verify scheme, audit IP and rate-limit attribution using that exact topology.

### Seeding Configuration (`backend/config/seeding.php`)

All seeders and `ResetHostedTestData` read from `config('seeding.*')` so `php artisan config:cache` is respected:

- `SEED_ADMIN_USERNAME`, `SEED_ADMIN_EMAIL`, `SEED_ADMIN_PASSWORD`, `SEED_ADMIN_NAME`
- `SEED_COMPANY_ADMIN_USERNAME`, `SEED_COMPANY_ADMIN_PASSWORD`
- `SEED_COMPANY_NAME`, `SEED_COMPANY_LEGAL_NAME`

### Scheduled Commands

Ensure a single cron entry runs the Laravel scheduler every minute in UTC and retains logs:

```cron
* * * * * cd /var/www/uae-hrm/current/backend && /usr/bin/php artisan schedule:run >> /var/log/hrm-scheduler.log 2>&1
```

Registered commands in `app/Console/Kernel.php`:
- `wps:monitor-deadlines` (daily at `07:00` UTC)
- `storage:cleanup-private` (retries durable private document/proof deletions per tenant)

Use a scheduler account with application storage permissions. Monitor failures and backlog age in the cleanup task records. Configure log rotation and bounded retention for scheduler, Laravel, Nginx, PHP-FPM and systemd logs. Keep headers, cookies, credentials and request bodies out of access logs. Scheduled jobs drain before a deployment and resume when the operator has reconciled state. Run a queue worker only for an explicitly configured queue and jobs confirmed safe in the deployed tenancy context.

### GitHub Environments & Secrets (External Configuration Required)

Configure separate GitHub Environments (`staging`, `production`, `disposable-staging`) with required reviewers on `production`:

- **Secrets:** `DROPLET_HOST`, `DROPLET_USER`, `DROPLET_PORT`, `DROPLET_SSH_KEY`, `DROPLET_KNOWN_HOSTS` (pinned SSH host keys; no `ssh-keyscan` TOFU)
- **Variables:** `DEPLOY_PATH`, `DEPLOY_FRONTEND_SERVICE`, `DEPLOY_PHP_FPM_SERVICE`, `DEPLOY_NGINX_SERVICE`, `DEPLOY_FRONTEND_URL`, `DEPLOY_API_URL`
