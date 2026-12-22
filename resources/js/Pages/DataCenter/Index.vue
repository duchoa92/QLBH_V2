<script setup>
import { onMounted, reactive, ref, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import { toast } from 'vue-sonner'
import { Loader2, Search, Trash2 } from 'lucide-vue-next'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import PurgeDialog from '@/Components/SuperAdmin/PurgeDialog.vue'
import HighlightText from '@/Components/UI/HighlightText.vue'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    types: { type: Array, default: () => [] },
    options: { type: Object, default: () => ({}) },
    reportSections: { type: Object, default: () => ({}) },
})

/* ---------- Tìm và xóa dữ liệu ---------- */
const searchableTypes = props.types.filter(item => item.search)
const type = ref(searchableTypes[0]?.key || 'sale')
const term = ref('')
const items = ref([])
const loading = ref(false)
const target = ref(null) // { type, id } đang mở hộp thoại xóa

const load = async () => {
    loading.value = true
    try {
        const { data } = await axios.get('/data-center/search', { params: { type: type.value, q: term.value.trim() } })
        items.value = data.items
    } catch (e) {
        toast.error(e?.response?.data?.message || 'Không tải được danh sách')
    } finally {
        loading.value = false
    }
}

let timer = null
watch(term, () => { clearTimeout(timer); timer = setTimeout(load, 350) })
watch(type, () => { items.value = []; load() })
onMounted(load)

/* ---------- Công tắc hệ thống ---------- */
const settings = reactive({
    allow_adjust_import_time: !!props.options.allow_adjust_import_time,
    allow_adjust_sale_time: !!props.options.allow_adjust_sale_time,
    report_hidden_sections: [...(props.options.report_hidden_sections || [])],
})
const saving = ref(false)

const toggleSection = (key) => {
    const list = settings.report_hidden_sections
    const index = list.indexOf(key)
    index > -1 ? list.splice(index, 1) : list.push(key)
}

const saveSettings = async () => {
    saving.value = true
    try {
        const { data } = await axios.post('/data-center/settings', settings)
        toast.success(data.message)
    } catch (e) {
        toast.error(e?.response?.data?.message || 'Không lưu được thiết lập')
    } finally {
        saving.value = false
    }
}
</script>

<template>
    <Head title="Trung tâm dữ liệu" />

    <div class="space-y-4">
        <!-- CÔNG TẮC -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <h2 class="text-sm font-extrabold text-slate-800">Thiết lập dành cho Super Admin</h2>
            <p class="mt-0.5 text-xs text-slate-500">Super Admin luôn được điều chỉnh thời gian và xem mọi báo cáo; công tắc dưới đây áp dụng cho các vai trò còn lại.</p>

            <div class="mt-3 grid gap-3 md:grid-cols-2">
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3">
                    <input v-model="settings.allow_adjust_import_time" type="checkbox" class="mt-0.5 rounded border-slate-300">
                    <span>
                        <span class="block text-sm font-bold text-slate-800">Cho phép điều chỉnh thời gian nhập hàng</span>
                        <span class="block text-xs text-slate-500">Tắt: ngày nhập do hệ thống tự ghi (giờ máy chủ), người dùng không đổi được.</span>
                    </span>
                </label>
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3">
                    <input v-model="settings.allow_adjust_sale_time" type="checkbox" class="mt-0.5 rounded border-slate-300">
                    <span>
                        <span class="block text-sm font-bold text-slate-800">Cho phép điều chỉnh thời gian bán hàng</span>
                        <span class="block text-xs text-slate-500">Bật: màn Sửa hóa đơn có ô “Ngày giờ bán” (không cho chọn thời điểm tương lai).</span>
                    </span>
                </label>
            </div>

            <div class="mt-3 rounded-xl border border-slate-200 p-3">
                <p class="text-sm font-bold text-slate-800">Mục báo cáo hiển thị với vai trò khác</p>
                <p class="text-xs text-slate-500">Bỏ chọn để ẩn mục khỏi trang Báo cáo (kể cả truy cập trực tiếp).</p>
                <div class="mt-2 flex flex-wrap gap-3">
                    <label v-for="(label, key) in reportSections" :key="key" class="flex cursor-pointer items-center gap-1.5 text-xs font-semibold text-slate-700">
                        <input type="checkbox" class="rounded border-slate-300" :checked="!settings.report_hidden_sections.includes(key)" @change="toggleSection(key)"> {{ label }}
                    </label>
                </div>
            </div>

            <div class="mt-3 flex justify-end">
                <button type="button" :disabled="saving" class="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-4 py-2 text-xs font-bold text-white hover:bg-blue-700 disabled:opacity-60" @click="saveSettings">
                    <Loader2 v-if="saving" :size="13" class="animate-spin" /> Lưu thiết lập
                </button>
            </div>
        </section>

        <!-- XÓA DỮ LIỆU -->
        <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <h2 class="text-sm font-extrabold text-slate-800">Xóa dữ liệu</h2>
            <p class="mt-0.5 text-xs text-slate-500">Chọn loại dữ liệu, tìm bản ghi rồi bấm Xóa. Nếu bản ghi còn bị chứng từ khác tham chiếu, hệ thống chỉ rõ cần xóa mục nào trước (kèm link) và cho xóa từng bước.</p>

            <div class="mt-3 flex flex-wrap gap-1.5">
                <button
                    v-for="item in searchableTypes" :key="item.key" type="button"
                    class="rounded-lg px-3 py-1.5 text-xs font-bold transition"
                    :class="type === item.key ? 'bg-blue-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                    @click="type = item.key"
                >{{ item.label }}</button>
            </div>

            <div class="relative mt-3">
                <Search :size="14" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                <input v-model="term" type="search" placeholder="Nhập mã, tên, số điện thoại, IMEI..." class="w-full rounded-lg border border-slate-200 py-2 pl-9 pr-3 text-sm outline-none focus:border-blue-400 focus:ring-2 focus:ring-blue-100">
            </div>

            <div v-if="loading" class="flex items-center justify-center gap-2 py-8 text-sm text-slate-500"><Loader2 :size="15" class="animate-spin" /> Đang tải...</div>
            <p v-else-if="!items.length" class="py-8 text-center text-sm text-slate-400">Không có bản ghi phù hợp.</p>
            <ul v-else class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200">
                <li v-for="item in items" :key="item.id" class="flex items-center gap-2 px-3 py-2.5">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-bold text-slate-800"><HighlightText :text="item.title" :keyword="term" /></p>
                        <p class="truncate text-xs text-slate-500"><HighlightText :text="item.subtitle" :keyword="term" /></p>
                    </div>
                    <a :href="item.url" target="_blank" class="shrink-0 rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-semibold text-blue-600 hover:bg-blue-50">Xem</a>
                    <button type="button" class="inline-flex shrink-0 items-center gap-1 rounded-lg bg-rose-600 px-2.5 py-1.5 text-xs font-bold text-white hover:bg-rose-700" @click="target = { type, id: item.id }">
                        <Trash2 :size="12" /> Xóa
                    </button>
                </li>
            </ul>
        </section>
    </div>

    <PurgeDialog v-if="target" :type="target.type" :id="target.id" @close="target = null" @deleted="load" />
</template>
