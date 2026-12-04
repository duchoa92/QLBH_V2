# Danh sách thành phần cần cài cho QLBH trên Windows (dùng để làm bộ cài)

Tài liệu này liệt kê mọi thứ mà QLBH Manager hiện đang tự tải về và cài. Khi làm bộ cài (`QLBH-Setup.exe`), mỗi dòng nên được **đóng gói sẵn** (chạy được khi không có Internet) hoặc **tải khi cài** (bộ cài báo tiến trình từng bước).

Các phiên bản và địa chỉ tải lấy từ mã nguồn hiện tại (`scripts\*.ps1`, `deploy\camera-platform\install-windows.ps1`). Dung lượng chỉ ghi khi trong mã có số liệu.

## Trạng thái đóng gói offline

Bộ cài hiện **đã đóng gói sẵn** các mục A1, A2, A4, A5, A6, A7, A8, A9 và (nếu build không dùng `-SkipCamera`) C10 đến C14 vào thư mục `offline\` (xem `docs\DONG-GOI-PHAT-HANH.md`). Các script cài đặt dùng file offline trước, chỉ tải Internet khi thiếu. Mục A3 đi kèm gói FrankenPHP. Mục B không cần trên máy khách. Mục D (Tailscale) vẫn cần Internet.

## A. Bắt buộc (web bán hàng chạy được)

| # | Thành phần | Phiên bản | Nguồn tải | Cài vào | Ai cài hiện nay | Đề xuất cho bộ cài |
|---|---|---|---|---|---|---|
| 1 | Microsoft Visual C++ Redistributable x64 | bản mới nhất 2015-2022 | `https://aka.ms/vs/17/release/vc_redist.x64.exe` | Hệ thống | Manager (`Install-VcRuntime`) | Đóng gói `vc_redist.x64.exe`, chạy `/install /quiet /norestart` nếu chưa có |
| 2 | FrankenPHP (gồm Caddy + PHP CLI) | 1.13.6 (PHP 8.5.x) | `https://github.com/php/frankenphp/releases/download/v1.13.6/frankenphp-windows-x86_64.zip` | `C:\ProgramData\QLBH\frankenphp\bin` | `install-windows-frankenphp.ps1` | Đóng gói zip, giải nén sẵn |
| 3 | Extension PHP | curl, fileinfo, gd, intl, mbstring, openssl, pdo_mysql, pdo_sqlite, zip | Đi kèm gói FrankenPHP (thư mục `ext`) | `php.ini` | `install-windows-frankenphp.ps1` ghi `php.ini` | Ghi sẵn `php.ini` trong bộ cài |
| 4 | Thư viện PHP (`vendor`) | theo `composer.lock` | Packagist, qua Composer | `C:\QLBH\vendor` | Manager (`Install-QlbhComposerDeps`) | **Đóng gói sẵn thư mục `vendor`** (cài `composer install --no-dev --optimize-autoloader` trên máy build). Khách không cần Composer và Internet |
| 5 | Composer | bản stable mới nhất | `https://getcomposer.org/download/latest-stable/composer.phar` | `C:\ProgramData\QLBH\composer` | Manager | Chỉ cần ở máy build nếu đã đóng gói `vendor` |
| 6 | Chứng chỉ gốc cho PHP (`cacert.pem`) | bản mới nhất | `https://curl.se/ca/cacert.pem` | `C:\ProgramData\QLBH\frankenphp\cacert.pem`, khai báo `curl.cainfo` và `openssl.cafile` | Manager (`Repair-Ssl`) | Đóng gói sẵn và ghi vào `php.ini` |
| 7 | MySQL Community Server | 8.4.3 | `https://cdn.mysql.com/archives/mysql-8.4/mysql-8.4.3-winx64.zip` (dự phòng: `.../Downloads/MySQL-8.4/...`) | `C:\ProgramData\QLBH\mysql`, service `QLBHMySQL`, cổng 3307, chỉ nghe `127.0.0.1` | Manager (`Install-QlbhMySql`) | Đóng gói zip (khoảng 250 MB), `--initialize-insecure`, đăng ký service, tạo database `qlbh`, chạy `migrate` |
| 8 | Giao diện đã build (`public\build`) | theo `package-lock.json` | Build bằng Node trên máy phát hành | `C:\QLBH\public\build` | Manager chạy `npm ci` + `npm run build` nếu thiếu | **Build sẵn khi tạo bộ cài**, khách không cần Node.js |
| 9 | Model nhận diện khuôn mặt cho trình duyệt | `@vladmandic/human` | Sao chép từ `node_modules` bằng `scripts\copy-face-models.mjs` | `C:\QLBH\public\models\human` | Bước build | Build sẵn |

## B. Chỉ cần khi build giao diện (không cần trên máy khách nếu đã build sẵn)

| Thành phần | Phiên bản | Nguồn | Ghi chú |
|---|---|---|---|
| Node.js LTS | 20.19+ hoặc 22.12+ (Manager cài 22.x) | `winget install OpenJS.NodeJS.LTS`, hoặc `https://nodejs.org/dist/latest-v22.x/` | Dùng cho `npm ci` và `npm run build` |
| Gói npm | theo `package.json` / `package-lock.json` | registry.npmjs.org | Runtime: `@undecaf/zbar-wasm`, `@vladmandic/human`, `@zxing/browser`, `chart.js`, `jsbarcode`, `jszip`, `lucide-vue-next`, `mitt`, `vue-chartjs`, `vue-sonner` (kèm Vite, Vue, Inertia, Tailwind ở phần dev) |

## C. Tùy chọn: Camera AI (nhận diện khuôn mặt, camera RTSP)

| # | Thành phần | Phiên bản | Nguồn tải | Ghi chú |
|---|---|---|---|---|
| 10 | Python (64-bit, có `py` launcher) | 3.12 (chấp nhận 3.10 đến 3.14) | `winget install Python.Python.3.12` hoặc python.org | Tạo venv ở `camera-intelligence\.venv` |
| 11 | Thư viện Python | `fastapi 0.116.1`, `uvicorn[standard] 0.35.0`, `pydantic 2.12.5`, `PyYAML 6.0.3`, `numpy 2.3.5`, `openvino 2026.4.1`, `opencv-python-headless 4.14.0.94`, `Pillow 11.3.0` | PyPI (`pip install --only-binary=:all: -r requirements.txt`) | Đóng gói sẵn thư mục `.venv` hoặc thư mục wheel nếu cần cài offline (venv phải cùng phiên bản Python) |
| 12 | Model nhận diện (OpenVINO) | do `camera-intelligence\tools\fetch_models.py` tải | Theo script | Đóng gói sẵn thư mục model |
| 13 | FFmpeg (bản LGPL shared, win64) | master mới nhất | `https://github.com/BtbN/FFmpeg-Builds/releases/download/latest/ffmpeg-master-latest-win64-lgpl-shared.zip` | `deploy\camera-platform\runtime\ffmpeg` |
| 14 | MediaMTX (máy chủ video WebRTC/RTSP) | 1.16.1 | `https://github.com/bluenviron/mediamtx/releases/download/v1.16.1/mediamtx_v1.16.1_windows_amd64.zip` | `deploy\camera-platform\runtime\mediamtx.exe`, cổng 8889/8554 |

Camera AI do `deploy\camera-platform\install-windows.ps1` cài; Manager gọi script này khi trang Cài đặt của QLBH bật nhận diện mà còn thiếu thành phần.

## D. Tùy chọn khác

| Thành phần | Nguồn | Khi nào cần |
|---|---|---|
| Tailscale (Funnel, truy cập từ xa) | `winget install Tailscale.Tailscale` | Chỉ khi bật `-EnableFunnel`; cần đăng nhập Tailscale một lần |
| winget | Có sẵn trên Windows 10/11 mới | Dùng để cài Node.js, Python, Tailscale; Manager có đường dự phòng tải trực tiếp cho Node.js |

## E. Thứ bộ cài phải tạo trên máy (không phải tải)

- **Service Windows:** `QLBHMySQL` (tự chạy cùng Windows).
- **Tác vụ nền (Task Scheduler, chạy bằng SYSTEM):** `QLBH FrankenPHP`, `QLBH Helper`, `QLBH Laravel Scheduler` (chạy `php artisan schedule:run` mỗi phút), `QLBH Camera Stack`, `QLBH Camera Intelligence`.
- **Tường lửa:** mở cổng web (80 hoặc 8080) và HTTPS (443 hoặc 8443), chỉ cho mạng nội bộ. Không mở cổng MySQL 3307.
- **Thư mục:** `C:\QLBH` (mã nguồn), `C:\ProgramData\QLBH\frankenphp`, `\mysql`, `\caddy` (chứng chỉ HTTPS), `\composer`, `\bin`, `\inbox`, `\backup`.
- **Tệp cấu hình:** `.env` từ `.env.example` (MySQL `127.0.0.1:3307`, database `qlbh`, user `root`, mật khẩu trống, `APP_KEY` sinh bằng `key:generate`); `runtime.json`; `Caddyfile`; `php.ini`; `my.ini`.
- **Chứng chỉ HTTPS cho điện thoại:** Caddy tự tạo chứng chỉ gốc; bộ cài xuất `public\certs\rootCA.crt` để điện thoại cài.

## F. Điều kiện hệ thống

- Windows 10/11 64-bit, PowerShell 5.1, quyền Administrator.
- Internet **không bắt buộc** khi dùng bộ cài đầy đủ (đã kèm thư mục `offline`). Chỉ cần Internet cho Tailscale và khi bộ cài được build với `-SkipCamera` mà vẫn muốn dùng Camera AI.
- Ổ đĩa trống đủ cho MySQL, FrankenPHP, `vendor`, và (nếu dùng Camera AI) Python, OpenVINO, FFmpeg.
- Cổng 80, 443, 3307 chưa bị chương trình khác chiếm (Apache/nginx của Laragon, IIS, MySQL cũ).

## G. Lỗi đã gặp khi triển khai, bộ cài cần tránh

1. **Tệp `.ps1` UTF-8 không có BOM:** Windows PowerShell 5.1 đọc như ANSI, hỏng tiếng Việt và báo lỗi cú pháp (`Unexpected token 'Æ°á»£c'`), làm mất cả nhóm hàm. Mọi `.ps1` có ký tự không phải ASCII phải lưu **UTF-8 with BOM**. `QLBH-Manager.bat` đã tự thêm BOM trước khi mở Manager.
2. **PHP 8.5 và `phpoffice/phpspreadsheet 1.30.x`:** gói này khai báo `php <8.5`. Cài `vendor` bằng `--ignore-platform-req=php`, hoặc nâng/đổi gói. Cần thử xuất Excel sau khi cài.
3. **`cURL error 60` (VietQR):** PHP Windows không có chứng chỉ gốc, cần `cacert.pem` khai báo trong `php.ini` (mục A6).
4. **Web timeout khi chưa có MySQL:** session, cache và queue lưu trong CSDL nên mọi trang chờ kết nối. Phải có MySQL chạy trước khi kiểm tra web.
5. **`vendor` không nằm trong git/zip mã nguồn** (`.gitignore`): bộ cài đóng gói sẵn dưới dạng `offline\vendor.zip` (tạo bằng `build-offline-bundle.ps1`).
6. **Service `QLBHMySQL` không bật, không có `mysqld.log`:** `mysqld.exe` chết trước khi ghi log (thiếu Visual C++/DLL, `my.ini` hoặc đường dẫn service sai, thư mục dữ liệu chưa khởi tạo, thiếu quyền). Bộ cài nên chạy `mysqld --console` thử sau khi đăng ký service và in lỗi thật; logic có sẵn trong `Repair-MySql` (`scripts\qlbh-manager-install.ps1`).

