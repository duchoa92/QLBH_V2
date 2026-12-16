<?php

namespace App\Support;

/**
 * Xếp kết quả tìm kiếm theo độ chính xác (khớp nguyên mã/tên → bắt đầu bằng → chứa cụm → các từ rải rác → gần đúng)
 * và gắn `search_match` {field, snippet} để giao diện hiện nội dung tìm thấy.
 */
class SearchRanking
{
    /** Sản phẩm (tên → mã → model → mã vạch/SKU biến thể → từ khóa → thương hiệu/danh mục → IMEI → mô tả). */
    public static function products($products, string $term, ?int $limit = null)
    {
        return FuzzyMatcher::rank($products, $term, function ($product): array {
            $fields = [
                ['Tên', $product->name],
                ['SKU', $product->sku],
                ['Model', $product->model],
            ];
            if ($product->relationLoaded('variants')) {
                foreach ($product->variants as $variant) {
                    $fields[] = ['Mã vạch', $variant->barcode];
                    $fields[] = ['SKU biến thể', $variant->sku];
                }
            }
            $fields[] = ['Từ khóa', $product->search_keywords];
            if ($product->relationLoaded('brand')) {
                $fields[] = ['Thương hiệu', $product->brand?->name];
            }
            if ($product->relationLoaded('category')) {
                $fields[] = ['Danh mục', $product->category?->name];
            }
            if ($product->relationLoaded('imeis')) {
                foreach ($product->imeis as $imei) {
                    $fields[] = ['IMEI', $imei->imei];
                    $fields[] = ['Serial', $imei->serial];
                }
            }
            $fields[] = ['Mô tả', mb_substr((string) $product->description, 0, 3000)];

            return $fields;
        }, $limit);
    }

    /** Khách hàng (tên → SĐT → mã → CCCD → email → địa chỉ). */
    public static function customers($customers, string $term, ?int $limit = null)
    {
        return FuzzyMatcher::rank($customers, $term, fn ($customer): array => [
            ['Tên', $customer->full_name],
            ['SĐT', $customer->phone],
            ['Mã', $customer->code],
            ['CCCD', $customer->cccd],
            ['Email', $customer->email],
            ['Địa chỉ', $customer->address],
        ], $limit);
    }

    /** Nhà cung cấp (tên → SĐT → mã → email → người liên hệ → địa chỉ). */
    public static function suppliers($suppliers, string $term, ?int $limit = null)
    {
        return FuzzyMatcher::rank($suppliers, $term, fn ($supplier): array => [
            ['Tên', $supplier->name],
            ['SĐT', $supplier->phone],
            ['Mã', $supplier->code],
            ['Email', $supplier->email],
            ['Người liên hệ', $supplier->contact_person],
            ['Địa chỉ', $supplier->address],
        ], $limit);
    }
}
