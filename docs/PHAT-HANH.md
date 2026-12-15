# Phát triển, đóng gói và cập nhật QLBH

Hướng dẫn thao tác bằng trình duyệt: [Tạo gói cập nhật và phát hành GitHub](HUONG-DAN-CAP-NHAT.html).

## Ba vùng làm việc

1. **Nguồn phát triển:** thư mục gốc của repository. Đây là nơi sửa Laravel, Vue, giao diện, migrations và công cụ build. Chỉ nhóm phát triển làm việc tại đây.
2. **Ubuntu:** `dist/ubuntu/QLBH-Ubuntu-Server.tar.gz` và thư mục đã bung `dist/ubuntu/release/QLBH-Ubuntu-Server/`. Gói có PHP runtime của Laravel và giao diện đã build; không có `.git`, mã Vue/CSS nguồn hoặc bộ kiểm thử.
3. **Windows:** `dist/windows/QLBH-Windows-Setup.zip` là bộ cài, còn `dist/windows/QLBH-Windows-Update.zip` là gói cập nhật runtime. Gói cập nhật chỉ có PHP runtime, `vendor/`, giao diện đã build và các thư mục ứng dụng cần thiết; không có mã Vue/CSS nguồn, tests hoặc `.git`.

Mã nguồn **Ubuntu Server Manager chạy trên máy Windows** nằm tại `tools/ubuntu-server-manager/`. Bộ build cần Python 3, Paramiko và PyInstaller để đóng gói Manager thành EXE; không tải mã nguồn này lên Ubuntu.

Mở công cụ quản trị máy Ubuntu qua SSH bằng `QLBH-Ubuntu-Manager.bat` ở thư mục gốc.

## Tạo gói

Mở ứng dụng bằng cách bấm đúp `Tao-bo-cai-QLBH.bat` ở thư mục gốc. Nếu cần chạy tự động qua PowerShell:

```powershell
powershell -STA -ExecutionPolicy Bypass -File scripts\build-release-packages.ps1 `
  -GitHubRepo git@github.com:OWNER/REPOSITORY.git `
  -Branch main -ReleaseVersion 1.2.0
```

Khi không truyền `-NonInteractive`, script mở cửa sổ nhập URL GitHub, nhánh, phiên bản và chọn thành phần; xác nhận trong cửa sổ sẽ bắt đầu build. Có thể nhập URL SSH cho kho private (server phải được cấp Deploy Key) hoặc URL HTTPS cho kho public. `-NonInteractive` tắt giao diện để dùng trong CI; khi đó truyền trước repository/branch/version cần thiết. Script build giao diện và gói phụ thuộc offline, tạo Windows Setup và gói Windows runtime, lọc payload Ubuntu, ghi `release.json` và SHA-256 vào `MANIFEST.txt`. Có thể bỏ qua bước đã hoàn tất bằng `-SkipFrontend` hoặc `-SkipOffline`. `-SkipCamera` tạo gói nhỏ hơn, không kèm thành phần camera AI.

Chỉ dùng launcher chung; script build Windows và offline là các bước nội bộ của ứng dụng. Sau khi tạo thành công các gói phát hành mới, ứng dụng xóa các file ZIP/TAR cũ ở thư mục `dist` gốc và bản sao Manager trùng nội dung trong `dist/ubuntu`, giữ lại mã nguồn chuẩn trong `tools/ubuntu-server-manager/`.

Trước khi phát hành, commit thay đổi và tạo tag phiên bản. Metadata ghi commit, nhánh, repository và trạng thái workspace. Bộ cài được tạo từ workspace chưa commit có `dirty: true`; Ubuntu Manager từ chối so sánh bản đó với GitHub để tránh thông báo/cập nhật sai commit.

## Cập nhật trực tiếp từ trang web (Windows và Ubuntu)

Trong **Cài đặt → Cập nhật phần mềm**, quản trị viên có thể tải gói runtime lên để web tự áp dụng, hoặc cấu hình GitHub rồi chọn tải và áp dụng release mới nhất. Khối cấu hình GitHub được thu gọn mặc định. Web chỉ dùng gói đúng nền tảng: `QLBH-Windows-Update.zip` trên Windows và `QLBH-Ubuntu-Server.tar.gz` trên Ubuntu; không dùng gói Windows Setup làm gói nâng cấp.

Gói runtime cần được đính kèm vào GitHub Release cùng `release.json` và `MANIFEST.txt`. Giao diện chấp nhận file tối đa 512 MB. Quá trình cập nhật giữ `.env`, database, `storage`, cache bootstrap, chứng chỉ và thư mục upload; sao lưu mã hiện tại, chạy migrations, xóa cache và khởi động lại web. Nếu cập nhật mã thất bại, mã cũ được khôi phục. Bản sao lưu database không tự khôi phục khi một migration đã thay đổi dữ liệu rồi mới thất bại; migrations cần được viết tương thích và có phương án rollback dữ liệu riêng.

Trên Ubuntu, lần đầu triển khai cần cài helper quyền giới hạn bằng Ubuntu Manager hoặc chạy `sudo bash scripts/install-web-updater.sh` tại thư mục ứng dụng. Helper được cài root-owned, chỉ chấp nhận gói có UUID trong kho cập nhật; migration chạy bằng user web. Trên Windows, web tạo một Scheduled Task SYSTEM riêng cho lần cập nhật để tác vụ không bị dừng cùng web server. Bản Windows cài trước khi có `scripts/apply-windows-update.ps1` cần được triển khai lại bằng Manager/Setup trước khi dùng cập nhật web.

## Kiểm tra và cập nhật Ubuntu

Ubuntu Server Manager đọc repository và nhánh đã cấu hình, kiểm tra commit mới khi kết nối và định kỳ, rồi hiện thông báo. Cập nhật từ GitHub dùng quyền Git đã cấu hình trên server. Khi server chỉ cài từ gói tar, Manager clone nhánh được chọn vào thư mục tạm và đồng bộ file ứng dụng runtime, giữ `.env`, `storage`, cấu hình camera và chứng chỉ; sau đó chạy luồng backup/migrate/cache hiện có.

Kho private phù hợp khi phát triển sản phẩm thương mại. Mỗi server cần quyền đọc kho qua Deploy Key để cập nhật trực tiếp từ Git. Nếu không muốn cấp quyền đọc repository cho máy khách, nên phát hành bộ cập nhật đóng gói có xác thực qua một kênh phân phối riêng; kiểm tra nhánh GitHub không thể tự thay thế hệ thống cấp quyền/tải artifact đó.

Chưa có URL repository được cấu hình mặc định trong workspace này. Nhập URL SSH/HTTPS và nhánh trong Manager hoặc truyền `-GitHubRepo` khi đóng gói.

## Gỡ QLBH trên Windows

`QLBH-Setup.exe` đăng ký uninstaller trong Windows Programs. Khi gỡ, hook dừng và xóa scheduled tasks/service, runtime riêng của QLBH, firewall rule và shortcut. MySQL data, Laravel `storage/app` (file tải lên), SQLite database nếu có, cùng `.env` được chuyển vào `C:\ProgramData\QLBH-Data\uninstall-<thời gian>` để người quản trị quyết định sao lưu hoặc xóa sau. Cache, log và runtime bị xóa. Thành phần dùng chung của Windows không bị gỡ.

## Giới hạn xác minh hiện tại

Đóng gói tạo installer Windows và phụ thuộc offline nên cần chạy trên máy build có Inno Setup, Composer/Node và các gói offline hợp lệ. URL repository chưa có, vì vậy không thể xác nhận xác thực GitHub, quyền Deploy Key hoặc một lần cập nhật đầu cuối tới server thật.
