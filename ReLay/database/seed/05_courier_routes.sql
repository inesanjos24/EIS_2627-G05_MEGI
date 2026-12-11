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