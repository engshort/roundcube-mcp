# Continuous integration

The [CI workflow](../.github/workflows/ci.yml) runs on pull requests, pushes to `main` and merge queue checks. Maintainers can also start it manually. Both jobs use disposable Debian 13 containers with a read-only repository token. Neither job needs a mailbox, deployment credentials or production services.

| Required check | Coverage |
| --- | --- |
| Syntax and Nginx | PHP, Bash, JavaScript and Python syntax, consistency of required check names, and the sample Nginx configuration |
| Roundcube integration | Pinned and checksum-verified 2FA dependencies, OAuth grants and refresh, MCP tools, synthetic mail and attachments, Sieve compilation, offline MariaDB migrations, upgrade and rollback rehearsal |

For local testing follow the [README](../README.md#test-locally). Run `python3 tests/ci.py` with PyYAML installed to compare the workflow and the repository ruleset. Run `bash tests/nginx.sh` on a machine that permits a temporary Unix socket. The integration suite deliberately simulates a failed SMTP submission to check duplicate protection. Use the job exit status to determine success.

## Enable the rules on GitHub

The [ruleset](../.github/rulesets/main.json) targets only `main`. It requires both checks from GitHub Actions (app ID 15368) against the current base branch. It works alongside the existing pull request, review and signature rules. GitHub stores enforced rules separately from files in the repository.

1. Merge the workflow after both checks pass. Confirm the push run on `main` is green.
2. From a current checkout of `main`, use an authenticated GitHub CLI account with repository administration access. Inspect existing rules before adding a new one. Replace the repository name for a fork.

   ```bash
   gh api repos/engshort/roundcube-mcp/rulesets --paginate --jq '.[] | [.id, .name, .enforcement]'
   ```

3. If there is no equivalent CI rule, create this additional ruleset once and verify the active rules. Keep the existing rulesets in place.

   ```bash
   gh api --method POST repos/engshort/roundcube-mcp/rulesets --input .github/rulesets/main.json
   gh api repos/engshort/roundcube-mcp/rules/branches/main
   ```

For later edits, review the existing ruleset in **Settings → Rules → Rulesets** and preserve any additional protections. Keep the two check names stable. A stale required check name can leave pull requests waiting indefinitely.
