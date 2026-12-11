<?php
/**
 * User — one account of the table `users` (any role).
 *
 *   role    client | courier | staff | admin
 *   status  pending → active | rejected,  active ⇄ inactive ("Deactivated")
 *
 *   client   active right away
 *   courier  pending until a staff member checks his documents
 *   staff    pending until an administrator validates the account
 *   admin    created in the seed (nobody registers as admin)
 *
 * Plain entity with the rules that only depend on the account itself
 * (who may sign in, which page opens after the login). The SQL is in
 * UserDAO; the password hash never leaves the DAL/BLL (toArray() has
 * no hash).
 */
class User
{
    public const ROLES = ['client', 'courier', 'staff', 'admin'];

    /** Roles a person can choose on register.html (never admin). */
    public const REGISTER_ROLES = ['client', 'courier', 'staff'];

    public const ROLE_LABELS = [
        'client'  => 'Client',
        'courier' => 'Courier',
        'staff'   => 'Staff',
        'admin'   => 'Admin',
    ];

    public const STATUS_LABELS = [
        'pending'  => 'Pending validation',
        'active'   => 'Active',
        'inactive' => 'Deactivated',
        'rejected' => 'Rejected',
    ];

    public int $id;
    public string $role;
    public string $status;
    public string $name;
    public string $username;
    public string $email;
    public ?string $phone;
    public string $nif;
    public ?string $photoFile;
    public ?string $createdAt;
    public ?string $validatedAt;
    public ?string $validatedByName;
    public ?string $statusSince;

    public static function fromRow(array $row): self
    {
        $u = new self();
        $u->id = (int) $row['id'];
        $u->role = (string) $row['role'];
        $u->status = (string) $row['status'];
        $u->name = (string) $row['name'];
        $u->username = (string) $row['username'];
        $u->email = (string) $row['email'];
        $u->phone = $row['phone'] ?? null;
        $u->nif = (string) ($row['nif'] ?? '');
        $u->photoFile = $row['photo_file'] ?? null;
        $u->createdAt = $row['created_at'] ?? null;
        $u->validatedAt = $row['validated_at'] ?? null;
        $u->validatedByName = $row['validated_by_name'] ?? null;
        $u->statusSince = $row['status_since'] ?? null;
        return $u;
    }

    /**
     * Who may sign in: active accounts, and couriers that are still
     * pending (they open their profile while staff checks the documents).
     * Pending staff, rejected and deactivated accounts may not.
     */
    public static function canSignIn(string $role, string $status): bool
    {
        return $status === 'active' || ($status === 'pending' && $role === 'courier');
    }

    /** Why the login is refused (only called when canSignIn() is false). */
    public static function refusedMessage(string $role, string $status): string
    {
        if ($status === 'pending') {
            return 'Your staff account is waiting for an administrator to validate it.';
        }
        if ($status === 'inactive') {
            return 'This account is deactivated. Contact Relay to reactivate it.';
        }
        if ($status === 'rejected') {
            return 'This account was not approved, so it cannot sign in.';
        }
        return 'This account cannot sign in.';
    }

    /**
     * First page after the login. Courier: Profile while pending, then
     * the courier area (decision of the Figma notes, 29/11).
     */
    public static function homePage(string $role, string $status): string
    {
        switch ($role) {
            case 'client':
                return 'client-orders.html';
            case 'courier':
                return $status === 'pending' ? 'courier-profile.html' : 'courier-active-order.html';
            case 'staff':
                return 'staff-approvals.html';
            case 'admin':
                return 'admin-panel.html';
        }
        return 'index.html';
    }

    /** "123456789" → "123 456 789" (how NIFs are shown on the pages). */
    public static function formatNif(string $nif): string
    {
        return strlen($nif) === 9 ? substr($nif, 0, 3) . ' ' . substr($nif, 3, 3) . ' ' . substr($nif, 6) : $nif;
    }

    /** Shape sent to the browser in {"data": …}. */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'role'          => $this->role,
            'role_label'    => self::ROLE_LABELS[$this->role] ?? $this->role,
            'status'        => $this->status,
            'status_label'  => self::STATUS_LABELS[$this->status] ?? $this->status,
            'name'          => $this->name,
            'username'      => $this->username,
            'email'         => $this->email,
            'phone'         => $this->phone,
            'nif'           => self::formatNif($this->nif),
            'photo_url'     => $this->photoFile,
            'created_at'    => self::iso($this->createdAt),
            // "Member since": the day the account was validated (clients: the day they registered)
            'member_since'  => self::iso($this->validatedAt ?? $this->createdAt),
            'validated_at'  => self::iso($this->validatedAt),
            'validated_by'  => $this->validatedByName,
            'status_since'  => self::iso($this->statusSince),
            'home'          => self::homePage($this->role, $this->status),
        ];
    }

    private static function iso(?string $datetime): ?string
    {
        return $datetime === null ? null : str_replace(' ', 'T', $datetime);
    }
}
