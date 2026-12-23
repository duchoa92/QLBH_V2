// Tên hiển thị trong phần mềm: "Họ tên (biệt hiệu)". Biệt hiệu chỉ để gợi nhớ, KHÔNG dùng cho hóa đơn / chứng từ in.
export const customerNickname = (customer) => String(customer?.nickname ?? '').trim()

export const customerDisplayName = (customer, fallback = '') => {
    const name = String(customer?.full_name ?? customer?.name ?? '').trim() || fallback
    const nickname = customerNickname(customer)
    return nickname ? `${name} (${nickname})` : name
}
