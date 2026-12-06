<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\DoorCameraAccess;
use Illuminate\Console\Command;
use RuntimeException;

class ConfigureCameraIntelligence extends Command
{
    protected $signature = 'camera-intelligence:configure
        {--ai-rtsp= : RTSP main-stream retained as the camera primary source}
        {--view-rtsp= : H.264 sub-stream used by both Camera Intelligence and MediaMTX/WebRTC}
        {--api-url= : Base URL to this QLBH API (normally leave blank on the same machine)}
        {--camera=door-1 : Unique camera id}
        {--name=Camera cua : Camera display name}';

    protected $description = 'Tạo hoặc sửa config.yaml cho MediaMTX + Camera Intelligence từ cấu hình QLBH';

    public function handle(): int
    {
        $path = base_path('camera-intelligence/config.yaml');
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $camera = (string) $this->option('camera');
        if (! preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $camera)) {
            $this->error('Camera id chỉ gồm chữ thường, số, gạch nối hoặc gạch dưới.');

            return self::FAILURE;
        }

        $savedCamera = DoorCameraAccess::camera($camera);
        $savedRtsp = $this->cameraRtsp($savedCamera);
        $existingAi = $this->yamlValue($existing, 'ai_rtsp_url');
        $existingView = $this->yamlValue($existing, 'view_rtsp_url');
        // Settings are the canonical source. Existing YAML only acts as a
        // fallback for a manual/server-only installation.
        $aiRtsp = (string) ($this->option('ai-rtsp') ?: ($savedRtsp !== '' ? $savedRtsp : $existingAi));
        $viewRtsp = (string) ($this->option('view-rtsp') ?: ($savedCamera['view_rtsp_url'] !== '' ? $this->withCredentials($savedCamera['view_rtsp_url'], $savedCamera) : ($this->isExampleRtsp($existingView) ? $this->substreamUrl($aiRtsp) : $existingView)));

        $cameras = collect(DoorCameraAccess::configuredCameras())
            ->mapWithKeys(fn (array $source): array => [$source['id'] => [
                'id' => $source['id'],
                'name' => $source['name'],
                'ai_rtsp_url' => $this->cameraRtsp($source),
                'view_rtsp_url' => $this->withCredentials($source['view_rtsp_url'], $source),
            ]]);

        // CLI options are retained for a headless/manual install. In normal
        // operation Settings owns all camera records and this branch is unused.
        if ($this->option('ai-rtsp') || $this->option('view-rtsp')) {
            if (! str_starts_with($aiRtsp, 'rtsp://') && ! str_starts_with($aiRtsp, 'rtsps://')) {
                $this->error('Thiếu --ai-rtsp hợp lệ. Ví dụ: --ai-rtsp "rtsp://user:pass@camera/main"');

                return self::FAILURE;
            }
            if (! str_starts_with($viewRtsp, 'rtsp://') && ! str_starts_with($viewRtsp, 'rtsps://')) {
                $this->error('Thiếu --view-rtsp H.264 hợp lệ. Ví dụ: --view-rtsp "rtsp://user:pass@camera/sub"');

                return self::FAILURE;
            }
            $cameras[$camera] = [
                'id' => $camera,
                'name' => (string) $this->option('name'),
                'ai_rtsp_url' => $aiRtsp,
                'view_rtsp_url' => $viewRtsp,
            ];
        }

        // A background service must not be taken offline merely because an
        // operator has not completed the newer Settings form yet. Retain a
        // previously generated, valid local config as a safe migration
        // fallback; Settings becomes canonical again as soon as it contains a
        // complete camera record.
        if ($cameras->isEmpty()
            && (str_starts_with($existingAi, 'rtsp://') || str_starts_with($existingAi, 'rtsps://'))
            && (str_starts_with($existingView, 'rtsp://') || str_starts_with($existingView, 'rtsps://'))) {
            $cameras[$camera] = [
                'id' => $camera,
                'name' => (string) $this->option('name'),
                'ai_rtsp_url' => $existingAi,
                'view_rtsp_url' => $existingView,
            ];
            $this->warn('Chưa có camera hoàn chỉnh trong Cài đặt; đang giữ cấu hình RTSP cũ hợp lệ để dịch vụ không bị gián đoạn.');
        }

        if ($cameras->isEmpty()) {
            $this->error('Chưa có camera RTSP hoàn chỉnh. Vào Cài đặt → Khách hàng để thêm camera rồi lưu.');

            return self::FAILURE;
        }

        $q = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        try {
            $yaml = "server:\n"
                ."  host: 127.0.0.1\n"
                ."  port: 9070\n"
                ."  event_url: ".$q($this->apiUrl())."\n"
                ."  event_host: ".$q($this->apiHost())."\n"
                ."  event_url_alternates: ".$q($this->apiAlternates())."\n"
                ."  camera_key: ".$q(DoorCameraAccess::ensureKey())."\n"
                ."  event_timeout_seconds: 4\n\n"
                ."  webrtc_additional_hosts: ".$q($this->webrtcHosts())."\n\n"
                ."inference:\n"
                ."  device: AUTO\n"
                ."  detector_model: models/face_detection_yunet_2023mar.onnx\n"
                ."  recognizer_model: models/face_recognition_sface_2021dec.onnx\n"
                // Camera cửa thường đặt cao; 40px vẫn đủ cho YuNet tạo 5 điểm
                // mốc, còn SFace/quality gate phía sau mới quyết định có nhận
                // diện và lưu lượt khách hay không.
                ."  min_face_px: 40\n"
                // Ten fresh frames a second keeps first sighting responsive
                // while the latest-frame reader prevents a slow HTTP event
                // from turning those frames into a delayed backlog.
                ."  detect_fps: 10\n"
                ."  recognition_cooldown_seconds: 4\n"
                ."  match_threshold: 0.72\n"
                ."  match_margin: 0.08\n\n"
                ."cameras:\n";
            foreach ($cameras->values() as $source) {
                $yaml .= "  - id: ".$q($source['id'])."\n"
                    ."    name: ".$q($source['name'])."\n"
                    ."    enabled: true\n"
                    ."    ai_rtsp_url: ".$q($source['ai_rtsp_url'])."\n"
                    ."    view_rtsp_url: ".$q($source['view_rtsp_url'])."\n"
                    ."    width: 1280\n"
                    ."    height: 720\n"
                    ."    zone: entrance\n";
            }
        } catch (\JsonException $exception) {
            throw new RuntimeException('Không thể tạo config an toàn: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $yaml, LOCK_EX);
        $this->info('Đã cập nhật camera-intelligence/config.yaml cho '.$cameras->count().' camera. RTSP và khóa không được in ra màn hình.');
        $this->line('Dịch vụ tự chạy/dừng theo Cài đặt (php artisan camera-platform:sync). Chưa cài nền tảng: deploy/camera-platform/install-windows.ps1 (Windows) hoặc sudo bash scripts/install-camera-helper.sh (Ubuntu).');

        return self::SUCCESS;
    }

    private function yamlValue(string $yaml, string $key): string
    {
        if (! preg_match('/^\s*'.preg_quote($key, '/').'\s*:\s*(.+?)\s*$/m', $yaml, $match)) {
            return '';
        }
        $value = trim($match[1]);
        if (str_starts_with($value, '"')) {
            return (string) json_decode($value, true);
        }

        return preg_replace('/\s+#.*$/', '', $value) ?? '';
    }

    /** @param array{snapshot_url: string, view_rtsp_url: string, auth: string, username: string, password: string} $camera */
    private function cameraRtsp(array $camera): string
    {
        $url = $camera['snapshot_url'];
        if (! str_starts_with($url, 'rtsp://') && ! str_starts_with($url, 'rtsps://')) {
            return '';
        }
        if ($camera['username'] === '' || $camera['password'] === '') {
            return $url;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $url;
        }
        $authority = rawurlencode($camera['username']).':'.rawurlencode($camera['password']).'@'.$parts['host'];
        if (isset($parts['port'])) {
            $authority .= ':'.$parts['port'];
        }

        return $parts['scheme'].'://'.$authority.($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function isExampleRtsp(string $url): bool
    {
        return $url === '' || str_contains($url, 'user:password@192.168.1.50');
    }

    /** @param array{snapshot_url: string, view_rtsp_url: string, auth: string, username: string, password: string} $camera */
    private function withCredentials(string $url, array $camera): string
    {
        return $this->cameraRtsp([...$camera, 'snapshot_url' => $url]);
    }

    private function substreamUrl(string $url): string
    {
        return str_contains($url, 'subtype=0') ? str_replace('subtype=0', 'subtype=1', $url) : $url;
    }

    private function apiUrl(): string
    {
        $provided = rtrim((string) $this->option('api-url'), '/');
        if ($provided !== '') {
            return $provided;
        }

        // The native Windows worker runs on the same QLBH host. Calling
        // the loopback HTTP vhost avoids a self-signed LAN HTTPS certificate
        // that Python correctly refuses to trust.  Keep the path generated
        // from APP_URL, though: an installation can serve QLBH from a subdirectory
        // (for example /qlbh/public), where a bare http://127.0.0.1/api is the
        // wrong virtual-host path and returns 404 for every face overlay.
        $route = rtrim(url('/api'), '/');
        if (PHP_OS_FAMILY === 'Windows') {
            $path = (string) (parse_url($route, PHP_URL_PATH) ?: '/api');
            $port = parse_url($route, PHP_URL_PORT);

            return 'http://127.0.0.1'.(is_int($port) ? ':'.$port : '').'/'.ltrim($path, '/');
        }

        // Ubuntu: worker chạy trong container network_mode=host nên cũng gọi được loopback của chính máy này. Dùng
        // APP_URL thẳng (https://IP với chứng chỉ nội bộ) sẽ bị Python từ chối chứng chỉ, còn http://IP lại bị nginx
        // chuyển hướng 301 sang https -> worker không gửi được tín hiệu về QLBH. Loopback + đúng header Host
        // (apiHost) + URL dự phòng (apiAlternates) hoạt động cho cả HTTP lẫn HTTPS nội bộ. Muốn khác: --api-url.
        $path = (string) (parse_url($route, PHP_URL_PATH) ?: '/api');
        $port = parse_url($route, PHP_URL_PORT);
        $scheme = strtolower((string) parse_url($route, PHP_URL_SCHEME)) === 'https' ? 'https' : 'http';

        return $scheme.'://127.0.0.1'.(is_int($port) ? ':'.$port : '').'/'.ltrim($path, '/');
    }

    /**
     * Gọi loopback nhưng gửi đúng tên host của QLBH (như trình duyệt), vì cài đặt có thể dùng đường dẫn con
     * hoặc nginx/Apache chọn vhost theo tên. Dùng cho cả Windows và Ubuntu (null khi có --api-url).
     */
    private function apiHost(): ?string
    {
        if (trim((string) $this->option('api-url')) !== '') {
            return null;
        }
        $parts = parse_url((string) config('app.url'));
        $host = $parts['host'] ?? null;
        if (! is_string($host) || $host === '') {
            return null;
        }

        return $host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** @return array<int, string> URL loopback dự phòng (http và https) để worker thử lần lượt. */
    private function apiAlternates(): array
    {
        if ($this->apiHost() === null) {
            return [];
        }
        $path = (string) (parse_url(rtrim(url('/api'), '/'), PHP_URL_PATH) ?: '/api');
        $path = '/'.ltrim($path, '/');

        return ['https://127.0.0.1'.$path, 'http://127.0.0.1'.$path];
    }

    /** @return array<int, string> */
    private function webrtcHosts(): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $hosts = ['127.0.0.1'];
        if (is_string($host) && $host !== '' && strtolower($host) !== 'localhost') {
            $hosts[] = $host;
        }
        // IP động: máy có thể đổi địa chỉ sau khi khởi động lại modem, trong khi APP_URL vẫn là IP cũ. Thêm địa chỉ LAN hiện tại
        // để trình duyệt trong mạng luôn nhận được địa chỉ ICE đúng (config.yaml được tạo lại mỗi lần chạy Camera AI).
        foreach ($this->localIpv4Addresses() as $ip) {
            $hosts[] = $ip;
        }

        return array_slice(array_values(array_unique($hosts)), 0, 8);
    }

    /** @return array<int, string> Địa chỉ IPv4 riêng (LAN) hiện tại của máy này. */
    private function localIpv4Addresses(): array
    {
        $found = [];
        try {
            // UDP "connect" không gửi gói tin nào; hệ điều hành chỉ chọn card mạng mặc định và cho biết địa chỉ của nó.
            $socket = @stream_socket_client('udp://192.0.2.1:9', $errno, $errstr, 1);
            if (is_resource($socket)) {
                $found[] = explode(':', (string) stream_socket_get_name($socket, false))[0];
                fclose($socket);
            }
        } catch (\Throwable) {
            // bỏ qua, dùng cách dự phòng bên dưới
        }
        try {
            foreach ((array) @gethostbynamel((string) gethostname()) as $ip) {
                $found[] = (string) $ip;
            }
        } catch (\Throwable) {
            // bỏ qua
        }

        return array_values(array_unique(array_filter(
            $found,
            static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE) !== false,
        )));
    }
}
