<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImei;
use App\Support\WarrantyDuration;
use App\Models\StockImportItem;
use Illuminate\Http\Request;

class PosScanController extends Controller
{
    public function scan(Request $request)
    {
        $code = trim($request->code);

        /*
        |--------------------------------------------------
        | CHECK IMEI
        |--------------------------------------------------
        */

         $imei = ProductImei::query()

            ->with([
                'product.unit:id,name,short_name',
                'product.conversionUnit:id,name,short_name',
                'variant:id,product_id,sku,barcode,attributes,cost_price,sell_price,stock',
            ])

            ->where(fn ($query) => $query->where('imei', $code)
                ->when($code !== '', fn ($match) => $match->orWhere('serial', $code)))
            ->where(function ($query) {
                $query->whereNull('variant_id')
                    ->orWhereHas('variant', fn ($variantQuery) =>
                        $variantQuery->where('is_active', true)
                    );
            })

            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [ProductImei::STATUS_IN_STOCK])
            ->first();



        if ($imei) {

            if (
                $imei->status !== ProductImei::STATUS_IN_STOCK
            ) {

                return response()->json([
                    'message' => 'IMEI này đã được bán'
                ], 422);
            }

            $effectiveSellPrice =
                $imei->sell_price > 0
                    ? (float) $imei->sell_price
                    : ($imei->variant?->sell_price > 0
                        ? (float) $imei->variant->sell_price
                        : (float) $imei->product->sell_price);

            return response()->json([
                'type' => 'imei',

                'data' => [
                    'id' => $imei->product->id,
                    'name' => $imei->product->name,
                    // BH khách theo lúc nhập máy này; chưa có thì dùng BH của sản phẩm.
                    'warranty_days' => (int) ($imei->importWarrantyDays() ?? $imei->customer_warranty_days ?? $imei->product->warranty_days),
                    'has_vat' => ! $imei->is_used && StockImportItem::query()->where('product_id', $imei->product->id)->where('has_vat', true)->where('is_used', false)->exists(),
                    'is_used' => (bool) $imei->is_used,
                    'tax_percent' => (float) ($imei->product->tax_percent ?? 0),
                    'sell_price' => $effectiveSellPrice,
                    'price' => $effectiveSellPrice,
                    'image_url' => $imei->product->image_url,
                    'product_type' => 'imei',
                    'unit_id' => $imei->product->unit_id,
                    'unit_name' => $imei->product->unit?->short_name ?: $imei->product->unit?->name,
                    'conversion_factor' => 1,
                    'inventory_unit_name' => $imei->product->unit?->short_name ?: $imei->product->unit?->name,
                    'variant' => $imei->variant
                        ? [
                            'id' => $imei->variant->id,
                            'sku' => $imei->variant->sku,
                            'barcode' => $imei->variant->barcode,
                            'attributes' => $imei->variant->attributes,
                            'cost_price' => $imei->variant->cost_price,
                            'sell_price' => $imei->variant->sell_price,
                            'price' => $imei->variant->sell_price,
                            'stock' => $imei->variant->stock,
                        ]
                        : null,
                    'imei_id' => $imei->id,
                    'imei' => $imei->imei,
                    'serial' => $imei->serial,
                    'color' => $imei->color,
                    'storage' => $imei->storage,
                    'cost_price' => $imei->cost_price,
                    'imei_sell_price' => $imei->sell_price,
                ]
            ]);
        }

        /*
        |--------------------------------------------------
        | CHECK BARCODE
        |--------------------------------------------------
        */

        $product = Product::query()
            ->with([
                'unit:id,name,short_name',
                'conversionUnit:id,name,short_name',
            ])

            ->where('model', $code)

            ->where('is_active', true)

            ->first();

        if ($product) {

            return response()->json([
                'type' => 'barcode',

                'data' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'warranty_days' => (int) $product->warranty_days,
                    'has_vat' => StockImportItem::query()->where('product_id', $product->id)->where('has_vat', true)->where('is_used', false)->exists(),
                    'tax_percent' => (float) ($product->tax_percent ?? 0),
                    'sell_price' => $product->sell_price,
                    'price' => $product->sell_price,
                    'unit_id' => $product->unit_id,
                    'unit_name' => $product->unit?->short_name ?: $product->unit?->name,
                    'conversion_factor' => 1,
                    'inventory_unit_name' => $product->unit?->short_name ?: $product->unit?->name,
                ]
            ]);
        }

        return response()->json([
            'message' => 'Sản phẩm không tồn tại'
        ], 404);
    }
}
