// Nhãn, màu và tiện ích dùng chung cho trang Chi phí cửa hàng.
export const categoryLabels = {
    electricity: 'Điện',
    water: 'Nước',
    rent: 'Thuê nhà',
    internet: 'Internet, dịch vụ',
    salary: 'Lương, nhân sự',
    tax: 'Thuế, phí',
    other: 'Chi phí khác',
    utilities: 'Điện, nước (cũ)',
    supplies: 'Văn phòng phẩm (cũ)',
}

export const categoryBadge = {
    electricity: 'bg-amber-50 text-amber-700 border-amber-200/70',
    water: 'bg-sky-50 text-sky-700 border-sky-200/70',
    rent: 'bg-indigo-50 text-indigo-700 border-indigo-200/70',
    internet: 'bg-purple-50 text-purple-700 border-purple-200/70',
    salary: 'bg-emerald-50 text-emerald-700 border-emerald-200/70',
    tax: 'bg-rose-50 text-rose-700 border-rose-200/70',
    other: 'bg-slate-100 text-slate-700 border-slate-200/80',
    utilities: 'bg-amber-50 text-amber-700 border-amber-200/70',
    supplies: 'bg-slate-100 text-slate-700 border-slate-200/80',
}

// Nội dung chi gợi ý theo loại + tháng của ngày ghi nhận ("Tiền điện tháng 12/2026"). Loại "khác" để trống.
const descriptionPrefix = {
    electricity: 'Tiền điện',
    water: 'Tiền nước',
    rent: 'Tiền thuê nhà',
    internet: 'Cước internet',
    salary: 'Lương nhân viên',
    tax: 'Thuế, phí',
}
export const defaultDescription = (category, date) => {
    const prefix = descriptionPrefix[category]
    const m = String(date || '').match(/^(\d{4})-(\d{2})/)
    if (!prefix) return ''
    return m ? `${prefix} tháng ${Number(m[2])}/${m[1]}` : prefix
}

export const paymentLabels = { cash: 'Tiền mặt', bank: 'Chuyển khoản', card: 'Ví / Thẻ' }

export const meterCategories = ['electricity', 'water']
export const isMeterCategory = category => meterCategories.includes(category)
export const meterUnit = category => (category === 'water' ? 'm³' : 'kWh')

// Ngày hôm nay theo giờ máy (toISOString lệch múi giờ nên không dùng).
export const localToday = () => {
    const d = new Date()
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

export const num = value => Number(String(value ?? '').replace(/[^\d.-]/g, '')) || 0
export const fmtNum = value => new Intl.NumberFormat('vi-VN').format(Number(value) || 0)
export const fmtDay = (value) => {
    const m = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})/)
    return m ? `${m[3]}/${m[2]}/${m[1]}` : ''
}

// "1.358 → 1.420 kWh (62 kWh × 3.500 ₫)" từ các cột công tơ của phiếu chi.
export const meterDetail = (row, formatMoney) => {
    if (row.meter_new_index === null || row.meter_new_index === undefined || row.meter_new_index === '') return ''
    const unit = meterUnit(row.category)
    const oldIdx = Number(row.meter_old_index) || 0
    const newIdx = Number(row.meter_new_index) || 0
    return `${fmtNum(oldIdx)} → ${fmtNum(newIdx)} ${unit} (${fmtNum(Math.max(0, newIdx - oldIdx))} ${unit} × ${formatMoney(row.unit_price)})`
}
