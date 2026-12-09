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
