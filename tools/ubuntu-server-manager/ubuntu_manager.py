"""
QLBH Server Manager - quản lý máy Ubuntu chạy QLBH từ Windows.
Giao diện web (manager_ui.html) chạy cục bộ trên máy bạn, kết nối SSH/SFTP thật tới Ubuntu.

Cài đặt:  pip install paramiko
Chạy:     bấm đúp Chay_Ubuntu_Manager.bat  (hoặc: python ubuntu_manager.py)
Thoát:    đóng cửa sổ giao diện, ứng dụng tự tắt.
"""
import codecs
import json
import os
import posixpath
import re
import secrets
import shlex
import socket
import stat
import subprocess
import sys
import threading
import time
import traceback
import webbrowser
from concurrent.futures import ThreadPoolExecutor
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs, quote

import paramiko

HOME = os.path.expanduser("~")
CONFIG = os.path.join(HOME, ".ubuntu_manager.json")
LOGFILE = os.path.join(HOME, ".ubuntu_manager.log")
BASE = getattr(sys, "_MEIPASS", os.path.dirname(os.path.abspath(__file__)))
UI_FILE = os.path.join(BASE, "manager_ui.html")
_OFFLINE = os.path.join(BASE, "manager_ui_offline.html")
if os.path.exists(_OFFLINE):  # ưu tiên bản offline (không cần Internet) nếu đã tạo
    UI_FILE = _OFFLINE
TOKEN = secrets.token_urlsafe(24)
ANSI = re.compile(r"\x1b\[[0-9;?]*[A-Za-z]")
LIFE = {"ping": 0.0, "bye": 0.0, "start": time.time()}


def log_error(msg):
    try:
        with open(LOGFILE, "a", encoding="utf-8") as f:
            f.write(time.strftime("%F %T ") + msg + "\n")
    except Exception:
        pass


# ---------------------------------------------------------------- cấu hình
def load_cfg():
    try:
        with open(CONFIG, encoding="utf-8") as f:
            cfg = json.load(f)
    except Exception:
        cfg = {}
    cfg.setdefault("profiles", {})
    cfg.setdefault("settings", {"repo": "", "branch": "main", "appdir": "/var/www/qlbh"})
    return cfg


def save_cfg(cfg):
    try:
        with open(CONFIG, "w", encoding="utf-8") as f:
            json.dump(cfg, f, ensure_ascii=False, indent=2)
    except Exception:
        pass


CFG = load_cfg()


def friendly_error(e):
    msg = str(e) or e.__class__.__name__
    low = msg.lower()
    if "authentication" in low:
        return "Sai tài khoản hoặc mật khẩu."
    if "timed out" in low or "timeout" in low:
        return ("Hết thời gian chờ. Kiểm tra: IP đúng chưa, máy Ubuntu đã bật chưa, đã cài SSH chưa "
                "(sudo apt install openssh-server), cùng mạng chưa.")
    if "refused" in low:
        return "Máy Ubuntu từ chối kết nối ở cổng SSH. Cài hoặc bật SSH: sudo systemctl enable --now ssh"
    if "sftp" in low or "subsystem" in low:
        return "Đăng nhập được nhưng máy chủ không bật SFTP (dòng 'Subsystem sftp' trong /etc/ssh/sshd_config). " + msg
    return msg


def fmt_size(n):
    for unit in ("B", "KB", "MB", "GB"):
        if n < 1024:
            return f"{n:.0f} {unit}" if unit == "B" else f"{n:.1f} {unit}"
        n /= 1024
    return f"{n:.1f} TB"


def local_subnet():
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        s.connect(("8.8.8.8", 80))
        ip = s.getsockname()[0]
    except OSError:
        ip = "192.168.1.1"
    finally:
        s.close()
    return ".".join(ip.split(".")[:3])


# Ubuntu thường tự cập nhật bản vá ngầm (unattended-upgrades) và giữ khóa dpkg/apt. Thay vì báo lỗi "Could not get lock",
# bọc apt-get/apt/dpkg: nếu khóa đang bận thì chờ (tối đa 30 phút), cứ 10 giây báo tiến trình nào đang giữ khóa.
# Hàm được export nên cả các script con (install-ubuntu.sh, update.sh...) cũng dùng được.
APT_WAIT = r'''
wait_apt_lock() {
  command -v fuser >/dev/null 2>&1 || return 0
  local n=0 pid name
  while fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock >/dev/null 2>&1; do
    if [ $((n % 10)) -eq 0 ]; then
      pid=$(fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock 2>/dev/null | tr -s ' ' '\n' | grep -E '^[0-9]+$' | head -1)
      name=$( [ -n "$pid" ] && ps -o comm= -p "$pid" 2>/dev/null )
      echo "⏳ Ubuntu đang cài/cập nhật gói ở nền (${name:-tiến trình apt}). Đang chờ xong rồi mới tiếp tục... đã chờ ${n} giây" >&2
    fi
    sleep 2; n=$((n + 2))
    if [ "$n" -ge 1800 ]; then echo "Đã chờ quá 30 phút mà apt vẫn bận. Kiểm tra: ps aux | grep -E 'apt|dpkg|unattended'" >&2; return 1; fi
  done
  [ "$n" -gt 0 ] && echo "✔ Hệ thống đã rảnh, tiếp tục cài đặt." >&2
  return 0
}
apt-get() { wait_apt_lock || return 100; command apt-get -o DPkg::Lock::Timeout=120 "$@"; }
apt() { wait_apt_lock || return 100; command apt -o DPkg::Lock::Timeout=120 "$@"; }
export -f wait_apt_lock apt-get apt
'''.replace("\r", "")


# ---------------------------------------------------------------- phiên SSH
class Session:
    def __init__(self):
        self.ssh = None
        self.user = self.password = self.host = ""
        self.port = 22
        self.key = ""
        self.remember = False          # đã từng kết nối thành công và người dùng chưa chủ động ngắt
        self.last_try = 0.0
        self.rlock = threading.Lock()

    def connected(self):
        t = self.ssh.get_transport() if self.ssh else None
        return bool(t and t.is_active())

    def connect(self, host, port, user, password, key):
        self.disconnect()
        c = paramiko.SSHClient()
        c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
        try:
            # Tắt dò ssh-agent / khóa mặc định: trên Windows việc này hay làm treo kết nối.
            c.connect(host, port, user, password=password or None, key_filename=key or None,
                      timeout=10, banner_timeout=15, auth_timeout=15,
                      allow_agent=False, look_for_keys=bool(key) and not password)
            c.get_transport().set_keepalive(30)
            self.ssh, self.user, self.password, self.host, self.port = c, user, password, host, port
            self.key, self.remember = key, True
            with self.sftp() as sf:
                return sf.normalize(".")
        except BaseException:
            try:
                c.close()
            except Exception:
                pass
            self.ssh = None
            raise

    def disconnect(self, forget=False):
        try:
            if self.ssh:
                self.ssh.close()
        except Exception:
            pass
        self.ssh = None
        if forget:
            self.remember = False

    def ensure(self):
        """Phiên SSH bị rớt (máy ngủ, mạng chập chờn, server khởi động lại) thì tự nối lại bằng thông tin đã dùng.
        Không thử quá 1 lần mỗi 5 giây để khỏi treo giao diện khi server đang tắt."""
        if self.connected():
            return True
        if not (self.remember and self.host):
            return False
        with self.rlock:
            if self.connected():
                return True
            if time.time() - self.last_try < 5:
                return False
            self.last_try = time.time()
            try:
                self.connect(self.host, self.port, self.user, self.password, self.key)
                return True
            except Exception as e:
                log_error(f"Tự nối lại SSH thất bại: {e}")
                self.ssh = None
                self.remember = True
                return False

    def sftp(self):
        """Mỗi thao tác dùng một kênh SFTP riêng nên chạy song song an toàn."""
        if not self.ensure():
            raise RuntimeError("Chưa kết nối SSH.")
        ch = self.ssh.get_transport().open_session(timeout=10)
        ch.settimeout(60)
        ch.invoke_subsystem("sftp")
        return paramiko.SFTPClient(ch)

    def open_channel(self, cmd, sudo=True):
        if not self.ensure():
            raise RuntimeError("Chưa kết nối SSH.")
        full = "export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a; " + APT_WAIT + cmd
        need_sudo = sudo and self.user != "root"
        wrapped = (f"sudo -S -p '' bash -c {shlex.quote(full)}" if need_sudo
                   else f"bash -c {shlex.quote(full)}")
        ch = self.ssh.get_transport().open_session()
        ch.set_combine_stderr(True)
        ch.exec_command(wrapped)
        if need_sudo and self.password:
            ch.send(self.password + "\n")
        return ch

    @staticmethod
    def stream(ch, write):
        dec = codecs.getincrementaldecoder("utf-8")("replace")
        last_progress = 0.0
        while True:
            data = ch.recv(4096)
            if not data:
                break
            text = ANSI.sub("", dec.decode(data)).replace("\r\n", "\n")
            # Dòng tiến trình (curl, git, wget, npm...) ghi đè chính nó bằng "\r". Trước đây bị nối hết thành một dòng dài
            # nên không thấy gì chạy; nay mỗi ~2 giây hiện một dòng phần trăm mới.
            parts = text.split("\r")
            out = parts[0]
            for seg in parts[1:]:
                now = time.time()
                if seg.strip() and now - last_progress >= 2:
                    out += "\n" + seg
                    last_progress = now
            write(out)
        return ch.recv_exit_status()


S = Session()


# ---------------------------------------------------------------- công việc nhiều bước
class Job:
    def __init__(self, title, steps):
        self.title, self.steps = title, steps
        self.events, self.done, self.ok = [], False, None
        self.stopped, self.chan = False, None
        self.lock = threading.Lock()

    def emit(self, **ev):
        with self.lock:
            self.events.append(ev)

    def run(self):
        ok = True
        for i, (label, cmd) in enumerate(self.steps, 1):
            if self.stopped:
                ok = False
                break
            self.emit(k="step", i=i, n=len(self.steps), label=label)
            try:
                self.chan = S.open_channel(cmd)
                code = S.stream(self.chan, lambda t: self.emit(k="out", text=t))
            except Exception as e:
                self.emit(k="out", text=f"Lỗi: {e}\n")
                code = -1
            if self.stopped:
                ok = False
                break
            if code != 0:
                self.emit(k="fail", label=label, code=code)
                ok = False
                break
        self.chan = None
        self.ok, self.done = ok, True

    def stop(self):
        self.stopped = True
        try:
            if self.chan:
                self.chan.close()
        except Exception:
            pass


JOB = None
JOB_LOCK = threading.Lock()


# ---------------------------------------------------------------- HTTP
class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        pass

    # --- tiện ích
    def send_json(self, obj, code=200):
        data = json.dumps(obj, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(data)

    def body_json(self):
        return json.loads(self._raw) if getattr(self, "_raw", b"") else {}

    def host_ok(self):
        return self.headers.get("Host", "").split(":")[0] in ("127.0.0.1", "localhost")

    def token_ok(self, q):
        return secrets.compare_digest(self.headers.get("X-Token") or (q.get("t") or [""])[0], TOKEN)

    def need_ssh(self):
        if not S.ensure():
            self.send_json({"ok": False, "error": "Chưa kết nối SSH."})
            return False
        return True

    # --- định tuyến
    def do_GET(self):
        self.route("GET")

    def do_POST(self):
        self.route("POST")

    def route(self, method):
        try:
            u = urlparse(self.path)
            q = parse_qs(u.query)
            if not self.host_ok():
                self.send_error(403)
                return
            if u.path == "/" and method == "GET":
                with open(UI_FILE, encoding="utf-8") as f:
                    html = f.read().replace("__TOKEN__", TOKEN).encode("utf-8")
                self.send_response(200)
                self.send_header("Content-Type", "text/html; charset=utf-8")
                self.send_header("Content-Length", str(len(html)))
                self.send_header("Cache-Control", "no-store")
                self.end_headers()
                self.wfile.write(html)
                return
            if not u.path.startswith("/api/") or not self.token_ok(q):
                self.send_error(403)
                return
            self._raw = b""
            if method == "POST" and u.path != "/api/fs/upload":
                self._raw = self.rfile.read(int(self.headers.get("Content-Length") or 0))
            name = "api_" + u.path[5:].replace("/", "_")
            fn = getattr(self, name, None)
            if not fn:
                self.send_error(404)
                return
            fn(q)
        except (BrokenPipeError, ConnectionResetError):
            pass
        except Exception as e:
            log_error(traceback.format_exc())
            self.close_connection = True  # phòng khi body chưa đọc hết
            try:
                self.send_json({"ok": False, "error": friendly_error(e)})
            except Exception:
                pass

    # --- vòng đời ứng dụng
    def api_ping(self, q):
        LIFE["ping"] = time.time()
        self.send_json({"ok": True, "connected": S.ensure()})

    def api_bye(self, q):
        LIFE["bye"] = time.time()
        self.send_json({"ok": True})

    # --- cấu hình & hồ sơ
    def api_state(self, q):
        self.send_json({"ok": True, "connected": S.connected(), "host": S.host, "port": S.port, "user": S.user})

    def api_profiles(self, q):
        self.send_json({"ok": True, "profiles": CFG["profiles"]})

    def api_settings(self, q):
        if self.command == "POST":
            data = self.body_json()
            for k in ("repo", "branch", "appdir"):
                if k in data:
                    CFG["settings"][k] = str(data[k])
            save_cfg(CFG)
        self.send_json({"ok": True, "settings": CFG["settings"]})

    # --- kết nối
    def api_connect(self, q):
        d = self.body_json()
        host = (d.get("host") or "").strip()
        if not host:
            self.send_json({"ok": False, "error": "Nhập địa chỉ IP máy Ubuntu."})
            return
        port = int(d.get("port") or 22)
        user = (d.get("user") or "root").strip()
        try:
            home = S.connect(host, port, user, d.get("password") or "", (d.get("key") or "").strip())
        except Exception as e:
            self.send_json({"ok": False, "error": friendly_error(e)})
            return
        CFG["profiles"][host] = {"port": str(port), "user": user, "key": d.get("key") or ""}
        save_cfg(CFG)
        self.send_json({"ok": True, "home": home})

    def api_disconnect(self, q):
        S.disconnect(forget=True)
        self.send_json({"ok": True})

    def api_scan(self, q):
        base = (self.body_json().get("base") or local_subnet()).strip()
        found = []

        def probe(i):
            ip = f"{base}.{i}"
            try:
                with socket.create_connection((ip, 22), timeout=0.6):
                    found.append(ip)
            except OSError:
                pass
        with ThreadPoolExecutor(64) as ex:
            list(ex.map(probe, range(1, 255)))
        found.sort(key=lambda s: int(s.rsplit(".", 1)[1]))
        self.send_json({"ok": True, "base": base, "hosts": found})

    # --- lệnh
    def api_exec(self, q):
        if not self.need_ssh():
            return
        d = self.body_json()
        ch = S.open_channel(d.get("cmd", ""), d.get("sudo", True))
        ch.settimeout(90)
        buf = []
        code = S.stream(ch, buf.append)
        self.send_json({"ok": True, "output": "".join(buf), "code": code})

    def api_job(self, q):
        global JOB
        if not self.need_ssh():
            return
        d = self.body_json()
        with JOB_LOCK:
            if JOB and not JOB.done:
                self.send_json({"ok": False, "error": "Đang có một việc chạy. Hãy đợi xong hoặc bấm Dừng."})
                return
            JOB = Job(d.get("title", ""), [(s["label"], s["cmd"]) for s in d.get("steps", [])])
            threading.Thread(target=JOB.run, daemon=True).start()
        self.send_json({"ok": True})

    def api_job_poll(self, q):
        j = JOB
        since = int((q.get("since") or ["0"])[0])
        if not j:
            self.send_json({"ok": True, "events": [], "next": 0, "done": True, "ok_job": False})
            return
        with j.lock:
            ev = j.events[since:]
            nxt = len(j.events)
        self.send_json({"ok": True, "events": ev, "next": nxt, "done": j.done and nxt == len(j.events),
                        "ok_job": bool(j.ok)})

    def api_job_stop(self, q):
        if JOB:
            JOB.stop()
        self.send_json({"ok": True})

    # --- SFTP
    def api_fs_list(self, q):
        if not self.need_ssh():
            return
        path = (q.get("path") or ["/"])[0]
        with S.sftp() as sf:
            p = sf.normalize(path)
            items = []
            for a in sf.listdir_attr(p):
                mode = a.st_mode or 0
                is_dir = stat.S_ISDIR(mode)
                if stat.S_ISLNK(mode):
                    try:
                        is_dir = stat.S_ISDIR(sf.stat(posixpath.join(p, a.filename)).st_mode)
                    except Exception:
                        pass
                items.append({"name": a.filename, "type": "dir" if is_dir else "file",
                              "size": "—" if is_dir else fmt_size(a.st_size or 0),
                              "perm": stat.filemode(mode),
                              "mtime": time.strftime("%Y-%m-%d %H:%M", time.localtime(a.st_mtime or 0))})
        items.sort(key=lambda i: (i["type"] != "dir", i["name"].lower()))
        self.send_json({"ok": True, "path": p, "items": items})

    def api_fs_read(self, q):
        if not self.need_ssh():
            return
        path = self.body_json().get("path", "")
        with S.sftp() as sf:
            if sf.stat(path).st_size > 2 * 1024 * 1024:
                self.send_json({"ok": False, "error": "File lớn hơn 2 MB, hãy tải xuống thay vì sửa."})
                return
            with sf.open(path, "rb") as f:
                raw = f.read()
        if b"\x00" in raw:
            self.send_json({"ok": False, "error": "Đây là file nhị phân, không sửa được. Hãy dùng 'Tải xuống'."})
            return
        self.send_json({"ok": True, "content": raw.decode("utf-8", errors="replace")})

    def api_fs_write(self, q):
        if not self.need_ssh():
            return
        d = self.body_json()
        data = d.get("content", "").replace("\r\n", "\n").encode("utf-8")
        with S.sftp() as sf:
            with sf.open(d["path"], "wb") as f:
                f.write(data)
        self.send_json({"ok": True})

    def api_fs_mkdir(self, q):
        if not self.need_ssh():
            return
        with S.sftp() as sf:
            sf.mkdir(self.body_json()["path"])
        self.send_json({"ok": True})

    def api_fs_rename(self, q):
        if not self.need_ssh():
            return
        d = self.body_json()
        with S.sftp() as sf:
            sf.rename(d["old"], d["new"])
        self.send_json({"ok": True})

    def api_fs_delete(self, q):
        if not self.need_ssh():
            return
        path = self.body_json()["path"]
        if path.rstrip("/") in ("", "/", "/var", "/etc", "/usr", "/home", "/root", "/boot", "/bin", "/lib"):
            self.send_json({"ok": False, "error": "Không cho phép xóa thư mục hệ thống này."})
            return

        def rm_r(sf, p):
            for a in sf.listdir_attr(p):
                c = posixpath.join(p, a.filename)
                if stat.S_ISDIR(a.st_mode or 0):
                    rm_r(sf, c)
                else:
                    sf.remove(c)
            sf.rmdir(p)
        with S.sftp() as sf:
            st = sf.lstat(path)
            rm_r(sf, path) if stat.S_ISDIR(st.st_mode or 0) else sf.remove(path)
        self.send_json({"ok": True})

    def api_fs_upload(self, q):
        if not self.need_ssh():
            return
        remote = posixpath.join((q.get("path") or ["/"])[0], posixpath.basename((q.get("name") or ["file"])[0]))
        left = int(self.headers.get("Content-Length") or 0)
        with S.sftp() as sf:
            with sf.open(remote, "wb") as f:
                while left > 0:
                    chunk = self.rfile.read(min(65536, left))
                    if not chunk:
                        break
                    f.write(chunk)
                    left -= len(chunk)
        self.send_json({"ok": True, "path": remote})

    def api_fs_download(self, q):
        if not self.need_ssh():
            return
        path = (q.get("path") or [""])[0]
        with S.sftp() as sf:
            size = sf.stat(path).st_size
            self.send_response(200)
            self.send_header("Content-Type", "application/octet-stream")
            self.send_header("Content-Length", str(size))
            self.send_header("Content-Disposition",
                             "attachment; filename*=UTF-8''" + quote(posixpath.basename(path)))
            self.end_headers()
            with sf.open(path, "rb") as f:
                f.prefetch(size)
                while True:
                    chunk = f.read(65536)
                    if not chunk:
                        break
                    self.wfile.write(chunk)


# ---------------------------------------------------------------- khởi chạy
def open_ui(url):
    cands = []
    if os.name == "nt":
        for env in ("ProgramFiles(x86)", "ProgramFiles", "LOCALAPPDATA"):
            root = os.environ.get(env)
            if root:
                cands += [os.path.join(root, r"Microsoft\Edge\Application\msedge.exe"),
                          os.path.join(root, r"Google\Chrome\Application\chrome.exe")]
    for exe in cands:
        if os.path.exists(exe):
            try:  # cửa sổ riêng như một ứng dụng, không có thanh địa chỉ
                subprocess.Popen([exe, f"--app={url}", "--window-size=1366,880"])
                return
            except Exception:
                pass
    webbrowser.open(url)


def shutdown():
    S.disconnect()
    os._exit(0)


def watchdog():
    # Tab chạy nền bị trình duyệt làm chậm đồng hồ, máy ngủ rồi bật lại làm "ping" cũ đi hàng chục phút:
    # trước đây quá 240 giây không ping là tự tắt nên phải mở lại ứng dụng. Nay chỉ tắt khi:
    #  - cửa sổ giao diện đã đóng (beforeunload gửi "bye", sau 8 giây mà không có ping mới), hoặc
    #  - hơn 12 giờ không ai mở giao diện, và không có việc nào đang chạy.
    last_tick = time.time()
    while True:
        time.sleep(2)
        now = time.time()
        if now - last_tick > 30:      # máy vừa thức dậy từ chế độ ngủ: coi như vừa có hoạt động
            LIFE["start"] = now
        last_tick = now
        if LIFE["bye"] and now - LIFE["bye"] > 8 and LIFE["ping"] < LIFE["bye"]:
            shutdown()
        busy = bool(JOB and not JOB.done)
        if not busy and LIFE["ping"] and now - LIFE["ping"] > 12 * 3600:
            shutdown()
        if not LIFE["ping"] and now - LIFE["start"] > 180:
            shutdown()


def main():
    srv = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    srv.daemon_threads = True
    url = f"http://127.0.0.1:{srv.server_address[1]}/"
    threading.Thread(target=watchdog, daemon=True).start()
    open_ui(url)
    if sys.stdout:
        print(f"QLBH Server Manager đang chạy tại {url}  (đóng cửa sổ giao diện để thoát)")
    srv.serve_forever()


if __name__ == "__main__":
    main()
