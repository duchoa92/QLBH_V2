<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import axios from 'axios'
import { Loader2, Search, X } from 'lucide-vue-next'
import { formatMoney } from '@/utils/format'
import HighlightText from '@/Components/UI/HighlightText.vue'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'

/**
 * Ô tìm kiếm quét mã: gõ hoặc quét IMEI / Serial / mã vạch / SKU / tên.
 * - Máy quét thường kết thúc bằng Enter: Enter tìm ngay và tự chọn nếu chỉ có đúng một kết quả.
 * - Quét đúng IMEI / Serial còn trong kho thì chọn luôn, không cần bấm thêm.
 * scope "stock": chỉ hàng còn bán được (giao đổi cho khách). scope "product": chọn sản phẩm để lập phiếu.
 */
const props = defineProps({
    scope: { type: String, default: 'stock' },
    withImeiProducts: { type: Boolean, default: false },
    placeholder: { type: String, default: 'Quét hoặc nhập IMEI / mã vạch / SKU / tên…' },
    autofocus: { type: Boolean, default: false },
    // Giá trị đã chọn (hiển thị dạng thẻ có nút bỏ chọn)
    modelValue: { type: Object, default: null },
})
const emit = defineEmits(['update:modelValue', 'select'])

const input = ref(null)
const query = ref('')
const results = ref([])
const loading = ref(false)
const searched = ref(false)
let timer = null
let seq = 0

onMounted(() => { if (props.autofocus) input.value?.focus() })
onBeforeUnmount(() => clearTimeout(timer))

// Bỏ ký tự điều khiển mà đầu đọc mã vạch có thể gửi kèm.
const clean = (v) => String(v || '').replace(/[\u0000-\u001F\u007F]+/g, '').trim()

watch(query, () => { clearTimeout(timer); timer = setTimeout(() => run(false), 150) })

async function run(fromEnter) {
    clearTimeout(timer)
    const q = clean(query.value)
    if (!q) { results.value = []; searched.value = false; return }
    const current = ++seq
    loading.value = true
    try {
        const { data } = await axios.get(route('trade-adjustments.lookup'), { params: { q, scope: props.scope, with_imei_products: props.withImeiProducts ? 1 : 0 } })
        if (current !== seq) return
        results.value = data
        searched.value = true
        const exactCode = data.length === 1 && data[0].type === 'imei' && String(data[0].code || '').toLowerCase() === q.toLowerCase()
        if (exactCode || (fromEnter && data.length === 1 && !(data[0].type === 'product' && data[0].manage_stock_by_serial && props.scope === 'stock'))) choose(data[0])
    } catch { if (current === seq) results.value = [] } finally { if (current === seq) loading.value = false }
}

// Quét bằng camera: tìm ngay như khi dùng đầu đọc mã (chờ watch chạy xong để không bị lượt gõ đè lên).
async function onScanned(code) {
    query.value = clean(code)
    await nextTick()
    run(true)
}

async function choose(option) {
    // Sản phẩm quản lý theo IMEI (giao đổi): phải chọn đúng máy.
    if (option.type === 'product' && option.manage_stock_by_serial && props.scope === 'stock') {
        loading.value = true
        try {
            const { data } = await axios.get(route('trade-adjustments.product-imeis', option.product_id))
            results.value = data.map(i => ({ type: 'imei', id: i.id, product_id: option.product_id, name: option.name, code: i.imei || i.serial, serial: i.serial, sell_price: Number(i.sell_price || option.sell_price || 0), cost_price: 0 }))
        } finally { loading.value = false }
        return
    }
    emit('update:modelValue', option)
    emit('select', option)
    query.value = ''
    results.value = []
    searched.value = false
}
function clear() { emit('update:modelValue', null); emit('select', null); setTimeout(() => input.value?.focus(), 0) }
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
<div class="relative">
    <div v-if="modelValue" class="flex items-center justify-between gap-2 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm">
        <div class="min-w-0">
            <div class="truncate font-semibold text-slate-900">{{ modelValue.name }}</div>
            <div class="truncate text-xs text-slate-600">
                <span v-if="modelValue.type === 'imei'" class="font-mono font-semibold">{{ modelValue.code }}</span>
                <span v-else>{{ modelValue.sku || 'Sản phẩm' }} · tồn {{ modelValue.stock }}</span>
            </div>
        </div>
        <button type="button" class="shrink-0 rounded-md p-1 text-slate-500 hover:bg-emerald-100 hover:text-slate-800" title="Chọn lại" @click="clear"><X class="h-4 w-4" /></button>
    </div>

    <template v-else>
        <div class="flex items-center gap-1">
        <label class="relative block min-w-0 flex-1">
            <Search class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
            <input ref="input" v-model="query" type="text" inputmode="search" autocomplete="off" :placeholder="placeholder"
                class="w-full rounded-lg border-slate-300 py-2 pl-9 pr-9 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                @keydown.enter.prevent="run(true)">
            <Loader2 v-if="loading" class="absolute right-3 top-2.5 h-4 w-4 animate-spin text-slate-400" />
        </label>
        <BarcodeCameraButton @scanned="onScanned" />
        </div>
        <ul v-if="results.length" class="absolute z-20 mt-1 max-h-60 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white shadow-lg">
            <li v-for="(r, i) in results" :key="`${r.type}-${r.id || r.product_id}-${i}`">
                <button type="button" class="flex w-full items-start justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-indigo-50" @click="choose(r)">
                    <span class="min-w-0">
                        <span class="block truncate font-medium text-slate-900"><HighlightText :text="r.name" :keyword="query" /></span>
                        <span class="block truncate text-xs text-slate-500">
                            <template v-if="r.type === 'imei'"><span class="font-mono"><HighlightText :text="r.code" :keyword="query" /></span> · còn trong kho</template>
                            <template v-else><HighlightText :text="r.sku" :keyword="query" /> · {{ r.manage_stock_by_serial ? 'theo IMEI — bấm để chọn máy' : `tồn ${r.stock}` }}<template v-if="r.has_variants && scope === 'stock'"> · có biến thể — chọn ở bước sau</template></template>
                        </span>
                    </span>
                    <span v-if="r.sell_price" class="shrink-0 text-xs font-semibold text-slate-600">{{ formatMoney(r.sell_price) }}</span>
                </button>
            </li>
        </ul>
        <p v-else-if="searched && !loading" class="mt-1 text-xs text-slate-500">Không tìm thấy{{ scope === 'stock' ? ' hàng còn trong kho' : '' }} khớp mã / tên này.</p>
    </template>
</div>
</template>
