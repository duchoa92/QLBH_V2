// Gợi ý số liệu kiểm kê tiền để người dùng chỉ cần chỉnh lại, không phải nhập từ đầu.

export const sumDenominations = (denominations, counts) =>
    denominations.reduce((sum, value) => sum + value * Number(counts?.[value] || 0), 0)

// Tách một số tiền thành số tờ theo mệnh giá (ưu tiên tờ lớn).
export const greedyDenominations = (denominations, amount) => {
    let rest = Math.max(0, Math.round(Number(amount) || 0))
    const result = {}
    for (const value of [...denominations].sort((a, b) => b - a)) {
        result[value] = Math.floor(rest / value)
        rest -= result[value] * value
    }
    return result
}

// Đầu ca: lấy theo lần kiểm kê gần nhất (cuối ca trước). Không có thì để 0.
export const prefillOpening = (denominations, accounts, last) => {
    const empty = Object.fromEntries(denominations.map(value => [value, 0]))
    if (!last) return { counts: empty, balances: Object.fromEntries(accounts.map(key => [key, 0])), cashAmount: 0, detail: false }
    const saved = last.closing_denominations || {}
    const savedTotal = sumDenominations(denominations, saved)
    const closing = Number(last.closing_amount || 0)
    const counts = savedTotal > 0
        ? Object.fromEntries(denominations.map(value => [value, Number(saved[value] || 0)]))
        : (closing > 0 ? greedyDenominations(denominations, closing) : empty)
    const balances = Object.fromEntries(accounts.map(key => [key, Number(last.closing_bank_balances?.[key] || 0)]))
    return { counts, balances, cashAmount: closing, detail: sumDenominations(denominations, counts) > 0 }
}

// Cuối ca: chỉ điền lại bảng kê đầu ca, không tự cộng tiền thu/chi trong ca. Người dùng đếm và nhập số thực tế.
export const prefillClosing = (denominations, shift) =>
    Object.fromEntries(denominations.map(value => [value, Number(shift?.opening_denominations?.[value] || 0)]))
