// Chuẩn hóa xóa dấu tiếng Việt
export const removeVietnameseTones = (str) => {
    if (!str) return ''
    return str
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/đ/g, 'd')
        .replace(/Đ/g, 'd')
        .trim()
}

// Điểm chính xác của một chuỗi (đã bỏ dấu) với cụm tìm kiếm: càng cao càng sát.
// 1000 trùng hẳn · 900 bắt đầu bằng cụm · 800 cụm bắt đầu một từ · 700 chứa nguyên cụm · 520 mọi từ là đầu từ · 420 mọi từ nằm trong chuỗi
const relevanceScore = (text, phrase, keywords) => {
    if (text === phrase) return 1000
    if (text.startsWith(phrase)) return 900
    if (` ${text}`.includes(` ${phrase}`)) return 800
    if (text.includes(phrase)) return 700
    const words = text.split(/[^a-z0-9]+/).filter(Boolean)
    const allPrefix = keywords.every(kw => words.some(word => word.startsWith(kw)))
    return allPrefix ? 520 : 420
}

// Logic lọc dữ liệu theo chuỗi từ khóa (mọi từ đều phải có), kết quả chính xác nhất xếp lên đầu.
export const filterByKeywords = (list, searchInput, getSearchableTextFn) => {
    if (!searchInput || !searchInput.trim()) return list

    const searchNormalized = removeVietnameseTones(searchInput)
    const keywords = searchNormalized.split(/\s+/).filter(Boolean)

    return list
        .map((item, index) => {
            const itemText = getSearchableTextFn ? getSearchableTextFn(item) : String(item)
            const labelNormalized = removeVietnameseTones(itemText)
            if (!keywords.every(kw => labelNormalized.includes(kw))) return null
            return { item, index, score: relevanceScore(labelNormalized, searchNormalized, keywords) }
        })
        .filter(Boolean)
        .sort((a, b) => b.score - a.score || a.index - b.index)
        .map(entry => entry.item)
}

// Map các ký tự không dấu sang Regex chứa tất cả biến thể có dấu của nó
const mapCharToVietnameseRegex = (char) => {
    const map = {
        'a': '[aàáảãạâầấẩẫậăằắẳẵặAÀÁẢÃẠÂẦẤẨẪẬĂẰẮẲẴẶ]',
        'e': '[eèéẻẽẹêềếểễệEÈÉẺẼẸÊỀẾỂỄỆ]',
        'i': '[iìíỉĩịIÌÍỈĨỊ]',
        'o': '[oòóỏõọôồốổỗộơờớởỡợOÒÓỎÕỌÔỒỐỔỖỘƠỜỚỞỠỢ]',
        'u': '[uùúủũụưừứửữựUÙÚỦŨỤƯỪỨỬỮỰ]',
        'y': '[yỳýỷỹỵYỲÝỶỸỴ]',
        'd': '[dđĐD]'
    }
    return map[char.toLowerCase()] || char.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

// Chuyển 1 từ khóa không dấu thành Pattern Regex chuẩn tiếng Việt
const makeVietnameseRegexPattern = (keyword) => {
    return keyword
        .split('')
        .map(char => mapCharToVietnameseRegex(char))
        .join('')
}

const escapeHtml = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')

// Hàm tô đậm (Highlight) chính xác từng vị trí chữ có dấu. Kết quả dùng cho v-html nên mọi phần văn bản đều được escape.
export const highlightText = (text, searchInput) => {
    if (!text) return ''
    const source = String(text)
    if (!searchInput || !searchInput.trim()) return escapeHtml(source)

    const searchNormalized = removeVietnameseTones(searchInput)
    const keywords = searchNormalized.split(/\s+/).filter(Boolean)

    if (keywords.length === 0) return escapeHtml(source)

    const patterns = keywords.map(kw => makeVietnameseRegexPattern(kw))
    const regex = new RegExp(`(${patterns.join('|')})`, 'gi')

    let html = ''
    let last = 0
    for (const match of source.matchAll(regex)) {
        html += escapeHtml(source.slice(last, match.index))
        html += `<mark class="search-mark">${escapeHtml(match[0])}</mark>`
        last = match.index + match[0].length
    }
    return html + escapeHtml(source.slice(last))
}
