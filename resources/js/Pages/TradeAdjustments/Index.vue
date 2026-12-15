<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { formatMoney } from '@/utils/format'
import { toast } from 'vue-sonner'

defineOptions({ layout: AdminLayout })
const props = defineProps({ documents: Object, products: Array, customers: Array, suppliers: Array, filters: Object })
const labels = { customer_return: 'Khách trả hàng', supplier_return: 'Trả hàng nhà cung cấp', customer_warranty: 'Bảo hành khách hàng', supplier_warranty: 'Bảo hành nhà cung cấp', borrow: 'Mượn hàng', lend: 'Cho mượn hàng' }
const draft = reactive({ kind: 'customer_return', party_type: 'customer', party_id: '', party_name: '', due_date: '', note: '', items: [{ product_id: '', quantity: 1, unit_amount: 0, serial_number: '' }] })
const settlement = ref({})
const isStockOut = computed(() => ['supplier_return', 'lend'].includes(draft.kind))
watch(() => draft.kind, kind => { draft.party_type = kind.startsWith('customer_') ? 'customer' : kind.startsWith('supplier_') ? 'supplier' : 'store'; partyChanged() })
function addItem() { draft.items.push({ product_id: '', quantity: 1, unit_amount: 0, serial_number: '' }) }
function create() { router.post(route('trade-adjustments.store'), draft, { onSuccess: () => toast.success('Đã tạo chứng từ') }) }
function settlementFor(id) { if (!settlement.value[id]) settlement.value[id] = { method: 'cash', amount: '' }; return settlement.value[id] }
function settle(doc) {
    const row = settlement.value[doc.id]
    router.post(route('trade-adjustments.settle', doc.id), row, { onSuccess: () => { toast.success('Đã quyết toán'); settlement.value[doc.id] = { method: 'cash', amount: '' } } })
}
function partyChanged() { draft.party_id = ''; draft.party_name = '' }
</script>

<template>
<div class="mx-auto max-w-7xl space-y-6 p-4 md:p-6">
    <header><h1 class="text-2xl font-bold text-slate-800">Đổi trả, bảo hành và mượn hàng</h1><p class="mt-1 text-sm text-slate-500">Theo dõi sản phẩm, số dư còn phải trả/nhận và lịch sử quyết toán.</p></header>
    <section class="rounded-xl border bg-white p-5 shadow-sm">
        <h2 class="mb-4 font-semibold">Lập chứng từ</h2>
        <div class="grid gap-3 md:grid-cols-3">
            <label class="text-sm">Nghiệp vụ<select v-model="draft.kind" class="mt-1 w-full rounded-lg border-slate-300"><option v-for="(label,key) in labels" :key="key" :value="key">{{ label }}</option></select></label>
            <label class="text-sm">Đối tượng<select v-model="draft.party_type" @change="partyChanged" class="mt-1 w-full rounded-lg border-slate-300"><option value="customer">Khách hàng</option><option value="supplier">Nhà cung cấp</option><option value="store">Cửa hàng khác</option></select></label>
            <label v-if="draft.party_type === 'customer'" class="text-sm">Khách hàng<select v-model="draft.party_id" class="mt-1 w-full rounded-lg border-slate-300"><option value="">Chọn khách</option><option v-for="c in customers" :key="c.id" :value="c.id">{{ c.full_name }} · {{ c.phone }}</option></select></label>
            <label v-else-if="draft.party_type === 'supplier'" class="text-sm">Nhà cung cấp<select v-model="draft.party_id" class="mt-1 w-full rounded-lg border-slate-300"><option value="">Chọn nhà cung cấp</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }} · {{ s.phone }}</option></select></label>
            <label v-else class="text-sm">Tên cửa hàng<input v-model="draft.party_name" class="mt-1 w-full rounded-lg border-slate-300" placeholder="Tên cửa hàng đối tác"></label>
            <label class="text-sm">Hạn quyết toán<input v-model="draft.due_date" type="date" class="mt-1 w-full rounded-lg border-slate-300"></label>
            <label class="text-sm md:col-span-2">Ghi chú<input v-model="draft.note" class="mt-1 w-full rounded-lg border-slate-300"></label>
        </div>
        <div class="mt-4 space-y-2">
            <div v-for="(item,i) in draft.items" :key="i" class="grid gap-2 rounded-lg bg-slate-50 p-3 md:grid-cols-[2fr_100px_150px_1fr]">
                <select v-model="item.product_id" @change="item.unit_amount = Number(products.find(p => p.id == item.product_id)?.cost_price || 0)" class="rounded-lg border-slate-300"><option value="">Chọn sản phẩm</option><option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} · {{ p.sku }} · tồn {{ p.stock }}</option></select>
                <input v-model.number="item.quantity" type="number" min="1" class="rounded-lg border-slate-300" placeholder="SL">
                <input v-model.number="item.unit_amount" type="number" min="0" class="rounded-lg border-slate-300" placeholder="Đơn giá">
                <input v-model="item.serial_number" class="rounded-lg border-slate-300" placeholder="IMEI / serial (nếu có)">
            </div>
            <button type="button" @click="addItem" class="text-sm font-medium text-indigo-600">+ Thêm sản phẩm</button>
        </div>
        <button @click="create" class="mt-4 rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700">Lưu chứng từ</button>
        <p class="mt-2 text-xs text-slate-500">{{ isStockOut ? 'Nghiệp vụ này xuất tồn ngay khi ghi nhận.' : 'Nghiệp vụ này nhận hàng vào tồn ngay khi ghi nhận.' }} Bảo hành chỉ ghi nhận giá trị và công nợ; sản phẩm đang bảo hành chưa tự điều chỉnh tồn.</p>
    </section>

    <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
        <div class="border-b p-4"><h2 class="font-semibold">Sổ chứng từ và công nợ</h2></div>
        <div class="divide-y">
            <article v-for="doc in documents.data" :key="doc.id" class="space-y-3 p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div><div class="font-semibold">{{ doc.code }} · {{ labels[doc.kind] }}</div><div class="text-sm text-slate-500">{{ doc.party_name || (doc.party_type === 'customer' ? customers.find(c => c.id === doc.party_id)?.full_name : suppliers.find(s => s.id === doc.party_id)?.name) || '—' }} · {{ new Date(doc.created_at).toLocaleString('vi-VN') }}</div></div>
                    <div class="text-right"><div class="font-semibold">Còn {{ formatMoney(Math.max(0, Number(doc.total_amount)-Number(doc.settled_amount))) }}</div><span class="text-xs" :class="doc.status === 'settled' ? 'text-green-700' : 'text-amber-700'">{{ doc.status === 'settled' ? 'Đã quyết toán' : 'Còn công nợ' }}</span></div>
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600"><span v-for="item in doc.items" :key="item.id">{{ item.product?.name }} × {{ item.quantity }} — {{ formatMoney(item.line_amount) }}</span></div>
                <div v-if="doc.settlements?.length" class="text-xs text-slate-500">Quyết toán: <span v-for="(s,i) in doc.settlements" :key="s.id">{{ i ? ' · ' : '' }}{{ s.method === 'product' ? `${s.product?.name || 'Sản phẩm'} × ${s.quantity}` : ({cash:'Tiền mặt',bank:'Chuyển khoản',debt:'Ghi nợ'})[s.method] }} {{ formatMoney(s.amount) }}</span></div>
                <form v-if="doc.status !== 'settled'" @submit.prevent="settle(doc)" class="grid gap-2 rounded-lg bg-indigo-50 p-3 md:grid-cols-[150px_150px_1fr_120px]">
                    <select v-model="settlementFor(doc.id).method" class="rounded-lg border-slate-300"><option value="cash">Tiền mặt</option><option value="bank">Chuyển khoản</option><option value="product">Trả bằng sản phẩm</option></select>
                    <input v-model="settlementFor(doc.id).amount" type="number" min="0.01" step="0.01" required class="rounded-lg border-slate-300" placeholder="Giá trị quyết toán">
                    <template v-if="settlementFor(doc.id).method === 'product'"><select v-model="settlementFor(doc.id).product_id" required class="rounded-lg border-slate-300"><option value="">Chọn sản phẩm</option><option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} · tồn {{ p.stock }}</option></select><input v-model="settlementFor(doc.id).quantity" type="number" min="1" required class="rounded-lg border-slate-300" placeholder="Số lượng"></template>
                    <button class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white">Ghi quyết toán</button>
                </form>
            </article>
            <div v-if="!documents.data?.length" class="p-10 text-center text-slate-500">Chưa có chứng từ.</div>
        </div>
        <div v-if="documents.links?.length > 3" class="flex justify-center gap-1 border-t p-3"><a v-for="link in documents.links" :key="link.label" :href="link.url || '# '" @click.prevent="link.url && router.visit(link.url)" class="rounded px-3 py-1 text-sm" :class="link.active ? 'bg-indigo-600 text-white' : 'bg-slate-100'" v-html="link.label"></a></div>
    </section>
</div>
</template>
