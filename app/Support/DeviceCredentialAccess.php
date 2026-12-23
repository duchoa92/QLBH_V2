<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SaleItem;
use App\Models\User;

/** Quyền xem thông tin đăng nhập máy khách để lại khi bán / tiếp nhận sửa. */
class DeviceCredentialAccess
{
    public static function allowed(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        foreach (['pos.access', 'sales.view', 'repairs.create', 'repairs.edit', 'repairs.complete', 'products.view'] as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{screen_lock_type: ?string, screen_pattern: ?string, screen_password: ?string, account_email: ?string, account_password: ?string} */
    public static function payload(SaleItem $item): array
    {
        return [
            'screen_lock_type' => $item->device_screen_lock_type ?: ($item->device_screen_pattern ? 'pattern' : ($item->device_screen_password ? 'password' : null)),
            'screen_password' => $item->device_screen_password,
            'screen_pattern' => $item->device_screen_pattern,
            'account_email' => $item->device_account_email,
            'account_password' => $item->device_account_password,
        ];
    }
}
