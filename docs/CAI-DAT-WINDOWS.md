# QLBH Server trên Windows 10/11

## Cài mới

1. Giải nén `QLBH-Windows-Setup.zip`.
2. Bấm phải `QLBH-Setup.exe` → **Run as administrator**. Bản cài production dùng FrankenPHP.
3. Chọn **Cài đặt truy cập từ xa qua HTTPS** nếu muốn truy cập từ iPhone, Android hoặc máy tính ngoài cửa hàng.
4. Khi cài xong, mở `http://localhost/setup` để tạo cơ sở dữ liệu và tài khoản quản trị.
5. Sau khi hoàn tất, vào **Cài đặt → Mạng & máy chủ** để xem IP nội bộ và địa chỉ truy cập từ xa.

Tùy chọn Funnel cần đăng nhập Tailscale và duyệt quyền Funnel một lần. Địa chỉ cuối cùng có dạng `https://ten-may.ten-tailnet.ts.net`; điện thoại chỉ cần Safari hoặc Chrome.

## Kiểm tra sau cài đặt

Mở PowerShell tại thư mục QLBH và chạy:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\qlbh-doctor-frankenphp.ps1
```

Trang web ổn khi dòng kiểm tra báo HTTP `200` hoặc `302`, có `public\build`, FrankenPHP và MySQL Windows Service đều đang chạy.

## Lệnh vận hành

```powershell
# Kiểm tra FrankenPHP + website
powershell -ExecutionPolicy Bypass -File scripts\qlbh-doctor-frankenphp.ps1

# Chạy FrankenPHP ở source gốc trên cổng 8080
powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 8080

# Quét và đặt IP tĩnh
powershell -ExecutionPolicy Bypass -File scripts\windows-network.ps1

# Tạo lại Setup.exe sau khi cập nhật mã nguồn
powershell -ExecutionPolicy Bypass -File scripts\build-windows-setup.ps1
```

## Khắc phục lỗi thường gặp

| Hiện tượng | Cách xử lý |
|---|---|
| Website quay mãi hoặc không tải CSS/JS | Kiểm tra không còn `public\hot`, chạy `npm run build`, rồi chạy lại FrankenPHP. |
| FrankenPHP không chạy | Chạy `scripts\qlbh-doctor-frankenphp.ps1`, xem `storage\logs\frankenphp-access.log` và `storage\logs\laravel.log`. |
| MySQL không chạy | Khởi động MySQL Windows Service. Chỉ gỡ runtime database cũ sau khi đã sao lưu, chuyển dữ liệu và kiểm tra service MySQL mới. |
| Web chậm sau khi camera lỗi | Khởi động lại tác vụ `QLBH FrankenPHP`. Nếu lặp lại, kiểm tra cấu hình camera trước khi bật lại. |
| Không mở được từ máy khác trong LAN | Kiểm tra IP ở Cài đặt → Mạng & máy chủ, Windows Firewall và dùng `https://<IP>` nếu đã bật HTTPS. |
| Không có URL Funnel | Đăng nhập Tailscale trên máy chủ, chạy lại Setup.exe với tùy chọn truy cập từ xa, rồi duyệt Funnel trong trang Tailscale mở ra. |
| Máy đổi IP sau reboot | Vào Cài đặt → Mạng & máy chủ, chọn IP tĩnh, hoặc đặt DHCP reservation trên router. |

Không mở cổng MySQL 3306/3307 ra Internet.
