# Administration, Pricing and Re-weighting (WP4)

*Author: Adriany — Sprint 2*

## 1. Scope

This section covers the administrator's area of Relay and the business rules behind it:

| Area | What the administrator (or the system) can do |
|---|---|
| Staff management | Validate or reject staff sign-ups, list all staff, deactivate and reactivate accounts |
| Pricing | Change the base fee, the rate per km and the rate per kg used to price new orders |
| Re-weighting → RTO (WP4) | The courier weighs the parcel; a heavier parcel puts the order on hold until the client pays the difference |
| Indicators | Operational dashboard and Finance page computed from the database |
| CSV | Export any entity for a date range; import users, staff, couriers, vehicles and orders in bulk |
| Activity history | Every administrative action is recorded and the latest ones are shown on the Profile page |

The pages follow the Sprint 2 Figma: *Staff management*, *Operational dashboard* (with the Import / Export CSV pop-up), *Finance* (with the pricing form) and *Profile*.

## 2. Architecture

The admin area uses the same three tiers as the rest of the system. Each request goes through the same layers, and each layer has one job:

```
admin-*.html + js/admin.js            presentation: forms, tables, charts (fetch through RelayAPI)
        │  JSON {"data": …} / {"error": …}
api/*.php                             routing only: method, role, input → service → HTTP code
        │
app/services/*Service.php             business rules: validation, calculations, state changes
        │
app/dal/*DAO.php                      SQL only, PDO prepared statements, transactions
        │
MySQL / MariaDB (01_schema.sql + 04_admin.sql)
```

| Feature | Endpoint | Service | DAO |
|---|---|---|---|
| Pricing | `api/settings.php` | `PricingService` | `SettingsDAO` |
| Staff management | `api/staff-validation.php` | `StaffValidationService` | `StaffValidationDAO` |
| Re-weighting (WP4) | `api/reweigh.php` | `ReweightService` | `ReweightDAO` |
| Indicators | `api/admin-stats.php` | `StatsService` | `StatsDAO` |
| CSV | `api/csv.php` | `CsvService` | `CsvDAO` |
| Activity history | `api/admin-activity.php` | `AdminActivityService` | `AdminActivityDAO` |

All admin DAOs extend `AdminDAO`. This base class holds the two things they share:

- **The database connection.** It is obtained from the shared `core/Database.php`, and only this class knows how.
- **`logActivity()`.** It writes one line in `admin_activity`. Every DAO calls it *inside the same transaction* as the change, so the history can never miss an action.

The pages also work without the API, using the sample data of Sprint 1. `js/admin.js` checks whether `RelayAPI` is loaded and chooses between the two sources, which allowed the admin area to be developed and tested before the shared core files existed.

## 3. Data model

The admin area reuses the tables of `01_schema.sql` and adds one table of its own in `database/seed/04_admin.sql`:

| Table | Use in the admin area |
|---|---|
| `users` | Staff accounts: `role = 'staff'`, `status` = `pending` → `active` / `rejected`, `active` ⇄ `inactive`, with `validated_at`, `validated_by` and `status_since` |
| `settings` | One row (`CHECK id = 1`) with `fee_base`, `rate_km`, `rate_kg`, `updated_at`, `updated_by` |
| `orders` | Each order keeps a copy of the rates and its `price_total`. WP4 stores `actual_weight_kg`, `reweighed_at`, `rto_reason`, `rto_amount_due` and `rto_outcome` |
| `payments` | The extra charge of WP4 is a payment with `type = 'rto_fee'` |
| `alerts`, `alert_recipients` | The client is told about a hold with an `order_rto` alert |
| **`admin_activity`** (new) | `admin_id`, `action`, `target_user_id`, `target_name`, `details`, `created_at` |

Decisions on `admin_activity`:

- **Allowed values:** `action` is checked against a fixed list (`staff_validated`, `staff_rejected`, `staff_deactivated`, `staff_reactivated`, `pricing_updated`, `profile_updated`, `csv_imported`, `csv_exported`). A `CHECK` constraint enforces the list, so an invalid value is refused even when the server is not in strict SQL mode.
- **History survives deletions:** both foreign keys to `users` are `ON DELETE SET NULL`, and `target_name` keeps the name as it was.
- **Indexes:** `(created_at)` and `(action, created_at)` cover the two queries that use the table, the latest actions and the validations of the month.
- **Re-runnable seed:** the seed looks people up by name, so it doesn't depend on ids. It can be run more than once without duplicating rows. The dates of the "today" and "yesterday" lines are relative to the day it runs, so the Profile page matches the Figma on the day of the demo.

## 4. Features

### 4.1 Staff management

Staff create their own account. The account stays *pending* until an administrator decides (project forum, 13/10). The full list of staff, with deactivation and reactivation, was added after the Sprint 1 feedback.

| Action | From | To | History |
|---|---|---|---|
| validate | `pending` | `active` | `staff_validated` |
| reject | `pending` | `rejected` | `staff_rejected` |
| deactivate | `active` | `inactive` (shown as *Deactivated*) | `staff_deactivated` |
| reactivate | `inactive` | `active` | `staff_reactivated` |

How it works:

- **The status rules are in the service.** `StaffValidationService` holds the table above as data and refuses any other change with a clear message, for example *"Can't validate this account: it is already active."*
- **Two admins can't change the same account at once.** The DAO changes the status with `UPDATE … WHERE id = ? AND role = 'staff' AND status = :from` and checks that exactly one row changed. If another administrator changed the account meanwhile, nothing is written and the user is told.
- **The change and its history line are one transaction.** Validating or rejecting also records `validated_at` and `validated_by`.
- **Lists and KPIs:**
  - pending requests are shown oldest first;
  - "All staff" is alphabetical, 10 per page, filtered by status (`LIMIT` / `OFFSET` with a separate `COUNT`);
  - the KPIs are counted with one `SUM(status = …)` query;
  - "Validations this month" is counted from `admin_activity`, so people deactivated later still count.

### 4.2 Pricing

```
Price = Fee_base + Distance_km × Rate_km + Chargeable_kg × Rate_kg
Chargeable_kg = MAX(actual weight, volume m³ × 200)
```

**`PricingService::quote()` is the only place where a price is calculated.** New orders, CSV imports and WP4 all call it. It returns every part of the price and rounds only the total, once. With the default rates, the example of the specification (15 km, 3 kg, 0.02 m³) gives 2.50 + 6.00 + MAX(3, 4) × 0.30 = **€9.70**.

The administrator changes the rates on the Finance page (`PUT api/settings.php`):

- **Each rate is checked twice.** In the browser (`validation.js`) and again by `PricingService::validateRates()`: it is required, must be a number (a decimal comma is accepted), must be greater than 0 and has an upper limit (1000 / 100 / 100), so a typo can't make orders cost thousands. Errors come back as HTTP 422 with one message per field.
- **Saving and logging are one transaction.** The rates are saved and a `pricing_updated` line is written; the page then shows *"Last changed by … on …"*, with the name taken from `users`.
- **Existing orders keep their price.** Each order stores the rates it was priced with, so a change only affects new orders. The example line under the form shows the effect of the new rates before they are saved.

### 4.3 Re-weighting → Return to Origin (WP4)

While an order is *Initiated* or *In Progress*, the assigned courier weighs the parcel on the order page.

1. **The weight is within the declared one.** It is stored and the delivery goes on.
2. **The parcel is heavier.** `ReweightService` recalculates the price with the **rates stored in the order** and the measured weight:

   ```
   amount_due = (new price − price paid) + distance_km × rate_km
   ```

   The second term pays for the trip back. Example: declared 4.5 kg, measured 8 kg, 15 km, volume 0.03 m³ → new price €10.90 − paid €10.30 = €0.60, plus 15 × €0.40 = €6.00, so **€6.60**.

   In a single transaction (`ReweightDAO::saveRto`):

   - the order goes to `rto_hold`, with the reason and the amount due;
   - a `payments` row is created with `type = 'rto_fee'` and `status = 'pending'`;
   - an `order_rto` alert is sent to the client.

   Every `UPDATE` checks the current status (`WHERE status IN ('initiated','in_progress') AND reweighed_at IS NULL`), so a parcel can't be weighed twice.
3. **After the client pays,** `ReweightService::release()` lets the order leave the hold. The client (or an administrator) chooses `deliver` or `return`, stored in `rto_outcome`. Release is refused while the `rto_fee` payment has not succeeded.

The weight card on the courier's page (`js/reweigh.js`) always shows the order as the server has it, also after a reload:

- not checked;
- weight confirmed;
- on hold, with the price lines;
- paid;
- released.

The access rules:

| Action | Who may do it |
|---|---|
| Weigh the parcel | The courier assigned to the order |
| Release the order | The order's client, or an administrator |
| See the weight check | The courier, the client, staff and administrators |

### 4.4 Indicators

`StatsService` decides which dates each period covers and what it is compared with. `StatsDAO` does the counting with `GROUP BY` and conditional `SUM`s in SQL, so no list of orders is loaded into PHP.

- **Operational dashboard** (last 7 days, last 30 days, this year):
  - users per role and status, with new accounts this week;
  - approved vehicles, those with a document expiring within 30 days, and vehicles per type (`LEFT JOIN` so every type appears);
  - orders today compared with yesterday;
  - active routes, and how many carry more than one order;
  - percentages of completed and cancelled orders compared with the previous period;
  - deliveries per day, per week or per month;
  - orders by status;
  - top 3 couriers of the month with their on-time percentage (`closed_at <= estimated_delivery_at`).
- **Finance** (this month, last 3 months, this year):
  - revenue from successful payments compared with the previous period;
  - average order price and number of paid orders;
  - orders awaiting payment;
  - RTO fees and the orders that went to RTO;
  - revenue per month;
  - revenue by component (base fee, distance, weight and RTO fees), computed with the rates stored in each order.

Periods are half-open intervals `[from, to)` built from the first day of the month or year. The service can receive a fixed "today", which was used to test month and year boundaries such as January and the 31st.

### 4.5 CSV import and export

**Export** (`GET api/csv.php`):

- returns the rows of one entity created in a date range;
- the browser writes the `.csv` file, with a UTF-8 BOM so Excel shows accents;
- passwords are never read;
- every export is recorded in the history.

**Import** (`POST api/csv.php`): the browser reads the file (`,` or `;` separator, quoted cells) and sends its rows. `CsvService` then:

1. **Checks the columns** against the template and refuses the file if one is missing.
2. **Reads what the checks need from the database once for the whole file**: existing emails, NIFs and license plates, couriers and clients by email, and vehicle type limits.
3. **Checks every row and collects the errors**, for example *"Row 4 — max weight 950 kg is above the Van limit (800 kg)"*. Repeats inside the same file are caught too.
4. **Inserts all valid rows in one transaction** together with the `csv_imported` history line. If any insert fails, the whole import is rolled back.

What each import creates:

| Entity | Created as |
|---|---|
| Users, couriers | Active accounts; passwords stored with `password_hash()` |
| Staff | Active and validated by the administrator who imported them |
| Vehicles | `pending`, so staff still check the insurance and inspection documents |
| Orders | `pending` (not paid), priced with `PricingService` at the current rates |

A file may have at most 1000 rows (2 MB in the browser).

### 4.6 Activity history

`GET api/admin-activity.php` returns the latest lines of `admin_activity`, with the administrator's name from `users`. The Profile page shows the last four in the format of the Figma (*Today, 10:24*, *Yesterday, 17:02*, *29/09/2026*), with one badge per type of action.

## 5. API summary

All endpoints answer JSON: `{"data": …}` on success and `{"error": "message"}` on failure.

| Endpoint | Methods | Role | Codes |
|---|---|---|---|
| `api/settings.php` | GET, PUT | GET: signed in · PUT: admin | 200, 401, 403, 405, 422 |
| `api/staff-validation.php` | GET (`status`, `page`), POST (`id`, `action`) | admin | 200, 401, 403, 404, 405, 422 |
| `api/reweigh.php` | GET (`order_id`), POST (`submit` / `release`) | courier, client, staff, admin (per action) | 200, 401, 403, 404, 405, 422 |
| `api/admin-stats.php` | GET (`view`, `period`) | admin | 200, 401, 403, 405, 422 |
| `api/csv.php` | GET (export), POST (import) | admin | 200, 401, 403, 405, 422 |
| `api/admin-activity.php` | GET (`limit`) | admin | 200, 401, 403, 405 |

## 6. Security and data integrity

- **SQL:**
  - every value is passed through PDO prepared statements;
  - the few dynamic SQL parts (the `IN (…)` lists and the date format) are built from fixed values, never from the request.
- **Access:**
  - every endpoint checks the role first;
  - WP4 also checks ownership: the assigned courier, or the order's client.
- **Validation:** every rule checked in the browser is checked again on the server.
- **Database constraints** guard the data as a last line: `CHECK` (single settings row, allowed actions) and foreign keys with `ON DELETE SET NULL`.
- **Consistency:** changes that touch more than one table run in one transaction:
  - rates and history line;
  - status and history line;
  - order hold, payment and alert;
  - all imported rows and their history line.
- **Concurrency:** status changes include the expected current status in the `WHERE` clause and check the number of affected rows.
- **Output:** everything written into the page goes through `escapeHtml()`.
- **Passwords:** imported passwords are hashed and passwords are never exported.

## 7. Testing

Testing used XAMPP (PHP 8.2, MariaDB 10.4) with `01_schema.sql` and `04_admin.sql`:

- **Seed:** `04_admin.sql` runs twice on top of the schema without errors or duplicate rows, and the constraints refuse invalid values.
- **API:** every endpoint was called with valid and invalid input, checking both the answer and the rows left in the database. The cases covered:
  - wrong role or not signed in;
  - unknown ids;
  - invalid numbers and dates;
  - the wrong status (validating twice, releasing before payment);
  - duplicates in CSV files.
- **Business rules:** the specification's examples give the expected values (€9.70 for a quote, €6.60 for the WP4 example).
- **Indicators:** a generator created about 1 400 orders over 18 months with payments, RTO cases, vehicles and routes. The values returned by `StatsService` were compared with independent SQL queries.
- **Transactions:** a DAO that fails on the second insert showed that a CSV import leaves nothing behind.
- **Browser:** the pages were driven with Playwright and Chrome in both modes (with the API and with the sample data), checking the values shown, the error messages and the console.

## 8. Integration and limitations

- **Shared core:** the admin area uses `core/Database.php`, `core/Response.php`, `core/Auth.php` and `js/api.js` from the shared core. Each one is used in a single place: the connection in `AdminDAO`, the API calls in one helper of `admin.js`. Adapting to the final version of these files is therefore a small, local change.
- **WP4 depends on other areas to complete the flow:**
  - the client pays the `rto_fee` through `PaymentService` (WP1);
  - the client chooses *deliver* or *return* on their order page;
  - the courier page shows the weight card and closes a returned order as `returned`.
- **Sign-in:** deactivated and rejected staff must be refused at sign-in by the authentication module.
- **Distance of imported orders:** it uses the road distance from `GeoService` when available, and otherwise the straight-line (haversine) distance.
- **Small numbers early in the month:** "this month" indicators are low at the start of a month. The period selector offers the last 3 months and the year for a fuller picture.
