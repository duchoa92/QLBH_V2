<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Gauge } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'
import FormattedNumberInput from '@/Components/UI/FormattedNumberInput.vue'
import { categoryLabels, isMeterCategory, meterUnit, localToday } from './expenseMeta'

const props = defineProps({
    schedule: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
    utilityRates: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close'])

const editing = computed(() => !!props.schedule)
const categoryOptions = computed(() => {
    const list = [...props.categories]
    if (props.schedule && !list.includes(props.schedule.category)) list.push(props.schedule.category)
    return list
})
const intervalOptions = [
    { value: 1, label: 'Hàng tháng' },
    { value: 2, label: '2 tháng / lần' },
    { value: 3, label: 'Hàng quý (3 tháng / lần)' },
    { value: 4, label: '4 tháng / lần' },
    { value: 6, label: '6 tháng / lần' },
    { value: 12, label: 'Hàng năm' },
    { value: 24, label: '2 năm / lần' },
    { value: 36, label: '3 năm / lần' },
    { value: 48, label: '4 năm / lần' },
]

const s = props.schedule
const form = useForm({
    description: s?.description || '',
    category: s?.category || 'rent',
    recipient: s?.recipient || '',
    due_day: s?.due_day || 15,
    interval_months: s?.interval_months || 1,
    start_month: s?.start_month || (s ? '' : localToday().slice(0, 7)),
    remind_days: s?.remind_days ?? 5,
    calc_type: s?.calc_type || 'fixed',
    amount: s && s.calc_type !== 'meter' ? String(Math.round(Number(s.amount))) : '',
    last_index: s?.last_index ?? '',
    unit_price: s?.unit_price ? Number(s.unit_price) : '',
    payment_method: s?.payment_method || 'cash',
    note: s?.note || '',
    is_active: s?.is_active ?? true,
})

const meterAllowed = computed(() => isMeterCategory(form.category))
const unit = computed(() => meterUnit(form.category))

// Chọn Điện/Nước: chuyển sang tính theo công tơ và điền sẵn chỉ số, đơn giá đang lưu.
watch(() => form.category, (category) => {
    if (isMeterCategory(category)) {
        form.calc_type = 'meter'
        const rate = props.utilityRates?.[category]
        if (rate && !(editing.value && props.schedule.category === category)) {
            form.last_index = rate.last_index
            form.unit_price = Number(rate.unit_price)
        }
    } else {
        form.calc_type = 'fixed'
    }
})
watch(() => form.interval_months, (value) => {
    if (Number(value) > 1 && !form.start_month) form.start_month = localToday().slice(0, 7)
})

const submit = () => {
    const options = { preserveScroll: true, onFinish: () => { if (form.wasSuccessful) emit('close') } }
    form.transform(data => ({
        ...data,
        amount: data.calc_type === 'meter' ? 0 : data.amount,
        last_index: data.calc_type === 'meter' ? data.last_index : null,
        unit_price: data.calc_type === 'meter' ? data.unit_price : null,
    }))
    if (editing.value) form.put(route('expenses.recurring.update', props.schedule.id), options)
    else form.post(route('expenses.recurring.store'), options)
}
</script>

<template>
    <BaseModal :title="editing ? 'Chỉnh sửa lịch chi phí định kỳ' : 'Thêm lịch chi phí định kỳ'" size="md" @close="emit('close')">
        <form class="space-y-4" @submit.prevent="submit">
            <label class="block text-xs font-semibold text-slate-700">Tên khoản chi định kỳ *
                <input v-model="form.description" required maxlength="255" placeholder="VD: Tiền thuê nhà, Tiền điện sinh hoạt..." class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                <small class="text-rose-600">{{ form.errors.description }}</small>
            </label>

            <div class="grid grid-cols-2 gap-3">
                <label class="text-xs font-semibold text-slate-700">Loại chi phí *
                    <select v-model="form.category" class="mt-1 w-full rounded-xl border-slate-200 bg-white text-sm">
                        <option v-for="item in categoryOptions" :key="item" :value="item">{{ categoryLabels[item] || item }}</option>
                    </select>
                    <small class="text-rose-600">{{ form.errors.category }}</small>
                </label>
                <label class="text-xs font-semibold text-slate-700">Người nhận
                    <input v-model="form.recipient" maxlength="150" placeholder="VD: Chủ nhà, Điện lực..." class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                </label>
            </div>

            <div class="grid grid-cols-3 gap-3">
                <label class="text-xs font-semibold text-slate-700">Ngày đến hạn *
                    <input v-model.number="form.due_day" type="number" min="1" max="31" required class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                    <small class="text-rose-600">{{ form.errors.due_day }}</small>
                </label>
                <label class="text-xs font-semibold text-slate-700">Chu kỳ lặp lại
                    <select v-model.number="form.interval_months" class="mt-1 w-full rounded-xl border-slate-200 bg-white text-sm">
                        <option v-for="option in intervalOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                </label>
                <label class="text-xs font-semibold text-slate-700">Nhắc trước (ngày)
                    <input v-model.number="form.remind_days" type="number" min="0" max="30" required class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                    <small class="text-rose-600">{{ form.errors.remind_days }}</small>
                </label>
            </div>

            <label v-if="form.interval_months > 1" class="block text-xs font-semibold text-slate-700">Tính chu kỳ từ tháng
                <input v-model="form.start_month" type="month" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
                <small class="text-slate-400">Mốc tháng quyết định tháng bắt đầu tính chu kỳ. Ví dụ hàng quý từ tháng 1 → T1, T4, T7, T10; chu kỳ nhiều năm sẽ lặp đúng tháng này sau mỗi 2, 3 hoặc 4 năm.</small>
                <small class="block text-rose-600">{{ form.errors.start_month }}</small>
            </label>

            <!-- Cách tính tiền -->
            <div class="space-y-2">
                <span class="block text-xs font-semibold text-slate-700">Cách tính tiền hàng kỳ</span>
                <div class="grid grid-cols-2 gap-2.5">
                    <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-200 p-2.5 hover:bg-slate-50 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/40">
                        <input v-model="form.calc_type" type="radio" value="fixed" class="text-blue-600" />
                        <span class="text-xs font-semibold text-slate-800">Số tiền cố định</span>
                    </label>
                    <label class="flex items-center gap-2 rounded-xl border border-slate-200 p-2.5 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/40" :class="meterAllowed ? 'cursor-pointer hover:bg-slate-50' : 'cursor-not-allowed opacity-50'">
                        <input v-model="form.calc_type" type="radio" value="meter" :disabled="!meterAllowed" class="text-blue-600" />
                        <span class="text-xs font-semibold text-slate-800">Theo chỉ số công tơ</span>
                    </label>
                </div>
                <small v-if="!meterAllowed" class="text-slate-400">Chỉ khoản Điện, Nước mới tính theo chỉ số công tơ.</small>
                <small class="block text-rose-600">{{ form.errors.calc_type }}</small>
            </div>

            <label v-if="form.calc_type === 'fixed'" class="block text-xs font-semibold text-slate-700">Số tiền dự kiến mỗi kỳ (VNĐ) *
                <FormattedNumberInput v-model="form.amount" placeholder="VD: 6.000.000" class="mt-1 w-full rounded-xl border-slate-200 text-sm font-bold text-slate-900" />
                <small class="text-rose-600">{{ form.errors.amount }}</small>
            </label>

            <div v-else class="space-y-3 rounded-xl border border-sky-200/80 bg-sky-50/70 p-3.5">
                <div class="flex items-center gap-1.5 text-xs font-bold text-sky-900"><Gauge :size="14" class="text-sky-600" />Cấu hình công tơ & đơn giá lưu mặc định</div>
                <div class="grid grid-cols-2 gap-3">
                    <label class="text-[11px] font-semibold text-slate-600">Chỉ số đầu kỳ hiện tại *
                        <input v-model="form.last_index" type="number" min="0" step="1" placeholder="VD: 1420" class="mt-1 w-full rounded-xl border-sky-200 bg-white text-sm font-semibold" />
                        <small class="text-rose-600">{{ form.errors.last_index }}</small>
                    </label>
                    <label class="text-[11px] font-semibold text-slate-600">Đơn giá (đ/{{ unit }}) *
                        <input v-model="form.unit_price" type="number" min="0" step="any" placeholder="VD: 3500" class="mt-1 w-full rounded-xl border-sky-200 bg-white text-sm font-semibold" />
                        <small class="text-rose-600">{{ form.errors.unit_price }}</small>
                    </label>
                </div>
            </div>

            <label class="flex items-center gap-2 text-sm text-slate-700"><input v-model="form.is_active" type="checkbox" class="rounded border-slate-300" />Bật nhắc lịch này</label>
            <label class="block text-xs font-semibold text-slate-700">Ghi chú
                <textarea v-model="form.note" rows="2" class="mt-1 w-full rounded-xl border-slate-200 text-sm" />
            </label>

            <div class="flex items-center justify-end gap-2 pt-1">
                <ActionButton type="submit" variant="info" :disabled="form.processing">Lưu lịch định kỳ</ActionButton>
            </div>
        </form>
    </BaseModal>
</template>
