import { computed, reactive, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'

// Banner thông báo gộp chung (cảnh báo hệ thống + nhắc chi phí, ngưỡng doanh thu, việc cần làm) chạy luân phiên.
// Khi người dùng thu gọn banner, mọi thông báo nằm trong quả chuông (NotificationBell.vue).
const STORAGE_KEY = 'qlbh.notices.banner.collapsed'

const read = () => {
    try {
        const saved = window.localStorage.getItem(STORAGE_KEY)
        if (saved === '1') return true
        if (saved === '0') return false
    } catch { /* trình duyệt chặn lưu trữ: dùng mặc định theo Cài đặt */ }
    return null
}

// true = đã thu gọn, false = đang hiện, null = chưa chọn (dùng mặc định trong Cài đặt → Thông báo & cảnh báo).
const saved = ref(typeof window === 'undefined' ? null : read())

export const setNoticeBannerCollapsed = (value) => {
    saved.value = Boolean(value)
    try { window.localStorage.setItem(STORAGE_KEY, value ? '1' : '0') } catch { /* chỉ mất khả năng nhớ */ }
}

export const useNoticeBannerCollapsed = () => {
    const page = usePage()
    return computed(() => saved.value ?? Boolean(page.props.settings?.notice_banner_default_collapsed))
}

// Trang Tổng quan đẩy các thông báo riêng của nó vào đây để banner gộp chung hiển thị.
export const dashboardNoticeState = reactive({ items: [] })

if (typeof window !== 'undefined') {
    window.addEventListener('storage', (event) => {
        if (event.key === STORAGE_KEY) saved.value = read()
    })
}
