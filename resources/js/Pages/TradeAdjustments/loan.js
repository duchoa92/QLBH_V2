import axios from 'axios'

// Dùng chung cho các màn hình vay / mượn.
export const variantLabel = (variant) => {
    if (!variant) return ''
    if (variant.label) return variant.label
    const attrs = Object.values(variant.attributes || {}).filter(v => ['string', 'number'].includes(typeof v) && v !== '')
    return attrs.join(' · ') || variant.sku || `Biến thể #${variant.id}`
}

export const isImeiProduct = (product) => !!(product?.manage_stock_by_serial || product?.product_type === 'imei')

export const splitCodes = (text) => String(text || '').split(/[\n,;\t]+/).map(c => c.trim()).filter(Boolean)

// Lấy đầy đủ thông tin sản phẩm (biến thể, tồn) từ ô tìm kiếm chung.
export async function fetchProductOption(product) {
    if (!product) return null
    const { data } = await axios.get(route('trade-adjustments.lookup'), { params: { q: product.sku || product.name, scope: 'product', with_imei_products: 1 } })
    return data.find(o => Number(o.product_id) === Number(product.id)) || null
}

export async function fetchImeis(productId) {
    const { data } = await axios.get(route('trade-adjustments.product-imeis', productId))
    return data
}
