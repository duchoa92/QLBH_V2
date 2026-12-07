<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="robots" content="noindex, nofollow">
<title>{{ $shopName }} – Cổng khách hàng</title>
<script>
window.PORTAL = {
    shop: @json($shopName),
    disabled: @json($disabled),
    config: @json($config)
};
</script>
@verbatim
<style>
*{box-sizing:border-box}html,body{margin:0}
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f2f7f8;color:#0f2a33;-webkit-text-size-adjust:100%}
#app{max-width:460px;margin:0 auto;min-height:100vh;display:flex;flex-direction:column}
.hd{background:#0f4c5c;color:#fff;padding:calc(env(safe-area-inset-top,0px) + 20px) 20px 18px}
.hd small{opacity:.85;font-size:13px}.hd h1{font-size:24px;margin:4px 0 0}.hd p{margin:6px 0 0;font-size:14px;opacity:.92}
.bd{padding:18px 20px calc(env(safe-area-inset-bottom,0px) + 28px);display:flex;flex-direction:column;gap:14px;flex:1}
.card{background:#fff;border:1px solid #d6e3e7;border-radius:14px;padding:16px}
.mu{color:#4a6870;font-size:13px;line-height:1.5}
.fld{display:flex;flex-direction:column;gap:6px}.fld label{font-size:13px;font-weight:600;color:#365861}
.fld input[type=text],.fld input[type=tel],.fld input[type=password],.fld input[type=date]{height:48px;border:1px solid #b9ccd2;border-radius:10px;padding:0 14px;font-size:16px;background:#fff;color:#0f2a33;width:100%}
.btn{display:flex;align-items:center;justify-content:center;gap:8px;min-height:48px;border-radius:12px;border:0;background:#0f4c5c;color:#fff;font-size:15px;font-weight:600;padding:0 16px;cursor:pointer;width:100%}
.btn.am{background:#f59e0b;color:#2b1a00;min-height:54px;font-size:16px}
.btn.b2{background:#fff;color:#0f4c5c;border:1px solid #b9ccd2}
.btn.sm{min-height:38px;width:auto;font-size:13px;border-radius:9px;padding:0 14px}
.btn[disabled]{opacity:.55;cursor:not-allowed}
.tg{display:inline-block;padding:3px 10px;border-radius:99px;font-size:12px;font-weight:600}
.ok{background:#dcf3e5;color:#0b6236}.wa{background:#fdecc8;color:#7a4a00}.er{background:#fbe1e1;color:#8f1d1d}.gr{background:#e6eef0;color:#365861}
.err{background:#fbe1e1;color:#8f1d1d;border-radius:10px;padding:10px 12px;font-size:14px}
.okmsg{background:#dcf3e5;color:#0b6236;border-radius:10px;padding:10px 12px;font-size:14px}
.row{display:flex;align-items:center;gap:12px}.grow{flex:1;min-width:0}
.big{font-size:44px;font-weight:700;color:#0f4c5c;line-height:1}
.code{font-size:40px;font-weight:700;letter-spacing:4px;color:#0f4c5c;text-align:center}
.cam{position:relative;border-radius:16px;overflow:hidden;background:#0b1f26;aspect-ratio:3/4}
.cam video{width:100%;height:100%;object-fit:cover;transform:scaleX(-1)}
.cam .oval{position:absolute;inset:12% 18%;border:3px solid #4ade80;border-radius:50%;pointer-events:none}
.tabs{display:flex;gap:8px}.tabs button{flex:1}
.sep{height:1px;background:#d6e3e7;margin:2px 0}
</style>
@endverbatim
</head>
<body>
<div id="app"></div>
@verbatim
<script>
(function () {
  var P = window.PORTAL, root = document.getElementById('app');
  var S = { view: 'login', tab: 'pin', data: null, busy: false, msg: null, err: null, stream: null, shots: [], form: {}, reservedCode: null, rev: null, newIds: {} };
  var csrf = document.querySelector('meta[name=csrf-token]').content;

  // Mã thiết bị ngẫu nhiên lưu ngay trên máy khách để cửa hàng nhận biết thiết bị quay lại (không phải vân tay trình duyệt).
  function getDeviceId() {
    var id = null;
    try { id = localStorage.getItem('qlbh_dev'); } catch (e) {}
    if (id && /^[a-f0-9]{16,40}$/.test(id)) return id;
    var a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    id = Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    try { localStorage.setItem('qlbh_dev', id); } catch (e) {}
    return id;
  }
  var DEV = getDeviceId();
  function yn(v) { return v ? 'yes' : 'no'; }
  function deviceInfo() {
    var n = navigator, ud = n.userAgentData || {}, c = n.connection || {}, mm = window.matchMedia ? window.matchMedia.bind(window) : null;
    return {
      lang: n.language || '', langs: (n.languages || []).slice(0, 3).join(','),
      tz: (window.Intl && Intl.DateTimeFormat().resolvedOptions().timeZone) || '',
      screen: screen.width + 'x' + screen.height, viewport: window.innerWidth + 'x' + window.innerHeight,
      dpr: window.devicePixelRatio || 1, touch: n.maxTouchPoints || 0, platform: ud.platform || n.platform || '',
      mobile: yn(ud.mobile), conn: c.effectiveType || '',
      dark: yn(mm && mm('(prefers-color-scheme: dark)').matches),
      standalone: yn(n.standalone === true || (mm && mm('(display-mode: standalone)').matches))
    };
  }
  function ping() { api('POST', '/ping', { device_id: DEV, info: deviceInfo() }).catch(function () {}); }

  // Nhận dữ liệu mới; đánh dấu "Mới" cho chương trình khách chưa từng thấy.
  function setData(d) {
    S.data = d; S.rev = d.rev || S.rev;
    var seen = [];
    try { seen = JSON.parse(localStorage.getItem('qlbh_seen') || '[]'); } catch (e) {}
    (d.announcements || []).forEach(function (x) { if (seen.indexOf(x.id) < 0) { S.newIds[x.id] = true; seen.push(x.id); } });
    try { localStorage.setItem('qlbh_seen', JSON.stringify(seen.slice(-50))); } catch (e) {}
  }

  function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function fmt(n) { return Number(n || 0).toLocaleString('vi-VN'); }

  function api(method, url, body) {
    var opt = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf, 'X-Device-Id': DEV } };
    if (body) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    return fetch('/khach/api' + url, opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (r.status === 419) { location.reload(); }
        if (!r.ok) { var m = j.message || (j.errors && Object.values(j.errors)[0][0]) || 'Có lỗi xảy ra, vui lòng thử lại.'; throw new Error(m); }
        return j;
      });
    });
  }
  function run(fn) {
    if (S.busy) return; S.busy = true; S.err = null; S.msg = null;
    Promise.resolve().then(fn).catch(function (e) { S.err = e.message; }).then(function () { S.busy = false; draw(); });
  }

  function header(title, sub) { return '<div class="hd"><small>' + esc(P.shop) + '</small><h1>' + esc(title) + '</h1>' + (sub ? '<p>' + esc(sub) + '</p>' : '') + '</div>'; }
  function alerts() { return (S.err ? '<div class="err" role="alert">' + esc(S.err) + '</div>' : '') + (S.msg ? '<div class="okmsg">' + esc(S.msg) + '</div>' : ''); }

  function announce() {
    var a = (S.data && S.data.announcements) || [];
    if (!a.length) return '';
    var h = '<div class="card" style="border-color:#f59e0b;background:#fffaf0"><b style="font-size:15px">Chương trình đang diễn ra</b>';
    a.forEach(function (x) {
      h += '<div style="margin-top:10px"><div style="font-weight:600">' + (S.newIds[x.id] ? '<span class="tg wa" style="margin-right:6px">Mới</span>' : '') + esc(x.title) + '</div><div class="mu">' + esc(x.text) + (x.until ? ' (đến ' + esc(x.until) + ')' : '') + '</div></div>';
    });
    return h + '</div>';
  }
  var TECH = '<div class="mu" style="font-size:12px">Khi truy cập, cửa hàng ghi nhận thông tin kỹ thuật của thiết bị (loại máy, trình duyệt, ngôn ngữ, múi giờ, kích thước màn hình) để bảo mật và thống kê. Cửa hàng không ghi vị trí hay dữ liệu cá nhân khác từ máy của bạn.</div>';

  function viewDisabled() { return header('Cổng khách hàng') + '<div class="bd"><div class="card">' + esc(P.disabled) + '</div></div>'; }

  function viewLogin() {
    var face = P.config.faceEnabled;
    return header('Xem điểm & đổi quà', 'Đăng nhập để xem điểm và giữ quà ngay tại nhà.') +
      '<div class="bd">' + alerts() + announce() +
      (face ? '<div class="tabs"><button class="btn sm ' + (S.tab === 'pin' ? '' : 'b2') + '" data-tab="pin">Số điện thoại + PIN</button><button class="btn sm ' + (S.tab === 'face' ? '' : 'b2') + '" data-tab="face">Quét khuôn mặt</button></div>' : '') +
      (S.tab === 'face' && face
        ? '<div class="card mu">Nhìn thẳng vào camera ở nơi đủ sáng. Cửa hàng không lưu ảnh khi bạn chỉ đăng nhập.</div><button class="btn am" data-act="open-face">Mở camera</button>'
        : '<div class="fld"><label for="ph">Số điện thoại</label><input id="ph" type="tel" inputmode="tel" autocomplete="tel" value="' + esc(S.form.phone) + '"></div>' +
          '<div class="fld"><label for="pn">Mã PIN (4–6 số)</label><input id="pn" type="password" inputmode="numeric" maxlength="6" autocomplete="current-password"></div>' +
          '<button class="btn am" data-act="login"' + (S.busy ? ' disabled' : '') + '>Đăng nhập</button>') +
      '<div class="sep"></div><button class="btn b2" data-act="go-register">Chưa có tài khoản? Đăng ký thành viên</button>' +
      '<div class="mu">Quên mã PIN? Hãy nhờ nhân viên đặt lại tại quầy.</div>' + TECH + '</div>';
  }

  function viewRegister() {
    var f = S.form, face = P.config.faceEnabled;
    return header('Đăng ký thành viên', 'Cửa hàng sẽ duyệt đăng ký của bạn trước khi kích hoạt.') +
      '<div class="bd">' + alerts() +
      '<div class="fld"><label for="rn">Họ và tên</label><input id="rn" type="text" autocomplete="name" value="' + esc(f.full_name) + '"></div>' +
      '<div class="fld"><label for="rp">Số điện thoại</label><input id="rp" type="tel" inputmode="tel" autocomplete="tel" value="' + esc(f.phone) + '"></div>' +
      '<div class="fld"><label for="rb">Ngày sinh (không bắt buộc)</label><input id="rb" type="date" value="' + esc(f.birthday) + '"></div>' +
      '<div class="fld"><label for="r1">Tạo mã PIN (4–6 số)</label><input id="r1" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password"></div>' +
      '<div class="fld"><label for="r2">Nhập lại mã PIN</label><input id="r2" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password"></div>' +
      (face ? '<label class="card row" style="align-items:flex-start;font-size:13px;line-height:1.5"><input id="rc" type="checkbox" style="width:22px;height:22px;margin-top:2px"' + (f.consent ? ' checked' : '') + '><span>Tôi đồng ý cho cửa hàng lưu <b>ảnh và đặc trưng khuôn mặt</b> để nhân viên đối chiếu và để tôi đăng nhập bằng khuôn mặt. Tôi có thể rút lại tại quầy bất cứ lúc nào.</span></label>' +
        '<button class="btn am" data-act="reg-face">Quét khuôn mặt &amp; gửi đăng ký</button>' : '') +
      '<button class="btn ' + (face ? 'b2' : 'am') + '" data-act="reg-submit">' + (face ? 'Gửi đăng ký, không quét mặt' : 'Gửi đăng ký') + '</button>' +
      '<button class="btn b2" data-act="go-login">Quay lại đăng nhập</button>' + TECH + '</div>';
  }

  function viewDone() {
    return header('Đã gửi đăng ký') + '<div class="bd"><div class="card"><p style="margin:0 0 6px;font-weight:600">Cảm ơn bạn!</p><div class="mu">Cửa hàng sẽ duyệt đăng ký. Sau khi được duyệt bạn đăng nhập bằng số điện thoại và mã PIN vừa tạo' + (P.config.faceEnabled ? ', hoặc bằng khuôn mặt nếu bạn đã quét' : '') + '.</div></div><button class="btn" data-act="go-login">Về trang đăng nhập</button></div>';
  }

  function viewCamera() {
    var reg = S.cameraFor === 'register';
    return header(reg ? 'Quét khuôn mặt đăng ký' : 'Nhìn vào camera', reg ? 'Giữ khuôn mặt trong khung, chụp ' + S.need + ' ảnh.' : 'Giữ khuôn mặt trong khung rồi bấm Chụp.') +
      '<div class="bd">' + alerts() +
      '<div class="cam"><video id="vid" autoplay playsinline muted></video><div class="oval"></div></div>' +
      (reg ? '<div class="mu">Đã chụp ' + S.shots.length + '/' + S.need + ' ảnh.</div>' : '') +
      '<button class="btn am" data-act="shoot"' + (S.busy ? ' disabled' : '') + '>' + (S.busy ? 'Đang xử lý...' : (reg ? 'Chụp ảnh' : 'Chụp & đăng nhập')) + '</button>' +
      '<button class="btn b2" data-act="close-camera">Hủy</button></div>';
  }

  function viewCode() {
    var r = (S.data.reservations || []).filter(function (x) { return x.code === S.reservedCode; })[0] || {};
    return header('Đã giữ quà cho bạn', 'Đến quầy để nhận quà.') +
      '<div class="bd"><div class="card" style="text-align:center"><div class="mu">Mã nhận quà</div><div class="code">' + esc(S.reservedCode) + '</div><span class="tg wa">Giữ đến ' + esc(r.expires_at || '') + '</span></div>' +
      '<div class="card"><b>' + esc(r.gift || '') + '</b><div class="mu">Giữ ' + fmt(r.points) + ' điểm. Điểm chỉ bị trừ khi bạn nhận quà.</div></div>' +
      '<div class="card"><b style="font-size:14px">Khi đến quầy</b><div class="mu" style="margin-top:6px">1. Đưa mã nhận quà cho nhân viên.<br>2. Nhân viên xác nhận lại bằng khuôn mặt hoặc 4 số cuối số điện thoại.<br>3. Nhận quà, điểm được trừ.</div></div>' +
      '<button class="btn" data-act="back-home">Về trang của tôi</button></div>';
  }

  function viewHome() {
    var c = S.data.customer, gifts = S.data.gifts || [], res = S.data.reservations || [], hist = S.data.history || [];
    var html = header('Xin chào, ' + c.name, 'Mã khách: ' + c.code) + '<div class="bd">' + alerts();
    html += '<div class="card"><div class="mu">Điểm có thể dùng</div><div class="big">' + fmt(c.available) + '</div>' +
      (c.reserved > 0 ? '<div class="mu" style="margin-top:6px">Tổng ' + fmt(c.points) + ' điểm, đang giữ ' + fmt(c.reserved) + ' điểm cho quà chờ nhận.</div>' : '') + '</div>';
    html += announce();
    if (!c.has_pin) {
      html += '<div class="card"><b style="font-size:14px">Đặt mã PIN</b><div class="mu" style="margin:4px 0 10px">Để đăng nhập khi không quét mặt (ví dụ ở nhà).</div><div class="fld"><input id="np" type="password" inputmode="numeric" maxlength="6" placeholder="4–6 chữ số" aria-label="Mã PIN mới"></div><button class="btn sm" style="margin-top:10px" data-act="set-pin">Lưu mã PIN</button></div>';
    }
    var active = res.filter(function (r) { return r.status === 'reserved'; });
    if (active.length) {
      html += '<div class="card"><b style="font-size:15px">Quà đang giữ</b>';
      active.forEach(function (r) {
        html += '<div class="row" style="margin-top:12px"><div class="grow"><div style="font-weight:600">' + esc(r.gift) + '</div><div class="mu">Mã ' + esc(r.code) + ' · đến ' + esc(r.expires_at) + '</div></div><button class="btn sm b2" data-cancel="' + r.id + '">Hủy</button></div>';
      });
      html += '</div>';
    }
    html += '<div class="card"><b style="font-size:15px">Quà có thể đổi</b>';
    if (!gifts.length) html += '<div class="mu" style="margin-top:8px">Hiện chưa có quà nào.</div>';
    gifts.forEach(function (g) {
      var enough = c.available >= g.points, out = g.left !== null && g.left <= 0;
      html += '<div class="row" style="margin-top:12px"><div class="grow"><div style="font-weight:600">' + esc(g.name) + '</div><div class="mu">' + fmt(g.points) + ' điểm' + (g.left !== null ? ' · còn ' + g.left : '') + '</div></div>' +
        '<button class="btn sm' + (enough && !out ? '' : ' b2') + '" data-gift="' + g.id + '"' + (enough && !out ? '' : ' disabled') + '>' + (out ? 'Hết quà' : enough ? 'Giữ quà' : 'Chưa đủ điểm') + '</button></div>';
    });
    html += '</div>';
    if (hist.length) {
      html += '<div class="card"><b style="font-size:15px">Gần đây</b>';
      hist.forEach(function (h) { html += '<div class="mu" style="margin-top:8px">' + (h.points > 0 ? '+' : '−') + fmt(Math.abs(h.points)) + ' điểm · ' + esc(h.note || '') + ' ' + esc(h.date || '') + '</div>'; });
      html += '</div>';
    }
    html += '<button class="btn b2" data-act="logout">Đăng xuất</button></div>';
    return html;
  }

  function draw() {
    var v;
    if (P.disabled) v = viewDisabled();
    else if (S.view === 'home' && S.data && S.data.authenticated) v = viewHome();
    else if (S.view === 'code') v = viewCode();
    else if (S.view === 'camera') v = viewCamera();
    else if (S.view === 'register') v = viewRegister();
    else if (S.view === 'done') v = viewDone();
    else v = viewLogin();
    root.innerHTML = v;
    if (S.view === 'camera' && S.stream) { var vid = document.getElementById('vid'); if (vid && vid.srcObject !== S.stream) vid.srcObject = S.stream; }
    window.scrollTo(0, 0);
  }

  function readRegisterForm() {
    var g = function (id) { var e = document.getElementById(id); return e ? e.value : ''; };
    S.form.full_name = g('rn'); S.form.phone = g('rp'); S.form.birthday = g('rb'); S.form.pin = g('r1'); S.form.pin2 = g('r2');
    var c = document.getElementById('rc'); S.form.consent = c ? c.checked : false;
  }

  function stopCamera() { if (S.stream) { S.stream.getTracks().forEach(function (t) { t.stop(); }); S.stream = null; } }
  function startCamera(forWhat, need) {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { S.err = 'Trình duyệt chưa cho dùng camera. Hãy mở trang bằng địa chỉ https:// an toàn.'; draw(); return; }
    S.err = null;
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 720 }, height: { ideal: 960 } }, audio: false }).then(function (stream) {
      S.stream = stream; S.view = 'camera'; S.cameraFor = forWhat; S.need = need; S.shots = []; draw();
    }).catch(function () { S.err = 'Không mở được camera. Hãy cho phép truy cập camera cho trang này.'; draw(); });
  }
  function snap() {
    var vid = document.getElementById('vid'), w = vid.videoWidth, h = vid.videoHeight; if (!w) return null;
    var scale = Math.min(1, 640 / Math.max(w, h)), cv = document.createElement('canvas');
    cv.width = Math.round(w * scale); cv.height = Math.round(h * scale);
    cv.getContext('2d').drawImage(vid, 0, 0, cv.width, cv.height);
    return cv.toDataURL('image/jpeg', 0.85);
  }
  function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  function submitRegister(images) {
    return api('POST', '/register', { full_name: S.form.full_name, phone: S.form.phone, birthday: S.form.birthday || null, pin: S.form.pin, consent: !!S.form.consent, images: images || [] }).then(function () {
      stopCamera(); S.form = {}; S.view = 'done';
    });
  }
  function validateRegister(needConsent) {
    var f = S.form;
    if (!f.full_name || f.full_name.trim().length < 2) return 'Vui lòng nhập họ và tên.';
    if (!f.phone || f.phone.replace(/\D/g, '').length < 9) return 'Số điện thoại chưa đúng.';
    if (!/^\d{4,6}$/.test(f.pin || '')) return 'Mã PIN gồm 4 đến 6 chữ số.';
    if (f.pin !== f.pin2) return 'Hai lần nhập mã PIN chưa giống nhau.';
    if (needConsent && !f.consent) return 'Cần đồng ý lưu khuôn mặt để quét mặt.';
    return null;
  }
  function refresh() { return api('GET', '/state').then(function (d) { setData(d); if (d.authenticated) { if (S.view === 'login') S.view = 'home'; } else if (S.view === 'home') S.view = 'login'; }); }

  root.addEventListener('click', function (e) {
    var t = e.target.closest('button'); if (!t) return;
    var tab = t.getAttribute('data-tab'), act = t.getAttribute('data-act'), gift = t.getAttribute('data-gift'), cancel = t.getAttribute('data-cancel');
    if (tab) { S.tab = tab; S.err = null; draw(); return; }
    if (gift) { if (!confirm('Giữ quà này? Điểm chỉ bị trừ khi bạn đến quầy nhận.')) return; run(function () { return api('POST', '/reserve', { gift_id: Number(gift) }).then(function (d) { setData(d); S.reservedCode = d.reserved_code; S.view = 'code'; }); }); return; }
    if (cancel) { if (!confirm('Hủy giữ quà và trả điểm về tài khoản?')) return; run(function () { return api('POST', '/cancel', { id: Number(cancel) }).then(function (d) { setData(d); S.msg = 'Đã hủy giữ quà.'; }); }); return; }
    switch (act) {
      case 'login': run(function () { var ph = document.getElementById('ph').value, pn = document.getElementById('pn').value; S.form.phone = ph; return api('POST', '/login', { phone: ph, pin: pn }).then(function (d) { setData(d); S.view = 'home'; ping(); }); }); break;
      case 'open-face': startCamera('login', 2); break;
      case 'go-register': S.view = 'register'; S.err = null; draw(); break;
      case 'go-login': S.view = 'login'; S.err = null; draw(); break;
      case 'back-home': S.view = 'home'; draw(); break;
      case 'close-camera': stopCamera(); S.view = S.cameraFor === 'register' ? 'register' : 'login'; draw(); break;
      case 'reg-submit': readRegisterForm(); var e1 = validateRegister(false); if (e1) { S.err = e1; draw(); break; } run(function () { return submitRegister([]); }); break;
      case 'reg-face': readRegisterForm(); var e2 = validateRegister(true); if (e2) { S.err = e2; draw(); break; } startCamera('register', 3); break;
      case 'shoot':
        run(function () {
          if (S.cameraFor === 'register') {
            var shot = snap(); if (!shot) throw new Error('Camera chưa sẵn sàng, vui lòng thử lại.');
            S.shots.push(shot);
            if (S.shots.length < S.need) return;
            return submitRegister(S.shots);
          }
          var a = snap(); if (!a) throw new Error('Camera chưa sẵn sàng, vui lòng thử lại.');
          return wait(500).then(function () { var b = snap(); return api('POST', '/face-login', { images: b ? [a, b] : [a] }); }).then(function (d) { stopCamera(); setData(d); S.view = 'home'; ping(); });
        });
        break;
      case 'logout': run(function () { return api('POST', '/logout').then(function () { S.data = null; S.view = 'login'; S.tab = 'pin'; }); }); break;
      case 'set-pin': run(function () { var v = document.getElementById('np').value; return api('POST', '/pin', { pin: v }).then(function (d) { setData(d); S.msg = 'Đã lưu mã PIN.'; }); }); break;
    }
  });

  // Cập nhật ngầm: 20 giây/lần khi trang đang hiển thị. Gửi kèm mã phiên bản; không đổi thì máy chủ chỉ trả về vài byte.
  function hasTyped() {
    return Array.prototype.some.call(root.querySelectorAll('input[type=text],input[type=tel],input[type=password],input[type=date]'), function (i) { return i.value; });
  }
  function poll() {
    if (P.disabled || document.visibilityState !== 'visible' || S.busy || S.view === 'camera' || S.view === 'register' || S.view === 'done') return;
    if (hasTyped()) return;
    api('GET', '/state?rev=' + encodeURIComponent(S.rev || '')).then(function (d) {
      if (d.unchanged) return;
      setData(d);
      if (!d.authenticated && (S.view === 'home' || S.view === 'code')) S.view = 'login';
      draw();
    }).catch(function () {});
  }
  setInterval(poll, 20000);
  document.addEventListener('visibilitychange', poll);

  if (P.disabled) { draw(); return; }
  ping();
  refresh().catch(function () {}).then(draw);
})();
</script>
@endverbatim
</body>
</html>
