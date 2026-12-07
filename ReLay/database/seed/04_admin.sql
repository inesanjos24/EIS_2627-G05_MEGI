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
