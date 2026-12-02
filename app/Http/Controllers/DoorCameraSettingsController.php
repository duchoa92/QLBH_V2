<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Api\CameraIntelligenceController;
use App\Support\CameraDiagnostics;
use App\Support\DoorCameraAccess;
use App\Support\CameraPlatform;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Phần "Camera" trong Cài đặt: lưu/xóa từng camera độc lập, trạng thái và kiểm tra camera. */
class DoorCameraSettingsController extends Controller
{
    /**
     * Lưu đúng một camera (thêm mới, sửa, bật/tắt). Không đụng tới camera khác
     * và không đụng tới các công tắc của nút "Lưu cài đặt".
     */
    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'camera' => ['required', 'array'],
            'camera.id' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]{1,63}$/'],
            'camera.name' => ['required', 'string', 'max:120'],
            'camera.enabled' => ['sometimes', 'boolean'],
            'camera.brand' => ['nullable', 'in:hikvision,dahua,imou,ezviz,reolink,uniview,vigi,custom'],
            'camera.host' => ['nullable', 'string', 'max:255'],
            'camera.channel' => ['nullable', 'integer', 'min:1', 'max:64'],
            'camera.snapshot_url' => [
                'nullable', 'string', 'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (filled($value) && SettingController::parseCameraUrl((string) $value) === null) {
                        $fail('Địa chỉ camera phải bắt đầu bằng http://, https:// hoặc rtsp:// kèm địa chỉ máy.');
                    }
                },
            ],
            'camera.view_rtsp_url' => [
                'nullable', 'string', 'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (filled($value) && ! preg_match('#^rtsps?://#i', trim((string) $value))) {
                        $fail('Luồng xem trực tiếp phải là URL rtsp:// hoặc rtsps://.');
                    }
                },
            ],
            'camera.auth' => ['nullable', 'in:none,basic,digest'],
            'camera.username' => ['nullable', 'string', 'max:100'],
            'camera.password' => ['nullable', 'string', 'max:200'],
        ]);

        if (! DoorCameraAccess::saveCamera($data['camera'])) {
            throw ValidationException::withMessages(['camera.id' => 'Tối đa '.DoorCameraAccess::MAX_CAMERAS.' camera.']);
        }

        return $this->applied('Đã lưu camera.');
    }

    /** Xóa một camera (được xóa hết). */
    public function destroy(string $camera): JsonResponse
    {
        if (! DoorCameraAccess::deleteCamera($camera)) {
            return response()->json(['message' => 'Camera này không còn trong danh sách.', 'cameras' => DoorCameraAccess::publicCameras()], 404);
        }

        return $this->applied('Đã xóa camera.');
    }

    /** Đồng bộ dịch vụ camera sau khi đổi danh sách rồi trả danh sách mới nhất cho trang Cài đặt. */
    private function applied(string $message): JsonResponse
    {
        $result = CameraPlatform::sync();
        $warning = $result['ok'] ? null : 'Đã lưu nhưng chưa làm mới được dịch vụ camera: '.($result['message'] ?? 'xem trạng thái dịch vụ.');

        return response()->json([
            'ok' => true,
            'message' => $message,
            'warning' => $warning,
            'cameras' => DoorCameraAccess::publicCameras(),
        ]);
    }

    /** Trang Cài đặt hỏi mỗi vài giây để hiện worker đang chạy hay chưa. */
    public function status(): JsonResponse
    {
        return response()->json(CameraIntelligenceController::status() + [
            'camera_configured' => DoorCameraAccess::configuredCameras() !== [],
            'media_server' => ['ready' => false, 'message' => 'MediaMTX sẽ báo sẵn sàng sau khi cài camera platform.'],
            'server_os' => PHP_OS_FAMILY,
        ]);
    }

    /**
     * "Kiểm tra camera & AI": chạy thử từng chặng (cài đặt, dịch vụ AI, kết nối camera, hình ảnh, nhận diện, xem trực tiếp)
     * cho một camera và trả về chặng nào ổn / cần chú ý / lỗi kèm cách sửa. Không lưu và không đổi gì.
     */
    public function test(Request $request): JsonResponse
    {
        $data = $request->validate(['camera' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{1,63}$/']]);
        // Mỗi chặng có thời gian chờ riêng; tổng cộng có thể vài chục giây khi camera không phản hồi.
        @set_time_limit(90);

        return response()->json(CameraDiagnostics::run($data['camera']));
    }
}
