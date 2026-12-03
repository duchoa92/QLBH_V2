<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Hỏi thử một địa chỉ RTSP bằng lệnh DESCRIBE (không tải hình) để biết chính xác camera trả lời gì:
 * mở được, sai tài khoản/mật khẩu, sai đường dẫn, hay không phản hồi. Không phụ thuộc Laravel nên kiểm thử riêng được.
 */
final class RtspProbe
{
    /**
     * @return array{
     *   reachable: bool, status: ?int, reason: ?string, error: ?string, errno: int,
     *   authenticated: bool, codec: ?string, ms: int, challenge: string, auth_tried: ?string
     * }
     */
    public static function describe(string $url, string $username = '', string $password = '', int $connectTimeout = 3, int $readTimeout = 4): array
    {
        $started = microtime(true);
        $result = ['reachable' => false, 'status' => null, 'reason' => null, 'error' => null, 'errno' => 0, 'authenticated' => false, 'codec' => null, 'ms' => 0, 'challenge' => '', 'auth_tried' => null];
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'], $parts['scheme']) || ! in_array(strtolower($parts['scheme']), ['rtsp', 'rtsps'], true)) {
            $result['error'] = 'Đường dẫn không phải rtsp://';

            return $result;
        }
        $secure = strtolower($parts['scheme']) === 'rtsps';
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? ($secure ? 322 : 554));
        // Tài khoản có thể nằm trong URL (cách cũ); ưu tiên giá trị nhập riêng.
        if ($username === '' && isset($parts['user'])) {
            $username = rawurldecode((string) $parts['user']);
            $password = isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : '';
        }
        $target = ($secure ? 'rtsps' : 'rtsp').'://'.$host.':'.$port.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        $first = self::exchange($host, $port, $secure, $target, null, $connectTimeout, $readTimeout, $result);
        if ($first === null) {
            $result['ms'] = (int) round((microtime(true) - $started) * 1000);

            return $result;
        }
        $result['reachable'] = true;
        $response = $first;
        if ($first['status'] === 401 && $username !== '') {
            $challenges = $first['headers']['www-authenticate'] ?? [];
            // Lưu lại camera yêu cầu kiểu đăng nhập nào để báo lỗi chính xác (không đoán là "sai mật khẩu").
            $result['challenge'] = mb_substr(implode(' | ', $challenges), 0, 200);
            $offersDigest = false;
            $offersBasic = false;
            foreach ($challenges as $challenge) {
                if (stripos($challenge, 'digest') === 0) {
                    $offersDigest = true;
                } elseif (stripos($challenge, 'basic') === 0) {
                    $offersBasic = true;
                }
            }
            // Một số camera công bố cả Digest lẫn Basic nhưng chỉ chấp nhận một trong hai: thử Digest trước, không được thì thử Basic.
            $schemes = ($offersDigest && $offersBasic) ? ['auto', 'basic'] : ['auto'];
            foreach ($schemes as $scheme) {
                $auth = self::authorization($challenges, $username, $password, $target, $scheme);
                if ($auth === null) {
                    continue;
                }
                $result['auth_tried'] = str_starts_with($auth, 'Digest') ? 'digest' : 'basic';
                $second = self::exchange($host, $port, $secure, $target, $auth, $connectTimeout, $readTimeout, $result);
                if ($second === null) {
                    continue;
                }
                $response = $second;
                $result['authenticated'] = $second['status'] !== 401;
                if ($result['authenticated']) {
                    break;
                }
            }
        }
        $result['status'] = $response['status'];
        $result['reason'] = $response['reason'];
        if ($response['status'] === 200) {
            $result['codec'] = self::codec($response['body']);
        }
        $result['ms'] = (int) round((microtime(true) - $started) * 1000);

        return $result;
    }

    /** @return array{status: int, reason: string, headers: array<string, array<int, string>>, body: string}|null */
    private static function exchange(string $host, int $port, bool $secure, string $target, ?string $authorization, int $connectTimeout, int $readTimeout, array &$result): ?array
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(($secure ? 'ssl' : 'tcp').'://'.$host.':'.$port, $errno, $errstr, $connectTimeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            $result['errno'] = (int) $errno;
            $result['error'] = trim($errstr) !== '' ? trim($errstr) : 'Không kết nối được';

            return null;
        }
        stream_set_timeout($socket, $readTimeout);
        $request = "DESCRIBE {$target} RTSP/1.0\r\nCSeq: ".($authorization === null ? 1 : 2)."\r\nUser-Agent: QLBH-CameraTest\r\nAccept: application/sdp\r\n"
            .($authorization !== null ? "Authorization: {$authorization}\r\n" : '')."\r\n";
        fwrite($socket, $request);

        $raw = '';
        $deadline = microtime(true) + $readTimeout;
        while (! str_contains($raw, "\r\n\r\n") && microtime(true) < $deadline) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === '') {
                if (feof($socket) || (stream_get_meta_data($socket)['timed_out'] ?? false)) {
                    break;
                }
                continue;
            }
            $raw .= $chunk;
            if (strlen($raw) > 65536) {
                break;
            }
        }
        if (! str_contains($raw, "\r\n\r\n")) {
            fclose($socket);
            $result['error'] = $raw === '' ? 'Camera nhận kết nối nhưng không trả lời lệnh RTSP (hết thời gian chờ)' : 'Phản hồi RTSP không hợp lệ';

            return null;
        }
        [$head, $body] = explode("\r\n\r\n", $raw, 2);
        $lines = explode("\r\n", $head);
        if (! preg_match('#^RTSP/\d\.\d\s+(\d{3})\s*(.*)$#i', (string) array_shift($lines), $match)) {
            fclose($socket);
            $result['error'] = 'Phản hồi không phải RTSP (có thể sai cổng, đang kết nối vào dịch vụ khác)';

            return null;
        }
        $headers = [];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))][] = trim($value);
            }
        }
        $length = isset($headers['content-length'][0]) ? min(65536, max(0, (int) $headers['content-length'][0])) : 0;
        while (strlen($body) < $length && microtime(true) < $deadline) {
            $chunk = fread($socket, $length - strlen($body));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        fclose($socket);

        return ['status' => (int) $match[1], 'reason' => trim($match[2]), 'headers' => $headers, 'body' => $body];
    }

    /** @param array<int, string> $challenges */
    private static function authorization(array $challenges, string $username, string $password, string $target, string $scheme = 'auto'): ?string
    {
        $digest = null;
        $basic = false;
        foreach ($challenges as $challenge) {
            if (stripos($challenge, 'digest') === 0) {
                $digest = $challenge;
            } elseif (stripos($challenge, 'basic') === 0) {
                $basic = true;
            }
        }
        if ($scheme === 'basic') {
            return $basic ? 'Basic '.base64_encode($username.':'.$password) : null;
        }
        if ($digest !== null) {
            preg_match_all('/(\w+)=(?:"([^"]*)"|([^,\s]+))/', substr($digest, 6), $pairs, PREG_SET_ORDER);
            $params = [];
            foreach ($pairs as $pair) {
                $params[strtolower($pair[1])] = $pair[3] ?? $pair[2];
                if (isset($pair[2]) && $pair[2] !== '') {
                    $params[strtolower($pair[1])] = $pair[2];
                }
            }
            $realm = (string) ($params['realm'] ?? '');
            $nonce = (string) ($params['nonce'] ?? '');
            if ($nonce === '') {
                return null;
            }
            $ha1 = md5($username.':'.$realm.':'.$password);
            $ha2 = md5('DESCRIBE:'.$target);
            $qop = isset($params['qop']) && str_contains((string) $params['qop'], 'auth') ? 'auth' : null;
            if ($qop !== null) {
                $cnonce = bin2hex(random_bytes(8));
                $response = md5($ha1.':'.$nonce.':00000001:'.$cnonce.':auth:'.$ha2);
                $extra = ', qop=auth, nc=00000001, cnonce="'.$cnonce.'"';
            } else {
                $response = md5($ha1.':'.$nonce.':'.$ha2);
                $extra = '';
            }

            return 'Digest username="'.$username.'", realm="'.$realm.'", nonce="'.$nonce.'", uri="'.$target.'", response="'.$response.'"'.$extra
                .(isset($params['opaque']) ? ', opaque="'.$params['opaque'].'"' : '');
        }

        return $basic ? 'Basic '.base64_encode($username.':'.$password) : null;
    }

    /** Tên codec video đầu tiên trong SDP (H264, H265 ...). */
    private static function codec(string $sdp): ?string
    {
        if (preg_match('/a=rtpmap:\d+\s+(H26[45]|HEVC|MJPEG|JPEG|MP4V-ES)\//i', $sdp, $match)) {
            $name = strtoupper($match[1]);

            return $name === 'HEVC' ? 'H265' : $name;
        }

        return null;
    }
}
