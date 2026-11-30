<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\CameraPlatform;
use Illuminate\Console\Command;

/**
 * Canh chừng nhẹ cho nền tảng camera, chạy từ lịch chạy nền (vài phút một lần).
 * Chỉ làm khi trạng thái thực tế lệch với Cài đặt trên web:
 *  - Cài đặt bật + có camera mà dịch vụ không chạy (vừa khởi động máy, dịch vụ chết) => khởi chạy.
 *  - Cài đặt tắt mà dịch vụ vẫn chạy => dừng.
 * Đúng trạng thái thì không làm gì (không nạp lại cấu hình, không động đến camera).
 */
class WatchCameraPlatform extends Command
{
    protected $signature = 'camera-platform:watch';

    protected $description = 'Đưa nền tảng camera về đúng trạng thái theo Cài đặt nếu đang lệch (nhẹ, dùng cho lịch chạy nền)';

    public function handle(): int
    {
        $running = CameraPlatform::workerReachable();
        $desired = CameraPlatform::desired();

        if ($desired === $running) {
            return self::SUCCESS;
        }

        if ($desired) {
            $result = CameraPlatform::sync();
            if (! $result['ok']) {
                // Chưa cài nền tảng camera cũng rơi vào đây: ghi nhẹ, không coi là lỗi của lịch chạy.
                $this->warn((string) $result['message']);
            }

            return self::SUCCESS;
        }

        CameraPlatform::control('stop');

        return self::SUCCESS;
    }
}
