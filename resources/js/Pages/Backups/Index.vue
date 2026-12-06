<script setup>
import { router, useForm } from '@inertiajs/vue3'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import {
    DatabaseBackup,
    Download,
    HardDrive,
    Play,
    Trash2,
    ScanSearch,
    RotateCcw,
    Upload,
    X,
    Clock,
    AlertTriangle,
    FileArchive,
    Cloud,
    Link2,
    ChevronDown,
} from 'lucide-vue-next'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import DataPanel from '@/Components/UI/DataPanel.vue'
import ActionButton from '@/Components/UI/ActionButton.vue'
import FloatingInput from '@/Components/UI/FloatingInput.vue'
import FloatingSelect from '@/Components/UI/FloatingSelect.vue'
import { useConfirm } from '@/Composables/useConfirm'
import { formatCloudError } from '@/utils/cloudErrors'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    hide_header: { type: Boolean, default: false },
    backups: { type: Array, default: () => [] },
    cloud_connections: { type: Array, default: () => [] },
    cloud_oauth: { type: Object, default: () => ({}) },
    schedule: {
        type: Object,
        default: () => ({
            enabled: false,
            frequency: 'daily',
            time: '02:00',
            weekday: 1,
            monthday: 1,
        }),
    },
    restore_preview: { type: Object, default: null },
    location: { type: Object, default: null },
})

// Báo cho trang Cài đặt mở mục "Kho lưu trữ đám mây" để thêm/bớt kết nối.
const emit = defineEmits(['manage-cloud'])

const scheduleForm = useForm({
    enabled: Boolean(props.schedule.enabled),
    frequency: props.schedule.frequency || 'daily',
    time: props.schedule.time || '02:00',
    weekday: Number(props.schedule.weekday ?? 1),
    monthday: Number(props.schedule.monthday ?? 1),
})

const restoreForm = useForm({ mode: 'merge', conflict_policy: 'keep_current', confirmed: false, operation_id: null })
const uploadForm = useForm({ backup_file: null, operation_id: null })
const confirmBox = useConfirm()
const selectedFileName = ref('')
// Sau khi kiểm tra xong, server chuyển hướng và trang Cài đặt bị dựng lại (đổi URL), làm mất state của hộp đối chiếu.
// Flash của server đôi khi cũng bị ghi đè bởi các request tiến trình chạy song song. Vì vậy kết quả đối chiếu được lưu tạm
// trên window để bản dựng lại vẫn mở được hộp thoại, không bị biến mất sau khi chạy 100%.
const PREVIEW_STASH = '__qlbhRestorePreview'
const stashPreview = (preview) => { try { window[PREVIEW_STASH] = preview ? { preview, at: Date.now() } : null } catch (_) { /* bỏ qua */ } }
const takeStashedPreview = () => {
    try {
        const item = window[PREVIEW_STASH]
        window[PREVIEW_STASH] = null
        return item && Date.now() - item.at < 60000 ? item.preview : null
    } catch (_) { return null }
}
const restorePreview = ref(props.restore_preview || takeStashedPreview())
const showRestorePreview = ref(Boolean(restorePreview.value))
const inspectionInProgress = ref(false)
const inspectionOperation = ref(false)
const comparisonError = ref('')
const lastPreviewKey = ref(restorePreview.value?.backup || null)
const dismissedPreviewKey = ref(null)
const showCloudStorage = ref(true)
const operationProgress = ref({ active: false, percent: 0, message: '', state: 'running', steps: [], report: null })
const showOperationReportDetails = ref(false)
let progressTimer = null
let activeOperation = null

const progressPercent = computed(() => inspectionInProgress.value ? operationProgress.value.percent : uploadForm.progress?.percentage ?? operationProgress.value.percent)
const progressVisible = computed(() => !inspectionOperation.value && (operationProgress.value.active || operationProgress.value.state !== 'running' || Boolean(uploadForm.progress)))
const backupMonth = ref('')
const backupPage = ref(1)
const selectedBackupNames = ref([])
const backupMonths = computed(() => [...new Set(props.backups
    .map((backup) => String(backup.created_at || '').slice(0, 7))
    .filter((month) => /^\d{4}-\d{2}$/.test(month)))].sort().reverse())
const filteredBackups = computed(() => props.backups.filter((backup) => !backupMonth.value || String(backup.created_at || '').startsWith(backupMonth.value)))
const backupPageSize = 10
const backupPageCount = computed(() => Math.max(1, Math.ceil(filteredBackups.value.length / backupPageSize)))
const paginatedBackups = computed(() => filteredBackups.value.slice((backupPage.value - 1) * backupPageSize, backupPage.value * backupPageSize))
const currentPageSelected = computed(() => paginatedBackups.value.length > 0 && paginatedBackups.value.every((backup) => selectedBackupNames.value.includes(backup.name)))
const scheduleDirty = computed(() =>
    scheduleForm.enabled !== Boolean(props.schedule.enabled)
    || scheduleForm.frequency !== (props.schedule.frequency || 'daily')
    || scheduleForm.time !== (props.schedule.time || '02:00')
    || Number(scheduleForm.weekday) !== Number(props.schedule.weekday ?? 1)
    || Number(scheduleForm.monthday) !== Number(props.schedule.monthday ?? 1)
)
const restoreSortBy = ref('name')
const restoreSortDirection = ref('asc')
const sortedRestoreTables = computed(() => Object.entries(restorePreview.value?.tables || {})
    .map(([name, table], index) => ({ name, ...table, index }))
    .sort((left, right) => {
        const completionOrder = Number(left.status === 'completed') - Number(right.status === 'completed')
        if (completionOrder) return completionOrder

        const field = restoreSortBy.value
        const values = {
            name: [tableLabel(left.name), tableLabel(right.name)],
            backup_rows: [Number(left.backup_rows || 0), Number(right.backup_rows || 0)],
            current_rows: [Number(left.current_rows || 0), Number(right.current_rows || 0)],
            difference: [Number(left.backup_rows || 0) - Number(left.current_rows || 0), Number(right.backup_rows || 0) - Number(right.current_rows || 0)],
            schema: [Number(Boolean(left.schema_compatible)), Number(Boolean(right.schema_compatible))],
            data: [Number(Boolean(left.data_matches)), Number(Boolean(right.data_matches))],
            conflicts: [Number(left.primary_key_conflicts ?? -1), Number(right.primary_key_conflicts ?? -1)],
        }[field]
        const compared = typeof values[0] === 'string'
            ? values[0].localeCompare(values[1], 'vi')
            : values[0] - values[1]
        return (restoreSortDirection.value === 'asc' ? compared : -compared) || left.index - right.index
    }))

const sortRestoreTablesBy = (field) => {
    if (restoreSortBy.value === field) {
        restoreSortDirection.value = restoreSortDirection.value === 'asc' ? 'desc' : 'asc'
        return
    }
    restoreSortBy.value = field
    restoreSortDirection.value = 'asc'
}

const tableLabels = {
    user: 'Người dùng', users: 'Người dùng', product: 'Sản phẩm', products: 'Sản phẩm',
    customer: 'Khách hàng', supplier: 'Nhà cung cấp', sale: 'Đơn bán hàng', category: 'Danh mục sản phẩm',
    users: 'Người dùng', password_reset_tokens: 'Mã đặt lại mật khẩu', sessions: 'Phiên đăng nhập',
    products: 'Sản phẩm', product_variants: 'Biến thể sản phẩm', product_imeis: 'Mã IMEI sản phẩm',
    product_imei_histories: 'Lịch sử IMEI sản phẩm', categories: 'Danh mục sản phẩm', brands: 'Thương hiệu', units: 'Đơn vị tính',
    sales: 'Đơn bán hàng', sale_items: 'Chi tiết đơn hàng', sale_item_gifts: 'Quà tặng trong đơn hàng',
    customers: 'Khách hàng', customer_images: 'Ảnh khách hàng', customer_logs: 'Lịch sử khách hàng',
    customer_points: 'Điểm khách hàng', customer_debts: 'Công nợ khách hàng', customer_devices: 'Thiết bị khách hàng',
    suppliers: 'Nhà cung cấp', supplier_debts: 'Công nợ nhà cung cấp', stock_imports: 'Phiếu nhập hàng', stock_import_items: 'Chi tiết phiếu nhập',
    repairs: 'Phiếu sửa chữa', repair_images: 'Ảnh sửa chữa', repair_timelines: 'Lịch sử sửa chữa', repair_parts: 'Linh kiện sửa chữa',
    expenses: 'Chi phí', recurring_expenses: 'Chi phí định kỳ', recurring_expense_payments: 'Thanh toán chi phí định kỳ',
    settings: 'Cài đặt hệ thống', roles: 'Vai trò', permissions: 'Quyền', model_has_permissions: 'Quyền người dùng',
    model_has_roles: 'Vai trò người dùng', role_has_permissions: 'Quyền của vai trò', migrations: 'Lịch sử cập nhật hệ thống',
    cache: 'Bộ nhớ đệm', cache_locks: 'Khóa bộ nhớ đệm', jobs: 'Tác vụ nền', job_batches: 'Nhóm tác vụ nền', failed_jobs: 'Tác vụ lỗi', password_reset_tokens: 'Mã đặt lại mật khẩu',
    notifications: 'Thông báo', personal_access_tokens: 'Mã truy cập cá nhân', work_shifts: 'Ca làm việc',
    backup_cloud_connections: 'Kết nối sao lưu đám mây', bank_payment_intents: 'Yêu cầu thanh toán ngân hàng', bank_payment_transactions: 'Giao dịch ngân hàng',
    category_attributes: 'Thuộc tính danh mục', category_attribute_values: 'Giá trị thuộc tính danh mục', export_histories: 'Lịch sử xuất dữ liệu',
    hold_sales: 'Đơn hàng tạm giữ',
}
const tableLabel = (name) => tableLabels[name] || name.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
const comparisonErrorLocation = computed(() => {
    const currentTable = operationProgress.value.report?.inspection?.current_table
        || sortedRestoreTables.value.find((table) => table.status === 'checking')?.name
    return currentTable ? { name: currentTable, label: tableLabel(currentTable) } : null
})
const comparisonErrorDetails = computed(() => comparisonError.value
    ?.replace(/^(?:Đối chiếu thất bại|Kiểm tra tệp sao lưu thất bại|Tải hoặc đối chiếu bản sao lưu đám mây thất bại):\s*/i, '')
    || 'Không có thông tin chi tiết từ máy chủ.')

watch(backupMonth, () => { backupPage.value = 1 })
watch(() => props.backups, (backups) => {
    const existingNames = new Set(backups.map((backup) => backup.name))
    selectedBackupNames.value = selectedBackupNames.value.filter((name) => existingNames.has(name))
    backupPage.value = Math.min(backupPage.value, backupPageCount.value)
})

// randomUUID() is unavailable on non-secure origins in some browsers (for
// example, when the app is opened by a LAN IP over HTTP). Keep the server's
// UUID validation while allowing those browsers to start backup operations.
const createOperationId = () => {
    if (typeof globalThis.crypto?.randomUUID === 'function') {
        return globalThis.crypto.randomUUID()
    }

    const bytes = new Uint8Array(16)
    if (typeof globalThis.crypto?.getRandomValues === 'function') {
        globalThis.crypto.getRandomValues(bytes)
    } else {
        for (let index = 0; index < bytes.length; index += 1) {
            bytes[index] = Math.floor(Math.random() * 256)
        }
    }

    bytes[6] = (bytes[6] & 0x0f) | 0x40
    bytes[8] = (bytes[8] & 0x3f) | 0x80
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

const startProgress = (title = 'Đang xử lý sao lưu') => {
    const operationId = createOperationId()
    activeOperation = operationId
    operationProgress.value = { active: true, title, percent: 1, message: 'Đang khởi chạy…', state: 'running', steps: [], report: null }
    showOperationReportDetails.value = false
    clearInterval(progressTimer)
    progressTimer = setInterval(async () => {
        try {
            const response = await fetch(route('backups.progress', { operation: operationId }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            if (!response.ok) return
            const result = await response.json()
            if (activeOperation !== operationId) return
            if (result) {
                operationProgress.value = { ...operationProgress.value, ...result, active: result.state === 'running' }
                if (inspectionOperation.value && result.report?.inspection) {
                    const inspection = result.report.inspection
                    if (inspection.preview?.summary && inspection.preview?.tables) stashPreview({ ...inspection.preview, backup: inspection.preview.backup || restorePreview.value?.backup })
                    restorePreview.value = {
                        ...restorePreview.value,
                        summary: { ...(restorePreview.value?.summary || {}), ...(inspection.summary || {}) },
                        tables: inspection.tables || restorePreview.value?.tables || {},
                    }
                }
                if (inspectionOperation.value && result.state === 'failed') {
                    comparisonError.value = result.message || 'Không thể đối chiếu bản sao lưu.'
                    inspectionInProgress.value = false
                }
                if (result.state !== 'running') {
                    clearInterval(progressTimer)
                    progressTimer = null
                    activeOperation = null
                }
            }
        } catch (_) { /* Polling retries on the next interval. */ }
    }, 500)
    return operationId
}

onUnmounted(() => clearInterval(progressTimer))

const dismissProgress = () => {
    if (operationProgress.value.active) return
    clearInterval(progressTimer)
    progressTimer = null
    activeOperation = null
    showOperationReportDetails.value = false
    operationProgress.value = { active: false, percent: 0, message: '', state: 'running', steps: [], report: null }
}

const backupRoute = (action, name) => route(`backups.${action}`, { backup: name })

const runBackup = () => {
    confirmBox.show({
        title: 'Tạo bản sao lưu',
        message: 'Tạo bản sao lưu cơ sở dữ liệu và các tệp người dùng đã tải lên?',
        confirmText: 'Sao lưu',
        onConfirm: () => {
            router.post(route('backups.store'), { operation_id: startProgress('Đang sao lưu') }, { preserveScroll: true })
        },
    })
}

const removeBackup = (backup) => {
    confirmBox.show({
        title: 'Xóa bản sao lưu',
        message: `Xóa tệp sao lưu ${backup.name}?`,
        confirmText: 'Xóa',
        onConfirm: () => {
            router.delete(backupRoute('destroy', backup.name), { data: { operation_id: startProgress('Đang xóa bản sao lưu') }, preserveScroll: true })
        },
    })
}

const toggleBackupSelection = (name) => {
    selectedBackupNames.value = selectedBackupNames.value.includes(name)
        ? selectedBackupNames.value.filter((selected) => selected !== name)
        : [...selectedBackupNames.value, name]
}

const toggleCurrentPageSelection = () => {
    const pageNames = paginatedBackups.value.map((backup) => backup.name)
    selectedBackupNames.value = currentPageSelected.value
        ? selectedBackupNames.value.filter((name) => !pageNames.includes(name))
        : [...new Set([...selectedBackupNames.value, ...pageNames])]
}

const removeSelectedBackups = () => {
    const names = [...selectedBackupNames.value]
    if (!names.length) return
    confirmBox.show({
        title: 'Xóa nhiều bản sao lưu',
        message: `Xóa ${names.length} tệp sao lưu đã chọn? Thao tác này không thể hoàn tác.`,
        confirmText: `Xóa ${names.length} tệp`,
        onConfirm: () => {
            router.delete(route('backups.bulk-destroy'), {
                data: { names, operation_id: startProgress('Đang xóa các bản sao lưu') },
                preserveScroll: true,
                onSuccess: () => { selectedBackupNames.value = [] },
            })
        },
    })
}

const saveSchedule = () => scheduleForm.put(route('backups.schedule'), { preserveScroll: true })

// --- Nơi lưu bản sao lưu (chọn ổ đĩa / thư mục trên máy chủ)
const locationForm = useForm({ path: props.location?.is_default === false ? (props.location?.path || '') : '', move_existing: true })
const locationCheck = ref(null)
const locationChecking = ref(false)
const locationDirty = computed(() => (locationForm.path || '').trim() !== (props.location?.is_default === false ? (props.location?.path || '') : ''))
watch(() => props.location, (value) => {
    if (!locationDirty.value) locationForm.path = value?.is_default === false ? (value?.path || '') : ''
})
watch(() => locationForm.path, () => { locationCheck.value = null })
const formatDisk = (bytes) => {
    const value = Number(bytes) || 0
    if (value >= 1024 ** 4) return `${(value / 1024 ** 4).toFixed(2)} TB`
    if (value >= 1024 ** 3) return `${(value / 1024 ** 3).toFixed(1)} GB`
    return `${(value / 1024 ** 2).toFixed(0)} MB`
}
const pickDisk = (disk) => { locationForm.path = disk.suggested_path }
const useDefaultLocation = () => { locationForm.path = '' }
const checkLocation = async () => {
    const path = (locationForm.path || '').trim()
    if (!path) { locationCheck.value = { ok: true, message: 'Dùng thư mục mặc định: ' + (props.location?.default_path || 'storage/app/backups') } ; return }
    locationChecking.value = true
    try {
        const { data } = await window.axios.post(route('backups.location.check'), { path })
        locationCheck.value = data
    } catch (error) {
        locationCheck.value = { ok: false, message: error?.response?.data?.message || 'Không kiểm tra được thư mục.' }
    } finally {
        locationChecking.value = false
    }
}
const saveLocation = () => locationForm.put(route('backups.location'), { preserveScroll: true })
const openRestorePreview = (preview, force = false) => {
    if (!preview?.summary || !preview?.tables) return
    inspectionInProgress.value = false
    inspectionOperation.value = false
    comparisonError.value = ''
    const key = preview.backup || JSON.stringify(preview.summary)
    restorePreview.value = preview
    if (force || key !== lastPreviewKey.value) {
        lastPreviewKey.value = key
        dismissedPreviewKey.value = null
        showRestorePreview.value = true
    } else if (dismissedPreviewKey.value !== key) {
        showRestorePreview.value = true
    }
    restoreForm.mode = canMergeRestore.value ? 'merge' : 'replace'
}

const closeRestorePreview = () => {
    dismissedPreviewKey.value = restorePreview.value?.backup || null
    showRestorePreview.value = false
}

const applyRestorePreview = (preview) => {
    openRestorePreview(preview, true)
    if (preview?.summary) {
        clearInterval(progressTimer)
        activeOperation = null
        operationProgress.value = { active: false, percent: 0, message: '', state: 'running', steps: [], report: null }
    }
}

const applyPreviewFromPage = (page) => applyRestorePreview(page?.props?.restore_preview)

// Không dùng immediate ở đây: openRestorePreview đọc canMergeRestore (khai báo ở cuối file), gọi sớm sẽ lỗi
// "Cannot access before initialization" và làm trắng cả trang Cài đặt. Lần gọi đầu tiên nằm ở cuối <script setup>.
watch(() => props.restore_preview, (preview) => openRestorePreview(preview))

const beginRestoreComparison = (backupName, title) => {
    stashPreview(null)
    comparisonError.value = ''
    inspectionInProgress.value = true
    inspectionOperation.value = true
    restorePreview.value = { backup: backupName, created_at: null, summary: {}, tables: {}, files: [], files_count: 0, files_total_bytes: 0, has_files: false }
    lastPreviewKey.value = backupName
    dismissedPreviewKey.value = null
    showRestorePreview.value = true
    const operationId = startProgress(title)
    try { window.__qlbhRestoreOp = { id: operationId, at: Date.now() } } catch (_) { /* bỏ qua */ }
    return operationId
}

// Nếu trang bị dựng lại đúng lúc kiểm tra xong mà chưa kịp nhận kết quả, lấy lại từ báo cáo tiến trình của server.
onMounted(async () => {
    if (restorePreview.value) return
    let op = null
    try { op = window.__qlbhRestoreOp; window.__qlbhRestoreOp = null } catch (_) { /* bỏ qua */ }
    if (!op || Date.now() - op.at > 300000) return
    try {
        const response = await fetch(route('backups.progress', { operation: op.id }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        if (!response.ok) return
        const result = await response.json()
        const preview = result?.report?.inspection?.preview
        if (preview?.summary && preview?.tables && !restorePreview.value) applyRestorePreview(preview)
    } catch (_) { /* bỏ qua */ }
})

const finishRestoreComparison = (page) => {
    const preview = page?.props?.restore_preview
        || operationProgress.value.report?.inspection?.preview
    if (preview?.summary && preview?.tables) {
        stashPreview(null)
        applyRestorePreview({ ...preview, backup: preview.backup || restorePreview.value?.backup })
        return
    }
    clearInterval(progressTimer)
    activeOperation = null
    inspectionInProgress.value = false
    comparisonError.value = page?.props?.flash?.error || comparisonError.value || 'Không thể đối chiếu bản sao lưu. Hãy thử lại.'
}

const inspectBackup = (backup) => router.post(backupRoute('inspect', backup.name), { operation_id: beginRestoreComparison(backup.name, 'Đang kiểm tra bản sao lưu') }, {
    preserveScroll: true,
    onSuccess: finishRestoreComparison,
})
const inspectCloudBackup = (connection, backup) => router.post(route('backups.cloud.inspect', { connection: connection.id }), { name: backup.name, operation_id: beginRestoreComparison(backup.name, 'Đang tải và kiểm tra bản sao lưu') }, {
    preserveScroll: true,
    onSuccess: finishRestoreComparison,
})
const selectBackupFile = (event) => {
    uploadForm.backup_file = event.target.files?.[0] || null
    selectedFileName.value = uploadForm.backup_file?.name || ''
}

const inspectUploadedFile = () => {
    if (!uploadForm.backup_file) return
    uploadForm.operation_id = beginRestoreComparison(selectedFileName.value || 'Bản sao lưu tải lên', 'Đang kiểm tra bản sao lưu tải lên')
    uploadForm.post(route('backups.import'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: (page) => {
            finishRestoreComparison(page)
            uploadForm.reset()
            selectedFileName.value = ''
        },
        onFinish: () => { uploadForm.progress = null },
    })
}

const restoreBackup = () => {
    const preview = restorePreview.value
    if (!preview?.summary || inspectionInProgress.value || comparisonError.value) return
    const warning = restoreForm.mode === 'replace'
        ? 'Thay toàn bộ cơ sở dữ liệu hiện tại bằng bản sao lưu? Hệ thống sẽ tự tạo một bản cứu hộ trước khi thực hiện.'
        : restoreForm.conflict_policy === 'use_backup'
            ? 'Gộp dữ liệu và ghi đè các dòng trùng bằng giá trị trong bản sao lưu?'
            : 'Gộp dữ liệu mới, giữ nguyên các dòng trùng đang có?'
    confirmBox.show({
        title: restoreForm.mode === 'replace' ? 'Thay toàn bộ dữ liệu?' : 'Gộp dữ liệu sao lưu?',
        message: warning,
        confirmText: restoreForm.mode === 'replace' ? 'Thay và khôi phục' : 'Gộp dữ liệu',
        onConfirm: () => {
            restoreForm.confirmed = true
            restoreForm.operation_id = startProgress('Đang khôi phục')
            closeRestorePreview()
            restoreForm.post(backupRoute('restore', preview.backup), {
                preserveScroll: true,
                onFinish: () => { restoreForm.confirmed = false },
            })
        },
    })
}

const formatSize = (size) => size < 1024 * 1024
    ? `${(size / 1024).toFixed(1)} KB`
    : `${(size / (1024 * 1024)).toFixed(2)} MB`

// Dữ liệu options cho FloatingSelect
const frequencyOptions = [
    { value: 'daily', label: 'Mỗi ngày' },
    { value: 'weekly', label: 'Mỗi tuần' },
    { value: 'monthly', label: 'Mỗi tháng' },
]

const weekdayOptions = [
    { value: 1, label: 'Thứ Hai' },
    { value: 2, label: 'Thứ Ba' },
    { value: 3, label: 'Thứ Tư' },
    { value: 4, label: 'Thứ Năm' },
    { value: 5, label: 'Thứ Sáu' },
    { value: 6, label: 'Thứ Bảy' },
    { value: 0, label: 'Chủ Nhật' },
]

const monthdayOptions = Array.from({ length: 31 }, (_, i) => ({
    value: i + 1,
    label: `Ngày ${i + 1}`
}))

const transientRestoreTableNames = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens']
const isTransientRestoreTable = (name) => transientRestoreTableNames.includes(String(name).toLowerCase())
const persistentRestoreTables = computed(() => Object.entries(restorePreview.value?.tables || {}).filter(([name]) => !isTransientRestoreTable(name)))
const persistentDataMismatchCount = computed(() => persistentRestoreTables.value.filter(([, table]) => table.data_matches === false).length)
const tablesOnlyInCurrent = computed(() => (restorePreview.value?.summary?.tables_missing_from_backup || []).filter((name) => !isTransientRestoreTable(name)))
const tablesOnlyInBackup = computed(() => (restorePreview.value?.summary?.tables_missing_from_current || []).filter((name) => !isTransientRestoreTable(name)))
const canMergeRestore = computed(() => Boolean(restorePreview.value?.summary?.schema_compatible && restorePreview.value?.summary?.new_tables === 0))
const restoreModeOptions = computed(() => [
    { value: 'merge', label: 'Gộp dữ liệu vào hệ thống hiện tại' },
    { value: 'replace', label: 'Thay toàn bộ cơ sở dữ liệu bằng bản sao lưu' },
].filter((option) => option.value !== 'merge' || canMergeRestore.value))
const hasRestoreMismatch = computed(() => {
    const summary = restorePreview.value?.summary || {}
    return persistentDataMismatchCount.value > 0
        || !canMergeRestore.value
        || tablesOnlyInCurrent.value.length > 0
        || tablesOnlyInBackup.value.length > 0
})
const restoreNoticeMessages = computed(() => {
    const summary = restorePreview.value?.summary || {}
    const messages = []
    if (restoreForm.mode === 'replace') messages.push('Thay toàn bộ dữ liệu; hệ thống tạo bản cứu hộ trước.')
    if (persistentDataMismatchCount.value > 0) messages.push(`Dữ liệu lệch ở ${persistentDataMismatchCount.value} bảng.`)
    if (!canMergeRestore.value) messages.push('Có bảng/cấu trúc không tương thích; chỉ thay toàn bộ.')
    else if (tablesOnlyInCurrent.value.length > 0) messages.push('Chế độ gộp sẽ giữ các bảng chỉ có trong hệ thống.')
    if (summary.primary_key_conflicts > 0) messages.push(`${summary.primary_key_conflicts} dòng trùng khóa.`)
    else if (summary.primary_key_conflicts === null) messages.push('Không xác định trước được số dòng trùng khóa.')
    if (restorePreview.value?.has_files) messages.push(`${restorePreview.value.files_count} tệp đính kèm sẽ được xử lý theo chế độ đã chọn.`)
    messages.push('Bỏ qua dòng dữ liệu tạm (cache, phiên, hàng đợi, mã đặt lại mật khẩu).')
    return messages
})

const conflictPolicyOptions = [
    { value: 'keep_current', label: 'Giữ nguyên dữ liệu hiện tại' },
    { value: 'use_backup', label: 'Ghi đè bằng dữ liệu bản sao lưu' },
]

// Trang vừa dựng lại sau khi kiểm tra xong (server chuyển hướng kèm kết quả): mở hộp đối chiếu khi mọi biến đã khai báo.
if (props.restore_preview) openRestorePreview(props.restore_preview)
</script>

<template>
    <div class="space-y-3">
        <Teleport to="body">
            <div v-if="progressVisible" class="fixed inset-0 z-[10020] flex items-start justify-center overflow-y-auto bg-slate-950/55 p-2 backdrop-blur-[2px] sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-live="polite" aria-label="Tiến trình xử lý sao lưu">
                <div class="flex max-h-[calc(100dvh-1rem)] w-full max-w-md flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white p-4 shadow-2xl sm:max-h-[calc(100dvh-2rem)] sm:p-6">
                    <div class="mb-3 flex shrink-0 items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-bold text-slate-800">{{ operationProgress.active ? operationProgress.title : operationProgress.state === 'failed' ? 'Thao tác thất bại' : operationProgress.state === 'partial' ? 'Hoàn tất một phần' : 'Đã hoàn tất' }}</p>
                            <p class="mt-1 text-sm text-slate-600">{{ operationProgress.message || 'Đang xử lý bản sao lưu…' }}</p>
                        </div>
                        <span class="shrink-0 rounded-full bg-emerald-50 px-2.5 py-1 text-sm font-bold tabular-nums text-emerald-700">{{ Math.round(progressPercent) }}%</span>
                    </div>
                    <div class="h-3 shrink-0 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="Math.round(progressPercent)" aria-valuemin="0" aria-valuemax="100" aria-label="Tiến trình xử lý">
                        <div class="h-full rounded-full bg-emerald-500 transition-[width] duration-300" :style="{ width: `${Math.max(3, progressPercent)}%` }"></div>
                    </div>
                    <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain pr-1">
                    <div v-if="operationProgress.steps?.length" class="mt-4 max-h-40 space-y-1 overflow-y-auto rounded-xl border border-slate-100 bg-slate-50 p-3">
                        <div v-for="(step, index) in [...operationProgress.steps].reverse().filter((step) => step.message !== operationProgress.message)" :key="`${index}-${step.message}`" class="flex gap-2 text-xs" :class="index === 0 ? 'font-semibold text-slate-800' : 'text-slate-500'">
                            <span class="w-10 shrink-0 tabular-nums text-slate-400">{{ step.percent }}%</span>
                            <span>{{ step.message }}</span>
                            <span class="ml-auto shrink-0 text-[10px] text-slate-400">{{ step.at }}</span>
                        </div>
                    </div>
                    <div v-if="operationProgress.report && !operationProgress.report.inspection" class="mt-4 rounded-xl border p-3" :class="operationProgress.state === 'failed' ? 'border-red-200 bg-red-50/70' : operationProgress.state === 'partial' ? 'border-amber-200 bg-amber-50/70' : 'border-emerald-200 bg-emerald-50/70'">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-sm font-bold" :class="operationProgress.state === 'failed' ? 'text-red-900' : operationProgress.state === 'partial' ? 'text-amber-900' : 'text-emerald-900'">{{ operationProgress.report.title }}</p>
                            <button type="button" class="shrink-0 text-xs font-bold underline underline-offset-2" :class="operationProgress.state === 'failed' ? 'text-red-800' : operationProgress.state === 'partial' ? 'text-amber-800' : 'text-emerald-800'" @click="showOperationReportDetails = !showOperationReportDetails">{{ showOperationReportDetails ? 'Ẩn chi tiết' : 'Xem chi tiết' }}</button>
                        </div>
                        <p v-if="operationProgress.report.database_tables !== undefined" class="mt-1 text-xs" :class="operationProgress.state === 'partial' ? 'text-amber-900' : 'text-emerald-900'">{{ operationProgress.report.database_tables }} bảng · {{ Number(operationProgress.report.database_rows || 0).toLocaleString() }} dòng · {{ operationProgress.report.uploaded_files }} tệp đính kèm <template v-if="operationProgress.report.file">· đã lưu cục bộ</template></p>
                        <p v-else-if="operationProgress.report.tables_cleared !== undefined" class="mt-1 text-xs text-emerald-900">Đã làm sạch {{ operationProgress.report.tables_cleared }} bảng, {{ Number(operationProgress.report.rows_cleared || 0).toLocaleString() }} dòng và {{ operationProgress.report.files_cleared }} tệp.</p>
                        <p v-else-if="operationProgress.report.mode" class="mt-1 text-xs text-emerald-900">{{ operationProgress.report.mode }} · {{ operationProgress.report.tables }} bảng · {{ Number(operationProgress.report.backup_rows || 0).toLocaleString() }} dòng trong bản sao lưu</p>
                        <dl v-if="showOperationReportDetails" class="mt-2 grid gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                            <template v-for="(value, key) in operationProgress.report" :key="key">
                                <template v-if="key !== 'title' && value !== null && !['table_details', 'table_results', 'files_report', 'uploaded_file_details', 'backup_file_details', 'cloud_failures'].includes(key)">
                                    <dt class="font-semibold text-emerald-800">{{ ({ mode: 'Phương thức', conflict_policy: 'Khi trùng', backup: 'Bản sao lưu', recovery_backup: 'Điểm phục hồi', rollback_status: 'Phục hồi khi lỗi', tables: 'Số bảng trong backup', backup_rows: 'Số dòng trong backup', current_rows_before: 'Số dòng hiện tại trước khi chạy', restored_rows: 'Số dòng sau khôi phục', database_tables: 'Số bảng', database_rows: 'Số dòng', uploaded_files: 'Tệp đính kèm', backup_files: 'Tệp trong bản sao lưu', backup_files_bytes: 'Dung lượng tệp trong backup', backup_files_omitted: 'Tệp chưa liệt kê do giới hạn', uploaded_file_details_omitted: 'Tệp backup chưa liệt kê', uploaded_bytes: 'Dung lượng tệp', referenced_images: 'Ảnh được dữ liệu tham chiếu', missing_referenced_images: 'Ảnh tham chiếu nhưng không có file', missing_referenced_image_examples: 'Ví dụ ảnh thiếu', image_warning: 'Cảnh báo ảnh', files_by_disk: 'Phân loại tệp', database: 'Cơ sở dữ liệu', files: 'Tệp', file: 'Tệp backup', size: 'Dung lượng backup', integrity: 'Kiểm tra', cloud_destinations: 'Đích đám mây', error: 'Lỗi', tables_cleared: 'Bảng đã làm sạch', rows_cleared: 'Bản ghi đã xóa', files_cleared: 'Tệp đã xóa', preserved: 'Được giữ lại', tables_missing_from_backup: 'Bảng hiện tại thiếu trong backup', tables_missing_from_current: 'Bảng backup không có hiện tại' })[key] || key }}</dt>
                                    <dd class="break-all text-emerald-950">{{ Array.isArray(value) ? (value.length ? value.join(', ') : 'Không có') : typeof value === 'object' ? Object.entries(value).map(([name, count]) => `${name}: ${count}`).join(' · ') : key === 'size' || key === 'uploaded_bytes' ? formatSize(value) : value }}</dd>
                                </template>
                            </template>
                        </dl>
                        <div v-if="showOperationReportDetails && operationProgress.report.cloud_failures?.length" class="mt-3 space-y-1 rounded-lg border border-amber-200 bg-white p-2 text-xs text-amber-950">
                            <p class="font-bold">Đích đám mây chưa nhận được bản sao lưu</p>
                            <p v-for="failure in operationProgress.report.cloud_failures" :key="`${failure.provider}-${failure.name}`"><strong>{{ failure.name }}</strong>: {{ formatCloudError(failure.error, failure.provider) }}</p>
                        </div>
                        <div v-if="showOperationReportDetails && operationProgress.report.table_details" class="mt-3 max-h-32 overflow-y-auto rounded-lg border border-emerald-200 bg-white p-2 text-[11px]">
                            <p class="mb-1 font-bold text-emerald-900">Dữ liệu trong backup theo bảng</p>
                            <div v-for="(rows, table) in operationProgress.report.table_details" :key="table" class="flex justify-between gap-3 py-0.5 text-emerald-900"><span>{{ table }}</span><span class="tabular-nums">{{ Number(rows).toLocaleString() }} dòng</span></div>
                        </div>
                        <div v-if="showOperationReportDetails && operationProgress.report.uploaded_file_details?.length" class="mt-3 max-h-32 overflow-y-auto rounded-lg border border-emerald-200 bg-white p-2 text-[11px]">
                            <p class="mb-1 font-bold text-emerald-900">Tệp đã đưa vào backup ({{ operationProgress.report.uploaded_files }})</p>
                            <div v-for="file in operationProgress.report.uploaded_file_details" :key="`${file.disk}/${file.path}`" class="flex justify-between gap-3 py-0.5 text-emerald-900"><span class="break-all">{{ file.disk }}/{{ file.path }}</span><span class="shrink-0">{{ formatSize(file.size) }}</span></div>
                            <p v-if="operationProgress.report.uploaded_file_details_omitted" class="mt-1 text-slate-500">Còn {{ operationProgress.report.uploaded_file_details_omitted }} tệp khác; tổng số và dung lượng đã được tính trong báo cáo.</p>
                        </div>
                        <div v-if="showOperationReportDetails && operationProgress.report.backup_file_details?.length" class="mt-3 max-h-32 overflow-y-auto rounded-lg border border-emerald-200 bg-white p-2 text-[11px]">
                            <p class="mb-1 font-bold text-emerald-900">Tệp có trong bản sao lưu</p>
                            <div v-for="file in operationProgress.report.backup_file_details" :key="file.path" class="flex justify-between gap-3 py-0.5 text-emerald-900"><span class="break-all">{{ file.path }}</span><span class="shrink-0">{{ formatSize(file.size) }}</span></div>
                            <p v-if="operationProgress.report.backup_files_omitted" class="mt-1 text-slate-500">Còn {{ operationProgress.report.backup_files_omitted }} tệp khác chưa liệt kê.</p>
                        </div>
                        <div v-if="showOperationReportDetails && operationProgress.report.table_results?.length" class="mt-3 max-h-32 overflow-y-auto rounded-lg border border-emerald-200 bg-white p-2 text-[11px]">
                            <p class="mb-1 font-bold text-emerald-900">Kết quả theo bảng</p>
                            <div v-for="item in operationProgress.report.table_results" :key="item.table" class="py-1 text-emerald-900"><strong>{{ item.table }}</strong><template v-if="item.rows_restored !== undefined"> · đã khôi phục {{ item.rows_restored }} dòng<template v-if="item.transient_data_skipped"> · bỏ qua {{ item.rows_in_backup }} dòng tạm</template></template><template v-else> · thêm {{ item.added }} · ghi đè {{ item.overwritten }} · giữ/không đổi {{ item.kept_or_unchanged }}<template v-if="item.skipped_transient"> · bỏ qua {{ item.skipped_transient }} dòng tạm</template></template></div>
                        </div>
                        <div v-if="showOperationReportDetails && operationProgress.report.files_report" class="mt-2 text-xs text-emerald-900">Tệp: thêm {{ operationProgress.report.files_report.added }}, ghi đè {{ operationProgress.report.files_report.overwritten }}, bỏ qua {{ operationProgress.report.files_report.skipped }}, xóa tệp cũ {{ operationProgress.report.files_report.deleted }}.</div>
                    </div>
                    </div>
                    <div v-if="!operationProgress.active" class="mt-3 flex shrink-0 justify-end border-t border-slate-100 pt-3">
                        <button type="button" class="h-10 min-w-24 rounded-xl bg-slate-900 px-5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-700" @click="dismissProgress">OK</button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- KHỐI QUẢN LÝ SAO LƯU TỔNG HỢP (GOM CHUNG THIẾT LẬP LỊCH VÀ SAO LƯU NGAY) -->
        <DataPanel class="p-3.5 sm:p-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600 ring-1 ring-emerald-500/20">
                        <HardDrive :size="20" />
                    </div>
                    <div>
                        <h2 class="text-base font-bold text-slate-800">Quản lý sao lưu hệ thống</h2>
                        <p class="text-xs text-slate-500">Tạo bản sao lưu thủ công hoặc thiết lập lịch tự động chạy qua Laravel Scheduler.</p>
                    </div>
                </div>
                <div class="flex justify-end">
                    <div v-if="schedule.last_run" class="flex items-center gap-1.5 text-xs font-medium text-slate-500 bg-white px-3 py-1.5 rounded-lg border border-slate-200/80 shadow-2xs">
                        <Clock :size="14" class="text-slate-400" />
                        <span>Lần chạy gần nhất: <strong class="text-slate-700">{{ schedule.last_run }}</strong></span>
                    </div>
                </div>
                
            </div>

            <!-- Nơi lưu bản sao lưu: chọn ổ đĩa / thư mục -->
            <div v-if="location" class="mt-4 rounded-xl border border-slate-200/80 bg-white p-3.5 sm:p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <HardDrive :size="16" class="text-slate-500" />
                        <h3 class="text-sm font-bold text-slate-800">Nơi lưu bản sao lưu</h3>
                    </div>
                    <p class="text-xs text-slate-500">
                        Đang lưu tại: <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-slate-700">{{ location.path }}</code>
                        <span v-if="location.free_bytes !== null"> · còn trống {{ formatDisk(location.free_bytes) }}<template v-if="location.total_bytes"> / {{ formatDisk(location.total_bytes) }}</template></span>
                    </p>
                </div>

                <div v-if="location.error" class="mt-2.5 flex items-start gap-2 rounded-lg bg-red-50 p-2.5 text-xs font-medium text-red-700 ring-1 ring-red-200/80">
                    <AlertTriangle :size="14" class="mt-0.5 shrink-0 text-red-500" />
                    <span>{{ location.error }}</span>
                </div>

                <div v-if="location.disks?.length" class="mt-3">
                    <p class="mb-1.5 text-xs font-semibold text-slate-600">Chọn ổ đĩa</p>
                    <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                        <button
                            v-for="disk in location.disks"
                            :key="disk.mount"
                            type="button"
                            class="rounded-lg border px-3 py-2 text-left transition-colors"
                            :class="locationForm.path === disk.suggested_path ? 'border-emerald-500 bg-emerald-50' : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50'"
                            @click="pickDisk(disk)"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-bold text-slate-800">{{ disk.label }}</span>
                                <span v-if="disk.is_system" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-700">Cùng ổ với website</span>
                            </div>
                            <p class="mt-0.5 text-[11px] text-slate-500">Còn trống {{ formatDisk(disk.free_bytes ?? 0) }} / {{ formatDisk(disk.total_bytes) }}</p>
                            <p class="mt-0.5 truncate font-mono text-[11px] text-slate-400" :title="disk.suggested_path">{{ disk.suggested_path }}</p>
                        </button>
                    </div>
                    <p class="mt-1.5 text-[11px] text-slate-400">Nên chọn ổ đĩa khác ổ chứa website: nếu ổ chính hỏng, bản sao lưu vẫn còn.</p>
                </div>

                <form class="mt-3" @submit.prevent="saveLocation">
                    <label class="mb-1 block text-xs font-semibold text-slate-600" for="backup-location-path">Hoặc nhập đường dẫn thư mục</label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input
                            id="backup-location-path"
                            v-model="locationForm.path"
                            type="text"
                            :placeholder="location.os === 'windows' ? 'D:\\QLBH-Backups' : '/mnt/data/qlbh-backups'"
                            class="h-10 min-w-[16rem] flex-1 rounded-lg border border-slate-200 bg-white px-3 font-mono text-xs text-slate-800 focus:border-emerald-500 focus:ring-emerald-500"
                            :disabled="locationForm.processing"
                            autocomplete="off"
                            spellcheck="false"
                        >
                        <button type="button" class="h-10 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-50" :disabled="locationChecking || locationForm.processing" @click="checkLocation">
                            {{ locationChecking ? 'Đang kiểm tra...' : 'Kiểm tra' }}
                        </button>
                        <button v-if="!location.is_default || locationForm.path" type="button" class="h-10 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600 hover:bg-slate-50" :disabled="locationForm.processing" @click="useDefaultLocation">
                            Dùng mặc định
                        </button>
                        <ActionButton type="submit" :disabled="locationForm.processing || !locationDirty" class="!bg-slate-900 hover:!bg-slate-800 !text-white h-10 px-5 font-semibold shadow-sm">
                            Lưu nơi sao lưu
                        </ActionButton>
                    </div>
                    <label class="mt-2 flex items-center gap-2 text-xs text-slate-600">
                        <input v-model="locationForm.move_existing" type="checkbox" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                        Chuyển các bản sao lưu đang có sang nơi mới
                    </label>
                    <p v-if="locationCheck" class="mt-2 text-xs font-medium" :class="locationCheck.ok ? 'text-emerald-700' : 'text-red-600'">
                        {{ locationCheck.message }}
                        <template v-if="locationCheck.ok && locationCheck.free_bytes">Còn trống {{ formatDisk(locationCheck.free_bytes) }}.</template>
                    </p>
                    <p v-if="locationForm.errors.path" class="mt-2 text-xs font-medium text-red-600">{{ locationForm.errors.path }}</p>
                    <p class="mt-2 text-[11px] text-slate-400">Để trống rồi lưu = dùng thư mục mặc định ({{ location.default_path }}). Ổ đĩa ngoài/USB phải được cắm sẵn khi sao lưu chạy.</p>
                </form>
            </div>

            <!-- Form Lịch sao lưu tự động -->
            <form class="mt-4" @submit.prevent="saveSchedule">
                <div class="flex flex-wrap items-center gap-3">
                    <ActionButton :disabled="scheduleForm.processing || operationProgress.active" class="!bg-emerald-600 hover:!bg-emerald-700 !text-white h-10 px-4 font-semibold shadow-sm transition-all shrink-0" @click="runBackup">
                        <DatabaseBackup :size="17" /> Sao lưu ngay
                    </ActionButton>
                    <label class="relative inline-flex h-10 items-center gap-2.5 rounded-xl border border-slate-200 bg-white px-3 cursor-pointer select-none">
                        <input v-model="scheduleForm.enabled" type="checkbox" class="sr-only peer" :disabled="scheduleForm.processing">
                        <span class="relative h-5 w-9 rounded-full bg-slate-300 transition-colors peer-checked:bg-emerald-600 after:absolute after:left-0.5 after:top-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:shadow after:transition-transform peer-checked:after:translate-x-4"></span>
                        <span class="text-xs font-semibold text-slate-700">Sao lưu tự động</span>
                    </label>
                    <template v-if="scheduleForm.enabled">
                        <div class="w-40">
                            <!-- Tần suất -->
                            <FloatingSelect
                                name="frequency"
                                v-model="scheduleForm.frequency"
                                label="Tần suất"
                                :options="frequencyOptions"
                                :disabled="scheduleForm.processing"
                            />
                        </div>
                        <div class="w-40">
                            <FloatingInput
                                name="time"
                                type="time"
                                v-model="scheduleForm.time"
                                label="Giờ chạy hàng ngày"
                                required
                                :disabled="scheduleForm.processing"
                            />
                        </div>
                        <div v-if="scheduleForm.frequency === 'weekly'" class="w-40">
                            <FloatingSelect
                                name="weekday"
                                v-model.number="scheduleForm.weekday"
                                label="Ngày trong tuần"
                                :options="weekdayOptions"
                                :disabled="scheduleForm.processing"
                            />
                        </div>
                        <div v-if="scheduleForm.frequency === 'monthly'" class="w-40">
                            <FloatingSelect
                                name="monthday"
                                v-model.number="scheduleForm.monthday"
                                label="Ngày trong tháng"
                                :options="monthdayOptions"
                                :disabled="scheduleForm.processing"
                            />
                        </div>
                        <ActionButton type="submit" :disabled="scheduleForm.processing || !scheduleDirty" class="!bg-slate-900 hover:!bg-slate-800 !text-white h-10 px-5 font-semibold shadow-sm">
                                <Play :size="15" /> Lưu cấu hình lịch
                        </ActionButton>
                    </template>
                </div>
            </form>

            <div v-if="schedule.last_error" class="mt-3 flex items-start gap-2.5 rounded-xl bg-red-50 p-3 text-xs font-medium text-red-700 ring-1 ring-red-200/80">
                <AlertTriangle :size="16" class="shrink-0 mt-0.5 text-red-500" />
                <span>Lần sao lưu gần nhất gặp lỗi: {{ schedule.last_error }}</span>
            </div>
        </DataPanel>

        <!-- Bản sao lưu trên đám mây (kết nối kho được thiết lập ở Cài đặt → Kho lưu trữ đám mây) -->
        <DataPanel class="p-3.5 sm:p-4">
            <button
                type="button"
                class="flex w-full items-center gap-3 text-left"
                :aria-expanded="showCloudStorage"
                aria-controls="cloud-backup-storage"
                @click="showCloudStorage = !showCloudStorage"
            >
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-sky-50 text-sky-700 ring-1 ring-sky-600/15"><Cloud :size="20" /></span>
                <span class="min-w-0 flex-1">
                    <span class="flex items-center gap-2 text-base font-bold text-slate-800">Bản sao lưu trên đám mây <span v-if="props.cloud_connections.length" class="rounded-full bg-sky-50 px-2 py-0.5 text-[10px] font-semibold text-sky-700">{{ props.cloud_connections.length }} kho</span></span>
                    <span class="mt-0.5 block text-xs text-slate-500">Xem và khôi phục từ các kho đã kết nối.</span>
                </span>
                <ChevronDown :size="18" class="shrink-0 text-slate-500 transition-transform duration-200" :class="showCloudStorage && 'rotate-180'" />
            </button>

            <div v-if="showCloudStorage" id="cloud-backup-storage" class="mt-4 space-y-3 border-t border-slate-100 pt-4">
                <div v-if="!props.cloud_connections.length" class="rounded-xl border border-dashed border-slate-300 bg-slate-50/60 px-4 py-5 text-center">
                    <p class="text-sm text-slate-600">Chưa kết nối kho đám mây nào.</p>
                    <button type="button" class="mt-2 inline-flex items-center gap-1.5 text-xs font-bold text-sky-700 hover:text-sky-900" @click="emit('manage-cloud')"><Link2 :size="14" /> Kết nối Google Drive / OneDrive</button>
                </div>
                <template v-else>
                    <div v-for="connection in props.cloud_connections" :key="connection.id" class="overflow-hidden rounded-xl border border-slate-200">
                        <div class="flex flex-wrap items-center justify-between gap-2 bg-white px-3 py-2.5">
                            <div class="flex min-w-0 items-center gap-2 text-sm font-bold text-slate-800"><Cloud :size="15" class="shrink-0 text-sky-700" /><span class="truncate">{{ connection.name }}</span> <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">{{ connection.provider === 'google_drive' ? 'Google Drive' : 'OneDrive' }}</span></div>
                            <span v-if="connection.error" class="text-[11px] text-red-600">{{ formatCloudError(connection.error, connection.provider) }}</span>
                        </div>
                        <div v-if="connection.backups?.length" class="max-h-56 space-y-1 overflow-y-auto border-t border-slate-100 bg-slate-50/60 p-2">
                            <div v-for="backup in connection.backups" :key="backup.name" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-white px-3 py-2">
                                <div class="min-w-0"><p class="break-all text-xs font-semibold text-slate-700">{{ backup.name }}</p><p class="text-[10px] text-slate-500">{{ formatSize(backup.size) }}<span v-if="backup.created_at"> · {{ backup.created_at }}</span></p></div>
                                <button type="button" class="shrink-0 rounded-lg bg-sky-50 px-2.5 py-1.5 text-xs font-semibold text-sky-700 hover:bg-sky-100" :disabled="operationProgress.active" @click="inspectCloudBackup(connection, backup)"><ScanSearch :size="13" class="mr-1 inline" />Kiểm tra & khôi phục</button>
                            </div>
                        </div>
                        <p v-else-if="!connection.error" class="border-t border-slate-100 px-3 py-2 text-xs text-slate-500">Chưa có bản sao lưu trên kho này.</p>
                    </div>
                    <button type="button" class="text-xs font-semibold text-sky-700 underline underline-offset-2 hover:text-sky-900" @click="emit('manage-cloud')">Quản lý kết nối kho</button>
                </template>
            </div>
        </DataPanel>

        <!-- Danh sách các bản sao lưu -->
        <DataPanel class="p-3.5 sm:p-4">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3 mb-3">
                <h2 class="text-base font-bold text-slate-800">Danh sách các bản sao lưu</h2>
                <span class="text-xs font-semibold text-slate-500 bg-slate-100 px-2.5 py-1 rounded-full">Tổng số: {{ backups.length }} tệp</span>
            </div>

            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <label class="text-xs font-semibold text-slate-600">Lọc theo tháng
                        <select v-model="backupMonth" class="ml-2 h-9 min-w-40 rounded-lg border-slate-300 py-1 pl-3 pr-8 text-xs focus:border-blue-500 focus:ring-blue-500">
                            <option value="">Tất cả các tháng</option>
                            <option v-for="month in backupMonths" :key="month" :value="month">Tháng {{ month.slice(5, 7) }}/{{ month.slice(0, 4) }}</option>
                        </select>
                    </label>
                    <label v-if="paginatedBackups.length" class="inline-flex h-9 items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600">
                        <input type="checkbox" class="rounded border-slate-300 text-blue-600 focus:ring-blue-500" :checked="currentPageSelected" @change="toggleCurrentPageSelection">
                        Chọn trang này
                    </label>
                </div>
                <button v-if="selectedBackupNames.length" type="button" class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-red-600 px-3 text-xs font-semibold text-white shadow-sm hover:bg-red-700 disabled:opacity-50" :disabled="operationProgress.active" @click="removeSelectedBackups">
                    <Trash2 :size="14" /> Xóa {{ selectedBackupNames.length }} tệp đã chọn
                </button>
            </div>

            <!-- Upload file ngoài -->
            <form class="mb-4 rounded-xl border border-dashed border-slate-300 bg-slate-50/70 p-3 sm:p-3.5 transition-colors hover:border-emerald-400" @submit.prevent="inspectUploadedFile">
                <div class="flex flex-col gap-2.5 sm:flex-row sm:items-center">
                    <div class="flex-1">
                        <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">Khôi phục từ tệp sao lưu bên ngoài (.zip)</label>
                        <input type="file" accept=".zip,application/zip" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-white file:px-3 file:py-1.5 file:text-xs file:font-bold file:text-slate-700 file:shadow-sm file:ring-1 file:ring-slate-200 hover:file:bg-slate-100 cursor-pointer" @change="selectBackupFile">
                        <span class="mt-1 block text-[11px] text-slate-500">{{ selectedFileName || 'Chọn tệp sao lưu chuẩn định dạng .zip từ máy tính (tối đa 512 MB).' }}</span>
                    </div>
                    <ActionButton type="submit" :disabled="!uploadForm.backup_file || uploadForm.processing" class="h-10 shrink-0 !bg-slate-800 hover:!bg-slate-900 !text-white px-4 text-xs font-semibold">
                        <Upload :size="15" /> {{ uploadForm.processing ? 'Đang tải lên...' : 'Tải lên & Đối chiếu' }}
                    </ActionButton>
                </div>
            </form>

            <!-- Table bản sao lưu -->
            <div v-if="paginatedBackups.length" class="divide-y divide-slate-100 rounded-xl border border-slate-200/80 overflow-hidden bg-white">
                <div v-for="backup in paginatedBackups" :key="backup.name" class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-3 transition-colors hover:bg-slate-50/80">
                    <div class="flex items-start gap-3">
                        <input type="checkbox" class="mt-3 rounded border-slate-300 text-blue-600 focus:ring-blue-500" :checked="selectedBackupNames.includes(backup.name)" :aria-label="`Chọn ${backup.name}`" @change="toggleBackupSelection(backup.name)">
                        <div class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600">
                            <FileArchive :size="18" />
                        </div>
                        <div>
                            <p class="font-bold text-sm text-slate-800 break-all">{{ backup.name }}</p>
                            <p class="mt-0.5 text-xs font-medium text-slate-500 flex items-center gap-2">
                                <span>{{ backup.created_at }}</span>
                                <span>•</span>
                                <span class="font-semibold text-slate-700">{{ formatSize(backup.size) }}</span>
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-1.5 self-end sm:self-auto shrink-0">
                        <button type="button" class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50/50 px-2.5 text-xs font-semibold text-blue-700 hover:bg-blue-100 transition-colors" @click="inspectBackup(backup)">
                            <ScanSearch :size="14" /> Kiểm tra & Khôi phục
                        </button>
                        <a :href="backupRoute('download', backup.name)" class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-700 hover:bg-slate-100 transition-colors">
                            <Download :size="14" /> Tải về
                        </a>
                        <button type="button" class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-red-200 bg-red-50/50 px-2.5 text-xs font-semibold text-red-600 hover:bg-red-100 transition-colors" @click="removeBackup(backup)">
                            <Trash2 :size="14" /> Xóa
                        </button>
                    </div>
                </div>
            </div>
            <div v-else class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 py-8 text-center">
                <DatabaseBackup class="mx-auto text-slate-300 mb-2" :size="32" />
                <p class="text-sm font-semibold text-slate-600">{{ backups.length ? 'Không có bản sao lưu trong tháng này' : 'Chưa có bản sao lưu nào' }}</p>
                <p v-if="!backups.length" class="text-xs text-slate-400 mt-1">Bấm nút "Sao lưu ngay" ở trên để khởi tạo bản sao lưu đầu tiên.</p>
            </div>

            <div v-if="filteredBackups.length > backupPageSize" class="mt-3 flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-slate-500">Trang {{ backupPage }} / {{ backupPageCount }} · {{ filteredBackups.length }} tệp</p>
                <div class="flex items-center gap-2">
                    <button type="button" class="h-8 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40" :disabled="backupPage <= 1" @click="backupPage -= 1">Trước</button>
                    <button type="button" class="h-8 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40" :disabled="backupPage >= backupPageCount" @click="backupPage += 1">Tiếp</button>
                </div>
            </div>

            <p class="mt-3 text-[11px] text-slate-400">Tệp sao lưu gốc được lưu trữ tại thư mục <code class="rounded bg-slate-100 px-1 py-0.5 text-slate-600 font-mono">{{ location?.path || 'storage/app/backups' }}</code>.</p>
        </DataPanel>

        <!-- Modal Đối chiếu & Khôi phục -->
        <Teleport to="body">
        <div v-if="showRestorePreview && restorePreview" class="fixed inset-0 z-[9990] flex items-center justify-center bg-slate-950/60 p-3 backdrop-blur-sm sm:p-6">
            <section class="flex max-h-[86dvh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-slate-900/10">
                <!-- Modal Header -->
                <header class="flex shrink-0 items-center justify-between border-b border-slate-200/80 bg-slate-50 px-4 py-3 sm:px-6">
                    <div class="flex items-center gap-3">
                        <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-blue-100 text-blue-700">
                            <ScanSearch :size="20" />
                        </div>
                        <div>
                            <h2 class="text-base font-bold text-slate-800">Đối chiếu dữ liệu trước khi khôi phục</h2>
                            <p class="text-xs font-medium text-slate-500 break-all">{{ restorePreview.backup }} · {{ restorePreview.created_at || 'Không xác định ngày tạo' }}</p>
                        </div>
                    </div>
                    <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-200/60 hover:text-slate-700 transition-colors" aria-label="Đóng" @click="closeRestorePreview">
                        <X :size="20" />
                    </button>
                </header>

                <div v-if="inspectionInProgress" class="shrink-0 border-b border-blue-100 bg-blue-50/70 px-4 py-3 sm:px-6">
                    <div class="flex items-center justify-between gap-3 text-xs">
                        <span class="font-semibold text-blue-900">{{ operationProgress.message || 'Đang bắt đầu đối chiếu…' }}</span>
                        <span class="shrink-0 font-bold tabular-nums text-blue-800">{{ Math.round(progressPercent) }}%</span>
                    </div>
                    <div class="mt-2 h-2 overflow-hidden rounded-full bg-blue-100" role="progressbar" :aria-valuenow="Math.round(progressPercent)" aria-valuemin="0" aria-valuemax="100" aria-label="Tiến trình đối chiếu">
                        <div class="h-full rounded-full bg-blue-600 transition-[width] duration-300" :style="{ width: `${Math.max(3, progressPercent)}%` }"></div>
                    </div>
                    <p class="mt-1.5 text-[11px] text-blue-800">Đã xử lý {{ sortedRestoreTables.filter((table) => table.status === 'completed').length }} / {{ operationProgress.report?.inspection?.total || '…' }} bảng</p>
                </div>

                <!-- Modal Body -->
                <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-4 sm:p-6 text-xs sm:text-sm">
                    <div v-if="comparisonError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-900" role="alert">
                        <p class="font-bold">Lỗi đối chiếu<span v-if="comparisonErrorLocation"> tại {{ comparisonErrorLocation.label }} (<code>{{ comparisonErrorLocation.name }}</code>)</span><span v-else-if="operationProgress.message"> · {{ operationProgress.message }}</span></p>
                        <p class="mt-1 break-words">{{ comparisonErrorDetails }}</p>
                    </div>
                    <div v-if="!inspectionInProgress && !comparisonError" class="rounded-lg border px-3 py-2 text-[11px] leading-5" :class="restoreForm.mode === 'replace' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-slate-200 bg-slate-50 text-slate-700'">
                        <strong>Lưu ý:</strong> {{ restoreNoticeMessages.join(' · ') }}
                        <details v-if="tablesOnlyInCurrent.length || tablesOnlyInBackup.length" class="mt-1">
                            <summary class="cursor-pointer font-semibold">Xem các bảng thiếu/thừa</summary>
                            <p v-if="tablesOnlyInCurrent.length" class="mt-1">Chỉ có trong hệ thống: {{ tablesOnlyInCurrent.join(', ') }}</p>
                            <p v-if="tablesOnlyInBackup.length" class="mt-1">Chỉ có trong backup: {{ tablesOnlyInBackup.join(', ') }}</p>
                        </details>
                    </div>
                    <div v-if="!inspectionInProgress && !comparisonError" class="space-y-2 border border-slate-200 rounded-xl bg-white p-3">
                        <p class="text-xs font-bold text-slate-700">{{ hasRestoreMismatch ? 'Chọn cách xử lý các bảng hoặc dữ liệu không khớp' : 'Cách khôi phục' }}</p>
                        <template v-if="hasRestoreMismatch">
                            <div class="grid gap-2 sm:grid-cols-3">
                                <button type="button" :disabled="!canMergeRestore" class="rounded-lg border p-2.5 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-45" :class="restoreForm.mode === 'merge' && restoreForm.conflict_policy === 'keep_current' ? 'border-blue-500 bg-blue-50 ring-1 ring-blue-200' : 'border-slate-200 hover:border-slate-300'" @click="restoreForm.mode = 'merge'; restoreForm.conflict_policy = 'keep_current'">
                                    <span class="block text-xs font-bold text-slate-800">Gộp, giữ dữ liệu hiện tại</span>
                                    <span class="mt-1 block text-[11px] leading-4 text-slate-500">Dòng trùng được giữ nguyên.</span>
                                </button>
                                <button type="button" :disabled="!canMergeRestore" class="rounded-lg border p-2.5 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-45" :class="restoreForm.mode === 'merge' && restoreForm.conflict_policy === 'use_backup' ? 'border-blue-500 bg-blue-50 ring-1 ring-blue-200' : 'border-slate-200 hover:border-slate-300'" @click="restoreForm.mode = 'merge'; restoreForm.conflict_policy = 'use_backup'">
                                    <span class="block text-xs font-bold text-slate-800">Gộp, dùng dữ liệu backup</span>
                                    <span class="mt-1 block text-[11px] leading-4 text-slate-500">Dòng trùng lấy từ bản sao lưu.</span>
                                </button>
                                <button type="button" class="rounded-lg border p-2.5 text-left transition-colors" :class="restoreForm.mode === 'replace' ? 'border-red-400 bg-red-50 ring-1 ring-red-200' : 'border-slate-200 hover:border-slate-300'" @click="restoreForm.mode = 'replace'">
                                    <span class="block text-xs font-bold text-slate-800">Thay toàn bộ bằng backup</span>
                                    <span class="mt-1 block text-[11px] leading-4 text-slate-500">Thay dữ liệu hiện tại hoàn toàn.</span>
                                </button>
                            </div>
                            <p v-if="!canMergeRestore" class="text-[11px] text-amber-700">Cấu trúc bảng không tương thích nên chỉ có thể thay toàn bộ dữ liệu.</p>
                        </template>
                        <div v-else class="grid gap-3 sm:grid-cols-2">
                            <FloatingSelect name="restore_mode" v-model="restoreForm.mode" label="Phương thức khôi phục" :options="restoreModeOptions" />
                            <FloatingSelect v-if="restoreForm.mode === 'merge'" name="conflict_policy" v-model="restoreForm.conflict_policy" label="Xử lý khi bị trùng dữ liệu" :options="conflictPolicyOptions" />
                        </div>
                    </div>
                    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-3 py-2.5">
                            <div>
                                <h3 class="text-xs font-bold text-slate-800">{{ inspectionInProgress ? 'Đối chiếu dữ liệu theo từng bảng' : 'Bảng đối chiếu dữ liệu' }}</h3>
                                <p class="mt-0.5 text-[11px] text-slate-500">{{ sortedRestoreTables.length }} bảng đã hiển thị · mỗi bảng cập nhật ngay khi xử lý xong</p>
                            </div>
                            <span v-if="inspectionInProgress" class="rounded-full bg-blue-100 px-2.5 py-1 text-[10px] font-bold text-blue-800">ĐANG CHẠY</span>
                            <span v-else-if="!comparisonError" class="rounded-full bg-emerald-100 px-2.5 py-1 text-[10px] font-bold text-emerald-800">ĐÃ ĐỐI CHIẾU</span>
                        </div>
                        <div class="max-h-[38dvh] overflow-auto">
                            <table class="m-cards app-data-table w-full min-w-[720px] table-fixed border-collapse text-left text-xs">
                                <thead class="sticky top-0 z-10 bg-slate-50 text-[10px] font-bold tracking-wide text-slate-600">
                                    <tr>
                                        <th class="w-[24%] border border-slate-200 px-1.5 py-2"><button type="button" class="flex items-center gap-1 text-left" @click="sortRestoreTablesBy('name')">Tên tiếng Việt / bảng <span class="text-slate-400">{{ restoreSortBy === 'name' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                        <th class="w-[11%] whitespace-nowrap border border-slate-200 px-1.5 py-2 text-right"><button type="button" @click="sortRestoreTablesBy('backup_rows')">Dòng backup <span class="text-slate-400">{{ restoreSortBy === 'backup_rows' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                        <th class="w-[12%] whitespace-nowrap border border-slate-200 px-1.5 py-2 text-right"><button type="button" @click="sortRestoreTablesBy('current_rows')">Dòng hiện tại <span class="text-slate-400">{{ restoreSortBy === 'current_rows' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                        <th class="w-[10%] whitespace-nowrap border border-slate-200 px-1.5 py-2 text-right"><button type="button" @click="sortRestoreTablesBy('difference')">Chênh lệch <span class="text-slate-400">{{ restoreSortBy === 'difference' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                        <th class="w-[12%] whitespace-nowrap border border-slate-200 px-1.5 py-2"><button type="button" @click="sortRestoreTablesBy('schema')">Cấu trúc <span class="text-slate-400">{{ restoreSortBy === 'schema' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                        <th class="w-[17%] whitespace-nowrap border border-slate-200 px-1.5 py-2"><button type="button" @click="sortRestoreTablesBy('data')">Đối chiếu dữ liệu <span class="text-slate-400">{{ restoreSortBy === 'data' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                        <th class="w-[14%] whitespace-nowrap border border-slate-200 px-1.5 py-2"><button type="button" @click="sortRestoreTablesBy('conflicts')">Khóa trùng <span class="text-slate-400">{{ restoreSortBy === 'conflicts' ? (restoreSortDirection === 'asc' ? '↑' : '↓') : '↕' }}</span></button></th>
                                    </tr>
                                </thead>
                                <tbody class="font-medium">
                                    <tr v-for="table in sortedRestoreTables" :key="table.name" :class="table.status === 'checking' ? 'bg-blue-50/70' : 'hover:bg-slate-50/60'">
                                        <td class="border border-slate-200 px-1.5 py-1.5">
                                            <span class="block font-semibold leading-4 text-slate-800">{{ tableLabel(table.name) }}</span>
                                            <code class="mt-0.5 block text-[10px] text-slate-400">{{ table.name }}</code>
                                            <span v-if="isTransientRestoreTable(table.name)" class="mt-0.5 inline-block rounded bg-slate-100 px-1 py-0.5 text-[9px] font-semibold text-slate-500">Dữ liệu tạm sẽ bỏ qua</span>
                                        </td>
                                        <td class="whitespace-nowrap border border-slate-200 px-1.5 py-1.5 text-right tabular-nums text-slate-600">{{ Number(table.backup_rows || 0).toLocaleString() }}</td>
                                        <td class="whitespace-nowrap border border-slate-200 px-1.5 py-1.5 text-right tabular-nums text-slate-600">{{ Number(table.current_rows || 0).toLocaleString() }}</td>
                                        <td class="whitespace-nowrap border border-slate-200 px-1.5 py-1.5 text-right tabular-nums" :class="Number(table.backup_rows || 0) !== Number(table.current_rows || 0) ? 'font-bold text-amber-700' : 'text-slate-500'">{{ Number(table.backup_rows || 0) - Number(table.current_rows || 0) }}</td>
                                        <td class="whitespace-nowrap border border-slate-200 px-1.5 py-1.5" :class="table.schema_compatible ? 'font-semibold text-emerald-700' : 'font-semibold text-amber-700'">{{ table.schema_compatible ? 'Tương thích' : inspectionInProgress && table.status === 'checking' ? 'Đang kiểm tra' : 'Khác cấu trúc' }}</td>
                                        <td class="whitespace-nowrap border border-slate-200 px-1.5 py-1.5" :class="table.status === 'checking' ? 'font-semibold text-blue-700' : table.data_matches || isTransientRestoreTable(table.name) ? 'font-semibold text-slate-500' : 'font-semibold text-amber-700'">{{ table.status === 'checking' ? 'Đang đối chiếu…' : isTransientRestoreTable(table.name) ? 'Bỏ qua dữ liệu tạm' : table.data_matches ? 'Khớp' : comparisonError ? 'Chưa hoàn tất' : 'Có khác biệt' }}</td>
                                        <td class="whitespace-nowrap border border-slate-200 px-1.5 py-1.5 text-slate-500">{{ isTransientRestoreTable(table.name) ? 'Bỏ qua' : table.primary_key_conflicts ?? (inspectionInProgress ? 'Đang chờ' : 'Không xác định') }}</td>
                                    </tr>
                                    <tr v-if="inspectionInProgress && !sortedRestoreTables.length"><td colspan="7" class="px-3 py-8 text-center text-slate-500">Đang đọc danh sách bảng trong bản sao lưu…</td></tr>
                                    <tr v-else-if="!sortedRestoreTables.length && !comparisonError"><td colspan="7" class="px-3 py-8 text-center text-slate-500">Không có dữ liệu bảng để hiển thị.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                    <template v-if="!inspectionInProgress && !comparisonError">
                    <details v-if="restorePreview.files?.length" class="rounded-lg border border-slate-200 bg-white p-2.5">
                            <summary class="cursor-pointer text-xs font-bold text-slate-700">Xem danh sách tệp đính kèm</summary>
                        <div class="mt-2 max-h-32 space-y-1 overflow-y-auto text-[11px] text-slate-600">
                            <div v-for="file in restorePreview.files" :key="file.path" class="flex justify-between gap-3"><span class="break-all">{{ file.path }}</span><span class="shrink-0">{{ formatSize(file.size) }}</span></div>
                                <p v-if="restorePreview.files_omitted" class="text-slate-500">Còn {{ restorePreview.files_omitted }} tệp khác chưa liệt kê.</p>
                        </div>
                    </details>

                    </template>

                </div>

                <!-- Modal Footer -->
                <footer class="flex items-center justify-end gap-2 border-t border-slate-200 bg-slate-50 px-4 py-3 sm:px-6">
                    <button type="button" class="h-9 rounded-xl border border-slate-300 bg-white px-4 text-xs font-semibold text-slate-700 hover:bg-slate-100 transition-colors" @click="closeRestorePreview">
                        Hủy bỏ
                    </button>
                    <button type="button" :disabled="restoreForm.processing || inspectionInProgress || Boolean(comparisonError) || !restorePreview.summary" class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-blue-600 px-4 text-xs font-bold text-white shadow-sm hover:bg-blue-700 disabled:opacity-50 transition-colors" @click="restoreBackup">
                        <RotateCcw :size="15" /> {{ inspectionInProgress ? 'Đang đối chiếu...' : restoreForm.processing ? 'Đang khôi phục...' : 'Thực hiện khôi phục' }}
                    </button>
                </footer>
            </section>
        </div>
        </Teleport>
    </div>
</template>
