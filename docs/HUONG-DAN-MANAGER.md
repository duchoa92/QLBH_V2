# QLBH Server Manager (Windows)

Mở bằng `QLBH-Manager.bat` (chọn **Yes** ở hộp thoại Administrator). Khung **Bước tiếp theo** ở đầu cửa sổ luôn cho biết việc cần làm kế tiếp; bấm **Làm ngay** để thực hiện.

## Các nút đổi chức năng theo trạng thái

| Nút | Chưa cài | Đang dừng | Đang chạy | Trạng thái khác |
|---|---|---|---|---|
| Web | Cài web | Chạy web | Dừng web | Cổng bị chiếm: Giải phóng cổng web |
| MySQL | Cài MySQL | Bật MySQL | Dừng MySQL | |
| HTTPS | Bật HTTPS | | Chép link điện thoại | IP đổi: Cập nhật HTTPS; chưa xuất chứng chỉ: Xuất chứng chỉ |
| Camera AI | Cài Camera AI | Chạy Camera AI | Dừng Camera AI | Đã cài nhưng tắt: Bật trong Cài đặt (mở trang Cài đặt QLBH) |
| Nhật ký | Mở laravel.log | | | Có lỗi mới: Xem lỗi mới nhất (n) |

Các việc ít dùng nằm trong menu **Bảo trì**: khởi động lại web/tác vụ nền, xóa cache, migrate, cài lại thư viện PHP, build lại giao diện, xuất/tin cậy chứng chỉ, mở tường lửa, gỡ tác vụ camera cũ, mở thư mục QLBH.

## "Kiểm tra & tự sửa lỗi" tự làm gì

Cần quyền Administrator, và **Internet hoặc thư mục `offline` đi kèm bộ cài** để tự cài. Khi có gói offline, Manager dùng file trong `C:\QLBH\offline` trước và không cần mạng (FrankenPHP, MySQL, `vendor`, Visual C++, chứng chỉ SSL, Camera AI nếu bộ cài có kèm `offline\camera`). Việc nào không tự sửa được sẽ có dòng `→` hướng dẫn cụ thể và được gom lại ở cuối.

| Phát hiện | Tự xử lý |
|---|---|
| Thiếu Visual C++ Runtime | Tải và cài vc_redist x64 |
| Chưa có FrankenPHP/PHP | Tải và cài (cổng 80 nếu trống, không thì 8080) |
| Thiếu extension PHP | Ghi lại php.ini |
| Thiếu `vendor` | Giải nén `offline\vendor.zip`; không có thì tải Composer và `composer install` |
| Thiếu `.env` / `APP_KEY` | Tạo từ `.env.example`, `key:generate` |
| cURL error 60 (VietQR) | Tải `cacert.pem`, khai báo cho PHP **và** Caddyfile, khởi động lại web, thử gọi lại thật |
| Thiếu `public\build` | Bộ cài đã build sẵn nên hiếm khi thiếu; nếu thiếu mà máy còn mã nguồn giao diện thì cài Node.js, `npm ci`, `npm run build` (cần Internet), nếu không thì cài lại bằng `QLBH-Setup.exe` |
| Chưa có MySQL / database | Tải MySQL 8.4, tạo service QLBHMySQL, tạo database, migrate |
| MySQL dừng | Bật service |
| Tường lửa chưa mở cổng | Mở cho mạng nội bộ |
| Chứng chỉ điện thoại lệch | Xuất lại (điện thoại cần cài lại) |
| Camera AI bật trong Cài đặt nhưng thiếu Python/model/FFmpeg/MediaMTX | Chạy `deploy\camera-platform\install-windows.ps1` |
| Lỗi trong `laravel.log` (60 phút qua) | Gom theo nguyên nhân; tự sửa nếu biết cách, sau đó không báo lại lỗi cũ |

## Cấu hình cần làm tay (khi tool báo)

- **Sai mật khẩu MySQL**: sửa `DB_USERNAME`, `DB_PASSWORD` trong `C:\QLBH\.env`, rồi Bảo trì > Xóa cache.
- **Cổng 80/443 bị chiếm**: bấm *Giải phóng cổng web*, hoặc đổi "Cổng HTTP" rồi *Áp dụng*.
- **Điện thoại không vào HTTPS**: bấm *Chép link điện thoại*, mở link trên điện thoại cùng Wi-Fi, cài chứng chỉ (iPhone: Cài đặt > Đã tải về hồ sơ > Cài đặt, rồi Cài đặt chung > Giới thiệu > Cài đặt tin cậy chứng nhận). Nên đặt IP tĩnh trong QLBH > Cài đặt > Mạng & máy chủ.
- **Camera AI "Disabled"**: bình thường khi chưa dùng nhận diện. Muốn dùng: QLBH > Cài đặt > Camera, bật nhận diện + camera cửa, thêm camera RTSP, bấm Lưu.
- **Chạy thật**: không còn ô chọn. Đã cài web là chạy thật: *Áp dụng* luôn đặt `APP_ENV=production`, `APP_DEBUG=false`, tự chạy cùng Windows, cài lịch nền.
- **Đổi mạng (Wi-Fi/dây, đổi IP)**: tác vụ web tự phát hiện IP mới trong ~10 giây, ghi lại Caddyfile/chứng chỉ HTTPS, cập nhật `APP_URL` rồi chạy lại FrankenPHP. Nhật ký: `C:\QLBH\storage\logs\web-service.log`. Điện thoại dùng HTTPS theo IP cũ thì mở lại link theo IP mới.

## Cách Manager phân loại lỗi và xử lý

Mỗi lỗi đỏ (✗) có nhãn cho biết nguyên nhân thuộc nhóm nào:

| Nhóm | Ý nghĩa | Manager làm gì |
|---|---|---|
| LỖI THƯ VIỆN / BỘ CÀI | Thiếu hoặc hỏng chương trình/DLL (Visual C++, `mysqld.exe`, `vendor`, FrankenPHP) | Có Internet hoặc gói offline: tự cài lại, **giữ nguyên dữ liệu**. Không có cả hai: ghi rõ phải cài lại gì và bằng cách nào |
| LỖI CẤU HÌNH | Sai `my.ini`, `.env`, đường dẫn service, cổng bị chiếm, thiếu quyền thư mục | **Tự sửa luôn** (ghi lại my.ini và lưu bản cũ `.bak-...`, đăng ký lại service, đổi cổng MySQL sang cổng trống rồi cập nhật `DB_PORT`, cấp lại quyền) |
| LỖI DỮ LIỆU | Thư mục dữ liệu MySQL hỏng hoặc không khớp | Không bao giờ xóa dữ liệu. Chỉ khởi tạo lại khi thư mục rỗng, hoặc dời sang `data-hong-...` khi không có database `qlbh` trong đó. Nếu có database thì báo cách khôi phục |
| LỖI CỔNG | Chương trình khác (MySQL của Laragon, Apache, IIS) giữ cổng | Tự đổi cổng khi chương trình giữ cổng không phải MySQL; với MySQL khác thì hướng dẫn chọn dùng cái nào |

### MySQL không bật được: các bước chẩn đoán

Khi service `QLBHMySQL` không chạy, mục `[7/9]` in từng bước `[1/6]` đến `[6/6]`: kiểm tra Visual C++ và `mysqld.exe`, cổng, `my.ini`, thư mục dữ liệu, đăng ký service, rồi **chạy thử `mysqld` ở chế độ console** để đọc lỗi thật (kể cả khi chưa có `mysqld.log`). Các dòng lỗi thật được in ra khung nhật ký. Cùng quy trình này chạy khi bấm **Bảo trì > Sửa / cài lại MySQL (giữ dữ liệu)** hoặc nút **Bật MySQL** mà service không bật được.

Khi MySQL lỗi, web timeout và lỗi `SQLSTATE[HY000] [2002]` chỉ là hệ quả: sửa MySQL trước.

## Khung "Tiến trình kiểm tra" (đầu cửa sổ)

Khi bấm **Kiểm tra & tự sửa lỗi**, một khung hiện ngay dưới phần trạng thái:

- Chỉ hiện các bước **đã bắt đầu chạy** (bước chưa tới thì chưa hiện).
- Bước **đang chạy** (▶) có 3 dòng: tên bước, "Kiểm tra: ..." (bước này kiểm tra những gì) và dòng cuối cho biết **đang kiểm tra / đang làm** việc cụ thể (ví dụ "Đang làm: tải FrankenPHP ...").
- Bước **đã xong** gọn một dòng: ✓ ổn (kèm số mục đã tự sửa), ! cần chú ý, ✗ có lỗi (kèm lỗi cuối cùng).
- Cuối cùng là mục **CẦN LÀM TIẾP (theo thứ tự)**, mỗi việc kèm các bước làm tay.
- Chi tiết từng dòng (✓ ✗ ! ⚙) vẫn nằm ở **nhật ký** bên dưới.

Nếu thiếu `php.exe` trong `C:\ProgramData\QLBH\frankenphp\bin`, nút "Cài web" (hoặc Kiểm tra & tự sửa lỗi khi có Internet và quyền Administrator) sẽ tải lại FrankenPHP + PHP.

