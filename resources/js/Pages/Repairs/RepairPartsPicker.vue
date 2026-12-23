<script setup>
import { computed, ref, watch, onUnmounted } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import debounce from '@/utils/debounce'
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import SearchHighlight from '@/Components/UI/SearchHighlight.vue'
import SearchMatchLine from '@/Components/UI/SearchMatchLine.vue'
import { toast } from 'vue-sonner'
import { findProductByScannedCode } from '@/Modules/POS/Product/Services/productBarcodeLookup'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'

const props = defineProps({ modelValue: { type: Array, default: () => [] }, searchLabel: { type: String, default: 'Nhập để tìm linh kiện' }, searchId: { type: String, default: 'repair_progress_part_search' }, emptyText: { type: String, default: 'Chưa chọn linh kiện thay thế.' }, allowExternal: { type: Boolean, default: true } })
const emit = defineEmits(['update:modelValue'])
const page = usePage()
const allowNegativeStock = computed(() => [true, 1, '1', 'true', 'on'].includes(page.props.settings?.allow_negative_stock))

const keyword = ref('')
const products = ref([])
const loading = ref(false)
const parts = computed({
    get: () => props.modelValue,
    set: (value) => emit('update:modelValue', value),
})
let searchSequence = 0

const isImeiProduct = (product) => product.product_type === 'imei' || Boolean(product.manage_stock_by_serial) || Boolean(product.has_imei)
const imeiProduct = ref(null)
const imeiList = ref([])
const imeiLoading = ref(false)
const imeiKeyword = ref('')
const filteredImeis = computed(() => {
    const term = imeiKeyword.value.trim().toLowerCase()
    return imeiList.value.filter((item) => !term || [item.imei, item.serial, item.color, item.storage].some((value) => String(value || '').toLowerCase().includes(term)))
})
const isImeiPicked = (imeiId) => parts.value.some((line) => Number(line.imei_id) === Number(imeiId))

const openImeiPicker = async (product) => {
    imeiProduct.value = product
    imeiList.value = []
    imeiKeyword.value = ''
    imeiLoading.value = true
    try {
        const { data } = await axios.get(`/api/products/${product.id}/imeis`)
        imeiList.value = Array.isArray(data) ? data : []
        if (!imeiList.value.length) toast.warning('Sản phẩm này không còn IMEI/serial trong kho')
    } catch {
        toast.error('Không thể tải danh sách IMEI/serial')
        imeiProduct.value = null
    } finally {
        imeiLoading.value = false
    }
}

const addImeiPart = (item) => {
    const product = imeiProduct.value
    if (!product || isImeiPicked(item.id)) return
    const variantName = variantAttributeText(item.variant?.attributes)
    const code = item.display_code || item.imei || item.serial || ''
    const sellPrice = Number(item.effective_sell_price || item.sell_price || product.sell_price || 0)
    parts.value = [...parts.value, {
        product_id: product.id,
        variant_id: item.variant_id || null,
        imei_id: item.id,
        product_name: product.name + (variantName ? ` · ${variantName}` : '') + (code ? ` · ${code}` : ''),
        sku: item.variant?.sku || product.sku || '',
        stock: 1,
        quantity: 1,
        unit_price: sellPrice,
        sell_price: sellPrice,
        cost_price: Number(item.cost_price || 0),
    }]
    toast.success('Đã thêm linh kiện theo IMEI/serial')
}

const attributeValueText = (value) => {
    if (value === null || value === undefined) return ''
    if (Array.isArray(value)) return value.map(attributeValueText).filter(Boolean).join(' / ')
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') return String(value)
    if (typeof value === 'object') {
        const displayValue = value.value ?? value.label ?? value.name ?? value.title
        if (displayValue !== undefined) return attributeValueText(displayValue)
        return Object.values(value).map(attributeValueText).filter(Boolean).join(' / ')
    }
    return ''
}

const variantAttributeText = (attributes) => {
    if (!attributes) return ''
    if (Array.isArray(attributes)) {
        return attributes.map((attribute) => {
            if (!attribute || typeof attribute !== 'object') return attributeValueText(attribute)
            const name = attribute.name || attribute.key || ''
            const value = attributeValueText(attribute.value ?? attribute.values ?? attribute.label)
            if (!value) return ''
            return name && name !== value ? `${name}: ${value}` : value
        }).filter(Boolean).join(' · ')
    }
    if (typeof attributes === 'object') {
        return Object.entries(attributes).map(([name, value]) => {
            const text = attributeValueText(value)
            return text ? `${name}: ${text}` : ''
        }).filter(Boolean).join(' · ')
    }
    return attributeValueText(attributes)
}

const firstPositivePrice = (...values) => Number(values.find((value) => Number(value) > 0) ?? 0)

// Nhập kho chỉ ghi giá bán/giá vốn vào từng lô, không ghi đè giá cấp sản phẩm.
// Lấy giá từ lô FIFO đầu tiên còn hàng (giống POS) rồi mới đến giá sản phẩm/biến thể.
const firstBatch = (product, variantId) => (product.stock_batches || [])
    .find((batch) => Number(batch.variant_id || 0) === Number(variantId || 0) && Number(batch.remaining_quantity || 0) > 0)

const runSearch = debounce(async (term, sequence) => {
    loading.value = true
    try {
        const { data } = await axios.get('/api/products', { params: { keyword: term } })
        if (sequence === searchSequence) {
            products.value = Array.isArray(data) ? data : data.data || []
        }
    } catch {
        if (sequence === searchSequence) toast.error('Không thể tải linh kiện trong kho')
    } finally {
        if (sequence === searchSequence) loading.value = false
    }
}, 250)

watch(keyword, (value) => {
    imeiProduct.value = null
    const term = value.trim()
    const sequence = ++searchSequence
    if (term.length < 2) {
        runSearch.cancel()
        products.value = []
        loading.value = false
        return
    }
    runSearch(term, sequence)
})

onUnmounted(() => {
    searchSequence += 1
    runSearch.cancel()
})

const addPart = (product, variant = null) => {
    const variantId = variant?.id || null
    const stock = Number(variant?.stock ?? product.stock ?? 0)
    const existingIndex = parts.value.findIndex((line) => line.product_id === product.id && line.variant_id === variantId && !line.imei_id)
    if (existingIndex >= 0) {
        const current = parts.value[existingIndex]
        if (!allowNegativeStock.value && Number(current.quantity) >= stock) {
            closeSuggestions()
            return toast.warning('Số lượng linh kiện đã chọn bằng số tồn kho')
        }
        parts.value = parts.value.map((line, index) => index === existingIndex ? { ...line, quantity: Number(line.quantity || 0) + 1 } : line)
        closeSuggestions()
        return
    }
    if (stock <= 0 && !allowNegativeStock.value) {
        closeSuggestions()
        return toast.warning('Linh kiện này đã hết hàng')
    }

    const variantName = variantAttributeText(variant?.attributes)
    const batch = firstBatch(product, variantId)
    const sellPrice = firstPositivePrice(batch?.sell_price, variant?.sell_price, variant?.price, product.sell_price, product.price)
    const costPrice = firstPositivePrice(batch?.cost_price, variant?.cost_price, product.cost_price)
    parts.value = [...parts.value, {
        product_id: product.id,
        variant_id: variantId,
        product_name: product.name + (variantName ? ` · ${variantName}` : ''),
        sku: variant?.sku || product.sku || '',
        stock,
        quantity: 1,
        unit_price: sellPrice,
        sell_price: sellPrice,
        cost_price: costPrice,
    }]
    closeSuggestions()
}

const closeSuggestions = () => {
    imeiProduct.value = null
    imeiList.value = []
    runSearch.cancel()
    keyword.value = ''
    products.value = []
    searchSequence += 1
    loading.value = false
}

const scanProduct = async () => {
    const code = keyword.value.trim()
    if (!code) return

    try {
        const match = await findProductByScannedCode(code)
        if (match) {
            addPart(match.product, match.variant)
            return
        }
        runSearch(code, ++searchSequence)
    } catch {
        toast.error('Không tìm thấy linh kiện theo mã vừa quét')
    }
}

const updatePart = (index, key, value) => {
    parts.value = parts.value.map((part, partIndex) => partIndex === index ? { ...part, [key]: value } : part)
}

const updatePartQuantity = (index, value) => {
    const quantity = Math.max(1, Number(value || 1))
    const part = parts.value[index]
    if (part.imei_id) return
    updatePart(index, 'quantity', (allowNegativeStock.value || part.is_external) ? quantity : Math.min(quantity, Number(part.stock)))
}

// Linh kiện ngoài kho: không có trong danh sách sản phẩm nên chỉ nhập tên + giá thay thế khách trả.
// Không trừ kho, và giá vốn = giá thu nên khoản này không tính vào lãi.
const externalOpen = ref(false)
const external = ref({ name: '', quantity: 1, unit_price: '' })
let externalSeq = 0
const openExternal = () => {
    external.value = { name: keyword.value.trim(), quantity: 1, unit_price: '' }
    externalOpen.value = true
    closeSuggestions()
}
const addExternalPart = () => {
    const name = external.value.name.trim()
    const price = Number(external.value.unit_price || 0)
    if (!name) return toast.warning('Vui lòng nhập tên linh kiện')
    if (!(price > 0)) return toast.warning('Vui lòng nhập giá trị linh kiện thay thế')
    parts.value = [...parts.value, {
        _key: `external-${Date.now()}-${++externalSeq}`,
        is_external: true,
        product_id: null,
        variant_id: null,
        product_name: name,
        sku: '',
        quantity: Math.max(1, Number(external.value.quantity || 1)),
        unit_price: price,
        sell_price: price,
        cost_price: price,
    }]
    externalOpen.value = false
}
const updateExternalPrice = (index, value) => {
    const price = Math.max(0, Number(value || 0))
    parts.value = parts.value.map((part, partIndex) => partIndex === index ? { ...part, unit_price: price, sell_price: price, cost_price: price } : part)
}
const partKey = (part) => part._key || `${part.product_id}-${part.variant_id}-${part.imei_id || ''}`

const removePart = (index) => {
    parts.value = parts.value.filter((_, partIndex) => partIndex !== index)
}
</script>

<template>
    <div class="space-y-2">

        <div class="relative">
            <div class="relative"><FloatingInput v-model="keyword" :label="searchLabel" :id="searchId" autocomplete="off" input-class="!pr-12" @keydown.enter.prevent="scanProduct" /><BarcodeCameraButton class="absolute right-1 top-1/2 z-10 -translate-y-1/2" @scanned="(code) => { keyword = code; scanProduct() }" /></div>
            <div v-if="imeiProduct" class="absolute z-40 mt-1 max-h-72 w-full overflow-y-auto rounded-xl border border-blue-200 bg-white p-2 shadow-xl">
                <div class="mb-1 flex items-center justify-between gap-2">
                    <strong class="truncate text-sm text-slate-800">Chọn IMEI/serial · {{ imeiProduct.name }}</strong>
                    <button type="button" class="text-xs text-slate-500 hover:text-slate-700" @click="closeSuggestions">Đóng</button>
                </div>
                <input v-model="imeiKeyword" type="text" placeholder="Lọc theo IMEI/serial" class="mb-1 w-full rounded border border-slate-200 px-2 py-1 text-xs" />
                <p v-if="imeiLoading" class="p-2 text-xs text-slate-500">Đang tải IMEI/serial...</p>
                <p v-else-if="!filteredImeis.length" class="p-2 text-xs text-slate-500">Không có IMEI/serial phù hợp trong kho.</p>
                <button v-for="item in filteredImeis" :key="item.id" type="button" class="flex w-full items-center justify-between gap-3 border-b border-slate-100 px-2 py-1.5 text-left text-xs transition last:border-0 hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-40" :disabled="isImeiPicked(item.id)" @click="addImeiPart(item)">
                    <span class="min-w-0 truncate font-semibold text-slate-800">{{ item.display_code }}<small v-if="item.color || item.storage" class="ml-1 font-normal text-slate-500">{{ [item.color, item.storage].filter(Boolean).join(' · ') }}</small></span>
                    <span class="shrink-0 text-slate-600">{{ isImeiPicked(item.id) ? 'Đã chọn' : Number(item.effective_sell_price || 0).toLocaleString('vi-VN') + 'đ' }}</span>
                </button>
            </div>
            <div v-if="keyword.trim().length >= 2 && !imeiProduct" class="absolute z-30 mt-1 max-h-64 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-xl">
                <p v-if="loading" class="p-3 text-xs text-slate-500">Đang tìm trong kho...</p>
                <div v-else-if="!products.length" class="p-3 text-xs text-slate-500">Không tìm thấy linh kiện phù hợp.<button v-if="allowExternal" type="button" class="ml-1 font-semibold text-blue-600 hover:text-blue-800" @click="openExternal">Nhập linh kiện ngoài kho</button></div>
                <div v-for="product in products" :key="product.id" class="border-b border-slate-100 p-2 last:border-0">
                    <button v-if="isImeiProduct(product)" type="button" class="flex w-full items-center justify-between gap-3 px-2 py-1.5 text-left transition hover:bg-blue-50" @click="openImeiPicker(product)">
                        <span class="min-w-0"><strong class="block truncate text-sm text-slate-800"><SearchHighlight :text="product.name" :keyword="keyword" /></strong><SearchMatchLine :match="product.search_match" :keyword="keyword" :visible="['Tên']" /></span>
                        <span class="shrink-0 text-[11px] font-semibold text-blue-600">Chọn IMEI · còn {{ product.imei_in_stock_count ?? product.stock }}</span>
                    </button>
                    <button v-else-if="!product.variants?.length" type="button" class="flex w-full items-center justify-between gap-3 px-2 py-1.5 text-left transition hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50" :disabled="Number(product.stock || 0) < 1 && !allowNegativeStock" @click="addPart(product)">
                        <span class="min-w-0"><strong class="block truncate text-sm text-slate-800"><SearchHighlight :text="product.name" :keyword="keyword" /></strong><SearchMatchLine :match="product.search_match" :keyword="keyword" :visible="['Tên']" /></span>
                        <span class="shrink-0 text-[11px] font-semibold text-slate-600">SL còn {{ product.stock }}</span>
                    </button>
                    <div v-else>
                        <p class="px-2 pb-1 text-sm font-semibold text-slate-800"><SearchHighlight :text="product.name" :keyword="keyword" /></p>
                        <div class="space-y-1">
                            <button v-for="variant in product.variants" :key="variant.id" type="button" class="flex w-full items-center justify-between gap-3 px-2 py-1 text-left text-xs transition hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50" :disabled="Number(variant.stock || 0) < 1 && !allowNegativeStock" @click="addPart(product, variant)">
                                <span class="min-w-0"><span class="block truncate font-semibold text-slate-800">{{ variantAttributeText(variant.attributes) || variant.sku || product.name }}</span></span>
                                <span class="shrink-0 font-semibold text-slate-600">SL còn {{ variant.stock }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <template v-if="allowExternal">
            <button v-if="!externalOpen" type="button" class="text-xs font-semibold text-blue-600 hover:text-blue-800" @click="openExternal">
                + Linh kiện không có trong danh sách? Nhập linh kiện ngoài kho
            </button>
            <div v-else class="space-y-2 rounded-xl border border-amber-200 bg-amber-50/60 p-3">
                <div class="flex items-center justify-between gap-2">
                    <strong class="text-xs text-amber-900">Linh kiện ngoài kho</strong>
                    <button type="button" class="text-xs text-slate-500 hover:text-slate-700" @click="externalOpen = false">Đóng</button>
                </div>
                <FloatingInput v-model="external.name" label="Tên linh kiện *" id="repair_external_part_name" autocomplete="off" />
                <div class="grid grid-cols-2 gap-2">
                    <FloatingInput v-model.number="external.quantity" type="number" min="1" step="1" label="Số lượng" id="repair_external_part_qty" />
                    <FloatingInput v-model="external.unit_price" type="number" format-thousands min="0" step="1000" label="Giá trị thay thế (VNĐ) *" id="repair_external_part_price" />
                </div>
                <p class="text-[11px] text-amber-800">Không trừ kho. Số tiền này tính vào tiền khách trả nhưng được coi là chi phí linh kiện nên <b>không tính vào lãi</b>.</p>
                <button type="button" class="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-blue-700" @click="addExternalPart">Thêm linh kiện</button>
            </div>
        </template>

        <div v-if="parts.length" class="overflow-x-auto">
            <table class="m-cards w-full text-xs">
                <thead class="bg-slate-50 text-[10px] uppercase text-slate-500"><tr><th class="px-1 py-1 text-left">Linh kiện</th><th class="w-20 px-1 py-1">SL</th><th class="w-8"></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="(part, index) in parts" :key="partKey(part)">
                        <td class="px-1 py-1">
                            <strong class="block text-slate-800">{{ part.product_name }}</strong>
                            <div v-if="part.is_external" class="mt-1 flex flex-wrap items-center gap-2">
                                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">Ngoài kho · không tính lãi</span>
                                <label class="flex items-center gap-1 text-[11px] text-slate-500">Giá trị
                                    <input :value="part.unit_price" type="number" min="0" step="1000" class="w-28 border-0 border-b border-slate-300 px-1.5 py-0.5 text-right text-xs" @input="updateExternalPrice(index, $event.target.value)" /> đ
                                </label>
                            </div>
                        </td>
                        <td class="px-1 py-1"><input :value="part.quantity" type="number" min="1" :max="part.imei_id ? 1 : ((allowNegativeStock || part.is_external) ? undefined : part.stock)" :disabled="Boolean(part.imei_id)" class="w-16 border-0 border-b border-slate-300 px-1.5 py-1 text-center text-xs" @input="updatePartQuantity(index, $event.target.value)" /></td>
                        <td class="px-1 py-1 text-center"><button type="button" class="text-rose-500 hover:text-rose-700" aria-label="Bỏ linh kiện" @click="removePart(index)">×</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="text-xs text-slate-500">{{ emptyText }}</p>
    </div>
</template>
