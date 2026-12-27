<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { Loader2, Search, X } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { formatMoney } from '@/utils/format'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import ScanPicker from './ScanPicker.vue'
import HighlightText from '@/Components/UI/HighlightText.vue'

/**
 * Khách trả / đổi hàng theo đơn đã bán:
 * 1) tìm đơn → 2) chọn dòng hàng, số lượng, tình trạng → 3) xử lý quà tặng kèm →
 * 4) hoàn tiền (trừ phí nếu có) hoặc chọn hàng đổi (bù trừ chênh lệch) → 5) quyết toán.
 */
const props = defineProps({ suppliers: { type: Array, default: () => [] } })
const emit = defineEmits(['close'])

const query = ref('')
const searching = ref(false)
const sales = ref([])
const searched = ref(false)
const sale = ref(null)
const busy = ref(false)
const searchInput = ref(null)
const offsetDebt = ref(true)
onMounted(() => nextTick(() => searchInput.value?.focus()))

const mode = ref('refund')
const lines = reactive({}) // sale_item_id -> { selected, quantity, condition, supplier_id }
const gifts = reactive({}) // gift id -> { state, deduct }
const fee = ref(0)
const feeReason = ref('')
const reason = ref('')
const replacements = ref([])
const picker = ref(null)
const pay = reactive({ now: true, method: 'cash', amount: null })

let searchTimer = null
let searchSeq = 0
onBeforeUnmount(() => clearTimeout(searchTimer))

async function onScanned(code) {
    query.value = String(code || '').trim()
    sale.value = null
    await search()
}

// Gõ tới đâu tìm tới đó. Đang xem một đơn mà gõ từ khóa khác thì quay lại danh sách kết quả.
function onTyping() {
    clearTimeout(searchTimer)
    searchSeq++
    sale.value = null
    searched.value = false
    if (query.value.trim().length < 2) {
        sales.value = []
        searching.value = false
        return
    }
    searchTimer = setTimeout(() => search({ typing: true }), 250)
}

// typing: không tự mở đơn khi đang gõ dở, trừ khi gõ / quét đúng mã đơn hoặc IMEI.
async function search({ typing = false } = {}) {
    clearTimeout(searchTimer)
    const q = query.value.trim()
    if (q.length < 2) return
    const current = ++searchSeq
    searching.value = true
    try {
        const { data } = await axios.get(route('trade-adjustments.sales'), { params: { q } })
        if (current !== searchSeq) return
        sales.value = data
        searched.value = true
        const key = q.toLowerCase()
        const exact = data.length === 1 && (String(data[0].code).toLowerCase() === key || data[0].items.some(i => String(i.imei || '').toLowerCase() === key))
        if (data.length === 1 && (!typing || exact)) pickSale(data[0], q)
    } catch {
        if (current === searchSeq) toast.error('Không tìm được đơn hàng')
    } finally {
        if (current === searchSeq) searching.value = false
    }
}

function pickSale(s, scanned = '') {
    sale.value = s
    offsetDebt.value = true
    Object.keys(lines).forEach(k => delete lines[k])
    Object.keys(gifts).forEach(k => delete gifts[k])
    const code = String(scanned || '').trim().toLowerCase()
    s.items.forEach(i => { lines[i.id] = { selected: !!code && i.returnable > 0 && !!i.imei && String(i.imei).toLowerCase() === code, quantity: Math.max(1, i.returnable), condition: 'good', supplier_id: '' } })
    // Quét đúng IMEI: tự chọn sẵn máy đó; đơn chỉ có 1 dòng hàng thì chọn luôn.
    if (s.items.length === 1 && s.items[0].returnable > 0) lines[s.items[0].id].selected = true
}
function resetSale() {
    sale.value = null
    sales.value = []
    searched.value = false
    query.value = ''
    nextTick(() => searchInput.value?.focus())
}

const chosen = computed(() => (sale.value?.items || []).filter(i => lines[i.id]?.selected && i.returnable > 0).map(i => ({ ...i, qty: i.has_imei ? 1 : Math.min(i.returnable, Math.max(1, Number(lines[i.id].quantity) || 1)) })))
const fullyReturned = (i) => i.has_imei || i.qty >= i.returnable
const pendingGifts = computed(() => chosen.value.filter(fullyReturned).flatMap(i => i.gifts.filter(g => !g.handled).map(g => ({ ...g, itemName: i.name }))))
watch(pendingGifts, (list) => {
    list.forEach(g => { if (!gifts[g.id]) gifts[g.id] = { state: 'returned', deduct: g.sell_price * g.quantity } })
}, { immediate: true })

const returned = computed(() => chosen.value.reduce((s, i) => s + i.unit_paid * i.qty, 0))
const giftDeduction = computed(() => pendingGifts.value.reduce((s, g) => s + (gifts[g.id]?.state === 'damaged' ? Number(gifts[g.id].deduct || 0) : 0), 0))
const exchangeValue = computed(() => mode.value === 'exchange' ? replacements.value.reduce((s, r) => s + Number(r.unit_price || 0) * Number(r.quantity || 0), 0) : 0)
const feeValue = computed(() => Math.max(0, Number(fee.value) || 0))
const net = computed(() => Math.round((returned.value - feeValue.value - giftDeduction.value - exchangeValue.value) * 100) / 100)
const customerDebt = computed(() => Number(sale.value?.customer?.debt_balance || 0))
const offsetAmount = computed(() => offsetDebt.value && net.value > 0 ? Math.min(net.value, customerDebt.value) : 0)
const cashBack = computed(() => net.value > 0 ? Math.max(0, net.value - offsetAmount.value) : 0)
const topUp = computed(() => net.value < 0 ? Math.abs(net.value) : 0)
const payAmount = computed(() => pay.amount === null || pay.amount === '' ? (net.value > 0 ? cashBack.value : topUp.value) : Number(pay.amount))
watch(() => net.value >= 0, (refund) => { if (refund && pay.method === 'debt') pay.method = 'cash' })
const setFeePercent = (p) => { fee.value = Math.round(returned.value * p / 100) }

function addReplacement(option) {
    if (!option) return
    if (option.type === 'imei') {
        if (replacements.value.some(r => r.product_imei_id === option.id)) return toast.warning('Máy này đã được chọn')
        replacements.value.push({ key: `i${option.id}`, product_id: option.product_id, product_imei_id: option.id, variant_id: null, name: option.name, code: option.code, quantity: 1, unit_price: option.sell_price, imei: true })
    } else {
        const variants = option.variants || []
        replacements.value.push({ key: `p${option.product_id}-${Date.now()}`, product_id: option.product_id, product_imei_id: null, variant_id: variants.length ? '' : null, variants, name: option.name, code: option.sku, quantity: 1, unit_price: option.sell_price, list_price: option.sell_price, stock: option.stock, imei: false })
        // Chỉ có một biến thể, hoặc vừa quét đúng mã biến thể: chọn sẵn.
        const added = replacements.value[replacements.value.length - 1]
        const only = variants.length === 1 ? variants[0] : variants.find(v => v.id === option.matched_variant_id)
        if (only) { added.variant_id = only.id; pickVariant(added) }
    }
    picker.value = null
}
const pickVariant = (r) => { const v = r.variants.find(x => x.id === Number(r.variant_id)); if (v) { r.unit_price = v.sell_price > 0 ? v.sell_price : r.list_price; r.stock = v.stock } }

const steps = ['Tìm đơn', 'Chọn hàng trả', 'Hoàn tiền / đổi', 'Xác nhận']
const currentStep = computed(() => {
    if (!sale.value) return 1
    if (!chosen.value.length) return 2
    if (mode.value === 'exchange' && (!replacements.value.length || replacements.value.some(r => r.variants?.length && !r.variant_id))) return 3
    return 4
})
const stepHint = computed(() => ['Tìm và chọn đơn khách đã mua', 'Đánh dấu món khách trả', 'Chọn hàng khách nhận đổi', 'Kiểm tra số tiền rồi xác nhận'][currentStep.value - 1])

function submit() {
    if (!chosen.value.length) return toast.error('Chọn ít nhất một dòng hàng cần trả.')
    if (mode.value === 'exchange') {
        if (!replacements.value.length) return toast.error('Chọn hàng khách nhận đổi.')
        if (replacements.value.some(r => r.variants?.length && !r.variant_id)) return toast.error('Chọn biến thể cho hàng đổi.')
    }
    const payload = {
        sale_id: sale.value.id, mode: mode.value, reason: reason.value || undefined,
        fee_amount: feeValue.value || undefined, fee_reason: feeReason.value || undefined,
        lines: chosen.value.map(i => ({ sale_item_id: i.id, quantity: i.qty, condition: lines[i.id].condition, supplier_id: lines[i.id].condition === 'defective' && lines[i.id].supplier_id ? lines[i.id].supplier_id : undefined })),
        gifts: pendingGifts.value.map(g => ({ sale_item_gift_id: g.id, state: gifts[g.id].state, deduct_amount: gifts[g.id].state === 'damaged' ? Number(gifts[g.id].deduct || 0) : undefined })),
        replacements: mode.value === 'exchange' ? replacements.value.map(r => ({ product_id: r.product_id, variant_id: r.variant_id || undefined, product_imei_id: r.product_imei_id || undefined, quantity: Number(r.quantity), unit_price: Number(r.unit_price) })) : undefined,
        offset_debt: offsetDebt.value,
        settle: pay.now && (cashBack.value > 0 || topUp.value > 0) ? { method: pay.method, amount: payAmount.value } : undefined,
    }
    busy.value = true
    router.post(route('trade-adjustments.returns'), payload, {
        preserveScroll: true,
        onSuccess: () => { toast.success('Đã tạo phiếu trả / đổi hàng'); emit('close') },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể tạo phiếu'),
        onFinish: () => { busy.value = false },
    })
}
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-2 sm:p-6" @click.self="emit('close')">
        <section class="flex max-h-[calc(100dvh-1rem)] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl sm:max-h-[calc(100dvh-3rem)]">
            <header class="border-b border-slate-200">
                <div class="flex items-center justify-between px-4 py-3 sm:px-5">
                    <h2 class="font-bold text-slate-900">Khách trả / đổi hàng</h2>
                    <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100" aria-label="Đóng" @click="emit('close')"><X class="h-5 w-5" /></button>
                </div>
                <ol class="flex items-center gap-1.5 px-4 pb-3 text-xs sm:px-5">
                    <template v-for="(label, i) in steps" :key="label">
                        <li class="flex items-center gap-1.5 whitespace-nowrap" :class="currentStep === i + 1 ? 'font-bold text-indigo-700' : currentStep > i + 1 ? 'text-emerald-600' : 'text-slate-400'">
                            <span class="flex h-5 w-5 items-center justify-center rounded-full text-[11px]" :class="currentStep === i + 1 ? 'bg-indigo-600 text-white' : currentStep > i + 1 ? 'bg-emerald-500 text-white' : 'bg-slate-200 text-slate-500'">{{ i + 1 }}</span>
                            <span :class="currentStep === i + 1 ? '' : 'hidden sm:inline'">{{ label }}</span>
                        </li>
                        <li v-if="i < steps.length - 1" class="h-px min-w-3 flex-1 bg-slate-200" aria-hidden="true"></li>
                    </template>
                </ol>
            </header>

            <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-4 sm:p-5">
                <!-- 1. Tìm đơn -->
                <div>
                    <div class="mb-1 text-xs font-bold uppercase tracking-wide text-slate-500">1. Tìm đơn đã bán</div>
                    <form class="flex gap-2" @submit.prevent="search()">
                        <div class="relative flex-1">
                            <Search class="absolute left-3 top-3 h-4 w-4 text-slate-400" />
                            <input ref="searchInput" v-model="query" autofocus autocomplete="off" inputmode="search" enterkeyhint="search" class="w-full rounded-lg border-slate-300 py-2.5 pl-9 pr-9 text-sm" @input="onTyping" placeholder="Quét hoặc nhập IMEI / mã vạch / mã đơn / SĐT / tên khách / tên hàng…">
                            <Loader2 v-if="searching" class="absolute right-3 top-3 h-4 w-4 animate-spin text-slate-400" />
                        </div>
                        <BarcodeCameraButton @scanned="onScanned" />
                    </form>
                    <p v-if="!sale" class="mt-1 text-xs text-slate-400">Gõ từ 2 ký tự là có kết quả, hoặc bấm biểu tượng camera để quét.</p>
                    <div v-if="searched && !sales.length" class="mt-2 text-sm text-slate-500">Không tìm thấy đơn phù hợp.</div>
                    <div v-if="!sale && sales.length" class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200">
                        <button v-for="s in sales" :key="s.id" class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-indigo-50" @click="pickSale(s)">
                            <span class="min-w-0 truncate"><b class="font-mono text-indigo-700"><HighlightText :text="s.code" :keyword="query" /></b> · <HighlightText :text="s.customer?.name || 'Khách lẻ'" :keyword="query" /> <span class="text-xs text-slate-400"><HighlightText :text="s.customer?.phone || ''" :keyword="query" /></span></span>
                            <span class="text-xs text-slate-500">{{ new Date(s.created_at).toLocaleDateString('vi-VN') }} · {{ formatMoney(s.grand_total) }}</span>
                        </button>
                    </div>
                    <div v-if="sale" class="mt-2 flex items-center justify-between rounded-lg bg-indigo-50 px-3 py-2 text-sm">
                        <span>Đơn <b class="font-mono">{{ sale.code }}</b> · {{ sale.customer?.name || 'Khách lẻ' }} <span class="text-xs text-slate-500">· tổng {{ formatMoney(sale.grand_total) }}</span></span>
                        <button class="text-xs font-semibold text-indigo-700" @click="resetSale">Tìm đơn khác</button>
                    </div>
                    <p v-if="sale && !sale.customer" class="mt-1 text-xs text-rose-600">Đơn bán lẻ chưa gắn khách hàng: hãy gắn khách vào đơn trước khi trả / đổi.</p>
                </div>

                <template v-if="sale">
                    <!-- Tình trạng công nợ -->
                    <div v-if="sale.customer" class="rounded-lg border px-3 py-2 text-sm" :class="customerDebt > 0 ? 'border-amber-300 bg-amber-50' : 'border-emerald-200 bg-emerald-50'">
                        <template v-if="customerDebt > 0">
                            <div>Khách <b>{{ sale.customer.name }}</b> đang nợ <b class="text-amber-700">{{ formatMoney(customerDebt) }}</b><span v-if="sale.sale_debt > 0"> (riêng đơn này còn nợ {{ formatMoney(sale.sale_debt) }})</span>.</div>
                            <label class="mt-1 flex items-center gap-2 text-xs text-slate-700"><input v-model="offsetDebt" type="checkbox" class="rounded border-slate-300 text-indigo-600">Gạch nợ trước: tiền hoàn được trừ vào công nợ, chỉ trả lại tiền cho phần còn dư.</label>
                        </template>
                        <template v-else>Khách <b>{{ sale.customer.name }}</b> không có công nợ — hoàn tiền trực tiếp.</template>
                    </div>

                    <!-- 2. Chọn hàng trả -->
                    <div>
                        <div class="mb-1 text-xs font-bold uppercase tracking-wide text-slate-500">2. Chọn hàng khách trả</div>
                        <div class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                            <div v-for="i in sale.items" :key="i.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm" :class="i.returnable < 1 ? 'opacity-50' : ''">
                                <input v-model="lines[i.id].selected" type="checkbox" :disabled="i.returnable < 1" class="rounded border-slate-300 text-indigo-600">
                                <div class="min-w-0 flex-1">
                                    <div class="font-medium text-slate-900">{{ i.name }}<span v-if="i.variant" class="ml-1 text-xs text-indigo-600">{{ i.variant }}</span></div>
                                    <div class="text-xs text-slate-500"><template v-if="i.imei">IMEI/Serial <b class="font-mono">{{ i.imei }}</b> · </template>Đã mua {{ i.quantity }} · còn trả được {{ i.returnable }} · giá thực trả {{ formatMoney(i.unit_paid) }}<span v-if="i.gifts.length"> · kèm {{ i.gifts.length }} quà</span></div>
                                </div>
                                <template v-if="lines[i.id].selected">
                                    <input v-if="!i.has_imei" v-model.number="lines[i.id].quantity" type="number" min="1" :max="i.returnable" class="w-16 rounded-md border-slate-300 py-1 text-center text-sm">
                                    <select v-model="lines[i.id].condition" class="rounded-md border-slate-300 py-1 text-xs"><option value="good">Còn bán được (nhập kho)</option><option value="defective">Hàng lỗi (không nhập kho)</option></select>
                                    <select v-if="lines[i.id].condition === 'defective'" v-model="lines[i.id].supplier_id" class="rounded-md border-slate-300 py-1 text-xs"><option value="">Chưa chuyển NCC</option><option v-for="s in suppliers" :key="s.id" :value="s.id">Chuyển BH: {{ s.name }}</option></select>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- 3. Quà tặng -->
                    <div v-if="pendingGifts.length">
                        <div class="mb-1 text-xs font-bold uppercase tracking-wide text-slate-500">Quà tặng kèm theo món trả</div>
                        <div class="divide-y divide-slate-100 rounded-lg border border-amber-200 bg-amber-50/40">
                            <div v-for="g in pendingGifts" :key="g.id" class="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                                <div class="min-w-0 flex-1">{{ g.name }} × {{ g.quantity }}<span v-if="g.imei" class="ml-1 font-mono text-xs text-slate-500">{{ g.imei }}</span><span class="ml-1 text-xs text-slate-400">(kèm {{ g.itemName }})</span></div>
                                <select v-model="gifts[g.id].state" class="rounded-md border-slate-300 py-1 text-xs"><option value="returned">Khách trả lại quà (nhập kho)</option><option value="damaged">Quà hỏng / mất (tính giá bán)</option></select>
                                <label v-if="gifts[g.id].state === 'damaged'" class="flex items-center gap-1 text-xs text-slate-600">Trừ <input v-model.number="gifts[g.id].deduct" type="number" min="0" class="w-28 rounded-md border-slate-300 py-1 text-right text-sm">đ</label>
                            </div>
                        </div>
                    </div>

                    <!-- 4. Hoàn tiền / đổi -->
                    <div>
                        <div class="mb-1 text-xs font-bold uppercase tracking-wide text-slate-500">3. Hoàn tiền hay đổi hàng?</div>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="cursor-pointer rounded-lg border px-3 py-2 text-sm" :class="mode === 'refund' ? 'border-indigo-500 bg-indigo-50 font-semibold' : 'border-slate-200'"><input v-model="mode" type="radio" value="refund" class="mr-2">Trả hàng, hoàn tiền</label>
                            <label class="cursor-pointer rounded-lg border px-3 py-2 text-sm" :class="mode === 'exchange' ? 'border-indigo-500 bg-indigo-50 font-semibold' : 'border-slate-200'"><input v-model="mode" type="radio" value="exchange" class="mr-2">Đổi sang hàng khác (bù trừ tiền)</label>
                        </div>

                        <div v-if="mode === 'exchange'" class="mt-3 space-y-2">
                            <ScanPicker v-model="picker" scope="stock" placeholder="Quét IMEI / mã vạch hoặc nhập tên hàng khách nhận đổi…" @select="addReplacement" />
                            <div v-if="replacements.length" class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                                <div v-for="(r, idx) in replacements" :key="r.key" class="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                                    <div class="min-w-0 flex-1 font-medium">{{ r.name }}<span v-if="r.imei" class="ml-1 font-mono text-xs text-slate-500">{{ r.code }}</span></div>
                                    <select v-if="r.variants?.length" v-model="r.variant_id" class="rounded-md border-slate-300 py-1 text-xs" @change="pickVariant(r)"><option value="">Chọn biến thể</option><option v-for="v in r.variants" :key="v.id" :value="v.id">{{ v.label }} · tồn {{ v.stock }}</option></select>
                                    <input v-if="!r.imei" v-model.number="r.quantity" type="number" min="1" class="w-16 rounded-md border-slate-300 py-1 text-center text-sm">
                                    <label class="flex items-center gap-1 text-xs text-slate-600">Giá <input v-model.number="r.unit_price" type="number" min="0" class="w-28 rounded-md border-slate-300 py-1 text-right text-sm"></label>
                                    <button class="text-rose-500" @click="replacements.splice(idx, 1)"><X class="h-4 w-4" /></button>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 grid gap-2 sm:grid-cols-[200px_1fr]">
                            <label class="text-sm font-medium text-slate-700">Phí trừ (nếu có)
                                <input v-model.number="fee" type="number" min="0" class="mt-1 w-full rounded-lg border-slate-300 font-normal">
                                <span class="mt-1 flex gap-1"><button v-for="p in [5, 10, 20]" :key="p" type="button" class="rounded bg-slate-100 px-2 py-0.5 text-xs" @click="setFeePercent(p)">{{ p }}%</button><button type="button" class="rounded bg-slate-100 px-2 py-0.5 text-xs" @click="fee = 0">Không phí</button></span>
                            </label>
                            <label class="text-sm font-medium text-slate-700">Lý do phí / lý do trả đổi
                                <input v-model="feeReason" class="mt-1 w-full rounded-lg border-slate-300 font-normal" placeholder="VD: đã dùng, mất hộp, phí khấu hao…">
                                <input v-model="reason" class="mt-2 w-full rounded-lg border-slate-300 font-normal" placeholder="Ghi chú / lý do khách trả đổi">
                            </label>
                        </div>
                    </div>

                    <!-- 4. Tổng kết -->
                    <div class="text-xs font-bold uppercase tracking-wide text-slate-500">4. Tổng kết &amp; thanh toán</div>
                    <div class="space-y-1 rounded-xl bg-slate-50 p-4 text-sm">
                        <div class="flex justify-between"><span>Giá trị hàng trả</span><b>{{ formatMoney(returned) }}</b></div>
                        <div v-if="feeValue" class="flex justify-between text-rose-700"><span>Trừ phí</span><b>- {{ formatMoney(feeValue) }}</b></div>
                        <div v-if="giftDeduction" class="flex justify-between text-rose-700"><span>Trừ quà hỏng / mất</span><b>- {{ formatMoney(giftDeduction) }}</b></div>
                        <div v-if="mode === 'exchange'" class="flex justify-between text-indigo-700"><span>Hàng khách nhận đổi</span><b>- {{ formatMoney(exchangeValue) }}</b></div>
                        <div class="flex justify-between border-t border-slate-200 pt-2 text-base"><span class="font-semibold">{{ net >= 0 ? 'Cửa hàng phải hoàn lại khách' : 'Khách phải bù thêm' }}</span><b :class="net >= 0 ? 'text-emerald-700' : 'text-rose-700'">{{ formatMoney(Math.abs(net)) }}</b></div>
                        <div v-if="offsetAmount > 0" class="flex justify-between text-amber-700"><span>Gạch công nợ khách (không phải trả tiền)</span><b>- {{ formatMoney(offsetAmount) }}</b></div>
                        <div v-if="offsetAmount > 0" class="text-xs text-slate-500">Công nợ khách sau khi gạch: {{ formatMoney(customerDebt - offsetAmount) }}</div>
                        <div v-if="net >= 0 && cashBack > 0" class="flex justify-between font-semibold"><span>Còn phải hoàn tiền cho khách</span><b>{{ formatMoney(cashBack) }}</b></div>
                        <div v-if="net >= 0 && cashBack <= 0 && net > 0" class="rounded-md bg-emerald-100 px-2 py-1 text-xs text-emerald-800">Đã gạch hết bằng công nợ, không cần hoàn tiền mặt.</div>
                        <div v-if="cashBack > 0 || topUp > 0" class="flex flex-wrap items-center gap-2 pt-2">
                            <label class="flex items-center gap-1"><input v-model="pay.now" type="checkbox" class="rounded border-slate-300 text-indigo-600">{{ net >= 0 ? 'Hoàn tiền ngay' : 'Thu tiền ngay' }}</label>
                            <template v-if="pay.now">
                                <select v-model="pay.method" class="rounded-md border-slate-300 py-1 text-sm"><option value="cash">Tiền mặt</option><option value="bank">Chuyển khoản</option><option v-if="net < 0" value="debt">Khách ghi nợ phần bù</option></select>
                                <input v-model="pay.amount" type="number" min="0" :placeholder="String(net >= 0 ? cashBack : topUp)" class="w-36 rounded-md border-slate-300 py-1 text-right text-sm">
                            </template>
                        </div>
                    </div>
                </template>
            </div>

            <footer class="flex items-center gap-2 border-t border-slate-200 bg-slate-50 px-4 py-3 sm:px-5">
                <div class="mr-auto min-w-0">
                    <template v-if="sale && chosen.length">
                        <div class="text-[11px] text-slate-500">{{ net >= 0 ? (offsetAmount > 0 ? 'Hoàn lại (đã trừ nợ)' : 'Hoàn lại khách') : 'Khách bù thêm' }}</div>
                        <div class="text-lg font-bold leading-tight" :class="net >= 0 ? 'text-emerald-700' : 'text-rose-700'">{{ formatMoney(net >= 0 ? cashBack : topUp) }}</div>
                    </template>
                    <div v-else class="text-xs text-slate-500">{{ stepHint }}</div>
                </div>
                <button class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium" @click="emit('close')">Đóng</button>
                <button :disabled="busy || !sale || !chosen.length" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" @click="submit"><Loader2 v-if="busy" class="h-4 w-4 animate-spin" />Xác nhận trả / đổi</button>
            </footer>
        </section>
    </div>
</template>
