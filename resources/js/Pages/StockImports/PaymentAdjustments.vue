<script setup>
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import { formatNumber, parseMoneyInput } from '@/utils/format'

// Giảm giá, phí phụ và ghi chú của phiếu nhập: nhập ngay ở bước thanh toán.
defineProps({
    discount: { type: Number, default: 0 },
    extraFee: { type: Number, default: 0 },
    note: { type: String, default: '' },
})
const emit = defineEmits(['update:discount', 'update:extraFee', 'update:note'])
</script>

<template>
    <div class="space-y-2.5">
        <div class="grid grid-cols-2 gap-2.5">
            <FloatingInput
                :model-value="discount ? formatNumber(discount) : ''"
                type="text"
                inputmode="numeric"
                label="Giảm giá"
                @focus="$event.target.select()"
                @update:model-value="emit('update:discount', Math.max(0, parseMoneyInput($event)))"
            />
            <FloatingInput
                :model-value="extraFee ? formatNumber(extraFee) : ''"
                type="text"
                inputmode="numeric"
                label="Phí phụ (vận chuyển, bốc xếp...)"
                @focus="$event.target.select()"
                @update:model-value="emit('update:extraFee', Math.max(0, parseMoneyInput($event)))"
            />
        </div>
        <FloatingInput
            :model-value="note"
            type="text"
            label="Ghi chú phiếu nhập"
            maxlength="1000"
            @update:model-value="emit('update:note', $event)"
        />
    </div>
</template>
