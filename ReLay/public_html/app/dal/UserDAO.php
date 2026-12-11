<?php
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../models/User.php';

/**
 * UserDAO — accounts, profiles and the courier's documents — DAL, PDO
 * prepared statements only.
 *
 * Tables of 01_schema.sql: users (role, status, password_hash …) and
 * courier_documents (ID card / passport and driving licence, one row
 * per upload, 'pending' until staff reviews it).
 *
 * The password hash is only read by findForLogin(); every other query
 * leaves it out.
 */
class UserDAO
{
    private const PROFILE_COLUMNS =
        'u.id, u.role, u.status, u.name, u.username, u.email, u.phone, u.nif, u.photo_file,
         u.created_at, u.validated_at, u.status_since, v.name AS validated_by_name';

    private const DOCUMENT_COLUMNS =
        'id, courier_id, doc_type, doc_number, expiry_date, doc_file, status,
         submitted_at, reviewed_at, review_note';

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /* =================== accounts =================== */

    /** What Auth needs on every request (no hash). */
    public function findSessionUser(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id, role, status, name FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** The account to sign in, by email or username, with its password hash. */
    public function findForLogin(string $login): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, role, status, name, password_hash
               FROM users
              WHERE email = :email OR username = :username
              LIMIT 1'
        );
        $stmt->execute([':email' => $login, ':username' => $login]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Hash of the account's password (to check the current one before changing it). */
    public function findPasswordHash(int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT password_hash FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $hash = $stmt->fetchColumn();
        return $hash !== false ? $hash : null;
    }

    /** Profile of one account (with the name of who validated it). */
    public function find(int $id): ?User
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::PROFILE_COLUMNS . '
               FROM users u
               LEFT JOIN users v ON v.id = u.validated_by
              WHERE u.id = :id'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? User::fromRow($row) : null;
    }

    /**
     * Which of email / username / NIF another account already uses.
     * The columns use a case-insensitive collation, as the UNIQUE keys.
     *
     * @return array<string, bool> e.g. ['email' => true]
     */
    public function taken(string $email, string $username, string $nif, int $exceptId = 0): array
    {
        $stmt = $this->db->prepare(
            'SELECT email = :email1 AS email, username = :username1 AS username, nif = :nif1 AS nif
               FROM users
              WHERE (email = :email2 OR username = :username2 OR nif = :nif2) AND id <> :id'
        );
        $stmt->execute([
            ':email1' => $email, ':username1' => $username, ':nif1' => $nif,
            ':email2' => $email, ':username2' => $username, ':nif2' => $nif,
            ':id' => $exceptId,
        ]);
        $taken = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (['email', 'username', 'nif'] as $field) {
                if ((int) $row[$field] === 1) {
                    $taken[$field] = true;
                }
            }
        }
        return $taken;
    }

    /**
     * New account and, for a courier, his documents — one transaction:
     * if a document can't be saved, the account is not created either.
     *
     * @param array $user      role, status, name, username, email, phone, nif, password_hash
     * @param array $documents list of [doc_type, doc_number, expiry_date, doc_file]
     * @return int id of the new account
     */
    public function create(array $user, array $documents = []): int
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO users (role, status, name, username, email, phone, nif, password_hash,
                                    terms_accepted_at, status_since)
                 VALUES (:role, :status, :name, :username, :email, :phone, :nif, :hash, NOW(), NOW())'
            );
            $stmt->execute([
                ':role'     => $user['role'],
                ':status'   => $user['status'],
                ':name'     => $user['name'],
                ':username' => $user['username'],
                ':email'    => $user['email'],
                ':phone'    => $user['phone'],
                ':nif'      => $user['nif'],
                ':hash'     => $user['password_hash'],
            ]);
            $id = (int) $this->db->lastInsertId();

            foreach ($documents as $doc) {
                $this->insertDocument($id, $doc['doc_type'], $doc['doc_number'], $doc['expiry_date'], $doc['doc_file']);
            }

            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Saves the personal data (and the new password hash, when there is
     * one). An admin's change is also written to admin_activity
     * ("Recent activity" of the admin Profile), in the same transaction.
     */
    public function updateProfile(int $id, array $fields, ?string $passwordHash, bool $logAdmin = false): void
    {
        $this->db->beginTransaction();
        try {
            $sql = 'UPDATE users SET name = :name, username = :username, email = :email,
                                     phone = :phone, nif = :nif'
                 . ($passwordHash !== null ? ', password_hash = :hash' : '')
                 . ' WHERE id = :id';
            $params = [
                ':name'     => $fields['name'],
                ':username' => $fields['username'],
                ':email'    => $fields['email'],
                ':phone'    => $fields['phone'],
                ':nif'      => $fields['nif'],
                ':id'       => $id,
            ];
            if ($passwordHash !== null) {
                $params[':hash'] = $passwordHash;
            }
            $this->db->prepare($sql)->execute($params);

            if ($logAdmin) {
                $this->logAdminProfile($id, $passwordHash !== null);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** password_needs_rehash() after a login: same password, stronger hash. */
    public function updatePasswordHash(int $id, string $hash): void
    {
        $stmt = $this->db->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $stmt->execute([':hash' => $hash, ':id' => $id]);
    }

    /** @return string|null the old photo (to delete the file) */
    public function updatePhoto(int $id, string $path): ?string
    {
        $old = $this->db->prepare('SELECT photo_file FROM users WHERE id = :id');
        $old->execute([':id' => $id]);
        $previous = $old->fetchColumn();

        $stmt = $this->db->prepare('UPDATE users SET photo_file = :path WHERE id = :id');
        $stmt->execute([':path' => $path, ':id' => $id]);
        return $previous !== false ? $previous : null;
    }

    /* =================== courier documents =================== */

    /** Every document a courier sent, newest first. */
    public function findDocuments(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::DOCUMENT_COLUMNS . '
               FROM courier_documents
              WHERE courier_id = :id
              ORDER BY submitted_at DESC, id DESC'
        );
        $stmt->execute([':id' => $courierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findDocument(int $docId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::DOCUMENT_COLUMNS . ' FROM courier_documents WHERE id = :id');
        $stmt->execute([':id' => $docId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** A new upload: stays 'pending' until staff reviews it. @return int its id */
    public function addDocument(int $courierId, string $type, string $number, string $expiry, string $file): int
    {
        $this->insertDocument($courierId, $type, $number, $expiry, $file);
        return (int) $this->db->lastInsertId();
    }

    /* =================== helpers =================== */

    private function insertDocument(int $courierId, string $type, string $number, string $expiry, string $file): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courier_documents (courier_id, doc_type, doc_number, expiry_date, doc_file, status)
             VALUES (:courier, :type, :number, :expiry, :file, 'pending')"
        );
        $stmt->execute([
            ':courier' => $courierId,
            ':type'    => $type,
            ':number'  => $number,
            ':expiry'  => $expiry,
            ':file'    => $file,
        ]);
    }

    /**
     * One line 'profile_updated' in admin_activity (table of
     * 04_admin.sql). If that seed was not run, the profile is still saved.
     */
    private function logAdminProfile(int $adminId, bool $password): void
    {
        try {
            // target_name NULL: the admin page then shows the admin's own name (as in 04_admin.sql)
            $stmt = $this->db->prepare(
                "INSERT INTO admin_activity (admin_id, action, target_user_id, target_name, details)
                 VALUES (:admin, 'profile_updated', NULL, NULL, :details)"
            );
            $stmt->execute([
                ':admin'   => $adminId,
                ':details' => $password ? 'Updated personal information and password' : 'Updated personal information',
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') {   // 42S02 = table admin_activity does not exist
                throw $e;
            }
        }
    }
}
