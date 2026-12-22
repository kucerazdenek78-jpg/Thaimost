<?php
// Nová rezervace pro tablet („nejdřív volné místo“): velká tlačítka místo rozbalovacích menu, rozpis dne po masérkách,
// klepnutím do volného místa se vybere čas i masérka. Odesílá stejná pole jako klasický formulář (zpracuje rez_uloz()).
// Klasický formulář zůstává na /?r=rez_nova&klasik=1.

function rez_rychla_stranka(array $v, ?string $chyba, array $kol): void
{
    $var = q("SELECT v.id, v.popis, v.cena, v.minuty, v.maserky, v.maserky_min, v.wellness_mistnost AS well, s.id AS sid, s.nazev
              FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id WHERE v.aktivni=1 AND s.aktivni=1 ORDER BY s.poradi, v.poradi")->fetchAll();
    $skup = prichody_skupiny();
    $masterny = [];
    foreach ($skup as $kl => $t) $masterny[] = ['kl' => (string)$kl, 'nazev' => trim($t[0]['skupina']) !== '' ? $t[0]['skupina'] : $t[0]['nazev']];
    $atm = [];
    if (tematicka_maserna_je()) foreach (ATMOSFERY as $k => $a) $atm[] = ['k' => $k, 'nazev' => $a['ikona'] . ' ' . $a['nazev']];
    $dny = [];
    $zkr = ['Ne', 'Po', 'Út', 'St', 'Čt', 'Pá', 'So'];
    for ($i = 0; $i < 7; $i++) {
        $t = strtotime("+$i day");
        $dny[] = ['d' => date('Y-m-d', $t), 'n' => ($i === 0 ? 'Dnes' : ($i === 1 ? 'Zítra' : $zkr[(int)date('w', $t)])) . ' ' . date('j. n.', $t)];
    }
    $klasik = '/?' . http_build_query(['r' => 'rez_nova', 'klasik' => 1] + array_intersect_key($_GET, array_flip(['d', 't', 'm', 'm2', 'v', 'z', 'ms', 'ai', 'delka'])));
    $init = ['varianta' => (int)($v['varianta_id'] ?? 0), 'datum' => (string)($v['datum'] ?? date('Y-m-d')), 'cas' => (string)($v['cas'] ?? ''),
             'm1' => (string)($v['maserka_id'] ?? ''), 'm2' => (string)($v['maserka2_id'] ?? ''), 'platba' => (string)($v['platba'] ?? ''),
             'maserna' => (string)($v['maserna'] ?? ''), 'atm' => (string)($v['atmosfera'] ?? ''), 'zdroj' => (string)($v['zdroj'] ?? 'telefon'),
             'zak' => trim((string)($v['telefon'] ?? '')) !== ''];
    hlavicka('Nová rezervace', ''); ?>
    <style>
      .rr-h{display:flex;align-items:baseline;gap:14px;flex-wrap:wrap}.rr-h h1{margin:.2em 0 .4em}
      .rr-g{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:16px;align-items:start}
      @media (max-width:980px){.rr-g{grid-template-columns:1fr}}
      .rr-l{min-width:0}.rr-s{margin:0 0 12px}
      .rr-t{font-size:.74rem;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:var(--mut);margin:0 0 6px}
      .rr-r{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
      .rr-c{font:inherit;font-size:1.02rem;font-weight:500;min-height:48px;padding:0 16px;border-radius:12px;border:2px solid #d9cbb8;background:#fff;color:var(--tx);cursor:pointer;-webkit-tap-highlight-color:transparent}
      .rr-c small{display:block;font-size:.76rem;font-weight:400;color:var(--mut)}
      .rr-c.on{background:var(--hn);border-color:var(--hn);color:#fff;font-weight:600}.rr-c.on small{color:#ead9c3}
      .rr-c:disabled{background:#efe8de;border-color:#efe8de;color:#8a7f76;text-decoration:line-through;cursor:default}
      .rr-r input[type=date]{min-height:48px;font-size:1rem;border-radius:12px;border:2px solid #d9cbb8;padding:0 10px;width:auto}
      .rr-b{background:#fff;border:1px solid var(--bd);border-radius:14px;padding:10px;overflow-x:auto}
      .rr-bh{display:flex;gap:6px;margin-left:46px}.rr-bh button{flex:1 1 0;min-width:92px;font:inherit;font-weight:700;font-size:.95rem;min-height:46px;border:2px solid transparent;border-radius:10px;background:none;cursor:pointer;color:var(--tx);padding:2px 4px;line-height:1.15}
      .rr-bh button small{display:block;font-weight:400;font-size:.72rem;color:var(--mut)}.rr-bh button.on{border-color:var(--hn);background:#fbf5ea}
      .rr-bb{display:flex;gap:6px;position:relative;margin-top:4px}.rr-osa{width:40px;flex:none;position:relative}
      .rr-osa span{position:absolute;right:4px;font-size:.78rem;color:var(--mut);transform:translateY(-50%)}
      .rr-col{flex:1 1 0;min-width:92px;position:relative;border-radius:10px;background:repeating-linear-gradient(#fbf7f1 0 59px,#eadfce 59px 60px);cursor:pointer;touch-action:manipulation}
      .rr-col i{position:absolute;left:2px;right:2px;border-radius:8px;font-style:normal;font-size:.8rem;padding:3px 6px;overflow:hidden;box-sizing:border-box}
      .rr-col i.b{background:#ddd0bf;color:#4a4038}.rr-col i.x{background:repeating-linear-gradient(135deg,#d8ccbb 0 6px,#efe8de 6px 12px);left:0;right:0;border-radius:0}
      .rr-col i.p{background:rgba(120,110,100,.16);left:0;right:0;border-radius:0;pointer-events:none}
      .rr-col i.v{background:var(--hn);color:#fff;font-weight:700;font-size:.95rem;z-index:2;box-shadow:0 2px 8px rgba(0,0,0,.25)}
      .rr-col.off{cursor:default}
      .rr-col i.v{touch-action:none;cursor:grab;user-select:none;-webkit-user-select:none}.rr-col i.v.tah{cursor:grabbing;opacity:.92}.rr-col i.v.zle{background:#b3261e}
      .rr-posun{display:flex;gap:6px;flex-wrap:wrap}.rr-posun .rr-c{min-height:44px;padding:0 12px;font-size:.95rem}
      .rr-p{position:sticky;top:88px;display:flex;flex-direction:column;gap:12px;max-height:calc(100vh - 190px);max-height:calc(100dvh - 190px);overflow-y:auto;overscroll-behavior:contain}
      /* spodní lišta: cena a Uložit jsou vidět pořád, ať je formulář jakkoli dlouhý */
      .rr-dole{position:fixed;left:0;right:0;bottom:0;z-index:55;background:var(--pap);border-top:1px solid var(--bd);box-shadow:0 -4px 14px rgba(0,0,0,.08);padding:10px 16px calc(10px + env(safe-area-inset-bottom,0px));display:flex;align-items:center;gap:16px}
      .rr-dole .rr-dt{flex:1 1 auto;min-width:0;font-size:1rem;line-height:1.3;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
      .rr-dole .rr-cena{flex:none;gap:10px}.rr-dole .rr-go{flex:none;width:min(320px,42vw)}
      #rr{padding-bottom:96px}.aipom-btn{bottom:100px!important}
      @media (max-width:980px){.rr-p{position:static;max-height:none;overflow:visible}}
      @media (max-width:640px){.rr-dole .rr-dt{display:none}.rr-dole .rr-go{flex:1 1 auto;width:auto}}
      /* mobil: dole je navigace kartotéky (64 px), lišta s Uložit sedí těsně nad ní */
      @media (max-width:760px){.rr-dole{bottom:calc(64px + env(safe-area-inset-bottom,0px));padding:8px 10px}#rr{padding-bottom:88px}.aipom-btn{bottom:calc(150px + env(safe-area-inset-bottom,0px))!important}}
      .rr-kdy{font-size:1.25rem;font-weight:700;line-height:1.3}.rr-kdy.neni{color:var(--mut);font-weight:500;font-size:1.05rem}
      .rr-p input[type=text],.rr-p input[type=search],.rr-p input[type=tel],.rr-p input[type=email],.rr-p input[type=number],.rr-p input:not([type]){min-height:48px;font-size:1.05rem;border-radius:12px;border:2px solid #d9cbb8}
      .rr-zv{display:flex;flex-direction:column;gap:6px;margin-top:6px}.rr-zv .rr-c{text-align:left;padding:6px 12px}
      .rr-karta{border:2px solid var(--hn);border-radius:12px;padding:10px 12px;background:#fbf5ea}.rr-karta b{font-size:1.1rem}
      .rr-cena{display:flex;justify-content:space-between;align-items:baseline}.rr-cena b{font-size:1.7rem}
      .rr-go{font:inherit;font-size:1.2rem;font-weight:700;min-height:60px;border-radius:14px;border:0;background:#8a5a22;color:#fff;cursor:pointer;width:100%}
      .rr-st{font-size:.92rem;padding:6px 10px;border-radius:8px;background:#fdecea;color:#8c1d18}.rr-st:empty{display:none}
      details.rr-d summary{cursor:pointer;font-weight:600;padding:8px 0;min-height:32px}
    </style>
    <div class="rr-h"><h1>Nová rezervace</h1><a class="muted small" href="<?= h($klasik) ?>">klasický formulář</a></div>
    <form method="post" id="rr" autocomplete="off">
      <?= csrf_pole() ?>
      <?= chyba_html($chyba) ?>
      <?php if ($kol) echo kolize_html($kol) ?>
      <?php foreach (['varianta_id' => $init['varianta'] ?: '', 'datum' => $init['datum'], 'cas' => $init['cas'], 'maserka_id' => $init['m1'], 'maserka2_id' => $init['m2'],
                      'platba' => $init['platba'], 'maserna' => $init['maserna'], 'atmosfera' => $init['atm'], 'zdroj' => $init['zdroj']] as $n => $h): ?>
        <input type="hidden" name="<?= $n ?>" value="<?= h((string)$h) ?>">
      <?php endforeach ?>
      <div class="rr-g">
        <div class="rr-l">
          <div class="rr-s"><p class="rr-t">1 · Masáž</p><div class="rr-r" id="rrSl"></div></div>
          <div class="rr-s" id="rrVarS" hidden><p class="rr-t">Délka</p><div class="rr-r" id="rrVar"></div></div>
          <div class="rr-s"><p class="rr-t">2 · Den</p><div class="rr-r" id="rrDny">
            <?php foreach ($dny as $d): ?><button type="button" class="rr-c" data-d="<?= $d['d'] ?>"><?= h($d['n']) ?></button><?php endforeach ?>
            <input type="date" id="rrDen" aria-label="Jiný den" value="<?= h($init['datum']) ?>">
          </div></div>
          <div class="rr-s"><p class="rr-t">3 · Čas a masérka <span style="text-transform:none;letter-spacing:0;font-weight:400" id="rrNap">– klepněte do volného místa u masérky</span></p>
            <div class="rr-b" id="rrB"><p class="muted">Nejdřív vyberte masáž.</p></div></div>
        </div>
        <aside class="rr-p card">
          <div class="rr-kdy neni" id="rrKdy">Zatím není vybraný termín</div>
          <div class="rr-posun" id="rrPosun" hidden><button type="button" class="rr-c" data-p="-15">−15 min</button><button type="button" class="rr-c" data-p="-5">−5</button><button type="button" class="rr-c" data-p="5">+5</button><button type="button" class="rr-c" data-p="15">+15 min</button></div>
          <div class="rr-st" id="rrSt" role="status"></div>
          <div>
            <p class="rr-t">4 · Zákazník</p>
            <div id="rrHled"<?= $init['zak'] ? ' hidden' : '' ?>>
              <input type="search" id="rrQ" placeholder="příjmení, jméno nebo telefon" aria-label="Najít zákazníka">
              <div class="rr-zv" id="rrZv"></div>
            </div>
            <div class="rr-karta" id="rrKarta" hidden></div>
            <div id="rrNovy" hidden>
              <p class="muted small" style="margin:6px 0">Nový zákazník – stačí telefon a jméno, založí se při uložení.</p>
              <label>Telefon *<input name="telefon" id="tel" type="tel" inputmode="tel" value="<?= h($v['telefon'] ?? '') ?>" placeholder="777 123 456"></label>
              <div class="grid2"><label>Jméno<input name="jmeno" id="jmeno" value="<?= h($v['jmeno'] ?? '') ?>"></label>
              <label>Příjmení<input name="prijmeni" id="prijmeni" value="<?= h($v['prijmeni'] ?? '') ?>"></label></div>
              <label>E-mail <span class="muted">(nepovinný)</span><input name="email" id="email" type="email" value="<?= h($v['email'] ?? '') ?>"></label>
              <button type="button" class="btn" id="rrZpet">← hledat v kartotéce</button>
            </div>
            <div id="rrInfo" class="zinfo"></div>
          </div>
          <div><p class="rr-t">Objednal se</p><div class="rr-r" id="rrZdroj">
            <?php foreach (['telefon' => 'Telefonicky', 'osobne' => 'Osobně', 'recepce' => 'Jinak'] as $k => $n): ?><button type="button" class="rr-c" data-k="<?= $k ?>"><?= $n ?></button><?php endforeach ?></div></div>
          <div><p class="rr-t">5 · Platba</p><div class="rr-r" id="rrPl">
            <?php foreach (platby_volby((string)($v['platba'] ?? '')) as $k => $n): ?><button type="button" class="rr-c" data-k="<?= h($k) ?>"><?= h($k === '' ? 'Neurčeno' : $n) ?></button><?php endforeach ?></div>
            <div id="rrPk" hidden style="margin-top:8px"><label>🎁 Kód poukazu nebo číslo objednávky <span class="muted small">(nepovinné – jen se poznamená, odečte se až při příchodu v detailu rezervace)</span>
              <input name="poukaz_kod" id="rrPkKod" value="<?= h($v['poukaz_kod'] ?? '') ?>" maxlength="60" placeholder="např. 26210 nebo TM-26-ABCDE" autocapitalize="characters"></label>
              <div class="small" id="rrPkInfo"></div></div></div>
          <details class="rr-d"<?= (($v['sleva_kod'] ?? '') !== '' || ($v['cena'] ?? '') !== '' || ($v['poznamka'] ?? '') !== '' || $init['maserna'] !== '' || $init['atm'] !== '' || ($v['delka'] ?? '') !== '') ? ' open' : '' ?>>
            <summary>Další: sleva, cena, masérna, poznámka</summary>
            <label>🏷 Slevový kód z e-mailu <span class="muted small">(bez razítka do kartičky)</span><input name="sleva_kod" value="<?= h($v['sleva_kod'] ?? '') ?>" maxlength="20" placeholder="SL-……" style="text-transform:uppercase"></label>
            <div class="grid2"><label>Cena (Kč)<input type="number" name="cena" inputmode="numeric" value="<?= h($v['cena'] ?? '') ?>" placeholder="podle ceníku"></label>
            <label>Délka (min)<input type="number" name="delka" id="rrDelka" inputmode="numeric" min="10" max="300" step="5" value="<?= h($v['delka'] ?? '') ?>" placeholder="podle služby"></label></div>
            <?php if ($masterny): ?><p class="rr-t" style="margin-top:10px">Masérna</p><div class="rr-r" id="rrMs"></div><?php endif ?>
            <?php if ($atm): ?><p class="rr-t" style="margin-top:10px">Atmosféra (jen tematická masérna)</p><div class="rr-r" id="rrAtm"></div><?php endif ?>
            <label style="margin-top:10px">Poznámka<input name="poznamka" value="<?= h($v['poznamka'] ?? '') ?>"></label>
          </details>
          <label class="check"><input type="checkbox" name="poslat_email" value="1" <?= !empty($v['poslat_email']) ? 'checked' : '' ?>> Poslat potvrzení e-mailem (když má e-mail)</label>
        </aside>
      </div>
      <?php /* spodní lišta musí být mimo pravý panel: ten se posouvá uvnitř (overflow) a Safari by v něm pevnou lištu ořízl */ ?>
      <div class="rr-dole"><div class="rr-dt" id="rrDoleT"></div><div class="rr-cena"><span class="muted small" id="rrCenaP">Cena</span><b id="rrCena">–</b></div>
        <button class="rr-go">Uložit rezervaci</button></div>
    </form>
    <script>
    (function () {
      const VAR = <?= json_encode($var, JSON_UNESCAPED_UNICODE) ?>, MS = <?= json_encode($masterny, JSON_UNESCAPED_UNICODE) ?>, ATM = <?= json_encode($atm, JSON_UNESCAPED_UNICODE) ?>;
      const form = document.getElementById('rr'), f = n => form.querySelector('[name="' + n + '"]'), $ = id => document.getElementById(id);
      const esc = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
      const m2 = s => { const p = s.split(':').map(Number); return p[0] * 60 + p[1]; }, hm = n => String(Math.floor(n / 60)).padStart(2, '0') + ':' + String(n % 60).padStart(2, '0');
      const kc = n => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' Kč';
      const PX = 1;   // 1 px = 1 minuta (hodina 60 px)
      let data = null, posl = 0, sluzba = 0, slVse = true;   // slVse: ukázat všechny masáže (po výběru se seznam sbalí, ať je rozpis hned vidět)
      const v = () => VAR.find(x => String(x.id) === f('varianta_id').value) || null;
      const delka = () => parseInt(f('delka').value) || (v() ? parseInt(v().minuty) || 60 : 0);
      const mdelka = () => { const x = v(), m = x ? parseInt(x.maserky_min) || 0 : 0, d = delka(); return m && m < d ? m : d; };
      const pocet = () => v() ? parseInt(v().maserky) : 1;
      const stav = t => { $('rrSt').textContent = t || ''; };

      // ---- masáž a délka ----
      const sluzby = []; VAR.forEach(x => { if (!sluzby.find(s => s.sid === x.sid)) sluzby.push({ sid: x.sid, nazev: x.nazev }); });
      function kresliSluzby() {
        $('rrSl').innerHTML = sluzby.filter(s => slVse || s.sid === sluzba).map(s => '<button type="button" class="rr-c' + (s.sid === sluzba ? ' on' : '') + '" data-s="' + s.sid + '">' + esc(s.nazev) + '</button>').join('')
          + (slVse ? '' : '<button type="button" class="rr-c" data-vse="1" style="border-style:dashed">jiná masáž…</button>');
        const vs = VAR.filter(x => x.sid === sluzba);
        $('rrVarS').hidden = !vs.length;
        $('rrVar').innerHTML = vs.map(x => '<button type="button" class="rr-c' + (String(x.id) === f('varianta_id').value ? ' on' : '') + '" data-v="' + x.id + '">' + esc(x.popis || (x.minuty + ' min')) + '<small>' + kc(x.cena) + '</small></button>').join('');
      }
      $('rrSl').addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return;
        if (b.dataset.vse) { slVse = true; kresliSluzby(); return; }
        sluzba = parseInt(b.dataset.s); slVse = false; const vs = VAR.filter(x => x.sid === sluzba), puv = v();
        // zachovat délku, pokud ji nová služba má; jinak jediná varianta rovnou, víc variant → vybrat
        const stejna = puv ? vs.find(x => x.minuty === puv.minuty) : null;
        f('varianta_id').value = stejna ? stejna.id : (vs.length === 1 ? vs[0].id : '');
        zmenaVar(); });
      $('rrVar').addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return; f('varianta_id').value = b.dataset.v; zmenaVar(); });
      function zmenaVar() {
        if (pocet() === 0) { f('maserka_id').value = ''; f('maserka2_id').value = ''; }
        if (pocet() < 2) f('maserka2_id').value = '';
        kresliSluzby(); souhrn(); nacti();
      }

      // ---- den ----
      function kresliDny() { const d = f('datum').value; $('rrDny').querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.d === d)); $('rrDen').value = d; }
      $('rrDny').addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return; f('datum').value = b.dataset.d; kresliDny(); nacti(); });
      $('rrDen').addEventListener('change', () => { if ($('rrDen').value) { f('datum').value = $('rrDen').value; kresliDny(); nacti(); } });

      // ---- rozpis dne ----
      async function nacti() {
        const d = f('datum').value, dl = delka(), box = $('rrB');
        if (!v()) { box.innerHTML = '<p class="muted">Nejdřív vyberte masáž' + (sluzba ? ' – délku' : '') + '.</p>'; data = null; return; }
        const my = ++posl;
        try {
          const r = await fetch('/?r=den_obs&d=' + d + '&delka=' + dl + '&mdelka=' + mdelka() + '&mimo=0&w=' + (parseInt(v().well) ? 1 : 0));
          const j = await r.json(); if (my !== posl) return; data = j;
        } catch (e) { box.innerHTML = '<p class="warn">Rozpis dne se nepodařilo načíst. Zkuste to znovu.</p>'; return; }
        // vybraný čas už ten den / pro tu délku neplatí → zrušit
        const c = f('cas').value;
        if (c && data && data.ok) {
          const m = data.maserky.find(x => String(x.id) === f('maserka_id').value);
          if (pocet() > 0 && m && proc(m, m2(c))) { f('cas').value = ''; stav('Původně vybraný čas ' + c + ' už pro tuhle masáž není volný – vyberte jiný.'); }
        }
        kresli();
      }
      function kresli() {
        const box = $('rrB'); if (!data || !data.ok) { return; }
        const od = m2(data.od), do_ = m2(data.do), vys = (do_ - od) * PX, n = pocet(), cas = f('cas').value, dl = mdelka();
        const vyb = [f('maserka_id').value, f('maserka2_id').value].filter(Boolean);
        $('rrNap').textContent = n === 0 ? '– wellness bez masérky: vyberte čas' : n >= 2 ? '– párová: klepněte u první masérky na čas, pak na druhou masérku' : '– klepněte do volného místa u masérky; vybraný blok jde přetáhnout na přesný čas';
        if (n === 0) {   // wellness bez masérky: jen časy
          let h = '<div class="rr-r">';
          for (let t = od; t + delka() <= Math.max(m2(data.zavreno), od + delka()); t += 30) {
            const s = hm(t), pl = data.plno.includes(s) || (data.ted >= 0 && t < data.ted);
            h += '<button type="button" class="rr-c' + (s === cas ? ' on' : '') + '" data-t="' + s + '"' + (pl ? ' disabled' : '') + '>' + s.replace(/^0/, '') + '</button>';
          }
          box.innerHTML = h + '</div>'; souhrn(); return;
        }
        let hl = '', tl = '<div class="rr-osa" style="height:' + vys + 'px">';
        for (let x = Math.ceil(od / 60) * 60; x <= do_; x += 60) tl += '<span style="top:' + (x - od) * PX + 'px">' + (x / 60) + ':00</span>';
        tl += '</div>';
        data.maserky.forEach(m => {
          const on = vyb.includes(String(m.id)), nic = !m.volne.length;
          hl += '<button type="button" data-m="' + m.id + '" class="' + (on ? 'on' : '') + '">' + esc(m.jmeno) + '<small>' + (m.popis ? esc(m.popis) : (nic ? 'bez volna' : 'volno ' + m.volne.length + '×')) + '</small></button>';
          let c = '';
          (m.mimo || []).forEach(b => { c += '<i class="x" style="top:' + (m2(b.od) - od) * PX + 'px;height:' + (m2(b.do) - m2(b.od)) * PX + 'px"></i>'; });
          m.bloky.forEach(b => { c += '<i class="b" style="top:' + (Math.max(m2(b.od), od) - od) * PX + 'px;height:' + Math.max(18, (m2(b.do) - Math.max(m2(b.od), od)) * PX - 2) + 'px">' + esc(b.od.replace(/^0/, '') + ' ' + b.kdo) + '</i>'; });
          if (data.ted > od) c += '<i class="p" style="top:0;height:' + (Math.min(data.ted, do_) - od) * PX + 'px"></i>';
          if (cas && on) c += '<i class="v" style="top:' + (m2(cas) - od) * PX + 'px;height:' + Math.max(26, dl * PX - 2) + 'px">' + cas.replace(/^0/, '') + '–' + hm(m2(cas) + dl).replace(/^0/, '') + '</i>';
          tl += '<div class="rr-col' + (nic ? ' off' : '') + '" data-m="' + m.id + '" style="height:' + vys + 'px" role="button" tabindex="0" aria-label="' + esc(m.jmeno) + ' – klepnutím vyberete nejbližší volný čas">' + c + '</div>';
        });
        const nikdo = !data.maserky.some(m => m.volne.length);
        box.innerHTML = (nikdo ? '<p class="warn" style="margin:2px 4px 8px">' + (data.ted >= 99999 ? 'Tento den už uplynul.' : (data.plno || []).length ? 'Ten den už není pro tuhle masáž volné místo – masérny nebo masérky jsou obsazené. Zkuste jiný den nebo kratší masáž.' : 'Ten den není pro tuhle masáž žádná masérka volná. Zkuste jiný den.') + '</p>' : '')
          + '<div class="rr-bh">' + hl + '</div><div class="rr-bb">' + tl + '</div>';
        souhrn();
      }
      function vyber(mid, minuta) {
        const m = data.maserky.find(x => x.id === mid); if (!m) return;
        const n = pocet(), a = f('maserka_id'), b = f('maserka2_id'), cas = f('cas').value;
        stav('');
        if (n >= 2 && a.value && String(mid) !== a.value && cas) {   // párová: druhá masérka do už vybraného času
          if (b.value === String(mid)) b.value = '';
          else if (!proc(m, m2(cas))) b.value = String(mid);
          else stav(m.jmeno + ' není v ' + cas + ' volná – vyberte jinou druhou masérku, nebo jiný čas u první.');
          kresli(); return;
        }
        if (!m.volne.length) { stav(m.jmeno + ' nemá ten den pro tuhle masáž volno' + (m.popis ? ' (' + m.popis + ')' : '') + '.'); return; }
        const vol = m.volne.map(m2);
        const t = minuta == null ? vol[0] : vol.reduce((x, c) => Math.abs(c - minuta) < Math.abs(x - minuta) ? c : x, vol[0]);
        f('cas').value = hm(t); a.value = String(mid);
        if (b.value) { const d = data.maserky.find(x => String(x.id) === b.value); if (!d || !d.volne.includes(hm(t)) || b.value === a.value) b.value = ''; }
        kresli();
      }
      $('rrB').addEventListener('click', e => {
        if (!data) return;
        const t = e.target.closest('button[data-t]'); if (t) { f('cas').value = t.dataset.t; kresli(); return; }
        const hb = e.target.closest('.rr-bh button'); if (hb) { vyber(parseInt(hb.dataset.m), f('cas').value ? m2(f('cas').value) : null); return; }
        const col = e.target.closest('.rr-col'); if (!col) return;
        if (e.target.closest('i.v') || Date.now() - poTahu < 400) return;   // klepnutí na vybraný blok / konec přetažení termín nemění
        const r = col.getBoundingClientRect(), od = m2(data.od);
        vyber(parseInt(col.dataset.m), od + Math.floor((e.clientY - r.top) / PX / 15) * 15);
      });

      // ---- přesný čas: přetažení vybraného bloku (po 5 minutách, i k jiné masérce) a tlačítka ±5 / ±15 min ----
      let poTahu = 0;
      // je masérka v čase t (minuty) na celou masáž volná? vrací '' nebo důvod
      function proc(m, t) {
        const dl = mdelka(), e = t + dl;
        if (t < m2(data.od)) return 'před otevírací dobou';
        if (e > m2(data.zavreno)) return 'masáž by skončila po zavírací době (' + data.zavreno + ')';
        if (data.ted >= 0 && t < data.ted) return 'ten čas už uplynul';
        if ((data.plno || []).includes(hm(Math.floor(t / 15) * 15))) return 'masérny jsou v tu dobu plné';
        if (m) {
          if ((m.mimo || []).some(b => m2(b.od) < e && m2(b.do) > t)) return m.jmeno + ' v tu dobu nepracuje';
          const k = m.bloky.find(b => m2(b.od) < e && m2(b.do) > t);
          if (k) return m.jmeno + ' má ' + k.od.replace(/^0/, '') + '–' + k.do.replace(/^0/, '') + ' ' + k.kdo + ' (včetně přestávky)';
        }
        return '';
      }
      function nastavCas(t, mid) {   // zkusí nastavit přesný čas (a případně jinou první masérku); vrací true, když to šlo
        const a = f('maserka_id'), b = f('maserka2_id'), n = pocet();
        const m1 = n > 0 ? data.maserky.find(x => String(x.id) === String(mid != null ? mid : a.value)) : null;
        let d = proc(m1, t);
        if (!d && n >= 2 && b.value && String(m1 ? m1.id : '') !== b.value) d = proc(data.maserky.find(x => String(x.id) === b.value), t);
        if (d) { stav('Na ' + hm(t).replace(/^0/, '') + ' to nejde: ' + d + '.'); return false; }
        f('cas').value = hm(t); if (m1) { if (b.value === String(m1.id)) b.value = ''; a.value = String(m1.id); }
        stav(''); return true;
      }
      $('rrPosun').addEventListener('click', e => { const b = e.target.closest('button'); if (!b || !data || !f('cas').value) return; nastavCas(m2(f('cas').value) + parseInt(b.dataset.p)); kresli(); });
      let tah = null;
      $('rrB').addEventListener('pointerdown', e => {
        const el = e.target.closest('.rr-col i.v'); if (!el || !data) return;
        const col = el.closest('.rr-col');
        tah = { el, id: e.pointerId, dy: e.clientY - el.getBoundingClientRect().top, mid: parseInt(col.dataset.m), t: m2(f('cas').value), hyb: false, x0: e.clientX, y0: e.clientY };
        try { el.setPointerCapture(e.pointerId); } catch (x) {}
        e.preventDefault();
      });
      $('rrB').addEventListener('pointermove', e => {
        if (!tah || e.pointerId !== tah.id) return;
        if (!tah.hyb && Math.abs(e.clientX - tah.x0) + Math.abs(e.clientY - tah.y0) < 6) return;
        tah.hyb = true; tah.el.classList.add('tah');
        // sloupec pod prstem (u párové zůstává blok u své masérky – druhá se vybírá klepnutím)
        let col = tah.el.closest('.rr-col');
        if (pocet() < 2) { const pod = document.elementsFromPoint(e.clientX, e.clientY).map(x => x.closest && x.closest('.rr-col')).find(Boolean); if (pod && pod !== col) { pod.appendChild(tah.el); col = pod; } }
        const r = col.getBoundingClientRect(), od = m2(data.od), dl = mdelka();
        let t = od + Math.round((e.clientY - tah.dy - r.top) / PX / 5) * 5;
        t = Math.max(od, Math.min(t, m2(data.do) - dl));
        tah.t = t; tah.mid = parseInt(col.dataset.m);
        const m = data.maserky.find(x => x.id === tah.mid), d = proc(m, t);
        tah.el.style.top = (t - od) * PX + 'px'; tah.el.textContent = hm(t).replace(/^0/, '') + '–' + hm(t + dl).replace(/^0/, '');
        tah.el.classList.toggle('zle', !!d);
      });
      const konecTahu = e => {
        if (!tah || e.pointerId !== tah.id) return;
        const t = tah; tah = null;
        if (t.hyb) { poTahu = Date.now(); if (e.type === 'pointerup') nastavCas(t.t, t.mid); }
        kresli();
      };
      $('rrB').addEventListener('pointerup', konecTahu); $('rrB').addEventListener('pointercancel', konecTahu);

      $('rrB').addEventListener('keydown', e => { const col = e.target.closest('.rr-col'); if (col && data && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); vyber(parseInt(col.dataset.m), f('cas').value ? m2(f('cas').value) : null); } });

      // ---- skupiny tlačítek navázané na skryté pole ----
      function skupina(id, pole, polozky) {
        const el = $(id); if (!el) return;
        if (polozky) el.innerHTML = polozky.map(p => '<button type="button" class="rr-c" data-k="' + esc(p[0]) + '">' + esc(p[1]) + '</button>').join('');
        const kr = () => el.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.k === f(pole).value));
        el.addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return; f(pole).value = b.dataset.k; kr(); souhrn(); });
        kr();
      }
      skupina('rrPl', 'platba'); skupina('rrZdroj', 'zdroj');
      skupina('rrMs', 'maserna', [['', 'Automaticky']].concat(MS.map(m => [m.kl, m.nazev])));
      skupina('rrAtm', 'atmosfera', [['', 'Bez atmosféry']].concat(ATM.map(a => [a.k, a.nazev])));
      $('rrDelka').addEventListener('change', () => { nacti(); });
      f('cena').addEventListener('input', souhrn);

      // ---- souhrn vpravo ----
      function souhrn() {
        const x = v(), cas = f('cas').value, k = $('rrKdy');
        const den = (() => { const b = $('rrDny').querySelector('button.on'); if (b) return b.textContent; const p = f('datum').value.split('-'); return parseInt(p[2]) + '. ' + parseInt(p[1]) + '. ' + p[0]; })();
        if (x && cas) {
          const jm = [f('maserka_id').value, f('maserka2_id').value].filter(Boolean).map(id => { const m = data && data.maserky.find(q => String(q.id) === id); return m ? m.jmeno : ''; }).filter(Boolean);
          k.className = 'rr-kdy';
          k.innerHTML = esc(den) + ' · ' + esc(cas.replace(/^0/, '')) + '–' + esc(hm(m2(cas) + delka()).replace(/^0/, '')) + (jm.length ? '<br>' + esc(jm.join(' + ')) : '') + '<br><span style="font-weight:500;font-size:1rem">' + esc(x.nazev + ' · ' + (x.popis || x.minuty + ' min')) + '</span>'
            + (pocet() >= 2 && jm.length < 2 ? '<br><span class="warn" style="font-size:.95rem">ještě druhou masérku</span>' : '');
        } else { k.className = 'rr-kdy neni'; k.textContent = x ? 'Klepněte do volného místa v rozpisu' : 'Vyberte masáž'; }
        $('rrPosun').hidden = !(x && cas);
        const zj = (($('jmeno').value + ' ' + $('prijmeni').value).trim()) || $('tel').value.trim();
        $('rrDoleT').textContent = [x && cas ? k.innerText.replace(/\n+/g, ' · ') : (x ? x.nazev + ' – vyberte čas' : 'Vyberte masáž'), zj || 'zákazník zatím nevybrán'].join(' · ');
        const rucni = f('cena').value !== '';
        $('rrCena').textContent = ['bonus', 'darek'].includes(f('platba').value) ? '0 Kč' : rucni ? kc(parseInt(f('cena').value) || 0) : x ? kc(x.cena) : '–';
        $('rrCenaP').textContent = 'Cena' + (f('sleva_kod').value.trim() && !rucni ? ' (sleva z kódu se odečte při uložení)' : '');
      }
      f('sleva_kod').addEventListener('input', souhrn);
      // poukaz: pole se ukáže u platby „Poukazem“ (nebo když už je kód vyplněný); kartotéka hned napíše, jestli ho zná a kolik na něm zbývá
      const pk = $('rrPk'), pkK = $('rrPkKod'), pkI = $('rrPkInfo');
      function pkUkaz() { pk.hidden = !(f('platba').value === 'poukaz' || pkK.value.trim() !== ''); }
      $('rrPl').addEventListener('click', () => { pkUkaz(); if (f('platba').value === 'poukaz' && !pkK.value) pkK.focus(); });
      let pt, ps = 0;
      async function pkOver() {
        const k = pkK.value.trim(); if (k.length < 3) { pkI.textContent = ''; return; }
        const my = ++ps; let d = [];
        try { d = (await (await fetch('/?r=hledej_zak&q=' + encodeURIComponent(k))).json()).filter(x => x.typ === 'poukaz'); } catch (e) {}
        if (my !== ps) return;
        pkI.innerHTML = d.length ? d.slice(0, 2).map(x => '✓ ' + esc(x.nazev) + ' – ' + esc(x.info)).join('<br>') : '<span class="warn">Takový poukaz v kartotéce není – zkontrolujte číslo (rezervaci jde uložit i tak).</span>';
      }
      pkK.addEventListener('input', () => { clearTimeout(pt); pt = setTimeout(pkOver, 350); });
      pkUkaz(); if (pkK.value.trim()) pkOver();

      // ---- zákazník: hledání, karta, nový ----
      const q = $('rrQ'), zv = $('rrZv'), karta = $('rrKarta'), novy = $('rrNovy'), hled = $('rrHled'), tel = $('tel');
      function ukazKartu() {
        const jm = (($('jmeno').value + ' ' + $('prijmeni').value).trim()) || 'Zákazník';
        karta.innerHTML = '<b>' + esc(jm) + '</b><br>' + esc(tel.value) + ' <button type="button" class="btn" id="rrZmen" style="float:right;margin-top:-18px">změnit</button>';
        karta.hidden = false; hled.hidden = true; novy.hidden = true; nactiInfo(); souhrn();
      }
      function hledej() { karta.hidden = true; novy.hidden = true; hled.hidden = false; $('rrInfo').innerHTML = ''; }
      function novyZak(text) {
        ['jmeno', 'prijmeni', 'email'].forEach(k => { $(k).value = ''; }); tel.value = '';
        text = (text || '').trim();
        if (/^[\d +]+$/.test(text) && text.replace(/\D/g, '').length >= 6) tel.value = text;
        else if (text) { const p = text.split(/\s+/); if (p.length > 1) { $('jmeno').value = p[0]; $('prijmeni').value = p.slice(1).join(' '); } else $('prijmeni').value = p[0]; }
        ['jmeno', 'prijmeni'].forEach(k => { const el = $(k); if (el.value) el.value = el.value.charAt(0).toUpperCase() + el.value.slice(1); });
        karta.hidden = true; hled.hidden = true; novy.hidden = false; $('rrInfo').innerHTML = '';
        (tel.value ? $('jmeno') : tel).focus();
      }
      async function nactiInfo() {
        const box = $('rrInfo'); if (tel.value.replace(/\D/g, '').length < 9) { box.innerHTML = ''; return; }
        try { const d = await (await fetch('/?r=hledat&tel=' + encodeURIComponent(tel.value))).json(); box.innerHTML = d.ok ? d.html : ''; return d; } catch (e) { box.innerHTML = ''; }
      }
      karta.addEventListener('click', e => { if (e.target.closest('#rrZmen')) { tel.value = ''; ['jmeno', 'prijmeni', 'email'].forEach(k => { $(k).value = ''; }); hledej(); q.value = ''; zv.innerHTML = ''; q.focus(); } });
      $('rrZpet').addEventListener('click', () => { tel.value = ''; hledej(); q.focus(); });
      let zt, zs = 0;
      q.addEventListener('input', () => { clearTimeout(zt); zt = setTimeout(async () => {
        const t = q.value.trim(); if (t.length < 2) { zv.innerHTML = ''; return; }
        const my = ++zs; let d = [];
        try { d = (await (await fetch('/?r=hledej_zak&q=' + encodeURIComponent(t))).json()).filter(x => x.typ === 'zak'); } catch (e) {}
        if (my !== zs) return;
        zv.innerHTML = d.map((x, i) => '<button type="button" class="rr-c" data-i="' + i + '"><b>' + esc(x.nazev) + '</b> · ' + esc(x.tel) + '<small>' + esc(x.info) + '</small></button>').join('')
          + '<button type="button" class="rr-c" data-novy="1" style="border-style:dashed">➕ ' + (d.length ? 'Není mezi nimi – nový zákazník' : 'V kartotéce není – založit nového zákazníka') + '</button>';
        zv._d = d;
      }, 220); });
      zv.addEventListener('click', e => {
        const b = e.target.closest('button'); if (!b) return;
        if (b.dataset.novy) { novyZak(q.value); return; }
        const x = zv._d[parseInt(b.dataset.i)]; if (!x) return;
        tel.value = x.telefon; $('jmeno').value = x.jmeno || ''; $('prijmeni').value = x.prijmeni || ''; $('email').value = x.email || '';
        zv.innerHTML = ''; q.value = ''; ukazKartu();
      });
      ['tel', 'jmeno', 'prijmeni'].forEach(k => $(k).addEventListener('input', souhrn));
      // nový zákazník: když telefon už v kartotéce je, rovnou ho nabídnout (ať nevznikne dvakrát)
      let tt; tel.addEventListener('input', () => { clearTimeout(tt); tt = setTimeout(async () => {
        if (novy.hidden || tel.value.replace(/\D/g, '').length < 9) return;
        const d = await nactiInfo();
        if (d && d.ok) { ['jmeno', 'prijmeni', 'email'].forEach(k => { if (!$(k).value) $(k).value = d[k] || ''; }); stav(''); ukazKartu(); }
      }, 400); });

      // ---- odeslání ----
      form.addEventListener('submit', e => {
        let ch = '';
        if (!v()) ch = 'Vyberte masáž a délku.';
        else if (!f('cas').value) ch = 'Vyberte čas – klepněte do volného místa v rozpisu.';
        else if (tel.value.replace(/\D/g, '').length < 9) { ch = 'Vyberte zákazníka, nebo u nového vyplňte telefon.'; if (karta.hidden && novy.hidden) q.focus(); }
        if (ch) { e.preventDefault(); stav(ch); $('rrSt').scrollIntoView({ block: 'center', behavior: 'smooth' }); }
      });

      // ---- start: obnovit stav (předvyplnění z odkazu nebo po chybě) ----
      const x0 = v(); if (x0) { sluzba = x0.sid; slVse = false; }
      kresliSluzby(); kresliDny(); souhrn();
      if (<?= $init['zak'] ? 'true' : 'false' ?>) ukazKartu();
      nacti();
    })();
    </script>
    <?php paticka();
}
