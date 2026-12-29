# Database Maintenance (production runbook)

The plugin keeps high-volume rows in three custom tables:
`{prefix}gpu_queue`, `{prefix}gpu_logs`, `{prefix}gpu_sync_history`.
In production the table prefix is `xKsjwyR_`.

**Always take a backup first** (files + database) before running any cleanup.

## 1. Update the plugin

Deploy version 1.5.2. After the update:

- Each sync starts with an empty queue (no duplicate queue rows).
- Unchanged realtime polls update one `no_change` history row instead of
  adding a row every minute, and write no log lines.
- A throttled daily maintenance pass applies the retention settings.
- The cleanup button now also clears stale pending/processing queue rows
  (when no sync is running) and processes large tables in batches.

## 2. Run the built-in cleanup once (recommended)

1. Open **WooCommerce → Gold Price Updater → Advanced**.
2. Review the retention fields:
   - Log retention days / max rows (default 30 / 5000)
   - Sync history retention days / max rows (default 30 / 500)
   - Queue retention days / max rows (default 1 / 500)
3. Save settings.
4. In **Database Maintenance**, click **Cleanup & Optimize** and confirm.

This deletes only rows in the three plugin tables:

- finished queue rows (all of them; pending/processing rows are never touched),
- log rows older than the log retention window, then trims to the max rows,
- history rows older than the history retention window,
- all but the newest `no_change` history row,
- then runs `OPTIMIZE TABLE` on the three plugin tables to reclaim disk space.

## 3. Safe SQL alternative (if the admin page is unavailable)

Run these statements in phpMyAdmin / mysql after a backup. Replace the prefix
only if it differs. `DELETE` with `LIMIT` keeps each statement short.

```sql
-- 1) Queue: remove finished rows only (never pending/processing).
DELETE FROM xKsjwyR_gpu_queue
WHERE status IN ('updated', 'skipped', 'error');

-- 2) Logs: collapse to the newest 5000 rows (and/or older than 30 days).
DELETE FROM xKsjwyR_gpu_logs
WHERE create_at < UNIX_TIMESTAMP() - 30 * 86400;
DELETE FROM xKsjwyR_gpu_logs
WHERE id < (SELECT id FROM (
  SELECT id FROM xKsjwyR_gpu_logs ORDER BY id DESC LIMIT 1 OFFSET 4999
) AS keep_rows);

-- 3) History: collapse repeated no_change rows to the newest one,
--    then keep only the newest 500 rows.
DELETE FROM xKsjwyR_gpu_sync_history
WHERE status = 'no_change'
  AND id < (SELECT id FROM (
    SELECT id FROM xKsjwyR_gpu_sync_history
    WHERE status = 'no_change' ORDER BY id DESC LIMIT 1
  ) AS last_nc);

DELETE FROM xKsjwyR_gpu_sync_history
WHERE id < (SELECT id FROM (
  SELECT id FROM xKsjwyR_gpu_sync_history ORDER BY id DESC LIMIT 1 OFFSET 499
) AS keep_rows);

-- 4) Reclaim disk space (plugin tables only).
OPTIMIZE TABLE xKsjwyR_gpu_queue;
OPTIMIZE TABLE xKsjwyR_gpu_logs;
OPTIMIZE TABLE xKsjwyR_gpu_sync_history;
```

## 4. Other large tables (not plugin data)

- `posts` / `postmeta` growth is mostly **Elementor + WooCommerce revisions**
  and Elementor meta. The plugin writes only `_gpu_*` product meta
  (about two rows per product) and no posts.
- To limit future revisions, add to `wp-config.php`:

  ```php
  define( 'WP_POST_REVISIONS', 10 );
  ```

- Old revisions can be deleted with a plugin or WP-CLI
  (`wp post delete $(wp post list --post_type=revision --format=ids) --force`).
  Do this after a backup, and never delete `product` posts or `_gpu_*` meta.
- `actionscheduler_*` belongs to WooCommerce/other plugins; use
  **WooCommerce → Status → Scheduled Actions** to clean old actions if needed.

## 5. Automatic maintenance (default behaviour)

- **Default mode:** `Automatic (Recommended)` (`maintenance_mode = auto`).
- **Frequency:** at most once per 24 hours. The timestamp is stored in the
  `gpu_last_cleanup` option. It is triggered by:
  - `admin_init` (any admin page load), and
  - the sync cron event (priority 20), and
  - the start of every sync (throttled), so a stuck WP-Cron still lets
    realtime/manual syncs prune old rows.
- **What is removed (automatic, soft pass):**
  - finished queue rows older than `queue_retention_days` (default 1 day)
    and beyond `queue_max_rows` (default 500),
  - log rows older than `log_retention_days` (default 30 days) and beyond
    `log_max_rows` (default 5000),
  - history rows older than `history_retention_days` (default 30 days),
    all but the newest `no_change` row, and beyond `history_max_rows`
    (default 500),
  - stale `pending`/`processing` queue rows **only when no sync is running**
    (the sync lock is checked; an active sync keeps them).
- **What is NOT removed automatically:** `OPTIMIZE TABLE` is not run in the
  automatic pass (it can be slow). Use the **Cleanup & Optimize** button or
  the SQL alternative for that. `posts`/`postmeta` are never touched.
- **Row caps (defaults):** queue 500 finished rows, logs 5000 rows,
  history 500 rows.
- **If WP-Cron is stuck:** the automatic pass still runs on admin page
  loads and at the start of every sync (realtime/manual), so tables stay
  small. You can also click **Cleanup & Optimize** manually, or run the
  SQL in section 3.
- **Manual mode:** set Maintenance Mode to `Manual only` to disable all
  automatic cleanup; only the button (and the SQL) will change data.
