// Cài đặt giao diện (màu, cỡ chữ, ô nhập, khoảng cách, bo góc).
//
// Lưu riêng cho từng thiết bị/trình duyệt (localStorage) vì máy tính và điện thoại cần cỡ chữ, cỡ ô khác nhau.
// Khi người dùng chưa đổi một mục, không đặt thuộc tính html[data-ui-*] tương ứng nên giao diện giữ nguyên như gốc.
// Các quy tắc CSS nằm trong resources/css/appearance.css (sinh bằng scripts/gen-appearance-css.mjs).

export const APPEARANCE_KEY = 'qlbh.appearance.v1'
export const APPEARANCE_EVENT = 'qlbh:appearance'

// "Mặc định" = giá trị rỗng/0 (không ghi đè). Màu để chuỗi rỗng.
export const DEFAULT_APPEARANCE = Object.freeze({
    primary: '',     // màu chủ đạo (nút, liên kết, viền chọn)
    sidebar: '',     // nền thanh menu bên trái
    pageBg: '',      // nền khu vực nội dung
    fontScale: 100,  // % cỡ chữ (85-140)
    inputHeight: 0,  // px chiều cao ô nhập (0 = mặc định, 32-60)
    inputFont: 0,    // px cỡ chữ trong ô nhập (0 = mặc định, 12-20)
    spacing: 100,    // % khoảng cách giữa các phần tử (60-160)
    radius: 100,     // % độ bo góc (0-200)
})

export const LIMITS = Object.freeze({
    fontScale: [85, 140],
    inputHeight: [32, 60],
    inputFont: [12, 20],
    spacing: [60, 160],
    radius: [0, 200],
})

// Màu gợi ý. Màu xanh lá/đỏ/vàng trong hệ thống (thành công, lỗi, cảnh báo) giữ nguyên vì mang ý nghĩa trạng thái.
export const PRIMARY_PRESETS = Object.freeze([
    { name: 'Xanh dương', value: '#2563eb' },
    { name: 'Chàm', value: '#4f46e5' },
    { name: 'Tím', value: '#7c3aed' },
    { name: 'Hồng', value: '#db2777' },
    { name: 'Cam', value: '#ea580c' },
    { name: 'Xanh ngọc', value: '#0d9488' },
    { name: 'Xanh lơ', value: '#0891b2' },
    { name: 'Xám đậm', value: '#475569' },
])

export const SIDEBAR_PRESETS = Object.freeze([
    { name: 'Xanh ngọc đậm (gốc)', value: '' },
    { name: 'Xanh đen', value: '#0f172a' },
    { name: 'Xanh navy', value: '#1e3a8a' },
    { name: 'Tím đậm', value: '#3b0764' },
    { name: 'Xanh rêu', value: '#14532d' },
    { name: 'Nâu đỏ', value: '#7f1d1d' },
    { name: 'Xám than', value: '#27272a' },
])

export const PAGE_BG_PRESETS = Object.freeze([
    { name: 'Xám nhạt (gốc)', value: '' },
    { name: 'Trắng', value: '#ffffff' },
    { name: 'Xanh nhạt', value: '#eff6ff' },
    { name: 'Kem', value: '#fefce8' },
    { name: 'Xám đậm hơn', value: '#e2e8f0' },
])

const SHADES = [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950]

const clamp = (value, [min, max], fallback) => {
    const n = Number(value)
    return Number.isFinite(n) ? Math.min(max, Math.max(min, Math.round(n))) : fallback
}

export const isHexColor = (value) => typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value)

// Làm sạch dữ liệu đọc từ localStorage (hoặc từ form): giá trị lạ rơi về mặc định.
export const normalizeAppearance = (raw = {}) => {
    const source = raw && typeof raw === 'object' ? raw : {}
    const color = (value) => (isHexColor(value) ? value.toLowerCase() : '')
    const zeroOr = (value, limits) => (Number(value) > 0 ? clamp(value, limits, 0) : 0)

    return {
        primary: color(source.primary),
        sidebar: color(source.sidebar),
        pageBg: color(source.pageBg),
        fontScale: clamp(source.fontScale ?? 100, LIMITS.fontScale, 100),
        inputHeight: zeroOr(source.inputHeight, LIMITS.inputHeight),
        inputFont: zeroOr(source.inputFont, LIMITS.inputFont),
        spacing: clamp(source.spacing ?? 100, LIMITS.spacing, 100),
        radius: clamp(source.radius ?? 100, LIMITS.radius, 100),
    }
}

export const loadAppearance = () => {
    try {
        const text = localStorage.getItem(APPEARANCE_KEY)
        return normalizeAppearance(text ? JSON.parse(text) : {})
    } catch {
        return normalizeAppearance({})
    }
}

export const saveAppearance = (value) => {
    const normalized = normalizeAppearance(value)

    try {
        const isDefault = JSON.stringify(normalized) === JSON.stringify(DEFAULT_APPEARANCE)
        if (isDefault) localStorage.removeItem(APPEARANCE_KEY)
        else localStorage.setItem(APPEARANCE_KEY, JSON.stringify(normalized))
    } catch {
        // Trình duyệt chặn lưu (chế độ riêng tư...): vẫn áp dụng cho phiên hiện tại.
    }

    return normalized
}

/* ------------------------------------------------------------------ bảng màu từ một màu chủ đạo */
const hexToRgb = (hex) => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16))

const mix = (rgb, target, amount) => rgb.map((c, i) => Math.round(c + (target[i] - c) * amount))

// Màu người dùng chọn là sắc 600 (màu nút). Sắc nhạt pha trắng, sắc đậm pha đen.
const SHADE_MIX = {
    50: ['white', 0.93], 100: ['white', 0.85], 200: ['white', 0.70], 300: ['white', 0.50], 400: ['white', 0.28], 500: ['white', 0.12],
    600: ['white', 0],
    700: ['black', 0.14], 800: ['black', 0.28], 900: ['black', 0.42], 950: ['black', 0.58],
}

export const paletteFromHex = (hex) => {
    const base = hexToRgb(hex)
    const palette = {}

    for (const shade of SHADES) {
        const [target, amount] = SHADE_MIX[shade]
        palette[shade] = mix(base, target === 'white' ? [255, 255, 255] : [0, 0, 0], amount).join(' ')
    }

    return palette
}


/* ------------------------------------------------------------------ màu bôi vàng tự thích ứng */
const hexHue = (hex) => {
    const [r, g, b] = hexToRgb(hex).map(c => c / 255)
    const max = Math.max(r, g, b)
    const min = Math.min(r, g, b)
    const d = max - min
    if (d < 0.08) return { hue: -1, light: (max + min) / 2 } // gần xám: không xung đột với vàng
    let h
    if (max === r) h = ((g - b) / d) % 6
    else if (max === g) h = (b - r) / d + 2
    else h = (r - g) / d + 4
    return { hue: (h * 60 + 360) % 360, light: (max + min) / 2 }
}

// Giao diện ngả vàng/cam (hue 20–70) hoặc nền kem -> bôi vàng dễ chìm, nên đổi sang vàng chanh đậm viền tối.
const isWarmColor = (hex) => {
    if (!hex) return false
    const { hue } = hexHue(hex)
    return hue >= 20 && hue <= 70
}

const applyMarkColors = (a, style) => {
    ;['--ui-mark-bg', '--ui-mark-fg', '--ui-mark-ring', '--ui-mark-bg-contrast', '--ui-mark-ring-contrast']
        .forEach(name => style.removeProperty(name))

    if (isWarmColor(a.primary) || isWarmColor(a.pageBg)) {
        style.setProperty('--ui-mark-bg', '#ffe600')
        style.setProperty('--ui-mark-fg', '#111827')
        style.setProperty('--ui-mark-ring', 'rgba(120, 53, 15, 0.85)')
        style.setProperty('--ui-mark-ring-contrast', '#451a03')
    }
}

/* ------------------------------------------------------------------ áp dụng lên trang */
const DEFAULT_THEME_COLOR = '#4f46e5'
const FLAGS = ['primary', 'sidebar', 'pagebg', 'font', 'input-h', 'input-font', 'space', 'radius']

export const applyAppearance = (value, target = document.documentElement) => {
    const a = normalizeAppearance(value)
    const style = target.style
    const flag = (name, on) => (on ? target.setAttribute(`data-ui-${name}`, '') : target.removeAttribute(`data-ui-${name}`))

    FLAGS.forEach(name => flag(name, false))

    for (const shade of SHADES) style.removeProperty(`--ui-p-${shade}`)
    ;['--ui-sidebar', '--ui-page-bg', '--ui-font-scale', '--ui-input-h', '--ui-input-font', '--ui-space', '--ui-radius']
        .forEach(name => style.removeProperty(name))

    if (a.primary) {
        const palette = paletteFromHex(a.primary)
        for (const shade of SHADES) style.setProperty(`--ui-p-${shade}`, palette[shade])
        flag('primary', true)

    }

    applyMarkColors(a, style)

    // Thanh trạng thái của trình duyệt điện thoại theo màu chủ đạo (không đặt thì về màu gốc).
    const themeMeta = document.querySelector('meta[name="theme-color"]')
    if (themeMeta) themeMeta.setAttribute('content', a.primary || DEFAULT_THEME_COLOR)

    if (a.sidebar) {
        style.setProperty('--ui-sidebar', a.sidebar)
        flag('sidebar', true)
    }

    if (a.pageBg) {
        style.setProperty('--ui-page-bg', a.pageBg)
        flag('pagebg', true)
    }

    if (a.fontScale !== 100) {
        style.setProperty('--ui-font-scale', String(a.fontScale / 100))
        flag('font', true)
    }

    if (a.inputHeight) {
        style.setProperty('--ui-input-h', `${a.inputHeight}px`)
        flag('input-h', true)
    }

    if (a.inputFont) {
        style.setProperty('--ui-input-font', `${a.inputFont}px`)
        flag('input-font', true)
    }

    if (a.spacing !== 100) {
        style.setProperty('--ui-space', String(a.spacing / 100))
        flag('space', true)
    }

    if (a.radius !== 100) {
        style.setProperty('--ui-radius', String(a.radius / 100))
        flag('radius', true)
    }

    return a
}

// Gọi một lần khi khởi động ứng dụng: áp dụng cài đặt đã lưu và đồng bộ giữa các tab đang mở.
export const installAppearance = () => {
    if (typeof document === 'undefined') return

    applyAppearance(loadAppearance())

    window.addEventListener('storage', (event) => {
        if (event.key === APPEARANCE_KEY || event.key === null) applyAppearance(loadAppearance())
    })
}
