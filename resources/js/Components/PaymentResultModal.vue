<script setup>
import { formatMoney } from '@/utils/format'

defineProps({
    title: { type: String, default: 'Thanh toán thành công' },
    paid: { type: Number, default: 0 },
    change: { type: Number, default: 0 },
    debt: { type: Number, default: 0 },
    oldDebtPaid: { type: Number, default: 0 },
})
const emit = defineEmits(['close'])
</script>

<template>
    <div class="fixed inset-0 z-[10200] flex items-center justify-center bg-slate-950/70 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm space-y-3 rounded-2xl bg-white p-5 text-center shadow-2xl">
            <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-emerald-100 text-3xl text-emerald-600">✓</div>
            <h2 class="text-lg font-bold text-slate-900">{{ title }}</h2>
            <dl class="space-y-1.5 rounded-xl bg-slate-50 p-3 text-sm">
                <div class="flex justify-between"><dt>Đã thanh toán</dt><dd class="font-bold">{{ formatMoney(paid) }}</dd></div>
                <div v-if="oldDebtPaid > 0" class="flex justify-between text-blue-700"><dt>Trong đó trả nợ cũ</dt><dd class="font-bold">{{ formatMoney(oldDebtPaid) }}</dd></div>
                <div v-if="change > 0" class="flex justify-between text-amber-700"><dt>Tiền thừa</dt><dd class="text-lg font-bold">{{ formatMoney(change) }}</dd></div>
                <div v-if="debt > 0" class="flex justify-between text-rose-700"><dt>Còn nợ</dt><dd class="text-lg font-bold">{{ formatMoney(debt) }}</dd></div>
            </dl>
            <button type="button" class="w-full rounded-xl bg-emerald-600 py-2.5 text-sm font-bold text-white hover:bg-emerald-700" @click="emit('close')">Đóng</button>
        </div>
    </div>
</template>
