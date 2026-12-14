<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { toast } from 'vue-sonner'
import { Bell, Trash2, CheckCheck, ChevronRight, ChevronDown, ExternalLink, AlertTriangle, AlertCircle, Info, Package, FileText, Wrench, SlidersHorizontal } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import { onLiveChange } from '@/Services/liveSync'
import { useSystemAlerts } from '@/Composables/useSystemAlerts'
import { hiddenNoticeCount, restoreHiddenNotices, setNoticeBannerCollapsed, useNoticeBannerCollapsed, useNoticeFeedItems } from '@/Stores/noticeBanner'

const isOpen = ref(false)
const filterMenuOpen = ref(false)
const bellRef = ref(null)
const storedNotifications = ref([])
const activeFilter = ref('all')
const unreadCount = ref(0)
const loading = ref(false)
const loadFailed = ref(false)
const detailNotification = ref(null)
let refreshTimer
let requestPending = false

const loadNotifications = async ({ notifyError = false } = {}) => {
    if (requestPending) return
    requestPending = true
    loading.value = true
    try {
        const { data } = await axios.get('/notifications')
        if (!Array.isArray(data.notifications)) throw new Error('Invalid notifications response')
        storedNotifications.value = data.notifications
        unreadCount.value = Number(data.unread_count || 0)
        loadFailed.value = false
    } catch {
        loadFailed.value = true
        if (notifyError) toast.error('Không thể tải thông báo hệ thống')
    } finally {
        requestPending = false
        loading.value = false
    }
}

const toggleDropdown = () => {
    isOpen.value = !isOpen.value
    if (isOpen.value) loadNotifications({ notifyError: true })
}

// Cảnh báo hệ thống đang xảy ra (ổ đĩa, lịch chạy nền, mạng): luôn nằm trong chuông cho tới khi được xử lý.
const systemAlerts = useSystemAlerts()
const bannerCollapsed = useNoticeBannerCollapsed()
const feedItems = useNoticeFeedItems()
const bannerHasItems = computed(() => systemAlerts.value.length + feedItems.value.length > 0)
const notifications = computed(() => [
    ...systemAlerts.value.map(alert => ({ ...alert, live: true, read: false, time: 'Đang xảy ra' })),
    ...storedNotifications.value,
])

// Mức độ quan trọng → màu sắc.
const LEVELS = {
    danger: { label: 'Quan trọng', bar: 'border-l-rose-500', row: 'bg-rose-50/70 hover:bg-rose-50', icon: 'bg-rose-100 text-rose-600', chip: 'bg-rose-100 text-rose-700', button: 'border-rose-200 bg-rose-50 text-rose-600 hover:bg-rose-100', badge: 'bg-rose-500', action: 'bg-rose-600 hover:bg-rose-700' },
    warning: { label: 'Cần chú ý', bar: 'border-l-amber-400', row: 'bg-amber-50/70 hover:bg-amber-50', icon: 'bg-amber-100 text-amber-600', chip: 'bg-amber-100 text-amber-800', button: 'border-amber-200 bg-amber-50 text-amber-600 hover:bg-amber-100', badge: 'bg-amber-500', action: 'bg-amber-600 hover:bg-amber-700' },
    info: { label: 'Thông tin', bar: 'border-l-blue-400', row: 'bg-blue-50/60 hover:bg-blue-50', icon: 'bg-blue-100 text-blue-600', chip: 'bg-blue-100 text-blue-700', button: 'border-slate-200 bg-slate-50 text-slate-600 hover:bg-slate-100', badge: 'bg-blue-500', action: 'bg-indigo-600 hover:bg-indigo-700' },
}
const levelOf = item => LEVELS[item?.level] || LEVELS.info
const RANK = { danger: 0, warning: 1, info: 2 }
const attentionItems = computed(() => notifications.value.filter(item => !item.read))
// Số trên chuông = thông báo chưa đọc + cảnh báo hệ thống; màu chuông theo mức nặng nhất trong số đó.
const badgeCount = computed(() => attentionItems.value.length)
const topLevel = computed(() => attentionItems.value.reduce((top, item) => (RANK[item.level] ?? 2) < (RANK[top] ?? 3) ? item.level : top, null))
const bellTone = computed(() => topLevel.value ? LEVELS[topLevel.value] : null)
const badgeLabel = computed(() => badgeCount.value > 9 ? '9+' : badgeCount.value)

// Câu tóm tắt một dòng cho danh sách; nội dung đầy đủ xem trong hộp chi tiết.
const summaryOf = (item) => {
    const text = String(item.summary || item.short || item.message || '').replace(/\s+/g, ' ').trim()
    return text.length > 90 ? `${text.slice(0, 87).trimEnd()}...` : text
}

const markAsRead = async (item) => {
    if (item.live) return
    if (!item.read) {
        item.read = true
        unreadCount.value = Math.max(0, unreadCount.value - 1)
        try {
            await axios.patch(`/notifications/${encodeURIComponent(item.id)}/read`)
        } catch {
            item.read = false
            unreadCount.value += 1
            toast.error('Không thể cập nhật trạng thái thông báo')
        }
    }
}

const markAllAsRead = async () => {
    try {
        await axios.patch('/notifications/read-all')
        storedNotifications.value.forEach((item) => { item.read = true })
        unreadCount.value = 0
    } catch {
        toast.error('Không thể đánh dấu đã đọc')
    }
}

// Bấm vào thông báo: mở hộp chi tiết (nội dung đầy đủ + thông tin cần thiết + nút đi tới trang liên quan).
const openNotification = (item) => {
    isOpen.value = false
    markAsRead(item)
    detailNotification.value = item
}

const openNotificationTarget = () => {
    const url = detailNotification.value?.url
    detailNotification.value = null
    if (url) router.visit(url)
}

const showBannerAgain = () => {
    isOpen.value = false
    restoreHiddenNotices()
    setNoticeBannerCollapsed(false)
}

const removeNotification = async (id) => {
    const item = storedNotifications.value.find((notification) => notification.id === id)
    try {
        await axios.delete(`/notifications/${encodeURIComponent(id)}`)
        storedNotifications.value = storedNotifications.value.filter((notification) => notification.id !== id)
        if (item && !item.read) unreadCount.value = Math.max(0, unreadCount.value - 1)
    } catch {
        toast.error('Không thể xóa thông báo')
    }
}

const filters = [
    { id: 'all', label: 'Tất cả' },
    { id: 'unread', label: 'Chưa đọc' },
    { id: 'read', label: 'Đã đọc' },
    { id: 'order', label: 'Đơn hàng' },
    { id: 'repair', label: 'Sửa chữa' },
    { id: 'system', label: 'Hệ thống' },
]
const activeFilterLabel = computed(() => filters.find(filter => filter.id === activeFilter.value)?.label || 'Tất cả')
const filterCount = (filterId) => {
    if (filterId === 'all') return notifications.value.length
    if (filterId === 'unread') return notifications.value.filter(item => !item.read).length
    if (filterId === 'read') return notifications.value.filter(item => item.read).length
    return notifications.value.filter(item => item.category === filterId).length
}
const filteredNotifications = computed(() => notifications.value.filter((item) => {
    if (activeFilter.value === 'unread') return !item.read
    if (activeFilter.value === 'read') return item.read
    if (['order', 'repair', 'system'].includes(activeFilter.value)) return item.category === activeFilter.value
    return true
}))
const getIcon = (item) => {
    if (item.level === 'danger') return AlertCircle
    if (item.level === 'warning') return AlertTriangle
    if (item.type === 'repair') return Wrench
    if (item.type === 'sale') return FileText
    if (item.live) return Info
    return Package
}

// Đồng bộ định kỳ để chuông nhận sự kiện mới từ máy chủ.
const refresh = () => {
    if (!document.hidden) loadNotifications()
}

// Tắt dropdown khi click ngoài
const handleClickOutside = (e) => {
    if (bellRef.value && !bellRef.value.contains(e.target)) {
        isOpen.value = false
    }
}

let offLive = null
onMounted(() => {
    loadNotifications()
    offLive = onLiveChange(['notifications'], refresh)
    refreshTimer = window.setInterval(refresh, 60000)
    document.addEventListener('mousedown', handleClickOutside)
})
onBeforeUnmount(() => {
    offLive?.()
    window.clearInterval(refreshTimer)
    document.removeEventListener('mousedown', handleClickOutside)
})
</script>

<template>
    <div ref="bellRef" class="relative shrink-0">
        <!-- NÚT CHUÔNG: màu theo mức độ quan trọng cao nhất đang có -->
        <button
            type="button"
            @click="toggleDropdown"
            class="relative flex h-10 w-10 items-center justify-center rounded-xl border transition shrink-0 active:scale-95 sm:h-9 sm:w-9"
            :class="bellTone ? bellTone.button : 'border-slate-200 bg-slate-50 text-slate-600 hover:bg-slate-100'"
            :title="badgeCount > 0 ? `${badgeCount} thông báo cần xem` : 'Thông báo'"
            aria-label="Thông báo"
        >
            <Bell :size="18" :class="topLevel === 'danger' && 'bell-ring'" />

            <span
                v-if="badgeCount > 0"
                class="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[10px] font-black text-white shadow-xs"
                :class="[bellTone?.badge || 'bg-blue-500', topLevel === 'danger' && 'animate-[pulse_0.9s_ease-in-out_infinite]']"
            >
                {{ badgeLabel }}
            </span>
        </button>

        <!-- DROPDOWN DANH SÁCH THÔNG BÁO -->
        <div
            v-if="isOpen"
            class="fixed inset-x-2 top-[4.25rem] z-50 sm:absolute sm:inset-x-auto sm:top-auto sm:right-0 sm:mt-2 sm:w-96 rounded-2xl bg-white p-2 shadow-2xl border border-slate-100 z-50 text-xs animate-in fade-in slide-in-from-top-2 duration-150"
        >
            <!-- HEADER: bộ lọc kèm số lượng, không có chữ "Thông báo" -->
            <div class="mb-1 flex min-w-0 items-center gap-2 border-b border-slate-100 px-1 py-2">
                <div class="relative min-w-0 flex-1">
                    <button
                        type="button"
                        aria-label="Lọc thông báo"
                        :aria-expanded="filterMenuOpen"
                        @click="filterMenuOpen = !filterMenuOpen"
                        class="flex h-8 w-full min-w-0 items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-50 px-2 text-left text-xs font-semibold text-slate-700 transition hover:border-blue-300 hover:bg-white focus:outline-none focus:ring-2 focus:ring-blue-100"
                    >
                        <SlidersHorizontal :size="14" class="shrink-0 text-slate-500" />
                        <span class="min-w-0 flex-1 truncate">{{ activeFilterLabel }}</span>
                        <span
                            v-if="badgeCount > 0"
                            class="shrink-0 rounded-full px-1.5 py-0.5 text-[10px] font-black text-white"
                            :class="bellTone?.badge || 'bg-blue-500'"
                            :title="`${badgeCount} chưa xem`"
                        >{{ badgeLabel }}</span>
                    </button>
                    <div v-if="filterMenuOpen" class="absolute left-0 top-full z-[60] mt-1 w-48 max-w-[calc(100vw-1.5rem)] overflow-hidden rounded-xl border border-slate-200 bg-white p-1 shadow-xl">
                        <button
                            v-for="filter in filters"
                            :key="filter.id"
                            type="button"
                            class="flex w-full items-center justify-between rounded-lg px-2.5 py-2 text-left text-xs font-medium transition"
                            :class="activeFilter === filter.id ? 'bg-blue-50 text-blue-700' : 'text-slate-700 hover:bg-slate-50'"
                            @click="activeFilter = filter.id; filterMenuOpen = false"
                        >
                            <span>{{ filter.label }}</span>
                            <span class="ml-3 rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-500">{{ filterCount(filter.id) }}</span>
                        </button>
                    </div>
                </div>
                <button
                    v-if="unreadCount > 0"
                    type="button"
                    @click="markAllAsRead"
                    aria-label="Đánh dấu đã đọc"
                    title="Đánh dấu đã đọc"
                    class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-lg p-1 text-[11px] font-semibold text-blue-600 hover:bg-blue-50 hover:text-blue-700 transition"
                >
                    <CheckCheck :size="16" />
                    <span class="hidden sm:inline">Đánh dấu đã đọc</span>
                </button>
            </div>

            <!-- DANH SÁCH: mỗi dòng ngắn gọn, màu theo mức độ -->
            <div class="max-h-[min(60dvh,calc(100dvh-9rem))] overflow-y-auto space-y-1 pr-0.5 sm:max-h-80">
                <div
                    v-for="item in filteredNotifications"
                    :key="item.id"
                    @click="openNotification(item)"
                    class="group relative flex cursor-pointer items-center gap-2.5 rounded-xl p-2 transition-all"
                    :class="item.read ? 'bg-white opacity-70 hover:bg-slate-50 hover:opacity-100' : levelOf(item).row"
                >
                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg shadow-xs" :class="levelOf(item).icon">
                        <component :is="getIcon(item)" :size="16" />
                    </div>

                    <div class="min-w-0 flex-1">
                        <p class="truncate leading-snug" :class="item.read ? 'font-medium text-slate-500' : 'font-bold text-slate-900'">{{ item.title }}</p>
                        <p class="truncate leading-snug" :class="item.read ? 'text-slate-400' : 'text-slate-600'">{{ summaryOf(item) }}</p>
                        <p class="mt-0.5 text-[10px] font-medium text-slate-400">{{ item.time }}</p>
                    </div>

                    <span v-if="!item.read" class="h-2 w-2 shrink-0 rounded-full bg-blue-500" title="Chưa đọc"></span>
                    <button
                        v-if="!item.live"
                        type="button"
                        @click.stop="removeNotification(item.id)"
                        class="p-2 text-slate-400 sm:p-1 sm:opacity-0 sm:group-hover:opacity-100 hover:text-rose-600 transition"
                        title="Xóa thông báo"
                    >
                        <Trash2 :size="13" />
                    </button>
                    <ChevronRight v-else :size="14" class="shrink-0 text-slate-300" />
                </div>

                <div v-if="loading && !notifications.length" class="py-8 text-center text-slate-400 font-medium">
                    Đang tải thông báo...
                </div>
                <div v-else-if="loadFailed && !notifications.length" class="py-6 text-center text-slate-500">
                    <p>Chưa tải được thông báo.</p>
                    <button type="button" class="mt-2 font-semibold text-emerald-700 hover:underline" @click.stop="loadNotifications({ notifyError: true })">Thử lại</button>
                </div>
                <div v-else-if="!notifications.length" class="py-8 text-center text-slate-400 font-medium">
                    Không có thông báo nào
                </div>
                <div v-else-if="!filteredNotifications.length" class="py-8 text-center text-slate-400 font-medium">
                    Không có thông báo phù hợp với bộ lọc
                </div>
            </div>

            <!-- Banner đã thu gọn: cho phép hiện lại -->
            <button
                v-if="(bannerCollapsed && bannerHasItems) || hiddenNoticeCount > 0"
                type="button"
                class="mt-1 flex w-full items-center justify-center gap-1.5 rounded-xl border border-dashed border-slate-300 py-1.5 text-[11px] font-semibold text-slate-600 hover:bg-slate-50"
                @click="showBannerAgain"
            >
                <ChevronDown :size="14" />Hiện lại thanh thông báo{{ hiddenNoticeCount ? ` (${hiddenNoticeCount} đã ẩn)` : '' }}
            </button>
        </div>

        <!-- CHI TIẾT: nội dung đầy đủ + thông tin cần thiết -->
        <BaseModal v-if="detailNotification" :title="detailNotification.title" size="sm" @close="detailNotification = null">
            <div class="space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full px-2.5 py-0.5 text-[11px] font-bold" :class="levelOf(detailNotification).chip">{{ levelOf(detailNotification).label }}</span>
                    <span v-if="detailNotification.time" class="text-xs text-slate-400">{{ detailNotification.time }}</span>
                </div>
                <p class="whitespace-pre-line text-sm leading-relaxed text-slate-700">{{ detailNotification.message || 'Không có nội dung chi tiết.' }}</p>
                <dl v-if="detailNotification.details?.length" class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 text-sm">
                    <div v-for="row in detailNotification.details" :key="row.label" class="flex items-start justify-between gap-4 px-3 py-2">
                        <dt class="shrink-0 text-slate-500">{{ row.label }}</dt>
                        <dd class="min-w-0 break-words text-right font-semibold text-slate-900">{{ row.value }}</dd>
                    </div>
                </dl>
            </div>
            <template v-if="!detailNotification.live || detailNotification.url" #footer>
                <div class="flex items-center justify-between gap-2">
                    <button
                        v-if="!detailNotification.live"
                        type="button"
                        title="Xóa thông báo" aria-label="Xóa thông báo"
                        class="inline-flex items-center gap-1 rounded-xl px-3 py-2 text-sm font-semibold text-slate-500 hover:bg-rose-50 hover:text-rose-600"
                        @click="removeNotification(detailNotification.id); detailNotification = null"
                    ><Trash2 :size="16" /></button>
                    <span v-else />
                    <div class="flex gap-2">
                        <button
                            v-if="detailNotification.url"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-xl px-4 py-2 text-sm font-bold text-white"
                            :class="levelOf(detailNotification).action"
                            @click="openNotificationTarget"
                        >{{ detailNotification.action_label || 'Xem chi tiết' }} <ExternalLink :size="14" /></button>
                    </div>
                </div>
            </template>
        </BaseModal>
    </div>
</template>

<style scoped>
.bell-ring { animation: bell-ring 2.4s ease-in-out infinite; transform-origin: 50% 10%; }
@keyframes bell-ring {
    0%, 70%, 100% { transform: rotate(0); }
    75% { transform: rotate(-14deg); }
    80% { transform: rotate(12deg); }
    85% { transform: rotate(-9deg); }
    90% { transform: rotate(6deg); }
}
@media (prefers-reduced-motion: reduce) { .bell-ring { animation: none; } }
</style>
