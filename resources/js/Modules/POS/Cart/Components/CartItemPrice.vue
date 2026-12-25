<script setup>

import { computed, nextTick, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { Pencil, Receipt, RotateCcw } from 'lucide-vue-next'
import FormattedNumberInput from '@/Components/UI/FormattedNumberInput.vue'

const props = defineProps({

    item: {
        type: Object,
        required: true,
    },
})


// Hàng cũ chỉ được chọn VAT khi cửa hàng bật tính VAT cho hàng cũ.
const page = usePage()
const vatLocked = computed(() => Boolean(props.item.is_used) && !page.props.settings?.pos_vat_used_enabled)

// Sửa đơn giá để bán giá tùy chỉnh (chỉ áp dụng cho dòng này của đơn, không đổi giá sản phẩm).
const editing = ref(false)
const draftPrice = ref('')
const priceInput = ref(null)
const isCustom = computed(() => Boolean(props.item.custom_price))

const clampDiscount = () => {
    if (props.item.discount_type !== 'amount') return
    const max = Number(props.item.price) * Number(props.item.quantity)
    if (Number(props.item.discount_value || 0) > max) props.item.discount_value = max
}

const startEdit = async () => {
    draftPrice.value = Math.round(Number(props.item.price || 0))
    editing.value = true
    await nextTick()
    priceInput.value?.querySelector('input')?.select()
}

const commitPrice = () => {
    if (!editing.value) return
    editing.value = false
    // Để trống thì giữ nguyên giá cũ.
    if (draftPrice.value === '') return
    const next = Math.max(0, Math.round(Number(draftPrice.value) || 0))
    if (next === Math.round(Number(props.item.price || 0))) return

    const listPrice = Number(props.item.list_price ?? props.item.price ?? 0)
    props.item.list_price = listPrice
    props.item.price = next
    props.item.custom_price = next !== listPrice
    clampDiscount()
}

const resetPrice = () => {
    props.item.price = Number(props.item.list_price ?? props.item.price)
    props.item.custom_price = false
    clampDiscount()
}

const lineTotal = computed(() => {

    const total =

        Number(props.item.price)
        *
        Number(props.item.quantity)

    if (
        props.item.discount_type === 'percent'
    ) {

        return total -
            (
                total *
                Number(
                    props.item.discount_value
                )
                / 100
            )
    }

    if (
        props.item.discount_type === 'amount'
    ) {

        return total -
            Number(
                props.item.discount_value
            )
    }

    return total
})

const originalTotal = computed(() =>
    Number(props.item.price) * Number(props.item.quantity)
)

const discountAmount = computed(() => {
    if (props.item.discount_type === 'percent') {
        return originalTotal.value * Number(props.item.discount_value || 0) / 100
    }
    if (props.item.discount_type === 'amount') {
        return Number(props.item.discount_value || 0)
    }
    return 0
})

const hasDiscount = computed(() =>
    Number(props.item.discount_value || 0) > 0
)

</script>

<template>

    <div class="flex min-w-0 shrink-0 flex-col items-end gap-0.5 text-right">
        <div class="flex items-center justify-end gap-1.5">
            <button type="button" role="checkbox" :aria-checked="Boolean(item.apply_vat)" :disabled="vatLocked" class="inline-flex h-5 items-center gap-0.5 rounded px-1 text-[9px] font-bold leading-none transition disabled:cursor-not-allowed disabled:opacity-40" :class="item.apply_vat ? 'bg-blue-50 text-blue-700' : 'bg-slate-100 text-slate-400 hover:bg-slate-200'" :title="vatLocked ? 'Sản phẩm cũ không áp dụng VAT' : (item.apply_vat ? 'Bỏ tính VAT cho sản phẩm này' : 'Tính VAT cho sản phẩm này')" @click="!vatLocked && (item.apply_vat = !item.apply_vat)"><Receipt class="h-3 w-3" />VAT</button>
            <strong class="text-base font-extrabold leading-tight text-green-700">{{ $money(lineTotal) }}</strong>
        </div>

        <div ref="priceInput" class="flex items-center justify-end gap-1 text-[11px] leading-tight">
            <template v-if="editing">
                <span class="text-slate-500">Đơn giá</span>
                <FormattedNumberInput
                    v-model="draftPrice"
                    aria-label="Đơn giá bán"
                    class="h-7 w-28 rounded-md border border-blue-400 px-2 text-right text-xs font-bold text-slate-900 outline-none focus:ring-2 focus:ring-blue-100"
                    @blur="commitPrice"
                    @keydown.stop
                    @keydown.enter.prevent="commitPrice"
                    @keydown.esc.prevent="editing = false"
                />
            </template>
            <template v-else>
                <span v-if="isCustom" class="text-slate-400 line-through">{{ $money(item.list_price) }}</span>
                <button type="button" class="inline-flex items-center gap-1 rounded px-1 py-0.5 font-semibold hover:bg-blue-50" :class="isCustom ? 'text-amber-700' : 'text-slate-600'" title="Bấm để sửa giá bán" @click="startEdit">
                    <template v-if="item.quantity > 1">{{ item.quantity }} × </template>{{ $money(item.price) }}<Pencil class="h-3 w-3" />
                </button>
                <button v-if="isCustom" type="button" class="rounded p-0.5 text-slate-400 hover:text-blue-600" title="Về giá gốc" aria-label="Về giá gốc" @click="resetPrice"><RotateCcw class="h-3 w-3" /></button>
            </template>
        </div>

        <div v-if="hasDiscount" class="flex items-center justify-end gap-1 text-[11px] leading-tight">
            <span class="text-slate-400 line-through">{{ $money(originalTotal) }}</span>
            <span class="font-medium text-rose-600">−{{ $money(discountAmount) }}</span>
            <button type="button" @click="item.discount_value = 0" title="Hủy giảm giá" aria-label="Hủy giảm giá" class="ml-0.5 font-bold text-rose-500 hover:text-rose-700">×</button>
        </div>
    </div>

</template>
