<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * Tự xóa bản sao lưu cục bộ quá cũ (cài đặt backup_retention_enabled / backup_retention_days).
 * Luôn giữ lại tối thiểu KEEP_MIN bản mới nhất, kể cả khi chúng đã quá hạn, để không bao giờ xóa hết bản sao lưu.
 */
class BackupRetention
{
    public const KEEP_MIN = 3;

    private const FILENAME_PATTERN = '/^backup_(\d{4}-\d{2}-\d{2})_(\d{2})-(\d{2})-(\d{2})(?:-\d{6})?\.zip$/';

    /** @return int số tệp đã xóa */
    public static function apply(?string $exceptPath = null): int
    {
        if (! filter_var(setting('backup_retention_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return 0;
        }

        $days = max(1, (int) setting('backup_retention_days', 90));
        $directory = BackupLocation::directory();
        if (! is_dir($directory)) {
            return 0;
        }

        $files = collect(File::files($directory))
            ->filter(fn ($file) => preg_match(self::FILENAME_PATTERN, $file->getFilename()))
            ->sortByDesc(fn ($file) => $file->getFilename())
            ->values();

        $cutoff = now()->subDays($days);
        $exceptReal = $exceptPath ? realpath($exceptPath) : false;
        $deleted = 0;

        foreach ($files as $index => $file) {
            if ($index < self::KEEP_MIN) {
                continue;
            }
            if ($exceptReal && realpath($file->getPathname()) === $exceptReal) {
                continue;
            }
            if (self::createdAt($file->getFilename(), $file->getMTime())->lt($cutoff) && @File::delete($file->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private static function createdAt(string $name, int $fallbackTimestamp): Carbon
    {
        if (preg_match(self::FILENAME_PATTERN, $name, $m)) {
            try {
                return Carbon::createFromFormat('Y-m-d H:i:s', $m[1].' '.$m[2].':'.$m[3].':'.$m[4]);
            } catch (\Throwable) {
            }
        }

        return Carbon::createFromTimestamp($fallbackTimestamp);
    }
}
