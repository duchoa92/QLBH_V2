<?php

return [
    // Kept for the legacy same-machine WHEP proxy.
    'mediamtx_webrtc_url' => env('MEDIAMTX_WEBRTC_URL', 'http://127.0.0.1:8889'),
    // Địa chỉ trình duyệt dùng để xin luồng WebRTC từ MediaMTX. Mặc định TỰ CHỌN theo hệ điều hành, không cần sửa .env:
    //  - Windows: MediaMTX chỉ nghe ở 127.0.0.1:8889 (không TLS, nên không dính chứng chỉ gắn với một IP và đổi IP không hỏng).
    //    Trình duyệt gọi qua Laravel (HTTPS của chính trang web) => giá trị rỗng, xem useCameraIntelligenceWebrtc.js.
    //  - Ubuntu/Linux: MediaMTX có chứng chỉ riêng (scripts/camera-platform-control.sh) nên trình duyệt gọi thẳng https://<host>:8889.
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
        if (PHP_OS_FAMILY === 'Windows') {
            return '';
        }
        $host = parse_url((string) env('APP_URL', 'https://127.0.0.1'), PHP_URL_HOST) ?: '127.0.0.1';

        return 'https://'.$host.':8889';
    })(),
    // Laravel calls this loopback-only endpoint to convert enrolment images to
    // the same SFace embedding used by the background camera service.
    'service_url' => env('CAMERA_INTELLIGENCE_URL', 'http://127.0.0.1:9070'),
    'default_view_path' => env('MEDIAMTX_DEFAULT_VIEW_PATH', 'door-1-view'),
];
