import { onUnmounted, ref, watch } from 'vue'
import axios from 'axios'
import { toast } from 'vue-sonner'

// Lượt lưu đang chạy của từng phiếu: đóng rồi mở lại ngay vẫn đọc được bản mới nhất.
const pendingSaves = new Map()

/** Giữ linh kiện/quà tặng đã chọn của phiếu chưa hoàn tất, tự lưu khi thay đổi. */
export function useRepairDraftParts(repair) {
    const selectedParts = ref([])
    const selectedGifts = ref([])
    const repairId = repair.id
    const enabled = ['pending', 'repairing'].includes(repair.status)
    let loaded = false
    let timer = null
    let lastSaved = ''

    const snapshot = () => JSON.stringify({ parts: selectedParts.value, gifts: selectedGifts.value })

    const save = () => {
        clearTimeout(timer)
        timer = null
        const body = snapshot()
        if (!loaded || body === lastSaved) return
        lastSaved = body
        const request = (pendingSaves.get(repairId) || Promise.resolve())
            .then(() => axios.put(route('repairs.draft-parts.save', repairId), JSON.parse(body)))
            .catch(() => {
                lastSaved = ''
                toast.error('Chưa lưu được linh kiện đã chọn. Vui lòng kiểm tra kết nối.')
            })
        pendingSaves.set(repairId, request)
    }

    const load = async () => {
        try {
            await pendingSaves.get(repairId)
            const { data } = await axios.get(route('repairs.draft-parts', repairId))
            // Người dùng có thể đã chọn thêm trong lúc đang tải.
            const addedParts = selectedParts.value
            const addedGifts = selectedGifts.value
            selectedParts.value = data.parts || []
            selectedGifts.value = data.gifts || []
            lastSaved = snapshot()
            loaded = true
            if (addedParts.length) selectedParts.value = [...selectedParts.value, ...addedParts]
            if (addedGifts.length) selectedGifts.value = [...selectedGifts.value, ...addedGifts]
        } catch {
            toast.error('Không tải được linh kiện đã chọn của phiếu.')
        }
    }

    if (enabled) {
        load()
        watch([selectedParts, selectedGifts], () => {
            clearTimeout(timer)
            timer = setTimeout(save, 400)
        }, { deep: true })
        onUnmounted(() => { if (timer) save() })
    }

    return { selectedParts, selectedGifts }
}
