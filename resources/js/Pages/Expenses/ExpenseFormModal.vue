<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Banknote, Clock, CreditCard, Gauge, Landmark } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'
import FormattedNumberInput from '@/Components/UI/FormattedNumberInput.vue'
import { categoryLabels, defaultDescription, isMeterCategory, meterUnit, num, fmtNum } from './expenseMeta'

const props = defineProps({
    expense: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
    utilityRates: { type: Object, default: () => ({}) },
    unpaidRecurringExpenses: { type: Array, default: () => [] },
    defaultDate: { type: String, required: true },
})
const emit = defineEmits(['close'])

const editing = computed(() => !!props.expense)
const isPending = computed(() => !props.expense || props.expense.status === 'pending')
// Phiếu cũ có thể mang loại cũ (vd. "Điện, nước") — vẫn cho hiện trong ô chọn khi sửa.
const categoryOptions = computed(() => {
    const list = [...props.categories]
    if (props.expense && !list.includes(props.expense.category)) list.push(props.expense.category)
    return list
})

const methods = [
    { value: 'cash', label: 'Tiền mặt', icon: Banknote },
    { value: 'bank', label: 'Chuyển khoản', icon: Landmark },
    { value: 'card', label: 'Ví / Thẻ', icon: CreditCard },
]

const e = props.expense
const form = useForm({
    // Tạo mới: mặc định thanh toán luôn (tiền mặt). Khi sửa giữ nguyên hình thức đã lưu.
    pay_now: !e,
    payment_method: e ? (e.payment_method || '') : 'cash',
    category: e?.category || 'other',
    expense_date: e?.expense_date ? String(e.expense_date).slice(0, 10) : props.defaultDate,
    description: e?.description || (e ? '' : defaultDescription('other', props.defaultDate)),
    amount: e ? String(Math.round(Number(e.amount))) : '',
    recipient: e?.recipient || '',
    note: e?.note || '',
    meter_old_index: e?.meter_old_index ?? '',
    meter_new_index: e?.meter_new_index ?? '',
    unit_price: e?.unit_price ? Number(e.unit_price) : '',
    save_rate: true,
})

// Tạo mới: nội dung tự điền theo loại + tháng, cho tới khi người dùng tự gõ.
let descTouched = !!e
const autoDescription = () => {
    if (!descTouched) form.description = defaultDescription(form.category, form.expense_date)
}
watch(() => [form.category, form.expense_date], autoDescription)

const meterOn = computed(() => isMeterCategory(form.category))
const unit = computed(() => meterUnit(form.category))
const consumption = computed(() => Math.max(0, num(form.meter_new_index) - num(form.meter_old_index)))

const normalizeText = value => String(value || '').toLocaleLowerCase('vi').replace(/đ/g, 'd').normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim()
const expenseSuggestions = computed(() => {
    if (editing.value) return []
    const query = normalizeText(form.description)
    const terms = query.split(/[^a-z0-9]+/).filter(Boolean)
    return props.unpaidRecurringExpenses
        .filter(item => {
            if (item.category === form.category) return true
            if (!terms.length) return false
            const name = normalizeText(item.description)
            const words = name.split(/[^a-z0-9]+/).filter(Boolean)
            return terms.every(term => words.some(word => word.includes(term) || term.includes(word)))
        })
        .slice(0, 5)
})

const applyExpenseSuggestion = item => {
    form.category = item.category
    form.description = item.description
    descTouched = true
    form.amount = String(Math.round(Number(item.amount) || 0))
    form.recipient = item.recipient || ''
    form.note = item.note || ''
    if (item.payment_method) form.payment_method = item.payment_method
}

// Chọn Điện/Nước khi tạo mới: điền sẵn chỉ số cũ và đơn giá lưu lần trước.
const loadRate = () => {
    const rate = props.utilityRates?.[form.category]
    if (!rate) return
    form.meter_old_index = rate.last_index
    form.meter_new_index = ''
    form.unit_price = Number(rate.unit_price)
}
watch(() => form.category, () => {
    if (editing.value && props.expense.category === form.category) return
    if (meterOn.value) { loadRate(); form.amount = '' }
})
if (!editing.value && meterOn.value) loadRate()

// Tiền = tiêu thụ × đơn giá.
const recalc = () => {
    const total = Math.round(consumption.value * num(form.unit_price))
    form.amount = total > 0 ? String(total) : ''
}

const submit = () => {
    const options = { preserveScroll: true, onFinish: () => { if (form.wasSuccessful) emit('close') } }
    if (editing.value) {
        form.transform(({ pay_now, ...data }) => data).put(route('expenses.update', props.expense.id), options)
    } else {
        form.transform(data => ({ ...data, payment_method: data.pay_now ? data.payment_method : null })).post(route('expenses.store'), options)
    }
}
</script>

<template>
    <BaseModal :title="editing ? 'Chỉnh sửa khoản chi' : 'Thêm khoản chi mới'" size="md" @close="emit('close')">
        <form class="space-y-4" @submit.prevent="submit">
            <p v-if="!editing" class="-mt-1 text-xs text-slate-500">Khoản chi mới sẽ được lưu ở trạng thái <span class="font-semibold text-amber-600">Chờ thanh toán</span></p>

            <div class="grid grid-cols-2 gap-3">
                <label class="text-xs font-semibold text-slate-700">Ngày ghi nhận *
                    <input v-model="form.expense_date" type="date" required class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                    <small class="text-rose-600">{{ form.errors.expense_date }}</small>
                </label>
                <label class="text-xs font-semibold text-slate-700">Loại chi phí *
                    <select v-model="form.category" class="mt-1 w-full rounded-xl border-slate-200 bg-white text-sm font-medium">
                        <option v-for="item in categoryOptions" :key="item" :value="item">{{ categoryLabels[item] || item }}{{ isMeterCategory(item) ? ' (Tính công tơ)' : '' }}</option>
                    </select>
                    <small class="text-rose-600">{{ form.errors.category }}</small>
                </label>
            </div>

            <label class="block text-xs font-semibold text-slate-700">Nội dung chi *
                <input v-model="form.description" required @input="descTouched = true" maxlength="255" placeholder="VD: Tiền điện tháng 12, Mua vật tư đóng gói..." class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                <small class="text-rose-600">{{ form.errors.description }}</small>
            </label>

            <div v-if="expenseSuggestions.length" class="-mt-2 rounded-xl border border-amber-200 bg-amber-50/70 p-3">
                <p class="mb-2 text-xs font-semibold text-amber-900">Lịch chi phí cố định chưa thanh toán{{ form.category ? ` · ${categoryLabels[form.category] || form.category}` : '' }}</p>
                <div class="space-y-1.5">
                    <button v-for="item in expenseSuggestions" :key="item.id" type="button" class="flex w-full items-center justify-between gap-3 rounded-lg border border-amber-100 bg-white px-3 py-2 text-left transition hover:border-amber-300 hover:bg-amber-50" @click="applyExpenseSuggestion(item)">
                        <span class="min-w-0">
                            <span class="block truncate text-xs font-semibold text-slate-800">{{ item.description }}</span>
                            <span class="block text-[11px] text-slate-500">{{ categoryLabels[item.category] || item.category }}<template v-if="item.recipient"> · {{ item.recipient }}</template></span>
                        </span>
                        <span class="shrink-0 text-xs font-bold text-amber-800">{{ fmtNum(item.amount) }} ₫</span>
                    </button>
                </div>
            </div>

            <!-- Tính theo chỉ số công tơ (chỉ hiện khi chọn Điện hoặc Nước) -->
            <div v-if="meterOn" class="space-y-3 rounded-xl border border-sky-200/80 bg-sky-50/70 p-4">
                <div class="flex items-center justify-between">
                    <span class="flex items-center gap-1.5 text-xs font-bold text-sky-900"><Gauge :size="16" class="text-sky-600" />{{ form.category === 'water' ? 'Tính chỉ số đồng hồ nước' : 'Tính chỉ số công tơ điện' }}</span>
                    <span class="rounded bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-800">Đơn vị: {{ unit }}</span>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <label class="text-[11px] font-semibold text-slate-600">Chỉ số cũ (Đầu kỳ)
                        <input v-model="form.meter_old_index" type="number" min="0" step="1" class="mt-1 w-full rounded-xl border-sky-200 bg-white text-sm font-medium text-slate-700" @input="recalc" />
                        <small class="text-rose-600">{{ form.errors.meter_old_index }}</small>
                    </label>
                    <label class="text-[11px] font-semibold text-slate-600">Chỉ số mới (Cuối kỳ) *
                        <input v-model="form.meter_new_index" type="number" min="0" step="1" placeholder="Nhập số mới..." class="mt-1 w-full rounded-xl border-sky-300 bg-white text-sm font-bold text-slate-900" @input="recalc" />
                        <small class="text-rose-600">{{ form.errors.meter_new_index }}</small>
                    </label>
                </div>
                <div class="grid grid-cols-2 items-end gap-3">
                    <label class="text-[11px] font-semibold text-slate-600">Đơn giá (VNĐ)
                        <input v-model="form.unit_price" type="number" min="0" step="any" class="mt-1 w-full rounded-xl border-sky-200 bg-white text-sm font-medium" @input="recalc" />
                    </label>
                    <div class="flex items-center justify-between rounded-xl border border-sky-200/80 bg-white px-3 py-2">
                        <span class="text-xs text-slate-500">Tiêu thụ:</span>
                        <span class="text-sm font-bold text-sky-700">{{ fmtNum(consumption) }} {{ unit }}</span>
                    </div>
                </div>
                <label v-if="!editing" class="flex cursor-pointer select-none items-center gap-2 pt-1">
                    <input v-model="form.save_rate" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-sky-600" />
                    <span class="text-xs font-medium text-slate-700">Lưu đơn giá này làm mặc định cho lần sau</span>
                </label>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <label class="text-xs font-semibold text-slate-700">Số tiền phải trả (VNĐ) *
                    <FormattedNumberInput v-model="form.amount" placeholder="VD: 500.000" class="mt-1 w-full rounded-xl border-slate-200 text-sm font-bold text-rose-600" />
                    <small class="text-rose-600">{{ form.errors.amount }}</small>
                </label>
                <label class="text-xs font-semibold text-slate-700">Người nhận / NCC
                    <input v-model="form.recipient" maxlength="150" placeholder="VD: Cô Xoan, Điện lực..." class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                </label>
            </div>

            <label class="block text-xs font-semibold text-slate-700">Ghi chú
                <textarea v-model="form.note" rows="2" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
            </label>

            <!-- Tạo mới: thanh toán ngay (mặc định bật) -->
            <div v-if="!editing" class="space-y-2.5 rounded-xl border border-emerald-200/70 bg-emerald-50/50 px-3.5 py-3">
                <label class="flex cursor-pointer items-center gap-2 text-xs font-bold text-emerald-800">
                    <input v-model="form.pay_now" type="checkbox" class="rounded border-emerald-400 text-emerald-600" />
                    Thanh toán ngay
                </label>
                <template v-if="form.pay_now">
                    <div class="grid grid-cols-3 gap-2.5">
                        <label v-for="method in methods" :key="method.value" class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border border-slate-200 bg-white p-2.5 transition hover:bg-slate-50 has-[:checked]:border-emerald-600 has-[:checked]:bg-emerald-50 has-[:checked]:text-emerald-800">
                            <input v-model="form.payment_method" type="radio" :value="method.value" class="sr-only" />
                            <component :is="method.icon" :size="16" />
                            <span class="text-xs font-semibold">{{ method.label }}</span>
                        </label>
                    </div>
                    <small class="text-rose-600">{{ form.errors.payment_method }}</small>
                </template>
                <p v-else class="flex items-center gap-1.5 text-xs font-medium text-amber-800"><Clock :size="14" class="text-amber-600" />Phiếu sẽ ở trạng thái Chờ thanh toán.</p>
            </div>

            <div v-else-if="isPending" class="flex items-center justify-between rounded-xl border border-amber-200/70 bg-amber-50/80 px-3.5 py-2.5 text-xs">
                <span class="flex items-center gap-1.5 font-medium text-amber-800"><Clock :size="16" class="text-amber-600" />Trạng thái phiếu chi:</span>
                <span class="rounded-full bg-amber-100 px-2.5 py-0.5 font-bold text-amber-700">Chờ thanh toán</span>
            </div>

            <div class="flex items-center justify-end gap-2 pt-1">
                <ActionButton type="submit" :disabled="form.processing">{{ editing ? 'Lưu thay đổi' : (form.pay_now ? 'Lưu & thanh toán' : 'Lưu phiếu chi') }}</ActionButton>
            </div>
        </form>
    </BaseModal>
</template>
