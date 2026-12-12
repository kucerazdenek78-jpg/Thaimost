<?php
// Hodnocení přístupu recepce na tabletu u vchodu (smajlíky v thajském stylu).
//  - /?r=tablet&t=<token>  … obrazovka pro tablet, bez přihlášení, chráněná tajným odkazem (token v nastavení). Adresa je
//    záměrně stejná jako u tabletů v masérnách, aby ji přijala aplikace „Thai Most Tablet“ (ta bere jen odkazy s r=tablet);
//    podle tokenu se pozná, že jde o hodnocení recepce. Funguje i starší /?r=recepce_kiosk&t=<token>.
//  - /?r=recepce_hodnoceni        … přehled ve Správě (admin a hlavní pracovník)
// Každé klepnutí se uloží se známkou 1–4 a datem a časem. Tabulka se založí sama při prvním použití.

const RH_ZNAMKY = [4 => 'Výborný', 3 => 'Dobrý', 2 => 'Slabší', 1 => 'Špatný'];
const RH_ZNAMKY_EN = [4 => 'Excellent', 3 => 'Good', 2 => 'Poor', 1 => 'Bad'];
const RH_BARVY = [4 => '#2e7d4f', 3 => '#8fb04a', 2 => '#e0983a', 1 => '#c0392b'];

function rh_db(): void
{
    static $hotovo = false;
    if ($hotovo) return;
    q("CREATE TABLE IF NOT EXISTS hodnoceni_recepce (id INTEGER PRIMARY KEY, znamka INTEGER NOT NULL, cas TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
    q('CREATE INDEX IF NOT EXISTS hodnoceni_recepce_cas ON hodnoceni_recepce(cas)');
    $hotovo = true;
}

function rh_token(bool $novy = false): string
{
    $t = (string)(q1("SELECT hodnota FROM nastaveni WHERE klic='recepce_kiosk_token'")['hodnota'] ?? '');
    if ($t === '' || $novy) {
        $t = bin2hex(random_bytes(12));
        q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['recepce_kiosk_token', $t]);
    }
    return $t;
}

/** Je to platný odkaz tabletu u vchodu? (jen čte, nic nezakládá – volá se i u odkazů tabletů v masérnách) */
function rh_je_token(string $t): bool
{
    if ($t === '') return false;
    try { $ulozeny = (string)(q1("SELECT hodnota FROM nastaveni WHERE klic='recepce_kiosk_token'")['hodnota'] ?? ''); } catch (Throwable $e) { return false; }
    return $ulozeny !== '' && hash_equals($ulozeny, $t);
}

/** Smajlík v thajském stylu: zlatá tvář s lotosovým poupětem, výraz podle známky 1–4. */
function rh_tvar(int $z): string
{
    $b = RH_BARVY[$z];
    $oci = [
        4 => '<path d="M33 52q8-9 16 0M71 52q8-9 16 0" fill="none" stroke="#5a3b1a" stroke-width="4" stroke-linecap="round"/>',
        3 => '<path d="M34 52q7-6 14 0M72 52q7-6 14 0" fill="none" stroke="#5a3b1a" stroke-width="4" stroke-linecap="round"/>',
        2 => '<circle cx="41" cy="52" r="4" fill="#5a3b1a"/><circle cx="79" cy="52" r="4" fill="#5a3b1a"/>',
        1 => '<circle cx="41" cy="54" r="4" fill="#5a3b1a"/><circle cx="79" cy="54" r="4" fill="#5a3b1a"/><path d="M32 44l16 5M88 44l-16 5" stroke="#5a3b1a" stroke-width="4" stroke-linecap="round"/>',
    ][$z];
    $usta = [
        4 => '<path d="M38 70q22 24 44 0z" fill="#fff" stroke="#5a3b1a" stroke-width="4" stroke-linejoin="round"/>',
        3 => '<path d="M42 72q18 13 36 0" fill="none" stroke="#5a3b1a" stroke-width="4" stroke-linecap="round"/>',
        2 => '<path d="M44 78h32" stroke="#5a3b1a" stroke-width="4" stroke-linecap="round"/>',
        1 => '<path d="M42 83q18-15 36 0" fill="none" stroke="#5a3b1a" stroke-width="4" stroke-linecap="round"/>',
    ][$z];
    $tvare = $z >= 3 ? '<circle cx="30" cy="66" r="6" fill="#e9967a" opacity=".55"/><circle cx="90" cy="66" r="6" fill="#e9967a" opacity=".55"/>' : '';
    return '<svg viewBox="0 0 120 128" aria-hidden="true">'
        // lotosové poupě nad tváří
        . '<path d="M60 2c-9 9-9 19 0 26c9-7 9-17 0-26z" fill="#e7b24a" stroke="#b07a3a" stroke-width="2"/>'
        . '<path d="M44 14c-3 9 2 15 12 16c0-9-4-14-12-16zM76 14c3 9-2 15-12 16c0-9 4-14 12-16z" fill="#f0c766" stroke="#b07a3a" stroke-width="2"/>'
        // prodloužené uši
        . '<ellipse cx="13" cy="66" rx="8" ry="17" fill="#f3cf7c" stroke="#b07a3a" stroke-width="2"/><ellipse cx="107" cy="66" rx="8" ry="17" fill="#f3cf7c" stroke="#b07a3a" stroke-width="2"/>'
        // tvář s barevným lemem podle známky
        . '<circle cx="60" cy="68" r="48" fill="#f7d98b" stroke="' . $b . '" stroke-width="6"/>'
        . $tvare . $oci . $usta . '</svg>';
}

/** Obrazovka pro tablet u vchodu. */
function stranka_recepce_kiosk(): void
{
    if (!rh_je_token((string)($_GET['t'] ?? ''))) { http_response_code(403); exit('Neplatný odkaz. Aktuální odkaz pro tablet je ve Správě → Hodnocení recepce.'); }
    rh_db();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        $d = json_decode((string)file_get_contents('php://input'), true);
        $z = (int)($d['z'] ?? 0);
        if (!isset(RH_ZNAMKY[$z])) { http_response_code(400); echo '{"ok":false}'; exit; }
        // čas klepnutí posílá tablet jen při dodatečném odeslání (výpadek Wi-Fi); bere se, jen když je za posledních 24 h
        $cas = date('Y-m-d H:i:s');
        $kdy = (int)($d['kdy'] ?? 0);
        if ($kdy > time() - 86400 && $kdy <= time()) $cas = date('Y-m-d H:i:s', $kdy);
        // ochrana proti opakovanému ťukání: další hodnocení nejdřív 2 s po předchozím
        $posl = q1('SELECT cas FROM hodnoceni_recepce ORDER BY id DESC LIMIT 1');
        if (!$posl || abs(strtotime($cas) - strtotime((string)$posl['cas'])) >= 2) q('INSERT INTO hodnoceni_recepce(znamka,cas) VALUES(?,?)', [$z, $cas]);
        echo '{"ok":true}';
        exit;
    }
    header('Cache-Control: no-store');
    ?><!doctype html>
<html lang="cs"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, user-scalable=no">
<meta name="robots" content="noindex, nofollow">
<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">
<meta name="theme-color" content="#6b4a2b">
<title>Thai Most – hodnocení recepce</title>
<style>
  *{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
  html,body{height:100%;margin:0}
  body{font:18px/1.4 -apple-system,"Segoe UI",Roboto,sans-serif;color:#2b2520;background:radial-gradient(ellipse at top,#fbf3e2 0,#f1e4cc 60%,#e6d3b1 100%);
       display:flex;flex-direction:column;align-items:center;justify-content:center;padding:3vh 3vw;user-select:none;-webkit-user-select:none;overflow:hidden}
  .znak{color:#b07a3a;letter-spacing:.35em;text-transform:uppercase;font-size:clamp(.8rem,1.6vw,1.1rem);font-weight:700}
  h1{font-family:Georgia,"Times New Roman",serif;font-weight:400;font-size:clamp(1.6rem,4.6vw,3.4rem);margin:.25em 0 .1em;text-align:center;color:#5a3b1a}
  .en{color:#7d7067;font-size:clamp(1rem,2.2vw,1.5rem);margin:0 0 3vh;text-align:center}
  .volby{display:grid;grid-template-columns:repeat(4,1fr);gap:2.2vw;width:100%;max-width:1200px}
  .volba{font:inherit;color:inherit;cursor:pointer;background:#fffdf8;border:2px solid #e4d2b0;border-radius:28px;padding:2.2vh 1vw 1.8vh;display:flex;flex-direction:column;align-items:center;
         box-shadow:0 8px 22px rgba(107,74,43,.16);transition:transform .12s, box-shadow .12s}
  .volba:active{transform:scale(.94);box-shadow:0 3px 8px rgba(107,74,43,.2)}
  .volba svg{width:min(19vw,30vh);height:auto;display:block}
  .volba b{font-size:clamp(1.05rem,2.5vw,1.9rem);margin-top:.5em}
  .volba span{color:#7d7067;font-size:clamp(.8rem,1.5vw,1.1rem)}
  .ornament{color:#b07a3a;font-size:clamp(1.2rem,2.4vw,1.8rem);margin-top:3vh;letter-spacing:.6em}
  @media (orientation:portrait){.volby{grid-template-columns:repeat(2,1fr);gap:3vw;max-width:760px}.volba svg{width:min(34vw,22vh)}}
  .dik{position:fixed;inset:0;background:radial-gradient(ellipse at center,#fbf3e2 0,#ecd9b4 100%);display:none;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:5vw}
  .dik.ukaz{display:flex;animation:dik .35s ease-out}
  .dik .ruce{font-size:clamp(4rem,14vw,9rem);line-height:1}
  .dik h2{font-family:Georgia,"Times New Roman",serif;font-weight:400;font-size:clamp(2rem,7vw,5rem);margin:.2em 0 .1em;color:#5a3b1a}
  .dik p{font-size:clamp(1.1rem,3vw,2rem);color:#7d7067;margin:.2em 0}
  .dik .th{color:#b07a3a;font-size:clamp(1.3rem,3.6vw,2.4rem)}
  @keyframes dik{from{opacity:0;transform:scale(.96)}to{opacity:1;transform:none}}
</style></head>
<body>
  <div class="znak">Thai Most</div>
  <h1>Jak jste byli spokojeni s&nbsp;přístupem recepce?</h1>
  <p class="en">How satisfied were you with our reception?</p>
  <div class="volby">
    <?php foreach (RH_ZNAMKY as $z => $nazev): ?>
      <button class="volba" type="button" data-z="<?= $z ?>"><?= rh_tvar($z) ?><b><?= h($nazev) ?></b><span><?= h(RH_ZNAMKY_EN[$z]) ?></span></button>
    <?php endforeach ?>
  </div>
  <div class="ornament">❁ ❁ ❁</div>
  <div class="dik" id="dik"><div class="ruce">🙏</div><h2>Děkujeme!</h2><p class="th">ขอบคุณค่ะ · Thank you</p><p>Vaše hodnocení nám pomáhá být lepší.</p></div>
<script>
(function(){
  var dik=document.getElementById('dik'), zamek=false, K='rhFronta';
  function fronta(v){ try{ if(v===undefined) return JSON.parse(localStorage.getItem(K)||'[]'); localStorage.setItem(K, JSON.stringify(v)); }catch(e){ return []; } }
  function posli(o){ return fetch(location.href,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(o)}).then(function(r){ if(!r.ok) throw 0; }); }
  // neodeslaná hodnocení (výpadek Wi-Fi) se pošlou dodatečně i s původním časem klepnutí
  function dohnat(){ var f=fronta(); if(!f.length) return; var o=f[0]; posli(o).then(function(){ var g=fronta(); g.shift(); fronta(g); setTimeout(dohnat, 2100); }).catch(function(){}); }
  document.querySelectorAll('.volba').forEach(function(b){ b.addEventListener('click', function(){
    if(zamek) return; zamek=true;
    var o={z:+b.dataset.z};
    posli(o).catch(function(){ o.kdy=Math.floor(Date.now()/1000); var f=fronta(); f.push(o); fronta(f.slice(-200)); });
    dik.classList.add('ukaz');
    setTimeout(function(){ dik.classList.remove('ukaz'); zamek=false; }, 3500);
  }); });
  setInterval(dohnat, 30000); dohnat();
  // tablet nemá zhasínat
  function bdi(){ try{ if('wakeLock' in navigator) navigator.wakeLock.request('screen').catch(function(){}); }catch(e){} }
  bdi(); document.addEventListener('visibilitychange', function(){ if(document.visibilityState==='visible') bdi(); });
  document.addEventListener('contextmenu', function(e){ e.preventDefault(); });
})();
</script>
</body></html><?php
}

/** Kdo měl podle plánu směn v daný okamžik službu (schválené směny) – jména oddělená čárkou. */
function rh_na_smene(string $cas): string
{
    try {
        $r = q("SELECT u.jmeno FROM smeny s JOIN uzivatele u ON u.id=s.uzivatel_id
                WHERE s.stav='schvaleno' AND s.datum=? AND s.od<=? AND s.do_>? ORDER BY u.jmeno", [substr($cas, 0, 10), substr($cas, 11, 5), substr($cas, 11, 5)])->fetchAll(PDO::FETCH_COLUMN);
        return implode(', ', $r);
    } catch (Throwable $e) { return ''; }
}

/** Souhrn za období: počet, průměr, podíl spokojených (známka 3–4), počty po známkách. */
function rh_souhrn(string $od, ?string $do = null): array
{
    $p = [$od]; $kde = 'cas >= ?';
    if ($do !== null) { $kde .= ' AND cas < ?'; $p[] = $do; }
    $po = array_fill_keys([4, 3, 2, 1], 0);
    foreach (q("SELECT znamka, COUNT(*) AS n FROM hodnoceni_recepce WHERE $kde GROUP BY znamka", $p)->fetchAll() as $r) $po[(int)$r['znamka']] = (int)$r['n'];
    $n = array_sum($po);
    return ['n' => $n, 'po' => $po, 'prumer' => $n ? ($po[4] * 4 + $po[3] * 3 + $po[2] * 2 + $po[1]) / $n : 0, 'spok' => $n ? round(($po[4] + $po[3]) / $n * 100) : 0];
}

function rh_dlazdice(string $nazev, array $s): string
{
    $pruh = '';
    if ($s['n']) foreach ($s['po'] as $z => $n) if ($n) $pruh .= '<i style="flex:' . $n . ';background:' . RH_BARVY[$z] . '" title="' . h(RH_ZNAMKY[$z] . ': ' . $n) . '"></i>';
    return '<div class="rh-dl"><span class="rh-n">' . h($nazev) . '</span><b>' . ($s['n'] ? $s['spok'] . ' % spokojených' : 'bez hodnocení') . '</b>'
        . '<span class="muted small">' . $s['n'] . ' hodnocení' . ($s['n'] ? ' · průměr ' . number_format($s['prumer'], 2, ',', '') . ' ze 4' : '') . '</span>'
        . ($pruh !== '' ? '<div class="rh-pruh">' . $pruh . '</div>' : '') . '</div>';
}

/** Přehled ve Správě. */
function stranka_recepce_hodnoceni(array $u): void
{
    vyzaduj_tym();
    rh_db();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $akce = (string)($_POST['akce'] ?? '');
        if ($akce === 'novy_odkaz' && je_admin($u)) { rh_token(true); zapis_log('recepce_kiosk', 'nový odkaz pro tablet'); flash('Nový odkaz pro tablet je vytvořený. Starý přestal platit – na tabletu otevřete nový.'); }
        if ($akce === 'smazat' && je_admin($u)) { q('DELETE FROM hodnoceni_recepce WHERE id=?', [(int)($_POST['id'] ?? 0)]); zapis_log('recepce_hodnoceni', 'smazáno hodnocení #' . (int)($_POST['id'] ?? 0)); flash('Hodnocení smazáno.'); }
        presmeruj('/?r=recepce_hodnoceni' . (isset($_GET['d']) ? '&d=' . (int)$_GET['d'] : ''));
    }
    $dni = (int)($_GET['d'] ?? 30);
    if (!in_array($dni, [7, 30, 90], true)) $dni = 30;
    $od = date('Y-m-d 00:00:00', strtotime('-' . ($dni - 1) . ' days'));
    $dnes = rh_souhrn(date('Y-m-d 00:00:00'));
    $tyden = rh_souhrn(date('Y-m-d 00:00:00', strtotime('-6 days')));
    $obd = rh_souhrn($od);
    $celkem = rh_souhrn('0000');

    // po dnech
    $poDnech = [];
    foreach (q("SELECT substr(cas,1,10) AS d, znamka, COUNT(*) AS n FROM hodnoceni_recepce WHERE cas >= ? GROUP BY d, znamka", [$od])->fetchAll() as $r) $poDnech[$r['d']][(int)$r['znamka']] = (int)$r['n'];
    // po dnech v týdnu a po hodinách
    $dnyT = []; $hod = [];
    foreach (q("SELECT strftime('%w',cas) AS w, strftime('%H',cas) AS h, znamka, COUNT(*) AS n FROM hodnoceni_recepce WHERE cas >= ? GROUP BY w, h, znamka", [$od])->fetchAll() as $r) {
        foreach ([['dnyT', (int)$r['w']], ['hod', (int)$r['h']]] as [$kam, $k]) {
            ${$kam}[$k]['n'] = (${$kam}[$k]['n'] ?? 0) + (int)$r['n'];
            ${$kam}[$k]['s'] = (${$kam}[$k]['s'] ?? 0) + (int)$r['n'] * (int)$r['znamka'];
            ${$kam}[$k]['ok'] = (${$kam}[$k]['ok'] ?? 0) + ((int)$r['znamka'] >= 3 ? (int)$r['n'] : 0);
        }
    }
    $posledni = q('SELECT * FROM hodnoceni_recepce ORDER BY cas DESC, id DESC LIMIT 100')->fetchAll();
    // podle recepční: každé hodnocení se přičte té, kdo měla v tu chvíli schválenou směnu (když jich bylo víc, každé z nich)
    $smenyObd = [];
    try {
        foreach (q("SELECT s.datum, s.od, s.do_, u.jmeno FROM smeny s JOIN uzivatele u ON u.id=s.uzivatel_id WHERE s.stav='schvaleno' AND s.datum >= ?", [substr($od, 0, 10)])->fetchAll() as $sm) $smenyObd[$sm['datum']][] = $sm;
    } catch (Throwable $e) {}
    $poRec = [];
    foreach (q('SELECT znamka, cas FROM hodnoceni_recepce WHERE cas >= ?', [$od])->fetchAll() as $r) {
        $hm = substr((string)$r['cas'], 11, 5); $kdoTam = [];
        foreach ($smenyObd[substr((string)$r['cas'], 0, 10)] ?? [] as $sm) if ($sm['od'] <= $hm && $sm['do_'] > $hm) $kdoTam[$sm['jmeno']] = true;
        foreach (array_keys($kdoTam ?: ['— bez směny v plánu' => true]) as $jm) {
            $poRec[$jm] ??= ['n' => 0, 's' => 0, 'ok' => 0, 'po' => [4 => 0, 3 => 0, 2 => 0, 1 => 0]];
            $poRec[$jm]['n']++; $poRec[$jm]['s'] += (int)$r['znamka']; $poRec[$jm]['ok'] += (int)$r['znamka'] >= 3 ? 1 : 0; $poRec[$jm]['po'][(int)$r['znamka']]++;
        }
    }
    uksort($poRec, fn($a, $b) => [str_starts_with($a, '—'), $a] <=> [str_starts_with($b, '—'), $b]);
    $odkaz = rtrim(cfg()['url'] ?? '', '/') . '/?r=tablet&t=' . rh_token();
    $apk = 'https://github.com/kucerazdenek78-jpg/thaimost/releases/latest/download/thai-most-tablet.apk';

    hlavicka('Hodnocení recepce', 'recepce_hodnoceni'); ?>
    <style>
      .rh-dlazdice{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-bottom:14px}
      .rh-dl{background:var(--pap);border:1px solid var(--bd);border-radius:10px;padding:14px}
      .rh-dl .rh-n{display:block;font-size:.82rem;color:var(--mut)}.rh-dl b{display:block;font-size:1.3rem;line-height:1.3}
      .rh-pruh{display:flex;height:8px;border-radius:4px;overflow:hidden;margin-top:8px;gap:1px}
      .rh-graf{width:100%;height:auto;display:block}
      .rh-leg{margin:4px 0 0;font-size:.82rem;color:var(--mut)}.rh-leg span{margin-right:14px;white-space:nowrap}.rh-leg i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:5px;vertical-align:-1px}
      .rh-zn{display:inline-block;padding:1px 9px;border-radius:999px;color:#fff;font-weight:600;font-size:.82rem}
      .rh-dva{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px}
      .rh-qr{width:150px;height:150px;flex:none}.rh-kiosk{display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap}
      .rh-kiosk input{width:100%;font-size:.85rem}
      .rh-ukazka{display:flex;gap:10px}.rh-ukazka svg{width:54px;height:auto}
    </style>
    <div class="cal-nav">
      <h1>😊 Hodnocení recepce</h1>
      <span class="grow"></span>
      <?php foreach ([7 => '7 dní', 30 => '30 dní', 90 => '90 dní'] as $k => $t): ?>
        <a class="btn<?= $dni === $k ? ' primary' : '' ?>" href="/?r=recepce_hodnoceni&amp;d=<?= $k ?>"><?= $t ?></a>
      <?php endforeach ?>
    </div>
    <p class="muted small">Hodnocení z tabletu u vchodu. Každé klepnutí na smajlík se uloží s datem a časem. „Spokojení“ jsou známky Výborný a Dobrý.</p>

    <div class="rh-dlazdice">
      <?= rh_dlazdice('Dnes', $dnes) ?>
      <?= rh_dlazdice('Posledních 7 dní', $tyden) ?>
      <?= rh_dlazdice("Posledních $dni dní", $obd) ?>
      <?= rh_dlazdice('Celkem od začátku', $celkem) ?>
    </div>

    <section class="card">
      <h2>Po dnech (posledních <?= $dni ?> dní)</h2>
      <?php
      $max = 0; $dny = [];
      for ($i = $dni - 1; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $dny[] = $d; $max = max($max, array_sum($poDnech[$d] ?? [])); }
      if ($max === 0): ?><p class="muted">Za toto období zatím žádné hodnocení.</p><?php else:
        $W = 720; $H = 200; $B = 26; $T = 16; $krok = ($W - 16) / count($dny); $sir = max(2, min(30, $krok * 0.7)); $vys = $H - $B - $T;
        $kazdy = (int)ceil(count($dny) / 15);
        echo '<svg class="rh-graf" viewBox="0 0 ' . $W . ' ' . $H . '" role="img"><line x1="8" y1="' . ($H - $B) . '" x2="' . ($W - 8) . '" y2="' . ($H - $B) . '" stroke="#e4d9cc"/>';
        foreach ($dny as $i => $d) {
            $x = 8 + $i * $krok + ($krok - $sir) / 2; $y = $H - $B; $sum = 0;
            foreach ([1, 2, 3, 4] as $z) { $n = $poDnech[$d][$z] ?? 0; if (!$n) continue; $hh = $n / $max * $vys; $y -= $hh; $sum += $n;
                echo '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($sir, 1) . '" height="' . round($hh, 1) . '" fill="' . RH_BARVY[$z] . '"><title>' . h(date('j. n.', strtotime($d)) . ' – ' . RH_ZNAMKY[$z] . ': ' . $n) . '</title></rect>'; }
            if ($sum && $dni <= 30) echo '<text x="' . round($x + $sir / 2, 1) . '" y="' . round($y - 4, 1) . '" text-anchor="middle" font-size="10" fill="#2b2520">' . $sum . '</text>';
            if ($i % $kazdy === 0 || $i === count($dny) - 1) echo '<text x="' . round($x + $sir / 2, 1) . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="10" fill="#7d7067">' . date('j. n.', strtotime($d)) . '</text>';
        }
        echo '</svg><p class="rh-leg">';
        foreach (RH_ZNAMKY as $z => $nz) echo '<span><i style="background:' . RH_BARVY[$z] . '"></i>' . h($nz) . ' (' . $obd['po'][$z] . ')</span>';
        echo '</p>';
      endif ?>
    </section>

    <section class="card">
      <h2>Podle recepční (posledních <?= $dni ?> dní)</h2>
      <?php if (!$poRec): ?><p class="muted">Za toto období zatím žádné hodnocení.</p><?php else: ?>
      <table class="tbl"><tr><th>Recepční</th><th>Hodnocení</th><th>Spokojených</th><th>Průměr</th><?php foreach (RH_ZNAMKY as $nz): ?><th><?= h($nz) ?></th><?php endforeach ?></tr>
        <?php foreach ($poRec as $jm => $x): ?>
          <tr><td><b><?= h($jm) ?></b></td><td><?= $x['n'] ?></td><td><?= round($x['ok'] / $x['n'] * 100) ?> %</td><td><?= number_format($x['s'] / $x['n'], 2, ',', '') ?></td>
            <?php foreach (RH_ZNAMKY as $z => $nz): ?><td><?= $x['po'][$z] ?></td><?php endforeach ?></tr>
        <?php endforeach ?>
      </table>
      <?php endif ?>
      <p class="muted small">Jméno se bere ze schválených směn (Správa → Směny) podle času hodnocení. Na tabletu se jména neukazují. Když měly v tu chvíli směnu dvě recepční, hodnocení se počítá oběma. Hodnocení mimo naplánované směny jsou v řádku „bez směny v plánu“.</p>
    </section>

    <div class="rh-dva">
      <section class="card">
        <h2>Podle dne v týdnu</h2>
        <table class="tbl"><tr><th>Den</th><th>Hodnocení</th><th>Spokojených</th><th>Průměr</th></tr>
          <?php foreach ([1 => 'pondělí', 2 => 'úterý', 3 => 'středa', 4 => 'čtvrtek', 5 => 'pátek', 6 => 'sobota', 0 => 'neděle'] as $w => $nz): $x = $dnyT[$w] ?? null; ?>
            <tr><td><?= $nz ?></td><td><?= $x ? $x['n'] : 0 ?></td><td><?= $x ? round($x['ok'] / $x['n'] * 100) . ' %' : '—' ?></td><td><?= $x ? number_format($x['s'] / $x['n'], 2, ',', '') : '—' ?></td></tr>
          <?php endforeach ?>
        </table>
      </section>
      <section class="card">
        <h2>Podle hodiny</h2>
        <?php ksort($hod); if (!$hod): ?><p class="muted">Zatím žádné hodnocení.</p><?php else: ?>
        <table class="tbl"><tr><th>Hodina</th><th>Hodnocení</th><th>Spokojených</th><th>Průměr</th></tr>
          <?php foreach ($hod as $hh => $x): ?>
            <tr><td><?= $hh ?>–<?= $hh + 1 ?> h</td><td><?= $x['n'] ?></td><td><?= round($x['ok'] / $x['n'] * 100) ?> %</td><td><?= number_format($x['s'] / $x['n'], 2, ',', '') ?></td></tr>
          <?php endforeach ?>
        </table>
        <?php endif ?>
      </section>
    </div>

    <section class="card">
      <h2>Posledních 100 hodnocení</h2>
      <?php if (!$posledni): ?><p class="muted">Zatím žádné hodnocení.</p><?php else: ?>
      <table class="tbl"><tr><th>Datum a čas</th><th>Hodnocení</th><th>Recepční (podle směny)</th><?php if (je_admin($u)): ?><th></th><?php endif ?></tr>
        <?php foreach ($posledni as $r): ?>
          <tr><td><?= h(datum_cz($r['cas'])) ?>:<?= h(substr((string)$r['cas'], 17, 2)) ?></td>
            <td><span class="rh-zn" style="background:<?= RH_BARVY[(int)$r['znamka']] ?? '#888' ?>"><?= h(RH_ZNAMKY[(int)$r['znamka']] ?? '?') ?></span></td>
            <td><?= h(rh_na_smene((string)$r['cas']) ?: '—') ?></td>
            <?php if (je_admin($u)): ?><td style="text-align:right"><form method="post" style="display:inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="smazat"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn small" data-confirm="Smazat toto hodnocení (např. zkušební klepnutí)?">Smazat</button></form></td><?php endif ?>
          </tr>
        <?php endforeach ?>
      </table>
      <?php endif ?>
    </section>

    <section class="card">
      <h2>📱 Tablet u vchodu</h2>
      <div class="rh-kiosk">
        <div class="rh-qr" id="rhQr" data-qr="<?= h($odkaz) ?>"></div>
        <div style="flex:1;min-width:240px">
          <p style="margin-top:0"><b>S aplikací (stejná jako na tabletech v masérnách):</b></p>
          <ol style="margin:.2em 0 .8em;padding-left:1.3em">
            <li>Na tabletu nainstalujte aplikaci <a href="<?= h($apk) ?>">Thai Most Tablet (APK)</a> – stejný odkaz i s QR kódem je v Tým → Masérny a tablety.</li>
            <li>Fotoaparátem tabletu naskenujte tento QR kód a zvolte otevření v aplikaci <b>Thai Most Tablet</b>.</li>
            <li>Aplikace si odkaz zapamatuje, běží na celou obrazovku, nezhasíná a po zapnutí naběhne sama.</li>
          </ol>
          <p><b>Bez aplikace:</b> stejný odkaz otevřete v prohlížeči tabletu a nechte stránku otevřenou. Přihlášení není potřeba.</p>
          <input readonly value="<?= h($odkaz) ?>" onclick="this.select()">
          <p><a class="btn" href="<?= h($odkaz) ?>" target="_blank" rel="noopener">Otevřít obrazovku hodnocení →</a></p>
          <div class="rh-ukazka"><?php foreach (RH_ZNAMKY as $z => $nz) echo rh_tvar($z); ?></div>
          <p class="muted small">Odkaz je tajný – kdo ho zná, může hodnotit. Po hodnocení se 3,5 s ukáže poděkování a obrazovka se vrátí. Když vypadne Wi-Fi, tablet si hodnocení zapamatuje a odešle je později i s časem klepnutí.</p>
          <?php if (je_admin($u)): ?><form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="novy_odkaz"><button class="btn small" data-confirm="Vytvořit nový odkaz? Starý přestane platit a na tabletu bude potřeba otevřít nový.">Vytvořit nový odkaz</button></form><?php endif ?>
        </div>
      </div>
    </section>
    <script src="/qrcode.js"></script>
    <script>(function(){var e=document.getElementById('rhQr');try{var q=qrcode(0,'M');q.addData(e.dataset.qr);q.make();e.innerHTML=q.createSvgTag({cellSize:4,margin:2,scalable:true});}catch(x){}})();</script>
    <?php paticka();
}
