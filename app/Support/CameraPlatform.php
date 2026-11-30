<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Điều khiển nền tảng camera (MediaMTX + Camera Intelligence: nhận diện khuôn mặt và đếm lượt khách)
 * theo đúng cấu hình trong Cài đặt:
 *
 *  - Bật nhận diện + bật camera cửa + có ít nhất một camera RTSP hoàn chỉnh  => tự khởi chạy (hoặc nạp lại cấu hình).
 *  - Tắt nhận diện, tắt camera cửa hoặc xóa hết camera                        => tự dừng, và không tự chạy lại khi bật máy.
 *
 * Windows: deploy/camera-platform/control-windows.ps1 (Scheduled Task + MediaMTX).
 * Ubuntu : /usr/local/sbin/qlbh-camera-platform (Docker), do scripts/install-camera-helper.sh cài, www-data gọi qua sudo -n.
 */
final class CameraPlatform
{
    public const LINUX_HELPER = '/usr/local/sbin/qlbh-camera-platform';

    /** Dịch vụ camera cần chạy hay không, tính từ cài đặt hiện tại. */
    public static function desired(): bool
    {
        return filter_var(setting('face_recognition_enabled', false), FILTER_VALIDATE_BOOLEAN)
            && filter_var(setting('face_door_camera_enabled', false), FILTER_VALIDATE_BOOLEAN)
            && DoorCameraAccess::configuredCameras() !== [];
    }

    /**
     * Đưa dịch vụ về đúng trạng thái mong muốn.
     *
     * @return array{ok: bool, state: string, message: ?string}
     */
    public static function sync(): array
    {
        // Khởi chạy lần đầu có thể mất vài chục giây (tải image/nạp model); không để PHP cắt ngang.
        @set_time_limit(35);

        if (! self::desired()) {
            $stop = self::control('stop');
            if (! $stop['installed'] || $stop['ok']) {
                return ['ok' => true, 'state' => 'stopped', 'message' => null];
            }

            return ['ok' => false, 'state' => 'error', 'message' => 'Không dừng được Camera Platform: '.$stop['output']];
        }

        try {
            if (Artisan::call('camera-intelligence:configure') !== 0) {
                Log::warning('Không thể tạo lại cấu hình Camera Intelligence.');

                return ['ok' => false, 'state' => 'error', 'message' => 'Không tạo được cấu hình Camera Intelligence từ Cài đặt.'];
            }
        } catch (\Throwable $exception) {
            Log::warning('Không thể tạo cấu hình Camera Intelligence.', ['exception' => $exception->getMessage()]);

            return ['ok' => false, 'state' => 'error', 'message' => 'Không tạo được cấu hình Camera Intelligence: '.$exception->getMessage()];
        }

        if (self::workerReachable()) {
            // Đang chạy: nạp lại cấu hình trong worker, rồi làm mới MediaMTX.
            try {
                $reload = Http::timeout(8)->withHeaders(['X-Camera-Key' => DoorCameraAccess::key()])
                    ->post(self::serviceUrl().'/reload');
                if (! $reload->successful()) {
                    Log::warning('Camera Intelligence từ chối nạp lại cấu hình.', ['status' => $reload->status()]);

                    return ['ok' => false, 'state' => 'error', 'message' => 'Camera Intelligence từ chối nạp lại cấu hình (khóa camera không khớp).'];
                }
            } catch (\Throwable $exception) {
                Log::warning('Không nạp lại được Camera Intelligence.', ['exception' => $exception->getMessage()]);

                return ['ok' => false, 'state' => 'error', 'message' => 'Không nạp lại được Camera Intelligence.'];
            }
            $refresh = self::control('refresh');
            if (! $refresh['ok']) {
                return ['ok' => false, 'state' => 'error', 'message' => 'MediaMTX không nạp lại được nguồn RTSP mới. '.$refresh['output']];
            }

            return ['ok' => true, 'state' => 'running', 'message' => null];
        }

        // Chưa chạy: khởi chạy và chờ worker sẵn sàng.
        $start = self::control('start');
        if (! $start['installed']) {
            return ['ok' => false, 'state' => 'error', 'message' => self::notInstalledMessage()];
        }
        if (! $start['ok']) {
            return ['ok' => false, 'state' => 'error', 'message' => 'Không khởi chạy được Camera Platform. '.$start['output']];
        }
        for ($attempt = 0; $attempt < 15; $attempt++) {
            if (self::workerReachable()) {
                return ['ok' => true, 'state' => 'running', 'message' => null];
            }
            sleep(1);
        }

        return ['ok' => false, 'state' => 'error', 'message' => 'Đã gửi lệnh khởi chạy nhưng dịch vụ camera chưa phản hồi sau 30 giây. Mở lại phần Camera cửa để xem trạng thái.'];
    }

    /**
     * @return array{ok: bool, installed: bool, output: string}
     */
    public static function control(string $action): array
    {
        if (! in_array($action, ['start', 'stop', 'restart', 'refresh', 'status'], true)) {
            return ['ok' => false, 'installed' => true, 'output' => 'Lệnh không hợp lệ.'];
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $script = base_path('deploy/camera-platform/control-windows.ps1');
            if (! is_file($script)) {
                return ['ok' => false, 'installed' => false, 'output' => 'Thiếu control-windows.ps1.'];
            }
            $process = new Process([
                'powershell.exe', '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden',
                '-ExecutionPolicy', 'Bypass', '-File', $script, '-Action', $action,
            ], base_path(), null, null, 12);
        } else {
            if (! is_executable(self::LINUX_HELPER)) {
                return ['ok' => false, 'installed' => false, 'output' => 'Chưa cài trợ giúp camera.'];
            }
            $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
            $process = new Process($asRoot ? [self::LINUX_HELPER, $action] : ['sudo', '-n', self::LINUX_HELPER, $action], base_path(), null, null, 300);
        }

        try {
            $process->run();
        } catch (\Throwable $exception) {
            Log::warning('Không chạy được lệnh điều khiển Camera Platform.', ['action' => $action, 'exception' => $exception->getMessage()]);

            return ['ok' => false, 'installed' => true, 'output' => $exception->getMessage()];
        }

        $output = trim($process->getOutput()."\n".$process->getErrorOutput());
        // Mã 2 = nền tảng chưa được cài (thiếu Python venv / MediaMTX / Docker image).
        $installed = $process->getExitCode() !== 2;
        if (! $process->isSuccessful()) {
            Log::warning('Lệnh điều khiển Camera Platform thất bại.', ['action' => $action, 'exit' => $process->getExitCode(), 'output' => $output]);
        }

        return ['ok' => $process->isSuccessful(), 'installed' => $installed, 'output' => $output];
    }

    /** Worker có đang nghe cổng không (mọi phản hồi HTTP đều tính là đang chạy). */
    public static function workerReachable(): bool
    {
        try {
            Http::timeout(2)->get(self::serviceUrl().'/healthz');

            return true;
        } catch (ConnectionException) {
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function notInstalledMessage(): string
    {
        return PHP_OS_FAMILY === 'Windows'
            ? 'Camera Platform chưa được cài. Mở PowerShell tại thư mục QLBH và chạy: powershell -ExecutionPolicy Bypass -File .\\deploy\\camera-platform\\install-windows.ps1'
            : 'Camera Platform chưa được cài. Chạy: sudo bash scripts/install-camera-helper.sh';
    }

    private static function serviceUrl(): string
    {
        return rtrim((string) config('camera_intelligence.service_url'), '/');
    }
}
