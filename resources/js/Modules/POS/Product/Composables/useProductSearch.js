import {
    ref,
    watch,
    onMounted,
    onBeforeUnmount,
} from 'vue'
import { productService } from '@/Modules/POS/Product/Services/productService'
import { useEventBus } from '@/Composables/useEventBus'
import { useReferenceData } from '@/Stores/referenceData'
import { usePage } from '@inertiajs/vue3'
import { cacheOfflineProducts, readOfflineProducts } from '@/utils/offlinePos'
import { onLiveChange } from '@/Services/liveSync'

export function useProductSearch(emit) {

    /*
    |--------------------------------------------------------------------------
    | STATE
    |--------------------------------------------------------------------------
    */

    const keyword = ref('')

    const categoryId = ref('')

    // Kiểu sắp xếp: nhớ lại lựa chọn lần trước của người bán trên thiết bị này
    const SORT_STORAGE_KEY = 'pos_product_sort'
    const readSavedSort = () => {
        try { return localStorage.getItem(SORT_STORAGE_KEY) || '' } catch { return '' }
    }
    const sort = ref(readSavedSort())

    const products = ref([])

    const { categories } = useReferenceData()
    const page = usePage()

    const loading = ref(false)

    let timeout = null
    let latestRequest = 0
    let abortController = null // huỷ yêu cầu cũ khi người dùng gõ tiếp, đỡ tốn máy chủ và không chặn yêu cầu mới

    // Sự kiện
    const {

        onEvent,

        offEvent,

    } = useEventBus()

    /*
    |--------------------------------------------------------------------------
    | Tải Sản phẩm
    |--------------------------------------------------------------------------
    */

    // silent: nạp ngầm (không hiện trạng thái đang tải, không quét IMEI, giữ nguyên danh sách nếu lỗi mạng)
    const loadProducts = async (options = {}) => {

        const silent = options?.silent === true

        const requestId = ++latestRequest

        if (!silent) loading.value = true

        // Yêu cầu tìm kiếm trước đó chưa xong thì bỏ đi: kết quả của nó cũng không được dùng.
        abortController?.abort()
        const controller = new AbortController()
        abortController = controller

        try {

            const response =
                await productService.search(
                    keyword.value,
                    categoryId.value,
                    sort.value,
                    controller.signal
                )

            // Chỉ phản hồi mới nhất được phép thay catalog. Nếu phản hồi cũ
            // về sau khi vừa thanh toán, nó không được ghi đè giá lô kế tiếp.
            if (requestId !== latestRequest) return

            products.value = response
            loading.value = false // hiện kết quả ngay, việc lưu bản dùng khi mất mạng chạy nền
            if (Array.isArray(response) && response.length) {
                cacheOfflineProducts(page.props.auth?.user?.id || 'current', `${keyword.value.trim().toLowerCase()}|${categoryId.value}|${sort.value}`, response).catch(() => {})
            }

            /*
            |--------------------------------------------------------------------------
            | Không tìm thấy sản phẩm
            |--------------------------------------------------------------------------
            */

            if (
                !silent &&
                keyword.value &&
                response.length === 0
            ) {

                try {

                    const scanResult =
                        await productService.scan(
                            keyword.value
                        )

                    emit(
                        'product-scanned',
                        scanResult
                    )

                    keyword.value = ''

                } catch {

                    // IMEI không tồn tại
                }
            }

        } catch (error) {
            if (error?.code === 'ERR_CANCELED' || error?.name === 'CanceledError') return // bị thay bởi lần tìm mới hơn
            if (silent) return
            const cached = await readOfflineProducts(page.props.auth?.user?.id || 'current', `${keyword.value.trim().toLowerCase()}|${categoryId.value}|${sort.value}`).catch(() => null)
            if (requestId !== latestRequest) return
            products.value = cached?.products || []

        } finally {

            // Luôn tắt trạng thái đang tải khi đây là phản hồi mới nhất, kể cả khi nó là lần nạp ngầm.
            // Nếu không: nạp ngầm (tự động sau thanh toán / nhập hàng) vượt mặt lần nạp có hiển thị
            // "đang tải" thì không ai tắt loading => vòng quay vô tận.
            if (requestId === latestRequest) loading.value = false
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SEARCH
    |--------------------------------------------------------------------------
    */

    const searchProducts = () => {

        clearTimeout(timeout)

        timeout = setTimeout(
            () => {

                loadProducts()
            },
            // Gõ chữ: chờ ngắn để gộp các phím liên tiếp; đổi danh mục thì tìm ngay.
            120
        )
    }

    // Reset ô tìm sản phẩm
    const resetProductSearch = async () => {

        keyword.value = ''

        categoryId.value = ''

        products.value = []

        await loadProducts()
    }

    /*
    |--------------------------------------------------------------------------
    | WATCH
    |--------------------------------------------------------------------------
    */

    watch(
        keyword,
        () => {

            searchProducts()
        }
    )

    // Đổi danh mục: tìm ngay, không cần chờ như khi gõ chữ.
    watch(
        categoryId,
        () => {

            clearTimeout(timeout)
            loadProducts()
        }
    )

    // Đổi cách sắp xếp: lưu lại và tải ngay (không cần chờ gõ phím)
    watch(sort, (value) => {
        try { localStorage.setItem(SORT_STORAGE_KEY, value || '') } catch { /* bỏ qua */ }
        loadProducts()
    })

    /*
    |--------------------------------------------------------------------------
    | TỰ CẬP NHẬT NGẦM
    |--------------------------------------------------------------------------
    | Danh sách sản phẩm (giá, tồn, lô) tự nạp lại khi:
    |  - nơi khác vừa lưu dữ liệu (nhập hàng, sửa sản phẩm...) — cùng tab, tab khác, cửa sổ khác;
    |  - quay lại tab POS;
    |  - định kỳ khi POS đang mở (phòng trường hợp thay đổi đến từ máy khác).
    */
    const SILENT_MIN_INTERVAL = 8000
    const SILENT_POLL_INTERVAL = 45000
    let lastSilentLoad = Date.now()
    let silentTimer = null
    let silentPoll = null
    let catalogChannel = null
    let offLive = null

    const refreshSilently = (force = false) => {
        if (document.hidden) return
        if (!force && Date.now() - lastSilentLoad < SILENT_MIN_INTERVAL) return
        lastSilentLoad = Date.now()
        loadProducts({ silent: true })
    }

    // Gộp nhiều tín hiệu liên tiếp (một lần lưu có thể phát vài sự kiện) thành một lần nạp.
    const scheduleSilentRefresh = () => {
        clearTimeout(silentTimer)
        silentTimer = setTimeout(() => refreshSilently(true), 700)
    }
    const onVisible = () => { if (!document.hidden) refreshSilently() }
    const onStorage = (event) => { if (event.key === 'reference-data:version') scheduleSilentRefresh() }

    /*
    |--------------------------------------------------------------------------
    | MOUNT
    |--------------------------------------------------------------------------
    */

    onMounted(() => {

        loadProducts()

        window.addEventListener('reference-data:changed', scheduleSilentRefresh)
        window.addEventListener('storage', onStorage)
        document.addEventListener('visibilitychange', onVisible)
        window.addEventListener('focus', onVisible)
        if ('BroadcastChannel' in window) {
            catalogChannel = new BroadcastChannel('reference-data')
            catalogChannel.addEventListener('message', scheduleSilentRefresh)
        }
        silentPoll = setInterval(() => refreshSilently(), SILENT_POLL_INTERVAL)
        // Kho/danh mục/thương hiệu đổi ở máy khác: nạp lại ngầm.
        offLive = onLiveChange(['products', 'categories', 'brands', 'units'], scheduleSilentRefresh)

        onEvent(
            'products:refresh',
            loadProducts
        )


        onEvent(
            'pos:reset',
            resetProductSearch
        )
    })

    /*
    |--------------------------------------------------------------------------
    | UNMOUNT
    |--------------------------------------------------------------------------
    */

    onBeforeUnmount(() => {
        // Hủy bỏ timeout khi component bị hủy để tránh gọi API không cần thiết
        clearTimeout(timeout)
        clearTimeout(silentTimer)
        clearInterval(silentPoll)
        window.removeEventListener('reference-data:changed', scheduleSilentRefresh)
        window.removeEventListener('storage', onStorage)
        document.removeEventListener('visibilitychange', onVisible)
        window.removeEventListener('focus', onVisible)
        catalogChannel?.close()
        catalogChannel = null
        offLive?.()
        offLive = null

       offEvent(
            'products:refresh',
            loadProducts
        )

        offEvent(
            'pos:reset',
            resetProductSearch
        )
    })

    return {

        keyword,

        categoryId,

        sort,

        products,

        categories,

        loading,

        loadProducts,
    }
}
