<?php

namespace App\Support;

use Illuminate\Support\Str;

class ProductImportColumns
{
    public const HEADINGS = [
        'STT',
        'Tên sản phẩm*',
        'SKU',
        'Model',
        'Danh mục*',
        'Thương hiệu',
        'Giá bán*',
        'Giá nhập',
        'Tồn kho',
        'Đơn vị tính',
        'Loại sản phẩm',
        'Biến thể',
        'Trạng thái',
        'Ảnh',
        'Mô tả',
        'Từ khóa / dòng máy tương thích',
    ];

    /** Giới hạn biến thể trong một ô (tránh sinh quá nhiều tổ hợp). */
    public const MAX_VARIANT_ATTRIBUTES = 5;
    public const MAX_VARIANT_COMBINATIONS = 200;
    private const MAX_VARIANT_TEXT = 255;

    /** Cột bắt buộc phải có trong file (field => tên hiển thị). */
    public const REQUIRED = [
        'name' => 'Tên sản phẩm',
        'category' => 'Danh mục',
        'sell_price' => 'Giá bán',
    ];

    private const ALIASES = [
        'name' => ['ten san pham', 'ten hang hoa', 'name', 'product name'],
        'sku' => ['sku', 'ma sku', 'ma san pham'],
        'model' => ['model', 'ma model', 'barcode', 'ma vach'],
        'category' => ['danh muc', 'category'],
        'brand' => ['thuong hieu', 'brand', 'hang'],
        'sell_price' => ['gia ban', 'sell price', 'price'],
        'cost_price' => ['gia nhap', 'gia von', 'cost price'],
        'stock' => ['ton kho', 'stock'],
        'unit' => ['don vi tinh', 'unit'],
        'type' => ['loai san pham', 'loai', 'product type'],
        'variants' => ['bien the', 'variants', 'variant', 'thuoc tinh', 'thuoc tinh bien the'],
        'active' => ['trang thai', 'kich hoat', 'is active', 'active'],
        'image' => ['anh', 'image', 'hinh anh'],
        'description' => ['mo ta', 'description'],
        'search_keywords' => ['Từ khóa / dòng máy tương thích', 'ma tuong thich', 'tu khoa tim kiem', 'tu khoa', 'search keywords'],
    ];

    /**
     * Cột cũ không còn trong file mẫu nhưng vẫn đọc được để file xuất/mẫu phiên bản trước nhập lại bình thường.
     * "Có IMEI" trùng với "Loại sản phẩm = imei" nên đã bỏ khỏi file mẫu.
     */
    private const LEGACY_ALIASES = [
        'manage_stock_by_serial' => ['co imei', 'imei', 'quan ly imei', 'quan ly serial'],
    ];

    /**
     * Đọc ô "Biến thể": các thuộc tính cách nhau bằng dấu ";", tên và giá trị cách nhau bằng ":",
     * các giá trị cách nhau bằng "|". Vd. "Màu: Đen|Trắng; Dung lượng: 128GB|256GB" → hệ thống tự sinh
     * mọi tổ hợp (Đen/128GB, Đen/256GB, Trắng/128GB, Trắng/256GB) giống form thêm sản phẩm.
     *
     * @return array{groups: array<int, array{name: string, value: array<int, string>}>, error: ?string}
     */
    public static function parseVariants(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return ['groups' => [], 'error' => null];
        }

        $groups = [];
        $seenNames = [];

        foreach (preg_split('/[;；\r\n]+/u', $text) ?: [] as $segment) {
            $segment = trim($segment);

            if ($segment === '') {
                continue;
            }

            $parts = preg_split('/[:：]/u', $segment, 2);

            if (count($parts) < 2) {
                return self::variantError('thiếu dấu ":" ở "' . $segment . '" (cần dạng Tên thuộc tính: giá trị 1|giá trị 2)');
            }

            $name = self::collapse($parts[0]);

            if ($name === '') {
                return self::variantError('thiếu tên thuộc tính ở "' . $segment . '"');
            }

            if (mb_strlen($name) > self::MAX_VARIANT_TEXT) {
                return self::variantError('tên thuộc tính "' . mb_substr($name, 0, 30) . '…" quá dài');
            }

            $nameKey = mb_strtolower($name);

            if (isset($seenNames[$nameKey])) {
                return self::variantError('thuộc tính "' . $name . '" bị lặp');
            }

            $seenNames[$nameKey] = true;

            $values = [];

            foreach (preg_split('/\|/u', $parts[1]) ?: [] as $value) {
                $value = self::collapse($value);

                if ($value === '') {
                    continue;
                }

                if (mb_strlen($value) > self::MAX_VARIANT_TEXT) {
                    return self::variantError('giá trị "' . mb_substr($value, 0, 30) . '…" quá dài');
                }

                $values[mb_strtolower($value)] ??= $value;
            }

            if ($values === []) {
                return self::variantError('thuộc tính "' . $name . '" chưa có giá trị');
            }

            $groups[] = ['name' => $name, 'value' => array_values($values)];
        }

        if ($groups === []) {
            return ['groups' => [], 'error' => null];
        }

        if (count($groups) > self::MAX_VARIANT_ATTRIBUTES) {
            return self::variantError('tối đa ' . self::MAX_VARIANT_ATTRIBUTES . ' thuộc tính');
        }

        $combinations = array_product(array_map(fn (array $group) => count($group['value']), $groups));

        if ($combinations > self::MAX_VARIANT_COMBINATIONS) {
            return self::variantError('sinh ra ' . $combinations . ' biến thể, tối đa ' . self::MAX_VARIANT_COMBINATIONS . ' biến thể mỗi sản phẩm');
        }

        return ['groups' => $groups, 'error' => null];
    }

    /**
     * Ngược lại với parseVariants: từ các biến thể đang có của sản phẩm dựng lại ô "Biến thể" để file xuất
     * nhập lại được y nguyên. Chỉ tính biến thể đang kinh doanh.
     *
     * @param iterable<int, \App\Models\ProductVariant> $variants
     */
    public static function formatVariants(iterable $variants): string
    {
        $groups = [];

        foreach ($variants as $variant) {
            if (! $variant->is_active) {
                continue;
            }

            foreach ((array) ($variant->attributes ?? []) as $key => $attribute) {
                if (is_array($attribute)) {
                    $name = $attribute['name'] ?? $attribute['key'] ?? (is_string($key) ? $key : '');
                    $value = $attribute['value'] ?? $attribute['label'] ?? '';
                } else {
                    $name = is_string($key) ? $key : '';
                    $value = $attribute;
                }

                if (is_array($value)) {
                    $value = implode(' ', array_map('strval', $value));
                }

                $name = self::sanitizeVariantPart((string) $name, true);
                $value = self::sanitizeVariantPart((string) $value, false);

                if ($name === '' || $value === '') {
                    continue;
                }

                $nameKey = mb_strtolower($name);
                $groups[$nameKey]['name'] ??= $name;
                $groups[$nameKey]['values'][mb_strtolower($value)] ??= $value;
            }
        }

        return collect($groups)
            ->map(fn (array $group) => $group['name'] . ': ' . implode('|', $group['values']))
            ->implode('; ');
    }

    /** Chuỗi chuẩn của các nhóm đã đọc (cùng dạng với formatVariants). */
    public static function variantsToText(array $groups): string
    {
        return collect($groups)
            ->map(fn (array $group) => $group['name'] . ': ' . implode('|', $group['value']))
            ->implode('; ');
    }

    /** Bỏ ký tự phân cách để chuỗi xuất ra luôn đọc lại đúng (":" ";" "|" trong tên/giá trị thành khoảng trắng). */
    private static function sanitizeVariantPart(string $text, bool $isName): string
    {
        $text = preg_replace($isName ? '/[:：;；|\r\n]+/u' : '/[;；|\r\n]+/u', ' ', $text) ?? $text;

        return self::collapse($text);
    }

    private static function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** @return array{groups: array, error: string} */
    private static function variantError(string $message): array
    {
        return ['groups' => [], 'error' => 'Cột "Biến thể" không hợp lệ: ' . $message];
    }

    public static function headingsWithError(): array
    {
        // Cột đầu của file lỗi là số dòng trong file gốc (để người dùng tìm lại), không phải STT.
        return [
            'Dòng trong file gốc',
            ...array_slice(self::HEADINGS, 1),
            'Lỗi',
        ];
    }

    /**
     * File không có dòng tiêu đề (dữ liệu bắt đầu ngay dòng 1): đọc theo thứ tự cột của file mẫu.
     * Có cột STT đầu tiên (ô đầu là số thứ tự, ô thứ hai là chữ) thì lệch một cột.
     *
     * @return array{0: int, 1: array<string, int>}|null [-1 (không có dòng tiêu đề), bản đồ cột]; null nếu file trống/quá ít cột
     */
    public static function headerlessMap(array $rows): ?array
    {
        foreach ($rows as $row) {
            $row = array_values((array) $row);

            if (! array_filter($row, fn ($cell) => $cell !== null && trim((string) $cell) !== '')) {
                continue;
            }

            if (count($row) < 3) {
                return null;
            }

            $first = trim((string) ($row[0] ?? ''));
            $second = trim((string) ($row[1] ?? ''));
            $offset = preg_match('/^\d{1,5}(\.0+)?$/', $first) && $second !== '' && ! is_numeric($second) ? 1 : 0;

            $map = [];

            foreach (array_keys(self::ALIASES) as $position => $field) {
                $map[$field] = $position + $offset;
            }

            return [-1, $map];
        }

        return null;
    }

    public static function headerMap(array $header): array
    {
        $normalizedHeader = [];

        foreach ($header as $index => $heading) {
            $key = self::normalizeHeader($heading);

            // Cột trùng tên: lấy cột xuất hiện đầu tiên.
            if ($key !== '' && ! array_key_exists($key, $normalizedHeader)) {
                $normalizedHeader[$key] = $index;
            }
        }

        $map = [];

        foreach ([...self::ALIASES, ...self::LEGACY_ALIASES] as $field => $aliases) {
            foreach ($aliases as $alias) {
                $key = self::normalizeHeader($alias);

                if (array_key_exists($key, $normalizedHeader)) {
                    $map[$field] = $normalizedHeader[$key];
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * Tìm dòng tiêu đề trong 10 dòng đầu (cho phép có dòng trống/tiêu đề phía trên).
     *
     * @return array{0: int, 1: array<string, int>}|null [chỉ số dòng, bản đồ cột]
     */
    public static function detectHeader(array $rows): ?array
    {
        foreach (array_slice($rows, 0, 10, true) as $index => $row) {
            $map = self::headerMap(array_values((array) $row));

            // SKU không bắt buộc (để trống thì hệ thống tự tạo) nên dòng tiêu đề cần "Tên" và một cột đặc trưng khác.
            if (isset($map['name']) && (isset($map['sku']) || isset($map['category']) || isset($map['sell_price']))) {
                return [(int) $index, $map];
            }
        }

        return null;
    }

    /** @return array<int, string> Tên hiển thị của các cột bắt buộc còn thiếu. */
    public static function missingRequired(array $headerMap): array
    {
        $missing = [];

        foreach (self::REQUIRED as $field => $label) {
            if (! isset($headerMap[$field])) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    public static function raw(array $row, array $headerMap, string $field): mixed
    {
        $index = $headerMap[$field] ?? null;

        return $index === null ? null : ($row[$index] ?? null);
    }

    public static function value(array $row, array $headerMap, string $field): string
    {
        $value = self::raw($row, $headerMap, $field);

        if ($value === null) {
            return '';
        }

        if (is_float($value)) {
            return self::floatToString($value);
        }

        return trim((string) $value);
    }

    /** 6.5E+5 / 650000.0 → "650000"; 12.5 → "12.5" (không dùng ký hiệu khoa học). */
    public static function floatToString(float $value): string
    {
        if (floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    /**
     * Chuẩn hóa số nhập kiểu Việt Nam. Ô số của Excel (int/float) giữ nguyên;
     * chỉ ô chữ mới được hiểu dấu chấm là phân cách hàng nghìn:
     *   "650.000" → 650000, "1.250.000,5" → 1250000.5, "650,000" → 650000, "5,5" → 5.5
     * Chuỗi không đọc được trả về nguyên văn để bước kiểm tra báo lỗi.
     */
    public static function normalizeNumber(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }

        if (is_int($raw) || is_float($raw)) {
            return is_float($raw) ? self::floatToString($raw) : (string) $raw;
        }

        $text = trim((string) $raw);
        $text = preg_replace('/[\s\x{00A0}]+/u', '', $text) ?? $text;
        $text = preg_replace('/(vnđ|vnd|đ|₫)$/iu', '', $text) ?? $text;

        if ($text === '') {
            return '';
        }

        if (preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+(,\d+)?$/', $text)) {
            return str_replace(',', '.', str_replace('.', '', $text));
        }

        if (preg_match('/^-?[1-9]\d{0,2}(,\d{3})+(\.\d+)?$/', $text)) {
            return str_replace(',', '', $text);
        }

        if (preg_match('/^-?\d+,\d{1,2}$/', $text)) {
            return str_replace(',', '.', $text);
        }

        return $text;
    }

    public static function normalizeHeader(mixed $value): string
    {
        return preg_replace(
            '/[^a-z0-9]+/',
            '',
            Str::lower(Str::ascii((string) $value))
        ) ?? '';
    }
}
