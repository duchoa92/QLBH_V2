<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { AlertTriangle, CheckCircle2, ChevronDown, Copy, Info, Loader2, MinusCircle, Play, RefreshCw, XCircle } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'

// Nút "Kiểm tra" nằm trong block camera. Bấm là chạy thử từng chặng ở máy chủ và mở modal riêng
// hiện chặng nào ổn, cần chú ý hoặc lỗi (kèm cách sửa).
// Phép kiểm tra dùng cài đặt ĐÃ LƯU, nên nút bị khóa khi camera đang sửa dở hoặc chưa lưu.
const props = defineProps({
    cameraId: { type: String, required: true },
    cameraName: { type: String, default: '' },
    dirty: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    disabledReason: { type: String, default: '' },
})
const emit = defineEmits(['tested'])

const open = ref(false)
const running = ref(false)
const result = ref(null)
const failure = ref('')
const copied = ref(false)
const seconds = ref(0)
const openGroups = ref({})
let ticker = null
let copiedTimer = null

// Modal kiểm tra đang mở: Esc chỉ đóng modal này, không đóng luôn hộp cài đặt phía sau.
const onKeydown = (event) => {
    if (event.key !== 'Escape') return
    event.stopImmediatePropagation()
    closeModal()
}
watch(open, (value) => {
    if (value) window.addEventListener('keydown', onKeydown, true)
    else window.removeEventListener('keydown', onKeydown, true)
})
onBeforeUnmount(() => {
    clearInterval(ticker); clearTimeout(copiedTimer)
    window.removeEventListener('keydown', onKeydown, true)
})

const STATUS = {
    ok: { icon: CheckCircle2, text: 'text-emerald-700', dot: 'text-emerald-600', label: 'Ổn' },
    warn: { icon: AlertTriangle, text: 'text-amber-700', dot: 'text-amber-600', label: 'Chú ý' },
    fail: { icon: XCircle, text: 'text-rose-700', dot: 'text-rose-600', label: 'Lỗi' },
    info: { icon: Info, text: 'text-sky-700', dot: 'text-sky-600', label: 'Thông tin' },
    skip: { icon: MinusCircle, text: 'text-slate-400', dot: 'text-slate-400', label: 'Bỏ qua' },
}
const BANNER = {
    ok: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    warn: 'border-amber-200 bg-amber-50 text-amber-900',
    fail: 'border-rose-200 bg-rose-50 text-rose-800',
}

// Gộp các bước theo chặng (giữ thứ tự); mỗi chặng lấy trạng thái xấu nhất để tô màu tiêu đề.
const groups = computed(() => {
    const list = []
    for (const step of result.value?.steps || []) {
        let group = list.find(item => item.key === step.group)
        if (!group) { group = { key: step.group, label: step.group_label, steps: [] }; list.push(group) }
        group.steps.push(step)
    }
    const rank = { fail: 3, warn: 2, info: 1, ok: 0, skip: -1 }
    for (const group of list) group.status = group.steps.reduce((worst, step) => (rank[step.status] > rank[worst] ? step.status : worst), 'skip')
    return list
})
const isOpen = group => openGroups.value[group.key] ?? (group.status === 'fail' || group.status === 'warn')
const toggle = group => { openGroups.value = { ...openGroups.value, [group.key]: !isOpen(group) } }

const run = async () => {
    if (running.value) return
    running.value = true; failure.value = ''; seconds.value = 0; openGroups.value = {}; result.value = null
    clearInterval(ticker); ticker = setInterval(() => { seconds.value += 1 }, 1000)
    try {
        const { data } = await window.axios.post(route('settings.door-camera.test'), { camera: props.cameraId }, { timeout: 100000 })
        result.value = data
        emit('tested', { status: data.status, summary: data.summary, at: data.tested_at || new Date().toISOString() })
    } catch (error) {
        result.value = null
        const code = error?.response?.status
        failure.value = code === 429 ? 'Bạn bấm kiểm tra quá nhanh. Chờ khoảng 1 phút rồi thử lại.'
            : code === 403 ? 'Tài khoản này không có quyền kiểm tra camera (cần quyền sửa Cài đặt).'
                : code === 419 ? 'Phiên đăng nhập đã hết hạn. Tải lại trang rồi thử lại.'
                    : error?.code === 'ECONNABORTED' ? 'Máy chủ không trả lời sau 100 giây. Kiểm tra máy chủ QLBH (QLBH Manager) rồi thử lại.'
                        : (error?.response?.data?.message || 'Không chạy được phép kiểm tra. Kiểm tra kết nối tới máy chủ QLBH.')
        emit('tested', { status: 'fail', summary: failure.value, at: new Date().toISOString() })
    } finally {
        running.value = false
        clearInterval(ticker)
    }
}

const start = () => {
    if (props.disabled || props.dirty) return
    open.value = true
    run()
}
// Đóng modal không hủy phép kiểm tra đang chạy: kết quả vẫn được ghi lại để lần mở sau thấy ngay.
function closeModal() { open.value = false }

const reportText = () => {
    const r = result.value
    if (!r) return ''
    const lines = [`Kiểm tra camera ${props.cameraName || r.camera} - ${new Date(r.tested_at).toLocaleString('vi-VN')}`, `Kết quả: ${r.summary}`, '']
    for (const group of groups.value) {
        lines.push(`[${group.label}]`)
        for (const step of group.steps) {
            lines.push(`  ${STATUS[step.status].label.toUpperCase()}  ${step.label}: ${step.message}`)
            if (step.hint) lines.push(`      -> ${step.hint}`)
        }
    }
    return lines.join('\n')
}
const copyReport = async () => {
    const text = reportText()
    try { await navigator.clipboard.writeText(text) } catch { const area = document.createElement('textarea'); area.value = text; document.body.appendChild(area); area.select(); document.execCommand('copy'); area.remove() }
    copied.value = true; clearTimeout(copiedTimer); copiedTimer = setTimeout(() => { copied.value = false }, 2000)
}
</script>

<template>
    <button
        type="button"
        :disabled="running || disabled || dirty"
        :title="dirty ? 'Lưu camera trước khi kiểm tra, vì phép kiểm tra dùng cài đặt đã lưu' : disabledReason"
        class="inline-flex items-center gap-1.5 rounded-md bg-indigo-600 px-2.5 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50"
        @click="start"
    >
        <Loader2 v-if="running" :size="13" class="animate-spin" />
        <Play v-else :size="12" />
        {{ running ? `Đang kiểm tra ${seconds}s` : 'Kiểm tra' }}
    </button>

    <BaseModal
        v-if="open"
        :title="`Kết quả kiểm tra · ${cameraName || cameraId}`"
        size="lg"
        layer-class="z-[1100]"
        body-class="space-y-3 bg-slate-50/60 p-4"
        @close="closeModal"
    >
        <p class="text-[11px] text-slate-500">Thử từng chặng: cài đặt → dịch vụ AI → kết nối camera → hình ảnh → nhận diện → xem trực tiếp.</p>

        <div v-if="running" class="flex items-start gap-2 rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900" role="status">
            <Loader2 :size="15" class="mt-px shrink-0 animate-spin" />
            <div>
                <p class="font-semibold">Đang kiểm tra ... {{ seconds }}s</p>
                <p class="mt-0.5 text-indigo-800/90">Có thể mất tới 30 giây nếu camera không phản hồi. Muốn thử nhận diện: đứng chính diện trước camera ngay bây giờ.</p>
            </div>
        </div>

        <div v-if="failure" class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700" role="alert">{{ failure }}</div>

        <template v-if="result && !running">
            <div class="rounded-lg border p-3 text-xs font-semibold leading-relaxed" :class="BANNER[result.status]" role="status">
                <span class="inline-flex items-start gap-1.5">
                    <component :is="STATUS[result.status].icon" :size="15" class="mt-px shrink-0" />
                    <span>{{ result.summary }}</span>
                </span>
            </div>

            <div class="grid gap-3" :class="result.preview ? 'md:grid-cols-[1fr_240px]' : ''">
                <div class="space-y-1.5">
                    <div v-for="group in groups" :key="group.key" class="overflow-hidden rounded-lg border border-slate-200 bg-white">
                        <button type="button" class="flex w-full items-center gap-2 bg-slate-50 px-2.5 py-1.5 text-left text-xs font-bold" :class="STATUS[group.status].text" @click="toggle(group)">
                            <component :is="STATUS[group.status].icon" :size="14" class="shrink-0" />
                            <span class="flex-1">{{ group.label }}</span>
                            <span class="text-[10px] font-semibold uppercase tracking-wide opacity-80">{{ STATUS[group.status].label }}</span>
                            <ChevronDown :size="14" class="shrink-0 transition" :class="isOpen(group) ? 'rotate-180' : ''" />
                        </button>
                        <ul v-show="isOpen(group)" class="divide-y divide-slate-100">
                            <li v-for="step in group.steps" :key="step.id" class="px-2.5 py-1.5">
                                <div class="flex items-start gap-1.5">
                                    <component :is="STATUS[step.status].icon" :size="13" class="mt-0.5 shrink-0" :class="STATUS[step.status].dot" />
                                    <div class="min-w-0 flex-1">
                                        <p class="text-xs font-semibold text-slate-800">{{ step.label }}<span v-if="step.ms !== null" class="ml-1.5 font-normal text-slate-400">{{ step.ms }} ms</span></p>
                                        <p class="break-words text-xs" :class="STATUS[step.status].text">{{ step.message }}</p>
                                        <p v-if="step.hint" class="mt-1 rounded-md bg-slate-50 px-2 py-1 text-[11px] leading-relaxed text-slate-600"><strong class="font-bold text-slate-700">Cách khắc phục: </strong>{{ step.hint }}</p>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
                <figure v-if="result.preview" class="self-start overflow-hidden rounded-lg border border-slate-200 bg-slate-900">
                    <img :src="result.preview" alt="Ảnh chụp thử từ camera" class="block w-full">
                    <figcaption class="bg-slate-800 px-2 py-1 text-[10px] text-slate-200">Khung hình AI vừa nhận từ camera</figcaption>
                </figure>
            </div>
            <p class="text-[10px] text-slate-400">Kiểm tra xong trong {{ (result.elapsed_ms / 1000).toFixed(1) }} giây. Phép kiểm tra không lưu ảnh hay dữ liệu khuôn mặt.</p>
        </template>

        <template #footer>
            <div class="flex flex-wrap items-center justify-end gap-2">
                <button v-if="result && !running" type="button" class="inline-flex items-center gap-1.5 rounded-md border border-slate-300 bg-white px-3 py-2 text-xs font-semibold hover:bg-slate-50" @click="copyReport">
                    <Copy :size="13" />{{ copied ? 'Đã chép' : 'Chép kết quả' }}
                </button>
                <button v-if="!running && (result || failure)" type="button" class="inline-flex items-center gap-1.5 rounded-md border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-100" @click="run">
                    <RefreshCw :size="13" />Kiểm tra lại
                </button>
                <ActionButton variant="secondary" @click="closeModal">Đóng</ActionButton>
            </div>
        </template>
    </BaseModal>
</template>
