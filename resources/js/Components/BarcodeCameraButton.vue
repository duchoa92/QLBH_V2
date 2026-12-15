<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { scanImageData } from '@undecaf/zbar-wasm'
import { Camera, CameraOff, Flashlight, FlashlightOff } from 'lucide-vue-next'
import { toast } from 'vue-sonner'
import { ensureZbarModule } from '@/utils/zbarSetup'

defineOptions({ inheritAttrs: false })

// continuous: quét liên tiếp nhiều mã (vd nhập danh sách IMEI) - quét xong KHÔNG đóng khung, mỗi mã phát ra một sự kiện 'scanned'.
// multiToggle: hiện ô chọn "Quét nhiều sản phẩm" ngay trong khung quét.
//   - Bật : quét xong tự thêm, camera vẫn mở để quét tiếp (như continuous).
//   - Tắt : chỉ quét 1 mã, thêm xong tự đóng camera.
const props = defineProps({
    continuous: { type: Boolean, default: false },
    multiToggle: { type: Boolean, default: false },
})
const multiScan = ref(false)
const isContinuous = computed(() => props.multiToggle ? multiScan.value : props.continuous)

// Chỉ cấu hình ZBar một lần cho cả ứng dụng; gọi lại setModuleArgs mỗi khi chuyển trang sẽ đặt lại bộ giải mã.
ensureZbarModule()

const emit = defineEmits(['scanned'])
const open = ref(false)
const video = ref(null)
const photoInput = ref(null)
const galleryInput = ref(null)
const scanning = ref(false)
const cameraReady = ref(false)
const cameraSources = ref([])
const cameraSourcePickerOpen = ref(false)
const selectedCameraId = ref('')
const cameraWasManuallySelected = ref(false)
const readingPhoto = ref(false)
const torchAvailable = ref(false)
const torchOn = ref(false)
const zoomAvailable = ref(false)
const zoomMin = ref(1)
const zoomMax = ref(1)
const zoomLevel = ref(1)
const error = ref('')
const pendingCodes = ref([])
const candidateList = ref(null)
let activeStream = null
let nativeScanTimer = null
let nativeFallbackTimer = null
let nativeScanBusy = false
let nativeFallbackStarted = false
let zbarScanTimer = null
let zbarScanBusy = false
let zbarFailures = 0
let collectTimer = null
let seenCounts = new Map()
const acceptedCodes = new Set()
let scanSession = 0
// Đang mở camera hệ thống (nút Chụp ảnh) hoặc thư viện ảnh: khi quay lại trang cần khôi phục bố cục + camera quét.
let pickerOpen = false

const withTimeout = (promise, message, timeout = 15000) => {
    let timer
    return Promise.race([
        promise,
        new Promise((_, reject) => { timer = setTimeout(() => reject(new Error(message)), timeout) }),
    ]).finally(() => clearTimeout(timer))
}

// Tín hiệu báo đã quét được mã: tiếng bíp + rung (Android) + thông báo hiện mã vừa quét.
// Dùng chung một AudioContext cho cả ứng dụng (trình duyệt giới hạn số lượng AudioContext, mỗi trang mới không tạo thêm).
// Gọi trong lúc người dùng bấm nút (cử chỉ chạm) để trình duyệt cho phép phát âm thanh sau đó.
const prepareFeedback = () => {
    try {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext
        if (!AudioContextClass) return
        window.__posAudioContext = window.__posAudioContext || new AudioContextClass()
        if (window.__posAudioContext.state === 'suspended') window.__posAudioContext.resume()
    } catch (_) {
        // Không có âm thanh thì vẫn còn rung và thông báo.
    }
}

const beep = () => {
    try {
        const audioContext = window.__posAudioContext
        if (!audioContext) return
        const now = audioContext.currentTime
        const oscillator = audioContext.createOscillator()
        const gain = audioContext.createGain()
        oscillator.type = 'sine'
        oscillator.frequency.value = 1200
        gain.gain.setValueAtTime(0.0001, now)
        gain.gain.exponentialRampToValueAtTime(0.3, now + 0.01)
        gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.15)
        oscillator.connect(gain)
        gain.connect(audioContext.destination)
        oscillator.start(now)
        oscillator.stop(now + 0.16)
    } catch (_) {
        // Bỏ qua lỗi âm thanh.
    }
}

const signalScanned = (code) => {
    beep()
    try { navigator.vibrate?.(80) } catch (_) { /* iOS không hỗ trợ rung */ }
    if (!props.multiToggle) toast.success(`Đã quét: ${code}`, { id: 'barcode-scanned', duration: 2500 })
}

const acceptResult = (result, session) => {
    const code = result?.getText?.().trim()
    if (!code || session !== scanSession || !open.value) return
    if (!isContinuous.value) {
        stop()
        open.value = false
    }
    signalScanned(code)
    emit('scanned', code, { multi: isContinuous.value })
    if (isContinuous.value) {
        acceptedCodes.add(code)
        pendingCodes.value = pendingCodes.value.filter(item => item !== code)
    }
}

const uniqueCodes = list => [...new Set(list.map(value => String(value ?? '').trim()).filter(Boolean))]

// Hiện các mã tìm được ngay trên khung quét để chạm chọn; camera vẫn chạy nên có thể thêm mã khi xoay máy.
const showCandidates = (list) => {
    const existing = new Set(pendingCodes.value)
    // Mã mới được thêm lên đầu để không bị khuất ở cuối danh sách cuộn.
    // Đảo thứ tự đầu vào để mã được phát hiện sau cùng nằm trên cùng.
    const newestFirst = uniqueCodes(list).filter(code => !existing.has(code) && !acceptedCodes.has(code)).reverse()
    const merged = [...newestFirst, ...pendingCodes.value].filter(code => !acceptedCodes.has(code))
    if (merged.length === pendingCodes.value.length) return
    const firstTime = pendingCodes.value.length === 0
    pendingCodes.value = merged
    nextTick(() => { if (candidateList.value) candidateList.value.scrollTop = 0 })
    if (firstTime) {
        beep()
        try { navigator.vibrate?.([60, 40, 60]) } catch (_) { /* iOS không hỗ trợ rung */ }
    }
}

// Chốt kết quả: 1 mã thì nhận luôn; nhiều mã thì hiện danh sách chọn trên khung quét.
const finishCodes = (codes, session) => {
    const list = uniqueCodes(codes).filter(code => !acceptedCodes.has(code))
    if (!list.length || session !== scanSession || !open.value) return
    if (list.length === 1) {
        acceptResult({ getText: () => list[0] }, session)
        return
    }
    showCandidates(list)
}

// Camera: gom mã của các khung hình liên tiếp trong ~0,5 giây rồi mới chốt, để thấy đủ mã khi trong khung có nhiều mã.
const collectCodes = (codes, session) => {
    if (session !== scanSession || !open.value) return
    const list = uniqueCodes(codes).filter(code => !acceptedCodes.has(code))
    if (!list.length) return
    list.forEach(code => seenCounts.set(code, (seenCounts.get(code) || 0) + 1))
    if (pendingCodes.value.length) {
        // Danh sách chọn đang hiện: bổ sung mã mới (thấy từ 2 khung trở lên) thay vì tự nhận.
        showCandidates([...seenCounts].filter(([, count]) => count >= 2).map(([code]) => code))
        return
    }
    if (collectTimer) return
    collectTimer = setTimeout(() => {
        collectTimer = null
        const entries = [...seenCounts.entries()]
        seenCounts = new Map()
        // Loại mã chỉ xuất hiện đúng 1 khung khi đã có mã khác xuất hiện nhiều lần (thường là đọc nhầm).
        const strongest = Math.max(0, ...entries.map(([, count]) => count))
        const kept = strongest >= 2 ? entries.filter(([, count]) => count >= 2) : entries
        finishCodes(kept.map(([code]) => code), session)
    }, 500)
}

const chooseCode = (code) => {
    acceptResult({ getText: () => code }, scanSession)
}

const acceptAllCandidates = () => {
    [...pendingCodes.value].forEach(chooseCode)
}

const clearCandidates = () => {
    pendingCodes.value = []
    seenCounts = new Map()
}

const stop = () => {
    // Invalidate a pending getUserMedia request too (for example, if the modal
    // is closed while the browser is still asking for camera permission).
    scanSession += 1
    if (collectTimer) clearTimeout(collectTimer)
    collectTimer = null
    seenCounts = new Map()
    acceptedCodes.clear()
    pendingCodes.value = []
    scanning.value = false
    cameraReady.value = false
    torchAvailable.value = false
    torchOn.value = false
    zoomAvailable.value = false
    zoomMin.value = 1
    zoomMax.value = 1
    zoomLevel.value = 1
    if (nativeScanTimer) clearTimeout(nativeScanTimer)
    if (nativeFallbackTimer) clearTimeout(nativeFallbackTimer)
    if (zbarScanTimer) clearTimeout(zbarScanTimer)
    nativeScanTimer = null
    nativeFallbackTimer = null
    zbarScanTimer = null
    nativeScanBusy = false
    nativeFallbackStarted = false
    zbarScanBusy = false
    const element = video.value
    const stream = activeStream || element?.srcObject
    activeStream = null
    stream?.getTracks?.().forEach(track => {
        try { track.stop() } catch (_) {}
    })
    if (element) {
        element.pause()
        element.srcObject = null
    }
}

const scanVideoWithZBar = async (session) => {
    if (session !== scanSession || !open.value) return
    const element = video.value
    if (!zbarScanBusy && element?.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA && element.videoWidth && element.videoHeight) {
        zbarScanBusy = true
        try {
            const scale = Math.min(1, 1600 / Math.max(element.videoWidth, element.videoHeight))
            const canvas = document.createElement('canvas')
            canvas.width = Math.max(1, Math.round(element.videoWidth * scale))
            canvas.height = Math.max(1, Math.round(element.videoHeight * scale))
            const context = canvas.getContext('2d', { willReadFrequently: true })
            if (!context) throw new Error('canvas-unavailable')
            context.drawImage(element, 0, 0, canvas.width, canvas.height)
            const symbols = await withTimeout(scanImageData(context.getImageData(0, 0, canvas.width, canvas.height)), 'scan-timeout', 8000)
            zbarFailures = 0
            collectCodes(symbols.map(item => item.decode?.('utf-8')), session)
        } catch (cause) {
            zbarFailures += 1
            console.error('[BarcodeCameraButton] Lỗi giải mã:', cause)
            if (zbarFailures >= 5) {
                error.value = `Không đọc được mã: ${cause?.message || cause}`
            }
        } finally {
            zbarScanBusy = false
        }
    }
    if (session === scanSession && open.value) {
        zbarScanTimer = setTimeout(() => scanVideoWithZBar(session), 140)
    }
}

const configureCameraTrack = async (track) => {
    if (!track?.applyConstraints) return

    const capabilities = track.getCapabilities?.()
    const focusModes = capabilities?.focusMode || []
    torchAvailable.value = Boolean(capabilities?.torch)
    if (capabilities?.zoom && Number.isFinite(capabilities.zoom.max)) {
        zoomMin.value = capabilities.zoom.min ?? 1
        zoomMax.value = Math.min(capabilities.zoom.max, 4)
        zoomLevel.value = zoomMin.value
        zoomAvailable.value = zoomMax.value > zoomMin.value
    }

    if (focusModes.includes('continuous')) {
        try {
            await track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] })
        } catch (_) {
            // Some Android camera implementations expose but reject focus controls.
        }
    }
}

const cameraConstraints = (deviceId = '') => ({
    audio: false,
    video: {
        ...(deviceId
            ? { deviceId: { exact: deviceId } }
            : { facingMode: { ideal: 'environment' } }),
        width: { ideal: 1920 },
        height: { ideal: 1080 },
        frameRate: { ideal: 30, max: 30 },
    },
})

const getTrackCapabilities = (track) => {
    try { return track?.getCapabilities?.() || {} } catch (_) { return {} }
}

const openPreferredCamera = async () => {
    if (cameraWasManuallySelected.value && selectedCameraId.value) {
        return navigator.mediaDevices.getUserMedia(cameraConstraints(selectedCameraId.value))
    }
    // Camera đã dùng thành công ở lần trước: mở thẳng bằng 1 lần xin camera duy nhất (đỡ hiện lại thông báo của trình duyệt).
    if (window.__barcodeCameraId) {
        try {
            return await navigator.mediaDevices.getUserMedia(cameraConstraints(window.__barcodeCameraId))
        } catch (_) {
            window.__barcodeCameraId = ''
        }
    }

    let stream = await navigator.mediaDevices.getUserMedia(cameraConstraints())
    if (!navigator.mediaDevices?.enumerateDevices) return stream

    let devices = []
    try {
        devices = (await navigator.mediaDevices.enumerateDevices()).filter(device => device.kind === 'videoinput')
        cameraSources.value = devices.map((device, index) => ({
            deviceId: device.deviceId,
            label: device.label || `Camera ${index + 1}`,
        }))
    } catch (_) {
        return stream
    }

    const defaultTrack = stream.getVideoTracks?.()[0]
    const defaultId = defaultTrack?.getSettings?.().deviceId || ''
    const defaultCapabilities = getTrackCapabilities(defaultTrack)
    if (defaultCapabilities.torch || devices.length < 2) {
        if (defaultId) selectedCameraId.value = defaultId
        return stream
    }

    const alternativeCameras = devices.filter(device =>
        device.deviceId && device.deviceId !== defaultId && !/front|user/i.test(device.label || ''),
    )

    for (const device of alternativeCameras) {
        stream.getTracks?.().forEach(track => track.stop())
        stream = null
        try {
            const candidate = await navigator.mediaDevices.getUserMedia(cameraConstraints(device.deviceId))
            const track = candidate.getVideoTracks?.()[0]
            const facingMode = track?.getSettings?.().facingMode
            if (facingMode && facingMode !== 'environment') {
                candidate.getTracks?.().forEach(item => item.stop())
                continue
            }
            if (getTrackCapabilities(track).torch) {
                selectedCameraId.value = device.deviceId
                return candidate
            }
            candidate.getTracks?.().forEach(item => item.stop())
        } catch (_) {
            // A browser may list a lens but refuse to open it directly.
        }
    }

    return navigator.mediaDevices.getUserMedia(cameraConstraints(defaultId))
}

const loadCameraSources = async (activeTrack) => {
    if (!navigator.mediaDevices?.enumerateDevices) return
    try {
        const devices = await navigator.mediaDevices.enumerateDevices()
        cameraSources.value = devices
            .filter(device => device.kind === 'videoinput')
            .map((device, index) => ({
                deviceId: device.deviceId,
                label: device.label || `Camera ${index + 1}`,
            }))
        const activeId = activeTrack?.getSettings?.().deviceId
        if (activeId && cameraSources.value.some(camera => camera.deviceId === activeId)) {
            selectedCameraId.value = activeId
            window.__barcodeCameraId = activeId
        }
    } catch (_) {
        cameraSources.value = []
    }
}

const changeCameraSource = (deviceId = selectedCameraId.value) => {
    if (!deviceId) return
    cameraWasManuallySelected.value = true
    cameraSourcePickerOpen.value = false
    selectedCameraId.value = deviceId
    stop()
    start()
}

const focusCamera = async () => {
    const track = activeStream?.getVideoTracks?.()[0]
    const focusModes = track?.getCapabilities?.().focusMode || []
    if (!track?.applyConstraints) return

    try {
        if (focusModes.includes('single-shot')) {
            await track.applyConstraints({ advanced: [{ focusMode: 'single-shot' }] })
        } else if (focusModes.includes('continuous')) {
            // Reapplying continuous focus nudges Android camera drivers to refocus.
            await track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] })
        }
        if (focusModes.includes('single-shot') && focusModes.includes('continuous')) {
            setTimeout(() => {
                if (scanning.value) track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).catch(() => {})
            }, 700)
        }
    } catch (_) {
        // Tap-to-focus is optional and depends on browser camera support.
    }
}

const setZoom = async (event) => {
    const track = activeStream?.getVideoTracks?.()[0]
    const next = Number(event.target.value)
    if (!track?.applyConstraints || !Number.isFinite(next)) return
    try {
        await track.applyConstraints({ advanced: [{ zoom: next }] })
        zoomLevel.value = next
    } catch (_) {
        zoomAvailable.value = false
    }
}

const toggleTorch = async () => {
    const track = activeStream?.getVideoTracks?.()[0]
    if (!track?.applyConstraints || !torchAvailable.value) return
    const next = !torchOn.value
    try {
        await track.applyConstraints({ advanced: [{ torch: next }] })
        torchOn.value = next
    } catch (_) {
        torchAvailable.value = false
    }
}

// iOS/Android đôi khi để trang bị thu nhỏ nhẹ và đơ cảm ứng sau khi thoát camera hệ thống.
// Ép viewport về 1x rồi trả lại meta gốc để trình duyệt tính lại bố cục.
const nudgeViewport = () => {
    const meta = document.querySelector('meta[name="viewport"]')
    if (!meta) return
    const content = meta.getAttribute('content') || 'width=device-width, initial-scale=1'
    meta.setAttribute('content', `${content.replace(/,?\s*minimum-scale\s*=\s*[^,]*/gi, '')}, minimum-scale=1`)
    window.requestAnimationFrame(() => window.setTimeout(() => meta.setAttribute('content', content), 150))
}

const markPickerOpen = () => { pickerOpen = true }

const recoverAfterPicker = () => {
    if (!pickerOpen) return
    pickerOpen = false
    blurFileInput()
    nudgeViewport()
    window.scrollTo(window.scrollX, window.scrollY)
    window.dispatchEvent(new Event('resize'))
    // Không phụ thuộc sự kiện "cancel" (nhiều trình duyệt không bắn): tự mở lại camera quét nếu chưa đọc ảnh nào.
    setTimeout(() => {
        if (open.value && !scanning.value && !readingPhoto.value) start()
    }, 700)
}

const openPhoneCamera = () => {
    pickerOpen = true
    prepareFeedback()
    error.value = ''
    stop()
}

const handlePickerCancel = () => {
    setTimeout(() => {
        if (open.value && !scanning.value) start()
    }, 250)
}

const blurFileInput = () => {
    const active = document.activeElement
    if (active instanceof HTMLInputElement && active.type === 'file') active.blur()
}

const readCapturedPhoto = async (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    // Ô chọn tệp không được giữ focus sau khi chọn/hủy: nếu giữ, trang tưởng bàn phím đang mở và co khung quét lại.
    try { event.target.blur() } catch (_) { /* ignore */ }
    if (pickerOpen) {
        pickerOpen = false
        nudgeViewport()
    }
    if (!file) {
        if (event.target === photoInput.value) handlePickerCancel()
        return
    }

    // Keep the live camera running while iOS opens the Photos picker. Releasing
    // getUserMedia before the native picker appears can make iOS minimize the tab.
    if (event.target === galleryInput.value) stop()
    error.value = ''
    readingPhoto.value = true
    const session = scanSession
    const imageUrl = URL.createObjectURL(file)
    let bitmap = null
    try {
        await nextTick()
        await new Promise(resolve => requestAnimationFrame(() => resolve()))

        const maxImageSize = 1800
        if (typeof globalThis.createImageBitmap === 'function') {
            try {
                bitmap = await withTimeout(globalThis.createImageBitmap(file, {
                    resizeWidth: maxImageSize,
                    resizeHeight: maxImageSize,
                    resizeQuality: 'high',
                }), 'image-timeout', 10000)
            } catch (_) {
                // Fall back to an HTML image on browsers without bitmap resizing support.
            }
        }

        if (typeof globalThis.BarcodeDetector === 'function' && bitmap) {
            try {
                const formats = await globalThis.BarcodeDetector.getSupportedFormats()
                const imageFormats = [
                    'aztec', 'code_128', 'code_39', 'code_93', 'codabar',
                    'data_matrix', 'ean_13', 'ean_8', 'itf', 'pdf417',
                    'qr_code', 'upc_a', 'upc_e',
                ].filter(format => formats.includes(format))
                if (imageFormats.length) {
                    const results = await withTimeout(
                        new globalThis.BarcodeDetector({ formats: imageFormats }).detect(bitmap),
                        'scan-timeout',
                        6000,
                    )
                    const nativeCodes = uniqueCodes(results.map(result => result.rawValue))
                    if (nativeCodes.length) {
                        finishCodes(nativeCodes, session)
                        return
                    }
                }
            } catch (_) {
                // Use the bundled ZBar decoder if the browser decoder cannot read the photo.
            }
        }

        const canvas = document.createElement('canvas')
        if (bitmap) {
            canvas.width = bitmap.width
            canvas.height = bitmap.height
        } else {
            const image = new Image()
            image.src = imageUrl
            await withTimeout(image.decode(), 'image-timeout', 10000)
            const scale = Math.min(1, maxImageSize / Math.max(image.naturalWidth, image.naturalHeight))
            canvas.width = Math.max(1, Math.round(image.naturalWidth * scale))
            canvas.height = Math.max(1, Math.round(image.naturalHeight * scale))
            const context = canvas.getContext('2d', { willReadFrequently: true })
            if (!context) throw new Error('canvas-unavailable')
            context.drawImage(image, 0, 0, canvas.width, canvas.height)
        }
        const context = canvas.getContext('2d', { willReadFrequently: true })
        if (!context) throw new Error('canvas-unavailable')
        if (bitmap) context.drawImage(bitmap, 0, 0, canvas.width, canvas.height)

        const symbols = await withTimeout(
            scanImageData(context.getImageData(0, 0, canvas.width, canvas.height)),
            'scan-timeout',
            8000,
        )
        const photoCodes = uniqueCodes(symbols.map(item => item.decode?.('utf-8')))
        if (!photoCodes.length) throw new Error('barcode-not-found')
        finishCodes(photoCodes, session)
    } catch (_) {
        if (session === scanSession && open.value) {
            error.value = 'Không đọc được mã trong ảnh. Hãy thử ảnh rõ hơn hoặc chọn nguồn camera khác.'
        }
    } finally {
        bitmap?.close?.()
        URL.revokeObjectURL(imageUrl)
        readingPhoto.value = false
    }
}

// Bấm nút camera = mở mới: luôn bắt đầu ở chế độ quét 1 lần (không nhớ lựa chọn lần trước).
const openFromButton = () => {
    multiScan.value = false
    start()
}

const start = async (allowRetry = true) => {
    prepareFeedback()
    open.value = true
    if (scanning.value) return
    error.value = ''
    scanning.value = true
    const session = ++scanSession
    await nextTick()
    try {
        if (!globalThis.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
            throw new Error('Camera cần HTTPS hoặc localhost. Hãy mở trang bằng HTTPS và cho phép quyền camera.')
        }
        if (typeof globalThis.BarcodeDetector === 'function') {
            let supportedFormats = []
            try {
                supportedFormats = await globalThis.BarcodeDetector.getSupportedFormats()
            } catch (_) {
                // Fall back to ZBar WebAssembly when the native API is unavailable.
            }
            const productFormats = [
                'aztec', 'code_128', 'code_39', 'code_93', 'codabar',
                'data_matrix', 'ean_13', 'ean_8', 'itf', 'pdf417',
                'qr_code', 'upc_a', 'upc_e',
            ].filter(format => supportedFormats.includes(format))

            if (productFormats.length) {
                const detector = new globalThis.BarcodeDetector({ formats: productFormats })
                activeStream = await openPreferredCamera()
                if (session !== scanSession || !open.value) {
                    stop()
                    return
                }

                video.value.srcObject = activeStream
                await video.value.play()
                const videoTrack = activeStream.getVideoTracks?.()[0]
                await loadCameraSources(videoTrack)
                await configureCameraTrack(videoTrack)
                if (session !== scanSession || !open.value) {
                    stop()
                    return
                }

                cameraReady.value = true
                nativeFallbackTimer = setTimeout(async () => {
                    if (session !== scanSession || !open.value || nativeFallbackStarted) return
                    nativeFallbackStarted = true
                    if (nativeScanTimer) clearTimeout(nativeScanTimer)
                    nativeScanTimer = null
                    scanVideoWithZBar(session)
                }, 1800)

                const scanWithNativeDetector = async () => {
                    if (session !== scanSession || !open.value || nativeFallbackStarted) return
                    if (!nativeScanBusy && video.value?.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) {
                        nativeScanBusy = true
                        try {
                            const results = await detector.detect(video.value)
                            collectCodes(results.map(result => result.rawValue), session)
                        } catch (_) {
                            // A frame can be undecodable while focus or exposure adjusts.
                        } finally {
                            nativeScanBusy = false
                        }
                    }
                    if (session === scanSession && open.value && !nativeFallbackStarted) {
                        nativeScanTimer = setTimeout(scanWithNativeDetector, 100)
                    }
                }
                scanWithNativeDetector()
                return
            }
        }

        activeStream = await openPreferredCamera()
        if (session !== scanSession || !open.value) {
            stop()
            return
        }
        video.value.srcObject = activeStream
        await video.value.play()
        const videoTrack = activeStream?.getVideoTracks?.()[0]
        await loadCameraSources(videoTrack)
        await configureCameraTrack(videoTrack)
        if (session !== scanSession || !open.value) {
            stop()
            return
        }
        cameraReady.value = true
        scanVideoWithZBar(session)
    } catch (cause) {
        const busy = ['NotReadableError', 'TrackStartError', 'AbortError'].includes(cause?.name)
        if (busy && allowRetry !== false && session === scanSession && open.value) {
            // Camera có thể vừa được trang trước nhả ra chưa kịp: chờ một chút rồi mở lại 1 lần.
            stop()
            await new Promise(resolve => setTimeout(resolve, 700))
            if (open.value) await start(false)
            return
        }
        error.value = busy
            ? 'Camera đang được trang hoặc ứng dụng khác sử dụng. Hãy đóng nơi đang mở camera rồi bấm Thử lại.'
            : (cause?.message || 'Không mở được camera. Hãy kiểm tra quyền truy cập camera.')
        stop()
    }
}

const close = () => {
    stop()
    open.value = false
}
// Rời tab / chuyển ứng dụng / rời trang: nhả camera ngay (camera chỉ cho một nơi dùng), quay lại thì mở lại.
let resumeWhenVisible = false
const handleVisibilityChange = () => {
    if (document.visibilityState === 'hidden') {
        if (open.value && scanning.value) {
            resumeWhenVisible = true
            stop()
        }
    } else if (resumeWhenVisible) {
        resumeWhenVisible = false
        if (open.value && !scanning.value) start()
    } else {
        recoverAfterPicker()
    }
}
const handlePageHide = () => {
    resumeWhenVisible = false
    stop()
}

onMounted(() => {
    document.addEventListener('visibilitychange', handleVisibilityChange)
    window.addEventListener('pagehide', handlePageHide)
    window.addEventListener('pageshow', recoverAfterPicker)
    window.addEventListener('focus', recoverAfterPicker)
})

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', handleVisibilityChange)
    window.removeEventListener('pagehide', handlePageHide)
    window.removeEventListener('pageshow', recoverAfterPicker)
    window.removeEventListener('focus', recoverAfterPicker)
    stop()
})

defineExpose({ start, close })
</script>

<template>
    <button v-bind="$attrs" type="button" class="inline-flex h-9 w-9 shrink-0 touch-manipulation items-center justify-center rounded-lg border-0 bg-transparent text-slate-500 transition hover:bg-slate-100 hover:text-blue-600 active:scale-95 active:bg-slate-200" title="Quét mã bằng camera" aria-label="Quét mã bằng camera" @click="openFromButton">
        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11V7.5A4.5 4.5 0 0 1 7.5 3h9A4.5 4.5 0 0 1 21 7.5V11M3 13v3.5A4.5 4.5 0 0 0 7.5 21h9a4.5 4.5 0 0 0 4.5-4.5V13" stroke="currentColor" /><path d="M3 12h18" stroke="currentColor" /></svg>
    </button>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-[10100] flex items-center justify-center overflow-y-auto bg-black/70 p-3 sm:p-4" @click.self="close">
            <section class="my-auto max-h-[calc(100dvh-1.5rem)] w-full max-w-xl overflow-y-auto rounded-xl bg-white shadow-2xl sm:max-h-[calc(100dvh-2rem)]">
                <header class="flex items-center justify-between border-b px-4 py-3">
                    <h2 class="font-semibold text-slate-800">Quét mã sản phẩm</h2>
                    <button type="button" class="inline-flex items-center gap-2 rounded-md px-2 py-1.5 text-sm text-slate-600 hover:bg-slate-100" title="Tắt camera" aria-label="Tắt camera và đóng cửa sổ quét" @click="close"><CameraOff class="h-4 w-4" /><span>Tắt camera</span></button>
                </header>
                <div class="p-3 sm:p-4">
                    <label v-if="multiToggle" class="mb-3 flex cursor-pointer items-start gap-3 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2.5">
                        <input v-model="multiScan" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-slate-300 accent-emerald-600" />
                        <span class="min-w-0 text-sm">
                            <span class="block font-semibold text-slate-800">Quét nhiều sản phẩm</span>
                            <span class="block text-xs text-slate-500">{{ multiScan ? 'Quét xong tự thêm vào danh sách, camera vẫn mở để quét tiếp.' : 'Chỉ quét 1 lần: quét được sẽ tự thêm và đóng camera.' }}</span>
                        </span>
                    </label>
                    <div v-if="cameraReady && cameraSources.length > 1" class="mb-3">
                        <button type="button" class="text-sm text-slate-600 underline decoration-dotted underline-offset-4" :aria-expanded="cameraSourcePickerOpen" @click="cameraSourcePickerOpen = !cameraSourcePickerOpen">
                            Camera bị mờ? Chọn camera khác
                        </button>
                    </div>
                    <div class="relative mx-auto aspect-[4/3] w-[min(94vw,68dvh,520px)] max-w-full overflow-hidden rounded-lg bg-black">
                        <video ref="video" class="absolute inset-0 h-full w-full object-cover" autoplay muted playsinline webkit-playsinline @click="focusCamera" />
                        <div class="pointer-events-none absolute inset-[5%] rounded-lg border-2 border-emerald-400/90">
                            <span class="absolute inset-x-1 top-1/2 border-t border-dashed border-emerald-200/90" />
                        </div>
                        <div v-if="pendingCodes.length" class="absolute inset-x-2 bottom-2 z-10 flex max-h-[72%] flex-col rounded-lg bg-black/70 p-2 backdrop-blur-sm">
                            <p class="mb-1.5 px-1 text-xs font-semibold text-emerald-200">Có {{ pendingCodes.length }} mã trong khung. Chạm để chọn:</p>
                            <div ref="candidateList" class="grid min-h-0 gap-1.5 overflow-y-auto">
                                <button v-for="code in pendingCodes" :key="code" type="button" class="w-full break-all rounded-md bg-white/95 px-3 py-2 text-left font-mono text-sm font-bold text-slate-900 active:bg-emerald-100" @click="chooseCode(code)">{{ code }}</button>
                            </div>
                            <div class="mt-1.5 flex items-center justify-between gap-2 px-1">
                                <button type="button" class="text-xs text-slate-200 underline decoration-dotted underline-offset-4" @click="clearCandidates">Bỏ qua</button>
                                <button v-if="isContinuous" type="button" class="rounded-md bg-emerald-500 px-3 py-1.5 text-xs font-semibold text-white" @click="acceptAllCandidates">Thêm tất cả ({{ pendingCodes.length }})</button>
                            </div>
                        </div>
                    </div>
                    <div v-if="cameraReady && torchAvailable" class="mt-2 flex justify-center">
                        <button type="button" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700" @click="toggleTorch">
                            <component :is="torchOn ? FlashlightOff : Flashlight" class="h-4 w-4" />{{ torchOn ? 'Tắt đèn' : 'Bật đèn' }}
                        </button>
                    </div>
                    <label v-if="cameraReady && zoomAvailable" class="mt-2 flex items-center gap-3 text-sm text-slate-600">
                        <span>Zoom {{ zoomLevel.toFixed(1) }}×</span>
                        <input type="range" class="min-w-0 flex-1 accent-emerald-600" :min="zoomMin" :max="zoomMax" step="0.1" :value="zoomLevel" @input="setZoom" />
                    </label>
                    <p v-if="readingPhoto" class="mt-3 text-center text-sm text-slate-600">Đang đọc ảnh…</p>
                    <p v-else-if="error" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ error }}</p>
                    <p v-else class="mt-3 text-center text-sm text-slate-600">{{ cameraReady ? 'Đưa mã vào giữa khung hình. Chạm vào mã để lấy nét.' : scanning ? 'Đang mở camera…' : 'Chụp ảnh bằng camera điện thoại ở nút bên dưới.' }}</p>
                    <div class="mt-3 grid grid-cols-2 gap-2">
                        <label class="relative inline-flex w-full cursor-pointer items-center justify-center gap-2 overflow-hidden rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm font-semibold text-emerald-800">
                            <Camera class="h-4 w-4" />Chụp ảnh để quét
                            <input ref="photoInput" type="file" accept="image/*" capture="environment" aria-label="Chụp ảnh để quét" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" @click="openPhoneCamera" @change="readCapturedPhoto" @cancel="handlePickerCancel" />
                        </label>
                        <label class="relative inline-flex w-full cursor-pointer items-center justify-center gap-2 overflow-hidden rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-sm font-semibold text-slate-700">
                            Chọn ảnh trong máy
                            <input ref="galleryInput" type="file" accept="image/*" aria-label="Chọn ảnh trong máy" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" @click="markPickerOpen" @change="readCapturedPhoto" />
                        </label>
                    </div>
                    <button v-if="error" type="button" class="mt-3 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white" @click="start">Thử lại</button>
                </div>
            </section>
        </div>
    </Teleport>
    <Teleport to="body">
        <div v-if="open && cameraSourcePickerOpen" class="fixed inset-0 z-[10200] flex items-center justify-center bg-black/45 p-4" @click.self="cameraSourcePickerOpen = false">
            <section class="w-full max-w-sm rounded-xl bg-white p-4 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="camera-source-title">
                <div class="mb-3 flex items-center justify-between">
                    <h3 id="camera-source-title" class="font-semibold text-slate-800">Chọn nguồn camera</h3>
                    <button type="button" class="rounded-md px-2 py-1 text-sm text-slate-500 hover:bg-slate-100" @click="cameraSourcePickerOpen = false">Đóng</button>
                </div>
                <div class="grid max-h-[55dvh] gap-1 overflow-y-auto">
                    <button
                        v-for="(camera, index) in cameraSources"
                        :key="camera.deviceId"
                        type="button"
                        class="flex w-full items-center justify-between rounded-lg px-3 py-3 text-left text-sm"
                        :class="selectedCameraId === camera.deviceId ? 'bg-emerald-100 font-semibold text-emerald-800' : 'bg-slate-50 text-slate-700 hover:bg-slate-100'"
                        @click="changeCameraSource(camera.deviceId)"
                    >
                        <span>{{ camera.label || `Camera ${index + 1}` }}</span>
                        <span v-if="selectedCameraId === camera.deviceId" aria-label="Đang chọn">✓</span>
                    </button>
                </div>
            </section>
        </div>
    </Teleport>
</template>
