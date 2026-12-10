<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { AlertTriangle, CheckCircle2, DatabaseBackup, Minus, Clock } from 'lucide-vue-next'
import { liveBackupState, pollBackupState } from '@/Services/backupState'

// Thanh thông báo nổi ở cuối màn hình khi lịch sao lưu tự động bị lỡ (hệ thống tắt/chưa hoạt động đúng giờ hẹn):
//  1. Hỏi có chạy bù không; không ai xác nhận thì tự chạy sau vài giây đếm ngược (có thể dừng đếm ngược / bỏ qua lịch).
//  2. Khi chạy hiện tiến trình nổi; thu nhỏ thành biểu tượng ở góc; có thể hủy.
// Máy chủ chỉ cho một nơi chạy bù tại một thời điểm (khóa), tab/người khác nhận 409 và tự ẩn.
const phase = ref('idle') // idle | prompt | running | done | failed | cancelled
const minimized = ref(false)
const countdown = ref(0)
const countdownTotal = ref(30)
const countdownActive = ref(false)
const percent = ref(0)
const message = ref('')
const operation = ref(null)
const cancelling = ref(false)
const partial = ref(false)
let countdownTimer = null
let progressTimer = null
let hideTimer = null

const STOPPED_KEY = 'qlbh.backupCatchUp.stoppedSlot'
const readStopped = () => { try { return window.sessionStorage.getItem(STOPPED_KEY) } catch { return null } }
const writeStopped = (slot) => { try { window.sessionStorage.setItem(STOPPED_KEY, slot) } catch { /* bỏ qua */ } }

const missed = computed(() => liveBackupState.schedule?.missed || null)
const visible = computed(() => phase.value !== 'idle')
const ringOffset = computed(() => 125.66 * (1 - Math.min(100, Math.max(0, percent.value)) / 100))

const createOperationId = () => {
    if (window.crypto?.randomUUID) return window.crypto.randomUUID()
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = Math.floor(Math.random() * 16)
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
    })
}

const clearTimers = () => { clearInterval(countdownTimer); clearInterval(progressTimer); clearTimeout(hideTimer); countdownTimer = progressTimer = hideTimer = null }
const reset = () => { clearTimers(); phase.value = 'idle'; minimized.value = false; countdownActive.value = false; cancelling.value = false; partial.value = false }

const startCountdown = () => {
    clearInterval(countdownTimer)
    countdownActive.value = true
    countdown.value = countdownTotal.value
    countdownTimer = setInterval(() => {
        countdown.value -= 1
        if (countdown.value <= 0) { clearInterval(countdownTimer); countdownActive.value = false; run() }
    }, 1000)
}

const stopCountdown = () => {
    clearInterval(countdownTimer)
    countdownActive.value = false
    if (missed.value?.slot) writeStopped(missed.value.slot)
}

const openPrompt = (info) => {
    clearTimers()
    countdownTotal.value = Number(info.auto_run_seconds) > 0 ? Number(info.auto_run_seconds) : 30
    phase.value = 'prompt'
    minimized.value = false
    if (readStopped() === info.slot) { countdownActive.value = false; minimized.value = true } else startCountdown()
}

watch(missed, (info) => {
    if (phase.value === 'running') return
    if (!info) { if (phase.value === 'prompt') reset(); return }
    if (phase.value === 'prompt') return
    if (['done', 'cancelled', 'failed'].includes(phase.value)) return
    openPrompt(info)
}, { immediate: true })

const pollProgress = () => {
    clearInterval(progressTimer)
    progressTimer = setInterval(async () => {
        try {
            const { data } = await window.axios.get(route('backups.progress', { operation: operation.value }), { params: { _: Date.now() } })
            percent.value = Number(data.percent || 0)
            if (data.message) message.value = data.message
        } catch { /* chưa có tệp tiến trình hoặc mất kết nối thoáng qua */ }
    }, 1000)
}

const run = async () => {
    clearInterval(countdownTimer)
    countdownActive.value = false
    phase.value = 'running'
    cancelling.value = false
    partial.value = false
    percent.value = 1
    message.value = 'Bắt đầu tạo bản sao lưu bù.'
    operation.value = createOperationId()
    pollProgress()
    try {
        const { data } = await window.axios.post(route('backups.store'), { operation_id: operation.value, catch_up: true }, { headers: { Accept: 'application/json' }, timeout: 0 })
        clearInterval(progressTimer)
        if (data?.skipped) { reset(); return }
        if (data?.cancelled) {
            phase.value = 'cancelled'
            message.value = data.message
            minimized.value = false
        } else {
            phase.value = 'done'
            percent.value = 100
            partial.value = Boolean(data?.partial)
            message.value = data?.message || 'Đã sao lưu xong.'
            hideTimer = setTimeout(reset, 9000)
        }
    } catch (e) {
        clearInterval(progressTimer)
        if (e.response?.status === 409) { reset(); return } // nơi khác đang chạy bù
        phase.value = 'failed'
        message.value = e.response?.data?.message || 'Sao lưu chưa hoàn tất.'
        minimized.value = false
    } finally {
        pollBackupState()
    }
}

const cancel = async () => {
    if (cancelling.value || !operation.value) return
    cancelling.value = true
    message.value = 'Đang hủy sao lưu...'
    try { await window.axios.post(route('backups.progress.cancel', { operation: operation.value })) } catch { cancelling.value = false }
}

const dismissSchedule = async () => {
    try { await window.axios.post(route('backups.missed.dismiss')) } catch { /* bỏ qua */ }
    reset()
    pollBackupState()
}

// Đóng thông báo kết quả (không bỏ lịch bị lỡ): nếu còn lỡ thì không hiện lại ngay mà chờ lần tải trang sau.
const closeResult = () => { if (missed.value?.slot) writeStopped(missed.value.slot); reset() }

onBeforeUnmount(clearTimers)
</script>

<template>
    <!-- Thu nhỏ: biểu tượng ở góc dưới bên trái, vòng tiến độ khi đang chạy -->
    <button
        v-if="visible && minimized"
        type="button"
        class="fixed bottom-4 left-4 z-[10010] flex h-12 w-12 items-center justify-center rounded-full border border-slate-200 bg-white text-emerald-600 shadow-xl transition hover:scale-105"
        :class="phase === 'prompt' && 'ring-2 ring-amber-400'"
        :title="phase === 'running' ? `Đang sao lưu ${Math.round(percent)}%` : 'Lịch sao lưu bị lỡ'"
        aria-label="Mở lại thông báo sao lưu"
        @click="minimized = false"
    >
        <svg v-if="phase === 'running'" class="absolute inset-0 h-12 w-12 -rotate-90" viewBox="0 0 48 48" aria-hidden="true">
            <circle cx="24" cy="24" r="20" fill="none" stroke="#e2e8f0" stroke-width="3" />
            <circle cx="24" cy="24" r="20" fill="none" stroke="#10b981" stroke-width="3" stroke-linecap="round" stroke-dasharray="125.66" :stroke-dashoffset="ringOffset" />
        </svg>
        <CheckCircle2 v-if="phase === 'done'" :size="20" />
        <AlertTriangle v-else-if="phase === 'failed'" :size="20" class="text-red-500" />
        <DatabaseBackup v-else :size="20" :class="phase === 'prompt' && 'text-amber-600'" />
        <span v-if="phase === 'running'" class="absolute -bottom-1 -right-1 rounded-full bg-emerald-600 px-1 text-[9px] font-bold leading-4 text-white">{{ Math.round(percent) }}%</span>
    </button>

    <!-- Thanh thông báo nổi bên dưới giao diện -->
    <div v-else-if="visible" class="fixed bottom-4 left-1/2 z-[10010] w-[min(94vw,30rem)] -translate-x-1/2 rounded-2xl border border-slate-200 bg-white p-3.5 shadow-2xl" role="status" aria-live="polite">
        <div class="flex items-start gap-3">
            <div class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl"
                :class="phase === 'failed' ? 'bg-red-50 text-red-600' : phase === 'prompt' ? 'bg-amber-50 text-amber-600' : 'bg-emerald-50 text-emerald-600'">
                <AlertTriangle v-if="phase === 'failed' || phase === 'cancelled'" :size="18" />
                <CheckCircle2 v-else-if="phase === 'done'" :size="18" />
                <Clock v-else-if="phase === 'prompt'" :size="18" />
                <DatabaseBackup v-else :size="18" class="animate-pulse" />
            </div>
            <div class="min-w-0 flex-1">
                <div class="flex items-start justify-between gap-2">
                    <p class="text-sm font-bold text-slate-800">
                        <template v-if="phase === 'prompt'">Lịch sao lưu bị lỡ</template>
                        <template v-else-if="phase === 'running'">{{ cancelling ? 'Đang hủy sao lưu...' : 'Đang sao lưu bù' }}</template>
                        <template v-else-if="phase === 'done'">{{ partial ? 'Sao lưu hoàn tất một phần' : 'Đã sao lưu xong' }}</template>
                        <template v-else-if="phase === 'cancelled'">Đã hủy sao lưu</template>
                        <template v-else>Sao lưu chưa hoàn tất</template>
                    </p>
                    <button type="button" class="-mr-1 -mt-1 shrink-0 rounded-md p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" title="Thu nhỏ" aria-label="Thu nhỏ" @click="minimized = true"><Minus :size="16" /></button>
                </div>

                <template v-if="phase === 'prompt'">
                    <p class="mt-1 text-xs leading-relaxed text-slate-600">
                        Lịch sao lưu lúc <strong class="text-slate-800">{{ missed?.scheduled_at }}</strong> chưa chạy vì hệ thống đã tắt hoặc chưa hoạt động. Sao lưu bù ngay bây giờ?
                    </p>
                    <div v-if="countdownActive" class="mt-2">
                        <div class="h-1 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-amber-500 transition-[width] duration-1000 ease-linear" :style="{ width: `${(countdown / countdownTotal) * 100}%` }"></div></div>
                        <p class="mt-1 text-[11px] text-amber-700">Không xác nhận thì sẽ tự chạy sau {{ countdown }} giây.</p>
                    </div>
                    <div class="mt-2.5 flex flex-wrap items-center gap-2">
                        <button type="button" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700" @click="run">Chạy ngay</button>
                        <button v-if="countdownActive" type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50" @click="stopCountdown">Dừng đếm ngược</button>
                        <button type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-500 hover:bg-slate-50" @click="dismissSchedule">Bỏ qua lịch này</button>
                    </div>
                </template>

                <template v-else-if="phase === 'running'">
                    <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="Math.round(percent)" aria-valuemin="0" aria-valuemax="100">
                        <div class="h-full rounded-full bg-emerald-500 transition-[width] duration-300" :style="{ width: `${Math.max(3, percent)}%` }"></div>
                    </div>
                    <p class="mt-1.5 break-words text-xs text-slate-600"><span class="font-semibold tabular-nums text-emerald-700">{{ Math.round(percent) }}%</span> · {{ message }}</p>
                    <div class="mt-2.5">
                        <button type="button" class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-600 hover:bg-rose-600 hover:text-white disabled:opacity-50" :disabled="cancelling" @click="cancel">{{ cancelling ? 'Đang hủy...' : 'Hủy sao lưu' }}</button>
                    </div>
                </template>

                <template v-else>
                    <p class="mt-1 break-words text-xs text-slate-600">{{ message }}</p>
                    <div class="mt-2.5 flex flex-wrap items-center gap-2">
                        <button v-if="phase === 'failed' || phase === 'cancelled'" type="button" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700" @click="run">{{ phase === 'failed' ? 'Thử lại' : 'Chạy lại' }}</button>
                        <button type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50" @click="closeResult">Đóng</button>
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>
