# Đóng gói và phát hành QLBH (dành cho máy phát hành)

Tài liệu này dành cho người tạo bộ cài. **Không** gửi cho khách và không đưa vào bộ cài.

## Mục tiêu

- Máy khách chỉ nhận `QLBH-Setup.exe` (hoặc `QLBH-Windows-Setup.zip`), không nhận repo, không có mã Vue/CSS gốc, `tests`, `package.json`, `.env`, `.git`.
- Bộ cài **chạy được khi không có Internet**: đã kèm FrankenPHP, MySQL, `vendor`, Visual C++, chứng chỉ gốc và (tùy chọn) Camera AI.

Giới hạn: PHP là ngôn ngữ thông dịch nên các file `.php` (`app`, `routes`, `config`) vẫn nằm trên máy khách. Muốn che thêm cần công cụ mã hóa PHP riêng và phải thử với FrankenPHP trên Windows.

## Yêu cầu trên máy phát hành

| Công cụ | Dùng cho |
|---|---|
| Inno Setup 6 | Tạo `QLBH-Setup.exe` |
| Node.js 20.19+ hoặc 22.12+ | `npm ci`, `npm run build`, chép model khuôn mặt |
| PHP + Composer trong PATH | Tạo `offline\vendor.zip` (bỏ gói dev) |
| Python 3 có pip | Tải wheel cho Camera AI (không cần nếu dùng `-SkipCamera`) |
| Windows 10 1803+ (có `tar.exe`) | Nén `vendor.zip` |
| Internet | Chỉ ở máy này, một lần mỗi lần làm gói offline |

## Quy trình một lệnh

```powershell
powershell -ExecutionPolicy Bypass -File scripts\build-release-packages.ps1
```

Script lần lượt làm:

1. `npm ci`, `npm run build`, `node scripts\copy-face-models.mjs` → tạo `public\build` và `public\models\human`.
2. `scripts\build-offline-bundle.ps1` → tạo thư mục `offline\` (xem bảng dưới) và tải model khuôn mặt vào `camera-intelligence\models`.
3. `scripts\build-windows-setup.ps1` → Inno Setup biên dịch `deploy\windows-installer\QLBH.iss` thành `dist\QLBH-Setup.exe`.
4. Đóng `dist\QLBH-Windows-Setup.zip` (gồm Setup.exe và hướng dẫn) và `dist\QLBH-Ubuntu-Server.tar.gz`.

Tùy chọn:

| Tham số | Tác dụng |
|---|---|
| `-SkipFrontend` | Bỏ bước npm (đã build sẵn `public\build`) |
| `-SkipOffline` | Bỏ bước tạo gói offline (đã có `offline\` đủ) |
| `-SkipCamera` | Gói offline không kèm Camera AI; nhỏ hơn khoảng 400 MB, khách dùng Camera AI sẽ cần Internet |
| `-Force` | Tải lại toàn bộ gói offline |

Chỉ tạo gói offline:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\build-offline-bundle.ps1 [-SkipCamera] [-Force]
```

## Nội dung thư mục `offline\`

| File | Nguồn | Ghi chú |
|---|---|---|
| `frankenphp-v1.13.6.zip` | github.com/php/frankenphp | PHP 8.5 đi kèm |
| `mysql-8.4.3-winx64.zip` | cdn.mysql.com | Khoảng 250 MB |
| `vc_redist.x64.exe` | aka.ms | Cài `/install /quiet /norestart` |
| `cacert.pem` | curl.se | Cho `curl.cainfo` và `openssl.cafile` |
| `composer.phar` | getcomposer.org | Dự phòng |
| `vendor.zip` | `composer install --no-dev --optimize-autoloader --no-scripts --ignore-platform-reqs` | Chạy trong thư mục tạm, không đụng `vendor` của bạn |
| `camera\python-3.12.x-amd64.exe` | python.org | Chỉ cài khi máy chưa có Python 3.10 đến 3.14 |
| `camera\wheels\*.whl` | PyPI (`pip download`, win_amd64, cp312) | Cài bằng `pip --no-index --find-links` |
| `camera\ffmpeg-*.zip`, `camera\mediamtx_v*.zip` | GitHub | |
| `MANIFEST.txt` | | Danh sách file và dung lượng |

`offline\` và `camera-intelligence\models\` nằm trong `.gitignore` (quá lớn để đưa vào git). Phiên bản FrankenPHP và MySQL được khai báo ở **hai nơi phải khớp nhau**: tham số của `build-offline-bundle.ps1` và hai dòng `#define` đầu file `QLBH.iss`.

## Cách máy khách dùng gói offline

`QLBH.iss` chép `offline\` vào `C:\QLBH\offline` (riêng `offline\camera` chỉ chép khi tích "Cài nền tảng camera cửa"). Các script cài đặt luôn tìm file trong thư mục này trước, chỉ gọi Internet khi không thấy:

| Thành phần | Hàm / script | Hành vi |
|---|---|---|
| FrankenPHP | `install-windows-frankenphp.ps1` | Dùng zip offline; không có thì tải GitHub |
| Visual C++ | `install-windows-frankenphp.ps1`, `Install-VcRuntime` | Chạy `vc_redist.x64.exe` offline |
| `vendor` | `Install-QlbhComposerDeps` | Giải nén `vendor.zip` bằng `tar.exe`; hỏng mới dùng Composer |
| `cacert.pem` | `Ensure-QlbhCaBundle` | Chép từ offline |
| MySQL | `Install-QlbhMySql`, `Install-MySqlFiles` | Dùng zip offline; không xóa file offline khi gói hỏng |
| Camera AI | `deploy\camera-platform\install-windows.ps1` | Python, wheels, FFmpeg, MediaMTX từ `offline\camera`; wheel không khớp thì thử PyPI |

QLBH Manager dùng `Test-CanInstall` (có gói offline **hoặc** có Internet) thay cho kiểm tra Internet cũ, nên các nút tự sửa vẫn chạy khi không có mạng.

## Kiểm tra bộ cài trước khi giao

1. Máy ảo Windows sạch, **ngắt mạng**, chạy `QLBH-Setup.exe` (Run as administrator).
2. Mở `QLBH-Manager.bat` → **Kiểm tra & tự sửa lỗi**: dòng đầu phải báo "có gói cài offline", MySQL và web phải lên xanh.
3. Mở `http://localhost/setup`, tạo tài khoản, thử đăng nhập, in hóa đơn, xuất Excel (PHP 8.5 với `phpspreadsheet`).
4. Kiểm tra máy khách **không có**: `resources\js`, `resources\css`, `tests`, `package.json`, `vite.config.js`, `.git`, và `.env` của máy phát hành.
5. (Nếu có Camera AI) tích "Cài nền tảng camera cửa" khi cài, rồi chạy Manager → Cài Camera AI.

## Lưu ý

- Bộ cài lớn hơn nhiều so với trước (ước tính 0,6 đến 1 GB với Camera AI) và `lzma2/ultra64` nén lâu; đó là bình thường.
- Mỗi lần đổi `composer.lock`, chạy lại bước tạo gói offline (script tự phát hiện và dựng lại `vendor.zip`).
- Mỗi lần sửa giao diện phải build lại `public\build` rồi phát hành bộ cài mới: máy khách không còn mã nguồn để tự build.
- Tailscale Funnel vẫn cần Internet, không đóng gói offline.
- Gói Ubuntu (`QLBH-Ubuntu-Server.tar.gz`) chưa có chế độ offline và vẫn chứa `resources`, `tests`, `package.json`.
