import { computed, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { useDoorQueue } from './useDoorQueue'
import { useFaceCheckIn } from './useFaceCheckIn'
import { useCameraIntelligenceWebrtc } from './useCameraIntelligenceWebrtc'

/**
 * Nguồn nhận diện khách cho POS.
 *  - Chưa cấu hình camera nào trong Cài đặt: dùng camera máy khi nhân viên bấm bật (như trước đây).
 *  - Đã cấu hình camera (giám sát / cửa hàng...): nhân viên bấm icon camera để CHỌN nguồn nhận diện:
 *    một camera của cửa hàng hoặc camera của chính thiết bị này (điện thoại / máy tính). Lựa chọn nhớ theo từng thiết bị.
 *    Chưa chọn thì dùng camera cửa hàng đầu tiên. Camera cửa hàng chưa hoạt động thì CHỈ báo lỗi,
 *    KHÔNG tự bật camera điện thoại thay thế — camera máy chỉ chạy khi nhân viên chủ động chọn.
 *
 * Trả về cùng dạng với useFaceCheckIn / useDoorQueue, thêm `usingLocal` (đang dùng camera máy) để giao diện biết có hiện khung xem trước.
 */
const SOURCE_KEY = 'pos.faceSource' // bản cũ: một nguồn duy nhất ('local' | id camera)
const SOURCES_KEY = 'pos.faceSources' // bản mới: { local: bool, ids: [id camera đã tích chọn] }
const DEFAULT_CAMERA_ID = 'door-1'
const MANUAL_HOLD_MS = 10000 // sau khi nhân viên tự chuyển camera, tạm không tự nhảy camera trong ít giây
const readSelection = () => {
    try {
        const raw = localStorage.getItem(SOURCES_KEY)
        if (raw) {
            const data = JSON.parse(raw)
            return { local: !!data.local, ids: Array.isArray(data.ids) ? data.ids.filter(id => typeof id === 'string') : [] }
        }
        const legacy = localStorage.getItem(SOURCE_KEY) || ''
        if (legacy === 'local') return { local: true, ids: [] }
        if (legacy) return { local: false, ids: [legacy] }
    } catch { /* bỏ qua */ }
    return { local: false, ids: [] }
}
const saveSelection = (local, ids) => { try { localStorage.setItem(SOURCES_KEY, JSON.stringify({ local, ids })) } catch { /* bỏ qua */ } }

export const useFaceSource = (options = {}) => {
    const page = usePage()
    const doorConfigured = !!page.props.settings?.face_door_camera_enabled // đọc lúc tải trang, giống trước đây

    if (!doorConfigured) {
        const single = useFaceCheckIn(options)
        return {
            ...single,
            sources: computed(() => []), sourceId: computed(() => ''), selectedIds: computed(() => []), activeCameraId: computed(() => ''),
            toggleSource: () => {}, cycleCamera: single.switchCamera, hasSourceChoice: computed(() => false),
            usingLocal: computed(() => true), fallbackActive: computed(() => false), doorMode: computed(() => false), setDoorVideo: () => {}, doorVideoOk: ref(false),
        }
    }

    // Lựa chọn của nhân viên trên thiết bị này: tích chọn NHIỀU camera cửa hàng (tự chuyển sang camera có khuôn mặt)
    // hoặc luồng riêng là camera của chính thiết bị (điện thoại / máy tính) — hai chế độ không chạy chung.
    const initial = readSelection()
    const localSelected = ref(initial.local)
    const pickedIds = ref(initial.ids)
    const cameraList = ref([])
    const effectiveIds = computed(() => {
        if (localSelected.value) return []
        const known = cameraList.value.map(camera => camera.id)
        const ids = known.length ? pickedIds.value.filter(id => known.includes(id)) : pickedIds.value
        // Chưa chọn (hoặc camera đã bị xóa): dùng camera cửa hàng đầu tiên, tuyệt đối không tự chuyển sang camera máy.
        return ids.length ? ids : [known[0] || DEFAULT_CAMERA_ID]
    })
    const shownId = ref('')
    const activeCameraId = computed(() => (effectiveIds.value.includes(shownId.value) ? shownId.value : (effectiveIds.value[0] || '')))

    const door = useDoorQueue({ ...options, cameraId: () => effectiveIds.value.join(',') })
    watch(door.cameras, (list) => { cameraList.value = list }, { immediate: true })

    const usingLocal = computed(() => door.active.value && localSelected.value)
    const local = useFaceCheckIn({ ...options, activeWhen: () => usingLocal.value })

    // Camera cửa hàng: video liên tục qua WebRTC, metadata nhận diện được vẽ riêng trên hình.
    const live = useCameraIntelligenceWebrtc(
        computed(() => door.active.value && !usingLocal.value),
        { sourceKey: door.sourceHash, camera: activeCameraId },
    )

    const sources = computed(() => [
        ...cameraList.value.map(camera => ({
            id: camera.id,
            name: camera.name || camera.id,
            kind: 'camera',
            selected: !localSelected.value && effectiveIds.value.includes(camera.id),
            ok: !!camera.receiving,
            message: camera.receiving ? '' : (camera.message || 'Camera chưa hoạt động'),
        })),
        { id: 'local', name: 'Camera thiết bị này (điện thoại / máy tính)', kind: 'local', selected: localSelected.value, ok: true, message: '' },
    ])
    const sourceId = computed(() => (usingLocal.value ? 'local' : activeCameraId.value))
    const enable = () => { if (!door.enabled.value) door.toggle() } // chọn nguồn nghĩa là muốn bật nhận diện
    const toggleSource = (id) => {
        if (id === 'local') {
            localSelected.value = true
        } else if (localSelected.value) {
            localSelected.value = false
            pickedIds.value = [id]
        } else if (pickedIds.value.includes(id) && effectiveIds.value.includes(id)) {
            if (effectiveIds.value.length > 1) pickedIds.value = effectiveIds.value.filter(item => item !== id) // luôn giữ ít nhất một camera
        } else {
            pickedIds.value = [...new Set([...effectiveIds.value, id])]
        }
        saveSelection(localSelected.value, pickedIds.value)
        enable()
    }

    // Tự chuyển sang camera đang có khuôn mặt (khách quen đã nhận ra hoặc khách lạ ở hàng chờ).
    let manualUntil = 0
    const camerasWithFaces = computed(() => {
        const ids = []
        ;[...door.suggestions.value, ...door.queue.value].forEach((item) => {
            if (item.cameraId && effectiveIds.value.includes(item.cameraId) && !ids.includes(item.cameraId)) ids.push(item.cameraId)
        })
        return ids
    })
    watch(camerasWithFaces, (ids) => {
        if (usingLocal.value || !ids.length || Date.now() < manualUntil) return
        if (!ids.includes(activeCameraId.value)) shownId.value = ids[0]
    })

    // Bấm ô tròn: camera cửa hàng luân chuyển vòng tròn trong số camera đã chọn; camera máy thì đổi trước/sau.
    const cycleCamera = () => {
        if (usingLocal.value) return local.switchCamera()
        const ids = effectiveIds.value
        if (ids.length < 2) return
        manualUntil = Date.now() + MANUAL_HOLD_MS
        shownId.value = ids[(ids.indexOf(activeCameraId.value) + 1) % ids.length]
    }

    const source = () => (usingLocal.value ? local : door)
    const pick = key => computed(() => source()[key].value)
    // Xử lý theo nguồn gốc của mục (camera cửa đánh dấu source = 'door'), không theo nguồn đang dùng: mục cũ vẫn có thể còn trên màn hình lúc chuyển nguồn.
    const owner = item => (item?.source === 'door' ? door : local)

    // Camera cửa hàng chưa chạy thì chỉ báo lỗi để nhân viên tự quyết định (đổi camera hoặc chọn camera máy).
    const statusText = computed(() => (usingLocal.value ? local.statusText.value : door.statusText.value))

    return {
        featureOn: door.featureOn,
        enabled: door.enabled,
        active: door.active,
        failed: pick('failed'),
        facing: local.facing,
        switching: local.switching,
        tone: pick('tone'),
        suggestions: pick('suggestions'),
        queue: pick('queue'),
        liveFaces: pick('liveFaces'),
        statusText,
        usingLocal,
        doorMode: computed(() => door.active.value && !usingLocal.value),
        setDoorVideo: live.setVideo,
        doorVideoOk: live.ok,
        fallbackActive: computed(() => false),
        sources,
        sourceId,
        selectedIds: effectiveIds,
        activeCameraId,
        toggleSource,
        cycleCamera,
        hasSourceChoice: computed(() => true),
        attachPreview: local.attachPreview,
        toggle: door.toggle, // một công tắc chung: tắt là tắt cả camera cửa lẫn camera máy dự phòng
        switchCamera: local.switchCamera,
        confirm: item => owner(item).confirm(item),
        dismiss: item => owner(item).dismiss(item),
        dismissAll: () => { door.dismissAll(); local.dismissAll() },
        markServed: (item, ...rest) => owner(item).markServed(item, ...rest),
    }
}
