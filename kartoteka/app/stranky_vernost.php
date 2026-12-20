<?php
// Rychlé hledání zákazníků, věrnostní karty s QR (razítka online), hledání volných termínů, tisk poukazu.

const KARTA_ZNAKY = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

/** Bez diakritiky a malými písmeny – aby "novak" našlo "Novák" (SQLite LIKE diakritiku nezná). */
function hledej_normalizuj(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    return strtr($s, [
        'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o', 'ř' => 'r',
        'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u',
    ]);
}

/** Z textu (kód nebo celý odkaz z QR) vytáhne kód karty, jinak null. */
function karta_kod_z_textu(string $t): ?string
{
    $t = trim($t);
    if (preg_match('~[?&]k=([A-Za-z0-9]{10})~', $t, $m)) $t = $m[1];
    $t = strtoupper($t);
    return preg_match('~^[' . KARTA_ZNAKY . ']{10}$~', $t) ? $t : null;
}

function karta_url(string $kod): string { return rtrim(cfg()['url'] ?? '', '/') . '/?r=karta&k=' . $kod; }

function karta_zakaznika(int $zid): ?array
{
    return q1('SELECT * FROM karty WHERE zakaznik_id=? AND aktivni=1 ORDER BY prirazeno DESC, id DESC', [$zid]);
}

/** Zákazníci odpovídající hledanému textu: příjmení / jméno / telefon / kód karty. */
function zakaznici_hledej(string $hl, int $limit = 300): array
{
    $hl = trim($hl);
    if ($hl === '') return [];
    $kod = karta_kod_z_textu($hl);
    if ($kod) {
        $r = q1('SELECT z.* FROM karty k JOIN zakaznici z ON z.id=k.zakaznik_id WHERE k.kod=?', [$kod]);
        return $r ? [$r] : [];
    }
    $tel = preg_replace('~\D~', '', $hl);
    $jenCisla = $tel !== '' && preg_match('~^[\d\s+()-]+$~', $hl);
    $out = [];
    if ($jenCisla) {
        // telefon: stačí kus čísla (typicky poslední číslice), od 3 číslic
        if (strlen($tel) < 3) return [];
        $out = q('SELECT * FROM zakaznici WHERE telefon LIKE ? ORDER BY prijmeni, jmeno LIMIT ' . $limit, ['%' . $tel . '%'])->fetchAll();
        return $out;
    }
    $casti = array_values(array_filter(preg_split('~\s+~', hledej_normalizuj($hl))));
    foreach (q('SELECT * FROM zakaznici ORDER BY prijmeni, jmeno')->fetchAll() as $z) {
        $hay = hledej_normalizuj($z['jmeno'] . ' ' . $z['prijmeni'] . ' ' . $z['email']);
        $ok = true;
        foreach ($casti as $c) if (strpos($hay, $c) === false) { $ok = false; break; }
        if ($ok) { $out[] = $z; if (count($out) >= $limit) break; }
    }
    return $out;
}

// ---------- JSON pro vyhledávací políčko v hlavičce ----------
function stranka_hledej_zak(array $u): void
{
    header('Content-Type: application/json; charset=utf-8');
    $hl = trim($_GET['q'] ?? '');
    $out = [];
    if (mb_strlen($hl) >= 2) {
        foreach (zakaznici_hledej($hl, 8) as $z) {
            $st = zakaznik_statistika((int)$z['id']); $b = zakaznik_bonus($z);
            $info = [];
            if ($st['posledni']) $info[] = 'naposledy ' . datum_cz($st['posledni']['zacatek'], false) . ' – ' . trim(($st['posledni']['sluzba'] ?? '') . ' ' . ($st['posledni']['var_popis'] ?? ''));
            else $info[] = 'zatím bez návštěvy';
            $info[] = $b['razitka'] . '/' . $b['po'] . ' razítek' . ($b['zdarma'] ? ' · 🎉 zdarma' : '');
            if (!empty($z['blokovany'])) $info[] = '⛔ blokovaný';
            $out[] = ['typ' => 'zak', 'nazev' => jmeno_z($z), 'tel' => telefon_cz($z['telefon']), 'info' => implode(' · ', $info),
                      'telefon' => telefon_cz($z['telefon']), 'jmeno' => $z['jmeno'], 'prijmeni' => $z['prijmeni'], 'email' => $z['email'], 'maserka_id' => $z['pref_maserka_id'],
                      'url' => '/?r=zakaznik&id=' . $z['id'], 'rez' => '/?r=rez_nova&z=' . $z['id'], 'volno' => '/?r=volno&z=' . $z['id']];
        }
        // poukazy podle kódu / jména
        $like = '%' . $hl . '%';
        $klic = '%' . preg_replace('~[^A-Z0-9]~', '', strtoupper($hl)) . '%';   // kód i bez pomlček a mezer
        foreach (q("SELECT * FROM poukazy WHERE kod LIKE ? OR (? <> '%%' AND REPLACE(REPLACE(UPPER(kod),'-',''),' ','') LIKE ?) OR cislo_tisteny LIKE ? OR (? <> '%%' AND cislo_tisteny<>'' AND REPLACE(REPLACE(UPPER(cislo_tisteny),'-',''),' ','') LIKE ?) OR pro_koho LIKE ? OR objednal_jmeno LIKE ? OR (vs<>'' AND vs=?) ORDER BY vytvoreno DESC LIMIT 4", [$like, $klic, $klic, $like, $klic, $klic, $like, $like, $hl])->fetchAll() as $p) {
            $out[] = ['typ' => 'poukaz', 'nazev' => '🎁 ' . $p['kod'] . (trim((string)($p['cislo_tisteny'] ?? '')) !== '' ? ' · č. ' . $p['cislo_tisteny'] : ''), 'tel' => '', 'info' => (STAVY_POUKAZU[$p['stav']] ?? $p['stav']) . ' · zůstatek ' . kc($p['zustatek']) . ($p['pro_koho'] ? ' · pro ' . $p['pro_koho'] : ''),
                      'url' => '/?r=poukaz&id=' . $p['id']];
        }
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- Veřejná stránka karty (QR) + pohled recepce ----------
function stranka_karta(): void
{
    $kod = karta_kod_z_textu((string)($_GET['k'] ?? ''));
    if (!limit_ip('karta', 120)) { http_response_code(429); exit('Příliš mnoho dotazů, zkuste to později.'); }
    $k = $kod ? q1('SELECT * FROM karty WHERE kod=?', [$kod]) : null;
    if (!$k) { http_response_code(404); header('Cache-Control: no-store'); exit('Karta nenalezena.'); }
    header('Cache-Control: no-store');
    $u = uzivatel();

    // recepce: přiřazení / zneplatnění
    if ($u && $_SERVER['REQUEST_METHOD'] === 'POST') {
        over_csrf();
        $akce = $_POST['akce'] ?? '';
        $zpet = '/?r=karta&k=' . $k['kod'];
        if ($akce === 'prirad' && !$k['zakaznik_id']) {
            $tel = telefon_norm($_POST['telefon'] ?? '');
            if ($tel === '') { flash('Zadejte platný telefon zákazníka.', 'err'); presmeruj($zpet); }
            $zid = zakaznik_najdi_nebo_zaloz($tel, trim($_POST['jmeno'] ?? ''), trim($_POST['prijmeni'] ?? ''));
            q('UPDATE karty SET zakaznik_id=?, prirazeno=?, kdo=? WHERE id=?', [$zid, nyni(), kdo(), $k['id']]);
            if (($_POST['razitka'] ?? '') !== '') q('UPDATE zakaznici SET pocatecni_razitka=? WHERE id=?', [max(0, (int)$_POST['razitka']), $zid]);
            zapis_log('karta_prirazena', $k['kod'] . " → zákazník #$zid");
            flash('Karta přiřazena zákazníkovi.');
        } elseif ($akce === 'zneplatnit') {
            q('UPDATE karty SET aktivni=0 WHERE id=?', [$k['id']]);
            zapis_log('karta_zneplatnena', $k['kod']);
            flash('Karta zneplatněna.');
        } elseif ($akce === 'obnovit') {
            q('UPDATE karty SET aktivni=1 WHERE id=?', [$k['id']]);
            flash('Karta znovu platná.');
        }
        presmeruj($zpet);
    }

    $z = $k['zakaznik_id'] ? q1('SELECT * FROM zakaznici WHERE id=?', [$k['zakaznik_id']]) : null;
    $b = $z ? zakaznik_bonus($z) : null;
    $st = $z ? zakaznik_statistika((int)$z['id']) : null;
    $poz = $st['posledni'] ?? null;
    ?><!doctype html>
<html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Věrnostní karta · Thai Most</title>
<style>
body{margin:0;font:17px/1.45 -apple-system,"Segoe UI",Roboto,sans-serif;background:#f6f1ea;color:#2b2520}
.w{max-width:460px;margin:0 auto;padding:18px}
.c{background:#fff;border-radius:16px;padding:22px;box-shadow:0 2px 12px rgba(80,50,20,.12);margin-bottom:14px}
h1{margin:0 0 2px;font-size:1.35rem;color:#6b4a2b}.m{color:#7d7067;font-size:.9rem}
.raz{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}.raz i{width:42px;height:42px;border-radius:50%;border:2.5px solid #b07a3a;display:flex;align-items:center;justify-content:center;font-style:normal;font-size:1.2rem}
.raz i.on{background:#b07a3a;color:#fff}.raz i.dar{border-style:dashed}
.big{font-size:2rem;font-weight:700;color:#6b4a2b}
dl{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;margin:10px 0 0}dt{color:#7d7067}dd{margin:0;font-weight:500}
.zdarma{background:#fff1c7;border-radius:10px;padding:10px 14px;font-weight:600;margin-top:10px}
.staff{background:#eef5f0;border:1px solid #bcd9c6;border-radius:12px;padding:14px;font-size:.92rem}
.staff input{display:block;width:100%;margin:4px 0 10px;padding:9px;border:1px solid #ccc;border-radius:8px;font:inherit}
.staff button,.staff a.b{padding:9px 14px;border:0;border-radius:8px;background:#b07a3a;color:#fff;font:inherit;cursor:pointer;text-decoration:none;display:inline-block}
.err{background:#fbe9e7;color:#b3261e;padding:10px 14px;border-radius:10px}.ok{background:#e7f3ec;color:#2e7d4f;padding:10px 14px;border-radius:10px;margin-bottom:10px}
</style></head><body><div class="w">
<?php foreach (flash() as [$typ, $msg]): ?><div class="<?= $typ === 'err' ? 'err' : 'ok' ?>"><?= h($msg) ?></div><?php endforeach ?>
<div class="c">
  <h1>Thai Most · věrnostní karta</h1>
  <?php if (!$k['aktivni']): ?>
    <p class="m">Tato karta byla zneplatněna. Obraťte se prosím na recepci.</p>
  <?php elseif (!$z): ?>
    <p class="m">Karta zatím není aktivovaná. Požádejte o aktivaci na recepci – razítka z papírové kartičky vám převedeme.</p>
  <?php else: ?>
    <p class="m"><?= $z['jmeno'] ? 'Dobrý den, ' . h($z['jmeno']) . '.' : 'Dobrý den.' ?></p>
    <div class="big"><?= $b['razitka'] ?> / <?= $b['po'] ?> <span class="m" style="font-weight:400">razítek</span></div>
    <div class="raz"><?php for ($i = 0; $i < $b['po']; $i++): ?><i class="<?= $i < $b['razitka'] ? 'on' : '' ?><?= $i === $b['po'] - 1 ? ' dar' : '' ?>"><?= $i < $b['razitka'] ? '✓' : ($i === $b['po'] - 1 ? '🎁' : '') ?></i><?php endfor ?></div>
    <p class="m">Po <?= $b['po'] ?> zaplacených masážích máte jednu zdarma.</p>
    <?php if ($b['zdarma'] > 0): ?><div class="zdarma">🎉 Máte nárok na masáž zdarma<?= $b['zdarma'] > 1 ? ' (' . $b['zdarma'] . '×)' : '' ?> – řekněte na recepci.</div><?php endif ?>
    <?php if (!empty($b['prosle'])): ?>
      <div class="zdarma" style="background:#fbe9e7;color:#b3261e">Platnost karty vypršela – déle než <?= (int)$b['platnost_m'] ?> měsíců bez masáže. Razítka se počítají znovu od příští návštěvy.</div>
    <?php elseif (!empty($b['plati_do'])): ?>
      <p class="m">Platí do <?= h(datum_cz($b['plati_do'], false)) ?> · karta platí <?= (int)$b['platnost_m'] ?> měsíců od poslední masáže.</p>
    <?php endif ?>
    <dl>
      <dt>Masáží celkem</dt><dd><?= (int)$st['pocet'] ?></dd>
      <?php if ($poz): ?>
        <dt>Naposledy</dt><dd><?= h(datum_cz($poz['zacatek'], false)) ?></dd>
        <dt>Masáž</dt><dd><?= h(trim(($poz['sluzba'] ?? '') . ' ' . ($poz['var_popis'] ?? ''))) ?></dd>
        <?php if (!empty($poz['maserka'])): ?><dt>Masérka</dt><dd><?= h($poz['maserka']) ?></dd><?php endif ?>
      <?php endif ?>
    </dl>
  <?php endif ?>
</div>

<?php if ($u): ?>
<div class="staff">
  <b>Recepce</b> (přihlášen: <?= h($u['jmeno']) ?>) · karta <?= h($k['kod']) ?>
  <?php if (!$z && $k['aktivni']): ?>
    <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="prirad">
      <p style="margin:8px 0 2px">Přiřadit zákazníkovi (existujícího najdu podle telefonu, nového založím):</p>
      <input name="telefon" type="tel" placeholder="Telefon *" required autofocus>
      <input name="jmeno" placeholder="Jméno (u nového)"><input name="prijmeni" placeholder="Příjmení (u nového)">
      <input name="razitka" type="number" min="0" placeholder="Razítka z papírové kartičky (nepovinné)">
      <button>Přiřadit kartu</button>
    </form>
  <?php elseif ($z): ?>
    <p style="margin:8px 0"><a class="b" href="/?r=zakaznik&id=<?= $z['id'] ?>">Karta zákazníka: <?= h(jmeno_z($z)) ?></a>
      <a class="b" style="background:#6b4a2b" href="/?r=volno&z=<?= $z['id'] ?>">Volné termíny</a></p>
  <?php endif ?>
  <form method="post" style="margin-top:8px"><?= csrf_pole() ?>
    <?php if ($k['aktivni']): ?><button name="akce" value="zneplatnit" style="background:#b3261e" onclick="return confirm('Zneplatnit kartu (ztracená)? Zákazník dostane novou.')">Zneplatnit kartu</button>
    <?php else: ?><button name="akce" value="obnovit">Obnovit platnost</button><?php endif ?>
  </form>
</div>
<?php endif ?>
</div></body></html><?php
    exit;
}

// ---------- Správa karet ----------
function stranka_karty(array $u): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $akce = $_POST['akce'] ?? '';
        if ($akce === 'nove') {
            $n = max(1, min(200, (int)($_POST['pocet'] ?? 0)));
            $ins = db()->prepare('INSERT OR IGNORE INTO karty(kod,kdo) VALUES(?,?)');
            $hotovo = 0;
            while ($hotovo < $n) {
                $kod = '';
                for ($i = 0; $i < 10; $i++) $kod .= KARTA_ZNAKY[random_int(0, strlen(KARTA_ZNAKY) - 1)];
                $ins->execute([$kod, kdo()]);
                if ($ins->rowCount()) $hotovo++;
            }
            zapis_log('karty_nove', (string)$n);
            flash("Vytvořeno $n nových karet. Vytiskněte je tlačítkem „Tisk QR“.");
        } elseif ($akce === 'najit') {
            $kod = karta_kod_z_textu($_POST['kod'] ?? '');
            if ($kod && q1('SELECT 1 FROM karty WHERE kod=?', [$kod])) presmeruj('/?r=karta&k=' . $kod);
            flash('Karta s tímto kódem neexistuje.', 'err');
        }
        presmeruj('/?r=karty');
    }
    $nevydane = (int)qv('SELECT COUNT(*) FROM karty WHERE zakaznik_id IS NULL AND aktivni=1');
    $rows = q('SELECT k.*, z.jmeno, z.prijmeni, z.telefon FROM karty k LEFT JOIN zakaznici z ON z.id=k.zakaznik_id ORDER BY k.id DESC LIMIT 300')->fetchAll();
    $papir = q('SELECT * FROM zakaznici WHERE pap_karta_od IS NOT NULL ORDER BY prijmeni, jmeno LIMIT 1000')->fetchAll();
    hlavicka('Věrnostní karty', 'karty'); ?>
    <div class="cal-nav"><h1>Věrnostní karty</h1></div>
    <p class="muted small">Plastová karta má QR kód. Zákazník ho naskenuje telefonem a uvidí svá razítka, počet masáží a poslední masáž (bez přihlášení). Recepce kartu naskenuje svým telefonem (už přihlášena) nebo kód zadá níže a přiřadí ji zákazníkovi + přepíše razítka z papírové kartičky.</p>
    <section class="card" id="papir">
      <h2>📇 Papírové kartičky <span class="muted">(<?= count($papir) ?>)</span></h2>
      <p class="muted small">Pro zákazníky bez internetu. Razítka počítá kartotéka sama ze zaplacených masáží (a nákupu poukazu); recepce jen razí papír a v kartě zákazníka nebo u rezervace klikne „🖋 Orazítkováno“. Tady je vidět, kolik razítek má kdo mít a kde se na papír ještě nerazilo. Papírovou kartičku zapíšete v kartě zákazníka (vpravo „Má papírovou kartičku…“).
        <a href="/?r=karty_tisk&z=0" target="_blank">🖨 Prázdné kartičky k tisku</a></p>
      <?php if ($papir): ?>
      <table class="tbl">
        <tr><th>Zákazník</th><th>Telefon</th><th>Má mít na kartičce</th><th>Neorazítkováno</th><th>Od</th></tr>
        <?php foreach ($papir as $z): $ps = pap_stav(zakaznik_bonus($z)); $chybi = count(pap_neorazitkovane($z)); ?>
          <tr onclick="location='/?r=zakaznik&id=<?= $z['id'] ?>'">
            <td><a href="/?r=zakaznik&id=<?= $z['id'] ?>"><?= h(jmeno_z($z)) ?></a></td>
            <td><?= h(telefon_cz($z['telefon'])) ?></td>
            <td><b><?= $ps['na'] ?> / <?= $ps['po'] ?></b><?= $ps['plna'] ? ' <span class="tag zdarma">🎉 zdarma</span>' : '' ?></td>
            <td><?= $chybi ? '<b class="warn">' . $chybi . '×</b>' : '<span class="muted">✓</span>' ?></td>
            <td class="small"><?= h(datum_cz($z['pap_karta_od'], false)) ?></td>
          </tr>
        <?php endforeach ?>
      </table>
      <?php endif ?>
    </section>

    <h2>💳 Plastové karty s QR</h2>
    <div class="cols"><div>
      <table class="tbl">
        <tr><th>Kód</th><th>Zákazník</th><th>Stav</th><th>Přiřazeno</th></tr>
        <?php foreach ($rows as $k): ?>
          <tr onclick="location='/?r=karta&k=<?= h($k['kod']) ?>'">
            <td><a href="/?r=karta&k=<?= h($k['kod']) ?>"><?= h($k['kod']) ?></a></td>
            <td><?= $k['zakaznik_id'] ? '<a href="/?r=zakaznik&id=' . $k['zakaznik_id'] . '">' . h(jmeno_z($k)) . '</a>' : '<span class="muted">nepřiřazena</span>' ?></td>
            <td><?= $k['aktivni'] ? '' : '<span class="tag nesp">zneplatněna</span>' ?></td>
            <td class="small"><?= h($k['prirazeno'] ? datum_cz($k['prirazeno'], false) : '') ?></td>
          </tr>
        <?php endforeach ?>
        <?php if (!$rows): ?><tr><td colspan="4" class="muted">Zatím žádné karty. Vytvořte první dávku vpravo.</td></tr><?php endif ?>
      </table>
    </div><div>
      <form method="post" class="card side"><?= csrf_pole() ?><input type="hidden" name="akce" value="nove">
        <h3>Vytvořit nové karty</h3>
        <label>Kolik kusů<input type="number" name="pocet" min="1" max="200" value="50"></label>
        <button class="btn primary">Vytvořit</button>
        <p class="muted small">Nepřiřazených karet: <b><?= $nevydane ?></b></p>
        <a class="btn" href="/?r=karty_tisk" target="_blank">Tisk QR (nepřiřazené)</a>
      </form>
      <form method="post" class="card side"><?= csrf_pole() ?><input type="hidden" name="akce" value="najit">
        <h3>Najít kartu podle kódu</h3>
        <input name="kod" placeholder="kód nebo odkaz z QR" autocomplete="off">
        <button class="btn" style="margin-top:8px">Otevřít</button>
        <button type="button" class="btn" style="margin-top:8px" onclick="ThaiScan.open(function(t){var f=document.querySelector('input[name=kod]');f.value=t;f.form.submit()})">📷 Skenovat</button>
      </form>
    </div></div>
    <?php paticka();
}

/** Tisková sestava QR kódů nepřiřazených karet (na štítky / plastové karty). */
function stranka_karty_tisk(array $u): void
{
    if (isset($_GET['z'])) { pap_karta_tisk((int)$_GET['z']); return; }
    $rows = q('SELECT kod FROM karty WHERE zakaznik_id IS NULL AND aktivni=1 ORDER BY id LIMIT 200')->fetchAll(PDO::FETCH_COLUMN);
    ?><!doctype html><html lang="cs"><head><meta charset="utf-8"><title>QR karty – tisk</title>
<style>
body{margin:0;font:12px sans-serif;color:#000}.top{padding:10px;font-size:14px}
.g{display:grid;grid-template-columns:repeat(3,1fr);gap:0}.k{border:1px dashed #999;padding:10px;text-align:center;height:62mm;display:flex;flex-direction:column;align-items:center;justify-content:center;break-inside:avoid}
.k .q{width:36mm;height:36mm}.k b{font-size:13px;margin-top:4px}.k span{font-size:10px;letter-spacing:1px}
@media print{.top{display:none}}
</style></head><body>
<div class="top">Karet k tisku: <?= count($rows) ?>. <button onclick="print()">Tisknout</button> (nastavte měřítko 100 %, bez záhlaví).</div>
<div class="g"><?php foreach ($rows as $kod): ?>
  <div class="k"><div class="q" data-qr="<?= h(karta_url($kod)) ?>"></div><b>Thai Most</b><span><?= h($kod) ?></span></div>
<?php endforeach ?></div>
<script src="/qrcode.js"></script>
<script>document.querySelectorAll('.q').forEach(function(e){var q=qrcode(0,'M');q.addData(e.dataset.qr);q.make();e.innerHTML=q.createSvgTag({cellSize:4,margin:0,scalable:true});var v=e.querySelector('svg');if(v){v.style.width='100%';v.style.height='100%'}})</script>
</body></html><?php
    exit;
}

/**
 * Papírová věrnostní kartička k vytištění (vizitkový formát 85 × 55 mm) – nová nebo náhradní za ztracenou.
 * Razítka, která už zákazník má, jsou předtištěná; volná políčka recepce razí. Prázdná kartička: ?r=karty_tisk&z=0.
 */
function pap_karta_tisk(int $zid): void
{
    $z = $zid ? q1('SELECT * FROM zakaznici WHERE id=?', [$zid]) : null;
    $po = max(1, (int)nastaveni('bonus_po', 5));
    $na = 0;
    if ($z) {
        $na = pap_stav(zakaznik_bonus($z))['na'];
        if ($na >= $po) $na = 0;   // plná kartička: tiskne se nová prázdná (masáž zdarma se uplatní ze staré / z kartotéky)
    }
    $kusu = max(1, min(10, (int)($_GET['n'] ?? ($z ? 1 : 10))));
    ?><!doctype html><html lang="cs"><head><meta charset="utf-8"><title>Papírová kartička – tisk</title>
<style>
@page{size:A4;margin:12mm}
body{margin:0;font:12px Georgia,"Times New Roman",serif;color:#2b2520}
.top{padding:10px;font:14px sans-serif}.top a{margin-left:8px}
.g{display:grid;grid-template-columns:repeat(2,85mm);gap:6mm;padding:0 0 0 2mm}
.k{width:85mm;height:55mm;box-sizing:border-box;border:1px dashed #999;padding:4mm 5mm;display:flex;flex-direction:column;break-inside:avoid}
.k h1{margin:0;font-size:15px;color:#6b4a2b;letter-spacing:.5px}.k h1 small{font-weight:400;font-size:10px;color:#7d7067;margin-left:4px}
.k .jm{margin:2.5mm 0 0;font-size:12px;border-bottom:1px dotted #999;min-height:5mm}
.r{display:flex;gap:2mm;margin:3.5mm 0 2.5mm}.r i{width:9.5mm;height:9.5mm;border:1.4px solid #b07a3a;border-radius:50%;display:flex;align-items:center;justify-content:center;font-style:normal;font-size:15px;color:#b07a3a}
.r i.on{background:#f3e6d6}.r b.dar{align-self:center;font-size:10px;color:#6b4a2b;white-space:nowrap;margin-left:1mm}
.k p{margin:0;font-size:8.6px;line-height:1.35;color:#5c524b}.k .kon{margin-top:auto;font:8.6px sans-serif;color:#7d7067}
@media print{.top{display:none}}
</style></head><body>
<div class="top"><?= $z ? 'Kartička pro <b>' . h(jmeno_z($z)) . '</b>' . ($na ? " – předtištěná razítka: $na (podle kartotéky)" : ' – bez razítek') . ($z && pap_stav(zakaznik_bonus($z))['plna'] ? ' (nárok na masáž zdarma má zákazník v kartotéce)' : '') : 'Prázdné kartičky' ?>.
  <button onclick="print()">Tisknout</button> (měřítko 100 %, bez záhlaví) · počet:
  <?php foreach ([1, 2, 4, 10] as $n): ?><a href="/?r=karty_tisk&z=<?= $zid ?>&n=<?= $n ?>"><?= $n ?></a><?php endforeach ?></div>
<div class="g"><?php for ($c = 0; $c < $kusu; $c++): ?>
  <div class="k">
    <h1>Thai Most <small>věrnostní kartička</small></h1>
    <div class="jm"><?= $z ? h(jmeno_z($z)) . ' · ' . h(telefon_cz($z['telefon'])) : '' ?></div>
    <div class="r"><?php for ($i = 0; $i < $po; $i++): ?><i class="<?= $i < $na ? 'on' : '' ?>"><?= $i < $na ? '✓' : '' ?></i><?php endfor ?><b class="dar">→ 🎁 zdarma</b></div>
    <?php $pl = max(0, (int)nastaveni('bonus_platnost_mesicu', 12)); ?>
    <p>Za každou zaplacenou masáž razítko. Po <?= $po ?> razítkách máte jednu masáž zdarma. Masáž na dárkový poukaz se nezapočítává.<?php if ($pl > 0): ?> Karta platí <?= $pl === 12 ? '1 rok' : $pl . ' měsíců' ?> od poslední masáže – bez další návštěvy razítka propadají.<?php endif ?></p>
    <div class="kon">Vydáno <?= date('j. n. Y') ?> · tel. 778 429 329</div>
  </div>
<?php endfor ?></div>
</body></html><?php
    exit;
}

// ---------- Hledání volných termínů ----------
function stranka_volno(array $u): void
{
    $z = !empty($_GET['z']) ? q1('SELECT * FROM zakaznici WHERE id=?', [(int)$_GET['z']]) : null;
    $st = $z ? zakaznik_statistika((int)$z['id']) : null;
    $varId = (int)($_GET['v'] ?? 0);
    if (!$varId && $st && $st['posledni']) $varId = (int)$st['posledni']['varianta_id'];
    $mas = isset($_GET['m']) ? (int)$_GET['m'] : 0;   // výchozí: všechny masérky (oblíbená je označená ★ a první)
    $oblib = $z && $z['pref_maserka_id'] ? (int)$z['pref_maserka_id'] : 0;
    $od = preg_match('~^\d{4}-\d{2}-\d{2}$~', $_GET['od'] ?? '') ? $_GET['od'] : date('Y-m-d');
    $dny = max(1, min(14, (int)($_GET['dny'] ?? 7)));
    $krok = in_array((int)($_GET['krok'] ?? 30), [15, 30, 60], true) ? (int)($_GET['krok'] ?? 30) : 30;
    $oknoOd = preg_match('~^\d{2}:\d{2}$~', $_GET['okno_od'] ?? '') ? $_GET['okno_od'] : '';
    $oknoDo = preg_match('~^\d{2}:\d{2}$~', $_GET['okno_do'] ?? '') ? $_GET['okno_do'] : '';
    $var = $varId ? q1('SELECT v.*, s.nazev, s.kat FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id WHERE v.id=?', [$varId]) : null;
    $delka = (int)($_GET['delka'] ?? 0) ?: (int)($var['minuty'] ?? 0);

    $maserky = q('SELECT * FROM maserky WHERE aktivni=1 ORDER BY poradi')->fetchAll();
    $kandidati = array_values(array_filter($maserky, fn($m) => !$mas || (int)$m['id'] === $mas));
    usort($kandidati, fn($a, $b) => ((int)$b['id'] === $oblib) <=> ((int)$a['id'] === $oblib));

    $presun = (int)($_GET['presun'] ?? 0);   // přesouvaná rezervace: výběr času ji PŘESUNE, nezaloží novou
    $podleMasterny = ($_GET['rezim'] ?? '') === 'maserna';
    $volno = $var ? volne_sloty($var, $delka, $kandidati, $od, $dny, $krok, $oknoOd, $oknoDo, $podleMasterny) : [];   // [datum => [čas => [masérka_id, ...]]]
    $nazvy = array_column($maserky, 'jmeno', 'id');
    $barvy = array_column($maserky, 'barva', 'id');
    $dnyCz = ['Neděle', 'Pondělí', 'Úterý', 'Středa', 'Čtvrtek', 'Pátek', 'Sobota'];

    hlavicka('Volné termíny', 'volno'); ?>
    <div class="cal-nav"><h1>Volné termíny</h1></div>
    <?php if ($z): ?>
      <p class="card" style="padding:10px 14px"><b><?= h(jmeno_z($z)) ?></b> · <?= h(telefon_cz($z['telefon'])) ?> · <?= stitky_html(zakaznik_stitky($z, $st)) ?> <?= bonus_html(zakaznik_bonus($z)) ?><br>
        <?php if ($st['posledni']): ?><span class="small">Minule: <?= h(datum_cz($st['posledni']['zacatek'], false)) ?> – <?= h(trim(($st['posledni']['sluzba'] ?? '') . ' ' . ($st['posledni']['var_popis'] ?? ''))) ?>, <?= h($st['posledni']['maserka'] ?? '—') ?><?= $st['posledni']['poznamka_masaz'] ? ' · „' . h(mb_strimwidth($st['posledni']['poznamka_masaz'], 0, 100, '…')) . '“' : '' ?></span><br><?php endif ?>
        <?php if ($z['pref_text'] || $z['pref_tlak']): ?><span class="small">💬 <?= h(trim(($z['pref_tlak'] ? 'tlak ' . TLAK[$z['pref_tlak']] . '. ' : '') . $z['pref_text'])) ?></span><?php endif ?></p>
    <?php else: ?>
      <p class="muted small">Zákazníka vyberete až při rezervaci (telefon). Nebo začněte hledáním nahoře a na jeho kartě zvolte „Najít volný termín“.</p>
    <?php endif ?>
    <form class="card" method="get"><input type="hidden" name="r" value="volno"><?php if ($presun): ?><input type="hidden" name="presun" value="<?= $presun ?>"><?php endif ?><?php if ($z): ?><input type="hidden" name="z" value="<?= $z['id'] ?>"><?php endif ?>
      <div class="grid3">
        <label>Služba / délka *<select name="v" required><?= varianty_select($varId ?: null) ?></select></label>
        <label>Hledat podle<select name="rezim"><?= moznosti(['' => 'volné masérky (a k nim masérna)', 'maserna' => 'volné masérny (masérka až při příchodu)'], $podleMasterny ? 'maserna' : '') ?></select></label>
        <label>Masérka<select name="m"><?= maserky_select($mas ?: null, true, '— kterákoli volná —') ?></select></label>
      </div>
      <div class="grid3">
        <label>Od data<input type="date" name="od" value="<?= h($od) ?>"></label>
      </div>
      <div class="grid3">
        <label>Počet dní<select name="dny"><?= moznosti([1 => '1', 3 => '3', 7 => '7', 14 => '14'], $dny) ?></select></label>
        <label>Začátek v čase od – do<span style="display:flex;gap:6px"><input type="time" name="okno_od" value="<?= h($oknoOd) ?>"><input type="time" name="okno_do" value="<?= h($oknoDo) ?>"></span></label>
        <label>Krok<select name="krok"><?= moznosti([15 => '15 min', 30 => '30 min', 60 => '60 min'], $krok) ?></select></label>
      </div>
      <button class="btn primary">Hledat</button>
    </form>
    <?php if ($var):
        $qs = $_GET; unset($qs['m']); ?>
      <div class="mas-prepinac"><span class="muted small">Masérka:</span>
        <a class="chip<?= !$mas ? ' on' : '' ?>" href="/?<?= h(http_build_query($qs)) ?>">všechny</a>
        <?php foreach ($maserky as $m): ?><a class="chip<?= $mas === (int)$m['id'] ? ' on' : '' ?>" style="border-color:<?= h($m['barva']) ?>" href="/?<?= h(http_build_query($qs + ['m' => $m['id']])) ?>"><?= h($m['jmeno']) ?><?= $oblib === (int)$m['id'] ? ' ★' : '' ?></a><?php endforeach ?>
      </div>
    <?php endif ?>
    <?php if (!$var): ?>
      <p class="muted">Vyberte službu a klikněte na Hledat.</p>
    <?php elseif (!$volno): ?>
      <p class="flash warn">V tomto rozsahu není nic volného (délka <?= $delka ?> min). Zkuste jinou masérku, víc dní nebo jiné časové okno.</p>
    <?php else: ?>
      <?php if ($presun): ?><p class="flash warn">↪ Přesouváte existující rezervaci – klepnutím na čas se otevře její úprava s novým termínem (uložíte tlačítkem), původní termín tím zmizí z kalendáře.</p><?php endif ?>
      <p class="muted small">Volné začátky pro <b><?= h($var['nazev'] . ' ' . $var['popis']) ?></b> (<?= $delka ?> min). Klepnutím vytvoříte rezervaci<?= $z ? ' pro ' . h(jmeno_z($z)) : '' ?>.</p>
      <?php if ($podleMasterny): ?><p class="muted small">Režim „podle masérny“: časy, kdy je volná masérna (lůžko). Číslo v závorce je počet masérek, které by v tu dobu byly volné.</p><?php endif ?>
      <?php foreach ($volno as $d => $casy): ?>
        <section class="card"><h2><?= $dnyCz[(int)date('w', strtotime($d))] ?> <?= h(date('j. n. Y', strtotime($d))) ?></h2>
          <div class="slots"><?php foreach ($casy as $hh => $ids): foreach ($ids as $mid):
              if (is_array($mid) && isset($mid['masérna'])) { $url = '/?r=rez_nova&d=' . $d . '&t=' . $hh . '&v=' . $varId . ($delka !== (int)$var['minuty'] ? '&delka=' . $delka : '') . ($z ? '&z=' . $z['id'] : ''); ?>
            <?php if ($presun) $url = preg_replace('~^/\?r=rez_nova~', '/?r=rezervace&id=' . $presun, $url) ?>
            <a class="slotbtn" href="<?= h($url) ?>"><b><?= $hh ?></b> <span>volná masérna (<?= (int)$mid['masérna'] ?> masérek)</span></a>
          <?php continue; }
              $par = is_array($mid);
              $url = '/?r=rez_nova&d=' . $d . '&t=' . $hh . ($par ? '&m=' . $mid[0] . '&m2=' . $mid[1] : ($mid ? '&m=' . $mid : '')) . '&v=' . $varId . ($delka !== (int)$var['minuty'] ? '&delka=' . $delka : '') . ($z ? '&z=' . $z['id'] : '');
              if ($presun) $url = preg_replace('~^/\?r=rez_nova~', '/?r=rezervace&id=' . $presun, $url);
              $popis = $par ? ($nazvy[$mid[0]] ?? '') . ' + ' . ($nazvy[$mid[1]] ?? '') : ($mid ? ($nazvy[$mid] ?? '') . ($oblib === $mid ? ' ★' : '') : 'wellness masérna'); ?>
            <a class="slotbtn" style="border-color:<?= h(!$par && $mid ? ($barvy[$mid] ?? '#b07a3a') : '#888') ?>" href="<?= h($url) ?>"><b><?= $hh ?></b> <span><?= h($popis) ?></span></a>
          <?php endforeach; endforeach ?></div></section>
      <?php endforeach ?>
    <?php endif ?>
    <?php paticka();
}


/** Volné začátky pro variantu: [datum => [čas => [masérka_id | [id1,id2] | 0 (bez masérky), ...]]].
 *  Kandidáti = masérky v pořadí, v jakém se mají nabízet (oblíbená první). Sdílí stránka Volné termíny a AI asistent. */
function volne_sloty(array $var, int $delka, array $kandidati, string $od, int $dny, int $krok, string $oknoOd = '', string $oknoDo = '', bool $jenMasernu = false): array
{
    $volno = [];
    if ($delka <= 0) return $volno;
    $zacOd = nastaveni('oteviraci_od', '09:00'); $zacDo = nastaveni('oteviraci_do', '20:00');
    $minOd = (int)substr($zacOd, 0, 2) * 60 + (int)substr($zacOd, 3, 2);
    $minDo = (int)substr($zacDo, 0, 2) * 60 + (int)substr($zacDo, 3, 2);
    $konecRozsahu = date('Y-m-d', strtotime("$od +$dny days"));
    $obs = [];
    foreach (q("SELECT maserka_id, maserka2_id, zacatek, COALESCE(masaz_konec, konec) AS mk FROM rezervace WHERE (maserka_id IS NOT NULL OR maserka2_id IS NOT NULL) AND stav IN ('potvrzeno','probehlo') AND zacatek < ? AND konec > ?", [$konecRozsahu, $od])->fetchAll() as $r)
        foreach (array_filter([$r['maserka_id'], $r['maserka2_id']]) as $mid) $obs[(int)$mid][] = [strtotime($r['zacatek']), strtotime($r['mk'])];
    $pocetMas = (int)$var['maserky'];
    $mdelka = $var['maserky_min'] && (int)$var['maserky_min'] < $delka ? (int)$var['maserky_min'] : $delka;   // jak dlouho jsou potřeba masérky
    for ($i = 0; $i < $dny; $i++) {
        $d = date('Y-m-d', strtotime("$od +$i days"));
        for ($t = $minOd; $t + ($pocetMas ? $mdelka : 0) <= $minDo && $t < $minDo; $t += $krok) {
            $hh = sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
            if ($oknoOd && $hh < $oknoOd) continue;
            if ($oknoDo && $hh > $oknoDo) continue;
            $s = strtotime("$d $hh:00"); $e = $s + $delka * 60;
            if ($s < time()) continue;
            $zacS = "$d $hh:00"; $konS = date('Y-m-d H:i:s', $e);
            if (kapacita_problem($zacS, $konS, (int)$var['wellness_mistnost'] === 1)) continue;
            if ($pocetMas === 0) { $volno[$d][$hh][] = 0; continue; }   // whirlpool/sauna: stačí volná masérna (i o víkendu – So–Ne pouze wellness)
            $me = $s + $mdelka * 60; $mKonS = date('Y-m-d H:i:s', $me);
            $volni = [];
            if ($jenMasernu) {   // hledání podle masérny: stačí volné lůžko, masérka se přidělí až při příchodu; vrací počet volných masérek (−1 = nikdo)
                $pocet = 0;
                foreach ($kandidati as $m) {
                    if (!maserka_pracuje((int)$m['id'], $zacS, $mKonS)) continue;
                    foreach ($obs[(int)$m['id']] ?? [] as [$a, $b]) if ($a < $me && $b > $s) continue 2;
                    $pocet++;
                }
                if ($pocet >= max(1, $pocetMas)) $volno[$d][$hh][] = ['masérna' => $pocet];
                continue;
            }
            foreach ($kandidati as $m) {
                if (!maserka_pracuje((int)$m['id'], $zacS, $mKonS)) continue;
                $kol = false;
                foreach ($obs[(int)$m['id']] ?? [] as [$a, $b]) if ($a < $me && $b > $s) { $kol = true; break; }
                if (!$kol) $volni[] = (int)$m['id'];
            }
            if ($pocetMas >= 2) { if (count($volni) >= 2) $volno[$d][$hh][] = [$volni[0], $volni[1]]; }   // párová: první dvě volné
            else foreach ($volni as $mid) $volno[$d][$hh][] = $mid;
        }
    }
    return $volno;
}

// ---------- Tisk poukazu ----------
/** Tisk poukazu z prohlížeče: originální návrh salonu s vyplněnými políčky (stejně jako PDF). */
function stranka_poukaz_tisk(array $u): void
{
    $p = q1('SELECT * FROM poukazy WHERE id=?', [(int)($_GET['id'] ?? 0)]);
    if (!$p) { http_response_code(404); exit('Poukaz nenalezen.'); }
    try { $css = poukaz_css(); $poukaz = poukaz_html($p); } catch (Throwable $e) { http_response_code(500); exit('Poukaz se nepodařilo připravit: ' . h($e->getMessage())); }
    ?><!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Poukaz <?= h($p['kod']) ?></title>
<style><?= $css ?>
@page{size:A4 portrait;margin:0}
body{margin:0;background:#eee;font:16px/1.4 system-ui,sans-serif;color:#3b2a18}
.top{padding:14px;text-align:center}.top .btn{display:inline-block;margin:4px;padding:14px 22px;border:0;border-radius:10px;background:#a63f13;color:#fff;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}
.top .btn.sv{background:#fff;color:#a63f13;border:1px solid #a63f13}.top p{margin:6px 0 0;font-size:14px;color:#6b5a48}
.pk-list{width:min(210mm,96vw);margin:8px auto 24px;box-shadow:0 6px 24px rgba(0,0,0,.25)}
@media print{body{background:#fff}.top{display:none}.pk-list{width:210mm;margin:0;box-shadow:none}}
</style></head><body>
<div class="top">
  <button class="btn" onclick="print()">🖨 Tisknout</button>
  <a class="btn sv" href="/?r=poukaz_pdf&amp;id=<?= (int)$p['id'] ?>&amp;stahnout=1">⬇ Stáhnout PDF</a>
  <a class="btn sv" href="/?r=poukaz&amp;id=<?= (int)$p['id'] ?>">← Zpět na poukaz</a>
  <p>Tiskne se na A4 bez záhlaví a zápatí. Poukaz má 210 × 100 mm, na papíru zabere horní třetinu a stačí ho vystřihnout.</p>
</div>
<div class="pk-list"><?= $poukaz ?></div>
</body></html><?php
    exit;
}

/** PDF poukazu: originální návrh s vyplněnými políčky (zobrazí se v prohlížeči; s &stahnout=1 se stáhne; s &tisk=1 verze pro tiskárnu). */
function stranka_poukaz_pdf(array $u): void
{
    if (isset($_GET['zaloha'])) {   // záloha všech platných poukazů v jednom PDF (jen správce) – totéž chodí každé ráno e-mailem
        if (!je_admin($u)) { http_response_code(403); exit('Jen pro správce.'); }
        @set_time_limit(300);
        try { $pdf = poukazy_zaloha_pdf(poukazy_zaloha_seznam()); } catch (Throwable $e) { http_response_code(500); exit('Zálohu se nepodařilo vytvořit: ' . h($e->getMessage())); }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="zaloha-poukazu-' . date('Y-m-d') . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store');
        echo $pdf;
        exit;
    }
    $p = q1('SELECT * FROM poukazy WHERE id=?', [(int)($_GET['id'] ?? 0)]);
    if (!$p) { http_response_code(404); exit('Poukaz nenalezen.'); }
    $tisk = isset($_GET['tisk']) && je_admin($u);   // &tisk=1 = verze pro tiskárnu (spadávka 3 mm, ořezové značky), jen správce
    try { $pdf = poukaz_pdf($p, $tisk); } catch (Throwable $e) { http_response_code(500); exit('PDF poukazu se nepodařilo vytvořit: ' . h($e->getMessage())); }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (isset($_GET['stahnout']) ? 'attachment' : 'inline') . '; filename="' . poukaz_soubor($p, $tisk) . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit;
}
