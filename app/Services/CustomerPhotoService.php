<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Ảnh đại diện và ảnh CCCD của khách. Lưu trên disk riêng tư (storage/app/private, đã nằm trong bản sao lưu),
 * chỉ xem được qua route có kiểm tra quyền.
 */
class CustomerPhotoService
{
    /** Tên trường gửi lên => loại ảnh trong bảng customer_images. */
    private const FIELDS = [
        'avatar' => 'portrait',
        // Ảnh gốc của avatar, giữ lại để chỉnh khung mặt lại mà không bị vỡ hình.
        'avatar_source' => 'other',
        'cccd_front' => 'cccd_front',
        'cccd_back' => 'cccd_back',
    ];

    public static function rules(): array
    {
        $image = ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

        return [
            'avatar' => $image,
            'avatar_source' => $image,
            'cccd_front' => $image,
            'cccd_back' => $image,
            'remove_avatar' => ['nullable', 'boolean'],
            'remove_cccd_front' => ['nullable', 'boolean'],
            'remove_cccd_back' => ['nullable', 'boolean'],
        ];
    }

    /** Các khóa ảnh không phải cột của bảng customers. */
    public static function inputKeys(): array
    {
        return array_keys(self::rules());
    }

    public function sync(Customer $customer, Request $request): void
    {
        $changed = false;

        foreach (self::FIELDS as $field => $type) {
            $file = $request->file($field);
            $removeFlag = $field === 'avatar_source' ? 'remove_avatar' : 'remove_'.$field;

            if (! $file && ! $request->boolean($removeFlag)) {
                continue;
            }

            $path = $file?->store("customer-photos/{$customer->id}", 'local');
            $this->deleteType($customer, $type);
            $changed = true;

            if ($path) {
                CustomerImage::create([
                    'customer_id' => $customer->id,
                    'type' => $type,
                    'path' => $path,
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'is_primary' => $type === 'portrait',
                    'uploaded_by' => $request->user()?->id,
                ]);
            }
        }

        // Để danh sách khách hàng nhận biết có thay đổi.
        if ($changed) {
            $customer->touch();
        }
    }

    public function deleteAll(Customer $customer): void
    {
        foreach (self::FIELDS as $type) {
            $this->deleteType($customer, $type);
        }
    }

    /** @return array<string, string|null> */
    public function urls(Customer $customer): array
    {
        $images = $customer->images->sortByDesc('id');

        return collect(self::FIELDS)->map(function (string $type) use ($customer, $images): ?string {
            $image = $images->firstWhere('type', $type);

            return $image ? $this->url($customer, $image) : null;
        })->all();
    }

    public function url(Customer $customer, CustomerImage $image): string
    {
        return route('customers.photos.show', [$customer->id, $image->id], false);
    }

    private function deleteType(Customer $customer, string $type): void
    {
        CustomerImage::where('customer_id', $customer->id)->where('type', $type)->get()
            ->each(function (CustomerImage $image): void {
                // Ảnh cũ (nếu có) từng được lưu ở disk public.
                Storage::disk('local')->delete($image->path);
                Storage::disk('public')->delete($image->path);
                $image->delete();
            });
    }
}
