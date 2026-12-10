<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Đổi IP, khởi động lại và tắt máy chủ từ trang Cài đặt (Ubuntu và Windows).
 *
 * Website KHÔNG có quyền quản trị. Nó chỉ (1) gọi bản script thuộc quản trị ở chế độ chỉ-đọc để quét mạng,
 * (2) ghi một file yêu cầu nhỏ vào thư mục "inbox", rồi (3) một dịch vụ nền có quyền cao đọc file, tự kiểm tra lại
 * mọi giá trị và thực hiện. Kết quả ghi vào STATUS_FILE.
 *  - Ubuntu : dịch vụ systemd qlbh-ip-change / qlbh-reboot / qlbh-poweroff (sudoers chỉ cho phép đúng các lệnh start này).
 *             Cài bằng: sudo bash scripts/install-network-helper.sh (install-ubuntu.sh và update.sh tự chạy).
 *  - Windows: tác vụ "QLBH Helper" (SYSTEM) theo dõi thư mục %ProgramData%\QLBH\inbox.
 *             Cài bằng: scripts\install-windows-helper.ps1 (install-windows.ps1 và QLBH Manager tự chạy, Manager còn tự cập nhật khi script đổi).
 */
class ServerNetwork
{
    public const HELPER = '/usr/local/sbin/qlbh-set-static-ip';

    private const LINUX_DIR = '/var/lib/qlbh';

    public static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    private static function windowsDir(): string
    {
        return rtrim((string) (getenv('ProgramData') ?: 'C:\\ProgramData'), '\\/').'\\QLBH';
    }

    public static function statusFile(): string
    {
        return self::isWindows() ? self::windowsDir().'\\network-change.json' : self::LINUX_DIR.'/network-change.json';
    }

    private static function inbox(): string
    {
        return self::isWindows() ? self::windowsDir().'\\inbox' : self::LINUX_DIR.'/inbox';
    }

    private static function windowsScript(): string
    {
        return self::windowsDir().'\\bin\\windows-network.ps1';
    }

    /** Cách cài lại trợ giúp, đúng theo hệ điều hành đang chạy. */
    public static function helperHint(): string
    {
        return self::isWindows()
            ? 'Mở QLBH Manager trên máy chủ (QLBH-Manager.bat, chọn Yes): Manager tự cài trợ giúp trong vài giây. Rồi quay lại đây bấm Thử lại.'
            : 'Chạy một lần trên máy chủ: sudo bash scripts/install-network-helper.sh (hoặc scripts/update.sh).';
    }

    /** @return array{supported: bool, message: string} */
    public static function support(): array
    {
        if (self::isWindows()) {
            if (! is_file(self::windowsScript()) || ! is_dir(self::inbox()) || ! is_writable(self::inbox())) {
                return ['supported' => false, 'message' => 'Máy chủ chưa cài trợ giúp. Hãy mở QLBH Manager trên máy chủ (bấm đúp QLBH-Manager.bat, chọn Yes): Manager sẽ tự cài trợ giúp trong vài giây, rồi bấm Thử lại. Nếu vẫn lỗi, bấm "Kiểm tra & tự sửa lỗi" trong Manager.'];
            }

            return ['supported' => true, 'message' => ''];
        }
        if (PHP_OS_FAMILY !== 'Linux') {
            return ['supported' => false, 'message' => 'Hệ điều hành này chưa được hỗ trợ.'];
        }
        if (! is_executable(self::HELPER) || ! is_dir(self::inbox()) || ! is_writable(self::inbox())) {
            return ['supported' => false, 'message' => 'Máy chủ chưa cài trợ giúp. Chạy một lần trên máy chủ: sudo bash scripts/install-network-helper.sh (hoặc scripts/update.sh).'];
        }

        return ['supported' => true, 'message' => ''];
    }

    /** Tên card mạng hợp lệ (chỉ Windows dùng): chữ, số, khoảng trắng và . _ ( ) - */
    public static function validInterface(mixed $name): bool
    {
        return is_string($name) && $name !== '' && (bool) preg_match('/^[\p{L}\p{N} ._()\-]{1,60}$/u', $name);
    }

    private static function helperCommand(array $args, ?string $interface = null): array
    {
        if (self::isWindows()) {
            $map = ['--json' => '-Json', '--check' => '-Check', '--status' => '-Status'];
            $command = array_merge(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', self::windowsScript()], array_map(fn ($a) => $map[$a] ?? $a, $args));
            if (self::validInterface($interface)) {
                array_push($command, '-InterfaceAlias', (string) $interface);
            }

            return $command;
        }

        return array_merge([self::HELPER], $args);
    }

    /** Quét mạng (khoảng 5-15 giây). Trả về mảng đã decode từ JSON của script. */
    public static function scan(?string $interface = null): array
    {
        return self::runJson(self::helperCommand(['--json'], $interface), 90);
    }

    /** Kiểm tra nhanh một IP (hợp lệ, không trùng router, không có thiết bị khác dùng). */
    public static function check(string $ip, ?string $interface = null): array
    {
        return self::runJson(self::helperCommand(['--check', $ip], $interface), 40);
    }

    /** Ghi yêu cầu đổi IP và đánh thức dịch vụ nền. Trả về true nếu đã gửi được yêu cầu. */
    public static function request(?string $ip, ?string $gateway, ?string $dns, string $mode = 'static', ?string $interface = null): bool
    {
        $iface = self::isWindows() && self::validInterface($interface) ? "interface=".$interface."\n" : '';
        if ($mode === 'dhcp') {
            // IP động: không cần IP/gateway/DNS, router tự cấp.
            return self::drop('ip-change.req', "mode=dhcp\n".$iface, 'qlbh-ip-change.service');
        }
        $lines = ['ip='.(string) $ip];
        if ($iface !== '') {
            $lines[] = trim($iface);
        }
        if ($gateway) {
            $lines[] = 'gateway='.$gateway;
        }
        if ($dns) {
            $lines[] = 'dns='.$dns;
        }

        return self::drop('ip-change.req', implode("\n", $lines)."\n", 'qlbh-ip-change.service');
    }

    /** Khởi động lại, tắt máy chủ hoặc chỉ tắt màn hình máy chủ: action = restart | shutdown | screen_off. */
    public static function power(string $action): bool
    {
        $service = match ($action) {
            'restart' => 'qlbh-reboot.service',
            'shutdown' => 'qlbh-poweroff.service',
            'screen_off' => 'qlbh-screen-off.service',
            default => null,
        };

        if ($service === null) {
            return false;
        }

        return self::drop('power.req', $action."\n", $service);
    }

    public const REMOTE_HELPER = '/usr/local/sbin/qlbh-remote-access';

    public const BACKUP_DIR_HELPER = '/usr/local/sbin/qlbh-backup-dir';

    public static function backupDirHelperReady(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && is_executable(self::BACKUP_DIR_HELPER) && is_dir(self::inbox()) && is_writable(self::inbox());
    }

    /** Nhờ dịch vụ nền (root) tạo thư mục sao lưu và cấp quyền cho website. */
    public static function requestBackupDir(string $path): bool
    {
        if (! self::backupDirHelperReady() || ! preg_match('~^/[A-Za-z0-9._@+/-]+$~', $path)) {
            return false;
        }

        return self::drop('backup-dir.req', 'path='.$path."\n", 'qlbh-backup-dir.service');
    }

    public static function backupDirJob(): ?array
    {
        $raw = @file_get_contents(self::LINUX_DIR.'/backup-dir.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : null;
    }

    public static function remoteAccessStatusFile(): string
    {
        return self::LINUX_DIR.'/remote-access.json';
    }

    /** Ubuntu: đã cài trợ giúp bật/tắt truy cập từ xa chưa (scripts/install-network-helper.sh). */
    public static function remoteHelperReady(): bool
    {
        return ! self::isWindows() && PHP_OS_FAMILY === 'Linux' && is_executable(self::REMOTE_HELPER) && is_dir(self::inbox()) && is_writable(self::inbox());
    }

    /** Kết quả lần bật/tắt truy cập từ xa gần nhất (state = working|needs_login|needs_approval|ok|off|error) hoặc null. */
    public static function remoteAccessJob(): ?array
    {
        $raw = @file_get_contents(self::remoteAccessStatusFile());
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : null;
    }

    public static function requestRemoteAccess(string $action): bool
    {
        if (! in_array($action, ['enable', 'disable'], true) || ! self::remoteHelperReady()) {
            return false;
        }

        return self::drop('remote-access.req', 'action='.$action."\n", 'qlbh-remote-access.service');
    }

    private static function drop(string $name, string $content, string $linuxService): bool
    {
        $target = self::inbox().(self::isWindows() ? '\\' : '/').$name;
        $tmp = $target.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $content) === false || ! @rename($tmp, $target)) {
            @unlink($tmp);

            return false;
        }
        if (self::isWindows()) {
            return true; // tác vụ nền "QLBH Helper" tự phát hiện file trong vài giây
        }
        $process = new Process(['sudo', '-n', self::systemctl(), 'start', '--no-block', $linuxService]);
        $process->setTimeout(15);
        $process->run();

        return $process->isSuccessful();
    }

    /** Kết quả lần đổi IP gần nhất: state = running|ok|failed hoặc null nếu chưa có lần nào. */
    public static function status(): ?array
    {
        $raw = @file_get_contents(self::statusFile());
        if (is_string($raw)) {
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * Cảnh báo ngắn về mạng cho nút tác vụ (null nếu ổn hoặc chưa cài trợ giúp). Lưu cache 10 phút để không tốn tài nguyên mỗi trang.
     *
     * @return array{level: string, title: string, message: string}|null
     */
    public static function health(): ?array
    {
        if (! self::support()['supported']) {
            return null;
        }

        // Đang đổi IP: chưa có gì để cảnh báo (đừng cache kết quả của lúc IP đang đổi).
        $status = self::status();
        if (($status['state'] ?? null) === 'running' && (time() - (int) ($status['time'] ?? 0)) < 300) {
            return null;
        }

        // Chỉ cache kết quả quét (đắt); phần so sánh với địa chỉ đang truy cập làm lại mỗi lần cho đúng.
        $data = Cache::remember(self::healthKey(), 600, fn (): array => self::runJson(self::helperCommand(['--status']), 20));
        if (isset($data['error']) || empty($data['current_ip'])) {
            return null;
        }
        $host = (string) ($data['app_url_host'] ?? '');
        $isIp = (bool) preg_match('/^\d+\.\d+\.\d+\.\d+$/', $host);
        // Máy có nhiều card mạng (Ethernet + Wi-Fi): script chỉ báo card có đường ra mạng ưu tiên nhất, nên APP_URL trùng với
        // IP của một card khác của máy này (hoặc chính địa chỉ đang truy cập) vẫn là đúng, không báo lệch.
        $servedOnAppUrl = $isIp && $host !== $data['current_ip'] && in_array($host, self::localIps(), true);

        if (! ($data['is_static'] ?? true) && ! $servedOnAppUrl) {
            // Người dùng đã chủ động chọn IP động (Cài đặt → Mạng & máy chủ): không nhắc cố định nữa.
            if ((string) setting('server_ip_mode', '') === 'dhcp') {
                return null;
            }

            return ['level' => 'warning', 'title' => 'IP máy chủ chưa cố định', 'message' => 'Đang nhận IP tự động ('.$data['current_ip'].'), có thể đổi khi khởi động lại router. Vào Cài đặt → Mạng & máy chủ để cố định.'];
        }
        if ($isIp && $host !== $data['current_ip'] && ! $servedOnAppUrl) {
            return ['level' => 'warning', 'title' => 'IP máy chủ lệch cấu hình', 'message' => 'APP_URL đang là '.$host.' nhưng IP máy là '.$data['current_ip'].'. Vào Cài đặt → Mạng & máy chủ, chọn giữ/đổi IP để cập nhật.'];
        }

        return null;
    }

    /** @return array<int, string> Địa chỉ mà yêu cầu hiện tại đã vào (không tra DNS: tra tên máy trên Windows có thể treo nhiều giây mỗi lần tải trang). */
    private static function localIps(): array
    {
        $ips = ['127.0.0.1'];
        if (! app()->runningInConsole()) {
            $request = request();
            $ips[] = (string) $request->server('SERVER_ADDR', '');
            $ips[] = $request->getHost();
        }

        return array_values(array_unique(array_filter($ips)));
    }

    public static function forgetHealth(): void
    {
        Cache::forget(self::healthKey());
        Cache::forget('server.network.health');
    }

    /** Khóa cache gắn với lần đổi IP gần nhất: đổi IP xong (hoặc tự về DHCP lúc khởi động) là có khóa mới, không còn dính cảnh báo cũ. */
    private static function healthKey(): string
    {
        $status = self::status();

        return 'server.network.health.'.($status['state'] ?? 'none').'.'.(int) ($status['time'] ?? 0);
    }

    private static function systemctl(): string
    {
        foreach (['/usr/bin/systemctl', '/bin/systemctl'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return 'systemctl';
    }

    private static function runJson(array $command, int $timeout): array
    {
        $process = new Process($command);
        $process->setTimeout($timeout);
        try {
            $process->run();
        } catch (\Throwable $e) {
            return ['error' => 'Không quét được mạng: '.$e->getMessage()];
        }
        $out = preg_replace('/^\xEF\xBB\xBF/', '', trim($process->getOutput()));
        $data = json_decode((string) $out, true);

        return is_array($data) ? $data : ['error' => 'Không đọc được kết quả quét mạng. '.trim($process->getErrorOutput())];
    }
}
