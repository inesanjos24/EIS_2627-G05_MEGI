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
