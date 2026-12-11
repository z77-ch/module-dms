<?php

namespace Z77\Module\Dms\ValueObjects;

use Z77\Core\Config\AuthRole;
use Z77\Module\Dms\Services\PrincipalRoles;
use Z77\Shared\Auth\AuthUser;

/**
 * The acting subject for an authorization check (DMS, ADR-017 / R2). A flat, testable
 * snapshot of who is asking: a user id (0 = not authenticated / guest) and the role
 * names that user holds. Built from the session-backed {@see AuthUser} in real requests
 * ({@see fromAuthUser}), or constructed directly in tests — so the policy
 * ({@see \Z77\Module\Dms\Services\AclService}) never needs a live session.
 */
final class Principal
{
    /** @param string[] $roles */
    public function __construct(
        public readonly int $userId,
        public readonly array $roles,
    ) {}

    public static function fromAuthUser(AuthUser $user): self
    {
        // User-ACEs and folder/document ownership are BACKEND concepts: their
        // ids point into backendUsers.json. A member-realm identity (customer,
        // string account id — a different id space) must never match them, so
        // it enters the policy as "not authenticated" and acts through its
        // role grants only.
        $userId = $user->isBackendRealm() && is_int($user->getId()) ? $user->getId() : 0;

        // Plus the roles a PROJECT grants this non-backend identity through
        // `dmsConfig['principalRolesHook']` — never a framework role, [] without
        // a hook ({@see PrincipalRoles}). The ACL cache stays correct: its key
        // hashes the role list (AclService::signature()).
        $roles = array_values(array_unique(array_merge($user->getRoles(), PrincipalRoles::for($user))));

        return new self($userId, $roles);
    }

    /**
     * SUPER_USER → ACL bypass (ADR-021). Only the top hierarchy level (100) bypasses —
     * an `admin` (80) is a normal principal managed via grants (D3a).
     */
    public function isSuperUser(): bool
    {
        return $this->reaches(AuthRole::SUPER_USER);
    }

    /**
     * ADMIN (80) or above. Not an ACL bypass: it only unlocks the one act the owner gave the
     * admin level outright — taking a document or folder out of a sealed area (X1, owner
     * 2026-12-11, {@see \Z77\Module\Dms\Services\DocumentService::assertMayLeaveSeal}).
     */
    public function isAdmin(): bool
    {
        return $this->reaches(AuthRole::ADMIN);
    }

    /** Whether one of the principal's roles stands at `$role`'s hierarchy level or above. */
    private function reaches(string $role): bool
    {
        $hierarchy = AuthRole::getRoleHierarchy();
        $need      = $hierarchy[$role] ?? PHP_INT_MAX;
        $max       = 0;
        foreach ($this->roles as $held) {
            $max = max($max, $hierarchy[$held] ?? 0);
        }
        return $max >= $need;
    }

    /** A real, logged-in user (owner/user-ACE checks only apply when true). */
    public function isAuthenticated(): bool
    {
        return $this->userId > 0;
    }
}
