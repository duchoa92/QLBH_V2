const DEFAULT_TARGET_BYTES = 1.8 * 1024 * 1024
const MAX_EDGE = 2560
const MIN_EDGE = 960

const decodeWithImageElement = async file => {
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

// Thử lần lượt nhiều cách giải mã: một số WebView/Chrome Android không hỗ trợ tuỳ chọn imageOrientation hoặc báo lỗi
// với ảnh lớn, trong khi cách khác vẫn đọc được. Trước đây chỉ thử một cách nên người dùng phải chọn lại ảnh nhiều lần.
const loadBitmap = async file => {
    const attempts = []
    if (typeof createImageBitmap === 'function') {
        attempts.push(async () => {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
            return { image: bitmap, width: bitmap.width, height: bitmap.height, close: () => bitmap.close?.() }
        })
        attempts.push(async () => {
            const bitmap = await createImageBitmap(file)
            return { image: bitmap, width: bitmap.width, height: bitmap.height, close: () => bitmap.close?.() }
        })
    }
    attempts.push(() => decodeWithImageElement(file))

    let lastError
    for (const attempt of attempts) {
        try {
            return await attempt()
        } catch (error) {
            lastError = error
        }
    }
    throw lastError || new Error('Không đọc được ảnh.')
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


const sleep = ms => new Promise(resolve => window.setTimeout(resolve, ms))

/**
 * Đọc trọn nội dung file vào bộ nhớ ngay lúc chọn và trả về bản sao ổn định.
 *
 * Trên Android, File từ trình chọn ảnh (Google Photos, thư viện, ảnh đám mây chưa tải về) chỉ là tham chiếu tới nội dung bên ngoài:
 * đọc muộn hoặc sau khi xoá giá trị ô nhập có thể lỗi NotReadableError, thường là "chọn lần đầu không được, lần sau mới được".
 * Đọc ngay và thử lại vài lần giúp việc chọn thành công ngay từ lần đầu.
 */
export async function readStableFile(file, attempts = 3) {
    if (!(file instanceof File)) return file

    let lastError
    for (let attempt = 0; attempt < attempts; attempt += 1) {
        try {
            const buffer = await file.arrayBuffer()
            return new File([buffer], file.name || 'image', { type: file.type || 'image/jpeg', lastModified: file.lastModified })
        } catch (error) {
            lastError = error
            await sleep(250 * (attempt + 1))
        }
    }
    throw lastError || new Error('Không đọc được ảnh.')
}
