<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { toast } from 'vue-sonner'
import { Loader2 } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import { formatMoney } from '@/utils/format'
import ScanPicker from './ScanPicker.vue'
import ImeiChecklist from './ImeiChecklist.vue'
import { fetchImeis, fetchProductOption, isImeiProduct, splitCodes, variantLabel } from './loan'

/** Trả nợ vay / thu hồi hàng cho mượn: bằng tiền hoặc bằng hàng (đúng IMEI, đúng biến thể). */
const props = defineProps({ doc: { type: Object, required: true }, partyName: { type: String, default: '' } })
const emit = defineEmits(['close', 'saved'])

const borrowing = computed(() => props.doc.kind === 'borrow')
const remaining = computed(() => Math.max(0, Math.round((Number(props.doc.total_amount) - Number(props.doc.settled_amount)) * 100) / 100))
const form = reactive({ method: 'cash', amount: remaining.value, note: '', picked: null, variant_id: '', quantity: 1, codes: '', imei_ids: [], imeis: [] })
const saving = ref(false)

// Gợi ý nhanh: các mặt hàng có trong phiếu.
const chips = computed(() => {
    const map = new Map()
    for (const item of props.doc.items || []) {
        const key = `${item.product_id}-${item.variant_id || ''}`
        if (item.product && !map.has(key)) map.set(key, { key, product: item.product, variant: item.variant, variant_id: item.variant_id, unit: Number(item.unit_amount) })
    }
    return [...map.values()]
})
const isImei = computed(() => isImeiProduct(form.picked))
const variant = computed(() => form.picked?.variants?.find(v => v.id === Number(form.variant_id)))
const imeiChoices = computed(() => form.imeis.filter(i => !form.variant_id || !i.variant_id || Number(i.variant_id) === Number(form.variant_id)))
const count = computed(() => (!form.picked ? 0 : isImei.value ? (borrowing.value ? form.imei_ids.length : splitCodes(form.codes).length) : Number(form.quantity || 0)))
// Giá trị mỗi đơn vị: đúng mặt hàng trong phiếu thì theo giá lúc lập phiếu, hàng khác thì theo giá vốn.
const unitValue = computed(() => {
    if (!form.picked) return 0
    const same = chips.value.find(c => Number(c.product.id) === Number(form.picked.product_id) && Number(c.variant_id || 0) === Number(form.variant_id || 0))
    return same ? same.unit : Number(variant.value?.cost_price || form.picked.cost_price || 0)
})
const goodsValue = computed(() => unitValue.value * count.value)
watch([goodsValue, () => form.method], () => {
    form.amount = form.method === 'product' && goodsValue.value > 0 ? Math.min(remaining.value, goodsValue.value) : remaining.value
})

async function pick(option, variantId = null) {
    Object.assign(form, { picked: option || null, variant_id: variantId || option?.matched_variant_id || '', quantity: 1, codes: '', imei_ids: [], imeis: [] })
    if (!option || !borrowing.value || !isImeiProduct(option)) return
    const data = await fetchImeis(option.product_id)
    if (form.picked?.product_id === option.product_id) form.imeis = data
}
async function pickChip(chip) {
    const option = await fetchProductOption(chip.product)
    if (!option) return toast.error('Không tìm thấy sản phẩm (có thể đã ngừng bán).')
    pick(option, chip.variant_id)
}
function addCode(code) {
    const value = String(code || '').trim()
    const list = splitCodes(form.codes)
    if (value && !list.some(c => c.toLowerCase() === value.toLowerCase())) form.codes = [...list, value].join('\n') + '\n'
}

function problem() {
    const amount = Number(form.amount || 0)
    if (amount <= 0 || amount > remaining.value + 0.005) return `Giá trị trừ nợ phải từ 1 đến ${formatMoney(remaining.value)}.`
    if (form.method !== 'product') return ''
    if (!form.picked) return 'Chọn sản phẩm giao / nhận.'
    if (form.picked.variants?.length && !form.variant_id) return 'Chọn biến thể.'
    if (count.value < 1) return isImei.value ? 'Chọn / quét IMEI.' : 'Nhập số lượng.'
    if (borrowing.value && !isImei.value) {
        const stock = Number((variant.value || form.picked).stock || 0)
        if (count.value > stock) return `Trong kho chỉ còn ${stock}.`
    }
    return ''
}
function submit() {
    const error = problem()
    if (error) return toast.error(error)
    const goods = form.method === 'product'
    saving.value = true
    router.post(route('trade-adjustments.loans.settle', props.doc.id), {
        method: form.method, amount: Number(form.amount), note: form.note || undefined,
        product_id: goods ? form.picked.product_id : undefined,
        variant_id: goods ? form.variant_id || undefined : undefined,
        quantity: goods && !isImei.value ? Number(form.quantity) : undefined,
        imei_ids: goods && isImei.value && borrowing.value ? form.imei_ids : undefined,
        codes: goods && isImei.value && !borrowing.value ? splitCodes(form.codes) : undefined,
    }, {
        preserveScroll: true,
        onSuccess: () => { toast.success('Đã ghi nhận'); emit('saved') },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể ghi nhận'),
        onFinish: () => { saving.value = false },
    })
}
</script>

<template>
<BaseModal :title="`${borrowing ? 'Trả hàng đã vay' : 'Thu hồi hàng cho mượn'} · ${doc.code}`" size="md" @close="emit('close')">
    <div class="space-y-3">
        <div class="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2 text-sm">
            <span class="text-slate-600">{{ borrowing ? `Còn nợ ${partyName}` : `${partyName} còn nợ` }}</span>
            <b class="text-rose-700">{{ formatMoney(remaining) }}</b>
        </div>

        <div class="grid grid-cols-3 gap-1.5">
            <button v-for="m in [{ id: 'cash', label: 'Tiền mặt' }, { id: 'bank', label: 'Chuyển khoản' }, { id: 'product', label: 'Bằng sản phẩm' }]" :key="m.id" type="button" class="rounded-lg border px-2 py-2 text-sm font-semibold" :class="form.method === m.id ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600'" @click="form.method = m.id">{{ m.label }}</button>
        </div>

        <template v-if="form.method === 'product'">
            <div v-if="chips.length" class="space-y-1">
                <div class="text-xs font-medium text-slate-500">Hàng trong phiếu (bấm để chọn, hoặc tìm hàng khác bên dưới)</div>
                <div class="flex flex-wrap gap-1.5">
                    <button v-for="c in chips" :key="c.key" type="button" class="rounded-full border border-slate-200 px-3 py-1 text-xs font-medium text-slate-700 hover:border-indigo-400" @click="pickChip(c)">{{ c.product.name }}<template v-if="c.variant"> · {{ variantLabel(c.variant) }}</template></button>
                </div>
            </div>
            <ScanPicker :model-value="form.picked" scope="product" :with-imei-products="true" placeholder="Quét mã vạch / SKU hoặc gõ tên sản phẩm…" @select="o => pick(o)" />

            <template v-if="form.picked">
                <label v-if="form.picked.variants?.length" class="block text-xs font-medium text-slate-600">Biến thể
                    <select v-model="form.variant_id" class="mt-1 w-full rounded-lg border-slate-300 text-sm" @change="form.imei_ids = []"><option value="">Chọn biến thể</option><option v-for="v in form.picked.variants" :key="v.id" :value="v.id">{{ v.label }} · tồn {{ v.stock }}</option></select>
                </label>
                <template v-if="isImei">
                    <div v-if="borrowing" class="text-xs font-medium text-slate-600">Máy giao trả (trừ kho)<div class="mt-1 font-normal"><ImeiChecklist v-model="form.imei_ids" :options="imeiChoices" /></div></div>
                    <div v-else class="text-xs font-medium text-slate-600">IMEI nhận về (nhập kho)
                        <div class="mt-1 flex items-start gap-1">
                            <textarea v-model="form.codes" rows="3" autocomplete="off" class="min-w-0 flex-1 rounded-lg border-slate-300 font-mono text-sm" placeholder="Quét hoặc nhập IMEI, mỗi dòng một máy…"></textarea>
                            <BarcodeCameraButton continuous @scanned="addCode" />
                        </div>
                    </div>
                </template>
                <label v-else class="block text-xs font-medium text-slate-600">Số lượng {{ borrowing ? 'giao trả (trừ kho)' : 'nhận về (nhập kho)' }}<input v-model.number="form.quantity" type="number" min="1" class="mt-1 w-32 rounded-lg border-slate-300 text-sm"></label>
                <p class="text-xs text-slate-500">Giá trị hàng: {{ count }} × {{ formatMoney(unitValue) }} = <b>{{ formatMoney(goodsValue) }}</b></p>
            </template>
        </template>

        <label class="block text-sm font-medium text-slate-700">Giá trị trừ vào nợ
            <input v-model.number="form.amount" type="number" min="0" :max="remaining" class="mt-1 w-full rounded-lg border-slate-300 text-right text-base font-bold">
            <span class="text-xs font-normal text-slate-400">Còn lại sau lần này: {{ formatMoney(Math.max(0, remaining - Number(form.amount || 0))) }}</span>
        </label>
        <label class="block text-sm font-medium text-slate-700">Ghi chú<input v-model="form.note" class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal"></label>
        <p class="text-xs text-slate-500">Không ghi doanh thu. Chỉ phần chênh lệch giữa giá trị trừ nợ và giá vốn hàng được tính vào lãi / lỗ.</p>
    </div>

    <template #footer>
        <div class="flex justify-end gap-2">
            <button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700" @click="emit('close')">Đóng</button>
            <button type="button" :disabled="saving" class="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60" @click="submit"><Loader2 v-if="saving" class="h-4 w-4 animate-spin" />Xác nhận</button>
        </div>
    </template>
</BaseModal>
</template>
