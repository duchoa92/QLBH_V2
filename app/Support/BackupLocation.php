<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Nơi lưu các tệp sao lưu (.zip) trên máy chủ.
 *
 * Mặc định là storage/app/backups. Quản trị viên có thể chọn thư mục/ổ đĩa khác trong web
 * (Cài đặt -> Sao lưu & khôi phục -> "Nơi lưu bản sao lưu"); giá trị lưu ở setting `backup_directory`.
 * Mọi chỗ đọc/ghi tệp sao lưu phải gọi BackupLocation::directory() thay vì ghi cứng đường dẫn.
 */
class BackupLocation
{
    public const SETTING_KEY = 'backup_directory';

    private const FILENAME_PATTERN = '/^backup_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(?:-\d{6})?\.zip$/';

    public static function defaultDirectory(): string
    {
        return storage_path('app/backups');
    }

    public static function customDirectory(): ?string
    {
        $value = trim((string) setting(self::SETTING_KEY, ''));

        return $value === '' ? null : $value;
    }

    public static function directory(): string
    {
        return self::customDirectory() ?? self::defaultDirectory();
    }

    public static function path(string $name): string
    {
        return rtrim(self::directory(), '/\\').DIRECTORY_SEPARATOR.$name;
    }

    public static function isBackupFilename(string $name): bool
    {
        return (bool) preg_match(self::FILENAME_PATTERN, $name);
    }

    /** Kiểm tra (và tạo nếu chưa có) một thư mục; thử ghi một tệp tạm để chắc chắn web có quyền ghi. */
    public static function check(string $input): array
    {
        $path = trim($input);
        if ($path === '') {
            return self::fail('Chưa nhập đường dẫn thư mục.');
        }
        $path = rtrim($path, '/\\');
        if ($path === '' || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:$/', $path))) {
            $path .= DIRECTORY_SEPARATOR;
        }

        $isWindows = PHP_OS_FAMILY === 'Windows';
        $absolute = $isWindows
            ? (bool) preg_match('/^(?:[A-Za-z]:[\\\\\/]|\\\\\\\\)/', $path)
            : str_starts_with($path, '/');
        if (! $absolute) {
            return self::fail($isWindows ? 'Hãy nhập đường dẫn đầy đủ, ví dụ D:\\QLBH-Backups.' : 'Hãy nhập đường dẫn đầy đủ, bắt đầu bằng "/", ví dụ /mnt/data/qlbh-backups.');
        }
        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path) || str_contains($path, "\0")) {
            return self::fail('Đường dẫn không được chứa "..".');
        }
        if (self::isForbidden($path)) {
            return self::fail('Không được đặt sao lưu trong thư mục mã nguồn của website hoặc thư mục hệ thống. Hãy chọn thư mục khác (nên là ổ đĩa riêng).');
        }

        if (! is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        if (! is_dir($path) || ! is_writable($path)) {
            self::heal($path); // Ubuntu: dịch vụ nền tự tạo thư mục + cấp quyền, không cần gõ sudo
        }
        if (! is_dir($path)) {
            return self::fail('Không tạo được thư mục này. '.self::helperMessage().' '.self::permissionHint($path));
        }

        $probe = rtrim($path, '/\\').DIRECTORY_SEPARATOR.'.qlbh-write-test-'.bin2hex(random_bytes(4));
        $written = @file_put_contents($probe, 'ok');
        if ($written === false) {
            return self::fail('Thư mục có nhưng website không có quyền ghi vào đó. '.self::helperMessage().' '.self::permissionHint($path));
        }
        @unlink($probe);

        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        return [
            'ok' => true,
            'message' => 'Thư mục dùng được.',
            'path' => $path,
            'free_bytes' => $free === false ? null : (int) $free,
            'total_bytes' => $total === false ? null : (int) $total,
        ];
    }

    /** Thông tin hiển thị trên trang Sao lưu. */
    public static function summary(bool $withDisks = true): array
    {
        $path = self::directory();
        $custom = self::customDirectory();
        $exists = is_dir($path);
        $writable = $exists && is_writable($path);
        $free = $exists ? @disk_free_space($path) : false;
        $total = $exists ? @disk_total_space($path) : false;

        // Chuyển máy/cài lại: cấu hình trỏ tới thư mục chưa có trên máy mới -> tự nhờ dịch vụ nền tạo (không chờ, không chặn trang).
        if ($custom !== null && (! $exists || ! $writable)) {
            self::heal($path, false);
        }

        $error = null;
        if ($custom !== null && ! $exists) {
            $error = 'Thư mục sao lưu đã chọn hiện không truy cập được (ổ đĩa chưa gắn hoặc đã bị xóa). Sao lưu sẽ lỗi cho tới khi thư mục này sẵn sàng.';
        } elseif ($custom !== null && ! $writable) {
            $error = 'Website không có quyền ghi vào thư mục sao lưu đã chọn.';
        }

        return [
            'path' => $path,
            'default_path' => self::defaultDirectory(),
            'is_default' => $custom === null,
            'exists' => $exists,
            'writable' => $writable,
            'free_bytes' => $free === false ? null : (int) $free,
            'total_bytes' => $total === false ? null : (int) $total,
            'error' => $error,
            'os' => PHP_OS_FAMILY === 'Windows' ? 'windows' : 'linux',
            'disks' => $withDisks ? self::disks() : [],
        ];
    }

    /** Các ổ đĩa/điểm gắn nhận thấy trên máy chủ, kèm thư mục gợi ý. */
    public static function disks(): array
    {
        try {
            return PHP_OS_FAMILY === 'Windows' ? self::windowsDisks() : self::linuxDisks();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Tự sửa thư mục sao lưu thiếu/không ghi được bằng dịch vụ nền của root (Ubuntu). $wait=true: đợi tối đa ~10 giây.
     * Dùng khi kiểm tra thư mục, khi chạy sao lưu, và khi mở trang (không đợi) để chuyển máy/cài lại vẫn tự chạy.
     */
    public static function heal(string $path, bool $wait = true): bool
    {
        if (is_dir($path) && is_writable($path)) {
            return true;
        }
        if (! ServerNetwork::backupDirHelperReady()) {
            return false;
        }
        if (! $wait) {
            if (Cache::add('backup-dir-heal:'.md5($path), 1, 300)) {
                ServerNetwork::requestBackupDir($path);
            }

            return false;
        }
        if (! ServerNetwork::requestBackupDir($path)) {
            return false;
        }
        for ($i = 0; $i < 20; $i++) {
            usleep(500000);
            clearstatcache(true, $path);
            if (is_dir($path) && is_writable($path)) {
                return true;
            }
            $job = ServerNetwork::backupDirJob();
            if (($job['state'] ?? '') === 'error' && ($job['time'] ?? 0) >= time() - 15) {
                break;
            }
        }

        return false;
    }

    private static function helperMessage(): string
    {
        $job = ServerNetwork::backupDirJob();

        return ($job['state'] ?? '') === 'error' && ($job['time'] ?? 0) >= time() - 60 ? (string) ($job['message'] ?? '') : '';
    }

    /** Chuyển các tệp sao lưu từ thư mục cũ sang thư mục mới; trả về [số tệp đã chuyển, số tệp lỗi]. */
    public static function moveBackups(string $from, string $to): array
    {
        $moved = $failed = 0;
        $fromReal = realpath($from);
        $toReal = realpath($to);
        if (! $fromReal || ! $toReal || $fromReal === $toReal || ! is_dir($from)) {
            return [0, 0];
        }
        foreach (File::files($from) as $file) {
            if (! self::isBackupFilename($file->getFilename())) {
                continue;
            }
            $target = rtrim($to, '/\\').DIRECTORY_SEPARATOR.$file->getFilename();
            if (is_file($target)) {
                continue;
            }
            if (@copy($file->getPathname(), $target) && @filesize($target) === $file->getSize()) {
                @unlink($file->getPathname());
                $moved++;
            } else {
                @unlink($target);
                $failed++;
            }
        }

        return [$moved, $failed];
    }

    private static function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'path' => null, 'free_bytes' => null, 'total_bytes' => null];
    }

    private static function permissionHint(string $path): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return 'Kiểm tra ổ đĩa đã cắm/gắn và tài khoản chạy website có quyền ghi.';
        }
        if (ServerNetwork::backupDirHelperReady()) {
            return '';
        }
        $user = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data') : 'www-data';

        return 'Trên máy chủ chạy: sudo mkdir -p "'.$path.'" && sudo chown '.$user.':'.$user.' "'.$path.'"';
    }

    private static function isForbidden(string $path): bool
    {
        $normalize = fn (string $value) => strtolower(rtrim(str_replace('\\', '/', $value), '/'));
        $candidate = $normalize($path);
        $app = $normalize(base_path());
        $storage = $normalize(storage_path());

        if ($candidate === $app || (str_starts_with($candidate, $app.'/') && ! str_starts_with($candidate.'/', $storage.'/'))) {
            return true;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['', '/etc', '/proc', '/sys', '/dev', '/boot', '/bin', '/sbin', '/lib', '/usr', '/run', '/root'] as $blocked) {
                if ($candidate === $blocked || ($blocked !== '' && str_starts_with($candidate, $blocked.'/'))) {
                    return true;
                }
            }
        } elseif (preg_match('#^[a-z]:/(windows|program files)#', $candidate)) {
            return true;
        }

        return false;
    }

    private static function linuxDisks(): array
    {
        $lines = @file('/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [];
        $allowedTypes = ['ext2', 'ext3', 'ext4', 'xfs', 'btrfs', 'zfs', 'ntfs', 'ntfs3', 'fuseblk', 'exfat', 'vfat', 'f2fs', 'nfs', 'nfs4', 'cifs', 'overlay'];
        $skipPrefixes = ['/boot', '/snap', '/var/snap', '/var/lib/docker', '/var/lib/containers', '/run', '/sys', '/proc', '/dev', '/usr', '/etc'];
        $seen = [];
        $disks = [];
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', $line);
            if (count($parts) < 3) {
                continue;
            }
            [$device, $mount, $type] = $parts;
            $mount = preg_replace_callback('/\\\\([0-7]{3})/', fn ($m) => chr(octdec($m[1])), $mount);
            if (! in_array($type, $allowedTypes, true) || isset($seen[$mount])) {
                continue;
            }
            foreach ($skipPrefixes as $prefix) {
                if ($mount === $prefix || str_starts_with($mount, $prefix.'/')) {
                    continue 2;
                }
            }
            $total = @disk_total_space($mount);
            $free = @disk_free_space($mount);
            if ($total === false || $total < 1024 ** 3) {
                continue;
            }
            $seen[$mount] = true;
            $suggest = $mount === '/' ? '/var/backups/qlbh' : rtrim($mount, '/').'/qlbh-backups';
            $disks[] = [
                'label' => $mount === '/' ? 'Ổ hệ thống (/)' : $mount,
                'mount' => $mount,
                'device' => $device,
                'free_bytes' => $free === false ? null : (int) $free,
                'total_bytes' => (int) $total,
                'suggested_path' => $suggest,
                'is_system' => $mount === '/',
            ];
        }

        return $disks;
    }

    private static function windowsDisks(): array
    {
        $disks = [];
        foreach (range('C', 'Z') as $letter) {
            $root = $letter.':\\';
            if (! @is_dir($root)) {
                continue;
            }
            $total = @disk_total_space($root);
            $free = @disk_free_space($root);
            if ($total === false || $total <= 0) {
                continue;
            }
            $disks[] = [
                'label' => 'Ổ '.$letter.':',
                'mount' => $root,
                'device' => $letter.':',
                'free_bytes' => $free === false ? null : (int) $free,
                'total_bytes' => (int) $total,
                'suggested_path' => $letter.':\\QLBH-Backups',
                'is_system' => strtoupper($letter) === strtoupper(substr(base_path(), 0, 1)),
            ];
        }

        return $disks;
    }
}
