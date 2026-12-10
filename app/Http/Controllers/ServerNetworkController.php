<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\ServerNetwork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;

/** Mục "Mạng & máy chủ" trong Cài đặt: xem IP dùng được/không dùng được, đổi IP, khởi động lại / tắt máy chủ. */
class ServerNetworkController extends Controller
{
    /** Tình trạng và địa chỉ Funnel để quản trị viên xem ngay trong Cài đặt. */
    public function remoteAccess(): JsonResponse
    {
        $data = $this->remoteAccessBase()->getData(true);
        $data['os'] = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'linux';
        $data['can_manage'] = ServerNetwork::remoteHelperReady();
        $data['job'] = ServerNetwork::remoteAccessJob();
        $data['server_time'] = time();

        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    /** Ubuntu: bật/tắt Funnel từ web (việc cần quyền root do dịch vụ qlbh-remote-access làm; xem scripts/qlbh-remote-access.sh). */
    public function remoteAccessApply(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:enable,disable']]);
        if (PHP_OS_FAMILY === 'Windows') {
            return response()->json(['message' => 'Trên Windows hãy bật công tắc “Truy cập từ xa” trong QLBH Manager.'], 422);
        }
        if (! ServerNetwork::remoteHelperReady()) {
            return response()->json(['message' => 'Máy chủ chưa cài trợ giúp truy cập từ xa. Chạy một lần trên máy chủ: sudo bash scripts/install-network-helper.sh (hoặc scripts/update.sh).'], 422);
        }
        $job = ServerNetwork::remoteAccessJob();
        if (($job['state'] ?? null) === 'working' && (time() - (int) ($job['time'] ?? 0)) < 180) {
            return response()->json(['message' => 'Đang có một lần bật/tắt chạy, vui lòng đợi nó xong.'], 409);
        }
        if (! ServerNetwork::requestRemoteAccess($data['action'])) {
            return response()->json(['message' => 'Không gửi được yêu cầu tới máy chủ. '.ServerNetwork::helperHint()], 500);
        }

        return response()->json(['started' => true, 'action' => $data['action'], 'server_time' => time()], 202);
    }

    private function remoteAccessBase(): JsonResponse
    {
        $candidates = PHP_OS_FAMILY === 'Windows'
            ? [rtrim((string) getenv('ProgramFiles'), '\\/').'\\Tailscale\\tailscale.exe', 'C:\\Program Files (x86)\\Tailscale\\tailscale.exe']
            : ['/usr/bin/tailscale', '/usr/local/bin/tailscale'];
        $binary = collect($candidates)->first(fn (string $path): bool => is_file($path) && (PHP_OS_FAMILY === 'Windows' || is_executable($path)));
        if (! $binary) {
            return response()->json(['installed' => false, 'enabled' => false, 'url' => null]);
        }

        $run = function (array $args) use ($binary): array {
            $process = new Process([$binary, ...$args]);
            $process->setTimeout(5);
            try {
                $process->run();
            } catch (\Throwable) {
                return [false, '', ''];
            }

            return [$process->isSuccessful(), $process->getOutput(), $process->getErrorOutput()];
        };

        // Chưa đăng nhập Tailscale thì không thể có Funnel.
        [$statusOk, $statusOut] = $run(['status', '--json']);
        $status = $statusOk ? json_decode($statusOut, true) : null;
        $backend = is_array($status) ? (string) ($status['BackendState'] ?? '') : '';
        if ($backend !== '' && $backend !== 'Running') {
            return response()->json(['installed' => true, 'enabled' => false, 'url' => null, 'state' => 'login']);
        }

        // Bản văn bản của "funnel status" có dòng "https://<tên>.ts.net ... (Funnel on)"; bản --json chỉ có "<tên>.ts.net:443" nên không thể tìm "https://" trong đó.
        [$ok, $out, $err] = $run(['funnel', 'status']);
        $text = $out."\n".$err;
        $url = preg_match('~https://[a-zA-Z0-9.-]+\.ts\.net~', $text, $match) ? $match[0] : null;
        $enabled = $ok && $url !== null && (bool) preg_match('~Funnel on~i', $text);

        if (! $enabled) {
            [$jsonOk, $jsonOut] = $run(['funnel', 'status', '--json']);
            $config = $jsonOk ? json_decode($jsonOut, true) : null;
            foreach ((is_array($config) ? ($config['AllowFunnel'] ?? []) : []) as $hostPort => $allowed) {
                if ($allowed) {
                    $enabled = true;
                    $url = 'https://'.preg_replace('~:\d+$~', '', (string) $hostPort);
                    break;
                }
            }
        }

        return response()->json(['installed' => true, 'enabled' => $enabled, 'url' => $enabled ? $url : null, 'state' => $enabled ? 'on' : 'off']);
    }

    /** Máy chủ đã sẵn sàng chưa? Không cần đăng nhập, cho phép trang ở địa chỉ cũ gọi sang (CORS) để biết khi nào chuyển trang. */
    public function ping(): JsonResponse
    {
        $db = true;
        try {
            \Illuminate\Support\Facades\DB::select('select 1');
        } catch (\Throwable) {
            $db = false;
        }
        // Giao diện: bản build phải có manifest. Nếu còn file public/hot thì trang đang trỏ vào máy chủ Vite dev, coi là chưa sẵn sàng.
        $assets = is_file(public_path('build/manifest.json')) && ! is_file(public_path('hot'));

        return response()
            ->json(['ok' => $db && $assets, 'db' => $db, 'assets' => $assets])
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Cache-Control', 'no-store');
    }

    /** Quét mạng: dải IP, IP không thể chọn, IP còn trống, gợi ý. */
    public function scan(Request $request): JsonResponse
    {
        $interface = ServerNetwork::validInterface($request->query('interface')) ? (string) $request->query('interface') : null;
        $support = ServerNetwork::support();
        if (! $support['supported']) {
            return response()->json(['supported' => false, 'message' => $support['message']]);
        }

        ServerNetwork::forgetHealth();

        return response()->json(['supported' => true, 'os' => PHP_OS_FAMILY] + ServerNetwork::scan($interface) + ['status' => ServerNetwork::status()]);
    }

    /** Kiểm tra nhanh một IP trước khi đổi. */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(['ip' => ['required', 'ipv4'], 'interface' => ['nullable', 'string', 'max:60']]);
        if (! ServerNetwork::support()['supported']) {
            return response()->json(['ok' => false, 'reason' => 'Máy chủ chưa cài trợ giúp đổi IP.'], 422);
        }

        return response()->json(ServerNetwork::check($data['ip'], $data['interface'] ?? null));
    }

    /** Gửi yêu cầu đổi IP. Việc đổi chạy nền; kết quả hỏi qua status(). */
    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['nullable', 'in:static,dhcp'],
            'ip' => ['required_unless:mode,dhcp', 'nullable', 'ipv4'],
            'gateway' => ['nullable', 'ipv4'],
            'interface' => ['nullable', 'string', 'max:60'],
            'dns' => ['nullable', 'string', 'max:100', 'regex:/^(\d{1,3}(\.\d{1,3}){3})(,\d{1,3}(\.\d{1,3}){3}){0,3}$/'],
        ], [
            'ip.ipv4' => 'IP không hợp lệ. Ví dụ: 192.168.100.210.',
            'gateway.ipv4' => 'Gateway không hợp lệ.',
            'dns.regex' => 'DNS gồm các địa chỉ IP cách nhau bằng dấu phẩy.',
        ]);

        $support = ServerNetwork::support();
        if (! $support['supported']) {
            return response()->json(['message' => $support['message']], 422);
        }
        $last = ServerNetwork::status();
        if (($last['state'] ?? null) === 'running' && (time() - (int) ($last['time'] ?? 0)) < 300) {
            return response()->json(['message' => 'Đang có một lần đổi IP chạy, vui lòng đợi nó xong.'], 409);
        }

        if (($data['mode'] ?? 'static') === 'dhcp') {
            if (! ServerNetwork::request(null, null, null, 'dhcp', $data['interface'] ?? null)) {
                return response()->json(['message' => 'Không gửi được yêu cầu chuyển sang IP động. '.ServerNetwork::helperHint()], 500);
            }
            Setting::set('server_ip_mode', 'dhcp');
            ServerNetwork::forgetHealth();

            // IP mới do router cấp nên chưa biết; trang hỏi kết quả qua status() (new_ip có khi xong).
            return response()->json(['started' => true, 'new_ip' => null, 'mode' => 'dhcp', 'server_time' => time()], 202);
        }

        $check = ServerNetwork::check((string) $data['ip'], $data['interface'] ?? null);
        if (! ($check['ok'] ?? false)) {
            return response()->json(['message' => 'Không thể dùng IP '.$data['ip'].': '.($check['reason'] ?? $check['error'] ?? 'không rõ lý do').'.'], 422);
        }
        if (! ServerNetwork::request($data['ip'], $data['gateway'] ?? null, $data['dns'] ?? null, 'static', $data['interface'] ?? null)) {
            return response()->json(['message' => 'Không gửi được yêu cầu đổi IP. '.ServerNetwork::helperHint()], 500);
        }
        Setting::set('server_ip_mode', 'static');
        ServerNetwork::forgetHealth();

        return response()->json(['started' => true, 'new_ip' => $data['ip'], 'server_time' => time()], 202);
    }

    /** Trang hỏi mỗi vài giây trong lúc đổi IP. */
    public function status(): JsonResponse
    {
        $status = ServerNetwork::status();
        if (($status['state'] ?? null) !== 'running') {
            ServerNetwork::forgetHealth();
        }

        return response()->json(['status' => $status]);
    }

    /**
     * Khởi động lại / tắt máy chủ (bắt buộc nhập lại mật khẩu) hoặc chỉ tắt màn hình máy chủ (không cần mật khẩu:
     * không mất dữ liệu, màn hình tự sáng lại khi chạm chuột hoặc bàn phím trên máy chủ).
     */
    /** Hộp tắt máy hỏi: có thay đổi dữ liệu chưa sao lưu không, và người dùng có quyền sao lưu không. */
    public function powerBackupStatus(Request $request): JsonResponse
    {
        return response()->json([
            'pending' => \App\Support\BackupChanges::hasPending(),
            'can_backup' => (bool) $request->user()->can('backups.manage'),
            'last_run' => setting('backup_last_run'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function power(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:restart,shutdown,screen_off'],
            'password' => ['required_unless:action,screen_off', 'nullable', 'string'],
            'check_only' => ['sometimes', 'boolean'],
        ], ['password.required_unless' => 'Nhập mật khẩu của bạn để xác nhận.']);

        if ($data['action'] !== 'screen_off' && ! Hash::check((string) $data['password'], (string) $request->user()->password)) {
            return response()->json(['message' => 'Mật khẩu không đúng.', 'errors' => ['password' => ['Mật khẩu không đúng.']]], 422);
        }
        $support = ServerNetwork::support();
        if (! $support['supported']) {
            return response()->json(['message' => $support['message']], 422);
        }
        // Chỉ kiểm tra mật khẩu và khả năng điều khiển máy chủ (hộp tắt máy dùng trước khi sao lưu, để không sao lưu xong mới báo sai mật khẩu).
        if (! empty($data['check_only'])) {
            return response()->json(['ok' => true]);
        }
        if (! ServerNetwork::power($data['action'])) {
            return response()->json(['message' => 'Không gửi được yêu cầu tới máy chủ. '.ServerNetwork::helperHint()], 500);
        }

        return response()->json(['started' => true, 'action' => $data['action']], 202);
    }
}
