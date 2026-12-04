# QLBH Server trên Windows 10/11

Bộ cài `QLBH-Setup.exe` đã **đóng gói sẵn mọi thành phần cần thiết** (FrankenPHP + PHP, MySQL, thư viện PHP, giao diện đã build, Visual C++ Runtime, chứng chỉ gốc). Máy khách **không cần Internet** để cài và chạy QLBH, không cần Composer, Node.js hay mã nguồn.

## Yêu cầu

- Windows 10/11 64-bit, quyền Administrator.
- Ổ đĩa trống khoảng 3 GB (khoảng 5 GB nếu dùng Camera AI).
- Cổng 80, 443 và 3307 chưa bị chương trình khác chiếm (Apache/nginx của Laragon, IIS, MySQL cũ).

## Cài mới

1. Giải nén `QLBH-Windows-Setup.zip`.
2. Bấm phải `QLBH-Setup.exe` → **Run as administrator**. Bản cài production dùng FrankenPHP.
3. Ở bước chọn tùy chọn:
    - **Cài đặt truy cập từ xa qua HTTPS (Tailscale Funnel)**: chỉ tích nếu cần vào từ iPhone, Android hoặc máy ngoài cửa hàng. Mục này **bắt buộc có Internet** (Tailscale cần đăng nhập và kết nối ra ngoài).
    - **Cài nền tảng camera cửa**: chỉ tích nếu dùng nhận diện khuôn mặt. Nếu bộ cài có kèm gói Camera AI thì cài được khi không có mạng (xem mục *Gói offline* bên dưới).
4. Chờ bước **Cài runtime và cấu hình QLBH** chạy xong. Các bước này lấy file từ thư mục `C:\QLBH\offline`, không tải gì từ Internet.
5. Sau khi cài xong, bộ cài tự tạo lối tắt **QLBH Manager** và **QLBH (mở website)** ngoài màn hình (Desktop). Bấm đúp **QLBH Manager** (chọn Yes ở hộp thoại Administrator) và bấm **Kiểm tra & tự sửa lỗi** để cài MySQL, tạo `.env` và database nếu chưa có.
6. Mở `http://localhost/setup` để tạo cơ sở dữ liệu và tài khoản quản trị.
7. Vào **Cài đặt → Mạng & máy chủ** để xem IP nội bộ và địa chỉ truy cập từ xa.

## Gói offline (thư mục `C:\QLBH\offline`)

Thư mục này được bộ cài chép sẵn và các script cài đặt **luôn dùng nó trước**, chỉ tải Internet khi thiếu file.

| File | Dùng để |
|---|---|
| `frankenphp-v*.zip` | Cài web (FrankenPHP + PHP) |
| `mysql-*-winx64.zip` | Cài MySQL (service `QLBHMySQL`, cổng 3307) |
| `vc_redist.x64.exe` | Cài Visual C++ Runtime nếu máy chưa có |
| `cacert.pem` | Chứng chỉ gốc cho PHP (gọi VietQR không lỗi cURL 60) |
| `vendor.zip` | Khôi phục thư viện PHP (`vendor`) |
| `composer.phar` | Dự phòng, chỉ dùng khi có Internet |
| `camera\` | (Nếu có) Python, thư viện AI, FFmpeg, MediaMTX cho Camera AI |
| `MANIFEST.txt` | Danh sách file, dung lượng |

Khi máy **không có Internet**, QLBH Manager hiện "có gói cài offline" và vẫn tự cài/sửa được web, MySQL, thư viện PHP, chứng chỉ, Visual C++. **Đừng xóa thư mục `offline`** nếu muốn sửa lỗi hoặc cài lại không cần mạng. Chỉ xóa để lấy lại dung lượng khi hệ thống đã chạy ổn và máy luôn có Internet.

Những việc **luôn cần Internet** dù có gói offline: Tailscale (truy cập từ xa), tải lại Node.js để build giao diện (không cần với bản bộ cài), cập nhật danh sách ngân hàng VietQR và các dịch vụ ngoài.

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

# Chạy FrankenPHP trên cổng 8080 (thử nghiệm)
powershell -ExecutionPolicy Bypass -File scripts\install-windows-frankenphp.ps1 -Port 8080

# Quét và đặt IP tĩnh
powershell -ExecutionPolicy Bypass -File scripts\windows-network.ps1
```

Cập nhật phiên bản mới: chạy `QLBH-Setup.exe` bản mới (dữ liệu MySQL và file `.env` được giữ nguyên). Cách tạo bộ cài nằm trong `docs\DONG-GOI-PHAT-HANH.md` của máy phát hành, không có trên máy khách.

## Khắc phục lỗi thường gặp

| Hiện tượng | Cách xử lý |
|---|---|
| Website quay mãi hoặc không tải CSS/JS | Kiểm tra không còn `public\hot` và có `public\build\manifest.json`. Nếu thiếu `public\build`, cài lại bằng `QLBH-Setup.exe` bản đầy đủ (máy khách không build được vì không có mã nguồn giao diện). |
| FrankenPHP không chạy | Chạy `scripts\qlbh-doctor-frankenphp.ps1`, xem `storage\logs\frankenphp-access.log` và `storage\logs\laravel.log`. |
| Báo thiếu `vendor` hoặc lỗi `autoload.php` | Mở QLBH Manager → Bảo trì → **Cài lại thư viện PHP**. Lệnh này giải nén `offline\vendor.zip`, không cần Internet. |
| Cài web báo không tải được FrankenPHP/MySQL | Máy không có Internet và thiếu thư mục `offline`. Chép lại thư mục `offline` từ bộ cài đầy đủ vào `C:\QLBH`, rồi bấm lại. |
| Thiếu Visual C++ Runtime, MySQL/PHP không chạy | Chạy `C:\QLBH\offline\vc_redist.x64.exe`, khởi động lại máy. |
| Camera AI cài lỗi khi không có mạng | Bộ cài không kèm `offline\camera`, hoặc máy đang dùng Python khác 3.12 nên wheel không khớp. Gỡ Python cũ để bộ cài tự cài Python 3.12 đi kèm, hoặc nối Internet. |
| MySQL không chạy | Mở QLBH Manager → **Kiểm tra & tự sửa lỗi** (giữ nguyên dữ liệu). Chỉ gỡ runtime database cũ sau khi đã sao lưu. |
| Web chậm sau khi camera lỗi | Khởi động lại tác vụ `QLBH FrankenPHP`. Nếu lặp lại, kiểm tra cấu hình camera trước khi bật lại. |
| Không mở được từ máy khác trong LAN | Kiểm tra IP ở Cài đặt → Mạng & máy chủ, Windows Firewall và dùng `https://<IP>` nếu đã bật HTTPS. |
| Không có URL Funnel | Cần Internet: đăng nhập Tailscale trên máy chủ, chạy lại Setup.exe với tùy chọn truy cập từ xa, rồi duyệt Funnel trong trang Tailscale mở ra. |
| Máy đổi IP sau reboot | Vào Cài đặt → Mạng & máy chủ, chọn IP tĩnh, hoặc đặt DHCP reservation trên router. |

Không mở cổng MySQL 3306/3307 ra Internet.
