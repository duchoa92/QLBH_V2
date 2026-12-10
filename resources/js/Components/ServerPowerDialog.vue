<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { DatabaseBackup, Power, RotateCw, CheckCircle2, AlertTriangle } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import BaseModal from '@/Components/UI/BaseModal.vue'
import FloatingInput from '@/Components/UI/FloatingInput.vue'

// Hộp xác nhận khởi động lại / tắt máy chủ, mở từ hai nút ở cuối menu trái (Sidebar).
// Cần nhập lại mật khẩu; máy chủ chạy Ubuntu hoặc Windows đều dùng chung route settings.network.power.
// Nếu còn thay đổi dữ liệu chưa sao lưu, mục "Sao lưu trước khi tắt máy" được tích sẵn: sao lưu xong thành công mới gửi lệnh tắt.
const props = defineProps({ action: { type: String, required: true } }) // restart | shutdown
const emit = defineEmits(['close'])

const restart = computed(() => props.action === 'restart')
const serverOs = computed(() => usePage().props.serverOs)
const password = ref('')
const error = ref('')
const sending = ref(false)
const phase = ref('idle') // idle | backing_up | restarting | shutdown
let timer = null
let progressTimer = null

// Trạng thái sao lưu
const backupStatus = ref({ loaded: false, pending: false, canBackup: false, lastRun: null })
const backupFirst = ref(false)
const backupProgress = ref({ percent: 0, message: 'Đang chuẩn bị sao lưu...' })
const backupError = ref('')

const actionLabel = computed(() => (restart.value ? 'khởi động lại' : 'tắt máy'))

const createOperationId = () => {
    if (window.crypto?.randomUUID) return window.crypto.randomUUID()
    // Trình duyệt mở qua IP LAN bằng HTTP không có randomUUID: tự sinh UUID v4 để qua kiểm tra của máy chủ.
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = Math.floor(Math.random() * 16)
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
    })
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('settings.network.power.backupStatus'), { params: { _: Date.now() } })
        backupStatus.value = { loaded: true, pending: Boolean(data.pending), canBackup: Boolean(data.can_backup), lastRun: data.last_run || null }
        // Có thay đổi chưa sao lưu và có quyền sao lưu: tích sẵn.
        backupFirst.value = backupStatus.value.pending && backupStatus.value.canBackup
    } catch {
        backupStatus.value = { loaded: true, pending: false, canBackup: false, lastRun: null }
    }
})

const sendPower = async (extra = {}) => {
    await window.axios.post(route('settings.network.power'), { action: props.action, password: password.value, ...extra })
}

const pollBackupProgress = (operation) => {
    clearInterval(progressTimer)
    progressTimer = window.setInterval(async () => {
        try {
            const { data } = await window.axios.get(route('backups.progress', { operation }), { params: { _: Date.now() } })
            backupProgress.value = { percent: Number(data.percent || 0), message: data.message || backupProgress.value.message }
        } catch { /* chưa có tệp tiến trình hoặc mất kết nối thoáng qua: thử lại ở nhịp sau */ }
    }, 1200)
}

const runBackupFirst = async () => {
    phase.value = 'backing_up'
    backupError.value = ''
    backupProgress.value = { percent: 1, message: 'Bắt đầu tạo bản sao lưu.' }
    const operation = createOperationId()
    pollBackupProgress(operation)
    try {
        // Yêu cầu chạy đến khi sao lưu xong (kể cả đồng bộ đám mây) rồi mới trả về.
        const { data } = await window.axios.post(route('backups.store'), { operation_id: operation }, { headers: { Accept: 'application/json' }, timeout: 0 })
        clearInterval(progressTimer)
        backupProgress.value = { percent: 100, message: data?.message || 'Đã sao lưu xong.' }
        if (data?.partial) toast.warning(data.message)
        return true
    } catch (e) {
        clearInterval(progressTimer)
        backupError.value = e.response?.data?.message || 'Sao lưu chưa hoàn tất.'
        phase.value = 'idle'
        toast.error(backupError.value)
        return false
    }
}

const submit = async () => {
    error.value = ''
    backupError.value = ''
    if (!password.value) { error.value = 'Nhập mật khẩu của bạn để xác nhận.'; return }
    sending.value = true
    try {
        if (backupFirst.value && backupStatus.value.canBackup) {
            // Kiểm tra mật khẩu trước để không sao lưu xong mới báo sai mật khẩu.
            try {
                await sendPower({ check_only: true })
            } catch (e) {
                error.value = e.response?.data?.errors?.password?.[0] || e.response?.data?.message || 'Không gửi được yêu cầu.'
                toast.error(error.value)
                return
            }
            // Chỉ tắt máy khi sao lưu thành công; lỗi thì dừng lại để người dùng xử lý.
            if (!(await runBackupFirst())) return
        }
        try {
            await sendPower()
        } catch (e) {
            error.value = e.response?.data?.errors?.password?.[0] || e.response?.data?.message || 'Không gửi được yêu cầu.'
            phase.value = 'idle'
            toast.error(error.value)
            return
        }
    } finally {
        sending.value = false
    }
    password.value = ''
    if (restart.value) { phase.value = 'restarting'; toast.info('Đang khởi động lại máy chủ...'); watchRestart() }
    else { phase.value = 'shutdown'; toast.info('Máy chủ đang tắt. Muốn bật lại, bấm nút nguồn trên máy chủ.') }
}

const watchRestart = () => {
    const startedAt = Date.now()
    let wentDown = false
    clearInterval(timer)
    timer = window.setInterval(async () => {
        if (Date.now() - startedAt > 8 * 60 * 1000) { clearInterval(timer); phase.value = 'idle'; toast.warning('Chưa thấy máy chủ chạy lại. Kiểm tra máy chủ.'); return }
        try {
            await fetch(`${window.location.origin}/login`, { cache: 'no-store', signal: AbortSignal.timeout(3000) })
            // Phải thấy máy chủ ngừng trả lời rồi mới chờ nó chạy lại (tránh tải lại quá sớm khi chưa kịp tắt).
            if (wentDown || Date.now() - startedAt > 60 * 1000) { clearInterval(timer); toast.success('Máy chủ đã chạy lại.'); window.setTimeout(() => window.location.reload(), 800) }
        } catch { wentDown = true }
    }, 3000)
}
onBeforeUnmount(() => { clearInterval(timer); clearInterval(progressTimer) })

// Đang sao lưu thì không cho đóng hộp (tránh tắt máy giữa chừng khi người dùng tưởng đã hủy).
const close = () => { if (phase.value !== 'backing_up') emit('close') }
</script>

<template>
    <BaseModal :title="restart ? 'Khởi động lại máy chủ' : 'Tắt máy chủ'" size="sm" body-class="space-y-3 p-4" @close="close">
        <div v-if="phase === 'backing_up'" class="space-y-2.5">
            <div class="flex items-center gap-2 text-sm font-bold text-slate-800"><DatabaseBackup :size="16" class="text-emerald-600" /> Đang sao lưu trước khi {{ actionLabel }}</div>
            <div class="h-2.5 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="Math.round(backupProgress.percent)" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full rounded-full bg-emerald-500 transition-[width] duration-300" :style="{ width: `${Math.max(3, backupProgress.percent)}%` }"></div>
            </div>
            <p class="text-xs text-slate-600">{{ Math.round(backupProgress.percent) }}% · {{ backupProgress.message }}</p>
            <p class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">Vui lòng không đóng trang. Máy chủ chỉ {{ actionLabel }} sau khi sao lưu thành công.</p>
        </div>
        <p v-else-if="phase === 'restarting'" class="rounded-md bg-blue-50 px-3 py-2 text-xs text-blue-900">Đang khởi động lại... trang sẽ tự tải lại khi máy chủ sẵn sàng.</p>
        <p v-else-if="phase === 'shutdown'" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">Máy chủ đang tắt. Muốn bật lại, bấm nút nguồn trên máy chủ.</p>
        <template v-else>
            <p class="text-xs leading-relaxed text-slate-600">
                <template v-if="restart">Máy chủ ({{ serverOs === 'windows' ? 'Windows' : 'Ubuntu/Linux' }}) sẽ khởi động lại: phần mềm tạm ngừng khoảng 1-3 phút, trang tự tải lại khi sẵn sàng.</template>
                <template v-else>Máy chủ ({{ serverOs === 'windows' ? 'Windows' : 'Ubuntu/Linux' }}) sẽ <strong>TẮT HẲN</strong>: phần mềm ngừng hoạt động cho đến khi có người bấm nút nguồn trên máy chủ.</template>
            </p>

            <!-- Sao lưu trước khi tắt: chỉ hiện khi có quyền sao lưu -->
            <label
                v-if="backupStatus.loaded && backupStatus.canBackup"
                class="flex cursor-pointer select-none items-start gap-2.5 rounded-lg border p-3 transition-colors"
                :class="backupFirst ? 'border-emerald-300 bg-emerald-50/60' : 'border-slate-200 bg-slate-50'"
            >
                <input v-model="backupFirst" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500" :disabled="sending">
                <span class="min-w-0 text-xs">
                    <span class="flex items-center gap-1.5 font-bold text-slate-800"><DatabaseBackup :size="14" class="text-emerald-600" /> Sao lưu trước khi {{ actionLabel }}</span>
                    <span v-if="backupStatus.pending" class="mt-0.5 flex items-start gap-1 text-amber-700"><AlertTriangle :size="12" class="mt-0.5 shrink-0" /> Có thay đổi dữ liệu chưa được sao lưu.</span>
                    <span v-else class="mt-0.5 flex items-start gap-1 text-emerald-700"><CheckCircle2 :size="12" class="mt-0.5 shrink-0" /> Chưa có thay đổi mới kể từ lần sao lưu gần nhất{{ backupStatus.lastRun ? ` (${backupStatus.lastRun})` : '' }}.</span>
                </span>
            </label>
            <p v-if="backupError" class="rounded-md bg-red-50 px-3 py-2 text-xs font-medium text-red-700">{{ backupError }} Máy chủ chưa {{ actionLabel }}; bạn có thể thử lại hoặc bỏ tích sao lưu để {{ actionLabel }} ngay.</p>

            <FloatingInput id="power-password" v-model="password" secret label="Mật khẩu của bạn (để xác nhận)" :error="error" @keyup.enter="submit" />
        </template>
        <template #footer>
            <div v-if="phase === 'idle'" class="flex justify-end gap-2">
                <button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50" @click="close">Hủy</button>
                <button
                    type="button"
                    :disabled="sending"
                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-bold text-white disabled:opacity-60"
                    :class="restart ? 'bg-slate-800 hover:bg-slate-900' : 'bg-red-600 hover:bg-red-700'"
                    @click="submit"
                >
                    <component :is="restart ? RotateCw : Power" :size="14" />
                    {{ sending ? 'Đang gửi...' : (backupFirst && backupStatus.canBackup ? (restart ? 'Sao lưu & khởi động lại' : 'Sao lưu & tắt máy') : (restart ? 'Khởi động lại' : 'Tắt máy')) }}
                </button>
            </div>
        </template>
    </BaseModal>
</template>
