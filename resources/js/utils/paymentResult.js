import { createApp } from 'vue'
import PaymentResultModal from '@/Components/PaymentResultModal.vue'

// Gắn riêng vào body: không đụng ModalRoot (chỉ hiện modal trên cùng) và không mất khi chuyển trang.
let current = null
export function showPaymentResult(result) {
    current?.close()
    const host = document.createElement('div')
    document.body.appendChild(host)
    const close = () => { app.unmount(); host.remove(); current = null }
    const app = createApp(PaymentResultModal, { ...result, onClose: close })
    app.mount(host)
    current = { close }
}

// Tính kết quả cho phiếu sửa: phần thừa trừ nợ cũ (nếu chọn), phần thiếu ghi nợ.
export function showRepairPaymentResult(repair, payment) {
    const total = Number(repair.final_cost || 0)
    const paid = Number(payment.paid_amount || 0)
    const extra = Math.max(0, paid - total)
    const oldDebtPaid = repair.customer?.id && payment.pay_old_debt ? Math.min(Number(repair.customer.debt_balance || 0), extra) : 0
    showPaymentResult({ paid, change: extra - oldDebtPaid, debt: Math.max(0, total - paid), oldDebtPaid })
}
