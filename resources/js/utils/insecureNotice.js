import { appBaseUrl } from '@/utils/appPaths'

const DISMISS_KEY = 'insecure-http-notice-dismissed'
const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]']

// Không hiện cảnh báo khi đang ở POS hoặc chế độ toàn màn hình / ứng dụng đã cài.
const isImmersive = () => {
    try {
        return Boolean(
            document.fullscreenElement
            || document.webkitFullscreenElement
            || window.navigator.standalone
            || window.matchMedia('(display-mode: standalone)').matches
            || window.matchMedia('(display-mode: fullscreen)').matches
            || /(^|\/)pos(\/|$)/.test(location.pathname)
        )
    } catch {
        return false
    }
}

// Thanh cố định ở đáy màn hình sẽ che chân trang, nên chừa chỗ trống bằng đúng chiều cao thanh để vẫn cuộn tới được nút cuối trang.
let originalPaddingBottom = null
let resizeObserver = null

const reserveSpace = (bar) => {
    if (originalPaddingBottom === null) originalPaddingBottom = document.body.style.paddingBottom
    const apply = () => { document.body.style.paddingBottom = `${bar.offsetHeight}px` }
    apply()
    if (typeof ResizeObserver !== 'undefined') {
        resizeObserver = new ResizeObserver(apply)
        resizeObserver.observe(bar)
    }
}

const removeBar = () => {
    document.getElementById('insecure-http-notice')?.remove()
    document.getElementById('cert-trust-notice')?.remove()
    resizeObserver?.disconnect()
    resizeObserver = null
    if (originalPaddingBottom !== null) {
        document.body.style.paddingBottom = originalPaddingBottom
        originalPaddingBottom = null
    }
}

// Gỡ thanh cảnh báo nếu đang hiện mà người dùng vừa vào POS / toàn màn hình (gọi sau mỗi lần chuyển trang).
export function syncInsecureNotice() {
    if (typeof document === 'undefined') return
    if (isImmersive()) removeBar()
}

// ---- Thanh báo "thiết bị chưa tin chứng chỉ" khi xem camera trực tiếp ----
// Camera trực tiếp (WebRTC) nối thẳng từ trình duyệt tới cổng 8889 của máy chủ bằng HTTPS. Thiết bị chưa cài chứng chỉ gốc của
// cửa hàng sẽ bị trình duyệt chặn ("Failed to fetch"). Trình phát phát sự kiện bên dưới; thanh báo dùng cùng kiểu với cảnh báo
// http:// và dẫn tới trang hướng dẫn tự nhận biết thiết bị (huong-dan.html).
export const CERT_UNTRUSTED_EVENT = 'qlbh:certificate-untrusted'
export const CERT_TRUSTED_EVENT = 'qlbh:certificate-trusted'
const CERT_DISMISS_KEY = 'cert-trust-notice-dismissed'

const showCertNotice = () => {
    if (document.getElementById('cert-trust-notice') || document.getElementById('insecure-http-notice')) return
    if (isImmersive()) return
    try {
        if (sessionStorage.getItem(CERT_DISMISS_KEY)) return
    } catch (e) { /* bỏ qua */ }

    const guideUrl = `${new URL('huong-dan.html', appBaseUrl).href}?from=camera`
    const bar = document.createElement('div')
    bar.id = 'cert-trust-notice'
    bar.setAttribute('role', 'alert')
    bar.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2000;display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;padding:10px 16px;background:#fef3c7;color:#92400e;border-top:1px solid #fcd34d;font-size:14px;line-height:1.4'

    const text = document.createElement('span')
    text.style.flex = '1 1 240px'
    text.textContent = 'Thiết bị này chưa tin chứng chỉ bảo mật của cửa hàng nên chưa xem được camera trực tiếp. Cài chứng chỉ một lần là xem được.'

    const guide = document.createElement('a')
    guide.textContent = 'Xem hướng dẫn cài chứng chỉ'
    guide.href = guideUrl
    guide.style.cssText = 'background:#2563eb;color:#fff;padding:6px 12px;border-radius:8px;font-weight:600;text-decoration:none'

    const close = document.createElement('button')
    close.type = 'button'
    close.textContent = '✕'
    close.setAttribute('aria-label', 'Đóng')
    close.style.cssText = 'border:0;background:transparent;color:#92400e;font-size:16px;cursor:pointer;padding:4px 8px'
    close.addEventListener('click', () => {
        removeBar()
        try { sessionStorage.setItem(CERT_DISMISS_KEY, '1') } catch (e) { /* bỏ qua */ }
    })

    bar.append(text, guide, close)
    document.body.appendChild(bar)
    reserveSpace(bar)
}

const installCertNotice = () => {
    window.addEventListener(CERT_UNTRUSTED_EVENT, () => {
        if (document.body) showCertNotice()
        else document.addEventListener('DOMContentLoaded', showCertNotice, { once: true })
    })
    // Xem được camera rồi (đã cài chứng chỉ) thì tự gỡ thanh báo.
    window.addEventListener(CERT_TRUSTED_EVENT, () => {
        if (document.getElementById('cert-trust-notice')) removeBar()
    })
}

// Truy cập bằng http:// (không phải máy chủ nội bộ) thì hiện thanh báo dẫn tới trang cài chứng chỉ để dùng https://.
export function installInsecureNotice() {
    if (typeof document === 'undefined') return
    installCertNotice()
    if (location.protocol !== 'http:' || LOCAL_HOSTS.includes(location.hostname)) return

    try {
        if (sessionStorage.getItem(DISMISS_KEY)) return
    } catch (e) { /* bỏ qua */ }

    const guideUrl = new URL('huong-dan.html', appBaseUrl).href
    const httpsUrl = `https://${location.host}${location.pathname}${location.search}`

    const show = () => {
        if (document.getElementById('insecure-http-notice')) return
        if (isImmersive()) return

        const bar = document.createElement('div')
        bar.id = 'insecure-http-notice'
        bar.setAttribute('role', 'alert')
        bar.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2000;display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;padding:10px 16px;background:#fef3c7;color:#92400e;border-top:1px solid #fcd34d;font-size:14px;line-height:1.4'

        const text = document.createElement('span')
        text.style.flex = '1 1 240px'
        text.textContent = 'Bạn đang dùng http:// (chưa bảo mật), camera và quét mã có thể không hoạt động.'

        const mkLink = (label, href, primary) => {
            const a = document.createElement('a')
            a.textContent = label
            a.href = href
            a.style.cssText = primary
                ? 'background:#2563eb;color:#fff;padding:6px 12px;border-radius:8px;font-weight:600;text-decoration:none'
                : 'color:#92400e;font-weight:600;text-decoration:underline'
            return a
        }

        const close = document.createElement('button')
        close.type = 'button'
        close.textContent = '✕'
        close.setAttribute('aria-label', 'Đóng')
        close.style.cssText = 'border:0;background:transparent;color:#92400e;font-size:16px;cursor:pointer;padding:4px 8px'
        close.addEventListener('click', () => {
            removeBar()
            try { sessionStorage.setItem(DISMISS_KEY, '1') } catch (e) { /* bỏ qua */ }
        })

        bar.append(text, mkLink('Cài chứng chỉ để dùng https', guideUrl, true), mkLink('Mở bản https', httpsUrl, false), close)
        document.body.appendChild(bar)
        reserveSpace(bar)
    }

    document.addEventListener('fullscreenchange', syncInsecureNotice)
    document.addEventListener('webkitfullscreenchange', syncInsecureNotice)

    if (document.body) show()
    else document.addEventListener('DOMContentLoaded', show)
}
