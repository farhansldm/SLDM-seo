from pathlib import Path
from subprocess import run

import pdfplumber
from docx import Document
from PIL import Image, ImageDraw
from pypdf import PdfReader


ROOT = Path(__file__).resolve().parents[2]
STEM = 'SLDM-SEO-Architecture-and-User-Handbook'
OUT = ROOT / 'tmp' / 'pdfs' / 'seo-handbook-render'
OUT.mkdir(parents=True, exist_ok=True)
word = Document(ROOT / 'output' / 'docx' / f'{STEM}.docx')
assert len(word.inline_shapes) == 8
expected = [word.paragraphs[1].text] + [p.text for p in word.paragraphs if p.style.name == 'Heading 1'][1:]
path = ROOT / 'output' / 'pdf' / f'{STEM}.pdf'
run(['pdftoppm', '-r', '119', '-png', str(path), str(OUT / 'page')], check=True)
pdf = pdfplumber.open(path)
assert len(expected) == len(pdf.pages) == 15
images = []
for i, page in enumerate(pdf.pages, 1):
    text = page.extract_text()
    assert expected[i-1] in text, (i, expected[i-1], text[:140])
    assert text.count('\ufffd') == 0, i
    for word_box in page.extract_words():
        assert word_box['x0'] > 30 and word_box['x1'] < page.width-30 and word_box['top'] > 10 and word_box['bottom'] < page.height-10, (i, word_box)
    img = OUT / f'page-{i:02}.png'
    images.append(img)
    print(f'{i:02} {expected[i-1]}: {len(text.split())} words')

for start in range(0, len(images), 5):
    sheet = Image.new('RGB', (1650, 1000), '#e4ecee')
    draw = ImageDraw.Draw(sheet)
    for k, image_path in enumerate(images[start:start+5]):
        image = Image.open(image_path)
        image.thumbnail((520, 470))
        x = (k % 3)*550 + (550-image.width)//2
        y = (k // 3)*500 + 16
        sheet.paste(image, (x,y))
        draw.text((x, y+image.height+3), image_path.stem, fill='#142936')
    sheet.save(OUT / f'contact-{start//5+1}.png')
bookmarks = PdfReader(path).outline
assert len(bookmarks) >= 15
print(f'{len(pdf.pages)} pages, {len(word.inline_shapes)} figures, {len(bookmarks)} top-level PDF bookmarks')
