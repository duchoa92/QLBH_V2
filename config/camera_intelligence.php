<?php

return [
    // Địa chỉ Laravel (cùng máy) gọi MediaMTX. Tự chọn: Ubuntu có chứng chỉ /etc/ssl/qlbh => MediaMTX chạy TLS (https), còn lại http.
    // Controller còn tự thử scheme còn lại nếu gọi lỗi, nên đổi máy/cài lại không cần sửa .env.
    'mediamtx_webrtc_url' => (static function (): string {
        $value = trim((string) env('MEDIAMTX_WEBRTC_URL', ''));
        if ($value !== '' && strtolower($value) !== 'auto') {
            return $value;
        }

        return (PHP_OS_FAMILY !== 'Windows' && is_file('/etc/ssl/qlbh/server.crt') ? 'https' : 'http').'://127.0.0.1:8889';
    })(),
    // Địa chỉ trình duyệt dùng để xin luồng WebRTC từ MediaMTX. Mặc định TỰ CHỌN theo hệ điều hành, không cần sửa .env:
    //  - Windows: MediaMTX chỉ nghe ở 127.0.0.1:8889 (không TLS, nên không dính chứng chỉ gắn với một IP và đổi IP không hỏng).
    //    Trình duyệt gọi qua Laravel (HTTPS của chính trang web) => giá trị rỗng, xem useCameraIntelligenceWebrtc.js.
    //  - Ubuntu/Linux: cũng đi qua Laravel (trước đây gọi thẳng https://<host>:8889 nên trình duyệt báo chưa tin chứng chỉ).
    // Đặt trong .env để ép: MEDIAMTX_BROWSER_WEBRTC_URL=proxy (luôn qua Laravel) hoặc =https://địa-chỉ:8889 (gọi thẳng);
    // để trống hoặc =auto thì dùng cách tự chọn.
    'mediamtx_browser_webrtc_url' => (static function (): string {
        $value = trim((string) env('MEDIAMTX_BROWSER_WEBRTC_URL', ''));
        if (strtolower($value) === 'proxy') {
            return '';
        }
        if ($value !== '' && strtolower($value) !== 'auto') {
            return $value;
        }
        // Mặc định MỌI hệ điều hành: trình duyệt xin luồng qua Laravel (HTTPS của chính trang web), không gọi thẳng :8889.
        // Nhờ vậy không cần cài chứng chỉ gốc riêng cho cổng MediaMTX. Hình ảnh vẫn truyền thẳng MediaMTX -> trình duyệt (UDP/TCP 8189).
        return '';
    })(),
    // Laravel calls this loopback-only endpoint to convert enrolment images to
    // the same SFace embedding used by the background camera service.
    'service_url' => env('CAMERA_INTELLIGENCE_URL', 'http://127.0.0.1:9070'),
    'default_view_path' => env('MEDIAMTX_DEFAULT_VIEW_PATH', 'door-1-view'),
];
