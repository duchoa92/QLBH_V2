<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\DataPurge\DataPurgeService;
use App\Services\DataPurge\PurgeBlockedException;
use App\Support\ReportAccess;
use App\Support\TimeAdjustment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Trung tâm dữ liệu — chỉ Super Admin (middleware EnsureSuperAdmin ở routes/web.php):
 *  - tìm, xem ràng buộc và xóa mọi loại dữ liệu (hóa đơn, phiếu nhập, sản phẩm, khách, NCC...);
 *  - bật/tắt điều chỉnh thời gian nhập hàng / bán hàng;
 *  - chọn các mục báo cáo mà vai trò khác được xem.
 */
class DataCenterController extends Controller
{
    public function __construct(private readonly DataPurgeService $purge)
    {
    }

    public function index(): Response
    {
        return Inertia::render('DataCenter/Index', [
            'types' => collect(DataPurgeService::TYPES)
                ->map(fn (array $meta, string $key) => ['key' => $key, 'label' => $meta['label'], 'page' => $meta['page'], 'search' => $meta['search']])
                ->values(),
            'options' => $this->options(),
            'reportSections' => ReportAccess::SECTIONS,
        ]);
    }

    private function options(): array
    {
        return [
            'allow_adjust_import_time' => TimeAdjustment::importEnabled(),
            'allow_adjust_sale_time' => TimeAdjustment::saleEnabled(),
            'report_hidden_sections' => ReportAccess::hidden(),
        ];
    }

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['required', 'string'], 'q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['items' => $this->purge->search($data['type'], (string) ($data['q'] ?? ''))]);
    }

    public function inspect(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['required', 'string'], 'id' => ['required', 'integer']]);

        return response()->json($this->purge->inspect($data['type'], (int) $data['id']));
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['required', 'string'], 'id' => ['required', 'integer']]);

        try {
            $message = $this->purge->purge($data['type'], (int) $data['id']);
        } catch (PurgeBlockedException $e) {
            return response()->json(['message' => $e->getMessage(), 'blockers' => $e->blockers], 409);
        }

        return response()->json(['message' => $message]);
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'allow_adjust_import_time' => ['required', 'boolean'],
            'allow_adjust_sale_time' => ['required', 'boolean'],
            'report_hidden_sections' => ['nullable', 'array'],
            'report_hidden_sections.*' => ['string'],
        ]);

        Setting::set(TimeAdjustment::IMPORT_KEY, $data['allow_adjust_import_time'] ? '1' : '0');
        Setting::set(TimeAdjustment::SALE_KEY, $data['allow_adjust_sale_time'] ? '1' : '0');
        ReportAccess::setHidden($data['report_hidden_sections'] ?? []);

        return response()->json(['message' => 'Đã lưu thiết lập.', 'options' => $this->options()]);
    }
}
