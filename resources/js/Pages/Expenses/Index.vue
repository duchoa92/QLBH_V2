<script setup>
import { computed, ref, watch } from 'vue'
import { useUrlView } from '@/Composables/useUrlState'
import { router, usePage } from '@inertiajs/vue3'
import { ArrowUpRight, BellRing, Calendar, CalendarClock, ChevronLeft, ChevronRight, CircleAlert, CircleCheck, Clock, Gauge, Plus, Receipt, SquarePen, Trash2, Wallet, Banknote, Landmark, CreditCard } from 'lucide-vue-next'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import BaseModal from '@/Components/UI/BaseModal.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'
import BaseTable from '@/Components/UI/BaseTable.vue'
import ListToolbar from '@/Components/UI/ListToolbar.vue'
import HighlightText from '@/Components/UI/HighlightText.vue'
import ListFilterSelect from '@/Components/UI/ListFilterSelect.vue'
import { formatMoney } from '@/utils/format'
import { useLiveList } from '@/Composables/useLiveList'
import ExpenseDetailModal from './ExpenseDetailModal.vue'
import ExpenseFormModal from './ExpenseFormModal.vue'
import ScheduleFormModal from './ScheduleFormModal.vue'
import PaymentModal from './PaymentModal.vue'
import { categoryBadge, categoryLabels, paymentLabels, meterUnit, meterDetail, fmtDay, fmtNum, localToday } from './expenseMeta'

defineOptions({ layout: AdminLayout })
const props = defineProps({
    expenses: Object,
    filters: Object,
    summary: Object,
    categories: Array,
    legacyCategories: { type: Array, default: () => [] },
    utilityRates: { type: Object, default: () => ({}) },
    canManage: Boolean,
    recurringExpenses: { type: Array, default: () => [] },
})
const page = usePage()

const month = ref(props.filters.month)
const search = ref(props.filters.search || '')
const category = ref(props.filters.category || '')
const status = ref(props.filters.status || '')

const categoryOptions = computed(() => [
    { value: '', label: 'Tất cả danh mục' },
    ...[...(props.categories || []), ...(props.legacyCategories || [])].map(item => ({ value: item, label: categoryLabels[item] || item })),
])
const statusOptions = [
    { value: '', label: 'Mọi trạng thái' },
    { value: 'paid', label: 'Đã thanh toán' },
    { value: 'pending', label: 'Chờ thanh toán' },
]

// ---- Tháng đang xem (bộ chọn tháng kiểu < Tháng 12/2026 >) ----
const monthLabel = computed(() => `Tháng ${month.value.slice(5)}/${month.value.slice(0, 4)}`)
const changeMonth = (delta) => {
    const [y, m] = month.value.split('-').map(Number)
    const d = new Date(y, m - 1 + delta, 1)
    month.value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

// Tìm kiếm / lọc / sắp xếp bằng AJAX, không tải lại trang; kết quả được bôi vàng.
const list = useLiveList({
    props,
    dataKey: 'expenses',
    channels: ['expenses'],
    extraKeys: ['summary'],
    params: () => ({ month: month.value, search: search.value.trim(), category: category.value, status: status.value }),
})
const { data: expensesData, filters: filtersData, extras, loading } = list
const summaryData = extras.summary
watch(search, () => list.schedule())
watch([month, category, status], () => list.request())

// ---- Trạng thái các modal: mỗi modal tự đóng khi lưu thành công ----
const detail = ref(null)
const formOpen = ref(false)
const editing = ref(null)
const scheduleOpen = ref(false)
const editingSchedule = ref(null)
const payTarget = ref(null)
const reminderSchedule = ref(null)

const openCreate = () => { editing.value = null; formOpen.value = true }
const openEdit = (row) => { editing.value = row; formOpen.value = true }
const closeForm = () => { formOpen.value = false; editing.value = null }
const openSchedule = (row = null) => { editingSchedule.value = row; scheduleOpen.value = true }
const closeSchedule = () => { scheduleOpen.value = false; editingSchedule.value = null }
const openPay = (type, row) => { payTarget.value = { type, row } }
const closePay = () => { payTarget.value = null }

const remove = (row) => {
    if (confirm(`Xóa khoản chi “${row.description}”?`)) router.delete(route('expenses.destroy', row.id), { preserveScroll: true })
}
const deleteSchedule = (row) => {
    if (confirm(`Xóa lịch nhắc “${row.description}”?`)) router.delete(route('expenses.recurring.destroy', row.id), { preserveScroll: true })
}

// ---- Mở nhanh lịch từ thông báo: ?open_schedule=ID ----
const openScheduleReminder = () => {
    const id = Number(new URL(window.location.href).searchParams.get('open_schedule'))
    reminderSchedule.value = id ? props.recurringExpenses.find(item => Number(item.id) === id) || null : null
}
const closeScheduleReminder = () => {
    reminderSchedule.value = null
    const url = new URL(window.location.href)
    if (!url.searchParams.has('open_schedule')) return
    url.searchParams.delete('open_schedule')
    router.visit(`${url.pathname}${url.search}`, { preserveState: true, preserveScroll: true, replace: true })
}
const reminderDueDate = computed(() => {
    if (!reminderSchedule.value || !month.value) return ''
    const [year, m] = month.value.split('-').map(Number)
    return new Date(year, m - 1, Math.min(Number(reminderSchedule.value.due_day), new Date(year, m, 0).getDate())).toLocaleDateString('vi-VN')
})
const payFromReminder = () => {
    const row = reminderSchedule.value
    closeScheduleReminder()
    openPay('recurring', row)
}
watch(() => page.url, openScheduleReminder, { immediate: true })
watch(() => props.recurringExpenses, openScheduleReminder)

// URL: ?view=new | edit:ID | detail:ID | schedule:new | schedule:ID
useUrlView({
    key: 'view',
    current: () => {
        if (detail.value) return `detail:${detail.value.id}`
        if (formOpen.value) return editing.value ? `edit:${editing.value.id}` : 'new'
        if (scheduleOpen.value) return editingSchedule.value ? `schedule:${editingSchedule.value.id}` : 'schedule:new'
        return null
    },
    restore: (value) => {
        const [kind, id] = String(value || '').split(':')
        const expense = id ? expensesData.value?.data?.find(item => String(item.id) === id) : null
        const schedule = id ? props.recurringExpenses?.find(item => String(item.id) === id) : null
        detail.value = null
        formOpen.value = false
        scheduleOpen.value = false
        if (value === 'new') openCreate()
        else if (kind === 'detail' && expense) detail.value = expense
        else if (kind === 'edit' && expense) openEdit(expense)
        else if (kind === 'schedule') openSchedule(id === 'new' ? null : schedule)
    },
})

// ---- KPI ----
const pendingSub = computed(() => {
    const s = summaryData.value || {}
    if (!s.pending_items) return { ok: true, text: 'Đã thanh toán toàn bộ chi phí kỳ này' }
    const meter = s.pending_meter_items ? ` (+ ${s.pending_meter_items} lịch điện/nước chờ chốt số)` : ''
    return { ok: false, text: `${s.pending_items} khoản chưa thanh toán${meter}` }
})

// ---- Bảng ----
const columns = [
    { key: 'expense_date', label: 'Ngày ghi nhận', sortable: true },
    { key: 'category', label: 'Loại chi phí', sortable: true },
    { key: 'description', label: 'Nội dung & Chi tiết', sortable: true },
    { key: 'recipient', label: 'Người nhận', sortable: true },
    { key: 'status', label: 'Trạng thái', sortable: true },
    { key: 'payment_method', label: 'Thanh toán' },
    { key: 'amount', label: 'Số tiền', sortable: true, class: 'text-right' },
]
const applySort = ({ field, order }) => list.request({ sort_by: field, sort_order: order })
const methodIcon = method => (method === 'bank' ? Landmark : method === 'cash' ? Banknote : CreditCard)

// ---- Lịch chi phí cố định ----
const intervalLabels = { 1: 'hàng tháng', 2: '2 tháng / lần', 3: 'hàng quý (3 tháng / lần)', 4: '4 tháng / lần', 6: '6 tháng / lần', 12: 'hàng năm' }
const cycleText = (row) => {
    const interval = Number(row.interval_months || 1)
    if (interval === 1) return 'hàng tháng'
    if (interval > 12) {
        const [year, month] = String(row.start_month || '').split('-')
        const monthLabel = month ? `tháng ${Number(month)}` : 'tháng bắt đầu'
        const startLabel = year && month ? `, từ ${month}/${year}` : ''
        return `${interval / 12} năm / lần (${monthLabel}${startLabel})`
    }
    const months = (row.due_months || []).map(v => `T${v}`).join(', ')
    const label = intervalLabels[interval] || `${interval} tháng / lần`
    return months ? `${label} (${months})` : label
}
// Số ngày còn lại tới hạn của kỳ đang xem (âm = quá hạn).
const daysLeft = (row) => {
    const [y, m] = month.value.split('-').map(Number)
    const due = new Date(y, m - 1, Math.min(Number(row.due_day), new Date(y, m, 0).getDate()))
    const today = new Date(); today.setHours(0, 0, 0, 0)
    return Math.round((due - today) / 86400000)
}
const dueTag = (row) => {
    if (!row.is_active || row.is_due_in_period === false || row.payments?.length) return null
    const left = daysLeft(row)
    if (left > 0) return { cls: 'bg-amber-50 text-amber-700 border-amber-200/80', text: `Còn ${left} ngày đến hạn` }
    if (left === 0) return { cls: 'bg-rose-50 text-rose-700 border-rose-200', text: 'Đến hạn hôm nay' }
    return { cls: 'bg-rose-50 text-rose-700 border-rose-200', text: `Quá hạn ${Math.abs(left)} ngày` }
}
const isPaidThisPeriod = row => !!row.payments?.length
const defaultDate = computed(() => (month.value === localToday().slice(0, 7) ? localToday() : `${month.value}-01`))
</script>

<template>
    <div class="space-y-5">
        <!-- Tiêu đề & bộ chọn tháng -->
        <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
            <div>
                <h1 class="text-xl font-bold tracking-tight text-slate-900 sm:text-2xl">Chi phí cố định & Vận hành</h1>
                <p class="mt-0.5 text-sm text-slate-500">Theo dõi các khoản chi thực tế và lịch thanh toán định kỳ tại cửa hàng</p>
            </div>
            <div class="inline-flex items-center self-start rounded-xl border border-slate-200 bg-white p-1 shadow-sm sm:self-auto">
                <button type="button" class="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900" title="Tháng trước" @click="changeMonth(-1)"><ChevronLeft :size="16" /></button>
                <div class="flex select-none items-center gap-2 px-3 py-1 text-sm font-semibold text-slate-800"><Calendar :size="16" class="text-emerald-600" />{{ monthLabel }}</div>
                <button type="button" class="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-900" title="Tháng sau" @click="changeMonth(1)"><ChevronRight :size="16" /></button>
            </div>
        </div>

        <!-- 3 thẻ KPI -->
        <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
            <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:border-slate-300">
                <div class="flex items-center justify-between"><span class="text-sm font-medium text-slate-500">Đã chi {{ monthLabel.toLowerCase() }}</span><div class="flex h-9 w-9 items-center justify-center rounded-xl bg-rose-50 text-rose-600"><ArrowUpRight :size="20" /></div></div>
                <div class="mt-3 text-2xl font-bold tracking-tight text-rose-600 sm:text-3xl">{{ formatMoney(summaryData?.total) }}</div>
                <p class="mt-2 flex items-center gap-1 text-xs text-slate-400"><span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>Tổng tiền thực tế đã xuất quỹ</p>
            </div>
            <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:border-slate-300">
                <div class="flex items-center justify-between"><span class="text-sm font-medium text-slate-500">Dự chi định kỳ còn lại</span><div class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-50 text-amber-600"><Clock :size="20" /></div></div>
                <div class="mt-3 text-2xl font-bold tracking-tight text-amber-600 sm:text-3xl">{{ formatMoney(summaryData?.pending_amount) }}</div>
                <p v-if="pendingSub.ok" class="mt-2 flex items-center gap-1.5 text-xs font-medium text-emerald-600"><CircleCheck :size="14" class="shrink-0 text-emerald-500" />{{ pendingSub.text }}</p>
                <p v-else class="mt-2 flex items-center gap-1.5 text-xs font-medium text-amber-700/90"><CircleAlert :size="14" class="shrink-0 text-amber-500" />{{ pendingSub.text }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm transition hover:border-slate-300">
                <div class="flex items-center justify-between"><span class="text-sm font-medium text-slate-500">Số phiếu chi trong tháng</span><div class="flex h-9 w-9 items-center justify-center rounded-xl bg-slate-100 text-slate-600"><Receipt :size="20" /></div></div>
                <div class="mt-3 flex items-baseline gap-2"><span class="text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">{{ summaryData?.count }}</span><span class="text-sm font-medium text-slate-500">khoản chi</span></div>
                <p class="mt-2 text-xs text-slate-400">Bao gồm chi phát sinh & chi định kỳ</p>
            </div>
        </div>

        <!-- Danh sách chi phí -->
        <div class="space-y-3">
            <ListToolbar v-model="search" :loading="loading" placeholder="Tìm nội dung, người nhận..." @submit="list.request()">
                <template #filters>
                    <ListFilterSelect v-model="category" label="Danh mục" :show-placeholder="false" :options="categoryOptions" />
                    <ListFilterSelect v-model="status" label="Trạng thái" :show-placeholder="false" :options="statusOptions" />
                </template>
                <template #actions><ActionButton v-if="canManage" @click="openCreate"><Plus :size="16" />Thêm chi phí</ActionButton></template>
            </ListToolbar>
            <BaseTable :data="expensesData" :columns="columns" :filters="filtersData" row-clickable @sort="applySort" @row-click="detail = $event">
                <template #row="{ row }">
                    <td class="whitespace-nowrap px-3.5 py-2.5 font-medium text-slate-700">{{ fmtDay(row.expense_date) }}</td>
                    <td class="whitespace-nowrap px-3.5 py-2.5"><span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium" :class="categoryBadge[row.category] || categoryBadge.other">{{ categoryLabels[row.category] || row.category }}</span></td>
                    <td class="px-3.5 py-2.5">
                        <div class="font-semibold text-slate-900"><HighlightText :text="row.description" :keyword="search" /></div>
                        <div v-if="meterDetail(row, formatMoney)" class="mt-0.5 flex items-center gap-1 text-xs font-medium text-sky-700"><Gauge :size="12" />{{ meterDetail(row, formatMoney) }}</div>
                        <div v-if="row.note" class="mt-0.5 text-[11px] text-slate-400">{{ row.note }}</div>
                    </td>
                    <td class="whitespace-nowrap px-3.5 py-2.5 text-slate-600"><HighlightText v-if="row.recipient" :text="row.recipient" :keyword="search" /><template v-else>—</template></td>
                    <td class="whitespace-nowrap px-3.5 py-2.5">
                        <span v-if="row.status === 'pending'" class="inline-flex items-center gap-1 rounded-full border border-amber-200/80 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700"><Clock :size="14" class="text-amber-600" />Chờ thanh toán</span>
                        <span v-else class="inline-flex items-center gap-1 rounded-full border border-emerald-200/80 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700"><CircleCheck :size="14" class="text-emerald-600" />Đã thanh toán</span>
                    </td>
                    <td class="whitespace-nowrap px-3.5 py-2.5">
                        <span v-if="row.status === 'paid'" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700"><component :is="methodIcon(row.payment_method)" :size="14" class="text-slate-500" />{{ paymentLabels[row.payment_method] || row.payment_method }}</span>
                        <span v-else class="font-medium text-slate-400">—</span>
                    </td>
                    <td class="whitespace-nowrap px-3.5 py-2.5 text-right font-bold" :class="row.status === 'paid' ? 'text-rose-600' : 'text-amber-600'">{{ formatMoney(row.amount) }}</td>
                    <td class="px-3.5 py-2.5 text-center" @click.stop>
                        <div v-if="canManage" class="inline-flex items-center justify-center gap-1.5">
                            <button v-if="row.status === 'pending'" type="button" class="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-emerald-700" title="Thanh toán khoản này" @click="openPay('expense', row)"><Wallet :size="14" />Thanh toán</button>
                            <div class="app-row-actions"><button type="button" class="app-row-action app-row-action--edit" title="Sửa" aria-label="Sửa" @click="openEdit(row)"><SquarePen class="h-4 w-4" /></button><button type="button" class="app-row-action app-row-action--danger" title="Xóa" aria-label="Xóa" @click="remove(row)"><Trash2 class="h-4 w-4" /></button></div>
                        </div>
                    </td>
                </template>
                <template #mobile-title="{ row }">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0 break-words text-sm font-bold text-slate-900">{{ row.description }}</div>
                        <div class="shrink-0 text-sm font-bold" :class="row.status === 'paid' ? 'text-rose-600' : 'text-amber-600'">{{ formatMoney(row.amount) }}</div>
                    </div>
                </template>
                <template #mobile-body="{ row }">
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1 pl-6 text-xs text-slate-500">
                        <span class="rounded-full border px-2 py-0.5 font-semibold" :class="categoryBadge[row.category] || categoryBadge.other">{{ categoryLabels[row.category] || row.category }}</span>
                        <span class="font-semibold" :class="row.status === 'paid' ? 'text-emerald-700' : 'text-amber-700'">{{ row.status === 'paid' ? 'Đã thanh toán' : 'Chờ thanh toán' }}</span>
                        <span>{{ fmtDay(row.expense_date) }}</span>
                        <span v-if="row.status === 'paid'">· {{ paymentLabels[row.payment_method] || row.payment_method }}</span>
                        <span v-if="row.recipient">· {{ row.recipient }}</span>
                    </div>
                </template>
                <template #mobile-actions="{ row }">
                    <div v-if="canManage" class="flex flex-wrap gap-2" @click.stop>
                        <button v-if="row.status === 'pending'" type="button" class="inline-flex h-10 items-center gap-1.5 rounded-xl bg-emerald-600 px-3 text-sm font-semibold text-white active:bg-emerald-700" @click="openPay('expense', row)"><Wallet :size="16" />Thanh toán</button>
                        <button type="button" title="Sửa" aria-label="Sửa" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700 active:bg-amber-100" @click="openEdit(row)"><SquarePen class="h-5 w-5" /></button>
                        <button type="button" title="Xóa" aria-label="Xóa" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-rose-700 active:bg-rose-100" @click="remove(row)"><Trash2 class="h-5 w-5" /></button>
                    </div>
                </template>
            </BaseTable>
        </div>

        <!-- Lịch chi phí cố định -->
        <section class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm">
            <div class="flex flex-col justify-between gap-3 border-b border-slate-100 p-4 sm:flex-row sm:items-center sm:p-5">
                <div class="flex items-start gap-3">
                    <div class="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-600"><BellRing :size="20" /></div>
                    <div>
                        <div class="flex items-center gap-2"><h2 class="text-base font-bold text-slate-900">Lịch chi phí cố định</h2><span class="rounded-full bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-700">{{ recurringExpenses.length }} lịch</span></div>
                        <p class="mt-1 text-xs text-slate-500">Nhắc trước hạn trên trang tổng quan • Kỳ đang xem: <strong class="text-slate-700">{{ monthLabel }}</strong></p>
                    </div>
                </div>
                <ActionButton v-if="canManage" variant="secondary" class="self-start sm:self-auto" @click="openSchedule()"><Plus :size="16" class="text-slate-500" />Thêm lịch định kỳ</ActionButton>
            </div>

            <div v-if="recurringExpenses.length" class="divide-y divide-slate-100">
                <div v-for="row in recurringExpenses" :key="row.id" class="flex flex-col justify-between gap-4 p-4 transition sm:px-5 lg:flex-row lg:items-center" :class="[isPaidThisPeriod(row) ? 'bg-slate-50/40' : 'hover:bg-slate-50/80', !row.is_active ? 'opacity-60' : '']">
                    <div class="space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-bold" :class="isPaidThisPeriod(row) ? 'text-slate-600' : 'text-slate-900'">{{ row.description }}</span>
                            <span class="rounded-md border px-2 py-0.5 text-[11px] font-medium" :class="categoryBadge[row.category] || categoryBadge.other">{{ categoryLabels[row.category] || row.category }}</span>
                            <span v-if="dueTag(row)" class="rounded-full border px-2 py-0.5 text-[11px] font-semibold" :class="dueTag(row).cls">{{ dueTag(row).text }}</span>
                            <span v-if="!row.is_active" class="text-xs text-slate-500">Đã tạm dừng</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500">
                            <span class="inline-flex items-center gap-1 font-medium text-slate-700"><CalendarClock :size="14" class="text-slate-400" />Ngày {{ String(row.due_day).padStart(2, '0') }} hàng kỳ</span>
                            <span>•</span><span>Định kỳ {{ cycleText(row) }}</span>
                            <span>•</span><span>Nhắc trước {{ row.remind_days }} ngày</span>
                            <template v-if="row.recipient"><span>•</span><span>Người nhận: <strong class="font-medium text-slate-700">{{ row.recipient }}</strong></span></template>
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-3 border-t border-slate-100 pt-2 lg:justify-end lg:border-t-0 lg:pt-0">
                        <span v-if="row.calc_type === 'meter'" class="inline-flex items-center gap-1 rounded-lg border border-sky-200/80 bg-sky-50 px-2.5 py-1 text-xs font-bold text-sky-700"><Gauge :size="14" />Số cũ: {{ fmtNum(row.last_index) }} {{ meterUnit(row.category) }} • {{ formatMoney(row.unit_price) }}/{{ meterUnit(row.category) }}</span>
                        <span v-else class="text-base font-bold" :class="isPaidThisPeriod(row) ? 'text-slate-500' : 'text-slate-900'">{{ formatMoney(row.amount) }}</span>
                        <div v-if="canManage" class="flex items-center gap-1">
                            <span v-if="row.is_due_in_period === false" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-500">Không đến hạn {{ monthLabel.toLowerCase() }}</span>
                            <span v-else-if="isPaidThisPeriod(row)" class="inline-flex select-none items-center gap-1.5 rounded-xl border border-emerald-200/80 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700"><CircleCheck :size="16" class="text-emerald-600" />Đã thanh toán kỳ này</span>
                            <button v-else-if="row.is_active" type="button" class="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-blue-700" @click="openPay('recurring', row)"><Wallet :size="14" />Thanh toán</button>
                            <button type="button" class="rounded-lg p-2 text-slate-400 transition hover:bg-amber-50 hover:text-amber-600" title="Sửa lịch định kỳ" aria-label="Sửa lịch" @click="openSchedule(row)"><SquarePen :size="16" /></button>
                            <button type="button" class="rounded-lg p-2 text-slate-400 transition hover:bg-rose-50 hover:text-rose-600" title="Xóa lịch định kỳ" aria-label="Xóa lịch" @click="deleteSchedule(row)"><Trash2 :size="16" /></button>
                        </div>
                    </div>
                </div>
            </div>
            <div v-else class="p-8 text-center text-sm text-slate-400">Chưa thiết lập lịch chi phí cố định nào.</div>
        </section>

        <ExpenseDetailModal
            v-if="detail"
            :expense="detail"
            :can-manage="canManage"
            :category-labels="categoryLabels"
            :payment-labels="paymentLabels"
            @close="detail = null"
            @edit="openEdit(detail); detail = null"
            @delete="remove(detail); detail = null"
            @pay="openPay('expense', detail); detail = null"
        />
        <ExpenseFormModal v-if="formOpen" :key="editing?.id || 'new'" :expense="editing" :categories="categories" :utility-rates="utilityRates" :unpaid-recurring-expenses="recurringExpenses.filter(row => row.is_active && row.is_due_in_period && !row.payments?.length && row.calc_type === 'fixed')" :default-date="defaultDate" @close="closeForm" />
        <ScheduleFormModal v-if="scheduleOpen" :key="editingSchedule?.id || 'new'" :schedule="editingSchedule" :categories="categories" :utility-rates="utilityRates" @close="closeSchedule" />
        <PaymentModal v-if="payTarget" :key="`${payTarget.type}-${payTarget.row.id}`" :target="payTarget" :period="month" @close="closePay" />

        <BaseModal v-if="reminderSchedule" title="Nhắc lịch thanh toán chi phí" size="md" @close="closeScheduleReminder">
            <div class="space-y-3">
                <div class="rounded-xl border border-blue-100 bg-blue-50/70 p-4">
                    <div class="text-base font-bold text-slate-900">{{ reminderSchedule.description }}</div>
                    <div class="mt-1 text-xl font-black text-blue-700">{{ reminderSchedule.calc_type === 'meter' ? 'Tính theo chỉ số công tơ' : formatMoney(reminderSchedule.amount) }}</div>
                </div>
                <dl class="grid gap-2 sm:grid-cols-2">
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs font-semibold text-slate-500">Ngày đến hạn</dt><dd class="mt-1 text-sm font-bold text-slate-800">{{ reminderDueDate }}</dd></div>
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs font-semibold text-slate-500">Đơn vị nhận</dt><dd class="mt-1 text-sm font-bold text-slate-800">{{ reminderSchedule.recipient || '—' }}</dd></div>
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs font-semibold text-slate-500">Kỳ thanh toán</dt><dd class="mt-1 text-sm font-bold text-slate-800">{{ monthLabel }}</dd></div>
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs font-semibold text-slate-500">Chu kỳ</dt><dd class="mt-1 text-sm font-bold text-slate-800">{{ cycleText(reminderSchedule) }}</dd></div>
                </dl>
                <p v-if="reminderSchedule.note" class="rounded-lg border border-slate-200 p-3 text-sm text-slate-600">{{ reminderSchedule.note }}</p>
            </div>
            <template #footer>
                <div class="flex justify-end gap-2">
                    <ActionButton v-if="canManage && !reminderSchedule.payments?.length" type="button" variant="info" @click="payFromReminder">Thanh toán</ActionButton>
                    <span v-else-if="reminderSchedule.payments?.length" class="self-center text-sm font-bold text-emerald-700">Đã thanh toán kỳ này</span>
                </div>
            </template>
        </BaseModal>
    </div>
</template>
