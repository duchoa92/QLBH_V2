<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;

/** Sheet hướng dẫn điền file nhập sản phẩm (đặt cuối để sheet đầu tiên vẫn là sheet dữ liệu). */
class ProductImportGuideSheet implements FromArray, WithHeadings, WithTitle, WithEvents
{
    public function headings(): array
    {
        return ['Cột', 'Bắt buộc', 'Giá trị hợp lệ / Ghi chú'];
    }

    public function array(): array
    {
        return [
            ['STT', 'Không', 'Chỉ để đếm dòng, hệ thống bỏ qua cột này. Có thể để trống hoặc xóa.'],
            ['Tên sản phẩm', 'Có', 'Tối đa 255 ký tự.'],
            ['SKU', 'Không', 'Để trống thì hệ thống tự tạo giống khi thêm thủ công: viết tắt Danh mục-Thương hiệu-số thứ tự (vd. DT-SAM-0001). Nếu tự điền: mã duy nhất, tối đa 100 ký tự, không phân biệt hoa/thường và dấu. SKU trùng sản phẩm đang có hoặc trong thùng rác sẽ xử lý theo lựa chọn ở bước kiểm tra (báo lỗi, bỏ qua, cập nhật sản phẩm có sẵn hoặc tạo SKU mới).'],
            ['Model', 'Không', 'Model/mã hiệu sản phẩm (không cần duy nhất), tối đa 100 ký tự.'],
            ['Danh mục', 'Có', 'Nên chọn đúng tên trong sheet "Danh mục". Tên chưa có sẽ được TẠO MỚI (xem cảnh báo ở bước kiểm tra).'],
            ['Thương hiệu', 'Không', 'Tên chưa có sẽ được tạo mới.'],
            ['Giá bán', 'Có', 'Số từ 0 trở lên. Ví dụ 650000 hoặc 650.000 (dấu chấm là phân cách hàng nghìn, dấu phẩy là phần thập phân).'],
            ['Giá nhập', 'Không', 'Số từ 0 trở lên, bỏ trống = 0.'],
            ['Tồn kho', 'Không', 'Số nguyên từ 0 trở lên. Sản phẩm IMEI phải để 0 hoặc bỏ trống và nhập tồn qua phiếu nhập hàng. Tồn > 0 sẽ tự tạo lô tồn đầu kỳ.'],
            ['Đơn vị tính', 'Không', 'Tên chưa có sẽ được tạo mới.'],
            ['Loại sản phẩm', 'Không', 'normal (mặc định) | imei | service | combo. Chọn trong danh sách thả xuống.'],
            ['Có IMEI', 'Không', '1 = quản lý theo IMEI/Serial, 0 = không. Nếu bằng 1 thì sản phẩm tự thành loại imei.'],
            ['Trạng thái', 'Không', '1 = đang kinh doanh (mặc định), 0 = ngừng.'],
            ['Ảnh', 'Không', 'Tên file ảnh (vd. camera-h8c.jpg), sau đó chọn ảnh hoặc file zip ảnh ở bước nhập. File xuất từ hệ thống đã ghi sẵn tên ảnh đang dùng. Nếu xuất kèm hình ảnh (file .zip): giải nén lấy file Excel, rồi chọn chính file .zip đó ở ô chọn ảnh khi nhập. Chỉ khớp chính xác tên, mỗi tên ảnh chỉ được dùng cho một file; hỗ trợ jpg, png, webp, gif (tối đa 5MB/ảnh).'],
            ['Mô tả', 'Không', 'Văn bản tự do.'],
            ['Biến thể', 'Không', 'Để trống nếu sản phẩm không có biến thể. Có biến thể thì ghi dạng: Tên thuộc tính: giá trị 1|giá trị 2; Tên thuộc tính khác: giá trị 1|giá trị 2. Vd. "Màu: Đen|Trắng; Dung lượng: 128GB|256GB". Dấu ";" ngăn cách các thuộc tính, dấu ":" ngăn tên với giá trị, dấu "|" ngăn các giá trị. Hệ thống tự sinh mọi tổ hợp (ví dụ trên ra 4 biến thể), tối đa 5 thuộc tính và 200 biến thể mỗi sản phẩm. SKU biến thể tự tạo từ SKU sản phẩm (vd. AO-THUN-NAM-DEN-M), giá bán/giá nhập của biến thể lấy theo dòng sản phẩm. Sản phẩm có biến thể không nhập tồn kho trong file: cột Tồn kho bị bỏ qua, hãy nhập hàng qua phiếu nhập. Khi cập nhật sản phẩm có sẵn (SKU trùng), hệ thống chỉ thêm biến thể còn thiếu, giữ nguyên SKU/giá/tồn của biến thể đang có và không xóa biến thể nào; tên thuộc tính phải trùng với thuộc tính hiện có của sản phẩm. Muốn sửa giá/SKU riêng từng biến thể hoặc xóa biến thể, hãy dùng form sửa sản phẩm.'],
            ['', '', ''],
            ['Lưu ý chung', '', 'Hãy xóa 5 dòng ví dụ trước khi nhập (nếu không chúng sẽ được nhập như sản phẩm thật). Tối đa 5.000 sản phẩm mỗi lần. Ở bước kiểm tra bạn chọn cách xử lý dòng lỗi, SKU trùng và giá trị sai ở cột không bắt buộc; dòng lỗi được xuất thành file lỗi để sửa.'],
        ];
    }

    public function title(): string
    {
        return 'Hướng dẫn';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet;

                $sheet->getStyle('A1:C1')->getFont()->setBold(true);
                $sheet->getColumnDimension('A')->setWidth(18);
                $sheet->getColumnDimension('B')->setWidth(12);
                $sheet->getColumnDimension('C')->setWidth(110);
                $sheet->getStyle('A2:C25')->getAlignment()->setWrapText(true);
                $sheet->getStyle('A2:C25')->getAlignment()->setVertical('top');
            },
        ];
    }
}
