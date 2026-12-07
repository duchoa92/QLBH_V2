<?php

namespace App\Services\Portal;

use App\Models\CustomerFaceProfile;
use App\Support\DoorCameraAccess;
use App\Support\FaceMatcher;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Tính vector khuôn mặt (dịch vụ Camera Intelligence tự host) và tìm khách khớp, dùng chung ngưỡng với POS. */
class PortalFaceService
{
    public function enabled(): bool
    {
        return filter_var(setting('face_recognition_enabled', false), FILTER_VALIDATE_BOOLEAN)
            && filter_var(setting('portal_face_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<int, string>  $images  ảnh dạng data URL
     * @return array<int, array<int, float>>
     */
    public function descriptors(array $images): array
    {
        try {
            $response = Http::timeout(25)
                ->withHeaders(['X-Camera-Key' => DoorCameraAccess::ensureKey()])
                ->post(rtrim((string) config('camera_intelligence.service_url'), '/').'/enroll', ['images' => array_values($images)]);
        } catch (\Throwable) {
            throw new RuntimeException('Dịch vụ nhận diện khuôn mặt chưa sẵn sàng. Vui lòng thử lại sau.');
        }
        if (! $response->successful()) {
            throw new RuntimeException((string) ($response->json('detail') ?: 'Ảnh chưa đủ rõ. Hãy nhìn thẳng vào camera, đủ sáng và thử lại.'));
        }
        $descriptors = $response->json('descriptors', []);
        if (! is_array($descriptors) || count($descriptors) !== count($images)) {
            throw new RuntimeException('Không đọc được khuôn mặt. Vui lòng thử lại.');
        }
        foreach ($descriptors as $descriptor) {
            if (! is_array($descriptor) || ! FaceMatcher::validDescriptor($descriptor, FaceMatcher::SFACE)) {
                throw new RuntimeException('Không đọc được khuôn mặt. Vui lòng thử lại.');
            }
        }

        return array_map(fn (array $descriptor) => array_map('floatval', $descriptor), $descriptors);
    }

    /**
     * Tìm khách khớp nhất. Trả về ['customer_id' => int, 'best' => float] hoặc [] (không khớp / mơ hồ).
     *
     * @param  array<int, array<int, float>>  $probes
     */
    public function identify(array $probes): array
    {
        $engine = FaceMatcher::SFACE;
        $bank = [];
        CustomerFaceProfile::query()
            ->where('engine', $engine)
            ->whereHas('customer', fn ($query) => $query->where('is_active', true))
            ->select(['id', 'customer_id', 'descriptor'])
            ->chunkById(500, function ($profiles) use (&$bank): void {
                foreach ($profiles as $profile) {
                    $bank[(int) $profile->customer_id][] = $profile->descriptor;
                }
            });
        if ($bank === [] || $probes === []) {
            return [];
        }

        $keep = max(1, (int) ceil(count($probes) / 2));
        $threshold = FaceMatcher::threshold($engine);
        $scores = [];
        foreach ($bank as $customerId => $samples) {
            $bestPerProbe = [];
            foreach ($probes as $probe) {
                $best = 0.0;
                foreach ($samples as $sample) {
                    $best = max($best, FaceMatcher::similarity($probe, $sample, $engine));
                }
                $bestPerProbe[] = $best;
            }
            rsort($bestPerProbe);
            $scores[$customerId] = array_sum(array_slice($bestPerProbe, 0, $keep)) / $keep;
        }
        arsort($scores);
        $ids = array_keys($scores);
        $values = array_values($scores);
        if ($values[0] < $threshold) {
            return [];
        }
        // Cổng khách mở ra Internet nên đòi cách biệt rõ với khách giống thứ nhì để tránh nhận nhầm người.
        $margin = max(FaceMatcher::margin($engine), 0.05);
        if (isset($values[1]) && ($values[0] - $values[1]) < $margin) {
            return [];
        }

        return ['customer_id' => (int) $ids[0], 'best' => round($values[0], 3)];
    }
}
