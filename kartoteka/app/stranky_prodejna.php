<?php
// Jednoduchý „Prodejna" režim pro recepci během přechodu na online objednávky – běží jako „čtečka"
// na služebním telefonu/tabletu na recepci: BEZ přihlášení a BEZ navigace kartotéky, chráněno jen PINem
// (nastaví admin ve Správě → Aplikace).
//  1) naskenovat QR poukazu: ukáže se stav a zůstatek, uplatnit jde celý nebo jen část s poznámkou,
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

/** Uplatnění poukazu ze čtečky: celý ($castka = null) nebo část. $videl = zůstatek, který měl člověk na obrazovce (ochrana proti dvojímu odečtení).
 *  Vrací [true, údaje pro potvrzení] nebo [false, chyba]. */
function prodejna_uplatnit(array $p, ?int $castka, string $pozn, int $videl): array
{
    $zust = (int)$p['zustatek']; $c = $castka ?? $zust;
    if (!in_array($p['stav'], ['zaplaceno', 'vydano'], true) || $zust < 1) return [false, 'Poukaz ' . $p['kod'] . ' nejde uplatnit (stav: ' . (STAVY_POUKAZU[$p['stav']] ?? $p['stav']) . ').'];
    if ($videl !== $zust) return [false, 'Zůstatek poukazu se mezitím změnil, nic se neodečetlo. Zkontrolujte ho a zkuste to znovu.'];
    if ($c < 1 || $c > $zust) return [false, 'Zadejte částku od 1 do ' . kc($zust) . '. Nic se neodečetlo.'];
    $nz = $zust - $c;
    if (!q('UPDATE poukazy SET zustatek=?, stav=? WHERE id=? AND zustatek=? AND stav=?', [$nz, $nz > 0 ? 'vydano' : 'uplatneno', $p['id'], $zust, $p['stav']])->rowCount())
        return [false, 'Poukaz mezitím uplatnil někdo jiný, nic se neodečetlo podruhé.'];
    // pohyb = historie poukazu a přehledy (Pokladna, Přehledy)
    q('INSERT INTO poukaz_pohyby(poukaz_id,castka,poznamka,kdo) VALUES(?,?,?,?)', [$p['id'], -$c, ($nz > 0 ? 'část' : 'uplatněn celý') . ' (Prodejna)' . ($pozn !== '' ? ' – ' . $pozn : ''), eet_prijal()]);
    if (function_exists('eet_poukaz_cerpani')) eet_poukaz_cerpani($p, $c);
    $mail = $nz === 0 && poukaz_email_uplatneno($p);
    return [true, ['castka' => $c, 'zbyva' => $nz, 'cas' => nyni(), 'mail' => $mail]];
}

/** Text bez háčků, čárek a velikosti písmen – pro hledání podle jména. */
function prodejna_bez(string $t): string
{
    return strtr(mb_strtolower($t), ['á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ľ' => 'l', 'ĺ' => 'l', 'ô' => 'o', 'ŕ' => 'r']);
}

/** Poukazy podle části kódu (nadiktovaný konec), čísla objednávky, čísla tištěného poukazu, jména nebo telefonu. Nejdřív přesná shoda a konec kódu, platné před neplatnými. */
function prodejna_najdi(string $dotaz): array
{
    $k = preg_replace('~[^A-Z0-9]~', '', strtoupper(prodejna_bez($dotaz))); $slova = preg_split('~\s+~u', trim(prodejna_bez($dotaz)), -1, PREG_SPLIT_NO_EMPTY);
    if (strlen($k) < 3) return [];
    $cis = ctype_digit($k); $o = []; $kt = $cis && strlen($k) > 9 ? preg_replace('~^(00)?420~', '', $k) : $k;   // telefon i s předvolbou
    foreach (q("SELECT p.*, z.telefon AS drz_tel, TRIM(z.jmeno || ' ' || z.prijmeni) AS drz_jmeno FROM poukazy p LEFT JOIN zakaznici z ON z.id=p.zakaznik_id WHERE p.zdroj<>'vzor' ORDER BY p.id DESC")->fetchAll() as $p) {
        $kod = preg_replace('~[^A-Z0-9]~', '', strtoupper($p['kod'])); $ct = preg_replace('~[^A-Z0-9]~', '', strtoupper((string)$p['cislo_tisteny']));
        $vs = (string)$p['vs']; $jm = prodejna_bez($p['objednal_jmeno'] . ' ' . $p['pro_koho'] . ' ' . $p['od_koho'] . ' ' . $p['drz_jmeno']); $tel = preg_replace('~[^\d|]~', '', $p['objednal_tel'] . '|' . $p['drz_tel']);
        $b = in_array($k, [$kod, $vs, $ct], true) ? 0 : (str_ends_with($kod, $k) ? 1 : (str_contains($kod, $k) || ($vs !== '' && str_contains($vs, $k)) || ($ct !== '' && str_contains($ct, $k)) ? 2 : 9));
        if ($b === 9 && $cis && strlen($kt) >= 4 && str_contains($tel, $kt)) $b = 3;
        if ($b === 9 && !$cis && $slova && !array_filter($slova, fn($x) => !str_contains($jm, $x))) $b = 3;
        if ($b < 9) $o[] = [$b, in_array($p['stav'], ['zaplaceno', 'vydano'], true) && (int)$p['zustatek'] > 0 ? 0 : 1, $p];
    }
    usort($o, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);   // shodné drží pořadí od nejnovějších
    return $o;
}

/** Naskenovaný poukaz: jasný stav, co na něm je, a uplatnění celého nebo části. */
function prodejna_poukaz_html(array $p): string
{
    $st = $p['stav']; $z = (int)$p['zustatek']; $lze = in_array($st, ['zaplaceno', 'vydano'], true) && $z > 0;
    $poh = q('SELECT * FROM poukaz_pohyby WHERE poukaz_id=? ORDER BY id DESC LIMIT 5', [$p['id']])->fetchAll();
    $dat = fn($d) => date('j. n. Y', strtotime((string)$d)); $proslo = $p['platnost_do'] && $p['platnost_do'] < date('Y-m-d');
    $h = $_SESSION['pd_hotovo'] ?? null; unset($_SESSION['pd_hotovo']); if (($h['id'] ?? 0) !== (int)$p['id']) $h = null;
    ob_start(); ?>
    <section class="pd-blok pd-karta" id="pdKarta">
      <?php if ($h): ?>
        <div class="pd-hlas ok"><span class="v">✅ Uplatněno <?= kc($h['castka']) ?></span>
          <?= $h['zbyva'] > 0 ? 'Na poukazu zbývá <b>' . kc($h['zbyva']) . '</b> na příště.' : 'Poukaz je vyčerpaný a už nejde použít.' ?> <?= date('H:i', strtotime($h['cas'])) ?><?= $h['mail'] ? '<br>Kupujícímu odešel e-mail s poděkováním.' : '' ?></div>
      <?php elseif ($lze && $proslo): ?>
        <div class="pd-hlas poz"><span class="v">⚠️ Platnost skončila <?= $dat($p['platnost_do']) ?></span>Zbývá <?= kc($z) ?>. Než ho uplatníte, zeptejte se vedení.</div>
      <?php elseif ($lze): ?>
        <div class="pd-hlas ok"><span class="v">✅ Platný – zbývá <?= kc($z) ?></span><?= $z < (int)$p['hodnota'] ? 'Už se z něj čerpalo, původně měl ' . kc((int)$p['hodnota']) . '.' : 'Ještě nebyl použitý.' ?><?= $p['platnost_do'] ? ' Platí do ' . $dat($p['platnost_do']) . '.' : '' ?></div>
      <?php elseif ($st === 'objednano'): ?>
        <div class="pd-hlas ne"><span class="v">⏳ Nezaplacený</span>Zatím neplatí, neuplatňujte ho.<?= poukaz_platba_prevodem($p) ? ' Čeká se na platbu převodem.' : ' Zaplatit a vydat ho jde níže v Poukazech k vyzvednutí, č. ' . h(poukaz_cislo_obj($p)) . '.' ?></div>
      <?php elseif ($st === 'uplatneno' || $z < 1): ?>
        <div class="pd-hlas ne"><span class="v">⛔ Už uplatněný</span><?= $poh ? 'Naposledy ' . date('j. n. Y \v H:i', strtotime($poh[0]['cas'])) . ', ' . kc(abs((int)$poh[0]['castka'])) . '. ' : '' ?>Znovu použít nejde.</div>
      <?php else: ?>
        <div class="pd-hlas ne"><span class="v">⛔ <?= h(STAVY_POUKAZU[$st] ?? $st) ?></span>Tento poukaz neplatí.</div>
      <?php endif ?>
      <div class="pd-udaje">
        <b class="s"><?= h(trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] : 'Poukaz na částku ' . kc((int)$p['hodnota'])) ?></b>
        <?php if (trim((string)$p['pro_koho']) !== ''): ?><span>Pro: <b><?= h($p['pro_koho']) ?></b></span><?php endif ?>
        <?php if (trim((string)$p['objednal_jmeno']) !== ''): ?><span>Koupil(a): <?= h($p['objednal_jmeno']) ?></span><?php endif ?>
        <span class="muted small"><?= h($p['kod']) ?><?= trim((string)$p['vs']) !== '' ? ' · č. ' . h(poukaz_cislo_obj($p)) : '' ?><?= trim((string)$p['cislo_tisteny']) !== '' && $p['cislo_tisteny'] !== (string)poukaz_cislo_obj($p) ? ' · tištěný č. ' . h($p['cislo_tisteny']) : '' ?></span>
      </div>
      <?php if ($lze && !$h): ?>
      <form method="post" id="pdUpl" data-z="<?= $z ?>"><?= csrf_pole() ?><input type="hidden" name="akce" value="uplatnit"><input type="hidden" name="poukaz_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="zustatek" value="<?= $z ?>">
        <div class="pd-volba">
          <label><input type="radio" name="kolik" value="cely" checked><span>Celý<small><?= kc($z) ?></small></span></label>
          <label><input type="radio" name="kolik" value="cast"><span>Jen část<small>zbytek na příště</small></span></label>
        </div>
        <div id="pdCast" hidden><label class="pd-l" for="pdCastka">Kolik Kč odečíst</label><input id="pdCastka" name="castka" inputmode="numeric" autocomplete="off" maxlength="6" placeholder="např. 800"></div>
        <label class="pd-l" for="pdPozn">Poznámka (nepovinné)</label><input id="pdPozn" name="pozn" autocomplete="off" maxlength="150" placeholder="např. masérka, jaká masáž">
        <p class="pd-souhrn" id="pdSouhrn" aria-live="polite"></p>
        <button class="btn primary big" id="pdBtn">Uplatnit</button>
      </form>
      <?php endif ?>
      <?php if ($poh): ?><details class="pd-hist"<?= $z > 0 ? ' open' : '' ?>><summary>Co se z něj čerpalo</summary><?php foreach ($poh as $x): ?><div><?= date('j. n. Y H:i', strtotime($x['cas'])) ?> · <b><?= kc(abs((int)$x['castka'])) ?></b><?= $x['poznamka'] !== '' ? ' · ' . h($x['poznamka']) : '' ?></div><?php endforeach ?></details><?php endif ?>
      <div class="pd-dal"><?php if ($h || !$lze): ?><button type="button" class="btn primary" id="pdScan2">📷 Načíst další</button><?php endif ?><a class="btn" href="/?r=prodejna"><?= $lze && !$h ? 'Zrušit, nic neodečítat' : 'Zavřít' ?></a></div>
    </section>
    <?php return (string)ob_get_clean();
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
            if (!$p) { flash('Poukaz nenalezen.', 'chyba'); presmeruj('/?r=prodejna'); }
            [$ok, $txt] = prodejna_uplatnit($p, ($_POST['kolik'] ?? 'cely') === 'cast' ? (int)preg_replace('~\D~', '', (string)($_POST['castka'] ?? '')) : null,
                mb_substr(trim(preg_replace('~\s+~u', ' ', (string)($_POST['pozn'] ?? ''))), 0, 150), (int)($_POST['zustatek'] ?? -1));
            if ($ok) $_SESSION['pd_hotovo'] = ['id' => $id] + $txt; else flash($txt, 'chyba');
            presmeruj('/?r=prodejna&kod=' . urlencode($p['kod']));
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

    // našeptávač poukazů (volá ho políčko pro ruční zadání)
    if (isset($_GET['najdi'])) {
        $vse = prodejna_najdi(mb_substr((string)$_GET['najdi'], 0, 60)); $r = [];
        foreach (array_slice($vse, 0, 8) as [$b, $nz, $p]) $r[] = ['kod' => $p['kod'], 'presne' => $b === 0, 'plati' => $nz === 0, 'cislo' => (string)poukaz_cislo_obj($p),
            'stav' => $nz === 0 ? 'zbývá ' . kc((int)$p['zustatek']) : (STAVY_POUKAZU[$p['stav']] ?? $p['stav']), 'popis' => trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] : 'na částku ' . kc((int)$p['hodnota']),
            'kdo' => trim((string)$p['objednal_jmeno']), 'pro' => trim((string)$p['pro_koho']), 'tel' => trim((string)$p['objednal_tel']) !== '' ? telefon_cz((string)$p['objednal_tel']) : ''];
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
        echo json_encode(['celkem' => count($vse), 'poukazy' => $r], JSON_UNESCAPED_UNICODE); return;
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
    .pd-nab{margin-top:8px;max-height:52vh;overflow:auto;border:1px solid var(--line,#e5ddd0);border-radius:12px;background:#fff}.pd-nab p{margin:0;padding:12px}
    .pd-nab a{display:block;padding:11px 12px;border-top:1px solid var(--line,#eee);color:inherit;text-decoration:none;line-height:1.4}.pd-nab a:first-child{border-top:0}.pd-nab a:active,.pd-nab a:focus{background:#f6efe4}
    .pd-nab .r{display:flex;justify-content:space-between;gap:10px}.pd-nab .k{font-weight:800}.pd-nab .st{font-weight:700;color:#17573a;white-space:nowrap}.pd-nab .ne{opacity:.6}.pd-nab .ne .st{color:#8f1f17}.pd-nab mark{background:#ffe2a8;color:inherit;border-radius:3px}
    .pd-karta{border:2px solid #6b4a2b;padding:14px}
    .pd-hlas{border-radius:12px;padding:12px 14px;line-height:1.45}.pd-hlas .v{display:block;font-size:1.3rem;font-weight:800;line-height:1.25;margin-bottom:2px}
    .pd-hlas.ok{background:#e2f2e8;color:#17573a}.pd-hlas.ne{background:#fbe6e3;color:#8f1f17}.pd-hlas.poz{background:#fff0d6;color:#7d4a00}
    .pd-udaje{display:flex;flex-direction:column;gap:2px;margin:12px 2px}.pd-udaje .s{font-size:1.08rem}
    .pd-volba{display:grid;grid-template-columns:1fr 1fr;gap:10px}.pd-volba label{position:relative;display:block;margin:0;cursor:pointer}.pd-volba input{position:absolute;opacity:0;width:1px;height:1px}
    .pd-volba span{display:block;text-align:center;border:2px solid var(--line,#d9cdbb);border-radius:12px;padding:10px 6px;font-weight:700;font-size:1.08rem;background:#fff;color:#3a2b1d}.pd-volba small{display:block;font-weight:400;font-size:.85rem}
    .pd-volba input:checked+span{border-color:#6b4a2b;background:#6b4a2b;color:#fff}.pd-volba input:focus-visible+span{outline:3px solid #c69c5d}
    .pd-karta .pd-l{display:block;margin:12px 0 4px;font-size:.92rem}.pd-karta form input:not([type=radio]):not([type=hidden]){width:100%;box-sizing:border-box;font-size:1.05rem;padding:11px}#pdCastka{font-size:1.4rem!important;font-weight:700}
    .pd-souhrn{margin:12px 0 8px;font-weight:700}.pd-hist{margin-top:12px;font-size:.92rem;line-height:1.6}.pd-hist summary{cursor:pointer;font-weight:700}
    .pd-dal{display:flex;gap:8px;margin-top:12px}.pd-dal .btn{flex:1;text-align:center;box-sizing:border-box}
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

    <?php if ($skenP): ?><?= prodejna_poukaz_html($skenP) ?>
    <?php elseif ($skenKod !== ''): ?>
    <section class="pd-blok pd-karta" id="pdKarta"><div class="pd-hlas ne"><span class="v">❓ Poukaz nenalezen</span>Kód <b><?= h(mb_substr($skenKod, 0, 80)) ?></b> v kartotéce není. Zkuste ho načíst znovu nebo opsat číslo z poukazu. Může to být starší papírový poukaz.</div>
      <div class="pd-dal"><button type="button" class="btn primary" id="pdScan2">📷 Načíst znovu</button><a class="btn" href="/?r=prodejna">Zavřít</a></div></section>
    <?php endif ?>
    <div class="pd-top<?= $skenKod === '' ? ' pd-pevne' : '' ?>">
    <section class="pd-blok">
      <h2>📷 Poukaz – uplatnit</h2>
      <button type="button" class="btn big" id="pdScan">📷 Naskenovat QR poukazu</button>
      <div class="field" style="margin-top:8px"><input id="pdKod" type="search" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" enterkeyhint="search" maxlength="60" aria-label="Hledat poukaz" placeholder="🔍 konec kódu, příjmení, telefon"></div>
      <div id="pdNab" class="pd-nab" aria-live="polite" hidden></div>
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
            <form method="post" class="pd-vyr" onsubmit="return confirm(<?= h(json_encode('Poukaz č. ' . $cObj . ' – ' . $popisP . ($nezapl ? "\nZákazník zaplatil " . kc($p['hodnota']) . ' hotově' : "\nUž zaplaceno převodem") . " a poukaz dostal?\n\nNa poukazu má být napsané číslo " . $cObj . '.', JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_pole() ?><input type="hidden" name="akce" value="vydat"><input type="hidden" name="poukaz_id" value="<?= (int)$p['id'] ?>">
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
      function sken(){ if(window.ThaiScan) ThaiScan.open(function(t){
        try{ if(navigator.vibrate) navigator.vibrate(80); }catch(e){}
        var m=String(t).match(/[?&]k=([A-Za-z0-9]{6,})/); go(m?m[1]:t);
      }); }
      if(b) b.addEventListener('click', sken);
      var b2=document.getElementById('pdScan2'); if(b2) b2.addEventListener('click', sken);
      // uplatnění: celý / část, co se odečte a co zbude, potvrzení, jen jedno odeslání
      var f=document.getElementById('pdUpl');
      if(f){
        var z=+f.dataset.z, cast=document.getElementById('pdCast'), c=document.getElementById('pdCastka'), s=document.getElementById('pdSouhrn'), bt=document.getElementById('pdBtn'), odeslano=false;
        var kc=function(n){ return String(n).replace(/\B(?=(\d{3})+$)/g,'\u00a0')+'\u00a0Kč'; };
        var stav=function(){
          var part=f.querySelector('[name=kolik]:checked').value==='cast', n=part?+c.value.replace(/\D/g,''):z, ok=n>0&&n<=z;
          cast.hidden=!part; bt.disabled=!ok;
          s.textContent=ok?'Odečte se '+kc(n)+', zbude '+kc(z-n)+'.':(n>z?'Na poukazu je jen '+kc(z)+'.':'Napište, kolik se má odečíst.');
          bt.textContent=ok?(n===z?'✅ Uplatnit celý poukaz':'✅ Odečíst '+kc(n)):'Uplatnit'; return {ok:ok,n:n};
        };
        f.addEventListener('input', stav);
        f.addEventListener('change', function(e){ stav(); if(e.target.name==='kolik'&&e.target.value==='cast') c.focus(); });
        f.addEventListener('submit', function(e){
          var r=stav(); if(!r.ok||odeslano||!confirm('Odečíst z poukazu '+kc(r.n)+'?\n'+(r.n===z?'Poukaz bude vyčerpaný a už nepůjde použít.':'Na příště zbude '+kc(z-r.n)+'.'))){ e.preventDefault(); return; }
          odeslano=true; setTimeout(function(){ bt.disabled=true; bt.textContent='Ukládám…'; },0);
        });
        stav();
      }
      // ruční zadání: našeptává poukazy podle části kódu, čísla nebo jména; klepnutí otevře uplatnění
      var nab=document.getElementById('pdNab'), cas=null, pocitadlo=0;
      function el(t,c,x){ var e=document.createElement(t); if(c) e.className=c; if(x!=null) e.textContent=x; return e; }
      function zvyrazni(kod,q){ var s=el('span','k'), n=q.toUpperCase().replace(/[^A-Z0-9]/g,''), ciste='', poz=[]; for(var j=0;j<kod.length;j++) if(/[A-Z0-9]/i.test(kod[j])){ ciste+=kod[j].toUpperCase(); poz.push(j); }
        var a=n?ciste.lastIndexOf(n):-1; if(a<0){ s.textContent=kod; return s; } var od=poz[a], ko=poz[a+n.length-1]+1;
        s.appendChild(document.createTextNode(kod.slice(0,od))); s.appendChild(el('mark','',kod.slice(od,ko))); s.appendChild(document.createTextNode(kod.slice(ko))); return s; }
      function ukaz(o,q){
        nab.innerHTML=''; nab.hidden=false;
        if(!o.poukazy.length){ nab.appendChild(el('p','muted','Nic nenalezeno. Zkus jinou část kódu, číslo objednávky, příjmení nebo telefon.')); return; }
        o.poukazy.forEach(function(p){
          var a=el('a',p.plati?'':'ne'), r=el('div','r'); a.href='/?r=prodejna&kod='+encodeURIComponent(p.kod);
          r.appendChild(zvyrazni(p.kod,q)); r.appendChild(el('span','st',p.stav)); a.appendChild(r);
          a.appendChild(el('div','',p.popis)); a.appendChild(el('div','muted small',['č. '+p.cislo,p.kdo?'koupil(a) '+p.kdo:'',p.tel,p.pro?'pro '+p.pro:''].filter(Boolean).join(' · '))); nab.appendChild(a);
        });
        if(o.celkem>o.poukazy.length) nab.appendChild(el('p','muted small','Nalezeno '+o.celkem+', ukazuje se prvních '+o.poukazy.length+'. Napiš víc znaků.'));
      }
      function najdi(enter){
        var q=i.value.trim(), t=++pocitadlo; clearTimeout(cas);
        if(q.replace(/[^\p{L}\d]/gu,'').length<3){ nab.hidden=!enter; if(enter){ nab.innerHTML=''; nab.appendChild(el('p','muted','Napiš aspoň 3 znaky.')); } return; }
        fetch('/?r=prodejna&najdi='+encodeURIComponent(q),{credentials:'same-origin'}).then(function(r){ return r.json(); }).then(function(o){
          if(t!==pocitadlo) return;
          if(enter){ var p=o.poukazy.filter(function(x){ return x.presne; }); if(p.length===1) return go(p[0].kod); if(o.celkem===1) return go(o.poukazy[0].kod); }
          ukaz(o,q);
        }).catch(function(){ if(t!==pocitadlo) return; if(enter) return go(q); nab.hidden=false; nab.innerHTML=''; nab.appendChild(el('p','muted','Hledání se nepovedlo. Zkontroluj připojení a zkus to znovu.')); });
      }
      if(i){
        i.addEventListener('input', function(){ clearTimeout(cas); cas=setTimeout(function(){ najdi(false); },250); });
        i.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); najdi(true); } });
      }
      // automatická obnova kvůli novým objednávkám (každých 60 s), když se needituje a není otevřený naskenovaný poukaz
      setInterval(function(){ var ae=document.activeElement; if(!/[?&]kod=/.test(location.search) && (!ae||ae.tagName!=='INPUT') && !((document.getElementById('pdHledat')||{}).value) && !(i&&i.value)) location.reload(); }, 60000);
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
