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
const SOURCE_KEY = 'pos.faceSource'
const DEFAULT_CAMERA_ID = 'door-1'
const readSource = () => { try { return localStorage.getItem(SOURCE_KEY) || '' } catch { return '' } }

export const useFaceSource = (options = {}) => {
    const page = usePage()
    const doorConfigured = !!page.props.settings?.face_door_camera_enabled // đọc lúc tải trang, giống trước đây

    const noSources = { sources: computed(() => []), sourceId: computed(() => ''), selectSource: () => {}, hasSourceChoice: computed(() => false) }

    if (!doorConfigured) {
        return { ...useFaceCheckIn(options), ...noSources, usingLocal: computed(() => true), fallbackActive: computed(() => false), doorMode: computed(() => false), setDoorVideo: () => {}, doorVideoOk: ref(false) }
    }

    // Nguồn nhận diện nhân viên đã chọn trên thiết bị này: '' (chưa chọn) | 'local' | id camera cửa hàng.
    const selected = ref(readSource())
    const cameraList = ref([])
    const chosenCameraId = computed(() => {
        if (selected.value === 'local') return ''
        const ids = cameraList.value.map(camera => camera.id)
        if (selected.value && (!ids.length || ids.includes(selected.value))) return selected.value
        // Chưa chọn (hoặc camera đã bị xóa): dùng camera cửa hàng đầu tiên, tuyệt đối không tự chuyển sang camera máy.
        return ids[0] || DEFAULT_CAMERA_ID
    })

    const door = useDoorQueue({ ...options, cameraId: () => chosenCameraId.value })
    watch(door.cameras, (list) => { cameraList.value = list }, { immediate: true })

    const usingLocal = computed(() => door.active.value && selected.value === 'local')
    const local = useFaceCheckIn({ ...options, activeWhen: () => usingLocal.value })

    // Camera cửa hàng: video liên tục qua WebRTC, metadata nhận diện được vẽ riêng trên hình.
    const live = useCameraIntelligenceWebrtc(
        computed(() => door.active.value && !usingLocal.value),
        { sourceKey: door.sourceHash, camera: chosenCameraId },
    )

    const sources = computed(() => [
        ...cameraList.value.map(camera => ({
            id: camera.id,
            name: camera.name || camera.id,
            kind: 'camera',
            ok: !!camera.receiving,
            message: camera.receiving ? '' : (camera.message || 'Camera chưa hoạt động'),
        })),
        { id: 'local', name: 'Camera thiết bị này (điện thoại / máy tính)', kind: 'local', ok: true, message: '' },
    ])
    const sourceId = computed(() => (usingLocal.value ? 'local' : chosenCameraId.value))
    const selectSource = (id) => {
        selected.value = id
        try { localStorage.setItem(SOURCE_KEY, id) } catch { /* bỏ qua */ }
        if (!door.enabled.value) door.toggle() // chọn nguồn nghĩa là muốn bật nhận diện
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
        selectSource,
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
