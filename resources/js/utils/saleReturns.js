// Thông tin đổi / trả của hóa đơn (máy chủ gắn ở sale.returns).
export const saleReturns = (sale) => sale?.returns || []

export const returnLabel = (doc) => (doc.type === 'exchange' ? 'Đổi hàng' : 'Trả hàng')

// Nhãn ngắn cho danh sách hóa đơn: "Có đổi hàng", "Có trả hàng" hoặc "Có đổi trả".
export const returnBadge = (sale) => {
    const types = new Set(saleReturns(sale).map(doc => doc.type))
    if (!types.size) return ''
    if (types.size > 1) return 'Có đổi trả'
    return types.has('exchange') ? 'Có đổi hàng' : 'Có trả hàng'
}

// Ghi chú ngay dưới dòng sản phẩm: "Đã đổi 1", "Đã trả 2".
export const itemReturnNotes = (sale, item) => {
    const totals = {}
    saleReturns(sale).forEach(doc => (doc.items || []).forEach(row => {
        if (Number(row.sale_item_id) !== Number(item.id)) return
        const label = doc.type === 'exchange' ? 'Đã đổi' : 'Đã trả'
        totals[label] = (totals[label] || 0) + Number(row.quantity || 0)
    }))
    return Object.entries(totals).map(([label, quantity]) => `${label} ${quantity}`)
}
