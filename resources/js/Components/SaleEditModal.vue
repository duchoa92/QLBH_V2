<script setup>
import { showPaymentResult } from '@/utils/paymentResult'
import { computed, ref, watch } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { Plus, Save, Trash2, MessageSquare, Gift, Receipt, UserPlus } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import { formatMoney, formatDate, formatDatePlusDays } from '@/utils/format'
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import UnitInput from '@/Components/UI/UnitInput.vue'
import { findProductByScannedCode } from '@/Modules/POS/Product/Services/productBarcodeLookup'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import CustomerIdCardScanner from '@/Components/CustomerIdCardScanner.vue'
import CartItem from '@/Modules/POS/Cart/Components/CartItem.vue'
import SelectProductModal from '@/Modules/POS/Product/Components/SelectProductModal.vue'
import CheckoutModal from '@/Modules/POS/Payment/Components/CheckoutModal.vue'
import SearchMatchLine from '@/Components/UI/SearchMatchLine.vue'
import SearchHighlight from '@/Components/UI/SearchHighlight.vue'
import { customerDisplayName } from '@/utils/customerName'
import CustomerFormModal from '@/Pages/Customers/CustomerFormModal.vue'
import { openModal } from '@/Stores/modal'

const props = defineProps({ sale: { type: Object, required: true }, blockedReason: { type: String, default: '' } })
const page = usePage()
const allowNegativeStock = computed(() => [true, 1, '1', 'true', 'on'].includes(page.props.settings?.allow_negative_stock))
const usedVatEnabled = computed(() => Boolean(page.props.settings?.pos_vat_used_enabled))
const defaultVatSelection = product => product.is_used
    ? usedVatEnabled.value && Boolean(page.props.settings?.pos_vat_used_default)
    : Boolean(page.props.settings?.pos_vat_default_enabled)
    && (page.props.settings?.pos_vat_default_scope !== 'vat_products' || Boolean(product.has_vat))
const emit = defineEmits(['close', 'saved'])
const attributeLabel = (value) => {
    if (value === null || value === undefined || value === '') return ''
    if (Array.isArray(value)) return value.map(attributeLabel).filter(Boolean).join(' / ')
    if (typeof value === 'object') {
        for (const key of ['value', 'label', 'name', 'title', 'text']) {
            if (value[key] !== undefined && value[key] !== null && value[key] !== '') return attributeLabel(value[key])
        }
        return Object.values(value).map(attributeLabel).filter(Boolean).join(' / ')
    }
    return String(value)
}
const variantName = (variant) => Object.values(variant?.attributes || {}).map(attributeLabel).filter(Boolean).join(' / ') || variant?.name || variant?.sku || ''
const effectiveImeiPrice = (imei, variant, product, fallback = 0) => {
    const price = [
        imei?.effective_sell_price,
        imei?.sell_price,
        imei?.price,
        variant?.sell_price,
        variant?.price,
        product?.sell_price,
        product?.price,
    ].map(Number).find(value => Number.isFinite(value) && value > 0)

    return price ?? Number(fallback || 0)
}
const oldInvoiceTotal = Math.max(0, Number(props.sale.grand_total || 0))
const oldChangeRefunded = Math.min(Math.max(0, Number(props.sale.change_amount || 0)), Math.max(0, Number(props.sale.paid_amount || 0)))
const previouslyPaidAmount = Math.min(oldInvoiceTotal, Math.max(0, Number(props.sale.paid_amount || 0) - oldChangeRefunded))
const oldCashAmount = Math.max(0, Number(props.sale.cash_received_amount || 0))
const oldBankAmount = Math.max(0, Number(props.sale.bank_received_amount || 0))
const cashAfterRefund = Math.max(0, oldCashAmount - Math.min(oldCashAmount, oldChangeRefunded))
const bankAfterRefund = Math.max(0, oldBankAmount - Math.max(0, oldChangeRefunded - oldCashAmount))
const previousPaymentTotal = cashAfterRefund + bankAfterRefund
const previousPaymentRatio = previousPaymentTotal > 0 ? previouslyPaidAmount / previousPaymentTotal : 0
const previouslyPaidCash = Math.round(Math.min(previouslyPaidAmount, previousPaymentTotal > 0 ? cashAfterRefund * previousPaymentRatio : (['bank', 'card'].includes(props.sale.payment_method) ? 0 : previouslyPaidAmount)) * 100) / 100
const previouslyPaidBank = previousPaymentTotal > 0
    ? Math.max(0, Math.round((previouslyPaidAmount - previouslyPaidCash) * 100) / 100)
    : (props.sale.payment_method === 'bank' ? previouslyPaidAmount : 0)
const initialPaymentMethod = props.sale.payment_method === 'mixed' && !(previouslyPaidCash > 0 && previouslyPaidBank > 0)
    ? (previouslyPaidBank > 0 ? 'bank' : 'cash')
    : (['cash', 'bank', 'mixed', 'card'].includes(props.sale.payment_method) ? props.sale.payment_method : 'cash')
const saleProductsById = new Map((props.sale.items || []).map(item => [Number(item.product_id), item.product]))
const loadedSaleVariantProducts = new Set((props.sale.items || [])
    .filter(item => Array.isArray(item.product?.variants))
    .map(item => Number(item.product_id)))
// Ngày giờ bán (điều chỉnh được khi Super Admin bật công tắc, hoặc người sửa là Super Admin).
const canAdjustSaleTime = computed(() => Boolean(page.props.timeAdjust?.sale))
const toLocalInput = (value) => {
    const date = value ? new Date(value) : null
    if (!date || Number.isNaN(date.getTime())) return ''
    const pad = (n) => String(n).padStart(2, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}
const soldAtInitial = toLocalInput(props.sale.created_at)
const nowLocalInput = () => toLocalInput(new Date())
const form = useForm({
    customer_id: props.sale.customer_id ?? '',
    note: props.sale.note || '',
    edit_reason: '',
    sold_at: soldAtInitial,
    paid_amount: previouslyPaidAmount,
    payment_method: initialPaymentMethod,
    bank_account: props.sale.bank_account || '',
    cash_received_amount: previouslyPaidCash,
    bank_received_amount: previouslyPaidBank,
    invoice_discount: Number(props.sale.invoice_discount || 0),
    invoice_discount_type: 'amount',
    extra_fee: Number(props.sale.extra_fee || 0),
    extra_fee_type: 'amount',
    items: (props.sale.items || []).map(item => ({
        product_id: item.product_id,
        variant_id: item.variant_id ?? '',
        name: item.product?.name || 'Sản phẩm',
        variant_name: variantName(item.variant),
        variant_label: variantName(item.variant),
        unit_id: item.unit_id ?? item.product?.unit_id ?? null,
        unit_name: item.unit_name || item.product?.unit?.short_name || 'Cái',
        conversion_factor: Math.max(1, Number(item.conversion_factor || 1)),
        image_url: item.product?.image_url || '',
        quantity: Number(item.quantity || 1),
        unit_price: Number(item.unit_price || 0),
        price: Number(item.unit_price || 0),
        discount_type: item.discount_type || 'amount',
        discount_value: item.discount_value ? Number(item.discount_value) : '',
        imei_id: item.product_imei_id ?? '',
        imei: item.product_imei?.imei || '',
        warranty_days: Number(item.warranty_days ?? item.product_imei?.customer_warranty_days ?? item.product?.warranty_days ?? 0),
        warranty_expires_at: item.product_imei?.customer_warranty_expires_at || '',
        warranty_expiry_imei_id: item.product_imei_id ?? '',
        customer_warranty_days: Number(item.warranty_days ?? item.product_imei?.customer_warranty_days ?? item.product?.warranty_days ?? 0),
        warranty_note: item.warranty_note || '',
        customer_warranty_note: item.warranty_note || '',
        has_device_credentials: Boolean(item.has_device_credentials),
        note: item.note || '',
        is_imei: Boolean(item.product_imei_id || item.product?.product_type === 'imei' || item.product?.manage_stock_by_serial),
        has_vat: Boolean(item.has_vat),
        is_used: Boolean(item.product_imei?.is_used),
        apply_vat: Boolean(item.vat_applied) && (!item.product_imei?.is_used || usedVatEnabled.value),
        imei_options: item.product_imei_id ? [{ id: item.product_imei_id, imei: item.product_imei?.imei || 'IMEI đã gán', serial: item.product_imei?.serial, is_used: Boolean(item.product_imei?.is_used) }] : [],
        gifts: (item.gifts || []).map(gift => ({ key: `gift-${gift.id}`, id: gift.product_id, product_id: gift.product_id, variant_id: gift.variant_id ?? null, imei_id: gift.product_imei_id ?? null, name: gift.product?.name || 'Quà tặng', sku: gift.product?.sku || '', variant_name: variantName(gift.variant), imei: gift.product_imei?.imei || '', unit_price: Number(gift.product?.sell_price || gift.product?.price || gift.product?.retail_price || 0), is_imei: Boolean(gift.product_imei_id || gift.product?.product_type === 'imei' || gift.product?.manage_stock_by_serial), requires_imei: Boolean(gift.product_imei_id || gift.product?.product_type === 'imei' || gift.product?.manage_stock_by_serial), quantity: Number(gift.quantity || 1), conversion_factor: Math.max(1, Number(gift.conversion_factor || 1)), imei_options: gift.product_imei_id ? [{ id: gift.product_imei_id, imei: gift.product_imei?.imei || 'IMEI đã gán', display_code: gift.product_imei?.imei || 'IMEI đã gán' }] : [], variant_options: [] })),
    })),
})
const selectedCustomer = ref(props.sale.customer || null)
const showCheckoutModal = ref(false)
const optionProduct = ref(null)
const optionTargetIndex = ref(null)
const optionPurpose = ref('edit')
const showOptionModal = ref(false)
const openWarrantyNoteIndex = ref(null)
const replacedImeisByItem = ref({})
const customerQuery = ref('')
const customerResults = ref([])
const customerSearchOpen = ref(false)
const productQuery = ref('')
const productResults = ref([])
const productSearchOpen = ref(false)
const giftTargetIndex = ref(null)
const activeEditorIndex = ref(null)
const activeEditor = ref(null)
const editorDraft = ref(null)
const choiceKeyword = ref('')
const loadingImeis = ref(false)
const searchingCustomers = ref(false)
const searchingProducts = ref(false)
let customerTimer
let productTimer
const imeiRequests = new Map()

const blockedReason = computed(() => {
    if (props.blockedReason) return props.blockedReason
    if (props.sale.status !== 'completed') return 'Chỉ có thể sửa hóa đơn đang hoàn thành.'
    return ''
})
const subtotal = computed(() => form.items.reduce((sum, row) => sum + Number(row.quantity || 0) * Number(row.unit_price || 0), 0))
const discount = computed(() => form.items.reduce((sum, row) => {
    const amount = Number(row.quantity || 0) * Number(row.unit_price || 0)
    const value = Number(row.discount_value || 0)
    return sum + (row.discount_type === 'percent' ? amount * value / 100 : row.discount_type === 'amount' ? value : 0)
}, 0))
const invoiceDiscountAmount = computed(() => {
    const base = Math.max(0, subtotal.value - discount.value)
    const value = Math.max(0, Number(form.invoice_discount || 0))
    return form.invoice_discount_type === 'percent'
        ? base * Math.min(100, value) / 100
        : Math.min(base, value)
})
const extraFeeAmount = computed(() => {
    const value = Math.max(0, Number(form.extra_fee || 0))
    if (form.extra_fee_type !== 'percent') return value
    const base = Math.max(0, subtotal.value - discount.value - invoiceDiscountAmount.value)
    return Math.round(base * value / 100)
})
const vatRate = computed(() => Math.max(0, Number(page.props.settings?.pos_vat_rate ?? 10)))
const vat = computed(() => {
    const base = Math.max(0, subtotal.value - discount.value)
    const taxable = form.items.reduce((sum, row) => {
        if (!row.apply_vat) return sum
        return sum + lineTotal(row)
    }, 0)
    if (!base || !taxable || !vatRate.value) return 0
    const afterInvoiceDiscount = Math.max(0, taxable - invoiceDiscountAmount.value * taxable / base)
    return Math.round(afterInvoiceDiscount * vatRate.value / 100)
})
// VAT từng dòng: chia VAT của hóa đơn theo thành tiền các dòng chịu VAT (dòng cuối nhận phần dư làm tròn).
const lineVats = computed(() => {
    const result = form.items.map(() => 0)
    const total = vat.value
    const taxable = form.items.map((row, index) => index).filter(index => form.items[index].apply_vat)
    const base = taxable.reduce((sum, index) => sum + lineTotal(form.items[index]), 0)
    if (!total || !taxable.length || base <= 0) return result
    let used = 0
    taxable.forEach((index, position) => {
        const amount = position === taxable.length - 1 ? total - used : Math.round(total * lineTotal(form.items[index]) / base)
        result[index] = Math.max(0, amount)
        used += amount
    })
    return result
})
const showVatColumn = computed(() => form.items.some(row => row.has_vat || row.apply_vat))
const newGrandTotal = computed(() => Math.max(0, subtotal.value - discount.value - invoiceDiscountAmount.value + vat.value + extraFeeAmount.value))
const previouslyPaid = computed(() => previouslyPaidAmount)
const oldOutstandingBalance = computed(() => Math.max(0, oldInvoiceTotal - previouslyPaid.value))
const settlementDifference = computed(() => newGrandTotal.value - previouslyPaid.value)
const remainingBalance = computed(() => Math.max(0, settlementDifference.value))
// Chỉ cần mở bước thanh toán khi tổng mới lệch với số đã thanh toán (thu thêm hoặc hoàn lại).
// Không lệch thì chỉ lưu thay đổi, giữ nguyên các khoản đã thanh toán.
const needsSettlement = computed(() => Math.abs(settlementDifference.value) >= 0.01)
const discountInputValue = computed(() => form.invoice_discount_type === 'percent'
    ? (Number(form.invoice_discount || 0) || '')
    : Number(form.invoice_discount || 0))
const extraFeeInputValue = computed(() => form.extra_fee_type === 'percent'
    ? (Number(form.extra_fee || 0) || '')
    : Number(form.extra_fee || 0))
const parseAdjustment = (value, percent) => {
    const raw = String(value || '')
    const parsed = percent
        ? Number(raw.replace(',', '.').replace(/[^\d.]/g, ''))
        : Number(raw.replace(/\D/g, ''))
    return Number.isFinite(parsed) ? Math.max(0, parsed) : 0
}
const updateInvoiceDiscount = value => { form.invoice_discount = parseAdjustment(value, form.invoice_discount_type === 'percent') }
const updateExtraFee = value => { form.extra_fee = parseAdjustment(value, form.extra_fee_type === 'percent') }
const toggleInvoiceDiscountType = () => {
    const base = Math.max(0, subtotal.value - discount.value)
    const value = Math.max(0, Number(form.invoice_discount || 0))
    if (form.invoice_discount_type === 'percent') {
        form.invoice_discount = Math.round(base * Math.min(100, value) / 100)
        form.invoice_discount_type = 'amount'
    } else {
        form.invoice_discount = base ? Math.min(100, Number((value / base * 100).toFixed(2))) : 0
        form.invoice_discount_type = 'percent'
    }
}
const toggleExtraFeeType = () => {
    const base = Math.max(0, subtotal.value - discount.value - invoiceDiscountAmount.value)
    const value = Math.max(0, Number(form.extra_fee || 0))
    if (form.extra_fee_type === 'percent') {
        form.extra_fee = Math.round(base * value / 100)
        form.extra_fee_type = 'amount'
    } else {
        form.extra_fee = base ? Number((value / base * 100).toFixed(2)) : 0
        form.extra_fee_type = 'percent'
    }
}

watch(() => form.payment_method, (method) => {
    if (method === 'cash') {
        form.cash_received_amount = Number(form.paid_amount || 0)
        form.bank_received_amount = 0
    } else if (method === 'bank') {
        form.cash_received_amount = 0
        form.bank_received_amount = Number(form.paid_amount || 0)
    } else if (method === 'card') {
        form.cash_received_amount = 0
        form.bank_received_amount = 0
    } else if (Math.abs(Number(form.cash_received_amount || 0) + Number(form.bank_received_amount || 0) - Number(form.paid_amount || 0)) >= 0.01) {
        form.cash_received_amount = Number(form.paid_amount || 0)
        form.bank_received_amount = 0
    }
})
watch(() => form.paid_amount, (amount) => {
    if (form.payment_method === 'cash') form.cash_received_amount = Number(amount || 0)
    if (form.payment_method === 'bank') form.bank_received_amount = Number(amount || 0)
})
watch(() => [form.cash_received_amount, form.bank_received_amount], ([cash, bank]) => {
    if (form.payment_method === 'mixed') form.paid_amount = Number(cash || 0) + Number(bank || 0)
})

const searchCustomers = () => {
    clearTimeout(customerTimer)
    if (customerQuery.value.trim().length < 2) { customerResults.value = []; return }
    customerTimer = setTimeout(async () => {
        searchingCustomers.value = true
        try {
            const response = await fetch(route('sales.customers.search', { q: customerQuery.value }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            customerResults.value = response.ok ? await response.json() : []
        } catch { customerResults.value = [] } finally { searchingCustomers.value = false }
    }, 250)
}
const hideCustomerSearchResults = () => { customerSearchOpen.value = false }
const hideProductSearchResults = () => { productSearchOpen.value = false }
// Thêm khách hàng mới ngay trong cửa sổ sửa hóa đơn: điền sẵn phần đã gõ (SĐT hoặc tên), lưu xong tự chọn khách đó.
const createCustomer = () => {
    const typed = customerQuery.value.trim()
    const isPhone = /^[0-9+\s.-]{8,}$/.test(typed)
    openModal(CustomerFormModal, {
        props: {
            title: 'Thêm khách hàng mới',
            apiMode: true,
            customer: typed ? (isPhone ? { phone: typed.replace(/[^0-9+]/g, '') } : { full_name: typed }) : {},
        },
        onUpdated: (customer) => { if (customer?.id) chooseCustomer(customer) },
    })
}

const chooseCustomer = (customer) => {
    selectedCustomer.value = customer
    form.customer_id = customer.id
    customerQuery.value = ''
    customerResults.value = []
    customerSearchOpen.value = false
}
const clearCustomer = () => {
    selectedCustomer.value = null
    form.customer_id = ''
    customerQuery.value = ''
    customerResults.value = []
    customerSearchOpen.value = false
}
const searchProducts = () => {
    clearTimeout(productTimer)
    if (productQuery.value.trim().length < 2) { productResults.value = []; return }
    productTimer = setTimeout(async () => {
        searchingProducts.value = true
        try {
            const response = await fetch(route('sales.products.search', {
                q: productQuery.value,
                search_imei: giftTargetIndex.value === null ? 1 : 0,
                sale_id: giftTargetIndex.value === null ? props.sale.id : undefined,
                allow_negative_stock: allowNegativeStock.value ? 1 : 0,
            }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            productResults.value = response.ok ? await response.json() : []
        } catch { productResults.value = [] } finally { searchingProducts.value = false }
    }, 250)
}
const loadImeis = async (productId) => {
    const key = Number(productId)
    if (imeiRequests.has(key)) return imeiRequests.get(key)
    loadingImeis.value = true
    const request = (async () => {
        try {
            const response = await fetch(route('sales.products.imeis', { product: productId, sale_id: props.sale.id }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            return response.ok ? await response.json() : []
        } catch { return [] } finally { loadingImeis.value = false }
    })()
    imeiRequests.set(key, request)
    return request
}
const addProduct = async (product, variant = null, selectedImei = null) => {
    if (giftTargetIndex.value !== null) {
        const gift = { product_id: product.id, variant_id: variant?.id || selectedImei?.variant_id || '', name: product.name, variant_name: variantName(variant) || variant?.name || selectedImei?.variant_name || '', quantity: 1, conversion_factor: 1, is_imei: Boolean(product.is_imei), imei_id: selectedImei?.id || '', imei: selectedImei?.imei || selectedImei?.serial || '', imei_options: [] }
        if (gift.is_imei) gift.imei_options = await loadImeis(product.id)
        if (activeEditor.value === 'gifts' && activeEditorIndex.value === giftTargetIndex.value && editorDraft.value) editorDraft.value.gifts.push(gift)
        else form.items[giftTargetIndex.value]?.gifts.push(gift)
        if (activeEditor.value !== 'gifts') giftTargetIndex.value = null
    } else if (product.is_imei) {
        const imeis = selectedImei ? [selectedImei] : await loadImeis(product.id)
        const selected = selectedImei || null
        const selectedVariant = selected?.variant || variant
        const price = effectiveImeiPrice(selected, selectedVariant, product)
        form.items.push({ product_id: product.id, variant_id: selectedVariant?.id || selected?.variant_id || '', name: product.name, variant_name: selectedVariant ? variantName(selectedVariant) || selectedVariant.name : selected?.variant_name || '', variant_label: selectedVariant ? variantName(selectedVariant) || selectedVariant.name : selected?.variant_name || '', unit_id: product.unit_id || null, unit_name: product.unit_name || 'Cái', conversion_factor: 1, image_url: product.image_url || '', quantity: 1, unit_price: price, price, discount_type: 'amount', discount_value: '', is_imei: true, imei_id: selected?.id || '', imei: selected?.imei || selected?.serial || '', has_vat: Boolean(product.has_vat) && !selected?.is_used, is_used: Boolean(selected?.is_used), apply_vat: defaultVatSelection({ ...product, is_used: Boolean(selected?.is_used) }), warranty_days: Number(product.warranty_days || 0), imei_options: imeis, gifts: [] })
    } else {
        const existing = form.items.find(row => !row.is_imei && Number(row.product_id) === Number(product.id) && Number(row.variant_id || 0) === Number(variant?.id || 0))
        if (existing) {
            existing.quantity++
        } else form.items.push({ product_id: product.id, variant_id: variant?.id || '', name: product.name, variant_name: variantName(variant) || variant?.name || '', variant_label: variantName(variant) || variant?.name || '', unit_id: product.unit_id || null, unit_name: product.unit_name || 'Cái', conversion_factor: 1, image_url: product.image_url || '', quantity: 1, unit_price: variant?.sell_price || variant?.price || product.price, price: variant?.sell_price || variant?.price || product.price, discount_type: 'amount', discount_value: '', is_imei: false, imei_id: '', imei: '', has_vat: Boolean(product.has_vat), apply_vat: defaultVatSelection(product), warranty_days: Number(product.warranty_days || 0), imei_options: [], gifts: [] })
    }
    productQuery.value = ''
    productResults.value = []
    productSearchOpen.value = false
}
const closeEditor = () => {
    activeEditorIndex.value = null
    activeEditor.value = null
    editorDraft.value = null
    choiceKeyword.value = ''
    giftTargetIndex.value = null
    productQuery.value = ''
    productResults.value = []
}
const removeItem = (index) => {
    form.items.splice(index, 1)
    if (activeEditorIndex.value === index) {
        closeEditor()
    } else if (activeEditorIndex.value > index) {
        activeEditorIndex.value--
    }
    if (giftTargetIndex.value !== null && giftTargetIndex.value > index) giftTargetIndex.value--
}
const scanProduct = async () => {
    const code = productQuery.value.trim()
    if (!code) return

    clearTimeout(productTimer)
    try {
        const match = await findProductByScannedCode(code)
        if (match) {
            addProduct(match.product, match.variant)
            return
        }
        const response = await fetch(route('sales.products.search', {
            q: code,
            search_imei: giftTargetIndex.value === null ? 1 : 0,
            sale_id: giftTargetIndex.value === null ? props.sale.id : undefined,
        }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        const products = response.ok ? await response.json() : []
        const normalizedCode = code.toLocaleLowerCase()
        const imeiMatch = giftTargetIndex.value === null
            ? products.find(product => [product.matching_imei?.imei, product.matching_imei?.serial]
                .some(value => String(value || '').toLocaleLowerCase() === normalizedCode))
            : null
        if (imeiMatch?.matching_imei) {
            const variant = imeiMatch.variants?.find(row => Number(row.id) === Number(imeiMatch.matching_imei.variant_id)) || null
            await addProduct(imeiMatch, variant, imeiMatch.matching_imei)
            return
        }
        productResults.value = products
    } catch {
        productResults.value = []
    }
}
const lineTotal = (item) => {
    const amount = Number(item.quantity || 0) * Number(item.unit_price || 0)
    const value = Number(item.discount_value || 0)
    return Math.max(0, amount - (item.discount_type === 'percent' ? amount * value / 100 : item.discount_type === 'amount' ? value : 0))
}
const warrantyEndDate = (days) => {
    return formatDatePlusDays(props.sale.created_at, days)
}
const itemWarrantyEndDate = (item) => {
    const calculatedExpiry = warrantyEndDate(item.customer_warranty_days ?? item.warranty_days)
    if (calculatedExpiry) return calculatedExpiry
    if (item.warranty_expiry_imei_id && String(item.warranty_expiry_imei_id) === String(item.imei_id) && item.warranty_expires_at) {
        return formatDate(String(item.warranty_expires_at).slice(0, 10))
    }
    return ''
}
const persistSaleEdit = (result = null) => form.transform(data => ({
    ...data,
    // Chỉ gửi khi người dùng thật sự đổi thời gian; máy chủ còn kiểm tra công tắc và chặn ngày tương lai.
    sold_at: canAdjustSaleTime.value && data.sold_at && data.sold_at !== soldAtInitial ? data.sold_at : null,
    items: data.items.map(item => {
        const { price, customer_warranty_days, customer_warranty_note, ...saleItem } = item
        return {
            ...saleItem,
            unit_price: price ?? item.unit_price,
            apply_vat: Boolean(item.apply_vat),
            warranty_days: customer_warranty_days ?? item.warranty_days,
            warranty_note: customer_warranty_note ?? item.warranty_note,
            gifts: (item.gifts || []).map(gift => ({
                product_id: gift.product_id ?? gift.id,
                variant_id: gift.variant_id || null,
                imei_id: gift.imei_id || null,
                quantity: Number(gift.quantity || 1),
                conversion_factor: Number(gift.conversion_factor || 1),
            })),
        }
    }),
})).put(route('sales.update', props.sale.id), {
    preserveScroll: true,
    onSuccess: () => {
        if (result) showPaymentResult(result)
        emit('saved')
    },
})
const submit = () => {
    if (needsSettlement.value) {
        showCheckoutModal.value = true
        return
    }
    // form.paid_amount và các khoản tiền mặt/chuyển khoản đang giữ đúng số đã thanh toán trước đó.
    persistSaleEdit()
}
const confirmCheckoutPayment = (payment) => {
    form.payment_method = payment.payment_method
    form.paid_amount = Number(payment.paid_amount || 0)
    form.cash_received_amount = Number(payment.cash_received_amount || 0)
    form.bank_received_amount = Number(payment.bank_received_amount || 0)
    form.bank_account = payment.bank_account || ''
    const paid = Number(payment.paid_amount || 0)
    persistSaleEdit({ paid, change: Math.max(0, paid - Number(newGrandTotal.value)), debt: Math.max(0, Number(newGrandTotal.value) - paid) })
}
// `price` (khung sửa dùng chung) và `unit_price` (ô Đơn giá) phải luôn bằng nhau, nếu không giá cũ sẽ được gửi đi khi lưu.
const setUnitPrice = (item, value) => {
    item.unit_price = item.price = Number(value || 0)
}
const syncSharedCartEditor = ({ item }) => {
    item.unit_price = Number(item.price ?? item.unit_price ?? 0)
    item.warranty_days = item.customer_warranty_days ?? item.warranty_days ?? 0
    item.warranty_note = item.customer_warranty_note || ''
}
const optionCart = computed(() => form.items.filter((_, index) => index !== optionTargetIndex.value))
const addProductCart = computed(() => [
    ...form.items,
    ...form.items.flatMap(item => item.gifts || []),
    ...(editorDraft.value?.gifts || []),
])
const variantStocksForSale = (productId, variants, ignoredItemIndex = null) => {
    const ids = new Set(variants.map(variant => Number(variant.id)))
    const original = new Map()
    const planned = new Map()
    const add = (map, variantId, quantity) => {
        const id = Number(variantId || 0)
        if (ids.has(id)) map.set(id, (map.get(id) || 0) + quantity)
    }

    for (const item of props.sale.items || []) {
        if (Number(item.product_id) === Number(productId) && !item.product_imei_id) {
            add(original, item.variant_id, Number(item.base_quantity || Number(item.quantity || 0) * Number(item.conversion_factor || 1)))
        }
        for (const gift of item.gifts || []) {
            if (Number(gift.product_id) === Number(productId) && !gift.product_imei_id) {
                add(original, gift.variant_id, Number(gift.base_quantity || Number(gift.quantity || 0) * Number(gift.conversion_factor || 1)))
            }
        }
    }
    for (const [index, item] of form.items.entries()) {
        if (index !== ignoredItemIndex && Number(item.product_id) === Number(productId) && !item.is_imei) {
            add(planned, item.variant_id, Number(item.quantity || 0) * Number(item.conversion_factor || 1))
        }
        for (const gift of item.gifts || []) {
            if (Number(gift.product_id) === Number(productId) && !gift.is_imei) {
                add(planned, gift.variant_id, Number(gift.quantity || 0) * Number(gift.conversion_factor || 1))
            }
        }
    }

    return new Map(variants.map(variant => {
        const id = Number(variant.id)
        const available = Number(variant.stock || 0) + (original.get(id) || 0) - (planned.get(id) || 0)
        return [id, allowNegativeStock.value ? available : Math.max(0, available)]
    }))
}
const openAddProductOptions = (product) => {
    productSearchOpen.value = false
    if (giftTargetIndex.value === null && product.matching_imei) {
        const variant = product.variants?.find(row => Number(row.id) === Number(product.matching_imei.variant_id)) || null
        addProduct(product, variant, product.matching_imei)
        return
    }
    const allVariants = product.variants || []
    const adjustedStocks = variantStocksForSale(product.id, allVariants)
    const variants = allVariants
        .map(variant => ({ ...variant, stock: adjustedStocks.get(Number(variant.id)) ?? Number(variant.stock || 0) }))
        .filter(variant => allowNegativeStock.value || Number(variant.stock || 0) > 0)
    optionProduct.value = { ...product, variants, requires_variant_selection: allVariants.length > 0, product_type: product.is_imei ? 'imei' : 'standard' }
    optionTargetIndex.value = null
    optionPurpose.value = 'add'
    showOptionModal.value = true
}
const openItemOptions = async (index) => {
    const item = form.items[index]
    if (!item) return
    try {
        const saleProduct = saleProductsById.get(Number(item.product_id))
        let activeSaleProduct = saleProduct
        if (!activeSaleProduct || (!item.is_imei && !loadedSaleVariantProducts.has(Number(item.product_id)))) {
            const response = await fetch(route('sales.products.search', { q: item.name }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            const products = response.ok ? await response.json() : []
            const searchedProduct = products.find(row => Number(row.id) === Number(item.product_id))
            if (searchedProduct) {
                activeSaleProduct = { ...activeSaleProduct, ...searchedProduct }
                saleProductsById.set(Number(item.product_id), activeSaleProduct)
                loadedSaleVariantProducts.add(Number(item.product_id))
            }
        }
        const saleVariants = activeSaleProduct?.variants || []
        const adjustedStocks = variantStocksForSale(item.product_id, saleVariants, index)
        let product = activeSaleProduct ? {
            id: activeSaleProduct.id,
            name: activeSaleProduct.name,
            sku: activeSaleProduct.sku,
            price: Number(activeSaleProduct.sell_price || item.unit_price || 0),
            sell_price: Number(activeSaleProduct.sell_price || item.unit_price || 0),
            stock: Number(activeSaleProduct.stock || 0),
            unit_name: activeSaleProduct.unit?.short_name || item.unit_name || 'Cái',
            is_imei: Boolean(item.is_imei),
            product_type: activeSaleProduct.product_type,
            manage_stock_by_serial: activeSaleProduct.manage_stock_by_serial,
            variants: saleVariants.map(variant => ({
                ...variant,
                name: `${activeSaleProduct.name} · ${variantName(variant)}`,
                price: Number(variant.sell_price || activeSaleProduct.sell_price || item.unit_price || 0),
                sell_price: Number(variant.sell_price || activeSaleProduct.sell_price || item.unit_price || 0),
                stock: adjustedStocks.get(Number(variant.id)) ?? Number(variant.stock || 0),
            })),
        } : null
        if (!product || (!item.is_imei && !product.variants?.length)) return
        if (!product) return
        optionProduct.value = { ...product, product_type: product.is_imei ? 'imei' : 'standard' }
        optionTargetIndex.value = index
        optionPurpose.value = 'edit'
        showOptionModal.value = true
    } catch { optionProduct.value = null }
}
const currentSelectionImei = computed(() => {
    const item = form.items[optionTargetIndex.value]
    if (!item?.imei_id) return null
    return { id: item.imei_id, imei: item.imei, serial: item.imei_options?.find(row => String(row.id) === String(item.imei_id))?.serial, variant_id: item.variant_id, variant: item.variant_id ? optionProduct.value?.variants?.find(variant => Number(variant.id) === Number(item.variant_id)) : null }
})
const currentSelectionVariant = computed(() => {
    const item = form.items[optionTargetIndex.value]
    return optionProduct.value?.variants?.find(variant => Number(variant.id) === Number(item?.variant_id)) || null
})
const extraSelectionImeis = computed(() => replacedImeisByItem.value[optionTargetIndex.value] || [])
const confirmItemOptions = ({ variant, imei }) => {
    if (optionPurpose.value === 'add') {
        addProduct(optionProduct.value, variant, imei)
        showOptionModal.value = false
        return
    }
    const item = form.items[optionTargetIndex.value]
    if (!item) return
    if (item.is_imei && imei) {
        if (item.imei_id && String(item.imei_id) !== String(imei.id)) {
            const previousImei = item.imei_options?.find(option => String(option.id) === String(item.imei_id))
            if (previousImei) {
                previousImei.variant = optionProduct.value?.variants?.find(row => Number(row.id) === Number(previousImei.variant_id)) || null
                const alternatives = replacedImeisByItem.value[optionTargetIndex.value] || []
                if (!alternatives.some(option => String(option.id) === String(previousImei.id))) {
                    replacedImeisByItem.value[optionTargetIndex.value] = [...alternatives, previousImei]
                }
            }
        }
        item.imei_id = imei.id
        item.imei = imei.imei || imei.serial || ''
        item.is_used = Boolean(imei.is_used)
        if (item.is_used) item.apply_vat = usedVatEnabled.value && Boolean(page.props.settings?.pos_vat_used_default)
        if (variant) {
            item.variant_id = variant.id
            item.variant_name = variantName(variant)
            item.variant_label = item.variant_name
        }
        const selectedPrice = effectiveImeiPrice(imei, variant, optionProduct.value, item.unit_price)
        item.unit_price = item.price = selectedPrice
    } else if (variant) {
        item.variant_id = variant.id
        item.variant_name = variantName(variant)
        item.variant_label = item.variant_name
        item.unit_price = item.price = Number(variant.sell_price || variant.price || optionProduct.value?.price || item.unit_price)
    }
    showOptionModal.value = false
}
</script>

<template>
    <BaseModal :title="`Sửa hóa đơn #${sale.code}`" size="xl" body-class="p-0" @close="emit('close')">
        <template v-if="blockedReason">
            <div class="m-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{{ blockedReason }}</div>
        </template>
        <template v-else>
            <div class="space-y-3 p-3 sm:p-4">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <section class="min-w-0 p-1">
                    <div v-if="selectedCustomer" class="flex h-10 w-full items-center justify-between rounded-lg border border-blue-200 bg-blue-50 px-3 text-sm"><span class="min-w-0 truncate font-semibold text-blue-900">{{ customerDisplayName(selectedCustomer) }} <small class="font-normal text-blue-600">{{ selectedCustomer.phone || '' }}</small></span><span class="ml-2 flex shrink-0 items-center gap-2"><button type="button" @click="createCustomer" class="inline-flex items-center gap-1 text-xs font-semibold text-blue-700"><UserPlus class="h-3.5 w-3.5" />Khách mới</button><button type="button" @click="clearCustomer" class="text-xs text-blue-700">Đổi khách</button></span></div>
                    <div v-else v-click-outside="hideCustomerSearchResults" class="relative">
                        <FloatingInput v-model="customerQuery" label="Khách hàng" placeholder-text="Khách lẻ · tìm theo tên, SĐT hoặc CCCD" input-class="!h-10 !rounded-lg !border-slate-300 !py-2 !pl-3 !pr-12 focus:!border-blue-500" @focus="customerSearchOpen = true" @input="searchCustomers" />
                        <CustomerIdCardScanner class="absolute right-1 top-1/2 -translate-y-1/2 " @search="customerQuery = $event; customerSearchOpen = true; searchCustomers()" />
                        <div v-if="customerSearchOpen && (customerResults.length || customerQuery.trim().length >= 2)" class="absolute left-0 right-0 top-full z-20 mt-0.5 max-h-48 overflow-y-auto rounded-md border bg-white shadow-lg">
                            <button type="button" class="flex w-full items-center gap-1.5 border-b bg-blue-50/60 px-3 py-2 text-left text-sm font-semibold text-blue-700 hover:bg-blue-100" @click="createCustomer"><UserPlus class="h-4 w-4" />Thêm khách hàng mới<span v-if="customerQuery.trim()" class="truncate font-normal text-blue-600">“{{ customerQuery.trim() }}”</span></button>
                            <button v-for="customer in customerResults" :key="customer.id" type="button" @click="chooseCustomer(customer)" class="block w-full border-b px-3 py-2 text-left text-sm hover:bg-blue-50"><b><SearchHighlight :text="customer.full_name" :keyword="customerQuery" /></b><span v-if="customer.nickname" class="ml-1 text-xs text-slate-500">(<SearchHighlight :text="customer.nickname" :keyword="customerQuery" />)</span><span class="ml-2 text-xs text-slate-500"><SearchHighlight :text="customer.phone || customer.code || ''" :keyword="customerQuery" /></span><SearchMatchLine :match="customer.search_match" :keyword="customerQuery" :visible="['Tên', 'SĐT', 'Mã']" /></button>
                        </div>
                    </div>
                    <p v-if="searchingCustomers" class="mt-1 text-xs text-slate-400">Đang tìm khách hàng…</p>
                    <p v-if="form.errors.customer_id" class="mt-1 text-xs text-rose-600">{{ form.errors.customer_id }}</p>
                </section>

                <section v-click-outside="hideProductSearchResults" class="relative p-1">
                    <div class="relative"><FloatingInput v-model="productQuery" :label="giftTargetIndex !== null ? 'Thêm quà tặng' : 'Thêm mặt hàng'" :placeholder-text="giftTargetIndex !== null ? 'Tìm tên, mã, barcode hoặc IMEI quà tặng' : 'Tìm tên, mã, barcode hoặc IMEI'" input-class="!h-10 !rounded-lg !border-slate-300 !py-2 !pr-[76px] !pl-3 focus:!border-blue-500" @focus="productSearchOpen = true" @input="searchProducts" @keydown.enter.prevent="scanProduct" /><span v-if="searchingProducts" class="pointer-events-none absolute right-11 top-1/2 h-4 w-4 -translate-y-1/2 animate-spin rounded-full border-2 border-slate-300 border-t-blue-600" role="status" aria-label="Đang tìm sản phẩm" /><BarcodeCameraButton class="absolute right-1 top-1/2 -translate-y-1/2 " @scanned="(code) => { productQuery = code; productSearchOpen = true; scanProduct() }" /></div>
                    <p v-if="giftTargetIndex !== null" class="mt-1 text-xs text-amber-700">Chọn sản phẩm quà tặng <button type="button" class="underline" @click="giftTargetIndex = null; productQuery = ''; productResults = []">Hủy</button></p>
                    <div v-if="productSearchOpen && productResults.length" class="absolute left-1 right-1 top-[44px] z-20 max-h-56 overflow-y-auto rounded-md border bg-white shadow-lg">
                        <button v-for="product in productResults" :key="product.id" type="button" @click="product.is_imei || product.variants?.length ? openAddProductOptions(product) : addProduct(product)" class="flex w-full items-center justify-between gap-3 border-b px-3 py-2.5 text-left text-sm last:border-b-0 hover:bg-blue-50">
                            <span class="min-w-0"><span class="block truncate font-semibold text-slate-800"><SearchHighlight :text="product.name" :keyword="productQuery" /></span><small class="block truncate text-slate-400">{{ product.matching_imei ? `IMEI: ${product.matching_imei.imei || product.matching_imei.serial}` : product.sku }} <template v-if="product.is_imei && !product.matching_imei">· Chọn IMEI</template><template v-else-if="product.variants?.length && !product.matching_imei">· Chọn biến thể</template></small><SearchMatchLine :match="product.search_match" :keyword="productQuery" :visible="['Tên', 'SKU', 'IMEI', 'Serial']" /></span>
                            <span class="shrink-0 text-right"><span class="block text-xs font-semibold text-blue-700">{{ product.is_imei || product.variants?.length ? 'Chọn…' : formatMoney(product.price) }}</span><small v-if="!product.is_imei && !product.variants?.length" class="text-[10px]" :class="product.stock <= 0 ? 'text-amber-600' : 'text-slate-400'">Tồn {{ product.stock }}<template v-if="product.stock <= 0 && allowNegativeStock"> · bán âm</template></small></span>
                        </button>
                        <p v-if="loadingImeis" class="p-3 text-xs text-slate-500">Đang tải IMEI…</p>
                    </div>
                </section>
                </div>

                <!-- ĐIỆN THOẠI: mỗi mặt hàng là một thẻ gọn (tên + nhãn, rồi SL / Đơn giá cùng hàng, rồi Thành tiền). Bảng bên dưới chỉ dùng từ md trở lên. -->
                <div class="space-y-2.5 md:hidden">
                    <article v-for="(item, index) in form.items" :key="`m-${item.product_id}-${item.variant_id}-${index}`" class="rounded-xl border border-slate-200 border-l-4 border-l-blue-400 bg-white p-3 shadow-sm">
                        <div class="flex items-start gap-1.5">
                            <div class="min-w-0 flex-1">
                                <CartItem :item="item" editor-only hide-vat :show-remove="false" :clickable-variant="!item.is_imei && Boolean(item.variant_id || item.variant_name)" :clickable-imei="item.is_imei" @editor-saved="syncSharedCartEditor" @select-variant="openItemOptions(index)" @select-imei="openItemOptions(index)" />
                            </div>
                            <button type="button" class="shrink-0 rounded-lg p-2 text-rose-500 transition hover:bg-rose-50 active:scale-95" title="Xóa mặt hàng" aria-label="Xóa mặt hàng" @click="removeItem(index)"><Trash2 :size="17" /></button>
                        </div>

                        <div class="mt-3 flex items-end justify-between gap-3 border-t border-dashed border-slate-200 pt-3">
                            <div class="w-20 shrink-0">
                                <span class="mb-1 block text-[10px] font-bold uppercase tracking-wide text-slate-400">Số lượng</span>
                                <FloatingInput v-if="!item.is_imei" v-model.number="item.quantity" label="Số lượng" :floating-label="false" type="number" min="1" input-class="!h-10 !rounded-lg !px-1 !py-1 !text-center !text-sm" />
                                <div v-else class="flex h-10 items-center justify-center rounded-lg bg-slate-50 text-sm font-semibold text-slate-600">1</div>
                            </div>
                            <div class="min-w-0">
                                <span class="mb-1 block text-right text-[10px] font-bold uppercase tracking-wide text-slate-400">Đơn giá</span>
                                <div class="flex items-center justify-end gap-1.5">
                                    <FloatingInput :model-value="item.unit_price" @update:model-value="setUnitPrice(item, $event)" class="w-32" label="Đơn giá" :floating-label="false" format-thousands min="0" step="100" input-class="!h-10 !rounded-lg !px-2.5 !py-1 !text-right !text-sm" />
                                    <button type="button" role="checkbox" :aria-checked="Boolean(item.apply_vat)" :disabled="Boolean(item.is_used) && !usedVatEnabled" class="inline-flex h-10 shrink-0 flex-col items-center justify-center gap-0.5 rounded-lg border px-2 text-[9px] font-bold leading-none transition disabled:cursor-not-allowed disabled:opacity-40" :class="item.apply_vat ? 'border-blue-200 bg-blue-50 text-blue-700' : 'border-slate-200 bg-slate-50 text-slate-400'" :title="item.is_used && !usedVatEnabled ? 'Sản phẩm cũ không áp dụng VAT' : (item.apply_vat ? 'Bỏ tính VAT cho sản phẩm này' : 'Tính VAT cho sản phẩm này')" @click="(!item.is_used || usedVatEnabled) && (item.apply_vat = !item.apply_vat)"><Receipt class="h-3.5 w-3.5" />VAT</button>
                                </div>
                            </div>
                        </div>

                        <div class="mt-2.5 flex items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-2">
                            <span class="text-[10px] font-bold uppercase tracking-wide text-slate-400">Thành tiền</span>
                            <span class="min-w-0 text-right">
                                <b class="text-base text-slate-900">{{ formatMoney(lineTotal(item)) }}</b>
                                <span v-if="Number(item.discount_value || 0)" class="block text-[10px] font-semibold text-amber-700">Giảm {{ item.discount_type === 'percent' ? `${item.discount_value}%` : formatMoney(item.discount_value) }}</span>
                                <span v-if="lineVats[index] > 0" class="block text-[10px] font-semibold text-emerald-700">VAT {{ formatMoney(lineVats[index]) }}</span>
                            </span>
                        </div>

                        <div v-for="(gift, giftIndex) in item.gifts || []" :key="`m-gift-${item.product_id}-${gift.id || giftIndex}`" class="mt-2 flex items-center gap-2 rounded-lg border border-emerald-100 bg-emerald-50/70 px-2.5 py-2 text-xs text-emerald-800">
                            <Gift :size="15" class="shrink-0 text-emerald-600" />
                            <div class="min-w-0 flex-1">
                                <div class="truncate font-bold">{{ gift.name || 'Quà tặng' }}</div>
                                <div v-if="gift.variant_name" class="truncate text-[11px] text-blue-700">Biến thể: {{ gift.variant_name }}</div>
                                <div v-if="gift.imei" class="truncate font-mono text-[11px] text-blue-700">IMEI: {{ gift.imei }}</div>
                            </div>
                            <div class="shrink-0 text-right">
                                <span class="inline-block rounded-full border border-emerald-200 bg-emerald-100/70 px-2 py-0.5 text-[10px] font-bold text-emerald-700">Quà tặng × {{ gift.quantity || 1 }}</span>
                                <div class="mt-0.5 text-[10px] text-slate-400 line-through">{{ formatMoney(gift.unit_price || 0) }}</div>
                            </div>
                        </div>
                    </article>
                    <div v-if="!form.items.length" class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500"><Plus class="mx-auto mb-1" :size="18" />Chưa có mặt hàng trong hóa đơn.</div>
                </div>

                <section class="hidden overflow-x-auto rounded-lg border border-slate-200 md:block">
                    <table class="m-cards w-full min-w-[760px] table-fixed text-sm">
                        <colgroup><col/><col class="w-16"/><col class="w-40"/><col class="w-32"/><col v-if="showVatColumn" class="w-28"/><col class="w-10"/></colgroup>
                        <thead class="bg-slate-50 text-[11px] uppercase text-slate-500"><tr><th class="p-2.5 text-left">Mặt hàng</th><th class="p-2 text-center">SL</th><th class="p-2 text-right">Đơn giá</th><th class="p-2 text-right">Thành tiền</th><th v-if="showVatColumn" class="p-2 text-right">VAT</th><th></th></tr></thead>
                        <tbody>
                            <template v-for="(item, index) in form.items" :key="`${item.product_id}-${item.variant_id}-${index}`">
                            <tr class="border-t">
                                <td class="p-2.5" data-m-wide>
                                    <CartItem :item="item" editor-only hide-vat :show-remove="false" :clickable-variant="!item.is_imei && Boolean(item.variant_id || item.variant_name)" :clickable-imei="item.is_imei" @editor-saved="syncSharedCartEditor" @select-variant="openItemOptions(index)" @select-imei="openItemOptions(index)" />
                                </td>
                                <td class="p-1.5 m-input-cell"><FloatingInput v-if="!item.is_imei" v-model.number="item.quantity" label="Số lượng" :floating-label="false" type="number" min="1" input-class="!h-9 !rounded-md !px-1 !py-1 !text-center !text-xs" /><span v-else class="block text-center text-xs text-slate-600">1</span></td>
                                <td class="p-1.5 m-input-cell"><div class="flex items-center gap-1"><FloatingInput :model-value="item.unit_price" @update:model-value="setUnitPrice(item, $event)" class="min-w-0 flex-1" label="Đơn giá" :floating-label="false" format-thousands min="0" step="100" input-class="!h-9 !rounded-md !px-2 !py-1 !text-right !text-xs" /><button type="button" role="checkbox" :aria-checked="Boolean(item.apply_vat)" :disabled="Boolean(item.is_used) && !usedVatEnabled" class="inline-flex h-9 shrink-0 items-center gap-0.5 rounded px-1.5 text-[9px] font-bold leading-none transition disabled:cursor-not-allowed disabled:opacity-40" :class="item.apply_vat ? 'bg-blue-50 text-blue-700' : 'bg-slate-100 text-slate-400 hover:bg-slate-200'" :title="item.is_used && !usedVatEnabled ? 'Sản phẩm cũ không áp dụng VAT' : (item.apply_vat ? 'Bỏ tính VAT cho sản phẩm này' : 'Tính VAT cho sản phẩm này')" @click="(!item.is_used || usedVatEnabled) && (item.apply_vat = !item.apply_vat)"><Receipt class="h-3 w-3" />VAT</button></div></td>
                                <td class="p-2 text-right"><div class="font-bold">{{ formatMoney(lineTotal(item)) }}</div><div v-if="Number(item.discount_value || 0)" class="mt-0.5 text-[10px] font-semibold text-amber-700">Giảm {{ item.discount_type === 'percent' ? `${item.discount_value}%` : formatMoney(item.discount_value) }}</div></td>
                                <td v-if="showVatColumn" class="p-2 text-right text-xs font-bold" :class="lineVats[index] > 0 ? 'text-emerald-700' : 'text-slate-300'" :data-m-hide="lineVats[index] > 0 ? null : ''">{{ lineVats[index] > 0 ? formatMoney(lineVats[index]) : '—' }}</td>
                                <td class="p-1"><button type="button" @click="removeItem(index)" class="rounded p-1.5 text-rose-600 hover:bg-rose-50" title="Xóa mặt hàng" aria-label="Xóa mặt hàng"><Trash2 :size="15" /></button></td>
                            </tr>
                            <tr v-for="(gift, giftIndex) in item.gifts || []" :key="`gift-${item.product_id}-${gift.id || giftIndex}`" class="border-t border-emerald-100 bg-emerald-50/50 text-xs">
                                <td class="px-3 py-2 text-emerald-800" data-m-wide>
                                    <div class="flex items-start gap-2 pl-2"><Gift :size="14" class="mt-0.5 shrink-0 text-emerald-600"/><div class="min-w-0"><div class="font-bold">{{ gift.name || 'Quà tặng' }}</div><div v-if="gift.variant_name" class="mt-0.5 text-[11px] text-blue-700">Biến thể: {{ gift.variant_name }}</div><div v-if="gift.imei" class="mt-0.5 font-mono text-[11px] text-blue-700">IMEI: {{ gift.imei }}</div></div><span class="ml-auto shrink-0 rounded-full border border-emerald-200 bg-emerald-100/70 px-2 py-0.5 text-[10px] font-bold text-emerald-700">Quà tặng</span></div>
                                </td>
                                <td class="px-2 py-2 text-center font-semibold text-slate-700">{{ gift.quantity || 1 }}</td>
                                <td class="px-2 py-2 text-right text-slate-400 line-through">{{ formatMoney(gift.unit_price || 0) }}</td>
                                <td class="px-2 py-2 text-right font-bold text-emerald-700">0 đ</td>
                                <td v-if="showVatColumn" data-m-hide></td>
                                <td data-m-hide></td>
                            </tr>
                            </template>
                            <tr v-if="!form.items.length"><td :colspan="showVatColumn ? 6 : 5" class="p-6 text-center text-sm text-slate-500"><Plus class="mx-auto mb-1" :size="18"/>Chưa có mặt hàng trong hóa đơn.</td></tr>
                        </tbody>
                    </table>
                </section>

                <section class="grid gap-2.5 lg:grid-cols-[1fr_280px]">
                    <div class="rounded-lg border border-slate-200 bg-slate-50/50 p-3">
                        <label for="sale-edit-order-note" class="mb-1.5 flex items-center gap-1.5 text-[10px] font-extrabold uppercase tracking-wider text-slate-400"><MessageSquare :size="12" /> Ghi chú đơn hàng</label>
                        <textarea id="sale-edit-order-note" v-model="form.note" rows="3" maxlength="2000" placeholder="Nhập ghi chú cho toàn đơn hàng…" class="w-full resize-y rounded-lg border border-slate-200 bg-white px-2.5 py-2 text-xs text-slate-700 outline-none placeholder:italic placeholder:text-slate-400 focus:border-blue-400 focus:ring-2 focus:ring-blue-100" />
                        <template v-if="canAdjustSaleTime">
                            <label for="sale-edit-sold-at" class="mb-1.5 mt-2 block text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Ngày giờ bán</label>
                            <input id="sale-edit-sold-at" v-model="form.sold_at" type="datetime-local" :max="nowLocalInput()" class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-2 text-xs text-slate-700 outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100">
                            <p v-if="form.errors.sold_at" class="mt-1 text-xs font-semibold text-rose-600">{{ form.errors.sold_at }}</p>
                        </template>
                        <label for="sale-edit-reason" class="mb-1.5 mt-2 block text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Lý do sửa đơn (không bắt buộc)</label>
                        <input id="sale-edit-reason" v-model="form.edit_reason" maxlength="500" placeholder="Ví dụ: khách đổi sản phẩm, nhập sai giá…" class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-2 text-xs text-slate-700 outline-none placeholder:italic placeholder:text-slate-400 focus:border-blue-400 focus:ring-2 focus:ring-blue-100">
                    </div>
                    <div class="space-y-1.5 rounded-lg border border-slate-200 bg-white p-3 text-xs">
                        <div class="flex justify-between text-slate-500"><span>Tiền hàng</span><b class="text-slate-800">{{ formatMoney(subtotal) }}</b></div>
                        <div class="flex justify-between text-rose-600"><span>Giảm giá</span><b>{{ formatMoney(discount) }}</b></div>
                        <div class="grid grid-cols-2 gap-2 border-t border-dashed border-slate-200 pt-2">
                            <UnitInput
                                size="sm" toggle label="Phí phụ thu"
                                :model-value="extraFeeInputValue" :format-thousands="form.extra_fee_type !== 'percent'" :inputmode="form.extra_fee_type === 'percent' ? 'decimal' : 'numeric'"
                                :unit="form.extra_fee_type" :unit-options="[{ value: 'amount', label: $currency(), tone: 'blue' }, { value: 'percent', label: '%', tone: 'amber' }]"
                                :unit-title="form.extra_fee_type === 'percent' ? 'Đang tính phí theo phần trăm, nhấn để chuyển sang số tiền' : 'Đang tính phí theo số tiền, nhấn để chuyển sang phần trăm'"
                                @update:model-value="updateExtraFee" @toggle="toggleExtraFeeType"
                            />
                            <UnitInput
                                size="sm" toggle label="Chiết khấu đơn"
                                :model-value="discountInputValue" :format-thousands="form.invoice_discount_type !== 'percent'" :inputmode="form.invoice_discount_type === 'percent' ? 'decimal' : 'numeric'"
                                :unit="form.invoice_discount_type" :unit-options="[{ value: 'amount', label: $currency(), tone: 'blue' }, { value: 'percent', label: '%', tone: 'amber' }]"
                                :unit-title="form.invoice_discount_type === 'percent' ? 'Đang giảm theo phần trăm, nhấn để chuyển sang số tiền' : 'Đang giảm theo số tiền, nhấn để chuyển sang phần trăm'"
                                @update:model-value="updateInvoiceDiscount" @toggle="toggleInvoiceDiscountType"
                            />
                        </div>
                        <div v-if="invoiceDiscountAmount > 0" class="flex justify-between text-rose-600"><span>Chiết khấu đơn</span><b>-{{ formatMoney(invoiceDiscountAmount) }}</b></div>
                        <div v-if="vat > 0" class="flex justify-between text-emerald-700"><span>Thuế VAT bán hàng</span><b>{{ formatMoney(vat) }}</b></div>
                        <div v-if="extraFeeAmount > 0" class="flex justify-between text-slate-600"><span>Phí phụ thu</span><b>{{ formatMoney(extraFeeAmount) }}</b></div>
                        <div class="flex justify-between border-t border-dashed border-slate-200 pt-1.5 text-sm font-extrabold text-slate-900"><span>Tổng mới</span><b class="text-blue-700">{{ formatMoney(newGrandTotal) }}</b></div>
                        <div class="flex justify-between border-t border-dashed border-slate-200 pt-1.5 text-slate-600">
                            <span>{{ oldOutstandingBalance > 0 ? 'Đơn cũ đang nợ' : 'Đơn cũ đã thanh toán' }}</span>
                            <b :class="oldOutstandingBalance > 0 ? 'text-amber-700' : 'text-emerald-700'">{{ formatMoney(oldOutstandingBalance > 0 ? oldOutstandingBalance : previouslyPaid) }}</b>
                        </div>
                        <div class="flex items-center justify-between border-t border-slate-200 pt-2 text-sm font-extrabold text-blue-900">
                            <span>Cần thu</span>
                            <b class="text-base text-blue-600">{{ formatMoney(remainingBalance) }}</b>
                        </div>
                    </div>
                </section>
                <div v-if="Object.keys(form.errors).length" class="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ form.errors.sale || form.errors.items || Object.values(form.errors)[0] }}</div>
                <div v-if="form.errors.customer_id && !selectedCustomer" class="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ form.errors.customer_id }}</div>
            </div>
        </template>
        <template #footer>
            <div class="flex justify-end gap-2"><button v-if="!blockedReason" type="button" :disabled="form.processing || !form.items.length" @click="submit" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-sm font-bold text-white disabled:opacity-50"><Save :size="15"/>{{ form.processing ? 'Đang xử lý…' : (needsSettlement ? 'Lưu và thanh toán' : 'Lưu') }}</button></div>
        </template>
    </BaseModal>
    <SelectProductModal
        :show="showOptionModal"
        :product="optionProduct"
        :cart="optionPurpose === 'add' ? addProductCart : optionCart"
        :current-imei="currentSelectionImei"
        :current-variant="currentSelectionVariant"
        :extra-imeis="extraSelectionImeis"
        :quantity-aware="optionPurpose === 'edit' && !form.items[optionTargetIndex]?.is_imei"
        :selection-quantity="Number(form.items[optionTargetIndex]?.quantity || 1) * Number(form.items[optionTargetIndex]?.conversion_factor || 1)"
        @close="showOptionModal = false"
        @confirm="confirmItemOptions"
    />
    <CheckoutModal
        :show="showCheckoutModal"
        :loading="form.processing"
        :edit-mode="true"
        :invoice-code="String(sale.code || '')"
        :grand-total="newGrandTotal"
        :selected-customer="selectedCustomer"
        :initial-payment="{ payment_method: form.payment_method, bank_account: sale.bank_account, paid_amount: form.paid_amount, cash_received_amount: form.cash_received_amount, bank_received_amount: form.bank_received_amount, refunded_change_amount: oldChangeRefunded }"
        @close="showCheckoutModal = false"
        @confirm="confirmCheckoutPayment"
    />
</template>
