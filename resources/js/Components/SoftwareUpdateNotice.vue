<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { Download, X } from 'lucide-vue-next'

const page = usePage()
const release = ref(null)
const dismissed = ref(false)
let timer = null
let checking = false

const check = async (refresh = false) => {
    if (!(page.props.auth?.permissions || []).includes('settings.edit')) return
    if (checking) return
    checking = true
    try {
        const response = await window.axios.get(route('settings.software-update.status'), { params: refresh ? { refresh: 1 } : {} })
        release.value = response.data?.has_update === true ? response.data.latest : null
        dismissed.value = release.value
            ? localStorage.getItem(`qlbh-update-dismissed-${release.value.tag}`) === '1'
            : false
    } catch (_) { /* Keep background release checks quiet when GitHub is unreachable. */ }
    finally { checking = false }
}

const dismiss = () => {
    if (release.value?.tag) localStorage.setItem(`qlbh-update-dismissed-${release.value.tag}`, '1')
    dismissed.value = true
}

onMounted(() => {
    check(true)
    timer = setInterval(() => check(true), 30 * 60 * 1000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
    <div v-if="release && !dismissed" class="mx-auto flex w-full max-w-[1760px] items-center gap-3 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-950 shadow-sm sm:px-4">
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-800"><Download :size="17" /></span>
        <div class="min-w-0 flex-1">
            <p class="truncate text-xs font-bold sm:text-sm">Có phiên bản QLBH mới: {{ release.name }} ({{ release.tag }})</p>
            <p class="hidden text-[11px] text-amber-800 sm:block">Mở Cài đặt để tải và áp dụng gói phù hợp với hệ điều hành này.</p>
        </div>
        <Link href="/settings?section=updates" class="shrink-0 rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800">Xem bản mới</Link>
        <button type="button" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-amber-800 hover:bg-amber-100" aria-label="Ẩn thông báo phiên bản" @click="dismiss"><X :size="16" /></button>
    </div>
</template>
