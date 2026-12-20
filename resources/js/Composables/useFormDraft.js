import { onBeforeUnmount, onMounted, watch, nextTick } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'

/**
 * Tự lưu nháp một form dài vào localStorage để KHÔNG mất dữ liệu đang nhập.
 *
 * Vì sao cần: trên iPhone (nhất là app thêm vào Màn hình chính) hệ điều hành đóng băng rồi xoá trang khi bạn
 * chuyển sang app khác hoặc khoá máy. Mở lại, trang được nạp mới nên form (đang là trạng thái trong bộ nhớ)
 * trống trơn. Nháp được lưu:
 *   - ngay khi bạn gõ (trễ ~0,4 giây, gom nhiều lần gõ thành một);
 *   - đồng bộ khi trang bị ẩn / sắp đóng (visibilitychange, pagehide) - đây là lúc iOS có thể kill app.
 * Nháp được xoá khi lưu thành công (gọi clear()). Đóng form bằng nút X thì nháp vẫn còn, mở lại sẽ hỏi khôi phục.
 *
 * @param {object}   options
 * @param {string}   options.key       Tên nháp, ví dụ 'product-new'.
 * @param {boolean}  [options.enabled] false → tắt hẳn (ví dụ đang sửa một bản ghi có sẵn).
 * @param {Function} options.collect   () => object  Gom dữ liệu cần lưu (phải là dữ liệu thuần JSON; File/Blob bị bỏ qua).
 * @param {Function} options.restore   (data) => void|Promise  Đổ dữ liệu đã lưu trở lại form.
 * @param {Function} [options.reset]   () => void  Đưa form về trống (dùng cho nút "Bỏ nháp" trong thông báo khôi phục).
 * @param {string}   [options.label]   Tên hiển thị trong thông báo.
 */

const PREFIX = 'qlbh:draft:'
const MAX_AGE_MS = 3 * 24 * 60 * 60 * 1000 // nháp quá 3 ngày thì bỏ
const SAVE_DELAY_MS = 400

// File/Blob/hàm không lưu được vào JSON: bỏ qua để không biến thành {} rồi đổ ngược lại làm hỏng form.
const replacer = (_key, value) => {
    if (typeof File !== 'undefined' && value instanceof File) return undefined
    if (typeof Blob !== 'undefined' && value instanceof Blob) return undefined
    if (typeof value === 'function') return undefined
    return value
}

const read = (storageKey) => {
    try {
        const raw = window.localStorage.getItem(storageKey)
        if (!raw) return null
        const parsed = JSON.parse(raw)
        if (!parsed || typeof parsed !== 'object' || !parsed.data) return null
        if (Date.now() - Number(parsed.savedAt || 0) > MAX_AGE_MS) {
            window.localStorage.removeItem(storageKey)
            return null
        }
        return parsed
    } catch {
        return null
    }
}

export function useFormDraft({ key, enabled = true, collect, restore, reset = null, label = 'bản nháp' }) {
    if (typeof window === 'undefined') return { clear() {}, flush() {} }

    const page = usePage()
    // Gắn theo người dùng để hai nhân viên dùng chung một máy không thấy nháp của nhau.
    const userId = () => page.props?.auth?.user?.id ?? 'guest'
    const storageKey = () => `${PREFIX}${userId()}:${key}`

    let initialJson = ''
    let ready = false // chỉ bắt đầu ghi sau khi đã khôi phục xong, tránh ghi đè nháp bằng form trống
    let timer = null
    let cleared = false
    let stopWatch = null

    const snapshot = () => {
        try {
            return JSON.stringify(collect(), replacer)
        } catch {
            return ''
        }
    }

    const persist = () => {
        if (!enabled || !ready || cleared) return
        const json = snapshot()
        try {
            // Form giống hệt lúc mới mở (chưa gõ gì) thì không cần nháp.
            if (!json || json === initialJson) {
                window.localStorage.removeItem(storageKey())
                return
            }
            window.localStorage.setItem(storageKey(), JSON.stringify({ savedAt: Date.now(), data: JSON.parse(json) }))
        } catch {
            // localStorage đầy hoặc bị chặn (chế độ riêng tư): bỏ qua, form vẫn dùng bình thường.
        }
    }

    const schedulePersist = () => {
        if (!enabled || !ready || cleared) return
        window.clearTimeout(timer)
        timer = window.setTimeout(persist, SAVE_DELAY_MS)
    }

    const flush = () => {
        window.clearTimeout(timer)
        persist()
    }

    const clear = () => {
        cleared = true
        window.clearTimeout(timer)
        try { window.localStorage.removeItem(storageKey()) } catch { /* bỏ qua */ }
    }

    const onVisibility = () => { if (document.visibilityState === 'hidden') flush() }

    if (enabled) {
        // Ảnh chụp trạng thái ban đầu (trước khi khôi phục) để biết khi nào form "chưa có gì".
        initialJson = snapshot()

        onMounted(async () => {
            const saved = read(storageKey())
            if (saved) {
                try {
                    await restore(saved.data)
                    // Các watcher trong form (đổi danh mục xoá thương hiệu...) chạy sau lần gán đầu: gán lại để giá trị cuối cùng đúng như nháp.
                    await nextTick()
                    await restore(saved.data)
                    await nextTick()
                    toast.info(`Đã khôi phục ${label} chưa lưu`, {
                        id: `draft-restored-${key}`,
                        duration: 8000,
                        action: reset ? {
                            label: 'Bỏ nháp',
                            onClick: async () => {
                                window.clearTimeout(timer)
                                try { window.localStorage.removeItem(storageKey()) } catch { /* bỏ qua */ }
                                await reset()
                            },
                        } : undefined,
                    })
                } catch (error) {
                    console.warn('Không khôi phục được bản nháp', error)
                    try { window.localStorage.removeItem(storageKey()) } catch { /* bỏ qua */ }
                }
            }
            ready = true
            // Theo dõi mọi thay đổi (sâu) của dữ liệu cần lưu.
            stopWatch = watch(() => snapshot(), schedulePersist)
        })

        document.addEventListener('visibilitychange', onVisibility)
        window.addEventListener('pagehide', flush)

        onBeforeUnmount(() => {
            document.removeEventListener('visibilitychange', onVisibility)
            window.removeEventListener('pagehide', flush)
            // Đóng form (nút X, hoặc lưu xong đã clear) → ghi lần cuối nếu chưa xoá.
            flush()
            if (stopWatch) stopWatch()
        })
    }

    return { clear, flush }
}
