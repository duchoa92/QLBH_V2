<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\Api\CameraIntelligenceController;
use App\Models\CustomerFaceProfile;
use Illuminate\Support\Facades\Http;

/**
 * Nút "Kiểm tra camera & AI" trong Cài đặt: đi qua từng chặng của đường truyền
 * cài đặt -> dịch vụ AI -> kết nối camera -> hình ảnh -> AI nhận diện -> xem trực tiếp,
 * và nói rõ chặng nào lỗi, vì sao, cách sửa. Chỉ đọc/hỏi thử: không lưu dữ liệu khuôn mặt, không đổi cấu hình.
 */
final class CameraDiagnostics
{
    public const GROUPS = [
        'config' => 'Cài đặt',
        'service' => 'Dịch vụ Camera AI',
        'camera' => 'Kết nối camera',
        'image' => 'Hình ảnh từ camera',
        'ai' => 'AI nhận diện',
        'live' => 'Xem trực tiếp',
    ];

    /** @var array<int, array<string, mixed>> */
    private array $steps = [];

    private ?string $preview = null;

    private function __construct(private readonly string $cameraId) {}

    /** @return array<string, mixed> */
    public static function run(string $cameraId): array
    {
        $started = microtime(true);
        $test = new self($cameraId);
        try {
            $test->execute();
        } catch (\Throwable $exception) {
            $test->add('config', 'internal', 'Chạy kiểm tra', 'fail', 'Bản thân phép kiểm tra gặp lỗi: '.$exception->getMessage(), 'Xem storage/logs/laravel.log rồi thử lại.');
        }

        return $test->report($started);
    }

    private function execute(): void
    {
        // ---- 1. Cài đặt ----
        $camera = null;
        foreach (DoorCameraAccess::cameras() as $candidate) {
            if ($candidate['id'] === $this->cameraId) {
                $camera = $candidate;
                break;
            }
        }
        if ($camera === null) {
            $this->add('config', 'camera', 'Camera đã được lưu', 'fail', 'Camera này chưa có trong cài đặt đã lưu.', 'Bấm "Lưu cài đặt" rồi kiểm tra lại (phép kiểm tra dùng cài đặt đã lưu, không dùng phần đang gõ dở).');

            return;
        }
        $subUrl = (string) $camera['view_rtsp_url'];
        $mainUrl = (string) $camera['snapshot_url'];
        $rtspOk = preg_match('#^rtsps?://#i', $subUrl) === 1 && preg_match('#^rtsps?://#i', $mainUrl) === 1;
        if (! $camera['enabled']) {
            $this->add('config', 'camera', 'Camera đã bật và khai báo RTSP', 'fail', 'Camera đang TẮT.', 'Bật công tắc của camera rồi bấm "Lưu cài đặt".');

            return;
        }
        if (! $rtspOk) {
            $this->add('config', 'camera', 'Camera đã bật và khai báo RTSP', 'fail', 'Chưa có đủ đường dẫn RTSP (luồng chính và luồng phụ).', 'Nhập IP/tên miền và kênh (hoặc chọn "Khác / tự nhập URL" và dán đường dẫn rtsp://...), rồi bấm "Lưu cài đặt".');

            return;
        }
        $this->add('config', 'camera', 'Camera đã bật và khai báo RTSP', 'ok', 'Đã có luồng chính và luồng phụ.');
        $recognition = filter_var(setting('face_recognition_enabled', false), FILTER_VALIDATE_BOOLEAN);
        $background = filter_var(setting('face_door_camera_enabled', false), FILTER_VALIDATE_BOOLEAN);
        if ($recognition && $background) {
            $this->add('config', 'switches', 'Công tắc nhận diện và camera chạy nền', 'ok', 'Đã bật "Nhận diện khuôn mặt" và "Camera cửa chạy nền".');
        } else {
            $this->add('config', 'switches', 'Công tắc nhận diện và camera chạy nền', 'warn',
                'Chưa bật '.(! $recognition ? '"Nhận diện khuôn mặt"' : '"Camera cửa chạy nền"').': dịch vụ AI sẽ không tự chạy.',
                'Bật công tắc đó rồi bấm "Lưu cài đặt". Phép kiểm tra vẫn tiếp tục nếu dịch vụ AI đang chạy.');
        }

        // ---- 2. Dịch vụ Camera AI ----
        $serviceUrl = rtrim((string) config('camera_intelligence.service_url'), '/');
        $health = null;
        $serviceUp = false;
        $t = microtime(true);
        try {
            $response = Http::timeout(3)->get($serviceUrl.'/healthz');
            if ($response->status() === 503) {
                $this->add('service', 'worker', 'Dịch vụ Camera AI đang chạy', 'warn', 'Dịch vụ đang khởi động (đang nạp mô hình AI).', 'Chờ 10-20 giây rồi bấm kiểm tra lại.', $t);
            } elseif ($response->successful()) {
                $health = $response->json();
                $serviceUp = is_array($health);
                $this->add('service', 'worker', 'Dịch vụ Camera AI đang chạy', $serviceUp ? 'ok' : 'fail', $serviceUp ? 'Dịch vụ phản hồi ('.$serviceUrl.').' : 'Dịch vụ trả lời nhưng dữ liệu không đọc được.', $serviceUp ? null : 'Khởi động lại Camera AI trong QLBH Manager.', $t);
            } else {
                $this->add('service', 'worker', 'Dịch vụ Camera AI đang chạy', 'fail', 'Dịch vụ trả về lỗi HTTP '.$response->status().'.', 'Xem nhật ký trong thư mục camera-intelligence\\logs, rồi khởi động lại Camera AI.', $t);
            }
        } catch (\Throwable) {
            [$why, $how] = $this->serviceDownReason();
            $this->add('service', 'worker', 'Dịch vụ Camera AI đang chạy', 'fail', 'Không kết nối được tới dịch vụ ('.$serviceUrl.'). '.$why, $how, $t);
        }

        // Camera này trong worker
        $state = null;
        if ($serviceUp) {
            $state = $health['cameras'][$this->cameraId] ?? null;
            if (! is_array($state)) {
                $this->add('service', 'loaded', 'Worker đã nạp camera này', 'fail', 'Dịch vụ AI đang chạy nhưng chưa nạp camera này (camera mới thêm/mới bật).', 'Bấm "Lưu cài đặt" để hệ thống nạp lại cấu hình; nếu vẫn vậy, chạy lại Camera AI trong QLBH Manager.');
                $serviceUp = false;
            } elseif (! ($state['inference_ready'] ?? false)) {
                $this->add('service', 'models', 'Mô hình AI (YuNet + SFace) đã nạp', 'fail', 'Mô hình chưa nạp xong'.(($state['last_error'] ?? null) ? ': '.$state['last_error'] : '.'),
                    'Chờ vài giây rồi kiểm tra lại. Nếu vẫn lỗi: thiếu file model hoặc thiếu Visual C++ Runtime - bấm "Kiểm tra & tự sửa lỗi" trong QLBH Manager, hoặc "Cài Camera AI".');
            } else {
                $this->add('service', 'models', 'Mô hình AI (YuNet + SFace) đã nạp', 'ok', 'Phát hiện và nhận diện khuôn mặt đã sẵn sàng.');
            }
        } else {
            $this->add('service', 'models', 'Mô hình AI (YuNet + SFace) đã nạp', 'skip', 'Bỏ qua vì dịch vụ AI chưa chạy.');
        }

        // Heartbeat về QLBH
        $status = CameraIntelligenceController::status();
        if ($status['online'] ?? false) {
            $this->add('service', 'heartbeat', 'Worker gửi tín hiệu về QLBH', 'ok', 'Nhận tín hiệu cách đây '.(int) ($status['seconds_ago'] ?? 0).' giây.');
        } elseif ($serviceUp) {
            $this->add('service', 'heartbeat', 'Worker gửi tín hiệu về QLBH', 'fail', (string) ($status['auth_problem'] ?: 'Worker đang chạy nhưng không gửi được tín hiệu về QLBH nên khung nhận diện và ghi nhận lượt khách sẽ không hoạt động.'),
                $status['auth_problem'] ? 'Làm theo hướng dẫn trong thông báo trên.' : 'Kiểm tra APP_URL trong .env có đúng địa chỉ máy chủ không, tường lửa Windows đã mở cổng web/HTTPS chưa, và xem camera-intelligence\\logs.');
        } else {
            $this->add('service', 'heartbeat', 'Worker gửi tín hiệu về QLBH', 'skip', 'Bỏ qua vì dịch vụ AI chưa chạy.');
        }

        // ---- 3. Kết nối camera (từ máy chủ QLBH tới camera, qua RTSP) ----
        $user = (string) $camera['username'];
        $pass = (string) $camera['password'];
        $sub = RtspProbe::describe($subUrl, $user, $pass);
        $this->networkSteps($sub, $subUrl, $camera, $user !== '', is_array($state) ? $state : null);
        if ($sub['reachable']) {
            $this->mainStreamStep(RtspProbe::describe($mainUrl, $user, $pass));
        } else {
            $this->add('camera', 'main', 'Luồng chính (ảnh chụp khi đăng ký khách)', 'skip', 'Bỏ qua vì chưa kết nối được tới camera.');
        }

        // ---- 4. Hình ảnh thực tế từ worker ----
        $image = $this->snapshotStep($serviceUrl, $serviceUp, $state);

        // ---- 5. AI nhận diện ----
        $this->aiSteps($serviceUrl, $image);

        // ---- 6. Xem trực tiếp (MediaMTX) ----
        $this->liveStep();
    }

    /**
     * Dịch vụ AI có đang nhận hình thật từ camera này không (khung hình mới trong ~20 giây gần nhất).
     * Bằng chứng chắc nhất rằng tài khoản/mật khẩu đúng, tránh báo sai khi phép thử đăng nhập trực tiếp bị từ chối.
     *
     * @param array<string, mixed>|null $state
     */
    private function workerReceiving(?array $state): bool
    {
        if ($state === null || (int) ($state['frames'] ?? 0) < 1 || empty($state['last_frame_at'])) {
            return false;
        }

        return (microtime(true) - (float) $state['last_frame_at']) <= 20;
    }

    /**
     * @param array<string, mixed> $probe
     * @param array<string, mixed> $camera
     * @param array<string, mixed>|null $worker
     */
    private function networkSteps(array $probe, string $url, array $camera, bool $hasLogin, ?array $worker = null): void
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '?');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 554);
        $t = microtime(true) - ($probe['ms'] / 1000);
        if (! $probe['reachable']) {
            $errno = (int) $probe['errno'];
            $detail = match (true) {
                in_array($errno, [111, 10061], true) => 'Camera từ chối kết nối (sai cổng, hoặc RTSP đang tắt trên camera).',
                in_array($errno, [110, 10060], true) => 'Hết thời gian chờ: không thấy camera ở địa chỉ này.',
                in_array($errno, [113, 101, 10051, 10065], true) => 'Không có đường đi tới camera (khác mạng LAN hoặc IP sai).',
                default => (string) ($probe['error'] ?: 'Không kết nối được.'),
            };
            $this->add('camera', 'network', 'Máy chủ kết nối được tới camera', 'fail', "Không kết nối được tới {$host}:{$port}. {$detail}",
                'Kiểm tra: (1) IP camera đúng chưa, có đổi do DHCP không - nên đặt IP tĩnh cho camera; (2) máy chủ và camera cùng mạng LAN; (3) bật RTSP trên camera, cổng thường là 554; (4) thử mở thử rtsp://'.$host.':'.$port.' bằng VLC trên chính máy chủ.', $t);
            $this->add('camera', 'login', 'Đăng nhập camera', 'skip', 'Bỏ qua vì chưa kết nối được tới camera.');
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'skip', 'Bỏ qua vì chưa kết nối được tới camera.');

            return;
        }
        if ($probe['status'] === null) {
            $this->add('camera', 'network', 'Máy chủ kết nối được tới camera', 'fail', "{$host}:{$port} mở cổng nhưng không phải camera RTSP hoặc không trả lời. ".(string) $probe['error'],
                'Kiểm tra cổng RTSP của camera (thường 554; một số camera dùng 8554 hoặc cổng riêng) và đảm bảo đã bật RTSP.', $t);
            $this->add('camera', 'login', 'Đăng nhập camera', 'skip', 'Bỏ qua vì camera không trả lời RTSP.');
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'skip', 'Bỏ qua vì camera không trả lời RTSP.');

            return;
        }
        $this->add('camera', 'network', 'Máy chủ kết nối được tới camera', 'ok', "Đã kết nối {$host}:{$port} ({$probe['ms']} ms).", null, $t);
        $status = (int) $probe['status'];
        if ($status === 401 && $hasLogin && $this->workerReceiving($worker)) {
            // AI đang nhận hình bình thường => tài khoản đúng; camera chỉ từ chối kiểu đăng nhập của phép thử trực tiếp từ QLBH.
            $this->add('camera', 'login', 'Đăng nhập camera', 'ok', 'Camera đang gửi hình cho dịch vụ AI nên tài khoản và mật khẩu đúng (phép thử đăng nhập trực tiếp từ QLBH bị camera từ chối do kiểu đăng nhập riêng của hãng; không ảnh hưởng).');
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'ok', 'Dịch vụ AI đang nhận hình từ luồng phụ bình thường.');

            return;
        }
        if ($status === 401 || $status === 403) {
            $tried = (string) ($probe['auth_tried'] ?? '');
            $message = $status === 403
                ? 'Camera từ chối: tài khoản này không có quyền xem luồng.'
                : (! $hasLogin
                    ? 'Camera yêu cầu tài khoản và mật khẩu nhưng chưa nhập.'
                    : ($tried === ''
                        ? 'Camera yêu cầu kiểu đăng nhập mà QLBH chưa hỗ trợ ('.((string) ($probe['challenge'] ?? '') ?: 'không rõ').').'
                        : 'Sai tài khoản hoặc mật khẩu (đã thử đăng nhập kiểu '.($tried === 'digest' ? 'Digest' : 'Basic').').'));
            $this->add('camera', 'login', 'Đăng nhập camera', 'fail', $message,
                'Nhập đúng tài khoản/mật khẩu dành cho xem video của camera (không phải tài khoản đăng nhập đám mây), bỏ ký tự lạ ở đầu/cuối, rồi "Lưu cài đặt". Thử đăng nhập cùng tài khoản trên trang web của camera để chắc chắn.');
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'skip', 'Bỏ qua vì chưa đăng nhập được.');

            return;
        }
        $this->add('camera', 'login', 'Đăng nhập camera', 'ok', $hasLogin ? 'Tài khoản và mật khẩu hợp lệ.' : 'Camera không yêu cầu đăng nhập.');
        if ($status === 404) {
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'fail', 'Camera báo không có luồng này (sai đường dẫn / kênh).',
                'Kiểm tra lại Hãng, Kênh (1, 2, ...) hoặc đường dẫn RTSP của luồng phụ. Camera lạ: chọn "Khác / tự nhập URL" và dán đúng đường dẫn sub-stream trong tài liệu của hãng.');
        } elseif ($status !== 200) {
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'fail', 'Camera trả lời lỗi RTSP '.$status.' '.(string) $probe['reason'].'.',
                'Có thể camera đang quá số kết nối xem cùng lúc (đóng bớt app/VLC đang xem), hoặc luồng này chưa bật. Thử lại sau ít phút.');
        } elseif ($probe['codec'] === 'H265') {
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'fail', 'Luồng phụ đang dùng H.265, trình duyệt (WebRTC) không phát được.',
                'Vào trang cài đặt của camera > Video > luồng phụ (Sub stream) > đổi mã hóa sang H.264, độ phân giải thấp (640x360 hoặc 704x576), rồi kiểm tra lại.');
        } elseif ($probe['codec'] === null) {
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'warn', 'Camera mở được luồng nhưng không báo rõ mã hóa video.', 'Nếu không có hình ở các bước sau: đổi luồng phụ sang H.264 trong cài đặt camera.');
        } elseif ($probe['codec'] !== 'H264') {
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'fail', 'Luồng phụ dùng '.$probe['codec'].', cần H.264.', 'Đổi mã hóa luồng phụ sang H.264 trong cài đặt camera.');
        } else {
            $this->add('camera', 'stream', 'Luồng phụ H.264 (AI + xem trực tiếp)', 'ok', 'Camera trả luồng H.264 bình thường.');
        }
    }

    /** @param array<string, mixed> $probe */
    private function mainStreamStep(array $probe): void
    {
        $label = 'Luồng chính (ảnh chụp khi đăng ký khách)';
        if (! $probe['reachable'] || $probe['status'] === null) {
            $this->add('camera', 'main', $label, 'warn', 'Không mở được luồng chính: '.(string) ($probe['error'] ?: 'camera không trả lời').'.', 'Nhận diện vẫn chạy bằng luồng phụ, nhưng chụp ảnh đăng ký khách từ camera có thể không được. Kiểm tra đường dẫn luồng chính.');
        } elseif ($probe['status'] === 200) {
            $this->add('camera', 'main', $label, 'ok', 'Luồng chính mở được'.($probe['codec'] ? ' ('.$probe['codec'].')' : '').'.');
        } elseif (in_array((int) $probe['status'], [401, 403], true)) {
            $this->add('camera', 'main', $label, 'warn', 'Luồng chính bị từ chối đăng nhập (RTSP '.$probe['status'].').', 'Kiểm tra tài khoản/mật khẩu.');
        } else {
            $this->add('camera', 'main', $label, 'warn', 'Luồng chính trả lỗi RTSP '.$probe['status'].' '.(string) $probe['reason'].'.', 'Kiểm tra đường dẫn luồng chính (main-stream).');
        }
    }

    /**
     * @param array<string, mixed>|null $state
     * @return array{body: string, faces: int}|null
     */
    private function snapshotStep(string $serviceUrl, bool $serviceUp, ?array $state): ?array
    {
        $label = 'Dịch vụ AI nhận được hình từ camera';
        if (! $serviceUp) {
            $this->add('image', 'frame', $label, 'skip', 'Bỏ qua vì dịch vụ AI chưa chạy.');

            return null;
        }
        $t = microtime(true);
        $frames = (int) ($state['frames'] ?? 0);
        $age = isset($state['last_frame_at']) && $state['last_frame_at'] ? (int) round(microtime(true) - (float) $state['last_frame_at']) : null;
        try {
            $response = Http::timeout(5)->withHeaders(['X-Camera-Key' => DoorCameraAccess::key()])->get($serviceUrl.'/snapshot', ['camera' => $this->cameraId]);
        } catch (\Throwable $exception) {
            $this->add('image', 'frame', $label, 'fail', 'Không lấy được ảnh từ dịch vụ AI: '.$exception->getMessage(), 'Khởi động lại Camera AI rồi thử lại.', $t);

            return null;
        }
        if ($response->status() === 401) {
            $this->add('image', 'frame', $label, 'fail', 'Dịch vụ AI từ chối: khóa camera của QLBH không khớp với khóa worker đang dùng.',
                'Bấm "Lưu cài đặt" ở mục Camera để hệ thống nạp lại cấu hình. Nếu vẫn lỗi: chạy lại trình cài camera trên máy chạy dịch vụ (deploy/camera-platform/install-windows.ps1 hoặc scripts/install-camera-helper.sh).', $t);

            return null;
        }
        if ($response->status() === 404) {
            $this->add('image', 'frame', $label, 'fail', 'Worker chưa nạp camera này.', 'Bấm "Lưu cài đặt" để nạp lại cấu hình.', $t);

            return null;
        }
        if (! $response->successful()) {
            $reason = ($state['last_error'] ?? null) ?: 'chưa nhận được khung hình nào từ camera';
            $this->add('image', 'frame', $label, 'fail', 'Worker không có hình: '.$reason.($frames > 0 ? " (từng nhận {$frames} khung)" : '').'.',
                'Nếu các bước "Kết nối camera" ở trên đều xanh: chờ 10-20 giây rồi kiểm tra lại (camera cần thời gian gửi hình đầu tiên). Nếu vẫn thế: đổi luồng phụ sang H.264 độ phân giải thấp, đóng bớt app đang xem camera, hoặc khởi động lại Camera AI.', $t);

            return null;
        }
        $body = $response->body();
        $faces = (int) $response->header('X-Face-Count');
        $note = $age !== null && $age > 15 ? " Lưu ý: khung hình cuối cách đây {$age} giây (luồng có thể đang chập chờn)." : '';
        $this->add('image', 'frame', $label, $age !== null && $age > 15 ? 'warn' : 'ok',
            'Nhận được ảnh ('.round(strlen($body) / 1024).' KB), đã xử lý '.$frames.' khung.'.$note,
            $age !== null && $age > 15 ? 'Kiểm tra mạng/Wi-Fi của camera hoặc giảm độ phân giải luồng phụ.' : null, $t);
        if (strlen($body) <= 700_000) {
            $this->preview = 'data:image/jpeg;base64,'.base64_encode($body);
        }

        return ['body' => $body, 'faces' => $faces];
    }

    /** @param array{body: string, faces: int}|null $image */
    private function aiSteps(string $serviceUrl, ?array $image): void
    {
        if ($image === null) {
            $this->add('ai', 'detect', 'AI phát hiện khuôn mặt trong ảnh', 'skip', 'Bỏ qua vì chưa có hình từ camera.');
            $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'skip', 'Bỏ qua vì chưa có hình từ camera.');
        } else {
            $faces = $image['faces'];
            if ($faces >= 1) {
                $this->add('ai', 'detect', 'AI phát hiện khuôn mặt trong ảnh', 'ok', "AI thấy {$faces} khuôn mặt trong khung hình hiện tại.");
            } else {
                $this->add('ai', 'detect', 'AI phát hiện khuôn mặt trong ảnh', 'warn', 'Khung hình hiện chưa có khuôn mặt nào (AI vẫn hoạt động).',
                    'Đứng chính diện trước camera, cách 1-2 m, đủ sáng rồi bấm kiểm tra lại để thử đủ cả phần nhận diện. Nếu có người trong hình mà AI không thấy: mặt quá nhỏ/ngược sáng - chỉnh góc camera.');
            }
            if ($faces === 1) {
                $t = microtime(true);
                try {
                    $response = Http::timeout(20)->withHeaders(['X-Camera-Key' => DoorCameraAccess::key()])
                        ->post($serviceUrl.'/enroll', ['images' => ['data:image/jpeg;base64,'.base64_encode($image['body'])]]);
                    if ($response->successful() && count((array) $response->json('descriptors', [])) >= 1) {
                        $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'ok', 'Mô hình nhận diện hoạt động: trích được vector khuôn mặt từ ảnh thật của camera.', null, $t);
                    } elseif ($response->status() === 422) {
                        $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'warn', 'Thấy khuôn mặt nhưng chưa đủ tốt để nhận diện: '.(string) $response->json('detail', 'cần mặt chính diện, đủ lớn và đủ nét').'.',
                            'Đứng chính diện, nhìn thẳng camera, đủ sáng, không đeo khẩu trang/kính đen rồi thử lại. Nếu luôn như vậy dù mặt rõ: tăng độ phân giải luồng phụ.', $t);
                    } elseif ($response->status() === 401) {
                        $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'fail', 'Dịch vụ AI từ chối khóa camera.', 'Bấm "Lưu cài đặt" ở mục Camera để hệ thống nạp lại cấu hình. Nếu vẫn lỗi: chạy lại trình cài camera trên máy chạy dịch vụ (deploy/camera-platform/install-windows.ps1 hoặc scripts/install-camera-helper.sh).', $t);
                    } else {
                        $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'fail', 'Mô hình nhận diện báo lỗi (HTTP '.$response->status().').', 'Chạy "Kiểm tra & tự sửa lỗi" trong QLBH Manager hoặc cài lại Camera AI (có thể thiếu file model SFace).', $t);
                    }
                } catch (\Throwable $exception) {
                    $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'fail', 'Không gọi được mô hình nhận diện: '.$exception->getMessage(), 'Khởi động lại Camera AI rồi thử lại.', $t);
                }
            } else {
                $this->add('ai', 'recognize', 'AI trích đặc trưng khuôn mặt (SFace)', 'skip', $faces === 0 ? 'Chưa có khuôn mặt trong hình nên chưa thử được. Đứng trước camera rồi kiểm tra lại.' : 'Có nhiều khuôn mặt trong hình; chỉ thử khi có đúng một người trước camera.');
            }
        }

        // Dữ liệu để đối chiếu khách quen
        try {
            $profiles = CustomerFaceProfile::query()->where('engine', FaceMatcher::SFACE)->count();
            $customers = CustomerFaceProfile::query()->where('engine', FaceMatcher::SFACE)->distinct()->count('customer_id');
            if ($profiles > 0) {
                $this->add('ai', 'bank', 'Dữ liệu khách quen để đối chiếu', 'ok', "Có {$profiles} mẫu khuôn mặt của {$customers} khách.");
            } else {
                $this->add('ai', 'bank', 'Dữ liệu khách quen để đối chiếu', 'info', 'Chưa có khách nào đăng ký khuôn mặt (SFace): AI vẫn ghi khách lạ nhưng chưa nhận ra khách quen.', 'Đăng ký khuôn mặt ở trang Khách hàng (cần khách đồng ý).');
            }
        } catch (\Throwable $exception) {
            $this->add('ai', 'bank', 'Dữ liệu khách quen để đối chiếu', 'warn', 'Không đọc được dữ liệu khuôn mặt: '.$exception->getMessage(), 'Chạy migrate trong QLBH Manager (Bảo trì > Migrate).');
        }
    }

    private function liveStep(): void
    {
        $label = 'Máy chủ xem trực tiếp (MediaMTX)';
        $base = rtrim((string) config('camera_intelligence.mediamtx_webrtc_url'), '/');
        $t = microtime(true);
        try {
            $response = Http::timeout(3)->withoutVerifying()->send('OPTIONS', $base.'/'.$this->cameraId.'-view/whep');
        } catch (\Throwable) {
            $this->add('live', 'mediamtx', $label, 'warn', 'MediaMTX không phản hồi ('.$base.'): xem hình trực tiếp trên POS sẽ không có, nhưng nhận diện vẫn chạy.',
                'Khởi động lại Camera AI trong QLBH Manager (nó bật cả MediaMTX); kiểm tra cổng 8889 không bị chương trình khác chiếm.', $t);

            return;
        }
        if ($response->status() === 404) {
            $this->add('live', 'mediamtx', $label, 'warn', 'MediaMTX chạy nhưng chưa có luồng của camera này.', 'Bấm "Lưu cài đặt" để tạo lại cấu hình MediaMTX, hoặc khởi động lại Camera AI.', $t);
        } elseif ($response->status() >= 500) {
            $this->add('live', 'mediamtx', $label, 'warn', 'MediaMTX báo lỗi HTTP '.$response->status().'.', 'Khởi động lại Camera AI.', $t);
        } else {
            $this->add('live', 'mediamtx', $label, 'ok', 'MediaMTX đang chạy và có luồng '.$this->cameraId.'-view.', null, $t);
        }
    }

    /** @return array{0: string, 1: string} */
    private function serviceDownReason(): array
    {
        $control = CameraPlatform::control('status');
        if (! $control['installed']) {
            return ['Camera AI chưa được cài.', CameraPlatform::notInstalledMessage()];
        }
        if (! CameraPlatform::desired()) {
            return ['Dịch vụ đang tắt theo Cài đặt.', 'Bật "Nhận diện khuôn mặt" và "Camera cửa chạy nền", rồi bấm "Lưu cài đặt" - dịch vụ sẽ tự chạy.'];
        }

        return ['Dịch vụ đã cài nhưng chưa chạy.', 'Bấm "Lưu cài đặt" (tự chạy dịch vụ) hoặc mở QLBH Manager > "Chạy Camera AI". Nếu vẫn không lên: QLBH Manager > bấm vào dòng "Camera AI" để xem nhật ký lỗi.'];
    }

    private function add(string $group, string $id, string $label, string $status, string $message, ?string $hint = null, ?float $startedAt = null): void
    {
        $this->steps[] = [
            'group' => $group,
            'group_label' => self::GROUPS[$group],
            'id' => $id,
            'label' => $label,
            'status' => $status,
            'message' => $message,
            'hint' => $status === 'ok' || $status === 'skip' ? null : $hint,
            'ms' => $startedAt === null ? null : (int) round((microtime(true) - $startedAt) * 1000),
        ];
    }

    /** @return array<string, mixed> */
    private function report(float $started): array
    {
        $fail = null;
        $warn = null;
        foreach ($this->steps as $step) {
            $fail ??= $step['status'] === 'fail' ? $step : null;
            $warn ??= $step['status'] === 'warn' ? $step : null;
        }
        $overall = $fail ? 'fail' : ($warn ? 'warn' : 'ok');
        $summary = match ($overall) {
            'fail' => 'Có lỗi ở phần «'.$fail['group_label'].'»: '.$fail['message'],
            'warn' => 'Chạy được nhưng cần chú ý ở phần «'.$warn['group_label'].'»: '.$warn['message'],
            default => 'Camera và AI hoạt động bình thường.',
        };

        return [
            'camera' => $this->cameraId,
            'status' => $overall,
            'summary' => $summary,
            'failed_group' => $fail['group'] ?? null,
            'steps' => $this->steps,
            'preview' => $this->preview,
            'tested_at' => now()->toIso8601String(),
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }
}
