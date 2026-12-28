# Employee invitations with ZeptoMail

The invitation option is off until the environment has an enabled mail transport and a frontend URL. Manual employee account creation remains available.

1. Create a separate ZeptoMail Agent for staging. Verify a sender domain and choose a sender address belonging to that domain. Copy the Agent's SMTP host, username and password from its dashboard. [ZeptoMail domain verification](https://www.zoho.com/zeptomail/help/domains.html) · [ZeptoMail SMTP setup](https://www.zoho.com/cpaas/articles/laravel-email-sending.html)
2. In the staging backend's protected environment file, set the keys below. Use the actual staging HTTPS origin and the Agent's verified sender. Store the credentials outside Git.

```dotenv
EMPLOYEE_INVITATIONS_ENABLED=true
FRONTEND_URL=https://your-staging-host.example
MAIL_MAILER=smtp
MAIL_HOST=<agent-smtp-host>
MAIL_PORT=587
MAIL_REQUIRE_TLS=true
MAIL_USERNAME=<agent-smtp-username>
MAIL_PASSWORD=<agent-smtp-password>
MAIL_FROM_ADDRESS=<verified-sender-address>
```

3. Refresh the Laravel configuration cache and PHP-FPM runtime using the staging deployment procedure. Use synthetic employee profiles and a staging mailbox to check delivery, expired invitations, replacement links, and sign-in after acceptance.
4. Keep separate Agents and credentials for staging and production. Turn the feature off if mail delivery or domain verification is still pending.
