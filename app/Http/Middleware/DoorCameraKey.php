<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\DoorCameraAccess;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chỉ cho worker camera cửa (chương trình chạy nền, không có phiên đăng nhập) gọi API,
 * bằng khóa bí mật gửi trong header X-Camera-Key (khóa tự sinh ở Cài đặt).
 */
class DoorCameraKey
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! DoorCameraAccess::hasKey()) {
            self::rememberFailure(503);
            return response()->json(['message' => 'Chưa có khóa camera: bấm Lưu cài đặt ở mục Camera trong Cài đặt để hệ thống tạo khóa.'], 503);
        }

        if (! DoorCameraAccess::matches((string) $request->header('X-Camera-Key', ''))) {
            self::rememberFailure(401);

            return response()->json(['message' => 'Khóa camera không hợp lệ: bấm Lưu cài đặt ở mục Camera trong Cài đặt để nạp lại khóa.'], 401);
        }

        return $next($request);
    }

    /** Ghi lại lý do worker bị từ chối để trang Khách hàng nói rõ vì sao "mất heartbeat" (xem CameraIntelligenceController::status). */
    private static function rememberFailure(int $status): void
    {
        try {
            Cache::put('camera_intelligence.auth_failure', ['status' => $status, 'at' => now()->timestamp], 600);
        } catch (\Throwable) {
        }
    }
}
