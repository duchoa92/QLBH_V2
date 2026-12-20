<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate([
            'name' => 'dashboard.profit',
            'guard_name' => 'web',
        ]);

        // Mặc định chỉ Super Admin xem được lợi nhuận trên trang chủ; vai trò khác được tick trong Quản lý vai trò.
        Role::query()
            ->where('guard_name', 'web')
            ->where('name', 'Super Admin')
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Giữ dữ liệu phân quyền khi rollback để không gỡ quyền đã cấp.
    }
};
