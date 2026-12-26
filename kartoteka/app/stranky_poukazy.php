<?php
// Dárkové poukazy: seznam, detail, nový z recepce, uplatnění.
require_once __DIR__ . '/poukaz_historie.php';   // kdo poukaz vystavil, vydal, uplatnil

function stranka_poukazy(array $u): void
{
    if (is_file(__DIR__ . '/odstoupeni.php')) { require_once __DIR__ . '/odstoupeni.php'; ods_akce(); }
    dotaz_akce($u);
    $f = $_GET['f'] ?? 'aktivni';
    $kde = ['aktivni' => "stav IN ('objednano','zaplaceno','vydano')", 'objednano' => "stav='objednano'", 'vse' => '1=1',
            'uplatnene' => "stav IN ('uplatneno','propadle')", 'zrusene' => "stav='zruseno'",
            // poukazy k vyzvednutí na prodejně (ne e-mailem) bez vyplněného 4místného čísla – z recepce i z webu
            'bezcisla' => "stav IN ('objednano','zaplaceno','vydano') AND TRIM(COALESCE(cislo_tisteny,''))='' AND COALESCE(prevzeti,'') NOT LIKE '%mail%' AND COALESCE(prevzeti,'') NOT LIKE '%z kartotéky%'"][$f] ?? "stav IN ('objednano','zaplaceno','vydano')";
    $hl = trim($_GET['q'] ?? '');
    // přesný kód (opsaný z vytištěného poukazu) → rovnou karta poukazu
    if ($hl !== '' && ($nal = poukaz_podle_kodu($hl))) presmeruj("/?r=poukaz&id=$nal[id]");
    $p = [];
    if ($hl !== '') {
        // hledání prohledává všechny stavy (i zrušené/uplatněné); číslo objednávky z e-mailu (= variabilní symbol) se hledá přesně
        $kde = '(kod LIKE ? OR cislo_tisteny LIKE ? OR objednal_jmeno LIKE ? OR pro_koho LIKE ? OR objednal_email LIKE ?' . (preg_replace('~\D~', '', $hl) !== '' ? ' OR objednal_tel LIKE ?' : '') . ')';
        $p = ["%$hl%", "%$hl%", "%$hl%", "%$hl%", "%$hl%"];
        if (preg_replace('~\D~', '', $hl) !== '') $p[] = '%' . preg_replace('~\D~', '', $hl) . '%';
        $cisloObj = ltrim(preg_replace('~^(č\.?|c\.?|#)\s*~iu', '', $hl), '0');
        if ($cisloObj !== '' && ctype_digit($cisloObj)) { $kde = "($kde OR id=? OR vs=?)"; $p[] = (int)$cisloObj; $p[] = $cisloObj; }
    }
    $rows = q("SELECT * FROM poukazy WHERE $kde ORDER BY vytvoreno DESC LIMIT 300", $p)->fetchAll();
    // propadlé označit
    q("UPDATE poukazy SET stav='propadle' WHERE stav IN ('zaplaceno','vydano') AND platnost_do IS NOT NULL AND platnost_do < ?", [date('Y-m-d')]);

    hlavicka('Poukazy', 'poukazy'); ?>
    <?= function_exists('ods_html') ? ods_html() : '' ?>
    <div class="cal-nav">
      <h1>Dárkové poukazy</h1>
      <form class="grow"><input type="hidden" name="r" value="poukazy"><input type="hidden" name="f" value="<?= h($f) ?>"><input name="q" value="<?= h($hl) ?>" placeholder="číslo objednávky, kód, jméno, telefon, e-mail" autocapitalize="characters"></form>
      <button type="button" class="btn" onclick="document.body.classList.add('tisk-seznam');print();document.body.classList.remove('tisk-seznam')">🖨 Vytisknout seznam</button>
      <a class="btn primary" href="/?r=poukaz_novy">+ Vystavit poukaz</a>
    </div>
    <?= nedor_banner() ?>
    <?php if ($nPlateb = platby_ke_sparovani()): ?><p class="flash warn">💳 <?= $nPlateb ?> platb<?= $nPlateb === 1 ? 'a čeká' : ($nPlateb < 5 ? 'y čekají' : ' čeká') ?> na spárování s poukazem – <a href="/?r=nastaveni&amp;sekce=platby">otevřít Platby</a></p><?php endif ?>
    <p class="muted small"><?php foreach (['aktivni' => 'aktivní', 'objednano' => 'čekají na platbu', 'uplatnene' => '📦 archiv: uplatněné / propadlé', 'zrusene' => '🚫 archiv: zrušené', 'bezcisla' => '🏠 k doplnění čísla', 'vse' => 'vše'] as $k => $t): ?>
      <a href="/?r=poukazy&f=<?= $k ?>"<?= $f === $k ? ' class="on"' : '' ?>><?= $t ?></a> · <?php endforeach ?><?php if (je_admin()): ?> <a href="/?r=poukaz_pdf&zaloha=1" title="Všechny platné poukazy v jednom PDF (seznam + každý poukaz na stránce). Totéž chodí každé ráno e-mailem na adresu salonu.">⬇️ záloha všech platných (PDF)</a><?php endif ?></p>
    <?php if ($f === 'objednano' && $hl === '') echo dotaz_prehled($u); ?>
    <?php if ($f === 'bezcisla'): ?><p class="muted small">Poukazy k vyzvednutí na prodejně (<?= count($rows) ?>) – z recepce i z webu – které ještě nemají vyplněné 4místné číslo předtištěného poukazu (🏠). Klikni na poukaz a číslo doplň, nebo vytiskni seznam a doplň ručně do sloupce vpravo.</p><?php endif ?>
    <table class="tbl">
      <tr><th>Kód</th><th>Stav</th><th>Platba</th><th>Hodnota</th><th>Zůstatek</th><th>Pro</th><th>Objednal</th><th>Platnost</th><th>Vytvořeno</th><?php if ($f === 'bezcisla'): ?><th>Doplnit číslo</th><?php endif ?></tr>
      <?php foreach ($rows as $pk): ?>
        <tr onclick="location='/?r=poukaz&id=<?= $pk['id'] ?>'">
          <td><a href="/?r=poukaz&id=<?= $pk['id'] ?>"><?= h($pk['kod']) ?></a><?= ($pk['motiv'] ?? '') === 'vanocni' ? ' 🎄' : '' ?><?php if (($pk['zdroj'] ?? '') === 'web'): ?><br><b class="small">obj. č. <?= h(poukaz_cislo_obj($pk)) ?></b><?php endif ?><?php if (trim((string)$pk['vs']) !== '' && (($pk['zdroj'] ?? '') !== 'web' || $pk['vs'] !== (string)poukaz_cislo_obj($pk))): ?><br><span class="small">VS <?= h($pk['vs']) ?></span><?php endif ?><?php if (trim((string)($pk['cislo_tisteny'] ?? '')) !== ''): ?><br><span class="muted small">🏠 č. <?= h($pk['cislo_tisteny']) ?></span><?php endif ?></td>
          <td><span class="stav p-<?= h($pk['stav']) ?>"><?= h(STAVY_POUKAZU[$pk['stav']]) ?></span><?php if (nedor_poukaz((int)$pk['id'])): ?><br><b class="small" style="color:var(--err)">⚠️ e-mail nedoručen</b><?php endif ?><?php if (in_array($pk['stav'], ['vydano', 'uplatneno'], true) && ($vy = poukaz_vydal_mapa()[$pk['kod']] ?? '') !== ''): ?><br><span class="muted small">vydal(a) <?= h($vy) ?></span><?php endif ?></td>
          <?php $plt = mb_strtolower((string)($pk['platba'] ?? '')); $pltTxt = $plt === 'darek' ? '🎁 dárek' : (str_contains($plt, 'převod') ? '🏦 převodem' : (str_contains($plt, 'hotov') ? '💵 hotově' : (trim($plt) !== '' ? h($pk['platba']) : '—'))); ?>
          <td style="white-space:nowrap"><?= $pltTxt ?><?php if (($pk['zdroj'] ?? '') === 'web'): ?><br><span class="muted small"><?= poukaz_chce_email($pk) ? 'e-mailem' : 'osobně v salonu' ?></span><?php endif ?></td>
          <td><?= h($pk['sluzba_text'] ?: kc($pk['hodnota'])) ?></td>
          <td><?= kc($pk['zustatek']) ?></td>
          <td><?= h($pk['pro_koho']) ?></td>
          <td><?= poukaz_objednatel_html($pk) ?> <span class="muted small"><?= h(telefon_cz($pk['objednal_tel'])) ?></span></td>
          <td><?= $pk['platnost_do'] ? date('j. n. Y', strtotime($pk['platnost_do'])) : '—' ?></td>
          <td class="small"><?= h(datum_cz($pk['vytvoreno'], false)) ?> <span class="muted"><?= h($pk['zdroj']) ?></span></td>
          <?php if ($f === 'bezcisla'): ?><td style="min-width:3cm">&nbsp;</td><?php endif ?>
        </tr>
      <?php endforeach ?>
    </table>
    <?php paticka();
}

function stranka_poukaz_novy(array $u): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $p = $_POST;
        $hodnota = (int)($p['hodnota'] ?? 0);
        // na konkrétní masáž: hodnota = cena z ceníku, služba = „Název – varianta“ (vytiskne se v políčku Procedura)
        if (($p['typ'] ?? '') === 'masaz') {
            $v = q1('SELECT v.*, s.nazev FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id WHERE v.id=? AND v.aktivni=1', [(int)($p['varianta_id'] ?? 0)]);
            if (!$v) { flash('Vyberte masáž.', 'err'); presmeruj('/?r=poukaz_novy'); }
            $hodnota = (int)$v['cena'];
            $p['sluzba_text'] = $v['nazev'] . ' – ' . $v['popis'];
        } else $p['sluzba_text'] = '';
        if ($hodnota < 1) { flash('Zadejte hodnotu poukazu.', 'err'); presmeruj('/?r=poukaz_novy'); }
        // jak se předá: vytisknout z kartotéky (kód a QR se vytvoří, nic se neposílá) / poslat e-mailem / předtištěný z prodejny
        $predani = in_array($p['predani'] ?? '', ['tisk', 'email', 'predtisteny'], true) ? $p['predani'] : 'tisk';
        $mailK = trim((string)($p['objednal_email'] ?? ''));
        if ($predani === 'email' && !filter_var($mailK, FILTER_VALIDATE_EMAIL)) { flash('Pro poslání e-mailem vyplňte platný e-mail zákazníka.', 'err'); presmeruj('/?r=poukaz_novy'); }
        // kód: z předtištěného poukazu (recepce ho opíše), jinak vygeneruje kartotéka
        $kod = $predani === 'predtisteny' ? poukaz_kod_norm((string)($p['kod'] ?? '')) : '';
        if ($kod !== '' && strlen($kod) < 3) { flash('Kód poukazu je moc krátký.', 'err'); presmeruj('/?r=poukaz_novy'); }
        if ($kod !== '' && ($jiny = poukaz_podle_kodu($kod))) { flash("Poukaz s kódem $jiny[kod] už v kartotéce je.", 'err'); presmeruj("/?r=poukaz&id=$jiny[id]"); }
        if ($kod === '') $kod = poukaz_kod();
        $platnost = preg_match('~^\d{4}-\d{2}-\d{2}$~', $p['platnost_do'] ?? '') ? $p['platnost_do'] : null;
        $darek = ($p['platba'] ?? '') === 'darek';
        if ($darek && !smi_upravit_tym($u)) { flash('Dárek od salonu může dát jen vedoucí pracovník nebo admin.', 'err'); presmeruj('/?r=poukaz_novy'); }
        $stav = $darek || !empty($p['zaplaceno']) ? 'vydano' : 'objednano';   // dárek se neplatí, platí hned
        q("INSERT INTO poukazy(kod,hodnota,zustatek,sluzba_text,platnost_do,stav,objednal_jmeno,objednal_tel,objednal_email,pro_koho,od_koho,venovani,prevzeti,platba,poznamka,zdroj)
           VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'recepce')",
            [$kod, $hodnota, $hodnota, trim($p['sluzba_text'] ?? ''), $platnost, $stav, trim($p['objednal_jmeno'] ?? ''), telefon_norm($p['objednal_tel'] ?? ''),
             trim($p['objednal_email'] ?? ''), trim($p['pro_koho'] ?? ''), trim($p['od_koho'] ?? ''), trim($p['venovani'] ?? ''),
             ['tisk' => 'vytištěný z kartotéky', 'email' => 'e-mailem', 'predtisteny' => 'osobně'][$predani], $p['platba'] ?? '', trim($p['poznamka'] ?? '')]);
        $id = (int)db()->lastInsertId();
        $motiv = poukaz_motiv_dostupny((string)($p['motiv'] ?? '')) ? (string)$p['motiv'] : poukaz_motiv_vychozi();
        q('UPDATE poukazy SET vs=?, motiv=? WHERE id=?', [poukaz_vs_recepce($id), $motiv, $id]);
        // poukaz se vede pod kupujícím (podle telefonu); může ho darovat – držitele pak lze změnit na kartě poukazu
        $tel = telefon_norm($p['objednal_tel'] ?? '');
        if ($tel !== '') {
            $jm = trim($p['objednal_jmeno'] ?? ''); $parts = preg_split('~\s+~', $jm, 2);
            q('UPDATE poukazy SET zakaznik_id=? WHERE id=?', [zakaznik_najdi_nebo_zaloz($tel, $parts[0] ?? '', $parts[1] ?? '', trim($p['objednal_email'] ?? '')), $id]);
            zakaznik_email_posledni($tel, (string)($p['objednal_email'] ?? ''));
        }
        zapis_log('poukaz_novy', $kod . ($stav === 'vydano' ? ' vydano' : ''), eet_prijal());
        $razZ = poukaz_razitko($id);   // zaplacený poukaz = razítko kupujícímu
        flash(($darek ? "Poukaz $kod vystaven jako dárek od salonu – bez razítka a mimo pokladnu." : "Poukaz $kod vystaven.") . ($razZ ? ' Kupující dostal razítko na věrnostní kartičku.' : ''));
        // poukaz zaplacený na recepci hotově / kartou = tržba na místě (EET)
        if (function_exists('eet_poukaz_prodej') && $stav === 'vydano' && ($p['platba'] ?? '') === 'hotove') eet_poukaz_prodej($id, 'hotove');
        elseif (!$darek && function_exists('eet_zapnuto') && eet_zapnuto() && $stav === 'vydano') flash('Zaplatil zákazník QR kódem přímo tady v salonu? Zapište to vpravo dole v kartě EET.', 'warn');
        if ($predani === 'email') {
            if ($stav === 'vydano') { [$zprava, $typ] = poukaz_posli_emailem(q1('SELECT * FROM poukazy WHERE id=?', [$id]), $mailK); flash($zprava, $typ); }
            else flash('Poukaz čeká na platbu. Pošlete ho odsud, až bude zaplacený (u spárované platby převodem odejde sám).', 'warn');
        }
        presmeruj("/?r=poukaz&id=$id" . ($predani === 'tisk' && $stav === 'vydano' ? '&hotovo=1' : ''));
    }
    hlavicka('Nový poukaz', 'poukazy'); ?>
    <h1>Vystavit poukaz</h1>
    <form method="post" class="card">
      <?= csrf_pole() ?>
      <?php $vars = q("SELECT v.id, v.popis, v.cena, s.nazev FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id WHERE v.aktivni=1 AND s.aktivni=1 AND v.cena>0 ORDER BY s.poradi, v.poradi")->fetchAll(); ?>
      <p class="muted small" style="margin:0 0 4px">Jak poukaz předáte</p>
      <div class="seg pk-typ" role="radiogroup" aria-label="Jak poukaz předáte">
        <label><input type="radio" name="predani" value="tisk" checked> 🖨 Vytisknu ho (neposílat)</label>
        <label><input type="radio" name="predani" value="email"> ✉️ Poslat e-mailem</label>
        <label><input type="radio" name="predani" value="predtisteny"> 📄 Předtištěný z prodejny</label>
      </div>
      <p class="muted small" id="pkPred"></p>
      <label id="pkKod" hidden>Kód z předtištěného poukazu <span class="muted small">(opište ho z poukazu; když na něm není, nechte prázdné a kartotéka vytvoří nový)</span>
        <input name="kod" maxlength="40" autocapitalize="characters" autocomplete="off" placeholder="např. TM-0123" style="text-transform:uppercase"></label>
      <?php $mv = poukaz_motiv_vychozi(); ?>
      <label id="pkVzhled">Vzhled poukazu
        <select name="motiv">
          <?php foreach (POUKAZ_MOTIVY as $sk => $sknaz): ?><optgroup label="<?= $sk === 'vanocni' ? '🎄 Vánoční' : '🎁 Dárkové' ?>">
            <?php foreach (poukaz_vzhledy_skupiny($sk) as $k => $nazev): ?><option value="<?= h($k) ?>"<?= $k === $mv ? ' selected' : '' ?>><?= h($nazev) ?></option><?php endforeach ?>
          </optgroup><?php endforeach ?>
        </select></label>
      <div class="seg pk-typ" role="radiogroup">
        <label><input type="radio" name="typ" value="castka" checked> Na částku</label>
        <label><input type="radio" name="typ" value="masaz"> Na konkrétní masáž</label>
      </div>
      <div class="grid3">
        <label id="pkCastka">Hodnota (Kč) *<input type="number" name="hodnota" min="1" required list="pkHodnoty"><datalist id="pkHodnoty"><option value="500"><option value="1000"><option value="1500"><option value="2000"></datalist></label>
        <label id="pkMasaz" hidden>Masáž *<select name="varianta_id"><option value="">— vyberte masáž —</option>
          <?php $sk = null; foreach ($vars as $v): if ($sk !== $v['nazev']): if ($sk !== null): ?></optgroup><?php endif; $sk = $v['nazev']; ?><optgroup label="<?= h($sk) ?>"><?php endif ?>
            <option value="<?= (int)$v['id'] ?>" data-cena="<?= (int)$v['cena'] ?>"><?= h($v['nazev'] . ' – ' . $v['popis'] . ' – ' . number_format((int)$v['cena'], 0, ',', ' ') . ' Kč') ?></option>
          <?php endforeach; if ($sk !== null): ?></optgroup><?php endif ?>
        </select><span class="muted small" id="pkCena"></span></label>
        <label>Platnost do <span class="muted small">(<?= poukaz_platnost_mes() ?> měs. od nákupu – do té doby se musí objednat)</span><input type="date" name="platnost_do" value="<?= poukaz_platnost_od() ?>"></label>
      </div>
      <div class="grid3">
        <label>Pro koho<input name="pro_koho"></label>
        <label>Od koho<input name="od_koho"></label>
        <label>Platba<select name="platba"><?= moznosti(['hotove' => 'Hotově', 'karta' => 'Kartou', 'prevod' => 'Převodem'] + (smi_upravit_tym($u) ? ['darek' => '🎁 Dárek od salonu'] : []), 'hotove') ?></select></label>
      </div>
      <label>Přání <span class="muted small">(jen pro recepci, netiskne se)</span><input name="venovani" maxlength="120"></label>
      <div id="pkZak" style="border:1px solid var(--bd);border-radius:10px;padding:12px;margin:8px 0">
        <label style="margin-top:0">🔎 Zákazník <span class="muted small">(jméno, telefon nebo e-mail – najde ho v kartotéce, nebo ho založíte)</span>
          <input id="pkHl" type="search" autocomplete="off" placeholder="začněte psát…"></label>
        <div id="pkNab"></div>
        <div class="grid3">
          <label>Jméno a příjmení<input name="objednal_jmeno" autocomplete="off"></label>
          <label>Telefon<input name="objednal_tel" type="tel" autocomplete="off"></label>
          <label>E-mail<input name="objednal_email" type="email" autocomplete="off"></label>
        </div>
        <p class="small" id="pkZakInfo" style="margin:4px 0 0" aria-live="polite"></p>
      </div>
      <label>Poznámka<input name="poznamka"></label>
      <label class="check" id="pkZapl"><input type="checkbox" name="zaplaceno" value="1" checked> Zaplaceno a předáno teď</label>
      <p class="muted small" id="pkDarek" hidden>🎁 Dárek od salonu: poukaz platí hned, zákazník nic neplatí, nedostane razítko a do pokladny ani do EET nejde nic.</p>
      <button class="btn primary">Vystavit</button>
    </form>
    <script>
    (function () {
      const f = document.currentScript.previousElementSibling, c = document.getElementById('pkCastka'), m = document.getElementById('pkMasaz'), info = document.getElementById('pkCena');
      function prepni() {
        const masaz = f.querySelector('[name=typ]:checked').value === 'masaz';
        c.hidden = masaz; m.hidden = !masaz;
        f.hodnota.required = !masaz; f.varianta_id.required = masaz;
        const o = f.varianta_id.selectedOptions[0];
        info.textContent = masaz && o && o.dataset.cena ? 'Hodnota poukazu: ' + Number(o.dataset.cena).toLocaleString('cs-CZ') + ' Kč (podle ceníku)' : '';
      }
      f.querySelectorAll('[name=typ]').forEach(r => r.addEventListener('change', prepni));
      f.varianta_id.addEventListener('change', prepni);
      const dar = () => { const d = f.platba.value === 'darek'; document.getElementById('pkZapl').hidden = d; document.getElementById('pkDarek').hidden = !d; };
      f.platba.addEventListener('change', dar); dar();
      // jak se předá
      const $ = i => document.getElementById(i), popis = {
        tisk: 'Vytvoří se kód s QR, nic se neodešle. Po uložení se hned nabídne tisk a PDF.',
        email: 'Zaplacený poukaz odejde zákazníkovi jako PDF hned po uložení.',
        predtisteny: 'Papírový poukaz ze zásoby na prodejně, z kartotéky se netiskne.' };
      const pred = () => { const v = f.predani.value; $('pkPred').textContent = popis[v]; $('pkKod').hidden = v !== 'predtisteny'; $('pkVzhled').hidden = v === 'predtisteny'; f.objednal_email.required = v === 'email'; };
      f.querySelectorAll('[name=predani]').forEach(x => x.addEventListener('change', pred)); pred();
      // zákazník: našeptávač z kartotéky + založení nového
      const cis = t => t.replace(/\D/g, '').replace(/^(00)?420(?=\d{9}$)/, ''), hl = $('pkHl'), nab = $('pkNab'), zi = $('pkZakInfo');
      const najdi = async t => { try { return (await (await fetch('/?r=hledej_zak&q=' + encodeURIComponent(t))).json()).filter(x => x.typ === 'zak'); } catch (e) { return []; } };
      let poradi = 0, casovac, telCas;
      const tlac = (txt, pod, fn) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn'; b.style.cssText = 'display:block;width:100%;text-align:left;margin:6px 0;min-height:48px';
        b.textContent = txt; if (pod) { const m = document.createElement('span'); m.className = 'muted small'; m.textContent = ' ' + pod; b.append(m); } b.onclick = fn; nab.append(b); };
      const stav = z => { zi.textContent = ''; if (z) { const a = document.createElement('a'); a.href = z.url; a.target = '_blank'; a.textContent = z.nazev; zi.append('✅ Je v kartotéce: ', a); if (z.email && f.objednal_email.value.trim() && z.email.toLowerCase() !== f.objednal_email.value.trim().toLowerCase()) zi.append(' (na kartě má e-mail ' + z.email + ', změní se, až se ověří, že tenhle funguje)'); } };
      const over = async () => { const t = cis(f.objednal_tel.value), my = ++poradi;
        if (!t) { zi.textContent = f.objednal_jmeno.value.trim() || f.objednal_email.value.trim() ? 'ℹ️ Bez telefonu se karta v kartotéce nezaloží, jméno a e-mail zůstanou jen u poukazu.' : ''; return; }
        if (t.length < 9) { zi.textContent = ''; return; }
        const z = (await najdi(t)).find(x => cis(x.telefon) === t); if (my !== poradi) return;
        if (z) stav(z); else zi.textContent = '➕ Nový zákazník – po uložení se založí v kartotéce.'; };
      const vyber = z => { f.objednal_jmeno.value = (z.jmeno + ' ' + z.prijmeni).trim(); f.objednal_tel.value = z.telefon; f.objednal_email.value = z.email || ''; nab.textContent = ''; hl.value = ''; ++poradi; stav(z); if (!z.email && f.predani.value === 'email') f.objednal_email.focus(); };
      const novy = t => { nab.textContent = ''; hl.value = ''; f.objednal_jmeno.value = f.objednal_tel.value = f.objednal_email.value = '';
        if (t.includes('@')) f.objednal_email.value = t; else if (/^[+\d\s]+$/.test(t)) f.objednal_tel.value = t; else f.objednal_jmeno.value = t;
        (f.objednal_jmeno.value ? f.objednal_tel : f.objednal_jmeno).focus(); over(); };
      hl.addEventListener('input', () => { clearTimeout(casovac); const t = hl.value.trim(); if (t.length < 2) { nab.textContent = ''; return; }
        casovac = setTimeout(async () => { const d = await najdi(t); if (hl.value.trim() !== t) return; nab.textContent = '';
          d.forEach(z => tlac(z.nazev, [z.telefon, z.email].filter(Boolean).join(' · '), () => vyber(z)));
          tlac('➕ ' + (d.length ? 'Je to někdo jiný – založit nového' : 'V kartotéce není – založit nového') + ': ' + t, '', () => novy(t)); }, 250); });
      hl.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); nab.querySelector('button')?.click(); } });
      ['objednal_jmeno', 'objednal_tel', 'objednal_email'].forEach(n => f[n].addEventListener('input', () => { clearTimeout(telCas); telCas = setTimeout(over, 300); }));
      prepni();
    })();
    </script>
    <?php paticka();
}

function stranka_poukaz(array $u): void
{
    $id = (int)($_GET['id'] ?? 0);
    $p = q1('SELECT * FROM poukazy WHERE id=?', [$id]);
    if (!$p) { flash('Poukaz nenalezen.', 'err'); presmeruj('/?r=poukazy'); }
    if (is_file(__DIR__ . '/odstoupeni.php')) { require_once __DIR__ . '/odstoupeni.php'; ods_akce(); }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (function_exists('eet_post')) eet_post("/?r=poukaz&id=$id");
        $akce = $_POST['akce'] ?? '';
        if ($akce === 'stav' && isset(STAVY_POUKAZU[$_POST['stav'] ?? ''])) {
            // uplatněný celý: zbytek se odepíše (pohyb s datem a kdo), aby kartotéka věděla, kdy a kdo ho uplatnil
            if ($_POST['stav'] === 'uplatneno' && (int)$p['zustatek'] > 0) {
                q('INSERT INTO poukaz_pohyby(poukaz_id,castka,poznamka,kdo) VALUES(?,?,?,?)', [$id, -(int)$p['zustatek'], 'uplatněn celý' . (trim($_POST['pozn'] ?? '') !== '' ? ' – ' . trim($_POST['pozn']) : ''), kdo()]);
                q('UPDATE poukazy SET zustatek=0 WHERE id=?', [$id]);
                if (function_exists('eet_poukaz_cerpani') && !empty($_POST['eet'])) eet_poukaz_cerpani($p, (int)$p['zustatek']);
            }
            q('UPDATE poukazy SET stav=? WHERE id=?', [$_POST['stav'], $id]);
            if (in_array($_POST['stav'], ['zaplaceno', 'vydano'], true) && poukaz_razitko($id) && empty($p['razitko_zak_id'])) flash('Kupující dostal razítko na věrnostní kartičku za nákup poukazu.');
            zapis_log('poukaz_stav', "$p[kod] $_POST[stav]", eet_prijal());
            flash('Stav změněn.');
            if ($_POST['stav'] === 'uplatneno' && poukaz_email_uplatneno($p)) flash('Kupujícímu odešel děkovný e-mail o uplatnění na ' . $p['objednal_email'] . '.');
            // zrušení: zákazník dostane e-mail (u nezaplacené objednávky s výzvou, ať neplatí)
            if ($_POST['stav'] === 'zruseno' && $p['stav'] !== 'zruseno') {
                if (trim((string)$p['objednal_email']) === '') flash('Zákazník nemá uvedený e-mail – o zrušení mu dejte vědět telefonicky.', 'err');
                elseif (poukaz_email_zruseno($id, (string)$p['stav'])) flash('Zákazníkovi odešel e-mail o zrušení na ' . $p['objednal_email'] . '.');
                else flash('E-mail o zrušení se nepodařilo odeslat – dejte zákazníkovi vědět sami.', 'err');
            }
        } elseif ($akce === 'vydat_recepce') {
            // osobní vyzvednutí na recepci: zapsání čísla předtištěného poukazu = zaplaceno hotově + aktivní (vydáno)
            $cislo = trim($_POST['cislo_tisteny'] ?? '');
            if ($cislo === '') flash('Zadejte číslo předtištěného poukazu.', 'err');
            else {
                $plat = trim((string)$p['platba']) !== '' ? $p['platba'] : 'hotově';
                q("UPDATE poukazy SET cislo_tisteny=?, platba=?, stav='vydano' WHERE id=?", [$cislo, $plat, $id]);
                if (poukaz_razitko($id) && empty($p['razitko_zak_id'])) flash('Kupující dostal razítko na věrnostní kartičku za nákup poukazu.');
                zapis_log('poukaz_vydan_recepce', "$p[kod] č. $cislo" . ($p['stav'] === 'objednano' ? ' (zaplaceno hotově)' : ''), eet_prijal());
                flash("Vydáno na recepci pod číslem předtištěného poukazu $cislo – zaplaceno hotově, poukaz je aktivní.");
                if (function_exists('eet_poukaz_prodej') && $p['stav'] === 'objednano') eet_poukaz_prodej($id, 'hotove');
            }
        } elseif ($akce === 'uprava') {
            $platnost = preg_match('~^\d{4}-\d{2}-\d{2}$~', $_POST['platnost_do'] ?? '') ? $_POST['platnost_do'] : null;
            $zid = telefon_norm($_POST['zakaznik_tel'] ?? '') ? zakaznik_najdi_nebo_zaloz(telefon_norm($_POST['zakaznik_tel']), '', '') : null;
            q('UPDATE poukazy SET platnost_do=?, poznamka=?, zakaznik_id=COALESCE(?, zakaznik_id), pro_koho=?, od_koho=?, venovani=?, cislo_tisteny=? WHERE id=?',
                [$platnost, trim($_POST['poznamka'] ?? ''), $zid, trim($_POST['pro_koho'] ?? ''), trim($_POST['od_koho'] ?? ''), mb_substr(trim($_POST['venovani'] ?? ''), 0, 200), trim($_POST['cislo_tisteny'] ?? ''), $id]);
            if (isset($_POST['motiv']) && poukaz_motiv_dostupny((string)$_POST['motiv'])) q('UPDATE poukazy SET motiv=? WHERE id=?', [$_POST['motiv'], $id]);
            $nove = q1('SELECT * FROM poukazy WHERE id=?', [$id]); $zm = [];
            foreach (['platnost_do' => 'platnost', 'zakaznik_id' => 'držitel', 'pro_koho' => 'pro koho', 'od_koho' => 'od koho', 'venovani' => 'přání', 'cislo_tisteny' => 'číslo tištěného', 'motiv' => 'vzhled', 'poznamka' => 'poznámka'] as $k => $n)
                if ((string)$nove[$k] !== (string)$p[$k]) $zm[] = $k === 'platnost_do' ? 'platnost ' . ($p[$k] ? date('j. n. Y', strtotime($p[$k])) : '—') . ' → ' . ($nove[$k] ? date('j. n. Y', strtotime($nove[$k])) : '—') : $n;
            if ($zm) zapis_log('poukaz_upraven', $p['kod'] . ' ' . implode(', ', $zm));
            flash('Uloženo.');
        } elseif (nedor_poukaz_akce($akce, $p)) {
            // ⚠️ nedoručený e-mail: opraveno a posláno znovu, nebo vyřešeno jinak (app/nedorucene.php)
        } elseif ($akce === 'email') {
            $komu = trim($_POST['email'] ?? '');
            if (!poukaz_lze_poslat($p)) flash('Poukaz se dá poslat až po zaplacení (stav Zaplaceno nebo Vydáno).', 'err');
            elseif (!filter_var($komu, FILTER_VALIDATE_EMAIL)) flash('Zadejte platnou e-mailovou adresu.', 'err');
            else { [$zprava, $typ] = poukaz_posli_emailem($p, $komu); flash($zprava, $typ); }
        } elseif ($akce === 'cerpani') {
            $c = (int)($_POST['castka'] ?? 0);
            if ($c > 0 && $c <= $p['zustatek']) {
                q('INSERT INTO poukaz_pohyby(poukaz_id,castka,poznamka,kdo) VALUES(?,?,?,?)', [$id, -$c, trim($_POST['pozn'] ?? ''), kdo()]);
                $nz = $p['zustatek'] - $c;
                q('UPDATE poukazy SET zustatek=?, stav=? WHERE id=?', [$nz, $nz > 0 ? 'vydano' : 'uplatneno', $id]);
                flash('Čerpání zapsáno.');
                if (function_exists('eet_poukaz_cerpani') && !empty($_POST['eet'])) eet_poukaz_cerpani($p, $c);
                if ($nz === 0 && poukaz_email_uplatneno($p)) flash('Poukaz je vyčerpaný – kupujícímu odešel děkovný e-mail na ' . $p['objednal_email'] . '.');
            } else flash('Neplatná částka.', 'err');
        }
        presmeruj("/?r=poukaz&id=$id");
    }
    $zak = $p['zakaznik_id'] ? q1('SELECT * FROM zakaznici WHERE id=?', [$p['zakaznik_id']]) : null;

    // zaškrtávátko u uplatnění bez rezervace (jen když běží EET a poukaz je na částku); odškrtnout při úklidu starých poukazů
    $eetVolba = function_exists('eet_zapnuto') && eet_zapnuto() && !eet_poukaz_na_sluzbu($p) ? '<label class="check small"><input type="checkbox" name="eet" value="1" checked> zákazník ho teď uplatnil v salonu (EET)</label>' : '';
    $hist = poukaz_historie($p); $vydal = poukaz_vydal($hist);
    hlavicka('Poukaz ' . $p['kod'], 'poukazy'); ?>
    <?= function_exists('ods_zpet_html') ? ods_zpet_html() : '' ?>
    <?= function_exists('ods_html') ? ods_html((int)$p['id']) : '' ?>
    <?php if (isset($_GET['hotovo']) && $p['stav'] === 'vydano'): ?><section class="card" style="background:#e7f3ec"><h2>✅ Poukaz je hotový, stačí ho vytisknout</h2>
      <p><a class="btn primary" style="min-height:52px;font-size:1.1rem;display:inline-flex;align-items:center" href="/?r=poukaz_tisk&amp;id=<?= $id ?>" target="_blank">🖨 Vytisknout</a> <a class="btn" style="min-height:52px;display:inline-flex;align-items:center" href="/?r=poukaz_pdf&amp;id=<?= $id ?>&amp;stahnout=1">⬇ Stáhnout PDF</a></p>
      <p class="muted small" style="margin-bottom:0">Zákazníkovi se nic neposlalo.<?= trim((string)$p['objednal_email']) !== '' ? ' Kdybyste to chtěli, můžete ho poslat na ' . h($p['objednal_email']) . ' níže na stránce.' : '' ?></p></section><?php endif ?>
    <h1>Poukaz <?= h($p['kod']) ?><?php if (($p['zdroj'] ?? '') === 'web'): ?> <span class="muted small">objednávka č. <?= h(poukaz_cislo_obj($p)) ?><?= trim((string)($p['kampan'] ?? '')) !== '' ? ' · přišel z: ' . h($p['kampan']) : '' ?></span><?php endif ?> <span class="stav p-<?= h($p['stav']) ?>"><?= h(STAVY_POUKAZU[$p['stav']]) ?></span></h1>
    <?php $plS = poukaz_platba_stav($p); if ($plS) echo '<p style="margin:-6px 0 14px;font-weight:600;color:' . $plS[1] . '">' . h($plS[0]) . '</p>'; ?>
    <?= nedor_poukaz_html($p) ?>
    <?= function_exists('storno_html') ? storno_html($p) : '' ?>
    <?php if (!nedor_poukaz($id) && $p['stav'] === 'objednano' && ($dz = nedor_dalsi_html($p) ?: dotaz_html($p)) !== ''): ?><section class="card"><?= $dz ?></section><?php endif ?>
    <div class="cols">
      <div>
        <section class="card">
          <?= poukaz_nahled($p) ?>
          <p>
            <a class="btn primary" href="/?r=poukaz_tisk&id=<?= $p['id'] ?>" target="_blank">🖨 Tisk poukazu</a>
            <a class="btn" href="/?r=poukaz_pdf&id=<?= $p['id'] ?>&stahnout=1">⬇ Stáhnout PDF</a>
            <?php if (je_admin()): ?><a class="btn" href="/?r=poukaz_pdf&id=<?= $p['id'] ?>&stahnout=1&tisk=1" title="Čistý formát 210 × 100 mm, spadávka 3 mm, ořezové značky">🏭 PDF pro tiskárnu</a><?php endif ?>
          </p>
          <?php if (je_admin()): ?><p class="muted small">„PDF pro tiskárnu“ (jen správce) má spadávku 3 mm a ořezové značky – pro tiskárnu nebo copycentrum. Zákazník dostává e-mailem jen běžné PDF.</p><?php endif ?>
          <p class="muted small">Na originální návrh se vyplní Jméno (Pro koho), Procedura (služba, jinak hodnota) a Platnost, dole kód s QR. Co chybí, zůstane prázdné k dopsání tužkou. Údaje „Od koho“ a věnování se na poukaz netisknou, zůstávají jen v kartotéce.</p>
        </section>
        <form method="post" class="card">
          <?= csrf_pole() ?><input type="hidden" name="akce" value="email">
          <h2>Poslat zákazníkovi e-mailem</h2>
          <label>E-mail<input type="email" name="email" value="<?= h($p['objednal_email']) ?>" required placeholder="zakaznik@example.cz"></label>
          <button class="btn primary"<?= poukaz_lze_poslat($p) ? '' : ' disabled' ?>>✉ Poslat poukaz jako PDF</button>
          <?php if (!poukaz_lze_poslat($p)): ?><p class="muted small">Poslat jde až po zaplacení: nastavte stav Zaplaceno nebo Vydáno.</p><?php endif ?>
        </form>
        <section class="card">
          <dl>
            <dt>Hodnota</dt><dd><?= kc($p['hodnota']) ?><?= $p['sluzba_text'] ? ' · ' . h($p['sluzba_text']) : '' ?></dd>
            <dt>Zůstatek</dt><dd><b><?= kc($p['zustatek']) ?></b></dd>
            <dt>Pro / od</dt><dd><?= h($p['pro_koho'] ?: '—') ?> / <?= h($p['od_koho'] ?: '—') ?></dd>
            <?php if ($p['venovani']): ?><dt>Přání (netiskne se)</dt><dd>„<?= h($p['venovani']) ?>“</dd><?php endif ?>
            <dt>Objednal</dt><dd><?= poukaz_objednatel_html($p) ?> · <a href="tel:<?= h($p['objednal_tel']) ?>"><?= h(telefon_cz($p['objednal_tel'])) ?></a><?= $p['objednal_email'] ? ' · ' . h($p['objednal_email']) : '' ?></dd>
            <dt>Převzetí / platba</dt><dd><?= h($p['prevzeti'] ?: '—') ?> / <?= $p['platba'] === 'darek' ? '🎁 <b>Dárek od salonu</b>' : h($p['platba'] ?: '—') ?></dd>
            <?php if (trim((string)($p['cislo_tisteny'] ?? '')) !== ''): ?><dt>Číslo předtištěného poukazu</dt><dd><b><?= h($p['cislo_tisteny']) ?></b></dd><?php endif ?>
            <dt>Razítko za nákup</dt><dd><?php if ($p['razitko_zak_id'] ?? null): $rz = q1('SELECT id, jmeno, prijmeni FROM zakaznici WHERE id=?', [$p['razitko_zak_id']]); ?>✓ <a href="/?r=zakaznik&amp;id=<?= (int)$p['razitko_zak_id'] ?>"><?= h(trim(($rz['jmeno'] ?? '') . ' ' . ($rz['prijmeni'] ?? ''))) ?></a> <span class="muted small">(kupující)</span><?php else: ?><span class="muted small"><?= in_array($p['stav'], ['objednano'], true) ? 'dostane kupující po zaplacení' : 'bez razítka (kupující nemá telefon)' ?></span><?php endif ?></dd>
            <dt>VS pro platbu převodem</dt><dd><b><?= h($p['vs'] ?: '—') ?></b> <span class="muted small">(částka <?= kc($p['hodnota']) ?>)</span>
              <?php foreach (q("SELECT id, prijato, castka_hal FROM platby WHERE poukaz_id=? AND stav='sparovano'", [$p['id']])->fetchAll() as $pl): ?>
                <br>💳 <a href="/?r=nastaveni&amp;sekce=platby&amp;f=sparovano">platba <?= h(number_format($pl['castka_hal'] / 100, 0, ',', ' ')) ?> Kč z <?= h(date('j. n. Y', strtotime($pl['prijato']))) ?></a>
              <?php endforeach ?></dd>
            <?php if ($vydal): ?><dt>Vydal(a)</dt><dd><b><?= h($vydal[0]) ?></b> <span class="muted small"><?= h(datum_cz($vydal[1])) ?> · <a href="#historie">celá historie</a></span></dd><?php endif ?>
            <dt>Vytvořeno</dt><dd><?= h(datum_cz($p['vytvoreno'])) ?> (<?= h($p['zdroj']) ?>)</dd>
            <?php if ($zak): ?><dt>Držitel</dt><dd><a href="/?r=zakaznik&id=<?= $zak['id'] ?>"><?= h(jmeno_z($zak)) ?></a></dd><?php endif ?>
          </dl>
        </section>
        <form method="post" class="card">
          <?= csrf_pole() ?><input type="hidden" name="akce" value="uprava">
          <h2>Upravit</h2>
          <div class="grid3">
            <label>Platnost do<input type="date" name="platnost_do" value="<?= h($p['platnost_do'] ?? '') ?>"></label>
            <label>Držitel – komu poukaz patří (telefon)<input name="zakaznik_tel" value="<?= h($zak ? telefon_cz($zak['telefon']) : '') ?>"></label>
            <?php $mvy = poukaz_motiv($p); ?><label>Vzhled poukazu<select name="motiv">
              <?php foreach (POUKAZ_MOTIVY as $sk => $sknaz): ?><optgroup label="<?= $sk === 'vanocni' ? '🎄 Vánoční' : '🎁 Dárkové' ?>">
                <?php foreach (poukaz_vzhledy_skupiny($sk) as $k => $nazev): ?><option value="<?= h($k) ?>"<?= $k === $mvy ? ' selected' : '' ?>><?= h($nazev) ?></option><?php endforeach ?>
              </optgroup><?php endforeach ?>
            </select></label>
          </div>
          <div class="grid3">
            <label>Věnováno (pro koho)<input name="pro_koho" value="<?= h($p['pro_koho']) ?>"></label>
            <label>Od koho<input name="od_koho" value="<?= h($p['od_koho']) ?>"></label>
          </div>
          <label>Přání od objednatele <span class="muted small">(jen pro recepci, na poukaz se netiskne)</span><textarea name="venovani" rows="2" maxlength="200"><?= h($p['venovani']) ?></textarea></label>
          <div class="grid3">
            <label>Číslo předtištěného poukazu<input name="cislo_tisteny" value="<?= h($p['cislo_tisteny'] ?? '') ?>" placeholder="fyzický poukaz z recepce"></label>
          </div>
          <label>Poznámka (interní)<textarea name="poznamka" rows="2"><?= h($p['poznamka']) ?></textarea></label>
          <button class="btn">Uložit</button>
        </form>
        <?= poukaz_historie_karta($hist) ?>
      </div>
      <div>
        <section class="card side">
          <?php if ($plS): ?><p style="margin:0 0 12px;padding:10px 12px;border-radius:8px;font-weight:600;color:<?= $plS[1] ?>;background:<?= $plS[2] ?>"><?= h($plS[0]) ?></p><?php endif ?>
          <?php if (in_array($p['stav'], ['objednano', 'zaplaceno'], true)): ?>
          <form method="post" class="vydat-recepce">
            <?= csrf_pole() ?><input type="hidden" name="akce" value="vydat_recepce">
            <h3>🏠 Vydat na recepci</h3>
            <p class="muted small">Zákazník si poukaz vyzvedl osobně a platí hotově. Zapište číslo předtištěného poukazu, který jste mu dali – tím se označí jako zaplacený hotově a aktivní.</p>
            <label>Číslo předtištěného poukazu<input name="cislo_tisteny" value="<?= h($p['cislo_tisteny'] ?? '') ?>" required placeholder="např. 0247"></label>
            <button class="btn primary" style="width:100%">✓ Vydat – zaplaceno hotově</button>
          </form>
          <hr>
          <?php endif ?>
          <?php $aktivni = in_array($p['stav'], ['zaplaceno', 'vydano'], true); $kasiruj = $p['zustatek'] > 0;
          $stavBtn = function (string $s, string $txt) use ($p) { ?>
            <button name="stav" value="<?= $s ?>" class="btn<?= $s === 'zruseno' ? ' danger' : '' ?>"<?php if ($s === 'zruseno'): ?> data-confirm="Zrušit poukaz <?= h($p['kod']) ?>? Přestane platit.<?= trim((string)$p['objednal_email']) !== '' ? ' Zákazníkovi odejde e-mail o zrušení na ' . h($p['objednal_email']) . '.' : '' ?>"<?php endif ?>><?= h($txt) ?></button>
          <?php }; ?>
          <?php if ($aktivni): ?>
          <h3 style="margin-top:0">Až zákazník přijde na masáž</h3>
          <p class="small" style="margin-top:0"><b>Má rezervaci?</b> Tady nic nemačkejte. Otevřete jeho rezervaci v kalendáři a dejte tam <b>Uplatnit poukaz</b>. Odečte se sám.</p>
          <details class="pk-bez"><summary style="cursor:pointer;min-height:44px;display:flex;align-items:center"><b>▸ Přišel bez rezervace</b></summary>
            <form method="post" class="pk-uplatnit">
              <?= csrf_pole() ?><input type="hidden" name="akce" value="stav"><input type="hidden" name="stav" value="uplatneno">
              <p class="muted small" style="margin:4px 0">Využil celý poukaz (zbývá <?= h(kc($p['zustatek'])) ?>):</p>
              <input name="pozn" placeholder="poznámka (např. masáž 15. 11., Masérka 2)">
              <?= $eetVolba ?>
              <button class="btn primary" data-confirm="Označit poukaz <?= h($p['kod']) ?> jako využitý? Zůstatek <?= h(kc($p['zustatek'])) ?> se odepíše a poukaz už nepůjde použít.">✓ Využil celý poukaz</button>
            </form>
            <?php if ($kasiruj): ?>
            <form method="post" style="margin-top:14px">
              <?= csrf_pole() ?><input type="hidden" name="akce" value="cerpani">
              <p class="muted small" style="margin:4px 0">Využil jen část, zbytek zůstane na příště:</p>
              <input type="number" name="castka" placeholder="kolik Kč odečíst" min="1" max="<?= (int)$p['zustatek'] ?>" required><input name="pozn" placeholder="poznámka">
              <?= $eetVolba ?>
              <button class="btn">Odečíst část</button>
            </form>
            <?php endif ?>
          </details>
          <hr>
          <?php endif ?>
          <form method="post" class="stav-btns">
            <?= csrf_pole() ?><input type="hidden" name="akce" value="stav">
            <?php if ($p['stav'] === 'objednano') $stavBtn('zaplaceno', '✓ Platba dorazila');
            if ($p['stav'] === 'zaplaceno') $stavBtn('vydano', '✓ Předáno zákazníkovi');
            if ($p['stav'] !== 'zruseno') $stavBtn('zruseno', 'Zrušit poukaz'); ?>
          </form>
          <?php if (in_array($p['stav'], ['uplatneno', 'zruseno'], true)): ?>
          <details><summary class="muted small" style="cursor:pointer;min-height:44px;display:flex;align-items:center">▸ Byl to omyl – opravit stav</summary>
            <form method="post" class="stav-btns"><?= csrf_pole() ?><input type="hidden" name="akce" value="stav">
              <?php foreach (['zaplaceno', 'vydano', 'uplatneno'] as $s) if ($s !== $p['stav']) $stavBtn($s, STAVY_POUKAZU[$s]); ?></form></details>
          <?php endif ?>
        </section>
        <?= function_exists('eet_poukaz_karta') ? eet_poukaz_karta($p) : '' ?>
      </div>
    </div>
    <?php paticka();
}

/** Je poukaz zaplacený? [text, barva, podklad] pro lidi, nebo null (zrušený a propadlý bez dohledané platby). */
function poukaz_platba_stav(array $p): ?array
{
    $zel = ['#1f6b45', '#e7f3ec'];
    if (($p['platba'] ?? '') === 'darek') return ['🎁 Dárek od salonu – neplatí se', ...$zel];
    if ($p['stav'] === 'objednano') return ['⏳ Nezaplaceno – čeká na platbu', '#9a5b00', '#fff3dc'];
    $pl = q1("SELECT prijato FROM platby WHERE poukaz_id=? AND stav='sparovano' ORDER BY id DESC LIMIT 1", [$p['id']]);
    if ($pl) return ['✅ Zaplaceno převodem, přišlo ' . date('j. n. Y', strtotime($pl['prijato'])), ...$zel];
    if (!in_array($p['stav'], ['zaplaceno', 'vydano', 'uplatneno'], true)) return null;
    $hot = q1("SELECT 1 AS x FROM log WHERE akce IN ('poukaz_vydan_recepce','poukaz_vydan_prodejna') AND substr(detail,1,?)=? AND detail LIKE '%(zaplaceno hotově)%' LIMIT 1", [mb_strlen($p['kod']) + 1, $p['kod'] . ' ']);
    $z = mb_strtolower(trim((string)$p['platba']));
    if ($hot || str_starts_with($z, 'hotov')) return ['✅ Zaplaceno hotově', ...$zel];
    if (str_contains((string)$p['poznamka'], 'ověřeno na výpisu z banky')) return ['✅ Zaplaceno převodem, ověřeno na výpisu z banky', ...$zel];
    if (str_contains($z, 'prevod') || str_contains($z, 'převod')) return ['✅ Zaplaceno převodem – označeno ručně, platba z účtu není spárovaná', ...$zel];
    return ['✅ Zaplaceno' . ($z === 'karta' ? ' kartou' : ''), ...$zel];
}

/** Kdy byl poukaz zaplacený ('YYYY-MM-DD…'), nebo null, když to kartotéka nemá zapsané. */
function poukaz_zaplaceno_kdy(array $p): ?string
{
    if (($p['platba'] ?? '') === 'darek' || $p['stav'] === 'objednano') return null;
    $k = (string)$p['kod']; $n = mb_strlen($k) + 1;
    if ($d = qv("SELECT MIN(prijato) FROM platby WHERE poukaz_id=? AND stav='sparovano'", [$p['id']])) return $d;
    // označené podle výpisu z banky: datum platby je v poznámce
    if (preg_match('~Zaplaceno převodem (\d{1,2})\. ?(\d{1,2})\. ?(\d{4})~u', (string)$p['poznamka'], $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    // ručně označené: první zápis, kterým se poukaz stal zaplaceným nebo vydaným
    return qv("SELECT MIN(cas) FROM log WHERE substr(detail,1,?)=? AND ((akce IN ('poukaz_novy','poukaz_stav') AND substr(detail,?) IN ('zaplaceno','vydano')) OR akce IN ('poukaz_vydan_recepce','poukaz_vydan_prodejna'))",
        [$n, $k . ' ', $n + 1]) ?: null;
}

/** Všechny poukazy zákazníka: koupené (i když nejsou napojené, podle telefonu/e-mailu) a uplatněné na jeho rezervacích. */
function zakaznik_poukazy_vse(array $z): array
{
    $id = (int)$z['id']; $o = [];
    foreach (q('SELECT * FROM poukazy WHERE zakaznik_id=? OR razitko_zak_id=? OR id IN (SELECT pp.poukaz_id FROM poukaz_pohyby pp JOIN rezervace r ON r.id=pp.rezervace_id WHERE r.zakaznik_id=?)', [$id, $id, $id])->fetchAll() as $p) $o[$p['id']] = $p;
    $tel = substr(preg_replace('~\D~', '', (string)$z['telefon']), -9); $mail = trim((string)$z['email']);
    foreach (q("SELECT * FROM poukazy WHERE (?<>'' AND REPLACE(objednal_tel,' ','') LIKE '%'||?) OR (?<>'' AND LOWER(objednal_email)=LOWER(?))", [$tel, $tel, $mail, $mail])->fetchAll() as $p)
        if (!isset($o[$p['id']]) && poukaz_objednatel_id($p) === $id) $o[$p['id']] = $p;
    foreach ($o as &$p) $p['koupil'] = ($k = poukaz_objednatel_id($p)) === $id || (!$k && (int)$p['zakaznik_id'] === $id && trim($p['objednal_jmeno'] . $p['objednal_tel'] . $p['objednal_email']) === '');
    unset($p);
    usort($o, fn($a, $b) => [$b['vytvoreno'], $b['id']] <=> [$a['vytvoreno'], $a['id']]);
    return $o;
}

/** Platí poukaz? [klíč, text, CSS třída] */
function poukaz_platnost_stav(array $p): array
{
    $do = $p['platnost_do'] ? date('j. n. Y', strtotime($p['platnost_do'])) : '';
    if ($p['stav'] === 'zruseno') return ['ne', 'Zrušený', 'zruseno'];
    if ($p['stav'] === 'uplatneno') return ['ne', 'Využitý', 'uplatneno'];
    if ($p['stav'] === 'objednano') return ['ceka', 'Neaktivní, čeká na platbu', 'objednano'];
    if ($p['stav'] === 'propadle' || ($p['platnost_do'] && $p['platnost_do'] < date('Y-m-d'))) return ['ne', 'Propadlý' . ($do ? ' ' . $do : ''), 'propadle'];
    if ((int)$p['zustatek'] < 1) return ['ne', 'Nic nezbývá', 'uplatneno'];
    return ['ok', 'Aktivní' . ($do ? ' do ' . $do : ''), 'vydano'];
}

/** Přehled poukazů na kartě zákazníka. */
function zakaznik_poukazy_karta(array $poukazy): string
{
    $o = '<section class="card" id="poukazy" style="scroll-margin-top:110px"><h2>🎁 Poukazy <span class="muted">(' . count($poukazy) . ')</span></h2>';
    if (!$poukazy) return $o . '<p class="muted small" style="margin:0">Zákazník zatím žádný poukaz nemá.</p></section>';
    foreach ($poukazy as $p) {
        [, $txt, $css] = poukaz_platnost_stav($p);
        $kdy = poukaz_zaplaceno_kdy($p); $pl = poukaz_platba_stav($p);
        if (!$pl) $platba = $kdy ? 'Zaplaceno ' . date('j. n. Y', strtotime($kdy)) : 'Platba není zapsaná';
        elseif (($p['platba'] ?? '') === 'darek' || $p['stav'] === 'objednano') $platba = $pl[0];
        else $platba = $kdy ? '✅ Zaplaceno ' . date('j. n. Y', strtotime($kdy)) . (preg_match('~hotově|převodem|kartou~u', $pl[0], $m) ? ' · ' . $m[0] : '') . (str_contains($pl[0], 'ručně') ? ' (označeno ručně)' : '')
            : $pl[0] . ' · datum platby není zapsané';
        $co = trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] : 'Na částku ' . kc((int)$p['hodnota']);
        $dal = [];
        if (!in_array($p['stav'], ['zruseno', 'uplatneno'], true) && (int)$p['zustatek'] !== (int)$p['hodnota']) $dal[] = 'zbývá ' . kc((int)$p['zustatek']) . ' z ' . kc((int)$p['hodnota']);
        if (trim((string)($p['cislo_tisteny'] ?? '')) !== '') $dal[] = 'tištěný č. ' . $p['cislo_tisteny'];
        if (trim((string)$p['pro_koho']) !== '') $dal[] = 'pro: ' . $p['pro_koho'];
        if (!$p['koupil']) $dal[] = 'koupil někdo jiný' . (trim((string)$p['objednal_jmeno']) !== '' ? ' (' . $p['objednal_jmeno'] . ')' : '');
        if ($p['stav'] === 'uplatneno' && ($u = qv('SELECT MAX(cas) FROM poukaz_pohyby WHERE poukaz_id=?', [$p['id']]))) $dal[] = 'využitý ' . date('j. n. Y', strtotime($u));
        $o .= '<a href="/?r=poukaz&amp;id=' . (int)$p['id'] . '" style="display:block;border-top:1px solid var(--bd);padding:12px 0;color:inherit;text-decoration:none">'
            . '<span style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;justify-content:space-between"><b>' . h($p['kod']) . '</b><span class="stav p-' . $css . '">' . h($txt) . '</span></span>'
            . (trim((string)($p['vs'] ?? '')) !== '' ? '<span style="display:block;margin-top:4px">VS <b>' . h($p['vs']) . '</b>' . ((int)$p['hodnota'] > 0 ? ' · ' . h(kc((int)$p['hodnota'])) : '') . '</span>' : '')
            . '<span style="display:block;margin-top:4px">' . h($co) . '</span>'
            . '<span style="display:block;margin-top:4px;font-weight:600' . ($pl ? ';color:' . $pl[1] : '') . '">' . h($platba) . '</span>'
            . (nedor_poukaz((int)$p['id']) ? '<span style="display:block;margin-top:4px;font-weight:600;color:var(--err)">⚠️ E-mail nedoručen</span>' : '')
            . '<span class="muted small" style="display:block;margin-top:2px">' . (($p['zdroj'] ?? '') === 'web' ? 'Objednáno ' : 'Vystaveno ') . date('j. n. Y', strtotime($p['vytvoreno'])) . ($dal ? ' · ' . h(implode(' · ', $dal)) : '') . '</span></a>';
    }
    return $o . '</section>';
}

/** Řádek pod jménem: kolik má poukazů a kolik jich platí (odkaz na přehled). */
function zakaznik_poukazy_souhrn(array $poukazy): string
{
    if (!$poukazy) return '';
    $s = array_count_values(array_map(fn($p) => poukaz_platnost_stav($p)[0], $poukazy)); $t = [];
    if ($n = $s['ok'] ?? 0) $t[] = "aktivní: $n"; if ($n = $s['ceka'] ?? 0) $t[] = "čeká na platbu: $n"; if ($n = $s['ne'] ?? 0) $t[] = "už neplatí: $n";
    return '<p style="margin:-4px 0 14px"><a href="#poukazy" style="display:inline-block;padding:10px 0">🎁 Poukazy – ' . implode(', ', $t) . '</a></p>';
}

/** Uplatnění poukazu na rezervaci. Vrací text chyby nebo null. */
function uplatni_poukaz(array $r, string $kod, int $castka): ?string
{
    $p = poukaz_podle_kodu($kod);
    $kod = $p['kod'] ?? poukaz_kod_norm($kod);
    if (!$p) return "Poukaz $kod v kartotéce není (vytištěný poukaz je potřeba nejdřív zapsat: Poukazy → Vystavit poukaz).";
    if (!in_array($p['stav'], ['zaplaceno', 'vydano'])) return 'Poukaz není platný (' . STAVY_POUKAZU[$p['stav']] . ').';
    if ($p['platnost_do'] && $p['platnost_do'] < date('Y-m-d')) return 'Poukaz propadl ' . date('j. n. Y', strtotime($p['platnost_do'])) . '.';
    if ($castka < 1) $castka = (int)$r['cena'];
    $castka = min($castka, (int)$p['zustatek']);
    if ($castka < 1) return 'Na poukazu nic nezbývá.';
    q('INSERT INTO poukaz_pohyby(poukaz_id,castka,rezervace_id,poznamka,kdo) VALUES(?,?,?,?,?)', [$p['id'], -$castka, $r['id'], 'rezervace #' . $r['id'], kdo()]);
    $nz = $p['zustatek'] - $castka;
    q('UPDATE poukazy SET zustatek=?, stav=?, zakaznik_id=COALESCE(zakaznik_id, ?) WHERE id=?', [$nz, $nz > 0 ? 'vydano' : 'uplatneno', $r['zakaznik_id'], $p['id']]);
    q("UPDATE rezervace SET poukaz_id=?, platba='poukaz', zmeneno=?, zmenil=? WHERE id=?", [$p['id'], nyni(), kdo(), $r['id']]);
    zapis_log('poukaz_uplatneni', "$kod −$castka na #$r[id]");
    if ($nz === 0) poukaz_email_uplatneno($p);
    if (function_exists('eet_poukaz_cerpani')) eet_poukaz_cerpani($p, $castka, (int)$r['id']);
    return null;
}

/** Poukaz se zákazníkovi posílá až po zaplacení (dřív by šel uplatnit bez platby). */
function poukaz_lze_poslat(array $p): bool { return in_array($p['stav'], ['zaplaceno', 'vydano'], true); }

/** Pošle poukaz jako PDF v příloze. Vrací [text hlášky, 'ok'|'err'] podle toho, co se opravdu stalo. */
function poukaz_posli_emailem(array $p, string $komu): array
{
    try { $t = poukaz_texty($p); } catch (Throwable $e) { return ['Poukaz se nepodařilo připravit: ' . $e->getMessage(), 'err']; }
    $radky = ["Dobrý den,", '', 'v příloze posíláme dárkový poukaz Thajské masáže Most.', '', 'Kód poukazu: ' . $p['kod']];
    if (!empty($t['jmeno'])) $radky[] = 'Pro: ' . $t['jmeno']['text'];
    if (!empty($t['procedura'])) $radky[] = 'Poukaz: ' . $t['procedura']['text'];
    if (!empty($t['platnost'])) $radky[] = 'Platnost: ' . $t['platnost']['text'];
    array_push($radky, '',
        'Poukaz si můžete vytisknout. Má rozměr 210 × 100 mm, na papíru A4 zabere horní třetinu a stačí ho vystřihnout.',
        'Termín masáže si můžete domluvit telefonicky na 778 429 329, e-mailem na salon@thaimost.cz nebo na www.thaimost.cz.',
        'STORNO: objednanou masáž lze zrušit nejpozději 24 hodin předem, jinak propadá bez náhrady.',
        '', 'Děkujeme a těšíme se na vás.', 'Thajské masáže Most', 'SNP 2654/26, 434 01 Most', '+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz', '', 'Uložte si nás do telefonu, ať při hovoru vidíte, kdo volá: https://www.thaimost.cz/thai-most.vcf');
    try { $pdf = poukaz_pdf($p); } catch (Throwable $e) { return ['PDF poukazu se nepodařilo vytvořit: ' . $e->getMessage(), 'err']; }
    $id = posli_email($komu, 'Thai Most – dárkový poukaz ' . $p['kod'], implode("\n", $radky) . "\n",
        ['nazev' => poukaz_soubor($p), 'mime' => 'application/pdf', 'obsah' => $pdf]);
    if ($id === 0) return ['Neplatná e-mailová adresa.', 'err'];
    zapis_log('poukaz_email', $p['kod'] . ' → ' . $komu);
    $r = q1('SELECT stav, chyba FROM emaily WHERE id=?', [$id]);
    if (($r['stav'] ?? '') === 'odeslano') return ["Poukaz $p[kod] odeslán na $komu.", 'ok'];
    if (($r['stav'] ?? '') === 'chyba') return ['Odeslání se nepovedlo: ' . ($r['chyba'] ?: 'neznámá chyba') . ' E-mail zůstává ve frontě.', 'err'];
    return ['E-mail je připravený ve frontě, ale neodešel: v config.php zatím není nastavený SMTP.', 'err'];
}
