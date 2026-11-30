from __future__ import annotations

import json
import ssl
import urllib.error
import urllib.request
from datetime import datetime, timezone
from urllib.parse import urlsplit

_LOOPBACK = {"127.0.0.1", "localhost", "::1"}


class EventPublisher:
    """Gui su kien/heartbeat toi API QLBH.

    Tren Windows/Laragon, http://127.0.0.1/api thuong KHONG phai vhost cua QLBH (Apache tra "Not Found").
    Vi vay worker gui header Host cua QLBH (``host``) toi dia chi loopback va tu thu lan luot cac URL
    (``alternates``: http/https), nho URL da chay duoc. Chung chi HTTPS chi bo qua khi dich la loopback.
    """

    def __init__(self, url: str, key: str, timeout: float, host: str | None = None, alternates: list[str] | tuple[str, ...] = ()) -> None:
        self.key, self.timeout, self.host = key, timeout, host or None
        primary = url.rstrip('/')
        self.urls = [primary] + [item.rstrip('/') for item in alternates if item and item.rstrip('/') != primary]
        self.active = 0
        # These events are sent only to the local QLBH API (or to its private
        # LAN address in a container deployment).  Never inherit a browser or
        # developer proxy here: a stale localhost proxy makes an otherwise
        # healthy worker appear disconnected and prevents overlays/visits from
        # reaching Laravel.
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        insecure = ssl.create_default_context()
        insecure.check_hostname = False
        insecure.verify_mode = ssl.CERT_NONE
        self.loopback_opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=insecure))

    def _open(self, base: str, path: str, body: bytes) -> dict:
        headers = {"Content-Type": "application/json", "Accept": "application/json", "X-Camera-Key": self.key}
        if self.host:
            headers["Host"] = self.host
        request = urllib.request.Request(base + path, data=body, method="POST", headers=headers)
        opener = self.loopback_opener if (urlsplit(base).hostname or "") in _LOOPBACK else self.opener
        with opener.open(request, timeout=self.timeout) as response:
            return json.loads(response.read() or b"{}")

    def post(self, path: str, payload: dict) -> dict:
        body = json.dumps(payload, separators=(",", ":")).encode()
        last_error: Exception | None = None
        for offset in range(len(self.urls)):
            index = (self.active + offset) % len(self.urls)
            try:
                result = self._open(self.urls[index], path, body)
                self.active = index
                return result
            except urllib.error.HTTPError as error:
                # 404/405/421/3xx: dia chi nay khong phai vhost QLBH -> thu dia chi ke tiep. Loi khac (401, 422, 5xx) la
                # phan hoi that tu QLBH nen tra ve ngay.
                if error.code in (301, 302, 303, 307, 308, 404, 405, 421) and len(self.urls) > 1:
                    last_error = error
                    continue
                raise
            except (urllib.error.URLError, OSError) as error:
                last_error = error
                continue
        assert last_error is not None
        raise last_error

    @staticmethod
    def now() -> str:
        return datetime.now(timezone.utc).isoformat().replace("+00:00", "Z")
