// Sinh resources/css/appearance.css: các lớp ghi đè để trang "Giao diện" (Thiết lập) đổi được màu, cỡ chữ,
// ô nhập, khoảng cách và bo góc mà không phải sửa từng component.
//
// Tailwind v3 biên dịch màu thành giá trị cố định (rgb(37 99 235)), nên muốn đổi màu chủ đạo lúc chạy phải
// ghi đè đúng các lớp đang dùng. Script này quét resources/js để tìm các lớp blue-*/indigo-*, text-*, gap-*,
// space-*, rounded-* thật sự có trong mã rồi sinh CSS tương ứng (chỉ sinh cái đang dùng nên file nhỏ).
//
// Chạy lại mỗi khi thêm lớp màu xanh/chàm, cỡ chữ, gap/space hoặc rounded mới ở giao diện:
//     node scripts/gen-appearance-css.mjs
//
// Mọi quy tắc đều đặt sau thuộc tính html[data-ui-*] (chỉ có khi người dùng đã đổi cài đặt tương ứng) và bọc trong
// :where() để độ ưu tiên bằng lớp Tailwind gốc: lớp trạng thái như disabled:/hover: vẫn thắng đúng như trước.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const out = path.join(root, 'resources', 'css', 'appearance.css')

/* ------------------------------------------------------------------ quét mã nguồn */
const files = []
const walk = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name)
        if (entry.isDirectory()) walk(full)
        else if (/\.(vue|js|css|php)$/.test(entry.name) && entry.name !== 'appearance.css') files.push(full)
    }
}
walk(path.join(root, 'resources', 'js'))
walk(path.join(root, 'resources', 'views'))
const source = files.map(file => fs.readFileSync(file, 'utf8')).join('\n')

const BREAKPOINTS = [['', null], ['sm', 640], ['md', 768], ['lg', 1024], ['xl', 1280], ['2xl', 1536]]
const bpOrder = (name) => BREAKPOINTS.findIndex(([n]) => n === name)

const esc = (cls) => cls.replace(/[^a-zA-Z0-9_-]/g, (ch) => `\\${ch}`)

const wrapMedia = (byBp) => BREAKPOINTS
    .map(([name, min]) => {
        const rules = byBp.get(name)
        if (!rules?.length) return ''
        return min ? `@media (min-width: ${min}px) {\n${rules.map(r => `    ${r}`).join('\n')}\n}\n` : `${rules.join('\n')}\n`
    })
    .join('')

const addTo = (map, bp, rule) => {
    if (!map.has(bp)) map.set(bp, [])
    map.get(bp).push(rule)
}

/* ------------------------------------------------------------------ chọn bộ chọn theo biến thể (hover:, peer-focus:...) */
const PSEUDO = {
    hover: ':hover', focus: ':focus', active: ':active', disabled: ':disabled',
    'focus-visible': ':focus-visible', 'focus-within': ':focus-within',
}
const PEER_STATE = { 'peer-focus': ':focus', 'peer-checked': ':checked', 'peer-focus-visible': ':focus-visible', 'peer-placeholder-shown': ':placeholder-shown' }
const supportedState = (name) => name === '' || Boolean(PSEUDO[name]) || /^group-(hover|focus)$/.test(name) || Boolean(PEER_STATE[name])

// Trả về bộ chọn đầy đủ (đã có cổng :where(html[data-ui-*])) cho một lớp và biến thể trạng thái của nó.
const selectorFor = (gate, cls, state) => {
    const base = `.${esc(cls)}`
    if (!state) return `${gate} ${base}`
    if (PSEUDO[state]) return `${gate} ${base}${PSEUDO[state]}`
    if (state.startsWith('group-')) return `${gate} .group${PSEUDO[state.slice(6)]} ${base}`
    return `${gate} .peer${PEER_STATE[state]} ~ ${base}`
}

// Tách chuỗi biến thể thành { bp: sm|md|..., state } hoặc null nếu có biến thể chưa hỗ trợ.
const splitVariants = (variants) => {
    const bp = variants.find(v => bpOrder(v) > 0) ?? ''
    const state = variants.filter(v => v !== bp)
    if (state.length > 1 || !supportedState(state[0] ?? '')) return null
    return { bp, state: state[0] ?? '' }
}

/* ------------------------------------------------------------------ 1. màu chủ đạo (blue/indigo -> --ui-p-*) */
const SHADES = [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950]
const colorPattern = /((?:[a-z0-9-]+:)*)(bg|text|border-[trblxy]|border|ring|from|via|to|divide|decoration|shadow)-(blue|indigo)-(\d{2,3})(\/(?:\d+|\[[^\]]+\]))?/g

const found = new Map()
for (const m of source.matchAll(colorPattern)) {
    if (!SHADES.includes(Number(m[4]))) continue
    found.set(m[0], { variants: m[1].split(':').filter(Boolean), util: m[2], shade: m[4], alpha: m[5] })
}

const VARIANT_ORDER = ['', 'group-hover', 'group-focus', 'peer-focus', 'peer-checked', 'peer-focus-visible', 'peer-placeholder-shown', 'hover', 'focus-within', 'focus', 'focus-visible', 'active', 'disabled']

const alphaOf = (alpha) => {
    if (!alpha) return null
    const raw = alpha.slice(1)
    if (raw.startsWith('[')) return raw.slice(1, -1)
    return String(Number(raw) / 100)
}

const colorValue = (shade, alpha, opacityVar) => `rgb(var(--ui-p-${shade}) / ${alpha ?? `var(${opacityVar}, 1)`})`

const colorDeclarations = ({ util, shade, alpha }) => {
    const a = alphaOf(alpha)
    switch (util) {
        case 'bg': return `background-color: ${colorValue(shade, a, '--tw-bg-opacity')};`
        case 'text': return `color: ${colorValue(shade, a, '--tw-text-opacity')};`
        case 'border': return `border-color: ${colorValue(shade, a, '--tw-border-opacity')};`
        case 'divide': return `border-color: ${colorValue(shade, a, '--tw-divide-opacity')};`
        case 'decoration': return `text-decoration-color: ${colorValue(shade, a, '--tw-text-opacity')};`
        case 'ring': return `--tw-ring-color: ${colorValue(shade, a, '--tw-ring-opacity')};`
        case 'shadow': return `--tw-shadow-color: ${colorValue(shade, a, '--tw-shadow-opacity')}; --tw-shadow: var(--tw-shadow-colored);`
        case 'from': return `--tw-gradient-from: ${colorValue(shade, a, '--tw-gradient-opacity')} var(--tw-gradient-from-position); --tw-gradient-to: rgb(var(--ui-p-${shade}) / 0) var(--tw-gradient-to-position); --tw-gradient-stops: var(--tw-gradient-from), var(--tw-gradient-to);`
        case 'via': return `--tw-gradient-to: rgb(var(--ui-p-${shade}) / 0) var(--tw-gradient-to-position); --tw-gradient-stops: var(--tw-gradient-from), ${colorValue(shade, a, '--tw-gradient-opacity')} var(--tw-gradient-via-position), var(--tw-gradient-to);`
        case 'to': return `--tw-gradient-to: ${colorValue(shade, a, '--tw-gradient-opacity')} var(--tw-gradient-to-position);`
        default: {
            const side = { t: ['top'], r: ['right'], b: ['bottom'], l: ['left'], x: ['left', 'right'], y: ['top', 'bottom'] }[util.slice(-1)]
            return side.map(s => `border-${s}-color: ${colorValue(shade, a, '--tw-border-opacity')};`).join(' ')
        }
    }
}

const GATE_PRIMARY = ':where(html[data-ui-primary])'
const colorRules = []
const skippedVariants = new Set()

for (const [cls, info] of found) {
    const split = splitVariants(info.variants)

    if (!split) {
        skippedVariants.add(cls)
        continue
    }

    let selector = selectorFor(GATE_PRIMARY, cls, split.state)
    if (info.util === 'divide') selector += ' > :not([hidden]) ~ :not([hidden])'

    colorRules.push({ order: VARIANT_ORDER.indexOf(split.state), bp: split.bp, rule: `${selector} { ${colorDeclarations(info)} }` })
}

colorRules.sort((a, b) => bpOrder(a.bp) - bpOrder(b.bp) || a.order - b.order)
const colorByBp = new Map()
for (const r of colorRules) addTo(colorByBp, r.bp, r.rule)

// Lớp tự định nghĩa bằng @apply trong app.css (đã biên dịch thành màu cố định nên phải ghi đè riêng).
const customColorRules = `
${GATE_PRIMARY} .app-row-action--info { color: rgb(var(--ui-p-600) / var(--tw-text-opacity, 1)); }
${GATE_PRIMARY} .app-row-action--info:hover { background-color: rgb(var(--ui-p-50) / var(--tw-bg-opacity, 1)); }
${GATE_PRIMARY} .app-filter-control:hover { border-color: rgb(var(--ui-p-300) / var(--tw-border-opacity, 1)); }
${GATE_PRIMARY} .app-filter-control:focus { border-color: rgb(var(--ui-p-400) / var(--tw-border-opacity, 1)); --tw-ring-color: rgb(var(--ui-p-100) / var(--tw-ring-opacity, 1)); }
`

/* ------------------------------------------------------------------ 2. cỡ chữ */
const TEXT_SIZES = {
    xs: ['0.75rem', '1rem'], sm: ['0.875rem', '1.25rem'], base: ['1rem', '1.5rem'], lg: ['1.125rem', '1.75rem'],
    xl: ['1.25rem', '1.75rem'], '2xl': ['1.5rem', '2rem'], '3xl': ['1.875rem', '2.25rem'], '4xl': ['2.25rem', '2.5rem'],
    '5xl': ['3rem', '1'],
}
const textPattern = /(?:^|[\s"'`])((?:[a-z0-9-]+:)*)text-(xs|sm|base|lg|xl|2xl|3xl|4xl|5xl|\[(\d+(?:\.\d+)?)px\])(?=$|[\s"'`])/gm
const textFound = new Map()
for (const m of source.matchAll(textPattern)) {
    const split = splitVariants(m[1].split(':').filter(Boolean))
    if (!split) continue
    textFound.set(`${m[1]}text-${m[2]}`, { ...split, cls: `${m[1]}text-${m[2]}`, size: m[2], px: m[3] })
}

const GATE_FONT = ':where(html[data-ui-font])'
const fontByBp = new Map()
const fontEntries = [...textFound.values()].sort((a, b) => bpOrder(a.bp) - bpOrder(b.bp) || VARIANT_ORDER.indexOf(a.state) - VARIANT_ORDER.indexOf(b.state))
for (const info of fontEntries) {
    const sel = selectorFor(GATE_FONT, info.cls, info.state)
    if (info.px) {
        addTo(fontByBp, info.bp, `${sel} { font-size: calc(${info.px}px * var(--ui-font-scale, 1)); }`)
    } else {
        const [size, line] = TEXT_SIZES[info.size]
        addTo(fontByBp, info.bp, `${sel} { font-size: calc(${size} * var(--ui-font-scale, 1)); }`)
        // Chỉ co giãn khoảng cách dòng khi phần tử không tự đặt leading-*.
        const lineValue = line === '1' ? '1' : `calc(${line} * var(--ui-font-scale, 1))`
        addTo(fontByBp, info.bp, `${sel}:not([class*="leading-"]) { line-height: ${lineValue}; }`)
    }
}

/* ------------------------------------------------------------------ 3. khoảng cách */
const spacePattern = /(?:^|[\s"'`])((?:(?:sm|md|lg|xl|2xl):)?)(gap|gap-x|gap-y|space-x|space-y)-(\d+(?:\.\d+)?)(?=$|[\s"'`])/gm
const spaceFound = new Map()
for (const m of source.matchAll(spacePattern)) {
    spaceFound.set(`${m[1]}${m[2]}-${m[3]}`, { bp: m[1].replace(':', ''), kind: m[2], n: Number(m[3]) })
}

const GATE_SPACE = ':where(html[data-ui-space])'
const spaceByBp = new Map()
const spaceOrder = ['gap', 'gap-x', 'gap-y', 'space-x', 'space-y']
const spaceEntries = [...spaceFound.entries()].sort((a, b) => bpOrder(a[1].bp) - bpOrder(b[1].bp) || spaceOrder.indexOf(a[1].kind) - spaceOrder.indexOf(b[1].kind))
for (const [cls, { bp, kind, n }] of spaceEntries) {
    const rem = `${n * 0.25}rem`
    const v = `calc(${rem} * var(--ui-space, 1))`
    const sel = `${GATE_SPACE} .${esc(cls)}`
    if (kind === 'gap') addTo(spaceByBp, bp, `${sel} { gap: ${v}; }`)
    else if (kind === 'gap-x') addTo(spaceByBp, bp, `${sel} { column-gap: ${v}; }`)
    else if (kind === 'gap-y') addTo(spaceByBp, bp, `${sel} { row-gap: ${v}; }`)
    else if (kind === 'space-y') addTo(spaceByBp, bp, `${sel} > :not([hidden]) ~ :not([hidden]) { margin-top: calc(${v} * (1 - var(--tw-space-y-reverse, 0))); margin-bottom: calc(${v} * var(--tw-space-y-reverse, 0)); }`)
    else addTo(spaceByBp, bp, `${sel} > :not([hidden]) ~ :not([hidden]) { margin-right: calc(${v} * var(--tw-space-x-reverse, 0)); margin-left: calc(${v} * (1 - var(--tw-space-x-reverse, 0))); }`)
}

/* ------------------------------------------------------------------ 4. bo góc */
const RADIUS = { '': '0.25rem', sm: '0.125rem', md: '0.375rem', lg: '0.5rem', xl: '0.75rem', '2xl': '1rem', '3xl': '1.5rem' }
const SIDES = {
    '': ['border-radius'],
    t: ['border-top-left-radius', 'border-top-right-radius'], b: ['border-bottom-left-radius', 'border-bottom-right-radius'],
    l: ['border-top-left-radius', 'border-bottom-left-radius'], r: ['border-top-right-radius', 'border-bottom-right-radius'],
    tl: ['border-top-left-radius'], tr: ['border-top-right-radius'], bl: ['border-bottom-left-radius'], br: ['border-bottom-right-radius'],
}
const radiusPattern = /(?:^|[\s"'`])((?:(?:sm|md|lg|xl|2xl):)?)rounded(?:-(t|b|l|r|tl|tr|bl|br))?(?:-(sm|md|lg|xl|2xl|3xl))?(?=$|[\s"'`])/gm
const radiusFound = new Map()
for (const m of source.matchAll(radiusPattern)) {
    const cls = `${m[1]}rounded${m[2] ? `-${m[2]}` : ''}${m[3] ? `-${m[3]}` : ''}`
    radiusFound.set(cls, { bp: m[1].replace(':', ''), side: m[2] ?? '', size: m[3] ?? '' })
}

const GATE_RADIUS = ':where(html[data-ui-radius])'
const radiusByBp = new Map()
const radiusEntries = [...radiusFound.entries()].sort((a, b) => bpOrder(a[1].bp) - bpOrder(b[1].bp))
for (const [cls, { bp, side, size }] of radiusEntries) {
    const value = `calc(${RADIUS[size]} * var(--ui-radius, 1))`
    addTo(radiusByBp, bp, `${GATE_RADIUS} .${esc(cls)} { ${SIDES[side].map(prop => `${prop}: ${value};`).join(' ')} }`)
}

/* ------------------------------------------------------------------ 5. ô nhập (cố định) */
// Bỏ qua ô trong màn hình POS và trong bảng (ô nhập số lượng/giá trong dòng được thiết kế gọn có chủ ý).
const SKIP = ':not(.pos-root *):not(table *)'
const INPUT = `input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):not([type="file"]):not([type="color"]):not([type="hidden"]):not([type="button"]):not([type="submit"]):not([type="reset"]):not([type="image"])${SKIP}`
const SELECT = `select${SKIP}`
const TEXTAREA = `textarea${SKIP}`

const inputRules = `
:where(html[data-ui-input-h]) :is(${INPUT}, ${SELECT}) {
    height: var(--ui-input-h);
    min-height: var(--ui-input-h);
}

:where(html[data-ui-input-font]) :is(${INPUT}, ${SELECT}, ${TEXTAREA}) {
    font-size: var(--ui-input-font);
}

/* Trên màn hình cảm ứng, ô nhập luôn tối thiểu 16px để iOS không tự phóng to trang. */
@media (pointer: coarse) {
    :where(html[data-ui-input-font]) :is(${INPUT}, ${SELECT}, ${TEXTAREA}) {
        font-size: max(16px, var(--ui-input-font)) !important;
    }
}
`

/* ------------------------------------------------------------------ 6. màu thanh bên, nền trang, bảng */
const layoutRules = `
:where(html[data-ui-sidebar]) aside.bg-cyan-950 {
    background-color: var(--ui-sidebar);
}

:where(html[data-ui-pagebg]) .app-page-bg {
    background-color: var(--ui-page-bg);
}

@media screen {
    html[data-ui-space] table.app-data-table thead th {
        padding: calc(0.875rem * var(--ui-space, 1)) calc(0.875rem * var(--ui-space, 1)) !important;
    }

    html[data-ui-space] table.app-data-table tbody td {
        padding: calc(0.75rem * var(--ui-space, 1)) calc(0.875rem * var(--ui-space, 1)) !important;
    }
}
`

/* ------------------------------------------------------------------ ghi file */
const header = `/* TỰ SINH bởi scripts/gen-appearance-css.mjs - đừng sửa tay, hãy chạy lại script khi cần.
 * Mỗi nhóm chỉ có hiệu lực khi người dùng đã đổi cài đặt tương ứng trong Thiết lập > Giao diện
 * (thuộc tính html[data-ui-*] do resources/js/utils/appearance.js đặt). Mặc định giao diện giữ nguyên. */
`

const css = [
    header,
    '/* ===== Màu chủ đạo ===== */',
    wrapMedia(colorByBp),
    customColorRules,
    '/* ===== Cỡ chữ ===== */',
    `${GATE_FONT} body { font-size: calc(1rem * var(--ui-font-scale, 1)); }\n`,
    wrapMedia(fontByBp),
    '/* ===== Khoảng cách giữa các phần tử ===== */',
    wrapMedia(spaceByBp),
    '/* ===== Bo góc ===== */',
    wrapMedia(radiusByBp),
    '/* ===== Ô nhập ===== */',
    inputRules,
    '/* ===== Thanh bên, nền trang, bảng ===== */',
    layoutRules,
].join('\n')

fs.writeFileSync(out, css)
console.log(`Đã ghi ${path.relative(root, out)}: ${found.size - skippedVariants.size} lớp màu, ${textFound.size} cỡ chữ, ${spaceFound.size} gap/space, ${radiusFound.size} bo góc.`)
if (skippedVariants.size) console.warn('Bỏ qua (biến thể chưa hỗ trợ):', [...skippedVariants].join(', '))
