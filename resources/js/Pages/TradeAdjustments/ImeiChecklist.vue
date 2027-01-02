<script setup>
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'

/** Chọn IMEI đang có trong kho: tích chọn hoặc quét (quét liên tiếp được). */
const props = defineProps({
    options: { type: Array, default: () => [] },
    modelValue: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])

const query = ref('')
const codeOf = (i) => i.imei || i.serial || `#${i.id}`
const filtered = computed(() => {
    const q = query.value.trim().toLowerCase()
    return q ? props.options.filter(i => `${i.imei || ''} ${i.serial || ''}`.toLowerCase().includes(q)) : props.options
})
const toggle = (id) => emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter(x => x !== id) : [...props.modelValue, id])

function pickCode(code) {
    const c = String(code || '').trim().toLowerCase()
    if (!c) return
    const found = props.options.find(i => [i.imei, i.serial].some(v => v && v.toLowerCase() === c))
    if (!found) return toast.error(`${code}: không có trong danh sách còn kho.`)
    if (!props.modelValue.includes(found.id)) emit('update:modelValue', [...props.modelValue, found.id])
    query.value = ''
}
</script>

<template>
<div class="space-y-1.5">
    <div class="flex items-center gap-1">
        <input v-model="query" type="text" inputmode="search" autocomplete="off" class="min-w-0 flex-1 rounded-lg border-slate-300 py-1.5 font-mono text-sm" placeholder="Quét / gõ IMEI để chọn…" @keydown.enter.prevent="pickCode(query)">
        <BarcodeCameraButton continuous @scanned="pickCode" />
    </div>
    <div v-if="filtered.length" class="flex max-h-32 flex-wrap gap-1.5 overflow-y-auto">
        <button v-for="i in filtered" :key="i.id" type="button" class="rounded-md border px-2 py-1 font-mono text-xs" :class="modelValue.includes(i.id) ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-indigo-400'" :aria-pressed="modelValue.includes(i.id)" @click="toggle(i.id)">{{ codeOf(i) }}</button>
    </div>
    <p v-else class="text-xs text-rose-600">{{ options.length ? 'Không có IMEI khớp.' : 'Không còn IMEI nào trong kho.' }}</p>
    <p class="text-xs text-slate-500">Đã chọn <b>{{ modelValue.length }}</b> / {{ options.length }} máy trong kho</p>
</div>
</template>
