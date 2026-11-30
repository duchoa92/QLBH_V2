<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\CameraPlatform;
use Illuminate\Console\Command;

class SyncCameraPlatform extends Command
{
    protected $signature = 'camera-platform:sync
        {--stop : Dừng dịch vụ camera bất kể cài đặt}
        {--status : Chỉ in trạng thái mong muốn, không thay đổi gì}
        {--check : Không thay đổi gì; thoát với mã 0 nếu Cài đặt yêu cầu chạy, mã 10 nếu yêu cầu dừng}';

    protected $description = 'Khởi chạy hoặc dừng nền tảng camera (nhận diện + đếm khách) theo Cài đặt';

    public function handle(): int
    {
        if ($this->option('check')) {
            return CameraPlatform::desired() ? self::SUCCESS : 10;
        }

        if ($this->option('status')) {
            $this->line(CameraPlatform::desired() ? 'Cài đặt yêu cầu: CHẠY' : 'Cài đặt yêu cầu: DỪNG');
            $this->line(CameraPlatform::workerReachable() ? 'Worker: đang chạy' : 'Worker: không chạy');

            return self::SUCCESS;
        }

        if ($this->option('stop')) {
            $result = CameraPlatform::control('stop');
            $this->line($result['ok'] || ! $result['installed'] ? 'Đã dừng nền tảng camera.' : 'Không dừng được: '.$result['output']);

            return $result['ok'] || ! $result['installed'] ? self::SUCCESS : self::FAILURE;
        }

        $result = CameraPlatform::sync();
        if ($result['ok']) {
            $this->info($result['state'] === 'running' ? 'Nền tảng camera đang chạy.' : 'Nền tảng camera đang dừng (nhận diện hoặc camera cửa đang tắt, hoặc chưa có camera).');

            return self::SUCCESS;
        }
        $this->error((string) $result['message']);

        return self::FAILURE;
    }
}
