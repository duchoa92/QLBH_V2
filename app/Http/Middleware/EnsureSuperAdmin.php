<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chỉ cho tài khoản Super Admin đi qua. Dùng cho Trung tâm dữ liệu và các thao tác xóa/sửa toàn quyền.
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Chỉ tài khoản Super Admin mới được thực hiện thao tác này.');

        return $next($request);
    }
}
