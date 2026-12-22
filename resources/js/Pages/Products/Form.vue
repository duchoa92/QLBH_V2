<script setup>
import { ref, reactive, onMounted, onBeforeUnmount, computed, watch, nextTick } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { closeModal } from '@/Stores/modal'
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import FloatingSelect from '@/Components/UI/FloatingSelect.vue'
import { WARRANTY_UNIT_OPTIONS, splitWarrantyDays, warrantyUnitDays, warrantyMaxValue, MAX_WARRANTY_DAYS } from '@/utils/warranty'
import UnitInput from '@/Components/UI/UnitInput.vue'
import SearchableReferenceSelect from '@/Components/UI/SearchableReferenceSelect.vue'
import BaseModal from '@/Components/UI/BaseModal.vue'
import TagBadge from '@/Components/UI/TagBadge.vue'
import {toast} from 'vue-sonner'
import { ImagePlus, Loader2, Plus, RefreshCw, Trash2 } from 'lucide-vue-next'
import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue'
import { useReferenceData } from '@/Stores/referenceData'
import { imageUrl } from '@/utils/imageUrl'
import { compressProductImage, readStableFile } from '@/utils/compressProductImage'
import ReferenceCreateModal from './ReferenceCreateModal.vue'
import { useFormDraft } from '@/Composables/useFormDraft'



const props = defineProps({
    title: String,
    size: {
        type: String,
        default: 'xl',
    },
    product: Object,
    initialName: { type: String, default: '' },
    categories: Array,
    brands: Array,
    units: {
        type: Array,
        default: () => [],
    },
})

const { categories, brands, units } = useReferenceData({
    categories: props.categories,
    brands: props.brands,
    units: props.units,
})


const showVariants = ref(!!props.product?.variants?.length)
const priceUnitBasis = ref('base')

// Đặt autoSku ở đây, TRƯỚC TẤT CẢ watcher có sử dụng nó
const autoSku = ref(props.product?.sku ?? '')

const activeIndex = ref(-1)

const dropdown = ref({
    type: null,     // 'attr' | 'value'
    variantIndex: null,
    attrIndex: null,
    keyword: '',
    ref: null
})
const pendingValueDrafts = reactive({})
const pendingAttributeDrafts = reactive({})
const addingAttributeFor = reactive({})
const existingWarrantyDays = Number(props.product?.warranty_days ?? 0)
const initialWarranty = splitWarrantyDays(existingWarrantyDays)
const warrantyUnitOptions = WARRANTY_UNIT_OPTIONS

const variantDraftKey = (variantIndex) => String(form.variants[variantIndex]?.id ?? variantIndex)
const valueDraftKey = (variantIndex, attr) => `${variantDraftKey(variantIndex)}:${attr.id ?? attr.name}`

const closeDropdown = (type, variantIndex, attrIndex = null) => {
    if (
        dropdown.value.type !== type ||
        dropdown.value.variantIndex !== variantIndex ||
        dropdown.value.attrIndex !== attrIndex
    ) return

    dropdown.value.type = null
    dropdown.value.variantIndex = null
    dropdown.value.attrIndex = null
    dropdown.value.keyword = ''
    dropdown.value.ref = null
    activeIndex.value = -1
}

const handleAttributeInputBlur = (variantIndex, event) => {
    closeDropdown('attr', variantIndex)

    const key = variantDraftKey(variantIndex)
    if (!String(event.target.value || '').trim()) {
        delete pendingAttributeDrafts[key]
        addingAttributeFor[key] = false
    }
}

const setDropdownRef = (el, type, vIndex, aIndex = null) => {
    if (
        dropdown.value.type === type &&
        dropdown.value.variantIndex === vIndex &&
        dropdown.value.attrIndex === aIndex
    ) {
        dropdown.value.ref = el
    }
}

const handleClickOutside = (e) => {
    if (!dropdown.value.type) return

    // 🔥 nếu click vào suggestion thì bỏ qua
    if (e.target.closest('.suggestion-item')) return

    if (dropdown.value.ref && !dropdown.value.ref.contains(e.target)) {
        closeDropdown(dropdown.value.type, dropdown.value.variantIndex, dropdown.value.attrIndex)
    }
}

onMounted(() => {
    document.addEventListener('mousedown', handleClickOutside)
})

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', handleClickOutside)
    imageSelectionVersion++
    if (preview.value?.startsWith('blob:')) URL.revokeObjectURL(preview.value)
})

/*
|--------------------------------------------------------------------------
| FORM
|--------------------------------------------------------------------------
*/
const form = useForm({
    id: props.product?.id ?? null,
    name: props.product?.name ?? props.initialName ?? '',
    category_id: props.product?.category_id ?? null,
    brand_id: props.product?.brand_id ?? null,
    unit_id: props.product?.unit_id ?? null,
    has_unit_conversion: props.product?.has_unit_conversion ?? false,
    conversion_unit_id: props.product?.conversion_unit_id ?? null,
    conversion_factor: props.product?.conversion_factor ?? 1,
    sku: props.product?.sku ?? '',
    model: props.product?.model ?? '',
    search_keywords: props.product?.search_keywords ?? '',
    description: props.product?.description ?? '',
    cost_price: props.product?.cost_price ?? '',
    sell_price: props.product?.sell_price ?? '',
    warranty_days: existingWarrantyDays,
    warranty_value: initialWarranty.value,
    warranty_unit: initialWarranty.unit,
    image: null,
    variants: props.product?.variants ?? [],
    manage_stock_by_serial: props.product?.manage_stock_by_serial ?? false,
    product_type: props.product?.product_type ?? 'normal',
})

const changePriceUnitBasis = (basis) => {
    if (priceUnitBasis.value === basis) return
    const factor = Math.max(1, Number(form.conversion_factor || 1))
    const multiplier = basis === 'conversion' ? factor : 1 / factor
    form.cost_price = Number(form.cost_price || 0) * multiplier
    form.sell_price = Number(form.sell_price || 0) * multiplier
    ;(form.variants || []).forEach(variant => {
        variant.cost_price = Number(variant.cost_price || 0) * multiplier
        variant.sell_price = Number(variant.sell_price || 0) * multiplier
    })
    priceUnitBasis.value = basis
}

const clearVariantDrafts = () => {
    ;[pendingValueDrafts, pendingAttributeDrafts, addingAttributeFor].forEach(drafts => {
        Object.keys(drafts).forEach(key => delete drafts[key])
    })
    dropdown.value = { type: null, variantIndex: null, attrIndex: null, keyword: '', ref: null }
    activeIndex.value = -1
}


/*
|--------------------------------------------------------------------------
| IMAGE PREVIEW
|--------------------------------------------------------------------------
*/
const preview = ref(null)
const imageCompressing = ref(false)
let imageSelectionVersion = 0

const setProductPreview = (url) => {
    if (preview.value?.startsWith('blob:')) URL.revokeObjectURL(preview.value)
    preview.value = url
}

const MAX_UNCOMPRESSED_BYTES = 8 * 1024 * 1024

const handleImage = async (e) => {
    const input = e.target
    const picked = input.files && input.files[0]
    if (!picked) return

    const version = ++imageSelectionVersion
    const previousFile = form.image instanceof File ? form.image : null
    const previousStoredImage = props.product?.image_url ?? props.product?.image ?? null
    imageCompressing.value = true

    try {
        // Đọc trọn file ngay (Android: file từ thư viện/đám mây có thể đọc lỗi nếu để muộn), rồi mới xoá giá trị ô nhập
        // để lần sau chọn lại đúng ảnh đó vẫn nhận được sự kiện change.
        const file = await readStableFile(picked)
        input.value = ''
        if (version !== imageSelectionVersion) return
        setProductPreview(URL.createObjectURL(file))

        let optimized
        try {
            optimized = await compressProductImage(file)
        } catch (error) {
            // Không tối ưu được (thiếu bộ nhớ, định dạng lạ...) nhưng ảnh không quá lớn: dùng ảnh gốc thay vì bắt chọn lại.
            if (file.type !== 'image/gif' && file.size <= MAX_UNCOMPRESSED_BYTES) {
                optimized = file
                toast.warning('Không tối ưu được ảnh, đã dùng ảnh gốc.')
            } else {
                throw error
            }
        }
        if (version !== imageSelectionVersion) return
        form.image = optimized
        if (optimized !== file) {
            setProductPreview(URL.createObjectURL(optimized))
            toast.info(`Ảnh sản phẩm đã tự tối ưu ${(file.size / 1024 / 1024).toFixed(1)} MB → ${(optimized.size / 1024 / 1024).toFixed(1)} MB.`)
        }
    } catch (error) {
        if (version === imageSelectionVersion) {
            setProductPreview(previousFile ? URL.createObjectURL(previousFile) : imageUrl(previousStoredImage))
            toast.error(error?.name === 'NotReadableError'
                ? 'Không đọc được ảnh (có thể ảnh chưa tải về máy). Hãy tải ảnh về máy rồi chọn lại.'
                : (error?.message || 'Không thể xử lý ảnh sản phẩm.'))
        }
    } finally {
        try { input.value = '' } catch { /* bỏ qua */ }
        if (version === imageSelectionVersion) imageCompressing.value = false
    }
}


/*
|--------------------------------------------------------------------------
| LỌC THƯƠNG HIỆU THEO DANH MỤC
|--------------------------------------------------------------------------
*/
const filteredBrands = computed(() => {
    if (!form.category_id) {
        return []
    }

    // Thương hiệu dùng chung: hiện mọi thương hiệu có liên kết với danh mục đang chọn.
    return brands.value.filter(
        brand => (brand.category_ids ?? []).some(id => Number(id) === Number(form.category_id))
    )
})

const selectedCategoryName = computed(() =>
    categories.value.find(item => Number(item.id) === Number(form.category_id))?.name || ''
)

const unitOptions = computed(() => units.value.map(unit => ({
        ...unit,
        name: unit.short_name
            ? `${unit.name} (${unit.short_name})`
            : unit.name,
    })))

const conversionUnitOptions = computed(() =>
    units.value
        .filter(unit => Number(unit.id) !== Number(form.unit_id))
        .map(unit => ({
            ...unit,
            name: unit.short_name
                ? `${unit.name} (${unit.short_name})`
                : unit.name,
        }))
)

const referenceModal = ref({ type: null, initialName: '', target: 'primary' })

const openReferenceCreate = (type, initialName = '', target = 'primary') => {
    if (type === 'brand' && !form.category_id) {
        toast.warning('Vui lòng chọn danh mục trước khi thêm thương hiệu.')
        return
    }
    referenceModal.value = { type, initialName, target }
}

const closeReferenceCreate = () => {
    referenceModal.value = { type: null, initialName: '', target: 'primary' }
}

const handleReferenceCreated = (record) => {
    const type = referenceModal.value.type
    if (!record || !type) return

    if (type === 'category') {
        if (!categories.value.some(item => Number(item.id) === Number(record.id))) categories.value.push(record)
        form.category_id = record.id
        form.brand_id = null
    } else if (type === 'brand') {
        const existingBrand = brands.value.find(item => Number(item.id) === Number(record.id))
        if (!existingBrand) brands.value.push(record)
        else existingBrand.category_ids = record.category_ids // thương hiệu cũ vừa được gắn thêm danh mục
        // Thương hiệu mới được tạo cho danh mục đang chọn nên giữ nguyên danh mục.
        if (!form.category_id && record.category_ids?.length) form.category_id = record.category_ids[0]
        form.brand_id = record.id
    } else {
        if (!units.value.some(item => Number(item.id) === Number(record.id))) units.value.push(record)
        if (referenceModal.value.target === 'conversion') form.conversion_unit_id = record.id
        else form.unit_id = record.id
    }
}

const selectedUnitName = computed(() => {
    const unit = units.value.find(
        item => Number(item.id) === Number(form.unit_id)
    )

    return unit?.short_name || unit?.name || 'đơn vị bán'
})

const selectedImportUnitName = computed(() => {
    const unit = units.value.find(
        item => Number(item.id) === Number(form.conversion_unit_id)
    )

    return unit?.short_name || unit?.name || 'đơn vị nhập'
})



// reset form khi props.product thay đổi (chọn sửa sản phẩm khác)
watch(() => props.product, (p) => {
    imageSelectionVersion++
    imageCompressing.value = false
    form.image = null
    clearVariantDrafts()

    if (!p) {
        form.reset()

        autoSku.value = ''
        showVariants.value = false
        setProductPreview(null)

        return
    }

    form.id = p.id ?? null
    form.name = p.name ?? ''
    form.category_id = p.category_id ?? null
    form.brand_id = p.brand_id ?? null
    form.unit_id = p.unit_id ?? null
    form.has_unit_conversion = p.has_unit_conversion ?? false
    form.conversion_unit_id = p.conversion_unit_id ?? null
    form.conversion_factor = p.conversion_factor ?? 1
    form.sku = p.sku ?? ''
    form.model = p.model ?? ''
    form.search_keywords = p.search_keywords ?? ''
    form.description = p.description ?? ''
    form.cost_price = p.cost_price ?? ''
    form.sell_price = p.sell_price ?? ''
    priceUnitBasis.value = 'base'

    // Ảnh cũ chỉ dùng để preview
    // Không đưa tên file cũ vào form.image
    form.image = null
    setProductPreview(imageUrl(p.image_url ?? p.image))

    autoSku.value = p.sku ?? ''

    if (p.variants?.length) {

        const merged = {}

        p.variants.forEach(variant => {
            (variant.attributes || []).forEach(attr => {

                if (!merged[attr.name]) {
                    merged[attr.name] = new Set()
                }

                const value = Array.isArray(attr.value)
                    ? attr.value[0]
                    : attr.value

                if (value) {
                    merged[attr.name].add(value)
                }
            })
        })

        form.variants = [{
            attributes: Object.keys(merged).map(name => ({
                id: Date.now(),
                name,
                value: Array.from(merged[name])
            })),
            sku: '',
            barcode: '',
            cost_price: p.cost_price || 0,
            sell_price: p.sell_price || 0,
            stock: 0,
            imeis: '',
            overrides: Object.fromEntries(p.variants.map(variant => [
                variantAttributeKey(variant.attributes || []),
                {
                    sku: variant.sku || '',
                    cost_price: variant.cost_price ?? p.cost_price ?? 0,
                    sell_price: variant.sell_price ?? p.sell_price ?? 0,
                    stock: variant.stock ?? 0,
                },
            ])),
        }]

    } else {
        form.variants = []
    }

    // Có biến thể nếu DB trả về ít nhất 1 variant
    showVariants.value = form.variants.length > 0

    form.manage_stock_by_serial =
        p.manage_stock_by_serial ?? false

    if (form.manage_stock_by_serial) {
        form.has_unit_conversion = false
        form.conversion_unit_id = null
        form.conversion_factor = 1
    }

    form.product_type =
        p.product_type ?? 'normal'

}, { immediate: true })




const categoryAttributes = computed(() => {
    const cat = categories.value.find(
        c => Number(c.id) === Number(form.category_id)
    )

    if (!cat?.attributes) {
        return []
    }

    return cat.attributes.map(attr => ({
        id: attr.id,
        name: attr.name,
        values: (
            attr.values ??
            attr.options ??
            []
        ).map(value => {
            if (typeof value === 'string') {
                return {
                    value
                }
            }

            return value
        })
    }))
})

watch(showVariants, (value) => {

    if (value) {

        // Nếu chưa có variant thì tạo 1 variant rỗng
        if (!form.variants.length) {
            form.variants = [{
                attributes: buildVariantAttributes(),
                sku: '',
                barcode: '',
                cost_price: form.cost_price || 0,
                sell_price: form.sell_price || 0,
                stock: 0,
                imeis: '',
                overrides: {},
            }]
        }

    } else {

        // Tắt checkbox → xóa biến thể
        form.variants = []
        clearVariantDrafts()
    }
})

watch(() => form.manage_stock_by_serial, (enabled) => {
    // Giữ product_type khớp với ô tick, nếu không server sẽ đọc product_type cũ.
    form.product_type = enabled ? 'imei' : (form.product_type === 'imei' ? 'normal' : form.product_type)
    if (!enabled) return

    form.has_unit_conversion = false
    form.conversion_unit_id = null
    form.conversion_factor = 1
})

watch(() => form.has_unit_conversion, (enabled) => {
    if (enabled) {
        form.manage_stock_by_serial = false
        return
    }

    form.conversion_unit_id = null
    form.conversion_factor = 1
})

watch(() => form.unit_id, (unitId) => {
    if (Number(unitId) === Number(form.conversion_unit_id)) {
        form.conversion_unit_id = null
    }
})


const buildVariantAttributes = () => {
    return categoryAttributes.value.map(attr => ({
        id: attr.id,
        name: attr.name,
        value: [],
    }))
}

function variantAttributeKey(attributes) {
    return (attributes || [])
        .map((attribute) => `${String(attribute.name || '').trim().toLocaleLowerCase()}=${String(Array.isArray(attribute.value) ? attribute.value[0] : attribute.value || '').trim().toLocaleLowerCase()}`)
        .sort()
        .join('|')
}

const variantPreviewRows = computed(() => {
    const draft = form.variants[0]
    const attributes = draft?.attributes || []
    const completeAttributes = attributes.filter(attribute => attribute.name && attribute.value?.length)

    if (!completeAttributes.length || completeAttributes.length !== attributes.length) return []

    return completeAttributes.reduce((rows, attribute) => rows.flatMap(row =>
        attribute.value.map(value => {
            const values = [...row.attributes, { name: attribute.name, value }]
            return {
                attributes: values,
                key: variantAttributeKey(values),
                label: values.map(item => item.value).join(' - '),
            }
        })
    ), [{ attributes: [] }]).map(row => ({
        ...row,
        label: row.label || row.attributes.map(item => item.value).join(' - '),
    }))
})

const variantOverrideFor = (row) => {
    const draft = form.variants[0]
    if (!draft) return {}
    draft.overrides ||= {}

    if (!draft.overrides[row.key]) {
        draft.overrides[row.key] = {
            sku: '',
            // Giá chung đã điền thì phiên bản mới lấy giá chung làm mặc định, sau đó sửa giá riêng ngay trong bảng
            cost_price: Number(form.cost_price) > 0 ? form.cost_price : (draft.cost_price || 0),
            sell_price: Number(form.sell_price) > 0 ? form.sell_price : (draft.sell_price || 0),
            stock: 0,
        }
    }

    return draft.overrides[row.key]
}


const addAttrValue = (
    attr,
    rawValue = dropdown.value.keyword,
    variantIndex = dropdown.value.variantIndex,
    attrIndex = dropdown.value.attrIndex,
) => {
    const val = rawValue.trim()
    if (!val) return

    const exists = attr.value.some(v => normalize(v) === normalize(val))
    if (exists) {
        return toast.error('Giá trị đã tồn tại')
    }

    attr.value.push(val)
    if (variantIndex !== null && variantIndex !== undefined) {
        delete pendingValueDrafts[valueDraftKey(variantIndex, attr)]
    }
    dropdown.value.keyword = ''   // reset input
    activeIndex.value = -1        // reset chọn
}





watch(
    () => form.category_id,
    (newCategoryId, oldCategoryId) => {
        // Khi đang sửa và đây là lần load dữ liệu ban đầu
        // thì KHÔNG được xóa brand_id
        if (form.id && oldCategoryId === undefined) {
            return
        }

        // Nếu người dùng thực sự đổi danh mục
        if (
            oldCategoryId !== undefined &&
            Number(newCategoryId) !== Number(oldCategoryId)
        ) {
            form.brand_id = null
        }

        // Cập nhật attributes của variant
        if (!categoryAttributes.value.length) {
            return
        }

        if (form.variants.length) {
            form.variants.forEach(variant => {
                variant.attributes = buildVariantAttributes()
            })
        }
    }
)


let skuPreviewRequestId = 0

watch(
    [() => form.category_id, () => form.brand_id],
    async ([categoryId, brandId]) => {
        // Mỗi lần đổi danh mục/thương hiệu là một yêu cầu mới; phản hồi của yêu cầu cũ đến muộn sẽ bị bỏ qua.
        const requestId = ++skuPreviewRequestId

        // Đang sửa → tuyệt đối không tự đổi SKU
        if (form.id) {
            return
        }

        // SKU do người dùng tự nhập thì giữ nguyên, không ghi đè khi đổi danh mục/thương hiệu
        if (form.sku && form.sku !== autoSku.value) {
            return
        }

        // Chưa chọn gì thì để trống, hệ thống tự cấp SKU khi lưu
        if (!categoryId && !brandId) {
            form.sku = ''
            autoSku.value = ''
            return
        }

        try {
            const response = await fetch(
                route('products.previewSku', {
                    category_id: categoryId,
                    brand_id: brandId
                }),
                {
                    headers: {
                        Accept: 'application/json',
                    }
                }
            )

            if (!response.ok) {
                throw new Error('Không lấy được SKU')
            }

            const result = await response.json()

            if (requestId !== skuPreviewRequestId) return

            form.sku = result.sku || ''
            autoSku.value = result.sku || ''

        } catch (error) {
            console.error('Preview SKU error:', error)
        }
    }
)

// Nút "Tạo tự động" ở ô SKU: lấy số kế tiếp theo danh mục / thương hiệu đang chọn (mặc định tiền tố SP).
const generatingSku = ref(false)
const generateSkuNow = async () => {
    if (generatingSku.value) return
    generatingSku.value = true
    ++skuPreviewRequestId // bỏ qua phản hồi gợi ý tự động đang chờ
    try {
        const response = await fetch(
            route('products.previewSku', { category_id: form.category_id || '', brand_id: form.brand_id || '', force: 1 }),
            { headers: { Accept: 'application/json' } }
        )
        if (!response.ok) throw new Error('Không lấy được SKU')
        const result = await response.json()
        if (result.sku) {
            form.sku = result.sku
            autoSku.value = result.sku
        }
    } catch (error) {
        console.error('Generate SKU error:', error)
    } finally {
        generatingSku.value = false
    }
}

const normalize = (text) => {
    return (text || '')
        .toString()
        .toLowerCase() // thêm dòng này (fix hoa/thường)
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/đ/g, 'd')
        .replace(/Đ/g, 'd')
}

watch(() => dropdown.value.keyword, () => {
    activeIndex.value = -1
})

// Thêm thuộc tính
const createAttribute = (rawName = dropdown.value.keyword, variantIndex = dropdown.value.variantIndex) => {
    const name = rawName.trim()
    if (!name) return

    const v = form.variants[variantIndex]
    if (!v) return

    const exists = v.attributes.some(a => normalize(a.name) === normalize(name))
    if (exists) return toast.error('Thuộc tính đã tồn tại')

    v.attributes.push({
        id: Date.now(),
        name,
        value: [],
    })

    delete pendingAttributeDrafts[variantDraftKey(variantIndex)]
    dropdown.value.keyword = ''
    activeIndex.value = -1
    dropdown.value.type = null
}

// Dropdown thêm thuộc tính
const openAttrDropdown = async (variantIndex) => {
    addingAttributeFor[variantDraftKey(variantIndex)] = true
    dropdown.value.type = 'attr'
    dropdown.value.variantIndex = variantIndex
    dropdown.value.attrIndex = null
    dropdown.value.keyword = pendingAttributeDrafts[variantDraftKey(variantIndex)] || ''
    activeIndex.value = -1

    await nextTick()

    // 👇 focus input
    const input = document.querySelector(`#attr-input-${variantIndex}`)
    input?.focus()
}

// Dropdown thêm giá trị
const openValueDropdown = async (variantIndex, attrIndex) => {
    const attr = form.variants[variantIndex]?.attributes[attrIndex]
    dropdown.value.type = 'value'
    dropdown.value.variantIndex = variantIndex
    dropdown.value.attrIndex = attrIndex
    dropdown.value.keyword = attr ? (pendingValueDrafts[valueDraftKey(variantIndex, attr)] || '') : ''
    activeIndex.value = -1

    await nextTick()
}


// Xử lý Keyboard
const syncValueDropdown = (variantIndex, attrIndex, keyword = dropdown.value.keyword) => {
    const shouldResetActive =
        dropdown.value.type !== 'value' ||
        dropdown.value.variantIndex !== variantIndex ||
        dropdown.value.attrIndex !== attrIndex ||
        dropdown.value.keyword !== keyword

    dropdown.value.type = 'value'
    dropdown.value.variantIndex = variantIndex
    dropdown.value.attrIndex = attrIndex
    dropdown.value.keyword = keyword

    if (shouldResetActive) {
        activeIndex.value = -1
    }
}

const handleKeyDown = (e, attr = null, variantIndex = null, attrIndex = null) => {
    if (attr && variantIndex !== null && attrIndex !== null) {
        syncValueDropdown(variantIndex, attrIndex, e.target.value)
    }

    if (!dropdown.value.type) return

    if (e.key === 'ArrowDown') {
        if (!suggestions.value.length) return
        e.preventDefault()
        activeIndex.value = (activeIndex.value + 1) % suggestions.value.length
        return
    }

    if (e.key === 'ArrowUp') {
        if (!suggestions.value.length) return
        e.preventDefault()
        activeIndex.value =
            (activeIndex.value - 1 + suggestions.value.length) % suggestions.value.length
        return
    }

    if (e.key === 'Enter') {
        e.preventDefault()


        dropdown.value.keyword = e.target.value

        // nếu còn suggestion → chọn
        if (
            suggestions.value.length &&
            activeIndex.value >= 0 &&
            suggestions.value[activeIndex.value]
        ) {
            selectSuggestion(suggestions.value[activeIndex.value])
            return
        }

        // hết suggestion → tạo mới
        if (dropdown.value.type === 'value') {
            if (attr) addAttrValue(attr, e.target.value, variantIndex, attrIndex)
        } else if (dropdown.value.type === 'attr') {
            createAttribute(e.target.value, variantIndex)
        }
    }
}

// Gợi ý Thuộc tính và giá trị
const suggestions = computed(() => {
    if (!dropdown.value.type) return []

    const keyword = normalize(dropdown.value.keyword)

    const variant = form.variants[dropdown.value.variantIndex]
    if (!variant) return []

    // GỢI Ý THUỘC TÍNH
    if (dropdown.value.type === 'attr') {
        const selected = variant.attributes.map(a => normalize(a.name))

        const all = categories.value
            ?.flatMap(c => c.attributes || [])
            .map(a => a.name)
            .filter((v, i, arr) => arr.indexOf(v) === i) || []

        return all
            .filter(name => !selected.includes(normalize(name)))
            .filter(name => normalize(name).includes(keyword))
    }

    // GỢI Ý GIÁ TRỊ
    if (dropdown.value.type === 'value') {
        const attr = variant.attributes[dropdown.value.attrIndex]
        if (!attr) return []

        const origin = categoryAttributes.value.find(
            a =>
                Number(a.id) === Number(attr.id) ||
                normalize(a.name) === normalize(attr.name)
        )

        return (origin?.values || [])
            .map(v => v.value)
            .filter(v => !attr.value.includes(v))
            .filter(v => normalize(v).includes(keyword))
    }

    return []
})

watch(suggestions, (list) => {
    if (!list.length) {
        activeIndex.value = -1
    }
})




// Chọn gợi ý
const selectSuggestion = async (item) => {
    const v = form.variants[dropdown.value.variantIndex]

    // 1. GỢI Ý GIÁ TRỊ THUỘC TÍNH
    if (dropdown.value.type === 'value') {
        const attr = v.attributes[dropdown.value.attrIndex]
        if (!attr) return

        const exists = attr.value.some(val => normalize(val) === normalize(item))
        if (exists) {
            return toast.error('Giá trị đã tồn tại')
        }

        attr.value.push(item)
        delete pendingValueDrafts[valueDraftKey(dropdown.value.variantIndex, attr)]
        dropdown.value.keyword = '' // Reset từ khóa
        activeIndex.value = -1
        return
    }

    // 2. GỢI Ý THUỘC TÍNH BIẾN THỂ
    if (dropdown.value.type === 'attr') {
        const exists = v.attributes.some(a => normalize(a.name) === normalize(item))
        if (exists) {
            return toast.error('Thuộc tính đã tồn tại')
        }

        v.attributes.push({
            id: Date.now(),
            name: item,
            value: []
        })

        delete pendingAttributeDrafts[variantDraftKey(dropdown.value.variantIndex)]
        addingAttributeFor[variantDraftKey(dropdown.value.variantIndex)] = true
        // GIỮ NGUYÊN dropdown.type = 'attr' ĐỂ KHÔNG ĐÓNG DROPDOWN
        dropdown.value.keyword = '' // Clear từ khóa tìm kiếm để load toàn bộ gợi ý còn lại
        activeIndex.value = -1

        await nextTick()
        // Re-focus lại ô input nhập thuộc tính
        const inputEl = document.querySelector(`#attr-input-${dropdown.value.variantIndex}`)
        if (inputEl) {
            inputEl.focus()
        }
    }
}

watch(
    () => form.variants.map(v => v.attributes.length),
    () => {
        if (dropdown.value.type === 'attr') {
            dropdown.value.keyword = ''
            activeIndex.value = -1
        }
    }
)


// Sửa nhanh: bấm vào tên nhóm / giá trị để sửa ngay tại chỗ (Enter hoặc rời ô để lưu, Esc để huỷ).
// Biến thể đã lưu đổi tên: { khoá cũ: khoá mới } để server đổi tên đúng biến thể đó (giữ tồn kho/IMEI/lịch sử) thay vì tạo mới.
const originalVariantKeys = new Set((props.product?.variants || []).map(variant => variantAttributeKey(variant.attributes || [])))
const variantRenames = ref({})
const editingAttr = ref(null) // { variantIndex, attrIndex, valueIndex (null = tên nhóm), text }
const isEditingAttr = (variantIndex, attrIndex, valueIndex = null) => {
    const e = editingAttr.value
    return !!e && e.variantIndex === variantIndex && e.attrIndex === attrIndex && e.valueIndex === valueIndex
}
const startEditAttr = async (variantIndex, attrIndex, valueIndex = null) => {
    const attr = form.variants[variantIndex]?.attributes[attrIndex]
    if (!attr) return
    editingAttr.value = { variantIndex, attrIndex, valueIndex, text: valueIndex === null ? attr.name : attr.value[valueIndex] }
    await nextTick()
    const input = document.querySelector('.attr-inline-edit')
    input?.focus()
    input?.select()
}
const cancelEditAttr = () => { editingAttr.value = null }
const commitEditAttr = () => {
    const e = editingAttr.value
    if (!e) return
    editingAttr.value = null
    const variant = form.variants[e.variantIndex]
    const attr = variant?.attributes[e.attrIndex]
    const text = String(e.text || '').trim()
    if (!attr || !text) return
    const current = e.valueIndex === null ? attr.name : attr.value[e.valueIndex]
    if (text === current) return

    if (e.valueIndex === null) {
        if (variant.attributes.some((a, i) => i !== e.attrIndex && normalize(a.name) === normalize(text))) return toast.error('Thuộc tính đã tồn tại')
    } else if (attr.value.some((v, i) => i !== e.valueIndex && normalize(v) === normalize(text))) {
        return toast.error('Giá trị đã tồn tại')
    }

    // Giữ lại SKU/giá/tồn đã nhập cho từng biến thể: ánh xạ khoá cũ → khoá mới theo đúng thứ tự dòng.
    const oldKeys = variantPreviewRows.value.map(row => row.key)
    if (e.valueIndex === null) attr.name = text
    else attr.value[e.valueIndex] = text
    const newKeys = variantPreviewRows.value.map(row => row.key)
    const draft = form.variants[0]
    if (draft?.overrides && oldKeys.length === newKeys.length) {
        const moved = {}
        oldKeys.forEach((key, i) => { if (key !== newKeys[i] && draft.overrides[key]) moved[newKeys[i]] = draft.overrides[key] })
        oldKeys.forEach((key, i) => { if (key !== newKeys[i]) delete draft.overrides[key] })
        Object.assign(draft.overrides, moved)
    }
    oldKeys.forEach((oldKey, i) => {
        if (oldKey === newKeys[i]) return
        const origin = Object.keys(variantRenames.value).find(key => variantRenames.value[key] === oldKey) ?? oldKey
        if (originalVariantKeys.has(origin)) variantRenames.value[origin] = newKeys[i]
    })
}

// Xóa thuộc tính
const removeAttribute = (variant, attrIndex) => {
    const variantIndex = form.variants.indexOf(variant)
    const attr = variant.attributes[attrIndex]
    if (attr && variantIndex !== -1) {
        delete pendingValueDrafts[valueDraftKey(variantIndex, attr)]
    }
    variant.attributes.splice(attrIndex, 1)
}


/*
|--------------------------------------------------------------------------
| SUBMIT
|--------------------------------------------------------------------------
*/
const emit = defineEmits(['close', 'updated'])

const commitPendingDrafts = () => {
    form.variants.forEach((variant, variantIndex) => {
        variant.attributes.forEach(attr => {
            const key = valueDraftKey(variantIndex, attr)
            const value = String(pendingValueDrafts[key] || '').trim()

            if (value && !attr.value.some(item => normalize(item) === normalize(value))) {
                attr.value.push(value)
            }

            delete pendingValueDrafts[key]
        })

        const nameKey = variantDraftKey(variantIndex)
        const pendingName = String(pendingAttributeDrafts[nameKey] || '').trim()

        if (pendingName && !variant.attributes.some(attr => normalize(attr.name) === normalize(pendingName))) {
            variant.attributes.push({
                id: Date.now() + variantIndex,
                name: pendingName,
                value: [],
            })
        }

        delete pendingAttributeDrafts[nameKey]
    })
}

/*
|--------------------------------------------------------------------------
| NHÁP TỰ ĐỘNG (chỉ khi tạo sản phẩm mới)
| iPhone có thể xoá trang khi bạn chuyển app/khoá máy; nháp giúp mở lại vẫn còn dữ liệu đang nhập.
|--------------------------------------------------------------------------
*/
const DRAFT_SKIP_FIELDS = ['id', 'image']
const productDraft = useFormDraft({
    key: 'product-new',
    enabled: !props.product && !props.initialName,
    label: 'sản phẩm đang tạo',
    collect: () => {
        const data = { ...form.data() }
        DRAFT_SKIP_FIELDS.forEach(field => delete data[field])
        return { form: data, priceUnitBasis: priceUnitBasis.value, variantRenames: variantRenames.value }
    },
    restore: (draft) => {
        const fields = form.data()
        Object.entries(draft.form || {}).forEach(([field, value]) => {
            if (DRAFT_SKIP_FIELDS.includes(field) || !(field in fields)) return
            form[field] = value
        })
        showVariants.value = Array.isArray(draft.form?.variants) && draft.form.variants.length > 0
        priceUnitBasis.value = draft.priceUnitBasis === 'conversion' ? 'conversion' : 'base'
        variantRenames.value = draft.variantRenames || {}
    },
    reset: () => {
        form.reset()
        form.clearErrors()
        clearVariantDrafts()
        showVariants.value = false
        priceUnitBasis.value = 'base'
        variantRenames.value = {}
        autoSku.value = ''
    },
})

const submit = () => {
    if (imageCompressing.value) {
        toast.info('Đang tối ưu ảnh sản phẩm. Hãy đợi hoàn tất rồi lưu.')
        return
    }
    commitPendingDrafts()

    const normalizePayload = (data) => {
        const payload = { ...data }

        if (payload.variants?.length && Object.keys(variantRenames.value).length) {
            payload.variants = payload.variants.map((variant, index) => index === 0 ? { ...variant, renames: { ...variantRenames.value } } : variant)
        }

        // Giá trong sản phẩm được lưu theo đơn vị cơ sở. Nếu người dùng nhập
        // theo đơn vị quy đổi thì chuẩn hóa trước khi gửi lên máy chủ.
        if (payload.has_unit_conversion && priceUnitBasis.value === 'conversion') {
            const factor = Math.max(1, Number(payload.conversion_factor || 1))
            payload.cost_price = Number(payload.cost_price || 0) / factor
            payload.sell_price = Number(payload.sell_price || 0) / factor
            payload.variants = (payload.variants || []).map(variant => ({
                ...variant,
                cost_price: Number(variant.cost_price || 0) / factor,
                sell_price: Number(variant.sell_price || 0) / factor,
                overrides: Object.fromEntries(Object.entries(variant.overrides || {}).map(([key, override]) => [
                    key,
                    {
                        ...override,
                        cost_price: Number(override.cost_price || 0) / factor,
                        sell_price: Number(override.sell_price || 0) / factor,
                    },
                ])),
            }))
        }

        if (payload.manage_stock_by_serial || !payload.has_unit_conversion) {
            payload.has_unit_conversion = false
            payload.conversion_unit_id = null
            payload.conversion_factor = null
        }

        // SKU khác bản gợi ý tự sinh = người dùng tự nhập; ngược lại server tự cấp số mới khi lưu (tránh trùng).
        payload.sku_manual = Boolean(payload.sku) && payload.sku !== autoSku.value

        const warrantyValue = Math.max(0, Number(payload.warranty_value || 0))
        payload.warranty_days = Math.min(MAX_WARRANTY_DAYS, Math.round(
            warrantyValue * warrantyUnitDays(payload.warranty_unit)
        ))
        delete payload.warranty_value
        delete payload.warranty_unit

        return payload
    }

    const options = {
        onError: () => {
            nextTick(() => {
                document.querySelector('p.text-red-500')?.scrollIntoView({ block: 'center', behavior: 'smooth' })
            })
        },
        onSuccess: (page) => {
            const createdProductId = page?.props?.flash?.createdProductId ?? null
            productDraft.clear()
            form.reset()
            form.clearErrors()
            clearVariantDrafts()
            emit('updated', createdProductId)
            closeModal()
        }
    }

    if (form.id) {
        form
            .transform(data => {
                const payload = {
                    ...normalizePayload(data),
                    _method: 'PUT',
                }

                // Không chọn ảnh mới thì không gửi image
                if (!(data.image instanceof File)) {
                    delete payload.image
                }

                return payload
            })
            .post(route('products.update', form.id), options)
    } else {
        form
            .transform(normalizePayload)
            .post(route('products.store'), options)
    }
}



</script>

<template>
    <BaseModal
        :title="title"
        :size="size"
        modal-class="!rounded-3xl !bg-slate-50"
        header-class="!bg-white !px-4 !py-2"
        body-class="!bg-slate-50 p-3 sm:p-4"
        @close="closeModal()"
    >
        <!-- HEADER -->
        <template #header>
            <div class="min-w-0">
                <h2 class="truncate text-base font-bold tracking-tight text-slate-800">{{ title }}</h2>
            </div>
            <button
                type="button"
                class="ml-3 rounded-full p-2 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                aria-label="Đóng"
                @click="closeModal()"
            >
                ✕
            </button>
        </template>

        <div class="space-y-3">

            <!-- ========================= -->
            <!-- 1. THÔNG TIN CƠ BẢN -->
            <!-- ========================= -->
            <section class="space-y-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                <div class="flex items-center gap-2 border-b border-slate-100 pb-2">
                    <div class="h-4 w-2 rounded-full bg-blue-600"></div>
                    <h3 class="text-sm font-bold uppercase tracking-wide text-slate-800">1. Thông tin cơ bản</h3>
                </div>

                <!-- ẢNH + TÊN | DANH MỤC | THƯƠNG HIỆU -->
                <div class="flex items-start gap-3 sm:gap-4">
                    <label
                        class="group relative flex h-32 w-32 shrink-0 cursor-pointer items-center justify-center overflow-hidden rounded-2xl border-2 border-dashed border-slate-200 bg-slate-50 transition hover:border-blue-500"
                    >
                        <img
                            v-if="preview"
                            :src="preview"
                            class="h-full w-full object-cover"
                            @error="setProductPreview(null)"
                        />

                        <span
                            v-else
                            class="flex flex-col items-center gap-1 px-1 text-center text-[11px] font-semibold text-slate-400 group-hover:text-blue-600"
                        >
                            <ImagePlus :size="22" />
                            Thêm ảnh
                        </span>

                        <span
                            v-if="preview"
                            class="absolute inset-x-0 bottom-0 bg-slate-900/55 py-0.5 text-center text-[10px] font-semibold text-white opacity-0 transition group-hover:opacity-100"
                        >
                            Đổi ảnh
                        </span>

                        <input
                            type="file"
                            class="hidden"
                            accept="image/*"
                            :disabled="imageCompressing"
                            @change="handleImage"
                        />
                        <span v-if="imageCompressing" class="absolute inset-x-1 bottom-1 rounded-lg bg-blue-700/90 px-1 py-1 text-center text-[10px] font-semibold text-white">Đang tối ưu ảnh…</span>
                    </label>

                    <div class="min-w-0 flex-1 space-y-3">
                        <FloatingInput
                            v-model="form.name"
                            label="Tên hàng hóa"
                            input-class="!rounded-xl"
                            :error="form.errors.name"
                        />

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <FloatingSelect
                                v-model="form.category_id"
                                :options="categories"
                                label="Danh mục"
                                name="product-category"
                                option-label="name"
                                option-value="id"
                                placeholder-text="Chọn danh mục"
                                create-label="Thêm danh mục"
                                create-in-list
                                input-class="!rounded-xl"
                                :error="form.errors.category_id"
                                @create="openReferenceCreate('category')"
                            />

                            <FloatingSelect
                                v-model="form.brand_id"
                                :options="filteredBrands"
                                label="Thương hiệu"
                                name="product-brand"
                                option-label="name"
                                option-value="id"
                                :placeholder-text="form.category_id ? 'Chọn thương hiệu' : 'Chọn danh mục trước'"
                                create-label="Thêm thương hiệu"
                                create-in-list
                                :disabled="!form.category_id"
                                input-class="!rounded-xl"
                                :error="form.errors.brand_id"
                                @create="openReferenceCreate('brand')"
                            />
                        </div>
                    </div>
                </div>

                <!-- Đơn vị bán, SKU, Mã vạch -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <FloatingSelect
                        v-model="form.unit_id"
                        :options="unitOptions"
                        label="Đơn vị bán và tồn kho"
                        name="product-unit"
                        option-label="name"
                        option-value="id"
                        placeholder-text="Chọn đơn vị"
                        create-label="Thêm đơn vị"
                        create-in-list
                        input-class="!rounded-xl"
                        :error="form.errors.unit_id"
                        @create="openReferenceCreate('unit')"
                    />

                    <div class="relative">
                        <FloatingInput
                            v-model="form.sku"
                            label="SKU"
                            input-class="!rounded-xl !pr-24"
                            :error="form.errors.sku"
                        />
                        <button
                            type="button"
                            class="absolute right-1.5 top-5 z-10 inline-flex -translate-y-1/2 items-center gap-1 rounded-lg bg-blue-50 px-2 py-1 text-xs font-bold text-blue-700 hover:bg-blue-100 disabled:opacity-60"
                            title="Tạo SKU tự động theo danh mục / thương hiệu"
                            :disabled="generatingSku"
                            @click="generateSkuNow"
                        >
                            <Loader2 v-if="generatingSku" class="h-3.5 w-3.5 animate-spin" />
                            <RefreshCw v-else class="h-3.5 w-3.5" />
                            Tạo tự động
                        </button>
                    </div>

                    <div class="relative">
                        <FloatingInput
                            v-model="form.model"
                            label="Model hoặc mã vạch"
                            input-class="!rounded-xl !pr-12"
                            :error="form.errors.model"
                        />
                        <BarcodeCameraButton class="absolute right-1 top-5 z-10 -translate-y-1/2" @scanned="(code) => { form.model = code }" />
                    </div>
                </div>

                <!-- Mã tương thích + mô tả: cả hai đều được đưa vào tìm kiếm -->
                <div class="space-y-3">
                    <div>
                        <label for="product-search-keywords" class="mb-1 block text-xs font-semibold text-slate-600">Mã / dòng máy tương thích <span class="font-normal text-slate-400">(chỉ để tìm kiếm, không hiện trên tên)</span></label>
                        <textarea
                            id="product-search-keywords"
                            v-model="form.search_keywords"
                            rows="2"
                            maxlength="2000"
                            placeholder="VD: iP 13, iP 13 Pro, iP 14, S23, S24, A54..."
                            class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-100"
                        />
                        <p v-if="form.errors.search_keywords" class="mt-1 text-xs text-red-500">{{ form.errors.search_keywords }}</p>
                        <p class="mt-1 text-[11px] italic text-slate-400">Nhiều mã, cách nhau bằng dấu phẩy. Gõ mã nào ở POS, nhập kho hay tìm kiếm cũng ra sản phẩm này.</p>
                    </div>

                    <div>
                        <label for="product-description" class="mb-1 block text-xs font-semibold text-slate-600">Mô tả sản phẩm <span class="font-normal text-slate-400">(cũng được tìm kiếm)</span></label>
                        <textarea
                            id="product-description"
                            v-model="form.description"
                            rows="3"
                            maxlength="5000"
                            placeholder="Ghi chú, đặc điểm, thông tin thêm..."
                            class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-100"
                        />
                        <p v-if="form.errors.description" class="mt-1 text-xs text-red-500">{{ form.errors.description }}</p>
                    </div>
                </div>

                <p class="text-[11px] italic text-slate-400">
                    SKU tự sinh theo danh mục + thương hiệu (vd. DT-SAM-0001). Để nguyên hoặc để trống thì hệ thống tự cấp số kế tiếp khi lưu; bạn cũng có thể tự nhập SKU riêng.
                </p>
            </section>

            <!-- ========================= -->
            <!-- 2. THUỘC TÍNH ĐẶC THÙ & BẢO HÀNH -->
            <!-- ========================= -->
            <section class="space-y-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                <div class="flex items-center gap-2 border-b border-slate-100 pb-2">
                    <div class="h-4 w-2 rounded-full bg-indigo-600"></div>
                    <h3 class="text-sm font-bold uppercase tracking-wide text-slate-800">2. Thuộc tính đặc thù &amp; Bảo hành</h3>
                </div>

                <!-- Trái: 2 lựa chọn | Phải: Bảo hành (cùng chiều cao, căn giữa) -->
                <div class="grid items-stretch gap-3 md:grid-cols-[auto_minmax(0,1fr)]">
                    <div class="flex flex-col justify-center gap-3 rounded-xl border border-slate-200 bg-slate-50/60 px-4 py-3">
                        <label :class="['group flex items-center gap-2', form.has_unit_conversion ? 'cursor-not-allowed text-slate-400' : 'cursor-pointer text-slate-700']">
                            <input
                                v-model="form.manage_stock_by_serial"
                                type="checkbox"
                                :disabled="form.has_unit_conversion"
                                class="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                            />
                            <span class="whitespace-nowrap text-xs font-semibold">Có Serial / IMEI</span>
                        </label>

                        <label :class="['group flex items-center gap-2', form.manage_stock_by_serial ? 'cursor-not-allowed text-slate-400' : 'cursor-pointer text-slate-700']">
                            <input
                                v-model="form.has_unit_conversion"
                                type="checkbox"
                                :disabled="form.manage_stock_by_serial"
                                class="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                            />
                            <span class="whitespace-nowrap text-xs font-semibold">Nhập theo cuộn / thùng</span>
                        </label>
                    </div>

                    <!-- Bảo hành -->
                    <div class="space-y-2 rounded-xl border border-slate-200 bg-white p-3">
                        <span class="block text-xs font-bold text-slate-700">Bảo hành mặc định cho khách</span>
                        <UnitInput
                            v-model="form.warranty_value"
                            v-model:unit="form.warranty_unit"
                            :unit-options="warrantyUnitOptions"
                            type="number" min="0" :max="warrantyMaxValue(form.warranty_unit)" step="1"
                            label="Thời hạn" unit-label="Đơn vị bảo hành"
                            name="product-warranty-value"
                            class="sm:max-w-sm"
                        />
                        <p v-if="Number(form.warranty_value || 0) > 0" class="text-xs text-slate-500">
                            Tương đương {{ Math.min(MAX_WARRANTY_DAYS, Number(form.warranty_value) * warrantyUnitDays(form.warranty_unit)) }} ngày
                        </p>
                        <p v-else class="text-xs italic text-slate-400">(Để trống nếu không bảo hành)</p>
                        <p class="text-[11px] leading-snug text-slate-400">Chỉ là gợi ý, tự điền khi nhập hàng. Khi bán ưu tiên bảo hành ghi ở phiếu nhập.</p>
                        <span v-if="form.errors.warranty_days" class="block text-[11px] text-red-600">{{ form.errors.warranty_days }}</span>
                    </div>
                </div>

                <!-- Quy đổi đơn vị -->
                <div
                    v-if="form.has_unit_conversion"
                    class="grid items-end gap-3 rounded-xl border border-slate-200 bg-white p-3 md:grid-cols-[minmax(180px,1fr)_minmax(110px,0.55fr)_auto]"
                    :class="{ 'opacity-50': form.manage_stock_by_serial }"
                >
                    <FloatingSelect
                        v-model="form.conversion_unit_id"
                        :options="conversionUnitOptions"
                        label="Đơn vị nhập"
                        name="product-conversion-unit"
                        option-label="name"
                        option-value="id"
                        placeholder-text="Chọn đơn vị nhập"
                        create-label="Thêm đơn vị"
                        create-in-list
                        input-class="!rounded-xl"
                        :disabled="form.manage_stock_by_serial"
                        :error="form.errors.conversion_unit_id"
                        @create="openReferenceCreate('unit', '', 'conversion')"
                    />

                    <FloatingInput
                        v-model.number="form.conversion_factor"
                        type="number"
                        min="2"
                        label="Số lượng"
                        input-class="!rounded-xl"
                        :error="form.errors.conversion_factor"
                        :disabled="form.manage_stock_by_serial"
                    />

                    <div class="pb-2 text-sm font-bold text-slate-700">
                        1 {{ selectedImportUnitName }} = {{ form.conversion_factor || 0 }} {{ selectedUnitName }}
                    </div>
                </div>

                <p v-if="form.manage_stock_by_serial" class="rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-[11px] text-amber-700">
                    Lưu ý: Sản phẩm IMEI sẽ yêu cầu quét mã IMEI riêng khi nhập kho và tạo hóa đơn bán lẻ.
                </p>
            </section>

            <!-- ========================= -->
            <!-- 3. GIÁ CHUNG -->
            <!-- ========================= -->
            <section class="space-y-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2">
                    <div class="flex items-center gap-2">
                        <div class="h-4 w-2 rounded-full bg-emerald-500"></div>
                        <h3 class="text-sm font-bold uppercase tracking-wide text-slate-800">3. Giá chung</h3>
                    </div>
                    <span v-if="form.variants.length" class="rounded-md bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-800">
                        Biến thể mới tự lấy giá chung, chỉnh giá riêng ở bảng mục 4 bên dưới
                    </span>
                </div>

                <div v-if="form.has_unit_conversion" class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                    <span class="font-semibold text-slate-700">Nhập giá theo:</span>
                    <label class="inline-flex cursor-pointer items-center gap-2">
                        <input :checked="priceUnitBasis === 'base'" type="radio" value="base" name="product-price-unit-basis" class="text-blue-600 focus:ring-blue-500" @change="changePriceUnitBasis('base')" />
                        <span>Đơn vị cơ sở ({{ selectedUnitName }})</span>
                    </label>
                    <label class="inline-flex cursor-pointer items-center gap-2">
                        <input :checked="priceUnitBasis === 'conversion'" type="radio" value="conversion" name="product-price-unit-basis" class="text-blue-600 focus:ring-blue-500" @change="changePriceUnitBasis('conversion')" />
                        <span>Đơn vị quy đổi ({{ selectedImportUnitName }})</span>
                    </label>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <FloatingInput
                        v-model="form.cost_price"
                        :label="`Giá vốn / ${priceUnitBasis === 'conversion' ? selectedImportUnitName : selectedUnitName}`"
                        type="number"
                        format-thousands
                        input-class="!rounded-xl"
                        :error="form.errors.cost_price"
                    />

                    <FloatingInput
                        v-model="form.sell_price"
                        :label="`Giá bán / ${priceUnitBasis === 'conversion' ? selectedImportUnitName : selectedUnitName}`"
                        type="number"
                        format-thousands
                        input-class="!rounded-xl"
                        :error="form.errors.sell_price"
                    />
                </div>
            </section>

            <!-- ========================= -->
            <!-- 4. THUỘC TÍNH & BIẾN THỂ -->
            <!-- ========================= -->
            <section class="space-y-4 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2">
                    <div class="flex items-center gap-2">
                        <div class="h-4 w-2 rounded-full bg-purple-600"></div>
                        <h3 class="text-sm font-bold uppercase tracking-wide text-slate-800">4. Quản lý thuộc tính &amp; Biến thể</h3>
                    </div>

                    <!-- Toggle (vẫn là checkbox v-model="showVariants") -->
                    <label class="relative flex cursor-pointer items-center gap-3">
                        <span class="text-xs font-semibold text-slate-700">Có biến thể</span>
                        <input v-model="showVariants" type="checkbox" class="peer sr-only" />
                        <span class="relative inline-flex h-6 w-11 shrink-0 rounded-full bg-slate-300 transition-colors duration-200 after:absolute after:left-0.5 after:top-0.5 after:h-5 after:w-5 after:rounded-full after:bg-white after:shadow after:transition-transform after:duration-200 after:content-[''] peer-checked:bg-blue-600 peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-blue-500/40"></span>
                    </label>
                </div>

                <p v-if="!form.variants.length" class="rounded-xl border border-dashed border-slate-200 bg-slate-50 px-3 py-4 text-center text-xs text-slate-500">
                    Bật công tắc "Có biến thể" để cấu hình thuộc tính (màu sắc, dung lượng...) và tạo danh sách biến thể.
                </p>

                <!-- DANH SÁCH THUỘC TÍNH -->
                <div v-if="form.variants.length" class="space-y-5">
                    <div class="space-y-3">
                        <div class="flex items-center justify-end gap-3">
                            <button type="button" class="inline-flex items-center gap-1 text-xs font-semibold text-blue-600 hover:text-blue-700" @click="openAttrDropdown(0)"><Plus :size="14" />Thêm nhóm thuộc tính</button>
                        </div>

                        <div v-for="(v, i) in form.variants" :key="v.id || i" class="space-y-3">
                            <div v-for="(attr, i2) in v.attributes" :key="attr.id || attr.name" class="relative space-y-2 rounded-xl border border-slate-200 bg-slate-50/50 p-3">
                                <div class="flex items-center justify-between gap-3">
                                    <input v-if="isEditingAttr(i, i2)" v-model="editingAttr.text" class="attr-inline-edit h-8 min-w-0 flex-1 rounded-lg border border-blue-400 bg-white px-2 text-sm font-bold text-slate-800 outline-none ring-2 ring-blue-100" @keydown.enter.prevent="commitEditAttr" @keydown.esc.prevent="cancelEditAttr" @blur="commitEditAttr" />
                                    <button v-else type="button" class="rounded-md px-1 text-left text-sm font-bold text-slate-800 hover:bg-white hover:text-blue-700" title="Bấm để sửa tên nhóm" @click="startEditAttr(i, i2)">{{ attr.name }}</button>
                                    <button type="button" class="rounded-lg p-1.5 text-slate-400 transition hover:bg-red-50 hover:text-red-600" title="Xóa nhóm" aria-label="Xóa nhóm" @click="removeAttribute(v, i2)"><Trash2 :size="16" /></button>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <template v-for="(val, idx) in attr.value" :key="idx">
                                        <input v-if="isEditingAttr(i, i2, idx)" v-model="editingAttr.text" class="attr-inline-edit h-9 w-32 rounded-md border border-blue-400 bg-white px-2 text-sm font-medium text-blue-700 outline-none ring-2 ring-blue-100" @keydown.enter.prevent="commitEditAttr" @keydown.esc.prevent="cancelEditAttr" @blur="commitEditAttr" />
                                        <TagBadge v-else :label="val" removable size="lg" color="blue" class="cursor-text" title="Bấm để sửa" @click="startEditAttr(i, i2, idx)" @remove="attr.value.splice(idx, 1)" />
                                    </template>
                                    <div class="relative" :ref="el => setDropdownRef(el, 'value', i, i2)">
                                        <input
                                            :value="pendingValueDrafts[valueDraftKey(i, attr)] || ''"
                                            class="h-8 w-36 rounded-lg border border-slate-200 bg-white px-3 text-xs outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                                            placeholder="Thêm giá trị..."
                                            @focus="openValueDropdown(i, i2)"
                                            @input="e => { pendingValueDrafts[valueDraftKey(i, attr)] = e.target.value; if (dropdown.type === 'value' && dropdown.variantIndex === i && dropdown.attrIndex === i2) dropdown.keyword = e.target.value }"
                                            @keydown="e => { if (e.key === ',') { e.preventDefault(); addAttrValue(attr, e.target.value, i, i2); return }; handleKeyDown(e, attr, i, i2) }"
                                            @blur="closeDropdown('value', i, i2)"
                                        />
                                        <div v-if="dropdown.type === 'value' && dropdown.variantIndex === i && dropdown.attrIndex === i2 && suggestions.length" class="absolute z-20 mt-1 max-h-40 w-56 overflow-auto rounded-lg border border-slate-200 bg-white shadow-lg">
                                            <div v-for="(item, idx) in suggestions" :key="item + '-' + idx" class="suggestion-item cursor-pointer px-3 py-2 text-sm hover:bg-slate-50" @mousedown.prevent="selectSuggestion(item)">{{ item }}</div>
                                        </div>
                                    </div>
                                    <button type="button" class="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-200 text-slate-700 hover:bg-slate-300" aria-label="Thêm giá trị" @click="addAttrValue(attr, pendingValueDrafts[valueDraftKey(i, attr)] || '', i, i2)"><Plus :size="16" /></button>
                                </div>
                            </div>

                            <div v-if="addingAttributeFor[variantDraftKey(i)]" class="flex items-start gap-2" :ref="el => setDropdownRef(el, 'attr', i)">
                              <div class="relative min-w-0 flex-1">
                                <input :id="'attr-input-' + i" :value="pendingAttributeDrafts[variantDraftKey(i)] || ''" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100" placeholder="Nhập hoặc chọn nhóm thuộc tính..." @focus="openAttrDropdown(i)" @input="e => { pendingAttributeDrafts[variantDraftKey(i)] = e.target.value; dropdown.type = 'attr'; dropdown.variantIndex = i; dropdown.keyword = e.target.value }" @keydown="e => handleKeyDown(e, null, i)" @blur="e => handleAttributeInputBlur(i, e)" />
                                <div v-if="dropdown.type === 'attr' && dropdown.variantIndex === i && suggestions.length" class="absolute z-10 mt-1 max-h-40 w-full overflow-auto rounded-lg border border-slate-200 bg-white shadow-lg">
                                    <div v-for="(item, idx) in suggestions" :key="idx" :class="['cursor-pointer px-3 py-2 text-sm', idx === activeIndex ? 'bg-blue-100' : 'hover:bg-slate-50']" @mousedown.prevent="selectSuggestion(item)">{{ item }}</div>
                                </div>
                              </div>
                              <!-- Nút thêm nhóm thuộc tính: dùng khi không bấm Enter (bàn phím điện thoại) -->
                              <button
                                  type="button"
                                  class="inline-flex h-10 shrink-0 items-center gap-1 rounded-xl bg-blue-600 px-3 text-xs font-bold text-white transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-40"
                                  :disabled="!String(pendingAttributeDrafts[variantDraftKey(i)] || '').trim()"
                                  aria-label="Thêm nhóm thuộc tính"
                                  @mousedown.prevent
                                  @click="createAttribute(pendingAttributeDrafts[variantDraftKey(i)] || '', i)"
                              ><Plus :size="16" />Thêm</button>
                            </div>
                        </div>
                    </div>

                    <!-- MA TRẬN BIẾN THỂ -->
                    <div class="space-y-2 pt-1">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2">
                                <span class="text-xs font-bold uppercase tracking-wider text-slate-700">Danh sách biến thể</span>
                                <span class="rounded-full bg-blue-100 px-2 py-0.5 text-xs font-bold text-blue-700">{{ variantPreviewRows.length }} mẫu</span>
                            </div>
                        </div>

                        <div v-if="variantPreviewRows.length" class="overflow-hidden rounded-xl border border-slate-200 shadow-sm">
                            <div class="max-h-72 overflow-auto">
                                <table class="m-cards w-full min-w-[760px] text-left text-xs">
                                    <thead class="sticky top-0 z-10 border-b border-slate-200 bg-slate-100 font-bold text-slate-700">
                                        <tr>
                                            <th class="p-3">Biến thể</th>
                                            <th class="p-3">SKU riêng</th>
                                            <th class="w-32 p-3">Giá vốn (đ)</th>
                                            <th class="w-32 p-3">Giá bán (đ)</th>
                                            <th class="w-20 p-3 text-right">Tồn kho</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 bg-white">
                                        <tr v-for="row in variantPreviewRows" :key="row.key" class="transition hover:bg-slate-50">
                                            <td class="p-3 font-bold text-slate-800"><span class="mr-2 inline-block h-2 w-2 rounded-full bg-blue-500"></span>{{ row.label }}</td>
                                            <td class="p-3"><input v-model="variantOverrideFor(row).sku" class="h-8 w-full min-w-[10rem] rounded border border-slate-200 bg-slate-50 px-2 font-mono text-xs focus:border-blue-500 focus:bg-white focus:outline-none focus:ring-1 focus:ring-blue-500" placeholder="Tự tạo khi lưu" /></td>
                                            <td class="p-3"><FloatingInput v-model.number="variantOverrideFor(row).cost_price" label="Giá vốn" :floating-label="false" format-thousands input-class="!h-8 !rounded !px-2 !py-0 !text-right !text-xs" /></td>
                                            <td class="p-3"><FloatingInput v-model.number="variantOverrideFor(row).sell_price" label="Giá bán" :floating-label="false" format-thousands input-class="!h-8 !rounded !px-2 !py-0 !text-right !text-xs !font-semibold !text-emerald-600" /></td>
                                            <td class="p-3 text-right font-semibold text-slate-600">{{ variantOverrideFor(row).stock || 0 }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <p v-else class="rounded-xl border border-dashed border-slate-300 bg-white px-3 py-4 text-center text-xs text-slate-500">Mỗi nhóm cần ít nhất một giá trị để tạo biến thể.</p>
                    </div>
                </div>
            </section>

        </div>

        <!-- FOOTER -->
        <template #footer>
            <div class="-mx-4 -my-3 flex items-center justify-between gap-3 bg-white px-6 py-4 shadow-lg">
                <div class="text-xs text-slate-500">
                    <span v-if="showVariants && variantPreviewRows.length">Tổng số biến thể: <strong class="font-bold text-blue-600">{{ variantPreviewRows.length }}</strong> mẫu</span>
                    
                </div>

                <div class="flex items-center gap-3">
                    <button
                        type="button"
                        class="rounded-xl border border-slate-200 px-5 py-2.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-100 focus:outline-none"
                        @click="closeModal()"
                    >
                        Hủy
                    </button>

                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-xl bg-blue-600 px-6 py-2.5 text-xs font-semibold text-white shadow-lg shadow-blue-500/20 transition hover:bg-blue-700 focus:outline-none disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="form.processing"
                        @click="submit"
                    >
                        {{ form.processing ? 'Đang lưu...' : 'Lưu' }}
                    </button>
                </div>
            </div>
        </template>

    </BaseModal>

    <ReferenceCreateModal
        v-if="referenceModal.type"
        :type="referenceModal.type"
        :initial-name="referenceModal.initialName"
        :category-id="form.category_id"
        :category-name="selectedCategoryName"
        @close="closeReferenceCreate"
        @created="handleReferenceCreated"
    />

</template>


<style scoped>
.btn-green {
    @apply px-4 py-2 bg-green-600 text-white rounded hover:bg-green-700;
}
.btn-gray {
    @apply px-4 py-2 bg-gray-200 rounded;
}

</style>
