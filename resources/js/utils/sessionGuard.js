import { toast } from 'vue-sonner'
import { appBaseUrl } from '@/utils/appPaths'
import { refreshCsrfCookie } from '@/utils/csrf'

/**
 * Giữ phiên làm việc ổn định khi dùng trên điện thoại / app thêm vào Màn hình chính.
 *
 * Vấn đề: khi app nằm nền (chuyển app, khoá máy) iPhone đóng băng trang nên các request nền (liveSync) dừng, phiên và
 * cookie XSRF không được gia hạn. Quay lại sau một lúc, bấm Lưu thì máy chủ trả 419 / chuyển về đăng nhập nên "lưu
 * không có tác dụng". Hai việc dưới đây xử lý điều đó:
 *   1. Quay lại app (hoặc trang được khôi phục từ bộ nhớ đệm) → lấy lại token CSRF ngay trước khi người dùng thao tác.
 *   2. Phiên thật sự đã hết hạn (401) → báo rõ ràng thay vì im lặng, dữ liệu form đã có nháp (useFormDraft).
 */

const AWAY_MS = 15000
let installed = false

export function installSessionGuard() {
    if (installed || typeof window === 'undefined') return
    installed = true

    let hiddenAt = 0

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            hiddenAt = Date.now()
            return
        }
        if (hiddenAt && Date.now() - hiddenAt >= AWAY_MS) refreshCsrfCookie()
        hiddenAt = 0
    })

    // Safari/iOS khôi phục trang từ bộ nhớ đệm (back-forward cache): mã chạy tiếp từ trạng thái cũ, token có thể đã cũ.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) refreshCsrfCookie()
    })

    window.addEventListener('online', () => { refreshCsrfCookie() })

    window.addEventListener('session:expired', () => {
        toast.error('Phiên đăng nhập đã hết hạn. Dữ liệu form đang nhập đã được lưu nháp trên máy này.', {
            id: 'session-expired',
            duration: Infinity,
            action: {
                label: 'Đăng nhập lại',
                onClick: () => window.location.reload(),
            },
        })
    })
}

/**
 * Trang đăng nhập có thể là bản cũ do service worker / bộ nhớ đệm trả về khi mở app lúc mạng chưa sẵn sàng,
 * trong khi phiên thật vẫn còn hiệu lực (nạp lại là vào thẳng trang chủ). Hỏi máy chủ: nếu đã đăng nhập thì
 * `/login` sẽ chuyển hướng đi chỗ khác → đi theo luôn. Trả về true nếu đang chuyển trang.
 */
export async function redirectIfAlreadySignedIn() {
    if (typeof window === 'undefined' || navigator.onLine === false) return false

    try {
        const url = new URL('login', appBaseUrl)
        url.searchParams.set('_', String(Date.now())) // tránh bản lưu sẵn
        const response = await fetch(url.href, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'follow',
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
        })
        if (!response.redirected) return false

        const target = new URL(response.url)
        if (/\/(login|forgot-password|reset-password)(\/|$)/.test(target.pathname)) return false

        window.location.replace(target.href)
        return true
    } catch {
        return false
    }
}
