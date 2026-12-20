<script setup>
import { Fragment, computed, h, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { ArrowLeftRight, ArrowUpDown, GripHorizontal, LayoutGrid, Pin, PinOff, X } from 'lucide-vue-next'
import { floatingActionEntries, navMenuOpen } from '@/Stores/floatingActions'
import { useModal } from '@/Stores/modal'
import { globalSearchDialogOpen } from '@/Stores/globalSearch'

/*
 * NÚT NỔI CHỨC NĂNG
 *  - Dạng nút tròn (mặc định): bấm -> các nút (có CHỮ) xòe thành cung tròn bao quanh nút, về phía trong màn hình.
 *    Chức năng dùng nhiều nhất / gần nhất nằm ngay ngang tầm nút -> lặp lại một thao tác chỉ cần 2 chạm.
 *    Nút ghim chỉ là một icon nhỏ gắn cạnh nút tròn.
 *  - Dạng ghim (cố định): thanh nút luôn hiện, xếp NGANG hoặc DỌC tùy chọn. Vài giây không dùng -> chỉ còn icon.
 *  - Làm xong một tác vụ (đóng hộp thoại / trang tải xong): nút tự hiện dạng icon vài giây, riêng chức năng vừa dùng
 *    hiện cả chữ để bấm lại ngay; không thao tác thêm thì tự ẩn.
 *  - Không vướng: tự thu vào mép khi lâu không dùng / cuộn trang, đóng khi cuộn, ẩn khi có hộp thoại hoặc đang gõ.
 *  - Trên điện thoại: nút luôn nằm trong vùng nhìn thấy (visualViewport), bàn phím bật lên thì nút tự dời lên trên bàn phím.
 */

const POS_KEY = 'qlbh-floating-actions-pos'
const PIN_KEY = 'qlbh-floating-actions-pinned'
const ORI_KEY = 'qlbh-floating-actions-orientation'
const USAGE_KEY = 'qlbh-floating-actions-usage'
const SIDE_KEY = 'qlbh-floating-actions-side'
const SIZE = 52           // đường kính nút tròn (px)
const ITEM_H = 32         // chiều cao mỗi nút khi xòe quanh nút tròn (px)
const EDGE = 10           // khoảng cách tối thiểu tới mép màn hình
const DRAG_THRESHOLD = 6  // kéo quá ngần này px mới tính là "di chuyển" chứ không phải bấm
const IDLE_MS = 4000      // không tác động ngần này -> thu về icon / thu vào mép
const PEEK_MS = 3500      // sau khi xong tác vụ: hiện icon ngần này rồi ẩn lại
const SCROLL_STEP = 8     // vuốt trang quá ngần này px mới tính là đang cuộn lên/xuống

const open = ref(false)
const pinned = ref(false)
const orientation = ref('v')      // 'v' = xếp dọc, 'h' = xếp ngang (khi ghim)
const hasContent = ref(false)
const pos = ref(null)             // { x, y } góc trên-trái; null = vị trí mặc định
const side = ref('r')             // mép đang bám: 'l' | 'r' (luôn sát mép, tự tính lại khi độ rộng đổi)
const dragging = ref(false)
const rootRef = ref(null)
const popupRef = ref(null)
const panelRef = ref(null)

/* Trạng thái "thông minh" */
const idle = ref(false)           // lâu không dùng
const peeking = ref(false)        // đang hiện icon tạm thời (vừa xong tác vụ, hoặc đang rê chuột vào nút tròn)
let hovering = false              // peek do rê chuột: giữ nguyên khi chuột còn ở trên nút, rời đi mới đếm giờ ẩn
let hoverLeaveTimer = null
let hoverBlocked = false          // vừa bấm đóng/chọn nút: chưa peek lại cho tới khi chuột rời khỏi nút
const scrolledAway = ref(false)   // đang cuộn trang xuống
const typing = ref(false)         // đang gõ trên màn hình cảm ứng (bàn phím ảo đang bật)
const modalState = useModal()
const page = usePage()
// Vùng nhìn thấy thật sự (đã trừ bàn phím ảo): trên điện thoại bàn phím che mất một phần màn hình.
const view = reactive({ left: 0, top: 0, w: 1024, h: 768 })
const updateView = () => {
    const vv = window.visualViewport
    view.left = vv ? vv.offsetLeft : 0
    view.top = vv ? vv.offsetTop : 0
    view.w = vv ? vv.width : window.innerWidth
    view.h = vv ? vv.height : window.innerHeight
}
const ringDir = ref(-1)           // -1: nút xòe sang trái (nút đang ở nửa phải màn hình), 1: sang phải

// Vẽ lại các slot nút của trang hiện tại (ListToolbar / PageHeader / PageActions đã đăng ký).
const ActionsRenderer = () => floatingActionEntries.value.map((entry) => h(Fragment, { key: entry.id }, entry.render()))

const clamp = (value, min, max) => Math.min(Math.max(value, min), Math.max(min, max))

const ringVisible = computed(() => !pinned.value && (open.value || peeking.value))
const compact = computed(() => pinned.value && (idle.value || peeking.value)) // ghim + chỉ hiện icon
const iconOnly = computed(() => (pinned.value ? compact.value : peeking.value && !open.value)) // chỉ hiện icon
const flat = computed(() => !pinned.value || compact.value)                  // trải phẳng menu con (vòng tròn / thanh icon)
const horizontal = computed(() => pinned.value && orientation.value === 'h')

// Kích thước hiện tại của khối nổi: nút tròn cố định, còn dạng ghim thì đo thực tế.
const size = () => {
    if (pinned.value && rootRef.value) {
        const rect = rootRef.value.getBoundingClientRect()
        if (rect.width) return { w: rect.width, h: rect.height }
    }
    return { w: SIZE, h: SIZE }
}

const clampPos = (p, s = size()) => ({
    x: clamp(p.x, view.left + EDGE, view.left + view.w - s.w - EDGE),
    y: clamp(p.y, view.top + EDGE, view.top + view.h - s.h - EDGE),
})

const defaultPos = () => clampPos({
    x: view.left + view.w - SIZE - 16,
    y: view.top + view.h - SIZE - 88,
}, { w: SIZE, h: SIZE })

const readJson = (key) => {
    try { return JSON.parse(localStorage.getItem(key) || 'null') } catch { return null }
}
const writeJson = (key, value) => {
    try { localStorage.setItem(key, JSON.stringify(value)) } catch { /* bỏ qua */ }
}

// Ẩn hẳn khi đang có hộp thoại / ô tìm kiếm toàn hệ thống / bàn phím ảo, để không vướng.
const suppressed = computed(() => modalState.modals.length > 0 || globalSearchDialogOpen.value)

// Thu vào mép: nút tròn trượt nửa ra ngoài màn hình; thanh ghim chỉ mờ đi.
// Đang gõ phím (bàn phím ảo bật) cũng thu gọn: nút vẫn hiện, nằm trên bàn phím nhưng không che ô đang nhập.
const docked = computed(() => !open.value && !peeking.value && !dragging.value && (idle.value || scrolledAway.value || typing.value))

// Vị trí hiển thị: luôn nằm trong vùng nhìn thấy. Không ghi đè vị trí đã lưu nên bàn phím tắt đi là nút về chỗ cũ.
// Khi không kéo: luôn bám sát mép đã chọn theo độ rộng HIỆN TẠI của khối (thanh ghim thu gọn / mở rộng / đổi hướng
// đều không làm nó trôi vào giữa màn hình). Đang mở menu điều hướng (bên trái) thì dạt sang mép phải để không bị che.
const effectiveSide = computed(() => (navMenuOpen.value ? 'r' : side.value))
const shownPos = computed(() => {
    if (!pos.value) return null
    const s = size()
    const p = clampPos(pos.value, s)
    if (dragging.value) return p
    return { x: effectiveSide.value === 'l' ? view.left + EDGE : view.left + view.w - s.w - EDGE, y: p.y }
})

const dockTransform = () => {
    const p = shownPos.value || defaultPos()
    const onLeft = p.x + SIZE / 2 < view.left + view.w / 2
    const dx = onLeft ? -(p.x - view.left + SIZE * 0.55) : view.left + view.w - (p.x + SIZE) + SIZE * 0.55
    return `translateX(${Math.round(dx)}px)`
}

const rootStyle = computed(() => {
    const sp = shownPos.value || defaultPos()
    const placeAt = { left: `${sp.x}px`, top: `${sp.y}px` }
    const base = pinned.value ? placeAt : { ...placeAt, width: `${SIZE}px`, height: `${SIZE}px` }
    return {
        ...base,
        transition: dragging.value ? 'none' : 'transform .25s ease, opacity .25s ease, top .2s ease, left .2s ease',
        opacity: docked.value ? 0.55 : 1,
        transform: docked.value && !pinned.value ? dockTransform() : 'none',
    }
})

const buttonTitle = computed(() => (open.value ? 'Đóng' : 'Chức năng (kéo để di chuyển)'))

// Phía hiện tên (tooltip) của từng nút: hướng vào giữa màn hình để không bị cắt.
const tipSide = computed(() => {
    const p = shownPos.value || defaultPos()
    const s = size()
    if (horizontal.value) return p.y + s.h / 2 > view.top + view.h / 2 ? 't' : 'b'
    return p.x + s.w / 2 > view.left + view.w / 2 ? 'l' : 'r'
})

const popupClass = computed(() => {
    if (pinned.value) {
        return ['floating-actions__popup--pinned flex w-max max-w-[calc(100vw-1.25rem)]', horizontal.value ? 'flex-row items-center' : 'flex-col']
    }
    return ['floating-actions__popup--ring absolute left-1/2 top-1/2 h-0 w-0', ringVisible.value ? 'is-open' : 'is-closed']
})

const popupStateClass = computed(() => [
    flat.value ? 'is-flat' : '',
    iconOnly.value ? 'is-icons' : '',
    peeking.value && !open.value ? 'is-peek' : '',
])

const popupStyle = computed(() => (pinned.value ? undefined : { '--fab-dir': String(ringDir.value) }))

const panelClass = computed(() => {
    if (!pinned.value) return 'contents'
    if (compact.value) return ['flex gap-1 p-1', horizontal.value ? 'flex-row items-center' : 'flex-col items-stretch']
    return horizontal.value
        ? 'flex flex-row flex-wrap items-center gap-1.5 p-1.5 max-w-[calc(100vw-5rem)]'
        : 'flex flex-col items-stretch gap-1 overflow-y-auto px-1.5 pb-1.5 max-h-[calc(100dvh-6rem)]'
})

/* ---------- Tự thu về / hiện lại theo thao tác ---------- */
let idleTimer = null
let peekTimer = null

const wake = () => {
    idle.value = false
    clearTimeout(idleTimer)
    idleTimer = setTimeout(() => { idle.value = true }, IDLE_MS)
    if (peeking.value && !hovering) schedulePeekEnd() // còn thao tác thì kéo dài thời gian hiện icon
}

const schedulePeekEnd = () => {
    clearTimeout(peekTimer)
    peekTimer = setTimeout(() => {
        peeking.value = false
        idle.value = true // hết giờ hiện icon -> ẩn lại (thu vào mép / thu về icon)
    }, PEEK_MS)
}

const showPeek = () => {
    hovering = false
    peeking.value = true
    scrolledAway.value = false
    schedulePeekEnd()
}

const stopPeek = () => {
    hovering = false
    clearTimeout(hoverLeaveTimer)
    hoverLeaveTimer = null
    peeking.value = false
    clearTimeout(peekTimer)
}

// Rê chuột vào nút tròn: bung nhanh dạng icon, riêng chức năng vừa dùng (hoặc dùng nhiều nhất) hiện cả chữ.
// Bấm vào nút tròn thì mở đầy đủ có chữ. Chuột rời đi (hơi trễ để kịp di vào các nút) thì tự thu lại.
const onHover = (event) => {
    if (event.pointerType !== 'mouse') return
    wake()
    if (hoverLeaveTimer) { // chuột quay lại (vừa lướt qua khe giữa các nút): giữ nguyên, hủy đếm giờ thu
        clearTimeout(hoverLeaveTimer)
        hoverLeaveTimer = null
        hovering = true
        return
    }
    if (pinned.value || open.value || dragging.value || peeking.value || hoverBlocked) return
    hovering = true
    peeking.value = true
    scrolledAway.value = false
    clearTimeout(peekTimer)
}

const onLeave = (event) => {
    if (event.pointerType !== 'mouse') return
    hoverBlocked = false
    if (!hovering) return
    hovering = false
    clearTimeout(hoverLeaveTimer)
    hoverLeaveTimer = setTimeout(() => { hoverLeaveTimer = null; peeking.value = false }, 450)
}

/* ---------- Ghi nhớ chức năng hay dùng (theo từng trang) ---------- */
const usageFor = () => (readJson(USAGE_KEY) || {})[page.component] || {}

const recordUse = (label) => {
    if (!label) return
    const all = readJson(USAGE_KEY) || {}
    const forPage = all[page.component] || {}
    const cur = forPage[label] || { c: 0, t: 0 }
    forPage[label] = { c: cur.c + 1, t: Date.now() }
    all[page.component] = forPage
    writeJson(USAGE_KEY, all)
}

// Có hộp thoại / lớp phủ nào đang mở không (kể cả modal tự dựng trong trang, không qua store modal).
const hasOpenOverlay = () => [...document.querySelectorAll('.fixed.inset-0')].some((el) => (
    !el.classList.contains('pos-root')
    && !el.classList.contains('lg:hidden')
    && el.getAttribute('aria-hidden') !== 'true'
    && el.getClientRects().length > 0
    && getComputedStyle(el).visibility !== 'hidden'
))

/* ---------- Xác định "đã thực hiện xong tác vụ" ---------- */
let awaiting = false // vừa bấm một nút chức năng, đang chờ tác vụ đó kết thúc
let awaitTimer = null

let overlayTimer = null

// Sau khi bấm một nút: chờ hộp thoại (nếu có) mở rồi đóng; không có hộp thoại thì coi là xong sau ~0,7 giây.
const markAwaiting = () => {
    awaiting = true
    clearTimeout(awaitTimer)
    awaitTimer = setTimeout(() => { awaiting = false }, 20000)

    clearInterval(overlayTimer)
    const startedAt = Date.now()
    let sawOverlay = false
    overlayTimer = setInterval(() => {
        if (!awaiting || Date.now() - startedAt > 300000) {
            clearInterval(overlayTimer)
            return
        }
        const busy = hasOpenOverlay() || modalState.modals.length > 0
        if (busy) {
            sawOverlay = true
            awaiting = true
            clearTimeout(awaitTimer)
            awaitTimer = setTimeout(() => { awaiting = false }, 300000) // đang có hộp thoại: giữ chờ tới khi đóng
            return
        }
        if (sawOverlay || Date.now() - startedAt > 700) {
            clearInterval(overlayTimer)
            afterAction()
        }
    }, 300)
}

const afterAction = () => {
    if (!awaiting) return
    awaiting = false
    clearTimeout(awaitTimer)
    showPeek()
}

// Tác vụ mở hộp thoại: xong khi hộp thoại đóng. Tác vụ chuyển trang/tải dữ liệu: xong khi Inertia báo finish.
watch(() => modalState.modals.length, (now, before) => {
    if (before > 0 && now === 0) afterAction()
})
let offFinish = null

/* ---------- Xòe thành cung tròn sát quanh nút (có chữ) ---------- */
// Các nút xếp cách đều theo chiều dọc (không bao giờ chồng nhau dù có chữ), x bám theo đường elip nên trông như
// cung tròn ôm sát nút. Chức năng dùng nhiều/gần nhất nằm sát tầm nút nhất. Nút ghim là icon nhỏ gắn cạnh nút tròn.
const layoutRing = () => {
    const popup = popupRef.value
    if (!popup || pinned.value) return

    const items = [...popup.querySelectorAll('[data-fab-item]:not(summary)')]
    const slotItems = items.filter((el) => !el.classList.contains('floating-actions__pin'))
    const pin = items.find((el) => el.classList.contains('floating-actions__pin'))

    const p = shownPos.value || defaultPos()
    const cx = p.x + SIZE / 2
    const cy = p.y + SIZE / 2
    const dir = cx > view.left + view.w / 2 ? -1 : 1
    ringDir.value = dir

    // Nút ghim: ngay trên (hoặc dưới) nút tròn, phía còn nhiều chỗ hơn.
    pin?.style.setProperty('--pin-y', `${cy > view.top + view.h / 2 ? -44 : 44}px`)

    const n = slotItems.length
    if (!n) return

    const stats = usageFor()
    const score = (el) => stats[el.getAttribute('data-fab-label')] || { c: 0, t: 0 }
    slotItems.sort((a, b) => (score(b).c - score(a).c) || (score(b).t - score(a).t))

    // Khi chỉ hiện icon: nút vừa dùng hiện cả chữ; trang chưa có lịch sử thì nút dùng nhiều nhất / đầu tiên.
    const hero = slotItems.find((el) => el.hasAttribute('data-fab-last')) || slotItems[0]
    items.forEach((el) => { if (el === hero) el.setAttribute('data-fab-hero', ''); else el.removeAttribute('data-fab-hero') })

    const margin = 12
    const maxH = view.h - margin * 2 - ITEM_H
    const spacing = n > 1 ? Math.min(38, Math.max(33, maxH / (n - 1))) : 0
    const span = (n - 1) * spacing
    const lo = view.top + margin + ITEM_H / 2
    const hi = view.top + view.h - margin - ITEM_H / 2 - span
    const top = clamp(cy - span / 2, lo, hi)

    const ys = Array.from({ length: n }, (_, k) => top + k * spacing - cy) // toạ độ y so với tâm nút tròn
    const slots = ys.map((y, k) => ({ y, k })).sort((a, b) => (Math.abs(a.y) - Math.abs(b.y)) || (a.k - b.k))
    const maxAbs = Math.max(0, ...ys.map(Math.abs))
    const b = Math.max(maxAbs * 1.1, 64)
    // Điện thoại (cảm ứng): cung cong rõ hơn và cách xa nút hơn để thấy các nút ôm quanh nút tròn, không dính thành một cột.
    const coarse = window.matchMedia('(pointer: coarse)').matches
    const A = coarse ? 64 : 44
    const minX = coarse ? 40 : 34

    slotItems.forEach((el, i) => {
        const y = slots[i].y
        const x = dir * Math.max(minX, A * Math.sqrt(Math.max(0, 1 - (y / b) ** 2)))
        el.style.setProperty('--fab-x', `${Math.round(x)}px`)
        el.style.setProperty('--fab-y', `${Math.round(y)}px`)
        el.style.setProperty('--fab-i', String(i))
    })
}

const scheduleLayout = () => nextTick(layoutRing)

// Nút trong menu con (details) được trải phẳng khi ở chế độ chỉ icon; ở dạng danh sách thì đóng lại như cũ.
const syncDetails = () => {
    panelRef.value?.querySelectorAll('details').forEach((d) => { d.open = flat.value })
}

/* ---------- Kéo thả (dùng chung cho nút tròn và thanh tay nắm khi ghim) ---------- */
let startPointer = null
let startPos = null
let moved = false
let suppressClick = false

const onPointerDown = (event) => {
    if (event.pointerType === 'mouse' && event.button !== 0) return
    if (event.target instanceof Element && event.target.closest('[data-no-drag]')) return
    startPointer = { x: event.clientX, y: event.clientY, id: event.pointerId }
    startPos = { ...(pos.value || defaultPos()) }
    moved = false
    event.currentTarget.setPointerCapture?.(event.pointerId)
}

const onPointerMove = (event) => {
    if (!startPointer || event.pointerId !== startPointer.id) return
    const dx = event.clientX - startPointer.x
    const dy = event.clientY - startPointer.y

    if (!moved && Math.hypot(dx, dy) < DRAG_THRESHOLD) return
    if (!moved) {
        moved = true
        dragging.value = true
        wake()
        if (!pinned.value) {
            open.value = false
            stopPeek()
        }
    }
    pos.value = clampPos({ x: startPos.x + dx, y: startPos.y + dy })
}

const onPointerEnd = (event) => {
    if (!startPointer || event.pointerId !== startPointer.id) return
    event.currentTarget.releasePointerCapture?.(event.pointerId)
    startPointer = null

    if (moved) {
        // Thả tay: hít vào mép trái/phải gần nhất cho gọn, rồi nhớ vị trí.
        const s = size()
        const p = pos.value
        const snapLeft = p.x + s.w / 2 < view.left + view.w / 2
        side.value = snapLeft ? 'l' : 'r'
        writeJson(SIDE_KEY, side.value)
        pos.value = clampPos({ x: snapLeft ? view.left + EDGE : view.left + view.w - s.w - EDGE, y: p.y }, s)
        writeJson(POS_KEY, pos.value)
        suppressClick = true // chặn sự kiện click ngay sau khi kéo
        setTimeout(() => { suppressClick = false }, 80) // phòng khi trình duyệt không bắn click
    }
    moved = false
    dragging.value = false
}

const onButtonClick = () => {
    if (suppressClick) {
        suppressClick = false
        return
    }
    if (peeking.value) {
        // Đang hiện icon (rê chuột hoặc vừa xong tác vụ): bấm vào nút tròn = mở đầy đủ (có chữ).
        stopPeek()
        open.value = true
    } else {
        open.value = !open.value
        if (!open.value) hoverBlocked = true // vừa đóng bằng tay: đừng bung lại ngay khi chuột còn đứng trên nút
    }
    wake()
}

/* ---------- Ghim / hướng xếp ---------- */
const keepInside = () => nextTick(() => { if (pos.value) pos.value = clampPos(pos.value) })

const togglePinned = () => {
    pinned.value = !pinned.value
    open.value = false
    stopPeek()
    writeJson(PIN_KEY, pinned.value)
    wake()
    nextTick(() => {
        syncDetails()
        layoutRing()
        if (pos.value) pos.value = clampPos(pos.value)
    })
}

const toggleOrientation = () => {
    orientation.value = orientation.value === 'v' ? 'h' : 'v'
    writeJson(ORI_KEY, orientation.value)
    wake()
    keepInside()
}

/* ---------- Đóng menu ---------- */
const close = () => { open.value = false }

// Bấm một nút chức năng: ghi nhận "đang làm tác vụ" (để hiện icon lại khi xong) và đóng vòng tròn.
const onPanelClick = (event) => {
    const target = event.target instanceof Element ? event.target.closest('button, a[href]') : null
    if (!target) return
    recordUse(target.getAttribute('data-fab-label'))
    markAwaiting()
    if (!pinned.value) {
        open.value = false
        hoverBlocked = true
        stopPeek()
    }
    nextTick(refreshHasContent) // cập nhật chức năng "vừa dùng" và thứ tự các nút
}

const onKeydown = (event) => {
    if (event.key === 'Escape' && open.value) close()
}

/* Cuộn trang xuống -> thu nút vào mép cho đỡ vướng; cuộn lên (hoặc về đầu trang) -> hiện lại. */
const lastScrollTop = new WeakMap()
const onScroll = (event) => {
    const el = event.target
    if (!(el instanceof Element) || el.tagName !== 'MAIN') return
    const top = el.scrollTop
    const delta = top - (lastScrollTop.get(el) ?? top)
    if (top <= 80) scrolledAway.value = false
    if (Math.abs(delta) < SCROLL_STEP) return
    lastScrollTop.set(el, top)
    if (open.value) open.value = false // cuộn trang thì đóng cung tròn cho khỏi vướng
    scrolledAway.value = delta > 0 && top > 80
}

/* Trên màn hình cảm ứng, đang gõ vào ô nhập thì bàn phím ảo chiếm chỗ -> tạm ẩn nút nổi. */
const isTextField = (el) => el instanceof Element
    && el.matches('input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]):not([type=range]), textarea, select, [contenteditable=""], [contenteditable="true"]')
const onFocusIn = (event) => { typing.value = window.matchMedia('(pointer: coarse)').matches && isTextField(event.target) }
const onFocusOut = () => { typing.value = false }

const onResize = () => {
    updateView()
    // Bàn phím ảo làm thu nhỏ vùng nhìn: không ghi đè vị trí đã lưu, chỉ hiển thị dời lên (shownPos).
    const zoomed = (window.visualViewport?.scale || 1) > 1.01 // đang phóng to bằng 2 ngón tay: cũng không ghi đè
    if (pos.value && !typing.value && !zoomed) pos.value = clampPos(pos.value)
    scheduleLayout()
}

/* ---------- Quét các nút của trang: gán nhãn, icon dự phòng, phím tắt ---------- */
let observer = null

const collectActions = () => {
    const root = panelRef.value
    if (!root) return

    // Chức năng vừa dùng gần nhất của trang này (để làm nổi).
    let lastLabel = ''
    let lastT = 0
    Object.entries(usageFor()).forEach(([label, stat]) => {
        if (stat.t > lastT) { lastT = stat.t; lastLabel = label }
    })

    const all = [...root.querySelectorAll('button, a[href], summary')]
    all.forEach((el) => {
        el.setAttribute('data-fab-item', '')

        const label = (el.textContent || '').replace(/[▾▼]/g, '').replace(/\s+/g, ' ').trim()
            || el.getAttribute('aria-label') || el.getAttribute('title') || ''
        el.setAttribute('data-fab-label', label)
        el.setAttribute('data-fab-tip', label)
        if (label && !el.getAttribute('aria-label')) el.setAttribute('aria-label', label)

        // Nút không có icon: dùng chữ cái đầu làm icon khi chỉ hiện icon.
        if (!el.querySelector('svg') && label) el.setAttribute('data-fab-initial', label.charAt(0).toUpperCase())
        else el.removeAttribute('data-fab-initial')

        if (lastLabel && label === lastLabel && el.tagName !== 'SUMMARY') el.setAttribute('data-fab-last', '')
        else el.removeAttribute('data-fab-last')
    })

}

const refreshHasContent = () => {
    collectActions()
    hasContent.value = !!panelRef.value?.querySelector('button, a, summary, [role="button"]')
    if (!hasContent.value) {
        open.value = false
        stopPeek()
    }
    if (flat.value) syncDetails()
    scheduleLayout()
    // Số nút đổi -> kích thước thanh ghim đổi -> giữ khối trong màn hình.
    if (pinned.value) keepInside()
}

onMounted(() => {
    updateView()
    pinned.value = readJson(PIN_KEY) === true
    orientation.value = readJson(ORI_KEY) === 'h' ? 'h' : 'v'
    const saved = readJson(POS_KEY)
    pos.value = saved && Number.isFinite(saved.x) && Number.isFinite(saved.y) ? saved : defaultPos()
    const savedSide = readJson(SIDE_KEY)
    side.value = savedSide === 'l' || savedSide === 'r' ? savedSide : (pos.value.x + SIZE / 2 < view.left + view.w / 2 ? 'l' : 'r')
    keepInside()

    updateView()
    window.addEventListener('resize', onResize)
    window.visualViewport?.addEventListener('resize', onResize)
    window.visualViewport?.addEventListener('scroll', onResize)
    window.addEventListener('keydown', onKeydown)
    document.addEventListener('scroll', onScroll, { capture: true, passive: true })
    document.addEventListener('focusin', onFocusIn)
    document.addEventListener('focusout', onFocusOut)
    try { offFinish = router.on('finish', () => { if (modalState.modals.length === 0) afterAction() }) } catch { /* bỏ qua */ }
    wake()

    observer = new MutationObserver(refreshHasContent)
    if (panelRef.value) observer.observe(panelRef.value, { childList: true, subtree: true })
    refreshHasContent()
})

onBeforeUnmount(() => {
    window.removeEventListener('resize', onResize)
    window.visualViewport?.removeEventListener('resize', onResize)
    window.visualViewport?.removeEventListener('scroll', onResize)
    window.removeEventListener('keydown', onKeydown)
    document.removeEventListener('scroll', onScroll, { capture: true })
    document.removeEventListener('focusin', onFocusIn)
    document.removeEventListener('focusout', onFocusOut)
    if (typeof offFinish === 'function') offFinish()
    clearTimeout(idleTimer)
    clearTimeout(peekTimer)
    clearTimeout(awaitTimer)
    clearInterval(overlayTimer)
    observer?.disconnect()
})

// Đổi trang (danh sách nút đổi) -> đóng menu và kiểm tra lại có nút hay không.
watch(floatingActionEntries, () => {
    open.value = false
    scrolledAway.value = false
    wake()
    nextTick(refreshHasContent)
})

watch(suppressed, (value) => { if (value) open.value = false })
watch(typing, (value) => { if (value) open.value = false; scheduleLayout() })

// Xòe vòng tròn: tính lại vị trí mỗi khi mở hoặc nút đổi chỗ.
watch([ringVisible, () => pos.value?.x, () => pos.value?.y], scheduleLayout)

// Chuyển giữa dạng danh sách <-> chỉ icon: trải phẳng/đóng menu con và giữ khối trong màn hình.
watch(flat, () => nextTick(syncDetails))
watch([compact, orientation, navMenuOpen], keepInside)
watch(peeking, () => scheduleLayout())
watch(dragging, (value) => { if (value) stopPeek() })
</script>

<template>
    <!-- Lớp trong suốt (không làm tối trang) khi mở cung tròn bằng tay: chạm ra ngoài để đóng. aria-hidden để modalScrollLock bỏ qua. -->
    <div
        v-if="open && !pinned && hasContent"
        class="fixed inset-0 z-[38] print:hidden"
        aria-hidden="true"
        @click="close"
    ></div>

    <div
        v-show="hasContent && !suppressed"
        ref="rootRef"
        class="fixed select-none print:hidden"
        :class="[navMenuOpen ? 'z-[45]' : 'z-[39]', pinned ? 'floating-actions--pinned rounded-2xl border border-slate-200 bg-white shadow-xl' : '']"
        :style="rootStyle"
        @pointerenter="onHover"
        @pointermove="onHover"
        @pointerleave="onLeave"
        @focusin="wake"
        @click.capture="wake"
    >
        <div
            ref="popupRef"
            class="floating-actions__popup"
            :class="[popupClass, popupStateClass]"
            :style="popupStyle"
            :data-ring-dir="ringDir === -1 ? 'l' : 'r'"
            :data-tip-side="tipSide"
            role="menu"
            aria-label="Chức năng của trang"
        >
            <!-- THANH TIÊU ĐỀ (khi ghim): tay nắm kéo + đổi hướng xếp + bỏ ghim. Chỉ icon thì chỉ còn tay nắm. -->
            <div
                v-if="pinned"
                class="flex shrink-0 items-center gap-1"
                :class="[
                    horizontal ? 'flex-col px-1 py-1.5' : (compact ? 'justify-center px-2 py-0.5' : 'justify-between px-2 py-1'),
                    dragging ? 'cursor-grabbing' : 'cursor-grab',
                ]"
                style="touch-action: none"
                @pointerdown="onPointerDown"
                @pointermove="onPointerMove"
                @pointerup="onPointerEnd"
                @pointercancel="onPointerEnd"
            >
                <span class="flex items-center gap-1 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                    <GripHorizontal :size="14" />
                    <template v-if="!compact && !horizontal">Chức năng</template>
                </span>
                <div v-if="!compact" class="flex items-center gap-0.5" :class="horizontal ? 'flex-col' : ''">
                    <button
                        type="button"
                        data-no-drag
                        class="inline-flex h-6 w-6 items-center justify-center rounded-md text-slate-500 transition hover:bg-slate-100 hover:text-slate-800"
                        :title="horizontal ? 'Chuyển sang xếp dọc' : 'Chuyển sang xếp ngang'"
                        :aria-label="horizontal ? 'Xếp dọc' : 'Xếp ngang'"
                        @click="toggleOrientation"
                    >
                        <ArrowUpDown v-if="horizontal" :size="14" />
                        <ArrowLeftRight v-else :size="14" />
                    </button>
                    <button
                        type="button"
                        data-no-drag
                        class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-emerald-50 text-emerald-700 transition hover:bg-emerald-100"
                        title="Bỏ ghim (thu về nút tròn)"
                        aria-label="Bỏ ghim"
                        @click="togglePinned"
                    >
                        <PinOff :size="14" />
                    </button>
                </div>
            </div>

            <!-- CÁC NÚT CHỨC NĂNG CỦA TRANG (luôn nằm trong DOM để slot không bị dựng lại khi đổi chế độ) -->
            <div ref="panelRef" class="floating-actions__panel" :class="panelClass" @click="onPanelClick">
                <ActionsRenderer />
            </div>

            <!-- Nút ghim: là một nút trong vòng tròn khi chưa ghim -->
            <button
                v-if="!pinned"
                type="button"
                data-fab-item
                data-fab-tip="Ghim: luôn hiện các nút"
                data-fab-label="Ghim"
                class="floating-actions__pin inline-flex items-center justify-center border border-slate-300 bg-white text-slate-600"
                title="Ghim luôn hiện"
                aria-label="Ghim luôn hiện"
                @click="togglePinned"
            >
                <Pin :size="14" />
            </button>
        </div>

        <!-- Gợn sóng lan ra từ nút mỗi lần mở -->
        <span v-if="ringVisible && !pinned" class="floating-actions__ripple" aria-hidden="true"></span>

        <!-- NÚT TRÒN: kéo để di chuyển, bấm để xòe/đóng vòng tròn (ẩn khi đã ghim) -->
        <button
            v-if="!pinned"
            type="button"
            class="absolute inset-0 inline-flex items-center justify-center rounded-full bg-emerald-600 text-white shadow-lg shadow-emerald-700/30 ring-4 ring-white/80 transition-colors hover:bg-emerald-700 active:scale-95"
            :class="[dragging ? 'cursor-grabbing scale-105' : 'cursor-grab', open ? '!bg-slate-800' : '']"
            style="touch-action: none"
            :aria-expanded="ringVisible"
            aria-haspopup="menu"
            :title="buttonTitle"
            aria-label="Chức năng của trang"
            @pointerdown="onPointerDown"
            @pointermove="onPointerMove"
            @pointerup="onPointerEnd"
            @pointercancel="onPointerEnd"
            @click="onButtonClick"
        >
            <X v-if="open" :key="'x'" :size="22" class="floating-actions__icon-pop" />
            <LayoutGrid v-else :key="'grid'" :size="22" class="floating-actions__icon-pop" />
        </button>
    </div>
</template>

<style scoped>
/* ================= DẠNG DANH SÁCH (ghim, đang dùng): nút có chữ ================= */
.floating-actions__panel :deep(button),
.floating-actions__panel :deep(a),
.floating-actions__panel :deep(summary) {
    width: 100%;
    justify-content: flex-start;
    white-space: nowrap;
}
.floating-actions__panel :deep(.flex-wrap) {
    flex-direction: column;
    align-items: stretch;
    gap: inherit;
}
.floating-actions__panel :deep(details.app-menu) { width: 100%; }
/* Menu con "Nhập / Xuất": bung ngay trong dòng thay vì nổi tuyệt đối (tránh bị khung cuộn cắt mất). */
.floating-actions__panel :deep(.app-menu__panel) {
    position: static;
    min-width: 0;
    margin-top: 0.25rem;
    box-shadow: none;
}

/* Xếp ngang: nút rộng theo nội dung, các khối bọc xếp theo hàng. */
.floating-actions__popup--pinned.flex-row .floating-actions__panel :deep(button),
.floating-actions__popup--pinned.flex-row .floating-actions__panel :deep(a),
.floating-actions__popup--pinned.flex-row .floating-actions__panel :deep(summary) { width: auto; }
.floating-actions__popup--pinned.flex-row .floating-actions__panel :deep(.flex-wrap) { flex-direction: row; align-items: center; }
.floating-actions__popup--pinned.flex-row .floating-actions__panel :deep(details.app-menu) { width: auto; }
.floating-actions__popup--pinned.flex-row .floating-actions__panel :deep(.app-menu__panel) { position: absolute; top: 100%; right: 0; margin-top: 0.375rem; box-shadow: 0 10px 25px -5px rgb(15 23 42 / .15); }

/* Dạng danh sách đang ghim: thu nhỏ nút cho gọn (chữ nhỏ, đệm mỏng, biểu tượng 14px). */
.floating-actions__popup--pinned:not(.is-icons) .floating-actions__panel :deep(button),
.floating-actions__popup--pinned:not(.is-icons) .floating-actions__panel :deep(a),
.floating-actions__popup--pinned:not(.is-icons) .floating-actions__panel :deep(summary) {
    height: auto;
    min-height: 0;
    gap: 0.375rem;
    padding: 0.3125rem 0.625rem;
    font-size: 0.75rem;
    line-height: 1rem;
    border-radius: 0.5rem;
}
.floating-actions__popup--pinned:not(.is-icons) .floating-actions__panel :deep(svg) {
    width: 0.875rem;
    height: 0.875rem;
}

/* ================= TRẢI PHẲNG MENU CON (cung tròn / thanh icon) ================= */
/* Menu con "Nhập / Xuất" thành các nút riêng, không còn nút mở menu. */
.floating-actions__popup.is-flat :deep(summary) { display: none; }
.floating-actions__popup.is-flat :deep(details.app-menu),
.floating-actions__popup.is-flat :deep(.app-menu__panel),
.floating-actions__popup.is-flat :deep(.flex-wrap) { display: contents; }
.floating-actions__popup.is-flat :deep(.app-menu__panel [data-fab-item]) {
    background: #fff;
    border: 1px solid #cbd5e1;
    color: #334155;
}

/* ================= CUNG TRÒN BAO QUANH NÚT (có chữ) ================= */
.floating-actions__popup--ring { pointer-events: none; }
.floating-actions__popup--ring.is-closed { visibility: hidden; transition: visibility 0s linear 0.25s; }

.floating-actions__popup--ring :deep([data-fab-item]) {
    position: absolute;
    left: 0;
    top: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.375rem;
    width: max-content;
    height: 2rem;
    padding: 0 0.75rem;
    border-radius: 9999px;
    font-size: 0.75rem;
    line-height: 1rem;
    font-weight: 600;
    white-space: nowrap;
    box-shadow: 0 5px 14px rgb(15 23 42 / 0.26);
    /* Mép gần nút tròn của mỗi nút bám vào điểm trên cung; chữ tỏa ra phía trong màn hình. */
    transform: translate(calc(var(--fab-x, 0px) + (var(--fab-dir, 1) - 1) * 50%), calc(var(--fab-y, 0px) - 50%)) scale(1);
    opacity: 1;
    pointer-events: auto;
    /* Hình động "bung nở": mỗi nút phồng ra từ chính nút tròn, vọt ra xa một chút rồi co về đúng chỗ (lò xo), lần lượt từng nút. */
    transition: transform 0.45s cubic-bezier(0.22, 1.6, 0.36, 1), opacity 0.14s ease-out;
    transition-delay: calc(var(--fab-i, 0) * 30ms);
}
.floating-actions__popup--ring[data-ring-dir='l'] :deep([data-fab-item]) { flex-direction: row-reverse; }
.floating-actions__popup--ring :deep([data-fab-item] svg) { width: 1rem; height: 1rem; }
.floating-actions__popup--ring.is-closed :deep([data-fab-item]) {
    /* Thu về: co lại hút vào nút tròn, nhanh gọn. */
    transform: translate(calc((var(--fab-dir, 1) - 1) * 50%), -50%) scale(0.2);
    opacity: 0;
    pointer-events: none;
    transition: transform 0.18s ease-in, opacity 0.14s ease-in;
    transition-delay: 0s;
}

/* ================= CHỈ HIỆN ICON (thanh ghim thu gọn + icon sau khi xong tác vụ) ================= */
.floating-actions__popup.is-icons :deep([data-fab-item]) {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0;
    padding: 0;
    font-size: 0;        /* ẩn chữ, giữ icon */
    line-height: 0;
    white-space: nowrap;
}
.floating-actions__popup.is-icons :deep([data-fab-item] svg) { width: 1.0625rem; height: 1.0625rem; }
.floating-actions__popup.is-icons :deep([data-fab-initial])::before {
    content: attr(data-fab-initial);
    font-size: 0.875rem;
    line-height: 1;
    font-weight: 700;
}
.floating-actions__popup--ring.is-icons :deep([data-fab-item]) { width: 2rem; }
.floating-actions__popup--pinned.is-icons :deep([data-fab-item]) {
    position: relative;
    width: 2.25rem;
    height: 2.25rem;
    border-radius: 0.625rem;
}
.floating-actions__popup--pinned.is-icons .floating-actions__panel { overflow: visible; max-height: none; }

/* Tên nút hiện khi rê chuột / focus (kèm phím tắt). */
.floating-actions__popup.is-icons :deep([data-fab-tip])::after {
    content: attr(data-fab-tip);
    position: absolute;
    z-index: 5;
    padding: 0.25rem 0.5rem;
    border-radius: 0.375rem;
    background: #0f172a;
    color: #fff;
    font-size: 0.6875rem;
    line-height: 1rem;
    font-weight: 600;
    white-space: nowrap;
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.12s;
}
.floating-actions__popup.is-icons :deep([data-fab-tip]:hover)::after,
.floating-actions__popup.is-icons :deep([data-fab-tip]:focus-visible)::after { opacity: 1; }
.floating-actions__popup.is-icons[data-tip-side='r'] :deep([data-fab-tip])::after { left: calc(100% + 0.5rem); top: 50%; transform: translateY(-50%); }
.floating-actions__popup.is-icons[data-tip-side='l'] :deep([data-fab-tip])::after { right: calc(100% + 0.5rem); top: 50%; transform: translateY(-50%); }
.floating-actions__popup.is-icons[data-tip-side='t'] :deep([data-fab-tip])::after { bottom: calc(100% + 0.5rem); left: 50%; transform: translateX(-50%); }
.floating-actions__popup.is-icons[data-tip-side='b'] :deep([data-fab-tip])::after { top: calc(100% + 0.5rem); left: 50%; transform: translateX(-50%); }

/* ================= CHỨC NĂNG VỪA DÙNG ================= */
/* Luôn có viền xanh để nhận biết. */
.floating-actions__popup :deep([data-fab-last]) { box-shadow: 0 0 0 2px #10b981; }
.floating-actions__popup--ring :deep([data-fab-last]) { box-shadow: 0 0 0 2px #10b981, 0 6px 16px rgb(15 23 42 / 0.28); }
/* Ngay sau khi xong tác vụ: các nút khác chỉ còn icon, riêng nút vừa dùng hiện cả chữ để bấm lại ngay. */
.floating-actions__popup.is-icons.is-peek :deep([data-fab-last]),
.floating-actions__popup.is-icons.is-peek :deep([data-fab-hero]) {
    width: max-content;
    padding: 0 0.875rem;
    gap: 0.375rem;
    font-size: 0.75rem;
    line-height: 1rem;
    border-radius: 9999px;
}
.floating-actions__popup.is-icons.is-peek :deep([data-fab-last] svg),
.floating-actions__popup.is-icons.is-peek :deep([data-fab-hero] svg) { width: 1rem; height: 1rem; }
.floating-actions__popup.is-icons.is-peek :deep([data-fab-last][data-fab-initial])::before,
.floating-actions__popup.is-icons.is-peek :deep([data-fab-hero][data-fab-initial])::before,
.floating-actions__popup.is-icons.is-peek :deep([data-fab-last])::after,
.floating-actions__popup.is-icons.is-peek :deep([data-fab-hero])::after { content: none; }
/* ================= NÚT GHIM: chỉ icon, gắn sát cạnh nút tròn ================= */
.floating-actions__popup--ring .floating-actions__pin.floating-actions__pin.floating-actions__pin {
    position: absolute;
    left: 0;
    top: 0;
    width: 1.875rem;
    height: 1.875rem;
    padding: 0;
    border-radius: 9999px;
    box-shadow: 0 4px 10px rgb(15 23 42 / 0.22);
    transform: translate(-50%, calc(-50% + var(--pin-y, -44px))) scale(1);
    opacity: 1;
    pointer-events: auto;
    transition: transform 0.45s cubic-bezier(0.22, 1.6, 0.36, 1) 0.1s, opacity 0.14s ease-out;
}
.floating-actions__popup--ring.is-closed .floating-actions__pin.floating-actions__pin.floating-actions__pin {
    transform: translate(-50%, -50%) scale(0.2);
    opacity: 0;
    pointer-events: none;
    transition: transform 0.2s ease-in, opacity 0.15s ease-in;
}
.floating-actions__popup--ring .floating-actions__pin svg { width: 0.875rem; height: 0.875rem; }
.floating-actions__popup--ring .floating-actions__pin:hover { background: #ecfdf5; color: #047857; }

/* ================= HÌNH ĐỘNG NÚT TRÒN ================= */
/* Gợn sóng lan ra từ nút mỗi lần mở. */
.floating-actions__ripple {
    position: absolute;
    inset: 0;
    border-radius: 9999px;
    border: 2px solid #34d399;
    pointer-events: none;
    animation: fab-ripple 0.7s ease-out forwards;
}
@keyframes fab-ripple {
    from { transform: scale(1); opacity: 0.75; }
    to { transform: scale(2.7); opacity: 0; }
}
/* Biểu tượng phồng bật (không xoay) khi đổi giữa dạng lưới và dấu X. */
.floating-actions__icon-pop { animation: fab-icon-pop 0.35s cubic-bezier(0.22, 1.6, 0.36, 1); }
@keyframes fab-icon-pop {
    from { transform: scale(0.3); opacity: 0; }
    to { transform: scale(1); opacity: 1; }
}
@media (prefers-reduced-motion: reduce) {
    .floating-actions__popup--ring :deep([data-fab-item]),
    .floating-actions__popup--ring .floating-actions__pin { transition-duration: 0.01s !important; transition-delay: 0s !important; }
    .floating-actions__ripple, .floating-actions__icon-pop { animation: none; }
}
</style>
