<script setup>
import { reactive, watch } from 'vue'
import { RotateCcw } from 'lucide-vue-next'
import {
    DEFAULT_APPEARANCE,
    LIMITS,
    PAGE_BG_PRESETS,
    PRIMARY_PRESETS,
    SIDEBAR_PRESETS,
    applyAppearance,
    isHexColor,
    loadAppearance,
    saveAppearance,
} from '@/utils/appearance'

// Giao diện lưu riêng cho thiết bị này (không đổi giao diện của người khác). Mọi thay đổi áp dụng và lưu ngay.
const state = reactive(loadAppearance())

watch(state, (value) => {
    const saved = saveAppearance({ ...value })
    applyAppearance(saved)
}, { deep: true })

const reset = () => Object.assign(state, DEFAULT_APPEARANCE)

const resetKeys = (keys) => keys.forEach(key => { state[key] = DEFAULT_APPEARANCE[key] })

// Ô chọn màu của trình duyệt luôn cần một màu; khi đang "mặc định" thì hiện màu gốc để người dùng bắt đầu từ đó.
const ORIGINAL = { primary: '#2563eb', sidebar: '#083344', pageBg: '#f8fafc' }
const colorFor = (key) => (isHexColor(state[key]) ? state[key] : ORIGINAL[key])

const SECTIONS = [
    {
        title: 'Màu sắc',
        description: 'Màu xanh lá, đỏ, vàng của trạng thái (thành công, lỗi, cảnh báo) được giữ nguyên để dễ nhận biết.',
        colors: [
            { key: 'primary', label: 'Màu chủ đạo', hint: 'Nút chính, liên kết, viền khi chọn', presets: PRIMARY_PRESETS },
            { key: 'sidebar', label: 'Thanh menu bên trái', hint: '', presets: SIDEBAR_PRESETS },
            { key: 'pageBg', label: 'Nền trang', hint: 'Phần nền phía sau các thẻ nội dung', presets: PAGE_BG_PRESETS },
        ],
    },
]

const SLIDERS = [
    { key: 'fontScale', label: 'Cỡ chữ', unit: '%', step: 5, hint: 'Phóng to / thu nhỏ toàn bộ chữ trong giao diện', defaultLabel: '100% (mặc định)' },
    { key: 'inputHeight', label: 'Chiều cao ô nhập', unit: 'px', step: 2, hint: 'Ô nhập liệu và ô chọn (không đổi ô trong bảng và màn hình POS)', defaultLabel: 'Mặc định', zeroIsDefault: true },
    { key: 'inputFont', label: 'Cỡ chữ trong ô nhập', unit: 'px', step: 1, hint: 'Trên điện thoại cảm ứng tối thiểu 16px để trình duyệt không tự phóng to', defaultLabel: 'Mặc định', zeroIsDefault: true },
    { key: 'spacing', label: 'Khoảng cách giữa các phần tử', unit: '%', step: 5, hint: 'Khoảng cách giữa các khối, hàng nút và độ cao dòng của bảng', defaultLabel: '100% (mặc định)' },
    { key: 'radius', label: 'Độ bo góc', unit: '%', step: 10, hint: '0% là vuông vức, càng cao càng tròn', defaultLabel: '100% (mặc định)' },
]

const sliderValue = (item) => {
    const value = state[item.key]
    if (item.zeroIsDefault && !value) return LIMITS[item.key][0]
    return value
}

const setSlider = (item, event) => {
    state[item.key] = Number(event.target.value)
}

const sliderText = (item) => {
    const value = state[item.key]
    if (item.zeroIsDefault && !value) return item.defaultLabel
    return `${value}${item.unit}`
}

const isDefaultValue = (item) => state[item.key] === DEFAULT_APPEARANCE[item.key]

const onHex = (key, event) => {
    const text = event.target.value.trim()
    if (isHexColor(text)) state[key] = text.toLowerCase()
}
</script>

<template>
    <div class="space-y-3">
        <p class="rounded-lg bg-blue-50 px-3 py-2 text-xs leading-5 text-slate-600">
            Cài đặt này chỉ áp dụng cho <strong>thiết bị và trình duyệt đang dùng</strong> (máy tính và điện thoại có thể chọn khác nhau) và được lưu tự động.
        </p>

        <!-- MÀU SẮC -->
        <section v-for="section in SECTIONS" :key="section.title" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <div>
                <h3 class="text-sm font-bold text-slate-900">{{ section.title }}</h3>
                <p class="mt-0.5 text-xs text-slate-500">{{ section.description }}</p>
            </div>

            <div v-for="item in section.colors" :key="item.key" class="space-y-2 rounded-lg bg-slate-50 p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <div class="text-sm font-semibold text-slate-800">{{ item.label }}</div>
                        <div v-if="item.hint" class="text-xs text-slate-500">{{ item.hint }}</div>
                    </div>
                    <button
                        v-if="state[item.key]"
                        type="button"
                        class="text-xs font-semibold text-slate-500 underline hover:text-slate-800"
                        @click="state[item.key] = ''"
                    >Về mặc định</button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        v-for="preset in item.presets"
                        :key="preset.name"
                        type="button"
                        :title="preset.name"
                        :aria-label="preset.name"
                        class="h-8 w-8 rounded-full border-2 transition"
                        :class="state[item.key] === preset.value ? 'border-slate-900 ring-2 ring-slate-300' : 'border-white shadow ring-1 ring-slate-200'"
                        :style="{ backgroundColor: preset.value || ORIGINAL[item.key] }"
                        @click="state[item.key] = preset.value"
                    ></button>

                    <label class="ml-1 flex items-center gap-2 text-xs text-slate-600">
                        Tự chọn
                        <input
                            type="color"
                            :value="colorFor(item.key)"
                            class="h-8 w-10 cursor-pointer rounded border border-slate-300 bg-white p-0.5"
                            @input="state[item.key] = $event.target.value"
                        >
                    </label>
                    <input
                        type="text"
                        maxlength="7"
                        :value="colorFor(item.key)"
                        class="w-24 rounded-lg border border-slate-300 px-2 py-1 font-mono text-xs uppercase"
                        aria-label="Mã màu hex"
                        @change="onHex(item.key, $event)"
                    >
                </div>
            </div>
        </section>

        <!-- KÍCH CỠ -->
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <h3 class="text-sm font-bold text-slate-900">Kích cỡ và khoảng cách</h3>

            <div v-for="item in SLIDERS" :key="item.key" class="space-y-1.5 rounded-lg bg-slate-50 p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="text-sm font-semibold text-slate-800">{{ item.label }}</div>
                    <div class="flex items-center gap-2">
                        <span class="rounded-full bg-white px-2.5 py-0.5 text-xs font-bold tabular-nums text-slate-700 ring-1 ring-slate-200">{{ sliderText(item) }}</span>
                        <button
                            v-if="!isDefaultValue(item)"
                            type="button"
                            class="text-xs font-semibold text-slate-500 underline hover:text-slate-800"
                            @click="resetKeys([item.key])"
                        >Mặc định</button>
                    </div>
                </div>
                <input
                    type="range"
                    class="w-full"
                    :min="LIMITS[item.key][0]"
                    :max="LIMITS[item.key][1]"
                    :step="item.step"
                    :value="sliderValue(item)"
                    :aria-label="item.label"
                    @input="setSlider(item, $event)"
                >
                <p class="text-xs text-slate-500">{{ item.hint }}</p>
            </div>
        </section>

        <!-- XEM TRƯỚC -->
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <h3 class="text-sm font-bold text-slate-900">Xem trước</h3>
            <div class="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <div class="flex flex-wrap items-center gap-3">
                    <button type="button" class="rounded-lg bg-blue-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-700">Nút chính</button>
                    <button type="button" class="rounded-lg border border-blue-200 bg-blue-50 px-3.5 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-100">Nút phụ</button>
                    <button type="button" class="rounded-lg bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm">Thành công</button>
                    <button type="button" class="rounded-lg bg-red-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm">Xóa</button>
                    <a class="text-sm font-semibold text-blue-600 underline" href="#" @click.prevent>Liên kết</a>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <input type="text" placeholder="Ô nhập mẫu" class="w-full rounded-lg border border-gray-300 px-2 text-sm focus:border-blue-500 focus:ring-0">
                    <select class="w-full rounded-lg border border-gray-300 bg-white px-2 text-sm focus:border-blue-500 focus:ring-0">
                        <option>Ô chọn mẫu</option>
                        <option>Lựa chọn khác</option>
                    </select>
                </div>

                <div class="overflow-hidden rounded-lg border border-slate-200 bg-white">
                    <table class="app-data-table w-full text-left">
                        <thead>
                            <tr><th>Sản phẩm</th><th>Giá bán</th><th>Tồn</th></tr>
                        </thead>
                        <tbody>
                            <tr><td>Ốp lưng iPhone</td><td>120.000</td><td>15</td></tr>
                            <tr><td>Cường lực Samsung</td><td>80.000</td><td>32</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <span class="rounded-full bg-blue-100 px-2.5 py-1 text-xs font-bold text-blue-700">Nhãn màu chủ đạo</span>
                    <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-700">Đang bán</span>
                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-700">Sắp hết</span>
                    <span class="text-[11px] text-slate-500">Chữ chú thích nhỏ</span>
                </div>
            </div>
        </section>

        <div class="flex justify-end">
            <button
                type="button"
                class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                @click="reset"
            >
                <RotateCcw :size="15" /> Khôi phục giao diện gốc
            </button>
        </div>
    </div>
</template>
