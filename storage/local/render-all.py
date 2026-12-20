import re
import subprocess
from pathlib import Path

chrome = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
paths = ["/", "/about", "/services", "/contact", "/terms-&-conditions"]
for path in paths:
    out = Path(r"C:\Users\aaqil\AppData\Local\Temp") / ("rrcw" + path.replace("/", "_").replace("&", "and") + ".html")
    subprocess.run(
        [chrome, "--headless=new", "--disable-gpu", "--no-first-run", "--virtual-time-budget=12000", "--dump-dom", "https://rrcw.com.au" + path],
        check=True,
        stdout=out.open("w", encoding="utf-8"),
        stderr=subprocess.DEVNULL,
    )
    html = out.read_text(encoding="utf-8", errors="replace")
    title = re.search(r"<title[^>]*>(.*?)</title>", html, re.I | re.S)
    canon = re.search(r'rel=["\']canonical["\'][^>]*href=["\']([^"\']+)', html, re.I)
    desc = re.search(r'name=["\']description["\'][^>]*content=["\']([^"\']*)', html, re.I)
    h1 = [re.sub("<[^>]+>", "", item).strip() for item in re.findall(r"<h1[^>]*>(.*?)</h1>", html, re.I | re.S)]
    text = re.sub(r"<script[\s\S]*?</script>", " ", html, flags=re.I)
    text = re.sub(r"<style[\s\S]*?</style>", " ", text, flags=re.I)
    text = re.sub(r"<[^>]+>", " ", text)
    words = [word for word in text.split() if word.strip()]
    imgs = re.findall(r"<img\b[^>]*>", html, re.I)
    missing_alt = sum(1 for img in imgs if not re.search(r'\balt=["\'][^"\']+', img, re.I))
    print(path, "title=", title.group(1).strip() if title else None)
    print("  h1=", h1[:2], "canon=", canon.group(1) if canon else None, "words=", len(words), "imgs=", len(imgs), "missingAlt=", missing_alt)
    print("  desc=", (desc.group(1)[:110] if desc else None))
