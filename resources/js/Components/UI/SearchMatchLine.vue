<script setup>
import { computed } from 'vue'
import SearchHighlight from '@/Components/UI/SearchHighlight.vue'

// Dòng "Khớp ở <trường>: <nội dung có tô vàng>" cho kết quả tìm kiếm.
// `match` do backend trả về ({ field, snippet }); chỉ hiện khi trường khớp KHÔNG nằm trong các trường
// đã hiển thị sẵn (và tô vàng) ở dòng kết quả, ví dụ khớp ở mô tả, từ khóa, mã vạch, IMEI, địa chỉ...
const props = defineProps({
    match: { type: Object, default: null },
    keyword: { type: String, default: '' },
    visible: { type: Array, default: () => ['Tên'] },
})

const show = computed(() => Boolean(props.match?.snippet) && !props.visible.includes(props.match.field))
</script>

<template>
    <div v-if="show" class="mt-0.5 truncate text-[11px] text-slate-500" :title="match.snippet">
        <span class="font-semibold text-blue-600">Khớp ở {{ match.field }}:</span>
        <SearchHighlight :text="match.snippet" :keyword="keyword" />
    </div>
</template>
