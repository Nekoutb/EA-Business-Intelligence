# BMS efficiency changes (branch dev/bms-efficiency)

Every change has a switch. Switches are config defaults in
`laravel-app/config/bi.php` (or `config/warm.php`), set per site by
`deploy/server/bms-env.sh` (dev, staging) and `.github/workflows/deploy.yml`
(production). Never edit `.env` by hand on the server: the next deploy
rewrites it.

## 1. Server quick fixes

- MySQL buffer pool and binary logs: `deploy/MYSQL.md`, script
  `deploy/server/mysql-tune.sh` (prepared, not run).
- Failing pages in the warm job: `php artisan bms:warm --errors` lists every
  page that failed in the last 24 hours with its error.

## 2. Switching reports off

`BMS_SWITCHED_OFF_MODULES` (config `bi.switched_off_modules`): comma list of
module keys. A switched-off report leaves the menu, its pages answer "not
activated", and bms:warm, bms:prepare, bms:refresh-stale and the dashboard
skip it. Dev: `gl_quality`. Staging and production: empty.

To switch a report off on production, set the line in
`.github/workflows/deploy.yml`, e.g. `BMS_SWITCHED_OFF_MODULES=gl_quality,inventory`,
and promote. To switch it back on, empty the value.

Module keys of the background-computed reports (see `config/warm.php`):

| Report | Key |
|---|---|
| Dashboard | dashboard |
| Treasury | treasury |
| Revenue | revenue |
| Receivables | receivables |
| Payables | payables |
| Profit & loss | profit_loss |
| Profitability | profitability |
| Billing | billing |
| Operations | operations |
| Inventory / Reports | inventory / reports |
| Customer insights | customer_insights |
| Product revenue | product_revenue_tsd |
| Procurement / dashboard | procurement / procurement_dashboard |
| HR productivity | hr_productivity |
| Fixed assets | fixed_assets |
| Working capital | working_capital |
| P&L forecast | pl_forecast |
| Trial balance | trial_balance |
| GL quality | gl_quality |
| Balance sheet | balance_sheet |
| OHADA statements | income_statement |
| Cash-flow forecast | cashflow_forecast |

## 3. Clearing only the affected saved reports

`BMS_TARGETED_CACHE_CLEAR` (config `bi.targeted_cache_clear`, default on).

| Action | Before | Now |
|---|---|---|
| Budget upload / delete, product budget | every saved report of the client | nothing; Product revenue and Profitability carry a budget fingerprint in their saved key, so they recompute by themselves |
| Donation category / document (4 tax actions) | every saved report | the income-tax donations report only |
| Settings save | every saved report | only if a value really changed: tax header fields -> monthly tax return only; Odoo connection, data source, unit or monthly budget fields -> everything (as before); brand, name, logo -> nothing |

Undo: `BMS_TARGETED_CACHE_CLEAR=false`.

## 4. Reports read the warehouse instead of live Odoo

Two parts, each with its own switch.

1. **More columns in the warehouse** (`BMS_WAREHOUSE_EXT_COLUMNS`, default on):
   GL lines now also carry partner, company, label, document number, due
   date, amount still open, reconciled flag and line type; accounts carry
   company, reconcilable, type and deprecated. Older rows are re-read a slice
   per sync run until none is left, and open items (what is still owed) are
   re-checked on every run because Odoo does not always mark them changed.
   Undo: `BMS_WAREHOUSE_EXT_COLUMNS=false` (the columns stay, unused).
2. **Warehouse reader** (`BMS_WAREHOUSE_READS` = off / shadow / on, pages in
   `BMS_WAREHOUSE_READ_PAGES`). The report code is unchanged: each Odoo read
   it makes is answered from the warehouse when the warehouse holds exactly
   what is asked, otherwise from Odoo as before. Default page list, slowest
   first: billing, treasury, dashboard (YTD, MTD, month), payables, trial
   balance, balance sheet, OHADA, receivables.

**Proving the figures before switching on (production only, it needs the Odoo keys):**

```bash
php artisan bms:warehouse-check                    # all listed pages, all clients
php artisan bms:warehouse-check --page=billing     # one page
```

Each page is computed from Odoo as usual while every read is also answered
by the warehouse and compared. READY = every read answered locally with
Odoo's figures (to the cent). DIFFERS = the differences are listed and kept
in `storage/logs/warehouse-shadow.log`. Only pages that are READY on every
client go into `BMS_WAREHOUSE_READ_PAGES` with `BMS_WAREHOUSE_READS=on`.
Alternative: `BMS_WAREHOUSE_READS=shadow` for a few days, then
`php artisan bms:warehouse-check --log`.

Still read live (not in the warehouse yet): stock, purchases, HR, assets,
and Transatlantic's cargo / scan models used by billing's time-to-invoice
and operations. They need their own warehouse tables (next step).

On dev (no Odoo keys) a page that still needs Odoo shows an error instead of
figures, which shows exactly what is left. The new columns stay empty on dev
until a sync with Odoo keys has run, so dev covers the account / date / debit
/ credit reads (trial balance, balance sheet, P&L parts) but not the
partner-level ones (aging).

Undo: `BMS_WAREHOUSE_READS=off`.

## 5. Rebuilding pages after each sync

`BMS_WARM_MODE` (config `warm.mode`): `after_sync` (default) or `loop` (old).

- A warehouse sync that finds new data for a client queues that client's
  pages on the `warm` queue; `BMS_WARM_WORKERS` (default 2) workers rebuild
  them in parallel and stop when the queue is empty.
- The all-day `bms:warm` sweep now skips itself (the crontab line stays and
  does nothing). Every page is queued once a day at 00:20 Douala as well.
- Added to the rebuilt pages: tax dashboard, income tax, VAT invoice
  compliance, monthly tax return, investment analysis, business insights
  (revenue report, data inventory).
- A full refresh list no longer leaves a page on "Preparing": it is
  calculated in the request, and a page someone is waiting for takes the
  place of background work.
- bms:prepare and bms:refresh-saved are on this branch (and master and
  staging); production gets them with the next promotion. The prod branch
  was not touched.

Check: `php artisan bms:warm --queue --tenant=<slug>` then watch
`storage/logs/warm-queue.log` and `php artisan bms:warm --report`.
Undo: `BMS_WARM_MODE=loop`.

## 6. Cache, sessions and queue in Valkey

`CACHE_STORE=failover` (Valkey, file cache while Valkey is unreachable),
`SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`. On dev now. Production:
set `USE_VALKEY="true"` in `.github/workflows/deploy.yml` and promote (starts
a Valkey container on 127.0.0.1:6381, 1 GB).
Check on dev: the deploy log line "App cache check: store=failover read=ok".
Undo: dev, edit `deploy/server/bms-env.sh`; production, `USE_VALKEY="false"`.
Note: switching sessions logs everyone out once.

## 7. Sync frequency

Super-admin page **Admin > Data sync** (`/admin/settings/sync`): every 15
minutes, every hour (default) or once a day at a chosen time. Applies at
once, no deploy. Config default: `BMS_WAREHOUSE_SYNC_INTERVAL`.
Undo: choose "Every 15 minutes".
