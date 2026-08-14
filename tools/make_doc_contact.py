from PIL import Image, ImageDraw
from pathlib import Path

root = Path('/private/tmp/jitang-docx-render')
pages = sorted(root.glob('page-*.png'), key=lambda p: int(p.stem.split('-')[1]))
thumbs = []
for i, path in enumerate(pages, 1):
    image = Image.open(path).convert('RGB')
    image.thumbnail((260, 340))
    canvas = Image.new('RGB', (280, 380), 'white')
    canvas.paste(image, ((280-image.width)//2, 24))
    ImageDraw.Draw(canvas).text((10, 5), str(i), fill='black')
    thumbs.append(canvas)

for start in range(0, len(thumbs), 6):
    sheet = Image.new('RGB', (840, 760), (220, 220, 220))
    for j, image in enumerate(thumbs[start:start+6]):
        sheet.paste(image, ((j % 3) * 280, (j // 3) * 380))
    sheet.save(root / f'contact-{start // 6 + 1}.png')
