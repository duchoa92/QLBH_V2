<script setup>
import SearchHighlight from '@/Components/UI/SearchHighlight.vue'
import SearchMatchLine from '@/Components/UI/SearchMatchLine.vue'

// Danh sách kết quả tìm kiếm toàn hệ thống (dùng chung cho ô tìm của trang và cửa sổ Ctrl+K).
defineProps({
    groups: { type: Array, default: () => [] },
    more: { type: Array, default: () => [] },
    total: { type: Number, default: 0 },
    loading: { type: Boolean, default: false },
    keyword: { type: String, default: '' },
    activeIndex: { type: Number, default: -1 },
})
const emit = defineEmits(['select', 'hover', 'expand'])

const tones = {
    green: 'bg-emerald-50 text-emerald-700',
    red: 'bg-rose-50 text-rose-700',
    amber: 'bg-amber-50 text-amber-800',
    blue: 'bg-blue-50 text-blue-700',
    slate: 'bg-slate-100 text-slate-600',
}

// Ctrl/Cmd/Shift + bấm: để trình duyệt mở tab mới, không rời trang đang làm việc.
const open = (event, name, payload) => {
    if (event.ctrlKey || event.metaKey || event.shiftKey) return
    event.preventDefault()
    emit(name, payload)
}
</script>

<template>
    <div>
        <div v-if="loading && !total" class="px-4 py-4 text-center text-xs font-medium text-slate-500">Đang tìm trong dữ liệu...</div>
        <div v-else-if="!total" class="px-4 py-4 text-center text-xs font-medium text-slate-500">Không tìm thấy kết quả phù hợp.</div>
        <div v-else>
            <section v-for="group in groups" :key="group.type" class="mb-1 last:mb-0">
                <div class="sticky top-0 z-10 flex items-center justify-between rounded-lg bg-slate-100/95 px-3 py-1 text-[11px] font-extrabold uppercase tracking-wide text-slate-600 backdrop-blur">
                    <span>{{ group.type }}</span>
                </div>
                <div class="mt-0.5 space-y-0.5">
                    <a
                        v-for="{ result, index } in group.items"
                        :key="`${result.type}-${result.record.id}-${index}`"
                        :href="result.url"
                        class="flex items-center gap-2.5 rounded-xl px-2.5 py-2 transition hover:bg-blue-50/80"
                        :class="{ 'bg-blue-50/80': activeIndex === index }"
                        @click="open($event, 'select', result)"
                        @mouseenter="emit('hover', index)"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="block line-clamp-2 break-words text-sm font-bold leading-tight text-slate-800" :title="result.label"><SearchHighlight :text="result.label" :keyword="keyword" /></span>
                            <span v-if="result.detail" class="mt-0.5 block line-clamp-2 break-words text-xs text-slate-500" :title="result.detail"><SearchHighlight :text="result.detail" :keyword="keyword" /></span>
                            <SearchMatchLine :match="result.match" :keyword="keyword" :visible="['Tên', 'Chi tiết']" />
                        </span>
                        <span v-if="result.badge" class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-bold" :class="tones[result.badge.tone]">{{ result.badge.text }}</span>
                    </a>
                    <button
                        v-if="more.includes(group.type)"
                        type="button"
                        class="w-full rounded-xl px-2.5 py-2 text-center text-xs font-bold text-blue-600 transition hover:bg-blue-50"
                        @click="emit('expand', group.type)"
                    >Xem thêm {{ group.type.toLowerCase() }}</button>
                </div>
            </section>
        </div>
    </div>
</template>
