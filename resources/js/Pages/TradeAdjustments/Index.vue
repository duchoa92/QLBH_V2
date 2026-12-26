<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import {
    AlertTriangle, ArrowLeft, ArrowDownLeft, ArrowUpRight, Boxes, Check, CircleDollarSign, ClipboardList, ExternalLink, Handshake,
    Loader2, PackageCheck, Plus, ReceiptText, Search, ShieldAlert, ShieldCheck, ShieldX, Smartphone, Truck, Undo2, UserRound, Wrench, X,
} from 'lucide-vue-next'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { formatMoney } from '@/utils/format'
import ScanPicker from './ScanPicker.vue'
import ReturnExchangeModal from './ReturnExchangeModal.vue'
import { toast } from 'vue-sonner'
import HighlightText from '@/Components/UI/HighlightText.vue'

defineOptions({ layout: AdminLayout })
const props = defineProps({ documents: Object, products: Array, customers: Array, suppliers: Array, filters: Object, tabCounts: Object, prefill: Object })

const page = usePage()
const canCreate = computed(() => (page.props.auth?.permissions || []).includes('stock_imports.create'))

/* ------------------------------------------------------------------ Nhãn & cấu hình */
const labels = { customer_return: 'Khách trả hàng / đổi trả', supplier_return: 'Trả hàng nhà cung cấp', customer_warranty: 'Bảo hành khách hàng', supplier_warranty: 'Bảo hành nhà cung cấp', borrow: 'Mượn hàng', lend: 'Cho mượn hàng' }
const tabs = [
    { id: 'customer', title: 'Khách hàng', sub: 'Bảo hành & đổi trả', icon: UserRound, kinds: ['customer_warranty'] },
    { id: 'supplier', title: 'Nhà cung cấp', sub: 'Gửi BH & trả hàng', icon: Truck, kinds: ['supplier_warranty', 'supplier_return'] },
    { id: 'interstore', title: 'Vay mượn', sub: 'Liên cửa hàng', icon: Handshake, kinds: ['borrow', 'lend'] },
]
const stageFilters = [
    { id: 'open', label: 'Đang xử lý' }, { id: 'received', label: 'Mới tiếp nhận' }, { id: 'processing', label: 'Đang làm' },
    { id: 'completed', label: 'Hoàn tất' }, { id: 'rejected', label: 'Từ chối' }, { id: 'all', label: 'Tất cả' },
]
const stageMeta = {
    received: { label: 'Tiếp nhận', class: 'bg-sky-50 text-sky-700 ring-sky-200' },
    processing: { label: 'Đang xử lý', class: 'bg-amber-50 text-amber-700 ring-amber-200' },
    completed: { label: 'Hoàn tất', class: 'bg-emerald-50 text-emerald-700 ring-emerald-200' },
    rejected: { label: 'Từ chối', class: 'bg-rose-50 text-rose-700 ring-rose-200' },
}
const resolutionLabel = { repair: 'Sửa bảo hành', send_supplier: 'Gửi nhà cung cấp', refund: 'Hoàn tiền / nhận máy về', reject: 'Từ chối bảo hành', exchange: 'Đổi sang sản phẩm khác', exchange_now: 'Đổi ngay cho khách', supplier_exchange: 'NCC đổi máy mới' }
const deviceStatusLabel = { in_stock: 'Trong kho', sold: 'Đã bán', at_supplier: 'Đang ở nhà cung cấp', supplier_returned: 'Đã trả nhà cung cấp', defective: 'Máy lỗi (chờ đổi NCC)' }
const warrantyClass = { active: 'bg-emerald-50 text-emerald-700 ring-emerald-200', expired: 'bg-rose-50 text-rose-700 ring-rose-200', voided: 'bg-rose-50 text-rose-700 ring-rose-200', none: 'bg-slate-50 text-slate-500 ring-slate-200', not_sold: 'bg-slate-50 text-slate-500 ring-slate-200' }
const kindsFor = (tabId) => tabs.find(t => t.id === tabId)?.kinds || []

const activeTab = ref(props.filters?.tab || 'customer')
const stage = ref(props.filters?.stage || 'open')
const search = ref(props.filters?.search || '')
const quick = ref('')

const fmtDate = (v) => (v ? new Date(v).toLocaleDateString('vi-VN') : '—')
const fmtDateTime = (v) => (v ? new Date(v).toLocaleString('vi-VN', { dateStyle: 'short', timeStyle: 'short' }) : '—')
const remainingText = (w) => {
    if (!w) return ''
    if (w.state === 'active') return `Còn ${w.remaining_days} ngày · đến ${fmtDate(w.expires_at)}`
    if (w.state === 'expired') return `Hết hạn ${fmtDate(w.expires_at)}`
    return w.label || ''
}

/* ------------------------------------------------------------------ Danh sách (lọc phía máy chủ) */
let searchTimer = null
const load = (extra = {}) => router.get(route('trade-adjustments.index'), { tab: activeTab.value, stage: stage.value, search: search.value || undefined, ...extra }, { preserveState: true, preserveScroll: true, replace: true, only: ['documents', 'filters', 'tabCounts'] })
const switchTab = (id) => { activeTab.value = id; stage.value = 'open'; search.value = ''; load() }
const setStage = (id) => { stage.value = id; load() }
watch(search, () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => load(), 350) })
onBeforeUnmount(() => { clearTimeout(searchTimer); clearTimeout(deviceTimer) })

const showReturn = ref(false)
const rows = computed(() => props.documents?.data || [])
const summary = computed(() => ({
    count: props.documents?.total ?? rows.value.length,
    balance: rows.value.reduce((sum, d) => sum + Math.max(0, Number(d.total_amount) - Number(d.settled_amount)), 0),
    open: props.tabCounts?.[activeTab.value] ?? 0,
}))
const balanceOf = (doc) => Math.max(0, Number(doc.total_amount) - Number(doc.settled_amount))
const deviceOf = (doc) => doc.items?.find(i => i.serial_number) || null
// NCC mặc định: NCC của máy, không có thì NCC của lần nhập gần nhất của sản phẩm (máy chủ đã tính sẵn).
const defaultSupplierOf = (doc) => doc.items?.find(i => i.default_supplier_id)?.default_supplier_id || deviceOf(doc)?.imei?.supplier_id || ''
const partyName = (doc) => doc.party_name || (doc.party_type === 'customer' ? props.customers.find(c => c.id === doc.party_id)?.full_name : props.suppliers.find(s => s.id === doc.party_id)?.name) || '—'
const partyPhone = (doc) => (doc.party_type === 'customer' ? props.customers.find(c => c.id === doc.party_id)?.phone : props.suppliers.find(s => s.id === doc.party_id)?.phone) || ''

/* ------------------------------------------------------------------ Xử lý hồ sơ */
const dialog = reactive({ open: false, doc: null, action: '', note: '', supplier_id: '', busy: false, replacement: null, replacement_quantity: 1, to_supplier: false, new_imei: '', new_serial: '', new_cost_price: '', replacement_variant_id: '', replacement_unit_price: '', amount: ''})
// Đổi sang sản phẩm khác thì bỏ biến thể đã chọn trước đó.
watch(() => dialog.replacement, () => { dialog.replacement_variant_id = '' })
const actionMeta = {
    reject: { title: 'Từ chối bảo hành', hint: 'Nêu rõ lý do (hết hạn, lỗi do người dùng, hư hỏng nước...). Máy được trả lại cho khách.', needNote: true, button: 'Từ chối bảo hành', tone: 'rose' },
    send_supplier: { title: 'Gửi nhà cung cấp bảo hành', hint: 'Hệ thống tạo phiếu gửi nhà cung cấp, máy chuyển sang "Đang ở nhà cung cấp" và theo dõi đến khi nhận về.', needSupplier: true, button: 'Tạo phiếu gửi NCC', tone: 'indigo' },
    refund: { title: 'Hoàn tiền cho khách', hint: 'Nhận máy về kho và hoàn đúng số tiền khách đã mua. Sau đó ghi nhận quyết toán ở phiếu.', button: 'Nhận máy & tạo khoản hoàn', tone: 'amber' },
    exchange_now: { title: 'Đổi ngay cho khách', hint: 'Giao máy / sản phẩm khác từ kho cho khách (quét IMEI hoặc mã vạch). Kho tự trừ hàng giao đổi; máy lỗi được đánh dấu "Máy lỗi" và KHÔNG tính vào tồn bán được. Có thể gửi luôn hàng lỗi cho NCC để chờ đổi lại.', button: 'Giao đổi cho khách', tone: 'emerald' },
    supplier_exchange: { title: 'NCC đổi máy / hàng mới', hint: 'Nhập (hoặc quét) IMEI / Serial máy mới NCC đổi cho. Máy mới được nhập vào kho, máy cũ ở lại NCC — tồn kho khớp thực tế.', button: 'Nhập máy đổi vào kho', tone: 'emerald' },
    supplier_refund: { title: 'NCC hoàn tiền / ghi giảm công nợ', hint: 'NCC không sửa / không đổi mà hoàn tiền. Máy ở lại NCC; nhập số tiền NCC hoàn rồi quyết toán ở phiếu.', button: 'Ghi nhận NCC hoàn tiền', tone: 'amber' },
    complete: { title: 'Hoàn tất hồ sơ', hint: 'Xác nhận đã xử lý xong và (với bảo hành khách) đã trả máy cho khách.', button: 'Hoàn tất', tone: 'emerald' },
}
function openDialog(doc, action) {
    Object.assign(dialog, { open: true, doc, action, note: '', supplier_id: '', busy: false, replacement: null, replacement_quantity: Number(deviceOf(doc)?.quantity || doc.items?.[0]?.quantity || 1), to_supplier: false, new_imei: '', new_serial: '', new_cost_price: '' , replacement_variant_id: '', replacement_unit_price: '', amount: ''})
    if (action === 'exchange_now' || action === 'send_supplier') dialog.supplier_id = defaultSupplierOf(doc)
}
function submitDialog() {
    const meta = actionMeta[dialog.action]
    if (meta.needNote && !dialog.note.trim()) return toast.error('Nhập lý do.')
    const payload = { action: dialog.action, note: dialog.note || undefined, supplier_id: dialog.supplier_id || undefined }
    const first = dialog.doc.items?.[0]
    if (dialog.action === 'exchange_now') {
        if (!dialog.replacement) return toast.error('Quét hoặc chọn máy / sản phẩm giao đổi cho khách.')
        if (dialog.replacement.type === 'imei') payload.replacement_imei_id = dialog.replacement.id
        else {
            payload.replacement_product_id = dialog.replacement.product_id; payload.replacement_quantity = Number(dialog.replacement_quantity || 1)
            if (dialog.replacement.variants?.length) {
                if (!dialog.replacement_variant_id) return toast.error('Chọn biến thể khách nhận đổi.')
                payload.replacement_variant_id = dialog.replacement_variant_id
            }
        }
        if (dialog.replacement_unit_price !== '' && dialog.replacement_unit_price !== null) payload.replacement_unit_price = Number(dialog.replacement_unit_price)
        if (dialog.to_supplier) { if (!dialog.supplier_id) return toast.error('Chọn nhà cung cấp để gửi hàng lỗi.'); payload.to_supplier = 1 }
        else payload.supplier_id = undefined
    }
    if (dialog.action === 'supplier_refund') payload.amount = Number(dialog.amount || 0)
    if (dialog.action === 'supplier_exchange') {
        if (first?.product_imei_id && !dialog.new_imei.trim() && !dialog.new_serial.trim()) return toast.error('Nhập hoặc quét IMEI / Serial máy NCC đổi cho.')
        Object.assign(payload, { new_imei: dialog.new_imei.trim() || undefined, new_serial: dialog.new_serial.trim() || undefined, new_cost_price: dialog.new_cost_price === '' ? undefined : Number(dialog.new_cost_price) })
        if (!first?.product_imei_id) payload.replacement_quantity = Number(dialog.replacement_quantity || 1)
    }
    dialog.busy = true
    router.post(route('trade-adjustments.transition', dialog.doc.id), payload, {
        preserveScroll: true,
        onSuccess: () => { toast.success('Đã cập nhật hồ sơ'); dialog.open = false },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể xử lý hồ sơ'),
        onFinish: () => { dialog.busy = false },
    })
}
function startRepair(doc) {
    router.post(route('trade-adjustments.transition', doc.id), { action: 'repair' }, { onError: (e) => toast.error(Object.values(e)[0] || 'Không thể mở phiếu sửa') })
}

/* Quyết toán tiền / hàng */
const settlement = ref({})
const imeiOptions = ref({})
function settlementFor(id) { if (!settlement.value[id]) settlement.value[id] = { method: 'cash', amount: '' }; return settlement.value[id] }
const productById = (id) => props.products.find(p => p.id == id)
async function onSettleProduct(doc) {
    const s = settlementFor(doc.id)
    const product = productById(s.product_id)
    s.product_imei_id = ''
    if (product?.manage_stock_by_serial) {
        s.quantity = 1
        const { data } = await axios.get(route('trade-adjustments.product-imeis', product.id))
        imeiOptions.value[doc.id] = data
    } else imeiOptions.value[doc.id] = []
}
function settle(doc) {
    router.post(route('trade-adjustments.settle', doc.id), settlement.value[doc.id], {
        preserveScroll: true,
        onSuccess: () => { toast.success('Đã ghi nhận quyết toán'); settlement.value[doc.id] = { method: 'cash', amount: '' } },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể quyết toán'),
    })
}

/* ------------------------------------------------------------------ Tạo hồ sơ (chọn thiết bị → nghiệp vụ) */
const wizard = reactive({ open: false, step: 1, tab: 'customer', query: '', searching: false, results: [], searched: false, device: null, manual: false, kind: '', resolution: 'refund', reason: '', amount: '', due_date: '', note: '', supplier_id: '', saving: false, party_type: 'customer', party_id: '', party_name: '', items: [] })
let deviceTimer = null
let deviceSeq = 0
const wizardKinds = computed(() => kindsFor(wizard.tab))
const isInterstore = computed(() => wizard.tab === 'interstore')

function openWizard(tab = activeTab.value, query = '') {
    Object.assign(wizard, { open: true, step: tab === 'interstore' ? 2 : 1, tab, query, results: [], searched: false, device: null, manual: false, kind: kindsFor(tab)[0], resolution: 'refund', reason: '', amount: '', due_date: '', note: '', supplier_id: '', saving: false })
    wizard.party_type = tab === 'interstore' ? 'store' : tab
    wizard.party_id = ''; wizard.party_name = ''
    wizard.items = [{ product_id: '', quantity: 1, unit_amount: 0, imei: '', serial: '' }]
    if (query) searchDevices()
}
watch(() => wizard.query, () => { clearTimeout(deviceTimer); deviceTimer = setTimeout(searchDevices, 200) })
const cleanScan = (v) => String(v || '').replace(/[\u0000-\u001F\u007F]+/g, '').trim()
function searchNow() { clearTimeout(deviceTimer); searchDevices() }
async function searchDevices() {
    const q = cleanScan(wizard.query)
    if (q.length < 2) { wizard.results = []; wizard.searched = false; return }
    const seq = ++deviceSeq
    wizard.searching = true
    try {
        const { data } = await axios.get(route('trade-adjustments.devices'), { params: { q, scope: wizard.tab === 'supplier' ? 'supplier' : undefined } })
        if (seq !== deviceSeq) return
        wizard.results = data
        wizard.searched = true
        const exact = data.filter(d => [d.imei, d.serial].filter(Boolean).some(c => c.toLowerCase() === q.toLowerCase()))
        // Quét đúng IMEI / Serial: chọn luôn máy đó, kể cả khi còn kết quả gần giống khác.
        if (exact.length === 1) pickDevice(exact[0])
    } catch { if (seq === deviceSeq) wizard.results = [] } finally { if (seq === deviceSeq) wizard.searching = false }
}
function defaultKind(device, preferred) {
    const list = wizardKinds.value
    if (preferred && list.includes(preferred) && device.allowed[preferred]?.ok) return preferred
    return list.find(k => device.allowed[k]?.ok) || list[0]
}
function pickDevice(device, preferredKind = null) {
    wizard.device = device
    wizard.step = 2
    wizard.kind = defaultKind(device, preferredKind)
    wizard.amount = device.sale?.paid_price ?? ''
    wizard.supplier_id = device.supplier?.id || ''
    wizard.reason = ''
}
function backToSearch() { wizard.device = null; wizard.manual = false; wizard.step = 1 }
const deviceLinePrice = computed(() => Number(wizard.device?.sale?.paid_price || 0))
const wizardAllowed = computed(() => wizard.device?.allowed?.[wizard.kind])
const needsReason = computed(() => wizard.kind === 'customer_warranty' || wizard.kind === 'supplier_warranty')
const warrantyAlert = computed(() => {
    const w = wizard.device?.customer_warranty
    if (wizard.kind !== 'customer_warranty' || !w) return null
    if (w.state === 'active') return null
    if (w.state === 'expired') return `Máy đã hết bảo hành cửa hàng (${fmtDate(w.expires_at)}). Vẫn có thể tiếp nhận để kiểm tra, báo giá sửa hoặc từ chối bảo hành.`
    if (w.state === 'voided') return `Bảo hành đã bị hủy${w.reason ? `: ${w.reason}` : ''}. Nên kiểm tra kỹ trước khi nhận xử lý.`
    if (w.state === 'none') return 'Máy này không có bảo hành cửa hàng.'
    return null
})
const canSubmit = computed(() => {
    if (wizard.saving) return false
    if (isInterstore.value) return wizard.items.every(i => i.product_id && i.quantity > 0) && (wizard.party_type !== 'store' ? wizard.party_id : wizard.party_name.trim())
    if (wizard.manual) return wizard.items.every(i => i.product_id && i.quantity > 0 && (!needsNewImei(i) || i.imei?.trim() || i.serial?.trim())) && (wizard.party_id || wizard.party_name)
    if (!wizard.device || !wizardAllowed.value?.ok) return false
    if (needsReason.value && !wizard.reason.trim()) return false
    if (wizard.kind === 'customer_return' && (Number(wizard.amount) < 0 || Number(wizard.amount) > deviceLinePrice.value)) return false
    return true
})
function submitWizard() {
    const kind = isInterstore.value ? (wizard.kind === 'lend' ? 'lend' : 'borrow') : wizard.kind
    const payload = { kind, due_date: wizard.due_date || undefined, note: wizard.note || undefined, reason: wizard.reason || undefined }
    if (isInterstore.value || wizard.manual) {
        Object.assign(payload, { party_type: wizard.party_type, party_id: wizard.party_id || undefined, party_name: wizard.party_name || undefined, resolution: kind === 'customer_return' ? wizard.resolution : undefined, items: wizard.items.map(i => needsNewImei(i) ? { new_device: { product_id: i.product_id, imei: i.imei?.trim() || undefined, serial: i.serial?.trim() || undefined, cost_price: i.unit_amount === '' ? undefined : Number(i.unit_amount), supplier_id: wizard.party_id || undefined } } : { product_id: i.product_id, quantity: i.quantity, unit_amount: i.unit_amount }) })
    } else {
        const d = wizard.device
        Object.assign(payload, {
            party_type: wizard.tab === 'customer' ? 'customer' : 'supplier',
            party_id: wizard.tab === 'customer' ? d.sale?.customer_id : wizard.supplier_id || undefined,
            resolution: kind === 'customer_return' ? wizard.resolution : undefined,
            items: [{ product_imei_id: d.id, quantity: 1, unit_amount: kind === 'customer_return' ? Number(wizard.amount || 0) : 0 }],
        })
    }
    wizard.saving = true
    router.post(route('trade-adjustments.store'), payload, {
        preserveScroll: true,
        onSuccess: () => { toast.success('Đã tạo hồ sơ'); wizard.open = false; activeTab.value = isInterstore.value ? 'interstore' : wizard.tab; stage.value = 'open'; load() },
        onError: (e) => toast.error(Object.values(e)[0] || 'Không thể tạo hồ sơ'),
        onFinish: () => { wizard.saving = false },
    })
}
watch(() => wizard.tab, (t) => { if (wizard.open && !wizard.device) { wizard.kind = kindsFor(t)[0]; wizard.party_type = t === 'interstore' ? 'store' : t } })
watch(() => wizard.kind, (k) => {
    if (isInterstore.value) wizard.party_type = 'store'
    if (wizard.manual) wizard.party_type = k.startsWith('customer_') ? 'customer' : k.startsWith('supplier_') ? 'supplier' : 'store'
})
function addItem() { wizard.items.push({ product_id: '', quantity: 1, unit_amount: 0, imei: '', serial: '' }) }
// Dòng là thiết bị IMEI chưa có trong dữ liệu (chỉ khi gửi NCC): phải nhập IMEI / Serial, hệ thống tự thêm máy.
const needsNewImei = (item) => wizard.tab === 'supplier' && !isInterstore.value && !!item.picked?.manage_stock_by_serial
function manualProductChanged(item) { item.unit_amount = Number(productById(item.product_id)?.cost_price || 0) }
function pickManualProduct(item, option) {
    item.picked = option || null
    item.product_id = option?.product_id || ''
    item.imei = ''; item.serial = ''
    if (option?.manage_stock_by_serial && wizard.tab === 'supplier') item.quantity = 1
    if (option) item.unit_amount = Number(option.cost_price || productById(option.product_id)?.cost_price || 0)
    // NCC mặc định: nhà cung cấp của máy / lần nhập gần nhất của sản phẩm.
    if (option?.supplier_id && wizard.party_type === 'supplier' && !wizard.party_id) wizard.party_id = option.supplier_id
}

onMounted(() => {
    // Mở từ trang Tra cứu: /trade-adjustments?device=<IMEI>&kind=customer_warranty
    if (props.prefill?.device) {
        const preferred = props.prefill.kind
        const tab = preferred?.startsWith('supplier_') ? 'supplier' : 'customer'
        openWizard(tab)
        pickDevice(props.prefill.device, preferred)
        const url = new URL(window.location.href)
        ;['device', 'kind'].forEach(k => url.searchParams.delete(k))
        window.history.replaceState(window.history.state, '', url)
    }
})

const flowSteps = (doc) => {
    if (doc.kind === 'customer_warranty') return ['Tiếp nhận', 'Xử lý', 'Trả khách']
    if (doc.kind === 'supplier_warranty') return ['Gửi NCC', 'Nhận về']
    return ['Tiếp nhận', 'Quyết toán', 'Hoàn tất']
}
const stepIndex = (doc) => {
    if (doc.stage === 'completed' || doc.stage === 'rejected') return flowSteps(doc).length
    if (doc.kind === 'supplier_warranty') return 1
    return doc.stage === 'processing' ? 1 : 0
}
</script>

<template>
<div class="min-h-full bg-slate-50 text-slate-800">
    <!-- Header + tabs -->
    <div class="sticky top-0 z-20 border-b border-slate-200 bg-white shadow-sm">
        <div class="mx-auto max-w-7xl px-4 sm:px-6">
            <div class="flex h-16 items-center justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <div class="rounded-xl bg-indigo-600 p-2.5 text-white shadow-sm"><Boxes class="h-5 w-5" /></div>
                    <div class="min-w-0">
                        <h1 class="truncate text-base font-bold text-slate-900 sm:text-lg">Bảo hành &amp; đổi trả</h1>
                        <p class="hidden text-xs text-slate-500 sm:block">Mỗi hồ sơ gắn với thiết bị (IMEI), hóa đơn và phiếu sửa chữa</p>
                    </div>
                </div>
                <button v-if="canCreate" @click="openWizard(activeTab)" class="inline-flex shrink-0 items-center gap-2 rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-indigo-700"><Plus class="h-4 w-4" /><span>{{ activeTab === 'interstore' ? 'Tạo phiếu' : 'Tiếp nhận thiết bị' }}</span></button>
            </div>
            <nav class="-mb-px flex gap-1 overflow-x-auto" aria-label="Phân hệ">
                <button v-for="tab in tabs" :key="tab.id" @click="switchTab(tab.id)" class="inline-flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-3 text-sm font-medium transition sm:px-4" :class="activeTab === tab.id ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700'">
                    <component :is="tab.icon" class="h-4 w-4" />{{ tab.title }}<span class="hidden text-xs font-normal text-slate-400 sm:inline">· {{ tab.sub }}</span>
                    <span v-if="tabCounts?.[tab.id]" class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-700" title="Hồ sơ đang xử lý">{{ tabCounts[tab.id] }}</span>
                </button>
            </nav>
        </div>
    </div>

    <main class="mx-auto max-w-7xl space-y-4 px-4 py-5 sm:px-6">
        <!-- Tìm nhanh thiết bị để mở hồ sơ -->
        <section v-if="canCreate && activeTab !== 'interstore'" class="rounded-xl border border-indigo-100 bg-gradient-to-r from-indigo-50 to-white p-4">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <div class="flex-1">
                    <div class="text-sm font-bold text-slate-900">{{ activeTab === 'customer' ? 'Khách mang máy đến bảo hành? (Trả / đổi hàng: dùng nút bên cạnh)' : 'Gửi máy về nhà cung cấp?' }}</div>
                    <div class="text-xs text-slate-500">Nhập hoặc quét IMEI / Serial, mã hóa đơn, tên hoặc SĐT khách — hệ thống tự lấy hóa đơn, giá bán và hạn bảo hành.</div>
                </div>
                <button v-if="activeTab === 'customer'" type="button" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-indigo-300 bg-white px-3 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50" @click="showReturn = true"><Undo2 class="h-4 w-4" />Trả / đổi hàng theo đơn</button>
                <form class="relative sm:w-96" @submit.prevent="openWizard(activeTab, quick)">
                    <Search class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
                    <input v-model="quick" class="w-full rounded-lg border-slate-300 py-2 pl-9 pr-24 text-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="IMEI / Serial / mã HĐ / khách…">
                    <button class="absolute right-1 top-1 rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Tìm máy</button>
                </form>
            </div>
        </section>

        <!-- Bộ lọc -->
        <section class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-3 shadow-sm lg:flex-row lg:items-center lg:justify-between">
            <div class="flex flex-wrap gap-1.5">
                <button v-for="s in stageFilters" :key="s.id" @click="setStage(s.id)" class="rounded-full px-3 py-1.5 text-xs font-semibold transition" :class="stage === s.id ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'">{{ s.label }}</button>
            </div>
            <label class="relative block lg:w-80"><Search class="absolute left-3 top-2.5 h-4 w-4 text-slate-400" /><input v-model="search" class="w-full rounded-lg border-slate-300 py-2 pl-9 pr-3 text-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Mã phiếu, IMEI, khách, sản phẩm, mã HĐ…"></label>
        </section>

        <div class="flex items-center justify-between px-1 text-xs text-slate-500">
            <span>{{ summary.count }} hồ sơ · còn phải đối soát <b class="text-rose-700">{{ formatMoney(summary.balance) }}</b> (trang này)</span>
            <span v-if="activeTab === 'interstore'" class="hidden items-center gap-1 sm:flex"><ArrowDownLeft class="h-4 w-4 text-amber-600" /> Mượn vào <ArrowUpRight class="ml-2 h-4 w-4 text-sky-600" /> Cho mượn</span>
        </div>

        <!-- Danh sách hồ sơ -->
        <div class="space-y-3">
            <article v-for="doc in rows" :key="doc.id" class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/70 px-4 py-2.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono text-sm font-bold text-indigo-700"><HighlightText :text="doc.code" :keyword="search" /></span>
                        <span class="rounded-md bg-white px-2 py-0.5 text-xs font-medium text-slate-600 ring-1 ring-inset ring-slate-200">{{ labels[doc.kind] }}</span>
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-bold ring-1 ring-inset" :class="stageMeta[doc.stage]?.class">{{ stageMeta[doc.stage]?.label || doc.stage }}</span>
                        <span v-if="doc.resolution" class="text-xs text-slate-500">→ {{ resolutionLabel[doc.resolution] }}</span>
                    </div>
                    <div class="text-xs text-slate-400">{{ fmtDateTime(doc.created_at) }}<span v-if="doc.user"> · {{ doc.user.name }}</span><span v-if="doc.due_date"> · hạn {{ fmtDate(doc.due_date) }}</span></div>
                </div>

                <div class="grid gap-4 p-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1.1fr)]">
                    <!-- Thiết bị + liên kết -->
                    <div class="min-w-0 space-y-2">
                        <div v-for="item in doc.items" :key="item.id" class="flex items-start gap-3">
                            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><Smartphone class="h-5 w-5" /></div>
                            <div class="min-w-0">
                                <div class="truncate text-sm font-semibold text-slate-900"><HighlightText :text="item.product?.name || ''" :keyword="search" /><span v-if="item.quantity > 1" class="font-normal text-slate-400"> × {{ item.quantity }}</span></div>
                                <Link v-if="item.serial_number" :href="route('product-imeis.lookup', { q: item.serial_number })" class="mt-0.5 inline-flex items-center gap-1 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs font-semibold text-slate-700 hover:bg-indigo-50 hover:text-indigo-700" title="Mở lịch sử thiết bị trong Tra cứu"><HighlightText :text="item.serial_number" :keyword="search" /><ExternalLink class="h-3 w-3" /></Link>
                                <span v-if="item.imei?.status" class="ml-1.5 text-[11px] text-slate-400">{{ deviceStatusLabel[item.imei.status] || item.imei.status }}</span>
                                <div v-if="item.replacement_serial || item.replacement_product_id" class="mt-1 inline-flex items-center gap-1 rounded bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700"><ArrowDownLeft class="h-3 w-3" />{{ doc.kind === 'supplier_warranty' ? 'NCC đổi' : 'Đã đổi sang' }}: <span v-if="item.replacement_serial" class="font-mono">{{ item.replacement_serial }}</span><span v-else>{{ productById(item.replacement_product_id)?.name }} × {{ item.replacement_quantity }}</span></div>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-1.5 pl-12 text-xs">
                            <Link v-if="doc.sale" :href="route('sales.index', { open_sale: doc.sale.id })" class="inline-flex items-center gap-1 rounded-md bg-blue-50 px-2 py-1 font-medium text-blue-700 hover:bg-blue-100"><ReceiptText class="h-3.5 w-3.5" />HĐ {{ doc.sale.code }}</Link>
                            <Link v-if="doc.repair" :href="route('repairs.index', { open_repair: doc.repair.id })" class="inline-flex items-center gap-1 rounded-md bg-violet-50 px-2 py-1 font-medium text-violet-700 hover:bg-violet-100"><Wrench class="h-3.5 w-3.5" />Phiếu sửa {{ doc.repair.code }}</Link>
                            <span v-if="doc.linked_adjustment" class="inline-flex items-center gap-1 rounded-md bg-slate-100 px-2 py-1 font-medium text-slate-600">Liên quan {{ doc.linked_adjustment.code }}</span>
                        </div>
                        <p v-if="doc.reason" class="pl-12 text-xs text-slate-600"><b class="text-slate-500">Lý do / tình trạng:</b> {{ doc.reason }}</p>
                        <p v-if="doc.resolution_note" class="pl-12 text-xs text-slate-600"><b class="text-slate-500">Kết luận:</b> {{ doc.resolution_note }}</p>
                        <p v-if="doc.note" class="pl-12 text-xs italic text-slate-400">{{ doc.note }}</p>
                    </div>

                    <!-- Đối tượng + bảo hành + tiến trình -->
                    <div class="min-w-0 space-y-2.5">
                        <div><div class="text-sm font-medium text-slate-800"><HighlightText :text="partyName(doc)" :keyword="search" /></div><div class="text-xs text-slate-500">{{ doc.party_type === 'customer' ? 'Khách hàng' : doc.party_type === 'supplier' ? 'Nhà cung cấp' : 'Cửa hàng đối tác' }}<span v-if="partyPhone(doc)"> · {{ partyPhone(doc) }}</span></div></div>
                        <span v-if="doc.warranty_state" class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="warrantyClass[doc.warranty_state]">
                            <component :is="doc.warranty_state === 'active' ? ShieldCheck : doc.warranty_state === 'expired' || doc.warranty_state === 'voided' ? ShieldX : ShieldAlert" class="h-3.5 w-3.5" />
                            {{ doc.warranty_state === 'active' ? 'Còn BH lúc tiếp nhận' : doc.warranty_state === 'expired' ? 'Hết BH lúc tiếp nhận' : doc.warranty_state === 'voided' ? 'BH đã hủy' : 'Không có BH' }}<span v-if="doc.warranty_expires_at"> · {{ fmtDate(doc.warranty_expires_at) }}</span>
                        </span>
                        <ol class="flex items-center gap-1.5 text-[11px]">
                            <template v-for="(label, i) in flowSteps(doc)" :key="label">
                                <li class="flex items-center gap-1" :class="i < stepIndex(doc) ? 'text-emerald-600' : i === stepIndex(doc) ? 'font-bold text-indigo-700' : 'text-slate-400'">
                                    <span class="flex h-4 w-4 items-center justify-center rounded-full text-[9px]" :class="i < stepIndex(doc) ? 'bg-emerald-500 text-white' : i === stepIndex(doc) ? 'bg-indigo-600 text-white' : 'bg-slate-200 text-slate-500'"><Check v-if="i < stepIndex(doc)" class="h-3 w-3" /><template v-else>{{ i + 1 }}</template></span>{{ label }}
                                </li>
                                <li v-if="i < flowSteps(doc).length - 1" class="h-px w-4 bg-slate-200" aria-hidden="true"></li>
                            </template>
                        </ol>
                    </div>

                    <!-- Tiền + thao tác -->
                    <div class="min-w-0 space-y-3">
                        <div v-if="Number(doc.returned_amount) > 0" class="space-y-0.5 rounded-lg border border-slate-100 px-3 py-2 text-xs text-slate-600">
                            <div class="flex justify-between"><span>Hàng trả</span><b>{{ formatMoney(doc.returned_amount) }}</b></div>
                            <div v-if="Number(doc.fee_amount) > 0" class="flex justify-between text-rose-700"><span>Phí trừ<template v-if="doc.fee_reason"> ({{ doc.fee_reason }})</template></span><b>- {{ formatMoney(doc.fee_amount) }}</b></div>
                            <div v-if="Number(doc.gift_deduction) > 0" class="flex justify-between text-rose-700"><span>Quà hỏng / mất</span><b>- {{ formatMoney(doc.gift_deduction) }}</b></div>
                            <div v-if="doc.gifts?.length" class="text-slate-400">Quà: {{ doc.gifts.map(g => `${g.product?.name || 'Quà'} (${g.state === 'returned' ? 'đã trả' : 'hỏng/mất'})`).join(', ') }}</div>
                            <div v-for="r in doc.replacements || []" :key="r.id" class="flex justify-between text-indigo-700"><span>Đổi: {{ r.product?.name }}<template v-if="r.serial"> · {{ r.serial }}</template> × {{ r.quantity }}</span><b>{{ formatMoney(r.unit_price * r.quantity) }}</b></div>
                        </div>
                        <div v-if="Number(doc.total_amount) > 0" class="flex items-baseline justify-between rounded-lg bg-slate-50 px-3 py-2 text-sm">
                            <div><div class="text-[11px] text-slate-400">{{ doc.direction === 'receive_party' ? (doc.party_type === 'supplier' ? 'NCC phải trả cửa hàng' : 'Khách phải bù thêm') : (doc.party_type === 'customer' ? 'Cửa hàng hoàn lại khách' : 'Giá trị phiếu') }}</div><div class="font-semibold text-slate-800">{{ formatMoney(doc.total_amount) }}</div></div>
                            <div class="text-right"><div class="text-[11px] text-slate-400">Còn lại</div><div class="font-bold" :class="balanceOf(doc) > 0 ? 'text-rose-700' : 'text-emerald-700'">{{ formatMoney(balanceOf(doc)) }}</div></div>
                        </div>
                        <div v-if="doc.settlements?.length" class="space-y-0.5 text-xs text-slate-500"><div v-for="s in doc.settlements" :key="s.id">{{ s.method === 'product' ? `${s.product?.name || 'Sản phẩm'} × ${s.quantity}` : ({ cash: 'Tiền mặt', bank: 'Chuyển khoản', debt: doc.direction === 'pay_party' ? 'Gạch nợ' : 'Ghi nợ' })[s.method] }} · {{ formatMoney(s.amount) }}</div></div>

                        <template v-if="canCreate && ['received', 'processing'].includes(doc.stage)">
                            <!-- Bảo hành khách: chọn hướng xử lý -->
                            <div v-if="doc.kind === 'customer_warranty'" class="space-y-1.5">
                                <template v-if="!doc.resolution">
                                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Hướng xử lý</div>
                                    <div class="grid grid-cols-2 gap-1.5">
                                        <button @click="startRepair(doc)" class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-violet-600 px-2 py-2 text-xs font-semibold text-white hover:bg-violet-700"><Wrench class="h-3.5 w-3.5" />Sửa bảo hành</button>
                                        <button @click="openDialog(doc, 'send_supplier')" class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-indigo-600 px-2 py-2 text-xs font-semibold text-white hover:bg-indigo-700"><Truck class="h-3.5 w-3.5" />Gửi NCC</button>
                                        <button @click="openDialog(doc, 'exchange_now')" class="col-span-2 inline-flex items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-2 py-2 text-xs font-semibold text-white hover:bg-emerald-700"><ArrowDownLeft class="h-3.5 w-3.5" />Đổi ngay cho khách (lấy máy trong kho)</button>
                                        <button @click="openDialog(doc, 'refund')" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-2 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100"><Undo2 class="h-3.5 w-3.5" />Hoàn tiền</button>
                                        <button @click="openDialog(doc, 'reject')" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-rose-300 bg-rose-50 px-2 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-100"><ShieldX class="h-3.5 w-3.5" />Từ chối BH</button>
                                    </div>
                                    <button @click="openDialog(doc, 'complete')" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">Máy không lỗi — trả lại khách</button>
                                </template>
                                <template v-else>
                                    <button v-if="doc.resolution === 'repair' && !doc.repair" @click="startRepair(doc)" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-violet-600 px-2 py-2 text-xs font-semibold text-white hover:bg-violet-700"><Wrench class="h-3.5 w-3.5" />Tạo phiếu sửa bảo hành</button>
                                    <p v-if="doc.resolution === 'repair' && doc.repair" class="rounded-lg bg-violet-50 px-2.5 py-1.5 text-xs text-violet-800">Đang sửa ở phiếu {{ doc.repair.code }} — xong sửa chữa, bấm hoàn tất để trả máy.</p>
                                    <p v-if="doc.resolution === 'send_supplier'" class="rounded-lg bg-indigo-50 px-2.5 py-1.5 text-xs text-indigo-800">Máy đang ở nhà cung cấp — nhận về (hoặc nhập máy NCC đổi mới) ở phiếu gửi NCC, tab Nhà cung cấp.</p>
                                    <p v-if="doc.resolution_note && doc.resolution === 'send_supplier'" class="whitespace-pre-line rounded-lg bg-emerald-50 px-2.5 py-1.5 text-xs text-emerald-800">{{ doc.resolution_note }}</p>
                                    <button v-if="doc.resolution === 'send_supplier'" @click="openDialog(doc, 'exchange_now')" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-2 py-2 text-xs font-semibold text-white hover:bg-emerald-700"><ArrowDownLeft class="h-3.5 w-3.5" />Giao máy đổi cho khách</button>
                                    <p v-if="doc.resolution === 'refund' && balanceOf(doc) > 0" class="rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs text-amber-800">Đã nhận máy về kho — ghi nhận khoản hoàn bên dưới.</p>
                                    <button v-if="doc.resolution !== 'refund'" @click="openDialog(doc, 'complete')" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-2 py-2 text-xs font-semibold text-white hover:bg-emerald-700"><PackageCheck class="h-3.5 w-3.5" />Hoàn tất &amp; trả máy khách</button>
                                    <button v-if="doc.resolution !== 'refund'" @click="openDialog(doc, 'reject')" class="w-full rounded-lg border border-rose-200 px-2 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50">Từ chối bảo hành</button>
                                </template>
                            </div>
                            <div v-else-if="doc.kind === 'supplier_warranty'" class="space-y-1.5">
                                <button @click="openDialog(doc, 'supplier_exchange')" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-indigo-600 px-2 py-2 text-xs font-semibold text-white hover:bg-indigo-700"><ArrowDownLeft class="h-3.5 w-3.5" />NCC đổi máy mới (nhập IMEI mới vào kho)</button>
                                <button v-if="!doc.resolution" @click="openDialog(doc, 'supplier_refund')" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-2 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100"><CircleDollarSign class="h-3.5 w-3.5" />NCC hoàn tiền / ghi giảm công nợ</button>
                                <button v-if="doc.resolution !== 'supplier_refund'" @click="openDialog(doc, 'complete')" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-2 py-2 text-xs font-semibold text-white hover:bg-emerald-700"><PackageCheck class="h-3.5 w-3.5" />Đã nhận lại máy cũ (đã sửa) từ NCC</button>
                            </div>

                            <!-- Quyết toán tiền / hàng -->
                            <form v-if="doc.status !== 'settled'" @submit.prevent="settle(doc)" class="space-y-2 rounded-lg bg-slate-50 p-2.5">
                                <div class="flex gap-2"><select v-model="settlementFor(doc.id).method" class="min-w-0 flex-1 rounded-md border-slate-300 py-1.5 text-xs"><option value="cash">Tiền mặt</option><option value="bank">Chuyển khoản</option><option value="product">Sản phẩm</option></select><input v-model="settlementFor(doc.id).amount" type="number" min="0.01" step="0.01" required class="w-28 rounded-md border-slate-300 py-1.5 text-xs" placeholder="Giá trị"></div>
                                <div v-if="settlementFor(doc.id).method === 'product'" class="space-y-2">
                                    <div class="flex gap-2"><select v-model="settlementFor(doc.id).product_id" required @change="onSettleProduct(doc)" class="min-w-0 flex-1 rounded-md border-slate-300 py-1.5 text-xs"><option value="">Chọn sản phẩm</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }} · tồn {{ product.stock }}</option></select><input v-model="settlementFor(doc.id).quantity" type="number" min="1" required class="w-16 rounded-md border-slate-300 py-1.5 text-xs" placeholder="SL"></div>
                                    <select v-if="imeiOptions[doc.id]?.length || productById(settlementFor(doc.id).product_id)?.manage_stock_by_serial" v-model="settlementFor(doc.id).product_imei_id" required class="w-full rounded-md border-slate-300 py-1.5 text-xs"><option value="">Chọn IMEI giao cho khách</option><option v-for="i in imeiOptions[doc.id]" :key="i.id" :value="i.id">{{ i.imei || i.serial }}</option></select>
                                </div>
                                <button class="inline-flex items-center gap-1 rounded-md bg-emerald-600 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-emerald-700"><CircleDollarSign class="h-3.5 w-3.5" />Ghi quyết toán</button>
                            </form>
                        </template>
                        <span v-else-if="doc.stage === 'completed'" class="inline-flex items-center gap-1 text-xs text-emerald-700"><Check class="h-4 w-4" />Hoàn tất {{ fmtDate(doc.closed_at) }}</span>
                        <span v-else-if="doc.stage === 'rejected'" class="inline-flex items-center gap-1 text-xs text-rose-700"><ShieldX class="h-4 w-4" />Đã từ chối bảo hành {{ fmtDate(doc.closed_at) }}</span>
                    </div>
                </div>
            </article>

            <div v-if="!rows.length" class="rounded-xl border border-dashed border-slate-300 bg-white px-6 py-14 text-center">
                <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-slate-100 text-slate-400"><ClipboardList class="h-5 w-5" /></div>
                <p class="mt-3 font-medium text-slate-700">Chưa có hồ sơ phù hợp</p>
                <p class="mt-1 text-sm text-slate-500">Tìm thiết bị theo IMEI để tiếp nhận bảo hành / đổi trả, hoặc đổi bộ lọc trạng thái.</p>
                <button v-if="canCreate" @click="openWizard(activeTab)" class="mt-4 text-sm font-semibold text-indigo-600 hover:text-indigo-700">+ {{ activeTab === 'interstore' ? 'Tạo phiếu' : 'Tiếp nhận thiết bị' }}</button>
            </div>
        </div>

        <div v-if="documents.links?.length > 3" class="flex justify-center gap-1 p-2"><a v-for="link in documents.links" :key="link.label" :href="link.url || '#'" @click.prevent="link.url && router.visit(link.url, { preserveState: true, preserveScroll: true })" class="rounded px-3 py-1 text-sm" :class="link.active ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-700'" v-html="link.label"></a></div>
    </main>

    <ReturnExchangeModal v-if="showReturn" :suppliers="suppliers" @close="showReturn = false" />

    <!-- Hộp thoại xử lý hồ sơ -->
    <div v-if="dialog.open" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="dialog.open = false">
        <section class="w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-2xl">
            <header class="flex items-start justify-between border-b border-slate-100 px-5 py-4"><div><h2 class="font-bold text-slate-900">{{ actionMeta[dialog.action].title }}</h2><p class="mt-0.5 font-mono text-xs text-slate-400">{{ dialog.doc.code }}</p></div><button @click="dialog.open = false" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100"><X class="h-5 w-5" /></button></header>
            <form class="space-y-3 p-5" @submit.prevent="submitDialog">
                <p class="text-sm text-slate-600">{{ actionMeta[dialog.action].hint }}</p>
                <label v-if="actionMeta[dialog.action].needSupplier" class="block text-sm font-medium text-slate-700">Nhà cung cấp
                    <select v-model="dialog.supplier_id" required class="mt-1 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn nhà cung cấp</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                </label>
                <!-- Đổi ngay cho khách: quét máy / sản phẩm giao đổi -->
                <template v-if="dialog.action === 'exchange_now'">
                    <div class="text-sm font-medium text-slate-700">Máy / sản phẩm giao đổi cho khách
                        <div class="mt-1"><ScanPicker v-model="dialog.replacement" scope="stock" autofocus placeholder="Quét IMEI / Serial / mã vạch hoặc nhập tên…" /></div>
                    </div>
                    <label v-if="dialog.replacement?.variants?.length" class="block text-sm font-medium text-slate-700">Biến thể giao đổi
                        <select v-model="dialog.replacement_variant_id" required class="mt-1 w-full rounded-lg border-slate-300 font-normal" @change="() => { const v = dialog.replacement.variants.find(x => x.id === Number(dialog.replacement_variant_id)); if (v) dialog.replacement_unit_price = v.sell_price }"><option value="">Chọn biến thể</option><option v-for="v in dialog.replacement.variants" :key="v.id" :value="v.id">{{ v.label }} · tồn {{ v.stock }}</option></select>
                    </label>
                    <label v-if="dialog.replacement" class="block text-sm font-medium text-slate-700">Giá bán hàng đổi (để trống nếu đổi ngang giá)
                        <input v-model="dialog.replacement_unit_price" type="number" min="0" class="mt-1 w-full rounded-lg border-slate-300 font-normal" :placeholder="dialog.replacement.sell_price ? `Giá niêm yết ${dialog.replacement.sell_price}` : ''">
                        <span class="text-xs font-normal text-slate-400">Có nhập giá: hệ thống so với giá khách đã mua, chênh lệch khách bù thêm hoặc cửa hàng hoàn lại.</span>
                    </label>
                    <label v-if="dialog.replacement && dialog.replacement.type === 'product'" class="block text-sm font-medium text-slate-700">Số lượng giao đổi
                        <input v-model.number="dialog.replacement_quantity" type="number" min="1" :max="dialog.replacement.stock" class="mt-1 w-28 rounded-lg border-slate-300 font-normal">
                        <span class="ml-2 text-xs font-normal text-slate-400">Tồn hiện có {{ dialog.replacement.stock }}</span>
                    </label>
                    <label class="flex items-center gap-2 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700"><input v-model="dialog.to_supplier" type="checkbox" class="rounded border-slate-300 text-indigo-600">Gửi luôn hàng lỗi cho nhà cung cấp để chờ đổi lại</label>
                    <label v-if="dialog.to_supplier" class="block text-sm font-medium text-slate-700">Nhà cung cấp
                        <select v-model="dialog.supplier_id" required class="mt-1 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn nhà cung cấp</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                    </label>
                </template>

                <label v-if="dialog.action === 'supplier_refund'" class="block text-sm font-medium text-slate-700">Số tiền NCC hoàn
                    <input v-model="dialog.amount" type="number" min="0" class="mt-1 w-full rounded-lg border-slate-300 font-normal">
                </label>

                <!-- NCC đổi máy mới: IMEI / Serial mới (hoặc số lượng với hàng không IMEI) -->
                <template v-if="dialog.action === 'supplier_exchange'">
                    <template v-if="dialog.doc.items?.[0]?.product_imei_id">
                        <label class="block text-sm font-medium text-slate-700">IMEI máy mới <span class="text-rose-500">*</span>
                            <input v-model="dialog.new_imei" autofocus class="mt-1 w-full rounded-lg border-slate-300 font-mono font-normal" placeholder="Quét hoặc nhập IMEI máy NCC đổi" @keydown.enter.prevent>
                        </label>
                        <label class="block text-sm font-medium text-slate-700">Serial máy mới (nếu có)
                            <input v-model="dialog.new_serial" class="mt-1 w-full rounded-lg border-slate-300 font-mono font-normal" @keydown.enter.prevent>
                        </label>
                    </template>
                    <label v-else class="block text-sm font-medium text-slate-700">Số lượng NCC đổi về
                        <input v-model.number="dialog.replacement_quantity" type="number" min="1" class="mt-1 w-28 rounded-lg border-slate-300 font-normal">
                    </label>
                    <label class="block text-sm font-medium text-slate-700">Giá vốn máy mới (để trống = giữ giá vốn cũ)
                        <input v-model="dialog.new_cost_price" type="number" min="0" class="mt-1 w-full rounded-lg border-slate-300 font-normal">
                    </label>
                </template>

                <label class="block text-sm font-medium text-slate-700">{{ actionMeta[dialog.action].needNote ? 'Lý do' : 'Ghi chú (không bắt buộc)' }}
                    <textarea v-model="dialog.note" rows="3" :required="actionMeta[dialog.action].needNote" class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal" placeholder="Kết luận kiểm tra, tình trạng máy khi trả…"></textarea>
                </label>
                <footer class="flex justify-end gap-2 pt-1"><button type="button" @click="dialog.open = false" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Đóng</button><button :disabled="dialog.busy" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" :class="{ 'bg-rose-600 hover:bg-rose-700': actionMeta[dialog.action].tone === 'rose', 'bg-indigo-600 hover:bg-indigo-700': actionMeta[dialog.action].tone === 'indigo', 'bg-amber-600 hover:bg-amber-700': actionMeta[dialog.action].tone === 'amber', 'bg-emerald-600 hover:bg-emerald-700': actionMeta[dialog.action].tone === 'emerald' }"><Loader2 v-if="dialog.busy" class="h-4 w-4 animate-spin" />{{ actionMeta[dialog.action].button }}</button></footer>
            </form>
        </section>
    </div>

    <!-- Wizard tạo hồ sơ -->
    <div v-if="wizard.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/40 p-3 sm:items-center sm:p-6" @click.self="wizard.open = false">
        <section class="my-4 w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl">
            <header class="flex items-start justify-between border-b border-slate-200 px-5 py-4">
                <div>
                    <h2 class="text-lg font-bold text-slate-900">{{ isInterstore ? 'Tạo phiếu vay / cho vay' : wizard.step === 1 ? 'Chọn thiết bị' : 'Chọn nghiệp vụ & xác nhận' }}</h2>
                    <p v-if="!isInterstore" class="mt-1 text-sm text-slate-500">Bước {{ wizard.step }}/2 · {{ wizard.step === 1 ? 'Tìm theo IMEI, Serial, mã hóa đơn, tên/SĐT khách hoặc tên máy' : 'Hệ thống đã lấy sẵn khách, hóa đơn, giá bán và hạn bảo hành' }}</p>
                </div>
                <button @click="wizard.open = false" class="rounded-lg p-2 text-slate-400 hover:bg-slate-100 hover:text-slate-700"><X class="h-5 w-5" /></button>
            </header>

            <!-- Bước 1: tìm thiết bị -->
            <div v-if="wizard.step === 1 && !isInterstore" class="space-y-3 p-5">
                <div class="inline-flex rounded-lg bg-slate-100 p-1 text-xs font-semibold">
                    <button v-for="t in tabs.slice(0, 2)" :key="t.id" type="button" @click="wizard.tab = t.id" class="rounded-md px-3 py-1.5" :class="wizard.tab === t.id ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500'">{{ t.title }}</button>
                </div>
                <label class="relative block"><Search class="absolute left-3.5 top-3 h-4 w-4 text-slate-400" /><input v-model="wizard.query" autofocus autocomplete="off" @keydown.enter.prevent="searchNow" class="w-full rounded-lg border-slate-300 py-2.5 pl-10 pr-10 text-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Nhập hoặc quét IMEI / Serial, mã hóa đơn, tên / SĐT khách…"><Loader2 v-if="wizard.searching" class="absolute right-3 top-3 h-4 w-4 animate-spin text-slate-400" /></label>

                <ul v-if="wizard.results.length" class="max-h-96 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200">
                    <li v-for="d in wizard.results" :key="d.id">
                        <button type="button" @click="pickDevice(d)" class="flex w-full items-start gap-3 px-4 py-3 text-left transition hover:bg-indigo-50/60">
                            <div class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><Smartphone class="h-5 w-5" /></div>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2"><span class="truncate text-sm font-semibold text-slate-900">{{ d.product?.name }}</span><span v-if="d.variant" class="text-xs text-slate-400">{{ d.variant }}</span><span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">{{ deviceStatusLabel[d.status] || d.status }}</span></div>
                                <div class="mt-0.5 font-mono text-xs text-slate-600">{{ d.imei || d.serial }}</div>
                                <div v-if="d.sale" class="mt-0.5 text-xs text-slate-500">{{ d.sale.customer_name || 'Khách lẻ' }}<span v-if="d.sale.customer_phone"> · {{ d.sale.customer_phone }}</span> · HĐ {{ d.sale.code }} · {{ fmtDate(d.sale.sold_at) }}</div>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    <span v-if="d.sale" class="rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="warrantyClass[d.customer_warranty.state]">BH cửa hàng: {{ remainingText(d.customer_warranty) }}</span>
                                    <span v-if="d.repair_warranty.state === 'active'" class="rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="warrantyClass.active">BH sửa chữa: {{ remainingText(d.repair_warranty) }}</span>
                                    <span v-if="d.supplier_warranty.state !== 'none'" class="rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="warrantyClass[d.supplier_warranty.state]">BH NCC: {{ remainingText(d.supplier_warranty) }}</span>
                                    <span v-if="d.open_cases.length || d.open_repair" class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-700 ring-1 ring-inset ring-amber-200"><AlertTriangle class="h-3 w-3" />Đang có {{ d.open_cases[0]?.code || d.open_repair?.code }} chưa xong</span>
                                </div>
                            </div>
                        </button>
                    </li>
                </ul>
                <p v-else-if="wizard.searched && !wizard.searching" class="rounded-lg bg-slate-50 px-4 py-6 text-center text-sm text-slate-500">Không tìm thấy thiết bị phù hợp.</p>
                <p v-else class="rounded-lg bg-slate-50 px-4 py-5 text-center text-xs text-slate-400">Gõ ít nhất 2 ký tự để tìm thiết bị.</p>

                <button v-if="wizard.tab === 'supplier'" type="button" class="block w-full rounded-lg border border-dashed border-indigo-300 bg-indigo-50/60 px-4 py-3 text-left text-sm font-semibold text-indigo-700 hover:bg-indigo-50" @click="wizard.manual = true; wizard.step = 2; wizard.kind = kindsFor(wizard.tab)[0]; wizard.party_type = wizard.tab">+ Thiết bị chưa có trong dữ liệu / chưa bán (lỗi từ lúc nhập)? Thêm để gửi bảo hành NCC<span class="mt-0.5 block text-xs font-normal text-indigo-600/80">Chọn sản phẩm, quét IMEI / Serial — hệ thống tự thêm máy vào dữ liệu rồi gửi NCC, tồn kho vẫn khớp.</span></button>
                <button type="button" class="text-xs font-semibold text-slate-500 hover:text-indigo-600" @click="wizard.manual = true; wizard.step = 2; wizard.kind = kindsFor(wizard.tab)[0]; wizard.party_type = wizard.tab">Hàng không có IMEI (phụ kiện, linh kiện)? Chọn theo sản phẩm →</button>
            </div>

            <!-- Bước 2 (có thiết bị): nghiệp vụ -->
            <form v-else-if="wizard.device && !isInterstore" class="space-y-4 p-5" @submit.prevent="submitWizard">
                <button type="button" class="inline-flex items-center gap-1 text-xs font-semibold text-slate-500 hover:text-indigo-600" @click="backToSearch"><ArrowLeft class="h-3.5 w-3.5" />Chọn thiết bị khác</button>

                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
                    <div class="flex items-start gap-3">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-indigo-600 ring-1 ring-slate-200"><Smartphone class="h-5 w-5" /></div>
                        <div class="min-w-0 flex-1">
                            <div class="text-sm font-bold text-slate-900">{{ wizard.device.product?.name }} <span v-if="wizard.device.variant" class="font-normal text-slate-400">{{ wizard.device.variant }}</span></div>
                            <Link :href="route('product-imeis.lookup', { q: wizard.device.imei || wizard.device.serial })" target="_blank" class="inline-flex items-center gap-1 font-mono text-xs text-slate-600 hover:text-indigo-700">{{ wizard.device.imei || wizard.device.serial }}<ExternalLink class="h-3 w-3" /></Link>
                            <dl v-if="wizard.device.sale" class="mt-2 grid gap-x-4 gap-y-1 text-xs text-slate-600 sm:grid-cols-2">
                                <div><dt class="inline text-slate-400">Khách: </dt><dd class="inline font-medium">{{ wizard.device.sale.customer_name || 'Khách lẻ' }}<span v-if="wizard.device.sale.customer_phone"> · {{ wizard.device.sale.customer_phone }}</span></dd></div>
                                <div><dt class="inline text-slate-400">Hóa đơn: </dt><dd class="inline font-medium">{{ wizard.device.sale.code }} · {{ fmtDate(wizard.device.sale.sold_at) }}</dd></div>
                                <div><dt class="inline text-slate-400">Giá khách mua: </dt><dd class="inline font-medium">{{ formatMoney(wizard.device.sale.paid_price) }}</dd></div>
                                <div><dt class="inline text-slate-400">Trạng thái: </dt><dd class="inline font-medium">{{ deviceStatusLabel[wizard.device.status] || wizard.device.status }}</dd></div>
                            </dl>
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                <span v-if="wizard.device.sale" class="rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="warrantyClass[wizard.device.customer_warranty.state]">BH cửa hàng: {{ remainingText(wizard.device.customer_warranty) }}</span>
                                <span v-if="wizard.device.repair_warranty.state !== 'none'" class="rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="warrantyClass[wizard.device.repair_warranty.state]">BH sửa chữa: {{ remainingText(wizard.device.repair_warranty) }}</span>
                                <span v-if="wizard.device.supplier_warranty.state !== 'none'" class="rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="warrantyClass[wizard.device.supplier_warranty.state]">BH NCC: {{ remainingText(wizard.device.supplier_warranty) }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="mb-1.5 text-sm font-semibold text-slate-800">Nghiệp vụ</div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <button v-for="k in wizardKinds" :key="k" type="button" :disabled="!wizard.device.allowed[k].ok" @click="wizard.kind = k" class="rounded-xl border p-3 text-left transition disabled:cursor-not-allowed disabled:opacity-50" :class="wizard.kind === k ? 'border-indigo-500 bg-indigo-50 ring-1 ring-indigo-500' : 'border-slate-200 hover:border-slate-300'">
                            <div class="flex items-center gap-2 text-sm font-semibold text-slate-900"><component :is="k.endsWith('warranty') ? ShieldCheck : Undo2" class="h-4 w-4 text-indigo-600" />{{ labels[k] }}</div>
                            <div class="mt-1 text-xs text-slate-500">{{ !wizard.device.allowed[k].ok ? wizard.device.allowed[k].reason : k === 'customer_warranty' ? 'Nhận máy, kiểm tra, rồi sửa / gửi NCC / hoàn tiền / từ chối.' : k === 'customer_return' ? 'Nhận máy về kho, hoàn tiền hoặc đổi sang máy khác.' : k === 'supplier_warranty' ? 'Máy rời kho, theo dõi đến khi nhận lại từ NCC.' : 'Máy rời kho và trả cho NCC, ghi nhận công nợ / hoàn tiền.' }}</div>
                        </button>
                    </div>
                </div>

                <div v-if="warrantyAlert" class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-800"><AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ warrantyAlert }}</span></div>

                <div class="space-y-3">
                    <label v-if="needsReason" class="block text-sm font-medium text-slate-700">{{ wizard.kind === 'customer_warranty' ? 'Lỗi khách báo / tình trạng máy khi nhận' : 'Lỗi / lý do gửi bảo hành' }} <span class="text-rose-500">*</span>
                        <textarea v-model="wizard.reason" rows="2" class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal" placeholder="VD: không lên nguồn, xước màn hình, kèm sạc + hộp…"></textarea>
                    </label>
                    <label v-else class="block text-sm font-medium text-slate-700">Lý do
                        <textarea v-model="wizard.reason" rows="2" class="mt-1 w-full rounded-lg border-slate-300 text-sm font-normal" placeholder="Lý do trả / đổi"></textarea>
                    </label>

                    <template v-if="wizard.kind === 'customer_return'">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="text-sm font-medium text-slate-700">Hướng xử lý
                                <div class="mt-1 flex gap-2">
                                    <label class="flex flex-1 cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm font-normal" :class="wizard.resolution === 'refund' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-200'"><input v-model="wizard.resolution" type="radio" value="refund" class="text-indigo-600">Hoàn tiền</label>
                                    <label class="flex flex-1 cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm font-normal" :class="wizard.resolution === 'exchange' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-200'"><input v-model="wizard.resolution" type="radio" value="exchange" class="text-indigo-600">Đổi sản phẩm khác</label>
                                </div>
                            </div>
                            <label class="block text-sm font-medium text-slate-700">Giá trị trả lại (tối đa {{ formatMoney(deviceLinePrice) }})
                                <input v-model.number="wizard.amount" type="number" min="0" :max="deviceLinePrice" class="mt-1 w-full rounded-lg border-slate-300 font-normal">
                            </label>
                        </div>
                        <p class="text-xs text-slate-500">{{ wizard.resolution === 'exchange' ? 'Máy cũ về kho; giá trị này được trừ vào máy mới khi ghi quyết toán bằng "Sản phẩm" (chọn đúng IMEI giao khách).' : 'Máy về kho ngay khi tạo hồ sơ; số tiền hoàn được ghi nhận ở bước quyết toán.' }}</p>
                    </template>

                    <div v-if="wizard.tab === 'supplier'" class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm font-medium text-slate-700">Nhà cung cấp
                            <select v-model="wizard.supplier_id" required class="mt-1 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn nhà cung cấp</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                            <span v-if="wizard.device.supplier?.name" class="mt-1 block text-xs font-normal text-slate-400">Nhập từ: {{ wizard.device.supplier.name }}</span>
                        </label>
                        <label class="block text-sm font-medium text-slate-700">Hạn nhận lại / quyết toán<input v-model="wizard.due_date" type="date" class="mt-1 w-full rounded-lg border-slate-300 font-normal"></label>
                    </div>
                    <label class="block text-sm font-medium text-slate-700">Ghi chú<input v-model="wizard.note" class="mt-1 w-full rounded-lg border-slate-300 font-normal" placeholder="Phụ kiện kèm theo, ngoại hình máy…"></label>
                </div>

                <footer class="flex justify-end gap-2 border-t border-slate-100 pt-4"><button type="button" @click="wizard.open = false" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Hủy</button><button :disabled="!canSubmit" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"><Loader2 v-if="wizard.saving" class="h-4 w-4 animate-spin" />Tạo hồ sơ</button></footer>
            </form>

            <!-- Chọn theo sản phẩm (không IMEI) và vay mượn -->
            <form v-else class="space-y-4 p-5" @submit.prevent="submitWizard">
                <button v-if="!isInterstore" type="button" class="inline-flex items-center gap-1 text-xs font-semibold text-slate-500 hover:text-indigo-600" @click="backToSearch"><ArrowLeft class="h-3.5 w-3.5" />Quay lại tìm thiết bị</button>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">Nghiệp vụ<select v-model="wizard.kind" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"><option v-for="k in wizardKinds" :key="k" :value="k">{{ labels[k] }}</option></select></label>
                    <label v-if="wizard.party_type === 'customer'" class="text-sm font-medium text-slate-700">Khách hàng<select v-model="wizard.party_id" required class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn khách hàng</option><option v-for="c in customers" :key="c.id" :value="c.id">{{ c.full_name }} · {{ c.phone }}</option></select></label>
                    <label v-else-if="wizard.party_type === 'supplier'" class="text-sm font-medium text-slate-700">Nhà cung cấp<select v-model="wizard.party_id" required class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"><option value="">Chọn nhà cung cấp</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select></label>
                    <label v-else class="text-sm font-medium text-slate-700">Tên cửa hàng đối tác<input v-model="wizard.party_name" required class="mt-1.5 w-full rounded-lg border-slate-300 font-normal" placeholder="Nhập tên cửa hàng"></label>
                    <label class="text-sm font-medium text-slate-700">Hạn quyết toán<input v-model="wizard.due_date" type="date" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"></label>
                    <label v-if="wizard.kind === 'customer_return'" class="text-sm font-medium text-slate-700">Hướng xử lý<select v-model="wizard.resolution" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal"><option value="refund">Hoàn tiền</option><option value="exchange">Đổi sang sản phẩm khác</option></select></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Ghi chú<input v-model="wizard.note" class="mt-1.5 w-full rounded-lg border-slate-300 font-normal" placeholder="Thông tin bổ sung"></label>
                </div>
                <div>
                    <div class="mb-2 flex items-center justify-between"><h3 class="text-sm font-semibold text-slate-800">Sản phẩm</h3><button type="button" @click="addItem" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600"><Plus class="h-4 w-4" />Thêm dòng</button></div>
                    <div class="space-y-2">
                        <div v-for="(item, index) in wizard.items" :key="index" class="grid gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-[minmax(0,2fr)_80px_130px]">
                            <ScanPicker :model-value="item.picked || null" scope="product" :with-imei-products="isInterstore || wizard.tab === 'supplier'" placeholder="Quét mã vạch / SKU hoặc nhập tên sản phẩm…" @select="o => pickManualProduct(item, o)" />
                            <input v-model.number="item.quantity" type="number" min="1" required class="rounded-lg border-slate-300 text-sm" placeholder="SL">
                            <input v-model.number="item.unit_amount" type="number" min="0" class="rounded-lg border-slate-300 text-sm" :placeholder="needsNewImei(item) ? 'Giá vốn' : 'Đơn giá'">
                            <div v-if="needsNewImei(item)" class="grid gap-2 sm:col-span-3 sm:grid-cols-2">
                                <input v-model="item.imei" autocomplete="off" class="rounded-lg border-slate-300 font-mono text-sm" placeholder="Quét / nhập IMEI máy cần gửi *" @keydown.enter.prevent>
                                <input v-model="item.serial" autocomplete="off" class="rounded-lg border-slate-300 font-mono text-sm" placeholder="Serial (nếu có)" @keydown.enter.prevent>
                                <p class="text-xs text-indigo-600 sm:col-span-2">Thiết bị mới sẽ được thêm vào dữ liệu và gửi NCC; không cần nhập kho trước.</p>
                            </div>
                        </div>
                    </div>
                    <p v-if="!isInterstore && wizard.tab !== 'supplier'" class="mt-2 text-xs text-slate-400">Sản phẩm quản lý theo IMEI không hiện ở đây — hãy tìm đúng thiết bị ở bước trước để tồn kho theo IMEI không bị lệch.</p>
                    <p v-if="wizard.tab === 'supplier' && !isInterstore" class="mt-2 text-xs text-slate-400">Thiết bị đã có trong dữ liệu: quay lại bước tìm và quét IMEI. Chỉ thêm ở đây khi máy chưa có trong hệ thống.</p>
                </div>
                <footer class="flex justify-end gap-2 border-t border-slate-100 pt-4"><button type="button" @click="wizard.open = false" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Hủy</button><button :disabled="!canSubmit" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"><Loader2 v-if="wizard.saving" class="h-4 w-4 animate-spin" />Lưu phiếu</button></footer>
            </form>
        </section>
    </div>
</div>
</template>
