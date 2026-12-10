<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Check, ChevronDown, Dices, Loader2, Network, RefreshCw, Settings2 } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import { useConfirm } from '@/Composables/useConfirm'

// Mạng & máy chủ: đổi IP ngay trong Cài đặt (Ubuntu và Windows). Tắt / khởi động lại nằm ở nút chức năng nổi (ServerPowerDialog).
// Đổi IP máy chủ: quét mạng, hiện IP dùng được / không dùng được, kiểm tra IP nhập vào rồi đổi.
// Việc đổi chạy nền trên máy chủ (tự hoàn tác nếu mất mạng). Sau khi đổi, trang tự chuyển sang địa chỉ mới.
const confirmBox = useConfirm()
const loading = ref(false)
const error = ref('')
const info = ref(null)          // kết quả quét
const newIp = ref('')
const gateway = ref('')
const dns = ref('')
const showAdvanced = ref(false)
const mode = ref('static')       // static = IP tĩnh (tự chọn) | dhcp = IP động do router cấp
let modeTouched = false
const phase = ref('idle')       // idle | changing | moved | failed | timeout
let oldDownSince = 0
const serverGone = ref(false)   // máy chủ ở địa chỉ cũ đã ngắt kết nối
const elapsed = ref(0)          // số giây đã chờ
let tickTimer = null
const resultMessage = ref('')
const targetOrigin = ref('')
const remoteAccess = ref(null)
const remoteLoading = ref(false)
let pollTimer = null
let pollStartedAt = 0
let requestTime = 0           // giờ máy chủ lúc gửi yêu cầu: bỏ qua kết quả cũ của lần đổi trước (chưa kịp bị ghi đè)

const toInt = ip => ip.split('.').reduce((n, part) => n * 256 + Number(part), 0)
const validIp = ip => /^(\d{1,3})(\.\d{1,3}){3}$/.test(ip) && ip.split('.').every(part => Number(part) <= 255)

const loadRemoteAccess = async () => {
    remoteLoading.value = true
    try {
        const { data } = await window.axios.get(route('settings.network.remote-access'), { timeout: 5000 })
        remoteAccess.value = data
    } catch {
        remoteAccess.value = { installed: false, enabled: false, url: null }
    } finally {
        remoteLoading.value = false
    }
}

const remoteBusy = ref(false)
const remoteMessage = ref('')
const remoteMessageError = ref(false)
const remoteLink = ref('')
let remoteTimer = null
const stopRemotePolling = () => { if (remoteTimer) { clearInterval(remoteTimer); remoteTimer = null } }
const showRemoteJob = (job) => {
    remoteMessage.value = job?.message || ''
    remoteMessageError.value = job?.state === 'error'
    remoteLink.value = job?.auth_url || job?.approve_url || ''
}
const applyRemoteAccess = async (action) => {
    if (remoteBusy.value) return
    remoteBusy.value = true
    remoteMessage.value = action === 'enable' ? 'Đã gửi yêu cầu, đang bật (có thể mất vài phút nếu phải cài Tailscale)...' : 'Đang tắt...'
    remoteMessageError.value = false
    remoteLink.value = ''
    try {
        const { data } = await window.axios.post(route('settings.network.remote-access.apply'), { action })
        const sentAt = Number(data.server_time || 0)
        const startedAt = Date.now()
        stopRemotePolling()
        remoteTimer = setInterval(async () => {
            try {
                const { data: state } = await window.axios.get(route('settings.network.remote-access'), { timeout: 8000 })
                remoteAccess.value = state
                const job = state.job
                const fresh = job && Number(job.time || 0) >= sentAt - 2
                if (fresh) showRemoteJob(job)
                if (fresh && job.state !== 'working') { stopRemotePolling(); remoteBusy.value = false }
            } catch { /* thử lại ở lần sau */ }
            if (Date.now() - startedAt > 9 * 60 * 1000) {
                stopRemotePolling(); remoteBusy.value = false
                remoteMessage.value = 'Quá lâu chưa có kết quả. Bấm Làm mới để xem lại.'; remoteMessageError.value = true
            }
        }, 3000)
    } catch (error) {
        remoteBusy.value = false
        remoteMessage.value = error?.response?.data?.message || 'Không gửi được yêu cầu.'
        remoteMessageError.value = true
    }
}

const selectedIface = ref('')   // card mạng đang xem/đổi khi máy có nhiều card ('' = card đang phục vụ web, do máy chủ chọn)
const stayOnPage = ref(false)   // đổi IP card KHÔNG phải địa chỉ đang mở: ở lại trang, không chuyển địa chỉ
const chooseAdapter = (name) => {
    if (loading.value || phase.value === 'changing' || name === info.value?.interface) return
    selectedIface.value = name
    newIp.value = ''
    showList.value = false
    modeTouched = false
    scan()
}
let scanRetries = 0
let statusSaysRunning = false
const scan = async () => {
    loading.value = true
    error.value = ''
    try {
        const { data } = await window.axios.get(route('settings.network.scan'), { params: selectedIface.value ? { interface: selectedIface.value } : {} })
        info.value = data
        if (!modeTouched && data.is_static !== undefined) mode.value = data.is_static ? 'static' : 'dhcp'
        if (data.supported === false) error.value = data.message
        else if (data.error) error.value = data.error
        else if (data.status?.state === 'running' && Date.now() / 1000 - data.status.time < 300) { phase.value = 'changing'; requestTime = 0; startPolling(data.status.new_ip) }
        else announceLastResult(data.status)
        scanRetries = 0
    } catch (e) {
        // Vừa chuyển sang IP mới thì dịch vụ mạng có thể còn đang khởi động lại: tự thử lại vài lần thay vì báo lỗi ngay.
        if (!e.response?.data?.message && scanRetries < 4) {
            scanRetries++
            window.setTimeout(scan, 4000)
            return
        }
        scanRetries = 0
        error.value = e.response?.data?.message || 'Không quét được mạng lúc này. Máy chủ có thể đang khởi động lại dịch vụ sau khi đổi IP: bấm Thử lại sau ít giây.'
    } finally {
        if (scanRetries === 0) loading.value = false
    }
}

// Vừa chuyển sang địa chỉ mới sau khi đổi IP: báo kết quả một lần.
const announceLastResult = (status) => {
    if (!status || Date.now() / 1000 - status.time > 180) return
    let seen = null
    try { seen = window.sessionStorage.getItem('qlbh.ip.announced') } catch { /* bỏ qua */ }
    if (seen === String(status.time)) return
    try { window.sessionStorage.setItem('qlbh.ip.announced', String(status.time)) } catch { /* bỏ qua */ }
    if (status.state === 'ok') toast.success(`Đã áp dụng: máy chủ đang dùng ${status.new_ip || 'IP mới'}.`)
    else if (status.state === 'failed') toast.error(`Đổi IP không thành công: ${status.message || 'máy giữ nguyên IP cũ.'}`)
}

// Cho phép nhập chỉ số cuối (vd 210) hoặc đủ 4 số.
const fullIp = computed(() => {
    const value = newIp.value.trim()
    if (/^\d{1,3}$/.test(value) && info.value?.current_ip) return `${info.value.current_ip.split('.').slice(0, 3).join('.')}.${value}`
    return value
})

// Kiểm tra ngay trên trình duyệt theo kết quả quét; máy chủ kiểm tra lại lần nữa trước khi đổi.
const problem = computed(() => {
    const ip = fullIp.value
    const data = info.value
    if (!ip || !data) return ''
    if (!validIp(ip)) return 'IP chưa đúng định dạng (ví dụ ' + (data.suggest?.example || '192.168.100.210') + ').'
    if (ip === data.current_ip) return ''
    const reserved = (data.reserved || []).find(item => item.ip === ip)
    if (reserved) return { network: 'Đây là địa chỉ mạng, không dùng được.', broadcast: 'Đây là địa chỉ broadcast, không dùng được.', gateway: 'Đây là IP của router (gateway).' }[reserved.reason]
    const used = (data.used || []).find(item => item.ip === ip)
    if (used) return `Đang có thiết bị khác dùng (MAC ${used.mac}).`
    const n = toInt(ip)
    if (n < toInt(data.range_first) || n > toInt(data.range_last)) return `Nằm ngoài mạng ${data.network}/${data.prefix}. Chọn trong khoảng ${data.range_first} đến ${data.range_last}.`
    return ''
})
const setMode = (value) => { mode.value = value; modeTouched = true }
const canSubmit = computed(() => info.value && !error.value && phase.value === 'idle' && fullIp.value && fullIp.value !== info.value.current_ip && !problem.value)

// Danh sách IP còn trống (bung từ các dải), chỉ hiện khi bấm vào ô / nút mũi tên.
const showList = ref(false)
const listBox = ref(null)
const ipFromInt = n => [n >>> 24, (n >>> 16) & 255, (n >>> 8) & 255, n & 255].join('.')
const freeIps = computed(() => {
    const out = []
    for (const range of info.value?.free_ranges || []) {
        const end = toInt(range.to || range.from)
        for (let n = toInt(range.from); n <= end && out.length < 512; n++) {
            const ip = ipFromInt(n)
            if (ip !== info.value.current_ip) out.push(ip)
        }
    }
    return out
})
// Mọi IP trong mạng kèm trạng thái: free (xanh) | used (đỏ) | reserved / current (xám).
const allIps = computed(() => {
    const data = info.value
    if (!data) return []
    const reserved = new Map((data.reserved || []).map(item => [item.ip, item.reason]))
    const used = new Map((data.used || []).map(item => [item.ip, item.mac]))
    const free = new Set(freeIps.value)
    const reasonText = { network: 'địa chỉ mạng', broadcast: 'broadcast', gateway: 'router' }
    const list = []
    for (let n = toInt(data.range_first); n <= toInt(data.range_last); n++) {
        const ip = ipFromInt(n)
        if (ip === data.current_ip) list.push({ ip, status: 'current', note: 'IP hiện tại' })
        else if (reserved.has(ip)) list.push({ ip, status: 'reserved', note: reasonText[reserved.get(ip)] || 'không dùng được' })
        else if (used.has(ip)) list.push({ ip, status: 'used', note: 'đang có thiết bị dùng' })
        else if (free.has(ip)) list.push({ ip, status: 'free', note: 'dùng được' })
    }
    return list
})
const filteredIps = computed(() => {
    const q = newIp.value.trim()
    const rank = { free: 0, used: 1, reserved: 2, current: 2 }
    if (!q) return [...allIps.value].sort((x, y) => rank[x.status] - rank[y.status]).slice(0, 80)
    return allIps.value.filter(item => item.ip.startsWith(q) || item.ip.split('.').pop().startsWith(q)).slice(0, 80)
})
const useIp = (item) => { if (item.status !== 'free') return; newIp.value = item.ip; showList.value = false }
const randomIp = () => {
    const list = freeIps.value
    if (!list.length) { toast.warning('Không còn IP trống trong dải đã quét.'); return }
    newIp.value = list[Math.floor(Math.random() * list.length)]
    showList.value = false
}
const onDocClick = (event) => { if (showList.value && listBox.value && !listBox.value.contains(event.target)) showList.value = false }
// Trạng thái ô nhập: đỏ = không dùng được, xanh = hợp lệ.
const ipState = computed(() => {
    if (!newIp.value.trim() || !info.value) return 'empty'
    if (problem.value) return 'bad'
    if (fullIp.value === info.value.current_ip) return 'same'
    return 'ok'
})

const stayHint = computed(() => {
    const adapter = info.value?.adapters?.find(item => item.interface === info.value.interface)
    if (!adapter || adapter.serves_web) return ''
    return `Card ${adapter.interface} không phải card đang phục vụ web. Đổi IP ở đây không làm đổi địa chỉ web (APP_URL), trang này sẽ không chuyển địa chỉ.`
})
const isIpHost = /^\d+\.\d+\.\d+\.\d+$/.test(window.location.hostname)
const submit = () => confirmBox.show({
    title: 'Đổi IP máy chủ',
    message: `Đổi IP từ ${info.value.current_ip} sang ${fullIp.value}? Kết nối hiện tại sẽ ngắt vài chục giây; các máy khác (điện thoại, máy tính tiền) phải mở lại bằng địa chỉ mới. Nếu mất mạng sau khi đổi, hệ thống tự quay về IP cũ.`,
    confirmText: 'Đổi IP',
    onConfirm: async () => {
        try {
            const { data } = await window.axios.post(route('settings.network.apply'), {
                ip: fullIp.value, gateway: gateway.value.trim() || null, dns: dns.value.trim() || null, interface: info.value.interface || null,
            })
            stayOnPage.value = isIpHost && info.value.current_ip !== window.location.hostname
            requestTime = Number(data.server_time) || 0
            phase.value = 'changing'
            resultMessage.value = ''
            toast.info('Đã gửi yêu cầu đổi IP, vui lòng đợi...')
            startPolling(data.new_ip)
        } catch (e) {
            const errors = e.response?.data?.errors
            throw new Error(e.response?.data?.message || (errors ? Object.values(errors).flat().join(' ') : 'Không gửi được yêu cầu đổi IP.'))
        }
    },
})

const submitDhcp = () => confirmBox.show({
    title: 'Chuyển sang IP động (DHCP)',
    message: 'Máy chủ sẽ nhận IP tự động từ router. IP có thể đổi mỗi khi router hoặc máy khởi động lại, các máy khác (điện thoại, máy tính tiền) sẽ phải mở lại bằng địa chỉ mới. Nên đặt "DHCP reservation" cho máy chủ trên router để IP không đổi. Kết nối hiện tại sẽ ngắt vài chục giây.',
    confirmText: 'Chuyển sang IP động',
    onConfirm: async () => {
        try {
            const { data } = await window.axios.post(route('settings.network.apply'), { mode: 'dhcp', interface: info.value.interface || null })
            stayOnPage.value = isIpHost && info.value.current_ip !== window.location.hostname
            requestTime = Number(data?.server_time) || 0
            phase.value = 'changing'
            resultMessage.value = ''
            toast.info('Đã gửi yêu cầu, đang nhận IP từ router...')
            startPolling(null)
        } catch (e) {
            const errors = e.response?.data?.errors
            throw new Error(e.response?.data?.message || (errors ? Object.values(errors).flat().join(' ') : 'Không gửi được yêu cầu chuyển sang IP động.'))
        }
    },
})

// Trong lúc đổi: hỏi kết quả ở địa chỉ cũ; khi địa chỉ cũ không còn vào được thì chờ địa chỉ mới trả lời rồi chuyển sang.
// Nếu trình duyệt chưa tin chứng chỉ của địa chỉ mới (nên không "gọi thử" được), sau 20 giây hiện nút mở địa chỉ mới bằng tay.
const setTarget = (ip) => {
    const port = window.location.port ? `:${window.location.port}` : ''
    targetOrigin.value = ip ? `${window.location.protocol}//${ip}${port}` : ''
}
const startPolling = (ip) => {
    setTarget(stayOnPage.value ? null : ip)
    pollStartedAt = Date.now()
    oldDownSince = 0
    serverGone.value = false
    elapsed.value = 0
    clearInterval(tickTimer)
    tickTimer = window.setInterval(() => { elapsed.value = Math.floor((Date.now() - pollStartedAt) / 1000) }, 1000)
    statusSaysRunning = false
    readyCount = 0
    clearInterval(pollTimer)
    pollTimer = window.setInterval(poll, 3000)
}
const goToNewAddress = () => {
    if (!pollTimer) return
    stopPolling()
    toast.success(`Máy chủ ở địa chỉ mới đã sẵn sàng. Đang chuyển sang ${targetOrigin.value.replace(/^https?:\/\//, '')}...`)
    window.setTimeout(() => { window.location.href = `${targetOrigin.value}/settings?section=network` }, 800)
}
// Hỏi địa chỉ MỚI xem web đã chạy thật chưa (CSDL + giao diện). Chưa tin chứng chỉ HTTPS / máy chủ đang khởi động lại thì lỗi => chưa chuyển.
let readyCount = 0
const probeTarget = async () => {
    if (!targetOrigin.value) return false
    try {
        const res = await fetch(`${targetOrigin.value}/network-ping`, { mode: 'cors', cache: 'no-store', signal: AbortSignal.timeout(3000) })
        const data = await res.json()
        return res.ok && data?.ok === true
    } catch { return false }
}
const poll = async () => {
    if (Date.now() - pollStartedAt > 4 * 60 * 1000) {
        stopPolling(); phase.value = 'timeout'
        toast.warning('Chưa thấy máy chủ ở địa chỉ mới. Máy có thể đã tự quay về IP cũ.')
        return
    }
    let reachable = false
    try {
        const { data } = await window.axios.get(route('settings.network.status'), { timeout: 4000, headers: { Accept: 'application/json' } })
        if (!data || typeof data !== 'object' || !('status' in data)) throw new Error('not-server')
        reachable = true
        oldDownSince = 0
        serverGone.value = false
        // Kết quả cũ (của lần đổi trước, helper chưa kịp ghi 'đang chạy'): coi như chưa có.
        const status = requestTime && (data.status?.time ?? 0) < requestTime - 1 ? null : data.status
        statusSaysRunning = status?.state === 'running'
        if (status?.state === 'failed') {
            stopPolling(); phase.value = 'failed'
            resultMessage.value = status.message || 'Không đổi được IP, máy giữ nguyên IP cũ.'
            toast.error('Đổi IP không thành công. Máy giữ nguyên IP cũ.')
            return
        }
        if (status?.state === 'ok') {
            if (!stayOnPage.value && status.new_ip && status.new_ip !== window.location.hostname) setTarget(status.new_ip)   // rồi kiểm tra địa chỉ mới bên dưới, chưa chuyển ngay
            else {
                stopPolling(); phase.value = 'idle'
                toast.success('Đổi IP thành công.')
                scan()
                return
            }
        }
    } catch { if (!oldDownSince) oldDownSince = Date.now(); serverGone.value = true }
    // Chỉ chuyển trang khi địa chỉ mới trả lời "sẵn sàng" 2 lần liên tiếp (tránh chuyển khi web còn đang khởi động).
    if (reachable && !statusSaysRunning && !targetOrigin.value) return
    if (reachable && statusSaysRunning) return
    if (await probeTarget()) {
        readyCount++
        if (readyCount >= 2) { goToNewAddress(); return }
    } else readyCount = 0
    if (!reachable && (phase.value === 'changing') && oldDownSince && Date.now() - oldDownSince > 20000) {
        phase.value = 'moved'
        toast.success(targetOrigin.value ? 'Máy chủ đã đổi IP. Trang sẽ tự chuyển khi địa chỉ mới sẵn sàng, hoặc bấm "Mở địa chỉ mới".' : 'Máy chủ đã chuyển sang IP động. Xem IP mới trên router hoặc màn hình máy chủ.')
    }
}
const stopPolling = () => { clearInterval(pollTimer); pollTimer = null; clearInterval(tickTimer); tickTimer = null }

// Các bước hiển thị trong lúc chờ (ước theo thời gian + việc máy chủ cũ đã ngắt), để người dùng biết hệ thống không bị treo.
const steps = computed(() => {
    const gone = serverGone.value
    const list = [
        { label: 'Đã gửi yêu cầu cho máy chủ', done: true },
        { label: 'Máy chủ đổi địa chỉ IP', done: gone || elapsed.value > 10 },
        { label: 'Cấp lại chứng chỉ HTTPS, khởi động lại dịch vụ web', done: gone && elapsed.value > 25 },
        { label: targetOrigin.value ? 'Chờ địa chỉ mới sẵn sàng, rồi tự chuyển trang' : 'Chờ router cấp IP mới', done: false },
    ]
    const active = list.findIndex(item => !item.done)
    return list.map((item, index) => ({ ...item, active: index === active }))
})
const progressPercent = computed(() => Math.min(95, Math.round((elapsed.value / 60) * 100)))

const retry = () => { phase.value = 'idle'; resultMessage.value = ''; scan() }
onMounted(() => { scan(); loadRemoteAccess(); document.addEventListener('mousedown', onDocClick) })
onBeforeUnmount(() => { stopPolling(); stopRemotePolling(); document.removeEventListener('mousedown', onDocClick) })
</script>

<template>
    <div class="space-y-4">
        <div v-if="loading" class="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-600">Đang quét mạng để tìm IP đang được dùng (5-15 giây)...</div>

        <div v-else-if="error" class="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p>{{ error }}</p>
            <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-bold" @click="scan"><RefreshCw :size="13" /> Thử lại</button>
        </div>

        <template v-else-if="info">
            <section class="space-y-2 rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-950">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="font-bold">Địa chỉ truy cập từ xa</h3>
                    <button type="button" class="inline-flex items-center gap-1.5 rounded-lg px-2 py-1 text-xs font-bold text-indigo-800 hover:bg-indigo-100" :disabled="remoteLoading" @click="loadRemoteAccess"><RefreshCw :size="13" :class="remoteLoading ? 'animate-spin' : ''" /> Làm mới</button>
                </div>
                <a v-if="remoteAccess?.enabled && remoteAccess.url" :href="remoteAccess.url" target="_blank" rel="noopener noreferrer" class="break-all font-semibold text-blue-700 underline">{{ remoteAccess.url }}</a>
                <p v-else-if="remoteAccess?.job?.state === 'ok' && remoteAccess.job.url">Đã bật. Địa chỉ: <a :href="remoteAccess.job.url" target="_blank" rel="noopener noreferrer" class="break-all font-semibold text-blue-700 underline">{{ remoteAccess.job.url }}</a></p>
                <p v-else-if="remoteAccess?.os === 'windows'">{{ remoteAccess?.installed ? (remoteAccess.state === 'login' ? 'Tailscale đã cài nhưng chưa đăng nhập. Trên máy chủ, mở QLBH Manager và bật công tắc “Truy cập từ xa” để đăng nhập.' : 'Tailscale đã cài nhưng Funnel chưa bật. Trên máy chủ, mở QLBH Manager và bật công tắc “Truy cập từ xa” (chế độ chạy thật; đăng nhập và duyệt Funnel một lần).') : 'Chưa cài Tailscale. Trên máy chủ, mở QLBH Manager và bật công tắc “Truy cập từ xa” để tự cài; sau đó điện thoại mở địa chỉ HTTPS tại đây mà không cần cài Tailscale.' }}</p>
                <p v-else>{{ !remoteAccess?.installed ? 'Chưa cài Tailscale. Bấm “Bật truy cập từ xa” để máy chủ tự cài và bật; điện thoại sau đó mở địa chỉ HTTPS hiện ở đây mà không cần cài gì.' : remoteAccess.state === 'login' ? 'Tailscale đã cài nhưng chưa đăng nhập. Bấm “Bật truy cập từ xa” để lấy liên kết đăng nhập.' : 'Tailscale đã cài nhưng Funnel chưa bật. Bấm “Bật truy cập từ xa”.' }}</p>

                <template v-if="remoteAccess?.os !== 'windows'">
                    <p v-if="remoteAccess && !remoteAccess.can_manage" class="rounded-lg bg-amber-50 p-2.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">Máy chủ chưa cài trợ giúp bật/tắt. Chạy một lần trên máy chủ: <code class="font-mono">sudo bash scripts/install-network-helper.sh</code> (hoặc <code class="font-mono">scripts/update.sh</code>), rồi bấm Làm mới.</p>
                    <div v-if="remoteAccess?.can_manage" class="flex flex-wrap items-center gap-2">
                        <button v-if="!remoteAccess.enabled" type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-800 disabled:opacity-50" :disabled="remoteBusy" @click="applyRemoteAccess('enable')"><Loader2 v-if="remoteBusy" :size="13" class="animate-spin" /> Bật truy cập từ xa</button>
                        <button v-else type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-300 bg-white px-3 py-1.5 text-xs font-bold text-indigo-800 hover:bg-indigo-100 disabled:opacity-50" :disabled="remoteBusy" @click="applyRemoteAccess('disable')"><Loader2 v-if="remoteBusy" :size="13" class="animate-spin" /> Tắt truy cập từ xa</button>
                    </div>
                    <p v-if="remoteMessage" class="text-xs font-medium" :class="remoteMessageError ? 'text-red-700' : 'text-indigo-900'">{{ remoteMessage }}</p>
                    <a v-if="remoteLink" :href="remoteLink" target="_blank" rel="noopener noreferrer" class="inline-block break-all rounded-lg bg-white px-3 py-2 text-xs font-bold text-blue-700 underline ring-1 ring-indigo-200">{{ remoteLink }}</a>
                </template>
            </section>

            <!-- Đang đổi IP: phủ toàn trang, chặn mọi thao tác -->
            <Teleport to="body">
                <div v-if="phase === 'changing'" class="fixed inset-0 z-[3000] flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-sm" role="alertdialog" aria-modal="true" aria-live="polite">
                    <div class="w-full max-w-lg space-y-4 rounded-2xl bg-white p-5 text-sm text-slate-800 shadow-2xl ring-1 ring-slate-900/10">
                        <div class="flex items-start justify-between gap-2">
                            <p class="flex items-center gap-2 text-base font-bold text-blue-900"><Loader2 :size="18" class="shrink-0 animate-spin" />{{ stayOnPage ? `Đang đổi IP card ${info?.interface || 'mạng'}` : targetOrigin ? `Đang đổi IP sang ${targetOrigin.replace(/^https?:\/\//, '')}` : 'Đang chuyển sang IP động' }}</p>
                            <a v-if="targetOrigin" :href="`${targetOrigin}/settings?section=network`" class="shrink-0 rounded-lg border border-blue-300 bg-white px-2.5 py-1 text-xs font-bold text-blue-800 hover:bg-blue-50">Mở địa chỉ mới</a>
                        </div>
                        <div class="h-2 overflow-hidden rounded-full bg-blue-100" aria-hidden="true">
                            <div class="h-full rounded-full bg-blue-600 transition-all duration-1000" :style="{ width: progressPercent + '%' }" />
                        </div>
                        <ol class="space-y-1.5 text-xs">
                            <li v-for="step in steps" :key="step.label" class="flex items-center gap-2" :class="step.done ? 'text-emerald-700' : step.active ? 'font-bold text-blue-900' : 'text-slate-400'">
                                <Check v-if="step.done" :size="14" class="shrink-0" />
                                <Loader2 v-else-if="step.active" :size="14" class="shrink-0 animate-spin" />
                                <span v-else class="h-3.5 w-3.5 shrink-0 rounded-full border border-slate-300" />
                                {{ step.label }}
                            </li>
                        </ol>
                        <p class="text-xs text-slate-600">Đã chờ {{ elapsed }} giây. Việc này thường mất 30-60 giây, kết nối có thể ngắt trong lúc đó. Vui lòng không đóng trang: trang sẽ tự chuyển sang địa chỉ mới (cần đăng nhập lại vì địa chỉ khác). Nếu mất mạng, máy tự quay về IP cũ.</p>
                    </div>
                </div>
            </Teleport>
            <div v-if="phase === 'moved'" class="space-y-2 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
                <p v-if="targetOrigin" class="font-bold">Đã đổi IP. Máy chủ đang dùng {{ targetOrigin.replace(/^https?:\/\//, '') }}.</p>
                <p v-else class="font-bold">Máy chủ đã chuyển sang IP động.</p>
                <p v-if="targetOrigin">Nếu trình duyệt báo "không bảo mật", chọn Nâng cao → Tiếp tục. Cần đăng nhập lại ở địa chỉ mới.</p>
                <p v-else>IP mới do router cấp. Xem trong trang quản trị router (danh sách thiết bị) hoặc trên màn hình máy chủ, rồi mở lại phần mềm bằng địa chỉ đó.</p>
                <a v-if="targetOrigin" :href="`${targetOrigin}/settings?section=network`" class="inline-block rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-700">Mở địa chỉ mới</a>
            </div>
            <div v-if="phase === 'failed'" class="space-y-2 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
                <p class="font-bold">Không đổi được IP. Máy giữ nguyên cấu hình cũ.</p>
                <p>{{ resultMessage }}</p>
                <button type="button" class="rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-bold" @click="retry">Quét lại và thử IP khác</button>
            </div>
            <div v-if="phase === 'timeout'" class="space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <p class="font-bold">Chưa thấy máy chủ trả lời ở địa chỉ mới.</p>
                <p>Thử mở trực tiếp <a class="font-bold underline" :href="targetOrigin">{{ targetOrigin }}</a>. Nếu vẫn không vào được, máy đã tự quay về IP cũ ({{ info.current_ip }}): mở lại địa chỉ đó và xem kết quả ở mục này.</p>
            </div>

            <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="flex items-center gap-2 text-sm font-bold text-slate-900"><Network :size="16" /> IP máy chủ hiện tại: <span class="font-mono">{{ info.current_ip }}</span></h2>
                    <span class="rounded-full px-2.5 py-1 text-[11px] font-bold" :class="info.is_static ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'">{{ info.is_static ? 'IP tĩnh' : 'IP động (DHCP)' }}</span>
                </div>
                <div v-if="info.adapters && info.adapters.length > 1" class="space-y-1.5">
                    <p class="text-[11px] font-bold text-slate-500">Máy có {{ info.adapters.length }} card mạng, chọn card muốn xem / đổi IP:</p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <button v-for="adapter in info.adapters" :key="adapter.interface" type="button" :disabled="phase === 'changing'"
                            class="rounded-lg border px-3 py-2 text-left text-xs transition disabled:opacity-60"
                            :class="adapter.interface === info.interface ? 'border-blue-500 bg-blue-50 ring-1 ring-blue-300' : 'border-slate-200 bg-white hover:bg-slate-50'"
                            @click="chooseAdapter(adapter.interface)">
                            <span class="block font-bold text-slate-900">{{ adapter.interface }} <span class="font-mono font-semibold text-slate-600">{{ adapter.ip }}</span></span>
                            <span class="mt-0.5 flex flex-wrap gap-1.5 text-[10px] font-bold">
                                <span :class="adapter.is_static ? 'text-emerald-700' : 'text-amber-700'">{{ adapter.is_static ? 'IP tĩnh' : 'IP động' }}</span>
                                <span v-if="adapter.serves_web" class="text-blue-700">· đang phục vụ web (APP_URL)</span>
                            </span>
                        </button>
                    </div>
                    <p v-if="stayHint" class="rounded-md bg-slate-50 px-2.5 py-1.5 text-[11px] text-slate-600">{{ stayHint }}</p>
                </div>
                <dl class="grid gap-x-4 gap-y-1 text-xs text-slate-600 sm:grid-cols-2">
                    <div>Mạng: <strong class="font-mono text-slate-800">{{ info.network }}/{{ info.prefix }}</strong> (card {{ info.interface }})</div>
                    <div>Router (gateway): <strong class="font-mono text-slate-800">{{ info.gateway }}</strong></div>
                    <div class="sm:col-span-2">Có thể đặt IP trong khoảng: <strong class="font-mono text-slate-800">{{ info.range_first }}</strong> đến <strong class="font-mono text-slate-800">{{ info.range_last }}</strong></div>
                </dl>
                <p v-if="info.status && info.status.state !== 'running' && phase === 'idle'" class="rounded-md px-2.5 py-1.5 text-xs" :class="info.status.state === 'ok' ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-800'">
                    Lần đổi IP gần nhất ({{ new Date(info.status.time * 1000).toLocaleString('vi-VN') }}): {{ info.status.state === 'ok' ? 'thành công' : 'không thành công' }}. {{ info.status.state === 'ok' ? '' : info.status.message }}
                </p>
            </section>

            <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                <div class="flex items-center justify-between gap-2">
                    <h3 class="text-sm font-bold text-slate-900">Cách cấp IP cho máy chủ</h3>
                    <button v-if="mode === 'static'" type="button" class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-100" :disabled="phase === 'changing'" @click="scan"><RefreshCw :size="13" /> Quét lại</button>
                </div>
                <div class="grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1 text-xs font-bold" role="tablist" aria-label="Cách cấp IP">
                    <button type="button" role="tab" :aria-selected="mode === 'static'" class="rounded-lg px-3 py-2 transition" :class="mode === 'static' ? 'bg-white text-emerald-700 shadow-sm' : 'text-slate-500 hover:text-slate-800'" @click="setMode('static')">IP tĩnh (cố định)</button>
                    <button type="button" role="tab" :aria-selected="mode === 'dhcp'" class="rounded-lg px-3 py-2 transition" :class="mode === 'dhcp' ? 'bg-white text-emerald-700 shadow-sm' : 'text-slate-500 hover:text-slate-800'" @click="setMode('dhcp')">IP động (DHCP)</button>
                </div>

                <template v-if="mode === 'static'">

                <div ref="listBox" class="relative">
                    <div class="flex items-start gap-2">
                        <div class="relative min-w-0 flex-1">
                            <FloatingInput id="net-ip" v-model="newIp" label="IP mới (đủ 4 số hoặc chỉ số cuối)" :disabled="phase === 'changing'" autocomplete="off" inputmode="decimal"
                                :input-class="ipState === 'bad' ? '!border-red-500 !bg-red-50 pr-16 focus:!border-red-500' : ipState === 'ok' ? '!border-emerald-500 !bg-emerald-50 pr-16 focus:!border-emerald-500' : 'pr-16'"
                                @focus="showList = true" @keydown.esc="showList = false" />
                            <button type="button" class="absolute right-1.5 top-1.5 flex h-7 w-7 items-center justify-center rounded-md text-slate-500 hover:bg-slate-100" title="Xem IP có thể dùng" aria-label="Xem IP có thể dùng" @click="showList = !showList"><ChevronDown :size="16" class="transition" :class="showList ? 'rotate-180' : ''" /></button>
                            <p v-if="ipState === 'bad'" class="mt-1 flex items-start gap-1 text-xs font-semibold text-red-600"><span aria-hidden="true">✕</span>{{ problem }}</p>
                            <p v-else-if="ipState === 'ok'" class="mt-1 flex items-center gap-1 text-xs font-semibold text-emerald-600"><Check :size="13" />IP hợp lệ, có thể sử dụng ({{ fullIp }})</p>
                            <p v-else-if="ipState === 'same'" class="mt-1 text-xs text-slate-500">Đây là IP hiện tại của máy chủ.</p>
                        </div>
                        <button type="button" class="inline-flex h-[42px] shrink-0 items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-50 px-3 text-xs font-bold text-emerald-800 hover:bg-emerald-100 disabled:opacity-50" :disabled="phase === 'changing'" title="Tự cấp một IP đang trống" @click="randomIp"><Dices :size="15" /> Ngẫu nhiên</button>
                    </div>

                    <div v-if="showList" class="absolute left-0 right-0 z-20 mt-1 max-h-60 overflow-y-auto rounded-xl border border-slate-200 bg-white p-2 shadow-xl">
                        <p class="mb-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 px-1 text-[11px] font-semibold text-slate-500">
                            <span class="flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-emerald-500" /> Dùng được</span>
                            <span class="flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-red-500" /> Đang có thiết bị dùng</span>
                            <span class="flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-slate-400" /> Không dùng được</span>
                        </p>
                        <div v-if="filteredIps.length" class="grid grid-cols-1 gap-1 sm:grid-cols-2">
                            <button v-for="item in filteredIps" :key="item.ip" type="button" :disabled="item.status !== 'free'"
                                class="flex items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left text-[11px] transition"
                                :class="{ 'bg-emerald-50 text-emerald-800 hover:bg-emerald-100': item.status === 'free', 'cursor-not-allowed bg-red-50 text-red-700': item.status === 'used', 'cursor-not-allowed bg-slate-100 text-slate-500': item.status === 'reserved' || item.status === 'current' }"
                                @mousedown.prevent @click="useIp(item)">
                                <span class="font-mono font-bold">{{ item.ip }}</span>
                                <span class="truncate text-[10px] font-semibold">{{ item.note }}</span>
                            </button>
                        </div>
                        <p v-else class="px-1 py-2 text-[11px] text-slate-500">Không có IP nào khớp với "{{ newIp }}".</p>
                    </div>
                </div>

                <p class="text-[11px] leading-relaxed text-slate-500">Máy đang tắt sẽ không hiện ở trên. Nên chọn IP ngoài dải DHCP của router để không bị cấp trùng.</p>

                <button type="button" class="inline-flex w-full items-center justify-between gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2.5 text-sm font-bold text-blue-800 transition hover:bg-blue-100" :aria-expanded="showAdvanced" @click="showAdvanced = !showAdvanced">
                    <span class="flex items-center gap-2"><Settings2 :size="16" /> Tùy chọn nâng cao <span class="text-xs font-semibold text-blue-700/70">(gateway, DNS)</span></span>
                    <ChevronDown :size="16" class="transition" :class="showAdvanced ? 'rotate-180' : ''" />
                </button>
                <div v-if="showAdvanced" class="grid gap-3 sm:grid-cols-2">
                    <FloatingInput id="net-gateway" v-model="gateway" :label="`Gateway (để trống = ${info.gateway})`" />
                    <FloatingInput id="net-dns" v-model="dns" label="DNS, cách nhau bằng dấu phẩy (để trống = mặc định)" />
                </div>
                </template>

                <template v-else>
                    <div class="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs leading-relaxed text-slate-700">
                        <p>Máy chủ nhận IP tự động từ router, không cần chọn IP và không lo trùng.</p>
                        <p class="text-amber-800">Lưu ý: IP có thể đổi khi router hoặc máy chủ khởi động lại; điện thoại và máy tính tiền sẽ phải mở lại bằng địa chỉ mới. Nên đặt <strong>DHCP reservation</strong> (gán IP theo địa chỉ MAC) cho máy chủ trên router để IP luôn giữ nguyên.</p>
                    </div>
                    <p v-if="!info.is_static" class="rounded-lg bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-800">Máy chủ đang dùng IP động ({{ info.current_ip }}).</p>
                </template>
            </section>

            <!-- Tự bật khi có điện trở lại: do BIOS/UEFI quyết định, phần mềm không bật hộ được -->
            <details class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs leading-relaxed text-slate-700">
                <summary class="cursor-pointer text-sm font-bold text-slate-800">Máy chủ tự bật khi có điện trở lại</summary>
                <div class="mt-2 space-y-2">
                    <p>Việc tự bật nguồn khi điện về do <strong>BIOS/UEFI của máy chủ</strong> quyết định; phần mềm không bật nguồn thay máy được. Cài một lần:</p>
                    <ol class="list-decimal space-y-1 pl-5">
                        <li>Khởi động lại máy chủ, bấm phím vào BIOS khi vừa lên hình (thường là <strong>Del</strong> hoặc <strong>F2</strong>, tùy hãng).</li>
                        <li>Tìm mục <strong>Restore on AC Power Loss</strong>, <strong>AC Power Recovery</strong> hoặc <strong>After Power Failure</strong> (thường trong Power Management hoặc Advanced).</li>
                        <li>Chọn <strong>Power On</strong> (không chọn Power Off hay Last State), rồi lưu và thoát (thường phím F10).</li>
                    </ol>
                    <p>Sau khi máy bật, trợ giúp QLBH và các tác vụ nền đã cài sẽ tự chạy cùng hệ điều hành, không cần ai đăng nhập. Nên gắn thêm bộ lưu điện (UPS) để máy chủ không bị tắt đột ngột làm hỏng dữ liệu.</p>
                </div>
            </details>

            <!-- Nút thao tác cố định ở chân khung, không trôi theo nội dung -->
            <div class="sticky -bottom-3 z-10 -mx-3 -mb-3 flex items-center justify-between gap-3 border-t border-slate-200 bg-white px-3 py-3 sm:-bottom-4 sm:-mx-4 sm:-mb-4 sm:px-4">
                <p class="min-w-0 truncate text-xs text-slate-500">{{ mode === 'static' ? (ipState === 'ok' ? `Sẽ đổi sang ${fullIp}` : 'Nhập hoặc chọn IP mới để đổi') : 'Nhận IP tự động từ router' }}</p>
                <button v-if="mode === 'static'" type="button" class="shrink-0 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-700 disabled:opacity-50" :disabled="!canSubmit" @click="submit">Đổi IP cố định</button>
                <button v-else type="button" class="shrink-0 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-700 disabled:opacity-50" :disabled="phase !== 'idle' || !info.is_static" @click="submitDhcp">{{ info.is_static ? 'Chuyển sang IP động' : 'Đang dùng IP động' }}</button>
            </div>
        </template>
    </div>
</template>
