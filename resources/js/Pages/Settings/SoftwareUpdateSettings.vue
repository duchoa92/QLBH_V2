<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { Check, Download, ExternalLink, RefreshCw, Save, ShieldCheck, TriangleAlert, Upload } from 'lucide-vue-next'
import ActionButton from '@/Components/UI/ActionButton.vue'

const loading = ref(false)
const saving = ref(false)
const notice = ref('')
const state = ref(null)
const showGithubConfig = ref(false)
const applying = ref(false)
const packageFile = ref(null)
const packageInput = ref(null)
const job = ref(null)
let jobTimer = null
let checkTimer = null
const config = ref({ repository: '', branch: '', token: '', clear_token: false })

const check = async (refresh = false) => {
    if (loading.value) return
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

const watchJob = operationId => {
    clearInterval(jobTimer)
    let connectionFailures = 0
    const poll = async () => {
        try {
            const response = await window.axios.get(route('settings.software-update.job', { operation: operationId }))
            connectionFailures = 0
            job.value = response.data
            if (['success', 'failed'].includes(job.value.state)) {
                clearInterval(jobTimer)
                applying.value = false
                if (job.value.state === 'success') await check(true)
            }
        } catch (error) {
            // The updater restarts PHP/web services. Keep polling through that brief disconnect.
            connectionFailures++
            job.value = {
                state: 'running',
                percent: job.value?.percent || 90,
                message: connectionFailures < 20
                    ? 'Máy chủ đang khởi động lại sau khi thay phiên bản…'
                    : (error.response?.data?.message || 'Web đang khởi động lại; hãy tải lại trang sau ít phút để kiểm tra phiên bản.'),
            }
            if (connectionFailures >= 80) {
                applying.value = false
                clearInterval(jobTimer)
            }
        }
    }
    poll()
    jobTimer = setInterval(poll, 1500)
}

const submitUpdateRequest = async request => {
    applying.value = true
    notice.value = ''
    job.value = { state: 'queued', percent: 1, message: 'Đang gửi yêu cầu cập nhật…' }
    try {
        const response = await request()
        watchJob(response.data.operation_id)
    } catch (error) {
        applying.value = false
        job.value = null
        notice.value = error.response?.data?.message
            || Object.values(error.response?.data?.errors || {})[0]?.[0]
            || 'Không bắt đầu được cập nhật.'
    }
}

const applyLatest = () => {
    if (!window.confirm('Web sẽ tải gói đúng hệ điều hành, sao lưu mã hiện tại, chạy migration và khởi động lại dịch vụ. Có thể mất kết nối trong lúc cập nhật. Tiếp tục?')) return
    submitUpdateRequest(() => window.axios.post(route('settings.software-update.apply-latest')))
}

const applyUploadedPackage = () => {
    if (!packageFile.value) return
    if (!window.confirm('Web sẽ cập nhật từ gói đã chọn, giữ nguyên .env và dữ liệu cửa hàng. Tiếp tục?')) return
    const payload = new FormData()
    payload.append('package', packageFile.value)
    submitUpdateRequest(() => window.axios.post(route('settings.software-update.upload'), payload, {
        headers: { 'Content-Type': 'multipart/form-data' },
        onUploadProgress: event => {
            if (event.total) job.value = { state: 'uploading', percent: Math.floor(event.loaded * 100 / event.total), message: 'Đang tải gói lên máy chủ…' }
        },
    })).then(() => { packageFile.value = null })
}

const selectPackage = event => { packageFile.value = event.target.files?.[0] || null }
const choosePackage = () => packageInput.value?.click()
onMounted(() => {
    check(true)
    checkTimer = setInterval(() => check(true), 30 * 60 * 1000)
})
onBeforeUnmount(() => {
    clearInterval(jobTimer)
    clearInterval(checkTimer)
})
</script>

<template>
    <div class="space-y-4">
        <section class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Phiên bản đang chạy</h3>
                <p class="mt-1 text-xs text-slate-500">{{ state?.current?.version || 'Đang đọc phiên bản…' }}<template v-if="state?.current?.commit"> · {{ state.current.commit.slice(0, 12) }}</template><template v-if="state?.platform"> · {{ state.platform === 'windows' ? 'Windows' : 'Ubuntu / Linux' }}</template></p>
                </div>
                <ActionButton variant="secondary" :disabled="loading" @click="check(true)">
                    <RefreshCw :size="15" :class="loading ? 'animate-spin' : ''" />
                    {{ loading ? 'Đang kiểm tra…' : 'Kiểm tra phiên bản mới' }}
                </ActionButton>
            </div>

            <div v-if="state?.has_update === true" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3.5">
                <p class="flex items-center gap-2 text-sm font-bold text-amber-900"><Download :size="17" />Có phiên bản mới: {{ state.latest?.name }} ({{ state.latest?.tag }})</p>
                <p class="mt-1 text-xs leading-5 text-amber-800">Phát hành {{ publishedAt(state.latest?.published_at) }}. Tải đúng gói {{ state.platform === 'windows' ? 'Windows' : 'Ubuntu / Linux' }} để cập nhật, giữ nguyên dữ liệu cửa hàng.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button v-if="(state.platform === 'windows' && state.latest?.windows_asset_api_url) || (state.platform !== 'windows' && state.latest?.ubuntu_asset_api_url)" type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800 disabled:opacity-60" :disabled="applying" @click="applyLatest"><Download :size="14" />{{ applying ? 'Đang cập nhật…' : 'Tải và cập nhật ngay' }}</button>
                    <button v-else type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800" @click="choosePackage"><Upload :size="14" />Chọn gói cập nhật</button>
                    <a v-if="state.platform === 'windows' && state.latest?.windows_download_url" :href="state.latest.windows_download_url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800"><Download :size="14" />Tải gói cập nhật Windows (.zip)</a>
                    <a v-else-if="state.platform !== 'windows' && state.latest?.ubuntu_download_url" :href="state.latest.ubuntu_download_url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-lg bg-amber-700 px-3 py-2 text-xs font-bold text-white hover:bg-amber-800"><Download :size="14" />Tải gói Ubuntu (.tar.gz)</a>
                    <a :href="state.latest?.url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-semibold text-amber-900 hover:bg-amber-100"><ExternalLink :size="14" />Xem ghi chú phát hành</a>
                </div>
                <p v-if="(state.platform === 'windows' && !state.latest?.windows_asset_api_url) || (state.platform !== 'windows' && !state.latest?.ubuntu_asset_api_url)" class="mt-3 rounded-lg border border-amber-200 bg-white/80 p-2.5 text-xs leading-5 text-amber-900">GitHub Release chưa có gói runtime dành cho {{ state.platform === 'windows' ? 'Windows' : 'Ubuntu / Linux' }}, nên chưa thể cập nhật tự động. Hãy chọn đúng gói ở mục “Cập nhật từ file” hoặc đính kèm gói runtime vào Release.</p>
            </div>
            <p v-else-if="state?.has_update === false" class="mt-4 flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs font-semibold text-emerald-800"><ShieldCheck :size="16" />QLBH đang ở phiên bản mới nhất ({{ state.latest?.tag }}).</p>
            <p v-else-if="state?.has_update === null && state?.configured" class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-600">Chưa thể so sánh phiên bản hiện tại. Hãy cài từ gói phát hành có file release.json chứa số phiên bản.</p>
            <p v-else-if="state && !state.configured" class="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs leading-5 text-blue-800">Chưa cấu hình kho GitHub. Nhập địa chỉ kho bên dưới để bật kiểm tra và thông báo phiên bản mới.</p>
            <p v-if="notice || state?.message" class="mt-3 flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs leading-5 text-rose-700"><TriangleAlert :size="15" class="mt-0.5 shrink-0" />{{ notice || state.message }}</p>
        </section>

        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <div>
                <h3 class="text-sm font-bold text-slate-900">Cập nhật từ file</h3>
                <p class="mt-1 text-xs leading-5 text-slate-500">{{ state?.platform === 'windows' ? 'Chọn gói runtime Windows .zip.' : 'Chọn gói runtime Ubuntu .tar.gz hoặc .zip.' }} Web sẽ kiểm tra cấu trúc gói, giữ dữ liệu cửa hàng và tự cập nhật.</p>
            </div>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                <input ref="packageInput" type="file" :accept="state?.platform === 'windows' ? '.zip,application/zip' : '.zip,.tar.gz,.tgz,application/zip,application/gzip'" class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-2 py-2 text-xs file:mr-3 file:rounded-md file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold" :disabled="applying" @change="selectPackage" />
                <ActionButton :disabled="!packageFile || applying" @click="applyUploadedPackage"><Upload :size="15" />{{ applying ? 'Đang xử lý…' : 'Tải lên và cập nhật' }}</ActionButton>
            </div>
            <p v-if="packageFile" class="text-[11px] text-slate-500">{{ packageFile.name }} · {{ (packageFile.size / 1024 / 1024).toFixed(1) }} MB</p>
            <div v-if="job" class="rounded-lg border px-3 py-2.5" :class="job.state === 'failed' ? 'border-rose-200 bg-rose-50 text-rose-800' : job.state === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-blue-200 bg-blue-50 text-blue-800'">
                <div class="flex items-center justify-between gap-3 text-xs font-semibold"><span class="flex items-center gap-1.5"><Check v-if="job.state === 'success'" :size="15" /><TriangleAlert v-else-if="job.state === 'failed'" :size="15" />{{ job.message }}</span><span v-if="job.state !== 'success' && job.state !== 'failed'">{{ job.percent || 1 }}%</span></div>
                <div v-if="job.state !== 'success' && job.state !== 'failed'" class="mt-2 h-1.5 overflow-hidden rounded-full bg-white/80"><div class="h-full rounded-full bg-blue-600 transition-all" :style="{ width: `${job.percent || 1}%` }" /></div>
            </div>
            <p v-if="state?.platform === 'ubuntu'" class="text-[11px] leading-5 text-slate-500">Lần triển khai đầu cần có quyền sudo riêng cho helper cập nhật. Nếu helper chưa được cài, chạy `sudo bash scripts/install-web-updater.sh` từ Ubuntu Manager một lần.</p>
        </section>

        <div class="rounded-xl border border-slate-200 bg-white p-4">
            <button type="button" class="text-xs font-bold text-blue-700 underline decoration-blue-300 underline-offset-4 hover:text-blue-900" @click="showGithubConfig = !showGithubConfig">
                {{ showGithubConfig ? 'Ẩn cấu hình GitHub' : 'Cấu hình GitHub' }}
            </button>
            <p v-if="!showGithubConfig" class="mt-1 text-[11px] text-slate-500">{{ state?.configured ? `${state.repository} · nhánh ${state.branch}` : 'Chưa cấu hình nguồn phát hành.' }}</p>
            <div v-if="showGithubConfig" class="mt-3 space-y-3">
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Nguồn phát hành GitHub</h3>
                    <p class="mt-1 text-xs leading-5 text-slate-500">Kho public không cần token. Kho private dùng token chỉ có quyền đọc metadata và release; token được mã hóa khi lưu.</p>
                </div>
                <label class="block text-xs font-semibold text-slate-700">Địa chỉ repository
                    <input v-model="config.repository" type="text" maxlength="255" placeholder="https://github.com/owner/QLBH" class="mt-1 w-full rounded-xl border-slate-200 text-sm font-normal" />
                </label>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block text-xs font-semibold text-slate-700">Nhánh phát hành theo dõi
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
            </div>
        </div>
        <p class="text-[11px] leading-5 text-slate-500">Web kiểm tra và áp dụng gói runtime phù hợp với hệ điều hành. Trình quản lý Windows/Ubuntu vẫn có thể dùng làm phương án sửa chữa khi web không khởi động được.</p>
    </div>
</template>
