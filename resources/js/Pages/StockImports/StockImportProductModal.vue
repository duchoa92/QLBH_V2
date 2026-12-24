<script setup>
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue'

import BaseModal from '@/Components/UI/BaseModal.vue'
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import FloatingSelect from '@/Components/UI/FloatingSelect.vue'
import { WARRANTY_UNIT_OPTIONS_PLURAL, formatWarranty } from '@/utils/warranty'
import UnitInput from '@/Components/UI/UnitInput.vue'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import { toast } from 'vue-sonner'
import api from '@/Services/api'
import { filterByKeywords, highlightText } from '@/utils/searchHelper'
import { formatNumber, formatDateTime, parseMoneyInput } from '@/utils/format'

import {
    Plus,
    Trash2,
    SquarePen,
    Check,
    X,
    QrCode,
    ChevronDown,
    Smartphone,
    Layers,
    ShieldCheck,
    Gift,
    FileText,
} from 'lucide-vue-next'

/* PROPS / EMITS */
const props = defineProps({
    item: { type: Object, required: true },
    customerImport: { type: Boolean, default: false },
    vatRate: { type: Number, default: 10 },
})
const emit = defineEmits(['close', 'completed'])

/* REFS */
const entryFormRef = ref(null)
const dropdownVariantRef = ref(null)
const imeiScannerRef = ref(null)
let imeiScanChain = Promise.resolve()

const showVariantDropdown = ref(false)
const variantSearch = ref('')
const imeiLookup = ref(null)
const imeiLookupLoading = ref(false)
let imeiLookupTimeout = null
let imeiLookupRequest = 0

// Toggle mở rộng phần thông tin thiết bị và bảo hành nhà cung cấp.
const editingEntryIndex = ref(null)

// "Thông tin thêm" (mọi loại sản phẩm): gom Khuyến mại/Tặng và QR/ghi chú, bấm để mở.
const showMoreInfo = ref(false)
const showInfoField = computed(() => entryModal.value.mode === 'imei' || props.customerImport)
const moreInfoFilled = computed(() => Boolean(
    (showInfoField.value && String(entryModal.value.info_text_input || '').trim()) || currentPromo.value
))

/* MODAL STATE */
const entryModal = ref({
    mode: null,
    item: null,
    imei_input: '',
    variant_input: null,
    info_text_input: '',
    account_input: '',
    password_input: '',
    warranty_duration_value_input: null,
    warranty_duration_unit_input: 'months',
    customer_warranty_duration_value_input: null,
    customer_warranty_duration_unit_input: 'months',
    quantity_input: 1,
    cost_price_input: 0,
    sell_price_input: 0,
    // Khuyến mại: "gift" = mua X tặng Y (hàng tặng vẫn nhập kho, giá 0đ, số lượng đã gồm hàng tặng); "discount" = giảm tiền (số tiền hoặc %).
    promo_buy_input: null,
    promo_get_input: null,
    promo_type_input: 'gift',
    promo_discount_type_input: 'amount',
    promo_discount_value_input: null,
    price_unit_basis: 'base',
})
const entryError = ref('')
const warrantyUnitOptions = WARRANTY_UNIT_OPTIONS_PLURAL

// Camera quét IMEI dùng chung BarcodeCameraButton: có ô "Quét liên tiếp" (bật = tự thêm từng mã, camera vẫn mở; tắt = quét 1 lần, chỉ điền vào ô IMEI rồi đóng camera).
// Mỗi mã quét được (hoặc chọn từ danh sách nhiều mã trên khung quét) được thêm lần lượt, không chồng lệnh.
const handleImeiScanned = (code, options = {}) => {
    const value = String(code || '').trim()
    if (!value) return

    // Quét 1 lần (không chọn "Quét liên tiếp"): chỉ điền vào ô IMEI, không tự thêm vào danh sách.
    if (!options.multi) {
        const modal = entryModal.value
        if (modal.mode !== 'imei') return
        modal.imei_input = value
        entryError.value = ''
        return
    }

    imeiScanChain = imeiScanChain.then(async () => {
        const modal = entryModal.value
        if (modal.mode !== 'imei') return

        if (modal.item?.type === 'imei_variant' && !modal.variant_input) {
            if (!modal.imei_input) modal.imei_input = value
            entryError.value = 'Đã quét được IMEI. Hãy chọn biến thể rồi bấm Thêm.'
            imeiScannerRef.value?.close()
            return
        }

        modal.imei_input = value
        const added = await addEntry()
        if (added) {
            toast.success(`Đã thêm IMEI ${value}`, { id: `imei-added-${value}`, duration: 2000 })
        } else {
            // Khung quét che form nên báo lỗi bằng toast để thấy ngay.
            toast.error(entryError.value || `Không thêm được IMEI ${value}`, { id: 'imei-add-error', duration: 3500 })
        }
    }).catch((error) => {
        console.error('Lỗi thêm IMEI vừa quét:', error)
    })
}

/* HELPERS */
const formatPrice = formatNumber

// KHUYẾN MẠI (giống POS: tặng hàng hoặc giảm tiền)
// - Tặng hàng "mua X tặng Y": cứ đủ một bộ (X + Y) thì Y sản phẩm là hàng tặng. Số lượng nhập ĐÃ GỒM hàng tặng.
//   Hàng tặng vẫn là hàng nhập bình thường, vẫn vào kho nhưng giá nhập = 0đ (tách thành dòng riêng khi gửi phiếu).
// - Giảm tiền: giảm theo số tiền (cho cả dòng) hoặc theo %, trừ thẳng vào giá nhập.
const hasPromo = (buy, get) => Number(buy || 0) > 0 && Number(get || 0) > 0
const promoGiftCount = (qty, buy, get) => {
    const q = Math.floor(Number(qty || 0))
    if (!hasPromo(buy, get) || q <= 0) return 0
    return Math.floor(q / (Number(buy) + Number(get))) * Number(get)
}
// Đọc khuyến mại đang áp dụng từ một dòng (sản phẩm, dòng biến thể, IMEI). Dòng cũ chỉ có mua/tặng được coi là tặng hàng.
const promoDescriptor = (src) => {
    if (!src) return null
    const type = src.promo_type || (hasPromo(src.promo_buy, src.promo_get) ? 'gift' : null)
    if (type === 'discount' && Number(src.promo_discount_value) > 0) {
        return { type: 'discount', dtype: src.promo_discount_type === 'percent' ? 'percent' : 'amount', value: Number(src.promo_discount_value) }
    }
    if (type === 'gift' && hasPromo(src.promo_buy, src.promo_get)) {
        return { type: 'gift', buy: Number(src.promo_buy), get: Number(src.promo_get) }
    }
    return null
}
// Giá nhập cho một đơn vị tính tiền và số hàng tặng (giá 0đ) nằm trong số lượng nhập.
const calcPromoCost = (listPrice, promo, qty = 1) => {
    const base = Number(listPrice || 0)
    const q = Math.max(1, Math.floor(Number(qty || 1)))
    if (promo?.type === 'gift') return { unitCost: base, giftQty: promoGiftCount(q, promo.buy, promo.get) }
    if (promo?.type === 'discount') {
        const unit = promo.dtype === 'percent' ? base * (1 - Math.min(100, promo.value) / 100) : base - promo.value / q
        return { unitCost: Math.max(0, Math.round(unit)), giftQty: 0 }
    }
    return { unitCost: base, giftQty: 0 }
}

// IMEI: mỗi IMEI là một dòng riêng nên "mua X tặng Y" tính theo nhóm IMEI cùng giá gốc + cùng khuyến mại trong đơn:
// trong mỗi bộ (X + Y) IMEI, X IMEI đầu tính tiền, Y IMEI cuối là hàng tặng (giá nhập 0đ, vẫn nhập kho).
const recalcImeiPromo = (item) => {
    const groups = new Map()
    ;(item?.imeis || []).forEach((row) => {
        if (typeof row === 'string') return
        const list = Number(row.list_cost_price ?? row.cost_price ?? 0)
        const promo = promoDescriptor(row)
        row.is_gift = false
        if (promo?.type === 'gift') {
            const key = `${promo.buy}|${promo.get}|${list}`
            if (!groups.has(key)) groups.set(key, [])
            groups.get(key).push(row)
        } else {
            row.cost_price = promo ? calcPromoCost(list, promo, 1).unitCost : list
        }
    })
    groups.forEach((rows) => {
        const buy = Number(rows[0].promo_buy)
        const get = Number(rows[0].promo_get)
        rows.forEach((row, index) => {
            const gift = index % (buy + get) >= buy
            row.is_gift = gift
            row.cost_price = gift ? 0 : Number(row.list_cost_price ?? row.cost_price ?? 0)
        })
    })
}

// Huy hiệu khuyến mại hiển thị trong danh sách đã thêm.
const promoBadge = (row) => {
    if (!row || typeof row === 'string') return null
    if (row.is_gift) return { text: 'Tặng · 0đ', title: 'Hàng tặng: giá nhập 0đ, vẫn nhập kho' }
    const promo = promoDescriptor(row)
    if (!promo) return null
    if (promo.type === 'discount') {
        return { text: promo.dtype === 'percent' ? `-${promo.value}%` : `-${formatPrice(promo.value)}`, title: 'Giảm tiền khi nhập' }
    }
    if (Number(row.gift_quantity) > 0) return { text: `Tặng ${row.gift_quantity}`, title: `Mua ${promo.buy} tặng ${promo.get}: ${row.gift_quantity} sp tặng giá 0đ` }
    return { text: `${promo.buy}+${promo.get}`, title: `Khuyến mại: mua ${promo.buy} tặng ${promo.get}` }
}

// Sản phẩm thường sửa trực tiếp trên item: giá nhập gốc lưu ở list_cost_price, cost_price luôn là giá sau khuyến mại.
const syncNormalCost = () => {
    const item = entryModal.value.item
    if (!item) return
    const { unitCost, giftQty } = calcPromoCost(item.list_cost_price ?? item.cost_price, promoDescriptor(item), item.quantity)
    item.cost_price = unitCost
    item.gift_quantity = giftQty
}
const normalCostList = computed({
    get: () => Number(entryModal.value.item?.list_cost_price ?? entryModal.value.item?.cost_price ?? 0),
    set: (value) => {
        const item = entryModal.value.item
        if (!item) return
        item.list_cost_price = Number(value || 0)
        syncNormalCost()
    },
})
// Ô khuyến mại: sản phẩm thường ghi thẳng lên item, các loại khác dùng ô nhập của modal.
const promoField = (key) => {
    const modal = entryModal.value
    return modal.mode === 'normal' ? (modal.item?.[`promo_${key}`] ?? null) : (modal[`promo_${key}_input`] ?? null)
}
const setPromoField = (key, value) => {
    const modal = entryModal.value
    if (modal.mode === 'normal') {
        const item = modal.item
        if (!item) return
        if (item.list_cost_price == null) item.list_cost_price = Number(item.cost_price || 0)
        item[`promo_${key}`] = value
        syncNormalCost()
    } else {
        modal[`promo_${key}_input`] = value
    }
}
const setPromoNumber = (key, value) => setPromoField(key, value === '' || value == null ? null : Number(value))
const promoType = computed(() => (promoField('type') === 'discount' ? 'discount' : 'gift'))
const promoDiscountType = computed(() => (promoField('discount_type') === 'percent' ? 'percent' : 'amount'))
const promoDiscountDisplay = computed(() => {
    const value = promoField('discount_value')
    if (!value) return ''
    return promoDiscountType.value === 'percent' ? String(value) : formatPrice(value)
})
const setPromoDiscountValue = (raw) => {
    let value
    if (promoDiscountType.value === 'percent') value = Math.min(100, Number(String(raw).replace(',', '.').replace(/[^0-9.]/g, '')) || 0)
    else value = parseMoneyInput(raw)
    setPromoField('discount_value', value || null)
}
const togglePromoDiscountType = () => {
    setPromoField('discount_type', promoDiscountType.value === 'percent' ? 'amount' : 'percent')
    setPromoField('discount_value', null)
}
const currentPromo = computed(() => promoDescriptor({
    promo_type: promoField('type'),
    promo_buy: promoField('buy'),
    promo_get: promoField('get'),
    promo_discount_type: promoField('discount_type'),
    promo_discount_value: promoField('discount_value'),
}))

const promoPreview = computed(() => {
    const modal = entryModal.value
    const item = modal.item
    const promo = currentPromo.value
    if (!item || !promo) return null
    const isNormal = modal.mode === 'normal'
    const list = isNormal ? normalCostList.value : Number(modal.cost_price_input || 0)

    if (promo.type === 'discount') {
        const qty = isNormal ? Number(item.quantity || 1) : (modal.mode === 'variant' ? (entryBoxQty(modal) || 1) : 1)
        return { type: 'discount', dtype: promo.dtype, value: promo.value, cost: calcPromoCost(list, promo, qty).unitCost, perImei: modal.mode === 'imei' }
    }

    if (modal.mode === 'imei') {
        const sameGroup = (item.imeis || []).map((row, index) => ({ row, index })).filter(({ row, index }) => typeof row !== 'string'
            && index !== editingEntryIndex.value
            && Number(row.promo_buy) === promo.buy && Number(row.promo_get) === promo.get
            && Number(row.list_cost_price) === list)
        const position = editingEntryIndex.value !== null
            ? sameGroup.filter(({ index }) => index < editingEntryIndex.value).length
            : sameGroup.length
        const cycle = position % (promo.buy + promo.get)
        return { type: 'gift', mode: 'imei', buy: promo.buy, get: promo.get, isGift: cycle >= promo.buy, cost: list, paidLeft: promo.buy - cycle }
    }

    const qty = isNormal ? Number(item.quantity || 0) : entryBoxQty(modal)
    const gifts = promoGiftCount(qty, promo.buy, promo.get)
    return { type: 'gift', mode: 'qty', buy: promo.buy, get: promo.get, qty, gifts, paid: qty - gifts, cost: list }
})
watch(() => entryModal.value.item?.quantity, () => {
    const item = entryModal.value.item
    if (entryModal.value.mode !== 'normal' || !item) return
    if (promoDescriptor(item)) syncNormalCost()
    else if (Number(item.gift_quantity) > 0 && Number(item.quantity) > 0) item.gift_quantity = Math.min(Number(item.gift_quantity), Number(item.quantity) - 1)
})
const formatDate = (value) => value ? formatDateTime(value) : '-'
const vatRate = computed(() => Math.min(100, Math.max(0, Number(props.vatRate || 0))))
const vatEstimate = computed(() => {
    const item = entryModal.value.item
    if (!item) return 0

    const variantTotal = (item.rows || []).reduce(
        (sum, row) => sum + Math.max(0, Number(row.quantity || 0)) * Number(row.sell_price || 0),
        0
    )
    const imeiTotal = (item.imeis || []).reduce(
        (sum, row) => sum + Number(typeof row === 'string' ? item.sell_price : row.sell_price || item.sell_price || 0),
        0
    )
    if (entryModal.value.mode === 'normal') {
        return Math.round(Math.max(0, Number(entryModal.value.quantity_input || 0)) * Number(entryModal.value.sell_price_input || 0) * vatRate.value / 100)
    }

    const currentEntryTotal = editingEntryIndex.value === null && entryModal.value.mode === 'variant'
        ? Math.max(0, qtyUnit.value === 'base' ? Number(entryModal.value.quantity_input || 0) / unitFactor.value : Number(entryModal.value.quantity_input || 0)) * Number(entryModal.value.sell_price_input || 0)
        : (editingEntryIndex.value === null && entryModal.value.mode === 'imei' ? Number(entryModal.value.sell_price_input || 0) : 0)

    return Math.round((variantTotal + imeiTotal + currentEntryTotal) * vatRate.value / 100)
})

const removeVietnameseTones = (value = '') =>
    String(value)
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/đ/g, 'd')
        .replace(/Đ/g, 'D')

const variantAttributes = (variant) => {
    if (!variant?.attributes) return []
    if (typeof variant.attributes === 'object' && !Array.isArray(variant.attributes)) {
        return Object.entries(variant.attributes).map(([key, value]) => ({ key, value }))
    }
    if (Array.isArray(variant.attributes)) {
        return variant.attributes.map((a, i) => ({
            key: a.name || a.key || `Attr ${i}`,
            value: a.value || a,
        }))
    }
    return []
}

const variantLabel = (variant) => {
    const attrs = variantAttributes(variant)
    return attrs.length ? attrs.map(a => a.value).join(' - ') : (variant?.sku || '')
}

const imeiVariantLabel = (row) => {
    if (typeof row === 'string') return '-'
    const variant = row?.variant || (entryModal.value.item?.available_variants || entryModal.value.item?.variants || [])
        .find(option => Number(option.id) === Number(row?.variant_id))
    return variant ? variantLabel(variant) : '-'
}

const buildExtraInfo = (modal) => {
    const customerWarrantyValue = Number(modal.customer_warranty_duration_value_input || 0)
    const extraInfo = {
        note: String(modal.info_text_input || '').trim(),
        account: String(modal.account_input || '').trim(),
        password: String(modal.password_input || '').trim(),
        customer_warranty_duration_value: customerWarrantyValue > 0 ? customerWarrantyValue : '',
        customer_warranty_duration_unit: customerWarrantyValue > 0 ? modal.customer_warranty_duration_unit_input : '',
    }
    const cleaned = Object.fromEntries(Object.entries(extraInfo).filter(([, value]) => value !== ''))
    return Object.keys(cleaned).length ? cleaned : null
}

const hasExtraInfo = (row) => {
    const extraInfo = row?.extra_info || {}
    return Boolean(extraInfo.note)
}

const hasAnyImeiExtraInfo = computed(() =>
    (entryModal.value.item?.imeis || []).some(row => typeof row !== 'string' && hasExtraInfo(row))
)

const lookupImei = async (imei) => {
    const value = String(imei || '').trim()
    const requestId = ++imeiLookupRequest
    if (!value) {
        imeiLookup.value = null
        return null
    }
    imeiLookupLoading.value = true
    try {
        const response = await api.get('/api/imeis/lookup', { params: { imei: value } })
        if (requestId === imeiLookupRequest) imeiLookup.value = response.data
        return response.data
    } catch (error) {
        console.error('Lỗi tra cứu IMEI:', error)
        if (requestId === imeiLookupRequest) imeiLookup.value = null
        return null
    } finally {
        if (requestId === imeiLookupRequest) imeiLookupLoading.value = false
    }
}

watch(() => entryModal.value.imei_input, (value) => {
    clearTimeout(imeiLookupTimeout)
    const imei = String(value || '').trim()
    imeiLookupRequest++
    imeiLookup.value = null
    imeiLookupLoading.value = false
    entryError.value = ''

    if (entryModal.value.mode !== 'imei' || imei.length < 4) return

    // Đang sửa đúng dòng này mà không đổi IMEI: không tra cứu kho để khỏi báo "đang còn trong kho"
    if (editingEntryIndex.value !== null) {
        const original = entryModal.value.item?.imeis?.[editingEntryIndex.value]
        const originalImei = String((typeof original === 'string' ? original : original?.imei) || '').trim()
        if (originalImei && originalImei.toLowerCase() === imei.toLowerCase()) return
    }

    imeiLookupTimeout = setTimeout(() => {
        lookupImei(imei)
    }, 350)
})

/* VARIANT SEARCH */
const filteredVariants = computed(() => {
    const variants = entryModal.value.item?.available_variants || entryModal.value.item?.variants || []
    return filterByKeywords(variants, variantSearch.value, variantLabel)
})

/* SELECT VARIANT */
const selectEntryVariant = () => {
    const modal = entryModal.value
    const item = modal.item
    if (!item) return

    const variants = item.available_variants || item.variants || []
    let variant = variants.find(v => Number(v.id) === Number(modal.variant_input))

    if (!variant && variantSearch.value) {
        const searchNormalized = removeVietnameseTones(variantSearch.value)
        const keywords = searchNormalized.split(/\s+/).filter(Boolean)
        variant = variants.find(v => {
            const labelNormalized = removeVietnameseTones(variantLabel(v))
            return keywords.every(keyword => labelNormalized.includes(keyword))
        })
    }

    if (!variant) return

    modal.variant_input = variant.id
    const factor = item.has_unit_conversion ? Math.max(1, Number(item.conversion_factor || 1)) : 1
    const priceFactor = modal.price_unit_basis === 'conversion' ? factor : 1
    const rawCost = variant.cost_price ?? variant.import_price
    const rawSell = variant.sell_price ?? variant.retail_price ?? variant.price
    const existingRow = (item.rows || []).find(row => Number(row.variant_id) === Number(variant.id))
    const existingImeiRow = (item.imeis || []).find(row => Number(row?.variant_id) === Number(variant.id))
    const savedPrice = existingRow || existingImeiRow
    const cost = !(Number(rawCost) > 0)
        ? Number(item.cost_price || 0)
        : Number(rawCost) * priceFactor
    const sell = !(Number(rawSell) > 0)
        ? Number(item.sell_price || 0)
        : Number(rawSell) * priceFactor

    entryModal.value.cost_price_input = savedPrice?.cost_price != null
        ? Number(savedPrice.cost_price)
        : cost
    entryModal.value.sell_price_input = savedPrice?.sell_price != null
        ? Number(savedPrice.sell_price)
        : sell

    // BH khách: ưu tiên giá trị đã ghi ở phiếu nhập cho biến thể này (dòng/IMEI đã lưu);
    // chưa có thì tự điền từ BH khai báo ở sản phẩm (hoặc lần nhập gần nhất), kể cả khi biến thể đã có giá lưu sẵn.
    const savedWarrantyValue = Number(
        existingRow?.customer_warranty_value
        ?? existingImeiRow?.extra_info?.customer_warranty_duration_value
        ?? 0
    )
    if (savedWarrantyValue > 0) {
        entryModal.value.customer_warranty_duration_value_input = savedWarrantyValue
        entryModal.value.customer_warranty_duration_unit_input = existingRow?.customer_warranty_unit
            || existingImeiRow?.extra_info?.customer_warranty_duration_unit
            || 'months'
    } else {
        const defaultWarranty = variant.last_customer_warranty?.value > 0
            ? variant.last_customer_warranty
            : entryModal.value.item?.last_customer_warranty
        if (defaultWarranty?.value > 0) {
            entryModal.value.customer_warranty_duration_value_input = defaultWarranty.value
            entryModal.value.customer_warranty_duration_unit_input = defaultWarranty.unit || 'months'
        }
    }
}

const selectVariant = (variant) => {
    if (!variant) return
    entryModal.value.variant_input = variant.id
    variantSearch.value = variantLabel(variant)
    showVariantDropdown.value = false
    nextTick(() => { selectEntryVariant() })
}

const selectScannedVariant = () => {
    const code = String(variantSearch.value || '').trim().toLocaleLowerCase()
    if (!code) return

    const variants = entryModal.value.item?.available_variants || entryModal.value.item?.variants || []
    const match = variants.find(variant => [variant.barcode, variant.sku]
        .some(value => String(value || '').trim().toLocaleLowerCase() === code))

    if (match) selectVariant(match)
}

const appendScannedInfo = (code) => {
    const value = String(code || '').trim()
    if (!value) return
    const current = String(entryModal.value.info_text_input || '').trim()
    if (current.split(/\r?\n/).some(line => line.trim() === value)) return
    entryModal.value.info_text_input = current ? `${current}\n${value}` : value
}

watch(variantSearch, () => { if (entryModal.value.item) selectEntryVariant() })
watch(() => entryModal.value.variant_input, () => { if (entryModal.value.item) selectEntryVariant() })

/* OPEN / RESET MODAL */
const openEntryModal = (item) => {
    item.extra_info = item.extra_info && typeof item.extra_info === 'object' ? item.extra_info : {}
    let mode = 'normal'
    if (item.type === 'imei' || item.type === 'imei_variant') mode = 'imei'
    else if (item.type === 'variant') mode = 'variant'

    const variants = item.available_variants || item.variants || []
    const defaultVariant = mode === 'variant' && variants.length ? variants[0] : null
    const factor = item.has_unit_conversion ? Math.max(1, Number(item.conversion_factor || 1)) : 1
    const priceUnitBasis = item.price_unit_basis || (item.has_unit_conversion ? 'conversion' : 'base')
    item.price_unit_basis = priceUnitBasis
    const rawVariantCost = defaultVariant?.cost_price ?? defaultVariant?.import_price
    const rawVariantSell = defaultVariant?.sell_price ?? defaultVariant?.retail_price ?? defaultVariant?.price
    const defaultCost = defaultVariant
        ? (!(Number(rawVariantCost) > 0) ? Number(item.cost_price || 0) : Number(rawVariantCost) * (priceUnitBasis === 'conversion' ? factor : 1))
        : Number(item.cost_price ?? item.import_price ?? 0)
    const defaultSell = defaultVariant
        ? (!(Number(rawVariantSell) > 0) ? Number(item.sell_price || 0) : Number(rawVariantSell) * (priceUnitBasis === 'conversion' ? factor : 1))
        : Number(item.sell_price ?? item.price ?? 0)

    entryModal.value = {
        mode,
        item,
        imei_input: '',
        variant_input: defaultVariant?.id ?? null,
        info_text_input: item.extra_info.note || '',
        account_input: item.extra_info.account || '',
        password_input: item.extra_info.password || '',
        warranty_duration_value_input: item.supplier_warranty_value ?? null,
        warranty_duration_unit_input: item.supplier_warranty_unit || 'months',
        customer_warranty_duration_value_input: item.extra_info.customer_warranty_duration_value ?? null,
        customer_warranty_duration_unit_input: item.extra_info.customer_warranty_duration_unit || 'months',
        quantity_input: 1,
        cost_price_input: defaultCost,
        sell_price_input: defaultSell,
        promo_buy_input: null,
        promo_get_input: null,
        promo_type_input: 'gift',
        promo_discount_type_input: 'amount',
        promo_discount_value_input: null,
        price_unit_basis: priceUnitBasis,
    }

    variantSearch.value = ''
    showVariantDropdown.value = false
    editingEntryIndex.value = null
    if (defaultVariant) nextTick(selectEntryVariant)
}

const resetEntryModal = () => {
    entryModal.value = {
        mode: null,
        item: null,
        imei_input: '',
        variant_input: null,
        info_text_input: '',
        account_input: '',
        password_input: '',
        warranty_duration_value_input: null,
        warranty_duration_unit_input: 'months',
        customer_warranty_duration_value_input: null,
        customer_warranty_duration_unit_input: 'months',
        quantity_input: 1,
        cost_price_input: 0,
        sell_price_input: 0,
        promo_buy_input: null,
        promo_get_input: null,
        promo_type_input: 'gift',
        promo_discount_type_input: 'amount',
        promo_discount_value_input: null,
        price_unit_basis: 'base',
    }
    variantSearch.value = ''
    showVariantDropdown.value = false
    editingEntryIndex.value = null
}

const changePriceUnitBasis = (basis) => {
    const modal = entryModal.value
    const item = modal.item
    if (!item || modal.price_unit_basis === basis) return
    const factor = item.has_unit_conversion ? Math.max(1, Number(item.conversion_factor || 1)) : 1
    const multiplier = basis === 'base' ? 1 / factor : factor
    const scale = (record) => {
        if (!record || typeof record !== 'object') return
        record.cost_price = Number(record.cost_price || 0) * multiplier
        if (record.list_cost_price != null) record.list_cost_price = Number(record.list_cost_price || 0) * multiplier
        record.sell_price = Number(record.sell_price || 0) * multiplier
        if (record.promo_discount_type === 'amount' && record.promo_discount_value) record.promo_discount_value = Number(record.promo_discount_value) * multiplier
    }
    scale(item)
    ;(item.rows || []).forEach(scale)
    ;(item.imeis || []).forEach(scale)
    modal.cost_price_input = Number(modal.cost_price_input || 0) * multiplier
    modal.sell_price_input = Number(modal.sell_price_input || 0) * multiplier
    if (modal.promo_discount_type_input === 'amount' && modal.promo_discount_value_input) modal.promo_discount_value_input = Number(modal.promo_discount_value_input) * multiplier
    modal.price_unit_basis = basis
    item.price_unit_basis = basis
}

// Nút chuyển "Thùng | Lẻ": chỉ hiện với sản phẩm thường/biến thể có quy đổi đơn vị.
const canLoose = computed(() => {
    const item = entryModal.value?.item
    return Boolean(item && item.has_unit_conversion && Number(item.conversion_factor || 1) > 1
        && !item.manage_stock_by_serial && (item.type === 'simple' || item.type === 'variant'))
})
// Một ô số lượng duy nhất, nút trong ô đổi đơn vị: 'box' (mặc định: thùng/hộp) hoặc 'base' (đơn vị cơ sở).
// Dữ liệu vẫn lưu tách thành số thùng/hộp + số lẻ, nên tổng tiền và cách gửi lên máy chủ không đổi.
const unitFactor = computed(() => canLoose.value ? Number(entryModal.value.item.conversion_factor) : 1)
const boxUnitName = computed(() => entryModal.value.item?.unit_name || 'Thùng')
const baseUnitName = computed(() => entryModal.value.item?.base_unit_name || 'Cái')
const qtyUnit = computed(() => {
    if (!canLoose.value) return 'box'
    const modal = entryModal.value
    if (modal.mode !== 'normal') return modal.qty_unit || 'box'
    // Phiếu đang có số lẻ (vd 2 thùng + 5 cái) chỉ hiển thị đúng được theo đơn vị cơ sở.
    return Number(modal.item.loose_quantity || 0) > 0 ? 'base' : (modal.item.qty_unit || 'box')
})
const qtyUnitOptions = computed(() => [
    { value: 'box', label: boxUnitName.value, tone: 'blue' },
    { value: 'base', label: baseUnitName.value, tone: 'amber' },
])
const toWholeQty = (value) => Math.max(0, Math.round(Number(value) || 0))
const splitQty = (baseQty) => ({
    boxes: Math.floor(baseQty / unitFactor.value),
    loose: baseQty % unitFactor.value,
})

const quantityField = computed({
    get: () => {
        const modal = entryModal.value
        if (modal.mode !== 'normal') return modal.quantity_input
        const item = modal.item
        if (qtyUnit.value === 'box') return item?.quantity ?? ''
        const total = toWholeQty(item.quantity) * unitFactor.value + toWholeQty(item.loose_quantity)
        return total || ''
    },
    set: (raw) => {
        const modal = entryModal.value
        const value = raw === '' || raw == null ? '' : toWholeQty(raw)
        if (modal.mode !== 'normal') {
            modal.quantity_input = value
            return
        }
        const item = modal.item
        const { boxes, loose } = qtyUnit.value === 'base' ? splitQty(toWholeQty(value)) : { boxes: value, loose: 0 }
        item.qty_unit = qtyUnit.value
        item.quantity = boxes
        item.loose_quantity = loose
        item.is_loose = loose > 0
    },
})

const toggleQtyUnit = () => {
    const modal = entryModal.value
    const item = modal.item
    const factor = unitFactor.value
    const next = qtyUnit.value === 'box' ? 'base' : 'box'
    const current = toWholeQty(quantityField.value)

    if (next === 'box' && current % factor !== 0) {
        toast.error(`${current} ${baseUnitName.value} không chẵn ${boxUnitName.value} (1 ${boxUnitName.value} = ${factor} ${baseUnitName.value}).`, { id: 'qty-unit' })
        return
    }

    if (modal.mode === 'normal') {
        item.qty_unit = next
        // Về thùng/hộp (đã chẵn): gộp cả phần lẻ vào số thùng, nếu không ô vẫn hiển thị đơn vị cơ sở.
        if (next === 'box' && Number(item.loose_quantity || 0) > 0) {
            item.quantity = current / factor
            item.loose_quantity = 0
            item.is_loose = false
        }
        return
    }

    modal.qty_unit = next
    if (modal.quantity_input !== '') modal.quantity_input = next === 'base' ? current * factor : current / factor
}

// Số thùng/hộp đang gõ ở dòng biến thể (dùng cho VAT và khuyến mại).
const entryBoxQty = (modal) => qtyUnit.value === 'base'
    ? Math.floor(Number(modal.quantity_input || 0) / unitFactor.value)
    : Number(modal.quantity_input || 0)

const resetEntryInputs = (keepPrices = false, keepVariant = false) => {
    const modal = entryModal.value
    const item = modal.item
    if (!item) return

    const costPrice = modal.cost_price_input
    const sellPrice = modal.sell_price_input
    const variantId = keepVariant ? modal.variant_input : null
    const selectedVariant = keepVariant ? variantSearch.value : ''
    modal.imei_input = ''
    modal.quantity_input = 1
    modal.variant_input = variantId
    modal.info_text_input = ''
    modal.account_input = ''
    modal.password_input = ''
    modal.warranty_duration_value_input = item.supplier_warranty_value ?? null
    modal.warranty_duration_unit_input = item.supplier_warranty_unit || 'months'
    // Nhập liên tiếp nhiều IMEI (keepPrices): giữ BH vừa chọn thay vì quay về mặc định của dòng.
    if (!keepPrices) {
        modal.customer_warranty_duration_value_input = item.extra_info?.customer_warranty_duration_value ?? null
        modal.customer_warranty_duration_unit_input = item.extra_info?.customer_warranty_duration_unit || 'months'
    }
    editingEntryIndex.value = null
    imeiLookup.value = null
    variantSearch.value = selectedVariant
    showVariantDropdown.value = false

    // Nhập liên tiếp nhiều dòng (keepPrices): giữ luôn khuyến mại vừa chọn.
    if (!keepPrices) {
        modal.promo_buy_input = null
        modal.promo_get_input = null
        modal.promo_type_input = 'gift'
        modal.promo_discount_type_input = 'amount'
        modal.promo_discount_value_input = null
    }
    modal.cost_price_input = keepPrices ? costPrice : Number(item.cost_price ?? item.import_price ?? 0)
    modal.sell_price_input = keepPrices ? sellPrice : Number(item.sell_price ?? item.price ?? 0)
    entryError.value = ''

}

// copy = true: bấm vào dòng để sao chép (kể cả IMEI) vào form để thêm dòng mới, không sửa dòng cũ; copy = false: sửa chính dòng đó
const selectImeiEntry = (index, copy = false) => {
    const row = entryModal.value.item?.imeis?.[index]
    if (!row) return
    editingEntryIndex.value = copy ? null : index
    entryError.value = ''
    entryModal.value.imei_input = typeof row === 'string' ? row : (row.imei || '')
    entryModal.value.variant_input = typeof row === 'string' ? null : (row.variant_id || null)
    entryModal.value.info_text_input = row.extra_info?.note || ''
    entryModal.value.account_input = row.extra_info?.account || ''
    entryModal.value.password_input = row.extra_info?.password || ''
    entryModal.value.customer_warranty_duration_value_input = row.extra_info?.customer_warranty_duration_value || null
    entryModal.value.customer_warranty_duration_unit_input = row.extra_info?.customer_warranty_duration_unit || 'months'
    entryModal.value.warranty_duration_value_input = row.warranty_duration_value || null
    entryModal.value.warranty_duration_unit_input = row.warranty_duration_unit || 'months'
    imeiLookup.value = null
    const variant = (entryModal.value.item.available_variants || entryModal.value.item.variants || []).find((option) => Number(option.id) === Number(row.variant_id))
    variantSearch.value = variant ? variantLabel(variant) : ''
    entryModal.value.promo_type_input = row.promo_type || 'gift'
    entryModal.value.promo_buy_input = row.promo_buy || null
    entryModal.value.promo_get_input = row.promo_get || null
    entryModal.value.promo_discount_type_input = row.promo_discount_type || 'amount'
    entryModal.value.promo_discount_value_input = row.promo_discount_value || null
    if (moreInfoFilled.value) showMoreInfo.value = true
    nextTick(() => {
        entryModal.value.cost_price_input = Number(row.list_cost_price ?? row.cost_price ?? entryModal.value.item.cost_price ?? 0)
        entryModal.value.sell_price_input = Number(row.sell_price ?? entryModal.value.item.sell_price ?? 0)
        entryFormRef.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
        if (copy) {
            const imeiInput = document.getElementById('stock-import-imei-input')
            imeiInput?.focus()
            imeiInput?.select()
        }
    })
}

// Bảo hành của một dòng biến thể (nhà cung cấp / khách), lưu riêng từng dòng như IMEI
const variantRowWarranty = (modal) => {
    const supplierValue = props.customerImport ? 0 : Number(modal.warranty_duration_value_input || 0)
    const customerValue = Number(modal.customer_warranty_duration_value_input || 0)
    return {
        supplier_warranty_value: supplierValue > 0 ? supplierValue : null,
        supplier_warranty_unit: modal.warranty_duration_unit_input || 'months',
        customer_warranty_value: customerValue > 0 ? customerValue : null,
        customer_warranty_unit: modal.customer_warranty_duration_unit_input || 'months',
    }
}

const sameRowWarranty = (row, warranty) =>
    Number(row.supplier_warranty_value || 0) === Number(warranty.supplier_warranty_value || 0)
    && Number(row.customer_warranty_value || 0) === Number(warranty.customer_warranty_value || 0)
    && (!warranty.supplier_warranty_value || row.supplier_warranty_unit === warranty.supplier_warranty_unit)
    && (!warranty.customer_warranty_value || row.customer_warranty_unit === warranty.customer_warranty_unit)

const rowWarrantyLines = (row) => {
    const lines = []
    if (!props.customerImport && Number(row.supplier_warranty_value) > 0) lines.push(`NCC: ${formatWarranty(row.supplier_warranty_value, row.supplier_warranty_unit)}`)
    if (Number(row.customer_warranty_value) > 0) lines.push(`Khách: ${formatWarranty(row.customer_warranty_value, row.customer_warranty_unit)}`)
    return lines
}

// copy = true: bấm vào dòng để sao chép dữ liệu thành dòng mới; copy = false: sửa chính dòng đó
const selectVariantEntry = (index, copy = false) => {
    const row = entryModal.value.item?.rows?.[index]
    if (!row) return
    editingEntryIndex.value = copy ? null : index
    entryError.value = ''
    entryModal.value.variant_input = row.variant_id
    entryModal.value.quantity_input = Number(row.quantity || 1)
    entryModal.value.qty_unit = row.is_loose ? 'base' : 'box'
    entryModal.value.warranty_duration_value_input = row.supplier_warranty_value || null
    entryModal.value.warranty_duration_unit_input = row.supplier_warranty_unit || 'months'
    entryModal.value.customer_warranty_duration_value_input = row.customer_warranty_value || null
    entryModal.value.customer_warranty_duration_unit_input = row.customer_warranty_unit || 'months'
    variantSearch.value = variantLabel(row.variant || (entryModal.value.item.available_variants || []).find((option) => Number(option.id) === Number(row.variant_id)))
    showVariantDropdown.value = false
    entryModal.value.promo_type_input = row.promo_type || 'gift'
    entryModal.value.promo_buy_input = row.promo_buy || null
    entryModal.value.promo_get_input = row.promo_get || null
    entryModal.value.promo_discount_type_input = row.promo_discount_type || 'amount'
    entryModal.value.promo_discount_value_input = row.promo_discount_value || null
    nextTick(() => {
        entryModal.value.cost_price_input = Number(row.list_cost_price ?? row.cost_price ?? 0)
        entryModal.value.sell_price_input = Number(row.sell_price || 0)
        entryFormRef.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
    })
}

/* ADD / REMOVE ENTRY */
const addEntry = async () => {
    const modal = entryModal.value
    const item = modal.item
    if (!item) return false

    if (modal.mode === 'variant') {
        const editing = editingEntryIndex.value !== null
        // Nhập theo đơn vị cơ sở: phần tròn thùng/hộp vào dòng thùng, phần dư vào dòng lẻ.
        const { boxes: boxQtyInput, loose: looseQtyInput } = qtyUnit.value === 'base'
            ? splitQty(toWholeQty(modal.quantity_input))
            : { boxes: toWholeQty(modal.quantity_input), loose: 0 }
        if (!(boxQtyInput > 0) && !(looseQtyInput > 0)) return false
        const variants = item.available_variants || item.variants || []
        const variant = variants.find(v => Number(v.id) === Number(modal.variant_input))
        if (!variant) return false

        if (!item.rows) item.rows = []
        const promo = rowPromo(modal)
        const promoInfo = promoDescriptor(promo)
        const rowWarranty = variantRowWarranty(modal)

        if (editing) {
            const current = item.rows[editingEntryIndex.value]
            const buildRow = (quantity, isLoose) => {
                const priced = calcPromoCost(promo.list_cost_price, isLoose ? null : promoInfo, quantity)
                return {
                    ...current,
                    variant_id: variant.id,
                    variant,
                    quantity,
                    is_loose: isLoose,
                    ...promo,
                    cost_price: priced.unitCost,
                    gift_quantity: priced.giftQty,
                    sell_price: Number(modal.sell_price_input),
                    ...rowWarranty,
                }
            }
            const replacements = [
                ...(boxQtyInput > 0 ? [buildRow(boxQtyInput, false)] : []),
                ...(looseQtyInput > 0 ? [buildRow(looseQtyInput, true)] : []),
            ]
            item.rows.splice(editingEntryIndex.value, 1, ...replacements)
            resetEntryInputs()
            return true
        }

        // Không gộp hai lô cùng biến thể nếu giá nhập/giá bán/khuyến mại khác nhau.
        // Mỗi giá là một lô tồn riêng để xuất FIFO và tính lãi chính xác.
        // Giảm theo số tiền là giảm cho cả dòng nên không gộp với dòng khác.
        const upsertRow = (qty, isLoose) => {
            // Dòng lẻ không áp khuyến mại tặng/giảm (khuyến mại tính theo thùng/hộp).
            const info = isLoose ? null : promoInfo
            const priced = calcPromoCost(promo.list_cost_price, info, qty)
            const mergeable = !(info?.type === 'discount' && info.dtype === 'amount')
            const exist = mergeable ? item.rows.find(row =>
                Number(row.variant_id) === Number(variant.id)
                && Boolean(row.is_loose) === isLoose
                && Number(row.list_cost_price ?? row.cost_price) === promo.list_cost_price
                && (row.promo_type || null) === promo.promo_type
                && Number(row.promo_buy || 0) === Number(promo.promo_buy || 0)
                && (row.promo_get || 0) === (promo.promo_get || 0)
                && (row.promo_discount_type || null) === promo.promo_discount_type
                && Number(row.promo_discount_value || 0) === Number(promo.promo_discount_value || 0)
                && Number(row.sell_price) === Number(modal.sell_price_input)
                && sameRowWarranty(row, rowWarranty)
            ) : null

            if (exist) {
                exist.quantity += qty
                const merged = calcPromoCost(promo.list_cost_price, info, exist.quantity)
                exist.cost_price = merged.unitCost
                exist.gift_quantity = merged.giftQty
                exist.sell_price = Number(modal.sell_price_input)
            } else {
                item.rows.push({
                    variant_id: variant.id,
                    variant,
                    quantity: qty,
                    is_loose: isLoose,
                    ...promo,
                    cost_price: priced.unitCost,
                    gift_quantity: priced.giftQty,
                    sell_price: Number(modal.sell_price_input),
                    ...rowWarranty,
                })
            }
        }
        if (boxQtyInput > 0) upsertRow(boxQtyInput, false)
        if (looseQtyInput > 0) upsertRow(looseQtyInput, true)
        resetEntryInputs()
        return true
    }

    if (modal.mode === 'imei') {
        const imei = String(modal.imei_input || '').trim()
        if (!imei) {
            entryError.value = 'Vui lòng nhập IMEI / Serial.'
            return false
        }
        if (item.type === 'imei_variant' && !modal.variant_input) {
            entryError.value = 'Vui lòng chọn biến thể cho IMEI này.'
            return false
        }
        if (!item.imeis) item.imeis = []
        const duplicate = item.imeis.some((row, index) => {
            const value = typeof row === 'string' ? row : row.imei
            return index !== editingEntryIndex.value && String(value).toLowerCase() === imei.toLowerCase()
        })
        if (duplicate) {
            entryError.value = 'IMEI / Serial đã có trong danh sách nhập.'
            return false
        }

        entryError.value = ''
        imeiLookupLoading.value = true
        try {
            const original = editingEntryIndex.value !== null ? item.imeis[editingEntryIndex.value] : null
            const originalImei = original ? String(typeof original === 'string' ? original : original.imei || '') : ''
            const unchanged = originalImei !== '' && originalImei.toLowerCase() === imei.toLowerCase()
            const lookup = unchanged ? null : await lookupImei(imei)
            if (lookup && !lookup.can_import) {
                entryError.value = lookup.message || `IMEI ${imei} không thể nhập.`
                return false
            }
        } finally {
            imeiLookupLoading.value = false
            imeiLookup.value = null
        }

        const variant = (item.available_variants || item.variants || []).find(option => Number(option.id) === Number(modal.variant_input))
        const promo = rowPromo(modal)
        const nextRow = {
            imei,
            ...promo,
            cost_price: promo.list_cost_price,
            sell_price: Number(modal.sell_price_input),
            variant_id: item.type === 'imei_variant' ? modal.variant_input : null,
            variant: item.type === 'imei_variant' ? variant : null,
            extra_info: buildExtraInfo(modal),
            warranty_duration_value: props.customerImport ? null : (modal.warranty_duration_value_input || null),
            warranty_duration_unit: props.customerImport ? null : (modal.warranty_duration_unit_input || 'months'),
        }
        if (editingEntryIndex.value !== null) {
            item.imeis[editingEntryIndex.value] = nextRow
        } else {
            item.imeis.push(nextRow)
        }
        recalcImeiPromo(item)
        resetEntryInputs(true, item.type === 'imei_variant')
        nextTick(() => document.getElementById('stock-import-imei-input')?.focus())
        return true
    }
}

// Thông tin khuyến mại lưu cùng dòng: list_cost_price là giá nhập gốc, cost_price là giá đã chia theo khuyến mại.
const rowPromo = (modal) => {
    const promo = promoDescriptor({
        promo_type: modal.promo_type_input,
        promo_buy: modal.promo_buy_input,
        promo_get: modal.promo_get_input,
        promo_discount_type: modal.promo_discount_type_input,
        promo_discount_value: modal.promo_discount_value_input,
    })
    return {
        list_cost_price: Number(modal.cost_price_input || 0),
        promo_type: promo?.type || null,
        promo_buy: promo?.type === 'gift' ? promo.buy : null,
        promo_get: promo?.type === 'gift' ? promo.get : null,
        promo_discount_type: promo?.type === 'discount' ? promo.dtype : null,
        promo_discount_value: promo?.type === 'discount' ? promo.value : null,
    }
}

const updateRowMoney = (row, key, event) => {
    row[key] = parseMoneyInput(event.target.value)
    // Sửa trực tiếp giá nhập trong bảng = giá cuối cùng, bỏ khuyến mại đã gắn với dòng.
    if (key === 'cost_price') {
        row.list_cost_price = row[key]
        row.promo_type = null
        row.promo_buy = null
        row.promo_get = null
        row.promo_discount_type = null
        row.promo_discount_value = null
        row.gift_quantity = 0
    }
}

// Bấm Thêm: ghi thẳng vào danh sách bên ngoài. IMEI/biến thể giữ modal mở để nhập tiếp (đóng bằng nút X);
// sản phẩm thường thì lưu rồi đóng.
const handleAdd = async () => {
    const modal = entryModal.value
    const wasEditing = editingEntryIndex.value !== null
    const imei = String(modal.imei_input || '').trim()
    const variantName = variantSearch.value

    if (modal.mode === 'normal') {
        if (await complete()) toast.success('Đã thêm sản phẩm vào danh sách', { duration: 2000 })
        return
    }

    if (!(await addEntry())) return
    if (wasEditing) toast.success('Đã cập nhật', { id: 'entry-updated', duration: 2000 })
    else if (modal.mode === 'imei') toast.success(`Đã thêm IMEI ${imei}`, { id: `imei-added-${imei}`, duration: 2000 })
    else toast.success(`Đã thêm biến thể ${variantName}`.trim(), { id: 'variant-added', duration: 2000 })
}

const complete = async () => {
    if (entryModal.value.mode === 'imei') {
        if (entryModal.value.imei_input.trim()) {
            const added = await addEntry()
            if (!added) return false
        }
        if (!props.item.imeis?.length) {
            entryError.value = 'Vui lòng thêm ít nhất một IMEI / Serial trước khi hoàn tất.'
            return false
        }
    }

    if (entryModal.value.mode === 'variant' && !props.item.rows?.length) {
        entryError.value = 'Vui lòng thêm ít nhất một biến thể trước khi hoàn tất.'
        return false
    }

    if (['normal', 'variant'].includes(entryModal.value.mode)) {
        props.item.supplier_warranty_value = props.customerImport ? null : (entryModal.value.warranty_duration_value_input || null)
        props.item.supplier_warranty_unit = props.customerImport ? null : (entryModal.value.warranty_duration_unit_input || 'months')
        props.item.extra_info = buildExtraInfo(entryModal.value)
    }
    emit('completed', props.item)
    emit('close')
    return true
}

const removeImei = (item, index) => {
    item.imeis.splice(index, 1)
    recalcImeiPromo(item)
    if (editingEntryIndex.value === index) resetEntryInputs()
    else if (editingEntryIndex.value > index) editingEntryIndex.value -= 1
}
const removeVariantRow = (item, index) => {
    item.rows.splice(index, 1)
    if (editingEntryIndex.value === index) resetEntryInputs()
    else if (editingEntryIndex.value > index) editingEntryIndex.value -= 1
}

const sellPriceLabel = (item) => {
    const unit = entryModal.value.price_unit_basis === 'base'
        ? (item?.base_unit_name || 'đơn vị cơ sở')
        : (item?.unit || 'đơn vị nhập')
    return `Giá bán / ${unit}`
}

const priceBasisLabel = (basis, item) => basis === 'base'
    ? (item?.base_unit_name || 'đơn vị cơ sở')
    : (item?.unit || 'đơn vị nhập')
const costPriceLabel = (item) => `Giá nhập / ${priceBasisLabel(entryModal.value.price_unit_basis, item)}`

const handleClickOutside = (event) => {
    if (dropdownVariantRef.value && dropdownVariantRef.value.contains(event.target)) return
    showVariantDropdown.value = false
}

const close = () => { resetEntryModal(); emit('close') }

onMounted(() => {
    document.addEventListener('click', handleClickOutside)
    openEntryModal(props.item)
})

onBeforeUnmount(() => {
    document.removeEventListener('click', handleClickOutside)
    clearTimeout(imeiLookupTimeout)
    imeiLookupRequest++
})
</script>

<template>
    <BaseModal
        :title="
            entryModal.mode === 'variant'
                ? `Cấu hình biến thể - ${entryModal.item?.name || ''}`
                : entryModal.mode === 'imei'
                    ? `Cấu hình IMEI - ${entryModal.item?.name || ''}`
                    : `Cấu hình sản phẩm - ${entryModal.item?.name || ''}`
        "
        size="xl"
        body-class="p-3 sm:p-4"
        @close="close"
    >
        <div class="flex flex-col gap-3">
            <!-- Đặt kết quả IMEI lên đầu để người nhập thấy ngay trạng thái trước khi khai báo dòng hàng. -->
            <div
                v-if="entryModal.mode === 'imei' && imeiLookup?.can_import === false"
                class="rounded-xl border p-3 text-xs"
                :class="imeiLookup?.can_import === false ? 'border-rose-200 bg-rose-50 text-rose-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800'"
            >
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="font-bold text-sm">{{ imeiLookup.message }}</div>
                        <div v-if="imeiLookup?.imei" class="mt-1">
                            Sản phẩm hiện lưu: <span class="font-semibold">{{ imeiLookup.imei.product?.name || '-' }}</span>
                            <span v-if="imeiLookup.imei.status" class="ml-2">Trạng thái: {{ imeiLookup.imei.status === 'in_stock' ? 'Còn trong kho' : 'Đã bán/rời kho' }}</span>
                        </div>
                    </div>
                    <div v-if="imeiLookup?.summary" class="shrink-0 text-right font-semibold">
                        <div>{{ imeiLookup.summary.import_count }} lần nhập | {{ imeiLookup.summary.sale_count }} lần bán</div>
                    </div>
                </div>
            </div>
            <div v-if="entryError" class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                {{ entryError }}
            </div>

            <!-- KHU VỰC 1: KHUNG DỰT FORM NHẬP TẬP TRUNG (CONTROL PANEL) -->
            <div ref="entryFormRef" class="order-1">
                <div v-if="entryModal.item?.has_unit_conversion && Number(entryModal.item.conversion_factor || 1) > 1" class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs">
                    <span class="font-semibold text-slate-700">Nhập giá theo:</span>
                    <label v-for="basis in ['base', 'conversion']" :key="basis" class="inline-flex cursor-pointer items-center gap-1.5">
                        <input type="radio" name="stock-import-price-basis" :checked="entryModal.price_unit_basis === basis" :value="basis" class="text-emerald-600 focus:ring-emerald-500" @change="changePriceUnitBasis(basis)" />
                        {{ priceBasisLabel(basis, entryModal.item) }}
                    </label>
                </div>
                <div
                    class="flex flex-wrap items-end gap-2.5 [&>*]:min-w-0 [&>*]:flex-[1_1_145px]"
                >

                    <!-- INPUT: SỐ LƯỢNG — sản phẩm có quy đổi: nút trong ô đổi giữa thùng/hộp và đơn vị cơ sở -->
                    <div v-if="entryModal.mode === 'normal'" class="min-w-0">
                        <UnitInput
                            v-if="canLoose"
                            v-model="quantityField"
                            :unit="qtyUnit"
                            :unit-options="qtyUnitOptions"
                            toggle
                            wide-toggle
                            type="number"
                            min="0"
                            label="Số lượng nhập"
                            :unit-title="`Đổi đơn vị: 1 ${boxUnitName} = ${unitFactor} ${baseUnitName}`"
                            @toggle="toggleQtyUnit"
                        />
                        <FloatingInput
                            v-else
                            v-model.number="entryModal.item.quantity"
                            type="number"
                            min="1"
                            label="Số lượng nhập"
                        />
                        <p v-if="canLoose && entryModal.item.loose_quantity > 0" class="mt-0.5 text-[11px] text-slate-500">= {{ entryModal.item.quantity }} {{ boxUnitName }} + {{ entryModal.item.loose_quantity }} {{ baseUnitName }} lẻ</p>
                    </div>

                    <!-- IMEI / SERIAL -->
                    <div v-if="entryModal.mode === 'imei'" class="min-w-0" :class="entryModal.item?.type === 'imei_variant' ? 'md:!basis-[calc(33.333%-0.5rem)]' : ''">
                        <div class="relative">
                            <input
                                id="stock-import-imei-input"
                                v-model="entryModal.imei_input"
                                type="text"
                                autocomplete="off"
                                placeholder=" "
                                class="peer w-full rounded-lg border border-gray-300 px-2 pb-2 pt-2.5 pr-12 text-sm transition-all focus:border-blue-500 focus:outline-none focus:ring-0"
                                @keydown.enter.prevent="handleAdd"
                            />
                            <label
                                for="stock-import-imei-input"
                                class="pointer-events-none absolute -top-2 left-3 bg-white px-1 text-xs text-gray-500 transition-all peer-focus:text-blue-600"
                            >IMEI / Serial</label>
                            <BarcodeCameraButton
                                ref="imeiScannerRef"
                                multi-toggle
                                class="absolute right-1 top-1/2 z-10 -translate-y-1/2"
                                @scanned="handleImeiScanned"
                            />
                        </div>
                    </div>

                    <!-- INPUT: BIẾN THỂ -->
                    <div v-if="entryModal.mode === 'variant' || entryModal.item?.type === 'imei_variant'" class="min-w-0" :class="entryModal.item?.type === 'imei_variant' ? 'md:!basis-[calc(33.333%-0.5rem)]' : ''">
                        <div ref="dropdownVariantRef" class="relative w-full">
                            <FloatingInput
                                v-model="variantSearch"
                                type="text"
                                label="Biến thể"
                                @focus="showVariantDropdown = true; $event.target.select()"
                                @keydown.enter.prevent="selectScannedVariant"
                            />
                            <div
                                v-if="showVariantDropdown"
                                class="absolute left-0 right-0 top-full z-50 mt-0.5 max-h-48 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1 shadow-xl"
                            >
                                <div
                                    v-for="variant in filteredVariants"
                                    :key="variant.id"
                                    class="cursor-pointer rounded-lg px-3 py-2 text-xs font-medium text-slate-700 transition-colors hover:bg-blue-50 hover:text-blue-600"
                                    @click="selectVariant(variant)"
                                >
                                    <span v-html="highlightText(variantLabel(variant), variantSearch)" />
                                </div>
                                <div v-if="!filteredVariants.length" class="px-3 py-2 text-center text-xs text-slate-400">
                                    Không tìm thấy
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- SỐ LƯỢNG BIẾN THỂ -->
                    <div v-if="entryModal.mode === 'variant'" class="min-w-0">
                        <UnitInput
                            v-if="canLoose"
                            v-model="quantityField"
                            :unit="qtyUnit"
                            :unit-options="qtyUnitOptions"
                            toggle
                            wide-toggle
                            type="number"
                            min="0"
                            label="Số lượng nhập"
                            :unit-title="`Đổi đơn vị: 1 ${boxUnitName} = ${unitFactor} ${baseUnitName}`"
                            @toggle="toggleQtyUnit"
                        />
                        <FloatingInput
                            v-else
                            v-model.number="entryModal.quantity_input"
                            type="number"
                            min="1"
                            label="Số lượng"
                        />
                    </div>

                    <!-- GIÁ NHẬP -->
                    <div class="min-w-0" :class="entryModal.item?.type === 'imei_variant' ? 'md:!basis-[calc(16.666%-0.5rem)]' : ''">
                        <FloatingInput
                            v-if="entryModal.mode !== 'normal'"
                            :model-value="formatPrice(entryModal.cost_price_input)"
                            type="text"
                            inputmode="numeric"
                            :label="costPriceLabel(entryModal.item)"
                            @focus="$event.target.select()"
                            @update:model-value="entryModal.cost_price_input = parseMoneyInput($event)"
                        />
                        <FloatingInput
                            v-else
                            :model-value="formatPrice(normalCostList)"
                            type="text"
                            inputmode="numeric"
                            :label="costPriceLabel(entryModal.item)"
                            @update:model-value="normalCostList = parseMoneyInput($event)"
                        />
                    </div>

                    <!-- GIÁ BÁN -->
                    <div class="min-w-0" :class="entryModal.item?.type === 'imei_variant' ? 'md:!basis-[calc(16.666%-0.5rem)]' : ''">
                        <FloatingInput
                            v-if="entryModal.mode !== 'normal'"
                            :model-value="formatPrice(entryModal.sell_price_input)"
                            type="text"
                            inputmode="numeric"
                            :label="sellPriceLabel(entryModal.item)"
                            @focus="$event.target.select()"
                            @update:model-value="entryModal.sell_price_input = parseMoneyInput($event)"
                        />
                        <FloatingInput
                            v-else
                            :model-value="formatPrice(entryModal.item.sell_price)"
                            type="text"
                            inputmode="numeric"
                            :label="sellPriceLabel(entryModal.item)"
                            @update:model-value="entryModal.item.sell_price = parseMoneyInput($event)"
                        />
                    </div>

                    <!-- BẢO HÀNH: hai ô luôn cùng một hàng -->
                    <div class="grid min-w-0 gap-2.5 !basis-[300px]" :class="[props.customerImport ? 'grid-cols-1' : 'grid-cols-2', entryModal.item?.type === 'imei_variant' ? 'md:!basis-[calc(66.666%-0.5rem)]' : '']">
                        <UnitInput v-if="!props.customerImport" stacked-label
                            v-model="entryModal.warranty_duration_value_input"
                            v-model:unit="entryModal.warranty_duration_unit_input"
                            :unit-options="warrantyUnitOptions"
                            type="number" min="0"
                            label="BH nhà cung cấp" unit-label="Đơn vị bảo hành nhà cung cấp"
                        />

                        <UnitInput stacked-label
                            v-model="entryModal.customer_warranty_duration_value_input"
                            v-model:unit="entryModal.customer_warranty_duration_unit_input"
                            :unit-options="warrantyUnitOptions"
                            type="number" min="0"
                            label="BH khách hàng" unit-label="Đơn vị bảo hành khách hàng"
                        />
                    </div>

                <div v-if="entryModal.item" class="contents">
                    <label class="inline-flex min-h-9 w-fit min-w-0 cursor-pointer items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 text-xs font-semibold text-amber-800">
                        <input v-model="entryModal.item.is_used" type="checkbox" class="h-4 w-4 rounded border-amber-300 text-amber-600 focus:ring-amber-500" @change="entryModal.item.is_used && (entryModal.item.has_vat = false)" />
                        Sản phẩm cũ
                    </label>
                    <label class="inline-flex min-h-9 w-fit min-w-0 items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 text-xs font-semibold text-emerald-800" :class="entryModal.item.is_used ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'" :title="entryModal.item.is_used ? 'Sản phẩm cũ không áp dụng VAT' : ''">
                        <input v-model="entryModal.item.has_vat" :disabled="entryModal.item.is_used" type="checkbox" class="h-4 w-4 rounded border-emerald-300 text-emerald-600 focus:ring-emerald-500" />
                        VAT
                    </label>
                </div>

                    <!-- THÔNG TIN THÊM -->
                    <div v-if="entryModal.item" class="min-w-0 !flex-[0_0_auto]">
                        <button
                            type="button"
                            class="inline-flex h-9 items-center gap-1.5 text-sm font-medium text-slate-600 hover:text-blue-600"
                            :class="showMoreInfo ? 'text-blue-600' : ''"
                            :aria-expanded="showMoreInfo"
                            @click="showMoreInfo = !showMoreInfo"
                        >
                            Thông tin thêm
                            <span v-if="moreInfoFilled" class="h-2 w-2 shrink-0 rounded-full bg-blue-500" aria-hidden="true"></span>
                            <ChevronDown class="h-4 w-4 shrink-0 transition-transform" :class="showMoreInfo ? 'rotate-180' : ''" />
                        </button>
                    </div>

                    <div v-if="entryModal.item && showMoreInfo" class="min-w-0 space-y-2.5 !basis-full">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center gap-1 text-xs font-semibold text-slate-500"><Gift class="h-3.5 w-3.5" />Khuyến mại</span>
                            <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs font-semibold">
                                <button type="button" class="rounded-md px-3 py-1 transition" :class="promoType === 'gift' ? 'bg-white text-blue-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="setPromoField('type', 'gift')">Tặng hàng</button>
                                <button type="button" class="rounded-md px-3 py-1 transition" :class="promoType === 'discount' ? 'bg-white text-blue-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="setPromoField('type', 'discount')">Giảm tiền</button>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-2.5" :class="showInfoField ? 'sm:grid-cols-4' : 'sm:max-w-sm'">
                            <template v-if="promoType === 'gift'">
                                <FloatingInput :model-value="promoField('buy')" type="number" min="0" label="Mua" @update:model-value="setPromoNumber('buy', $event)" />
                                <FloatingInput :model-value="promoField('get')" type="number" min="0" label="Tặng" @update:model-value="setPromoNumber('get', $event)" />
                            </template>
                            <div v-else class="relative col-span-2 min-w-0">
                                <FloatingInput
                                    :model-value="promoDiscountDisplay"
                                    type="text"
                                    inputmode="numeric"
                                    input-class="pr-12"
                                    :label="promoDiscountType === 'percent' ? 'Giảm (%)' : (entryModal.mode === 'imei' ? 'Số tiền giảm / IMEI' : 'Số tiền giảm (cả dòng)')"
                                    @update:model-value="setPromoDiscountValue($event)"
                                />
                                <button
                                    type="button"
                                    class="absolute right-1 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-md text-sm font-extrabold text-white shadow-sm"
                                    :class="promoDiscountType === 'percent' ? 'bg-amber-500 hover:bg-amber-600' : 'bg-blue-600 hover:bg-blue-700'"
                                    title="Đổi giữa số tiền và %"
                                    @click="togglePromoDiscountType"
                                >{{ promoDiscountType === 'percent' ? '%' : $currency() }}</button>
                            </div>
                            <div v-if="showInfoField" class="relative col-span-2 min-w-0">
                                <FloatingInput
                                    v-model="entryModal.info_text_input"
                                    label="QR, ghi chú"
                                    :floating-label="false"
                                    placeholder-text="QR, service code, ghi chú..."
                                    placeholder-class="right-11 overflow-hidden text-ellipsis whitespace-nowrap"
                                    input-class="pr-12 !pt-2"
                                />
                                <BarcodeCameraButton
                                    class="absolute right-1 top-1/2 z-10 -translate-y-1/2"
                                    @scanned="appendScannedInfo"
                                />
                            </div>
                        </div>
                    </div>

                <div v-if="entryModal.item" class="contents">
                    <div v-if="promoPreview" class="max-w-full rounded-lg border border-violet-200 bg-violet-50 px-3 py-2 text-xs text-violet-700">
                        <template v-if="promoPreview.type === 'discount'">
                            <span class="font-bold text-violet-800">Giá nhập sau giảm: {{ formatPrice(promoPreview.cost) }} {{ $currency() }}</span>
                            <span class="ml-1">(giảm {{ promoPreview.dtype === 'percent' ? `${promoPreview.value}%` : `${formatPrice(promoPreview.value)} ${$currency()}` }}{{ promoPreview.dtype === 'amount' ? (promoPreview.perImei ? ' / IMEI' : ' cho cả dòng') : '' }})</span>
                        </template>
                        <template v-else-if="promoPreview.mode === 'imei'">
                            <span v-if="promoPreview.isGift" class="font-bold text-violet-800">IMEI này là hàng tặng: giá nhập 0 {{ $currency() }}, vẫn nhập kho</span>
                            <template v-else>
                                <span class="font-bold text-violet-800">IMEI này tính tiền: {{ formatPrice(promoPreview.cost) }} {{ $currency() }}</span>
                                <span class="ml-1">(còn {{ promoPreview.paidLeft }} IMEI tính tiền kể cả IMEI này, sau đó {{ promoPreview.get }} IMEI tặng giá 0 {{ $currency() }})</span>
                            </template>
                        </template>
                        <template v-else-if="promoPreview.gifts > 0">
                            <span class="font-bold text-violet-800">{{ promoPreview.paid }} sp tính tiền × {{ formatPrice(promoPreview.cost) }} + {{ promoPreview.gifts }} sp tặng giá 0 {{ $currency() }}</span>
                            <span class="ml-1">(mua {{ promoPreview.buy }} tặng {{ promoPreview.get }}; số lượng đã gồm hàng tặng, hàng tặng vẫn nhập kho)</span>
                        </template>
                        <template v-else>
                            <span class="font-bold text-violet-800">Mua {{ promoPreview.buy }} tặng {{ promoPreview.get }}</span>
                            <span class="ml-1">(cần từ {{ promoPreview.buy + promoPreview.get }} sp mới được tặng, hiện {{ promoPreview.qty }} sp)</span>
                        </template>
                    </div>
                    <div v-if="entryModal.item.has_vat" class="max-w-full rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs">
                        <span class="font-bold text-amber-800">Thuế dự kiến: {{ formatPrice(vatEstimate) }} {{ $currency() }}</span>
                        <span class="ml-1 text-amber-700">(giá bán chưa bao gồm thuế)</span>
                    </div>
                </div>
                </div>

                <div v-if="entryModal.item" class="mt-3 flex items-center justify-center gap-2">
                    <button
                        type="button"
                        class="inline-flex h-10 min-w-0 flex-1 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold text-white shadow-sm transition disabled:cursor-not-allowed disabled:opacity-50 sm:flex-none sm:min-w-[220px] sm:px-6"
                        :class="editingEntryIndex !== null ? 'bg-blue-600 hover:bg-blue-700' : 'bg-emerald-600 hover:bg-emerald-700'"
                        :disabled="imeiLookupLoading"
                        @click="handleAdd"
                    >
                        <Check v-if="editingEntryIndex !== null" class="h-4 w-4 shrink-0" />
                        <Plus v-else class="h-4 w-4 shrink-0" />
                        {{ editingEntryIndex !== null ? 'Cập nhật' : 'Thêm' }}
                    </button>
                    <button
                        v-if="editingEntryIndex !== null"
                        type="button"
                        class="inline-flex h-10 shrink-0 items-center justify-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 sm:min-w-[120px] sm:px-4"
                        @click="resetEntryInputs"
                    >
                        <X class="h-4 w-4" />
                        Hủy sửa
                    </button>
                </div>
            </div>

            <!-- KHU VỰC 2: DANH SÁCH BẢNG HIỂN THỊ (LIST ZONE) -->

            <!-- BẢNG IMEI -->
            <div v-if="entryModal.mode === 'imei'" class="order-2 rounded-xl border border-slate-200 bg-slate-50 p-2.5 sm:p-3">
                <div v-if="entryModal.item?.imeis?.length" class="mb-2 flex items-center justify-between gap-2 border-b border-slate-200 pb-2">
                    <div class="flex items-center gap-2">
                        <h3 class="text-xs font-bold text-slate-800">IMEI đã thêm</h3>
                        <span class="rounded-full bg-blue-100 px-2 py-0.5 text-[10px] font-bold text-blue-700">{{ entryModal.item.imeis.length }}</span>
                    </div>
                    <span class="text-[10px] text-slate-500">Bấm dòng để sao chép, bấm ✎ để sửa</span>
                </div>
                <div v-if="entryModal.item?.imeis?.length" class="max-h-72 space-y-1.5 overflow-y-auto">
                    <button
                        v-for="(row, index) in entryModal.item.imeis"
                        :key="`mobile-imei-${index}`"
                        type="button"
                        class="w-full rounded-lg border px-3 py-2 text-left transition"
                        :class="editingEntryIndex === index ? 'border-blue-400 bg-blue-50 ring-1 ring-blue-200' : 'border-slate-200 bg-white hover:border-blue-300'"
                        @click="selectImeiEntry(index, true)"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-0.5">
                                <span class="inline-flex items-center gap-1.5">
                                    <Smartphone class="h-4 w-4 shrink-0 text-blue-500" />
                                    <span class="break-all font-mono text-sm font-bold text-slate-900">{{ typeof row === 'string' ? row : row.imei }}</span>
                                </span>
                                <span v-if="entryModal.item?.type === 'imei_variant'" class="inline-flex items-center gap-1 break-words text-xs font-medium text-slate-600">
                                    <Layers class="h-3.5 w-3.5 shrink-0 text-violet-500" />
                                    {{ imeiVariantLabel(row) }}
                                </span>
                                <span v-if="promoBadge(row)" class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700" :title="promoBadge(row).title">
                                    <Gift class="h-3 w-3" />{{ promoBadge(row).text }}
                                </span>
                                <span v-if="typeof row !== 'string' && row.extra_info?.note" class="inline-flex items-center text-slate-500" :title="row.extra_info.note">
                                    <FileText class="h-3.5 w-3.5" />
                                </span>
                            </div>
                            <div class="flex shrink-0 items-center">
                                <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-blue-50 hover:text-blue-600" aria-label="Sửa IMEI" @click.stop="selectImeiEntry(index)">
                                    <SquarePen class="h-4 w-4" />
                                </button>
                                <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label="Xóa IMEI" @click.stop="removeImei(entryModal.item, index)">
                                    <Trash2 class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                        <div class="mt-1 flex items-center gap-1 text-[11px] text-slate-500">
                            <ShieldCheck class="h-3.5 w-3.5 shrink-0 text-emerald-500" />
                            <span>Bảo hành:
                            <template v-if="!props.customerImport">NCC: <strong class="text-slate-700">{{ typeof row !== 'string' && row.warranty_duration_value ? formatWarranty(row.warranty_duration_value, row.warranty_duration_unit) : '-' }}</strong> | </template>Khách: <strong class="text-blue-700">{{ typeof row !== 'string' && row.extra_info?.customer_warranty_duration_value ? formatWarranty(row.extra_info.customer_warranty_duration_value, row.extra_info.customer_warranty_duration_unit) : '-' }}</strong></span>
                        </div>
                    </button>
                </div>

                <!-- EMPTY STATE IMEI -->
                <div v-else class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-slate-200 bg-slate-50/50 py-8 text-center">
                    <div class="mb-2 flex h-10 w-10 items-center justify-center rounded-full bg-blue-50 text-blue-600">
                        <QrCode class="h-5 w-5" />
                    </div>
                    <p class="text-xs font-bold text-slate-700">Chưa có mã IMEI / Serial nào</p>
                    <p class="mt-3 text-[11px] text-slate-400">Nhập IMEI/Serial hoặc bấm biểu tượng camera ở ô bên dưới.</p>
                </div>
            </div>

            <!-- BẢNG BIẾN THỂ -->
            <div v-if="entryModal.mode === 'variant'" class="order-2 rounded-xl border border-slate-200 bg-slate-50 p-2.5 sm:p-3">
                <div v-if="entryModal.item?.rows?.length" class="mb-2 flex items-center justify-between gap-2 border-b border-slate-200 pb-2">
                    <div class="flex items-center gap-2">
                        <h3 class="text-xs font-bold text-slate-800">Biến thể đã thêm</h3>
                        <span class="rounded-full bg-blue-100 px-2 py-0.5 text-[10px] font-bold text-blue-700">{{ entryModal.item.rows.length }}</span>
                    </div>
                    <span class="text-[10px] text-slate-500">Bấm dòng để sao chép, bấm ✎ để sửa</span>
                </div>
                <div v-if="entryModal.item?.rows?.length" class="max-h-72 space-y-1.5 overflow-y-auto">
                    <button
                        v-for="(row, index) in entryModal.item.rows"
                        :key="`mobile-variant-${index}-${row.variant_id}`"
                        type="button"
                        class="w-full rounded-lg border px-3 py-2 text-left transition"
                        :class="editingEntryIndex === index ? 'border-blue-400 bg-blue-50 ring-1 ring-blue-200' : 'border-slate-200 bg-white hover:border-blue-300'"
                        @click="selectVariantEntry(index, true)"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-0.5">
                                <span class="inline-flex items-center gap-1.5">
                                    <Layers class="h-4 w-4 shrink-0 text-violet-500" />
                                    <span class="break-words text-sm font-bold text-slate-900">{{ variantLabel(row.variant) }}</span>
                                </span>
                                <span class="text-xs font-medium text-slate-600">SL: {{ row.quantity }}<template v-if="row.is_loose">{{ ` ${baseUnitName} (lẻ)` }}</template><template v-else-if="canLoose">{{ ` ${boxUnitName}` }}</template></span>
                                <span v-if="promoBadge(row)" class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700" :title="promoBadge(row).title">
                                    <Gift class="h-3 w-3" />{{ promoBadge(row).text }}
                                </span>
                            </div>
                            <div class="flex shrink-0 items-center">
                                <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-blue-50 hover:text-blue-600" aria-label="Sửa biến thể" @click.stop="selectVariantEntry(index)">
                                    <SquarePen class="h-4 w-4" />
                                </button>
                                <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label="Xóa biến thể" @click.stop="removeVariantRow(entryModal.item, index)">
                                    <Trash2 class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                        <div class="mt-1 flex items-center gap-1 text-[11px] text-slate-500">
                            <ShieldCheck class="h-3.5 w-3.5 shrink-0 text-emerald-500" />
                            <span>Bảo hành:
                            <template v-if="!props.customerImport">NCC: <strong class="text-slate-700">{{ row.supplier_warranty_value ? formatWarranty(row.supplier_warranty_value, row.supplier_warranty_unit) : '-' }}</strong> | </template>Khách: <strong class="text-blue-700">{{ row.customer_warranty_value ? formatWarranty(row.customer_warranty_value, row.customer_warranty_unit) : '-' }}</strong></span>
                        </div>
                    </button>
                </div>

                <!-- EMPTY STATE VARIANT -->
                <div v-else class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-slate-200 bg-slate-50/50 py-8 text-center">
                    <p class="text-xs font-bold text-slate-700">Chưa chọn biến thể nào</p>
                    <p class="mt-1 text-[11px] text-slate-400">Chọn biến thể trong biểu mẫu bên dưới rồi bấm <strong>Thêm</strong>.</p>
                </div>
            </div>

        </div>
    </BaseModal>
</template>