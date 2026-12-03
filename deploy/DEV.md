# Dev instance for the BMS efficiency work

- Site: https://dev-bms.cm-ea.com (separate folder, database `bms_dev` and
  Apache site on server 6; production is checked unchanged after every job).
- Code: any push to a `dev/*` branch deploys it there. The efficiency work
  lives on `dev/bms-efficiency`. Only one dev site exists, so the last
  `dev/*` branch pushed is the one it runs.
- Cache: Valkey (Docker container `bms-dev-valkey`, 127.0.0.1:6380, 128 MB,
  memory only). Sessions and jobs stay in MySQL, as in production.
- Data: a copy of staging (itself a neutralised copy of production): client
  keys blanked, so dev cannot call any client's Odoo or Sage, and mail goes
  to the log. Refresh: push a tag `rebuild-dev-<date>`. For newer data,
  rebuild staging from production first (tag `rebuild-staging-<date>`).
- Logins: the same users and passwords as production at the time of the copy.
- No cron, no warm worker (`BMS_WARM_ENABLED=false`).

Production only changes through staging -> Promote, as before.
