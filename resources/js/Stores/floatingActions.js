// Gom các nút chức năng của từng trang vào nút nổi (FloatingActions).
//
// - AdminLayout gọi useFloatingActionsHost()  -> báo "có nút nổi", các trang thôi hiện nút tại chỗ.
// - ListToolbar / PageHeader / PageActions gọi useFloatingActionsSource() -> đăng ký slot nút của trang.
// - FloatingActions đọc floatingActionEntries và vẽ lại các slot đó trong menu của nút nổi.
// Trang nào không có nút chức năng thì không đăng ký gì, nút nổi tự ẩn. Rời trang thì tự gỡ đăng ký.
import { computed, markRaw, onBeforeUnmount, ref, shallowRef, useSlots } from 'vue'

const hostCount = ref(0)
const entries = shallowRef([])

export const floatingActionEntries = entries
export const hasFloatingActionsHost = computed(() => hostCount.value > 0)

// Gọi trong setup của layout. Tăng ngay lúc setup (không đợi onMounted) để lần vẽ đầu của trang
// không kịp hiện nút tại chỗ rồi mới biến mất.
export function useFloatingActionsHost() {
    hostCount.value++
    onBeforeUnmount(() => { hostCount.value = Math.max(0, hostCount.value - 1) })
}

// Gọi trong setup của component có slot nút chức năng. Trả về { floated }:
// floated = true  -> nút đang nằm trong nút nổi, component KHÔNG vẽ slot tại chỗ nữa.
// floated = false -> không có nút nổi (layout khác) -> vẽ tại chỗ như bình thường.
export function useFloatingActionsSource(slotName = 'actions') {
    const slots = useSlots()
    const entry = markRaw({
        id: Symbol('floating-actions'),
        render: () => slots[slotName]?.() ?? [],
    })

    entries.value = [...entries.value, entry]
    onBeforeUnmount(() => {
        entries.value = entries.value.filter((item) => item !== entry)
    })

    return { floated: hasFloatingActionsHost }
}

// Menu điều hướng bên trái (điện thoại) đang mở: nút nổi dạt sang mép phải và nằm trên lớp phủ để không bị che.
export const navMenuOpen = ref(false)
