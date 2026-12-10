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