<?php
// Jednoduchý „Prodejna" režim pro recepci během přechodu na online objednávky – běží jako „čtečka"
// na služebním telefonu/tabletu na recepci: BEZ přihlášení a BEZ navigace kartotéky, chráněno jen PINem
// (nastaví admin ve Správě → Aplikace).
//  1) naskenovat QR poukazu a označit ho jako uplatněný,
//  2) objednávky (žádosti) z webu – tlačítko „Vyřešeno" (ručně vyřízeno, NEplánuje do kalendáře – online plánování
//     bude až ve fázi 2 od nového roku); vyřízené zůstanou vidět označené jako „vyřízeno" (lze vrátit),
//  3) poukazy objednané z webu k vyzvednutí – zapsat fyzické číslo předtištěného poukazu.

// Odemykací helpery (PRODEJNA_COOKIE, prodejna_token/odemceno/cookie) jsou v lib.php (sdílí je i API pro push).

/** Samostatná hlavička čtečky – BEZ navigace kartotéky (jen styl a flash). */
function prodejna_hlava(): void
{
    ?><!doctype html>
<html lang="cs"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title>Prodejna · Thai Most</title>
<link rel="stylesheet" href="/style.css?v=24">
<link rel="manifest" href="/prodejna-manifest.json">
<meta name="theme-color" content="#6b4a2b">
<style>body.prodejna-app{background:var(--bg,#f6f1ea)}body.prodejna-app > main{max-width:680px;margin:0 auto;padding:12px 14px 40px}</style>
</head><body class="prodejna-app">
<main>
<?php foreach (flash() as [$typ, $msg]): ?><div class="flash <?= h($typ) ?>"><?= h($msg) ?></div><?php endforeach ?>
<?php
}

function prodejna_pata(): void
{
    ?>
</main>
<script>if('serviceWorker' in navigator)navigator.serviceWorker.register('/sw-asistent.js').catch(function(){});</script>
</body></html><?php
}

function stranka_prodejna(): void
{
    session_start_safe();
    $pin = (string)nastaveni('prodejna_pin', '');
    $odemceno = prodejna_odemceno($pin);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        over_csrf();
        $akce = $_POST['akce'] ?? '';
        if ($akce === 'pin') {
            if ($pin === '') { flash('Prodejna zatím není zapnutá – admin musí nastavit PIN ve Správě → Aplikace.', 'chyba'); presmeruj('/?r=prodejna'); }
            if (!limit_ip('prodejna_pin', 15)) { http_response_code(429); exit('Příliš mnoho pokusů, zkuste to prosím za chvíli.'); }
            if (hash_equals($pin, trim((string)($_POST['pin'] ?? '')))) {
                $_SESSION['prodejna'] = 1;
                prodejna_cookie(prodejna_token($pin), time() + 400 * 86400);   // trvalé odemčení na tomto zařízení
                presmeruj('/?r=prodejna');
            }
            flash('Nesprávný PIN.', 'chyba');
            presmeruj('/?r=prodejna');
        }
        if (!$odemceno) { http_response_code(403); exit('Čtečka je zamčená.'); }
        if ($akce === 'odhlasit') {
            unset($_SESSION['prodejna']);
            prodejna_cookie('', time() - 3600);
            presmeruj('/?r=prodejna');
        } elseif ($akce === 'zapsat_cislo') {
            $id = (int)($_POST['poukaz_id'] ?? 0);
            $cislo = mb_substr(trim($_POST['cislo'] ?? ''), 0, 40);
            $p = q1('SELECT * FROM poukazy WHERE id=?', [$id]);
            if ($p && $cislo !== '' && in_array($p['stav'], ['zaplaceno', 'vydano'], true)) {
                q("UPDATE poukazy SET cislo_tisteny=?, stav='vydano' WHERE id=?", [$cislo, $id]);
                zapis_log('poukaz_cislo', "$p[kod] $cislo", eet_prijal());
                flash('Poukaz ' . $p['kod'] . ': číslo ' . $cislo . ' uloženo, označeno jako vydané.');
            }
            presmeruj('/?r=prodejna');
        } elseif ($akce === 'vydat') {
            // osobní vyzvednutí: zákazník zaplatil (hotově, pokud už nezaplatil převodem) a dostal předtištěný poukaz,
            // na který recepce ručně napsala číslo objednávky → poukaz je aktivní (vydáno) a dá se pod tím číslem najít
            $id = (int)($_POST['poukaz_id'] ?? 0);
            $p = q1('SELECT * FROM poukazy WHERE id=?', [$id]);
            if ($p && in_array($p['stav'], ['objednano', 'zaplaceno'], true)) {
                $cislo = trim((string)$p['cislo_tisteny']) !== '' ? $p['cislo_tisteny'] : poukaz_cislo_obj($p);
                $plat = $p['stav'] === 'objednano' ? 'Hotově v salonu při vyzvednutí' : (trim((string)$p['platba']) !== '' ? $p['platba'] : 'hotově');
                q("UPDATE poukazy SET cislo_tisteny=?, platba=?, stav='vydano' WHERE id=?", [$cislo, $plat, $id]);
                try { poukaz_razitko($id); } catch (Throwable $e) {}
                zapis_log('poukaz_vydan_prodejna', "$p[kod] č. $cislo" . ($p['stav'] === 'objednano' ? ' (zaplaceno hotově)' : ''), eet_prijal());
                flash('Poukaz č. ' . $cislo . ' vydán' . ($p['stav'] === 'objednano' ? ' a zaplacen hotově' : '') . ' – je aktivní.');
                if (function_exists('eet_poukaz_prodej') && $p['stav'] === 'objednano') eet_poukaz_prodej($id, 'hotove');
            } elseif ($p) {
                flash('Poukaz č. ' . poukaz_cislo_obj($p) . ' nejde vydat (stav: ' . (STAVY_POUKAZU[$p['stav']] ?? $p['stav']) . ').', 'chyba');
            }
            presmeruj('/?r=prodejna');
        } elseif ($akce === 'uplatnit') {
            $id = (int)($_POST['poukaz_id'] ?? 0);
            $p = q1('SELECT * FROM poukazy WHERE id=?', [$id]);
            if ($p && in_array($p['stav'], ['zaplaceno', 'vydano'], true)) {
                q("UPDATE poukazy SET stav='uplatneno', zustatek=0 WHERE id=?", [$id]);
                // i uplatnění ze čtečky má být v historii poukazu a v přehledech (Pokladna, Přehledy)
                if ((int)$p['zustatek'] > 0) q('INSERT INTO poukaz_pohyby(poukaz_id,castka,poznamka,kdo) VALUES(?,?,?,?)', [$id, -(int)$p['zustatek'], 'uplatněn celý (Prodejna)', function_exists('eet_prijal') ? eet_prijal() : kdo()]);
                poukaz_email_uplatneno($p);
                flash('Poukaz ' . $p['kod'] . ' označen jako uplatněný.');
                if (function_exists('eet_poukaz_cerpani')) eet_poukaz_cerpani($p, (int)$p['zustatek']);
            } elseif ($p) {
                flash('Poukaz ' . $p['kod'] . ' nelze uplatnit (stav: ' . (STAVY_POUKAZU[$p['stav']] ?? $p['stav']) . ').', 'chyba');
            }
            presmeruj('/?r=prodejna' . ($p ? '&kod=' . urlencode($p['kod']) : ''));
        } elseif ($akce === 'vyreseno') {
            $id = (int)($_POST['rez_id'] ?? 0);
            q("UPDATE rezervace SET stav='vyreseno' WHERE id=? AND stav='zadost'", [$id]);
            flash('Objednávka označena jako vyřízená.');
            presmeruj('/?r=prodejna');
        } elseif ($akce === 'vratit') {
            $id = (int)($_POST['rez_id'] ?? 0);
            q("UPDATE rezervace SET stav='zadost' WHERE id=? AND stav='vyreseno' AND zdroj='web'", [$id]);
            flash('Vráceno mezi nevyřízené.');
            presmeruj('/?r=prodejna');
        }
    }

    // --- zamčeno: zadání PINu ---
    if (!$odemceno) {
        prodejna_hlava();
        ?>
        <style>
        .pd-lock{max-width:360px;margin:8vh auto 0;text-align:center}
        .pd-lock h1{font-size:1.5rem;margin:.2em 0}
        .pd-lock .zamek{font-size:3rem;line-height:1}
        .pd-lock input{font-size:1.6rem;text-align:center;letter-spacing:.35em;width:100%;padding:12px;margin:14px 0}
        .pd-lock .btn{width:100%;font-size:1.1rem;padding:13px}
        </style>
        <div class="pd-lock">
          <div class="zamek">🔒</div>
          <h1>Thai Most – Prodejna</h1>
          <?php if ($pin === ''): ?>
            <p class="muted">Čtečka zatím není zapnutá. Administrátor ji zapne ve <b>Správě → Aplikace</b> nastavením PINu.</p>
          <?php else: ?>
            <p class="muted small">Zadejte PIN čtečky.</p>
            <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="pin">
              <input name="pin" inputmode="numeric" autocomplete="off" autofocus placeholder="PIN" aria-label="PIN">
              <button class="btn primary">Odemknout</button>
            </form>
          <?php endif ?>
        </div>
        <?php
        prodejna_pata();
        return;
    }

    // --- odemčeno: samotná Prodejna ---
    $zadosti = q("SELECT r.*, z.jmeno, z.prijmeni, z.telefon, s.nazev AS sluzba, v.popis AS var_popis
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        LEFT JOIN sluzby s ON s.id=v.sluzba_id WHERE r.stav='zadost' AND r.zdroj='web' ORDER BY r.vytvoreno DESC")->fetchAll();
    $vyrizene = q("SELECT r.*, z.jmeno, z.prijmeni, z.telefon, s.nazev AS sluzba, v.popis AS var_popis
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        LEFT JOIN sluzby s ON s.id=v.sluzba_id WHERE r.stav='vyreseno' AND r.zdroj='web' ORDER BY r.vytvoreno DESC LIMIT 30")->fetchAll();
    // poukazy z webu s osobním vyzvednutím, které ještě nebyly vydané (nezaplacené = platí se hotově při vyzvednutí)
    $pouk = q("SELECT * FROM poukazy WHERE zdroj='web' AND stav IN ('objednano','zaplaceno') AND prevzeti NOT LIKE '%e-mail%'
        ORDER BY vytvoreno DESC")->fetchAll();
    $skenKod = trim($_GET['kod'] ?? '');
    $skenP = $skenKod !== '' ? poukaz_podle_kodu($skenKod) : null;

    prodejna_hlava();
    ?>
    <style>
    .prodejna{max-width:640px;margin:0 auto}
    .pd-blok{background:var(--paper,#fff);border:1px solid var(--line,#e5ddd0);border-radius:16px;padding:16px;margin:14px 0}
    .pd-blok h2{margin:.1em 0 .6em;font-size:1.1rem;display:flex;align-items:center;gap:8px}
    .pd-radek{display:flex;gap:10px;align-items:flex-start;justify-content:space-between;border-top:1px solid var(--line,#eee);padding:10px 0}
    .pd-radek:first-of-type{border-top:0}
    .pd-info{flex:1;min-width:0;line-height:1.45}
    .pd-cislo{display:flex;gap:6px;align-items:center}
    .pd-cislo input{width:130px}
    .btn.big{font-size:1.05rem;padding:13px 18px;width:100%}
    .pd-pocet{display:inline-block;min-width:1.5em;text-align:center;background:#e9e2d5;border-radius:999px;padding:1px 9px;font-size:.82rem;font-weight:700}
    .pd-pocet.pd-upoz{background:#c0392b;color:#fff}
    .pd-poukaz,.pd-nenalezen{margin-top:12px;padding:12px;border:1px solid var(--line,#e5ddd0);border-radius:12px;background:var(--paper,#faf7f1)}
    .pd-vyr .btn{white-space:nowrap}
    .pd-hotovo{opacity:.62}
    .pd-hotovo .pd-stav{color:#3f7d53;font-weight:700}
    .pd-vyr-nadpis{margin:14px 0 2px;font-size:.92rem;color:var(--muted,#7a6a55);font-weight:700}
    .pd-paticka{text-align:center;margin:22px 0 4px}
    /* skener a přepínač zůstávají nahoře, roluje se jen seznam pod nimi (ne když je otevřený naskenovaný poukaz – ten může být vysoký) */
    .pd-top.pd-pevne{position:sticky;top:0;z-index:20;background:var(--bg,#f6f1ea);margin:0 -14px;padding:6px 14px 10px;box-shadow:0 6px 8px -6px rgba(60,40,20,.25)}
    .pd-top.pd-pevne .pd-blok{margin:0;padding:12px 14px}
    .pd-top.pd-pevne .pd-blok h2{margin-bottom:.4em}
    .pd-top.pd-pevne .btn.big{padding:11px 18px}
    .pd-top.pd-pevne .pd-taby{margin-top:10px}
    .pd-top.pd-pevne .pd-tab{padding:9px 8px}
    .pd-taby{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:14px 0 0}
    .pd-tab{font:inherit;cursor:pointer;border:1px solid var(--line,#e5ddd0);background:var(--paper,#fff);border-radius:14px;padding:12px 8px;font-weight:700;line-height:1.3;color:inherit}
    .pd-tab .pd-pocet{margin-left:4px}
    .pd-tab.akt{background:#6b4a2b;border-color:#6b4a2b;color:#fff}
    .pd-panel{display:none;margin-top:10px}.pd-panel.akt{display:block}
    .pd-panel:not(.pd-vse) .pd-dalsi{display:none}
    .pd-vic{width:100%;margin-top:8px}
    .pd-plat{font-weight:700;font-size:.9rem}.pd-plat.ne{color:#b3261e}.pd-plat.ano{color:#2e7d4f}
    .pd-obj{display:inline-block;background:#6b4a2b;color:#fff;border-radius:8px;padding:1px 9px;font-weight:700;margin-right:4px}
    .pd-panel.pd-hleda .pd-radek{display:none}.pd-panel.pd-hleda .pd-radek.pd-shoda{display:flex}.pd-panel.pd-hleda .pd-vic{display:none}
    .pd-panel.pd-vse .pd-vic .t1,.pd-panel:not(.pd-vse) .pd-vic .t2{display:none}
    details.pd-vyr-box{margin-top:12px;border-top:1px solid var(--line,#eee);padding-top:8px}
    details.pd-vyr-box summary{cursor:pointer;font-size:.92rem;color:var(--muted,#7a6a55);font-weight:700}
    @media(max-width:520px){.pd-radek{flex-direction:column}.pd-cislo input{width:100%}.pd-cislo{width:100%}}
    </style>
    <div class="prodejna">
    <h1 style="margin-bottom:.2em">🛍️ Prodejna</h1>

    <div id="pdPush" class="pd-blok" style="display:none;background:#f3ede4"></div>

    <div class="pd-top<?= $skenKod === '' ? ' pd-pevne' : '' ?>">
    <section class="pd-blok">
      <h2>📷 Poukaz – uplatnit</h2>
      <button type="button" class="btn big" id="pdScan">📷 Naskenovat QR poukazu</button>
      <div class="field" style="margin-top:8px"><input id="pdKod" autocomplete="off" placeholder="nebo zadej kód ručně a stiskni Enter"></div>
      <?php if ($skenKod !== ''): ?>
        <?php if ($skenP): ?>
          <div class="pd-poukaz">
            <div><b><?= h($skenP['kod']) ?></b> — <?= h(STAVY_POUKAZU[$skenP['stav']] ?? $skenP['stav']) ?>, zůstatek <?= kc($skenP['zustatek']) ?><?= $skenP['platnost_do'] ? ', platí do ' . date('j. n. Y', strtotime((string)$skenP['platnost_do'])) : '' ?></div>
            <div class="muted small"><?= h((string)($skenP['sluzba_text'] ?? '')) ?><?= ($skenP['pro_koho'] ?? '') ? ' · pro ' . h($skenP['pro_koho']) : '' ?></div>
            <?php if (in_array($skenP['stav'], ['zaplaceno', 'vydano'], true)): ?>
              <form method="post" style="margin-top:10px"><?= csrf_pole() ?><input type="hidden" name="akce" value="uplatnit"><input type="hidden" name="poukaz_id" value="<?= (int)$skenP['id'] ?>"><?= eet_prijal_volba('Kdo to označuje') ?><button class="btn big">✅ Označit jako uplatněný</button></form>
            <?php else: ?>
              <p class="muted small" style="margin:8px 0 0">Tento poukaz nelze uplatnit (stav <?= h(STAVY_POUKAZU[$skenP['stav']] ?? $skenP['stav']) ?>).</p>
            <?php endif ?>
            <p class="small" style="margin:8px 0 0"><a href="/?r=prodejna">zavřít</a></p>
          </div>
        <?php else: ?>
          <p class="pd-nenalezen">Kód <b><?= h($skenKod) ?></b> nenalezen v kartotéce (starší papírová série?). <a href="/?r=prodejna">zavřít</a></p>
        <?php endif ?>
      <?php endif ?>
    </section>

    <div class="pd-taby">
      <button type="button" class="pd-tab akt" data-tab="obj">📥 Objednávky z webu <span class="pd-pocet<?= $zadosti ? ' pd-upoz' : '' ?>"><?= count($zadosti) ?></span></button>
      <button type="button" class="pd-tab" data-tab="pouk">🎁 Poukazy k vyzvednutí <span class="pd-pocet<?= $pouk ? ' pd-upoz' : '' ?>"><?= count($pouk) ?></span></button>
    </div>
    </div>

    <section class="pd-blok pd-panel akt" data-panel="obj">
      <h2>📥 Objednávky z webu</h2>
      <p class="muted small" style="margin-top:-4px">Zavolej zákazníkovi, domluv termín a klepni na Vyřešeno.</p>
      <?php if (!$zadosti): ?><p class="muted">Žádné nevyřízené objednávky.</p><?php else: ?>
        <?php foreach ($zadosti as $i => $z): ?>
          <div class="pd-radek<?= $i >= 2 ? ' pd-dalsi' : '' ?>">
            <div class="pd-info">
              <b><?= h(trim(($z['jmeno'] ?? '') . ' ' . ($z['prijmeni'] ?? ''))) ?></b> · <a href="tel:<?= h($z['telefon']) ?>"><?= h($z['telefon']) ?></a><br>
              <?= h((string)($z['sluzba'] ?? '')) ?><?= ($z['var_popis'] ?? '') ? ' – ' . h($z['var_popis']) : '' ?><br>
              <span class="muted small">kdy by se hodilo: <?= h((string)($z['preferovano'] ?: '—')) ?></span>
              <?php if (trim((string)($z['poznamka_zakaznik'] ?? '')) !== ''): ?><br><span class="small">pozn.: <?= h($z['poznamka_zakaznik']) ?></span><?php endif ?>
              <?php if (trim((string)($z['poukaz_kod'] ?? '')) !== ''): ?><br><span class="small">🎁 poukaz: <?= poukaz_kod_html($z['poukaz_kod']) ?></span><?php endif ?>
              <br><span class="muted small"><?= h(datum_cz($z['vytvoreno'])) ?></span>
            </div>
            <form method="post" class="pd-vyr"><?= csrf_pole() ?><input type="hidden" name="akce" value="vyreseno"><input type="hidden" name="rez_id" value="<?= (int)$z['id'] ?>"><button class="btn">✅ Vyřešeno</button></form>
          </div>
        <?php endforeach ?>
        <?php if (count($zadosti) > 2): ?><button type="button" class="btn pd-vic"><span class="t1">▾ Zobrazit všech <?= count($zadosti) ?></span><span class="t2">▴ Jen poslední 2</span></button><?php endif ?>
      <?php endif ?>
      <?php if ($vyrizene): ?>
        <details class="pd-vyr-box"><summary>✓ Vyřízené (<?= count($vyrizene) ?>)</summary>
        <?php foreach ($vyrizene as $z): ?>
          <div class="pd-radek pd-hotovo">
            <div class="pd-info">
              <span class="pd-stav">✓ vyřízeno</span> · <b><?= h(trim(($z['jmeno'] ?? '') . ' ' . ($z['prijmeni'] ?? ''))) ?></b> · <a href="tel:<?= h($z['telefon']) ?>"><?= h($z['telefon']) ?></a><br>
              <span class="muted small"><?= h((string)($z['sluzba'] ?? '')) ?><?= ($z['var_popis'] ?? '') ? ' – ' . h($z['var_popis']) : '' ?> · <?= h(datum_cz($z['vytvoreno'], false)) ?></span>
            </div>
            <form method="post" class="pd-vyr"><?= csrf_pole() ?><input type="hidden" name="akce" value="vratit"><input type="hidden" name="rez_id" value="<?= (int)$z['id'] ?>"><button class="btn" title="Vrátit mezi nevyřízené">↩ Vrátit</button></form>
          </div>
        <?php endforeach ?>
        </details>
      <?php endif ?>
    </section>

    <section class="pd-blok pd-panel" data-panel="pouk">
      <h2>🎁 Poukazy k vyzvednutí na prodejně</h2>
      <p class="muted small" style="margin-top:-4px">Najdi zákazníka, zkontroluj, co si objednal, na předtištěný poukaz napiš <b>číslo objednávky</b>, vyber peníze a klepni na <b>Vydán a zaplacen</b>. Tím je poukaz aktivní.</p>
      <?php if (!$pouk): ?><p class="muted">Žádné čekající poukazy.</p><?php else: ?>
        <div class="field"><input id="pdHledat" type="search" autocomplete="off" placeholder="🔍 hledat: číslo objednávky (VS), jméno, příjmení, telefon"></div>
        <p class="muted" id="pdNic" hidden>Nic nenalezeno.</p>
        <?php foreach ($pouk as $i => $p): $cObj = poukaz_cislo_obj($p); ?>
          <div class="pd-radek<?= $i >= 2 ? ' pd-dalsi' : '' ?>" data-cislo="<?= h($cObj) ?>" data-hledat="<?= h(mb_strtolower($cObj . ' ' . $p['kod'] . ' ' . ($p['objednal_jmeno'] ?? '') . ' ' . ($p['pro_koho'] ?? '') . ' ' . ($p['od_koho'] ?? '') . ' ' . ($p['objednal_tel'] ?? '') . ' ' . ($p['objednal_email'] ?? ''))) ?>">
            <?php $popisP = trim((string)($p['sluzba_text'] ?? '')) !== '' ? $p['sluzba_text'] . ' (' . kc($p['hodnota']) . ')' : 'na částku ' . kc($p['hodnota']); $nezapl = $p['stav'] === 'objednano'; ?>
            <div class="pd-info"><span class="pd-obj">č. <?= h($cObj) ?></span> <b><?= h($p['objednal_jmeno'] ?: '—') ?></b><?php if (trim((string)($p['objednal_tel'] ?? '')) !== ''): ?> · <a href="tel:<?= h($p['objednal_tel']) ?>"><?= h($p['objednal_tel']) ?></a><?php endif ?><br>
              <?= h($popisP) ?><br>
              <?php if (trim((string)($p['pro_koho'] ?? '')) !== '' || trim((string)($p['od_koho'] ?? '')) !== ''): ?><span class="small"><?= trim((string)$p['pro_koho']) !== '' ? 'Pro: <b>' . h($p['pro_koho']) . '</b>' : '' ?><?= trim((string)($p['od_koho'] ?? '')) !== '' ? ' · Od: <b>' . h($p['od_koho']) . '</b>' : '' ?></span><br><?php endif ?>
              <?php if (trim((string)($p['venovani'] ?? '')) !== ''): ?><span class="small">Přání: <?= h($p['venovani']) ?></span><br><?php endif ?>
              <span class="pd-plat <?= $nezapl ? 'ne' : 'ano' ?>"><?= $nezapl ? '💵 vybrat hotově ' . kc($p['hodnota']) : '✓ už zaplaceno převodem' ?></span>
              <span class="muted small"> · <?= h(datum_cz($p['vytvoreno'], false)) ?> · kód <?= h($p['kod']) ?></span></div>
            <form method="post" class="pd-vyr" onsubmit="return confirm(<?= h(json_encode('Poukaz č. ' . $cObj . ' – ' . $popisP . ($nezapl ? "\nZákazník zaplatil " . kc($p['hodnota']) . ' hotově' : "\nUž zaplaceno převodem") . " a poukaz dostal?\n\nNa poukazu má být napsané číslo " . $cObj . '.', JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_pole() ?><input type="hidden" name="akce" value="vydat"><?= eet_prijal_volba('Vydal(a)') ?><input type="hidden" name="poukaz_id" value="<?= (int)$p['id'] ?>">
              <button class="btn primary"><?= $nezapl ? '✅ Vydán a zaplacen' : '✅ Vydán' ?></button></form>
          </div>
        <?php endforeach ?>
        <?php if (count($pouk) > 2): ?><button type="button" class="btn pd-vic"><span class="t1">▾ Zobrazit všech <?= count($pouk) ?></span><span class="t2">▴ Jen poslední 2</span></button><?php endif ?>
      <?php endif ?>
    </section>

    <?php if (!uzivatel()): ?>
    <p class="pd-paticka"><form method="post" style="display:inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="odhlasit"><button class="btn small" type="submit">🔒 Zamknout čtečku</button></form></p>
    <?php endif ?>
    </div>

    <script>
    // Přepínání Objednávky / Poukazy a „zobrazit všechny“ – volba se pamatuje (stránka se sama obnovuje každou minutu)
    (function(){
      function ls(k,v){ try{ if(v===undefined) return localStorage.getItem(k); localStorage.setItem(k,v); }catch(e){ return null; } }
      var taby=document.querySelectorAll('.pd-tab'), panely=document.querySelectorAll('.pd-panel');
      function zvol(t){ taby.forEach(function(b){ b.classList.toggle('akt', b.dataset.tab===t); }); panely.forEach(function(p){ p.classList.toggle('akt', p.dataset.panel===t); }); }
      taby.forEach(function(b){ b.addEventListener('click', function(){ zvol(b.dataset.tab); ls('pdTab', b.dataset.tab); }); });
      var t=ls('pdTab'); if(t==='obj'||t==='pouk') zvol(t);
      panely.forEach(function(p){
        var k='pdVse_'+p.dataset.panel; if(ls(k)==='1') p.classList.add('pd-vse');
        var v=p.querySelector('.pd-vic'); if(v) v.addEventListener('click', function(){ ls(k, p.classList.toggle('pd-vse') ? '1' : '0'); });
      });
    })();
    </script>
    <script>
    // Hledání v poukazech k vyzvednutí: číslo objednávky (= variabilní symbol platby), jméno, příjmení, telefon. Bez ohledu na háčky a čárky.
    (function(){
      var i=document.getElementById('pdHledat'); if(!i) return;
      var panel=i.closest('.pd-panel'), radky=panel.querySelectorAll('.pd-radek'), nic=document.getElementById('pdNic');
      function bez(t){ t=(t||'').toLowerCase(); try{ t=t.normalize('NFD').replace(/[\u0300-\u036f]/g,''); }catch(e){} return t; }
      function hledej(){
        var q=bez(i.value).trim(), slova=q.split(/\s+/).filter(Boolean), n=0;
        panel.classList.toggle('pd-hleda', q!=='');
        // samotné číslo = nejdřív přesné číslo objednávky; až když žádné takové není, hledá se i v telefonech a kódech
        var presne=false; if(/^\d+$/.test(q)) radky.forEach(function(r){ if(r.dataset.cislo===q) presne=true; });
        radky.forEach(function(r){
          var t=bez(r.dataset.hledat), ok=q!=='' && (presne ? r.dataset.cislo===q : slova.every(function(s){ return t.indexOf(s)>=0; }));
          r.classList.toggle('pd-shoda', ok); if(ok) n++;
        });
        if(nic) nic.hidden = q==='' || n>0;
      }
      i.addEventListener('input', hledej);
    })();
    </script>
    <script src="/skener.js?v=2"></script>
    <script>
    (function(){
      var b=document.getElementById('pdScan'), i=document.getElementById('pdKod');
      function go(code){ code=(code||'').trim(); if(code) location='/?r=prodejna&kod='+encodeURIComponent(code); }
      if(b) b.addEventListener('click', function(){ if(window.ThaiScan) ThaiScan.open(function(t){
        var m=String(t).match(/[?&]k=([A-Za-z0-9]{6,})/); go(m?m[1]:t);
      }); });
      if(i) i.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); go(i.value); } });
      // automatická obnova kvůli novým objednávkám (každých 60 s), když se needituje a není otevřený naskenovaný poukaz
      setInterval(function(){ var ae=document.activeElement; if(!/[?&]kod=/.test(location.search) && (!ae||ae.tagName!=='INPUT') && !((document.getElementById('pdHledat')||{}).value)) location.reload(); }, 60000);
    })();
    </script>
    <script>
    // Upozornění na nové objednávky i když je appka zavřená (Web Push). Natvrdo zapnuté:
    // při každém otevření se čtečka znovu přihlásí k odběru, takže upozornění běží dál, i kdyby je někdo omylem vypnul.
    (function(){
      if(!('serviceWorker'in navigator)||!('PushManager'in window)||!('Notification'in window))return;
      var box=document.getElementById('pdPush');
      function u8(s){var p='='.repeat((4-s.length%4)%4),b=(s+p).replace(/-/g,'+').replace(/_/g,'/'),r=atob(b),a=new Uint8Array(r.length);for(var i=0;i<r.length;i++)a[i]=r.charCodeAt(i);return a;}
      function post(u,d){return fetch(u,{method:'POST',credentials:'include',headers:{'Content-Type':'application/json'},body:d?JSON.stringify(d):''});}
      function hide(){ if(box){box.style.display='none';box.innerHTML='';} }
      function subscribe(reg){
        fetch('/api/push_klic').then(function(r){return r.json();}).then(function(o){
          reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:u8(o.klic)})
            .then(function(s){ post('/api/push_subscribe',s); }).catch(function(){});
        }).catch(function(){});
      }
      navigator.serviceWorker.register('/sw-asistent.js').catch(function(){});
      navigator.serviceWorker.ready.then(function(reg){
        if(Notification.permission==='granted'){ subscribe(reg); hide(); return; }   // už povoleno → tiše (znovu)přihlásit, box pryč
        if(Notification.permission==='denied'){ hide(); return; }                     // zablokováno v prohlížeči → nic neukazovat
        // poprvé: prohlížeč vyžaduje jedno klepnutí pro povolení notifikací
        if(box){
          box.style.display='block';
          box.innerHTML='🔔 <b>Zapnout upozornění na nové objednávky</b> – ať telefon zapípá, i když je appka zavřená. <button type="button" class="btn small primary" id="pdpon">Zapnout</button>';
          box.addEventListener('click',function(e){ if(e.target.id!=='pdpon')return;
            Notification.requestPermission().then(function(p){ if(p==='granted') subscribe(reg); hide(); });
          });
        }
      });
    })();
    </script>
    <?php
    prodejna_pata();
}
