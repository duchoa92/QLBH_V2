<script setup>
import { nextTick, onMounted, ref } from 'vue'
import { ExternalLink, X } from 'lucide-vue-next'

// Tóm tắt một kết quả tìm nhanh, nằm trên ô tìm: đóng lại là thấy ngay danh sách vừa tìm.
defineProps({ result: { type: Object, required: true } })
const emit = defineEmits(['close', 'detail'])

const closeButton = ref(null)
onMounted(() => nextTick(() => closeButton.value?.focus()))

// Ctrl/Cmd/Shift + bấm: mở tab mới, giữ nguyên trang đang làm việc.
const openDetail = (event) => {
    if (event.ctrlKey || event.metaKey || event.shiftKey) return
    event.preventDefault()
    emit('detail')
}
</script>

<template>
    <div class="fixed inset-0 z-[9995] flex items-center justify-center bg-slate-900/40 p-3" @mousedown.self.stop="emit('close')">
        <div role="dialog" aria-modal="true" class="flex max-h-[85dvh] w-full max-w-md flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl">
            <div class="flex items-start gap-3 border-b border-slate-100 px-4 py-3">
                <div class="min-w-0 flex-1">
                    <p class="text-[11px] font-extrabold uppercase tracking-wide text-slate-400">{{ result.type }}</p>
                    <h3 class="break-words text-base font-bold text-slate-900">{{ result.label }}</h3>
                    <span v-if="result.badge" class="mt-1 inline-block rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-bold text-slate-700">{{ result.badge.text }}</span>
                </div>
                <button ref="closeButton" type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100" aria-label="Đóng" @click="emit('close')"><X class="h-4 w-4" /></button>
            </div>
            <div class="overflow-y-auto px-4 py-2">
                <dl class="divide-y divide-slate-100">
                    <div v-for="field in result.fields" :key="field.label" class="flex justify-between gap-4 py-2 text-sm">
                        <dt class="shrink-0 text-slate-500">{{ field.label }}</dt>
                        <dd class="min-w-0 break-words text-right font-semibold text-slate-800">{{ field.value }}</dd>
                    </div>
                </dl>
                <div v-if="result.items?.length" class="mt-2 rounded-xl bg-slate-50 p-3">
                    <p class="mb-1 text-[11px] font-extrabold uppercase tracking-wide text-slate-500">Hàng hóa / linh kiện</p>
                    <ul class="space-y-1 text-sm text-slate-700">
                        <li v-for="(item, index) in result.items" :key="index">{{ item }}</li>
                    </ul>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-slate-100 px-4 py-3">
                <button type="button" class="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50" @click="emit('close')">Đóng</button>
                <a :href="result.url" class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3 py-2 text-xs font-bold text-white hover:bg-blue-700" @click="openDetail">Xem chi tiết <ExternalLink class="h-3.5 w-3.5" /></a>
            </div>
        </div>
    </div>
</template>
