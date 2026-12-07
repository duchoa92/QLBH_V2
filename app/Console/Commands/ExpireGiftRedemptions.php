<?php

namespace App\Console\Commands;

use App\Services\Portal\GiftRedemptionService;
use Illuminate\Console\Command;

class ExpireGiftRedemptions extends Command
{
    protected $signature = 'portal:expire-redemptions';

    protected $description = 'Trả điểm cho các quà khách đã giữ nhưng quá hạn chưa đến nhận';

    public function handle(GiftRedemptionService $gifts): int
    {
        $this->info('Đã hết hạn '.$gifts->expireDue().' lượt giữ quà.');

        return self::SUCCESS;
    }
}
