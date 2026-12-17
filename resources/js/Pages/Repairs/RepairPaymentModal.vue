<script setup>
import { showRepairPaymentResult } from '@/utils/paymentResult';
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { toast } from 'vue-sonner';
import BaseModal from '@/Components/UI/BaseModal.vue';
import CheckoutModal from '@/Modules/POS/Payment/Components/CheckoutModal.vue';
import RepairAccessoriesNotice from './RepairAccessoriesNotice.vue';

// Modal thanh toán / trả máy độc lập: dùng khi quy trình sửa được mở từ nơi không có sẵn
// hộp thanh toán (vd. nút "Tiếp nhận sửa chữa" ở thanh trên cùng của mọi trang).
const props = defineProps({ repair: { type: Object, required: true } });
const emit = defineEmits(['close', 'updated']);

const loading = ref(false);
const hasCost = Number(props.repair.final_cost || 0) > 0;

const refreshRepairsPage = () => {
    emit('updated');
    if (window.location.pathname.includes('/repairs')) {
        router.reload({ preserveScroll: true, preserveState: true });
    }
};

const errorMessage = (error, fallback) => Object.values(error.response?.data?.errors || {}).flat()[0] || fallback;

const confirmPayment = async (payment) => {
    loading.value = true;
    try {
        await axios.post(route('repairs.return', props.repair.id), payment);
        showRepairPaymentResult(props.repair, payment);
        refreshRepairsPage();
        emit('close');
    } catch (error) {
        toast.error(errorMessage(error, 'Không thể xác nhận thanh toán'));
    } finally {
        loading.value = false;
    }
};

const confirmZeroReturn = async () => {
    if (loading.value) return;
    loading.value = true;
    try {
        await axios.post(route('repairs.return', props.repair.id), {
            payment_method: 'cash',
            paid_amount: 0,
            note: props.repair.warranty_covered_amount > 0 ? 'Toàn bộ chi phí được bảo hành' : 'Không phát sinh thanh toán',
        });
        showRepairPaymentResult(props.repair, { paid_amount: 0 });
        refreshRepairsPage();
        emit('close');
    } catch (error) {
        toast.error(errorMessage(error, 'Không thể xác nhận trả máy'));
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <CheckoutModal
        v-if="hasCost"
        :show="true"
        :loading="loading"
        :grand-total="Number(repair.final_cost || 0)"
        :selected-customer="repair.customer?.id ? { id: repair.customer.id, full_name: repair.customer.name, debt_balance: repair.customer.debt_balance } : null"
        :cart="[]"
        @close="emit('close')"
        @confirm="confirmPayment"
    >
        <template #notice>
            <RepairAccessoriesNotice :accessories="repair.accessories ?? []" />
        </template>
    </CheckoutModal>
    <BaseModal v-else title="Xác nhận trả máy" size="md" @close="!loading && emit('close')">
        <div class="space-y-4">
            <p class="text-sm text-slate-600">Phiếu <strong>{{ repair.code }}</strong> không phát sinh thanh toán. Kiểm tra phụ kiện trước khi giao máy cho khách.</p>
            <RepairAccessoriesNotice :accessories="repair.accessories ?? []" />
            <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
                <button type="button" :disabled="loading" class="rounded-xl border border-slate-200 px-4 py-2 text-xs font-semibold text-slate-600 transition hover:bg-slate-50 disabled:opacity-50" @click="emit('close')">Quay lại</button>
                <button type="button" :disabled="loading" class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-emerald-700 disabled:opacity-50" @click="confirmZeroReturn">{{ loading ? 'Đang xác nhận...' : 'Xác nhận trả máy' }}</button>
            </div>
        </div>
    </BaseModal>
</template>
