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
