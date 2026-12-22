<script setup>
import HighlightText from '@/Components/UI/HighlightText.vue'

// Bí danh của HighlightText để mọi ô tìm kiếm trong dự án dùng chung một cách tô vàng / rút gọn.
defineProps({
    text: { type: [String, Number], default: '' },
    keyword: { type: String, default: '' },
})
</script>

<template>
    <HighlightText :text="text" :keyword="keyword" />
</template>
