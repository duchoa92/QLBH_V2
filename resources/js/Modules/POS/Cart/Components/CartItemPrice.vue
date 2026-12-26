<script setup>

import { computed, nextTick, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { Receipt } from 'lucide-vue-next'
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
const listPrice = computed(() => Number(props.item.list_price ?? props.item.price ?? 0))
const priceChanged = computed(() => Math.round(listPrice.value) !== Math.round(Number(props.item.price || 0)))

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
            <!-- Bấm thẳng vào giá để sửa đơn giá bán. -->
            <span ref="priceInput" class="inline-flex items-center gap-1">
                <template v-if="editing">
                    <span v-if="item.quantity > 1" class="text-[11px] text-slate-500">{{ item.quantity }} ×</span>
                    <FormattedNumberInput
                        v-model="draftPrice"
                        aria-label="Đơn giá bán"
                        class="h-7 w-28 rounded-md border border-green-500 px-2 text-right text-base font-extrabold text-green-700 outline-none focus:ring-2 focus:ring-green-100"
                        @blur="commitPrice"
                        @keydown.stop
                        @keydown.enter.prevent="commitPrice"
                        @keydown.esc.prevent="editing = false"
                    />
                </template>
                <button v-else type="button" class="rounded px-1 text-base font-extrabold leading-tight text-green-700 underline decoration-green-300 decoration-dashed underline-offset-4 hover:bg-green-50" title="Bấm để sửa đơn giá bán" @click="startEdit">{{ $money(lineTotal) }}</button>
            </span>
        </div>

        <!-- Chỉ hiện khi giá thay đổi (sửa giá hoặc giảm giá): giá cũ gạch ngang. -->
        <div v-if="priceChanged || hasDiscount" class="flex items-center justify-end gap-1 text-[11px] leading-tight">
            <span class="text-slate-400 line-through">{{ $money(listPrice * Number(item.quantity)) }}</span>
            <button v-if="hasDiscount" type="button" class="font-medium text-rose-600 hover:text-rose-700" title="Hủy giảm giá" aria-label="Hủy giảm giá" @click="item.discount_value = 0">−{{ $money(discountAmount) }} ×</button>
        </div>
    </div>

</template>
