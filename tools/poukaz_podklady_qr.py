"""Podklady poukazu 22. 12. 2026: velký QR vpravo, číslo poukazu na místě původního QR, tmavší podklad pod názvem procedury.
Vstup: původní JPEG (složka), výstup: upravené JPEG. python3 tools/poukaz_podklady_qr.py <vstup> <výstup>"""
import sys, glob, os
import numpy as np, cv2
K = 2384 / 595.276
QR = (505.0, 180.0, 62.0)                 # stejné jako POUKAZ_QR
px = lambda v: int(round(v * K))

def vypln(im, x0, y0, x1, y1):
    """hladce doplní obdélník z okolí (Laplace na zmenšenině, po barvách)"""
    p = 24; kus = im[y0-p:y1+p, x0-p:x1+p].astype(np.float32)
    s = 4; H, W = kus.shape[:2]; m = cv2.resize(kus, (W//s, H//s), interpolation=cv2.INTER_AREA)
    a = p//s; u = m.copy(); u[a:-a, a:-a] = (m[a-1:a, a:-a] + m[-a:-a+1, a:-a]) / 2
    for _ in range(4000):
        n = (np.roll(u,1,0)+np.roll(u,-1,0)+np.roll(u,1,1)+np.roll(u,-1,1))/4
        u[a:-a, a:-a] = n[a:-a, a:-a]
    v = cv2.resize(u, (W, H), interpolation=cv2.INTER_CUBIC)
    w = np.zeros((H, W), np.float32); w[p-6:-p+6, p-6:-p+6] = 1; w = cv2.GaussianBlur(w, (0,0), 2)[..., None]
    im[y0-p:y1+p, x0-p:x1+p] = np.clip(kus*(1-w) + v*w, 0, 255).astype(np.uint8)

def ramecek(im, x, y, s, barva):
    """bílé pole se zaoblenými rohy a zlatým okrajem (4x převzorkované)"""
    o = 3.5; q = 4; X0, Y0, S = (x-o)*K, (y-o)*K, (s+2*o)*K
    x0, y0, n = int(X0)-4, int(Y0)-4, int(S)+10
    def maska(d, r):
        m = np.zeros((n*q, n*q), np.uint8); a = [int((X0-x0+d)*q), int((Y0-y0+d)*q)]; b = [int((X0-x0+S-d)*q), int((Y0-y0+S-d)*q)]; r = int(r*q)
        cv2.rectangle(m, (a[0]+r, a[1]), (b[0]-r, b[1]), 255, -1); cv2.rectangle(m, (a[0], a[1]+r), (b[0], b[1]-r), 255, -1)
        for c in [(a[0]+r,a[1]+r),(b[0]-r,a[1]+r),(a[0]+r,b[1]-r),(b[0]-r,b[1]-r)]: cv2.circle(m, c, r, 255, -1)
        return (cv2.resize(m, (n, n), interpolation=cv2.INTER_AREA)/255.0)[..., None]
    k = im[y0:y0+n, x0:x0+n].astype(np.float32)
    v, u = maska(0, 18), maska(4, 14)
    k = k*(1-v) + np.array(barva, np.float32)*v; k = k*(1-u) + 255*u
    im[y0:y0+n, x0:x0+n] = np.clip(k, 0, 255).astype(np.uint8)

def oprav_c(im):
    """„č“ ve slově Vánoční bylo z náhradního písma (odskočený háček) → stejné písmo jako zbytek (Liberation Serif)"""
    from PIL import Image, ImageDraw, ImageFont
    F = '/usr/share/fonts/truetype/liberation/LiberationSerif-Regular.ttf'
    obl = im[:560, :1700].astype(np.float32).mean(axis=2)
    def kresli(t, v):
        f = ImageFont.truetype(F, v); w = int(f.getlength(t)); o = Image.new('L', (w+8, int(v*1.2)), 0)
        ImageDraw.Draw(o).text((4, v), t, font=f, fill=255, anchor='ls'); return np.array(o).astype(np.float32), f
    def najdi(t, v):
        m, _ = kresli(t, v); r = cv2.matchTemplate(obl, m, cv2.TM_CCOEFF_NORMED); a = r if r.max() >= -r.min() else -r
        y, x = np.unravel_index(a.argmax(), a.shape); return a.max(), x+4, y+v
    v = max(range(120, 175), key=lambda q: najdi('Váno', q)[0])
    q1, x1, y1 = najdi('Váno', v); _, f = kresli('n', v); konec = x1 + f.getlength('Váno')
    pas = obl.copy(); obl[:, :int(konec)+20] = obl[:, int(konec)+20:int(konec)+21]
    q2, x2, y2 = najdi('ní', v)
    print('  velikost', v, 'shoda', round(float(q1), 3), round(float(q2), 3), 'mezera', x2-konec, 'šířka č', f.getlength('č'), 'linky', y1, y2)
    assert q1 > .8 and q2 > .7 and abs(y1-y2) <= 2
    stem = im[y1-int(v*.2), x2:x2+int(v*.3)].astype(np.int16); poz = np.median(im[y1-int(v*.9):y1-int(v*.75), x2-10:x2+10].reshape(-1, 3), axis=0)
    barva = stem[np.abs(stem-poz).sum(axis=1).argmax()].astype(np.float32)
    xa, xb, ya, yb = int(konec)-3, x2+1, y1-int(v*.78), y1+6
    # sloupce patřící sousedním písmenům vynechat (serif „n“, bříško „o“)
    m = np.zeros(im.shape[:2], np.uint8); k = im[ya:yb, xa:xb].astype(np.float32)
    m[ya:yb, xa:xb] = (np.abs(k-barva).sum(axis=2) < np.abs(poz-barva).sum()*.93).astype(np.uint8)*255
    pocet, tridy, st, _ = cv2.connectedComponentsWithStats(m)
    for i in range(1, pocet):
        if st[i][0] <= xa and st[i][2] < 8 or st[i][0]+st[i][2] >= xb and st[i][2] < 8: m[tridy == i] = 0
    im[:] = cv2.inpaint(im, cv2.dilate(m, np.ones((5, 5), np.uint8)), 7, cv2.INPAINT_TELEA)
    z = 4; g = ImageFont.truetype(F, v*z); o = Image.new('L', (im.shape[1], 560), 0); S = Image.new('L', (400*z, 300*z), 0)
    px0 = konec + (x2-konec-f.getlength('č'))/2; ox, oy = int(px0)-40, y1-220
    ImageDraw.Draw(S).text(((px0-ox)*z, 220*z), 'č', font=g, fill=255, anchor='ls')
    a = np.array(S.resize((400, 300), Image.BOX)).astype(np.float32)[..., None]/255
    y0 = max(0, -oy); c = im[oy+y0:oy+300, ox:ox+400].astype(np.float32); a = a[y0:]
    im[oy+y0:oy+300, ox:ox+400] = np.clip(c*(1-a)+barva*a, 0, 255).astype(np.uint8)

vst, vys = sys.argv[1:3]; os.makedirs(vys, exist_ok=True)
for f in sorted(glob.glob(vst + '/poukaz-*.jpg')):
    im = cv2.imread(f); puv = im.copy(); jm = os.path.basename(f)
    zlata = (91, 158, 200)
    if 'vanocni' in jm: print(jm); oprav_c(im)
    vypln(im, px(395.5), px(179.5), px(433), px(217.5)); vypln(im, px(434), px(182), px(494), px(192))
    # popisek „Číslo poukazu“ o kus doleva: rozdíl proti doplněnému pozadí
    a = (slice(px(182), px(192)), slice(px(434), px(494))); d = puv[a].astype(np.int16) - im[a].astype(np.int16); sh = px(37)
    b = (a[0], slice(a[1].start-sh, a[1].stop-sh)); im[b] = np.clip(im[b].astype(np.int16) + d, 0, 255).astype(np.uint8)
    ramecek(im, *QR, zlata)
    if jm[:-4].endswith(('-1', '-2')):        # fotografické vzhledy: jemné ztmavení pod názvem procedury
        H, W = im.shape[:2]; yy, xx = np.mgrid[0:H, 0:W].astype(np.float32)/K
        g = np.clip((365-xx)/110, 0, 1) * np.clip((yy-103)/14, 0, 1) * (yy < 171.6)
        linka = np.clip((171.6-yy)/1, 0, 1); g = g*g*(3-2*g) * linka * 0.62
        im = np.clip(im*(1-g[..., None]) + np.array((6,9,18))*g[..., None], 0, 255).astype(np.uint8)
    cv2.imwrite(os.path.join(vys, jm), im, [cv2.IMWRITE_JPEG_QUALITY, 92])
