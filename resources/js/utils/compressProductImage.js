const DEFAULT_TARGET_BYTES = 1.8 * 1024 * 1024
const MAX_EDGE = 2560
const MIN_EDGE = 960

const loadBitmap = async file => {
    if (typeof createImageBitmap === 'function') {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
        return { image: bitmap, width: bitmap.width, height: bitmap.height, close: () => bitmap.close?.() }
    }

    const url = URL.createObjectURL(file)
    try {
        const image = new Image()
        image.src = url
        await image.decode()
        return { image, width: image.naturalWidth, height: image.naturalHeight, close: () => URL.revokeObjectURL(url) }
    } catch (error) {
        URL.revokeObjectURL(url)
        throw error
    }
}

const canvasBlob = (canvas, type, quality) => new Promise((resolve, reject) => {
    canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('Trình duyệt không tạo được ảnh đã tối ưu.')), type, quality)
})

/** Compress catalog photos only. Evidence/condition photos use their original upload path. */
export async function compressProductImage(file, targetBytes = DEFAULT_TARGET_BYTES) {
    if (!(file instanceof File) || file.size <= targetBytes) return file
    if (file.type === 'image/gif') throw new Error('Ảnh GIF lớn không thể giảm dung lượng mà vẫn giữ nguyên chuyển động. Hãy chuyển ảnh sản phẩm sang JPG, PNG hoặc WebP.')

    const type = ['image/jpeg', 'image/png', 'image/webp'].includes(file.type) ? file.type : 'image/jpeg'
    let bitmap
    try {
        bitmap = await loadBitmap(file)
    } catch {
        throw new Error('Không đọc được ảnh để tự giảm dung lượng. Hãy thử lưu ảnh thành JPG, PNG hoặc WebP rồi tải lại.')
    }

    try {
        if (!bitmap.width || !bitmap.height) throw new Error('Ảnh không có kích thước hợp lệ.')

        const scale = Math.min(1, MAX_EDGE / Math.max(bitmap.width, bitmap.height))
        let width = Math.max(1, Math.round(bitmap.width * scale))
        let height = Math.max(1, Math.round(bitmap.height * scale))
        const canvas = document.createElement('canvas')
        const context = canvas.getContext('2d', { alpha: type !== 'image/jpeg' })
        if (!context) throw new Error('Trình duyệt không hỗ trợ xử lý ảnh.')

        while (Math.max(width, height) >= MIN_EDGE) {
            canvas.width = width
            canvas.height = height
            if (type === 'image/jpeg') {
                context.fillStyle = '#ffffff'
                context.fillRect(0, 0, width, height)
            }
            context.drawImage(bitmap.image, 0, 0, width, height)

            const qualities = type === 'image/png' ? [undefined] : [0.88, 0.82, 0.76, 0.7, 0.64, 0.58]
            for (const quality of qualities) {
                const blob = await canvasBlob(canvas, type, quality)
                if (blob.size <= targetBytes) {
                    return new File([blob], file.name, { type, lastModified: file.lastModified })
                }
            }

            width = Math.round(width * 0.82)
            height = Math.round(height * 0.82)
        }

        throw new Error('Ảnh vẫn quá lớn sau khi tối ưu. Hãy chọn ảnh có độ phân giải thấp hơn.')
    } finally {
        bitmap.close()
    }
}
