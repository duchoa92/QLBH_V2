<script setup>
import { imageUrl } from '@/utils/imageUrl'
import { computed, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { Ban, Plus, RotateCcw, ScanFace, SquarePen, Trash2 } from 'lucide-vue-next'
import { openModal, registerUrlModal } from '@/Stores/modal'
import { formatMoney } from '@/utils/format'
import PageHeader from '@/Components/UI/PageHeader.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'
import DataPanel from '@/Components/UI/DataPanel.vue'
import ListToolbar from '@/Components/UI/ListToolbar.vue'
import ListFilterSelect from '@/Components/UI/ListFilterSelect.vue'
import DateRangeFilter from '@/Components/UI/DateRangeFilter.vue'
import HighlightText from '@/Components/UI/HighlightText.vue'
import { useLiveList } from '@/Composables/useLiveList'
import CustomerFormModal from './CustomerFormModal.vue'
import CustomerFaceModal from './CustomerFaceModal.vue'
import BaseTable from '@/Components/UI/BaseTable.vue'
import CustomerDetailModal from './CustomerDetailModal.vue'
import { useConfirm } from '@/Composables/useConfirm'
import { toast } from 'vue-sonner'

const props = defineProps({
    customers: Object,
    filters: Object,
})
const page = usePage()
const canViewCustomerDebts = computed(() => page.props.auth?.permissions?.includes('customer_debts.view') ?? false)

const confirmBox = useConfirm()
const permissions = computed(() => page.props.auth?.permissions || [])
const canManageCustomers = computed(() => permissions.value.includes('customers.edit'))

const search = ref(props.filters.search || '')
const debt = ref(props.filters.debt || '')
const status = ref(props.filters.status || '')
const points = ref(props.filters.points || '')
const dateFrom = ref(props.filters.date_from || '')
const dateTo = ref(props.filters.date_to || '')
const debtOptions = [
    { value: '', label: 'Tất cả công nợ' },
    { value: 'owing', label: 'Đang còn nợ' },
    { value: 'clear', label: 'Không còn nợ' },
]
const statusOptions = [
    { value: '', label: 'Mọi trạng thái' },
    { value: 'active', label: 'Đang giao dịch' },
    { value: 'blocked', label: 'Đã chặn' },
]
const pointOptions = [
    { value: '', label: 'Tất cả điểm' },
    { value: 'has', label: 'Có điểm tích lũy' },
    { value: 'none', label: 'Chưa có điểm' },
]
const columns = [
    { key: 'code', label: 'Mã KH', sortable: true },
    { key: 'full_name', label: 'Họ tên', sortable: true },
    { key: 'phone', label: 'SĐT', sortable: true },
    { key: 'point_balance', label: 'Điểm', sortable: true, class: 'text-center' },
    { key: 'debt_balance', label: 'Công nợ', sortable: true, class: 'text-right' },
    { key: 'customer_type', label: 'Loại', sortable: true, class: 'text-center' },
]
// Tìm kiếm/sắp xếp bằng AJAX, không tải lại trang; kết quả được bôi vàng.
const list = useLiveList({
    props,
    dataKey: 'customers',
    channels: ['customers', 'debts', 'sales', 'repairs'],
    params: () => ({
        search: search.value.trim(),
        debt: debt.value,
        status: status.value,
        points: points.value,
        date_from: dateFrom.value,
        date_to: dateTo.value,
    }),
})
const { data: customersData, filters: filtersData, loading } = list
watch(search, () => list.schedule())
watch([debt, status, points, dateFrom, dateTo], () => list.request())
const sort = ({ field, order }) => list.request({ sort_by: field, sort_order: order })

const reload = () => {
    router.reload({
        only: ['customers'],
        preserveScroll: true,
    })
}

const openCreate = () => {
    openModal(CustomerFormModal, {
        props: {
            title: 'Thêm khách hàng',
        },
        onUpdated: reload,
    })
}

const openEdit = (customer) => {
    openModal(CustomerFormModal, {
        props: {
            title: 'Sửa khách hàng',
            customer,
        },
        onUpdated: reload,
    })
}

const openFace = (customer) => {
    openModal(CustomerFaceModal, { props: { customer } })
}

const firstError = (errors) => Object.values(errors || {}).flat()[0] || 'Không thể thực hiện thao tác.'

const removeCustomer = (customer) => {
    if (customer.has_transactions) return
    confirmBox.show({
        title: 'Xóa khách hàng',
        message: `Xóa khách hàng "${customer.full_name}" (${customer.code})? Chỉ xóa được khi chưa có phát sinh.`,
        confirmText: 'Xóa',
        cancelText: 'Hủy',
        onConfirm: () => new Promise((resolve, reject) => {
            router.delete(route('customers.destroy', customer.id), {
                preserveScroll: true,
                onSuccess: () => { toast.success('Đã xóa khách hàng'); resolve() },
                onError: (errors) => reject(new Error(firstError(errors))),
            })
        }),
    })
}

const toggleBlock = (customer) => {
    const blocking = customer.is_active !== false
    confirmBox.show({
        title: blocking ? 'Chặn khách hàng' : 'Bỏ chặn khách hàng',
        message: blocking
            ? `Chặn "${customer.full_name}"? Khách sẽ không thể phát sinh hóa đơn hoặc phiếu sửa mới. Dữ liệu cũ được giữ nguyên.`
            : `Bỏ chặn "${customer.full_name}" để tiếp tục giao dịch?`,
        confirmText: blocking ? 'Chặn' : 'Bỏ chặn',
        cancelText: 'Hủy',
        onConfirm: () => new Promise((resolve, reject) => {
            router.patch(route('customers.block', customer.id), {}, {
                preserveScroll: true,
                onSuccess: () => { toast.success(blocking ? 'Đã chặn khách hàng' : 'Đã bỏ chặn khách hàng'); resolve() },
                onError: (errors) => reject(new Error(firstError(errors))),
            })
        }),
    })
}

const openDetail = (customer) => openModal(CustomerDetailModal, {
    props: { recordId: customer.id },
    deepLink: { type: 'customer', id: customer.id },
})
const openDebtDetails = customer => {
    if (!canViewCustomerDebts.value || Number(customer.debt_balance) <= 0) return
    router.visit(route('debts.customers', { open_customer: customer.id }))
}
registerUrlModal('customer', CustomerDetailModal, id => ({ recordId: id }))

const openDetailFromGlobalSearch = () => {
    const url = new URL(window.location.href)
    const customerId = Number(url.searchParams.get('open_customer'))
    if (!customerId) return
    url.searchParams.delete('open_customer')
    router.replace({ url: `${url.pathname}${url.search}${url.hash}`, preserveState: true, preserveScroll: true, onSuccess: () => openDetail({ id: customerId }) })
}

watch(() => page.url, openDetailFromGlobalSearch, { immediate: true })


</script>

<template>
    <div class="space-y-3">
        <PageHeader title="Khách hàng" />

        <DataPanel detached>
            <template #header>
                <ListToolbar v-model="search" :loading="loading" placeholder="Tìm tên, SĐT, mã KH, CCCD…" @submit="list.request()">
                    <template #filters>
                        <ListFilterSelect v-model="debt" label="Công nợ" :show-placeholder="false" :options="debtOptions" />
                        <ListFilterSelect v-model="status" label="Trạng thái" :show-placeholder="false" :options="statusOptions" />
                        <ListFilterSelect v-model="points" label="Điểm tích lũy" :show-placeholder="false" :options="pointOptions" />
                        <DateRangeFilter v-model:from="dateFrom" v-model:to="dateTo" />
                    </template>
                    <template #actions><ActionButton class="shrink-0 whitespace-nowrap" @click="openCreate">
                        <Plus class="h-4 w-4" />
                        Thêm khách
                    </ActionButton></template>
                </ListToolbar>
            </template>

            <BaseTable :data="customersData" :columns="columns" :filters="filtersData" row-clickable @sort="sort" @row-click="openDetail">
                <template #row="{ row }">
                    <td class="px-3.5 py-2.5 font-medium text-slate-700"><HighlightText :text="row.code" :keyword="search" /></td>
                    <td class="px-3.5 py-2.5 font-semibold text-slate-900">
                        <img v-if="row.avatar_url" :src="imageUrl(row.avatar_url)" alt="" loading="lazy" class="mr-2 inline-block h-8 w-8 rounded-full object-cover align-middle ring-1 ring-slate-200" />
                        <span :class="row.is_active === false ? 'text-slate-400 line-through decoration-slate-300' : ''"><HighlightText :text="row.full_name" :keyword="search" /><span v-if="row.nickname" class="ml-1 font-medium text-slate-500">(<HighlightText :text="row.nickname" :keyword="search" />)</span></span>
                        <span v-if="row.is_active === false" class="ml-2 inline-flex items-center gap-1 rounded-full border border-rose-200 bg-rose-50 px-2 py-0.5 align-middle text-[10px] font-bold text-rose-700"><Ban class="h-3 w-3" />Đã chặn</span>
                    </td>
                    <td class="px-3.5 py-2.5 text-slate-600"><HighlightText v-if="row.phone" :text="row.phone" :keyword="search" /><template v-else>—</template></td>
                    <td class="px-3.5 py-2.5 text-center font-semibold text-emerald-700">{{ row.point_balance }}</td>
                    <td class="px-3.5 py-2.5 text-right font-semibold" :class="[
                        row.debt_balance > 0 ? 'text-rose-600' : 'text-slate-500',
                        canViewCustomerDebts && row.debt_balance > 0 ? 'cursor-pointer underline decoration-dotted underline-offset-2 hover:text-rose-800' : '',
                    ]" @click.stop="openDebtDetails(row)" :title="canViewCustomerDebts && row.debt_balance > 0 ? 'Xem chi tiết công nợ' : undefined">{{ formatMoney(row.debt_balance) }}</td>
                    <td class="px-3.5 py-2.5 text-center text-slate-600">{{ row.customer_type === 'retail' ? 'Khách lẻ' : row.customer_type }}</td>
                    <td class="px-3.5 py-2.5 text-center" @click.stop>
                        <div class="app-row-actions">
                            <button type="button" title="Sửa" @click="openEdit(row)" class="app-row-action app-row-action--edit"><SquarePen class="h-4 w-4" /></button>
                            <button type="button" title="Đăng ký khuôn mặt" @click="openFace(row)" class="app-row-action app-row-action--view"><ScanFace class="h-4 w-4" /></button>
                            <template v-if="canManageCustomers">
                                <button type="button" class="app-row-action" :class="row.is_active === false ? 'app-row-action--view' : 'app-row-action--edit'" :title="row.is_active === false ? 'Bỏ chặn' : 'Chặn giao dịch'" @click="toggleBlock(row)">
                                    <RotateCcw v-if="row.is_active === false" class="h-4 w-4" />
                                    <Ban v-else class="h-4 w-4" />
                                </button>
                                <button type="button"
                                   
                                    :disabled="row.has_transactions"
                                    :title="row.has_transactions ? 'Đã có phát sinh, không thể xóa — hãy dùng Chặn' : 'Xóa khách hàng'"
                                    :class="row.has_transactions ? 'cursor-not-allowed opacity-40' : ''"
                                    @click="removeCustomer(row)"
                                 class="app-row-action app-row-action--danger"><Trash2 class="h-4 w-4" /></button>
                            </template>
                        </div>
                    </td>
                </template>

            <!-- Thẻ trên điện thoại: tên + trạng thái, số liệu chính, nút thao tác có chữ -->
            <template #mobile-title="{ row }">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <img v-if="row.avatar_url" :src="imageUrl(row.avatar_url)" alt="" loading="lazy" class="h-8 w-8 rounded-full object-cover ring-1 ring-slate-200" />
                    <span class="break-words text-sm font-bold" :class="row.is_active === false ? 'text-slate-400 line-through decoration-slate-300' : 'text-slate-900'"><HighlightText :text="row.full_name" :keyword="search" /><span v-if="row.nickname" class="ml-1 font-medium text-slate-500">(<HighlightText :text="row.nickname" :keyword="search" />)</span></span>
                    <span v-if="row.is_active === false" class="inline-flex items-center gap-1 rounded-full border border-rose-200 bg-rose-50 px-2 py-0.5 text-[10px] font-bold text-rose-700"><Ban class="h-3 w-3" />Đã chặn</span>
                </div>
                <div class="mt-0.5 text-xs text-slate-500"><HighlightText :text="row.code" :keyword="search" /> · <HighlightText v-if="row.phone" :text="row.phone" :keyword="search" /><template v-else>Chưa có SĐT</template></div>
            </template>

            <template #mobile-body="{ row }">
                <div class="grid grid-cols-3 gap-2 text-xs">
                    <div class="rounded-xl bg-emerald-50 px-2.5 py-1.5"><div class="text-[10px] font-semibold uppercase tracking-wide text-emerald-700/70">Điểm</div><div class="mt-0.5 font-bold text-emerald-700">{{ row.point_balance }}</div></div>
                    <button type="button" class="rounded-xl px-2.5 py-1.5 text-left" :class="row.debt_balance > 0 ? 'bg-rose-50' : 'bg-slate-50'" @click.stop="openDebtDetails(row)"><div class="text-[10px] font-semibold uppercase tracking-wide" :class="row.debt_balance > 0 ? 'text-rose-700/70' : 'text-slate-400'">Công nợ</div><div class="mt-0.5 font-bold" :class="row.debt_balance > 0 ? 'text-rose-600' : 'text-slate-500'">{{ formatMoney(row.debt_balance) }}</div></button>
                    <div class="rounded-xl bg-slate-50 px-2.5 py-1.5"><div class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">Loại</div><div class="mt-0.5 font-bold text-slate-700">{{ row.customer_type === 'retail' ? 'Khách lẻ' : row.customer_type }}</div></div>
                </div>
            </template>

            <template #mobile-actions="{ row }">
                <div class="flex w-full flex-col items-end gap-1.5" @click.stop>
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" title="Sửa" aria-label="Sửa" class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-blue-50 text-blue-700 active:bg-blue-100" @click="openEdit(row)"><SquarePen class="h-5 w-5" /></button>
                    <button type="button" title="Khuôn mặt" aria-label="Khuôn mặt" class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700 active:bg-indigo-100" @click="openFace(row)"><ScanFace class="h-5 w-5" /></button>
                    <template v-if="canManageCustomers">
                        <button type="button" :title="row.is_active === false ? 'Bỏ chặn' : 'Chặn'" :aria-label="row.is_active === false ? 'Bỏ chặn' : 'Chặn'" class="inline-flex h-10 w-10 items-center justify-center rounded-xl" :class="row.is_active === false ? 'bg-emerald-50 text-emerald-700 active:bg-emerald-100' : 'bg-amber-50 text-amber-700 active:bg-amber-100'" @click="toggleBlock(row)">
                            <RotateCcw v-if="row.is_active === false" class="h-5 w-5" /><Ban v-else class="h-5 w-5" />
                        </button>
                        <button type="button" title="Xóa" aria-label="Xóa" class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-rose-50 text-rose-700 active:bg-rose-100" :class="row.has_transactions ? 'cursor-not-allowed opacity-40' : ''" :disabled="row.has_transactions" @click="removeCustomer(row)"><Trash2 class="h-5 w-5" /></button>
                    </template>
                </div>
                <p v-if="canManageCustomers && row.has_transactions" class="text-right text-[11px] text-slate-400">Khách đã có giao dịch, không xóa được. Hãy dùng Chặn.</p>
                </div>
            </template>
            </BaseTable>
        </DataPanel>

    </div>
</template>