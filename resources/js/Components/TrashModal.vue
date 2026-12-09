<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { router } from '@inertiajs/vue3'
import { useConfirm } from '@/Composables/useConfirm'
import { closeModal } from '@/Stores/modal'
import { Trash2 } from 'lucide-vue-next' // Nhớ import Trash2 nếu bị thiếu icon nhé

const props = defineProps({
    endpoint: String,
    modalId: [Number, String], // Chấp nhận cả Number hoặc String cho an toàn
    id: [Number, String]
})

const emit = defineEmits(['close', 'updated'])

const items = ref([])
const loading = ref(false)
const total = ref(0)

const confirmBox = useConfirm()

const TITLES = { products: 'Sản phẩm', categories: 'Danh mục', brands: 'Thương hiệu' }
const title = computed(() => TITLES[props.endpoint] || props.endpoint)

// Chọn nhiều mục để khôi phục / xóa vĩnh viễn một lần.
const selected = ref([])
const busy = ref(false)
const allSelected = computed(() => items.value.length > 0 && selected.value.length === items.value.length)
const someSelected = computed(() => selected.value.length > 0 && !allSelected.value)

const isSelected = (id) => selected.value.includes(id)
const toggleOne = (id) => {
    selected.value = isSelected(id) ? selected.value.filter(x => x !== id) : [...selected.value, id]
}
const toggleAll = () => {
    selected.value = allSelected.value ? [] : items.value.map(i => i.id)
}


const loadTrash = async () => {
    loading.value = true
    try {
        const res = await fetch(`/${props.endpoint}/trash`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        const json = await res.json()
        items.value = json.data || json
        total.value = json.meta?.total || items.value.length
        // Bỏ chọn những mục không còn trong thùng rác.
        selected.value = selected.value.filter(id => items.value.some(i => i.id === id))
    } catch (e) {
        console.error(e)
        items.value = []
    }
    loading.value = false
}

onMounted(loadTrash)

const restore = (id) => {
    router.post(`/${props.endpoint}/${id}/restore`, {}, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => {
            loadTrash()
            emit('updated')
        }
    })
}

const forceDelete = (id) => {
    confirmBox.show({
        title: 'Xóa vĩnh viễn?',
        message: 'Không thể khôi phục. Nếu mục đã được dùng trong hóa đơn, phiếu nhập hoặc dữ liệu liên quan, hệ thống sẽ chặn và hướng dẫn nơi cần xử lý trước.',
        onConfirm: () => {
            router.delete(`/${props.endpoint}/${id}/force`, {
                onSuccess: () => {
                    loadTrash()
                    emit('updated')
                }
            })
        }
    })
}

const runBulk = (path, method = 'post') => {
    if (busy.value || !selected.value.length) return
    busy.value = true

    router[method](`/${props.endpoint}/${path}`, { ids: [...selected.value] }, {
        preserveScroll: true,
        preserveState: true,
        // Kết quả có thể là một phần (có mục bị chặn), nên luôn tải lại danh sách sau khi xong.
        onFinish: async () => {
            await loadTrash()
            emit('updated')
            busy.value = false
        },
    })
}

const bulkRestore = () => runBulk('bulk-restore')

const bulkForceDelete = () => {
    const count = selected.value.length
    if (!count) return

    confirmBox.show({
        title: `Xóa vĩnh viễn ${count} mục đã chọn?`,
        message: 'Không thể khôi phục. Mục nào đã được dùng trong hóa đơn, phiếu nhập hoặc dữ liệu liên quan sẽ bị hệ thống giữ lại và báo cho bạn biết.',
        onConfirm: () => runBulk('bulk-force-delete'),
    })
}

const handleEsc = (e) => {
    if (e.key === 'Escape') {
        emit('close')
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleEsc)
})

onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleEsc)
})
</script>

<template>
<div class="fixed inset-0 z-[9999] flex items-center justify-center">

    <div class="absolute inset-0 bg-black/40" @click="closeModal(props.modalId)"></div>

    <div class="absolute inset-0 flex items-center justify-center pointer-events-none">
        <div class="bg-white w-[900px] max-w-[calc(100vw-1rem)] h-[85dvh] sm:h-[80dvh] rounded-xl shadow-xl flex flex-col overflow-hidden pointer-events-auto" @click.stop>

            <div class="p-4 border-b flex justify-between items-center bg-gray-50">
                <h2 class="text-lg font-semibold flex items-center gap-2">
                    <Trash2 class="w-5 h-5 text-red-500" /> Thùng rác - {{ title }} ({{ items.length }})
                </h2>
                <button @click="closeModal(props.modalId)" class="text-gray-500 hover:text-red-500 text-xl">✕</button>
            </div>

            <div v-if="items.length" class="flex flex-wrap items-center gap-2 border-b bg-white px-3 py-2 sm:px-4">
                <label class="flex cursor-pointer items-center gap-2 text-sm font-medium text-gray-700">
                    <input
                        type="checkbox"
                        class="h-4 w-4 rounded border-gray-400"
                        :checked="allSelected"
                        :indeterminate.prop="someSelected"
                        @change="toggleAll"
                    >
                    Chọn tất cả
                </label>
                <span class="text-sm text-gray-500">Đã chọn {{ selected.length }}/{{ items.length }}</span>
                <div class="ml-auto flex gap-2">
                    <button
                        type="button"
                        :disabled="!selected.length || busy"
                        class="px-3 py-1.5 text-sm bg-green-500 text-white rounded hover:bg-green-600 disabled:opacity-50 disabled:cursor-not-allowed"
                        @click="bulkRestore"
                    >
                        Khôi phục đã chọn
                    </button>
                    <button
                        type="button"
                        :disabled="!selected.length || busy"
                        class="px-3 py-1.5 text-sm bg-red-500 text-white rounded hover:bg-red-600 disabled:opacity-50 disabled:cursor-not-allowed"
                        @click="bulkForceDelete"
                    >
                        Xóa vĩnh viễn đã chọn
                    </button>
                </div>
            </div>

            <div class="p-3 sm:p-4 flex-1 overflow-auto">
                <div v-if="loading" class="text-center py-10 text-gray-500">
                    Đang tải dữ liệu...
                </div>

                <div v-else-if="items.length === 0" class="text-center py-10 text-gray-400">
                    Không có dữ liệu trong thùng rác
                </div>

                <table v-else class="m-cards w-full min-w-[420px] border border-gray-200 rounded-lg overflow-hidden text-sm">
                    <thead>
                        <tr class="bg-gray-100 text-left">
                            <th class="p-2 border w-10 text-center">
                                <input
                                    type="checkbox"
                                    class="h-4 w-4 rounded border-gray-400"
                                    aria-label="Chọn tất cả"
                                    :checked="allSelected"
                                    :indeterminate.prop="someSelected"
                                    @change="toggleAll"
                                >
                            </th>
                            <th class="p-2 border">ID</th>
                            <th class="p-2 border">Tên</th>
                            <th class="p-2 border text-center">Hành động</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in items" :key="item.id" class="hover:bg-gray-50" :class="isSelected(item.id) ? 'bg-blue-50' : ''">
                            <td class="p-2 border text-center">
                                <input
                                    type="checkbox"
                                    class="h-4 w-4 rounded border-gray-400"
                                    :aria-label="`Chọn ${item.name || item.title || item.id}`"
                                    :checked="isSelected(item.id)"
                                    @change="toggleOne(item.id)"
                                >
                            </td>
                            <td class="p-2 border">{{ item.id }}</td>
                            <td class="p-2 border font-medium">
                                {{ item.name || item.title || '---' }}
                            </td>
                            <td class="p-2 border text-center">
                                <div class="flex justify-center gap-2">
                                    <button
                                        @click="restore(item.id)"
                                        class="px-2 py-1 text-sm bg-green-500 text-white rounded hover:bg-green-600"
                                    >
                                        Khôi phục
                                    </button>
                                    <button
                                        @click="forceDelete(item.id)"
                                        class="px-2 py-1 text-sm bg-red-500 text-white rounded hover:bg-red-600"
                                    >
                                        Xóa
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

        </div>
    </div>
</div>
</template>
