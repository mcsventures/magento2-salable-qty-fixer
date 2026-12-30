# Changelog

## 1.0.1 - 2027-01-01
- Orders placed, shipped or canceled while a check runs are no longer reported as wrong, and neither are open orders the core check skipped.
- An order that changed after the check is refused when you create compensations.
- Two admins who submit the same rows at the same time create one compensation per row, not two.
- A check that stops at the time limit before it finds a row now says so. The button and the command said "No reservation problems found".

## 1.0.0 - 2026-12-28
- First release.
- Admin page Catalog > Inventory > Salable Qty Check that runs the core Magento Inventory reservation check (the same one as `bin/magento inventory:reservation:list-inconsistencies`) and lists order, order status, stock ID, SKU, expected reservations, reservations found, difference and the compensation to add.
- Filters for open or complete orders, row status and SKU, 50 rows per page.
- Create compensations for selected rows (off by default, own admin role resource, confirm dialog). Each row is checked again before saving: the reservations for that order, SKU and stock must not have changed since the check, the check must be under 24 hours old and complete, and the order must exist once. The reservation uses the same `manual_compensation` metadata as `inventory:reservation:create-compensations`.
- Compensation log with admin username in `mconnect_salable_qty_compensation`, shown on the page, purged after 365 days (configurable).
- CLI `bin/magento mconnect:salable-qty:check` with `--bunch-size` and `--time-limit`. Read-only.
- Weekly cron check (Sunday 02:30) and an email report when it finds rows.
- Lock against overlapping checks, time limit for admin and cron checks (600 seconds by default), at most 5,000 rows saved per check.
- Installs and compiles on stores without Magento Inventory (MSI); the page then shows a notice and nothing runs.
- Logs to `var/log/salable_qty_fixer.log`.
