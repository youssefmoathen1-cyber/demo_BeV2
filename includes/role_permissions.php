<?php
/**
 * Permission system based on user_permissions table only.
 * Admin has full access to everything.
 */

/**
 * Get all permissions for the current user from user_permissions table.
 */
function getUserPermissions(?int $userId = null): array
{
    $userId = $userId ?? Session::getUserId();
    if (!$userId) return [];

    $cacheKey = 'user_perms_' . $userId;
    if (Session::has($cacheKey)) {
        return Session::get($cacheKey);
    }

    $db = Database::getInstance();
    $rows = $db->fetchAll(
        "SELECT m.ModuleKey, up.CanView, up.CanEdit, up.CanAdd, up.CanDelete, up.CanPrint
         FROM user_permissions up
         JOIN Modules m ON up.ModuleID = m.ModuleID
         WHERE up.UserID = :uid",
        ['uid' => $userId]
    );

    $perms = [];
    foreach ($rows as $row) {
        $perms[$row['ModuleKey']] = [
            'can_view'   => (bool)$row['CanView'],
            'can_edit'   => (bool)$row['CanEdit'],
            'can_add'    => (bool)$row['CanAdd'],
            'can_delete' => (bool)$row['CanDelete'],
            'can_print'  => (bool)$row['CanPrint'],
        ];
    }

    Session::set($cacheKey, $perms);
    return $perms;
}

/**
 * Check permission for current user.
 * Priority: 1. Admin = full access, 2. user_permissions, 3. denied.
 */
function canAccess(string $moduleKey, string $permission = 'can_view'): bool
{
    $role = Session::getRole();
    if (strtolower($role) === 'admin') return true;

    $userId = Session::getUserId();
    if (!$userId) return false;

    $perms = getUserPermissions($userId);
    return $perms[$moduleKey][$permission] ?? false;
}

function canView(string $moduleKey): bool   { return canAccess($moduleKey, 'can_view'); }
function canEdit(string $moduleKey): bool   { return canAccess($moduleKey, 'can_edit'); }
function canAdd(string $moduleKey): bool    { return canAccess($moduleKey, 'can_add'); }
function canDelete(string $moduleKey): bool { return canAccess($moduleKey, 'can_delete'); }
function canPrint(string $moduleKey): bool  { return canAccess($moduleKey, 'can_print'); }
function canApprove(string $moduleKey): bool{ return strtolower(Session::getRole()) === 'admin'; }

/**
 * Get list of module keys the current user can view.
 */
function getVisibleModules(): array
{
    $role = Session::getRole();
    if (strtolower($role) === 'admin') {
        $db = Database::getInstance();
        $rows = $db->fetchAll("SELECT ModuleKey FROM Modules WHERE IsActive = 1");
        return array_column($rows, 'ModuleKey');
    }

    $perms = getUserPermissions();
    $visible = [];
    foreach ($perms as $key => $p) {
        if ($p['can_view']) $visible[] = $key;
    }
    return $visible;
}

/**
 * Check if a user can view at least one child module under a parent.
 */
function canViewAnyChild(string $parentModuleKey): bool
{
    $db = Database::getInstance();
    $children = $db->fetchAll(
        "SELECT ModuleKey FROM Modules WHERE ParentID = (
            SELECT ModuleID FROM Modules WHERE ModuleKey = :parent AND IsActive = 1
        ) AND IsActive = 1",
        ['parent' => $parentModuleKey]
    );
    foreach ($children as $child) {
        if (canView($child['ModuleKey'])) return true;
    }
    return false;
}

/**
 * Clear cached permissions for a user.
 */
function clearPermissionCache(?int $userId = null): void
{
    if ($userId) {
        Session::remove('user_perms_' . $userId);
    } elseif (Session::getUserId()) {
        Session::remove('user_perms_' . Session::getUserId());
    }
}
