# Release, recovery and incident response

The release owner keeps a private record of the revision, environment, time, checks, outstanding exceptions and approving operator. Never paste environment files, customer data or backup keys into a pull request.

## Release checks for free Render

1. Compare the successful Render revision with the intended backend merge. After a restart or config cache rebuild run the following from the web service environment if console access is available. Replace the example with every approved production storefront origin, separated by spaces.

   ```sh
   php artisan bookly:check-render https://shop.example.org
   ```

   This reads effective configuration and prints setting names only. Exit 0 means the strict profile matched. Exit 1 means review each difference. On a free instance without console access, compare the same settings privately in Render and record that only configured values were checked.
2. Require production mode and debug off. The [Dockerfile](../Dockerfile) defaults to both and runs as bookly. Runtime overrides still matter. Keep exact HTTPS storefront origins, no trailing slash, no browser credentials for bearer authentication. Treat any preview regex as a separately approved exception. Confirm the deployed storefront loads its catalogue without CORS errors.
3. For the documented single managed ingress, verify TRUSTED_PROXIES=REMOTE_ADDR and that the service is reachable only through that ingress. For a different topology review the ingress addresses with the host. Never copy the profile blindly to a directly exposed host. Confirm the application sees HTTPS and the correct client address on a normal request.
4. Free Render uses RUN_MAINTENANCE_ON_REQUEST=true. Follow [KHQR verification](DEPLOYMENT.md#verify-khqr-housekeeping-on-free-render) after real API traffic. A green /up check verifies availability only. Record production observations separately from tests.
5. Weekly Dependabot updates cover Composer, npm, Docker and Actions on the API and npm and Actions on the storefront. They begin when the configurations reach the default branches. Review the upstream release notes, runtime compatibility and resolved image digests. Rebuild both Docker stages, run PHP and image smoke checks, verify migrations on disposable data and retain the previous image digest. Tags can move without a version PR. Rebuild with fresh base images monthly and on vendor notices. Never auto-merge a major version.
6. On 2026-12-20 GitHub reported both main branches unprotected with no applicable branch rules returned. In each repository, consider a ruleset requiring PRs, resolved discussions and green checks, blocking force pushes and deletion. Require an independent reviewer when available. Match current job names and workflow triggers before making checks required. Do not require a skipped path-filtered job. The owner retains merge authority.

## Nightly backup and alerts

- The nightly workflow targets 19:00 UTC (02:00 Cambodia), with 30-day artifact retention. At opening time confirm the latest scheduled run contains a nonempty, unexpired artifact and successful dump, encryption and upload steps. A skipped dump is a missed backup. On failure, preserve the last known good artifact, notify the owner and retry only after the cause is understood.
- Check the external missed-backup monitor's last received timestamp and verify the intended alert recipient. The workflow can exit successfully without a configured monitor or Telegram destination. For an approved test window use the backup workflow's test-alert option, which skips the dump. Confirm receipt and time with the intended recipient and ensure the next scheduled backup succeeds. Keep a private receipt record. Never reuse a production chat for automated test fixtures.
- Evidence on 2026-12-20: [scheduled run 50544622238](https://github.com/danishsary8/bookly_backend_v2/actions/runs/50544622238) uploaded bookly-db-2026-12-19 (2,334,294 bytes). The check-in step succeeded. [Historical alert run 38710495106](https://github.com/danishsary8/bookly_backend_v2/actions/runs/38710495106) completed its alert step. Neither record establishes delivery to a person.

## Restore rehearsal

Quarterly and after changing PostgreSQL or encryption versions, run `tools/rehearse-restore.sh` as a non-root user in a disposable Linux backend checkout with local demo settings, Composer dependencies, PostgreSQL server and client binaries on PATH, PHP, age and age-keygen. The script starts its own socket-only cluster, migrates and seeds fixtures, encrypts a custom dump, restores into a second empty database and compares stable table fingerprints and row counts. Its temporary identity is discarded. Do not pass production credentials. This exercises the toolchain, not production key custody or a particular artifact.

For an authorized real recovery, the data owner selects an artifact and separately retrieves its matching offline identity. Work in a restricted, isolated environment with outbound jobs disabled. Verify the recorded artifact digest if available, decrypt using the matching format and inspect the archive list. Restore with a compatible pg_restore into a new empty database using single-transaction and exit-on-error. Do not overwrite the current database. Validate migration state, customer and order counts, financial totals, and reads of encrypted fields using the matching application key. Verify object storage separately. Record the latest restored business timestamp and elapsed recovery time. Obtain explicit owner approval for cutover. Keep the previous database read-only until reconciliation and rollback decisions are complete.

## Incident checklist

1. The first responder records detection time, affected service and release, symptoms and request IDs. Escalate customer data exposure, incorrect financial movements, loss of access or failed backups to the owner immediately.
2. The owner names an incident lead and a communications contact. Pause the affected operation if necessary. Preserve restricted evidence and stop automated retries that could duplicate a payout. Do not delete logs or post secrets.
3. Determine affected time range and users. Coordinate credential replacement with the [account guide](ACCOUNT_SECURITY.md). Choose a compatible rollback or reviewed fix. Validate it with disposable data, then check health, sign-in, order history and [financial reconciliation](FINANCIAL_CONTROLS.md) before resuming.
4. Record decisions, outstanding customer remedies and any applicable notification obligations. The owner approves external communications. Review the timeline within two working days and assign each follow-up an owner, date and verification step.
