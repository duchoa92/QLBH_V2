<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { Copy, RefreshCw } from 'lucide-vue-next'
import { useConfirm } from '@/Composables/useConfirm'

const props = defineProps({ info: { type: Object, required: true } })
const confirmBox = useConfirm()
const copied = ref(false)
const regenerating = ref(false)
let copiedTimer = null
onBeforeUnmount(() => clearTimeout(copiedTimer))
const installCommand = computed(() => props.info.server_os !== 'Windows'
    ? 'sudo bash scripts/install-camera-helper.sh'
    : '.\\deploy\\camera-platform\\install-windows.ps1')
const copyText = async text => {
    try { await navigator.clipboard.writeText(text) } catch { const area = document.createElement('textarea'); area.value = text; document.body.appendChild(area); area.select(); document.execCommand('copy'); area.remove() }
    copied.value = true; clearTimeout(copiedTimer); copiedTimer = setTimeout(() => { copied.value = false }, 2000)
}
const regenerateKey = () => confirmBox.show({ title: 'Tạo khóa mới cho Camera Intelligence', message: 'Khóa cũ hết hiệu lực ngay. Hệ thống sẽ tự nạp khóa mới và làm mới dịch vụ camera.', confirmText: 'Tạo khóa mới', onConfirm: async () => { regenerating.value = true; try { await window.axios.post(route('settings.door-camera.key')) } finally { regenerating.value = false } } })
</script>

<template>
    <div class="space-y-2">
        <pre class="overflow-x-auto rounded-md bg-slate-900 p-2.5 text-[11px] leading-5 text-slate-100">{{ installCommand }}</pre>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="inline-flex items-center gap-1.5 rounded-md bg-indigo-600 px-2.5 py-1.5 text-xs font-semibold text-white" @click="copyText(installCommand)"><Copy :size="14" />{{ copied ? 'Đã chép' : 'Sao chép lệnh cài' }}</button>
            <button type="button" :disabled="regenerating" class="inline-flex items-center gap-1.5 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold" @click="regenerateKey"><RefreshCw :size="13" :class="{ 'animate-spin': regenerating }" />Tạo khóa mới</button>
        </div>
    </div>
</template>
