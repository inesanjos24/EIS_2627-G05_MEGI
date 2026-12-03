-- =========================================================
-- Relay — 04_admin.sql (Adriany: admin, pricing, WP4)
-- ---------------------------------------------------------
-- Tables owned by the admin area, plus their sample data:
--   settings        pricing rates the admin changes (Finance page)
--   order_reweigh   WP4: every weight check and its RTO charge
--   admin_activity  history of admin actions (Recent activity,
--                   "Validations this month")
--
-- Run AFTER 01_schema.sql. The tables don't depend on it to be
-- created; only the foreign keys at the end of this file point to
-- the users / orders / payments tables of 01_schema.sql. They stay
-- commented until that file is in the repository, then the table
-- and column names are checked and the block is switched on.
--
-- Engine InnoDB, utf8mb4 — the same as the rest of the schema.
-- =========================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------
-- settings — one row only (id = 1). PricingService reads it:
--   Price = fee_base + km × rate_km + MAX(kg, m³ × 200) × rate_kg
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS settings (
  id          TINYINT UNSIGNED NOT NULL DEFAULT 1,
  fee_base    DECIMAL(8,2)     NOT NULL,
  rate_km     DECIMAL(8,2)     NOT NULL,
  rate_kg     DECIMAL(8,2)     NOT NULL,
  updated_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by  INT UNSIGNED     NULL COMMENT 'admin who saved the rates (users.id)',
  updated_by_name VARCHAR(100) NULL COMMENT 'name shown in "Last changed by", kept as it was',
  PRIMARY KEY (id),
  CONSTRAINT chk_settings_single_row CHECK (id = 1),
  CONSTRAINT chk_settings_fee_base   CHECK (fee_base > 0 AND fee_base <= 1000),
  CONSTRAINT chk_settings_rate_km    CHECK (rate_km  > 0 AND rate_km  <= 100),
  CONSTRAINT chk_settings_rate_kg    CHECK (rate_kg  > 0 AND rate_kg  <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Pricing rates (Sprint 2, section 5)';

-- ---------------------------------------------------------
-- order_reweigh — WP4. One row each time a courier weighs a parcel
-- of an Initiated / In Progress order.
--   status: confirmed         real weight <= declared, nothing to pay
--           awaiting_payment  heavier: order in rto_hold, client owes amount_due
--           paid              client paid (PaymentService, type rto_fee)
--           released          ReweightService::release() let the order go on
--   outcome: what the client chose when paying (continue or return)
-- amount_due = price_difference + return_fee (return_fee = km × rate_km)
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS order_reweigh (
  id                  INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  order_id            INT UNSIGNED   NOT NULL COMMENT 'orders.id',
  courier_id          INT UNSIGNED   NULL     COMMENT 'users.id of the courier who weighed it',
  declared_weight_kg  DECIMAL(10,3)  NOT NULL,
  actual_weight_kg    DECIMAL(10,3)  NOT NULL,
  original_price      DECIMAL(10,2)  NOT NULL DEFAULT 0,
  new_price           DECIMAL(10,2)  NOT NULL DEFAULT 0,
  price_difference    DECIMAL(10,2)  NOT NULL DEFAULT 0,
  return_distance_km  DECIMAL(8,2)   NOT NULL DEFAULT 0,
  return_fee          DECIMAL(10,2)  NOT NULL DEFAULT 0,
  amount_due          DECIMAL(10,2)  NOT NULL DEFAULT 0,
  reason              VARCHAR(255)   NOT NULL,
  status              ENUM('confirmed','awaiting_payment','paid','released') NOT NULL,
  outcome             ENUM('continue','return') NULL,
  payment_id          INT UNSIGNED   NULL     COMMENT 'payments.id of the rto_fee charge',
  created_at          DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at             DATETIME       NULL,
  released_at         DATETIME       NULL,
  PRIMARY KEY (id),
  KEY idx_reweigh_order (order_id),
  KEY idx_reweigh_status_date (status, created_at),
  CONSTRAINT chk_reweigh_weights CHECK (declared_weight_kg > 0 AND actual_weight_kg > 0 AND actual_weight_kg <= 3500),
  CONSTRAINT chk_reweigh_money   CHECK (price_difference >= 0 AND return_fee >= 0 AND amount_due = price_difference + return_fee),
  -- a charge exists only when the parcel was heavier than declared
  CONSTRAINT chk_reweigh_status  CHECK (
    (status = 'confirmed' AND actual_weight_kg <= declared_weight_kg AND amount_due = 0)
    OR (status <> 'confirmed' AND actual_weight_kg > declared_weight_kg)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='WP4 re-weighting and Return to Origin charges';

-- ---------------------------------------------------------
-- admin_activity — what the admins did, newest first on the Profile
-- page; COUNT of staff_validated this month on Staff management.
-- target_name keeps the name as it was, even if the account changes.
-- ---------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_activity (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id        INT UNSIGNED NULL COMMENT 'users.id of the admin',
  action          ENUM('staff_validated','staff_rejected','staff_deactivated','staff_reactivated',
                       'pricing_updated','profile_updated','csv_imported','csv_exported') NOT NULL,
  target_user_id  INT UNSIGNED NULL COMMENT 'users.id of the staff member, when there is one',
  target_name     VARCHAR(100) NULL,
  details         VARCHAR(255) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_activity_date (created_at),
  KEY idx_activity_action_date (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='History of admin actions';

-- =========================================================
-- Sample data
-- order_id 1038 / 1042 / 1044 are the orders of the Sprint 1 sample
-- data; they must exist in Beatriz's 03_client.sql.
-- admin_id / updated_by stay NULL until 01_users.sql (Raul) gives
-- the admin's id.
-- =========================================================

-- spec defaults: €2.50 base, €0.40/km, €0.30/kg
INSERT INTO settings (id, fee_base, rate_km, rate_kg, updated_at, updated_by, updated_by_name)
VALUES (1, 2.50, 0.40, 0.30, '2026-11-15 10:24:00', NULL, 'Rui Almeida')
ON DUPLICATE KEY UPDATE fee_base = VALUES(fee_base), rate_km = VALUES(rate_km), rate_kg = VALUES(rate_kg),
                        updated_at = VALUES(updated_at), updated_by_name = VALUES(updated_by_name);

-- Amounts as ReweightService::assess() gives them with the default rates
INSERT INTO order_reweigh
  (id, order_id, courier_id, declared_weight_kg, actual_weight_kg, original_price, new_price,
   price_difference, return_distance_km, return_fee, amount_due, reason, status, outcome,
   payment_id, created_at, paid_at, released_at)
VALUES
  -- 4.5 kg declared, 8 kg real, 15 km: 0.60 + 6.00 = 6.60 (waiting for the client)
  (1, 1042, NULL, 4.500, 8.000, 10.30, 10.90, 0.60, 15.00, 6.00, 6.60,
   'Measured weight 8 kg is higher than the declared 4.5 kg.', 'awaiting_payment', NULL,
   NULL, '2026-11-27 10:50:00', NULL, NULL),
  -- weight confirmed, the delivery went on
  (2, 1038, NULL, 1.200, 1.100, 0, 0, 0, 0, 0, 0,
   'Weight confirmed.', 'confirmed', NULL, NULL, '2026-10-02 10:35:00', NULL, NULL),
  -- 3 kg declared, 5 kg real, 6.2 km: volumetric 4 kg -> 5 kg, 0.30 + 2.48 = 2.78, paid and released
  (3, 1044, NULL, 3.000, 5.000, 6.18, 6.48, 0.30, 6.20, 2.48, 2.78,
   'Measured weight 5 kg is higher than the declared 3 kg.', 'released', 'continue',
   NULL, '2026-11-29 09:10:00', '2026-11-29 09:42:00', '2026-11-29 09:42:05')
ON DUPLICATE KEY UPDATE id = id;

-- Same lines as "Recent activity" on the admin Profile page (Figma)
INSERT INTO admin_activity (id, admin_id, action, target_user_id, target_name, details, created_at)
VALUES
  (1, NULL, 'staff_validated',   NULL, 'Marta Costa', NULL,                                  '2026-09-29 16:40:00'),
  (2, NULL, 'profile_updated',   NULL, 'Rui Almeida', 'Updated personal information',         '2026-10-03 11:15:00'),
  (3, NULL, 'staff_deactivated', NULL, 'Tiago Ramos', NULL,                                  '2026-10-20 09:05:00'),
  (4, NULL, 'pricing_updated',   NULL, NULL,          '2.50 € base • 0.40 €/km • 0.30 €/kg',  '2026-11-15 10:24:00'),
  (5, NULL, 'staff_rejected',    NULL, 'Ivo Pires',   'Not a Relay employee',                 '2026-12-02 17:02:00'),
  (6, NULL, 'staff_validated',   NULL, 'Paulo Sousa', NULL,                                  '2026-12-03 10:24:00')
ON DUPLICATE KEY UPDATE id = id;

-- =========================================================
-- Foreign keys to 01_schema.sql — switch on when it exists.
-- Check the names (users.id, orders.id, payments.id) against the
-- schema first; ON DELETE keeps the history if an account is removed.
-- =========================================================
-- ALTER TABLE settings
--   ADD CONSTRAINT fk_settings_admin FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL;
--
-- ALTER TABLE order_reweigh
--   ADD CONSTRAINT fk_reweigh_order   FOREIGN KEY (order_id)   REFERENCES orders (id)   ON DELETE CASCADE,
--   ADD CONSTRAINT fk_reweigh_courier FOREIGN KEY (courier_id) REFERENCES users (id)    ON DELETE SET NULL,
--   ADD CONSTRAINT fk_reweigh_payment FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE SET NULL;
--
-- ALTER TABLE admin_activity
--   ADD CONSTRAINT fk_activity_admin  FOREIGN KEY (admin_id)       REFERENCES users (id) ON DELETE SET NULL,
--   ADD CONSTRAINT fk_activity_target FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE SET NULL;
