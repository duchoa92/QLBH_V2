import { computed, reactive, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { formatCurrency } from '@/utils/format'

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

/* ---------------------------------------------------------------- Ẩn từng thông báo
 * "Tắt" (setNoticeBannerCollapsed) tắt cả banner; "Ẩn" chỉ ẩn thông báo đang hiện, đến hết ngày hôm nay
 * (hoặc đến khi nội dung thông báo đổi vì key đổi). Quả chuông vẫn liệt kê đầy đủ. */
const HIDDEN_KEY = 'qlbh.notices.banner.hidden'
const endOfToday = () => { const d = new Date(); d.setHours(23, 59, 59, 999); return d.getTime() }

const readHidden = () => {
    try {
        const raw = JSON.parse(window.localStorage.getItem(HIDDEN_KEY) || '{}')
        const now = Date.now()
        return Object.fromEntries(Object.entries(raw && typeof raw === 'object' ? raw : {}).filter(([, until]) => Number(until) > now))
    } catch { return {} }
}

const hiddenMap = ref(typeof window === 'undefined' ? {} : readHidden())
const persistHidden = () => { try { window.localStorage.setItem(HIDDEN_KEY, JSON.stringify(hiddenMap.value)) } catch { /* chỉ mất khả năng nhớ */ } }

export const hideNotice = (key) => {
    if (!key) return
    hiddenMap.value = { ...hiddenMap.value, [key]: endOfToday() }
    persistHidden()
}
export const restoreHiddenNotices = () => { hiddenMap.value = {}; persistHidden() }
export const hiddenNoticeKeys = computed(() => new Set(Object.keys(hiddenMap.value)))
export const hiddenNoticeCount = computed(() => hiddenNoticeKeys.value.size)

if (typeof window !== 'undefined') {
    window.addEventListener('storage', (event) => {
        if (event.key === HIDDEN_KEY) hiddenMap.value = readHidden()
    })
}

/* ---------------------------------------------------------------- Thông báo dùng chung cho MỌI trang
 * Dữ liệu do máy chủ chia sẻ trong page.props.noticeFeed (nhắc chi phí, việc cần làm, ngưỡng doanh thu). */
const LEVEL_BY_TONE = { rose: 'danger', amber: 'warning' }

export const buildNoticeItems = (feed) => {
    if (!feed) return []
    const money = formatCurrency

    const expenses = (feed.expenseReminders || []).map(item => {
        const overdue = item.days_until < 0
        return {
            key: `expense-${item.id}-${item.period}`, kind: 'expense', tone: overdue ? 'rose' : 'amber',
            label: overdue ? 'Chi phí quá hạn' : 'Chi phí sắp đến hạn', title: item.description,
            detail: `Hạn ${item.due_date.split('-').reverse().join('/')} · ${money(item.amount)}`,
            badge: overdue ? `Quá hạn ${Math.abs(item.days_until)} ngày` : item.days_until === 0 ? 'Đến hạn hôm nay' : `Còn ${item.days_until} ngày`,
            url: '/expenses', cta: 'Quản lý lịch chi phí', urgent: overdue || item.days_until === 0,
        }
    })
    const todos = (feed.todos || []).map(todo => ({
        key: todo.key, kind: 'todo', tone: todo.tone || 'blue', label: 'Việc cần làm',
        title: `${todo.count} ${todo.title.charAt(0).toLowerCase()}${todo.title.slice(1)}`,
        detail: todo.hint, badge: `${todo.count} phiếu`, url: todo.url, cta: 'Xem danh sách', urgent: false,
    }))
    const alert = feed.taxRevenueAlert
    const tax = alert && (alert.state === 'near' || alert.state === 'exceeded') ? [{
        key: `tax-revenue-${alert.period}-${alert.period_key}-${alert.state}`, kind: 'tax',
        tone: alert.state === 'exceeded' ? 'rose' : 'amber',
        label: `${alert.state === 'exceeded' ? 'Đã vượt ngưỡng doanh thu' : 'Sắp đến ngưỡng doanh thu'} ${alert.period_name}`,
        title: `${alert.subject} đã đạt ${money(alert.revenue)} (${alert.percent}% ngưỡng)`,
        detail: [
            alert.state === 'exceeded'
                ? `Ngưỡng ${alert.period_name} ${money(alert.threshold)} · đã vượt ${money(alert.over)}`
                : `Ngưỡng ${alert.period_name} ${money(alert.threshold)} · còn ${money(alert.remaining)} nữa là chạm ngưỡng`,
            alert.period !== 'year' ? `cả năm đã đạt ${alert.year_percent}% ngưỡng năm` : '',
        ].filter(Boolean).join(' · '),
        badge: alert.state === 'exceeded' ? 'Đã vượt ngưỡng' : `${alert.percent}%`,
        url: '/tax-declaration', cta: 'Xem kê khai thuế', urgent: alert.state === 'exceeded',
    }] : []

    return [
        ...tax.filter(item => item.urgent), ...expenses.filter(item => item.urgent), ...tax.filter(item => !item.urgent),
        ...todos, ...expenses.filter(item => !item.urgent),
    ].map(item => ({
        key: item.key, kind: item.kind, level: LEVEL_BY_TONE[item.tone] || 'info', label: item.label,
        title: item.title, detail: item.detail, badge: item.badge, url: item.url, cta: item.cta,
    }))
}

export const useNoticeFeedItems = () => {
    const page = usePage()
    return computed(() => buildNoticeItems(page.props.noticeFeed))
}
