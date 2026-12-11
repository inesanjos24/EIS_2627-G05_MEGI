# Relay – Courier Management System

Group project for **Enterprise Information Systems** (FEUP, 2026/2027), Group 05, M.EGI.

Relay is a web system to manage parcel deliveries: clients register products and create orders, couriers deliver them with their vehicles, staff validate couriers and vehicles, and the admin manages staff, prices and the main numbers of the business.

This is **Sprint 2**: the frontend of Sprint 1 now works with a **PHP backend and a MySQL (MariaDB) database**, in three layers:

- **Presentation** – the pages (`public_html/*.html`, `css/`, `js/`). The JavaScript calls the API with `fetch` (`js/api.js`).
- **Business logic (BLL)** – the REST endpoints (`public_html/api/*.php`) and the rules of the system (`app/services/`).
- **Data access (DAL)** – the only place with SQL (`app/dal/`, `app/core/Database.php`), always with PDO prepared statements.

## How to run (XAMPP)

1. Install **XAMPP** (Apache + MariaDB, PHP 8) and start **Apache** and **MySQL**.
2. Clone the repository (NetBeans: Team → Git → Clone, or GitHub Desktop).
3. Make `http://localhost/ReLay/` open the `ReLay/public_html` folder: in `C:\xampp\apache\conf\extra\httpd-xampp.conf` add an `Alias /ReLay` to that folder (with `AllowOverride All` and `Require all granted`) and restart Apache.
4. Copy `public_html/app/config/config.example.php` to `config.php` (same folder) and fill in the database and the MockGateway keys. `config.php` is not in Git.
5. In **phpMyAdmin**, import in this order (select the `relay` database before each seed):
   `database/01_schema.sql`, then `seed/01_users.sql`, `seed/02_courier.sql`, `seed/03_client.sql`, `seed/04_admin.sql` and `seed/05_courier_routes.sql`.
   The seeds can be imported again to go back to the demo data. Or import only `database/relay.sql`, which has the schema and all the seeds in one file.
6. Open `http://localhost/ReLay/`. To check the setup, open `http://localhost/ReLay/api/health.php`.

The maps (OpenStreetMap), the road routes (OSRM) and the payments (MockGateway) need internet.

## Test accounts

All accounts use the password **Relay2026** (stored only as a bcrypt hash). The login page has a shortcut for each one.

- Client: ana.ferreira@mail.pt
- Courier: joao.silva@mail.pt
- Staff: marta.costa@relay.pt
- Admin: rui.almeida@relay.pt

## Who did what

- **Raul** – public pages, login and register, staff pages, WP3 dispatch, alerts and profiles (`api/auth.php`, `api/approvals.php`, `api/dispatch.php`, `api/alerts.php`, `api/profile.php`)

- **Beatriz** – client pages, track order, WP1 payments and location requests (`api/orders.php`, `api/products.php`, `api/payments.php`, `api/tracking.php`, `api/location-requests.php`)

- **Inês** – courier pages, WP2 route pooling, deliveries and e-POD (`api/vehicles.php`, `api/available-orders.php`, `api/routes.php`, `api/deliveries.php`, `api/delivery-attempts.php`) and the common base (`js/api.js`, `app/core/`)

- **Adriany** – admin pages and WP4 re-weighting (`api/staff-validation.php`, `api/admin-stats.php`, `api/settings.php`, `api/csv.php`, `api/reweigh.php`)

## Main features

- **WP1** – Order payment with MockGateway; an order only reaches the couriers after it is paid.
- **WP2** – Route pooling: the courier accepts one order or consolidates several into one route. The total weight and volume must fit the vehicle type (checked again on the server, in one transaction). Stops in delivery order and a multi-stop map (OSRM).
- **WP3** – Automatic dispatch: the nearest available courier gets a proposal with a time limit; his last e-POD is his location.
- **WP4** – Re-weighting: a heavier parcel puts the order on hold (Return to Origin) until the client pays the difference.
- Proof of delivery (e-POD) with a canvas signature or a photo, GPS and date; at most 2 failed attempts per order.
- Location requests: the client asks where the order is, the courier gets a notice and shares his GPS position, and the client's map updates.
- Vehicles and courier documents validated by staff, with alerts for expired or expiring certificates (3 days).
- Admin dashboard with KPIs, prices and CSV import/export.
- Validation in JavaScript and again in PHP (HTTP 422 with the wrong fields).

## Folders

- `database/` – `01_schema.sql` (tables) and `seed/` (demo data)
- `public_html/api/` – REST endpoints (JSON answers: `data` or `error` with `fields`)
- `public_html/app/` – `core/`, `services/` (BLL), `dal/` (DAL), `models/` and `config/`; closed to the browser by `.htaccess`
- `public_html/js/` – one script per area (`api.js`, `validation.js`, `map.js`, `vehicles.js`, `available-orders.js`, `active-order.js`, …)
- `public_html/uploads/` – files sent by the users (not in Git)

## Conceptual model

`relay_class_diagram_v5.png` – UML class diagram used as the conceptual (ER) model.