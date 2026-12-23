<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Tìm gần đúng: không phân biệt hoa/thường + dấu tiếng Việt, đảo thứ tự từ,
 * gõ thiếu/sai/thừa 1-2 ký tự (iphon 15 -> iPhone 15, nguyen van a -> Nguyễn Văn An).
 */
class FuzzyMatcher
{
    public static function normalize(string $value): string
    {
        $value = Str::ascii(str_replace(['đ', 'Đ'], 'd', mb_strtolower($value)));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
    }

    /** @return array<int, string> */
    public static function tokens(string $term): array
    {
        return array_values(array_unique(array_filter(explode(' ', self::normalize($term)))));
    }

    /** Số lỗi cho phép theo độ dài từ khóa. */
    public static function tolerance(string $token): int
    {
        $len = strlen($token);

        // Từ có chữ số (đời máy, dung lượng, mã, model: 14, 128gb, a2894...) phải khớp đúng, không cho sai lệch:
        // nếu không "note 14" sẽ lẫn "note 13", "a1234" lẫn "a1235" và không phân biệt được kết quả.
        if (preg_match('/\d/', $token)) {
            return 0;
        }

        return $len >= 8 ? 2 : ($len >= 5 ? 1 : 0);
    }

    /**
     * Điểm khớp của $text với toàn bộ $tokens (mọi từ đều phải khớp), null nếu không khớp.
     * Điểm càng thấp càng sát (0 = chứa nguyên từ khóa).
     */
    public static function score(array $tokens, string $text): ?int
    {
        $normalized = self::normalize($text);
        if ($normalized === '' || $tokens === []) {
            return null;
        }
        $words = explode(' ', $normalized);
        $total = 0;

        foreach ($tokens as $token) {
            if (str_contains($normalized, $token)) {
                continue;
            }
            $tolerance = self::tolerance($token);
            if ($tolerance === 0) {
                return null;
            }
            $best = null;
            $length = strlen($token);
            foreach ($words as $word) {
                // so với cả từ lẫn phần đầu từ (gõ dở: "samsu" -> "samsung")
                $distance = min(
                    levenshtein($token, $word),
                    $length < strlen($word) ? levenshtein($token, substr($word, 0, $length)) : PHP_INT_MAX,
                );
                if ($distance <= $tolerance && ($best === null || $distance < $best)) {
                    $best = $distance;
                }
            }
            if ($best === null) {
                return null;
            }
            $total += $best;
        }

        return $total;
    }

    /** Các mẩu 3 ký tự dùng để lấy ứng viên từ DB khi cần tìm gần đúng. */
    public static function fragments(array $tokens): array
    {
        $fragments = [];
        foreach ($tokens as $token) {
            if (strlen($token) < 3) {
                $fragments[] = $token;
                continue;
            }
            $fragments[] = substr($token, 0, 3);
            $fragments[] = substr($token, -3);
            if (strlen($token) >= 7) {
                $fragments[] = substr($token, (int) (strlen($token) / 2) - 1, 3);
            }
        }

        return array_values(array_unique($fragments));
    }

    /**
     * Chỉ lấy bản ghi có đủ các từ tìm kiếm, bất kể thứ tự và cho phép bỏ qua
     * các từ nằm giữa tên (ví dụ: "cường lực 15 pro").
     * $columns phải là các cột thuộc chính query; quan hệ có thể được thêm
     * riêng bằng orWhereHas ở nơi gọi nếu cần.
     */
    public static function applyTokens($query, string $term, array $columns): void
    {
        foreach (self::tokens($term) as $token) {
            $variants = array_unique([$token, str_replace('d', 'đ', $token)]);
            $query->where(function ($match) use ($columns, $variants): void {
                foreach ($variants as $variant) {
                    $like = '%' . addcslashes($variant, '\\%_') . '%';
                    foreach ($columns as $column) {
                        $match->orWhere($column, 'like', $like);
                    }
                }
            });
        }
    }

    /**
     * Chuẩn hóa từng ký tự và nhớ vị trí ký tự gốc, để cắt đoạn trích đúng chỗ khớp trong chuỗi có dấu.
     *
     * @return array{0: string, 1: array<int, int>} [chuỗi đã chuẩn hóa, vị trí ký tự gốc của từng byte]
     */
    private static function normalizeWithMap(string $value): array
    {
        $normalized = '';
        $map = [];
        $length = mb_strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $piece = Str::ascii(str_replace(['đ', 'Đ'], 'd', mb_strtolower(mb_substr($value, $i, 1))));
            $piece = (string) preg_replace('/[^a-z0-9]+/', ' ', $piece);
            for ($j = 0, $n = strlen($piece); $j < $n; $j++) {
                $normalized .= $piece[$j];
                $map[] = $i;
            }
        }

        return [$normalized, $map];
    }

    /**
     * Đoạn trích của $value quanh chỗ khớp đầu tiên với các từ khóa (giữ nguyên dấu/hoa thường để tô đậm).
     * Chuỗi ngắn thì trả nguyên văn.
     */
    public static function snippet(string $value, array $tokens, int $radius = 36): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value) <= $radius * 2 + 8 || $tokens === []) {
            return $value;
        }

        [$normalized, $map] = self::normalizeWithMap($value);
        $position = null;
        foreach ($tokens as $token) {
            $found = strpos($normalized, $token);
            if ($found !== false && ($position === null || $found < $position)) {
                $position = $found;
            }
        }
        if ($position === null) {
            return mb_substr($value, 0, $radius * 2) . '…';
        }

        $center = $map[$position] ?? 0;
        $start = max(0, $center - $radius);
        $end = min(mb_strlen($value), $center + $radius);
        $text = mb_substr($value, $start, $end - $start);

        return ($start > 0 ? '…' : '') . trim($text) . ($end < mb_strlen($value) ? '…' : '');
    }

    /**
     * Độ liên quan của một bản ghi với cụm tìm kiếm. $fields là [nhãn => giá trị] hoặc danh sách cặp [nhãn, giá trị],
     * xếp theo mức ưu tiên giảm dần (tên/mã trước, từ khóa phụ sau). Điểm càng cao càng chính xác:
     *   1000 trùng nguyên giá trị (mã, SKU, SĐT...) · 900 bắt đầu bằng cụm · 800 cụm bắt đầu một từ · 700 chứa nguyên cụm
     *   520+ mọi từ đều là đầu từ · 420 mọi từ nằm trong giá trị · 300-350 các từ rải rác nhiều trường · <=200 gần đúng.
     * Trả về null nếu không khớp. 'field'/'value' là trường khớp tốt nhất, 'snippet' là đoạn trích có nội dung khớp.
     *
     * @return array{score: int, field: string, value: string, snippet: string}|null
     */
    public static function relevance(string $term, array $fields): ?array
    {
        $phrase = self::normalize($term);
        $tokens = self::tokens($term);
        if ($phrase === '' || $tokens === []) {
            return null;
        }

        $best = null;
        $joined = [];
        $firstField = null;
        $priority = 0;
        foreach ($fields as $label => $raw) {
            if (is_int($label) && is_array($raw) && count($raw) === 2) {
                [$label, $raw] = array_values($raw);
            }
            if ($raw === null || is_array($raw) || (is_object($raw) && ! method_exists($raw, '__toString'))) {
                continue;
            }
            $value = trim((string) $raw);
            if ($value === '') {
                continue;
            }
            $normalized = self::normalize($value);
            if ($normalized === '') {
                continue;
            }
            $joined[] = $normalized;
            $firstField ??= ['field' => (string) $label, 'value' => $value];
            $words = explode(' ', $normalized);
            $score = null;

            if ($normalized === $phrase) {
                $score = 1000;
            } elseif (str_starts_with($normalized, $phrase)) {
                $score = 900;
            } elseif (str_contains(' ' . $normalized, ' ' . $phrase)) {
                $score = 800;
            } elseif (str_contains($normalized, $phrase)) {
                $score = 700;
            } else {
                $prefixHits = 0;
                $contained = true;
                foreach ($tokens as $token) {
                    $isPrefix = false;
                    foreach ($words as $word) {
                        if (str_starts_with($word, $token)) {
                            $isPrefix = true;
                            break;
                        }
                    }
                    if ($isPrefix) {
                        $prefixHits++;
                    } elseif (! str_contains($normalized, $token)) {
                        $contained = false;
                        break;
                    }
                }
                if ($contained) {
                    $score = $prefixHits === count($tokens) ? 520 + min(60, $prefixHits * 10) : 420 + min(60, $prefixHits * 10);
                } else {
                    $fuzzy = self::score($tokens, $value);
                    if ($fuzzy !== null) {
                        $score = max(60, 200 - $fuzzy * 40);
                    }
                }
            }

            if ($score !== null) {
                $score -= min(45, $priority * 5);
                if ($best === null || $score > $best['score']) {
                    $best = ['score' => $score, 'field' => (string) $label, 'value' => $value];
                }
            }
            $priority++;
        }

        if ($best === null && $joined !== []) {
            // Các từ nằm rải ở nhiều trường (vd. thương hiệu ở một trường, kiểu máy ở trường khác).
            $all = implode(' ', $joined);
            $allWords = explode(' ', $all);
            $ok = true;
            $prefixHits = 0;
            foreach ($tokens as $token) {
                if (! str_contains($all, $token)) {
                    $ok = false;
                    break;
                }
                foreach ($allWords as $word) {
                    if (str_starts_with($word, $token)) {
                        $prefixHits++;
                        break;
                    }
                }
            }
            if ($ok && $firstField !== null) {
                $best = [
                    'score' => ($prefixHits === count($tokens) ? 350 : 300),
                    'field' => $firstField['field'],
                    'value' => $firstField['value'],
                ];
            }
        }

        if ($best === null) {
            return null;
        }

        $best['snippet'] = self::snippet($best['value'], $tokens);

        return $best;
    }

    /**
     * Xếp danh sách kết quả theo độ chính xác giảm dần (bằng điểm thì giữ thứ tự gốc) và gắn thông tin trường khớp
     * vào thuộc tính `search_match` ({field, snippet}) để giao diện hiển thị nội dung tìm thấy.
     * $fields nhận từng phần tử và trả về danh sách trường. Phần tử không tính được điểm xếp cuối.
     */
    public static function rank($items, string $term, callable $fields, ?int $limit = null)
    {
        $ranked = collect($items)->values()->map(function ($item, int $index) use ($term, $fields) {
            $relevance = self::relevance($term, $fields($item));
            if ($relevance !== null) {
                $match = ['field' => $relevance['field'], 'snippet' => $relevance['snippet']];
                if (is_object($item) && method_exists($item, 'setAttribute')) {
                    $item->setAttribute('search_match', $match);
                } elseif (is_array($item)) {
                    $item['search_match'] = $match;
                }
            }

            return ['item' => $item, 'score' => $relevance['score'] ?? 0, 'index' => $index];
        });

        // Đã có kết quả khớp đủ từ khóa (>= 300 điểm) thì bỏ các kết quả chỉ "gần giống" (60-200 điểm) để danh sách không bị loãng.
        $hasStrong = $ranked->contains(fn ($row) => $row['score'] >= 300);
        if ($hasStrong) {
            $ranked = $ranked->reject(fn ($row) => $row['score'] > 0 && $row['score'] <= 200);
        }

        $ranked = $ranked->sort(fn ($a, $b) => [$b['score'], $a['index']] <=> [$a['score'], $b['index']])
            ->pluck('item')->values();

        return $limit !== null ? $ranked->take($limit)->values() : $ranked;
    }
}
