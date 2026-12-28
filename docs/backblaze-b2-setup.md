# Backblaze B2 staging storage setup

Use a dedicated private Backblaze B2 bucket for staging. Do not reuse a production bucket or a bucket from another environment. The application uses Laravel's S3-compatible driver with the bucket endpoint.

## 1. Create the staging bucket

1. Sign in to the [Backblaze web console](https://secure.backblaze.com/user_signin.htm) and enable **B2 Cloud Storage** if the left menu does not show it.
2. Open **B2 Cloud Storage > Buckets** and click **Create Bucket**.
3. Enter a unique name, for example `hrm-staging-documents-<random>`. Use 6 to 63 lowercase letters, numbers or hyphens.
4. Select **Private**.
5. Leave **Object Lock** off unless the release runbook explicitly requires it.
6. Optionally enable default bucket encryption.
7. Create the bucket and copy its **Endpoint** value, for example `https://s3.us-west-004.backblazeb2.com`. The region is the part between `s3.` and `.backblazeb2.com` (`us-west-004` in this example).

Do not make the bucket public. Backblaze B2 applies ACLs at the bucket level; a private bucket is the control that blocks anonymous object access.

## 2. Create a bucket-scoped application key

1. Open **B2 Cloud Storage > Application Keys** and click **Add a New Application Key**.
2. Enter a name such as `hrm-staging-app`.
3. Under **Allow Access to Bucket(s)**, select only the staging bucket.
4. Leave **Allow List All Bucket Names** off. The application does not list buckets.
5. Set **Type of access** to **Read and Write**. This preset includes list, read, write and delete, which private uploads and cleanup need.
6. Leave **File name prefix** empty. The application stores objects under both `employee-documents/` and `companies/`.
7. Optionally set an expiry period that follows your rotation policy.
8. Click **Create New Key**. Copy the **keyID** and **applicationKey** now. The applicationKey is shown only once.

Do not use a master application key. Do not put the keyID or applicationKey in chat, email, Git, issue trackers or shell history.

## 3. Configure staging

On the staging host, pass the real shared environment file to the interactive helper. It hides the application key while you type, writes the B2 settings, and keeps a private backup of the previous file.

```bash
cd /var/www/uae-hrm/current
bash scripts/configure-b2.sh /var/www/uae-hrm/shared/backend.env
```

The helper writes these settings:

```dotenv
FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=<keyID>
AWS_SECRET_ACCESS_KEY=<applicationKey>
AWS_DEFAULT_REGION=<region>
AWS_BUCKET=<bucket-name>
AWS_ENDPOINT=https://s3.<region>.backblazeb2.com
AWS_USE_PATH_STYLE_ENDPOINT=false
```

It refuses to modify a file marked `APP_ENV=production`.

## 4. Rebuild configuration and verify access

Run these commands from the active backend release:

```bash
cd /var/www/uae-hrm/current/backend
php artisan config:cache
php artisan storage:preflight --probe
sudo systemctl restart php8.5-fpm
```

The probe writes and reads one temporary object, checks that an anonymous request is denied, deletes the object, and confirms it is gone. It prints only the result and a SHA-256 hash; it does not print credentials. A pass shows:

```text
Upload and download verified (SHA-256 ...).
Anonymous access denied (HTTP 403).
Deletion verified.
Private S3-compatible storage preflight passed for disk [s3].
```

Backblaze B2 may return HTTP 401, 403 or 404 for the anonymous request. All three are accepted as denial.

If the probe fails, restore the backup printed by the helper, then rebuild the configuration cache again.

## 5. Continue the staging runbook

The probe confirms bucket access, privacy at the object path, and delete permission. It does not prove tenant isolation or that the key cannot reach other buckets. Continue with the [staging verification runbook](staging-verification.md):

1. Upload separate synthetic documents for two tenants through the application.
2. Download both documents as their owners and compare SHA-256 hashes.
3. Confirm anonymous requests and the other tenant's session cannot download either document.
4. Confirm the key is restricted to the staging bucket and the bucket remains Private in the Backblaze console.
5. Delete one test document through the application and confirm the other document is still available only to its owner.
6. Record the evidence in the remediation tracker.

The runbook also requires a deletion-retry rehearsal with a credential that lacks delete permission. Complete that check before the release owner closes the private-storage item.

## Rotate or remove the key

To rotate, create a new bucket-scoped key, rerun the helper with the new keyID and applicationKey, rebuild the configuration cache, restart PHP-FPM, and verify with `storage:preflight --probe`. Delete the old key in the Backblaze console after the probe passes.
