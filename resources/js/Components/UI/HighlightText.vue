<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { excerptSegments, highlightSegments } from '@/utils/highlight'

// Thành phần tô vàng DUY NHẤT của toàn dự án (SearchHighlight chỉ là bí danh của file này):
// không phân biệt hoa/thường + dấu tiếng Việt, nhiều từ, đảo thứ tự, gõ gần đúng.
// Khi chỗ hiển thị quá hẹp (bị cắt bớt), tự rút gọn thành đoạn quanh phần khớp: "…thoại redmi Note 14 5G có NFC…".
const props = defineProps({
    text: { type: [String, Number], default: '' },
    keyword: { type: String, default: '' },
    clip: { type: Boolean, default: true },
})

const root = ref(null)
const clipped = ref(false)

const full = computed(() => highlightSegments(props.text, props.keyword))
const segments = computed(() => (clipped.value ? excerptSegments(full.value) : full.value))

// Khung đang giới hạn bề rộng: tổ tiên gần nhất không phải inline.
const host = () => {
    let node = root.value?.parentElement
    for (let depth = 0; node && depth < 3; depth++, node = node.parentElement) {
        if (getComputedStyle(node).display !== 'inline') return node
    }
    return null
}

let lastWidth = -1
const measure = async () => {
    const hasHit = props.clip && String(props.keyword ?? '').trim() !== '' && full.value.some(segment => segment.hit)
    if (!hasHit) { clipped.value = false; return }
    clipped.value = false // đo bản đầy đủ trước khi quyết định rút gọn (xong trước khi trình duyệt vẽ)
    await nextTick()
    const box = host()
    lastWidth = box ? box.clientWidth : -1
    clipped.value = !!box && (box.scrollWidth > box.clientWidth + 1 || box.scrollHeight > box.clientHeight + 1)
}

let observer = null
onMounted(() => {
    measure()
    const box = host()
    if (box && typeof ResizeObserver !== 'undefined') {
        observer = new ResizeObserver(() => { if (box.clientWidth !== lastWidth) measure() })
        observer.observe(box)
    }
})
onBeforeUnmount(() => observer?.disconnect())
watch(() => [props.text, props.keyword], measure)
</script>

<template>
    <span ref="root" :title="clipped ? String(text) : undefined"><template v-for="(segment, index) in segments" :key="index"><mark v-if="segment.hit" class="search-mark">{{ segment.text }}</mark><template v-else>{{ segment.text }}</template></template></span>
</template>
