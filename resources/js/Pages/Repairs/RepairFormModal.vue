<script setup>
import { readStableFile } from '@/utils/compressProductImage'
import { ref, watch, computed, onMounted, onUnmounted, nextTick } from 'vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import debounce from '@/utils/debounce'
import { closeModal, openModal } from '@/Stores/modal';
import RepairPaymentModal from './RepairPaymentModal.vue';

import BarcodeCameraButton from '@/Components/BarcodeCameraButton.vue';
import CustomerIdCardScanner from '@/Components/CustomerIdCardScanner.vue';
import PatternLock from '@/Components/PatternLock.vue';
import FloatingInput from '@/Components/UI/FloatingInput.vue';
import FloatingSelect from '@/Components/UI/FloatingSelect.vue';
import BaseModal from '@/Components/UI/BaseModal.vue';
import ActionButton from '@/Components/UI/ActionButton.vue';
import RepairProgressModal from './RepairProgressModal.vue';
import RepairStatusProgress from './RepairStatusProgress.vue';
import { toast } from 'vue-sonner';
import { formatDate } from '@/utils/format';
import { imageUrl } from '@/utils/imageUrl';
import { Barcode, History, KeyRound, Search, ShieldAlert, Smartphone, Trash2, UserRound } from 'lucide-vue-next';

const emit = defineEmits(['close', 'updated']);
const props = defineProps({ initialRepair: { type: Object, default: null }, startAt: { type: String, default: 'repair' }, prefillImei: { type: String, default: '' }, tradeAdjustmentId: { type: [Number, String], default: null }, modalId: { type: Number, default: null } });
const step = ref(props.initialRepair ? props.startAt : 'intake');
const createdRepair = ref(props.initialRepair || null);
const progressModalRef = ref(null);
// Đóng quy trình sửa trước rồi mới mở thanh toán: kho modal chỉ hiển thị cái trên cùng, và cách này
// chạy giống nhau dù mở từ trang Sửa chữa hay từ nút "Nhận máy sửa" ở bất kỳ trang nào.
const openRepairPayment = (repair) => {
    emit('updated');
    closeRepairModal();
    openModal(RepairPaymentModal, { props: { repair } });
};
const progressRevision = ref(0);
const onReopened = (repair) => {
    createdRepair.value = repair;
    workflowStage.value = 'progress';
    progressRevision.value += 1; // dựng lại bước sửa để nạp linh kiện đã hoàn kho
    emit('updated');
};
const onHistoryEdited = (repair) => {
    createdRepair.value = repair;
    emit('updated');
};

const closeRepairModal = () => {
    if (props.modalId !== null) {
        closeModal(props.modalId);
        return;
    }
    emit('close');
};
const handleModalClose = () => {
    if (lightboxImage.value) {
        lightboxImage.value = null;
        return;
    }
    if (photoCameraOpen.value) {
        stopPhotoCamera();
        return;
    }
    if (progressModalRef.value?.credentialsModalOpen || progressModalRef.value?.historyModalOpen || progressModalRef.value?.imageViewerOpen || progressModalRef.value?.cameraOpen) return;
    closeRepairModal();
};
const workflowStage = ref('progress');
const canOpenComplete = computed(() => createdRepair.value?.status === 'repairing'
    && (workflowStage.value === 'complete' || createdRepair.value?.waiting_mode === 'repair_now'));
const initial = props.initialRepair;
const searchLookupRef = ref(null);
const issueLookupRef = ref(null);
const securityExpanded = ref(Boolean(initial?.screen_password || initial?.screen_pattern || initial?.account_type || initial?.account_email || initial?.account_password));
const customerInfoExpanded = ref(false);
const deviceInfoExpanded = ref(false);
const credentialsLoading = ref(Boolean(props.initialRepair?.id));
const credentialsLoadFailed = ref(false);
const lightboxImage = ref(null);

const form = useForm({
    trade_adjustment_id: props.tradeAdjustmentId ? Number(props.tradeAdjustmentId) : null,
    customer_id: initial?.customer?.id || null,
    customer_conflict_action: '',
    customer_name: initial?.customer?.name || '',
    customer_phone: initial?.customer?.phone || '',
    contact_phone: initial?.contact_phone || '',
    identity_card: initial?.customer?.identity_card || '',
    warranty_source_type: initial?.warranty_source_type || '',
    warranty_source_id: initial?.warranty_source_id || null,
    device_name: initial?.device_name || '',
    model: initial?.model || '',
    imei: initial?.imei || '',
    screen_password: initial?.screen_password || '',
    screen_pattern: initial?.screen_pattern || '',
    screen_lock_type: initial?.screen_lock_type || '',
    account_type: initial?.account_type || '',
    account_email: initial?.account_email || '',
    account_password: initial?.account_password || '',
    issue: Array.isArray(initial?.issue) ? [...initial.issue] : [],
    repair_request: initial?.repair_request || '',
    estimated_cost: initial?.estimated_cost ?? '',
    accessories: Array.isArray(initial?.accessories) ? [...initial.accessories] : [],
    note: initial?.note || '',
    images: [],
});

/*
|--------------------------------------------------------------------------
| Khách hàng & Tìm kiếm
|--------------------------------------------------------------------------
*/
const selectedCustomer = ref(initial?.customer ? {
    id: initial.customer.id,
    full_name: initial.customer.name,
    phone: initial.customer.phone,
    cccd: initial.customer.identity_card,
    debt_balance: initial.customer.debt_balance,
} : null);
const customerPhoneConflict = ref(null);
const customerConflictChecking = ref(false);
const searchQuery = ref('');
const customerDeviceSuggestions = ref([]);
// Mọi máy của khách (đã sửa, đã lưu, đã mua), mỗi IMEI/tên chỉ hiện một lần; phiếu sửa được ưu tiên.
const uniqueDevices = (devices) => {
    const seen = new Map();
    devices.forEach((device) => {
        const key = String(device.imei || device.serial || device.device_name || '').trim().toLocaleLowerCase();
        if (!seen.has(key)) seen.set(key, device);
    });
    return [...seen.values()];
};
const ownedCustomerDevices = computed(() => uniqueDevices(customerDeviceSuggestions.value));
const customerDeviceLoading = ref(false);
const selectedDevice = ref(initial ? { name: initial.device_name, imei: initial.imei, source: 'Phiếu hiện tại' } : null);
const isNewDevice = ref(false);
const selectedWarranty = ref(initial?.warranty_source_type ? {
    source_type: initial.warranty_source_type,
    source_id: initial.warranty_source_id,
    expires_at: initial.warranty_expires_at,
    active: initial.warranty_status === 'eligible',
    invoice_code: initial.warranty_source_type,
} : null);
let customerDeviceRequest = 0;

const displayWarrantyDate = (value) => value ? formatDate(value) : 'Không có hạn';
const customerHeaderTitle = computed(() => {
    const name = String(form.customer_name || '').trim();
    const phone = String(form.customer_phone || '').trim();
    return !customerInfoExpanded.value && name && phone && selectedCustomer.value
        ? `${name} · ${phone}`
        : '♙ Thông tin khách hàng';
});
const deviceHeaderTitle = computed(() => {
    const name = String(form.device_name || '').trim();
    const imei = String(form.imei || '').trim();
    if (deviceInfoExpanded.value || !name || !imei || !selectedDevice.value) return '▣ Thông tin thiết bị';
    const warranty = selectedWarranty.value?.expires_at
        ? ` · BH đến ${displayWarrantyDate(selectedWarranty.value.expires_at)}`
        : '';
    return `${name} · IMEI ${imei}${warranty}`;
});

const warrantyForDeviceSuggestion = (item) => {
    const customerId = Number(form.customer_id || selectedCustomer.value?.id || 0);
    if (!customerId) return null;
    const identifier = String(item.imei || '').trim().toLocaleLowerCase();
    if (!identifier) return null;
    const matches = customerDeviceSuggestions.value.filter((device) =>
        [device.imei, device.serial]
            .filter(Boolean)
            .some((value) => String(value).trim().toLocaleLowerCase() === identifier)
    );
    const customerWarranty = matches.find((device) =>
        device.warranty?.active && !device.warranty?.voided_at && device.warranty?.expires_at
    )?.warranty;
    if (customerWarranty) return { status: 'active', warranty: customerWarranty };

    const catalogWarranty = item.warranty;
    const warrantyOwnerId = catalogWarranty?.sale_customer_id ?? catalogWarranty?.source_customer_id;
    if (
        warrantyOwnerId
        && Number(warrantyOwnerId) === customerId
        && catalogWarranty?.active
        && !catalogWarranty?.voided_at
        && catalogWarranty?.expires_at
    ) {
        return { status: 'active', warranty: catalogWarranty };
    }
    return null;
};

const typedImeiWarranty = computed(() => {
    if (!form.customer_id) return null;
    const identifier = deviceSearchQuery.value.trim();
    if (!identifier || /\s/.test(identifier)) return null;
    const matchingCatalogDevices = deviceSuggestions.value.filter((device) =>
        String(device.imei || '').trim().toLocaleLowerCase() === identifier.toLocaleLowerCase()
    );
    const catalogMatch = matchingCatalogDevices.find((device) => device.warranty) || matchingCatalogDevices[0];
    if (catalogMatch?.warranty) return warrantyForDeviceSuggestion(catalogMatch);
    if (identifier.length < 8) return null;
    return warrantyForDeviceSuggestion({ imei: identifier });
});

const isSelectedCustomerActiveWarranty = (purchaser) =>
    Number(form.customer_id || 0) === Number(purchaser?.id || 0)
    && Boolean(purchaser?.warranty_active)
    && Boolean(purchaser?.warranty_expires_at)
    && !purchaser?.warranty_voided_at;

const loadCustomerDeviceSuggestions = async (customerId) => {
    const requestId = ++customerDeviceRequest;
    customerDeviceSuggestions.value = [];
    if (!customerId) {
        customerDeviceLoading.value = false;
        return [];
    }
    customerDeviceLoading.value = true;
    try {
        const { data } = await axios.get(route('repairs.customer-devices', customerId));
        const devices = data.devices || [];
        if (requestId === customerDeviceRequest) customerDeviceSuggestions.value = devices;
        return devices;
    } catch {
        if (requestId === customerDeviceRequest) customerDeviceSuggestions.value = [];
        return [];
    } finally {
        if (requestId === customerDeviceRequest) customerDeviceLoading.value = false;
    }
};

const onSelectCustomer = (customer) => {
    form.customer_conflict_action = '';
    if (!customer) {
        selectedCustomer.value = null;
        form.customer_id = null;
        return loadCustomerDeviceSuggestions(null);
    }
    const existingDevice = selectedDevice.value;
    customerInfoExpanded.value = !(String(customer.phone || customer.customer_phone || '').trim());
    deviceInfoExpanded.value = !existingDevice;
    selectedCustomer.value = customer;
    form.customer_id = customer.id || null;
    form.customer_name = customer.full_name || customer.customer_name || customer.name || '';
    form.customer_phone = customer.phone || customer.customer_phone || '';
    form.identity_card = customer.cccd || customer.identity_card || '';
    form.contact_phone = customer.contact_phone || form.customer_phone || '';
    searchQuery.value = '';
    deviceSearchQuery.value = '';
    // Keep the lookup focused so typing again immediately reopens suggestions.
    deviceFocused.value = true;
    const historyPromise = loadCustomerDeviceSuggestions(customer.id);
    if (!existingDevice) {
        return historyPromise;
    }

    return historyPromise.then(async (history) => {
        const identifier = String(existingDevice.imei || existingDevice.serial || '').trim().toLocaleLowerCase();
        const matchingHistory = history.find((candidate) =>
            [candidate.imei, candidate.serial]
                .filter(Boolean)
                .some((value) => String(value).trim().toLocaleLowerCase() === identifier)
        );
        if (matchingHistory) {
            await applyDeviceSelection({
                ...existingDevice,
                name: existingDevice.name || matchingHistory.device_name,
                imei: existingDevice.imei || existingDevice.serial,
                customer,
                device_data: matchingHistory,
                warranty: matchingHistory.warranty || null,
            });
        } else {
            // A different customer may bring this device in; never carry another customer's saved credentials over.
            form.screen_password = '';
            form.screen_pattern = '';
            form.screen_lock_type = '';
            form.account_type = '';
            form.account_email = '';
            form.account_password = '';
            lockType.value = '';
            existingDevice.customer = customer;
            existingDevice.device_data = {};
            existingDevice.warranty = null;
            selectedDevice.value = { ...existingDevice };
            selectedWarranty.value = null;
            form.warranty_source_type = '';
            form.warranty_source_id = null;
        }
        return history;
    });
};

const applyScannedCustomerIdentity = (details) => {
    customerInfoExpanded.value = true;
    deviceInfoExpanded.value = true;
    selectedCustomer.value = null;
    form.customer_id = null;
    form.customer_name = details.full_name || form.customer_name;
    form.identity_card = details.cccd || '';
    form.customer_phone = details.phone || form.customer_phone;
    form.contact_phone = form.customer_phone;
    // Search the customer directory by the scanned ID so staff can select an existing profile.
    searchQuery.value = details.cccd || '';
};

const clearCustomer = () => {
    form.customer_conflict_action = '';
    selectedCustomer.value = null;
    searchQuery.value = '';
    form.customer_id = null;
    form.customer_name = '';
    form.customer_phone = '';
    form.contact_phone = '';
    form.identity_card = '';
    selectedWarranty.value = null;
    form.warranty_source_type = '';
    form.warranty_source_id = null;
    loadCustomerDeviceSuggestions(null);
};

const useNewCustomer = () => {
    const name = searchQuery.value.trim();
    if (!name) return;
    customerInfoExpanded.value = true;
    deviceInfoExpanded.value = true;
    selectedCustomer.value = { id: null, full_name: name, phone: '', cccd: '', debt_balance: 0, is_new: true };
    form.customer_id = null;
    form.customer_conflict_action = '';
    form.customer_name = name;
    form.customer_phone = '';
    form.contact_phone = '';
    form.identity_card = '';
    searchQuery.value = '';
    deviceSearchQuery.value = '';
    customerDeviceSuggestions.value = [];
    // The popup closes because the query is cleared, while the input remains reusable.
    deviceFocused.value = true;
};

/*
|--------------------------------------------------------------------------
| Trạng thái Bảo mật (Ẩn/Hiện)
|--------------------------------------------------------------------------
*/
const lockType = ref(form.screen_pattern ? 'pattern' : (form.screen_lock_type || (form.screen_password ? 'password' : '')));
const lockTypeOptions = [
    { value: 'pin', label: 'Mã PIN' },
    { value: 'password', label: 'Mật khẩu' },
    { value: 'pattern', label: 'Mẫu hình' },
];

watch(lockType, (value) => {
    if (applyingHistoryDevice.value) return;
    form.screen_lock_type = value || '';
    if (value !== 'pattern') form.screen_pattern = '';
    if (!['pin', 'password'].includes(value)) form.screen_password = '';
});
watch(() => form.account_type, (value) => {
    if (!value && !applyingHistoryDevice.value) {
        form.account_email = '';
        form.account_password = '';
    }
});

const applyingHistoryDevice = ref(false);

// Gợi ý mật khẩu/tài khoản khách đã để lại lúc mua máy (theo IMEI/Serial) để phục vụ sửa chữa.
const saleCredentialHint = ref(null);
let saleCredentialTimer = null;
let saleCredentialSeq = 0;
watch(() => form.imei, (value) => {
    clearTimeout(saleCredentialTimer);
    saleCredentialHint.value = null;
    const code = String(value || '').trim();
    if (code.length < 5) return;
    saleCredentialTimer = setTimeout(async () => {
        const seq = ++saleCredentialSeq;
        try {
            const { data } = await axios.get(route('repairs.sale-credentials'), { params: { code } });
            if (seq === saleCredentialSeq && data?.found) saleCredentialHint.value = data;
        } catch (e) {
            // Không có quyền hoặc lỗi mạng: bỏ qua gợi ý.
        }
    }, 500);
});
const applySaleCredentialHint = async () => {
    const hint = saleCredentialHint.value;
    if (!hint) return;
    applyingHistoryDevice.value = true;
    if (hint.screen_lock_type === 'pattern' && hint.screen_pattern) {
        lockType.value = 'pattern';
        form.screen_lock_type = 'pattern';
        form.screen_pattern = hint.screen_pattern;
        form.screen_password = '';
    } else if (hint.screen_password) {
        const type = hint.screen_lock_type === 'pin' ? 'pin' : 'password';
        lockType.value = type;
        form.screen_lock_type = type;
        form.screen_password = hint.screen_password;
        form.screen_pattern = '';
    }
    if (hint.account_email || hint.account_password) {
        // Phải chọn loại tài khoản thì ô email/mật khẩu mới hiện; không biết loại thì để "Khác".
        if (!form.account_type) form.account_type = 'other';
        form.account_email = hint.account_email || '';
        form.account_password = hint.account_password || '';
    }
    securityExpanded.value = true;
    saleCredentialHint.value = null;
    await nextTick();
    applyingHistoryDevice.value = false;
};
let credentialRequest = 0;
const applyDeviceSelection = async (device) => {
    const name = device.name || device.device_name || '';
    const imei = device.imei || device.serial || '';
    customerInfoExpanded.value = !String(form.customer_phone || '').trim();
    deviceInfoExpanded.value = !(String(name).trim() && String(imei).trim());
    applyingHistoryDevice.value = true;
    if (device.customer?.id && Number(device.customer.id) !== Number(form.customer_id)) {
        onSelectCustomer(device.customer);
    }
    if (selectedDevice.value && (String(selectedDevice.value.imei || '').toLowerCase() !== String(imei || '').toLowerCase() || String(selectedDevice.value.name || selectedDevice.value.device_name || '').toLowerCase() !== String(name || '').toLowerCase())) {
        clearImagePreviews();
    }
    const details = device.device_data || device;
    const requestId = ++credentialRequest;
    selectedDevice.value = { ...device, name, imei, source: device.source };
    isNewDevice.value = false;
    deviceSearchQuery.value = '';
    form.device_name = name;
    form.model = device.model || device.device_data?.model || '';
    form.imei = imei;
    form.screen_password = '';
    form.screen_pattern = '';
    form.screen_lock_type = '';
    form.account_type = '';
    form.account_email = '';
    form.account_password = '';
    form.issue = Array.isArray(details.issue) ? [...details.issue] : (details.issue ? [details.issue] : []);
    form.repair_request = details.repair_request || '';
    form.accessories = Array.isArray(details.accessories) ? [...details.accessories] : [];
    form.estimated_cost = details.estimated_cost || '';
    form.note = details.note || '';
    securityExpanded.value = false;
    const warrantyOwnerId = device.warranty?.sale_customer_id ?? device.warranty?.source_customer_id ?? null;
    const warrantyBelongsToCustomer = !warrantyOwnerId || Number(warrantyOwnerId) === Number(form.customer_id);
    const eligibleWarranty = device.warranty?.active && warrantyBelongsToCustomer ? device.warranty : null;
    selectedWarranty.value = eligibleWarranty;
    form.warranty_source_type = eligibleWarranty?.source_type || '';
    form.warranty_source_id = eligibleWarranty?.source_id || null;

    lockType.value = '';
    if (device.repair_id) {
        try {
            const { data: credentials } = await axios.get(route('repairs.credentials', device.repair_id));
            if (requestId === credentialRequest && selectedDevice.value?.imei === imei) {
                form.screen_password = credentials.screen_password || '';
                form.screen_pattern = credentials.screen_pattern || '';
                form.screen_lock_type = credentials.screen_lock_type || '';
                form.account_type = credentials.account_type || '';
                form.account_email = credentials.account_email || '';
                form.account_password = credentials.account_password || '';
                lockType.value = credentials.screen_lock_type || (credentials.screen_pattern ? 'pattern' : (credentials.screen_password ? 'password' : ''));
                securityExpanded.value = Boolean(credentials.screen_password || credentials.screen_pattern || credentials.account_type || credentials.account_email || credentials.account_password);
            }
        } catch {
            // Device details still load if the operator cannot access stored credentials.
        }
    }
    deviceFocused.value = true;
    newImeiConfirmed.value = false;
    await nextTick();
    applyingHistoryDevice.value = false;
};

// Chỉ lấy thông tin máy; tình trạng, phụ kiện, ghi chú của lần sửa trước không chép sang phiếu mới.
const selectCustomerDevice = (device) => {
    const imei = device.imei || device.serial;
    if (imei && isImeiBlocked(imei)) {
        toast.error(`IMEI này đang có phiếu ${activeRepairForImei(imei).code} chưa hoàn tất.`);
        return;
    }
    return applyDeviceSelection({ ...device, issue: [], repair_request: '', accessories: [], estimated_cost: '', note: '' });
};

// Chọn khách từ ô tìm: khách chỉ có một máy thì điền luôn, nhiều máy thì hiện danh sách để bấm chọn.
const pickCustomer = async (customer) => {
    const hadDevice = Boolean(selectedDevice.value);
    const history = await onSelectCustomer(customer);
    if (hadDevice || selectedDevice.value || Number(form.customer_id) !== Number(customer.id)) return;
    const devices = uniqueDevices(history || []);
    if (devices.length === 1) await selectCustomerDevice(devices[0]);
};

/*
|--------------------------------------------------------------------------
| Preview & Quản lý ảnh
|--------------------------------------------------------------------------
*/
const imagePreviews = ref([]);
const savedIntakeImages = computed(() => (createdRepair.value?.images || []).map((image) => ({ ...image, url: imageUrl(image.url || image.image_path) })));
const deletingSavedImageId = ref(null);
const photoVideo = ref(null);
const photoCameraOpen = ref(false);
const photoCameraLoading = ref(false);
const photoCameraError = ref('');
const photoCameraFallbackInput = ref(null);
let photoCameraStream = null;
let photoCameraRequest = 0;

const revokeImagePreviews = () => {
    imagePreviews.value.forEach((url) => URL.revokeObjectURL(url));
    imagePreviews.value = [];
    lightboxImage.value = null;
};
const clearImagePreviews = () => {
    revokeImagePreviews();
    form.images = [];
};

const addImageFiles = (files) => {
    if (!files.length) return;

    const maxBytes = 5 * 1024 * 1024;
    const validFiles = files.filter((file) => file.size <= maxBytes);
    if (validFiles.length !== files.length) toast.error('Ảnh vượt quá giới hạn 5 MB/ảnh đã được bỏ qua.');
    if (!validFiles.length) return;

    form.images = [...form.images, ...validFiles];
    const newPreviews = validFiles.map((file) => URL.createObjectURL(file));
    imagePreviews.value = [...imagePreviews.value, ...newPreviews];
};

const handleImages = async (event) => {
    const input = event.target;
    const picked = Array.from(input.files || []);
    // Android: đọc trọn file ngay khi chọn (file từ thư viện/đám mây có thể đọc lỗi nếu để muộn) rồi mới xoá giá trị ô nhập.
    const files = await Promise.all(picked.map((file) => readStableFile(file).catch(() => file)));
    input.value = '';
    addImageFiles(files);
};

const stopPhotoCamera = () => {
    photoCameraRequest += 1;
    photoCameraStream?.getTracks().forEach((track) => track.stop());
    photoCameraStream = null;
    if (photoVideo.value) photoVideo.value.srcObject = null;
    photoCameraOpen.value = false;
    photoCameraLoading.value = false;
};

const openPhoneCamera = () => {
    stopPhotoCamera();
    photoCameraFallbackInput.value?.click();
};

const startPhotoCamera = async () => {
    if (!globalThis.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
        toast.info('Không mở được webcam trực tiếp. Hãy chụp bằng điện thoại hoặc chọn ảnh.');
        openPhoneCamera();
        return;
    }

    const requestId = ++photoCameraRequest;
    photoCameraOpen.value = true;
    photoCameraLoading.value = true;
    photoCameraError.value = '';
    await nextTick();

    try {
        const stream = await navigator.mediaDevices.getUserMedia({
            video: { facingMode: { ideal: 'environment' } },
            audio: false,
        });
        if (requestId !== photoCameraRequest) {
            stream.getTracks().forEach((track) => track.stop());
            return;
        }
        photoCameraStream = stream;
        await nextTick();
        if (photoVideo.value) {
            photoVideo.value.srcObject = stream;
            await photoVideo.value.play();
        }
    } catch {
        if (requestId === photoCameraRequest) {
            photoCameraError.value = 'Không mở được webcam. Hãy cấp quyền camera hoặc chụp bằng camera của điện thoại.';
        }
    } finally {
        if (requestId === photoCameraRequest) photoCameraLoading.value = false;
    }
};

const capturePhoto = () => {
    const video = photoVideo.value;
    if (!video?.videoWidth || !video?.videoHeight) return;

    const canvas = document.createElement('canvas');
    const scale = Math.min(1, 1920 / video.videoWidth);
    canvas.width = Math.round(video.videoWidth * scale);
    canvas.height = Math.round(video.videoHeight * scale);
    canvas.getContext('2d')?.drawImage(video, 0, 0, canvas.width, canvas.height);
    canvas.toBlob((blob) => {
        if (!blob) {
            toast.error('Không tạo được ảnh chụp. Vui lòng thử lại.');
            return;
        }
        addImageFiles([new File([blob], `repair-${Date.now()}.jpg`, { type: 'image/jpeg' })]);
        toast.success('Đã thêm ảnh chụp vào phiếu.');
    }, 'image/jpeg', 0.84);
};

const removeImage = (index) => {
    URL.revokeObjectURL(imagePreviews.value[index]);
    form.images.splice(index, 1);
    imagePreviews.value.splice(index, 1);
    if (lightboxImage.value?.previewIndex === index) lightboxImage.value = null;
};

const deleteSavedIntakeImage = async (image) => {
    if (!image?.id || deletingSavedImageId.value || !window.confirm('Bạn có chắc muốn xóa ảnh này khỏi phiếu sửa chữa?')) return;
    deletingSavedImageId.value = image.id;
    try {
        await axios.delete(route('repairs.images.destroy', { repair: createdRepair.value.id, image: image.id }));
        createdRepair.value = {
            ...createdRepair.value,
            images: (createdRepair.value.images || []).filter((item) => Number(item.id) !== Number(image.id)),
        };
        lightboxImage.value = null;
        emit('updated');
        toast.success('Đã xóa ảnh khỏi phiếu.');
    } catch (error) {
        toast.error(Object.values(error.response?.data?.errors || {}).flat()[0] || 'Không thể xóa ảnh khỏi phiếu.');
    } finally {
        deletingSavedImageId.value = null;
    }
};

/*
|--------------------------------------------------------------------------
| Scan IMEI bằng Camera
|--------------------------------------------------------------------------
*/
const handleScannedImei = (code) => {
    if (!searchScopeAllowsDevices()) {
        // Đã chọn thiết bị: quét IMEI khác sẽ ghi đè máy đang chọn, nên yêu cầu bỏ chọn trước.
        toast.info('Đang chọn thiết bị. Hãy bỏ chọn thiết bị trước khi quét IMEI khác.');
        return;
    }
    lookupAfterScan = true;
    form.imei = code.trim();
    deviceSearchQuery.value = form.imei;
    deviceFocused.value = true;
    searchDeviceCatalog(deviceSearchQuery.value);
};

// Nút quét ở ô IMEI của phần thiết bị: chỉ điền số, không mở ô tra cứu hay đổi máy đang chọn.
const handleScannedDeviceImei = (code) => {
    const imei = String(code || '').trim();
    if (!imei) return;
    if (isImeiBlocked(imei)) {
        toast.error(`IMEI này đang được xử lý trong phiếu ${activeRepairForImei(imei)?.code}.`);
        return;
    }
    form.imei = imei;
};

/*
|--------------------------------------------------------------------------
| Gợi ý & Xử lý tình trạng máy (Issue tags)
|--------------------------------------------------------------------------
*/
const issueInput = ref('');
const issueSummaryCount = computed(() => {
    const draftIssue = issueInput.value.trim();
    const isNewDraft = draftIssue && !form.issue.some((issue) => issue.toLocaleLowerCase() === draftIssue.toLocaleLowerCase());
    return form.issue.length + (isNewDraft ? 1 : 0);
});
const issueSuggestions = ref([]);
const commonIssues = computed(() => {
    const unique = new Map();
    issueSuggestions.value.forEach((item) => {
        const key = String(item).trim().toLocaleLowerCase();
        if (key && !unique.has(key)) unique.set(key, String(item).trim());
    });
    const chosen = new Set(form.issue.map((item) => String(item).toLocaleLowerCase()));
    return [...unique.values()].slice(0, 8).filter((item) => !chosen.has(item.toLocaleLowerCase()));
});
const deviceSuggestions = ref([]);
const customerSuggestions = ref([]);
const deviceSearchQuery = searchQuery;
const normalizedDeviceSearch = computed(() => deviceSearchQuery.value.trim().toLocaleLowerCase());
const matchingDeviceNames = computed(() => deviceSuggestions.value.filter((device) =>
    (device.name && String(device.name).toLocaleLowerCase().includes(normalizedDeviceSearch.value))
    || (device.model && String(device.model).toLocaleLowerCase().includes(normalizedDeviceSearch.value))
));
const matchingImeis = computed(() => deviceSuggestions.value.filter((device) =>
    device.imei && String(device.imei).toLocaleLowerCase().includes(normalizedDeviceSearch.value)
));
const searchCreationIntent = computed(() => {
    const query = deviceSearchQuery.value.trim();
    const digits = query.replace(/\D/g, '');
    const explicitlyImei = /\b(imei|serial|s\/n)\b/i.test(query);
    // Theo phạm vi tra cứu: đã chọn khách thì chỉ gợi ý tạo thiết bị / IMEI, đã chọn máy thì chỉ gợi ý tạo khách.
    if (searchScope.value === 'customer') return 'customer';
    if (explicitlyImei || (/^[\d\s-]+$/.test(query) && digits.length >= 12)) return 'imei';
    if (searchScope.value !== 'device' && /^[+\d\s().-]+$/.test(query) && digits.length >= 8 && digits.length <= 11) return 'customer';
    return 'device';
});
const deviceFocused = ref(false);
const deviceSearching = ref(false);
const newImeiConfirmed = ref(false);
let lookupAfterScan = false;
let deviceSearchSequence = 0;

// Phạm vi tra cứu của ô tìm kiếm chung:
// - đã chọn khách hàng (chưa chọn thiết bị) -> chỉ tìm thiết bị
// - đã chọn thiết bị (chưa chọn khách hàng) -> chỉ tìm khách hàng
// - chưa chọn gì, hoặc đã chọn cả hai       -> tìm toàn bộ
// Bỏ chọn khách hàng / thiết bị thì tự trở lại tìm toàn bộ.
const searchScope = computed(() => {
    const hasCustomer = Boolean(selectedCustomer.value);
    const hasDevice = Boolean(selectedDevice.value);
    if (hasCustomer && !hasDevice) return 'device';
    if (hasDevice && !hasCustomer) return 'customer';
    return 'all';
});
// Đã chọn đủ khách hàng và thiết bị: ô tìm kiếm thu gọn thành bản tóm tắt, bấm "Đổi" để tìm lại.
const searchReopened = ref(false);
const showSelectionSummary = computed(() => Boolean(selectedCustomer.value && selectedDevice.value) && !searchReopened.value);
const summaryCustomerName = computed(() => selectedCustomer.value?.full_name || selectedCustomer.value?.customer_name || form.customer_name || 'Khách lẻ');
const summaryCustomerPhone = computed(() => selectedCustomer.value?.phone || form.customer_phone || '');
const summaryDeviceName = computed(() => selectedDevice.value?.name || selectedDevice.value?.device_name || form.device_name || 'Thiết bị');
const summaryDeviceImei = computed(() => form.imei || selectedDevice.value?.imei || selectedDevice.value?.serial || '');
// Ẩn mục khách/máy khi ô tra cứu đã tóm tắt đủ; chỉ tính lúc chọn để không ẩn giữa chừng khi đang gõ.
const infoCollapsed = ref(Boolean(props.initialRepair?.customer && props.initialRepair?.device_name));
watch([selectedCustomer, selectedDevice], ([customer, device]) => {
    infoCollapsed.value = Boolean(customer && !customer.is_new && device && (device.name || device.device_name) && device.source !== 'Thiết bị mới');
});
const hideInfoSections = computed(() => !createdRepair.value && infoCollapsed.value && showSelectionSummary.value && !Object.keys(form.errors).length);
// Đang sửa phiếu đã có thì mở sẵn hai mục khách hàng và thiết bị để sửa được ngay.
watch(step, (value) => {
    if (value !== 'intake' || !createdRepair.value) return;
    customerInfoExpanded.value = true;
    deviceInfoExpanded.value = true;
}, { immediate: true });
// Còn trong quy trình sửa thì sau khi sửa thông tin quay về quy trình, không đóng modal.
const canReturnToRepair = computed(() => ['pending', 'repairing', 'done'].includes(createdRepair.value?.status));
const returnToRepair = () => {
    workflowStage.value = 'progress';
    step.value = 'repair';
};
// Ảnh đã tải lên xong thì bỏ khỏi form, tránh lần lưu sau gửi lại.
const clearUploadedImages = () => {
    revokeImagePreviews();
    form.images = [];
    form.defaults('images', []);
};

// Ô tên khách cũng tìm được khách.
const nameSuggestions = ref([]);
let nameSearchSequence = 0;
const runNameSearch = debounce(async (keyword, sequence) => {
    try {
        const { data } = await axios.get(route('repairs.suggestions'), { params: { keyword } });
        if (sequence === nameSearchSequence) nameSuggestions.value = data.customers || [];
    } catch {
        nameSuggestions.value = [];
    }
}, 250);
const searchByName = (event) => {
    const keyword = String(event.target.value || '').trim();
    const sequence = ++nameSearchSequence;
    nameSuggestions.value = [];
    if (keyword.length >= 2) runNameSearch(keyword, sequence);
};
const closeNameSearch = () => { nameSearchSequence += 1; nameSuggestions.value = []; };
const pickByName = (customer) => {
    closeNameSearch();
    pickCustomer(customer);
};

const reopenSearch = async () => {
    infoCollapsed.value = false;
    customerInfoExpanded.value = true;
    deviceInfoExpanded.value = true;
    searchReopened.value = true;
    deviceFocused.value = true;
    await nextTick();
    document.getElementById('repair_unified_search')?.focus();
};
// Chọn lại khách hoặc thiết bị (hoặc bỏ chọn) thì quay về dạng tóm tắt / phạm vi tương ứng.
watch([selectedCustomer, selectedDevice], () => { searchReopened.value = false; });
const searchScopeAllowsCustomers = () => searchScope.value !== 'device';
const searchScopeAllowsDevices = () => searchScope.value !== 'customer';
const searchPlaceholder = computed(() => ({
    device: 'Đã chọn khách hàng · tra cứu tên máy, IMEI / Serial',
    customer: 'Đã chọn thiết bị · tra cứu khách hàng',
    all: 'Tra cứu khách hàng, tên máy, IMEI / Serial',
}[searchScope.value]));

const runCreateAction = (type) => {
    if (type === 'customer') return useNewCustomer();
    if (type === 'imei') return addDeviceByImei();
    return addDeviceByName();
};
const quickCreateActions = [
    { type: 'customer', label: 'Tạo khách hàng', icon: UserRound, color: 'blue' },
    { type: 'device', label: 'Tạo thiết bị', icon: Smartphone, color: 'emerald' },
    { type: 'imei', label: 'Thêm IMEI / Serial', icon: Barcode, color: 'violet' },
];

const combineDeviceSuggestions = (data) => {
    const fromDevices = (data.devices || []).map((item) => ({ ...item, name: item.name || '' }));
    const fromImeis = (data.imeis || []).map((item) => ({ ...item, name: item.name || '' }));
    const namesWithImei = new Set(fromImeis.filter((item) => item.imei).map((item) => String(item.name).trim().toLocaleLowerCase()));
    const suggestions = new Map();
    [...fromDevices.filter((item) => item.imei || !namesWithImei.has(String(item.name).trim().toLocaleLowerCase())), ...fromImeis]
        .filter((item) => item.name || item.imei)
        .forEach((item) => {
            const key = `${String(item.name).trim().toLocaleLowerCase()}|${String(item.imei || '').trim().toLocaleLowerCase()}`;
            const previous = suggestions.get(key);
            const purchasers = [...(previous?.purchasers || []), ...(item.purchasers || [])]
                .filter((purchaser, index, all) => {
                    const identity = purchaser?.sale_item_id ?? purchaser?.id;
                    return identity && all.findIndex((candidate) => (candidate?.sale_item_id ?? candidate?.id) === identity) === index;
                });
            suggestions.set(key, previous
                ? {
                    ...previous,
                    ...item,
                    customer: item.customer || previous.customer,
                    purchasers,
                    warranty: item.warranty || previous.warranty,
                    activity_at: [previous.activity_at, item.activity_at].filter(Boolean).sort().pop() || null,
                }
                : { ...item, purchasers: item.purchasers || [] });
        });
    const activityTime = (item) => {
        const time = Date.parse(item.activity_at || item.source_date || '');
        return Number.isNaN(time) ? 0 : time;
    };

    // Cùng một IMEI/Serial chỉ hiện một dòng: các nguồn khác nhau (đã sửa, thiết bị khách hàng, đã mua...) hay ghi tên
    // máy khác nhau ("Samsung Điện thoại Samsung A17 5G" / "Điện thoại Samsung A17 5G") nên khóa tên|IMEI ở trên không gộp được.
    // Giữ dòng có thông tin người mua (hoặc mới nhất), bổ sung phần còn thiếu từ các dòng trùng rồi bỏ chúng.
    const byImei = new Map();
    const withoutImei = [];
    [...suggestions.values()].forEach((item) => {
        const imei = String(item.imei || '').trim().toLocaleLowerCase();
        if (!imei) {
            withoutImei.push(item);
            return;
        }
        byImei.set(imei, [...(byImei.get(imei) || []), item]);
    });
    const collapsed = [...byImei.values()].map((group) => {
        if (group.length === 1) return group[0];
        const primary = [...group].sort((a, b) =>
            (b.purchasers?.length || 0) - (a.purchasers?.length || 0) || activityTime(b) - activityTime(a)
        )[0];
        const result = { ...primary };
        group.filter((item) => item !== primary).forEach((other) => {
            Object.entries(other).forEach(([key, value]) => {
                if ((result[key] === undefined || result[key] === null || result[key] === '') && value !== undefined) result[key] = value;
            });
        });
        result.purchasers = group
            .flatMap((item) => item.purchasers || [])
            .filter((purchaser, index, all) => {
                const identity = purchaser?.sale_item_id ?? purchaser?.id;
                return identity && all.findIndex((candidate) => (candidate?.sale_item_id ?? candidate?.id) === identity) === index;
            });
        result.activity_at = group.map((item) => item.activity_at).filter(Boolean).sort().pop() || null;
        return result;
    });

    // Thiết bị có tác động mới nhất lên đầu danh sách kết quả tìm kiếm.
    return [...collapsed, ...withoutImei].sort((a, b) => activityTime(b) - activityTime(a)).slice(0, 12);
};

const runDeviceSearch = debounce(async (keyword, sequence) => {
    try {
        const { data } = await axios.get(route('repairs.suggestions'), {
            params: { keyword, exclude_repair_id: props.initialRepair?.id || undefined },
        });
        if (sequence !== deviceSearchSequence) return;
        // Đọc phạm vi tại thời điểm có kết quả, vì người dùng có thể vừa chọn/bỏ chọn trong lúc chờ.
        deviceSuggestions.value = searchScopeAllowsDevices() ? combineDeviceSuggestions(data) : [];
        customerSuggestions.value = searchScopeAllowsCustomers() ? (data.customers || []) : [];
        if (lookupAfterScan) {
            lookupAfterScan = false;
            const match = deviceSuggestions.value.find((item) => item.imei?.toLocaleLowerCase() === keyword.toLocaleLowerCase());
            if (match) {
                if (match.purchasers?.length === 1) selectDeviceForPurchaser(match, match.purchasers[0]);
                else selectDevice(match);
                newImeiConfirmed.value = false;
            } else {
                newImeiConfirmed.value = true;
                toast.info('IMEI chưa có trong hệ thống, sẽ được ghi nhận cho máy mới.');
            }
        }
    } catch {
        if (sequence === deviceSearchSequence) {
            deviceSuggestions.value = [];
            customerSuggestions.value = [];
            if (lookupAfterScan) {
                lookupAfterScan = false;
                newImeiConfirmed.value = true;
                toast.info('Không tìm thấy IMEI trong hệ thống, sẽ ghi nhận cho máy mới.');
            }
        }
    } finally {
        if (sequence === deviceSearchSequence) deviceSearching.value = false;
    }
}, 220);

const searchDeviceCatalog = (value) => {
    const keyword = value.trim();
    const sequence = ++deviceSearchSequence;
    deviceSuggestions.value = [];
    customerSuggestions.value = [];
    if (keyword.length < 2) {
        runDeviceSearch.cancel();
        deviceSearching.value = false;
        return;
    }
    deviceSearching.value = true;
    runDeviceSearch(keyword, sequence);
};

watch(deviceSearchQuery, (value) => {
    newImeiConfirmed.value = false;
    if (deviceFocused.value) searchDeviceCatalog(value || '');
});

// Chọn / bỏ chọn khách hoặc thiết bị đổi phạm vi: tìm lại ngay nếu đang có từ khóa trong ô.
watch(searchScope, () => {
    if (deviceFocused.value && deviceSearchQuery.value.trim()) searchDeviceCatalog(deviceSearchQuery.value);
});

const activeRepairForImei = (imei) => {
    const identifier = String(imei || '').trim().toLocaleLowerCase();
    if (!identifier) return null;
    return deviceSuggestions.value.find((device) =>
        String(device.imei || device.serial || '').trim().toLocaleLowerCase() === identifier
    )?.active_repair || null;
};

const isImeiBlocked = (imei) => {
    const activeRepair = activeRepairForImei(imei);
    return Boolean(activeRepair && Number(activeRepair.id) !== Number(props.initialRepair?.id || 0));
};

const releaseDeviceAndCustomer = () => {
    clearImagePreviews();
    selectedDevice.value = null;
    clearCustomer();
};

const selectDevice = (item) => {
    if (isImeiBlocked(item.imei || item.serial)) {
        const activeRepair = activeRepairForImei(item.imei || item.serial);
        toast.error(`IMEI này đang có phiếu ${activeRepair.code} chưa hoàn tất.`);
        return;
    }
    const matchingWarrantyDevice = deviceSuggestions.value.find((device) =>
        String(device.imei || '').trim().toLocaleLowerCase() === String(item.imei || '').trim().toLocaleLowerCase()
        && device.warranty
    );
    let selectedItem = !item.warranty && matchingWarrantyDevice
        ? {
            ...item,
            warranty: matchingWarrantyDevice.warranty,
            customer: item.customer || matchingWarrantyDevice.customer,
            device_data: item.device_data || matchingWarrantyDevice.device_data,
            source_date: item.source_date || matchingWarrantyDevice.source_date,
            purchase_info: item.purchase_info || matchingWarrantyDevice.purchase_info,
        }
        : item;

    // Đổi sang máy khác: khách đi theo máy mới, không giữ khách của máy trước.
    if (selectedDevice.value && String(selectedDevice.value.imei || selectedDevice.value.name || '').toLowerCase() !== String(item.imei || item.serial || item.name || '').toLowerCase()) {
        releaseDeviceAndCustomer();
    }

    // The person bringing the device in can differ from its previous buyer.
    // Keep the customer already chosen for this repair and only reuse that customer's device history.
    const currentCustomer = selectedCustomer.value || (form.customer_name.trim() ? {
        id: form.customer_id,
        full_name: form.customer_name,
        phone: form.customer_phone,
        cccd: form.identity_card,
    } : null);
    if (!currentCustomer) {
        // If a single customer is associated with this result, load them into the form.
        // Keep credentials out of the form when the IMEI has no unambiguous customer.
        if (!selectedItem.customer?.id) selectedItem = { ...selectedItem, device_data: {} };
    } else if (Number(currentCustomer.id || 0) !== Number(item.customer?.id || 0)) {
        const identifier = String(item.imei || item.serial || '').trim().toLocaleLowerCase();
        const customerHistory = currentCustomer.id && customerDeviceSuggestions.value.find((candidate) =>
            [candidate.imei, candidate.serial]
                .filter(Boolean)
                .some((value) => String(value).trim().toLocaleLowerCase() === identifier)
        );
        selectedItem = {
            ...selectedItem,
            ...(customerHistory || {}),
            name: item.name || customerHistory?.device_name || '',
            imei: item.imei || item.serial,
            customer: currentCustomer,
            device_data: customerHistory || {},
            warranty: customerHistory?.warranty || selectedItem.warranty,
        };
    }
    return applyDeviceSelection(selectedItem);
};

const selectDeviceForPurchaser = async (device, purchaser) => {
    if (isImeiBlocked(device.imei || device.serial)) {
        const activeRepair = activeRepairForImei(device.imei || device.serial);
        toast.error(`IMEI này đang có phiếu ${activeRepair.code} chưa hoàn tất.`);
        return;
    }
    const history = await onSelectCustomer(purchaser);
    const identifier = String(device.imei || '').trim().toLocaleLowerCase();
    const customerDevice = history.find((candidate) =>
        [candidate.imei, candidate.serial]
            .filter(Boolean)
            .some((value) => String(value).trim().toLocaleLowerCase() === identifier)
    );
    const selected = {
        ...device,
        ...(customerDevice || {}),
        name: device.name || customerDevice?.device_name || '',
        imei: device.imei || device.serial,
        customer: purchaser,
        source: device.source,
        device_data: customerDevice || {},
        warranty: isSelectedCustomerActiveWarranty(purchaser) ? {
            source_type: 'sale_item',
            source_id: purchaser.sale_item_id,
            sale_customer_id: purchaser.id,
            invoice_code: purchaser.invoice_code,
            expires_at: purchaser.warranty_expires_at,
            active: true,
        } : (customerDevice?.warranty?.active ? customerDevice.warranty : null),
    };
    selectDevice(selected);
};

// Nhập Model: nếu có sản phẩm trùng Model thì lấy tên sản phẩm làm tên máy (chỉ khi chưa nhập tên)
const modelNameHint = ref('');
const fillNameFromModel = async () => {
    modelNameHint.value = '';
    const model = String(form.model || '').trim();
    if (model.length < 2 || String(form.device_name || '').trim()) return;
    try {
        const { data } = await axios.get(route('repairs.suggestions'), { params: { keyword: model } });
        const key = model.toLocaleLowerCase();
        const match = [...(data.devices || []), ...(data.imeis || [])].find((item) =>
            item.name && String(item.model || '').trim().toLocaleLowerCase() === key
        );
        if (match && !String(form.device_name || '').trim()) {
            form.device_name = match.name;
            modelNameHint.value = `Đã lấy tên máy từ sản phẩm có Model ${model}.`;
        }
    } catch {
        // Không tìm được thì giữ nguyên, người dùng tự nhập tên máy.
    }
};

const prepareNewDevice = (name, imei) => {
    customerInfoExpanded.value = false;
    deviceInfoExpanded.value = true;
    credentialRequest += 1;
    clearImagePreviews();
    form.device_name = name;
    form.model = '';
    form.imei = imei;
    selectedDevice.value = { name: name || 'Máy mới', imei, source: 'Thiết bị mới' };
    isNewDevice.value = true;
    selectedWarranty.value = null;
    form.warranty_source_type = '';
    form.warranty_source_id = null;
    form.screen_password = '';
    form.screen_pattern = '';
    form.screen_lock_type = '';
    form.account_type = '';
    form.account_email = '';
    form.account_password = '';
    lockType.value = '';
    newImeiConfirmed.value = false;
    deviceSearchQuery.value = '';
    deviceFocused.value = false;
};

const addDeviceByName = () => {
    const name = deviceSearchQuery.value.trim();
    if (name) prepareNewDevice(name, '');
};

const addDeviceByImei = () => {
    const imei = deviceSearchQuery.value.trim();
    if (!imei) return;
    if (isImeiBlocked(imei)) {
        const activeRepair = activeRepairForImei(imei);
        toast.error(`IMEI này đang có phiếu ${activeRepair.code} chưa hoàn tất.`);
        return;
    }
    if (selectedDevice.value) releaseDeviceAndCustomer();
    prepareNewDevice('', imei);
};

const useNewDevice = () => {
    const value = deviceSearchQuery.value.trim();
    if (!value) return;
    if ((newImeiConfirmed.value && form.imei === value) || /^\d{6,20}$/.test(value)) {
        addDeviceByImei();
    } else {
        addDeviceByName();
    }
};

const clearSelectedDevice = () => {
    credentialRequest += 1;
    clearImagePreviews();
    selectedDevice.value = null;
    isNewDevice.value = false;
    form.device_name = '';
    form.model = '';
    form.imei = '';
    form.screen_password = '';
    form.screen_pattern = '';
    form.screen_lock_type = '';
    form.account_type = '';
    form.account_email = '';
    form.account_password = '';
    form.issue = [];
    form.repair_request = '';
    form.accessories = [];
    form.estimated_cost = '';
    form.note = '';
    selectedWarranty.value = null;
    form.warranty_source_type = '';
    form.warranty_source_id = null;
    lockType.value = '';
    newImeiConfirmed.value = false;
};

const handleDeviceSearchEnter = () => {
    if (deviceSearching.value) return;
    const value = deviceSearchQuery.value.trim();
    const exactImei = deviceSuggestions.value.find((item) => String(item.imei || '').trim().toLocaleLowerCase() === value.toLocaleLowerCase());
    if (exactImei) {
        selectDevice(exactImei);
        return;
    }
    if (customerSuggestions.value.length === 1 && !deviceSuggestions.value.length) {
        onSelectCustomer(customerSuggestions.value[0]);
        return;
    }
    if (customerSuggestions.value.length || deviceSuggestions.value.length) return;
    if (/^\d{6,20}$/.test(value)) useNewDevice();
};

const filteredIssues = ref([]);

const accountTypeOptions = [
    { value: 'icloud', label: 'iCloud' },
    { value: 'google', label: 'Google' },
    { value: 'samsung', label: 'Samsung Account' },
    { value: 'xiaomi', label: 'Mi Account' },
    { value: 'other', label: 'Khác' },
];

const handleDocumentPointerDown = (event) => {
    if (!searchLookupRef.value?.contains(event.target)) deviceFocused.value = false;
    if (!issueLookupRef.value?.contains(event.target)) filteredIssues.value = [];
};

const loadInitialCredentials = async () => {
    if (!props.initialRepair?.id) return true;
    credentialsLoading.value = true;
    credentialsLoadFailed.value = false;
    try {
        const { data: credentials } = await axios.get(route('repairs.credentials', props.initialRepair.id));
        applyingHistoryDevice.value = true;
        form.screen_password = credentials.screen_password || '';
        form.screen_pattern = credentials.screen_pattern || '';
        form.screen_lock_type = credentials.screen_lock_type || '';
        form.account_type = credentials.account_type || '';
        form.account_email = credentials.account_email || '';
        form.account_password = credentials.account_password || '';
        lockType.value = credentials.screen_lock_type || (credentials.screen_pattern ? 'pattern' : (credentials.screen_password ? 'password' : ''));
        securityExpanded.value = Boolean(credentials.screen_password || credentials.screen_pattern || credentials.account_type || credentials.account_email || credentials.account_password);
        form.defaults('screen_password', form.screen_password);
        form.defaults('screen_pattern', form.screen_pattern);
        form.defaults('screen_lock_type', form.screen_lock_type);
        form.defaults('account_type', form.account_type);
        form.defaults('account_email', form.account_email);
        form.defaults('account_password', form.account_password);
        await nextTick();
        return true;
    } catch {
        credentialsLoadFailed.value = true;
        toast.error('Không tải được thông tin bảo mật của phiếu. Kiểm tra quyền truy cập rồi thử lại.');
        return false;
    } finally {
        applyingHistoryDevice.value = false;
        credentialsLoading.value = false;
    }
};

onMounted(async () => {
    document.addEventListener('pointerdown', handleDocumentPointerDown);
    if (props.initialRepair?.id) await loadInitialCredentials();
    // Mở từ hồ sơ bảo hành: tự tra cứu IMEI để form nhận diện khách + bảo hành (cùng luồng với quét IMEI).
    if (!props.initialRepair && props.prefillImei) { await nextTick(); handleScannedImei(props.prefillImei); }
    try {
        const response = await axios.get(route('repairs.suggestions'));
        issueSuggestions.value = response.data.issues ?? [];
    } catch (error) {
        console.error(error);
    }
});

onUnmounted(() => {
    document.removeEventListener('pointerdown', handleDocumentPointerDown);
    deviceSearchSequence += 1;
    customerPhoneCheckSequence += 1;
    runDeviceSearch.cancel();
    debouncedCustomerPhoneCheck.cancel();
    stopPhotoCamera();
    revokeImagePreviews();
});

watch(issueInput, (value) => {
    if (!value) {
        filteredIssues.value = [];
        return;
    }

    if (value.endsWith(',')) {
        addIssue(value.replace(',', ''));
        return;
    }

    filteredIssues.value = issueSuggestions.value.filter(
        (item) =>
            item.toLowerCase().includes(value.toLowerCase()) &&
            !form.issue.includes(item)
    );
});

const selectIssue = (item) => {
    if (!form.issue.includes(item)) {
        form.issue.push(item);
    }
    issueInput.value = '';
    filteredIssues.value = [];
};

const addIssue = (value) => {
    value = value.trim();
    if (value && !form.issue.includes(value)) {
        form.issue.push(value);
    }
    issueInput.value = '';
    filteredIssues.value = [];
};

/*
|--------------------------------------------------------------------------
| Submit form
|--------------------------------------------------------------------------
*/
const normalizeCustomerName = (value) => String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
const normalizeCustomerIdentity = (value) => String(value || '').replace(/[^a-z0-9]/gi, '').toLocaleLowerCase();
let customerPhoneCheckSequence = 0;

const inspectCustomerPhone = async (requestId, submittedDetails) => {
    customerConflictChecking.value = true;
    try {
        const { data } = await axios.get(route('repairs.customer-by-phone'), { params: { phone: submittedDetails.phone } });
        if (requestId !== customerPhoneCheckSequence
            || submittedDetails.phone !== String(form.customer_phone || '').trim()
            || submittedDetails.name !== form.customer_name
            || submittedDetails.identity !== form.identity_card) {
            return { stale: true };
        }

        const existing = data.customer;
        const detailsDiffer = existing && (
            normalizeCustomerName(existing.full_name) !== normalizeCustomerName(submittedDetails.name)
            || normalizeCustomerIdentity(existing.cccd) !== normalizeCustomerIdentity(submittedDetails.identity)
        );
        const alreadyConfirmed = detailsDiffer
            && form.customer_conflict_action === 'replace'
            && Number(form.customer_id) === Number(existing.id);
        if (detailsDiffer && !alreadyConfirmed) {
            customerPhoneConflict.value = existing;
            return { conflict: existing };
        }

        return { ok: true };
    } catch {
        return { error: true };
    } finally {
        if (requestId === customerPhoneCheckSequence) customerConflictChecking.value = false;
    }
};

const debouncedCustomerPhoneCheck = debounce((requestId, submittedDetails) => {
    inspectCustomerPhone(requestId, submittedDetails);
}, 350);

watch(() => [form.customer_phone, form.customer_name, form.identity_card], () => {
    const requestId = ++customerPhoneCheckSequence;
    debouncedCustomerPhoneCheck.cancel();
    customerConflictChecking.value = false;
    customerPhoneConflict.value = null;

    const phone = String(form.customer_phone || '').trim();
    if (!phone) {
        if (form.customer_conflict_action !== 'contact') form.customer_conflict_action = '';
        return;
    }

    form.customer_conflict_action = '';
    if (phone.replace(/\D/g, '').length < 7) return;
    debouncedCustomerPhoneCheck(requestId, {
        phone,
        name: form.customer_name,
        identity: form.identity_card,
    });
});

const submit = async () => {
    if (step.value === 'intake' && createdRepair.value?.id && credentialsLoadFailed.value) {
        toast.error('Chưa lưu được vì thông tin bảo mật cũ chưa tải thành công. Hãy tải lại thông tin rồi thử lại.');
        return;
    }
    if (form.processing || customerConflictChecking.value) return;

    const enteredPhone = String(form.customer_phone || '').trim();
    if (enteredPhone.replace(/\D/g, '').length >= 7) {
        debouncedCustomerPhoneCheck.cancel();
        const requestId = ++customerPhoneCheckSequence;
        const result = await inspectCustomerPhone(requestId, {
            phone: enteredPhone,
            name: form.customer_name,
            identity: form.identity_card,
        });
        if (result.error) {
            toast.error('Không kiểm tra được số điện thoại khách hàng. Vui lòng thử lại trước khi lưu.');
            return;
        }
        if (result.stale) {
            toast.info('Thông tin khách vừa thay đổi. Bấm lưu lại để kiểm tra số điện thoại mới.');
            return;
        }
        if (result.conflict) return;
        if (!result.ok) return;
    } else {
        form.customer_conflict_action = '';
    }

    // Include an issue still being typed even if the user did not press Enter or comma.
    if (issueInput.value.trim()) addIssue(issueInput.value);
    const isEditing = Boolean(createdRepair.value?.id);
    const onSuccess = (page) => {
        if (isEditing) {
            const updated = page.props.repairs?.data?.find((item) => Number(item.id) === Number(createdRepair.value.id));
            if (updated) createdRepair.value = updated;
            else {
                createdRepair.value = {
                    ...createdRepair.value,
                    customer: {
                        ...createdRepair.value.customer,
                        id: form.customer_id,
                        name: form.customer_name,
                        phone: form.customer_phone,
                        identity_card: form.identity_card,
                    },
                    contact_phone: form.contact_phone,
                    device_name: form.device_name,
                    model: form.model,
                    imei: form.imei,
                    screen_password: form.screen_password,
                    screen_pattern: form.screen_pattern,
                    screen_lock_type: form.screen_lock_type,
                    account_type: form.account_type,
                    account_email: form.account_email,
                    account_password: form.account_password,
                    issue: [...form.issue],
                    repair_request: form.repair_request,
                    estimated_cost: form.estimated_cost,
                    accessories: [...form.accessories],
                    note: form.note,
                };
            }
            toast.success('Đã cập nhật thông tin phiếu');
            form.customer_id = createdRepair.value.customer?.id || form.customer_id;
            clearUploadedImages();
            emit('updated');
            // Phiếu còn trong quy trình thì quay lại bước sửa; đã trả khách / đã hủy thì không còn bước nào để làm.
            if (canReturnToRepair.value) returnToRepair();
            else closeRepairModal();
            return;
        }

        const responseUrl = new URL(page.url, window.location.origin);
        const repairId = Number(page.props.createdRepairId || page.props.flash?.createdRepairId || responseUrl.searchParams.get('created_repair_id') || 0);
        const repair = page.props.repairs?.data?.find((item) => Number(item.id) === repairId);
        if (!repair) {
            toast.error('Phiếu đã lưu nhưng chưa tải được dữ liệu bước sửa. Vui lòng tải lại danh sách rồi mở phiếu vừa tạo.');
            emit('updated');
            return;
        }
        toast.success('Đã tiếp nhận máy sửa chữa');
        createdRepair.value = repair;
        clearUploadedImages();
        step.value = 'repair';
        emit('updated');
    };

    const options = {
        forceFormData: true,
        onSuccess,
    };

    if (isEditing) {
        form.transform((data) => ({ ...data, _method: 'put' })).post(route('repairs.update', createdRepair.value.id), options);
    } else {
        form.transform((data) => data).post(route('repairs.store'), options);
    }
};

const confirmCustomerPhoneConflict = async (action) => {
    const existing = customerPhoneConflict.value;
    if (!existing) return;

    const enteredPhone = String(form.customer_phone || '').trim();
    customerPhoneConflict.value = null;
    if (action === 'replace') {
        form.customer_id = existing.id;
        form.customer_conflict_action = 'replace';
        selectedCustomer.value = existing;
        toast.info('Đã xác nhận thay thông tin hồ sơ. Thay đổi sẽ được lưu khi bạn bấm nút lưu phiếu.');
    } else {
        customerPhoneCheckSequence += 1;
        debouncedCustomerPhoneCheck.cancel();
        customerConflictChecking.value = false;
        form.customer_id = null;
        form.customer_conflict_action = 'contact';
        form.customer_phone = '';
        form.contact_phone = enteredPhone;
        selectedCustomer.value = {
            id: null,
            full_name: form.customer_name,
            phone: '',
            cccd: form.identity_card,
            debt_balance: 0,
            is_new: true,
        };
        toast.info('Đã chuyển số sang SĐT liên hệ khác; hồ sơ khách cũ được giữ nguyên.');
    }
};

const onProgressUpdated = (repair) => {
    if (repair) createdRepair.value = repair;
    emit('updated');
    // Không tự đóng ở đây: các thao tác lưu cần đóng đã tự phát 'close'.
};

const onWorkflowStageChange = (stage) => {
    workflowStage.value = stage;
};

const selectWorkflowStep = (status) => {
    // Đang lưu thì không đổi bước, tránh mất bước mở thanh toán.
    if (progressModalRef.value?.footerBusy) return;
    if (status === 'pending') {
        if (step.value === 'repair' && progressModalRef.value?.hasUnsavedChanges
            && !window.confirm('Bạn có thay đổi tiến trình chưa lưu. Quay lại và bỏ các thay đổi này?')) return;
        step.value = 'intake';
        return;
    }
    if (!createdRepair.value) return;
    if (step.value === 'intake' && form.isDirty) {
        submit();
        return;
    }
    step.value = 'repair';
    if (status === 'done') {
        if (createdRepair.value.status === 'done') {
            progressModalRef.value?.openProgressStep();
            return;
        }
        if (progressModalRef.value?.hasUnsavedChanges
            && !window.confirm('Bạn có thay đổi tiến trình chưa lưu. Tiếp tục sang bước hoàn tất và bỏ các thay đổi này?')) return;
        progressModalRef.value?.openCompletionStep();
    } else if (status === 'repairing' || status === 'returned') {
        if (status === 'returned') progressModalRef.value?.openHistory();
        else progressModalRef.value?.openProgressStep();
    }
};
</script>

<template>
    <BaseModal
        :title="step === 'intake' ? (createdRepair ? `Sửa phiếu ${createdRepair.code}` : 'Tiếp nhận và sửa chữa') : `Phiếu ${createdRepair?.code || ''}`"
        size="xl"
        modal-class="h-[min(88dvh,820px)]"
        body-class="px-4 pb-4"
        @close="handleModalClose"
    >
        <!-- Điện thoại: thanh trạng thái cuộn cùng nội dung (không cố định) để nhường chỗ; từ sm trở lên mới dính đỉnh. -->
        <div class="-mx-4 mb-2 bg-slate-100 px-4 py-2 sm:sticky sm:top-0 sm:z-40">
            <div class="px-1 py-1">
                <div class="flex min-w-0 items-center gap-2">
                    <RepairStatusProgress
                        class="min-w-0 flex-1"
                        :status="createdRepair?.status || 'pending'"
                        :waiting-for-parts="createdRepair?.waiting_for_parts || false"
                        :waiting-mode="createdRepair?.waiting_mode || 'repair_now'"
                        :can-open-repair="Boolean(createdRepair)"
                        :can-open-complete="canOpenComplete"
                        :workflow-stage="workflowStage"
                        :repair-step-active="step === 'repair'"
                        @select="selectWorkflowStep"
                    />
                </div>
            <div v-if="step === 'repair' && createdRepair" class="mt-1.5 space-y-1 border-t border-slate-200/80 pt-1.5">
                <div class="flex min-w-0 flex-wrap items-center justify-center gap-x-3 gap-y-1 px-1 text-center text-[10px] leading-4 text-slate-600">
                    <span class="min-w-0 max-w-full truncate"><span class="text-slate-400">Khách:</span> <strong class="font-semibold text-slate-800">{{ createdRepair.customer?.name || createdRepair.customer_name || 'Khách lẻ' }}</strong><span v-if="createdRepair.customer?.phone || createdRepair.contact_phone" class="text-slate-500"> · {{ createdRepair.customer?.phone || createdRepair.contact_phone }}</span></span>
                    <span aria-hidden="true" class="text-slate-300">|</span>
                    <span class="min-w-0 max-w-full truncate"><span class="text-slate-400">Máy:</span> <strong class="font-semibold text-slate-800">{{ createdRepair.device_name || '—' }}</strong><span v-if="createdRepair.imei || createdRepair.serial" class="font-mono text-indigo-700"> · {{ createdRepair.imei || createdRepair.serial }}</span></span>
                    <span v-if="progressModalRef?.canDeclineWarranty" class="inline-flex items-center gap-1 text-[9px] font-semibold text-emerald-700"><ShieldAlert class="h-3.5 w-3.5" /> Hạn BH: {{ formatDate(createdRepair.warranty_expires_at) }}</span>
                    <button v-if="progressModalRef?.canDeclineWarranty" type="button" class="inline-flex h-7 shrink-0 items-center gap-1 rounded-md border px-2 text-[10px] font-semibold transition" :class="progressModalRef?.declineWarranty ? 'border-rose-300 bg-rose-100 text-rose-800' : 'border-rose-200 bg-white text-rose-700 hover:bg-rose-50'" :aria-pressed="Boolean(progressModalRef?.declineWarranty)" @click="progressModalRef?.toggleDeclineWarranty()">
                        <ShieldAlert class="h-3.5 w-3.5" /> {{ progressModalRef?.declineWarranty ? 'Đang từ chối BH' : 'Từ chối BH' }}
                    </button>
                    <button v-if="createdRepair.has_device_password" type="button" class="inline-flex h-7 shrink-0 items-center gap-1 rounded-md border border-indigo-200 bg-indigo-50 px-2 text-[10px] font-semibold text-indigo-800 transition hover:bg-indigo-100" title="Xem mật khẩu máy" @click="progressModalRef?.openCredentials()">
                        <KeyRound class="h-3.5 w-3.5" /> <span>Mật khẩu máy</span>
                    </button>
                </div>
            </div>
        </div>
        </div>
        <RepairProgressModal
            v-if="step === 'repair' && createdRepair"
            ref="progressModalRef"
            :key="`${createdRepair.id}-${progressRevision}`"
            :repair="createdRepair"
            embedded
            @close="closeRepairModal"
            @updated="onProgressUpdated"
            @stage-change="onWorkflowStageChange"
            @completed="openRepairPayment($event)"
            @pay="openRepairPayment($event)"
            @reopened="onReopened"
            @history-edited="onHistoryEdited"
        />
        <template v-else>
        <div v-if="credentialsLoadFailed && step === 'intake'" class="mb-3 flex items-center justify-between gap-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">
            <span>Chưa tải được mật khẩu cũ. Tạm khóa lưu để tránh mất dữ liệu.</span>
            <button type="button" class="shrink-0 font-bold underline" :disabled="credentialsLoading" @click="loadInitialCredentials">{{ credentialsLoading ? 'Đang tải...' : 'Tải lại' }}</button>
        </div>
        <div class="grid grid-cols-1 items-start gap-3 text-xs lg:grid-cols-12 lg:gap-4">
        <div class="space-y-3 lg:col-span-8">
            
            <!-- Tra cứu nhanh gọn, dùng lại được sau khi đã chọn kết quả -->
            <div ref="searchLookupRef" class="relative px-1">
                <div class="space-y-2">
                    <div v-if="showSelectionSummary" @click="reopenSearch" class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5">
                        <div class="grid min-w-0 flex-1 grid-cols-1 gap-x-4 gap-y-0.5 sm:grid-cols-2">
                            <p class="flex min-w-0 items-center gap-1.5 text-sm"><UserRound class="h-4 w-4 shrink-0 text-blue-700" /><strong class="truncate text-slate-900">{{ summaryCustomerName }}</strong><span v-if="summaryCustomerPhone" class="shrink-0 text-[11px] text-slate-500">· {{ summaryCustomerPhone }}</span></p>
                            <p class="flex min-w-0 items-center gap-1.5 text-sm"><Smartphone class="h-4 w-4 shrink-0 text-emerald-700" /><strong class="truncate text-slate-900">{{ summaryDeviceName }}</strong><span v-if="summaryDeviceImei" class="shrink-0 font-mono text-[11px] text-slate-500">· {{ summaryDeviceImei }}</span></p>
                        </div>
                        <button type="button" class="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-blue-200 bg-white px-3 text-xs font-bold text-blue-700 transition hover:bg-blue-50" @click.stop="reopenSearch"><Search class="h-3.5 w-3.5" />Đổi</button>
                    </div>
                    <div v-else class="relative w-full">
                        <input v-model="deviceSearchQuery" id="repair_unified_search" type="text" autocomplete="off" :placeholder="searchPlaceholder" class="h-10 w-full rounded-lg border-2 border-blue-400 bg-white px-3 pr-12 text-sm text-slate-800 shadow-[0_0_10px_rgba(59,130,246,0.35)] placeholder:text-slate-500 focus:border-blue-500 focus:outline-none focus:ring-4 focus:ring-blue-200" :class="{ 'repair-search-attention': !selectedCustomer && !selectedDevice && !deviceSearchQuery }" @keydown.enter.prevent="handleDeviceSearchEnter" @focus="deviceFocused = true; searchDeviceCatalog(deviceSearchQuery)" />
                        <BarcodeCameraButton class="absolute right-1 top-1/2 z-10 -translate-y-1/2" @scanned="handleScannedImei" />
                    </div>
                            <div v-if="!showSelectionSummary && deviceFocused && deviceSearchQuery.trim().length >= 2" class="absolute left-0 right-0 top-full z-[200] mt-0.5 flex max-h-80 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl ring-1 ring-slate-900/5">
                                <div class="min-h-0 flex-1 overflow-y-auto py-1.5">
                                <p v-if="customerSuggestions.length" class="sticky top-0 z-10 flex items-center gap-2 border-b border-blue-100 bg-blue-50/95 px-3.5 py-2 text-[10px] font-extrabold uppercase tracking-wider text-blue-800"><span class="h-1.5 w-1.5 rounded-full bg-blue-600"></span>Khách hàng<span class="rounded-full bg-white px-1.5 py-0.5 text-[9px] text-blue-700">{{ customerSuggestions.length }}</span></p>
                                <button v-for="customer in customerSuggestions" :key="`customer-${customer.id}`" type="button" class="block w-full border-b border-slate-100 px-3.5 py-2.5 text-left transition hover:bg-blue-50" @mousedown.prevent @click="pickCustomer(customer)">
                                    <span class="flex items-center justify-between gap-2"><span class="truncate text-sm font-bold text-slate-900">{{ customer.full_name }} <span class="text-[11px] font-medium text-slate-500">· {{ customer.phone || 'Chưa có SĐT' }}</span></span><span v-if="Number(customer.debt_balance || 0) > 0" class="shrink-0 rounded-full border border-rose-200 bg-rose-50 px-2 py-1 text-[10px] font-bold text-rose-700">Nợ {{ $money(customer.debt_balance) }}</span></span>
                                    <span class="mt-0.5 block text-[10px] text-slate-500">{{ customer.code || customer.cccd || 'Chọn làm khách tiếp nhận' }}</span>
                                </button>
                                <p v-if="matchingDeviceNames.length" class="sticky top-0 z-10 flex items-center gap-2 border-y border-indigo-100 bg-indigo-50/95 px-3.5 py-2 text-[10px] font-extrabold uppercase tracking-wider text-indigo-800"><span class="h-1.5 w-1.5 rounded-full bg-indigo-600"></span>Tên máy<span class="rounded-full bg-white px-1.5 py-0.5 text-[9px] text-indigo-700">{{ matchingDeviceNames.length }}</span></p>
                                <div v-for="device in matchingDeviceNames" :key="`model-${device.name}-${device.imei || ''}-${device.source}`" class="border-b border-slate-200 last:border-0">
                                    <button v-for="purchaser in (device.purchasers || [])" :key="`model-buyer-${device.imei}-${purchaser.sale_item_id}`" type="button" class="group block w-full border-l-2 border-transparent px-3.5 py-2.5 text-left transition hover:border-indigo-500 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-55" :disabled="isImeiBlocked(device.imei)" @mousedown.prevent @click="selectDeviceForPurchaser(device, purchaser)">
                                        <span class="flex items-center justify-between gap-2"><span class="truncate text-sm font-extrabold text-slate-900">{{ device.name }} <span v-if="device.model" class="ml-1 rounded-md bg-emerald-50 px-1.5 py-0.5 font-mono text-[11px] font-bold text-emerald-700">{{ device.model }}</span> <span v-if="device.imei" class="ml-1 rounded-md bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-bold text-indigo-700">{{ device.imei }}</span></span><span class="shrink-0 text-[9px] font-semibold text-slate-400">{{ device.source }}</span></span>
                                        <span class="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1 pl-3 text-[11px]"><span class="font-bold text-blue-800">{{ purchaser.full_name }}</span><span class="text-slate-500">đã mua ngày</span><span class="rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-slate-700">{{ displayWarrantyDate(purchaser.purchased_at) }}</span><span v-if="purchaser.warranty_expires_at" class="rounded border px-1.5 py-0.5 font-bold" :class="purchaser.warranty_active ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-700'">{{ purchaser.warranty_active ? 'BH đến' : 'Hết BH' }} {{ displayWarrantyDate(purchaser.warranty_expires_at) }}</span><span v-if="purchaser.warranty_voided_at" class="rounded border border-rose-200 bg-rose-50 px-1.5 py-0.5 font-bold text-rose-700">BH đã vô hiệu</span></span>
                                        <span v-if="isImeiBlocked(device.imei)" class="ml-3 mt-1 inline-flex rounded-md border border-rose-200 bg-rose-50 px-2 py-1 text-[10px] font-bold text-rose-800">Đang xử lý · {{ activeRepairForImei(device.imei)?.code }}</span>
                                        <span v-if="device.in_stock" class="ml-3 mt-1.5 inline-flex items-center gap-1 rounded-md border border-amber-300 bg-amber-100 px-2 py-1 text-[10px] font-extrabold text-amber-900">⚠ IMEI hiện còn trong kho · chưa bán</span>
                                    </button>
                                    <button v-if="!(device.purchasers || []).length" type="button" class="block w-full border-l-2 border-transparent px-3.5 py-2.5 text-left transition hover:border-indigo-500 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-55" :disabled="isImeiBlocked(device.imei)" @mousedown.prevent @click="selectDevice(device)">
                                        <span class="flex items-center justify-between gap-2"><span class="truncate text-sm font-extrabold text-slate-900">{{ device.name }} <span v-if="device.model" class="ml-1 rounded-md bg-emerald-50 px-1.5 py-0.5 font-mono text-[11px] font-bold text-emerald-700">{{ device.model }}</span> <span v-if="device.imei" class="ml-1 rounded-md bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-bold text-indigo-700">{{ device.imei }}</span></span><span v-if="device.in_stock" class="rounded-md border border-amber-300 bg-amber-100 px-2 py-1 text-[10px] font-extrabold text-amber-900">⚠ Còn trong kho</span></span>
                                        <span class="mt-1 block pl-3 text-[11px] text-slate-600"><template v-if="device.customer?.full_name"><strong class="text-blue-800">{{ device.customer.full_name }}</strong> · </template>{{ device.source }}<template v-if="device.source_date"> · {{ displayWarrantyDate(device.source_date) }}</template><strong v-if="isImeiBlocked(device.imei)" class="ml-2 text-rose-700">· Đang xử lý {{ activeRepairForImei(device.imei)?.code }}</strong></span>
                                    </button>
                                </div>
                                <p v-if="matchingImeis.length" class="sticky top-0 z-10 flex items-center gap-2 border-y border-violet-100 bg-violet-50/95 px-3.5 py-2 text-[10px] font-extrabold uppercase tracking-wider text-violet-800"><span class="h-1.5 w-1.5 rounded-full bg-violet-600"></span>IMEI / Serial<span class="rounded-full bg-white px-1.5 py-0.5 text-[9px] text-violet-700">{{ matchingImeis.length }}</span></p>
                                <div v-for="device in matchingImeis" :key="`imei-${device.name}-${device.imei}-${device.source}`" class="border-b border-slate-200 px-1.5 py-1 last:border-0">
                                    <button v-for="purchaser in (device.purchasers || [])" :key="`${device.imei}-${purchaser.sale_item_id}`" type="button" class="block w-full rounded-lg border-l-2 border-transparent px-2.5 py-2 text-left transition hover:border-violet-500 hover:bg-violet-50 disabled:cursor-not-allowed disabled:opacity-55" :disabled="isImeiBlocked(device.imei)" @mousedown.prevent @click="selectDeviceForPurchaser(device, purchaser)">
                                        <span class="block text-sm font-extrabold text-slate-900">{{ device.name || 'Chưa có tên máy' }} <span class="ml-1 rounded-md bg-violet-100 px-1.5 py-0.5 font-mono text-[11px] text-violet-800">{{ device.imei }}</span></span>
                                        <span class="mt-1 flex flex-wrap items-center gap-x-1.5 gap-y-1 pl-3 text-[11px]"><span class="font-bold text-blue-800">{{ purchaser.full_name }}</span><span class="text-slate-500">đã mua ngày</span><span class="rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-slate-700">{{ displayWarrantyDate(purchaser.purchased_at) }}</span><span v-if="purchaser.warranty_expires_at" class="rounded border px-1.5 py-0.5 font-bold" :class="purchaser.warranty_active ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-700'">{{ purchaser.warranty_active ? 'BH đến' : 'Hết BH' }} {{ displayWarrantyDate(purchaser.warranty_expires_at) }}</span><span v-if="purchaser.warranty_voided_at" class="rounded border border-rose-200 bg-rose-50 px-1.5 py-0.5 font-bold text-rose-700">BH đã vô hiệu</span></span>
                                        <span v-if="isImeiBlocked(device.imei)" class="ml-3 mt-1 inline-flex rounded-md border border-rose-200 bg-rose-50 px-2 py-1 text-[10px] font-bold text-rose-800">Đang xử lý · {{ activeRepairForImei(device.imei)?.code }}</span>
                                    </button>
                                    <button v-if="!(device.purchasers || []).length" type="button" class="flex w-full items-center justify-between gap-2 rounded-lg border-l-2 border-transparent px-2.5 py-2 text-left transition hover:border-violet-500 hover:bg-violet-50 disabled:cursor-not-allowed disabled:opacity-55" :disabled="isImeiBlocked(device.imei)" @mousedown.prevent @click="selectDevice(device)">
                                        <span class="min-w-0"><span class="block truncate text-sm font-extrabold text-slate-900">{{ device.name || 'Thiết bị chưa có tên' }}</span><span class="mt-0.5 block font-mono text-[11px] font-bold text-violet-800">{{ device.imei }}</span></span>
                                        <span v-if="device.in_stock" class="shrink-0 rounded-md border border-amber-300 bg-amber-100 px-2 py-1 text-[10px] font-extrabold text-amber-900">⚠ Còn trong kho</span>
                                        <span v-else class="shrink-0 text-[10px] font-medium text-slate-500">{{ device.source }}</span>
                                    </button>
                                </div>
                                <p v-if="deviceSearching" class="px-3 py-2 text-[10px] text-slate-400">{{ searchScope === 'device' ? 'Đang tìm thiết bị...' : searchScope === 'customer' ? 'Đang tìm khách hàng...' : 'Đang tìm khách hàng và thiết bị...' }}</p>
                                <div v-else-if="!customerSuggestions.length && !matchingDeviceNames.length && !matchingImeis.length" class="flex items-start gap-2.5 px-3.5 py-3 text-xs text-slate-600">
                                    <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500"><Search class="h-4 w-4" /></span>
                                    <span class="min-w-0">Không tìm thấy kết quả cho <strong class="break-all rounded bg-amber-50 px-1 text-slate-900">“{{ deviceSearchQuery.trim() }}”</strong>.<span class="mt-0.5 block text-[10px] text-slate-500">Chọn nhanh loại thông tin muốn tạo:</span></span>
                                </div>
                                </div>
                                <div v-if="!deviceSearching" class="shrink-0 border-t border-slate-200 bg-slate-50 p-2.5">
                                    <button
                                        type="button"
                                        class="flex min-h-10 w-full items-center justify-between gap-3 rounded-xl border px-3 py-2 text-left text-xs font-bold shadow-sm transition disabled:cursor-not-allowed disabled:opacity-50"
                                        :class="searchCreationIntent === 'customer'
                                            ? 'border-blue-600 bg-blue-600 text-white hover:bg-blue-700'
                                            : searchCreationIntent === 'device'
                                                ? 'border-emerald-600 bg-emerald-600 text-white hover:bg-emerald-700'
                                                : 'border-violet-600 bg-violet-600 text-white hover:bg-violet-700'"
                                        :disabled="searchCreationIntent === 'imei' && isImeiBlocked(deviceSearchQuery)"
                                        @mousedown.prevent @click="runCreateAction(searchCreationIntent)"
                                    >
                                        <span class="flex min-w-0 items-center gap-2 truncate">
                                            <component :is="quickCreateActions.find(action => action.type === searchCreationIntent)?.icon" class="h-4 w-4 shrink-0" />
                                            <span class="truncate">{{ searchCreationIntent === 'customer' ? 'Tạo khách hàng' : searchCreationIntent === 'imei' ? 'Thêm IMEI / Serial' : 'Tạo thiết bị' }} <span class="font-medium opacity-90">“{{ deviceSearchQuery.trim() }}”</span></span>
                                        </span>
                                        <span class="shrink-0 rounded-md bg-white/15 px-2 py-1 text-[9px]">Gợi ý</span>
                                    </button>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-x-1 gap-y-0.5 px-1 text-[10px] text-slate-500">
                                        <span>Tạo theo mục khác:</span>
                                        <button v-if="searchCreationIntent !== 'customer' && searchScopeAllowsCustomers()" type="button" class="rounded px-1.5 py-1 font-semibold text-blue-700 hover:bg-blue-100" @mousedown.prevent @click="runCreateAction('customer')">Khách hàng</button>
                                        <button v-if="searchCreationIntent !== 'device' && searchScopeAllowsDevices()" type="button" class="rounded px-1.5 py-1 font-semibold text-emerald-700 hover:bg-emerald-100" @mousedown.prevent @click="runCreateAction('device')">Thiết bị</button>
                                        <button v-if="searchCreationIntent !== 'imei' && searchScopeAllowsDevices()" type="button" class="rounded px-1.5 py-1 font-semibold text-violet-700 hover:bg-violet-100 disabled:cursor-not-allowed disabled:opacity-50" :disabled="isImeiBlocked(deviceSearchQuery)" @mousedown.prevent @click="runCreateAction('imei')">IMEI / Serial</button>
                                        <span v-if="isImeiBlocked(deviceSearchQuery)" class="basis-full px-1 pt-0.5 font-semibold text-rose-700">IMEI này đang có phiếu sửa chưa hoàn tất.</span>
                                    </div>
                                </div>
                            </div>
                    <div v-if="isImeiBlocked(deviceSearchQuery)" class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[10px] font-bold text-rose-800">
                        IMEI này đang được xử lý trong phiếu {{ activeRepairForImei(deviceSearchQuery)?.code }}. Không thể tạo phiếu mới.
                    </div>
                    <div v-if="typedImeiWarranty" class="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-[10px] font-bold text-emerald-800">
                        Khách đang chọn còn bảo hành đến {{ displayWarrantyDate(typedImeiWarranty.warranty.expires_at) }}
                    </div>
                </div>
            </div>

            <section v-show="!hideInfoSections" class="overflow-visible rounded-xl border bg-white shadow-sm transition-colors" :class="customerInfoExpanded ? 'border-slate-200' : 'border-blue-200/80'">
                <header class="flex items-center justify-between gap-2 px-3.5 py-2.5 transition-colors" :class="customerInfoExpanded ? 'rounded-t-xl border-b border-slate-100 bg-slate-50/70' : 'rounded-xl bg-gradient-to-r from-blue-50/80 to-white'">
                    <button type="button" class="flex min-w-0 flex-1 items-center justify-between gap-3 rounded-lg text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-300" :aria-expanded="customerInfoExpanded" @click="customerInfoExpanded = !customerInfoExpanded">
                        <span class="flex min-w-0 items-center gap-2">
                            <UserRound class="h-4 w-4 shrink-0" :class="!customerInfoExpanded ? 'text-blue-700' : 'text-slate-500'" />
                            <span class="min-w-0">
                                <strong class="block truncate text-[11px] font-bold tracking-wide" :class="customerHeaderTitle.startsWith('♙') ? 'text-slate-800 uppercase' : 'text-blue-950'">{{ customerHeaderTitle.replace('♙ ', '') }}</strong>
                                <small v-if="!customerInfoExpanded && customerHeaderTitle.startsWith('♙')" class="mt-0.5 block truncate text-[10px] text-slate-500">{{ form.customer_name || 'Khách lẻ' }}<template v-if="form.customer_phone"> · {{ form.customer_phone }}</template></small>
                            </span>
                        </span>
                        <span class="shrink-0 rounded-full px-1.5 text-sm font-bold" :class="!customerInfoExpanded ? 'bg-blue-200 text-blue-800' : 'text-slate-400'">{{ customerInfoExpanded ? '−' : '+' }}</span>
                    </button>
                    <div v-if="selectedCustomer" class="flex items-center gap-2 text-[10px]">
                        <span v-if="Number(selectedCustomer.debt_balance || 0) > 0" class="font-semibold text-rose-600">Nợ {{ $money(selectedCustomer.debt_balance) }}</span>
                        <button type="button" class="text-slate-400 hover:text-rose-600" @click="clearCustomer">Bỏ chọn</button>
                    </div>
                </header>
                <div v-if="customerInfoExpanded" class="grid grid-cols-1 gap-2.5 p-3 sm:grid-cols-2">
                    <div class="relative">
                        <FloatingInput v-model="form.customer_name" label="Tên khách hàng (gõ để tìm)" placeholder-text="Khách lẻ" id="repair_customer_name" autocomplete="off" :error="form.errors.customer_name" @input="searchByName" @blur="closeNameSearch" />
                        <div v-if="nameSuggestions.length" class="absolute left-0 right-0 top-full z-[210] mt-0.5 max-h-52 overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-xl">
                            <button v-for="customer in nameSuggestions" :key="customer.id" type="button" class="block w-full px-3 py-2 text-left text-xs hover:bg-blue-50" @mousedown.prevent @click="pickByName(customer)"><strong>{{ customer.full_name }}</strong> · {{ customer.phone || 'Chưa có SĐT' }}</button>
                        </div>
                    </div>
                    <FloatingInput v-model="form.customer_phone" label="Số điện thoại" id="repair_customer_phone" :error="form.errors.customer_phone" />
                    <FloatingInput v-model="form.contact_phone" label="SĐT liên hệ khác" id="repair_contact_phone" :error="form.errors.contact_phone" />
                    <div class="relative"><FloatingInput v-model="form.identity_card" label="CCCD / CMND" id="repair_identity_card" :error="form.errors.identity_card" input-class="pr-12" /><CustomerIdCardScanner class="absolute right-1 top-1/2 -translate-y-1/2 " @read="applyScannedCustomerIdentity" @search="searchQuery = $event" /></div>
                </div>
            </section>

            <!-- 3. THÔNG TIN THIẾT BỊ & BẢO MẬT -->
            <div v-show="!hideInfoSections" class="relative z-20 overflow-visible rounded-xl border bg-white shadow-sm transition-colors" :class="[{ 'z-40': deviceFocused }, deviceInfoExpanded ? 'border-slate-200' : 'border-indigo-200/80']">
                <div class="px-3.5 py-2.5 transition-colors" :class="deviceInfoExpanded ? 'rounded-t-xl border-b border-slate-100 bg-slate-50/70' : 'rounded-xl bg-gradient-to-r from-indigo-50/70 to-white'">
                    <button type="button" class="flex w-full items-center justify-between gap-3 rounded-lg text-left transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300" :aria-expanded="deviceInfoExpanded" @click="deviceInfoExpanded = !deviceInfoExpanded">
                    <span class="min-w-0">
                    <strong class="flex min-w-0 items-center gap-1.5 text-[11px] font-bold tracking-wider" :class="deviceHeaderTitle.startsWith('▣') ? 'text-slate-800 uppercase' : 'text-indigo-950'">
                        <Smartphone class="h-4 w-4 shrink-0" :class="!deviceInfoExpanded ? 'text-indigo-700' : 'text-indigo-600'" />
                        <span class="truncate">{{ deviceHeaderTitle.replace('▣ ', '') }}</span>
                    </strong>
                    <small v-if="!deviceInfoExpanded && deviceHeaderTitle.startsWith('▣')" class="mt-0.5 block truncate pl-[22px] text-[10px] text-slate-500">{{ form.device_name || 'Chưa chọn thiết bị' }}<template v-if="form.imei"> · IMEI {{ form.imei }}</template><template v-if="selectedWarranty"> · BH đến {{ displayWarrantyDate(selectedWarranty.expires_at) }}</template></small>
                    </span>
                    <span class="shrink-0 rounded-full px-1.5 text-sm font-bold" :class="!deviceInfoExpanded ? 'bg-indigo-200 text-indigo-800' : 'text-slate-400'">{{ deviceInfoExpanded ? '−' : '+' }}</span>
                    </button>
                </div>

                <div v-if="deviceInfoExpanded" class="space-y-2.5 p-3">
                    <div v-if="selectedWarranty" class="rounded-xl border border-emerald-200 bg-emerald-50/70 p-2.5 text-[11px] text-emerald-900">
                        <strong>Thiết bị còn bảo hành</strong> đến <strong>{{ displayWarrantyDate(selectedWarranty.expires_at) }}</strong> theo HĐ: {{ selectedWarranty.invoice_code || selectedDevice?.source }}
                        
                    </div>

                    <div v-if="selectedCustomer && !selectedDevice" class="rounded-xl border border-indigo-100 bg-indigo-50/40 p-2.5">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <p class="text-[10px] font-bold uppercase tracking-wide text-slate-600">Máy của khách (đã sửa / đã mua)</p>
                            <span v-if="customerDeviceLoading" class="text-[10px] text-slate-400">Đang tải...</span>
                        </div>
                        <div v-if="ownedCustomerDevices.length" class="flex gap-2 overflow-x-auto pb-0.5">
                            <button
                                v-for="device in ownedCustomerDevices"
                                :key="device.key"
                                type="button"
                                class="min-w-[190px] max-w-[250px] rounded-lg border border-indigo-100 bg-white px-2.5 py-2 text-left transition hover:border-indigo-300 hover:bg-indigo-50"
                                @click="selectCustomerDevice(device)"
                            >
                                <span class="block truncate text-[11px] font-semibold text-slate-800">{{ device.device_name }}</span>
                                <span class="mt-0.5 block truncate text-[10px] text-slate-500">{{ device.source }}<template v-if="device.imei || device.serial"> · {{ device.imei || device.serial }}</template></span>
                                <span v-if="device.warranty?.active && !device.warranty?.voided_at" class="mt-1 block text-[10px] font-bold text-emerald-700">
                                    Còn bảo hành đến {{ displayWarrantyDate(device.warranty.expires_at) }}
                                </span>
                            </button>
                        </div>
                        <p v-else-if="!customerDeviceLoading" class="text-[10px] text-slate-500">Khách chưa có thiết bị. Tìm hoặc nhập máy mới bên dưới.</p>
                    </div>

                    <div v-if="selectedDevice" class="flex items-center justify-between gap-2 rounded-lg border border-blue-200 bg-blue-50/70 px-3 py-2 text-[10px]">
                        <span class="truncate font-semibold text-blue-800">{{ selectedDevice.source || (isNewDevice ? 'Thiết bị mới' : 'Đã chọn thiết bị') }}</span>
                        <button type="button" @click="clearSelectedDevice" class="shrink-0 text-blue-500 hover:text-rose-600" title="Bỏ chọn thiết bị">Bỏ chọn</button>
                    </div>
                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <FloatingInput v-model="form.device_name" label="Tên máy *" id="device_name" :error="form.errors.device_name" required />
                        </div>
                        <FloatingInput v-model="form.model" label="Model" id="model" :error="form.errors.model" @blur="fillNameFromModel" />
                        <div class="relative">
                            <FloatingInput v-model="form.imei" label="Số IMEI / Serial" id="imei" :error="form.errors.imei" input-class="pr-12" />
                            <!-- top cố định theo chiều cao ô, không lệch khi có thông báo lỗi -->
                            <BarcodeCameraButton class="absolute right-1 top-[3px]" @scanned="handleScannedDeviceImei" />
                        </div>
                    </div>
                    <p v-if="modelNameHint" class="text-[10px] text-emerald-700">{{ modelNameHint }}</p>
                    <p v-if="newImeiConfirmed" class="text-[10px] text-emerald-700">IMEI chưa có trong hệ thống. Nhập thông tin máy.</p>
                    <p v-if="form.errors.device_name && !selectedDevice" class="text-[11px] font-medium text-rose-500">{{ form.errors.device_name }}</p>
                    <div class="border-t border-slate-100 pt-2.5">
                        <button type="button" class="flex w-full items-center justify-between rounded-lg px-2 py-2 text-left transition hover:bg-slate-50" :aria-expanded="securityExpanded" @click="securityExpanded = !securityExpanded">
                            <span><strong class="block text-[11px] font-bold text-slate-700">Mật khẩu & tài khoản máy</strong><small class="text-[10px] text-slate-500">{{ securityExpanded ? 'Thu gọn thông tin bảo mật' : 'Mở rộng khi cần nhập hoặc xem thông tin' }}</small></span>
                            <span class="text-slate-400">{{ securityExpanded ? '−' : '+' }}</span>
                        </button>
                    </div>
                    <div v-if="saleCredentialHint" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs text-indigo-900">
                        <span>Gợi ý: máy này có lưu mật khẩu / tài khoản từ hóa đơn bán <strong>{{ saleCredentialHint.sale_code }}</strong>.</span>
                        <button type="button" class="rounded-md bg-indigo-600 px-2.5 py-1 font-semibold text-white hover:bg-indigo-700" @click="applySaleCredentialHint">Dùng thông tin này</button>
                    </div>
                    <div v-if="securityExpanded" class="space-y-3">
                        <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,220px),1fr))] gap-2.5">
                            <FloatingSelect v-model="lockType" label="Kiểu khóa màn hình" id="repair_lock_type" :options="lockTypeOptions" />
                            <FloatingInput v-if="['pin', 'password'].includes(lockType)" v-model="form.screen_password" type="text" :inputmode="lockType === 'pin' ? 'numeric' : 'text'" :label="lockType === 'pin' ? 'Mã PIN màn hình' : 'Mật khẩu màn hình'" id="repair_screen_password" />
                            <FloatingSelect v-model="form.account_type" label="Loại tài khoản máy" id="repair_account_type" :options="accountTypeOptions" />
                            <FloatingInput v-if="form.account_type" v-model="form.account_email" label="Email / SĐT tài khoản" id="repair_account_email" />
                            <FloatingInput v-if="form.account_type" v-model="form.account_password" type="text" label="Mật khẩu tài khoản" id="repair_account_password" />
                        </div>
                        <div v-if="lockType === 'pattern'" class="flex flex-col items-center border-t border-slate-100 pt-3 text-center">
                            <label class="mb-2 block text-[11px] font-semibold text-slate-600">Vẽ mẫu hình khóa màn hình</label>
                            <div class="inline-flex justify-center rounded-xl border border-slate-200 bg-slate-50/70 p-2"><PatternLock v-model="form.screen_pattern" /></div>
                        </div>
                    </div>

                </div>
            </div>

            <!-- 3. TÌNH TRẠNG & YÊU CẦU -->
            <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
                <div class="px-3.5 py-2 border-b border-slate-100 bg-slate-50/70">
                    <h2 class="text-[11px] font-bold text-slate-800 uppercase tracking-wider flex items-center gap-1.5">
                        <svg class="w-4 h-4 text-rose-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                        </svg>
                        Tình trạng & Yêu cầu
                    </h2>
                </div>

                <div class="p-3 space-y-2.5">
                    <div>
                        <div v-if="form.issue.length > 0" class="flex flex-wrap gap-1.5 mb-2">
                            <span
                                v-for="(item, index) in form.issue"
                                :key="index"
                                class="bg-rose-50 text-rose-700 border border-rose-200/80 px-2 py-0.5 rounded-lg flex items-center gap-1 text-[11px] font-medium"
                            >
                                {{ item }}
                                <button
                                    type="button"
                                    class="hover:text-rose-900 font-bold ml-0.5"
                                    @click="form.issue.splice(index, 1)"
                                >
                                    ×
                                </button>
                            </span>
                        </div>

                        <div ref="issueLookupRef" class="relative">
                            <FloatingInput
                                v-model="issueInput"
                                label="Tình trạng máy hiện tại (Enter hoặc dấu ,)"
                                id="repair_issue_input"
                                autocomplete="off"
                                @keydown.enter.prevent="addIssue(issueInput)"
                            />
                            <div v-if="filteredIssues.length" class="absolute left-0 right-0 top-full z-[100] mt-0.5 max-h-36 overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-xl">
                                <button
                                    v-for="item in filteredIssues"
                                    :key="item"
                                    type="button"
                                    class="block w-full px-3 py-1.5 text-left text-xs text-slate-700 hover:bg-rose-50 hover:text-rose-700 transition"
                                    @mousedown.prevent @click="selectIssue(item)"
                                >
                                    {{ item }}
                                </button>
                            </div>
                        </div>

                        <div v-if="commonIssues.length" class="mt-2 flex flex-wrap items-center gap-1.5">
                            <span class="text-[10px] font-semibold text-slate-500">Lỗi phổ biến:</span>
                            <button
                                v-for="item in commonIssues"
                                :key="item"
                                type="button"
                                class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] text-slate-700 transition hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700"
                                @click="selectIssue(item)"
                            >
                                + {{ item }}
                            </button>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                        <FloatingInput
                            v-model="form.repair_request"
                            label="Khách yêu cầu thêm"
                            id="repair_request"
                            :error="form.errors.repair_request"
                        />

                        <FloatingInput
                            v-model="form.estimated_cost"
                            type="number"
                            format-thousands
                            min="0"
                            step="1"
                            inputmode="numeric"
                            label="Chi phí dự kiến (VNĐ)"
                            id="estimated_cost"
                            :error="form.errors.estimated_cost"
                        />
                    </div>

                    <div>
                        <FloatingInput
                            :modelValue="form.accessories.join(', ')"
                            @update:modelValue="
                                form.accessories = $event
                                    .split(',')
                                    .map((v) => v.trim())
                                    .filter(Boolean)
                            "
                            label="Phụ kiện kèm theo"
                            id="accessories"
                        />
                    </div>

                </div>
            </div>

            <FloatingInput v-model="form.note" label="Ghi chú" id="note" :error="form.errors.note" />

        </div>

        <aside class="space-y-3 lg:col-span-4 lg:sticky lg:top-20 lg:self-start">
            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 bg-slate-50 px-3.5 py-2.5">
                    <h2 class="text-[11px] font-bold uppercase tracking-wide text-slate-800">▧ Ảnh ngoại quan</h2>
                </header>
                <div class="p-3">
                    <div class="space-y-2.5 rounded-xl border border-dashed border-blue-300 bg-blue-50/50 p-2.5">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold text-slate-700">Ghi nhận ngoại quan</p>
                        <p class="mt-0.5 text-[10px] leading-relaxed text-slate-500">Chụp ảnh hoặc chọn ảnh có sẵn · tối đa 5 MB/ảnh.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                    <button type="button" class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-lg border border-blue-200 bg-white px-3 py-2 text-xs font-semibold text-blue-700 shadow-sm transition hover:border-blue-400 hover:bg-blue-50" @click="startPhotoCamera">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 7a2 2 0 012-2h2l1.2 1.5H18a2 2 0 012 2v9a2 2 0 01-2 2H6a2 2 0 01-2-2V7z" />
                            <circle cx="12" cy="13" r="3" stroke-width="1.8" />
                        </svg>
                        <span>Chụp ảnh</span>
                    </button>
                    <label class="inline-flex shrink-0 cursor-pointer items-center gap-2 rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-blue-700">
                        <input type="file" multiple accept="image/*" class="hidden" @change="handleImages" />
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 5.75A1.75 1.75 0 015.75 4h12.5A1.75 1.75 0 0120 5.75v12.5A1.75 1.75 0 0118.25 20H5.75A1.75 1.75 0 014 18.25V5.75z" />
                            <circle cx="8.25" cy="8.25" r="1.25" stroke-width="1.7" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="m5 17 4.2-4.2a1 1 0 011.4 0l2.1 2.1 2.8-2.8a1 1 0 011.4 0L20 15.2" />
                        </svg>
                        <span>{{ imagePreviews.length ? 'Thêm ảnh' : 'Chọn ảnh' }}</span>
                    </label>
                    <input ref="photoCameraFallbackInput" type="file" accept="image/*" capture="environment" class="hidden" @change="handleImages" />
                    </div>
                    </div>
                    <div v-if="savedIntakeImages.length || imagePreviews.length" class="mt-2 space-y-1.5">
                        <p v-if="savedIntakeImages.length" class="text-[10px] font-semibold text-slate-500">Ảnh đã lưu trong phiếu</p>
                        <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                            <button v-for="(image, index) in savedIntakeImages" :key="`saved-intake-${image.id || index}`" type="button" class="group relative aspect-square overflow-hidden rounded-lg border border-slate-200 bg-slate-50" :aria-label="`Xem ảnh đã lưu ${index + 1}`" @click="lightboxImage = { ...image, group: 'Ảnh ngoại quan đã lưu', saved: true }">
                                <img :src="image.url" alt="Ảnh ngoại quan đã lưu" class="h-full w-full object-cover" />
                                <span class="absolute inset-x-0 bottom-0 bg-slate-900/65 px-1 py-0.5 text-center text-[8px] font-semibold text-white">Đã lưu</span>
                            </button>
                            <div v-for="(image, index) in imagePreviews" :key="`draft-${index}`" class="group relative aspect-square overflow-hidden rounded-lg border border-blue-200 bg-slate-50">
                                <button type="button" class="h-full w-full" :aria-label="`Xem ảnh mới ${index + 1}`" @click="lightboxImage = { url: image, group: 'Ảnh mới', previewIndex: index }"><img :src="image" alt="Ảnh ngoại quan mới" class="h-full w-full object-cover" /></button>
                                <button type="button" @click.stop="removeImage(index)" class="absolute right-1 top-1 rounded-full bg-rose-600 p-1 text-white opacity-0 shadow transition group-hover:opacity-100" aria-label="Bỏ ảnh mới">×</button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- 4. TÓM TẮT PHIẾU -->
            <div class="space-y-1.5 rounded-xl border border-slate-800 bg-slate-900 p-3.5 text-white shadow-md">
                <div class="border-b border-slate-800 pb-1 flex justify-between items-center">
                    <h2 class="text-[11px] font-bold uppercase tracking-wider text-slate-300">Tóm tắt tiếp nhận</h2>
                    <span class="bg-indigo-500/20 text-indigo-300 border border-indigo-500/30 text-[10px] px-2 py-0.5 rounded-full font-medium">Phiếu mới</span>
                </div>

                <div class="space-y-1 text-[11px]">
                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 py-1.5">
                        <span class="text-slate-400">Khách:</span>
                        <span class="font-semibold text-slate-100 truncate max-w-[120px]">{{ form.customer_name || '---' }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 py-1.5">
                        <span class="text-slate-400">SĐT:</span>
                        <span class="font-semibold text-slate-100">{{ form.customer_phone || form.contact_phone || '---' }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 py-1.5">
                        <span class="text-slate-400">Thiết bị:</span>
                        <span class="font-semibold text-slate-100 truncate max-w-[120px]">{{ form.device_name || '---' }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 py-1.5">
                        <span class="text-slate-400">IMEI:</span>
                        <span class="max-w-[65%] truncate text-right font-mono font-semibold text-slate-100">{{ form.imei || '---' }}</span>
                    </div>

                    <div class="flex items-center justify-between gap-2 py-1.5">
                        <span class="text-slate-400">Số lỗi:</span>
                        <span class="bg-rose-500/20 text-rose-300 border border-rose-500/30 px-2 py-0.5 rounded-full font-bold text-[10px]">
                            {{ issueSummaryCount }} lỗi
                        </span>
                    </div>
                </div>
            </div>

        </aside>
        </div>

        <Teleport to="body">
            <div v-if="lightboxImage" class="fixed inset-0 z-[1800] flex flex-col items-center justify-center gap-3 bg-slate-950/90 p-4 sm:p-6" role="dialog" aria-modal="true" aria-label="Xem ảnh ngoại quan" @click.self="lightboxImage = null">
                <button type="button" class="absolute right-5 top-5 rounded-full bg-white/15 px-3 py-2 text-xl text-white hover:bg-white/25" aria-label="Đóng ảnh xem trước" @click="lightboxImage = null">×</button>
                <img :src="lightboxImage.url" :alt="lightboxImage.group || 'Ảnh ngoại quan máy'" class="max-h-[78dvh] max-w-full rounded-lg object-contain shadow-2xl" @click.stop />
                <button v-if="lightboxImage.saved" type="button" class="inline-flex items-center gap-2 rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700 disabled:opacity-50" :disabled="Boolean(deletingSavedImageId)" @click="deleteSavedIntakeImage(lightboxImage)"><Trash2 class="h-4 w-4" /> {{ deletingSavedImageId ? 'Đang xóa…' : 'Xóa ảnh' }}</button>
                <button v-else-if="Number.isInteger(lightboxImage.previewIndex)" type="button" class="inline-flex items-center gap-2 rounded-lg bg-rose-600 px-4 py-2 text-xs font-semibold text-white hover:bg-rose-700" @click="removeImage(lightboxImage.previewIndex)"><Trash2 class="h-4 w-4" /> Bỏ ảnh</button>
            </div>
        </Teleport>

        <Teleport to="body">
            <div v-if="photoCameraOpen" class="fixed inset-0 z-[1500] flex items-center justify-center bg-slate-950/80 p-3 sm:p-6" role="dialog" aria-modal="true" aria-label="Chụp ảnh ngoại quan" @click.self="stopPhotoCamera">
                <section class="w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl">
                    <header class="flex items-center justify-between border-b border-slate-200 px-4 py-3">
                        <div>
                            <h2 class="text-sm font-bold text-slate-900">Chụp ảnh ngoại quan</h2>
                            <p class="mt-0.5 text-[11px] text-slate-500">Ảnh sẽ được thêm vào phiếu tiếp nhận.</p>
                        </div>
                        <button type="button" class="flex h-8 w-8 items-center justify-center rounded-lg text-xl text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Đóng camera" @click="stopPhotoCamera">×</button>
                    </header>
                    <div class="space-y-3 p-3 sm:p-4">
                        <div class="relative aspect-video overflow-hidden rounded-xl bg-slate-950">
                            <video ref="photoVideo" autoplay playsinline class="h-full w-full object-contain" />
                            <div v-if="photoCameraLoading" class="absolute inset-0 flex items-center justify-center bg-slate-950/60 text-sm font-semibold text-white">Đang mở camera…</div>
                            <div v-if="photoCameraError" class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-slate-950/85 p-5 text-center text-sm text-white">
                                <p>{{ photoCameraError }}</p>
                                <button type="button" class="rounded-lg bg-white px-3 py-2 text-xs font-bold text-slate-800 hover:bg-slate-100" @click="openPhoneCamera">Chụp bằng điện thoại</button>
                            </div>
                        </div>
                        <div class="flex justify-end gap-2">
                            <button type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50" @click="stopPhotoCamera">Đóng</button>
                            <button type="button" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-xs font-semibold text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50" :disabled="photoCameraLoading || Boolean(photoCameraError) || !photoVideo?.videoWidth" @click="capturePhoto">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 7a2 2 0 012-2h2l1.2 1.5H18a2 2 0 012 2v9a2 2 0 01-2 2H6a2 2 0 01-2-2V7z"/><circle cx="12" cy="13" r="3" stroke-width="1.8"/></svg>
                                Chụp ảnh
                            </button>
                        </div>
                    </div>
                </section>
            </div>
        </Teleport>

        <Teleport to="body">
            <div v-if="customerPhoneConflict" class="fixed inset-0 z-[1600] flex items-center justify-center bg-slate-950/60 p-3 sm:p-5" role="dialog" aria-modal="true" aria-labelledby="repair-customer-phone-conflict-title">
                <section class="w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-2xl">
                    <header class="flex items-start justify-between gap-3 border-b border-amber-100 bg-amber-50 px-4 py-3">
                        <div>
                            <h2 id="repair-customer-phone-conflict-title" class="text-sm font-bold text-amber-950">Số điện thoại đã có trong hệ thống</h2>
                            <p class="mt-1 text-xs leading-relaxed text-amber-900">Tên hoặc CCCD khác hồ sơ đang lưu. Chọn cách xử lý.</p>
                        </div>
                        <button type="button" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-xl text-amber-700 hover:bg-amber-100" aria-label="Đóng thông báo" @click="customerPhoneConflict = null">×</button>
                    </header>
                    <div class="space-y-3 p-4 text-xs">
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <p class="mb-1 font-bold text-slate-800">Hồ sơ đang lưu</p>
                            <p class="text-slate-600">{{ customerPhoneConflict.full_name }} · {{ customerPhoneConflict.phone }}</p>
                            <p class="mt-0.5 text-slate-500">CCCD: {{ customerPhoneConflict.cccd || 'Chưa có' }}</p>
                        </div>
                        <div class="rounded-xl border border-blue-100 bg-blue-50/60 p-3">
                            <p class="mb-1 font-bold text-blue-900">Thông tin vừa nhập</p>
                            <p class="text-blue-800">{{ form.customer_name }} · {{ form.customer_phone }}</p>
                            <p class="mt-0.5 text-blue-700">CCCD: {{ form.identity_card || 'Chưa có' }}</p>
                        </div>
                        <p v-if="form.contact_phone && form.contact_phone !== form.customer_phone" class="rounded-lg bg-amber-50 px-3 py-2 text-[11px] text-amber-900">Nếu chuyển số này sang SĐT liên hệ khác, số liên hệ hiện có ({{ form.contact_phone }}) sẽ được thay bằng số đang trùng.</p>
                    </div>
                    <footer class="flex flex-wrap justify-end gap-2 border-t border-slate-100 bg-slate-50 px-4 py-3">
                        <button type="button" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100 disabled:opacity-50" :disabled="form.processing || customerConflictChecking" @click="customerPhoneConflict = null">Để tôi sửa lại</button>
                        <button type="button" class="rounded-lg border border-blue-200 bg-white px-3 py-2 text-xs font-semibold text-blue-800 hover:bg-blue-50 disabled:opacity-50" :disabled="form.processing || customerConflictChecking" @click="confirmCustomerPhoneConflict('contact')">Chuyển sang SĐT liên hệ</button>
        <button type="button" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-bold text-white shadow-sm hover:bg-blue-700 disabled:opacity-50" :disabled="form.processing || customerConflictChecking" @click="confirmCustomerPhoneConflict('replace')">Xác nhận thay hồ sơ</button>
                    </footer>
                </section>
            </div>
        </Teleport>

        <!-- FOOTER ACTIONS -->
        </template>
        <template #footer>
            <div v-if="step === 'intake'" class="flex items-center justify-end gap-2">
                <ActionButton v-if="canReturnToRepair" variant="secondary" @click="returnToRepair">
                    Quay lại
                </ActionButton>
                <ActionButton v-else variant="secondary" @click="closeRepairModal">
                    Hủy bỏ
                </ActionButton>

                <ActionButton :disabled="form.processing || customerConflictChecking || credentialsLoading || (createdRepair?.id && credentialsLoadFailed)" @click="submit">
                    {{ customerConflictChecking ? 'Đang kiểm tra SĐT...' : credentialsLoading ? 'Đang tải...' : form.processing ? 'Đang lưu...' : createdRepair ? 'Lưu thay đổi' : 'Tiếp tục' }}
                </ActionButton>
            </div>
            <div v-else class="flex w-full items-center justify-between gap-2">
                <div class="flex shrink-0 items-center gap-0.5 sm:gap-1">
                    <button v-if="progressModalRef?.footerShowCancel" type="button" class="whitespace-nowrap rounded-lg px-2 py-1.5 text-xs font-semibold text-rose-600 transition hover:bg-rose-50 sm:px-3" :disabled="progressModalRef?.footerBusy" @click="progressModalRef.cancelRepair()">Hủy phiếu</button>
                    <button v-if="createdRepair" type="button" class="inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-xs font-semibold text-slate-600 transition hover:bg-blue-50 hover:text-blue-700 sm:px-3" title="Lịch sử" aria-label="Lịch sử" @click="progressModalRef?.openHistory()"><History class="h-4 w-4 sm:h-3.5 sm:w-3.5" /> <span class="hidden sm:inline">Lịch sử</span></button>
                </div>
                <div class="flex min-w-0 items-center justify-end gap-1.5 sm:gap-2">
                    <ActionButton v-if="progressModalRef?.footerShowBack" variant="secondary" class="whitespace-nowrap !px-3 !py-2 !text-xs sm:!px-3.5 sm:!text-sm" @click="progressModalRef.returnToProgress()"><span class="sm:hidden">Tiến trình</span><span class="hidden sm:inline">Quay lại tiến trình</span></ActionButton>
                    <ActionButton v-if="!progressModalRef?.footerShowBack && ['pending', 'repairing', 'done'].includes(createdRepair?.status)" variant="secondary" class="whitespace-nowrap !px-3 !py-2 !text-xs sm:!px-3.5 sm:!text-sm" @click="step = 'intake'"><span class="sm:hidden">Sửa TT</span><span class="hidden sm:inline">Sửa thông tin</span></ActionButton>
                    <ActionButton v-if="createdRepair?.status === 'done'" variant="secondary" class="whitespace-nowrap !px-3 !py-2 !text-xs sm:!px-3.5 sm:!text-sm" @click="progressModalRef?.reopenRepair()"><span class="sm:hidden">Sửa quá trình</span><span class="hidden sm:inline">Sửa quá trình sửa</span></ActionButton>
                    <ActionButton v-if="progressModalRef?.footerShowSave" type="button" class="whitespace-nowrap !px-3.5 !py-2 !text-xs sm:!px-3.5 sm:!text-sm" :disabled="progressModalRef?.footerBusy" @click="progressModalRef.saveProgress()"><span class="sm:hidden">{{ progressModalRef?.footerActionShort }}</span><span class="hidden sm:inline">{{ progressModalRef?.footerActionLabel }}</span></ActionButton>
                </div>
            </div>
        </template>
    </BaseModal>
</template>
<style scoped>
.repair-search-attention:not(:focus) { animation: repair-search-glow 1.6s ease-in-out infinite; }
@keyframes repair-search-glow {
    0%, 100% { box-shadow: 0 0 4px rgba(59, 130, 246, 0.25); }
    50% { box-shadow: 0 0 14px 3px rgba(59, 130, 246, 0.55); }
}
@media (prefers-reduced-motion: reduce) {
    .repair-search-attention:not(:focus) { animation: none; }
}
</style>
