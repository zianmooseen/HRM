# Deploy HRM to DigitalOcean

Use a dedicated Ubuntu Droplet per target. Staging and production have independent host identities, platform databases, tenant databases, service accounts, session/cache stores and private object stores. The release workflow runs on manual dispatch. A production promotion can run only from `main` after the same-SHA verification and staging deployment jobs succeed and the protected `production` environment approves the rehearsal evidence. [GitHub deployment environment protections](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments).

## Prepare the host

Install Nginx, PostgreSQL client tools and a PostgreSQL server if using local databases, PHP 8.5 with PHP-FPM, Composer, Node 22.12 or newer, and `curl`, `tar`, `coreutils` and `util-linux`. Give PHP-FPM and deploy accounts access to the dedicated application group. The frontend requires read access to the built frontend and its service environment file. Restrict inbound access to HTTPS and operator SSH. Never publish PostgreSQL, PHP-FPM or Nuxt backend ports.

Prepare this layout on each host. `releases` should be setgid to the application group so newly uploaded code inherits the FPM group. The services read the `current` link after activation. Give the deploy and FPM accounts inherited write permissions to `shared/backend-storage` using owner/group permissions or scoped ACLs. Preserve restrictive permissions on `.env`, private files and deployment markers.

The activation script preserves group inheritance on backend release directories and grants the application group read and directory traversal access to Composer dependencies before maintenance. The deploy account and PHP-FPM must both belong to the release group.

```text
/var/www/uae-hrm/
  current -> releases/<sha>-<run>-<attempt>
  releases/
  shared/
    backend.env
    frontend.env
    backend-storage/
    deployment-target
```

Set `shared/deployment-target` to `staging` or `production`, with write permissions limited to the configuration owner. Install the target settings from [production configuration](production-configuration.md). Keep `APP_KEY`, existing encrypted values, file ownership and file metadata during migration. `shared/frontend.env` is read by systemd so runtime API configuration is independent of the built artifact.

### Convert an existing in-place checkout

Schedule a maintenance window, take the coordinated backup and pause schedulers and workers. Copy the currently active revision into its own release directory. Link its existing backend `.env` and storage to the new shared paths without deleting their source data until the cutover is validated. Save the current Nginx and systemd configurations, point them at `current`, and test the existing revision through the new layout on staging. Production activation refuses an in-place checkout at `current` and requires the target marker. See [backup and recovery](backup-and-recovery.md).

### Nuxt service

```ini
[Unit]
Description=HRM Nuxt frontend
After=network.target

[Service]
User=hrm-frontend
Group=hrm
WorkingDirectory=/var/www/uae-hrm/current/frontend
EnvironmentFile=/var/www/uae-hrm/shared/frontend.env
Environment=NITRO_HOST=127.0.0.1
Environment=NITRO_PORT=3000
ExecStart=/usr/bin/node .output/server/index.mjs
Restart=on-failure

[Install]
WantedBy=multi-user.target
```

Set `NUXT_PUBLIC_API_BASE_URL=https://api.example.com/api` in `shared/frontend.env`. Start services only after `current` exists. Run `systemd-analyze verify` on the installed unit. Give the deploy user passwordless sudo only for `systemctl restart hrm-frontend`, `systemctl restart php8.5-fpm` and `systemctl reload nginx`, or the explicitly configured equivalent names.

### Nginx site settings

Use separate TLS virtual hosts for the app and API. On the frontend host, proxy `/` to `http://127.0.0.1:3000` and set `Host` from the matched host and `X-Forwarded-Proto` from `$scheme`. The API host uses `root /var/www/uae-hrm/current/backend/public`, `location / { try_files $uri /index.php?$query_string; }` and a single FastCGI location for `/index.php`. Pass the packaged `fastcgi_params`, use `$realpath_root/index.php` for `SCRIPT_FILENAME`, set `HTTPS` from `$https` and use the target FPM Unix socket. Route the Laravel maintenance bypass through the same front controller. Deny access to dot files and avoid public aliases to shared application storage. Run `nginx -t` before deploying. Set the upload body limit to the approved application limit. Keep direct FastCGI proxy trust empty and follow [production configuration](production-configuration.md) if a load balancer terminates TLS.

## Configure environment approval and host identity

Configure three GitHub Environments named `staging`, `production` and `disposable-staging`. Restrict production to `main`, configure required reviewers and prevent self-review where your plan permits. Review a staging rehearsal for the exact candidate before approving the production job. If an environment cannot enforce the required gate, leave its deployment credentials unavailable and production promotion blocked. Configure the secrets and variables documented in [production configuration](production-configuration.md). Obtain `DROPLET_KNOWN_HOSTS` through an independently verified console or infrastructure inventory and include the SSH port in the known-host entry where applicable. The workflow validates that key with strict host checking.

## Verify, stage and promote

1. Complete the [staging entry and recovery prerequisites](staging-verification.md). Stage only synthetic data. Release operators must pause schedulers, queue workers and integrations and drain in-flight requests before approving each deployment target.
2. Run **Promote verified HRM release** on the candidate. It runs isolated SQLite and PostgreSQL suites including the tenancy/concurrency tests, frontend checks, and the three full browser passes. It builds and checksums one Nuxt deployment artifact, which is used for both environments in that workflow run. The package exports approved backend runtime paths and the frontend build output.
3. Verify staging against the [staging checklist](staging-verification.md). Keep the production environment approval pending until the reviewer has the staging evidence for that SHA and confirmed backup and maintenance preparations. Approve production only on a `main` workflow run with production promotion requested.
4. The remote script installs Composer dependencies in the inactive release, then runs deployment configuration, cache and schema preflight. In shared maintenance it migrates the platform, runs `clients:upgrade --force`, refreshes login lookup and prepares config/routes/views. It switches `current` atomically under a host lock and restarts and probes the services before lifting maintenance. It records the prior target on failure. Inspect [client database operations](client-databases.md) for schema-specific limitations.

## Recover a failed activation

Record the failed and previous release targets and migration state before intervention. Leave maintenance in effect until compatibility and recovery are confirmed. For a code-only failure with an explicitly compatible database state, take the host deployment lock, atomically repoint `current`, rebuild release caches, restart services, and verify both tenant paths before lifting maintenance. If central or client schemas have moved incompatibly, restore the matching platform and tenant backups and private object versions before activation. Do not resume previously paused tenants accidentally. See [backup and recovery](backup-and-recovery.md).

## Optional disposable reset

**Reset isolated disposable staging data** runs only with the separately configured `disposable-staging` environment, the exact typed confirmation, an on-host disposable marker and Laravel's staging environment. It uses storage and backups dedicated to that disposable host. The role must already have the provisioner privileges documented in [client database operations](client-databases.md). Its schema archive aids testing recovery. Maintain an independent backup before using the reset.
