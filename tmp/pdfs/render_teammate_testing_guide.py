from pathlib import Path

import pymupdf
from PIL import Image, ImageDraw


ROOT = Path(r"D:\SLDM\SLDM-seo")
PDF = ROOT / "output" / "pdf" / "SLDM-SEO-Teammate-Visual-Testing-Guide.pdf"
OUT = ROOT / "tmp" / "pdfs" / "teammate-guide-rendered"
OUT.mkdir(parents=True, exist_ok=True)

doc = pymupdf.open(PDF)
assert len(doc) == 10, f"Expected 10 pages, found {len(doc)}"

images = []
for index, page in enumerate(doc):
    blocks = page.get_text("blocks")
    for block in blocks:
        x0, y0, x1, y1 = block[:4]
        assert x0 >= -1 and y0 >= -1, f"Page {index + 1}: text outside top/left"
        assert x1 <= page.rect.width + 1 and y1 <= page.rect.height + 1, f"Page {index + 1}: text outside page"
    pix = page.get_pixmap(matrix=pymupdf.Matrix(1.5, 1.5), alpha=False)
    path = OUT / f"page-{index + 1:02d}.png"
    pix.save(path)
    images.append(Image.open(path).convert("RGB"))

thumb_w = 360
thumbs = []
for image in images:
    thumb_h = round(image.height * thumb_w / image.width)
    thumbs.append(image.resize((thumb_w, thumb_h), Image.Resampling.LANCZOS))

cols = 2
gap = 20
label_h = 28
rows = (len(thumbs) + cols - 1) // cols
cell_h = thumbs[0].height + label_h
sheet = Image.new("RGB", (cols * thumb_w + (cols + 1) * gap, rows * cell_h + (rows + 1) * gap), "#d9ddda")
draw = ImageDraw.Draw(sheet)
for index, thumb in enumerate(thumbs):
    col, row = index % cols, index // cols
    x = gap + col * (thumb_w + gap)
    y = gap + row * (cell_h + gap)
    sheet.paste(thumb, (x, y + label_h))
    draw.text((x, y + 5), f"Page {index + 1}", fill="#18272b")

sheet_path = OUT / "contact-sheet.png"
sheet.save(sheet_path, quality=95)
print(f"pages={len(doc)}")
print(f"contact_sheet={sheet_path}")
print(f"pdf_bytes={PDF.stat().st_size}")
