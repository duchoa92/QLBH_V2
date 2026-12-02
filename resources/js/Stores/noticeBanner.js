import { reactive, ref } from 'vue'

// Banner thông báo ở Tổng quan (nhắc chi phí, ngưỡng doanh thu, việc cần làm).
// Khi người dùng ẩn banner, các thông báo được gộp vào nút chức năng nổi (FloatingActions.vue), giống cảnh báo ổ đĩa.
const STORAGE_KEY = 'qlbh.dashboard.notices.collapsed'

const read = () => {
    try {
        const saved = window.localStorage.getItem(STORAGE_KEY)
        if (saved === '1') return true
        if (saved === '0') return false
    } catch { /* trình duyệt chặn lưu trữ: dùng mặc định theo Thiết lập */ }
    return null
}

// true = đã ẩn, false = đã hiện, null = chưa chọn (dùng mặc định trong Thiết lập → Thông báo & cảnh báo).
export const noticeBannerSaved = ref(typeof window === 'undefined' ? null : read())

export const setNoticeBannerCollapsed = (value) => {
    noticeBannerSaved.value = Boolean(value)
    try { window.localStorage.setItem(STORAGE_KEY, value ? '1' : '0') } catch { /* chỉ mất khả năng nhớ */ }
}

// Trang Tổng quan đẩy danh sách thông báo vào đây để nút chức năng hiện khi banner đã thu gọn.
export const dashboardNoticeState = reactive({ collapsed: false, items: [] })

if (typeof window !== 'undefined') {
    window.addEventListener('storage', (event) => {
        if (event.key === STORAGE_KEY) noticeBannerSaved.value = read()
    })
}
