/* Sdílené vykreslení dárkového poukazu (web i stránka pro salon).
   Podklad je originální návrh salonu (assets/img/poukaz-pozadi.jpg), vánoční z něj (motiv z kartotéky); do políček
   Jméno / Procedura / Platnost se doplní text, dole kód a QR. Rozměry jsou stejné jako v kartotéce
   (kartoteka/app/poukaz_pdf.php), polohy v bodech originálního PDF (595,276 × 283,465 pt). */
(function () {
  /* kc = cena v jazyce stránky (Kč / CZK); kcCs = vždy česky – poukaz vystavuje salon česky, náhled mu odpovídá */
  const kcCs = n => Number(n).toLocaleString("cs-CZ") + " Kč";
  const kc = n => (window.T ? window.T.money(n) : kcCs(n));
  const esc = s => String(s ?? "").replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

  function qrSvg(text, size) {
    if (!window.qrcode || !text) return "";
    const q = qrcode(0, "M"); q.addData(text); q.make();
    return q.createSvgTag({ cellSize: Math.max(2, Math.floor(size / q.getModuleCount())), margin: 0, scalable: true });
  }

  const W = 595.276, H = 283.465;
  // vzhledy 11/2026: políčka Pro / Od / Platnost ve spodním světlém pruhu (stejné body jako POUKAZ_POLE v kartotéce)
  const POLE = { pro: [28.0, 153.0], od: [160.0, 285.0], platnost: [292.0, 387.0] };
  const ZAKLADNI_LINKA = 207.0, VELIKOST = 11, VELIKOST_MIN = 6.5, ODSAZENI = 6.0;
  const BARVA = "#29201b";                                   // tmavé písmo na světlém pruhu (políčka, číslo)
  const KOD = { x: 401.0, top: 204.0, size: 13.0 };          // číslo poukazu vlevo od QR (pod popiskem „Číslo poukazu")
  const QR = { x: 505.0, y: 180.0, size: 62.0 };             // velký QR v rámečku úplně vpravo ve spodním pruhu
  // hodnota / služba v hlavičce – stejně jako POUKAZ_HERO v kartotéce: jeden řádek [velikost, linka], nebo dva [velikost, linka 1, linka 2]
  const HERO = { left: { x: 30, max: 300, barva: "#f5e8d1", r1: [21, 141], r2: [18, 131, 153] },
                 teak: { x: 180, max: 372, barva: "#f5e8d1", r1: [21, 125], r2: [18, 104, 126] },
                 center: { x: 297.638, max: 500, stred: true, barva: "#29201b", r1: [18, 135], r2: [13.5, 127.5, 143] } };
  const TRIDA = { "darkovy-3": "center", "vanocni-3": "center", "darkovy-4": "teak", "vanocni-4": "teak" };
  let platno = null;
  const sirka = (t, v) => {
    platno = platno || document.createElement("canvas").getContext("2d");
    platno.font = '500 100px "PoukazPismo", Georgia, serif';
    return platno.measureText(t).width * v / 100;
  };
  /* název procedury co největším písmem: jeden řádek, dokud je větší než dva řádky, jinak zalomit (poukaz_hero_radky v kartotéce) */
  function heroRadky(t, c) {
    t = t.replace(/\s+/g, " ").trim();
    for (let v = c.r1[0]; v >= c.r2[0]; v -= 0.25) if (sirka(t, v) <= c.max) return [[t, v, c.r1[1]]];
    const slova = t.split(" ");
    for (let v = c.r2[0]; v >= VELIKOST_MIN; v -= 0.25) {
      let nej = null;
      for (let i = 1; i < slova.length; i++) {
        const a = slova.slice(0, i).join(" "), b = slova.slice(i).join(" ");
        let s = Math.max(sirka(a, v), sirka(b, v));
        if (s > c.max) continue;
        if (b[0] === "(") s -= 1000;
        if (/(^|\s)(\S|do|na|za)$/.test(a)) s += 500;
        if (!nej || s < nej[0]) nej = [s, a, b];
      }
      if (nej) return [[nej[1], v, c.r2[1]], [nej[2], v, c.r2[2]]];
    }
    return [[t, VELIKOST_MIN, c.r1[1]]];
  }
  const heroHtml = (t, trida) => {
    const c = HERO[trida] || HERO.left;
    return heroRadky(t, c).map(([x, v, y]) => `<span class="pk-t" style="left:${pct(c.x, W)};top:${pct(y - NAD_LINKOU * v, H)};font-size:${cq(v)};color:${c.barva}${c.stred ? ";transform:translateX(-50%)" : ""}">${esc(x)}</span>`).join("");
  };
  // řádek s line-height:1 má základní linku 0,793 výšky písma pod horním okrajem (metriky Gelasio: ascent 1900, descent 700, 2048 j./em)
  const NAD_LINKOU = 0.793;

  const pct = (v, z) => (v / z * 100).toFixed(3) + "%";
  const cq = pt => (pt / W * 100).toFixed(3) + "cqw";

  /* d = {typ:'hodnota'|'sluzba', hodnota, sluzba, varianta, komu, od, kod, platnost, motiv} */
  function texty(d) {
    const hero = d.typ === "sluzba" && d.sluzba
      ? d.sluzba + (d.varianta ? " (" + d.varianta + ")" : "")
      : (+d.hodnota > 0 ? "v hodnotě " + kcCs(d.hodnota) : "");
    return { pro: (d.komu || "").trim(), od: (d.od || "").trim(), platnost: d.platnost ? "do " + d.platnost : "", hero };
  }

  function render(d) {
    const t = texty(d);
    /* podklad: vybraný vzhled z kartotéky (d.pozadi), jinak výchozí návrh z webu */
    const src = d.pozadi || `${window.T ? window.T.root : ""}assets/img/poukaz-vzhled/darkovy-1.jpg?v=20261222`;
    let h = `<div class="pk"><img src="${esc(src)}" alt="${esc(window.T ? window.T("Dárkový poukaz Thajské masáže Most") : "Dárkový poukaz Thajské masáže Most")}">`;
    for (const k of Object.keys(POLE)) {
      if (!t[k]) continue;
      const [x0, x1] = POLE[k], max = x1 - x0 - 2 * ODSAZENI;
      h += `<span class="pk-t" data-max="${max}" style="left:${pct(x0 + ODSAZENI, W)};top:${pct(ZAKLADNI_LINKA - NAD_LINKOU * VELIKOST, H)};font-size:${cq(VELIKOST)};max-width:${pct(max, W)};color:${BARVA}">${esc(t[k])}</span>`;
    }
    /* hodnota / služba v hlavičce */
    if (t.hero) h += `<span class="pk-hero" data-t="${esc(t.hero)}" data-trida="${TRIDA[d.motiv] || "left"}">${heroHtml(t.hero, TRIDA[d.motiv])}</span>`;
    if (d.kod) {
      h += `<span class="pk-t" style="left:${pct(KOD.x, W)};top:${pct(KOD.top - NAD_LINKOU * KOD.size, H)};font-size:${cq(KOD.size)};color:${BARVA}">${esc(d.kod)}</span>`;
      const qr = qrSvg(d.kod, 120);
      if (qr) h += `<div class="pk-qr" style="left:${pct(QR.x, W)};top:${pct(QR.y, H)};width:${pct(QR.size, W)};padding:${pct(2, W)}">${qr}</div>`;
    } else h += `<span class="pk-t" style="left:${pct(QR.x + QR.size / 2, W)};top:${pct(QR.y + QR.size / 2 - 5, H)};font-size:${cq(10)};color:#b9ab98;transform:translateX(-50%)">QR kód</span>`;   // náhled před objednáním
    return h + `</div>`;
  }

  /* Zmenší písmo v políčku tak, aby se text vešel (stejně jako v PDF), nejmíň na 6,5 pt; pak ho zkrátí třemi tečkami. */
  function fit(root) {
    root.querySelectorAll(".pk-hero").forEach(el => { el.innerHTML = heroHtml(el.dataset.t, el.dataset.trida); });   // znovu s načteným písmem
    root.querySelectorAll(".pk-t[data-max]").forEach(el => {
      const pk = el.parentElement, max = +el.dataset.max / W * pk.clientWidth;
      let v = VELIKOST;
      el.style.fontSize = cq(v);
      while (v > VELIKOST_MIN && el.scrollWidth > max + 0.5) { v -= 0.25; el.style.fontSize = cq(v); }
    });
  }

  /* Vloží poukaz do prvku a po načtení písma ho přizpůsobí (měření šířky textu potřebuje hotové písmo). */
  function mount(el, d) {
    el.innerHTML = render(d);
    fit(el);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => { if (el.isConnected) fit(el); });
    if (window.ResizeObserver && !el._pkRO) { el._pkRO = new ResizeObserver(() => fit(el)); el._pkRO.observe(el); }
  }

  /* QR Platba (formát SPD 1.0 – standard České bankovní asociace) */
  function spd({ iban, castka, vs, zprava }) {
    if (!iban) return "";
    const parts = ["SPD*1.0", "ACC:" + iban.replace(/\s/g, ""), "AM:" + Number(castka).toFixed(2), "CC:CZK"];
    if (vs) parts.push("X-VS:" + vs);
    if (zprava) parts.push("MSG:" + zprava.normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\*/g, "").slice(0, 60).toUpperCase());
    return parts.join("*");
  }

  /* "19-123456789/0100" -> CZ IBAN */
  function ibanZUctu(ucet) {
    const m = String(ucet || "").replace(/\s/g, "").match(/^(?:(\d{1,6})-)?(\d{2,10})\/(\d{4})$/);
    if (!m) return "";
    const bban = m[3] + (m[1] || "").padStart(6, "0") + m[2].padStart(10, "0");
    const num = bban + "123500"; // C=12, Z=35, 00
    let r = 0; for (const ch of num) r = (r * 10 + +ch) % 97;
    return "CZ" + String(98 - r).padStart(2, "0") + bban;
  }

  window.Voucher = { render, mount, fit, qrSvg, spd, kc, kcCs, esc, ibanZUctu };
})();
