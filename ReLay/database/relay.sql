-- Relay - complete database script (schema + sample data), for the Sprint 2 delivery.
-- Made by joining, in this order: 01_schema.sql, seed/01_users.sql, seed/02_courier.sql, seed/03_client.sql, seed/04_admin.sql, seed/05_courier_routes.sql.
-- Every test account has the password Relay2026.


-- 01_schema.sql

-- Relay - database schema (Sprint 2)
-- Tables, keys and reference data. Sample data goes in database/seed/.
-- Running it again drops the tables and starts over.

CREATE DATABASE IF NOT EXISTS relay
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE relay;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS dispatch_proposals;
DROP TABLE IF EXISTS alert_recipients;
DROP TABLE IF EXISTS alerts;
DROP TABLE IF EXISTS alert_types;
DROP TABLE IF EXISTS location_requests;
DROP TABLE IF EXISTS proofs_of_delivery;
DROP TABLE IF EXISTS pod_types;
DROP TABLE IF EXISTS delivery_attempts;
DROP TABLE IF EXISTS route_orders;
DROP TABLE IF EXISTS routes;
DROP TABLE IF EXISTS route_statuses;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS order_products;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS order_statuses;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS product_categories;
DROP TABLE IF EXISTS vehicle_documents;
DROP TABLE IF EXISTS vehicles;
DROP TABLE IF EXISTS vehicle_statuses;
DROP TABLE IF EXISTS vehicle_types;
DROP TABLE IF EXISTS settings;
DROP TABLE IF EXISTS courier_documents;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS account_statuses;
DROP TABLE IF EXISTS roles;

SET FOREIGN_KEY_CHECKS = 1;


-- Users

CREATE TABLE roles (
  code   VARCHAR(20) NOT NULL,
  label  VARCHAR(40) NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

CREATE TABLE account_statuses (
  code   VARCHAR(20) NOT NULL,
  label  VARCHAR(40) NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

CREATE TABLE users (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  role            VARCHAR(20)  NOT NULL,
  status          VARCHAR(20)  NOT NULL DEFAULT 'pending',
  name            VARCHAR(100) NOT NULL,
  username        VARCHAR(40)  NOT NULL,
  email           VARCHAR(120) NOT NULL,
  phone           VARCHAR(20)  NULL,
  nif             CHAR(9)      NOT NULL,            -- digits only, no spaces
  password_hash   VARCHAR(255) NOT NULL,
  photo_file      VARCHAR(255) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  terms_accepted_at DATETIME   NULL,
  validated_at    DATETIME     NULL,
  validated_by    INT UNSIGNED NULL,
  status_since    DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_nif (nif),
  KEY ix_users_role_status (role, status),
  CONSTRAINT fk_users_role   FOREIGN KEY (role)   REFERENCES roles (code),
  CONSTRAINT fk_users_status FOREIGN KEY (status) REFERENCES account_statuses (code),
  CONSTRAINT fk_users_validated_by FOREIGN KEY (validated_by) REFERENCES users (id),
  CONSTRAINT ck_users_nif   CHECK (nif REGEXP '^[0-9]{9}$'),
  CONSTRAINT ck_users_email CHECK (email LIKE '%_@_%._%')
) ENGINE=InnoDB;

-- Courier ID document (citizen card or passport) and driving licence.
-- One row per upload: a new one stays pending until staff approves it,
-- and until then the last approved one is still the valid one.
CREATE TABLE courier_documents (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  courier_id    INT UNSIGNED NOT NULL,
  doc_type      VARCHAR(20)  NOT NULL,
  doc_number    VARCHAR(30)  NOT NULL,
  expiry_date   DATE         NOT NULL,
  doc_file      VARCHAR(255) NOT NULL,
  status        VARCHAR(10)  NOT NULL DEFAULT 'pending',
  submitted_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_at   DATETIME     NULL,
  reviewed_by   INT UNSIGNED NULL,
  review_note   VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_courier_documents_courier (courier_id, doc_type, status),
  KEY ix_courier_documents_status (status),
  CONSTRAINT fk_courier_documents_courier  FOREIGN KEY (courier_id)  REFERENCES users (id),
  CONSTRAINT fk_courier_documents_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id),
  CONSTRAINT ck_courier_documents_type   CHECK (doc_type IN ('citizen_card', 'passport', 'driving_licence')),
  CONSTRAINT ck_courier_documents_status CHECK (status IN ('pending', 'approved', 'rejected')),
  CONSTRAINT ck_courier_documents_review CHECK (status = 'pending' OR reviewed_at IS NOT NULL)
) ENGINE=InnoDB;


-- Pricing rates (a single row, edited by the admin)

CREATE TABLE settings (
  id          TINYINT UNSIGNED NOT NULL DEFAULT 1,
  fee_base    DECIMAL(8,2) NOT NULL,
  rate_km     DECIMAL(8,2) NOT NULL,
  rate_kg     DECIMAL(8,2) NOT NULL,
  updated_at  DATETIME     NULL,
  updated_by  INT UNSIGNED NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id),
  CONSTRAINT ck_settings_one_row CHECK (id = 1),
  CONSTRAINT ck_settings_rates   CHECK (fee_base > 0 AND rate_km > 0 AND rate_kg > 0)
) ENGINE=InnoDB;


-- Vehicles

CREATE TABLE vehicle_types (
  id               TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name             VARCHAR(20)  NOT NULL,
  limit_weight_kg  DECIMAL(8,2) NOT NULL,
  limit_vol_m3     DECIMAL(8,3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vehicle_types_name (name),
  CONSTRAINT ck_vehicle_types_limits CHECK (limit_weight_kg > 0 AND limit_vol_m3 > 0)
) ENGINE=InnoDB;

CREATE TABLE vehicle_statuses (
  code   VARCHAR(20) NOT NULL,
  label  VARCHAR(40) NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

CREATE TABLE vehicles (
  id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  courier_id              INT UNSIGNED NOT NULL,
  vehicle_type_id         TINYINT UNSIGNED NOT NULL,
  status                  VARCHAR(20)  NOT NULL DEFAULT 'pending',
  license_plate           VARCHAR(12)  NOT NULL,
  model                   VARCHAR(60)  NOT NULL,
  max_weight_kg           DECIMAL(8,2) NOT NULL,
  max_vol_m3              DECIMAL(8,3) NOT NULL,
  -- certificates in force; new uploads wait in vehicle_documents
  insurance_expiry_date   DATE         NOT NULL,
  insurance_doc           VARCHAR(255) NULL,
  inspection_expiry_date  DATE         NOT NULL,
  inspection_doc          VARCHAR(255) NULL,
  is_active               TINYINT(1)   NOT NULL DEFAULT 0,  -- the vehicle the courier is using now
  created_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_at             DATETIME     NULL,
  reviewed_by             INT UNSIGNED NULL,
  review_note             VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vehicles_plate (license_plate),
  KEY ix_vehicles_courier (courier_id, is_active),
  KEY ix_vehicles_status (status),
  KEY ix_vehicles_expiry (status, insurance_expiry_date, inspection_expiry_date),
  CONSTRAINT fk_vehicles_courier  FOREIGN KEY (courier_id)      REFERENCES users (id),
  CONSTRAINT fk_vehicles_type     FOREIGN KEY (vehicle_type_id) REFERENCES vehicle_types (id),
  CONSTRAINT fk_vehicles_status   FOREIGN KEY (status)          REFERENCES vehicle_statuses (code),
  CONSTRAINT fk_vehicles_reviewer FOREIGN KEY (reviewed_by)     REFERENCES users (id),
  CONSTRAINT ck_vehicles_capacity CHECK (max_weight_kg > 0 AND max_vol_m3 > 0),
  CONSTRAINT ck_vehicles_active   CHECK (is_active IN (0, 1))
) ENGINE=InnoDB;

-- Every insurance / inspection certificate uploaded, including the ones sent
-- with a new vehicle. A new one stays pending until staff validates it; only
-- then are its date and file copied to vehicles (and a blocked vehicle is
-- approved again).
CREATE TABLE vehicle_documents (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  vehicle_id    INT UNSIGNED NOT NULL,
  doc_type      VARCHAR(20)  NOT NULL,
  expiry_date   DATE         NOT NULL,
  doc_file      VARCHAR(255) NOT NULL,
  status        VARCHAR(10)  NOT NULL DEFAULT 'pending',
  submitted_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_at   DATETIME     NULL,
  reviewed_by   INT UNSIGNED NULL,
  review_note   VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY ix_vehicle_documents_vehicle (vehicle_id, doc_type, status),
  KEY ix_vehicle_documents_status (status),
  CONSTRAINT fk_vehicle_documents_vehicle  FOREIGN KEY (vehicle_id)  REFERENCES vehicles (id),
  CONSTRAINT fk_vehicle_documents_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id),
  CONSTRAINT ck_vehicle_documents_type   CHECK (doc_type IN ('insurance', 'inspection')),
  CONSTRAINT ck_vehicle_documents_status CHECK (status IN ('pending', 'approved', 'rejected')),
  CONSTRAINT ck_vehicle_documents_review CHECK (status = 'pending' OR reviewed_at IS NOT NULL)
) ENGINE=InnoDB;


-- Products

CREATE TABLE product_categories (
  id    TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name  VARCHAR(40) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_product_categories_name (name)
) ENGINE=InnoDB;

CREATE TABLE products (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id    INT UNSIGNED NOT NULL,
  category_id  TINYINT UNSIGNED NOT NULL,
  ref          VARCHAR(10)  NOT NULL,
  description  VARCHAR(120) NOT NULL,
  weight_kg    DECIMAL(8,3) NOT NULL,
  volume_m3    DECIMAL(8,4) NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at   DATETIME     NULL,                   -- soft delete, so old orders keep the product
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_client_ref (client_id, ref),
  CONSTRAINT fk_products_client   FOREIGN KEY (client_id)   REFERENCES users (id),
  CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES product_categories (id),
  CONSTRAINT ck_products_size CHECK (weight_kg > 0 AND volume_m3 > 0)
) ENGINE=InnoDB;


-- Orders

CREATE TABLE order_statuses (
  code        VARCHAR(20) NOT NULL,
  label       VARCHAR(40) NOT NULL,
  sort_order  TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

CREATE TABLE orders (
  id                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id              INT UNSIGNED NOT NULL,
  status                 VARCHAR(20)  NOT NULL DEFAULT 'pending',
  origin_name            VARCHAR(120) NULL,
  origin_lat             DECIMAL(9,6) NOT NULL,
  origin_lng             DECIMAL(9,6) NOT NULL,
  dest_name              VARCHAR(120) NULL,
  dest_lat               DECIMAL(9,6) NOT NULL,
  dest_lng               DECIMAL(9,6) NOT NULL,
  distance_km            DECIMAL(8,2) NOT NULL,
  declared_weight_kg     DECIMAL(10,3) NOT NULL,
  volume_m3              DECIMAL(10,4) NOT NULL,
  -- the rates are copied from settings so old orders keep their price
  chargeable_weight_kg   DECIMAL(10,3) NOT NULL,
  fee_base               DECIMAL(8,2)  NOT NULL,
  rate_km                DECIMAL(8,2)  NOT NULL,
  rate_kg                DECIMAL(8,2)  NOT NULL,
  price_total            DECIMAL(10,2) NOT NULL,
  paid_at                DATETIME     NULL,         -- "paid" is this column, not a status
  courier_id             INT UNSIGNED NULL,
  vehicle_id             INT UNSIGNED NULL,
  assigned_at            DATETIME     NULL,
  started_at             DATETIME     NULL, 
  actual_weight_kg       DECIMAL(10,3) NULL,
  reweighed_at           DATETIME     NULL,
  rto_reason             VARCHAR(255) NULL,
  rto_amount_due         DECIMAL(10,2) NULL,
  rto_outcome            VARCHAR(10)  NULL,
  created_at             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  estimated_delivery_at  DATETIME     NULL,
  updated_at             DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  closed_at              DATETIME     NULL,
  PRIMARY KEY (id),
  KEY ix_orders_client (client_id, created_at),
  KEY ix_orders_status_paid (status, paid_at),
  KEY ix_orders_courier (courier_id, status),
  CONSTRAINT fk_orders_client  FOREIGN KEY (client_id)  REFERENCES users (id),
  CONSTRAINT fk_orders_status  FOREIGN KEY (status)     REFERENCES order_statuses (code),
  CONSTRAINT fk_orders_courier FOREIGN KEY (courier_id) REFERENCES users (id),
  CONSTRAINT fk_orders_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
  CONSTRAINT ck_orders_gps CHECK (
    origin_lat BETWEEN -90 AND 90 AND origin_lng BETWEEN -180 AND 180 AND
    dest_lat   BETWEEN -90 AND 90 AND dest_lng   BETWEEN -180 AND 180),
  CONSTRAINT ck_orders_cargo CHECK (
    distance_km >= 0 AND declared_weight_kg > 0 AND volume_m3 > 0 AND
    chargeable_weight_kg >= declared_weight_kg AND price_total > 0),
  CONSTRAINT ck_orders_actual_weight CHECK (actual_weight_kg IS NULL OR actual_weight_kg > 0),
  CONSTRAINT ck_orders_rto_outcome CHECK (rto_outcome IS NULL OR rto_outcome IN ('deliver', 'return')),
  -- an order can only leave 'pending' after it is paid (WP1)
  CONSTRAINT ck_orders_paid CHECK (status IN ('pending', 'cancelled') OR paid_at IS NOT NULL),
  CONSTRAINT ck_orders_courier CHECK (status IN ('pending', 'cancelled') OR courier_id IS NOT NULL)
) ENGINE=InnoDB AUTO_INCREMENT=1001;

CREATE TABLE order_products (
  order_id    INT UNSIGNED NOT NULL,
  product_id  INT UNSIGNED NOT NULL,
  quantity    SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (order_id, product_id),
  KEY ix_order_products_product (product_id),
  CONSTRAINT fk_order_products_order   FOREIGN KEY (order_id)   REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_order_products_product FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT ck_order_products_qty CHECK (quantity > 0)
) ENGINE=InnoDB;


-- Payments (WP1). 'rto_fee' is the extra amount after a re-weighting (WP4).

CREATE TABLE payments (
  id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  order_id            INT UNSIGNED  NOT NULL,
  type                VARCHAR(10)   NOT NULL DEFAULT 'order',
  status              VARCHAR(10)   NOT NULL DEFAULT 'pending',
  amount              DECIMAL(10,2) NOT NULL,
  currency            CHAR(3)       NOT NULL DEFAULT 'EUR',
  gateway_payment_id  VARCHAR(100)  NULL,
  payment_url         VARCHAR(500)  NULL,
  created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at             DATETIME      NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payments_gateway_id (gateway_payment_id),
  KEY ix_payments_order (order_id, type, status),
  KEY ix_payments_paid_at (status, paid_at),
  CONSTRAINT fk_payments_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT ck_payments_type   CHECK (type IN ('order', 'rto_fee')),
  CONSTRAINT ck_payments_status CHECK (status IN ('pending', 'succeeded', 'failed', 'cancelled')),
  CONSTRAINT ck_payments_amount CHECK (amount > 0),
  CONSTRAINT ck_payments_paid   CHECK (status <> 'succeeded' OR paid_at IS NOT NULL)
) ENGINE=InnoDB;


-- Routes (WP2)

CREATE TABLE route_statuses (
  code   VARCHAR(20) NOT NULL,
  label  VARCHAR(40) NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

CREATE TABLE routes (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  courier_id       INT UNSIGNED NOT NULL,
  vehicle_id       INT UNSIGNED NOT NULL,
  status           VARCHAR(20)  NOT NULL DEFAULT 'planned',
  total_weight_kg  DECIMAL(10,3) NOT NULL,
  total_vol_m3     DECIMAL(10,4) NOT NULL,
  distance_km      DECIMAL(8,2) NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at       DATETIME     NULL,
  completed_at     DATETIME     NULL,
  PRIMARY KEY (id),
  KEY ix_routes_courier (courier_id, status),
  CONSTRAINT fk_routes_courier FOREIGN KEY (courier_id) REFERENCES users (id),
  CONSTRAINT fk_routes_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
  CONSTRAINT fk_routes_status  FOREIGN KEY (status)     REFERENCES route_statuses (code),
  CONSTRAINT ck_routes_totals CHECK (total_weight_kg >= 0 AND total_vol_m3 >= 0)
) ENGINE=InnoDB;

-- A separate table (not orders.route_id) because after a failed
-- first attempt the same order can go into a second route.
CREATE TABLE route_orders (
  route_id     INT UNSIGNED NOT NULL,
  order_id     INT UNSIGNED NOT NULL,
  stop_number  TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (route_id, order_id),
  UNIQUE KEY uq_route_orders_stop (route_id, stop_number),
  KEY ix_route_orders_order (order_id),
  CONSTRAINT fk_route_orders_route FOREIGN KEY (route_id) REFERENCES routes (id) ON DELETE CASCADE,
  CONSTRAINT fk_route_orders_order FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT ck_route_orders_stop CHECK (stop_number > 0)
) ENGINE=InnoDB;


-- Delivery

-- Failed attempts only; the order is cancelled at the 2nd.
CREATE TABLE delivery_attempts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id        INT UNSIGNED NOT NULL,
  route_id        INT UNSIGNED NULL,
  courier_id      INT UNSIGNED NOT NULL,
  attempt_number  TINYINT UNSIGNED NOT NULL,
  reason          VARCHAR(20)  NOT NULL,
  attempted_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_delivery_attempts_number (order_id, attempt_number),
  CONSTRAINT fk_delivery_attempts_order   FOREIGN KEY (order_id)   REFERENCES orders (id),
  CONSTRAINT fk_delivery_attempts_route   FOREIGN KEY (route_id)   REFERENCES routes (id),
  CONSTRAINT fk_delivery_attempts_courier FOREIGN KEY (courier_id) REFERENCES users (id),
  CONSTRAINT ck_delivery_attempts_number CHECK (attempt_number IN (1, 2)),
  CONSTRAINT ck_delivery_attempts_reason CHECK (reason IN ('client_not_home', 'wrong_address', 'refused_by_client'))
) ENGINE=InnoDB;

CREATE TABLE pod_types (
  code   VARCHAR(20) NOT NULL,
  label  VARCHAR(40) NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

-- The latest e-POD of a courier is his location for dispatch (WP3).
CREATE TABLE proofs_of_delivery (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id        INT UNSIGNED NOT NULL,
  courier_id      INT UNSIGNED NOT NULL,
  pod_type        VARCHAR(20)  NOT NULL,
  signature_file  VARCHAR(255) NULL,
  photo_file      VARCHAR(255) NULL,
  latitude        DECIMAL(9,6) NOT NULL,
  longitude       DECIMAL(9,6) NOT NULL,
  submitted_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_proofs_of_delivery_order (order_id),
  KEY ix_proofs_of_delivery_last (courier_id, submitted_at),
  CONSTRAINT fk_pod_order   FOREIGN KEY (order_id)   REFERENCES orders (id),
  CONSTRAINT fk_pod_courier FOREIGN KEY (courier_id) REFERENCES users (id),
  CONSTRAINT fk_pod_type    FOREIGN KEY (pod_type)   REFERENCES pod_types (code),
  CONSTRAINT ck_pod_file CHECK (signature_file IS NOT NULL OR photo_file IS NOT NULL),
  CONSTRAINT ck_pod_gps  CHECK (latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB;


-- Location requests (Track order). answered_at is NULL until the courier replies.

CREATE TABLE location_requests (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id      INT UNSIGNED NOT NULL,
  requested_by  INT UNSIGNED NOT NULL,
  requested_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  courier_lat   DECIMAL(9,6) NULL,
  courier_lng   DECIMAL(9,6) NULL,
  place         VARCHAR(120) NULL,
  answered_at   DATETIME     NULL,
  PRIMARY KEY (id),
  KEY ix_location_requests_order (order_id, requested_at),
  CONSTRAINT fk_location_requests_order FOREIGN KEY (order_id)     REFERENCES orders (id),
  CONSTRAINT fk_location_requests_user  FOREIGN KEY (requested_by) REFERENCES users (id),
  CONSTRAINT ck_location_requests_answer CHECK (
    answered_at IS NULL OR (courier_lat IS NOT NULL AND courier_lng IS NOT NULL))
) ENGINE=InnoDB;


-- Alerts

CREATE TABLE alert_types (
  code   VARCHAR(30) NOT NULL,
  label  VARCHAR(60) NOT NULL,
  PRIMARY KEY (code)
) ENGINE=InnoDB;

-- An alert comes from a vehicle or from an order, never both.
CREATE TABLE alerts (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  alert_type  VARCHAR(30)  NOT NULL,
  vehicle_id  INT UNSIGNED NULL,
  order_id    INT UNSIGNED NULL,
  message     VARCHAR(255) NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_alerts_vehicle (vehicle_id),
  KEY ix_alerts_order (order_id),
  CONSTRAINT fk_alerts_type    FOREIGN KEY (alert_type) REFERENCES alert_types (code),
  CONSTRAINT fk_alerts_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles (id),
  CONSTRAINT fk_alerts_order   FOREIGN KEY (order_id)   REFERENCES orders (id),
  CONSTRAINT ck_alerts_source CHECK ((vehicle_id IS NULL) <> (order_id IS NULL))
) ENGINE=InnoDB;

CREATE TABLE alert_recipients (
  alert_id  INT UNSIGNED NOT NULL,
  user_id   INT UNSIGNED NOT NULL,
  is_read   TINYINT(1)   NOT NULL DEFAULT 0,
  read_at   DATETIME     NULL,
  PRIMARY KEY (alert_id, user_id),
  KEY ix_alert_recipients_user (user_id, is_read),
  CONSTRAINT fk_alert_recipients_alert FOREIGN KEY (alert_id) REFERENCES alerts (id) ON DELETE CASCADE,
  CONSTRAINT fk_alert_recipients_user  FOREIGN KEY (user_id)  REFERENCES users (id),
  CONSTRAINT ck_alert_recipients_read CHECK (is_read IN (0, 1) AND (is_read = 0 OR read_at IS NOT NULL))
) ENGINE=InnoDB;


-- Dispatch (WP3): one row per offer; a courier never gets the same order twice.

CREATE TABLE dispatch_proposals (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id      INT UNSIGNED NOT NULL,
  courier_id    INT UNSIGNED NOT NULL,
  status        VARCHAR(10)  NOT NULL DEFAULT 'pending',
  distance_km   DECIMAL(8,2) NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME     NOT NULL,
  responded_at  DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dispatch_proposals_once (order_id, courier_id),
  KEY ix_dispatch_proposals_courier (courier_id, status),
  CONSTRAINT fk_dispatch_proposals_order   FOREIGN KEY (order_id)   REFERENCES orders (id),
  CONSTRAINT fk_dispatch_proposals_courier FOREIGN KEY (courier_id) REFERENCES users (id),
  CONSTRAINT ck_dispatch_proposals_status CHECK (status IN ('pending', 'accepted', 'declined', 'expired')),
  CONSTRAINT ck_dispatch_proposals_window CHECK (expires_at > created_at)
) ENGINE=InnoDB;


-- Reference data

INSERT INTO roles (code, label) VALUES
  ('client',  'Client'),
  ('courier', 'Courier'),
  ('staff',   'Staff'),
  ('admin',   'Administrator');

INSERT INTO account_statuses (code, label) VALUES
  ('pending',  'Pending validation'),
  ('active',   'Active'),
  ('inactive', 'Non-active'),
  ('rejected', 'Rejected');

INSERT INTO settings (id, fee_base, rate_km, rate_kg) VALUES
  (1, 2.50, 0.40, 0.30);

INSERT INTO vehicle_types (name, limit_weight_kg, limit_vol_m3) VALUES
  ('Bike',    15.00,  0.050),
  ('Moto',    30.00,  0.100),
  ('Van',    800.00,  6.000),
  ('Truck', 3500.00, 20.000);

INSERT INTO vehicle_statuses (code, label) VALUES
  ('pending',     'Waiting for staff'),
  ('approved',    'Approved'),
  ('rejected',    'Rejected'),
  ('disapproved', 'Disapproved'),
  ('blocked',     'Blocked (document expired)');   -- set when the insurance or inspection expires;
                                                    -- back to approved when staff validates a new one

INSERT INTO product_categories (name) VALUES
  ('Documents'),
  ('Electronics'),
  ('Footwear'),
  ('Clothing'),
  ('Home & decor'),
  ('Food (non-perishable)'),
  ('Furniture'),
  ('Other');

INSERT INTO order_statuses (code, label, sort_order) VALUES
  ('pending',     'Pending',               1),
  ('initiated',   'Initiated',             2),
  ('in_progress', 'In progress',           3),
  ('rto_hold',    'On hold (RTO)',         4),
  ('completed',   'Completed',             5),
  ('returned',    'Returned to origin',    6),
  ('cancelled',   'Cancelled',             7);

INSERT INTO route_statuses (code, label) VALUES
  ('planned',     'Planned'),
  ('in_progress', 'In progress'),
  ('completed',   'Completed'),
  ('cancelled',   'Cancelled');

INSERT INTO pod_types (code, label) VALUES
  ('signature', 'Signature'),
  ('photo',     'Photo');

INSERT INTO alert_types (code, label) VALUES
  ('insurance_expiring',  'Insurance expiring'),
  ('insurance_expired',   'Insurance expired'),
  ('inspection_expiring', 'Inspection expiring'),
  ('inspection_expired',  'Inspection expired'),
  ('certificate_submitted', 'New certificate to validate'),
  ('delivery_failed',     'Delivery attempt failed'),
  ('order_rto',           'Order on hold (RTO)'),
  ('order_accepted',      'Order accepted by a courier');


-- seed/01_users.sql


-- Every account has the test password:   Relay2026
-- (stored only as a password_hash() bcrypt hash, never in plain text)
--
--   admin     rui.almeida@relay.pt
--   staff     marta.costa@relay.pt      (also paulo.sousa, ana.marques, hugo.ferreira)
--   client    ana.ferreira@mail.pt      (also ana.martins, luis.rocha)
--   courier   joao.silva@mail.pt        (also carla.nunes, rui.costa, marta.lopes)
USE relay;
SET NAMES utf8mb4;


INSERT INTO users (role, status, name, username, email, phone, nif, password_hash,
                   created_at, terms_accepted_at, validated_at, status_since)
SELECT u.role, u.status, u.name, u.username, u.email, u.phone, u.nif,
       '$2y$10$AXCtyv1u0unpuaTAsC6oFuU2Zv3FtyDNgbx2nMFbWqn/8QREdh0sW',   -- Relay2026
       u.created_at, u.created_at, u.validated_at, COALESCE(u.status_since, u.validated_at, u.created_at)
  FROM (
          SELECT 'admin' AS role, 'active' AS status, 'Rui Almeida' AS name, 'rui.almeida' AS username,
                 'rui.almeida@relay.pt' AS email, '+351 911 000 222' AS phone, '213456789' AS nif,
                 CAST('2026-09-01 09:00:00' AS DATETIME) AS created_at,
                 CAST('2026-09-01 09:00:00' AS DATETIME) AS validated_at,
                 CAST(NULL AS DATETIME) AS status_since
    -- staff
    UNION ALL SELECT 'staff', 'active', 'Marta Costa', 'marta.costa', 'marta.costa@relay.pt', '+351 913 222 111', '198765432',
                 '2026-09-28 18:10:00', '2026-09-29 16:40:00', NULL
    UNION ALL SELECT 'staff', 'active', 'Paulo Sousa', 'paulo.sousa', 'paulo.sousa@relay.pt', '+351 916 789 014', '278901234',
                 CURDATE() - INTERVAL 1 DAY + INTERVAL '15:20' HOUR_MINUTE, CURDATE() + INTERVAL '10:24' HOUR_MINUTE, NULL
    UNION ALL SELECT 'staff', 'active', 'Ana Marques', 'ana.marques', 'ana.marques@relay.pt', '+351 912 345 670', '234567890',
                 '2026-01-07 11:00:00', '2026-01-08 09:30:00', NULL
    UNION ALL SELECT 'staff', 'active', 'Hugo Ferreira', 'hugo.ferreira', 'hugo.ferreira@relay.pt', '+351 914 567 892', '256789012',
                 '2026-06-29 14:00:00', '2026-06-30 10:15:00', NULL
    UNION ALL SELECT 'staff', 'inactive', 'Tiago Ramos', 'tiago.ramos', 'tiago.ramos@relay.pt', '+351 918 901 236', '201234567',
                 '2026-05-01 16:00:00', '2026-05-02 09:00:00', '2026-11-20 12:00:00'
    UNION ALL SELECT 'staff', 'pending', 'Joana Reis', 'joana.reis', 'joana.reis@relay.pt', '+351 913 222 110', '223344556',
                 '2026-09-29 10:05:00', NULL, NULL
    UNION ALL SELECT 'staff', 'pending', 'Bruno Dias', 'bruno.dias', 'bruno.dias@relay.pt', '+351 926 444 555', '234455667',
                 '2026-10-01 15:30:00', NULL, NULL
    UNION ALL SELECT 'staff', 'pending', 'Sofia Mendes', 'sofia.mendes', 'sofia.mendes@relay.pt', '+351 917 888 999', '245566778',
                 '2026-10-03 09:45:00', NULL, NULL
    UNION ALL SELECT 'staff', 'rejected', 'Ivo Pires', 'ivo.pires', 'ivo.pires@mail.pt', '+351 915 321 654', '256677889',
                 CURDATE() - INTERVAL 2 DAY + INTERVAL '11:00' HOUR_MINUTE,
                 CURDATE() - INTERVAL 1 DAY + INTERVAL '17:02' HOUR_MINUTE, NULL
    -- clients (active right away)
    UNION ALL SELECT 'client', 'active', 'Ana Ferreira', 'ana.ferreira', 'ana.ferreira@mail.pt', '+351 912 111 222', '245678123',
                 '2026-03-05 09:00:00', NULL, NULL
    UNION ALL SELECT 'client', 'active', 'Ana Martins', 'ana.martins', 'ana.martins@mail.pt', '+351 912 000 111', '245000111',
                 '2026-03-12 18:20:00', NULL, NULL
    UNION ALL SELECT 'client', 'active', 'Luís Rocha', 'luis.rocha', 'luis.rocha@mail.pt', '+351 913 000 222', '236000222',
                 '2026-11-18 12:40:00', NULL, NULL
    -- couriers (validated by staff)
    UNION ALL SELECT 'courier', 'active', 'João Silva', 'joao.silva', 'joao.silva@mail.pt', '+351 914 000 333', '227000333',
                 '2026-02-02 10:00:00', '2026-02-03 11:20:00', NULL
    UNION ALL SELECT 'courier', 'active', 'Carla Nunes', 'carla.nunes', 'carla.nunes@mail.pt', '+351 915 000 666', '219000666',
                 '2026-04-10 17:30:00', '2026-04-11 09:10:00', NULL
    UNION ALL SELECT 'courier', 'active', 'Rui Costa', 'rui.costa', 'rui.costa@mail.pt', '+351 916 000 555', '209000555',
                 '2026-07-01 08:50:00', '2026-07-02 14:00:00', NULL
    UNION ALL SELECT 'courier', 'active', 'Marta Lopes', 'marta.lopes', 'marta.lopes@mail.pt', '+351 915 000 444', '218000444',
                 '2026-04-21 19:15:00', '2026-04-22 10:30:00', NULL
    UNION ALL SELECT 'courier', 'inactive', 'Nuno Matias', 'nuno.matias', 'nuno.matias@mail.pt', '+351 917 000 777', '267000777',
                 '2026-05-14 13:00:00', '2026-05-15 09:40:00', '2026-11-28 18:00:00'
    -- couriers waiting for staff (oldest request first: Tiago, Pedro, Sara)
    UNION ALL SELECT 'courier', 'pending', 'Tiago Rocha', 'tiago.rocha', 'tiago.rocha@email.pt', '+351 917 444 555', '256111222',
                 CURDATE() - INTERVAL 12 DAY + INTERVAL '09:12' HOUR_MINUTE, NULL, NULL
    UNION ALL SELECT 'courier', 'pending', 'Pedro Lima', 'pedro.lima', 'pedro.lima@email.pt', '+351 914 111 222', '231456789',
                 CURDATE() - INTERVAL 3 DAY + INTERVAL '18:40' HOUR_MINUTE, NULL, NULL
    UNION ALL SELECT 'courier', 'pending', 'Sara Matos', 'sara.matos', 'sara.matos@email.pt', '+351 936 222 333', '209876543',
                 CURDATE() - INTERVAL 2 DAY + INTERVAL '11:05' HOUR_MINUTE, NULL, NULL
       ) AS u
ON DUPLICATE KEY UPDATE
   role = VALUES(role), status = VALUES(status), name = VALUES(name), username = VALUES(username),
   phone = VALUES(phone), nif = VALUES(nif), password_hash = VALUES(password_hash),
   created_at = VALUES(created_at), terms_accepted_at = VALUES(terms_accepted_at),
   validated_at = VALUES(validated_at), status_since = VALUES(status_since);

-- Who validated each account (staff: the admin; couriers: a staff member)
UPDATE users u
  JOIN (
          SELECT 'marta.costa@relay.pt' AS email, 'Rui Almeida' AS validator
    UNION ALL SELECT 'paulo.sousa@relay.pt',   'Rui Almeida'
    UNION ALL SELECT 'ana.marques@relay.pt',   'Rui Almeida'
    UNION ALL SELECT 'hugo.ferreira@relay.pt', 'Rui Almeida'
    UNION ALL SELECT 'tiago.ramos@relay.pt',   'Rui Almeida'
    UNION ALL SELECT 'ivo.pires@mail.pt',      'Rui Almeida'
    UNION ALL SELECT 'joao.silva@mail.pt',     'Ana Marques'
    UNION ALL SELECT 'carla.nunes@mail.pt',    'Ana Marques'
    UNION ALL SELECT 'rui.costa@mail.pt',      'Hugo Ferreira'
    UNION ALL SELECT 'marta.lopes@mail.pt',    'Ana Marques'
    UNION ALL SELECT 'nuno.matias@mail.pt',    'Ana Marques'
       ) AS x ON x.email = u.email
  JOIN users v ON v.name = x.validator AND v.role IN ('admin', 'staff')
   SET u.validated_by = v.id;

UPDATE users SET validated_by = NULL
 WHERE status = 'pending' AND email IN ('joana.reis@relay.pt', 'bruno.dias@relay.pt', 'sofia.mendes@relay.pt',
                                        'tiago.rocha@email.pt', 'pedro.lima@email.pt', 'sara.matos@email.pt');

DELETE d FROM courier_documents d
  JOIN users u ON u.id = d.courier_id
 WHERE d.doc_file = 'docs/sample-certificate.pdf'
   AND u.email IN ('joao.silva@mail.pt', 'carla.nunes@mail.pt', 'rui.costa@mail.pt', 'marta.lopes@mail.pt',
                   'nuno.matias@mail.pt', 'tiago.rocha@email.pt', 'pedro.lima@email.pt', 'sara.matos@email.pt');

INSERT INTO courier_documents (courier_id, doc_type, doc_number, expiry_date, doc_file, status,
                               submitted_at, reviewed_at, reviewed_by, review_note)
SELECT c.id, d.doc_type, d.doc_number, d.expiry_date, 'docs/sample-certificate.pdf', d.status,
       d.submitted_at,
       IF(d.status = 'pending', NULL, COALESCE(c.validated_at, d.submitted_at)),
       IF(d.status = 'pending', NULL, c.validated_by),
       NULL
  FROM (
          SELECT 'joao.silva@mail.pt' AS email, 'citizen_card' AS doc_type, '12345678 9 ZZ1' AS doc_number,
                 CURDATE() + INTERVAL 3 YEAR AS expiry_date, 'approved' AS status,
                 CAST('2026-02-02 10:00:00' AS DATETIME) AS submitted_at
    UNION ALL SELECT 'joao.silva@mail.pt',  'driving_licence', 'P-1234567 8', CURDATE() + INTERVAL 6 YEAR, 'approved', '2026-02-02 10:00:00'
    UNION ALL SELECT 'carla.nunes@mail.pt', 'passport',        'CB123456',    CURDATE() + INTERVAL 4 YEAR, 'approved', '2026-04-10 17:30:00'
    UNION ALL SELECT 'carla.nunes@mail.pt', 'driving_licence', 'P-2345678 1', CURDATE() + INTERVAL 8 YEAR, 'approved', '2026-04-10 17:30:00'
    UNION ALL SELECT 'rui.costa@mail.pt',   'citizen_card',    '23456789 0 ZY2', CURDATE() + INTERVAL 2 YEAR, 'approved', '2026-07-01 08:50:00'
    UNION ALL SELECT 'rui.costa@mail.pt',   'driving_licence', 'P-3456789 2', CURDATE() + INTERVAL 5 YEAR, 'approved', '2026-07-01 08:50:00'
    UNION ALL SELECT 'marta.lopes@mail.pt', 'citizen_card',    '34567890 1 ZX3', CURDATE() + INTERVAL 7 YEAR, 'approved', '2026-04-21 19:15:00'
    -- Marta Lopes: the licence in force ends in 20 days; she already sent the renewed one
    UNION ALL SELECT 'marta.lopes@mail.pt', 'driving_licence', 'P-4567890 3', CURDATE() + INTERVAL 20 DAY, 'approved', '2026-04-21 19:15:00'
    UNION ALL SELECT 'marta.lopes@mail.pt', 'driving_licence', 'P-4567890 4', CURDATE() + INTERVAL 10 YEAR, 'pending',
                 CURDATE() + INTERVAL '08:15' HOUR_MINUTE
    UNION ALL SELECT 'nuno.matias@mail.pt', 'citizen_card',    '45678901 2 ZW4', CURDATE() + INTERVAL 3 YEAR, 'approved', '2026-05-14 13:00:00'
    UNION ALL SELECT 'nuno.matias@mail.pt', 'driving_licence', 'P-5678901 5', CURDATE() + INTERVAL 4 YEAR, 'approved', '2026-05-14 13:00:00'
    -- pending accounts
    UNION ALL SELECT 'tiago.rocha@email.pt', 'citizen_card',    '56789012 3 ZV5', CURDATE() + INTERVAL 5 YEAR, 'pending',
                 CURDATE() - INTERVAL 12 DAY + INTERVAL '09:12' HOUR_MINUTE
    -- expired two days ago: staff can't approve Tiago until he sends a new one
    UNION ALL SELECT 'tiago.rocha@email.pt', 'driving_licence', 'P-6789012 6', CURDATE() - INTERVAL 2 DAY, 'pending',
                 CURDATE() - INTERVAL 12 DAY + INTERVAL '09:12' HOUR_MINUTE
    UNION ALL SELECT 'pedro.lima@email.pt',  'citizen_card',    '67890123 4 ZU6', CURDATE() + INTERVAL 2 YEAR, 'pending',
                 CURDATE() - INTERVAL 3 DAY + INTERVAL '18:40' HOUR_MINUTE
    UNION ALL SELECT 'pedro.lima@email.pt',  'driving_licence', 'P-7890123 7', CURDATE() + INTERVAL 6 YEAR, 'pending',
                 CURDATE() - INTERVAL 3 DAY + INTERVAL '18:40' HOUR_MINUTE
    UNION ALL SELECT 'sara.matos@email.pt',  'passport',        'CD654321',    CURDATE() + INTERVAL 3 YEAR, 'pending',
                 CURDATE() - INTERVAL 2 DAY + INTERVAL '11:05' HOUR_MINUTE
    UNION ALL SELECT 'sara.matos@email.pt',  'driving_licence', 'P-8901234 8', CURDATE() + INTERVAL 9 YEAR, 'pending',
                 CURDATE() - INTERVAL 2 DAY + INTERVAL '11:05' HOUR_MINUTE
       ) AS d
  JOIN users c ON c.email = d.email AND c.role = 'courier';


-- seed/02_courier.sql

-- Relay - courier sample data (Sprint 2, Inês)
-- Run after 01_schema.sql (and 01_users.sql), before 03_client.sql.
-- Can be run again: nothing is duplicated, and the expiry dates are
-- refreshed so the demo always shows an expired and an expiring document.
--
-- Courier João Silva (password: Relay2026) with the vehicles of the Figma:
--   AA-12-BC  Van   blocked   (insurance expired 9 days ago)
--   45-ZZ-11  Moto  approved  (active vehicle, inspection expires in 3 days)
--   BK-0007   Bike  pending   (waiting for Staff to check the certificates)

USE relay;
SET NAMES utf8mb4;

-- 1. The courier
INSERT INTO users (role, status, name, username, email, phone, nif, password_hash,
                   created_at, terms_accepted_at, validated_at, status_since)
VALUES ('courier', 'active', 'João Silva', 'joao.silva', 'joao.silva@email.pt', '+351 912 345 678',
        '219876543', '$2y$10$oWvX8Oc2uEjKVFrKLdScBu6P6B9JeTdnYVbUiaZzqjU1Tl305JyA2',
        '2026-09-12 10:00:00', '2026-09-12 10:00:00', '2026-09-12 15:30:00', '2026-09-12 15:30:00')
ON DUPLICATE KEY UPDATE status = 'active';

SET @joao := (SELECT id FROM users WHERE username = 'joao.silva');

-- 2. His documents (citizen card and driving licence), approved by Staff
INSERT INTO courier_documents (courier_id, doc_type, doc_number, expiry_date, doc_file,
                               status, submitted_at, reviewed_at)
SELECT @joao, d.doc_type, d.doc_number, d.expiry_date, 'docs/sample-certificate.pdf',
       'approved', '2026-09-12 10:00:00', '2026-09-12 15:30:00'
  FROM (
          SELECT 'citizen_card' AS doc_type, '12345678 9 ZZ1' AS doc_number, DATE '2031-06-20' AS expiry_date
    UNION ALL SELECT 'driving_licence', 'P-1234567 8', DATE '2036-09-14'
       ) AS d
 WHERE NOT EXISTS (SELECT 1 FROM courier_documents cd
                    WHERE cd.courier_id = @joao AND cd.doc_type = d.doc_type);

-- 3. His vehicles (the limits are the ones of the vehicle type)
INSERT INTO vehicles (courier_id, vehicle_type_id, status, license_plate, model,
                      max_weight_kg, max_vol_m3,
                      insurance_expiry_date, insurance_doc, inspection_expiry_date, inspection_doc,
                      is_active, created_at, reviewed_at)
SELECT @joao, t.id, v.status, v.plate, v.model, t.limit_weight_kg, t.limit_vol_m3,
       v.insurance, v.insurance_doc, v.inspection, v.inspection_doc,
       v.is_active, v.created_at, v.reviewed_at
  FROM (
          SELECT 'Van' AS type_name, 'blocked' AS status, 'AA-12-BC' AS plate, 'Renault Kangoo' AS model,
                 CURDATE() - INTERVAL 9 DAY AS insurance, 'docs/sample-certificate.pdf' AS insurance_doc,
                 DATE '2027-07-04' AS inspection, 'docs/sample-certificate.pdf' AS inspection_doc,
                 0 AS is_active,
                 CAST('2026-09-12 10:05:00' AS DATETIME) AS created_at,
                 CAST('2026-09-12 15:35:00' AS DATETIME) AS reviewed_at
    UNION ALL SELECT 'Moto', 'approved', '45-ZZ-11', 'Honda PCX 125',
                 DATE '2027-05-15', 'docs/sample-certificate.pdf',
                 CURDATE() + INTERVAL 3 DAY, 'docs/sample-certificate.pdf',
                 1, '2026-09-12 10:10:00', '2026-09-12 15:35:00'
    UNION ALL SELECT 'Bike', 'pending', 'BK-0007', 'Trek FX 2',
                 DATE '2027-08-31', NULL,
                 DATE '2027-08-31', NULL,
                 0, CURDATE() - INTERVAL 1 DAY, NULL
       ) AS v
  JOIN vehicle_types t ON t.name = v.type_name
ON DUPLICATE KEY UPDATE
   status                 = VALUES(status),
   insurance_expiry_date  = VALUES(insurance_expiry_date),
   inspection_expiry_date = VALUES(inspection_expiry_date),
   is_active              = VALUES(is_active);

-- 4. The certificates of the Bike, waiting for Staff
INSERT INTO vehicle_documents (vehicle_id, doc_type, expiry_date, doc_file, status, submitted_at)
SELECT v.id, d.doc_type, DATE '2027-08-31', 'docs/sample-certificate.pdf', 'pending', v.created_at
  FROM vehicles v
  JOIN (SELECT 'insurance' AS doc_type UNION ALL SELECT 'inspection') AS d
 WHERE v.license_plate = 'BK-0007'
   AND NOT EXISTS (SELECT 1 FROM vehicle_documents vd
                    WHERE vd.vehicle_id = v.id AND vd.doc_type = d.doc_type);


-- seed/03_client.sql

-- Relay - client sample data (Sprint 2)
-- Run after 01_schema.sql, 01_users.sql and 02_courier.sql. Can be run again.
-- Orders whose courier is not in users yet are skipped.

USE relay;
SET NAMES utf8mb4;

-- Products
INSERT INTO products (client_id, category_id, ref, description, weight_kg, volume_m3, created_at)
SELECT cl.id, cat.id, p.ref, p.description, p.weight_kg, p.volume_m3, p.created_at
  FROM (
          SELECT 'P-001' AS ref, 'Contract documents (A4 envelope)' AS description, 'Documents' AS category,
                 0.400 AS weight_kg, 0.0020 AS volume_m3, CAST('2026-03-05 09:10:00' AS DATETIME) AS created_at
    UNION ALL SELECT 'P-002', 'Laptop 15" in padded sleeve', 'Electronics',  3.300, 0.0200, CAST('2026-06-20 15:30:00' AS DATETIME)
    UNION ALL SELECT 'P-003', 'Shoe box',                    'Footwear',     1.200, 0.0100, CAST('2026-09-30 11:00:00' AS DATETIME)
    UNION ALL SELECT 'P-004', 'Ceramic vase',                'Home & decor', 1.800, 0.0150, CAST('2026-10-12 17:45:00' AS DATETIME)
       ) AS p
  JOIN users cl ON cl.role = 'client' AND cl.name = 'Ana Ferreira'
  JOIN product_categories cat ON cat.name = p.category
ON DUPLICATE KEY UPDATE products.id = products.id;

-- Orders (1044 paid, waiting for a courier; 1045 not paid yet)
INSERT INTO orders (id, client_id, status,
                    origin_name, origin_lat, origin_lng, dest_name, dest_lat, dest_lng,
                    distance_km, declared_weight_kg, volume_m3, chargeable_weight_kg,
                    fee_base, rate_km, rate_kg, price_total, paid_at,
                    courier_id, vehicle_id, assigned_at, started_at,
                    created_at, estimated_delivery_at, updated_at, closed_at)
SELECT o.id, cl.id, o.status,
       'FEUP', 41.178000, -8.598000, o.dest_name, o.dest_lat, o.dest_lng,
       o.km, o.kg, o.m3, o.chargeable_kg,
       2.50, 0.40, 0.30, o.price, o.paid_at,
       c.id, v.id, o.assigned_at, o.started_at,
       o.created_at, o.eta, COALESCE(o.closed_at, o.started_at, o.paid_at), o.closed_at
  FROM (
          SELECT 1019 AS id, 'completed' AS status, 'Maia, Centro' AS dest_name, 41.235700 AS dest_lat, -8.619900 AS dest_lng,
                 8.70 AS km, 3.300 AS kg, 0.0200 AS m3, 4.000 AS chargeable_kg, 7.18 AS price,
                 'João Silva' AS courier_name, '45-ZZ-11' AS plate,
                 CAST('2026-07-18 11:40:00' AS DATETIME) AS created_at,
                 CAST('2026-07-18 11:41:00' AS DATETIME) AS paid_at,
                 CAST('2026-07-18 11:45:00' AS DATETIME) AS assigned_at,
                 CAST('2026-07-18 11:55:00' AS DATETIME) AS started_at,
                 CAST(NULL AS DATETIME)                  AS eta,
                 CAST('2026-07-18 12:30:00' AS DATETIME) AS closed_at
    UNION ALL SELECT 1027, 'completed', 'Gaia, Cais', 41.137200, -8.613000,
                 6.10, 0.400, 0.0020, 0.400, 5.06, 'Carla Nunes', '90-TT-21',
                 '2026-09-02 16:00:00', '2026-09-02 16:01:00', '2026-09-02 16:10:00', '2026-09-02 16:50:00', NULL, '2026-09-02 17:25:00'
    UNION ALL SELECT 1031, 'cancelled', 'Matosinhos Sul', 41.182500, -8.689000,
                 9.90, 1.200, 0.0060, 1.200, 6.82, 'Rui Costa', '58-LM-07',
                 '2026-09-14 09:20:00', '2026-09-14 09:21:00', '2026-09-14 09:40:00', '2026-09-14 10:50:00', NULL, '2026-09-14 16:40:00'
    UNION ALL SELECT 1035, 'completed', 'Boavista, Porto', 41.158000, -8.629000,
                 4.40, 4.100, 0.0240, 4.800, 5.70, 'Marta Lopes', '12-QR-34',
                 '2026-09-29 14:05:00', '2026-09-29 14:06:00', '2026-09-29 14:15:00', '2026-09-29 14:40:00', NULL, '2026-09-29 15:10:00'
    UNION ALL SELECT 1038, 'completed', 'Av. dos Aliados, Porto', 41.149600, -8.611000,
                 4.30, 2.400, 0.0200, 4.000, 5.42, 'João Silva', 'AA-12-BC',
                 '2026-10-02 10:20:00', '2026-10-02 10:21:00', '2026-10-02 10:25:00', '2026-10-02 10:40:00', NULL, '2026-10-02 11:05:00'
    UNION ALL SELECT 1042, 'in_progress', 'Av. dos Aliados', 41.149600, -8.611000,
                 4.30, 4.500, 0.0300, 6.000, 6.02, 'João Silva', '45-ZZ-11',
                 CURDATE() + INTERVAL '09:30' HOUR_MINUTE, CURDATE() + INTERVAL '09:31' HOUR_MINUTE,
                 CURDATE() + INTERVAL '09:45' HOUR_MINUTE, CURDATE() + INTERVAL '10:42' HOUR_MINUTE,
                 CURDATE() + INTERVAL '11:30' HOUR_MINUTE, NULL
    UNION ALL SELECT 1044, 'pending', 'Campo Alegre', 41.152700, -8.637000,
                 4.30, 1.200, 0.0100, 2.000, 4.82, NULL, NULL,
                 CURDATE() + INTERVAL '10:15' HOUR_MINUTE, CURDATE() + INTERVAL '10:16' HOUR_MINUTE, NULL, NULL, NULL, NULL
    UNION ALL SELECT 1045, 'pending', 'Foz do Douro', 41.150000, -8.676000,
                 9.40, 1.800, 0.0150, 3.000, 7.16, NULL, NULL,
                 CURDATE() + INTERVAL '10:50' HOUR_MINUTE, NULL, NULL, NULL, NULL, NULL
       ) AS o
  JOIN users cl     ON cl.role = 'client' AND cl.name = 'Ana Ferreira'
  LEFT JOIN users c ON c.role = 'courier' AND c.name = o.courier_name
  LEFT JOIN vehicles v ON v.license_plate = o.plate AND v.courier_id = c.id
 WHERE o.status IN ('pending', 'cancelled') OR c.id IS NOT NULL
ON DUPLICATE KEY UPDATE
   orders.courier_id = COALESCE(orders.courier_id, VALUES(courier_id)),
   orders.vehicle_id = COALESCE(orders.vehicle_id, VALUES(vehicle_id)),
   orders.updated_at = VALUES(updated_at);

-- Products of each order
INSERT INTO order_products (order_id, product_id, quantity)
SELECT o.id, p.id, x.qty
  FROM (
          SELECT 1019 AS order_id, 'P-002' AS ref, 1 AS qty
    UNION ALL SELECT 1027, 'P-001', 1
    UNION ALL SELECT 1031, 'P-001', 3
    UNION ALL SELECT 1035, 'P-002', 1
    UNION ALL SELECT 1035, 'P-001', 2
    UNION ALL SELECT 1038, 'P-003', 2
    UNION ALL SELECT 1042, 'P-002', 1
    UNION ALL SELECT 1042, 'P-003', 1
    UNION ALL SELECT 1044, 'P-003', 1
    UNION ALL SELECT 1045, 'P-004', 1
       ) AS x
  JOIN orders o   ON o.id = x.order_id
  JOIN products p ON p.client_id = o.client_id AND p.ref = x.ref
ON DUPLICATE KEY UPDATE order_products.quantity = order_products.quantity;

-- Delivery attempts of the cancelled order 1031 (2 of 2, so the order was cancelled)
INSERT INTO delivery_attempts (order_id, route_id, courier_id, attempt_number, reason, attempted_at)
SELECT o.id, NULL, o.courier_id, a.n, 'client_not_home', a.at
  FROM (
          SELECT 1 AS n, CAST('2026-09-14 11:15:00' AS DATETIME) AS at
    UNION ALL SELECT 2, CAST('2026-09-14 16:40:00' AS DATETIME)
       ) AS a
  JOIN orders o ON o.id = 1031 AND o.courier_id IS NOT NULL
ON DUPLICATE KEY UPDATE delivery_attempts.id = delivery_attempts.id;

-- Payments (WP1)
INSERT INTO payments (order_id, type, status, amount, currency, gateway_payment_id, payment_url, created_at, paid_at)
SELECT o.id, 'order',
       IF(o.paid_at IS NULL, 'pending', 'succeeded'),
       o.price_total, 'EUR',
       CONCAT('seed_pay_', o.id),
       IF(o.paid_at IS NULL, CONCAT('https://example.com/pay/seed_pay_', o.id), NULL),
       o.created_at, o.paid_at
  FROM orders o
  JOIN users cl ON cl.id = o.client_id AND cl.role = 'client' AND cl.name = 'Ana Ferreira'
 WHERE o.id IN (1019, 1027, 1031, 1035, 1038, 1042, 1044, 1045)
ON DUPLICATE KEY UPDATE payments.id = payments.id;

-- Location request (Track order)
INSERT INTO location_requests (order_id, requested_by, requested_at,
                               courier_lat, courier_lng, place, answered_at)
SELECT o.id, o.client_id, CURDATE() + INTERVAL '10:55' HOUR_MINUTE,
       41.163000, -8.604500, 'Rua de Costa Cabral, Porto', CURDATE() + INTERVAL '10:58' HOUR_MINUTE
  FROM orders o
 WHERE o.id = 1042
   AND NOT EXISTS (SELECT 1 FROM location_requests lr WHERE lr.order_id = 1042);


-- seed/04_admin.sql

-- =========================================================
-- Relay — 04_admin.sql (Adriany: admin, pricing, WP4)
-- ---------------------------------------------------------
-- Run AFTER 01_schema.sql (and after the seeds that create the
-- users), on the same database.
--
--   admin_activity  history of admin actions (Recent activity on the
--                   Profile page, "Validations this month")
--   settings        the table is in 01_schema.sql; here only the date
--                   and the admin of the last change are filled in
--
-- WP4 (re-weighting → RTO) has no table of its own: it is stored in
-- orders (actual_weight_kg, reweighed_at, rto_reason, rto_amount_due,
-- rto_outcome) and the extra charge in payments (type 'rto_fee'),
-- as in 01_schema.sql.
--
-- Can be run more than once: the table is created only if missing and
-- the sample rows are not duplicated.
-- =========================================================

USE relay;
SET NAMES utf8mb4;

-- ---------------------------------------------------------
-- admin_activity — what the admins did, newest first.
-- target_name keeps the name as it was, even if the account changes
-- or is removed (then target_user_id becomes NULL).
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_activity (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id        INT UNSIGNED NULL COMMENT 'users.id of the admin',
  action          VARCHAR(30)  NOT NULL,
  target_user_id  INT UNSIGNED NULL COMMENT 'users.id of the staff member, when there is one',
  target_name     VARCHAR(100) NULL,
  details         VARCHAR(255) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_admin_activity_date (created_at),
  KEY ix_admin_activity_action_date (action, created_at),
  CONSTRAINT fk_admin_activity_admin  FOREIGN KEY (admin_id)       REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_admin_activity_target FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT ck_admin_activity_action CHECK (action IN (
    'staff_validated', 'staff_rejected', 'staff_deactivated', 'staff_reactivated',
    'pricing_updated', 'profile_updated', 'csv_imported', 'csv_exported'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='History of admin actions';

-- =========================================================
-- Sample data
-- The admin and the staff are looked up by name, so this file does
-- not depend on the ids given by the users seed; while a person is
-- not in users the id stays NULL and only the name is shown.
-- =========================================================

-- Last change of the rates: "Last changed by Rui Almeida on 15/11/2026 at 10:24"
UPDATE settings
   SET updated_at = '2026-11-15 10:24:00',
       updated_by = (SELECT id FROM users WHERE role = 'admin' AND name = 'Rui Almeida' LIMIT 1)
 WHERE id = 1 AND updated_at IS NULL;

-- The four lines of "Recent activity" on the admin Profile page (Figma).
-- "Today, 10:24" and "Yesterday, 17:02" are relative to the day the
-- seed runs, so the page looks like the Figma on the day of the demo.
INSERT INTO admin_activity (id, admin_id, action, target_user_id, target_name, details, created_at)
SELECT a.id, adm.id, a.action, tgt.id, a.target_name, a.details, a.created_at
  FROM (
          SELECT 1 AS id, 'staff_validated' AS action, 'Marta Costa' AS target_name, NULL AS details,
                 CAST('2026-09-29 16:40:00' AS DATETIME) AS created_at
    UNION ALL SELECT 2, 'profile_updated', NULL,          'Updated personal information', CAST('2026-10-03 11:15:00' AS DATETIME)
    UNION ALL SELECT 3, 'staff_rejected',  'Ivo Pires',   'Not a Relay employee',         CURDATE() - INTERVAL 1 DAY + INTERVAL '17:02' HOUR_MINUTE
    UNION ALL SELECT 4, 'staff_validated', 'Paulo Sousa', NULL,                           CURDATE() + INTERVAL '10:24' HOUR_MINUTE
       ) AS a
  LEFT JOIN users adm ON adm.role = 'admin' AND adm.name = 'Rui Almeida'
  LEFT JOIN users tgt ON tgt.role = 'staff' AND tgt.name = a.target_name
-- run again: the ids follow the users seed and today / yesterday move to the new day
ON DUPLICATE KEY UPDATE admin_id       = VALUES(admin_id),
                        target_user_id = VALUES(target_user_id),
                        created_at     = VALUES(created_at);


-- seed/05_courier_routes.sql

-- Relay - WP2 route pooling sample data (Sprint 2, Inês)
-- Can be run again: nothing is duplicated.
--
--   * the route of order 1042, which João Silva is delivering now (in progress)
--   * three more paid orders waiting for a courier, to pool on the demo:
--       1046 Ribeira   0.8 kg / 0.004 m³
--       1047 Bolhão    3.0 kg / 0.025 m³
--       1048 Matosinhos 7.5 kg / 0.080 m³  (with 1047 it is too big for a Moto: 0.105 m³ > 0.1 m³)

USE relay;
SET NAMES utf8mb4;

-- 1. A bigger product of the client (for order 1048)
INSERT INTO products (client_id, category_id, ref, description, weight_kg, volume_m3, created_at)
SELECT cl.id, cat.id, 'P-005', 'Monitor 27" in box', 7.500, 0.0800, CAST('2026-11-20 10:00:00' AS DATETIME)
  FROM users cl
  JOIN product_categories cat ON cat.name = 'Electronics'
 WHERE cl.role = 'client' AND cl.name = 'Ana Ferreira'
ON DUPLICATE KEY UPDATE products.id = products.id;

-- 2. Paid orders still without a courier (price = 2.50 + 0.40/km + 0.30/kg chargeable)
INSERT INTO orders (id, client_id, status,
                    origin_name, origin_lat, origin_lng, dest_name, dest_lat, dest_lng,
                    distance_km, declared_weight_kg, volume_m3, chargeable_weight_kg,
                    fee_base, rate_km, rate_kg, price_total, paid_at, created_at, updated_at)
SELECT o.id, cl.id, 'pending',
       'FEUP', 41.178000, -8.598000, o.dest_name, o.dest_lat, o.dest_lng,
       o.km, o.kg, o.m3, o.chargeable_kg,
       2.50, 0.40, 0.30, o.price, o.paid_at, o.created_at, o.paid_at
  FROM (
          SELECT 1046 AS id, 'Ribeira, Porto' AS dest_name, 41.140600 AS dest_lat, -8.611300 AS dest_lng,
                 5.20 AS km, 0.800 AS kg, 0.0040 AS m3, 0.800 AS chargeable_kg, 4.82 AS price,
                 CURDATE() + INTERVAL '11:05' HOUR_MINUTE AS created_at,
                 CURDATE() + INTERVAL '11:06' HOUR_MINUTE AS paid_at
    UNION ALL SELECT 1047, 'Mercado do Bolhão, Porto', 41.149300, -8.605800,
                 4.60, 3.000, 0.0250, 5.000, 5.84,
                 CURDATE() + INTERVAL '11:20' HOUR_MINUTE, CURDATE() + INTERVAL '11:21' HOUR_MINUTE
    UNION ALL SELECT 1048, 'Mercado de Matosinhos', 41.187500, -8.692800,
                 9.80, 7.500, 0.0800, 16.000, 11.22,
                 CURDATE() + INTERVAL '11:40' HOUR_MINUTE, CURDATE() + INTERVAL '11:41' HOUR_MINUTE
       ) AS o
  JOIN users cl ON cl.role = 'client' AND cl.name = 'Ana Ferreira'
ON DUPLICATE KEY UPDATE orders.id = orders.id;

INSERT INTO order_products (order_id, product_id, quantity)
SELECT o.id, p.id, x.qty
  FROM (
          SELECT 1046 AS order_id, 'P-001' AS ref, 2 AS qty
    UNION ALL SELECT 1047, 'P-003', 1
    UNION ALL SELECT 1047, 'P-004', 1
    UNION ALL SELECT 1048, 'P-005', 1
       ) AS x
  JOIN orders o   ON o.id = x.order_id
  JOIN products p ON p.client_id = o.client_id AND p.ref = x.ref
ON DUPLICATE KEY UPDATE order_products.quantity = order_products.quantity;

INSERT INTO payments (order_id, type, status, amount, currency, gateway_payment_id, created_at, paid_at)
SELECT o.id, 'order', 'succeeded', o.price_total, 'EUR', CONCAT('seed_pay_', o.id), o.created_at, o.paid_at
  FROM orders o
 WHERE o.id IN (1046, 1047, 1048)
ON DUPLICATE KEY UPDATE payments.id = payments.id;

-- 3. The route João Silva is doing now: order 1042 with the Moto 45-ZZ-11
INSERT INTO routes (courier_id, vehicle_id, status, total_weight_kg, total_vol_m3, distance_km, created_at, started_at)
SELECT o.courier_id, o.vehicle_id, 'in_progress', o.declared_weight_kg, o.volume_m3, o.distance_km,
       o.assigned_at, o.started_at
  FROM orders o
 WHERE o.id = 1042 AND o.status = 'in_progress' AND o.courier_id IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM route_orders ro WHERE ro.order_id = 1042);

INSERT INTO route_orders (route_id, order_id, stop_number)
SELECT r.id, 1042, 1
  FROM routes r
  JOIN orders o ON o.id = 1042 AND o.courier_id = r.courier_id
 WHERE r.status = 'in_progress'
   AND NOT EXISTS (SELECT 1 FROM route_orders ro WHERE ro.order_id = 1042)
 ORDER BY r.id DESC
 LIMIT 1;


-- 4. e-POD of the orders delivered before (Completed orders page, client history,
--    and the courier's last known location for the WP3 dispatch).
--    The demo images are in public_html/img/demo/.
INSERT INTO proofs_of_delivery (order_id, courier_id, pod_type, signature_file, photo_file,
                                latitude, longitude, submitted_at)
SELECT o.id, o.courier_id, x.pod_type, x.signature_file, x.photo_file,
       o.dest_lat, o.dest_lng, o.closed_at
  FROM (
          SELECT 1019 AS order_id, 'signature' AS pod_type,
                 'img/demo/signature-demo.png' AS signature_file, NULL AS photo_file
    UNION ALL SELECT 1038, 'signature', 'img/demo/signature-demo.png', NULL
    UNION ALL SELECT 1027, 'photo', NULL, 'img/demo/delivery-photo-demo.jpg'
    UNION ALL SELECT 1035, 'photo', NULL, 'img/demo/delivery-photo-demo.jpg'
       ) AS x
  JOIN orders o ON o.id = x.order_id AND o.status = 'completed' AND o.courier_id IS NOT NULL
ON DUPLICATE KEY UPDATE proofs_of_delivery.order_id = proofs_of_delivery.order_id;
