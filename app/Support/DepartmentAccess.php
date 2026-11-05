<?php

namespace App\Support;

use App\Models\CustomerBusiness;
use App\Models\StaffManagement;

/**
 * Who can see or change what inside a business's departments.
 * Levels per area: none, view, edit. The business owner always has edit everywhere.
 * Stored per team member in staff_management.permissions['departments'][dept][area].
 */
class DepartmentAccess
{
    public const LEVELS = ['none', 'view', 'edit'];

    public static function catalog(): array
    {
        return config('business_departments.departments', []);
    }

    /** Starting access for a role; the owner then adjusts it department by department. */
    public static function defaultsFor(string $role): array
    {
        $level = match ($role) {
            'admin', 'manager', 'editor' => 'edit',
            'viewer' => 'view',
            default => 'none', // employee: owner chooses what they can see
        };

        $out = [];
        foreach (self::catalog() as $dept => $def) {
            foreach (array_keys($def['areas']) as $area) {
                $out[$dept][$area] = $level;
            }
        }

        return $out;
    }

    /** Keep only known departments/areas and valid levels. */
    public static function sanitize(?array $input): array
    {
        $out = [];
        foreach (self::catalog() as $dept => $def) {
            foreach (array_keys($def['areas']) as $area) {
                $level = $input[$dept][$area] ?? 'none';
                $out[$dept][$area] = in_array($level, self::LEVELS, true) ? $level : 'none';
            }
        }

        return $out;
    }

    public static function permissionsOf(StaffManagement $staff): array
    {
        $stored = $staff->permissions['departments'] ?? null;

        return $stored ? self::sanitize($stored) : self::defaultsFor($staff->role);
    }

    public static function staffFor(CustomerBusiness $business, int $customerId): ?StaffManagement
    {
        return StaffManagement::where('entity_type', 'business')
            ->where('entity_id', $business->id)
            ->where('staff_customer_id', $customerId)
            ->where('is_active', true)
            ->first();
    }

    public static function isOwner(CustomerBusiness $business, int $customerId): bool
    {
        return (int) $business->customer_id === $customerId;
    }

    /** none | view | edit for one area. */
    public static function level(CustomerBusiness $business, int $customerId, string $dept, string $area): string
    {
        if (self::isOwner($business, $customerId)) {
            return 'edit';
        }
        $staff = self::staffFor($business, $customerId);

        return $staff ? (self::permissionsOf($staff)[$dept][$area] ?? 'none') : 'none';
    }

    /** All area levels for a caller, keyed dept => area => level. */
    public static function levelsFor(CustomerBusiness $business, int $customerId): array
    {
        if (self::isOwner($business, $customerId)) {
            return self::defaultsFor('admin');
        }
        $staff = self::staffFor($business, $customerId);

        return $staff ? self::permissionsOf($staff) : self::sanitize([]);
    }

    public static function hasAnyAccess(array $areas): bool
    {
        return in_array(true, array_map(fn ($l) => $l !== 'none', $areas), true);
    }
}
