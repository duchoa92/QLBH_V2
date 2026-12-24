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

// Cuối ca: ước tính từ bảng kê đầu ca + tiền thu/chi trong ca (expected_cash). Phần chênh được cộng/trừ vào số tờ đầu ca.
export const estimateClosing = (denominations, shift) => {
    const expected = Math.max(0, Math.round(Number(shift?.expected_cash || 0)))
    const opening = Object.fromEntries(denominations.map(value => [value, Number(shift?.opening_denominations?.[value] || 0)]))
    const openingTotal = sumDenominations(denominations, opening)
    if (openingTotal <= 0) return greedyDenominations(denominations, expected)

    let delta = expected - openingTotal
    const counts = { ...opening }
    if (delta >= 0) {
        const added = greedyDenominations(denominations, delta)
        denominations.forEach(value => { counts[value] += added[value] })
        return counts
    }
    // Chi ra nhiều hơn thu: bớt dần từ tờ nhỏ nhất đủ trả, rồi tờ lớn hơn.
    let need = -delta
    for (const value of [...denominations].sort((a, b) => a - b)) {
        while (need > 0 && counts[value] > 0 && need >= value) {
            counts[value] -= 1
            need -= value
        }
    }
    if (need > 0) {
        // Còn dư lẻ nhỏ hơn mệnh giá: đổi một tờ lớn gần nhất rồi tách lại cho khớp số tiền kỳ vọng.
        return greedyDenominations(denominations, expected)
    }
    return counts
}
