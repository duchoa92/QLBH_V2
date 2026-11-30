# QLBH Server trên Ubuntu 22.04/24.04

## Cài mới

```bash
sudo mkdir -p /var/www/qlbh
sudo tar -xzf QLBH-Ubuntu-Server.tar.gz -C /var/www/qlbh --strip-components=1
cd /var/www/qlbh
sudo bash scripts/install-ubuntu.sh --https --with-mariadb --db-user qlbh --db-pass 'DoiMatKhauManh'
```

Script cài Nginx, PHP-FPM, Composer, MariaDB, cron, quyền thư mục và các tác vụ nền. Mở `https://<IP-may-chu>/setup` để tạo quản trị viên và hoàn tất cài đặt.

Nếu không dùng camera, thêm `--no-camera`. Để cấu hình IP tĩnh ngay trong lúc cài, thêm `--static-ip`. Không ghi mật khẩu trong lịch sử shell: bỏ `--db-pass`, script sẽ hỏi mật khẩu.

## Kiểm tra và test

```bash
cd /var/www/qlbh
sudo bash scripts/qlbh-doctor.sh
sudo -u www-data php artisan about
curl -kI https://127.0.0.1/login || curl -I http://127.0.0.1/login
sudo -u www-data php artisan test
```

Doctor kiểm tra mạng, dịch vụ, trang web, cron, sao lưu và dung lượng đĩa. Lệnh test có thể mất vài phút và chỉ nên chạy ngoài giờ bán hàng.

## Lệnh vận hành

```bash
# Xem trạng thái các dịch vụ chính
sudo systemctl status nginx php8.4-fpm mariadb cron

# Xem lỗi web gần nhất
sudo tail -n 100 /var/www/qlbh/storage/logs/laravel.log
sudo tail -n 100 /var/log/nginx/error.log

# Chạy lại lịch nền và kiểm tra lại
sudo -u www-data php /var/www/qlbh/artisan schedule:run
sudo bash /var/www/qlbh/scripts/qlbh-doctor.sh

# Cập nhật mã nguồn đã có sẵn trên máy
sudo bash /var/www/qlbh/scripts/update.sh
```

## Khắc phục lỗi thường gặp

| Hiện tượng | Cách xử lý |
|---|---|
| Web trả 502 | `sudo systemctl restart php8.4-fpm nginx`; nếu dùng PHP phiên bản khác, thay `8.4` theo `php -v`. |
| Web trả 403 hoặc không ghi được ảnh/sao lưu | `sudo chown -R www-data:www-data /var/www/qlbh/storage /var/www/qlbh/bootstrap/cache`. |
| Không vào được database ở `/setup` | Kiểm tra `sudo systemctl status mariadb`; dùng tài khoản đã tạo bằng `--db-user`. |
| IP thay đổi | `sudo bash scripts/set-static-ip.sh`, rồi chạy `sudo bash scripts/install-ubuntu.sh --https` để cấp lại chứng chỉ. |
| Cron hoặc sao lưu không chạy | `sudo bash scripts/install-ubuntu-scheduler.sh`, rồi chạy doctor để xem dòng lỗi cụ thể. |
| Hết dung lượng | Dùng doctor xác định ổ đĩa; sao lưu dữ liệu trước khi xóa bản sao lưu cũ. |

Không mở cổng MySQL 3306 ra Internet. Chỉ công khai HTTPS qua reverse proxy hoặc tunnel đã cấu hình.
