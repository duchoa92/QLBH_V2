<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * File mẫu nhập sản phẩm: sheet dữ liệu + sheet hướng dẫn.
 * Danh mục, thương hiệu, đơn vị tính gõ trực tiếp ngay trong danh sách sản phẩm (tên chưa có sẽ được tạo mới),
 * nên không cần các sheet tra cứu riêng.
 */
class ProductsTemplateExport implements WithMultipleSheets
{
    public function sheets(): array
    {
        return [
            new ProductsTemplateSheet(),
            new ProductImportGuideSheet(),
        ];
    }
}
