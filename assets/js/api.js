/* Spojení webu s kartotékou salonu (NAS, masage.dvere.app).
   Adresa je v data.js → THAI.api. Když kartotéka neodpovídá, web funguje dál
   (poukaz nouzově e-mailem, u objednání se ukáže telefon). */
(function () {
  const BASE = (window.THAI && window.THAI.api) || "";
  const timeout = (ms, p) => Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error("timeout")), ms))]);

  /* Kontrola na pozadí proti robotům: při první práci se stránkou si prohlížeč vyzvedne podepsanou značku (/api/overeni)
     a přiloží ji k formuláři v poli _ov (ověřuje kartoteka/app/overeni.php). Zákazník nic nevidí. Když se značku nepodaří
     získat, formulář se odešle i bez ní; když ji server nepřijme (vypršela), vezme se nová a odešle se ještě jednou. */
  const OV_MIN = 3200, OV_MAX = 12 * 3600 * 1000;   // server chce značku starou nejméně 2 s a nejvíc 24 h
  let znacka = null, slib = null;
  function vezmi() {
    if (znacka && Date.now() - znacka.cas < OV_MAX) return Promise.resolve(znacka);
    if (!slib) slib = timeout(6000, fetch(BASE + "/api/overeni", { cache: "no-store" })).then(r => r.json())
      .then(j => (znacka = j && j.ov ? { ov: j.ov, cas: Date.now() } : null)).catch(() => null)
      .then(z => { slib = null; return z; });
    return slib;
  }
  async function pripravena() {
    const z = await vezmi(), zbyva = z ? OV_MIN - (Date.now() - z.cas) : 0;
    if (zbyva > 0) await new Promise(ok => setTimeout(ok, zbyva));
    return z;
  }
  if (BASE) ["pointerdown", "touchstart", "keydown", "focusin"].forEach(u => window.addEventListener(u, () => { vezmi(); }, { capture: true, once: true }));

  async function post(cesta, data) {
    if (!BASE) throw new Error("api není nastaveno");
    const posli = z => timeout(12000, fetch(BASE + cesta, {
      method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(z ? { ...data, _ov: z.ov } : data)
    })).then(r => r.json());
    const j = await posli(await pripravena());
    if (!j || j.kod !== "overeni") return j;
    znacka = null;
    const z = await pripravena();
    return z ? posli(z) : j;
  }
  async function get(cesta) {
    if (!BASE) throw new Error("api není nastaveno");
    const r = await timeout(8000, fetch(BASE + cesta));
    return r.json();
  }
  window.ThaiApi = { post, get, BASE };
})();
