# Magento 2 Salable Qty Fixer

Free Magento 2 module from M-Connect Media. It finds orders whose stock reservations do not add up, which is what makes Salable Quantity lower than the stock you really have, shows them in the admin, and allows you to add the same compensation reservations the core command line tool creates, without SSH.

- Product page: [mconnectmedia.com/magento-2-salable-qty-fixer.html](https://www.mconnectmedia.com/magento-2-salable-qty-fixer.html)
- Background and manual checks: [Magento salable quantity wrong: how to find and fix it](https://www.mconnectmedia.com/blog/magento-salable-quantity-wrong/)

## The problem

With Magento Inventory (MSI), placing an order does not lower the stock of the product. It writes a negative row to the `inventory_reservation` table. When the order ships, is canceled or is refunded, Magento writes the matching positive row. Salable Quantity is the stock quantity plus the sum of those rows, so for every finished order the rows should add up to zero.

Sometimes they don't. A PHP process dies halfway through an order, an ERP or import script changes orders outside the normal flow, an extension cancels orders the wrong way, or an order is placed twice by a customisation. The negative row stays. Salable Quantity stays too low for good, and a product can show as out of stock with units on the shelf.

Magento has a fix, but only on the command line: `bin/magento inventory:reservation:list-inconsistencies` and `bin/magento inventory:reservation:create-compensations`. Store owners and most admin users have no shell access, and the output is a bare list.

## What this module does

- Adds **Catalog > Inventory > Salable Qty Check**. "Run check now" calls the same core check as `inventory:reservation:list-inconsistencies` and saves the result.
- Lists each problem row: order number, order status, stock ID, SKU, the reservation sum the order should have (Expected), the sum it has (Found), the difference and the compensation that would fix it. Filter by open or complete orders (like the CLI `-i` and `-c` options), by row status and by SKU, 50 rows per page.
- **Create compensations** for the rows you select, after a confirm dialog. This is off by default and needs its own admin role resource. Before each row is saved, the module checks again that:
  - the last check finished less than 24 hours ago and did not stop at the time limit,
  - the reservations for that order, SKU and stock have not changed since the check,
  - the order has not changed since the check, for example shipped or canceled,
  - exactly one order has that order number.
  
  The reservation is written through Magento's own `AppendReservationsInterface` with the same `manual_compensation` metadata as `inventory:reservation:create-compensations`. If Magento drops it (stock not managed, or "Decrease Stock When Order is Placed" set to No), the page says so.
- Logs every compensation with the admin username in `mconnect_salable_qty_compensation` and shows the last 20 on the page. A daily cron job removes log rows older than 365 days.
- **Weekly check** every Sunday at 02:30 through Magento cron, with an email report when it finds rows.
- **CLI** `bin/magento mconnect:salable-qty:check` for large stores: same check, prints a table and saves the result for the admin page. It never writes reservations.
- On a store without Magento Inventory, it installs and compiles normally. The page shows a notice and nothing runs.

Errors and every compensation are written to `var/log/salable_qty_fixer.log`.

<!-- mcm-screenshots:start -->
## Video guide

[![Salable Qty Fixer for Magento 2 video guide](docs/guide-poster.jpg)](docs/guide.mp4)

Click the image to watch the video guide (MP4).

## Screenshots

![Salable Qty Fixer for Magento 2: Salable Qty Check in the Catalog menu](docs/admin-menu.png)
*Salable Qty Check in the Catalog menu* The check page sits under Catalog, Inventory, next to Products and Categories, so whoever looks after stock can find it.

![Salable Qty Fixer for Magento 2: The check page on a store without Magento Inventory](docs/check-page-no-msi.png)
*The check page on a store without Magento Inventory* On a store without Magento Inventory (MSI) the page says so and does nothing. With MSI it lists orders whose stock reservations do not add up, by SKU.

![Salable Qty Fixer for Magento 2: Weekly check, email report and compensations](docs/settings.png)
*Weekly check, email report and compensations* Choose batch size and time limit, run the check weekly by cron and email a report when problems are found. Fixing them with compensations stays off until you allow it.

![Salable Qty Fixer for Magento 2, step by step](docs/flow.gif)

<!-- mcm-screenshots:end -->

## What it does not do

- It never fixes anything on its own. Every compensation is a click by an admin user with the right role.
- It does not change source quantities and does not delete rows from `inventory_reservation`. It only adds compensation rows, exactly like the core CLI.
- It cannot fix reservations of a deleted order. The core CLI cannot either, because the order lookup fails.
- It only looks at reservations that belong to orders, the same as the core check.
- It does not tell you why a reservation was left behind. It tells you which order and SKU, so you can look for the cause.
- The check loads every row of `inventory_reservation` into memory, because that is how the core check works. On a store with a very large reservation table, run the CLI instead of the button.
- Nothing runs on storefront pages, checkout, GraphQL or REST. Nothing is sent to any outside server.

## Settings

Stores > Configuration > M-Connect Media > Salable Qty Fixer. All settings are global (default scope).

| Setting | Config path | Default |
|---|---|---|
| Enabled | `mconnect_salable_qty_fixer/general/enabled` | `1` |
| Orders per Batch | `mconnect_salable_qty_fixer/general/bunch_size` | `50` |
| Time Limit for Admin and Cron Checks (Seconds) | `mconnect_salable_qty_fixer/general/time_limit` | `600` (0 = no limit) |
| Weekly Check: Enabled | `mconnect_salable_qty_fixer/schedule/enabled` | `1` |
| Weekly Email Report: Enabled | `mconnect_salable_qty_fixer/report/enabled` | `1` (only sends when rows are found) |
| Send Report To | `mconnect_salable_qty_fixer/report/recipients` | empty, uses the General Contact email |
| Email Sender | `mconnect_salable_qty_fixer/report/sender` | `general` |
| Allow Creating Compensations | `mconnect_salable_qty_fixer/compensation/enabled` | `0` |
| Keep Log For (Days) | `mconnect_salable_qty_fixer/log/retention_days` | `365` |

Admin role resources: **Catalog > Inventory > Salable Qty Check** (see the page and run the check) and its child **Create Compensations**. The settings have their own resource under Stores > Configuration.

With Enabled set to No, no check runs, the cron jobs do nothing and no compensation can be created. A check that stops at the time limit is marked partial on the page and cannot be used for compensations.

## Requirements

| | |
|---|---|
| Magento | Open Source or Adobe Commerce 2.4.4 or later, with Magento Inventory (MSI) enabled for the check |
| Tested on | 2.4.8 (without MSI: notice only) and 2.4.9 (with MSI). The changes in 1.0.1: with the core Inventory classes on a test database, not yet in a full store |
| PHP | 7.4 or later (any version your Magento release supports) |
| Modules | `Magento_Backend`, `Magento_Catalog`, `Magento_Config`, `Magento_Email`, `Magento_Sales`, `Magento_Store`; for the check `Magento_InventoryReservationCli`, `Magento_InventoryReservations`, `Magento_InventorySales` |

Magento cron must run for the weekly check and the log cleanup.

## Install with Composer

```bash
composer config repositories.magento2-salable-qty-fixer vcs https://github.com/mcsventures/magento2-salable-qty-fixer
composer require mconnect/module-salable-qty-fixer:^1.0
bin/magento module:enable Mconnect_SalableQtyFixer
bin/magento setup:upgrade
bin/magento setup:di:compile        # production mode only
bin/magento cache:flush
```

## Install manually

Copy the repository contents to `app/code/Mconnect/SalableQtyFixer`, then run the same `bin/magento` commands as above.

## Check that it works

1. Confirm the module, its tables and the core command it builds on:

```bash
bin/magento module:status Mconnect_SalableQtyFixer
bin/magento module:status Magento_InventoryReservationCli
mysql -e "SHOW TABLES LIKE 'mconnect_salable_qty%'" your_database
```

2. Run the read-only check from the shell and compare it with the core output. Both should list the same orders and SKUs:

```bash
bin/magento mconnect:salable-qty:check
bin/magento inventory:reservation:list-inconsistencies
```

The module command exits with 0 when nothing is found, 2 when it finds rows and 1 on an unexpected error. It also exits with 0 when no check ran: the module is switched off, Magento Inventory is missing, or another check is still running, and when `--time-limit` stopped the check before it found a row. Read the output before you use the exit code in monitoring. The table on screen stops at 200 rows.

3. Open **Catalog > Inventory > Salable Qty Check** and click **Run check now**. The same rows appear in the grid.

4. To try a fix on a test store, place an order, then leave a stray reservation behind on purpose (replace the SKU and order numbers with real ones from that store):

```sql
INSERT INTO inventory_reservation (stock_id, sku, quantity, metadata)
VALUES (1, 'TEST-SKU', -1, '{"event_type":"order_placed","object_type":"order","object_id":"123","object_increment_id":"000000123"}');
```

Run the check, set Allow Creating Compensations to Yes, select the row and click **Create compensations for selected rows**. The row turns to Compensated, a `manual_compensation` row with quantity +1 appears in `inventory_reservation`, and Salable Quantity for the SKU in the product grid goes back up by 1. Never do this on a live store.

## Uninstall

```bash
bin/magento module:disable Mconnect_SalableQtyFixer
composer remove mconnect/module-salable-qty-fixer
bin/magento setup:upgrade
bin/magento cache:flush
```

Compensation reservations you created stay in `inventory_reservation`, which is correct: they belong to Magento's stock data. If the `mconnect_salable_qty_issue` and `mconnect_salable_qty_compensation` tables are still there and you do not need the log, drop them.

## Need help with your store?

This module is free under the MIT license and comes without warranty. Report problems in [GitHub issues](https://github.com/mcsventures/magento2-salable-qty-fixer/issues).

Stock that drifts usually has a cause: an ERP sync, an import or an extension that handles orders. If you want our team to find it, see our [Magento code audit](https://www.mconnectmedia.com/magento-code-audit) or [Magento support plans](https://www.mconnectmedia.com/magento-support-services), or [contact us](https://www.mconnectmedia.com/contact). Need the check wired into your ERP or a custom report? Our [Magento module development](https://www.mconnectmedia.com/magento-module-development) team can build it.

## More free extensions from M-Connect Media

- Payflow Guard: [GitHub](https://github.com/mcsventures/magento2-payflow-guard), [product page](https://www.mconnectmedia.com/magento-2-payflow-guard.html)
- Low Stock Digest: [GitHub](https://github.com/mcsventures/magento2-low-stock-digest), [product page](https://www.mconnectmedia.com/magento-2-low-stock-digest.html)
- Pending Order Cancel: [GitHub](https://github.com/mcsventures/magento2-pending-order-cancel), [product page](https://www.mconnectmedia.com/magento-2-pending-order-cancel.html)
- Cron Watchdog: [GitHub](https://github.com/mcsventures/magento2-cron-watchdog), [product page](https://www.mconnectmedia.com/magento-2-cron-watchdog.html)
- Store Health Check: [GitHub](https://github.com/mcsventures/magento2-store-health-check), [product page](https://www.mconnectmedia.com/magento-2-store-health-check.html)
- Log & DB Cleaner: [GitHub](https://github.com/mcsventures/magento2-log-db-cleaner), [product page](https://www.mconnectmedia.com/magento-2-log-db-cleaner.html)

- Promo Mass Actions: [GitHub](https://github.com/mcsventures/magento2-promo-mass-actions) | [Product page](https://www.mconnectmedia.com/magento-2-promo-mass-actions.html)

All our Magento 2 extensions: [https://www.mconnectmedia.com/magento-2-extensions.html](https://www.mconnectmedia.com/magento-2-extensions.html)

## License

MIT. See [LICENSE](LICENSE).
