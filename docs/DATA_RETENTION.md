# Data retention and "Reset my progress" (M2.3 PR D)

## Policy, in plain terms

The app keeps anonymous practice data: one guest row per device (cookie
hash, no name, no email, no IP) plus its rounds, questions and attempts.

- **Inactivity-based retention:** a guest is deleted after **90 days
  without a visit** (configurable via `RETENTION_DAYS` in your private
  `config.local.php`, or `--days=N` per run). The clock is the database's
  `last_seen_at` (UTC), refreshed on every request.
- Deletion is **"at least 90 days", never instant**: the cookie's own
  90-day expiry only stops the browser sending the identity; database
  rows are removed by the pruner, on whatever schedule the host runs it.
- Deleting the guest cascades to everything it owns (schema foreign
  keys), in the same statement — no half-deleted states.
- **"Reset my progress"** (home screen): wipes the current device's data
  immediately — the same cascade, plus cookie expiry. It is honest and
  irrevocable: browser results are lost. What may remain: host operational
  backups and server logs under the host's own retention — that is
  documented rather than promised away. (The full privacy notice is PR G.)

## CLI: `bin/prune.php`

```
php bin/prune.php            # DRY RUN (default): report candidates, delete nothing
php bin/prune.php --force    # delete the reported stale guests (cascades)
php bin/prune.php --days=30  # override the retention period for this run
php bin/prune.php --quiet    # summary line only (cron friendly)
```

- Defaults to **dry run**: `--force` is required to delete anything.
- Uses the site's own credentials from the private `config.local.php` —
  never root, never shell arguments, no tokens in output.
- Bounded batches (500 guests) in separate short transactions; idempotent
  and restartable — an interrupted run can simply be re-run.
- Exit 0 on success (including "nothing to do"), 1 on misuse or failure.
- `bin/` is blocked from web access by the root `.htaccess` (403).
- There is **no web endpoint for pruning** — CLI/cron only.

## Hostinger cron setup (no secrets in Git)

1. hPanel → **Advanced → Cron Jobs** → add, e.g. weekly (Sunday 04:00).
2. Command (adjust `u519453945` to your account and PHP path — hPanel's
   "PHP Configuration" page shows the exact CLI binary path):

   ```
   /opt/alt/php84/usr/bin/php /home/u519453945/domains/mentalmaths.earth-turtle.com/bin/prune.php --force --quiet
   ```

3. Cron output (the summary line) is emailed to the account address by
   default in hPanel — keep it as the audit trail.
4. **Retention period vs cron cadence vs backups** are three different
   things: the policy is 90 days of inactivity; the cron decides how soon
   after that the cleanup actually runs (weekly means data may persist up
   to ~97 days); host backups are outside this app's control and are the
   reason the reset wording says results "may remain in backups".

## Before forcing the first purge

Run the dry run once and read the numbers:
`php /home/<you>/domains/<site>/bin/prune.php` — it lists how many
guests/rounds/questions/attempts are candidates. Only then add `--force`
to the cron entry.

## Decision table

| Situation | Behaviour |
| --- | --- |
| Guest active today | never a candidate |
| Guest unseen 89 days | kept |
| Guest unseen 90+ days | candidate; deleted on the next forced run |
| Guest deleted via Reset | gone immediately, cookie expired, new identity on next visit with empty stats |
| Second tab with old cookie | gets a NEW guest (old token hash deleted) — cannot resurrect data |
| Pruner interrupted | re-run; already-deleted batches stay deleted, no partial state |
