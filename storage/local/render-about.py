import re
import subprocess
from pathlib import Path

chrome = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
out = Path(r"C:\Users\aaqil\AppData\Local\Temp\rrcw-about-rendered.html")
subprocess.run(
    [chrome, "--headless=new", "--disable-gpu", "--virtual-time-budget=12000", "--dump-dom", "https://rrcw.com.au/about"],
    check=True,
    stdout=out.open("w", encoding="utf-8"),
    stderr=subprocess.DEVNULL,
)
html = out.read_text(encoding="utf-8", errors="replace")
print("len", len(html))
title = re.search(r"<title[^>]*>(.*?)</title>", html, re.I | re.S)
print("title", title.group(1).strip()[:180] if title else None)
print("h1", [re.sub("<[^>]+>", "", item).strip() for item in re.findall(r"<h1[^>]*>(.*?)</h1>", html, re.I | re.S)[:4]])
canon = re.search(r'rel=["\']canonical["\'][^>]*>', html, re.I)
print("canon", canon.group(0) if canon else None)
text = re.sub(r"<script[\s\S]*?</script>", " ", html, flags=re.I)
text = re.sub(r"<style[\s\S]*?</style>", " ", text, flags=re.I)
text = re.sub(r"<[^>]+>", " ", text)
words = [word for word in text.split() if word.strip()]
print("words", len(words))
print(" ".join(words[:60]))
