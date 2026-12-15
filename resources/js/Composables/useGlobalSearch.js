import { computed, onBeforeUnmount, ref, watch } from 'vue'
import api from '@/Services/api'
import { router } from '@inertiajs/vue3'

/**
 * Logic tìm kiếm toàn hệ thống dùng chung (ô tìm của từng trang + cửa sổ Ctrl+K).
 * Chỉ gọi API khi `enabled` = true, nên gõ tìm trong trang không phát sinh request toàn hệ thống.
 */
export function useGlobalSearch(query, { enabled = ref(true), onSelected = null } = {}) {
    const results = ref([])
    const more = ref([])
    const expanded = ref('')
    const selected = ref(null)
    const searchUrl = ref(null)
    const loading = ref(false)
    const activeIndex = ref(-1)
    let timer = null
    let controller = null
    let requestId = 0

    const reset = () => {
        clearTimeout(timer)
        controller?.abort()
        requestId += 1
        results.value = []
        more.value = []
        searchUrl.value = null
        loading.value = false
        activeIndex.value = -1
    }

    const fetchResults = (keyword, { silent = false } = {}) => {
        clearTimeout(timer)
        controller?.abort()
        requestId += 1
        const id = requestId
        loading.value = true
        timer = setTimeout(async () => {
            controller = new AbortController()
            try {
                const { data } = await api.get('/api/global-search', { params: { q: keyword, ...(expanded.value ? { expand: expanded.value } : {}) }, signal: controller.signal })
                if (id === requestId) {
                    results.value = data.results || []
                    more.value = data.more || []
                    searchUrl.value = data.search_url || null
                }
            } catch (error) {
                if (error.name !== 'CanceledError' && id === requestId) { results.value = []; more.value = []; searchUrl.value = null }
            } finally {
                if (id === requestId) loading.value = false
            }
        }, silent ? 0 : 180)
    }

    watch([query, enabled], ([value, isEnabled]) => {
        reset()
        expanded.value = ''
        selected.value = null
        const keyword = String(value ?? '').trim()
        if (!isEnabled || keyword.length < 2) return
        fetchResults(keyword)
    })

    // "Xem thêm": nhóm được chọn hiện nhiều kết quả hơn ngay trong ô tìm.
    const expand = (type) => {
        const keyword = String(query.value ?? '').trim()
        if (!type || keyword.length < 2) return
        expanded.value = type
        activeIndex.value = -1
        fetchResults(keyword, { silent: true })
    }

    onBeforeUnmount(reset)

    // Gom kết quả theo nhóm (giữ thứ tự xuất hiện); index là vị trí trong danh sách phẳng để điều hướng bằng phím
    const groups = computed(() => {
        const map = new Map()
        results.value.forEach((result, index) => {
            if (!map.has(result.type)) map.set(result.type, { type: result.type, items: [] })
            map.get(result.type).items.push({ result, index })
        })
        return [...map.values()]
    })

    // Đóng ô tìm rồi chuyển đến trang tra cứu / trang danh sách tương ứng.
    const go = (url) => {
        if (!url) return
        onSelected?.()
        router.visit(url)
    }

    // Bấm một kết quả: xem tóm tắt, danh sách kết quả vẫn giữ nguyên phía sau.
    const select = (result) => { selected.value = result || null }

    // Trả về true nếu phím đã được xử lý (mũi tên / Enter trên kết quả đang chọn).
    const handleKey = (event) => {
        const total = results.value.length
        // Enter khi chưa chọn dòng nào: tra cứu đầy đủ từ khóa.
        if (event.key === 'Enter' && activeIndex.value < 0 && searchUrl.value) {
            event.preventDefault()
            go(searchUrl.value)
            return true
        }
        if (!total) return false
        if (event.key === 'ArrowDown') {
            event.preventDefault()
            activeIndex.value = (activeIndex.value + 1) % total
            return true
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault()
            activeIndex.value = activeIndex.value <= 0 ? total - 1 : activeIndex.value - 1
            return true
        }
        if (event.key === 'Enter' && activeIndex.value >= 0) {
            event.preventDefault()
            select(results.value[activeIndex.value])
            return true
        }
        return false
    }

    return { results, more, searchUrl, loading, activeIndex, groups, selected, select, go, handleKey, reset, expand }
}
