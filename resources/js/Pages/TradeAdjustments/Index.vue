<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { ArrowDownLeft, ArrowUpRight, BadgeCheck, Boxes, CircleDollarSign, ClipboardList, FilePlus2, Handshake, PackageCheck, Plus, Search, Truck, UserRound, X } from 'lucide-vue-next'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { formatMoney } from '@/utils/format'
import { toast } from 'vue-sonner'

defineOptions({ layout: AdminLayout })
const props = defineProps({ documents: Object, products: Array, customers: Array, suppliers: Array, filters: Object })
const labels = { customer_return: 'Khách trả hàng', supplier_return: 'Trả hàng nhà cung cấp', customer_warranty: 'Bảo hành khách hàng', supplier_warranty: 'Bảo hành nhà cung cấp', borrow: 'Mượn hàng', lend: 'Cho mượn hàng' }
const tabs = [
    { id: 'customer', title: 'Đổi trả & BH khách hàng', icon: UserRound, kinds: ['customer_return', 'customer_warranty'] },
    { id: 'supplier', title: 'Đổi trả & BH nhà cung cấp', icon: Truck, kinds: ['supplier_return', 'supplier_warranty'] },
    { id: 'interstore', title: 'Vay mượn liên cửa hàng', icon: Handshake, kinds: ['borrow', 'lend'] },
]
const activeTab = ref('customer')
const filterStatus = ref('all')
const search = ref('')
const showCreate = ref(false)
const draft = reactive({ kind: 'customer_return', party_type: 'customer', party_id: '', party_name: '', due_date: '', note: '', items: [{ product_id: '', quantity: 1, unit_amount: 0, serial_number: '' }] })
const settlement = ref({})
const activeKinds = computed(() => tabs.find(tab => tab.id === activeTab.value)?.kinds || [])
const rows = computed(() => (props.documents?.data || []).filter(doc => {
    if (!activeKinds.value.includes(doc.kind)) return false
    if (filterStatus.value !== 'all' && (filterStatus.value === 'settled' ? doc.status !== 'settled' : doc.status === 'settled')) return false
    const term = search.value.trim().toLocaleLowerCase('vi')
    return !term || [doc.code, doc.party_name, ...((doc.items || []).map(item => item.product?.name))].some(value => String(value || '').toLocaleLowerCase('vi').includes(term))
}))
const currentDocs = computed(() => (props.documents?.data || []).filter(doc => activeKinds.value.includes(doc.kind)))
const summary = computed(() => ({
    count: currentDocs.value.length,
    open: currentDocs.value.filter(doc => doc.status !== 'settled').length,
    balance: currentDocs.value.reduce((sum, doc) => sum + Math.max(0, Number(doc.total_amount) - Number(doc.settled_amount)), 0),
    quantity: currentDocs.value.reduce((sum, doc) => sum + (doc.items || []).reduce((n, item) => n + Number(item.quantity || 0), 0), 0),
}))
const activeTitle = computed(() => tabs.find(tab => tab.id === activeTab.value)?.title)
const isStockOut = computed(() => ['supplier_return', 'lend'].includes(draft.kind))
watch(() => draft.kind, kind => { draft.party_type = kind.startsWith('customer_') ? 'customer' : kind.startsWith('supplier_') ? 'supplier' : 'store'; draft.party_id = ''; draft.party_name = '' })
watch(activeTab, tab => { filterStatus.value = 'all'; search.value = ''; draft.kind = tabs.find(item => item.id === tab)?.kinds[0] || 'customer_return' })
function openCreate() { showCreate.value = true }
function addItem() { draft.items.push({ product_id: '', quantity: 1, unit_amount: 0, serial_number: '' }) }
function create() { router.post(route('trade-adjustments.store'), draft, { onSuccess: () => { toast.success('Đã tạo chứng từ'); showCreate.value = false } }) }
function settlementFor(id) { if (!settlement.value[id]) settlement.value[id] = { method: 'cash', amount: '' }; return settlement.value[id] }
function settle(doc) { router.post(route('trade-adjustments.settle', doc.id), settlement.value[doc.id], { onSuccess: () => { toast.success('Đã ghi nhận quyết toán'); settlement.value[doc.id] = { method: 'cash', amount: '' } } }) }
function partyName(doc) { return doc.party_name || (doc.party_type === 'customer' ? props.customers.find(c => c.id === doc.party_id)?.full_name : props.suppliers.find(s => s.id === doc.party_id)?.name) || '—' }
</script>

<template>
<div class="min-h-full bg-slate-50 text-slate-800">
    <div class="sticky top-0 z-20 border-b border-slate-200 bg-white shadow-sm">
        <div class="mx-auto max-w-7xl px-4 sm:px-6">
            <div class="flex h-16 items-center justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <div class="rounded-xl bg-indigo-600 p-2.5 text-white shadow-sm"><Boxes class="h-5 w-5" /></div>
                    <div class="min-w-0"><h1 class="truncate text-base font-bold text-slate-900 sm:text-lg">Quản lý đổi trả & bảo hành <span class="ml-1 rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700">RMA & B2B</span></h1><p class="hidden text-xs text-slate-500 sm:block">Theo dõi hàng hóa, công nợ và quyết toán</p></div>
                </div>
                <button @click="openCreate" class="inline-flex shrink-0 items-center gap-2 rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700"><Plus class="h-4 w-4" /><span class="hidden sm:inline">Tạo chứng từ</span></button>
            </div>
            <nav class="-mb-px flex gap-1 overflow-x-auto" aria-label="Phân hệ đổi trả và bảo hành">
                <button v-for="tab in tabs" :key="tab.id" @click="activeTab = tab.id" class="inline-flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-3 text-sm font-medium transition sm:px-4" :class="activeTab === tab.id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700'"><component :is="tab.icon" class="h-4 w-4" />{{ tab.title }}<span class="rounded-full px-2 py-0.5 text-xs" :class="activeTab === tab.id ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-600'">{{ (props.documents?.data || []).filter(doc => tab.kinds.includes(doc.kind)).length }}</span></button>
            </nav>
        </div>
    </div>

    <main class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><div class="flex items-center justify-between text-sm text-slate-500"><span>Chứng từ</span><ClipboardList class="h-4 w-4 text-indigo-500" /></div><div class="mt-2 text-2xl font-bold text-slate-900">{{ summary.count }}</div><div class="mt-1 text-xs text-slate-500">{{ activeTitle }}</div></div>
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><div class="flex items-center justify-between text-sm text-slate-500"><span>Đang mở</span><BadgeCheck class="h-4 w-4 text-amber-500" /></div><div class="mt-2 text-2xl font-bold text-amber-700">{{ summary.open }}</div><div class="mt-1 text-xs text-slate-500">Chờ xử lý hoặc quyết toán</div></div>
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><div class="flex items-center justify-between text-sm text-slate-500"><span>Số dư còn lại</span><CircleDollarSign class="h-4 w-4 text-rose-500" /></div><div class="mt-2 truncate text-xl font-bold text-rose-700">{{ formatMoney(summary.balance) }}</div><div class="mt-1 text-xs text-slate-500">Giá trị cần đối soát</div></div>
            <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><div class="flex items-center justify-between text-sm text-slate-500"><span>Sản phẩm liên quan</span><PackageCheck class="h-4 w-4 text-sky-600" /></div><div class="mt-2 text-2xl font-bold text-slate-900">{{ summary.quantity }}</div><div class="mt-1 text-xs text-slate-500">Tổng số lượng trên chứng từ</div></div>
        </div>

        <section class="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:flex-row lg:items-center">
            <div class="flex flex-1 flex-col gap-3 sm:flex-row">
                <label class="relative block flex-1 lg:max-w-md"><Search class="absolute left-3.5 top-2.5 h-4 w-4 text-slate-400" /><input v-model="search" class="w-full rounded-lg border-slate-300 py-2 pl-10 pr-3 text-sm focus:border-indigo-500 focus:ring-indigo-500" :placeholder="activeTab === 'interstore' ? 'Tìm mã phiếu, cửa hàng, sản phẩm…' : 'Tìm mã phiếu, đối tượng, sản phẩm…'"></label>
                <select v-model="filterStatus" class="rounded-lg border-slate-300 bg-white px-3 py-2 text-sm focus:border-indigo-500 focus:ring-indigo-500"><option value="all">Mọi trạng thái</option><option value="open">Còn công nợ / đang xử lý</option><option value="settled">Đã quyết toán</option></select>
            </div>
            <button @click="openCreate" class="inline-flex items-center justify-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700"><FilePlus2 class="h-4 w-4" />{{ activeTab === 'customer' ? 'Tạo phiếu khách hàng' : activeTab === 'supplier' ? 'Tạo phiếu gửi nhà cung cấp' : 'Tạo phiếu vay / cho vay' }}</button>
        </section>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4"><div><h2 class="font-bold text-slate-800">{{ activeTab === 'interstore' ? 'Danh sách phiếu vay / cho vay' : 'Danh sách chứng từ' }}</h2><p class="mt-0.5 text-xs text-slate-500">{{ rows.length }} chứng từ đang hiển thị · số tiền còn lại được theo dõi theo từng phiếu</p></div><div v-if="activeTab === 'interstore'" class="hidden items-center gap-1 text-xs text-slate-500 sm:flex"><ArrowDownLeft class="h-4 w-4 text-amber-600" /> Mượn vào <ArrowUpRight class="ml-2 h-4 w-4 text-sky-600" /> Cho mượn</div></div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3 text-left">Mã phiếu / ngày</th><th class="px-4 py-3 text-left">Đối tượng</th><th class="px-4 py-3 text-left">Nghiệp vụ / sản phẩm</th><th class="px-4 py-3 text-right">Giá trị phiếu</th><th class="px-4 py-3 text-right">Còn lại</th><th class="px-4 py-3 text-center">Trạng thái</th><th class="px-4 py-3 text-left">Quyết toán</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="doc in rows" :key="doc.id" class="align-top transition hover:bg-slate-50/70">
                            <td class="whitespace-nowrap px-4 py-4"><div class="font-semibold text-indigo-700">{{ doc.code }}</div><div class="mt-1 text-xs text-slate-500">{{ new Date(doc.created_at).toLocaleDateString('vi-VN') }}<span v-if="doc.due_date"> · hạn {{ new Date(doc.due_date).toLocaleDateString('vi-VN') }}</span></div></td>
                            <td class="min-w-40 px-4 py-4"><div class="font-medium text-slate-800">{{ partyName(doc) }}</div><div class="mt-1 text-xs text-slate-500">{{ doc.party_type === 'customer' ? 'Khách hàng' : doc.party_type === 'supplier' ? 'Nhà cung cấp' : 'Cửa hàng đối tác' }}</div></td>
                            <td class="min-w-56 px-4 py-4"><span class="rounded-md bg-indigo-50 px-2 py-1 text-xs font-medium text-indigo-700">{{ labels[doc.kind] }}</span><div v-for="item in doc.items" :key="item.id" class="mt-2 text-xs text-slate-600">{{ item.product?.name }} <span class="text-slate-400">× {{ item.quantity }}</span><span v-if="item.serial_number" class="block text-[11px] text-slate-400">IMEI: {{ item.serial_number }}</span></div><div v-if="doc.note" class="mt-2 max-w-xs truncate text-xs italic text-slate-400">{{ doc.note }}</div></td>
                            <td class="whitespace-nowrap px-4 py-4 text-right font-medium text-slate-700">{{ formatMoney(doc.total_amount) }}</td>
                            <td class="whitespace-nowrap px-4 py-4 text-right font-semibold" :class="Number(doc.total_amount) > Number(doc.settled_amount) ? 'text-rose-700' : 'text-emerald-700'">{{ formatMoney(Math.max(0, Number(doc.total_amount) - Number(doc.settled_amount))) }}</td>
                            <td class="px-4 py-4 text-center"><span class="inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium" :class="doc.status === 'settled' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'">{{ doc.status === 'settled' ? 'Đã quyết toán' : 'Đang theo dõi' }}</span></td>
                            <td class="min-w-64 px-4 py-4"><div v-if="doc.settlements?.length" class="mb-2 space-y-1 text-xs text-slate-500"><div v-for="s in doc.settlements" :key="s.id">{{ s.method === 'product' ? `${s.product?.name || 'Sản phẩm'} × ${s.quantity}` : ({ cash: 'Tiền mặt', bank: 'Chuyển khoản', debt: 'Ghi nợ' })[s.method] }} · {{ formatMoney(s.amount) }}</div></div>
                                <form v-if="doc.status !== 'settled'" @submit.prevent="settle(doc)" class="space-y-2 rounded-lg bg-slate-50 p-2.5">
                                    <div class="flex gap-2"><select v-model="settlementFor(doc.id).method" class="min-w-0 flex-1 rounded-md border-slate-300 py-1.5 text-xs"><option value="cash">Tiền mặt</option><option value="bank">Chuyển khoản</option><option value="product">Sản phẩm</option></select><input v-model="settlementFor(doc.id).amount" type="number" min="0.01" step="0.01" required class="w-28 rounded-md border-slate-300 py-1.5 text-xs" placeholder="Giá trị"></div>
                                    <div v-if="settlementFor(doc.id).method === 'product'" class="flex gap-2"><select v-model="settlementFor(doc.id).product_id" required class="min-w-0 flex-1 rounded-md border-slate-300 py-1.5 text-xs"><option value="">Chọn sản phẩm</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }} · tồn {{ product.stock }}</option></select><input v-model="settlementFor(doc.id).quantity" type="number" min="1" required class="w-20 rounded-md border-slate-300 py-1.5 text-xs" placeholder="SL"></div>
                                    <button class="inline-flex items-center gap-1 rounded-md bg-emerald-600 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-emerald-700"><CircleDollarSign class="h-3.5 w-3.5" />Ghi quyết toán</button>
                                </form><span v-else class="text-xs text-emerald-700">Đã hoàn tất đối soát</span>
                            </td>
                        </tr>
                        <tr v-if="!rows.length"><td colspan="7" class="px-6 py-14 text-center"><div class="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-slate-100 text-slate-400"><ClipboardList class="h-5 w-5" /></div><p class="mt-3 font-medium text-slate-700">Chưa có chứng từ phù hợp</p><p class="mt-1 text-sm text-slate-500">Tạo phiếu mới để bắt đầu theo dõi đổi trả, bảo hành hoặc vay mượn.</p><button @click="openCreate" class="mt-4 text-sm font-semibold text-indigo-600 hover:text-indigo-700">+ Tạo chứng từ</button></td></tr>
                    </tbody>
                </table>
            </div>
            <div v-if="documents.links?.length > 3" class="flex justify-center gap-1 border-t border-slate-200 p-3"><a v-for="link in documents.links" :key="link.label" :href="link.url || '#'" @click.prevent="link.url && router.visit(link.url)" class="rounded px-3 py-1 text-sm" :class="link.active ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700'" v-html="link.label"></a></div>
        </section>
    </main>

    <div v-if="showCreate" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/40 p-3 sm:items-center sm:p-6" @click.self="showCreate = false">
        <section class="my-4 w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <header class="flex items-start justify-between border-b border-slate-200 px-5 py-4"><div><h2 class="text-lg font-bold text-slate-900">Tạo chứng từ {{ activeTitle.toLocaleLowerCase('vi') }}</h2><p class="mt-1 text-sm text-slate-500">Nhập đối tượng và hàng hóa để ghi nhận phát sinh.</p></div><button @click="showCreate = false" class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-700"><X class="h-5 w-5" /></button></header>
            <form @submit.prevent="create" class="space-y-5 p-5">
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Nghiệp vụ<select v-model="draft.kind" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal focus:border-indigo-500 focus:ring-indigo-500"><option v-for="kind in tabs.find(tab => tab.id === activeTab)?.kinds" :key="kind" :value="kind">{{ labels[kind] }}</option></select></label>
                    <label class="text-sm font-medium text-slate-700">Đối tượng <select v-model="draft.party_type" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal focus:border-indigo-500 focus:ring-indigo-500"><option value="customer">Khách hàng</option><option value="supplier">Nhà cung cấp</option><option value="store">Cửa hàng khác</option></select></label>
                    <label v-if="draft.party_type === 'customer'" class="text-sm font-medium text-slate-700">Khách hàng<select v-model="draft.party_id" required class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn khách hàng</option><option v-for="customer in customers" :key="customer.id" :value="customer.id">{{ customer.full_name }} · {{ customer.phone }}</option></select></label>
                    <label v-else-if="draft.party_type === 'supplier'" class="text-sm font-medium text-slate-700">Nhà cung cấp<select v-model="draft.party_id" required class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn nhà cung cấp</option><option v-for="supplier in suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }} · {{ supplier.phone }}</option></select></label>
                    <label v-else class="text-sm font-medium text-slate-700">Tên cửa hàng đối tác<input v-model="draft.party_name" required class="mt-1.5 w-full rounded-lg border-slate-300 font-normal" placeholder="Nhập tên cửa hàng"></label>
                    <label class="text-sm font-medium text-slate-700">Hạn quyết toán<input v-model="draft.due_date" type="date" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Ghi chú<input v-model="draft.note" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal" placeholder="Thông tin bổ sung"></label>
                </div>
                <div><div class="mb-2 flex items-center justify-between"><h3 class="text-sm font-semibold text-slate-800">Sản phẩm</h3><button type="button" @click="addItem" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600"><Plus class="h-4 w-4" />Thêm dòng</button></div>
                    <div class="space-y-2">
                        <div v-for="(item,index) in draft.items" :key="index" class="grid gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-[minmax(0,2fr)_80px_130px_minmax(0,1fr)]">
                            <select v-model="item.product_id" required @change="item.unit_amount = Number(products.find(product => product.id == item.product_id)?.cost_price || 0)" class="min-w-0 rounded-lg border-slate-300 text-sm"><option value="">Chọn sản phẩm</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }} · {{ product.sku }} · tồn {{ product.stock }}</option></select>
                            <input v-model.number="item.quantity" type="number" min="1" required class="rounded-lg border-slate-300 text-sm" placeholder="SL">
                            <input v-model.number="item.unit_amount" type="number" min="0" required class="rounded-lg border-slate-300 text-sm" placeholder="Đơn giá">
                            <input v-model="item.serial_number" class="rounded-lg border-slate-300 text-sm" placeholder="IMEI / serial">
                        </div>
                    </div>
                </div>
                <div class="rounded-lg bg-slate-50 px-3 py-2.5 text-xs text-slate-500">{{ isStockOut ? 'Nghiệp vụ này xuất hàng khỏi tồn kho.' : 'Nghiệp vụ này ghi nhận hàng vào tồn kho.' }} Với phiếu bảo hành, ghi chú IMEI và tình trạng sản phẩm để tiện theo dõi.</div>
                <footer class="flex justify-end gap-2 border-t border-slate-100 pt-4"><button type="button" @click="showCreate = false" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Hủy</button><button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Lưu chứng từ</button></footer>
            </form>
        </section>
    </div>
</div>
</template>
