<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { ref, watch, onMounted, nextTick } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import BrandForm from './Form.vue'
import { Plus, SquarePen, Trash2 } from 'lucide-vue-next'
import TrashModal from '@/Components/TrashModal.vue'
import { useConfirm } from '@/Composables/useConfirm'
import { openModal, registerUrlModal } from '@/Stores/modal'
import BaseTable from '@/Components/UI/BaseTable.vue'
import Tooltip from '@/Components/UI/Tooltip.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import DataPanel from '@/Components/UI/DataPanel.vue'
import ListToolbar from '@/Components/UI/ListToolbar.vue'
import ListFilterSelect from '@/Components/UI/ListFilterSelect.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'
import HighlightText from '@/Components/UI/HighlightText.vue'
import { useLiveList } from '@/Composables/useLiveList'
import { useReferenceData } from '@/Stores/referenceData'
import CatalogTabs from '@/Components/CatalogTabs.vue'
import RecordDetailModal from '@/Components/RecordDetailModal.vue'



defineOptions({ layout: AdminLayout })

const props = defineProps({
    brands: Object,
    filters: Object,
    categories: Array
})
const page = usePage()

const { categories } = useReferenceData({
    categories: props.categories,
})

const columns = [
    { key: 'id', label: 'ID', sortable: true, width: '60px' },

    { key: 'name', label: 'Tên', sortable: true },

    // Thương hiệu dùng chung: một thương hiệu có thể thuộc nhiều danh mục (không sắp xếp theo cột này).
    {
        key: 'categories',
        label: 'Danh mục',
        width: '280px'
    },

    { 
        key: 'is_active', 
        label: 'Trạng thái', 
        sortable: true,
        width: '120px',
        class: 'text-center'
    }
]



const confirmBox = useConfirm()

/* FILTER */
const search = ref(props.filters?.search || '')
const category_id = ref(props.filters?.category_id ?? '') // Đồng bộ với value trống '' của option Tất cả

// Tìm kiếm/lọc/sắp xếp bằng AJAX, không tải lại trang; kết quả được bôi vàng.
const list = useLiveList({
    props,
    dataKey: 'brands',
    channels: ['brands', 'categories', 'products'],
    params: () => ({ search: search.value.trim(), category_id: category_id.value }),
})
const { data: brandsData, filters: filtersData, loading } = list
watch(search, () => list.schedule())
watch(category_id, () => list.request())

/* RELOAD */
const loadData = () => {
    router.reload({ only: ['brands'] })
    loadTrashCount()
}

/* DELETE */
const destroy = (id) => {
    confirmBox.show({
        title: 'Xác nhận',
        message: 'Chuyển thương hiệu vào thùng rác?',
        confirmText: 'Xóa',
        cancelText: 'Hủy',
        onConfirm: () => {
            router.delete(`/brands/${id}`, {
                preserveScroll: true,
                onSuccess: loadData
            })
        }
    })
}

const openCreate = () => {
    openModal(BrandForm, {
        props: {
            categories: categories.value,
            title: 'Thêm thương hiệu',
            size: 'sm',
        },
        onUpdated: loadData
    })
}

const openEdit = (item) => {
    openModal(BrandForm, {
        props: {
            brand: item,
            categories: categories.value,
            title: 'Sửa thương hiệu',
            size: 'sm',
        },
        onUpdated: loadData
    })
}

const openEditFromGlobalSearch = () => {
    const url = new URL(window.location.href)
    const brandId = Number(url.searchParams.get('open_brand'))
    if (!brandId) return
    url.searchParams.delete('open_brand')
    router.replace({ url: `${url.pathname}${url.search}${url.hash}`, preserveState: true, preserveScroll: true, onSuccess: () => openModal(RecordDetailModal, { props: { type: 'brand', recordId: brandId }, deepLink: { type: 'brand', id: brandId } }) })
}

registerUrlModal('brand', RecordDetailModal, id => ({ type: 'brand', recordId: id }))

watch(() => page.url, () => nextTick(openEditFromGlobalSearch), { immediate: true })

/* TRASH COUNT */
const trashCount = ref(0)

const loadTrashCount = async () => {
    try {
        const res = await fetch('/brands/trash', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })

        const data = await res.json()
        trashCount.value = data.meta?.total || 0
    } catch {
        trashCount.value = 0
    }
}

onMounted(loadTrashCount)

const openTrash = () => {
    openModal(TrashModal, {
        props: { endpoint: 'brands' },
        onUpdated: loadData
    })
}

/* STATUS */
const loadingStatus = ref(null)
const toggleStatus = (id) => {
    if (loadingStatus.value) return
    loadingStatus.value = id

    // update UI trước
    const item = brandsData.value?.data?.find(i => i.id === id)
    if (item) item.is_active = !item.is_active

    router.patch(`/brands/${id}/toggle-status`, {}, {
        preserveScroll: true,
        // hoàn tác nếu server báo lỗi
        onError: () => { if (item) item.is_active = !item.is_active },
        onFinish: () => {
            loadingStatus.value = null
        }
    })
}

// Sort

const sort = ({ field, order }) => list.request({ sort_by: field, sort_order: order })


</script>

<template>
<div class="space-y-3">
    <PageHeader
        title="Danh mục & Thương hiệu"
    />

    <CatalogTabs />

    <DataPanel detached>
        <template #header>
            <ListToolbar v-model="search" :loading="loading" placeholder="Tìm thương hiệu...">
                <template #filters><ListFilterSelect
                    v-model="category_id"
                    name="category_id"
                    label="Danh mục"
                    :show-placeholder="false"
                    :options="[
                        { value: '', label: 'Tất cả' },
                        ...categories.map(c => ({ value: c.id, label: c.name }))
                    ]"
                /></template>
                <template #actions>
                    <ActionButton @click="openCreate"><Plus :size="16" />Thêm</ActionButton>
                    <ActionButton variant="danger" @click="openTrash"><Trash2 :size="16" />Thùng rác ({{ trashCount }})</ActionButton>
                </template>
            </ListToolbar>
        </template>

        <BaseTable
            :data="brandsData"
            :columns="columns"
            :filters="filtersData"
            row-clickable
            @sort="sort"
            @row-click="openEdit($event)"
        >
            <template #row="{ row }">

                <td class="px-3.5 py-2.5 text-center">{{ row.id }}</td>

                <td class="px-3.5 py-2.5 font-medium">
                    <HighlightText :text="row.name" :keyword="search" />
                </td>

                <td class="px-3.5 py-2.5">
                    <div v-if="row.categories?.length" class="flex flex-wrap gap-1">
                        <span
                            v-for="c in row.categories"
                            :key="c.id"
                            class="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-700"
                        >{{ c.name }}</span>
                    </div>
                    <span v-else class="text-slate-400">---</span>
                </td>

                <td class="px-3.5 py-2.5 text-center">
                    <button
                        @click.stop="toggleStatus(row.id)"
                        :disabled="loadingStatus === row.id"
                        role="switch"
                        :aria-checked="!!row.is_active"
                        aria-label="Bật/tắt trạng thái"
                        class="relative inline-flex h-6 w-11 items-center rounded-full transition"
                        :class="row.is_active ? 'bg-green-500' : 'bg-gray-300'"
                    >
                        <span
                            class="inline-block h-4 w-4 transform rounded-full bg-white transition"
                            :class="row.is_active ? 'translate-x-6' : 'translate-x-1'"
                        />
                    </button>
                </td>

                <td class="px-3.5 py-2.5 text-center" @click.stop>
                    <div class="app-row-actions">
                        <Tooltip text="Sửa">
                            <button type="button" @click="openEdit(row)" class="app-row-action app-row-action--edit">
                                <SquarePen class="h-4 w-4" />
                            </button>
                        </Tooltip>

                        <Tooltip text="Chuyển vào thùng rác" position="top">
                            <button type="button" @click="destroy(row.id)" class="app-row-action app-row-action--danger">
                                <Trash2 class="h-4 w-4" />
                            </button>
                        </Tooltip>
                    </div>
                </td>

            </template>

            <template #mobile-body="{ row }">
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">Danh mục liên kết</div>
                    <div v-if="row.categories?.length" class="mt-1.5 flex flex-wrap gap-1.5">
                        <span v-for="category in row.categories" :key="category.id" class="rounded-full bg-blue-50 px-2.5 py-1 text-[11px] font-semibold text-blue-700">{{ category.name }}</span>
                    </div>
                    <div v-else class="mt-1 text-xs text-slate-400">Chưa liên kết danh mục</div>
                </div>
            </template>

            <template #mobile-title="{ row }">
                <div class="flex min-w-0 items-center justify-between gap-3">
                    <span class="min-w-0 break-words text-sm font-bold text-slate-900"><HighlightText :text="row.name" :keyword="search" /></span>
                    <div class="flex shrink-0 items-center gap-1" @click.stop>
                        <button
                            type="button"
                            @click="toggleStatus(row.id)"
                            :disabled="loadingStatus === row.id"
                            role="switch"
                            :aria-checked="!!row.is_active"
                            :aria-label="row.is_active ? 'Ngừng thương hiệu' : 'Kích hoạt thương hiệu'"
                            class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition"
                            :class="row.is_active ? 'bg-green-500' : 'bg-gray-300'"
                        >
                            <span class="inline-block h-4 w-4 transform rounded-full bg-white transition" :class="row.is_active ? 'translate-x-6' : 'translate-x-1'" />
                        </button>
                        <button type="button" @click="openEdit(row)" class="app-row-action app-row-action--edit" title="Sửa" aria-label="Sửa"><SquarePen class="h-5 w-5" /></button>
                        <button type="button" @click="destroy(row.id)" class="app-row-action app-row-action--danger" title="Chuyển vào thùng rác" aria-label="Chuyển vào thùng rác"><Trash2 class="h-5 w-5" /></button>
                    </div>
                </div>
            </template>
        </BaseTable>
    </DataPanel>
</div>

</template>
