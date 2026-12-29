# Installing and maintaining Roundcube MCP

## Quick start

Target a Debian or Ubuntu package installation with Roundcube 1.6 under /var/lib/roundcube, configuration under /etc/roundcube, one HTTPS origin at the site root, PHP-FPM running as www-data, local MariaDB socket authentication and unprefixed tables. Use PHP 8.2–8.5 with matching CLI and FPM extensions. The release includes the verified two-factor dependencies. No Node.js, npm, Git or Docker is needed at runtime.

Install prerequisites alongside your existing [Roundcube dependencies](installation.md#requirements).

```sh
sudo apt-get install minisign curl ca-certificates python3 cron util-linux mariadb-client php-cli php-fpm php-mysql php-curl php-mbstring php-xml php-zip
```

Obtain the release public key file directly from the maintainer over a separate authenticated channel. Compare the entire base64 public key line against the independently confirmed value. Never trust a key obtained only with the archive. Stop if the release or verified public key is unavailable. Use a private, root-owned working directory. Download the five assets from the corresponding [GitHub Release](https://github.com/engshort/roundcube-mcp/releases). Do not use the generated GitHub source archives.

```sh
# Run in a root shell with the verified release.pub in the working directory.
set -eu
install -d -m 0755 /etc/roundcube-mcp
install -m 0644 release.pub /etc/roundcube-mcp/release.pub
version=2.1.0
base="https://github.com/engshort/roundcube-mcp/releases/download/v$version"
for file in install.sh compatibility.json "roundcube-mcp-$version.tar.gz" SHA256SUMS SHA256SUMS.minisig; do
  curl -q --proto '=https' --proto-redir '=https' -fLsS "$base/$file" -o "$file"
done
minisign -Vm SHA256SUMS -p /etc/roundcube-mcp/release.pub
sha256sum --strict -c SHA256SUMS
sudo bash install.sh
```

Keep these files for recovery. Verify a replacement key out of band before manually rotating the pin. The installer asks for the origin, web server, database and first allowed mailbox. An empty mailbox closes access. Fresh installations start at stage 0 with downloads off. Check the paths and approve the reload. A repeated installation of the same version verifies the existing state.

Use a single HTTPS site file in sites-available. The installer inserts a separate include when it can identify the host. For a complex site, prepare the include inside the correct virtual host first and pass its absolute path with --vhost. See [Nginx instructions](installation.md) and [the Apache template](../config/mcpcube-apache.conf). Apache needs rewrite, setenvif, proxy, proxy_fcgi and the existing index.php FPM handler. Include /etc/apache2/mcpcube.conf in the TLS virtual host. Exclude MCP and OAuth requests from every access log using env=!mcpcube_private. Check proxy and error log redaction and enforce rate limits before exposing the routes. Validate using synthetic requests before enabling downloads. Review existing two-factor installations separately.

## Client examples

Open Settings → Security to enroll Authenticator and optionally add passkeys. Copy the endpoint from MCP settings. Passkeys are bound to the configured HTTPS host and the account. Keep Authenticator available when changing domains or rolling back to 2.1.0.

Schema 3 adds mcpcube_passkeys and mcpcube_challenges. Back up the Roundcube users table and encryption configuration separately before upgrading. The managed database dump covers MCP tables. Code rollback leaves the new tables in place and 2.1.0 uses the existing Authenticator enrollment. A failed browser prompt can be dismissed to choose Authenticator.

- In ChatGPT, add an MCP connection with OAuth and the HTTPS endpoint. Leave scopes blank to choose permissions during sign-in.
- In Codex, run `codex mcp add mcpcube --url https://webmail.example.test/mcp/abeon` and then `codex mcp login mcpcube`.
- In another Streamable HTTP client, enter the same URL with OAuth discovery and PKCE. Use mail.read for a read-only connection.

Verify read access and revocation. Keep confirmation in chat for sensitive mail actions. See the [tool reference](tools.md).

## CLI reference

The launcher is /usr/local/bin/roundcube-mcp. Use --help on any command, --json for structured results and --yes for unattended confirmation where supported. Run changes as root. The CLI uses Bash and Python's standard library.

| Command | Behavior |
|---|---|
| help, version, status | Show usage, release, services and schedule |
| doctor | Check dependencies. Use sudo for code drift, schema, policy, services, TLS login, MCP and metadata |
| configure [--stage 0–4] [--downloads off/pilot/all] | Edit rollout controls with a backup. Other settings remain in the private policy |
| check-update | Find a compatible signed stable release. Review skipped versions |
| update [--version X.Y.Z] [--dry-run] | Verify release and check health. A dry run only uses temporary staging |
| backup, backups | Snapshot the managed code, affected settings and MCP database tables, or list snapshot IDs |
| rollback [ID] | Recover a pending operation or select a previous managed code version |
| logs, restart | View recent systemd events or gracefully reload the web server and PHP-FPM |
| auto-update enable, disable, status, run | Opt in, opt out, inspect or run the scheduled check |
| auto-update configure --time 03:00 --delay 30 | Set local time and maximum random delay in minutes |
| uninstall | Remove CLI, scheduler and MCP plugin. Retain two-factor enforcement, configuration, web protections, cleanup jobs, user data and backups |

Exit codes are 0 for success or no eligible update, 1 for other failures, 2 for usage or permission errors, 3 for lock contention, 4 for incompatible or unmanaged state, 5 for dependency command or transport failure, 6 for verification failure and 7 for incomplete recovery.

```sh
roundcube-mcp doctor
roundcube-mcp check-update
sudo roundcube-mcp update --dry-run
sudo roundcube-mcp update
sudo roundcube-mcp auto-update enable
roundcube-mcp auto-update status
```

Automatic checks are disabled on first installation. The persistent systemd timer defaults to 03:00 local time with up to 30 minutes of random delay. Only compatible stable patch and minor versions are eligible. A failed deployment or rolled-back release is skipped on subsequent scheduled runs. Investigate with doctor and logs, then retry manually. For major versions and irreversible migrations review release notes, prepare a tested recovery path and explicitly select --version. A downgrade uses rollback.

## Existing installations and recovery

Back up the full site first. Review differences against a trusted baseline. The installer recognizes the unchanged prepared 2.0.0 public source and matching current release. For other reviewed sites, supply --adopt with an absolute path to a root-owned 0600 JSON file. Its plugins object maps mcpcube and twofactor_gauthenticator to the corresponding cli/storage.py digest values. The policy field holds the existing mcpcube-policy.php digest. An optional local field pins a sibling mcpcube-local.php with server_name, imap_routes, imap_routes_ignore_case or download_pilot overrides. Only use independently reviewed values. Unknown changes stop adoption and updates. Never publish this file.

The active installation, CLI library and /var/lib/roundcube-mcp must share a filesystem. Protect the five newest verified backups under /var/lib/roundcube-mcp/backups. They contain sensitive configuration and database information. A failed health check restores affected files and reloads the previous services. After interruption, inspect doctor and run sudo roundcube-mcp rollback. If the launcher was never installed, use the already verified release installer with --recover. Leave pending.json in place until recovery completes.

To revert a completed initial adoption, pass its exact unmanaged backup ID to rollback. This removes the managed CLI and restores the previous plugin code. Keep that ID until you finish acceptance testing.

Code rollback leaves live credentials, mail, 2FA enrollment, grants and database changes intact. Never restore an old grant dump over active or revoked credentials. MariaDB can commit DDL individually. Inspect schema.json, the actual definitions, constraints, indexes and release SQL after a failure. Complete or repair missing operations individually on a tested copy, verify compatibility with the previous code, then repeat recovery on the host. Stop if an irreversible change needs a forward fix. Keep the installation offline during incompatible repairs. A login check should succeed, unauthenticated MCP should return 401 when enabled or 403 when closed, and discovery must match the configured resource and scopes.

## Maintainers

Protect main, release tags and the release GitHub environment with review rules. Generate a dedicated Ed25519 signing pair on a trusted offline machine using Minisign 0.12 with `minisign -G -W`. Keep the unencrypted secret encrypted at rest outside CI. Put the complete secret file only in the protected environment secret MINISIGN_SECRET_KEY and the public base64 line in MINISIGN_PUBLIC_KEY as an environment variable. Distribute the public key independently. Never commit signing keys or supply them to pull request jobs.

Update compatibility.json and plugins/mcpcube/VERSION together. List project files in scripts/distribution.txt. Run `bash scripts/prepare-webauthn.sh` in a clean checkout before packaging. Keep symfony/polyfill-uuid locked to v1.37.0 until a compatible replacement is verified. Later releases include a PHP 8.5-only file that fails the 2.1 updater’s syntax check on older PHP versions. The build includes the Composer runtime from the committed lock file and the verified upstream two-factor files. Additional migrations need sequential migration-NNN.sql and migration-NNN.check.sql files with a read-only query returning 1 on completion. Require backward compatibility for automatic changes. Mark irreversible changes explicitly. Include release notes in the changelog and test recovery.

Run the existing offline suite, python3 -B tests/maintenance.py, bash tests/continuity.sh, bash tests/signatures.sh and both web server checks on isolated hosts. A stable vX.Y.Z tag on reviewed main history reruns CI, builds the allowlisted package, signs checksums in an isolated job and publishes the release with generated notes. Verify the assets independently before enabling updates.
