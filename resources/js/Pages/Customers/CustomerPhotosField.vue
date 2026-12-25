<script setup>
// Chọn ảnh đại diện + ảnh CCCD. Ảnh chỉ được gửi lên khi bấm Lưu ở form khách hàng.
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { Camera, Crop, Eye, EyeOff, Trash2, UserRound } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import AvatarCropper from '@/Components/AvatarCropper.vue'
import api from '@/Services/api'
import { imageUrl } from '@/utils/imageUrl'
import { readStableFile } from '@/utils/compressProductImage'

const props = defineProps({
    customerId: { type: [Number, String], default: null },
    // Object form của Inertia: component ghi thẳng file và cờ xóa vào đây.
    form: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
})

const MAX_EDGE = 1600
const saved = reactive({ avatar: null, avatar_source: null, cccd_front: null, cccd_back: null })
const previews = reactive({ avatar: null, avatar_source: null, cccd_front: null, cccd_back: null })
const cropSource = ref('')
const showCccd = ref(false)
const sides = [{ key: 'cccd_front', label: 'Mặt trước' }, { key: 'cccd_back', label: 'Mặt sau' }]

const shown = key => {
    if (previews[key]) return previews[key]
    const removed = props.form[key === 'avatar_source' ? 'remove_avatar' : `remove_${key}`]
    return !removed && saved[key] ? imageUrl(saved[key]) : null
}
const cccdCount = computed(() => sides.filter(side => shown(side.key)).length)
const errorText = computed(() => ['avatar', 'avatar_source', 'cccd_front', 'cccd_back'].map(key => props.errors[key]).find(Boolean))

const setFile = (key, file) => {
    if (previews[key]) URL.revokeObjectURL(previews[key])
    previews[key] = file ? URL.createObjectURL(file) : null
    props.form[key] = file
}

// Thu nhỏ và xoay đúng chiều trước khi gửi để không vượt giới hạn dung lượng của máy chủ.
const shrink = async original => {
    const { blobToCanvas } = await import('@/utils/faceRecognition')
    const canvas = await blobToCanvas(await readStableFile(original), MAX_EDGE)
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.88))
    if (!blob) throw new Error('empty')
    return new File([blob], 'photo.jpg', { type: 'image/jpeg' })
}

const pick = async event => {
    const file = event.target.files?.[0]
    const key = event.target.dataset.key
    const input = event.target
    if (!file) return
    try {
        const ready = await shrink(file)
        setFile(key, ready)
        if (key === 'avatar_source') {
            props.form.remove_avatar = false
            // Mặc định dùng cả ảnh; người dùng chỉnh khung ở bước tiếp theo.
            setFile('avatar', ready)
            cropSource.value = previews.avatar_source
        } else {
            props.form[`remove_${key}`] = false
        }
    } catch {
        toast.error('Không đọc được ảnh. Hãy dùng ảnh JPG, PNG hoặc WebP.')
    } finally {
        input.value = ''
    }
}

const adjust = () => { cropSource.value = shown('avatar_source') || shown('avatar') }
const useCrop = file => {
    props.form.remove_avatar = false
    setFile('avatar', file)
    cropSource.value = ''
}
const cropFromCccd = async () => {
    try {
        // Lấy ảnh mặt trước CCCD làm ảnh gốc của avatar.
        let file = props.form.cccd_front
        if (!file) {
            const { data } = await api.get(saved.cccd_front.replace(/^\//, ''), { responseType: 'blob' })
            file = new File([data], 'photo.jpg', { type: data.type || 'image/jpeg' })
        }
        setFile('avatar_source', file)
        cropSource.value = previews.avatar_source
    } catch {
        toast.error('Không tải được ảnh CCCD.')
    }
}

const remove = key => {
    setFile(key, null)
    props.form[`remove_${key}`] = true
    if (key === 'avatar') setFile('avatar_source', null)
}

onMounted(async () => {
    if (!props.customerId) return
    try {
        const { data } = await api.get(`/customers/${props.customerId}/photos`)
        Object.assign(saved, data)
    } catch { /* không có quyền xem thì chỉ ẩn ảnh cũ */ }
})
onBeforeUnmount(() => Object.values(previews).forEach(url => url && URL.revokeObjectURL(url)))
</script>

<template>
    <section class="rounded-2xl border border-slate-200 bg-slate-50 p-3">
        <div class="flex flex-wrap items-center gap-3">
            <span class="grid h-20 w-20 shrink-0 place-items-center overflow-hidden rounded-full bg-white text-slate-300 ring-1 ring-slate-200">
                <img v-if="shown('avatar')" :src="shown('avatar')" alt="Ảnh đại diện" class="h-full w-full object-cover" />
                <UserRound v-else class="h-9 w-9" />
            </span>
            <div class="min-w-0 flex-1">
                <div class="text-sm font-bold text-slate-900">Ảnh khách hàng</div>
                <div class="mt-2 flex flex-wrap gap-2">
                    <label class="relative inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-700">
                        <Camera class="h-4 w-4" />{{ shown('avatar') ? 'Đổi ảnh' : 'Chụp / chọn ảnh' }}
                        <input type="file" accept="image/*" data-key="avatar_source" class="absolute inset-0 cursor-pointer opacity-0" @change="pick" />
                    </label>
                    <button v-if="shown('avatar')" type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100" @click="adjust"><Crop class="h-4 w-4" />Chỉnh khuôn mặt</button>
                    <button v-if="shown('cccd_front')" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100" @click="cropFromCccd">Lấy mặt từ CCCD</button>
                    <button v-if="shown('avatar')" type="button" class="inline-flex items-center gap-1 rounded-lg border border-rose-200 bg-white px-3 py-2 text-xs font-semibold text-rose-600 hover:bg-rose-50" @click="remove('avatar')"><Trash2 class="h-4 w-4" />Xóa</button>
                </div>
            </div>
        </div>

        <div class="mt-3 border-t border-slate-200 pt-3">
            <button type="button" class="inline-flex items-center gap-1.5 text-xs font-bold text-slate-700 hover:text-blue-700" :aria-expanded="showCccd" @click="showCccd = !showCccd">
                <component :is="showCccd ? EyeOff : Eye" class="h-4 w-4" />
                {{ showCccd ? 'Ẩn ảnh CCCD' : 'Hiện ảnh CCCD' }}
                <span class="rounded-full bg-slate-200 px-1.5 text-[10px] text-slate-600">{{ cccdCount }}/2</span>
            </button>
            <div v-if="showCccd" class="mt-2 grid gap-2 sm:grid-cols-2">
                <div v-for="side in sides" :key="side.key">
                    <label class="relative flex aspect-[1.586] cursor-pointer items-center justify-center overflow-hidden rounded-xl border border-dashed border-slate-300 bg-white text-xs font-semibold text-slate-500 hover:border-blue-400">
                        <img v-if="shown(side.key)" :src="shown(side.key)" :alt="`CCCD ${side.label}`" class="h-full w-full object-contain" />
                        <span v-else class="flex flex-col items-center gap-1"><Camera class="h-5 w-5" />{{ side.label }}</span>
                        <input type="file" accept="image/*" :data-key="side.key" class="absolute inset-0 cursor-pointer opacity-0" @change="pick" />
                    </label>
                    <button v-if="shown(side.key)" type="button" class="mt-1 text-xs font-semibold text-rose-600 hover:underline" @click="remove(side.key)">Xóa {{ side.label.toLowerCase() }}</button>
                </div>
            </div>
        </div>
        <p v-if="errorText" class="mt-2 text-xs text-red-500">{{ errorText }}</p>

        <AvatarCropper v-if="cropSource" :src="cropSource" @close="cropSource = ''" @done="useCrop" />
    </section>
</template>
