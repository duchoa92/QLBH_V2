# QLBH Server Windows: FrankenPHP + MySQL

## Thành phần chuẩn

| Vai trò | Thành phần |
|---|---|
| Mã nguồn gốc | Thư mục QLBH hiện tại |
| Web và PHP | FrankenPHP/Caddy, chế độ classic |
| Dữ liệu | MySQL 8.4 hiện có, kết nối qua `pdo_mysql` |
| Lịch nền | Scheduled Task `QLBH Scheduler` |
| Web tự chạy | Scheduled Task `QLBH FrankenPHP` |
| Truy cập từ xa | Tailscale Funnel khi cần |

MySQL được giữ nguyên. Không thay database sang MariaDB, không tạo database mới và không đổi dữ liệu `qlbh` khi chuyển web server.

## Phát triển tại bộ gốc

```powershell
# Lần đầu: cài FrankenPHP và tạo Caddyfile ở ProgramData
powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 8080

# Chạy trong terminal hiện tại
powershell -ExecutionPolicy Bypass -File scripts\start-windows-frankenphp.ps1 -Port 8080
```

Mở `http://127.0.0.1:8080`. Laravel tiếp tục dùng thông tin MySQL trong `.env`; không phụ thuộc web server hay PHP cũ.

## Chuyển sang cổng production

Sau khi kiểm tra POS, in hóa đơn, upload ảnh, camera, sao lưu và đăng nhập:

```powershell
# PowerShell Run as administrator
powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 80 -InstallStartupTask -Production
```

Lệnh này chỉ đổi web/PHP sang FrankenPHP. MySQL phải được cấu hình chạy độc lập thành Windows Service trước khi gỡ runtime cũ; không được gỡ runtime database cũ khi MySQL hiện còn chạy từ đó.

## Truy cập từ xa an toàn

Sau khi web production ở cổng 80 đã được kiểm tra trong LAN, chạy PowerShell bằng quyền Administrator:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 80 -InstallStartupTask -Production -EnableFunnel
```

Lệnh cài Tailscale khi chưa có, yêu cầu đăng nhập tailnet một lần, rồi bật HTTPS Funnel tới FrankenPHP nội bộ. Không cần mở cổng router, không công khai MySQL và không bật Funnel khi `APP_DEBUG=true`. URL `https://...ts.net` xuất hiện trong **Cài đặt → Mạng & máy chủ → Địa chỉ truy cập từ xa**; người dùng ngoài cửa hàng chỉ cần mở URL đó trên trình duyệt.

## Kiểm tra

```powershell
powershell -ExecutionPolicy Bypass -File scripts\qlbh-doctor-frankenphp.ps1
$state = Get-Content C:\ProgramData\QLBH\frankenphp\runtime.json | ConvertFrom-Json
& $state.php_cli -c $state.php_ini artisan about
```

## Thứ tự an toàn để bỏ runtime cũ

1. Chạy FrankenPHP ở cổng 8080 và kiểm tra tất cả luồng nghiệp vụ.
2. Sao lưu database và `storage`.
3. Cài MySQL 8.4 độc lập thành Windows Service, nhập bản sao dữ liệu và đổi `.env` sang cổng của service mới.
4. Chạy FrankenPHP ở cổng 80, kiểm tra lại bằng máy trong LAN.
5. Chỉ gỡ runtime cũ khi MySQL service mới, FrankenPHP và lịch nền đều chạy qua reboot.
