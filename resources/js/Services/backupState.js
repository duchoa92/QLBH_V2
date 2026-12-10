import { reactive } from 'vue'
import { usePage } from '@inertiajs/vue3'
import api from '@/Services/api'
import { onLiveChange } from '@/Services/liveSync'

/**
 * Tự cập nhật trạng thái sao lưu và cảnh báo hệ thống mà không cần tải lại trang.
 *
 * Vì sao cần: nhịp tim của lịch chạy nền ghi vào cache (không phải CSDL) và bản sao lưu là tệp .zip,
 * nên cơ chế "phiên bản dữ liệu" (liveSync) không biết. Ở đây trình duyệt hỏi /backups/state (rất nhẹ,
 * không gọi đám mây) định kỳ và ngay khi nhóm 'settings'/'backups' đổi (sao lưu xong luôn ghi backup_last_run).
 *
 *  - schedulerHealth / diskHealth: ghi thẳng vào page.props nên thanh đỏ tự hiện / tự mất.
 *  - backups / schedule: để trong `liveBackupState`; trang Cài đặt dùng thay cho props khi đã có dữ liệu mới.
 * Người không có quyền quản lý sao lưu nhận 403 ở lần hỏi đầu tiên và việc hỏi tự dừng.
 */
export const liveBackupState = reactive({ backups: null, schedule: null })

const POLL_MS = 20000
let timer = null
let started = false
let inflight = false
let offLive = null

const apply = (data) => {
    const page = usePage()
    if (!page?.props) return
    page.props.schedulerHealth = data.schedulerHealth ?? null
    page.props.diskHealth = data.diskHealth ?? null
    if (Array.isArray(data.backups)) liveBackupState.backups = data.backups
    if (data.schedule && typeof data.schedule === 'object') liveBackupState.schedule = data.schedule
}

const schedule = () => {
    clearTimeout(timer)
    timer = null
    if (started && !document.hidden) timer = setTimeout(tick, POLL_MS)
}

export const pollBackupState = async () => {
    if (!started || inflight) return
    inflight = true
    try {
        const { data } = await api.get('/backups/state', { params: { _: Date.now() }, headers: { 'Cache-Control': 'no-cache' } })
        apply(data || {})
    } catch (error) {
        const status = error?.response?.status
        if (status === 401 || status === 403 || status === 419) stopBackupStatePolling()
    } finally {
        inflight = false
    }
}

async function tick() {
    timer = null
    await pollBackupState()
    schedule()
}

const onVisible = () => {
    if (!started || document.hidden) return
    pollBackupState().finally(schedule)
}

export const startBackupStatePolling = () => {
    if (started || typeof window === 'undefined') return
    started = true
    document.addEventListener('visibilitychange', onVisible)
    window.addEventListener('focus', onVisible)
    offLive = onLiveChange(['settings', 'backups'], () => { setTimeout(pollBackupState, 400) })
    schedule()
    pollBackupState() // hỏi ngay một lần để kịp hiện thông báo lịch sao lưu bị lỡ khi vừa mở web
}

export const stopBackupStatePolling = () => {
    started = false
    clearTimeout(timer)
    timer = null
    document.removeEventListener('visibilitychange', onVisible)
    window.removeEventListener('focus', onVisible)
    offLive?.()
    offLive = null
}
