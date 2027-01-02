<script setup>
import { computed, reactive, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { Loader2, Plus, Trash2 } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import { formatMoney } from '@/utils/format'
import ScanPicker from './ScanPicker.vue'
import ImeiChecklist from './ImeiChecklist.vue'
import { fetchImeis, isImeiProduct, splitCodes } from './loan'

/** Lập phiếu vay (nhập kho như nhập hàng NCC) hoặc cho mượn (xuất kho đúng IMEI / biến thể). */
defineProps({ suppliers: { type: Array, default: () => [] } })
const emit = defineEmits(['close', 'saved'])

const form = reactive({ kind: 'borrow', party_type: 'supplier', party_id: '', party_name: '', due_date: '', note: '', lines: [] })
const saving = ref(false)
let uid = 0
const newLine = () => ({ key: ++uid, picked: null, variant_id: '', quantity: 1, unit_amount: '', sell_price: '', codes: '', imei_ids: [], imeis: [] })
form.lines.push(newLine())

const borrowing = computed(() => form.kind === 'borrow')
const isImei = (line) => isImeiProduct(line.picked)
const variantOf = (line) => line.picked?.variants?.find(v => v.id === Number(line.variant_id))
const imeiChoices = (line) => line.imeis.filter(i => !line.variant_id || !i.variant_id || Number(i.variant_id) === Number(line.variant_id))
const countOf = (line) => (!line.picked ? 0 : isImei(line) ? (borrowing.value ? splitCodes(line.codes).length : line.imei_ids.length) : Number(line.quantity || 0))
const total = computed(() => form.lines.reduce((sum, l) => sum + countOf(l) * Number(l.unit_amount || 0), 0))

function fillPrices(line) {
    const source = variantOf(line) || line.picked
    line.unit_amount = Number(source?.cost_price || line.picked?.cost_price || 0)
    line.sell_price = Number(source?.sell_price || line.picked?.sell_price || 0)
}
async function loadImeis(line) {
    line.imei_ids = []
    line.imeis = []
    if (borrowing.value || !isImei(line)) return
    const productId = line.picked.product_id
    const data = await fetchImeis(productId)
    if (line.picked?.product_id === productId) line.imeis = data
}
function pick(line, option) {
    Object.assign(line, { picked: option || null, variant_id: option?.matched_variant_id || '', quantity: 1, codes: '', imei_ids: [], imeis: [], unit_amount: '', sell_price: '' })
    if (!option) return
    fillPrices(line)
    loadImeis(line)
}
function onVariant(line) {
    line.imei_ids = []
    fillPrices(line)
}
function setKind(kind) {
    form.kind = kind
    form.lines.forEach(loadImeis)
}
function addCode(line, code) {
    const value = String(code || '').trim()
    if (!value) return
    const list = splitCodes(line.codes)
    if (list.some(c => c.toLowerCase() === value.toLowerCase())) return toast.error(`IMEI ${value} đã nhập.`)
    line.codes = [...list, value].join('\n') + '\n'
}
const removeLine = (index) => form.lines.splice(index, 1)

function problem() {
    if (form.party_type === 'supplier' && !form.party_id) return 'Chọn nhà cung cấp / đối tác.'
    if (form.party_type === 'store' && !form.party_name.trim()) return 'Nhập tên cửa hàng đối tác.'
    for (const line of form.lines) {
        if (!line.picked) return 'Chọn sản phẩm cho mọi dòng (hoặc xóa dòng trống).'
        if (line.picked.variants?.length && !line.variant_id) return `Chọn biến thể cho ${line.picked.name}.`
        if (countOf(line) < 1) return isImei(line) ? `${borrowing.value ? 'Nhập / quét' : 'Chọn'} IMEI của ${line.picked.name}.` : `Nhập số lượng ${line.picked.name}.`
        if (!borrowing.value && !isImei(line)) {
            const stock = Number((variantOf(line) || line.picked).stock || 0)
            if (countOf(line) > stock) return `${line.picked.name} chỉ còn ${stock} trong kho.`
        }
    }
    if (total.value <= 0) return 'Nhập giá trị hàng để theo dõi việc trả.'
    return ''
}
function submit() {
    const error = problem()
    if (error) return toast.error(error)
    saving.value = true
    router.post(route('trade-adjustments.loans.store'), {
        kind: form.kind, party_type: form.party_type,
        party_id: form.party_type === 'supplier' ? form.party_id : undefined,
        party_name: form.party_type === 'store' ? form.party_name.trim() : undefined,
        due_date: form.due_date || undefined, note: form.note || undefined,
        items: form.lines.map(line => ({
            product_id: line.picked.product_id,
            variant_id: line.variant_id || undefined,
            unit_amount: Number(line.unit_amount || 0),
            sell_price: borrowing.value ? Number(line.sell_price || 0) : undefined,
            quantity: isImei(line) ? undefined : Number(line.quantity),
            codes: borrowing.value && isImei(line) ? splitCodes(line.codes) : undefined,
            imei_ids: !borrowing.value && isImei(line) ? line.imei_ids : undefined,
        })),
    }, {
        preserveScroll: true,
        onSuccess: () => { toast.success(borrowing.value ? 'Đã lập phiếu, hàng vay đã nhập kho' : 'Đã lập phiếu, hàng đã xuất kho'); emit('saved') },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể lập phiếu'),
        onFinish: () => { saving.value = false },
    })
}
</script>

<template>
<BaseModal title="Phiếu vay / cho mượn hàng" size="lg" @close="emit('close')">
    <div class="space-y-4">
        <div class="grid grid-cols-2 gap-2">
            <button v-for="k in [{ id: 'borrow', title: 'Mình vay hàng', desc: 'Hàng nhập vào kho, mình nợ đối tác' }, { id: 'lend', title: 'Cho mượn hàng', desc: 'Hàng xuất khỏi kho, đối tác nợ mình' }]" :key="k.id" type="button" class="rounded-xl border p-3 text-left" :class="form.kind === k.id ? 'border-indigo-500 bg-indigo-50 ring-1 ring-indigo-500' : 'border-slate-200'" @click="setKind(k.id)">
                <span class="block text-sm font-bold text-slate-900">{{ k.title }}</span>
                <span class="block text-xs text-slate-500">{{ k.desc }}</span>
            </button>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="text-sm font-medium text-slate-700">Đối tác
                <div class="mt-1 flex gap-1.5">
                    <select v-model="form.party_type" class="w-28 shrink-0 rounded-lg border-slate-300 text-sm font-normal"><option value="supplier">NCC</option><option value="store">Cửa hàng</option></select>
                    <select v-if="form.party_type === 'supplier'" v-model="form.party_id" class="min-w-0 flex-1 rounded-lg border-slate-300 text-sm font-normal"><option value="">Chọn nhà cung cấp</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                    <input v-else v-model="form.party_name" class="min-w-0 flex-1 rounded-lg border-slate-300 text-sm font-normal" placeholder="Tên cửa hàng">
                </div>
            </div>
            <label class="block text-sm font-medium text-slate-700">Hạn trả<input v-model="form.due_date" type="date" class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal"></label>
            <label class="block text-sm font-medium text-slate-700 sm:col-span-2">Ghi chú<input v-model="form.note" class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal" placeholder="Người giao nhận, thỏa thuận…"></label>
        </div>

        <div class="space-y-2">
            <div v-for="(line, index) in form.lines" :key="line.key" class="space-y-2 rounded-xl border border-slate-200 p-3">
                <div class="flex items-start gap-2">
                    <div class="min-w-0 flex-1"><ScanPicker :model-value="line.picked" scope="product" :with-imei-products="true" placeholder="Quét mã vạch / SKU hoặc gõ tên sản phẩm…" @select="o => pick(line, o)" /></div>
                    <button v-if="form.lines.length > 1" type="button" class="rounded-lg p-2 text-slate-400 hover:bg-rose-50 hover:text-rose-600" title="Xóa dòng" @click="removeLine(index)"><Trash2 class="h-4 w-4" /></button>
                </div>

                <template v-if="line.picked">
                    <label v-if="line.picked.variants?.length" class="block text-xs font-medium text-slate-600">Biến thể
                        <select v-model="line.variant_id" class="mt-1 w-full rounded-lg border-slate-300 text-sm" @change="onVariant(line)"><option value="">Chọn biến thể</option><option v-for="v in line.picked.variants" :key="v.id" :value="v.id">{{ v.label }} · tồn {{ v.stock }}</option></select>
                    </label>

                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        <label class="block text-xs font-medium text-slate-600">Số lượng
                            <input v-if="!isImei(line)" v-model.number="line.quantity" type="number" min="1" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                            <span v-else class="mt-1 block rounded-lg bg-slate-100 px-3 py-2 text-sm font-bold text-slate-800">{{ countOf(line) }} máy</span>
                        </label>
                        <label class="block text-xs font-medium text-slate-600">{{ borrowing ? 'Giá vốn / đơn vị' : 'Giá trị / đơn vị' }}<input v-model.number="line.unit_amount" type="number" min="0" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></label>
                        <label v-if="borrowing" class="block text-xs font-medium text-slate-600">Giá bán<input v-model.number="line.sell_price" type="number" min="0" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></label>
                    </div>

                    <template v-if="isImei(line)">
                        <div v-if="borrowing" class="text-xs font-medium text-slate-600">IMEI nhận về (mỗi dòng một máy)
                            <div class="mt-1 flex items-start gap-1">
                                <textarea v-model="line.codes" rows="3" autocomplete="off" class="min-w-0 flex-1 rounded-lg border-slate-300 font-mono text-sm" placeholder="Quét hoặc nhập IMEI…"></textarea>
                                <BarcodeCameraButton continuous @scanned="(code) => addCode(line, code)" />
                            </div>
                        </div>
                        <ImeiChecklist v-else v-model="line.imei_ids" :options="imeiChoices(line)" />
                    </template>
                </template>
            </div>
            <button type="button" class="inline-flex items-center gap-1 text-sm font-semibold text-indigo-600" @click="form.lines.push(newLine())"><Plus class="h-4 w-4" />Thêm sản phẩm</button>
        </div>
        <p class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">{{ borrowing ? 'Hàng vay vào kho và bán được ngay ở POS. Không ghi chi tiền hay doanh thu lúc này; lãi tính khi bán theo giá vốn trên.' : 'Hàng cho mượn rời kho. Không tính doanh thu; đối tác trả bằng tiền hoặc bằng hàng.' }}</p>
    </div>

    <template #footer>
        <div class="flex items-center justify-between gap-3">
            <div class="text-sm text-slate-600">{{ borrowing ? 'Cửa hàng nợ' : 'Đối tác nợ' }} <b class="text-base text-slate-900">{{ formatMoney(total) }}</b></div>
            <button type="button" :disabled="saving" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-60" @click="submit"><Loader2 v-if="saving" class="h-4 w-4 animate-spin" />{{ borrowing ? 'Nhập kho & lưu phiếu' : 'Xuất kho & lưu phiếu' }}</button>
        </div>
    </template>
</BaseModal>
</template>
