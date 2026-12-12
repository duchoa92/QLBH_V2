# Phát triển, đóng gói và cập nhật QLBH

## Ba vùng làm việc

1. **Nguồn phát triển:** thư mục gốc của repository. Đây là nơi sửa Laravel, Vue, giao diện, migrations và công cụ build. Chỉ nhóm phát triển làm việc tại đây.
2. **Ubuntu:** `dist/ubuntu/QLBH-Ubuntu-Server.tar.gz` và thư mục đã bung `dist/ubuntu/release/QLBH-Ubuntu-Server/`. Chỉ tải gói tar lên máy Ubuntu. Gói có PHP runtime của Laravel và tài nguyên đã build vì đó là thành phần cần để ứng dụng hoạt động; không có `.git`, mã Vue/CSS nguồn hoặc bộ kiểm thử.
3. **Windows:** `dist/windows/QLBH-Windows-Setup.zip` và thư mục đã bung `dist/windows/release/`. Gói có `QLBH-Setup.exe` cùng `QLBH-Ubuntu-Manager.exe` để quản trị server Ubuntu. Không kèm mã Python của Manager.

Mã nguồn **Ubuntu Server Manager chạy trên máy Windows** nằm tại `tools/ubuntu-server-manager/`. Bộ build cần Python 3, Paramiko và PyInstaller để đóng gói Manager thành EXE; không tải mã nguồn này lên Ubuntu.

Mở công cụ quản trị máy Ubuntu qua SSH bằng `QLBH-Ubuntu-Manager.bat` ở thư mục gốc.

## Tạo gói

Mở ứng dụng bằng cách bấm đúp `Tao-bo-cai-QLBH.bat` ở thư mục gốc. Nếu cần chạy tự động qua PowerShell:

```powershell
powershell -STA -ExecutionPolicy Bypass -File scripts\build-release-packages.ps1 `
  -GitHubRepo git@github.com:OWNER/REPOSITORY.git `
  -Branch main -ReleaseVersion 1.2.0
```

Khi không truyền `-NonInteractive`, script mở cửa sổ nhập URL GitHub, nhánh, phiên bản và chọn thành phần; xác nhận trong cửa sổ sẽ bắt đầu build. Có thể nhập URL SSH cho kho private (server phải được cấp Deploy Key) hoặc URL HTTPS cho kho public. `-NonInteractive` tắt giao diện để dùng trong CI; khi đó truyền trước repository/branch/version cần thiết. Script build giao diện và gói phụ thuộc offline, tạo Windows Setup, lọc payload Ubuntu, ghi `release.json` và SHA-256 vào `MANIFEST.txt`. Có thể bỏ qua bước đã hoàn tất bằng `-SkipFrontend` hoặc `-SkipOffline`. `-SkipCamera` tạo gói nhỏ hơn, không kèm thành phần camera AI.

Chỉ dùng launcher chung; script build Windows và offline là các bước nội bộ của ứng dụng. Sau khi tạo thành công cả hai gói mới, ứng dụng xóa các file ZIP/TAR cũ ở thư mục `dist` gốc và bản sao Manager trùng nội dung trong `dist/ubuntu`, giữ lại mã nguồn chuẩn trong `tools/ubuntu-server-manager/`.

Trước khi phát hành, commit thay đổi và tạo tag phiên bản. Metadata ghi commit, nhánh, repository và trạng thái workspace. Bộ cài được tạo từ workspace chưa commit có `dirty: true`; Ubuntu Manager từ chối so sánh bản đó với GitHub để tránh thông báo/cập nhật sai commit.

## Kiểm tra và cập nhật Ubuntu

Ubuntu Server Manager đọc repository và nhánh đã cấu hình, kiểm tra commit mới khi kết nối và định kỳ, rồi hiện thông báo. Cập nhật từ GitHub dùng quyền Git đã cấu hình trên server. Khi server chỉ cài từ gói tar, Manager clone nhánh được chọn vào thư mục tạm và đồng bộ file ứng dụng runtime, giữ `.env`, `storage`, cấu hình camera và chứng chỉ; sau đó chạy luồng backup/migrate/cache hiện có.

Kho private phù hợp khi phát triển sản phẩm thương mại. Mỗi server cần quyền đọc kho qua Deploy Key để cập nhật trực tiếp từ Git. Nếu không muốn cấp quyền đọc repository cho máy khách, nên phát hành bộ cập nhật đóng gói có xác thực qua một kênh phân phối riêng; kiểm tra nhánh GitHub không thể tự thay thế hệ thống cấp quyền/tải artifact đó.

Chưa có URL repository được cấu hình mặc định trong workspace này. Nhập URL SSH/HTTPS và nhánh trong Manager hoặc truyền `-GitHubRepo` khi đóng gói.

## Gỡ QLBH trên Windows

`QLBH-Setup.exe` đăng ký uninstaller trong Windows Programs. Khi gỡ, hook dừng và xóa scheduled tasks/service, runtime riêng của QLBH, firewall rule và shortcut. MySQL data, Laravel `storage/app` (file tải lên), SQLite database nếu có, cùng `.env` được chuyển vào `C:\ProgramData\QLBH-Data\uninstall-<thời gian>` để người quản trị quyết định sao lưu hoặc xóa sau. Cache, log và runtime bị xóa. Thành phần dùng chung của Windows không bị gỡ.

## Giới hạn xác minh hiện tại

Đóng gói tạo installer Windows và phụ thuộc offline nên cần chạy trên máy build có Inno Setup, Composer/Node và các gói offline hợp lệ. URL repository chưa có, vì vậy không thể xác nhận xác thực GitHub, quyền Deploy Key hoặc một lần cập nhật đầu cuối tới server thật.
