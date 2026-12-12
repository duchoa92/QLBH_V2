"""Tạo manager_ui_offline.html: nhúng sẵn Tailwind + font Inter/JetBrains Mono.
Chỉ cần chạy MỘT LẦN khi máy có Internet. Sau đó giao diện chạy hoàn toàn offline."""
import base64, os, re, sys, urllib.request

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.join(BASE, "manager_ui.html")
OUT = os.path.join(BASE, "manager_ui_offline.html")
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/124.0 Safari/537.36")
TAILWIND = "https://cdn.tailwindcss.com/3.4.17"
FONTS = ("https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700"
         "&family=JetBrains+Mono:wght@400;500;600&display=swap")

def get(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read()

def main():
    html = open(SRC, encoding="utf-8").read()
    print("Tải Tailwind...")
    js = get(TAILWIND).decode("utf-8").replace("</script", "<\\/script")
    print("Tải CSS font...")
    css = get(FONTS).decode("utf-8")
    urls = sorted(set(re.findall(r"url\((https://[^)]+)\)", css)))
    for i, u in enumerate(urls, 1):
        print(f"Tải font {i}/{len(urls)}")
        b64 = base64.b64encode(get(u)).decode()
        css = css.replace(u, "data:font/woff2;base64," + b64)

    html, n1 = re.subn(r'<script src="https://cdn\.tailwindcss\.com"></script>',
                       lambda m: "<script>" + js + "</script>", html)
    html, n2 = re.subn(r'\s*<link rel="preconnect"[^>]*>', "", html)
    html, n3 = re.subn(r'<link href="https://fonts\.googleapis\.com/css2[^>]*>',
                       lambda m: "<style>" + css + "</style>", html)
    if not (n1 and n3):
        sys.exit("Không tìm thấy thẻ CDN trong manager_ui.html (file đã bị sửa?).")
    open(OUT, "w", encoding="utf-8").write(html)
    print(f"Xong: {OUT} ({os.path.getsize(OUT)//1024} KB)")

if __name__ == "__main__":
    try:
        main()
    except Exception as e:
        sys.exit(f"Lỗi: {e}\nKiểm tra kết nối Internet rồi chạy lại.")
