import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'

// Cảnh báo hệ thống đang xảy ra (ổ đĩa, lịch chạy nền, mạng). Dùng chung cho banner gộp và quả chuông.
// Mỗi mục: level (danger | warning | info), title, summary (một dòng), message (đầy đủ), details (các dòng thông tin), url + action_label.
const RANK = { danger: 0, warning: 1, info: 2 }

export function useSystemAlerts() {
    const page = usePage()

    return computed(() => {
        const list = []

        const disk = page.props.diskHealth
        if (disk) {
            const danger = disk.level === 'danger'
            const details = []
            if (disk.used_percent !== null && disk.used_percent !== undefined) {
                details.push({ label: 'Đã dùng', value: `${disk.used_percent}%` })
                details.push({ label: 'Còn trống', value: `${disk.free_gb} GB / ${disk.total_gb} GB` })
            }
            list.push({
                id: 'live:disk',
                kind: 'alert',
                level: danger ? 'danger' : 'warning',
                category: 'system',
                title: danger ? 'Ổ đĩa nghiêm trọng' : 'Ổ đĩa gần đầy',
                summary: disk.used_percent !== null && disk.used_percent !== undefined
                    ? `Đã dùng ${disk.used_percent}%, còn trống ${disk.free_gb} GB`
                    : (disk.messages?.[0] || 'Dung lượng ổ đĩa sắp hết'),
                message: (disk.messages || []).join('\n') || 'Dung lượng ổ đĩa sắp hết. Hãy sao lưu và dọn bớt dữ liệu.',
                details,
                url: route('backups.index'),
                action_label: disk.backup_now ? 'Sao lưu ngay' : 'Mở trang sao lưu',
            })
        }

        const scheduler = page.props.schedulerHealth
        if (scheduler) {
            const windows = page.props.serverOs === 'windows'
            list.push({
                id: 'live:scheduler',
                kind: 'alert',
                level: 'danger',
                category: 'system',
                title: 'Lịch chạy nền chưa hoạt động',
                summary: scheduler.backup_enabled ? 'Sao lưu tự động đang KHÔNG chạy' : 'Nhắc việc và dọn dữ liệu đang không chạy',
                message: 'Sao lưu tự động, nhắc việc và dọn dữ liệu đều phụ thuộc vào lịch chạy nền.',
                details: [
                    { label: 'Lần chạy gần nhất', value: scheduler.last_run ? `${scheduler.last_run} (${scheduler.minutes_ago} phút trước)` : 'Chưa ghi nhận lần nào' },
                    {
                        label: windows ? 'Cách khắc phục (Windows)' : 'Cách khắc phục (Ubuntu)',
                        value: windows
                            ? 'Mở PowerShell bằng Run as administrator tại thư mục QLBH và chạy .\\scripts\\install-windows-scheduler.ps1; hoặc kiểm tra tác vụ "QLBH Laravel Scheduler" trong Task Scheduler.'
                            : 'Chạy sudo bash scripts/install-ubuntu-scheduler.sh hoặc kiểm tra bằng sudo bash scripts/qlbh-doctor.sh.',
                    },
                ],
                url: scheduler.backup_enabled ? route('backups.index') : null,
                action_label: 'Sao lưu thủ công ngay',
            })
        }

        const network = page.props.networkHealth
        if (network) {
            list.push({
                id: 'live:network',
                kind: 'alert',
                level: 'warning',
                category: 'system',
                title: network.title,
                summary: network.message,
                message: network.message,
                details: [],
                url: route('settings.index', { section: 'network' }),
                action_label: 'Mở cài đặt mạng',
            })
        }

        return list.sort((a, b) => RANK[a.level] - RANK[b.level])
    })
}
