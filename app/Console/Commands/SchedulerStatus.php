<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SchedulerStatus extends Command
{
    protected $signature = 'scheduler:status';

    protected $description = 'In số giây từ lần chạy lịch nền gần nhất (nhịp tim); -1 nếu chưa có';

    public function handle(): int
    {
        $last = Cache::get('scheduler.heartbeat');
        $this->line($last ? (string) (time() - (int) $last) : '-1');

        return self::SUCCESS;
    }
}
