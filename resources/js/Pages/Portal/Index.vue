<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import api from '@/Services/api'
import { useConfirm } from '@/Composables/useConfirm'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    canManage: Boolean,
    settings: Object,
    registrations: { type: Array, default: () => [] },
    redemptions: { type: Array, default: () => [] },
    giftList: { type: Array, default: () => [] },
    promotions: { type: Array, default: () => [] },
    monitor: Object,
})

const confirmBox = useConfirm()
const ask = (title, message, confirmText, action) => confirmBox.show({ title, message, confirmText, cancelText: 'Hủy', onConfirm: () => action() })
const tabs = [
    { key: 'registrations', label: 'Duyệt đăng ký' },
    { key: 'redemptions', label: 'Quà chờ nhận' },
    { key: 'gifts', label: 'Quà tặng' },
    { key: 'promotions', label: 'Khuyến mãi' },
    { key: 'monitor', label: 'Giám sát truy cập' },
    { key: 'settings', label: 'Cấu hình' },
]
const tab = ref('registrations')
const busy = ref(false)
const notice = ref({ type: '', text: '' })

const pendingCount = computed(() => props.registrations.filter((r) => r.status === 'pending').length)
const waitingCount = computed(() => props.redemptions.filter((r) => r.status === 'reserved').length)

const say = (text, type = 'ok') => { notice.value = { type, text } }

// Tự cập nhật ngầm mỗi 15 giây khi tab đang mở (chỉ tải các nhóm dữ liệu thay đổi thường xuyên); báo khi có việc mới.
const lastUpdate = ref('')
let liveTimer = null
const refreshLive = () => {
    if (document.visibilityState !== 'visible' || busy.value) return
    router.reload({
        only: ['registrations', 'redemptions', 'monitor', 'giftList', 'promotions'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => { lastUpdate.value = new Date().toLocaleTimeString('vi-VN') },
    })
}
onMounted(() => { lastUpdate.value = new Date().toLocaleTimeString('vi-VN'); liveTimer = setInterval(refreshLive, 15000); document.addEventListener('visibilitychange', refreshLive) })
onBeforeUnmount(() => { clearInterval(liveTimer); document.removeEventListener('visibilitychange', refreshLive) })
watch(pendingCount, (now, before) => { if (now > before) say(`Có ${now - before} đăng ký mới chờ duyệt.`) })
watch(waitingCount, (now, before) => { if (now > before) say(`Có ${now - before} lượt giữ quà mới.`) })
const call = async (fn, okText) => {
    busy.value = true
    try {
        await fn()
        if (okText) say(okText)
        router.reload({ preserveScroll: true })
    } catch (error) {
        say(error?.response?.data?.message || Object.values(error?.response?.data?.errors || {})[0]?.[0] || 'Thao tác không thành công.', 'err')
    } finally {
        busy.value = false
    }
}

// ----- Đăng ký chờ duyệt
const rejectReason = reactive({})
const approve = (r, linkId = null) => ask('Duyệt đăng ký', linkId ? `Gắn đăng ký này vào khách đã có "${r.matched.full_name}"?` : `Tạo khách hàng mới "${r.full_name}"?`, 'Duyệt',
    () => call(() => api.post(route('portal.admin.approve', r.id), linkId ? { link_customer_id: linkId } : {}), 'Đã duyệt đăng ký.'))
const reject = (r) => call(() => api.post(route('portal.admin.reject', r.id), { reason: rejectReason[r.id] || null }), 'Đã từ chối đăng ký.')

// ----- Quà chờ nhận
const pickup = reactive({})   // id -> { open, method, last4, samples }
const openPickup = async (r) => {
    pickup[r.id] = pickup[r.id] || { open: false, method: 'code_phone', last4: '', samples: [] }
    pickup[r.id].open = !pickup[r.id].open
    if (pickup[r.id].open && r.has_face && !pickup[r.id].samples.length) {
        try { pickup[r.id].samples = (await api.get(route('portal.admin.samples', r.customer_id))).data.samples } catch { /* không có ảnh mẫu */ }
    }
}
const fulfil = (r) => call(() => api.post(route('portal.admin.fulfil', r.id), { method: pickup[r.id].method, phone_last4: pickup[r.id].method === 'code_phone' ? pickup[r.id].last4 : null }), 'Đã xác nhận giao quà và trừ điểm.')
const cancelRedemption = (r) => ask('Hủy giữ quà', `Hủy lượt giữ "${r.gift}" của ${r.customer}? Điểm không bị trừ.`, 'Hủy giữ quà',
    () => call(() => api.post(route('portal.admin.cancel', r.id), {}), 'Đã hủy lượt giữ quà.'))
const statusLabel = { reserved: ['Chờ nhận', 'wa'], fulfilled: ['Đã giao', 'ok'], cancelled: ['Đã hủy', 'gr'], expired: ['Hết hạn', 'gr'], pending: ['Chờ duyệt', 'wa'], approved: ['Đã duyệt', 'ok'], rejected: ['Từ chối', 'er'] }

// ----- Quà tặng
const emptyGift = () => ({ id: null, name: '', description: '', points_cost: 500, stock: null, per_customer_limit: null, is_active: true, promotion_id: null })
const giftForm = ref(emptyGift())
const editGift = (g) => { giftForm.value = { ...g } }
const saveGift = () => {
    const f = giftForm.value
    const body = { name: f.name, description: f.description || null, points_cost: Number(f.points_cost), stock: f.stock === '' || f.stock === null ? null : Number(f.stock), per_customer_limit: f.per_customer_limit === '' || f.per_customer_limit === null ? null : Number(f.per_customer_limit), is_active: !!f.is_active, promotion_id: f.promotion_id || null }
    call(async () => { f.id ? await api.put(route('portal.admin.gifts.update', f.id), body) : await api.post(route('portal.admin.gifts.create'), body); giftForm.value = emptyGift() }, 'Đã lưu quà tặng.')
}
const deleteGift = (g) => ask('Xóa quà', `Xóa quà "${g.name}"?`, 'Xóa',
    () => call(() => api.delete(route('portal.admin.gifts.delete', g.id)), 'Đã xóa quà.'))

// ----- Khuyến mãi
const days = [['1', 'T2'], ['2', 'T3'], ['3', 'T4'], ['4', 'T5'], ['5', 'T6'], ['6', 'T7'], ['0', 'CN']]
const emptyPromo = () => ({ id: null, name: '', type: 'multiplier', status: 'draft', starts_at: '', ends_at: '', factor: 2, weekdays: [], description: '', show_on_portal: true })
const promoForm = ref(emptyPromo())
const editPromo = (p) => {
    promoForm.value = { id: p.id, name: p.name, type: p.type, status: p.status, starts_at: (p.starts_at || '').slice(0, 10), ends_at: (p.ends_at || '').slice(0, 10), factor: p.config?.factor ?? 2, weekdays: (p.config?.weekdays || []).map(String), description: p.description || '', show_on_portal: !!p.show_on_portal }
}
const savePromo = () => {
    const f = promoForm.value
    const body = { name: f.name, description: f.description || null, show_on_portal: !!f.show_on_portal, type: f.type, status: f.status, starts_at: f.starts_at || null, ends_at: f.ends_at || null, factor: f.type === 'multiplier' ? Number(f.factor) : null, weekdays: f.type === 'multiplier' ? f.weekdays.map(Number) : [] }
    call(async () => { f.id ? await api.put(route('portal.admin.promotions.update', f.id), body) : await api.post(route('portal.admin.promotions.create'), body); promoForm.value = emptyPromo() }, 'Đã lưu chương trình.')
}
const deletePromo = (p) => ask('Xóa chương trình', `Xóa "${p.name}"? Các quà gắn vào sẽ thành quà không thuộc chương trình nào.`, 'Xóa',
    () => call(() => api.delete(route('portal.admin.promotions.delete', p.id)), 'Đã xóa chương trình.'))
const promoTypeLabel = { multiplier: 'Nhân điểm khi mua hàng', redeem: 'Đổi điểm lấy quà' }
const promoStatusLabel = { draft: ['Nháp', 'gr'], active: ['Đang bật', 'ok'], ended: ['Đã kết thúc', 'gr'] }
const dateText = (value) => (value ? new Date(value).toLocaleDateString('vi-VN') : '—')

// ----- Giám sát + cấu hình
const unlock = (ip) => call(() => api.post(route('portal.admin.unlock'), { ip }), 'Đã mở khóa thiết bị.')
const maxHour = computed(() => Math.max(1, ...(props.monitor?.hours || [0])))
const actionLabel = { visit: 'Mở trang', login_pin: 'Đăng nhập PIN', login_face: 'Đăng nhập khuôn mặt', register: 'Đăng ký mới', reserve: 'Giữ quà', cancel: 'Hủy giữ quà', set_pin: 'Đặt PIN', unlock: 'Mở khóa' }
const settingsForm = ref({ ...props.settings })
const saveSettings = () => call(() => api.put(route('portal.admin.settings'), {
    portal_enabled: !!settingsForm.value.portal_enabled,
    portal_remote_enabled: !!settingsForm.value.portal_remote_enabled,
    portal_face_enabled: !!settingsForm.value.portal_face_enabled,
    portal_hold_days: Number(settingsForm.value.portal_hold_days),
}), 'Đã lưu cấu hình.')
const portalUrl = computed(() => `${location.origin}/khach`)
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4 p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-bold text-slate-800">Cổng khách hàng</h1>
                <p class="text-xs text-slate-500">Trang khách tự đăng ký, tra điểm, giữ quà: <a :href="portalUrl" target="_blank" rel="noopener" class="font-mono text-blue-700 underline">{{ portalUrl }}</a> · tự cập nhật ngầm, lần cuối {{ lastUpdate }}</p>
            </div>
            <div class="flex flex-wrap gap-2 text-xs">
                <span class="rounded-full bg-amber-100 px-3 py-1 font-semibold text-amber-800">{{ pendingCount }} đăng ký chờ duyệt</span>
                <span class="rounded-full bg-amber-100 px-3 py-1 font-semibold text-amber-800">{{ waitingCount }} quà chờ nhận</span>
            </div>
        </div>

        <div class="flex flex-wrap gap-1 border-b border-slate-200">
            <button v-for="t in tabs" :key="t.key" type="button" class="-mb-px border-b-2 px-3 py-2 text-sm font-semibold" :class="tab === t.key ? 'border-emerald-600 text-emerald-700' : 'border-transparent text-slate-500 hover:text-slate-800'" @click="tab = t.key">{{ t.label }}</button>
        </div>

        <p v-if="notice.text" class="rounded-lg px-3 py-2 text-sm font-medium" :class="notice.type === 'err' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'" role="status">{{ notice.text }}</p>
        <p v-if="!canManage" class="rounded-lg bg-slate-100 px-3 py-2 text-xs text-slate-600">Bạn chỉ có quyền xem. Cần quyền sửa khách hàng để duyệt và xác nhận.</p>

        <!-- Duyệt đăng ký -->
        <section v-if="tab === 'registrations'" class="space-y-3">
            <p v-if="!registrations.length" class="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-500">Chưa có đăng ký nào.</p>
            <article v-for="r in registrations" :key="r.id" class="rounded-xl border border-slate-200 bg-white p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2"><b class="text-slate-800">{{ r.full_name }}</b><span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="{ 'bg-amber-100 text-amber-800': statusLabel[r.status][1] === 'wa', 'bg-emerald-100 text-emerald-800': statusLabel[r.status][1] === 'ok', 'bg-red-100 text-red-800': statusLabel[r.status][1] === 'er' }">{{ statusLabel[r.status][0] }}</span></div>
                        <p class="text-sm text-slate-600">{{ r.phone }} · sinh {{ r.birthday || '—' }} · gửi {{ r.created_at }} · {{ r.channel === 'remote' ? 'từ xa' : 'tại cửa hàng' }} ({{ r.ip }})</p>
                        <p v-if="r.matched" class="mt-1 text-sm font-medium text-amber-700">Có thể trùng khách đã có: {{ r.matched.full_name }} ({{ r.matched.code }}, {{ r.matched.phone || 'không có SĐT' }})</p>
                        <p v-if="r.reject_reason" class="mt-1 text-sm text-slate-500">Lý do từ chối: {{ r.reject_reason }}</p>
                    </div>
                    <div v-if="r.photos" class="flex gap-2">
                        <img v-for="i in r.photos" :key="i" :src="route('portal.admin.photo', { registration: r.id, index: i - 1 })" alt="Ảnh đăng ký để đối chiếu" class="h-24 w-20 rounded-lg border border-slate-200 object-cover">
                    </div>
                </div>
                <div v-if="r.status === 'pending' && canManage" class="mt-3 flex flex-wrap items-center gap-2">
                    <button type="button" class="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50" :disabled="busy" @click="approve(r)">Duyệt, tạo khách mới</button>
                    <button v-if="r.matched" type="button" class="rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50" :disabled="busy" @click="approve(r, r.matched.id)">Duyệt, gắn vào khách đã có</button>
                    <input v-model="rejectReason[r.id]" type="text" maxlength="200" placeholder="Lý do từ chối (không bắt buộc)" aria-label="Lý do từ chối" class="h-9 min-w-[14rem] flex-1 rounded-lg border border-slate-200 px-3 text-sm">
                    <button type="button" class="rounded-lg border border-red-200 px-3 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50" :disabled="busy" @click="reject(r)">Từ chối</button>
                </div>
            </article>
        </section>

        <!-- Quà chờ nhận -->
        <section v-if="tab === 'redemptions'" class="space-y-3">
            <p v-if="!redemptions.length" class="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-500">Chưa có lượt giữ quà nào.</p>
            <article v-for="r in redemptions" :key="r.id" class="rounded-xl border border-slate-200 bg-white p-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2"><b class="font-mono text-slate-800">{{ r.code }}</b><span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="{ 'bg-amber-100 text-amber-800': statusLabel[r.status][1] === 'wa', 'bg-emerald-100 text-emerald-800': statusLabel[r.status][1] === 'ok', 'bg-slate-100 text-slate-600': statusLabel[r.status][1] === 'gr' }">{{ statusLabel[r.status][0] }}</span></div>
                        <p class="text-sm text-slate-700">{{ r.customer }} ({{ r.customer_code }}) · {{ r.gift }} · {{ r.points.toLocaleString('vi-VN') }} điểm</p>
                        <p class="text-xs text-slate-500">Đặt {{ r.reserved_at }} ({{ r.channel === 'remote' ? 'từ xa' : 'tại cửa hàng' }}) · hạn nhận {{ r.expires_at }}<template v-if="r.verify_method"> · xác minh: {{ r.verify_method === 'face' ? 'khuôn mặt' : 'mã + 4 số cuối SĐT' }}</template></p>
                    </div>
                    <div v-if="r.status === 'reserved' && canManage" class="flex gap-2">
                        <button type="button" class="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700" @click="openPickup(r)">Xác nhận khi khách đến</button>
                        <button type="button" class="rounded-lg border border-slate-200 px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50" @click="cancelRedemption(r)">Hủy</button>
                    </div>
                </div>
                <div v-if="pickup[r.id]?.open" class="mt-3 space-y-3 rounded-lg bg-slate-50 p-3">
                    <p class="text-sm font-semibold text-slate-700">Xác minh người nhận trước khi giao quà và trừ điểm</p>
                    <div class="flex flex-wrap gap-4 text-sm">
                        <label class="flex items-center gap-2"><input v-model="pickup[r.id].method" type="radio" value="code_phone"> Mã nhận quà + 4 số cuối SĐT</label>
                        <label class="flex items-center gap-2"><input v-model="pickup[r.id].method" type="radio" value="face"> Đối chiếu khuôn mặt</label>
                    </div>
                    <div v-if="pickup[r.id].method === 'code_phone'"><input v-model="pickup[r.id].last4" type="text" inputmode="numeric" maxlength="4" placeholder="4 số cuối SĐT" aria-label="4 số cuối số điện thoại" class="h-9 w-40 rounded-lg border border-slate-200 px-3 text-sm"></div>
                    <div v-else>
                        <p v-if="!pickup[r.id].samples.length" class="text-sm text-slate-500">Khách chưa có ảnh mẫu khuôn mặt, hãy dùng cách mã + 4 số cuối SĐT.</p>
                        <div v-else class="flex gap-2"><img v-for="(src, i) in pickup[r.id].samples" :key="i" :src="src" alt="Ảnh mẫu của khách" class="h-28 w-24 rounded-lg border border-slate-200 object-cover"></div>
                        <p class="mt-1 text-xs text-slate-500">So khuôn mặt người đứng trước quầy với ảnh mẫu rồi mới xác nhận.</p>
                    </div>
                    <button type="button" class="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50" :disabled="busy || (pickup[r.id].method === 'code_phone' && pickup[r.id].last4.length !== 4)" @click="fulfil(r)">Giao quà và trừ {{ r.points.toLocaleString('vi-VN') }} điểm</button>
                </div>
            </article>
        </section>

        <!-- Quà tặng -->
        <section v-if="tab === 'gifts'" class="grid gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(280px,2fr)]">
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-slate-200 text-left text-xs text-slate-500"><th class="p-3">Quà</th><th class="p-3">Điểm</th><th class="p-3">Tồn</th><th class="p-3">Chương trình</th><th class="p-3"></th></tr></thead>
                    <tbody>
                        <tr v-for="g in giftList" :key="g.id" class="border-b border-slate-100">
                            <td class="p-3"><b>{{ g.name }}</b><span v-if="!g.is_active" class="ml-2 rounded bg-slate-100 px-1.5 text-xs text-slate-500">Đang tắt</span><p class="text-xs text-slate-500">{{ g.description }}</p></td>
                            <td class="p-3">{{ Number(g.points_cost).toLocaleString('vi-VN') }}</td>
                            <td class="p-3">{{ g.stock === null ? 'Không giới hạn' : g.stock }}</td>
                            <td class="p-3">{{ g.promotion?.name || '—' }}</td>
                            <td class="p-3 text-right"><template v-if="canManage"><button type="button" class="mr-2 text-blue-700 underline" @click="editGift(g)">Sửa</button><button type="button" class="text-red-700 underline" @click="deleteGift(g)">Xóa</button></template></td>
                        </tr>
                        <tr v-if="!giftList.length"><td colspan="5" class="p-6 text-center text-slate-500">Chưa có quà nào. Thêm quà ở khung bên phải.</td></tr>
                    </tbody>
                </table>
            </div>
            <form v-if="canManage" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4" @submit.prevent="saveGift">
                <h2 class="font-bold text-slate-800">{{ giftForm.id ? 'Sửa quà' : 'Thêm quà' }}</h2>
                <label class="block text-xs font-semibold text-slate-600">Tên quà<input v-model="giftForm.name" required maxlength="160" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                <label class="block text-xs font-semibold text-slate-600">Mô tả (không bắt buộc)<input v-model="giftForm.description" maxlength="500" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                <div class="grid grid-cols-3 gap-3">
                    <label class="block text-xs font-semibold text-slate-600">Điểm đổi<input v-model="giftForm.points_cost" type="number" min="1" required class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                    <label class="block text-xs font-semibold text-slate-600">Tồn kho<input v-model="giftForm.stock" type="number" min="0" placeholder="∞" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                    <label class="block text-xs font-semibold text-slate-600">Tối đa / khách<input v-model="giftForm.per_customer_limit" type="number" min="1" placeholder="∞" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                </div>
                <label class="block text-xs font-semibold text-slate-600">Thuộc chương trình đổi quà
                    <select v-model="giftForm.promotion_id" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"><option :value="null">Không (luôn có thể đổi)</option><option v-for="p in promotions.filter((x) => x.type === 'redeem')" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                </label>
                <label class="flex items-center gap-2 text-sm"><input v-model="giftForm.is_active" type="checkbox"> Đang cho khách đổi</label>
                <div class="flex gap-2"><button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" :disabled="busy">Lưu quà</button><button v-if="giftForm.id" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm" @click="giftForm = emptyGift()">Bỏ sửa</button></div>
            </form>
        </section>

        <!-- Khuyến mãi -->
        <section v-if="tab === 'promotions'" class="grid gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(280px,2fr)]">
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-slate-200 text-left text-xs text-slate-500"><th class="p-3">Chương trình</th><th class="p-3">Thời gian</th><th class="p-3">Trạng thái</th><th class="p-3"></th></tr></thead>
                    <tbody>
                        <tr v-for="p in promotions" :key="p.id" class="border-b border-slate-100">
                            <td class="p-3"><b>{{ p.name }}</b><p class="text-xs text-slate-500">{{ promoTypeLabel[p.type] }}<template v-if="p.type === 'multiplier'"> · x{{ p.config?.factor }}<template v-if="(p.config?.weekdays || []).length"> · {{ (p.config.weekdays || []).map((d) => days.find((x) => x[0] === String(d))?.[1]).join(', ') }}</template></template></p></td>
                            <td class="p-3">{{ dateText(p.starts_at) }} – {{ dateText(p.ends_at) }}</td>
                            <td class="p-3"><span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="p.status === 'active' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'">{{ promoStatusLabel[p.status][0] }}</span></td>
                            <td class="p-3 text-right"><template v-if="canManage"><button type="button" class="mr-2 text-blue-700 underline" @click="editPromo(p)">Sửa</button><button type="button" class="text-red-700 underline" @click="deletePromo(p)">Xóa</button></template></td>
                        </tr>
                        <tr v-if="!promotions.length"><td colspan="4" class="p-6 text-center text-slate-500">Chưa có chương trình nào.</td></tr>
                    </tbody>
                </table>
                <p class="border-t border-slate-100 p-3 text-xs text-slate-500">Chương trình “Nhân điểm” áp dụng tự động cho điểm tích từ hóa đơn bán trong thời gian chương trình đang bật. Chương trình “Đổi quà” quyết định các quà gắn vào có hiện cho khách hay không.</p>
            </div>
            <form v-if="canManage" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4" @submit.prevent="savePromo">
                <h2 class="font-bold text-slate-800">{{ promoForm.id ? 'Sửa chương trình' : 'Tạo chương trình mới' }}</h2>
                <label class="block text-xs font-semibold text-slate-600">Tên chương trình<input v-model="promoForm.name" required maxlength="160" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
 <label class="block text-xs font-semibold text-slate-600">Nội dung hiển thị cho khách (không bắt buộc)<textarea v-model="promoForm.description" rows="2" maxlength="500" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm font-normal" placeholder="Ví dụ: Cuối tuần này nhân đôi điểm cho mọi hóa đơn"></textarea></label>
                <label class="flex items-center gap-2 text-sm"><input v-model="promoForm.show_on_portal" type="checkbox"> Thông báo cho khách trên cổng khách hàng khi chương trình đang chạy</label>
                <label class="block text-xs font-semibold text-slate-600">Loại<select v-model="promoForm.type" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"><option value="multiplier">Nhân điểm khi mua hàng</option><option value="redeem">Đổi điểm lấy quà</option></select></label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="block text-xs font-semibold text-slate-600">Từ ngày<input v-model="promoForm.starts_at" type="date" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                    <label class="block text-xs font-semibold text-slate-600">Đến ngày<input v-model="promoForm.ends_at" type="date" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                </div>
                <template v-if="promoForm.type === 'multiplier'">
                    <label class="block text-xs font-semibold text-slate-600">Hệ số nhân điểm (1 đến 10)<input v-model="promoForm.factor" type="number" min="1" max="10" step="0.5" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"></label>
                    <fieldset><legend class="text-xs font-semibold text-slate-600">Chỉ áp dụng vào các ngày (để trống = mọi ngày)</legend><div class="mt-1 flex flex-wrap gap-2"><label v-for="d in days" :key="d[0]" class="flex items-center gap-1 text-sm"><input v-model="promoForm.weekdays" type="checkbox" :value="d[0]"> {{ d[1] }}</label></div></fieldset>
                </template>
                <label class="block text-xs font-semibold text-slate-600">Trạng thái<select v-model="promoForm.status" class="mt-1 h-10 w-full rounded-lg border border-slate-200 px-3 text-sm font-normal"><option value="draft">Nháp</option><option value="active">Đang bật</option><option value="ended">Đã kết thúc</option></select></label>
                <div class="flex gap-2"><button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" :disabled="busy">Lưu chương trình</button><button v-if="promoForm.id" type="button" class="rounded-lg border border-slate-200 px-4 py-2 text-sm" @click="promoForm = emptyPromo()">Bỏ sửa</button></div>
            </form>
        </section>

        <!-- Giám sát -->
        <section v-if="tab === 'monitor'" class="space-y-4">
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                <div class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-xs text-slate-500">Lượt truy cập hôm nay</p><b class="text-2xl">{{ monitor.visits_today }}</b></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-xs text-slate-500">Trong đó từ xa</p><b class="text-2xl">{{ monitor.remote_today }}</b></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-xs text-slate-500">Đăng ký mới</p><b class="text-2xl">{{ monitor.registrations_today }}</b></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-xs text-slate-500">Nhận diện mặt thành công</p><b class="text-2xl">{{ monitor.face_success_rate === null ? '—' : monitor.face_success_rate + '%' }}</b></div>
                <div class="rounded-xl border border-slate-200 bg-white p-4"><p class="text-xs text-slate-500">Lượt giữ quà</p><b class="text-2xl">{{ monitor.reserve_today }}</b></div>
            </div>
            <div v-if="monitor.locked.length" class="rounded-xl border border-amber-300 bg-amber-50 p-4">
                <h2 class="font-bold text-slate-800">Thiết bị đang bị tạm khóa</h2>
                <div v-for="d in monitor.locked" :key="d.ip" class="mt-2 flex flex-wrap items-center gap-3 text-sm"><span>{{ d.ip }}: {{ d.failures }} lần sai gần đây</span><button v-if="canManage" type="button" class="rounded-lg border border-amber-400 bg-white px-3 py-1 text-xs font-semibold" @click="unlock(d.ip)">Mở khóa</button></div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                <h2 class="font-bold text-slate-800">Lượt truy cập theo giờ (hôm nay)</h2>
                <div class="mt-3 flex h-36 items-end gap-1" role="img" aria-label="Biểu đồ lượt truy cập theo giờ">
                    <div v-for="(n, h) in monitor.hours" :key="h" class="flex flex-1 flex-col items-center justify-end gap-1"><div class="w-full rounded-t bg-teal-700" :style="{ height: Math.max(2, (n / maxHour) * 110) + 'px' }" :title="n + ' lượt'"></div><span class="text-[10px] text-slate-500">{{ h }}</span></div>
                </div>
            </div>
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <h2 class="p-4 pb-0 font-bold text-slate-800">Thiết bị đã truy cập</h2>
                <p class="px-4 text-xs text-slate-500">Mỗi thiết bị được nhận biết bằng một mã ngẫu nhiên lưu trên chính thiết bị đó. Chỉ ghi loại máy, ngôn ngữ, múi giờ, kích thước màn hình và loại kết nối.</p>
                <table class="mt-2 w-full text-sm">
                    <thead><tr class="border-b border-slate-200 text-left text-xs text-slate-500"><th class="p-3">Thiết bị</th><th class="p-3">Kênh</th><th class="p-3">Màn hình</th><th class="p-3">Ngôn ngữ / múi giờ</th><th class="p-3">Lượt</th><th class="p-3">Khách đã đăng nhập</th><th class="p-3">Lần cuối</th></tr></thead>
                    <tbody>
                        <tr v-for="d in monitor.devices" :key="d.id" class="border-b border-slate-100">
                            <td class="p-3">{{ d.device }} · {{ d.ip }}</td>
                            <td class="p-3">{{ d.channel === 'remote' ? 'Từ xa' : 'Cửa hàng' }}</td>
                            <td class="p-3">{{ d.screen || '—' }}</td>
                            <td class="p-3">{{ d.lang || '—' }} · {{ d.tz || '—' }}</td>
                            <td class="p-3">{{ d.visits }}</td>
                            <td class="p-3">{{ d.customer || '—' }}</td>
                            <td class="p-3 whitespace-nowrap">{{ d.last_seen }}</td>
                        </tr>
                        <tr v-if="!monitor.devices.length"><td colspan="7" class="p-6 text-center text-slate-500">Chưa có thiết bị nào.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-slate-200 text-left text-xs text-slate-500"><th class="p-3">Giờ</th><th class="p-3">Kênh</th><th class="p-3">Thiết bị</th><th class="p-3">Hành động</th><th class="p-3">Khách</th><th class="p-3">Kết quả</th></tr></thead>
                    <tbody>
                        <tr v-for="(l, i) in monitor.logs" :key="i" class="border-b border-slate-100">
                            <td class="p-3 whitespace-nowrap">{{ l.time }}</td>
                            <td class="p-3">{{ l.channel === 'remote' ? 'Từ xa' : 'Cửa hàng' }}</td>
                            <td class="p-3">{{ l.device }} · {{ l.ip }}</td>
                            <td class="p-3">{{ actionLabel[l.action] || l.action }}</td>
                            <td class="p-3">{{ l.customer || '—' }}</td>
                            <td class="p-3"><span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="l.result === 'ok' ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800'">{{ l.result === 'ok' ? 'Thành công' : 'Thất bại' }}</span></td>
                        </tr>
                        <tr v-if="!monitor.logs.length"><td colspan="6" class="p-6 text-center text-slate-500">Chưa có lượt truy cập nào.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Cấu hình -->
        <section v-if="tab === 'settings'" class="max-w-xl space-y-4 rounded-xl border border-slate-200 bg-white p-5">
            <label class="flex items-start gap-3 text-sm"><input v-model="settingsForm.portal_enabled" type="checkbox" class="mt-1"><span><b>Mở cổng khách hàng</b><br><span class="text-slate-500">Tắt để đóng hoàn toàn trang /khach.</span></span></label>
            <label class="flex items-start gap-3 text-sm"><input v-model="settingsForm.portal_remote_enabled" type="checkbox" class="mt-1"><span><b>Cho phép truy cập từ xa (Internet)</b><br><span class="text-slate-500">Tắt thì chỉ khách ở trong mạng cửa hàng dùng được, dù Tailscale Funnel đang bật.</span></span></label>
            <label class="flex items-start gap-3 text-sm"><input v-model="settingsForm.portal_face_enabled" type="checkbox" class="mt-1"><span><b>Cho phép quét khuôn mặt trên cổng khách</b><br><span class="text-slate-500">Cần bật “Nhận diện khuôn mặt” ở Cài đặt → Khách hàng{{ settings.face_recognition_enabled ? '' : ' (hiện đang tắt)' }}.</span></span></label>
            <label class="block text-sm font-semibold">Số ngày giữ quà<input v-model="settingsForm.portal_hold_days" type="number" min="1" max="60" class="mt-1 block h-10 w-32 rounded-lg border border-slate-200 px-3 font-normal"></label>
            <button v-if="canManage" type="button" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" :disabled="busy" @click="saveSettings">Lưu cấu hình</button>
        </section>
    </div>
</template>
