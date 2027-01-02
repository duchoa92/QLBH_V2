<script setup>
import { computed, reactive } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { ArrowDownLeft, ArrowUpRight, ExternalLink, UserRound } from 'lucide-vue-next'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import HighlightText from '@/Components/UI/HighlightText.vue'
import { formatMoney } from '@/utils/format'
import { fetchProductOption, isImeiProduct, splitCodes, variantLabel } from './loan'

/** Thẻ phiếu vay / mượn: hàng đã giao nhận, lịch sử trả, còn nợ. */
const props = defineProps({
    doc: { type: Object, required: true },
    partyName: { type: String, default: '' },
    partyPhone: { type: String, default: '' },
    keyword: { type: String, default: '' },
    canCreate: { type: Boolean, default: false },
})
const emit = defineEmits(['settle'])

const borrowing = computed(() => props.doc.kind === 'borrow')
const settlements = computed(() => props.doc.settlements || [])
const remaining = computed(() => Math.max(0, Number(props.doc.total_amount) - Number(props.doc.settled_amount)))
const paidMoney = computed(() => settlements.value.filter(s => s.method !== 'product').reduce((a, s) => a + Number(s.amount), 0))
const paidGoods = computed(() => settlements.value.filter(s => s.method === 'product').reduce((a, s) => a + Number(s.amount), 0))
const profit = computed(() => -Number(props.doc.cost_delta || 0))
const returnedImeiIds = computed(() => new Set(settlements.value.map(s => s.product_imei_id).filter(Boolean)))

function imeiState(item) {
    if (returnedImeiIds.value.has(item.product_imei_id)) return { text: borrowing.value ? 'đã trả đối tác' : 'đã nhận lại', class: 'bg-slate-100 text-slate-500' }
    const status = item.imei?.status
    if (borrowing.value) {
        if (status === 'in_stock') return { text: 'còn trong kho', class: 'bg-emerald-50 text-emerald-700' }
        if (status === 'sold') return { text: 'đã bán', class: 'bg-indigo-50 text-indigo-700' }
        return { text: 'đã xuất khỏi kho', class: 'bg-amber-50 text-amber-700' }
    }
    return status === 'in_stock' ? { text: 'đã về kho', class: 'bg-emerald-50 text-emerald-700' } : { text: 'đang ở đối tác', class: 'bg-amber-50 text-amber-700' }
}

// Gộp các máy cùng sản phẩm / biến thể / giá thành một dòng.
const lines = computed(() => {
    const map = new Map()
    for (const item of props.doc.items || []) {
        const missing = borrowing.value && isImeiProduct(item.product) && !item.product_imei_id
        const key = missing ? `missing-${item.id}` : `${item.product_id}-${item.variant_id || ''}-${item.unit_amount}`
        if (!map.has(key)) map.set(key, { key, item, missing, quantity: 0, value: 0, imeis: [] })
        const line = map.get(key)
        line.quantity += Number(item.quantity)
        line.value += Number(item.quantity) * Number(item.unit_amount)
        if (item.product_imei_id) line.imeis.push({ id: item.id, code: item.serial_number || item.imei?.imei || item.imei?.serial, state: imeiState(item) })
    }
    return [...map.values()]
})

const methodLabel = { cash: 'Tiền mặt', bank: 'Chuyển khoản', product: 'Bằng hàng', debt: 'Gạch / ghi nợ' }
const fmtDate = (v) => (v ? new Date(v).toLocaleDateString('vi-VN') : '—')
const fmtDateTime = (v) => (v ? new Date(v).toLocaleString('vi-VN', { dateStyle: 'short', timeStyle: 'short' }) : '—')

// Phiếu mượn cũ chưa có IMEI: bổ sung để bán được ở POS.
const filling = reactive({ itemId: null, codes: '', busy: false, variants: [], variant_id: '' })
async function openFill(item) {
    const opening = filling.itemId !== item.id
    Object.assign(filling, { itemId: opening ? item.id : null, codes: '', variants: [], variant_id: '' })
    if (!opening || item.variant_id) return
    const option = await fetchProductOption(item.product)
    if (filling.itemId === item.id) filling.variants = option?.variants || []
}
function addCode(code) {
    const value = String(code || '').trim()
    const list = splitCodes(filling.codes)
    if (value && !list.some(c => c.toLowerCase() === value.toLowerCase())) filling.codes = [...list, value].join('\n') + '\n'
}
function saveImeis() {
    const codes = splitCodes(filling.codes)
    if (!codes.length) return toast.error('Nhập hoặc quét IMEI.')
    if (filling.variants.length && !filling.variant_id) return toast.error('Chọn biến thể.')
    filling.busy = true
    router.post(route('trade-adjustments.loans.imeis', props.doc.id), { item_id: filling.itemId, codes, variant_id: filling.variant_id || undefined }, {
        preserveScroll: true,
        onSuccess: () => { toast.success('Đã bổ sung IMEI'); filling.itemId = null },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể bổ sung IMEI'),
        onFinish: () => { filling.busy = false },
    })
}
</script>

<template>
<article class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
    <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 px-4 py-2.5">
        <span class="rounded-full px-2.5 py-0.5 text-xs font-bold ring-1 ring-inset" :class="remaining > 0 ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-emerald-50 text-emerald-700 ring-emerald-200'">{{ remaining > 0 ? (borrowing ? 'Đang nợ' : 'Đang cho mượn') : 'Đã trả đủ' }}</span>
        <span class="text-sm font-bold text-slate-900">{{ borrowing ? 'Mình vay hàng' : 'Cho mượn hàng' }}</span>
        <span class="font-mono text-xs font-semibold text-indigo-700"><HighlightText :text="doc.code" :keyword="keyword" /></span>
        <span class="ml-auto text-xs text-slate-400">{{ fmtDateTime(doc.created_at) }}<span v-if="doc.user"> · {{ doc.user.name }}</span><span v-if="doc.due_date" class="font-semibold text-amber-700"> · hạn {{ fmtDate(doc.due_date) }}</span></span>
    </div>

    <div class="space-y-3 p-4">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
            <span class="inline-flex items-center gap-1.5 font-medium text-slate-800"><UserRound class="h-4 w-4 text-slate-400" />{{ borrowing ? 'Vay của' : 'Cho' }} <HighlightText :text="partyName" :keyword="keyword" /></span>
            <a v-if="partyPhone" :href="`tel:${partyPhone}`" class="text-xs text-indigo-600">{{ partyPhone }}</a>
            <span v-if="doc.note" class="text-xs text-slate-500">Ghi chú: {{ doc.note }}</span>
        </div>

        <section>
            <h3 class="mb-1.5 flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-slate-500"><component :is="borrowing ? ArrowDownLeft : ArrowUpRight" class="h-4 w-4" />{{ borrowing ? 'Hàng nhận vào kho' : 'Hàng đã giao đi' }}</h3>
            <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                <li v-for="line in lines" :key="line.key" class="space-y-1.5 px-3 py-2">
                    <div class="flex items-start justify-between gap-3 text-sm">
                        <div class="min-w-0">
                            <span class="font-semibold text-slate-900"><HighlightText :text="line.item.product?.name || ''" :keyword="keyword" /></span>
                            <span v-if="line.item.variant" class="ml-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">{{ variantLabel(line.item.variant) }}</span>
                            <div class="text-xs text-slate-500">{{ line.quantity }} × {{ formatMoney(line.item.unit_amount) }}</div>
                        </div>
                        <b class="shrink-0 text-slate-800">{{ formatMoney(line.value) }}</b>
                    </div>
                    <div v-if="line.imeis.length" class="flex flex-wrap gap-1.5">
                        <Link v-for="i in line.imeis" :key="i.id" :href="route('product-imeis.lookup', { q: i.code })" class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 font-mono text-xs text-slate-700 hover:border-indigo-400"><HighlightText :text="i.code" :keyword="keyword" /><span class="rounded px-1 font-sans text-[10px] font-semibold" :class="i.state.class">{{ i.state.text }}</span><ExternalLink class="h-3 w-3 text-slate-400" /></Link>
                    </div>
                    <template v-if="line.missing">
                        <div class="flex flex-wrap items-center gap-2 rounded-md bg-amber-50 px-2 py-1.5 text-xs text-amber-800">
                            <span>Còn {{ line.quantity }} máy chưa có IMEI nên chưa bán được ở POS.</span>
                            <button v-if="canCreate" type="button" class="font-bold text-indigo-700 underline" @click="openFill(line.item)">Bổ sung IMEI</button>
                        </div>
                        <div v-if="filling.itemId === line.item.id" class="space-y-1.5">
                            <select v-if="filling.variants.length" v-model="filling.variant_id" class="w-full rounded-lg border-slate-300 text-sm"><option value="">Chọn biến thể của các máy này</option><option v-for="v in filling.variants" :key="v.id" :value="v.id">{{ v.label }}</option></select>
                            <div class="flex items-start gap-1">
                                <textarea v-model="filling.codes" rows="3" autocomplete="off" class="min-w-0 flex-1 rounded-lg border-slate-300 font-mono text-sm" placeholder="Quét hoặc nhập IMEI, mỗi dòng một máy…"></textarea>
                                <BarcodeCameraButton continuous @scanned="addCode" />
                            </div>
                            <button type="button" :disabled="filling.busy" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60" @click="saveImeis">Lưu IMEI</button>
                        </div>
                    </template>
                </li>
            </ul>
        </section>

        <section v-if="settlements.length">
            <h3 class="mb-1.5 flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-slate-500"><component :is="borrowing ? ArrowUpRight : ArrowDownLeft" class="h-4 w-4" />{{ borrowing ? 'Đã trả đối tác' : 'Đối tác đã trả' }}</h3>
            <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-xs">
                <li v-for="s in settlements" :key="s.id" class="flex items-start justify-between gap-3 px-3 py-2">
                    <div class="min-w-0 text-slate-600">
                        <div><b class="text-slate-800">{{ methodLabel[s.method] || s.method }}</b> · {{ fmtDateTime(s.created_at) }}</div>
                        <div v-if="s.method === 'product'">{{ s.product?.name }}<template v-if="s.variant"> · {{ variantLabel(s.variant) }}</template><template v-if="s.imei"> · <span class="font-mono">{{ s.imei.imei || s.imei.serial }}</span></template> × {{ s.quantity }} <span class="text-slate-400">({{ borrowing ? 'đã trừ kho' : 'đã nhập kho' }})</span></div>
                        <div v-if="s.note">{{ s.note }}</div>
                    </div>
                    <b class="shrink-0 text-emerald-700">{{ formatMoney(s.amount) }}</b>
                </li>
            </ul>
        </section>

        <div class="grid grid-cols-2 gap-2 rounded-lg bg-slate-50 p-3 text-xs sm:grid-cols-4">
            <div><div class="text-slate-500">Tổng giá trị</div><b class="text-sm text-slate-800">{{ formatMoney(doc.total_amount) }}</b></div>
            <div><div class="text-slate-500">Trả bằng tiền</div><b class="text-sm text-slate-800">{{ formatMoney(paidMoney) }}</b></div>
            <div><div class="text-slate-500">Trả bằng hàng</div><b class="text-sm text-slate-800">{{ formatMoney(paidGoods) }}</b></div>
            <div><div class="text-slate-500">Còn lại</div><b class="text-base" :class="remaining > 0 ? 'text-rose-700' : 'text-emerald-700'">{{ formatMoney(remaining) }}</b></div>
        </div>
        <p v-if="Math.abs(profit) > 0.005" class="text-xs" :class="profit > 0 ? 'text-emerald-700' : 'text-rose-700'">Chênh lệch giá tính vào {{ profit > 0 ? 'lãi' : 'lỗ' }}: <b>{{ formatMoney(Math.abs(profit)) }}</b></p>

        <div v-if="canCreate && remaining > 0" class="flex justify-end">
            <button type="button" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700" @click="emit('settle', doc)">{{ borrowing ? 'Trả tiền / trả hàng' : 'Nhận tiền / nhận hàng về' }}</button>
        </div>
    </div>
</article>
</template>
