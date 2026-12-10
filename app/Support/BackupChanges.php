<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * Theo dõi "đã có thay đổi dữ liệu mà chưa được sao lưu" để:
 *  - sao lưu tự động chỉ chạy khi có thay đổi mới;
 *  - hộp tắt máy / khởi động lại tự tích sẵn "sao lưu trước khi tắt" khi còn thay đổi chưa sao lưu.
 *
 * DataVersion tăng số phiên bản của từng nhóm dữ liệu mỗi khi có INSERT/UPDATE/DELETE. Tổng các số phiên bản
 * (bỏ qua nhóm không phải dữ liệu bán hàng) là "dấu dữ liệu". Mỗi lần sao lưu xong, dấu lúc BẮT ĐẦU sao lưu được ghi lại;
 * dấu hiện tại khác dấu đã ghi nghĩa là có thay đổi chưa sao lưu (kể cả thay đổi xảy ra trong lúc đang sao lưu).
 */
class BackupChanges
{
    public const SETTING_MARKER = 'backup_data_marker';

    /** Nhóm không tính là thay đổi cần sao lưu (bản thân việc sao lưu cũng ghi cài đặt). */
    private const IGNORED_CHANNELS = ['settings', 'notifications', 'exports', 'backups'];

    /** Dấu dữ liệu hiện tại; null nếu không đọc được (chưa migrate, DB lỗi...). */
    public static function currentMarker(): ?int
    {
        $versions = DataVersion::all();
        if ($versions === []) {
            return null;
        }

        $sum = 0;
        foreach ($versions as $channel => $version) {
            if (! in_array($channel, self::IGNORED_CHANNELS, true)) {
                $sum += (int) $version;
            }
        }

        return $sum;
    }

    /** Ghi lại dấu của lần sao lưu vừa xong (truyền dấu lấy lúc BẮT ĐẦU sao lưu). */
    public static function remember(?int $marker): void
    {
        if ($marker === null) {
            return;
        }

        try {
            Setting::set(self::SETTING_MARKER, $marker);
        } catch (\Throwable) {
            // Không để lỗi ghi dấu làm hỏng việc sao lưu đã thành công.
        }
    }

    /** Có thay đổi dữ liệu chưa được sao lưu không. Không xác định được thì coi là có (an toàn hơn). */
    public static function hasPending(): bool
    {
        $current = self::currentMarker();
        $stored = setting(self::SETTING_MARKER);

        if ($current === null || $stored === null || $stored === '') {
            return true;
        }

        return (int) $stored !== $current;
    }
}
