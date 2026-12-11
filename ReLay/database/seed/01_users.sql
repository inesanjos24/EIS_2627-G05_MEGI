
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
