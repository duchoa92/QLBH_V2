<script setup>
// Hộp thoại xóa vĩnh viễn dành cho Super Admin.
// Kiểm tra ràng buộc trước; nếu còn chứng từ liên quan thì liệt kê CỤ THỂ kèm link và nút "Xóa mục này"
// để xóa từng bước theo thứ tự, rồi tự quay lại bản ghi ở bước trước.
import { computed, onMounted, ref } from 'vue'
import axios from 'axios'
import { toast } from 'vue-sonner'
import { AlertTriangle, ArrowRight, ExternalLink, Loader2, Trash2, X } from 'lucide-vue-next'

const props = defineProps({
    type: { type: String, required: true },
    id: { type: Number, required: true },
})
const emit = defineEmits(['close', 'deleted'])

// Ngăn xếp bản ghi đang xử lý: [bản ghi gốc, mục ràng buộc 1, mục ràng buộc con...]
const stack = ref([{ type: props.type, id: props.id }])
const info = ref(null)
const loading = ref(false)
const deleting = ref(false)
const error = ref('')
const understood = ref(false)

const current = computed(() => stack.value[stack.value.length - 1])
const isRoot = computed(() => stack.value.length === 1)
const hasBlockers = computed(() => (info.value?.blockers?.length || 0) > 0)

const messageOf = (e) => e?.response?.data?.message || (e?.response?.status ? `Lỗi ${e.response.status}` : 'Không kết nối được máy chủ')

const load = async () => {
    loading.value = true
    error.value = ''
    understood.value = false
    info.value = null
    try {
        const { data } = await axios.get('/data-center/inspect', { params: current.value })
        info.value = data
    } catch (e) {
        error.value = messageOf(e)
    } finally {
        loading.value = false
    }
}

// Mở một mục ràng buộc để xóa trước.
const drillInto = (item) => {
    stack.value.push({ type: item.type, id: item.id })
    load()
}

const goBack = () => {
    if (stack.value.length > 1) {
        stack.value.pop()
        load()
    }
}

const confirmDelete = async () => {
    deleting.value = true
    error.value = ''
    try {
        const { data } = await axios.delete('/data-center/purge', { data: current.value })
        toast.success(data.message)
        if (isRoot.value) {
            emit('deleted')
            emit('close')
            return
        }
        stack.value.pop()
        await load()
    } catch (e) {
        if (e?.response?.status === 409) {
            // Còn chứng từ khác phát sinh: nạp lại danh sách ràng buộc.
            error.value = e.response.data?.message || ''
            await load()
        } else {
            error.value = messageOf(e)
        }
    } finally {
        deleting.value = false
    }
}

onMounted(load)
</script>

<template>
    <div class="fixed inset-0 z-[80] flex items-center justify-center bg-slate-900/50 p-3" @click.self="emit('close')">
        <div class="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl">
            <header class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                <h2 class="flex items-center gap-2 text-sm font-extrabold text-slate-800">
                    <Trash2 :size="16" class="text-rose-600" /> Xóa vĩnh viễn dữ liệu
                </h2>
                <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100" @click="emit('close')"><X :size="16" /></button>
            </header>

            <div class="min-h-0 flex-1 space-y-3 overflow-y-auto px-4 py-3">
                <div v-if="loading" class="flex items-center justify-center gap-2 py-10 text-sm text-slate-500">
                    <Loader2 :size="16" class="animate-spin" /> Đang kiểm tra ràng buộc...
                </div>

                <template v-else-if="info">
                    <div v-if="!isRoot" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        Bước {{ stack.length - 1 }} trong chuỗi xóa trước. Xóa xong hệ thống tự quay lại bản ghi ở bước trước để kiểm tra tiếp.
                    </div>

                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-400">Bản ghi sẽ xóa</p>
                        <p class="mt-0.5 text-base font-bold text-slate-900">{{ info.record.title }}</p>
                        <p class="text-xs text-slate-500">{{ info.record.subtitle }}</p>
                        <a :href="info.record.url" target="_blank" class="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-blue-600 hover:underline">
                            Mở trang chứa bản ghi <ExternalLink :size="12" />
                        </a>
                    </div>

                    <!-- CÒN RÀNG BUỘC -->
                    <template v-if="hasBlockers">
                        <div class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                            <AlertTriangle :size="14" class="mt-0.5 shrink-0" />
                            <span>Chưa thể xóa ngay vì còn chứng từ đang liên quan. Hãy xóa các mục dưới đây trước (bấm “Xóa mục này”), sau đó bản ghi gốc mới xóa được.</span>
                        </div>

                        <section v-for="group in info.blockers" :key="group.type + group.reason" class="rounded-xl border border-slate-200">
                            <h3 class="border-b border-slate-100 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-700">
                                {{ group.count }} {{ group.label.toLowerCase() }} {{ group.reason }}
                                <span v-if="group.count > group.items.length" class="font-normal text-slate-400">(hiện {{ group.items.length }} mục đầu)</span>
                            </h3>
                            <ul class="divide-y divide-slate-100">
                                <li v-for="item in group.items" :key="item.type + item.id" class="flex items-center gap-2 px-3 py-2">
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-bold text-slate-800">{{ item.title }}</p>
                                        <p class="truncate text-xs text-slate-500">{{ item.subtitle }}</p>
                                    </div>
                                    <a :href="item.url" target="_blank" class="inline-flex shrink-0 items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-xs font-semibold text-blue-600 hover:bg-blue-50">
                                        Xem <ExternalLink :size="11" />
                                    </a>
                                    <button type="button" class="inline-flex shrink-0 items-center gap-1 rounded-lg bg-rose-600 px-2.5 py-1 text-xs font-bold text-white hover:bg-rose-700" @click="drillInto(item)">
                                        Xóa mục này <ArrowRight :size="12" />
                                    </button>
                                </li>
                            </ul>
                        </section>
                    </template>

                    <!-- SẴN SÀNG XÓA -->
                    <template v-else>
                        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3">
                            <p class="text-xs font-extrabold uppercase tracking-wider text-rose-600">Khi xóa</p>
                            <ul class="mt-1 list-disc space-y-1 pl-4 text-xs text-rose-900">
                                <li v-for="line in info.effects" :key="line">{{ line }}</li>
                            </ul>
                            <p class="mt-2 text-xs font-bold text-rose-700">Thao tác này không thể hoàn tác (hãy sao lưu trước nếu cần).</p>
                        </div>
                        <label class="flex cursor-pointer items-center gap-2 text-xs font-semibold text-slate-700">
                            <input v-model="understood" type="checkbox" class="rounded border-slate-300"> Tôi hiểu và muốn xóa vĩnh viễn bản ghi này
                        </label>
                    </template>
                </template>

                <p v-if="error" class="rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{{ error }}</p>
            </div>

            <footer class="flex items-center justify-between gap-2 border-t border-slate-200 px-4 py-3">
                <button v-if="!isRoot" type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50" @click="goBack">← Quay lại bước trước</button>
                <span v-else />
                <div class="flex gap-2">
                    <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50" @click="emit('close')">Đóng</button>
                    <button
                        v-if="info && !hasBlockers"
                        type="button"
                        :disabled="!understood || deleting"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-rose-600 px-3 py-2 text-xs font-bold text-white hover:bg-rose-700 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="confirmDelete"
                    >
                        <Loader2 v-if="deleting" :size="13" class="animate-spin" /><Trash2 v-else :size="13" /> Xóa vĩnh viễn
                    </button>
                </div>
            </footer>
        </div>
    </div>
</template>
