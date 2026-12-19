<script setup>
import { formatCurrency, formatDate } from '@/utils/format'

import {
    ref,
    nextTick,
    onMounted,
    onBeforeUnmount,
    watch,
} from 'vue'

import {
    Truck,
    X,
    Plus,
    UserRound,
    UserRoundPlus,
    LoaderCircle,
    Printer,
    CalendarDays,
} from 'lucide-vue-next'

import FloatingInput from '@/Components/UI/FloatingInput.vue'

import { useSupplierSearch } from './Composables/useSupplierSearch.js'
import { openModal } from '@/Stores/modal'
import SupplierForm from '@/Pages/Suppliers/Form.vue'
import CustomerFormModal from '@/Pages/Customers/CustomerFormModal.vue'
import CustomerIdCardScanner from '@/Components/CustomerIdCardScanner.vue'
import api from '@/Services/api'
import { toast } from 'vue-sonner'
import SearchHighlight from '@/Components/UI/SearchHighlight.vue'
import SearchMatchLine from '@/Components/UI/SearchMatchLine.vue'


/*
|--------------------------------------------------------------------------
| PROPS / EMITS
|--------------------------------------------------------------------------
*/

const emit = defineEmits([
    'selected',
    'customer-selected',
    'customer-draft',
    'update:party-type',
    'update:date',
    'print-contract',
])

const props = defineProps({

    supplier: {
        type: Object,
        default: null,
    },

    date: {
        type: String,
        default: '',
    },

    // Super Admin đã tắt "điều chỉnh thời gian nhập hàng": ngày nhập do hệ thống tự ghi.
    dateLocked: {
        type: Boolean,
        default: false,
    },

    error: {
        type: String,
        default: '',
    },
    partyType: { type: String, default: 'supplier' },
    partyTypeLocked: { type: Boolean, default: false },
    customer: { type: Object, default: null },
    canPrintContract: { type: Boolean, default: false },

})


/*
|--------------------------------------------------------------------------
| NGÀY NHẬP HÀNG
|--------------------------------------------------------------------------
*/

const importDate = ref(
    props.date ||
    new Date().toISOString().slice(0, 10)
)

watch(
    () => props.date,
    value => {
        if (value) {
            importDate.value = value
        }
    }
)

watch(
    importDate,
    value => {
        emit('update:date', value)
    }
)


/*
|--------------------------------------------------------------------------
| SUPPLIER SEARCH
|--------------------------------------------------------------------------
*/

const {
    keyword,
    suppliers,
    selectSupplier,
    clearSupplier,
    activeIndex,
    setItemRef,
    onKeyDown,
    setActive,
} = useSupplierSearch(emit)


/*
|--------------------------------------------------------------------------
| ĐỒNG BỘ SUPPLIER TỪ PARENT
|--------------------------------------------------------------------------
*/

watch(
    () => props.supplier,

    supplier => {

        if (supplier) {
            keyword.value = supplier.name
            return
        }

        keyword.value = ''

    },

    {
        immediate: true,
    }
)


/*
|--------------------------------------------------------------------------
| SEARCH REF
|--------------------------------------------------------------------------
*/

const supplierSearchRef = ref(null)
const supplierDropdownRef = ref(null)
const supplierDropdownStyle = ref({})
const customerSearchRef = ref(null)
const customerKeyword = ref('')
const customerResults = ref([])
const customerSearchLoading = ref(false)
const scannedCustomerIdentity = ref(null)
let customerSearchTimeout = null

const onCustomerIdCardRead = details => {
    scannedCustomerIdentity.value = details
    customerKeyword.value = details.cccd
}

watch(() => props.customer, customer => {
    if (customer) customerKeyword.value = customer.full_name
}, { immediate: true })

watch(customerKeyword, value => {
    clearTimeout(customerSearchTimeout)
    if (props.customer || value.trim().length < 2) {
        customerResults.value = []
        return
    }
    customerSearchTimeout = setTimeout(async () => {
        customerSearchLoading.value = true
        try {
            const { data } = await api.get('/stock-import/customers/search', { params: { search: value.trim() } })
            customerResults.value = data.customers || []
        } catch {
            customerResults.value = []
        } finally {
            customerSearchLoading.value = false
        }
    }, 220)
})

const selectCustomer = customer => {
    customerKeyword.value = customer.full_name
    customerResults.value = []
    emit('customer-selected', customer)
    emit('customer-draft', {
        full_name: customer.full_name || '', phone: customer.phone || '',
        address: customer.address || '', cccd: customer.cccd || '',
    })
}

const clearCustomer = () => {
    customerKeyword.value = ''
    emit('customer-selected', null)
    emit('customer-draft', { full_name: 'Khách lẻ', phone: '', address: '', cccd: '' })
}

const createCustomer = () => {
    openModal(CustomerFormModal, {
        props: {
            title: 'Thêm khách lẻ',
            apiMode: true,
            customer: {
                ...(scannedCustomerIdentity.value || {}),
                full_name: scannedCustomerIdentity.value?.full_name || customerKeyword.value.trim(),
            },
        },
        onUpdated: customer => {
            if (customer) selectCustomer(customer)
        },
    })
}



/*
|--------------------------------------------------------------------------
| THÊM NHÀ CUNG CẤP
|--------------------------------------------------------------------------
*/

const createSupplier = () => {

    // Gợi ý được Teleport ra body với z-index cao hơn modal. Đóng gợi ý trước
    // khi mở form để nó không phủ lên form tạo nhà cung cấp trên mobile.
    suppliers.value = []

    openModal(SupplierForm, {

        props: {
            name: keyword.value,
            title: 'Thêm nhà cung cấp',
            size: 'sm',
            apiMode: true,
        },

        onUpdated: newSupplier => {
            if (!newSupplier) return
            emit('selected', newSupplier)
            toast.success(`Đã tạo nhà cung cấp ${newSupplier.name}`)
        },

    })

}


/*
|--------------------------------------------------------------------------
| CLICK OUTSIDE
|--------------------------------------------------------------------------
*/

const handleClickOutside = event => {

    if (
        supplierSearchRef.value &&
        !supplierSearchRef.value.contains(
            event.target
        ) && !supplierDropdownRef.value?.contains(event.target)
    ) {
        suppliers.value = []
    }

}

// Gợi ý nằm ngay dưới ô nhập (absolute, không đổi chiều cao ô nên các nút trong ô không bị lệch); chỉ giới hạn chiều cao theo vùng nhìn thấy.
const updateSupplierDropdownPosition = () => {
    const rect = supplierSearchRef.value?.getBoundingClientRect()
    if (!rect) return
    const viewport = window.visualViewport?.height || window.innerHeight
    supplierDropdownStyle.value = { maxHeight: `${Math.round(Math.max(120, Math.min(256, viewport - rect.bottom - 8)))}px` }
}

watch(suppliers, async results => {
    if (!results.length) return
    await nextTick()
    updateSupplierDropdownPosition()
}, { deep: false })


onMounted(() => {

    document.addEventListener(
        'click',
        handleClickOutside
    )

    document.addEventListener('pointerdown', handleCustomerOutsideClick)
    window.addEventListener('resize', updateSupplierDropdownPosition)
    window.addEventListener('scroll', updateSupplierDropdownPosition, true)

})


onBeforeUnmount(() => {

    document.removeEventListener(
        'click',
        handleClickOutside
    )

    document.removeEventListener('pointerdown', handleCustomerOutsideClick)
    window.removeEventListener('resize', updateSupplierDropdownPosition)
    window.removeEventListener('scroll', updateSupplierDropdownPosition, true)
    clearTimeout(customerSearchTimeout)

})


/*
|--------------------------------------------------------------------------
| FORMAT MONEY
|--------------------------------------------------------------------------
*/

const money = formatCurrency

const handleCustomerOutsideClick = event => {
    if (!customerSearchRef.value?.contains(event.target)) customerResults.value = []
}

</script>


<template>

    <div
        class="
            bg-white
            transition-colors
        "
        :class="
            error
                ? 'border-red-400 bg-red-50/20'
                : 'border-slate-200'
        "
    >

        <!-- ===================================================== -->
        <!-- NCC + NGÀY NHẬP HÀNG -->
        <!-- ===================================================== -->

        <div
            class="grid grid-cols-[minmax(0,1fr)_auto] gap-2 sm:grid-cols-[minmax(0,1fr)_132px] lg:items-center"
            :class="props.partyTypeLocked
                ? 'lg:grid-cols-[minmax(0,1fr)_190px]'
                : 'lg:grid-cols-[auto_minmax(0,1fr)_minmax(190px,0.42fr)]'"
        >
            <div v-if="!props.partyTypeLocked" class="col-span-full flex w-fit items-center gap-2 lg:col-span-1">
                <div class="inline-flex rounded-xl bg-slate-100 p-1">
                    <button type="button" :class="props.partyType === 'supplier' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-bold transition" @click="emit('update:party-type', 'supplier')">
                        <Truck class="h-4 w-4" /> Nhà cung cấp
                    </button>
                    <button type="button" :class="props.partyType === 'customer' ? 'bg-white text-blue-700 shadow-sm' : 'text-slate-500 hover:text-slate-800'" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-xs font-bold transition" @click="emit('update:party-type', 'customer')">
                        <UserRound class="h-4 w-4" /> Khách lẻ
                    </button>
                </div>
                <button
                    v-if="props.partyType === 'customer'"
                    type="button"
                    :disabled="!props.canPrintContract"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-bold text-blue-700 transition hover:bg-blue-100 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="emit('print-contract')"
                >
                    <Printer class="h-3.5 w-3.5" /> Hợp đồng
                </button>
            </div>

            <!-- ================================================= -->
            <!-- NHÀ CUNG CẤP -->
            <!-- ================================================= -->

            <div v-if="props.partyType === 'supplier'" class="min-w-0">

                <!-- ĐÃ CHỌN NCC -->
                <div
                    v-if="props.supplier"
                    class="
                        flex
                        h-10
                        w-full
                        items-center
                        justify-between
                        rounded-md
                        border
                        border-emerald-300
                        bg-emerald-50
                        px-3
                        shadow-sm
                    "
                >

                    <div
                        class="
                            flex
                            min-w-0
                            flex-1
                            items-center
                            gap-2
                        "
                    >

                        <Truck
                            :size="15"
                            class="shrink-0 text-emerald-700"
                        />

                        <div class="min-w-0">

                            <div
                                class="
                                    truncate
                                    text-sm
                                    font-semibold
                                    text-emerald-900
                                "
                            >
                                {{ props.supplier.name }}

                                <span
                                    v-if="
                                        Number(
                                            props.supplier
                                                .debt_balance
                                        ) !== 0
                                    "
                                    class="ml-1 inline-flex rounded-md bg-rose-100 px-1.5 py-0.5 text-xs font-bold text-rose-700"
                                >
                                    Nợ {{ money(props.supplier.debt_balance) }}
                                </span>

                            </div>

                        </div>

                    </div>


                    <!-- XÓA NCC -->

                    <button
                        type="button"
                        title="Xóa nhà cung cấp"
                        @click="clearSupplier"
                        class="
                            ml-2
                            shrink-0
                            rounded-full
                            p-1
                            text-emerald-400
                            transition-colors
                            hover:bg-red-100
                            hover:text-rose-600
                        "
                    >
                        <X :size="15" />
                    </button>

                </div>


                <!-- CHƯA CHỌN NCC -->

                <div
                    v-else
                    ref="supplierSearchRef"
                    class="relative"
                >

                    <FloatingInput
                        v-model="keyword"
                        @keydown="onKeyDown"
                        type="text"
                        label="Nhà cung cấp"
                        placeholder-text="Tên, SĐT, mã"
                        placeholder-class="overflow-hidden text-ellipsis whitespace-nowrap"
                    />


                    <!-- NÚT THÊM NCC -->

                    <button
                        v-if="keyword.trim()"
                        type="button"
                        @click="createSupplier"
                        class="
                            absolute
                            right-0
                            top-1/2
                            -translate-y-1/2
                            px-3
                            py-1.5
                            text-emerald-600
                            hover:text-emerald-900
                        "
                    >
                        <Plus :size="20" />
                    </button>


                    <!-- DROPDOWN -->

    
        <div
            v-if="suppliers.length"
            ref="supplierDropdownRef"
            :style="supplierDropdownStyle"
            class="absolute left-0 right-0 top-full z-[60] mt-0.5 overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-2xl custom-scrollbar"
        >

                        <button
                            v-for="(
                                supplier,
                                index
                            ) in suppliers"

                            :key="supplier.id"

                            :ref="
                                el =>
                                    setItemRef(
                                        el,
                                        index
                                    )
                            "

                            type="button"

                            @mouseenter="
                                setActive(index)
                            "

                            @click="
                                selectSupplier(
                                    supplier
                                )
                            "

                            :class="[
                                'block w-full border-b border-slate-100 p-2.5 text-left last:border-b-0 transition-colors',
                                index === activeIndex
                                    ? 'bg-emerald-50'
                                    : 'hover:bg-slate-50'
                            ]"
                        >

                            <!-- TÊN -->

                            <div
                                class="
                                    text-sm
                                    font-semibold
                                    text-slate-900
                                "
                            >
                                <SearchHighlight :text="supplier.name" :keyword="keyword" />
                            </div>


                            <!-- THÔNG TIN -->

                            <div
                                class="
                                    mt-0.5
                                    flex
                                    gap-2
                                    text-xs
                                    text-slate-500
                                "
                            >

                                <span
                                    v-if="supplier.code"
                                >
                                    <SearchHighlight :text="supplier.code" :keyword="keyword" />
                                </span>

                                <span
                                    v-if="
                                        supplier.code &&
                                        supplier.phone
                                    "
                                >
                                    •
                                </span>

                                <span
                                    v-if="supplier.phone"
                                >
                                    <SearchHighlight :text="supplier.phone" :keyword="keyword" />
                                </span>
                                <span
                                    v-if="Number(supplier.debt_balance) !== 0"
                                    class="ml-auto rounded-md bg-rose-100 px-1.5 py-0.5 font-bold text-rose-700"
                                >
                                    Nợ {{ money(supplier.debt_balance) }}
                                </span>

                            </div>
                            <SearchMatchLine :match="supplier.search_match" :keyword="keyword" :visible="['Tên', 'Mã', 'SĐT']" />

                        </button>

        </div>
    


                </div>

            </div>

            <div v-else ref="customerSearchRef" class="relative min-w-0">
                <div v-if="props.customer" class="flex h-10 items-center justify-between rounded-md border border-blue-200 bg-blue-50 px-3 shadow-sm">
                    <div class="flex min-w-0 items-center gap-2">
                        <UserRound class="h-4 w-4 shrink-0 text-blue-700" />
                        <div class="flex min-w-0 items-center gap-1.5 text-sm">
                            <span class="truncate font-semibold text-blue-950">{{ props.customer.full_name }}</span>
                            <span class="shrink-0 text-xs text-blue-700">{{ props.customer.phone || 'Chưa có SĐT' }}</span>
                            <span v-if="Number(props.customer.debt_balance) !== 0" class="shrink-0 text-xs font-bold text-rose-700">(Nợ {{ money(props.customer.debt_balance) }})</span>
                        </div>
                    </div>
                    <button type="button" title="Bỏ chọn người bán" class="ml-2 rounded-full p-1 text-blue-500 hover:bg-white hover:text-rose-600" @click="clearCustomer"><X :size="15" /></button>
                </div>
                <div v-else class="relative">
                    <FloatingInput v-model="customerKeyword" type="text" autocomplete="off" label="Khách hàng" placeholder-text="Khách lẻ · tên, SĐT" placeholder-class="right-24 overflow-hidden text-ellipsis whitespace-nowrap" input-class="pr-20" />
                    <LoaderCircle v-if="customerSearchLoading" class="absolute right-20 top-1/2 h-4 w-4 -translate-y-1/2 animate-spin text-blue-500" />
                    <button v-if="customerKeyword.trim()" type="button" title="Thêm khách lẻ mới" aria-label="Thêm khách lẻ mới" class="absolute right-10 top-1/2 z-10 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-md text-blue-700 transition hover:bg-blue-50" @click="createCustomer"><UserRoundPlus class="h-5 w-5" /></button>
                    <CustomerIdCardScanner class="absolute right-1 top-1/2 z-10 -translate-y-1/2 !h-8 !w-8" @read="onCustomerIdCardRead" @search="customerKeyword = $event" />
                    <div v-if="customerResults.length" class="absolute left-0 right-0 top-full z-50 mt-0.5 max-h-56 overflow-auto rounded-xl border border-slate-200 bg-white shadow-xl">
                        <button v-for="customer in customerResults" :key="customer.id" type="button" class="flex w-full items-center gap-2 overflow-hidden border-b border-slate-100 px-3 py-2 text-left last:border-0 hover:bg-blue-50" @mousedown.prevent="selectCustomer(customer)">
                            <span class="truncate text-sm font-semibold text-slate-900"><SearchHighlight :text="customer.full_name" :keyword="customerKeyword" /></span>
                            <span class="shrink-0 text-xs text-slate-500"><SearchHighlight :text="customer.phone || 'Chưa có SĐT'" :keyword="customerKeyword" /></span>
                            <span v-if="Number(customer.debt_balance) !== 0" class="shrink-0 text-xs font-bold text-rose-700">(Nợ {{ money(customer.debt_balance) }})</span>
                            <SearchMatchLine class="min-w-0 flex-1" :match="customer.search_match" :keyword="customerKeyword" :visible="['Tên', 'SĐT']" />
                        </button>
                    </div>
                </div>
            </div>

            <!-- ================================================= -->
            <!-- NGÀY NHẬP HÀNG -->
            <!-- ================================================= -->

            <div class="relative min-w-0" :class="dateLocked ? 'pointer-events-none opacity-60' : ''" :title="dateLocked ? 'Ngày nhập hàng do hệ thống tự ghi (Super Admin đã tắt điều chỉnh thời gian nhập)' : ''">

                <!-- Điện thoại: biểu tượng lịch + ngày đang chọn, bấm vào là chọn ngày -->
                <label class="relative flex h-10 cursor-pointer items-center justify-center gap-1.5 rounded-md border border-slate-300 bg-white px-2.5 text-blue-600 sm:hidden" :title="'Ngày nhập: ' + importDate">
                    <CalendarDays class="h-5 w-5 shrink-0" />
                    <span class="whitespace-nowrap text-xs font-semibold text-slate-700">{{ formatDate(importDate) }}</span>
                    <input v-model="importDate" type="date" aria-label="Ngày nhập hàng" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" />
                </label>
                <div class="hidden sm:block">
                    <FloatingInput
                        v-model="importDate"
                        type="date"
                        label="Ngày nhập hàng"
                    />
                </div>

            </div>

        </div>


        <!-- ===================================================== -->
        <!-- ERROR -->
        <!-- ===================================================== -->

        <p
            v-if="error"
            class="mt-1.5 flex items-center gap-1 text-xs font-semibold text-red-600"
        >
            {{ error }}
        </p>

    </div>

</template>


<style scoped>

.custom-scrollbar::-webkit-scrollbar {
    width: 4px;
}

.custom-scrollbar::-webkit-scrollbar-track {
    background: transparent;
}

.custom-scrollbar::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 4px;
}

</style>
