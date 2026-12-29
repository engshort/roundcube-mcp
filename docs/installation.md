# Installation and rollout

For signed releases, start with the [CLI installer and recovery guide](maintenance.md). The manual instructions below also cover older source installations.

## Requirements

These examples target Debian paths, Roundcube 1.6.22, PHP 8.4 with PHP-FPM, Nginx, MariaDB and a working HTTPS webmail installation. Start with a separate test environment. Back up the Roundcube database, plugin directories and configuration before changing them.

- Install Roundcube's dependencies plus PHP CLI, POSIX, OpenSSL, cURL, mbstring, Fileinfo, ZIP and DOM. Use the same extensions in PHP-FPM.
- Set one `imap_host` string, for example `ssl://imap.example.test:993`. The login and MCP routes must agree. Configure server-side `imap_routes` in the policy for account-specific routing. Use IMAP UIDPLUS for drafts and MOVE for filing messages.
- Configure Drafts, Sent, Trash, Archive, SMTP and sender identities before enabling related tools. Contacts use the personal SQL address book. Filters and vacation replies need Roundcube's ManageSieve plugin, Net_Sieve and a working Sieve service.
- The tests use `/var/lib/roundcube` and `/etc/roundcube/defaults.inc.php`, Bash, Python 3 with SQLite, PHP GD for image fixtures, OpenSSL CLI, MariaDB server utilities and Dovecot 2.4 `sievec`. The atomic directory swap test uses Linux `renameat2`.

## Fresh installation

1. Prepare the dependency files (including `bash scripts/prepare-webauthn.sh` with Composer 2) and run [the offline tests](../README.md#test-locally). Copy both prepared directories in `plugins/` to Roundcube's plugin directory. Use root-owned directories with mode 0755 and files with mode 0644. Keep the rest of the checkout outside the web root. If you already use a two-factor plugin, plan and test the integration before replacing anything.
2. On an existing Roundcube database with unprefixed tables, run the following once. Adjust the database name, user and authentication for your installation. The SQL, cron files and deployment helper assume no table prefix.

   ```sh
   mariadb roundcube < mysql.initial.sql
   mariadb roundcube < migration-002.sql
   mariadb roundcube < migration-003.sql
   mariadb roundcube < migration-003.check.sql  # expect 1
   ```

3. Copy [mcpcube-policy.php](../config/mcpcube-policy.php) to `/etc/roundcube/`. Set `origin` to the lowercase HTTPS origin without a trailing slash or port. Add one test username to `mailboxes`. Put the same exact username on a line in `/etc/roundcube/mcpcube-2fa-enabled`. Keep `all_users` false during testing. The enrollment file must remain readable even in all-user mode.
4. Create a fresh encryption key **only on first installation**. Run the following in a root shell. Keep the key and policy outside the web root, owned by root and readable by the PHP-FPM group. Losing the key invalidates stored credentials.

   ```sh
   (
     set -euC
     umask 077
     cd /etc/roundcube
     openssl rand -base64 32 > mcpcube.key
     printf '0\n' > mcpcube-stage
     printf 'off\n' > mcpcube-downloads
     chown root:www-data mcpcube.key mcpcube-policy.php mcpcube-2fa-enabled mcpcube-stage mcpcube-downloads
     chmod 0640 mcpcube.key mcpcube-policy.php mcpcube-2fa-enabled mcpcube-stage mcpcube-downloads
   )
   ```

5. Install the runtime directories and scheduled cleanup. Adapt `www-data` and local database access first. Use a private, memory-backed `/run`. Both runtime directories must belong to the PHP worker and have mode 0700.

   ```sh
   install -m 0644 config/mcpcube.tmpfiles /etc/tmpfiles.d/mcpcube.conf
   install -m 0644 config/mcpcube-downloads.tmpfiles /etc/tmpfiles.d/mcpcube-downloads.conf
   systemd-tmpfiles --create /etc/tmpfiles.d/mcpcube{,-downloads}.conf
   install -m 0600 cleanup.sql /etc/roundcube/mcpcube-cleanup.sql
   for job in mcpcube mcpcube-downloads mcpcube-v2; do
     install -m 0644 "config/$job.cron" "/etc/cron.d/$job"
   done
   ```

6. Review [the Nginx routes](../config/mcpcube.conf) and [FastCGI parameters](../config/mcpcube-fastcgi.conf). Replace every `webmail.example.test`, check the script path, plugin asset paths and FPM socket. Place both files under `/etc/nginx/snippets/`. Include [mcpcube-limits.conf](../config/mcpcube-limits.conf) once in `http` before the site config. Include `/etc/nginx/snippets/mcpcube.conf` in the HTTPS server before rules blocking dotfiles and plugin files. Ensure any upstream proxies also suppress logs for tokens and attachment links. Run `nginx -t` before reloading.
7. Enable the two plugins in order in Roundcube's `config.inc.php`. Preserve your existing plugins.

   ```php
   $config['plugins'][] = 'twofactor_gauthenticator';
   $config['plugins'][] = 'mcpcube';
   ```

8. Reload PHP-FPM and Nginx. Verify the login page, enroll your test user and sign in again with TOTP. An unauthenticated POST to `/mcp/abeon` should return HTTP 401. Check `/.well-known/oauth-protected-resource/mcp/abeon` and verify the advertised resource and scopes. [Connect a client](../README.md#connect-a-client) and test reading and revocation before increasing permissions.

## Runtime controls

All filenames below are relative to the Roundcube configuration directory.

| File | Effect |
| --- | --- |
| `mcpcube-stage` | A single digit 0–4 sets the maximum [rollout stage](../README.md#what-can-i-do). Invalid or missing values select stage 0. |
| `mcpcube-disabled` | Optional list of additional scopes to disable, one per line. Stage 0 retains `mail.read`. Revoke existing grants to remove permissions permanently. |
| `mcpcube-downloads` | `off`, `pilot` for usernames listed in `download_pilot`, or `all` for all eligible readers. This also applies to existing grants. Allow outstanding links five minutes to expire before reactivation. |
| `mcpcube-policy.php` | Controls origin, allowed accounts, IMAP routing and credential storage. Empty `mailboxes` with `all_users` false closes MCP access. |

Access tokens last at most 15 minutes. A grant normally lasts one hour. The plugin encrypts the IMAP credential and stores it in the runtime directory. A reboot clears temporary credentials. For persistent grants, set `grant_days` to 90 and `credential_dir` to `/var/lib/mcpcube/credentials`, create that directory with mode 0700 owned by the PHP worker, and install [the credential cleanup job](../config/mcpcube-credentials) in `/etc/cron.d/`. Protect credentials, key material, logs and backups. Scheduled cleanup retains operation receipts for 30 days and audit records for 90 days.

## Upgrading an earlier attachment-enabled installation

[install.sh](../install.sh) targets the earlier read-only attachment release with the matching two-factor integration, Nginx routes, policy, five base tables and download controls already in place. Review paths, local TLS routing, systemd service names and socket authentication. Use a trusted, root-owned checkout. The installed plugin and backup directory must share a filesystem.

- `bash install.sh --check-live` checks local services, metadata and the database.
- `bash install.sh --upgrade /absolute/path/to/previous/mcpcube` compares the installed plugin with an independent previous release, backs up the old code and grant tables under `/var/lib/mcpcube-backups/`, adds the two operation tables and switches code at stage 0. Protect the printed backup path.
- `bash install.sh --stage 1` enables the next stage on a matching deployment. Use `--stage 0` to return to read-only access. Review each stage with isolated accounts and test recipients.
- `bash install.sh --rollback /absolute/path/to/backup` restores the previous plugin and download setting. It leaves the new tables and completed mailbox changes in place. Never overwrite current grants with a stale dump.

Test sending with an isolated SMTP sink. Check draft edits, Bcc, attachments, Sent copies, Trash recovery, consent, rejected actions, revocation and rule changes from your actual client. The optional [pilot script](../pilot/test-mail.sh) uses Dovecot and can write synthetic mail to test folders. The automated tests replace it with a mock mail service.
