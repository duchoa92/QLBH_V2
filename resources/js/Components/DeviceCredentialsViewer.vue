<script setup>
import { ref } from 'vue'
import axios from 'axios'
import { KeyRound, Eye, EyeOff, Loader2, X, Copy } from 'lucide-vue-next'

const props = defineProps({
    saleItemId: { type: [Number, String], required: true },
    compact: { type: Boolean, default: false },
})

const open = ref(false)
const loading = ref(false)
const error = ref('')
const data = ref(null)
const reveal = ref(false)

async function toggle() {
    if (open.value) {
        close()
        return
    }
    open.value = true
    loading.value = true
    error.value = ''
    try {
        const res = await axios.get(route('sale-items.credentials', props.saleItemId))
        data.value = res.data
    } catch (e) {
        error.value = e?.response?.status === 403 ? 'Bạn không có quyền xem thông tin này.' : 'Không tải được thông tin.'
    } finally {
        loading.value = false
    }
}

function close() {
    open.value = false
    reveal.value = false
    data.value = null
}

function copy(value) {
    try { navigator.clipboard?.writeText(value || '') } catch (e) { /* bỏ qua */ }
}

const rows = [
    { key: 'screen_password', label: 'Mật khẩu máy' },
    { key: 'account_email', label: 'TK đăng nhập', plain: true },
    { key: 'account_password', label: 'Mật khẩu tài khoản' },
]
</script>

<template>
    <span class="inline-block">
        <button type="button" class="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800 hover:bg-amber-100" @click.stop="toggle">
            <KeyRound :size="12" /> {{ open ? 'Ẩn mật khẩu / tài khoản' : 'Xem mật khẩu / tài khoản' }}
        </button>
        <div v-if="open" class="mt-1.5 w-full min-w-[240px] max-w-sm rounded-lg border border-amber-200 bg-white p-2.5 text-xs shadow-sm" @click.stop>
            <div v-if="loading" class="flex items-center gap-1.5 text-slate-500"><Loader2 :size="13" class="animate-spin" /> Đang tải...</div>
            <div v-else-if="error" class="text-rose-600">{{ error }}</div>
            <template v-else-if="data">
                <div class="mb-1.5 flex items-center justify-between">
                    <button type="button" class="inline-flex items-center gap-1 font-semibold text-slate-600 hover:text-slate-900" @click="reveal = !reveal">
                        <component :is="reveal ? EyeOff : Eye" :size="13" /> {{ reveal ? 'Ẩn giá trị' : 'Hiện giá trị' }}
                    </button>
                    <button type="button" class="text-slate-400 hover:text-slate-700" aria-label="Đóng" @click="close"><X :size="13" /></button>
                </div>
                <div v-for="row in rows" :key="row.key" class="flex items-center justify-between gap-2 border-t border-slate-100 py-1">
                    <span class="text-slate-500">{{ row.label }}</span>
                    <span class="flex min-w-0 items-center gap-1.5">
                        <span class="truncate font-mono font-semibold text-slate-800">
                            <template v-if="!data[row.key]">—</template>
                            <template v-else-if="reveal || row.plain">{{ data[row.key] }}</template>
                            <template v-else>••••••••</template>
                        </span>
                        <button v-if="data[row.key]" type="button" class="text-slate-400 hover:text-slate-700" aria-label="Sao chép" @click="copy(data[row.key])"><Copy :size="12" /></button>
                    </span>
                </div>
            </template>
        </div>
    </span>
</template>
