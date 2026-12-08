"""Draws the app's mark into the files a browser or a phone asks for: public/icons/*.png and public/favicon.ico.
Run: python3 resources/pwa/make-icons.py

The mark is a house with the tail of a speech bubble and two lines of text: a white outline and two amber lines on an indigo plate.
Its sources are resources/pwa/evhod-app-icon.svg (rounded plate), evhod-app-icon-square.svg (full bleed, for the maskable and the iOS
icon) and public/favicon.svg (the tab icon, one line only, a heavier stroke); BrandMark.vue draws the same paths in the header.
Every number below is read off those files. When the mark changes: change it there and here, run this, and bump CACHE in public/sw.js,
so the icons the installed apps kept are dropped."""
from pathlib import Path

from PIL import Image, ImageDraw

PLATE = (69, 64, 201, 255)    # --color-brand: #4540C9
WHITE = (255, 255, 255, 255)
AMBER = (255, 197, 107, 255)  # --color-brand-hi: #FFC56B
OUT = Path(__file__).resolve().parents[2] / 'public'
SCALE = 4  # drawn four times larger and shrunk: smooth edges

# The mark in a 24x24 box: "M4 21.5V9.5l8-6 8 6v10.5H8.5L4 23.5" (the house and the tail of the bubble) in white,
# "M8.5 13.5h7M8.5 16.5h4.5" (the two lines) in amber. Round caps and joins.
HOUSE = [(4, 21.5), (4, 9.5), (12, 3.5), (20, 9.5), (20, 20), (8.5, 20), (4, 23.5)]
LINES = [((8.5, 13.5), (15.5, 13.5)), ((8.5, 16.5), (13, 16.5))]

# Where the 24x24 box sits on the plate, as shares of the plate's side: x, y of its corner, the side of one unit, the stroke in units,
# the corner radius of a rounded plate, and which of the two lines are drawn.
APP = dict(x=96 / 512, y=88 / 512, unit=13.33 / 512, stroke=2.1, radius=112 / 512, lines=LINES)
TAB = dict(x=4.4 / 32, y=3.6 / 32, unit=0.98 / 32, stroke=2.6, radius=8 / 32, lines=LINES[:1])


def mark(size: int, plate: str | None, layout: dict, colours: tuple | None = None) -> Image.Image:
    """plate: 'round' = a rounded square, corners transparent ("any") · 'full' = full bleed, the system shapes it (maskable, apple) ·
    None = the mark alone on transparent. colours: (house, lines) to draw in one colour instead (the status-bar badge)."""
    n = size * SCALE
    img = Image.new('RGBA', (n, n), (0, 0, 0, 0))
    d = ImageDraw.Draw(img)
    if plate == 'round':
        d.rounded_rectangle([0, 0, n - 1, n - 1], radius=n * layout['radius'], fill=PLATE)
    elif plate == 'full':
        d.rectangle([0, 0, n, n], fill=PLATE)

    k = n * layout['unit']
    ox, oy = n * layout['x'], n * layout['y']
    w = layout['stroke'] * k
    at = lambda p: (ox + p[0] * k, oy + p[1] * k)
    house, lines = colours or (WHITE, AMBER)

    def stroke(points: list, colour: tuple) -> None:
        pts = [at(p) for p in points]
        d.line(pts, fill=colour, width=round(w))
        for x, y in pts:  # what stroke-linecap / linejoin="round" leave at an end and at a bend
            d.ellipse([x - w / 2, y - w / 2, x + w / 2, y + w / 2], fill=colour)

    stroke(HOUSE, house)
    for a, b in layout['lines']:
        stroke([a, b], lines)
    return img.resize((size, size), Image.LANCZOS)


def badge(size: int) -> Image.Image:
    """White on transparent (Android tints it in the status bar): the mark alone, its box centred, 80 % of the side."""
    unit = 0.8 / 24 / 1.0
    box = (12, 13.5)  # the middle of the drawn mark inside the 24x24 box
    layout = dict(x=0.5 - box[0] * unit, y=0.5 - box[1] * unit, unit=unit, stroke=2.1, radius=0, lines=LINES)
    return mark(size, None, layout, colours=(WHITE, WHITE))


def main() -> None:
    icons = OUT / 'icons'
    icons.mkdir(parents=True, exist_ok=True)
    mark(192, 'round', APP).save(icons / 'icon-192.png')
    mark(512, 'round', APP).save(icons / 'icon-512.png')
    mark(512, 'full', APP).save(icons / 'icon-maskable-512.png')
    mark(180, 'full', APP).convert('RGB').save(icons / 'apple-touch-icon.png')  # iOS has no transparency
    badge(96).save(icons / 'badge-96.png')
    # The tab icon for browsers that do not take favicon.svg: the plate of favicon.svg, drawn at 48 and scaled down inside the file.
    mark(48, 'round', TAB).save(OUT / 'favicon.ico', sizes=[(16, 16), (32, 32), (48, 48)])
    print(f'Wrote the icons to {icons} and {OUT / "favicon.ico"}')


if __name__ == '__main__':
    main()
