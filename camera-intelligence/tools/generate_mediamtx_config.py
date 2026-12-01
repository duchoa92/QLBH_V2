"""Generate MediaMTX paths from the one canonical camera-intelligence config."""
from __future__ import annotations

import argparse
from pathlib import Path
import sys

import yaml

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from app.config import load_config

HEADER = {
    'api': True,
    'apiAddress': '127.0.0.1:9997',
    # Metrics are not consumed by QLBH.  Disabling the optional listener
    # avoids a stale prior MediaMTX process on port 9998 preventing the video
    # server itself from starting after an update or Windows logon.
    'metrics': False,
    # Keep the RTSP listener local and TCP-only. It is only used for the
    # MediaMTX relay itself and diagnostics: Camera Intelligence reads each
    # camera's view sub-stream directly to avoid stale-frame buffering.
    'rtsp': True,
    'rtspAddress': '127.0.0.1:8554',
    'rtspTransports': ['tcp'],
    # QLBH doesn't use these public protocols; disable their unused listeners
    # so an unrelated local service cannot prevent WebRTC from starting.
    'rtmp': False,
    'hls': False,
    'srt': False,
    'webrtc': True,
    'webrtcAddress': ':8889',
    'webrtcLocalUDPAddress': ':8189',
    # TCP is a LAN fallback when UDP is filtered by a Windows firewall/router.
    # Browsers still prefer UDP when it is available.
    'webrtcLocalTCPAddress': ':8189',
    # Windows may include VPN/virtual adapters in automatic discovery. Use the
    # explicit, validated hosts below instead so local browsers can always use
    # loopback and LAN browsers receive the actual Laragon host address.
    'webrtcIPsFromInterfaces': False,
    # Kept empty because interface discovery is intentionally disabled.
    'webrtcIPsFromInterfacesList': [],
    'pathDefaults': {'rtspTransport': 'tcp', 'sourceOnDemand': False},
}

# TLS cho MediaMTX chỉ bật khi được truyền chứng chỉ rõ ràng (Ubuntu: scripts/camera-platform-control.sh truyền --certificate/--private-key).
# Windows KHÔNG còn tự lấy storage/app/ssl/qlbh-lan.crt: file đó gắn cứng một địa chỉ IP lúc tạo, nên đổi IP (IP động, khởi động lại
# modem) là trình duyệt báo ERR_CERT_AUTHORITY_INVALID. Thay vào đó MediaMTX chỉ nghe ở 127.0.0.1:8889 (HTTP) và trình duyệt gọi qua
# Laravel (HTTPS của chính trang web, luôn theo địa chỉ hiện tại): xem MEDIAMTX_BROWSER_WEBRTC_URL trong .env.
parser = argparse.ArgumentParser()
parser.add_argument('--config', default='config.yaml')
parser.add_argument('--output', required=True)
parser.add_argument('--certificate')
parser.add_argument('--private-key')
args = parser.parse_args()
config = load_config(args.config)
certificate = Path(args.certificate) if args.certificate else None
private_key = Path(args.private_key) if args.private_key else None
paths = {}
for camera in config.cameras:
    if camera.enabled:
        paths[camera.id] = {'source': camera.ai_rtsp_url}
        paths[f'{camera.id}-view'] = {'source': camera.view_rtsp_url}
document = HEADER | {'paths': paths}
document['webrtcAdditionalHosts'] = config.server.webrtc_additional_hosts
if certificate and private_key and certificate.is_file() and private_key.is_file():
    document['webrtcEncryption'] = True
    document['webrtcServerCert'] = str(certificate).replace('\\', '/')
    document['webrtcServerKey'] = str(private_key).replace('\\', '/')
else:
    # Không TLS: chỉ máy chủ (Laravel proxy, chẩn đoán) gọi được, thiết bị khác trong LAN không chạm tới cổng 8889.
    document['webrtcAddress'] = '127.0.0.1:8889'
document['webrtcAllowOrigins'] = ['*']
Path(args.output).write_text(yaml.safe_dump(document, sort_keys=False, allow_unicode=True), encoding='utf-8')
print(f'Generated {args.output} for {len(paths) // 2} camera(s)')
