<script setup>
import { showPaymentResult } from '@/utils/paymentResult'
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Banknote, Check, CircleCheck, Coins, CreditCard, Landmark, TriangleAlert, Wallet, Zap } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import FormattedNumberInput from '@/Components/UI/FormattedNumberInput.vue'
import { formatMoney } from '@/utils/format'
import { categoryBadge, categoryLabels, isMeterCategory, meterUnit, localToday, num, fmtNum } from './expenseMeta'

// target = { type: 'expense' | 'recurring', row }
const props = defineProps({
    target: { type: Object, required: true },
    period: { type: String, required: true },
})
const emit = defineEmits(['close'])

const row = props.target.row
const isRecurring = props.target.type === 'recurring'
const isMeter = isRecurring && row.calc_type === 'meter'
const unit = meterUnit(row.category)
const title = isRecurring ? `${row.description} (Kỳ T${Number(props.period.slice(5))}/${props.period.slice(0, 4)})` : row.description
const methods = [
    { value: 'cash', label: 'Tiền mặt', icon: Banknote },
    { value: 'bank', label: 'Chuyển khoản', icon: Landmark },
    { value: 'card', label: 'Ví / Thẻ', icon: CreditCard },
]

const form = useForm({
    payment_method: row.payment_method && isRecurring ? row.payment_method : 'cash',
    paid_amount: isMeter ? '' : String(Math.round(Number(row.amount))),
    paid_date: localToday(),
    note: '',
    new_index: '',
    unit_price: isMeter ? Number(row.unit_price) || 0 : '',
    save_rate: true,
})

const oldIndex = isMeter ? Number(row.last_index) || 0 : 0
const consumption = computed(() => Math.max(0, num(form.new_index) - oldIndex))
const required = computed(() => (isMeter ? Math.round(consumption.value * num(form.unit_price)) : Number(row.amount) || 0))
const diff = computed(() => num(form.paid_amount) - required.value)

// Chốt số mới → tự tính tiền phải trả và điền sẵn số tiền thực đưa.
const recalc = () => { form.paid_amount = required.value > 0 ? String(required.value) : '' }

const balance = computed(() => {
    if (required.value === 0 && num(form.paid_amount) === 0) return { tone: 'slate', text: 'Vui lòng nhập chỉ số mới hoặc số tiền thanh toán', value: '0 ₫' }
    if (diff.value === 0) return { tone: 'emerald', text: 'Thanh toán đủ 100% hóa đơn', value: '0 ₫', icon: CircleCheck }
    if (diff.value > 0) return { tone: 'blue', text: 'Tiền thối lại (Tiền thừa)', value: `+ ${formatMoney(diff.value)}`, icon: Coins }
    return { tone: 'amber', text: 'Trả thiếu (Còn nợ lại)', value: formatMoney(Math.abs(diff.value)), icon: TriangleAlert }
})
const tones = {
    slate: 'bg-slate-100 text-slate-600 border-slate-200',
    emerald: 'bg-emerald-50 text-emerald-800 border-emerald-200/80',
    blue: 'bg-blue-50 text-blue-800 border-blue-200/80',
    amber: 'bg-amber-50 text-amber-800 border-amber-200/80',
}

const clientError = ref('')
const submit = () => {
    clientError.value = ''
    if (isMeter && num(form.new_index) <= oldIndex) {
        clientError.value = `Chỉ số mới phải lớn hơn chỉ số cũ (${fmtNum(oldIndex)})!`
        return
    }
    const options = { preserveScroll: true, onFinish: () => {
        if (!form.wasSuccessful) return
        showPaymentResult({ paid: num(form.paid_amount), change: Math.max(0, diff.value), debt: Math.max(0, -diff.value) })
        emit('close')
    } }
    if (isRecurring) {
        form.transform(data => ({ ...data, period: props.period, new_index: isMeter ? data.new_index : null, unit_price: isMeter ? data.unit_price : null }))
            .post(route('expenses.recurring.paid', row.id), options)
    } else {
        form.transform(data => ({ payment_method: data.payment_method, paid_amount: data.paid_amount, paid_date: data.paid_date, note: data.note }))
            .post(route('expenses.pay', row.id), options)
    }
}
</script>

<template>
    <BaseModal title="Xác nhận thanh toán chi phí" size="md" header-class="!bg-emerald-600 !text-white" @close="emit('close')">
        <form class="space-y-4" @submit.prevent="submit">
            <!-- Tóm tắt khoản chi -->
            <div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200/80 bg-slate-50 p-3.5">
                <div class="min-w-0">
                    <span class="rounded border px-2 py-0.5 text-[11px] font-semibold" :class="categoryBadge[row.category] || categoryBadge.other">{{ categoryLabels[row.category] || row.category }}</span>
                    <h4 class="mt-1 break-words text-sm font-bold text-slate-900">{{ title }}</h4>
                    <p class="mt-0.5 text-xs text-slate-500">Người nhận: {{ row.recipient || '—' }}</p>
                </div>
                <div class="shrink-0 text-right">
                    <span class="block text-[11px] text-slate-500">Tổng cần thanh toán</span>
                    <span class="text-lg font-bold text-rose-600">{{ formatMoney(required) }}</span>
                </div>
            </div>

            <!-- Chốt chỉ số công tơ khi thanh toán lịch Điện / Nước -->
            <div v-if="isMeter" class="space-y-3 rounded-xl border border-sky-200 bg-sky-50/80 p-4">
                <div class="flex items-center justify-between">
                    <span class="flex items-center gap-1.5 text-xs font-bold text-sky-900"><Zap :size="16" class="text-sky-600" />Chốt chỉ số {{ row.category === 'water' ? 'nước' : 'điện' }} kỳ này</span>
                    <span class="rounded bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-800">{{ unit }}</span>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <label class="text-[11px] font-semibold text-slate-600">Chỉ số cũ (Kỳ trước)
                        <input :value="oldIndex" readonly class="mt-1 w-full cursor-not-allowed rounded-xl border-slate-200 bg-slate-100 text-sm font-semibold text-slate-600" />
                    </label>
                    <label class="text-[11px] font-semibold text-slate-700">Chỉ số mới hiện tại *
                        <input v-model="form.new_index" type="number" min="0" step="1" placeholder="Nhập số mới..." class="mt-1 w-full rounded-xl border-sky-400 bg-white text-sm font-bold text-slate-900" @input="recalc" />
                    </label>
                </div>
                <div class="grid grid-cols-2 items-end gap-3">
                    <label class="text-[11px] font-semibold text-slate-600">Đơn giá (VNĐ)
                        <input v-model="form.unit_price" type="number" min="0" step="any" class="mt-1 w-full rounded-xl border-sky-200 bg-white text-sm font-semibold" @input="recalc" />
                    </label>
                    <div class="flex items-center justify-between rounded-xl border border-sky-200 bg-white px-3 py-2">
                        <span class="text-xs text-slate-500">Tiêu thụ:</span>
                        <span class="text-sm font-bold text-sky-700">{{ fmtNum(consumption) }} {{ unit }}</span>
                    </div>
                </div>
                <label class="flex cursor-pointer select-none items-center gap-2">
                    <input v-model="form.save_rate" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-sky-600" />
                    <span class="text-xs font-medium text-slate-700">Lưu đơn giá & chỉ số làm đầu kỳ sau</span>
                </label>
                <p v-if="clientError || form.errors.new_index || form.errors.unit_price" class="text-xs font-semibold text-rose-600">{{ clientError || form.errors.new_index || form.errors.unit_price }}</p>
            </div>

            <!-- Phương thức thanh toán -->
            <div>
                <span class="mb-1.5 block text-xs font-semibold text-slate-700">Phương thức thanh toán *</span>
                <div class="grid grid-cols-3 gap-2.5">
                    <label v-for="method in methods" :key="method.value" class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border border-slate-200 p-2.5 transition hover:bg-slate-50 has-[:checked]:border-emerald-600 has-[:checked]:bg-emerald-50/60 has-[:checked]:text-emerald-800">
                        <input v-model="form.payment_method" type="radio" :value="method.value" class="sr-only" />
                        <component :is="method.icon" :size="16" />
                        <span class="text-xs font-semibold">{{ method.label }}</span>
                    </label>
                </div>
                <small class="text-rose-600">{{ form.errors.payment_method }}</small>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <label class="text-xs font-semibold text-slate-700">Số tiền thực đưa (VNĐ) *
                    <FormattedNumberInput v-model="form.paid_amount" class="mt-1 w-full rounded-xl border-slate-300 text-sm font-bold text-slate-900" />
                    <small class="text-rose-600">{{ form.errors.paid_amount }}</small>
                </label>
                <label class="text-xs font-semibold text-slate-700">Ngày thanh toán *
                    <input v-model="form.paid_date" type="date" required class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                    <small class="text-rose-600">{{ form.errors.paid_date }}</small>
                </label>
            </div>

            <!-- Chênh lệch: trả đủ / tiền thừa / còn nợ -->
            <div class="flex items-center justify-between rounded-xl border px-3.5 py-2.5 text-xs font-medium" :class="tones[balance.tone]">
                <span class="flex items-center gap-1.5"><component :is="balance.icon" v-if="balance.icon" :size="16" />{{ balance.text }}</span>
                <span class="font-bold">{{ balance.value }}</span>
            </div>

            <label class="block text-xs font-semibold text-slate-700">Ghi chú / Mã giao dịch (Tùy chọn)
                <input v-model="form.note" maxlength="2000" placeholder="VD: CK VCB FT26345..., Đã nhận biên lai..." class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
            </label>
            <p v-if="form.errors.period" class="text-xs font-semibold text-rose-600">{{ form.errors.period }}</p>

            <div class="flex items-center justify-end gap-2 pt-1">
                <button type="submit" :disabled="form.processing" class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 disabled:opacity-50"><Check :size="16" />Hoàn tất thanh toán</button>
            </div>
        </form>
    </BaseModal>
</template>
