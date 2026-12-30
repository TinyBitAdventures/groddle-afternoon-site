#!/usr/bin/env python3
"""
The drawings on the Early beginnings page (/early-beginnings/, src/BeginningsPage.php): one hill seen five times, drawn
here as flat shapes with no outlines, in the colours of the game's loading screen (Watch it grow).

  python3 tools/beginnings/scenes.py      writes beginnings/{hero,nights,quiet,layers,bloom,end}.svg

The trees are Tiny Speck's Fruit Tree (CC0) at the sizes the loading screen grows it through, beginnings/tree-<size>.webp;
an SVG asks for one as {{tree-4.webp}} and the page fills in its address. DAYS is the count of changes saved each day,
from the game's own history.
"""
import math, os, random
OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'beginnings')

FAR, MID, NEAR, FOOT = '#a9cf7c', '#79bd64', '#4a823b', '#2a5225'
SUN = '#fbfaf2'
# Width and height of each tree picture, its foot at the bottom middle.
TREES = {}


def n(v):
    return f'{v:.1f}'.rstrip('0').rstrip('.')


def tree(size, x, y, h, extra=''):
    w = h * TREES[size]
    return f'<image href="{{{{tree-{size}.webp}}}}" x="{n(x - w / 2)}" y="{n(y - h)}" width="{n(w)}" height="{n(h)}"{extra}/>'


def svg(w, h, body, defs='', label=''):
    name = f' role="img" aria-label="{label}"' if label else ''
    return f'<svg viewBox="0 0 {w} {h}" preserveAspectRatio="xMidYMax slice"{name}>' + (f'<defs>{defs}</defs>' if defs else '') + body + '</svg>\n'


def hills(w, h, ground, far=FAR, mid=MID, near=NEAR, foot=FOOT, gid='foot'):
    """Three hills and the ground, the walking line at y = ground."""
    g = ground
    defs = f'<linearGradient id="{gid}" x2="0" y2="1"><stop stop-color="{near}"/><stop offset="1" stop-color="{foot}"/></linearGradient>'
    body = (
        f'<path fill="{far}" d="M0 {g - 96}C{w * .14:.0f} {g - 168} {w * .3:.0f} {g - 158} {w * .46:.0f} {g - 100}S{w * .8:.0f} {g - 172} {w} {g - 134}V{h}H0Z"/>'
        f'<path fill="{mid}" d="M0 {g - 52}C{w * .12:.0f} {g - 116} {w * .25:.0f} {g - 124} {w * .38:.0f} {g - 94}S{w * .6:.0f} {g - 28} {w * .72:.0f} {g - 32}S{w * .9:.0f} {g - 64} {w} {g - 96}V{h}H0Z"/>'
        f'<path fill="url(#{gid})" d="M0 {g + 14}C{w * .17:.0f} {g - 10} {w * .36:.0f} {g} {w * .56:.0f} {g}S{w * .85:.0f} {g + 8} {w} {g + 18}V{h}H0Z"/>')
    return defs, body


def sky(top, bottom, gid):
    return f'<linearGradient id="{gid}" x2="0" y2="1"><stop stop-color="{top}"/><stop offset="1" stop-color="{bottom}"/></linearGradient>'


def tuft(x, y, s, c):
    return f'<path fill="{c}" d="M{n(x - 7 * s)} {n(y)}q{n(1 * s)} {n(-7 * s)} {n(-3 * s)} {n(-12 * s)}q{n(7 * s)} {n(3 * s)} {n(9 * s)} {n(9 * s)}q{n(-.5 * s)} {n(-9 * s)} {n(4 * s)} {n(-15 * s)}q{n(2 * s)} {n(8 * s)} {n(1 * s)} {n(14 * s)}q{n(3 * s)} {n(-6 * s)} {n(9 * s)} {n(-7 * s)}q{n(-5 * s)} {n(5 * s)} {n(-5 * s)} {n(11 * s)}Z"/>'


def crate(x, y):
    """An open wooden box, seen a little from above, its end wall darker: the leftovers. Its foot is at y."""
    return (
        f'<g transform="translate({x} {y})">'
        '<ellipse cx="4" cy="1" rx="104" ry="9" fill="#24451f" opacity=".45"/>'
        '<path fill="#5c3a20" d="M-84 -76L62 -80L92 -92L-46 -90Z"/>'
        '{{inside}}'
        '<path fill="#a8713f" d="M-88 -76L62 -80L58 0L-80 2Z"/>'
        '<path fill="#7c4f2a" d="M62 -80L94 -93L88 -12L58 0Z"/>'
        '<path fill="#b98350" d="M-88 -76L62 -80L61.300000 -60L-86 -55Z"/>'
        '<path fill="#b07a47" d="M-85.300000 -50L61 -55L60 -31L-83 -25Z"/>'
        '<path fill="#8d5c31" d="M-85 -53L61 -58L61 -55L-85 -50ZM-83 -27L60 -34L60 -31L-83 -24ZM62 -55L91 -68L91 -65L62 -52ZM61 -30L89 -41L89 -38L60 -27Z"/>'
        '<path fill="#c79561" d="M-88 -76L-71 -76.500000L-65 1.500000L-80 2Z"/>'
        '<path fill="#c79561" d="M47 -79.600000L62 -80L58 0L45 .4Z"/>'
        '<path fill="#6b4424" d="M-80 -66l4 -.2l.2 4l-4 .2ZM-77 -12l4 -.2l.2 4l-4 .2ZM52 -70l4 -.2l.2 4l-4 .2ZM50 -12l4 -.2l.2 4l-4 .2Z"/>'
        '</g>')


def roll(x, y, a, c, d):
    """A rolled street plan standing in the box."""
    return f'<g transform="translate({x} {y}) rotate({a})"><path fill="{c}" d="M-9 0V-66q9 -5 18 0V0Z"/><path fill="{d}" d="M3 0V-68q4 .6 6 2V0Z"/><ellipse cy="-66" rx="9" ry="3.600000" fill="#fffaf0"/><ellipse cy="-66" rx="4" ry="1.600000" fill="{d}"/></g>'


def disc(x, y, a):
    return f'<g transform="translate({x} {y}) rotate({a})"><circle r="30" fill="#3b3340"/><path fill="#564c5e" d="M0 0L-13 -27A30 30 0 0 1 6 -29.400000Z"/><circle r="11" fill="#e58b3f"/><circle r="2.500000" fill="#3b3340"/></g>'


def film(x, y, a):
    holes = ''.join(f'<path fill="#2f2a26" d="M-13 {-58 + i * 13}h5v6h-5ZM8 {-58 + i * 13}h5v6h-5Z"/>' for i in range(5))
    return f'<g transform="translate({x} {y}) rotate({a})"><path fill="#6b5f55" d="M-16 6V-62h32V6Z"/>{holes}<path fill="#e3b04a" d="M-5 -56h10v16h-10ZM-5 -35h10v16h-10Z"/></g>'


def hero():
    w, h, g = 1600, 620, 470
    d, b = hills(w, h, g, gid='h-foot')
    inside = roll(-52, -40, -14, '#efe3c4', '#d3c08f') + film(44, -44, 13) + disc(6, -88, 0) + roll(-22, -44, 4, '#cfe0ea', '#a4c2d2')
    body = (f'<rect width="{w}" height="{h}" fill="url(#h-sky)"/><circle cx="1180" cy="196" r="116" fill="#fff" opacity=".28"/><circle cx="1180" cy="196" r="78" fill="{SUN}"/>' + b
            + crate(860, g + 26).replace('{{inside}}', inside) + tuft(330, g + 22, 1.6, '#3b6e2f') + tuft(1230, g + 36, 1.9, '#3b6e2f') + tuft(1410, g + 30, 1.2, '#3b6e2f'))
    return svg(w, h, body, sky('#f0c36a', '#f7e3b0', 'h-sky') + d)


# The notes of the two nights, in the order of the clock: slug and where its star stands along the night.
NOTES = [
    ('2026-07-26-late', 0), ('2026-07-26-later', 0), ('2026-07-26-night', 0), ('2026-07-26-late-night', 0), ('2026-07-26-midnight', 0), ('2026-07-26-after-midnight', 0),
    ('2026-07-27-night', 1), ('2026-07-27-late-night', 1), ('2026-07-27-after-midnight', 1), ('2026-07-27-later', 1), ('2026-07-27-deep-night', 1), ('2026-07-27-near-dawn', 1),
    ('2026-07-27-first-snow', 1), ('2026-07-27-blue-sky-memory', 1), ('2026-07-27-red-tape', 1), ('2026-07-27-catalogue-scale', 1)]


def star(r):
    p = [(math.sin(i * math.pi / 5) * (r if i % 2 == 0 else r * .46), -math.cos(i * math.pi / 5) * (r if i % 2 == 0 else r * .46)) for i in range(10)]
    return 'M' + 'L'.join(f'{n(x)} {n(y)}' for x, y in p) + 'Z'


def nights():
    w, h, g = 1600, 640, 560
    rnd = random.Random(26)
    d, b = hills(w, h, g, '#2c4a4a', '#23403b', '#1c342c', '#101d18', 'n-foot')
    dots = ''.join(f'<circle cx="{n(rnd.uniform(0, w))}" cy="{n(rnd.uniform(6, 400))}" r="{n(rnd.choice([1.2, 1.6, 2.2]))}"/>' for _ in range(90))
    stars, trail = '', []
    for i, (slug, night) in enumerate(NOTES):
        x = 130 + i * 89.5 + (30 if night else 0)
        k = (i / 5 if not night else (i - 6) / 9)
        y = 300 - math.sin(math.pi * (.08 + .84 * k)) * (170 if not night else 215) + (14 if i % 2 else -10)
        trail.append((x, y, night))
        stars += (f'<a href="#{slug}" data-note="{slug}" transform="translate({n(x)} {n(y)}) rotate({rnd.randint(-9, 9)})"><circle r="42" fill="transparent"/><circle class="halo" r="30"/>'
                  f'<path class="star" d="{star(19)}"/><path class="lit" d="{star(19)}"/></a>')
    lines = ''.join('<path d="M' + 'L'.join(f'{n(x)} {n(y)}' for x, y, k in trail if k == night) + '"/>' for night in (0, 1))
    moon = '<g transform="translate(648 104)"><circle r="62" fill="#f3efd8"/><circle cx="-20" cy="-14" r="12" fill="#ddd8bb"/><circle cx="18" cy="16" r="16" fill="#ddd8bb"/><circle cx="24" cy="-24" r="7" fill="#ddd8bb"/><circle r="92" fill="#f3efd8" opacity=".1"/></g>'
    body = (f'<rect width="{w}" height="{h}" fill="url(#n-sky)"/><g fill="#e9e6d0" opacity=".55">{dots}</g>' + moon + b
            + f'<g class="dim">{tree(4, 640, g + 12, 190)}</g>' + f'<g class="trail" fill="none">{lines}</g>' + stars)
    return svg(w, h, body, sky('#151b3a', '#3d3a66', 'n-sky') + d)


def quiet():
    """The same tree three times, with nobody there: high summer, late summer, the first leaves down."""
    w, h, g = 1600, 360, 262
    parts, defs = '', ''
    looks = [('#a7d5ea', '#e4f3ee', FAR, MID, NEAR, FOOT), ('#e9cf94', '#f8ecc9', '#c4cb77', '#9bb558', '#6a8a39', '#3d5a26'), ('#c3cfd6', '#eee3cd', '#d3b27a', '#b98b4c', '#86643a', '#4a3a24')]
    pw = 1600 / 3
    for i, (a, c, far, mid, near, foot) in enumerate(looks):
        d, b = hills(pw, h, g, far, mid, near, foot, f'q-foot{i}')
        defs += sky(a, c, f'q-sky{i}') + d + f'<clipPath id="q-clip{i}"><rect width="{n(pw)}" height="{h}"/></clipPath>'
        extra = ''
        if i == 0: extra = f'<circle cx="410" cy="78" r="30" fill="{SUN}"/>'
        if i == 1: extra = f'<circle cx="420" cy="128" r="34" fill="{SUN}"/>'
        petals = '' if i == 0 else ''.join(f'<ellipse cx="{x}" cy="{y}" rx="4.5" ry="2.5" fill="#f2a7bd" transform="rotate({r} {x} {y})"/>' for x, y, r in [(176, 274, 10), (330, 280, -20), (232, 286, 30), (300, 270, 0), (372, 276, 14), (150, 284, -8), (262, 292, 5)][:3 if i == 1 else 7])
        parts += f'<g transform="translate({n(i * pw)} 0)" clip-path="url(#q-clip{i})"><rect width="{n(pw)}" height="{h}" fill="url(#q-sky{i})"/>{extra}{b}{tree(5, pw / 2, g + 8, 176)}{petals}</g>'
    parts += ''.join(f'<rect x="{n(k * pw - 5)}" width="10" height="{h}" class="gap"/>' for k in (1, 2))
    return svg(w, h, parts, defs)


def layers():
    """A street taken apart: five sheets standing one behind the other, each a little further along."""
    w, h = 1200, 596
    sheet = 'M0 0H470V300H0Z'
    rnd = random.Random(9)
    def pine(x, y, s, c): return ''.join(f'<path fill="{c}" d="M{n(x)} {n(y - s * (1 - k * .24))}L{n(x + s * (.17 + k * .07))} {n(y - s * (.52 - k * .24))}H{n(x - s * (.17 + k * .07))}Z"/>' for k in range(3)) + f'<path fill="{c}" d="M{n(x - s * .03)} {n(y - s * .1)}h{n(s * .06)}v{n(s * .1)}h{n(-s * .06)}Z"/>'
    def trunk(x, wd, c, c2): return f'<path fill="{c}" d="M{x} 0H{x + wd}Q{x + wd - 5} 170 {x + wd + 20} 250H{x - 22}Q{x + 6} 170 {x} 0Z"/><path fill="{c2}" d="M{x + wd * .62:.0f} 0H{x + wd}Q{x + wd - 5} 170 {x + wd + 20} 250H{x + wd * .74:.0f}Q{x + wd * .5:.0f} 150 {x + wd * .62:.0f} 0Z"/>'
    art = [
        ('the sky', '<rect width="470" height="300" fill="url(#l-sky)"/>'),
        ('far trees', ''.join(pine(x, 262 + rnd.uniform(-5, 5), rnd.uniform(130, 205), '#a7c99a') for x in range(16, 470, 42)) + '<path fill="#93b987" d="M0 250Q120 236 240 248T470 242V300H0Z"/>'),
        ('near trees', trunk(62, 44, '#6f8f62', '#5d7c54') + trunk(262, 58, '#6f8f62', '#5d7c54') + trunk(400, 36, '#6f8f62', '#5d7c54') + '<path fill="#557a49" d="M0 232q26 -34 60 -16q24 -26 58 -4q32 -20 62 6q40 -26 74 0q30 -22 62 2q36 -24 70 0q40 -20 84 4V300H0Z"/>'),
        ('the ground', '<path fill="#8f7a35" d="M0 226Q110 214 230 222T470 216V300H0Z"/><path fill="#5f8a2e" d="M30 236q60 -10 120 0q-50 14 -120 0ZM270 240q70 -12 150 -2q-60 16 -150 2Z"/><path fill="#6b4424" d="M0 274Q120 262 240 270T470 264V300H0Z"/>' + tree(6, 330, 238, 150) + '<image href="{{who-stand.webp}}" x="232" y="140" width="50" height="96"/>'),
        ('up close', '<path fill="#27521f" d="M0 300V248q20 -26 34 0q6 -46 26 -58q-4 38 6 58q14 -22 34 -26q-16 22 -14 42q8 12 10 36ZM352 300q6 -30 26 -40q-4 -34 -24 -52q34 8 42 44q8 -36 34 -50q-14 32 -8 56q20 -16 48 -14V300Z"/>'),
    ]
    out = ''
    for i, (name, a) in enumerate(art):
        x, y = 40 + i * 158, 196 - i * 32
        out += (f'<g transform="matrix(1 .16 0 1 {x} {y})" class="sheet"><g clip-path="url(#l-clip)">{a}</g><path d="{sheet}" fill="none" class="edge"/></g>'
                f'<text x="{x + 2}" y="{y - 12}">{name}</text>')
    return svg(w, h, out, sky('#8fc3e6', '#e9f3d4', 'l-sky') + f'<clipPath id="l-clip"><path d="{sheet}"/></clipPath>', 'A forest street taken apart into five sheets: the sky, far trees, near trees, the ground you walk on, and leaves up close').replace('xMidYMax slice', 'xMidYMid meet')


# Changes saved each day (git log, the game).
DAYS = [('2026-10-19', 50), ('2026-10-20', 60), ('2026-10-21', 83), ('2026-10-22', 71), ('2026-10-23', 73), ('2026-10-24', 70), ('2026-10-25', 93), ('2026-10-26', 48), ('2026-10-27', 105)]
HUES = [('#e58b3f', '#c96f28'), ('#8f6bb8', '#74529c'), ('#d9576b', '#b84256'), ('#4f9cc4', '#3b80a5'), ('#e3b04a', '#c4902d')]


def bloom():
    w, h, g = 1600, 560, 470
    d, b = hills(w, h, g, gid='b-foot')
    out = ''
    for i, (day, count) in enumerate(DAYS):
        x = 128 + i * 168; y = g + 8 - 90 - count * 2.05; k = round(count / 10); c, dark = HUES[i % 5]
        lean = [8, -10, 6, -6, 10, -8, 5, -9, 4][i]
        r = 40
        petals = ''.join(f'<ellipse cy="-{r * .82:.0f}" rx="{n(min(17, 78 / k + 5))}" ry="{r * .62:.0f}" fill="{c if j % 2 else dark}" transform="rotate({n(j * 360 / k)})"/>' for j in list(range(0, k, 2)) + list(range(1, k, 2)))
        out += (f'<a href="#day-{day}" data-day="{day}"><path class="hit" d="M{x - 78} {n(y - 74)}H{x + 78}V{g + 60}H{x - 78}Z" fill="transparent"/>'
                f'<path fill="none" stroke="#2f6326" stroke-width="7" stroke-linecap="round" d="M{x} {g + 14}Q{x + lean * 2} {n((g + y) / 2)} {x} {n(y)}"/>'
                f'<path fill="#3f7a31" d="M{x + lean} {n(g - 44)}q{34 if i % 2 else -34} -34 {52 if i % 2 else -52} -8q{-18 if i % 2 else 18} 22 {-52 if i % 2 else 52} 8Z"/>'
                f'<g class="head" transform="translate({x} {n(y)}) rotate({lean})">{petals}<circle r="19" fill="#5b3c22"/><circle cx="-4" cy="-4" r="11" fill="#77512f"/></g>'
                f'<text x="{x}" y="{g + 62}" text-anchor="middle">{int(day[-2:])}</text></a>')
    body = f'<rect width="{w}" height="{h}" fill="url(#b-sky)"/><circle cx="1400" cy="96" r="52" fill="{SUN}"/>' + b + out
    return svg(w, h, body, sky('#9fd0e8', '#e6f3e0', 'b-sky') + d).replace('slice', 'meet')


def end():
    w, h, g = 1600, 640, 500
    d, b = hills(w, h, g, gid='e-foot')
    path = f'<path fill="#dcefc9" opacity=".9" d="M812 {g + 2}C786 {g + 40} 690 {g + 80} 620 {h}H770C772 {g + 96} 830 {g + 46} 832 {g + 2}Z"/>'
    body = (f'<rect width="{w}" height="{h}" fill="url(#e-sky)"/><circle cx="1180" cy="210" r="124" fill="#fff" opacity=".28"/><circle cx="1180" cy="210" r="84" fill="{SUN}"/>' + b + path
            + tree(10, 820, g + 18, 440) + tuft(240, g + 24, 1.6, '#3b6e2f') + tuft(1450, g + 34, 1.8, '#3b6e2f'))
    return svg(w, h, body, sky('#e9a552', '#f7dfa6', 'e-sky') + d)


if __name__ == '__main__':
    import subprocess
    for s in (4, 5, 6, 10):
        a, c = map(int, subprocess.check_output(['identify', '-format', '%w %h', f'{OUT}/tree-{s}.webp']).split())
        TREES[s] = a / c
    for name, fn in [('hero', hero), ('nights', nights), ('quiet', quiet), ('layers', layers), ('bloom', bloom), ('end', end)]:
        with open(f'{OUT}/{name}.svg', 'w') as f:
            f.write(fn())
        print(name, os.path.getsize(f'{OUT}/{name}.svg'))
