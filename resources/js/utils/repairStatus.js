// Nhãn và màu trạng thái phiếu sửa chữa, dùng chung cho trang Sửa chữa và ô tìm nhanh.
export const REPAIR_STATUS_CLASSES = {
    pending: 'bg-amber-50 text-amber-700 border-amber-200',
    repairing: 'bg-purple-50 text-purple-700 border-purple-200',
    done: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    returned: 'bg-slate-100 text-slate-600 border-slate-200',
    // Trạng thái đã kết thúc, dùng tông slate trung tính để không bị nhầm với nút hành động Hủy phiếu màu đỏ.
    cancelled: 'bg-slate-200/80 text-slate-700 border-slate-300',
}

export const REPAIR_STATUS_LABELS = {
    pending: 'Tiếp nhận',
    repairing: 'Đang sửa',
    done: 'Chờ trả khách',
    returned: 'Đã trả khách',
    cancelled: 'Đã hủy',
}
