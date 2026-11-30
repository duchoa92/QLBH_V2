<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { Power, RotateCw } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import BaseModal from '@/Components/UI/BaseModal.vue'
import FloatingInput from '@/Components/UI/FloatingInput.vue'

// Hộp xác nhận khởi động lại / tắt máy chủ, mở từ biểu tượng trong nút chức năng nổi (FloatingActions).
// Cần nhập lại mật khẩu; máy chủ chạy Ubuntu hoặc Windows đều dùng chung route settings.network.power.
const props = defineProps({ action: { type: String, required: true } }) // restart | shutdown
const emit = defineEmits(['close'])

const restart = computed(() => props.action === 'restart')
const serverOs = computed(() => usePage().props.serverOs)
const password = ref('')
const error = ref('')
const sending = ref(false)
const phase = ref('idle') // idle | restarting | shutdown
let timer = null

const submit = async () => {
    error.value = ''
    if (!password.value) { error.value = 'Nhập mật khẩu của bạn để xác nhận.'; return }
    sending.value = true
    try {
        await window.axios.post(route('settings.network.power'), { action: props.action, password: password.value })
    } catch (e) {
        error.value = e.response?.data?.errors?.password?.[0] || e.response?.data?.message || 'Không gửi được yêu cầu.'
        toast.error(error.value)
        return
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
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
    <BaseModal :title="restart ? 'Khởi động lại máy chủ' : 'Tắt máy chủ'" size="sm" body-class="space-y-3 p-4" @close="emit('close')">
        <p v-if="phase === 'restarting'" class="rounded-md bg-blue-50 px-3 py-2 text-xs text-blue-900">Đang khởi động lại... trang sẽ tự tải lại khi máy chủ sẵn sàng.</p>
        <p v-else-if="phase === 'shutdown'" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">Máy chủ đang tắt. Muốn bật lại, bấm nút nguồn trên máy chủ.</p>
        <template v-else>
            <p class="text-xs leading-relaxed text-slate-600">
                <template v-if="restart">Máy chủ ({{ serverOs === 'windows' ? 'Windows' : 'Ubuntu/Linux' }}) sẽ khởi động lại: phần mềm tạm ngừng khoảng 1-3 phút, trang tự tải lại khi sẵn sàng.</template>
                <template v-else>Máy chủ ({{ serverOs === 'windows' ? 'Windows' : 'Ubuntu/Linux' }}) sẽ <strong>TẮT HẲN</strong>: phần mềm ngừng hoạt động cho đến khi có người bấm nút nguồn trên máy chủ.</template>
            </p>
            <FloatingInput id="power-password" v-model="password" secret label="Mật khẩu của bạn (để xác nhận)" :error="error" @keyup.enter="submit" />
        </template>
        <template #footer>
            <div v-if="phase === 'idle'" class="flex justify-end gap-2">
                <button type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50" @click="emit('close')">Hủy</button>
                <button
                    type="button"
                    :disabled="sending"
                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-bold text-white disabled:opacity-60"
                    :class="restart ? 'bg-slate-800 hover:bg-slate-900' : 'bg-red-600 hover:bg-red-700'"
                    @click="submit"
                >
                    <component :is="restart ? RotateCw : Power" :size="14" />
                    {{ sending ? 'Đang gửi...' : (restart ? 'Khởi động lại' : 'Tắt máy') }}
                </button>
            </div>
        </template>
    </BaseModal>
</template>
