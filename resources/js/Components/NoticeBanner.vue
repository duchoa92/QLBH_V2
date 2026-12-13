<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { AlertCircle, BellRing, ChevronLeft, ChevronRight, EyeOff, Wrench, X } from 'lucide-vue-next'
import { useSystemAlerts } from '@/Composables/useSystemAlerts'
import { hiddenNoticeKeys, hideNotice, setNoticeBannerCollapsed, useNoticeBannerCollapsed, useNoticeFeedItems } from '@/Stores/noticeBanner'

// Một banner duy nhất: cảnh báo hệ thống + thông báo ở Tổng quan, tự chạy luân phiên, mức khẩn lên trước.
const RANK = { danger: 0, warning: 1, info: 2 }
const TONES = {
    danger: { bar: 'from-rose-500 to-red-600', soft: 'bg-rose-100 text-rose-700', label: 'Quan trọng' },
    warning: { bar: 'from-amber-400 to-orange-500', soft: 'bg-amber-100 text-amber-800', label: 'Cần chú ý' },
    info: { bar: 'from-blue-500 to-indigo-600', soft: 'bg-blue-100 text-blue-700', label: 'Thông tin' },
}

const systemAlerts = useSystemAlerts()
const collapsed = useNoticeBannerCollapsed()
const feedItems = useNoticeFeedItems()

const items = computed(() => {
    const fromSystem = systemAlerts.value.map(alert => ({
        key: alert.id, kind: 'alert', level: alert.level, label: 'Cảnh báo hệ thống',
        title: alert.title, detail: alert.summary, badge: TONES[alert.level].label, url: alert.url, cta: alert.action_label,
    }))
    const fromPage = feedItems.value.map(item => ({ ...item, level: item.level || 'info' }))
    return [...fromSystem, ...fromPage]
        .filter(item => !hiddenNoticeKeys.value.has(item.key))
        .map((item, index) => ({ item, index }))
        .sort((a, b) => RANK[a.item.level] - RANK[b.item.level] || a.index - b.index)
        .map(({ item }) => item)
})

const index = ref(0)
const paused = ref(false)
const current = computed(() => items.value[index.value % Math.max(items.value.length, 1)] || null)
const tone = computed(() => TONES[current.value?.level] || TONES.info)
const move = (step) => {
    const total = items.value.length
    if (total < 2) return
    index.value = (index.value + step + total) % total
}
watch(() => items.value.length, (total) => { if (index.value >= total) index.value = 0 })

let timer = null
onMounted(() => { timer = setInterval(() => { if (!paused.value && !document.hidden) move(1) }, 5000) })
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
    <section
        v-if="current && !collapsed"
        role="alert"
        class="overflow-hidden rounded-2xl bg-gradient-to-r text-white shadow-lg transition-colors duration-500"
        :class="tone.bar"
        @mouseenter="paused = true"
        @mouseleave="paused = false"
        @focusin="paused = true"
        @focusout="paused = false"
    >
        <Transition name="notice" mode="out-in">
            <div :key="current.key" class="px-4 py-3 sm:flex sm:items-center sm:gap-3">
                <div class="flex min-w-0 items-start gap-3 sm:flex-1 sm:items-center">
                    <span class="relative mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-white/20 sm:mt-0 sm:h-11 sm:w-11">
                        <span class="absolute inset-0 animate-ping rounded-full bg-white/25"></span>
                        <Wrench v-if="current.kind === 'todo'" :size="22" class="relative" />
                        <AlertCircle v-else-if="current.level === 'danger'" :size="22" class="notice-shake relative" />
                        <BellRing v-else :size="22" class="notice-shake relative" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="text-[11px] font-bold uppercase tracking-wider text-white/80">{{ current.label }}</div>
                        <div class="notice-clamp text-[15px] font-extrabold leading-snug sm:truncate sm:text-lg sm:leading-tight">{{ current.title }}</div>
                        <div v-if="current.detail" class="notice-clamp mt-0.5 text-sm leading-snug text-white/90 sm:truncate">{{ current.detail }}</div>
                    </div>
                </div>
                <div class="mt-3 flex items-center justify-between gap-2 sm:mt-0 sm:shrink-0 sm:justify-end sm:gap-3">
                    <span v-if="current.badge" class="shrink-0 rounded-full bg-white px-3 py-1 text-xs font-extrabold" :class="tone.soft">{{ current.badge }}</span>
                    <Link v-if="current.url" :href="current.url" class="inline-flex shrink-0 items-center gap-1 rounded-xl bg-white/95 px-3 py-1.5 text-sm font-bold text-slate-800 shadow-sm transition hover:bg-white">
                        {{ current.cta || 'Xem' }}<ChevronRight :size="16" />
                    </Link>
                    <button
                        type="button"
                        class="inline-flex h-8 shrink-0 items-center gap-1 rounded-xl bg-white/20 px-2.5 text-xs font-bold text-white transition hover:bg-white/30"
                        title="Ẩn thông báo này (đến hết hôm nay)"
                        aria-label="Ẩn thông báo này"
                        @click="hideNotice(current.key)"
                    ><EyeOff :size="15" /><span class="hidden sm:inline">Ẩn</span></button>
                    <button
                        type="button"
                        class="inline-flex h-8 shrink-0 items-center gap-1 rounded-xl bg-white/20 px-2.5 text-xs font-bold text-white transition hover:bg-white/30"
                        title="Tắt toàn bộ banner (vẫn xem được trong quả chuông)"
                        aria-label="Tắt toàn bộ banner thông báo"
                        @click="setNoticeBannerCollapsed(true)"
                    ><X :size="15" /><span class="hidden sm:inline">Tắt</span></button>
                </div>
            </div>
        </Transition>
        <div v-if="items.length > 1" class="flex items-center justify-between gap-2 bg-black/10 px-3 py-1">
            <button type="button" class="rounded-md p-0.5 text-white/80 hover:bg-white/15 hover:text-white" aria-label="Thông báo trước" @click="move(-1)"><ChevronLeft :size="16" /></button>
            <div class="flex items-center gap-1.5">
                <button
                    v-for="(entry, position) in items"
                    :key="entry.key"
                    type="button"
                    class="hidden h-1.5 rounded-full transition-all sm:block"
                    :class="position === index % items.length ? 'w-5 bg-white' : 'w-1.5 bg-white/50 hover:bg-white/80'"
                    :aria-label="`Xem thông báo ${position + 1}`"
                    @click="index = position"
                ></button>
                <span class="ml-1 text-[11px] font-semibold text-white/80">{{ (index % items.length) + 1 }}/{{ items.length }}</span>
            </div>
            <button type="button" class="rounded-md p-0.5 text-white/80 hover:bg-white/15 hover:text-white" aria-label="Thông báo sau" @click="move(1)"><ChevronRight :size="16" /></button>
        </div>
    </section>
</template>

<style scoped>
.notice-clamp { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
@media (min-width: 640px) { .notice-clamp { display: block; -webkit-line-clamp: unset; } }
.notice-enter-active,
.notice-leave-active { transition: opacity 0.25s ease, transform 0.25s ease; }
.notice-enter-from { opacity: 0; transform: translateX(16px); }
.notice-leave-to { opacity: 0; transform: translateX(-16px); }
.notice-shake { animation: notice-shake 2.4s ease-in-out infinite; transform-origin: 50% 0; }
@keyframes notice-shake {
    0%, 70%, 100% { transform: rotate(0); }
    75% { transform: rotate(-14deg); }
    80% { transform: rotate(12deg); }
    85% { transform: rotate(-9deg); }
    90% { transform: rotate(6deg); }
}
@media (prefers-reduced-motion: reduce) {
    .notice-shake { animation: none; }
}
</style>
