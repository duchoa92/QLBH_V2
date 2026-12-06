<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;

/**
 * Sheet hướng dẫn điền file nhập sản phẩm (đặt cuối để sheet đầu tiên vẫn là sheet dữ liệu).
 * Mỗi cột đối chiếu với ô tương ứng trên form "Thêm sản phẩm" để nhập file và nhập tay cho kết quả giống nhau.
 */
class ProductImportGuideSheet implements FromArray, WithHeadings, WithTitle, WithEvents
{
    public function headings(): array
    {
        return ['Cột', 'Bắt buộc', 'Tương ứng trên form thêm sản phẩm', 'Cách điền / Giá trị hợp lệ'];
    }

    public function array(): array
    {
        return [
            ['STT', 'Không', '(không có)', 'Chỉ để đếm dòng, hệ thống bỏ qua cột này. Có thể để trống hoặc xóa.'],
            ['Tên sản phẩm', 'Có', '1. Thông tin cơ bản › Tên hàng hóa', 'Tối đa 255 ký tự.'],
            ['SKU', 'Không', '1. Thông tin cơ bản › SKU', 'Để trống thì hệ thống tự tạo giống khi thêm thủ công: viết tắt Danh mục-Thương hiệu-số thứ tự (vd. DT-SAM-0001). Nếu tự điền: mã duy nhất, tối đa 100 ký tự, không phân biệt hoa/thường và dấu. SKU trùng sản phẩm đang có hoặc trong thùng rác sẽ xử lý theo lựa chọn ở bước kiểm tra (báo lỗi, bỏ qua, cập nhật sản phẩm có sẵn hoặc tạo SKU mới).'],
            ['Model', 'Không', '1. Thông tin cơ bản › Model (nếu có)', 'Model / mã hiệu / mã vạch của sản phẩm (không cần duy nhất), tối đa 100 ký tự.'],
            ['Danh mục', 'Có', '1. Thông tin cơ bản › Danh mục', 'Gõ tên danh mục ngay tại cột này (không phân biệt hoa/thường và dấu). Tên đã có thì dùng danh mục đó, tên chưa có sẽ được TẠO MỚI (có cảnh báo ở bước kiểm tra). Mỗi sản phẩm chỉ một danh mục.'],
            ['Thương hiệu', 'Không', '1. Thông tin cơ bản › Thương hiệu', 'Gõ tên thương hiệu. Tên chưa có sẽ được tạo mới và gắn vào danh mục của dòng đó. Có thể để trống.'],
            ['Giá bán', 'Có', '3. Giá chung › Giá bán', 'Số từ 0 trở lên. Ví dụ 650000 hoặc 650.000 (dấu chấm là phân cách hàng nghìn, dấu phẩy là phần thập phân). Sản phẩm có biến thể: giá này áp dụng cho mọi biến thể.'],
            ['Giá nhập', 'Không', '3. Giá chung › Giá nhập', 'Số từ 0 trở lên, bỏ trống = 0. Sản phẩm có biến thể: áp dụng cho mọi biến thể.'],
            ['Tồn kho', 'Không', 'Tồn kho khi tạo sản phẩm', 'Số nguyên từ 0 trở lên. Tồn > 0 sẽ tự tạo lô tồn đầu kỳ. Sản phẩm IMEI và sản phẩm có biến thể phải để 0 hoặc bỏ trống (cột này bị bỏ qua): nhập hàng qua phiếu nhập hàng để có tồn theo IMEI / theo từng biến thể.'],
            ['Đơn vị tính', 'Không', '1. Thông tin cơ bản › Đơn vị bán và tồn kho', 'Gõ tên đơn vị (vd. Cái, Mét, Hộp). Tên chưa có sẽ được tạo mới. Quy đổi đơn vị nhập (cuộn/thùng) không nhập qua file, hãy cài ở form sửa sản phẩm.'],
            ['Loại sản phẩm', 'Không', '2. Thuộc tính đặc thù › ô "Có Serial / IMEI"', 'Chọn trong danh sách thả xuống: normal = hàng thường (mặc định, để trống cũng được) | imei = có Serial/IMEI (giống tick "Có Serial / IMEI" khi thêm thủ công) | service = dịch vụ | combo = combo. Không cần cột IMEI riêng: loại imei đã là sản phẩm quản lý IMEI.'],
            ['Biến thể', 'Không', '4. Quản lý thuộc tính & Biến thể', 'Để trống nếu sản phẩm không có biến thể. Có biến thể thì ghi: Tên thuộc tính: giá trị 1|giá trị 2; Thuộc tính khác: giá trị 1|giá trị 2. Vd. "Màu: Đen|Trắng; Dung lượng: 128GB|256GB". Dấu ";" ngăn các thuộc tính, dấu ":" ngăn tên với giá trị, dấu "|" ngăn các giá trị. Hệ thống tự sinh mọi tổ hợp như form (ví dụ trên ra 4 biến thể), tối đa 5 thuộc tính và 200 biến thể mỗi sản phẩm. SKU biến thể tự tạo từ SKU sản phẩm (vd. AO-THUN-NAM-DEN-M); muốn đặt SKU hoặc giá riêng cho từng biến thể, hãy sửa ở form sản phẩm sau khi nhập.'],
            ['Trạng thái', 'Không', 'Trạng thái sản phẩm', '1 = đang kinh doanh (mặc định), 0 = ngừng kinh doanh. Chọn trong danh sách thả xuống.'],
            ['Ảnh', 'Không', '1. Thông tin cơ bản › ảnh sản phẩm', 'Tên file ảnh (vd. camera-h8c.jpg), sau đó chọn ảnh hoặc file zip ảnh ở bước nhập. File xuất từ hệ thống đã ghi sẵn tên ảnh đang dùng. Nếu xuất kèm hình ảnh (file .zip): giải nén lấy file Excel, rồi chọn chính file .zip đó ở ô chọn ảnh khi nhập. Chỉ khớp chính xác tên, mỗi tên ảnh chỉ được dùng cho một file; hỗ trợ jpg, png, webp, gif (tối đa 5MB/ảnh).'],
            ['Mô tả', 'Không', 'Mô tả', 'Văn bản tự do.'],
            ['', '', '', ''],
            ['Cách làm', '', '', '1) Xóa 6 dòng ví dụ ở sheet "DS Sản phẩm" (nếu không chúng sẽ được nhập như sản phẩm thật). 2) Điền mỗi sản phẩm một dòng, chỉ cần Tên, Danh mục, Giá bán; các cột khác để trống thì dùng mặc định. 3) Danh mục, thương hiệu, đơn vị gõ thẳng trong sheet này. 4) Chọn file ở màn hình nhập, kiểm tra kết quả rồi xác nhận.'],
            ['Lưu ý chung', '', '', 'Tối đa 5.000 sản phẩm mỗi lần. Ở bước kiểm tra bạn chọn cách xử lý dòng lỗi, SKU trùng và giá trị sai ở cột không bắt buộc; dòng lỗi được xuất thành file lỗi để sửa. File xuất từ hệ thống có cùng các cột với file mẫu này nên sửa xong có thể nhập lại ngay (SKU trùng + chọn "cập nhật" để ghi đè sản phẩm có sẵn).'],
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
                $last = count($this->array()) + 1;

                $sheet->getStyle('A1:D1')->getFont()->setBold(true);
                $sheet->getColumnDimension('A')->setWidth(18);
                $sheet->getColumnDimension('B')->setWidth(12);
                $sheet->getColumnDimension('C')->setWidth(38);
                $sheet->getColumnDimension('D')->setWidth(110);
                $sheet->getStyle("A2:D{$last}")->getAlignment()->setWrapText(true);
                $sheet->getStyle("A2:D{$last}")->getAlignment()->setVertical('top');
            },
        ];
    }
}
