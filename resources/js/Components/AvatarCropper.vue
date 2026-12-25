<script setup>
// Chỉnh khung ảnh đại diện: kéo để di chuyển, thanh trượt / lăn chuột để phóng to, hoặc tự dò khuôn mặt.
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { ScanFace } from 'lucide-vue-next'
import BaseModal from '@/Components/UI/BaseModal.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'

const props = defineProps({ src: { type: String, required: true } })
const emit = defineEmits(['close', 'done'])

const VIEW = 280
const OUTPUT = 512
const canvas = ref(null)
const zoom = ref(1)
const ready = ref(false)
const detecting = ref(false)
const message = ref('')
const image = new Image()
// Tâm khung cắt, tính theo điểm ảnh của ảnh gốc.
let center = { x: 0, y: 0 }
let drag = null
let alive = true

const baseScale = () => VIEW / Math.min(image.naturalWidth, image.naturalHeight)
const side = () => VIEW / (baseScale() * zoom.value)

const clamp = () => {
    const half = side() / 2
    center.x = Math.min(image.naturalWidth - half, Math.max(half, center.x))
    center.y = Math.min(image.naturalHeight - half, Math.max(half, center.y))
}

const paint = (target, size) => {
    const context = target.getContext('2d')
    context.fillStyle = '#fff'
    context.fillRect(0, 0, size, size)
    context.imageSmoothingQuality = 'high'
    context.drawImage(image, center.x - side() / 2, center.y - side() / 2, side(), side(), 0, 0, size, size)
}

const draw = () => {
    if (!ready.value) return
    clamp()
    paint(canvas.value, VIEW)
}

const setZoom = value => {
    zoom.value = Math.min(6, Math.max(1, Number(value) || 1))
    draw()
}

const start = event => {
    drag = { x: event.clientX, y: event.clientY }
    event.target.setPointerCapture?.(event.pointerId)
}
const move = event => {
    if (!drag) return
    const ratio = side() / canvas.value.getBoundingClientRect().width
    center.x -= (event.clientX - drag.x) * ratio
    center.y -= (event.clientY - drag.y) * ratio
    drag = { x: event.clientX, y: event.clientY }
    draw()
}
const stop = () => { drag = null }

const findFace = async ({ silent = false } = {}) => {
    detecting.value = true
    message.value = ''
    try {
        const { detectFaces } = await import('@/utils/faceRecognition')
        const source = document.createElement('canvas')
        source.width = image.naturalWidth
        source.height = image.naturalHeight
        source.getContext('2d').drawImage(image, 0, 0)
        const { faces } = await detectFaces(source)
        if (!alive) return
        if (!faces.length) {
            if (!silent) message.value = 'Không dò được khuôn mặt. Hãy kéo và phóng to thủ công.'
            return
        }
        // Khuôn mặt lớn nhất, chừa thêm khoảng trống quanh đầu.
        const { box } = faces[0]
        const wanted = Math.max(box.width, box.height) * 1.8
        zoom.value = Math.min(6, Math.max(1, VIEW / (baseScale() * wanted)))
        center = { x: box.x + box.width / 2, y: box.y + box.height / 2 }
        draw()
    } catch {
        if (!silent && alive) message.value = 'Chưa dùng được bộ dò khuôn mặt. Hãy chỉnh khung thủ công.'
    } finally {
        detecting.value = false
    }
}

const confirm = () => {
    const output = document.createElement('canvas')
    output.width = OUTPUT
    output.height = OUTPUT
    paint(output, OUTPUT)
    output.toBlob(blob => {
        if (!blob) {
            message.value = 'Không tạo được ảnh. Hãy thử ảnh khác.'
            return
        }
        emit('done', new File([blob], 'avatar.jpg', { type: 'image/jpeg' }))
    }, 'image/jpeg', 0.9)
}

onMounted(() => {
    image.onload = () => {
        center = { x: image.naturalWidth / 2, y: image.naturalHeight / 2 }
        ready.value = true
        draw()
        findFace({ silent: true })
    }
    image.onerror = () => { message.value = 'Không đọc được ảnh.' }
    image.src = props.src
})
onBeforeUnmount(() => { alive = false })
</script>

<template>
    <BaseModal title="Chỉnh ảnh đại diện" size="sm" layer-class="z-[1700]" @close="emit('close')">
        <div class="flex flex-col items-center gap-3">
            <div class="relative overflow-hidden rounded-xl bg-slate-100" :style="{ width: `${VIEW}px`, maxWidth: '100%' }">
                <canvas
                    ref="canvas" :width="VIEW" :height="VIEW" class="block w-full cursor-move touch-none select-none"
                    @pointerdown="start" @pointermove="move" @pointerup="stop" @pointercancel="stop"
                    @wheel.prevent="setZoom(zoom * ($event.deltaY < 0 ? 1.08 : 0.92))"
                />
                <div class="pointer-events-none absolute inset-0 rounded-full shadow-[0_0_0_999px_rgba(15,23,42,0.45)] ring-2 ring-white" />
            </div>
            <label class="flex w-full items-center gap-2 text-xs text-slate-500">
                Phóng to
                <input type="range" min="1" max="6" step="0.01" class="flex-1" :value="zoom" @input="setZoom($event.target.value)" />
            </label>
            <button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-blue-50 px-3 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-100 disabled:opacity-50" :disabled="!ready || detecting" @click="findFace()">
                <ScanFace class="h-4 w-4" />{{ detecting ? 'Đang dò khuôn mặt…' : 'Tự lấy khuôn mặt' }}
            </button>
            <p v-if="message" class="text-center text-xs text-amber-700">{{ message }}</p>
        </div>
        <template #footer>
            <div class="flex justify-end gap-2">
                <ActionButton variant="secondary" @click="emit('close')">Hủy</ActionButton>
                <ActionButton :disabled="!ready" @click="confirm">Dùng ảnh này</ActionButton>
            </div>
        </template>
    </BaseModal>
</template>
