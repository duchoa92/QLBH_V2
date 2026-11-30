# Tóm tắt dự án QLBH đang sử dụng

Ngày cập nhật: 30/11/2026.

## Kiến trúc đang chạy

| Thành phần | Đường dẫn / tên | Trạng thái |
|---|---|---|
| Mã nguồn QLBH | `C:\QLBH` | Đường dẫn source chính |
| Web/PHP | `C:\ProgramData\QLBH\frankenphp` | FrankenPHP, PHP 8.5.13 |
| Cấu hình web | `C:\ProgramData\QLBH\frankenphp\Caddyfile` | Cổng 8080 khi phát triển |
| Database | `QLBHMySQL` | MySQL 8.4.3 Windows Service, nghe `127.0.0.1:3307` |
| Data MySQL | `C:\ProgramData\QLBH\mysql\data` | Database `qlbh` |
| Backup database | `C:\ProgramData\QLBH\backup` | Có SQL trước khi chuyển service |
| Helper Windows | Scheduled Task `QLBH Helper` | Đổi IP / khởi động lại / tắt máy |
| Camera | `C:\QLBH\camera-intelligence` và `C:\QLBH\deploy\camera-platform` | Chế độ chờ, bật theo Cài đặt |

## Thư mục phải giữ

- `C:\QLBH\storage`: ảnh, tệp tải lên, log và trạng thái ứng dụng.
- `C:\QLBH\.env`: cấu hình riêng; không gửi công khai.
- `C:\ProgramData\QLBH\mysql\data`: dữ liệu MySQL đang hoạt động.
- `C:\ProgramData\QLBH\backup`: các bản sao lưu.
- `C:\ProgramData\QLBH\frankenphp`: runtime web.

## Lệnh kiểm tra

```powershell
powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\qlbh-doctor-frankenphp.ps1
Get-Service QLBHMySQL
Set-Location C:\QLBH
C:\ProgramData\QLBH\frankenphp\bin\php.exe artisan migrate:status
```

## Lệnh chạy

```powershell
# Phát triển
powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\install-windows.ps1 -Port 8080
powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\start-windows-frankenphp.ps1 -Port 8080

# Production
powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\install-windows.ps1 -Port 80 -InstallStartupTask -Production
```

## Truy cập từ xa

Funnel/Tailscale chưa bật. Sau khi kiểm tra production trong LAN:

```powershell
powershell -ExecutionPolicy Bypass -File C:\QLBH\scripts\install-windows.ps1 -Port 80 -InstallStartupTask -Production -EnableFunnel
```

URL HTTPS sau khi bật sẽ hiện trong **Cài đặt → Mạng & máy chủ**.

## Dọn dẹp

QLBH không còn dùng Laragon, Apache, Nginx, PHP hay MySQL trong Laragon. Nếu `C:\laragon\www\QLBH` còn lại rỗng, đó là thư mục gốc bị một tiến trình Codex/Windows giữ; đóng các cửa sổ đang dùng đường dẫn cũ rồi xóa thư mục rỗng đó.
