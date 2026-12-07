<?php

namespace App\Services\Portal;

use App\Models\Customer;
use App\Models\CustomerPoint;
use App\Models\GiftRedemption;
use App\Models\RewardGift;
use App\Support\PortalAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Giữ quà -> nhận tại quầy. Khi khách giữ quà, điểm CHƯA bị trừ nhưng không dùng lại được cho quà khác;
 * chỉ khi nhân viên xác nhận khách đến nhận thì mới trừ điểm, trừ tồn kho và ghi lịch sử điểm.
 */
class GiftRedemptionService
{
    /** Điểm đang bị giữ cho các quà chưa nhận và chưa hết hạn. */
    public function reservedPoints(int $customerId): int
    {
        return (int) GiftRedemption::query()
            ->where('customer_id', $customerId)
            ->where('status', 'reserved')
            ->where('expires_at', '>', now())
            ->sum('points');
    }

    public function availablePoints(Customer $customer): int
    {
        return max(0, (int) floor((float) $customer->point_balance) - $this->reservedPoints((int) $customer->id));
    }

    public function expireDue(): int
    {
        return GiftRedemption::query()
            ->where('status', 'reserved')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }

    public function reserve(Customer $customer, RewardGift $gift, string $channel): GiftRedemption
    {
        return DB::transaction(function () use ($customer, $gift, $channel): GiftRedemption {
            $lockedCustomer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $lockedGift = RewardGift::query()->lockForUpdate()->findOrFail($gift->id);

            $isOffered = RewardGift::query()->available()->whereKey($lockedGift->id)->exists();
            if (! $isOffered) {
                throw new RuntimeException('Quà này hiện không còn để đổi.');
            }
            if ($lockedGift->stock !== null) {
                $held = GiftRedemption::query()->where('gift_id', $lockedGift->id)->where('status', 'reserved')->where('expires_at', '>', now())->count();
                if ((int) $lockedGift->stock - $held <= 0) {
                    throw new RuntimeException('Quà này đã hết.');
                }
            }
            if ($lockedGift->per_customer_limit !== null) {
                $used = GiftRedemption::query()->where('customer_id', $lockedCustomer->id)->where('gift_id', $lockedGift->id)
                    ->whereIn('status', ['reserved', 'fulfilled'])->count();
                if ($used >= (int) $lockedGift->per_customer_limit) {
                    throw new RuntimeException('Bạn đã đổi quà này đủ số lần cho phép.');
                }
            }
            if ($this->availablePoints($lockedCustomer) < (int) $lockedGift->points_cost) {
                throw new RuntimeException('Bạn chưa đủ điểm khả dụng để đổi quà này.');
            }

            return GiftRedemption::query()->create([
                'customer_id' => $lockedCustomer->id,
                'gift_id' => $lockedGift->id,
                'points' => (int) $lockedGift->points_cost,
                'code' => $this->newCode(),
                'status' => 'reserved',
                'channel' => $channel,
                'reserved_at' => now(),
                'expires_at' => now()->addDays(PortalAccess::holdDays()),
            ]);
        });
    }

    public function cancel(GiftRedemption $redemption, string $reason): void
    {
        DB::transaction(function () use ($redemption, $reason): void {
            $locked = GiftRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if ($locked->status !== 'reserved') {
                throw new RuntimeException('Quà này không còn ở trạng thái đang giữ.');
            }
            $locked->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255)]);
        });
    }

    /** Nhân viên xác nhận khách đã đến nhận quà: lúc này mới trừ điểm. */
    public function fulfil(GiftRedemption $redemption, int $userId, string $method): void
    {
        DB::transaction(function () use ($redemption, $userId, $method): void {
            $locked = GiftRedemption::query()->lockForUpdate()->findOrFail($redemption->id);
            if ($locked->status !== 'reserved') {
                throw new RuntimeException('Quà này đã được xử lý hoặc đã bị hủy.');
            }
            if ($locked->expires_at->isPast()) {
                $locked->update(['status' => 'expired']);
                throw new RuntimeException('Quà đã hết hạn giữ. Khách cần đặt lại.');
            }
            $customer = Customer::withTrashed()->lockForUpdate()->findOrFail($locked->customer_id);
            if ((float) $customer->point_balance + 0.0001 < $locked->points) {
                throw new RuntimeException('Điểm hiện tại của khách không đủ (có thể đã dùng ở hóa đơn khác).');
            }
            $gift = RewardGift::query()->lockForUpdate()->find($locked->gift_id);
            if ($gift && $gift->stock !== null) {
                if ((int) $gift->stock <= 0) {
                    throw new RuntimeException('Quà đã hết trong kho.');
                }
                $gift->decrement('stock');
            }

            $customer->decrement('point_balance', $locked->points);
            CustomerPoint::query()->create([
                'customer_id' => $customer->id,
                'type' => 'redeem',
                'points' => $locked->points,
                'source_type' => GiftRedemption::class,
                'source_id' => $locked->id,
                'note' => 'Đổi quà: '.($gift?->name ?? 'Quà tặng').' (mã '.$locked->code.')',
            ]);
            $locked->update([
                'status' => 'fulfilled',
                'fulfilled_at' => now(),
                'fulfilled_by' => $userId,
                'verify_method' => $method,
            ]);
        });
    }

    private function newCode(): string
    {
        do {
            $code = 'QT-'.random_int(1000, 9999).Str::upper(Str::random(1));
        } while (GiftRedemption::query()->where('code', $code)->exists());

        return $code;
    }
}
