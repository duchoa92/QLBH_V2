<script setup>
import { onMounted, ref } from 'vue'
import { Download, ExternalLink, RefreshCw, Save, ShieldCheck, TriangleAlert } from 'lucide-vue-next'
import ActionButton from '@/Components/UI/ActionButton.vue'

const loading = ref(false)
const saving = ref(false)
const notice = ref('')
const state = ref(null)
const config = ref({ repository: '', branch: '', token: '', clear_token: false })

const check = async (refresh = false) => {
    loading.value = true
    notice.value = ''
    try {
        const response = await window.axios.get(route('settings.software-update.status'), { params: refresh ? { refresh: 1 } : {} })
        state.value = response.data
        if (!config.value.repository) config.value.repository = response.data.repository || ''
        if (!config.value.branch) config.value.branch = response.data.branch || 'main'
    } catch (error) {
        state.value = error.response?.data || state.value
        notice.value = error.response?.data?.message || 'Không kết nối được GitHub. Hãy thử lại sau.'
    } finally {
        loading.value = false
    }
}

const save = async () => {
    saving.value = true
    notice.value = ''
    try {
        await window.axios.post(route('settings.software-update.save'), config.value)
        config.value.token = ''
        config.value.clear_token = false
        notice.value = 'Đã lưu cấu hình kho cập nhật.'
        await check(true)
    } catch (error) {
        notice.value = error.response?.data?.message
            || Object.values(error.response?.data?.errors || {})[0]?.[0]
            || 'Không lưu được cấu hình cập nhật.'
    } finally {
        saving.value = false
    }
}

const publishedAt = value => value ? new Date(value).toLocaleString('vi-VN') : ''
onMounted(() => check())
</script>

<template>
    <div class="space-y-4">
        <section class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Phiên bản đang chạy</h3>
                    <p class="mt-1 text-xs text-slate-500">{{ state?.current?.version || 'Đang đọc phiên bản…' }}<template v-if="state?.current?.commit"> · {{ state.current.commit.slice(0, 12) }}</template></p>
                </div>
                <ActionButton variant="secondary" :disabled="loading" @click="check(true)">
                    <RefreshCw :size="15" :class="loading ? 'animate-spin' : ''" />
                    {{ loading ? 'Đang kiểm tra…' : 'Kiểm tra phiên bản mới' }}
                </ActionButton>
            </div>

            <div v-if="state?.has_update === true" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3.5">
                <p class="flex items-center gap-2 text-sm font-bold text-amber-900"><Download :size="17" />Có phiên bản mới: {{ state.latest?.name }} ({{ state.latest?.tag }})</p>
                <p class="mt-1 text-xs leading-5 text-amber-800">Phát hành {{ publishedAt(state.latest?.published_at) }}. Tải bản Ubuntu và dùng Ubuntu Manager để cài đặt, giữ nguyên dữ liệu cửa hàng.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <a v-if="state.latest?.ubuntu_download_url" :href="state.latest.ubuntu_download_url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800"><Download :size="14" />Tải gói Ubuntu</a>
                    <a :href="state.latest?.url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-semibold text-amber-900 hover:bg-amber-100"><ExternalLink :size="14" />Xem ghi chú phát hành</a>
                </div>
            </div>
            <p v-else-if="state?.has_update === false" class="mt-4 flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs font-semibold text-emerald-800"><ShieldCheck :size="16" />QLBH đang ở phiên bản mới nhất ({{ state.latest?.tag }}).</p>
            <p v-else-if="state?.has_update === null && state?.configured" class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-600">Chưa thể so sánh phiên bản hiện tại. Hãy cài từ gói phát hành có file release.json chứa số phiên bản.</p>
            <p v-else-if="state && !state.configured" class="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs leading-5 text-blue-800">Chưa cấu hình kho GitHub. Nhập địa chỉ kho bên dưới để bật kiểm tra và thông báo phiên bản mới.</p>
            <p v-if="notice || state?.message" class="mt-3 flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs leading-5 text-rose-700"><TriangleAlert :size="15" class="mt-0.5 shrink-0" />{{ notice || state.message }}</p>
        </section>

        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <div>
                <h3 class="text-sm font-bold text-slate-900">Nguồn phát hành GitHub</h3>
                <p class="mt-1 text-xs leading-5 text-slate-500">Kho public không cần token. Kho private dùng token chỉ có quyền đọc metadata và release; token được mã hóa khi lưu.</p>
            </div>
            <label class="block text-xs font-semibold text-slate-700">Địa chỉ repository
                <input v-model="config.repository" type="text" maxlength="255" placeholder="https://github.com/owner/QLBH" class="mt-1 w-full rounded-xl border-slate-200 text-sm font-normal" />
            </label>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block text-xs font-semibold text-slate-700">Nhánh Ubuntu Manager theo dõi
                    <input v-model="config.branch" maxlength="120" placeholder="main" class="mt-1 w-full rounded-xl border-slate-200 text-sm font-normal" />
                </label>
                <label class="block text-xs font-semibold text-slate-700">GitHub token {{ state?.has_token ? '(đã lưu, để trống để giữ nguyên)' : '(chỉ cần với repo private)' }}
                    <input v-model="config.token" type="password" autocomplete="new-password" maxlength="500" placeholder="github_pat_…" class="mt-1 w-full rounded-xl border-slate-200 text-sm font-normal" />
                </label>
            </div>
            <label v-if="state?.has_token" class="flex items-center gap-2 text-xs text-slate-600">
                <input v-model="config.clear_token" type="checkbox" class="rounded border-slate-300 text-rose-600" />Xóa token đã lưu
            </label>
            <div class="flex justify-end">
                <ActionButton :disabled="saving || !config.repository.trim() || !config.branch.trim()" @click="save">
                    <Save :size="15" />{{ saving ? 'Đang lưu…' : 'Lưu và kiểm tra' }}
                </ActionButton>
            </div>
        </section>
        <p class="text-[11px] leading-5 text-slate-500">Web sẽ báo khi GitHub có release mới. Tác vụ cập nhật tệp hệ thống cần quyền máy chủ, vì vậy hãy dùng Ubuntu Manager để cài bản mới; trang web không tự chạy lệnh quản trị bằng quyền root.</p>
    </div>
</template>
