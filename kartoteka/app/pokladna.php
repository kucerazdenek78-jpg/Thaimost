<?php
// Správa → 💵 Pokladna: přehled přijatých peněz (z evidence plateb v app/eet.php) – kolik, jak, kdo přijal a kdo masíroval.
// Jen čtení. Uplatněné poukazy se ukazují zvlášť: nejsou to nové peníze, zaplatily se už při koupi poukazu.

/** Období z adresy: [od, do (včetně), klíč]. */
function pokladna_obdobi(): array
{
    $dnes = date('Y-m-d'); $k = (string)($_GET['o'] ?? 'dnes');
    $dt = fn($v) => preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)$v) && strtotime((string)$v) ? (string)$v : null;
    switch ($k) {
        case 'vcera': $d = date('Y-m-d', strtotime('-1 day')); return [$d, $d, $k];
        case 'tyden': return [date('Y-m-d', strtotime('monday this week')), $dnes, $k];
        case 'mesic': return [date('Y-m-01'), $dnes, $k];
        case 'minuly': return [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month')), $k];
        case 'vlastni': $a = $dt($_GET['od'] ?? '') ?? $dnes; $b = $dt($_GET['do'] ?? '') ?? $a; return $a <= $b ? [$a, $b, $k] : [$b, $a, $k];
    }
    return [$dnes, $dnes, 'dnes'];
}

/** Řádky pokladny za období: přijaté platby (i storna) a uplatněné poukazy, seřazené podle času. */
function pokladna_radky(string $od, string $do, string $prostredi): array
{
    eet_tabulky();
    $kon = date('Y-m-d', strtotime("$do +1 day"));
    $spol = "z.jmeno AS z_jmeno, z.prijmeni AS z_prijmeni, r.maserka_id, r.maserka2_id, m.jmeno AS mas1, m2.jmeno AS mas2, r.zacatek, TRIM(COALESCE(s.nazev,'')||' '||COALESCE(v.popis,'')) AS sluzba, p.kod, p.objednal_jmeno";
    $join = 'LEFT JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id
             LEFT JOIN maserky m ON m.id=r.maserka_id LEFT JOIN maserky m2 ON m2.id=r.maserka2_id';
    // platby: storno patří k druhu původní platby; odmítnuté Finanční správou jsou přijaté peníze taky (jen čekají na opravu)
    $pl = q("SELECT 'platba' AS druh, t.id AS eet_id, t.cas, COALESCE(o.typ,t.typ) AS typ, t.typ='storno' AS storno, t.zpusob, t.castka, t.kdo, t.stav, t.rezervace_id, t.poukaz_id, $spol
        FROM eet_trzby t LEFT JOIN eet_trzby o ON o.id=t.storno_id LEFT JOIN rezervace r ON r.id=t.rezervace_id $join LEFT JOIN poukazy p ON p.id=t.poukaz_id
        WHERE t.prostredi=? AND t.cas>=? AND t.cas<? AND COALESCE(o.typ,t.typ)<>'poukaz_cerpani'", [$prostredi, $od, $kon])->fetchAll();
    $po = q("SELECT 'poukaz' AS druh, NULL AS eet_id, pp.cas, 'poukaz' AS typ, 0 AS storno, 'poukaz' AS zpusob, -pp.castka AS castka, pp.kdo, '' AS stav, pp.rezervace_id, pp.poukaz_id, $spol
        FROM poukaz_pohyby pp JOIN poukazy p ON p.id=pp.poukaz_id LEFT JOIN rezervace r ON r.id=pp.rezervace_id $join
        WHERE p.zdroj<>'vzor' AND COALESCE(p.platba,'')<>'darek' AND pp.castka<>0 AND pp.cas>=? AND pp.cas<?", [$od, $kon])->fetchAll();
    $o = array_merge($pl, $po);
    usort($o, fn($a, $b) => strcmp($a['cas'], $b['cas']));
    return $o;
}

/** Součty: celkem, podle toho, kdo přijal, podle masérky a po dnech. */
function pokladna_soucty(array $radky): array
{
    $nula = ['hotove' => 0, 'qr' => 0, 'sek' => 0, 'poukaz' => 0, 'ks' => 0, 'storno' => 0];
    $s = ['celkem' => $nula, 'kdo' => [], 'dny' => [], 'maserky' => [], 'masaze' => 0, 'poukazy' => 0];
    $mas = [];   // masérka → [rezervace => částka]
    foreach ($radky as $r) {
        $c = (int)$r['castka']; $zp = isset($nula[$r['zpusob']]) && $r['zpusob'] !== 'ks' ? $r['zpusob'] : 'hotove'; $den = substr($r['cas'], 0, 10);
        $kdo = trim((string)$r['kdo']) !== '' && $r['kdo'] !== 'web' ? $r['kdo'] : 'neurčeno';
        $cile = [&$s['celkem']];
        if (!isset($s['dny'][$den])) $s['dny'][$den] = $nula;
        $cile[] = &$s['dny'][$den];
        if ($r['druh'] === 'platba') { if (!isset($s['kdo'][$kdo])) $s['kdo'][$kdo] = $nula; $cile[] = &$s['kdo'][$kdo]; }
        foreach ($cile as &$x) { $x[$zp] += $c; if ($r['storno']) $x['storno'] += $c; elseif ($r['druh'] === 'platba') $x['ks']++; }
        unset($x, $cile);
        if ($r['typ'] === 'poukaz_prodej') { $s['poukazy'] += $c; continue; }
        $s['masaze'] += $c;
        if (!$r['rezervace_id']) continue;   // poukaz uplatněný bez rezervace – nevíme, kdo masíroval
        $lide = array_values(array_filter([$r['mas1'], $r['mas2']])) ?: ['masérka nezadaná'];
        foreach ($lide as $i => $j) {
            $dil = intdiv($c, count($lide)) + ($i === 0 ? $c - intdiv($c, count($lide)) * count($lide) : 0);   // dvě masérky = napůl
            $mas[$j] ??= ['penize' => 0, 'poukaz' => 0, 'rez' => []];
            $mas[$j][$r['druh'] === 'platba' ? 'penize' : 'poukaz'] += $dil;
            $mas[$j]['rez'][$r['rezervace_id']] = ($mas[$j]['rez'][$r['rezervace_id']] ?? 0) + $dil;
        }
    }
    foreach ($mas as $j => $m) $s['maserky'][$j] = ['penize' => $m['penize'], 'poukaz' => $m['poukaz'], 'ks' => count(array_filter($m['rez'], fn($c) => $c > 0))];
    $suma = fn($x) => $x['hotove'] + $x['qr'] + $x['sek'];
    uasort($s['kdo'], fn($a, $b) => $suma($b) <=> $suma($a));
    uasort($s['maserky'], fn($a, $b) => $b['penize'] + $b['poukaz'] <=> $a['penize'] + $a['poukaz']);
    krsort($s['dny']);
    return $s;
}

/** Proběhlé masáže, u kterých není zapsaná platba (od první platby v pokladně, aby nevyskakovaly staré). */
function pokladna_bez_platby(string $od, string $do, string $prostredi): array
{
    $prvni = (string)qv('SELECT MIN(cas) FROM eet_trzby WHERE prostredi=?', [$prostredi]);
    if ($prvni === '') return [];
    $od = max($od, substr($prvni, 0, 10));
    $rows = q("SELECT r.id, r.zacatek, r.cena, r.platba, z.jmeno, z.prijmeni, z.telefon, m.jmeno AS maserka FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN maserky m ON m.id=r.maserka_id
        WHERE r.stav='probehlo' AND r.zdroj<>'vzor' AND COALESCE(r.cena,0)>0 AND r.platba NOT IN ('bonus','darek') AND r.zacatek>=? AND r.zacatek<? ORDER BY r.zacatek", [$od, date('Y-m-d', strtotime("$do +1 day"))])->fetchAll();
    $o = [];
    foreach ($rows as $r) {
        $pl = eet_prijato_v((int)$r['id'], $prostredi);
        if ($pl < (int)$r['cena']) $o[] = $r + ['chybi' => (int)$r['cena'] - $pl];
    }
    return $o;
}

/**
 * Kontrola: co mohlo utéct. Porovnává termíny s tablety v masérnách (START = masáž opravdu běžela), s platbami a s ceníkem.
 * Vrací [[druh, popis, řádek rezervace], …]. $jenRecepce = jen to, co má dořešit recepce, než předá tržbu.
 */
function pokladna_kontrola(string $od, string $do, string $prostredi, bool $jenRecepce = false): array
{
    $kon = date('Y-m-d', strtotime("$do +1 day")); $o = [];
    $sel = "SELECT r.id, r.stav, r.zacatek, r.konec, r.cena, r.platba, r.sleva_id, r.zmenil, z.jmeno, z.prijmeni, z.telefon, m.jmeno AS maserka, v.cena AS cenik,
            (SELECT MIN(x.start) FROM sezeni x WHERE x.rezervace_id=r.id AND x.start IS NOT NULL) AS start, (SELECT MAX(x.ukonceno_duvod) FROM sezeni x WHERE x.rezervace_id=r.id) AS duvod
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN maserky m ON m.id=r.maserka_id LEFT JOIN varianty v ON v.id=r.varianta_id
        WHERE r.zdroj<>'vzor' AND r.zacatek>=? AND r.zacatek<? AND ";
    foreach (q($sel . "r.stav='potvrzeno' AND r.konec IS NOT NULL AND r.konec<? ORDER BY r.zacatek", [$od, $kon, nyni()])->fetchAll() as $x)
        $o[] = ['potvrdit', 'Termín skončil a nikdo neoznačil, jestli zákazník přišel', $x];
    foreach (pokladna_bez_platby($od, $do, $prostredi) as $x) $o[] = ['platba', 'Proběhlo, chybí ' . eet_kc((int)$x['chybi']), $x];
    if ($jenRecepce) return $o;
    foreach (q($sel . "r.stav='probehlo' AND COALESCE(r.cena,0)=0 AND r.platba NOT IN ('bonus','darek') ORDER BY r.zacatek", [$od, $kon])->fetchAll() as $x)
        $o[] = ['cena', 'Proběhlo bez ceny a není to masáž zdarma za razítka', $x];
    foreach (q($sel . "r.stav='probehlo' AND r.cena>0 AND r.cena<v.cena AND r.sleva_id IS NULL AND r.platba NOT IN ('bonus','darek') ORDER BY r.zacatek", [$od, $kon])->fetchAll() as $x)
        $o[] = ['cena', 'Cena ' . eet_kc((int)$x['cena']) . ' je nižší než v ceníku (' . eet_kc((int)$x['cenik']) . ') a není u ní slevový kód', $x];
    foreach (q($sel . "r.stav IN ('neprisel','zruseno_vcas','zruseno_pozde','odmitnuto') ORDER BY r.zacatek", [$od, $kon])->fetchAll() as $x) {
        if ($x['start']) $o[] = ['tablet', 'Označeno „' . (STAVY[$x['stav']] ?? $x['stav']) . '“, ale na tabletu masáž v ' . date('H:i', strtotime($x['start'])) . ' začala' . (trim((string)$x['duvod']) !== '' ? ' (ukončeno: ' . $x['duvod'] . ')' : ''), $x];
        if (($c = eet_prijato_v((int)$x['id'], $prostredi)) > 0) $o[] = ['platba', 'Označeno „' . (STAVY[$x['stav']] ?? $x['stav']) . '“, ale je u něj přijato ' . eet_kc($c), $x];
    }
    usort($o, fn($a, $b) => strcmp((string)$a[2]['zacatek'], (string)$b[2]['zacatek']));
    return $o;
}

/** Přijato za rezervaci v daném prostředí (platby po odečtení storen + poukazy). */
function eet_prijato_v(int $rezId, string $prostredi): int
{
    return (int)qv("SELECT COALESCE(SUM(t.castka),0) FROM eet_trzby t LEFT JOIN eet_trzby p ON p.id=t.storno_id WHERE t.rezervace_id=? AND t.prostredi=? AND COALESCE(p.typ,t.typ)='masaz'", [$rezId, $prostredi]) + eet_poukazem($rezId);
}

/** Zapíše (nebo zruší) dárek od salonu: kdo ho dal a jakou měl hodnotu podle ceníku. */
function darek_tabulka(): void { static $ok = false; if ($ok) return; $ok = true; db()->exec("CREATE TABLE IF NOT EXISTS darky (rezervace_id INTEGER PRIMARY KEY, kdo TEXT NOT NULL, cas TEXT NOT NULL, hodnota INTEGER NOT NULL DEFAULT 0)"); }
function darek_zapis(int $rezId, bool $je): void
{
    darek_tabulka();
    if (!$je) q('DELETE FROM darky WHERE rezervace_id=?', [$rezId]);
    else q('INSERT OR REPLACE INTO darky(rezervace_id,kdo,cas,hodnota) SELECT r.id, ?, ?, COALESCE(v.cena,0) FROM rezervace r LEFT JOIN varianty v ON v.id=r.varianta_id WHERE r.id=?', [kdo(), nyni(), $rezId]);
    zapis_log($je ? 'rezervace_darek' : 'rezervace_darek_zrusen', '#' . $rezId);
}

/** Karta pro vedoucí: masáže zdarma za období – dárky od salonu (kdo je dal) a masáže za razítka. */
function pokladna_zdarma_karta(string $od, string $do): string
{
    darek_tabulka();
    $rows = q("SELECT r.id, r.zacatek, r.stav, r.platba, z.jmeno, z.prijmeni, z.telefon, m.jmeno AS mas1, m2.jmeno AS mas2, d.kdo, COALESCE(d.hodnota, v.cena, 0) AS hodnota, TRIM(COALESCE(s.nazev,'')||' '||COALESCE(v.popis,'')) AS sluzba
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN maserky m ON m.id=r.maserka_id LEFT JOIN maserky m2 ON m2.id=r.maserka2_id LEFT JOIN varianty v ON v.id=r.varianta_id
        LEFT JOIN sluzby s ON s.id=v.sluzba_id LEFT JOIN darky d ON d.rezervace_id=r.id
        WHERE r.platba IN ('darek','bonus') AND r.stav IN ('potvrzeno','probehlo') AND r.zdroj<>'vzor' AND r.zacatek>=? AND r.zacatek<? ORDER BY r.zacatek DESC", [$od, date('Y-m-d', strtotime("$do +1 day"))])->fetchAll();
    $kon = date('Y-m-d', strtotime("$do +1 day"));
    // masáže zaplacené poukazem, který salon daroval
    foreach (q("SELECT r.id, r.zacatek, r.stav, 'dpoukaz' AS platba, z.jmeno, z.prijmeni, z.telefon, m.jmeno AS mas1, m2.jmeno AS mas2, p.kod AS kdo, -pp.castka AS hodnota, TRIM(COALESCE(s.nazev,'')||' '||COALESCE(v.popis,'')) AS sluzba
        FROM poukaz_pohyby pp JOIN poukazy p ON p.id=pp.poukaz_id JOIN rezervace r ON r.id=pp.rezervace_id JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN maserky m ON m.id=r.maserka_id LEFT JOIN maserky m2 ON m2.id=r.maserka2_id
        LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id WHERE p.platba='darek' AND pp.cas>=? AND pp.cas<?", [$od, $kon])->fetchAll() as $x) $rows[] = $x;
    $dar = q("SELECT * FROM poukazy WHERE platba='darek' AND zdroj<>'vzor' AND stav<>'zruseno' AND vytvoreno>=? AND vytvoreno<? ORDER BY id DESC", [$od, $kon])->fetchAll();
    $dp = '';
    if ($dar) {
        $dp = '<section class="card" style="margin-top:14px"><h2>🎁 Darované poukazy (' . count($dar) . ')</h2><div class="pk-t"><table class="tbl"><tr><th>Kdy</th><th>Poukaz</th><th>Pro koho</th><th>Dal(a)</th><th>Stav</th><th class="n">Hodnota</th></tr>';
        foreach ($dar as $x) $dp .= '<tr><td style="white-space:nowrap">' . h(date('j. n. H:i', strtotime($x['vytvoreno']))) . '</td><td><a href="/?r=poukaz&amp;id=' . (int)$x['id'] . '">' . h($x['kod']) . '</a></td><td>' . h($x['pro_koho'] ?: ($x['objednal_jmeno'] ?: '—')) . '</td><td><b>' . h(poukaz_vydal_mapa()[$x['kod']] ?? '—') . '</b></td><td>' . h(STAVY_POUKAZU[$x['stav']] ?? $x['stav']) . '</td><td class="n">' . eet_kc((int)$x['hodnota']) . '</td></tr>';
        $dp .= '</table></div><p class="muted small">Nejsou to tržby – nikdo za ně nezaplatil.</p></section>';
    }
    if (!$rows) return $dp;
    $o = $dp . '<section class="card" style="margin-top:14px"><h2>🎁 Masáže zdarma (' . count($rows) . ')</h2><div class="pk-t"><table class="tbl"><tr><th>Termín</th><th>Zákazník</th><th>Masáž</th><th>Proč zdarma</th><th>Masírovala</th><th class="n">Hodnota</th></tr>';
    foreach ($rows as $r) $o .= '<tr><td style="white-space:nowrap">' . h(date('j. n. H:i', strtotime($r['zacatek']))) . '</td><td><a href="/?r=rezervace&amp;id=' . (int)$r['id'] . '">' . h(jmeno_z($r)) . '</a></td><td>' . h($r['sluzba']) . '</td><td>'
        . ($r['platba'] === 'darek' ? '🎁 Dárek' . ($r['kdo'] ? ' – dal(a) <b>' . h($r['kdo']) . '</b>' : '') : ($r['platba'] === 'dpoukaz' ? '🎁 Darovaný poukaz ' . h($r['kdo']) : 'Za razítka')) . '</td><td>' . h(implode(' + ', array_filter([$r['mas1'], $r['mas2']])) ?: '—') . '</td><td class="n">' . eet_kc((int)$r['hodnota']) . '</td></tr>';
    return $o . '</table></div><p class="muted small">Hodnota podle ceníku. Do tržby ani do součtů masérek se nepočítá.</p></section>';
}

function pokladna_kontrola_html(array $k, string $nadpis, string $kdyzNic = ''): string
{
    if (!$k) return $kdyzNic === '' ? '' : '<section class="card"><h2>' . $nadpis . '</h2><p>✅ ' . $kdyzNic . '</p></section>';
    $o = '<section class="card"><h2>' . $nadpis . ' (' . count($k) . ')</h2><div class="pk-t"><table class="tbl"><tr><th>Termín</th><th>Zákazník</th><th>Masérka</th><th>Co zkontrolovat</th></tr>';
    foreach ($k as [$druh, $txt, $x]) $o .= '<tr><td style="white-space:nowrap">' . h(date('j. n. H:i', strtotime((string)$x['zacatek']))) . '</td><td><a href="/?r=rezervace&amp;id=' . (int)$x['id'] . '">' . h(jmeno_z($x)) . '</a></td><td>' . h($x['maserka'] ?? '—') . '</td><td>'
        . ['potvrdit' => '⏳', 'platba' => '💰', 'cena' => '🏷', 'tablet' => '📱'][$druh] . ' ' . h($txt) . '</td></tr>';
    return $o . '</table></div></section>';
}

// ------------------------------------------------------------------ předání hotovosti

function predani_tabulka(): void
{
    static $ok = false; if ($ok) return; $ok = true;
    eet_tabulky();
    db()->exec("CREATE TABLE IF NOT EXISTS pokladna_predani (
        id INTEGER PRIMARY KEY, prostredi TEXT NOT NULL, cas TEXT NOT NULL, kdo TEXT NOT NULL, komu TEXT NOT NULL DEFAULT '',
        ma_byt INTEGER NOT NULL, napocitano INTEGER NOT NULL, do_eet_id INTEGER NOT NULL, poznamka TEXT NOT NULL DEFAULT '', zapsal TEXT NOT NULL DEFAULT ''
    )");
}

/** Hotovost, kterou člověk přijal od posledního předání: [částka, QR (jen pro informaci), řádky, poslední předání]. */
function predani_stav(string $kdo, string $prostredi, ?int $doId = null): array
{
    predani_tabulka();
    $posl = q1('SELECT * FROM pokladna_predani WHERE kdo=? AND prostredi=? ORDER BY id DESC LIMIT 1', [$kdo, $prostredi]) ?: null;
    $rows = q("SELECT t.id, t.cas, t.typ, t.zpusob, t.castka, t.popis, t.rezervace_id, t.poukaz_id, z.jmeno, z.prijmeni FROM eet_trzby t
        LEFT JOIN rezervace r ON r.id=t.rezervace_id LEFT JOIN zakaznici z ON z.id=r.zakaznik_id
        WHERE t.kdo=? AND t.prostredi=? AND t.id>? AND t.id<=? AND t.zpusob IN ('hotove','qr','sek') ORDER BY t.id", [$kdo, $prostredi, (int)($posl['do_eet_id'] ?? 0), $doId ?? PHP_INT_MAX])->fetchAll();
    $hot = 0; $qr = 0;
    foreach ($rows as $x) if ($x['zpusob'] === 'qr') $qr += (int)$x['castka']; else $hot += (int)$x['castka'];   // šek / poukázka se předává spolu s hotovostí
    return ['hotove' => $hot, 'qr' => $qr, 'rows' => $rows, 'posledni' => $posl];
}

/** Za koho smí přihlášený předávat: vedoucí za všechny, recepce za sebe a za ty, kdo mají dnes směnu (společný tablet). */
function predani_lide(array $u): array
{
    if (smi_upravit_tym($u)) return q('SELECT DISTINCT jmeno FROM uzivatele WHERE aktivni=1 ORDER BY jmeno')->fetchAll(PDO::FETCH_COLUMN);
    $o = [(string)$u['jmeno']];
    try { $o = array_merge($o, q("SELECT DISTINCT u.jmeno FROM smeny s JOIN uzivatele u ON u.id=s.uzivatel_id WHERE u.aktivni=1 AND s.stav='schvaleno' AND s.datum=? ORDER BY u.jmeno", [date('Y-m-d')])->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
    return array_values(array_unique($o));
}

/** Recepce: „Moje tržba“ – kolik hotovosti má mít a komu ji předala. */
function stranka_predani(array $u): void
{
    predani_tabulka();
    $test = eet_rezim() === 'test'; $pr = $test ? 'test' : 'ostry';
    $lide = predani_lide($u);
    $kdo = (string)($_POST['kdo'] ?? $_GET['kdo'] ?? '');
    if (!in_array($kdo, $lide, true)) { $kdo = eet_prijal(); if (!in_array($kdo, $lide, true)) $kdo = $lide[0]; }
    $zde = '/?r=nastaveni&sekce=predani&kdo=' . urlencode($kdo);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['akce'] ?? '') === 'predat') {
        $doId = (int)($_POST['do_id'] ?? 0); $st = predani_stav($kdo, $pr, $doId);   // platba přijatá mezitím zůstane do dalšího předání
        $nap = trim((string)($_POST['napocitano'] ?? '')); $komu = trim((string)($_POST['komu'] ?? ''));
        if (!$st['rows']) flash('Není co předávat – předání už je nejspíš zapsané.', 'warn');
        elseif (!preg_match('~^\d{1,7}$~', $nap)) flash('Spočítejte peníze a napište částku.', 'err');
        elseif ($komu === '' || !q1('SELECT 1 FROM uzivatele WHERE jmeno=? AND aktivni=1', [$komu])) flash('Vyberte, komu peníze předáváte.', 'err');
        else {
            q('INSERT INTO pokladna_predani(prostredi,cas,kdo,komu,ma_byt,napocitano,do_eet_id,poznamka,zapsal) VALUES(?,?,?,?,?,?,?,?,?)',
                [$pr, nyni(), $kdo, $komu, $st['hotove'], (int)$nap, (int)max(array_column($st['rows'], 'id')), mb_substr(trim((string)($_POST['poznamka'] ?? '')), 0, 200), kdo()]);
            zapis_log('pokladna_predani', "$kdo → $komu $nap Kč (má být $st[hotove])");
            $roz = (int)$nap - $st['hotove'];
            flash('Předání zapsáno: ' . eet_kc((int)$nap) . ' → ' . $komu . ($roz ? '. Rozdíl ' . ($roz > 0 ? '+' : '') . eet_kc($roz) . '.' : '. Sedí to.'), $roz ? 'warn' : 'ok');
        }
        presmeruj($zde);
    }
    $st = predani_stav($kdo, $pr); $rows = $st['rows'];
    $hist = q('SELECT * FROM pokladna_predani WHERE kdo=? AND prostredi=? ORDER BY id DESC LIMIT 5', [$kdo, $pr])->fetchAll();
    $sefove = q("SELECT DISTINCT jmeno FROM uzivatele WHERE aktivni=1 AND jmeno<>? ORDER BY CASE role WHEN 'recepce' THEN 1 ELSE 0 END, jmeno", [$kdo])->fetchAll(PDO::FETCH_COLUMN);
    hlavicka('Moje tržba', smi_upravit_tym($u) ? 'pokladna' : 'predani'); ?>
    <h1>💵 Moje tržba</h1>
    <?= eet_test_pruh() ?>
    <?php if (eet_rezim() === 'vypnuto'): ?><p class="flash warn">Zapisování plateb je zatím vypnuté.</p><?php endif ?>
    <?php if (count($lide) > 1): ?><form method="get" style="margin-bottom:12px"><input type="hidden" name="r" value="nastaveni"><input type="hidden" name="sekce" value="predani"><label>Kdo<select name="kdo" onchange="this.form.submit()" style="max-width:280px"><?php foreach ($lide as $j): ?><option<?= $j === $kdo ? ' selected' : '' ?>><?= h($j) ?></option><?php endforeach ?></select></label></form><?php endif ?>
    <?= pokladna_kontrola_html(pokladna_kontrola(date('Y-m-d'), date('Y-m-d'), $pr, true), '⚠ Než předáte tržbu, dořešte dnešní termíny') ?>
    <div class="cols"><div>
      <section class="card"><h2><?= h($kdo) ?> má mít v hotovosti</h2>
        <p style="font-size:2.6rem;font-weight:700;line-height:1.1;margin:.1em 0"><?= eet_kc($st['hotove']) ?></p>
        <p class="muted"><?= $st['posledni'] ? 'Od posledního předání ' . h(date('j. n. H:i', strtotime($st['posledni']['cas']))) : 'Zatím nic nepředáno' ?>. Základ na drobné se nepočítá.<?= $st['qr'] ? ' QR kódem přišlo navíc ' . eet_kc($st['qr']) . ', ty jsou na účtu.' : '' ?></p>
        <?php if ($rows): ?><form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="predat"><input type="hidden" name="kdo" value="<?= h($kdo) ?>"><input type="hidden" name="do_id" value="<?= (int)max(array_column($rows, 'id')) ?>">
          <div class="grid3"><label>Spočítáno (Kč)<input type="number" name="napocitano" inputmode="numeric" min="0" required style="font-size:1.3rem"></label>
          <label>Předávám komu<select name="komu" required><option value="">— vyberte —</option><?php foreach ($sefove as $j): ?><option><?= h($j) ?></option><?php endforeach ?></select></label>
          <label>Poznámka<input name="poznamka" maxlength="200"></label></div>
          <button class="btn primary" style="min-height:52px;font-size:1.05rem">Předat tržbu</button></form><?php endif ?></section>
      <section class="card"><h2>Z čeho se to skládá</h2><?php if (!$rows): ?><p class="muted">Od posledního předání žádná platba.</p><?php else: ?><table class="tbl"><tr><th>Kdy</th><th>Za co</th><th>Způsob</th><th style="text-align:right">Částka</th></tr>
        <?php foreach (array_reverse($rows) as $x): ?><tr><td><?= h(date('j. n. H:i', strtotime($x['cas']))) ?></td><td><?= $x['typ'] === 'storno' ? '<b>Storno</b> · ' : '' ?><a href="<?= $x['rezervace_id'] ? '/?r=rezervace&amp;id=' . (int)$x['rezervace_id'] : '/?r=poukaz&amp;id=' . (int)$x['poukaz_id'] ?>"><?= h(trim($x['jmeno'] . ' ' . $x['prijmeni']) ?: $x['popis']) ?></a></td><td><?= h(EET_ZPUSOBY[$x['zpusob']] ?? $x['zpusob']) ?></td><td style="text-align:right"><b><?= eet_kc((int)$x['castka']) ?></b></td></tr><?php endforeach ?></table><?php endif ?></section>
    </div><div><section class="card side"><h3>Poslední předání</h3><?php if (!$hist): ?><p class="muted">Zatím žádné.</p><?php endif ?>
      <?php foreach ($hist as $x): $roz = $x['napocitano'] - $x['ma_byt']; ?><p style="border-top:1px solid var(--bd);padding-top:6px"><b><?= eet_kc((int)$x['napocitano']) ?></b> → <?= h($x['komu']) ?><br><span class="muted small"><?= h(date('j. n. Y H:i', strtotime($x['cas']))) ?></span><?= $roz ? '<br><span class="warn small">rozdíl ' . ($roz > 0 ? '+' : '') . eet_kc($roz) . '</span>' : '' ?></p><?php endforeach ?></section></div></div>
    <?php paticka();
}

/** Karta pro vedoucí: kdo má u sebe nepředanou hotovost a předání za období. */
function predani_karta(string $od, string $do, string $pr): string
{
    predani_tabulka();
    $o = '<section class="card" style="margin-top:14px"><h2>Předání hotovosti</h2>'; $ma = [];
    foreach (q("SELECT DISTINCT kdo FROM eet_trzby WHERE prostredi=? AND zpusob IN ('hotove','sek') ORDER BY kdo", [$pr])->fetchAll(PDO::FETCH_COLUMN) as $j) if ($c = predani_stav((string)$j, $pr)['hotove'])
        $ma[] = '<a href="/?r=nastaveni&amp;sekce=predani&amp;kdo=' . h(urlencode((string)$j)) . '">' . h((string)$j) . '</a> <b>' . eet_kc($c) . '</b>';
    $o .= '<p>Zatím nepředáno: ' . ($ma ? implode(' · ', $ma) : '<span class="muted">nic</span>') . '</p>';
    $rows = q('SELECT * FROM pokladna_predani WHERE prostredi=? AND cas>=? AND cas<? ORDER BY id DESC', [$pr, $od, date('Y-m-d', strtotime("$do +1 day"))])->fetchAll();
    if ($rows) {
        $o .= '<div class="pk-t"><table class="tbl"><tr><th>Kdy</th><th>Kdo</th><th>Komu</th><th class="n">Má být</th><th class="n">Spočítáno</th><th class="n">Rozdíl</th><th>Poznámka</th></tr>';
        foreach ($rows as $x) { $roz = $x['napocitano'] - $x['ma_byt'];
            $o .= '<tr><td>' . h(date('j. n. H:i', strtotime($x['cas']))) . '</td><td><b>' . h($x['kdo']) . '</b></td><td>' . h($x['komu']) . '</td><td class="n">' . eet_kc((int)$x['ma_byt']) . '</td><td class="n">' . eet_kc((int)$x['napocitano']) . '</td><td class="n">'
                . ($roz ? '<b class="warn">' . ($roz > 0 ? '+' : '') . eet_kc($roz) . '</b>' : '✅') . '</td><td class="small">' . h($x['poznamka']) . '</td></tr>'; }
        $o .= '</table></div>';
    }
    return $o . '</section>';
}

function stranka_pokladna(array $u): void
{
    vyzaduj_tym();   // admin nebo hlavní pracovník
    [$od, $do, $o] = pokladna_obdobi();
    $test = eet_rezim() === 'test'; $pr = $test ? 'test' : 'ostry';
    $radky = pokladna_radky($od, $do, $pr);
    $masazF = fn($r) => implode(' + ', array_filter([$r['mas1'], $r['mas2']]));
    $co = fn($r) => $r['typ'] === 'poukaz_prodej' ? 'Prodej poukazu ' . $r['kod'] : ($r['druh'] === 'poukaz' ? 'Poukaz ' . $r['kod'] . ($r['sluzba'] ? ' · ' . $r['sluzba'] : '') : ($r['sluzba'] ?: 'Masáž'));
    $zak = fn($r) => trim($r['z_jmeno'] . ' ' . $r['z_prijmeni']) ?: trim((string)$r['objednal_jmeno']);
    $zpus = ['poukaz' => 'Poukazem'] + EET_ZPUSOBY;
    if (isset($_GET['csv'])) {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="pokladna-' . $od . ($do !== $od ? '-' . $do : '') . ($test ? '-TEST' : '') . '.csv"');
        echo "\xEF\xBB\xBF"; $f = fopen('php://output', 'w');
        fputcsv($f, ['Datum', 'Co', 'Zákazník', 'Způsob', 'Částka', 'Storno', 'Přijal(a)', 'Masírovala', 'EET'], ';', '"', '');
        foreach ($radky as $r) fputcsv($f, array_map(fn($v) => is_string($v) && preg_match('~^[=+@\-]~', $v) ? "'" . $v : $v,
            [date('j. n. Y H:i', strtotime($r['cas'])), $co($r), $zak($r), $zpus[$r['zpusob']] ?? $r['zpusob'], (int)$r['castka'], $r['storno'] ? 'ano' : '', $r['kdo'], $masazF($r), $r['stav']]), ';', '"', '');
        exit;
    }
    $s = pokladna_soucty($radky); $c = $s['celkem']; $prijato = $c['hotove'] + $c['qr'] + $c['sek'];
    $kc = fn($x) => (int)$x === 0 ? '<span class="muted">—</span>' : eet_kc((int)$x);
    $obd = date('j. n. Y', strtotime($od)) . ($do !== $od ? ' – ' . date('j. n. Y', strtotime($do)) : '');
    $zde = '/?r=nastaveni&sekce=pokladna&o=' . $o . ($o === 'vlastni' ? "&od=$od&do=$do" : '');
    hlavicka('Pokladna', 'pokladna'); ?>
    <style>
      .pk-obd{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0 14px}
      .pk-obd a.on{background:var(--teak,#b07a3a);color:#fff;border-color:transparent}
      .pk-obd form{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0}.pk-obd input{width:auto}
      .pk-dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:14px}
      .pk-dl>div{background:#fff;border:1px solid var(--bd);border-radius:10px;padding:12px 14px}.pk-dl span{display:block;font-size:.85rem}.pk-dl b{display:block;font-size:1.5rem;line-height:1.3;white-space:nowrap}
      .pk-dl .hl{background:#e7f3ec}
      .pk-dve{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,430px),1fr));gap:14px;align-items:start}.pk-dve .card{margin:0}
      .pk-t{overflow-x:auto}.pk-t td.n,.pk-t th.n{text-align:right;white-space:nowrap}
      @media print{.pk-obd,.cal-nav .btn{display:none!important}}
    </style>
    <div class="cal-nav"><h1>💵 Pokladna <small><?= h($obd) ?></small></h1><a class="btn" href="<?= h($zde) ?>&amp;csv=1">⬇ CSV</a> <button type="button" class="btn" onclick="print()">🖨 Vytisknout</button></div>
    <div class="pk-obd"><?php foreach (['dnes' => 'Dnes', 'vcera' => 'Včera', 'tyden' => 'Tento týden', 'mesic' => 'Tento měsíc', 'minuly' => 'Minulý měsíc'] as $k => $n): ?><a class="btn<?= $o === $k ? ' on' : '' ?>" href="/?r=nastaveni&amp;sekce=pokladna&amp;o=<?= $k ?>"><?= $n ?></a><?php endforeach ?>
      <form method="get"><input type="hidden" name="r" value="nastaveni"><input type="hidden" name="sekce" value="pokladna"><input type="hidden" name="o" value="vlastni"><input type="date" name="od" value="<?= h($od) ?>" aria-label="Od"> – <input type="date" name="do" value="<?= h($do) ?>" aria-label="Do"> <button class="btn<?= $o === 'vlastni' ? ' on' : '' ?>">Ukázat</button></form></div>
    <?php if ($test): ?><p class="flash warn">EET běží v <b>testu</b> – tady jsou jen zkušební platby. Po přepnutí naostro začne pokladna od nuly.</p>
    <?php elseif (eet_rezim() === 'vypnuto'): ?><p class="flash warn">EET je zatím vypnuté, takže recepce platby nezapisuje a pokladna je prázdná (vidět jsou jen uplatněné poukazy). Zapíná se ve <a href="/?r=nastaveni&amp;sekce=eet">Správa → EET</a>, na zkoušku stačí režim Test.</p>
    <?php elseif (!eet_zapnuto()): ?><p class="flash">Platby se začnou zapisovat 1. 1. 2027.</p><?php endif ?>

    <div class="pk-dl">
      <div class="hl"><span>Přijato celkem</span><b><?= eet_kc($prijato) ?></b><span class="muted"><?= $c['ks'] ?> plateb<?= $c['storno'] ? ' · storna ' . eet_kc($c['storno']) : '' ?></span></div>
      <div><span>💵 Hotově</span><b><?= eet_kc($c['hotove']) ?></b><span class="muted">bez základu na drobné</span></div>
      <div><span>📱 QR kódem</span><b><?= eet_kc($c['qr']) ?></b><span class="muted">na účtu</span></div>
      <?php if ($c['sek']): ?><div><span>Šekem / poukázkou</span><b><?= eet_kc($c['sek']) ?></b></div><?php endif ?>
      <div><span>🎁 Uplatněno poukazem</span><b><?= eet_kc($c['poukaz']) ?></b><span class="muted">zaplaceno už dřív</span></div>
    </div>

    <?= pokladna_kontrola_html(pokladna_kontrola($od, $do, $pr), '🔎 Ke kontrole', eet_zapnuto() ? 'Všechny termíny jsou označené a zaplacené.' : 'Všechny termíny jsou označené. Platby se začnou hlídat se zapnutím EET.') ?>

    <div class="pk-dve">
      <section class="card"><h2>Kdo přijal peníze</h2>
        <?php if (!$s['kdo']): ?><p class="muted">Žádná platba.</p><?php else: ?><div class="pk-t"><table class="tbl"><tr><th>Kdo</th><th class="n">Hotově</th><th class="n">QR</th><?php if ($c['sek']): ?><th class="n">Šek</th><?php endif ?><th class="n">Celkem</th><th class="n">Plateb</th></tr>
        <?php foreach ($s['kdo'] as $j => $x): ?><tr><td><b><?= h($j) ?></b></td><td class="n"><?= $kc($x['hotove']) ?></td><td class="n"><?= $kc($x['qr']) ?></td><?php if ($c['sek']): ?><td class="n"><?= $kc($x['sek']) ?></td><?php endif ?><td class="n"><b><?= eet_kc($x['hotove'] + $x['qr'] + $x['sek']) ?></b></td><td class="n"><?= $x['ks'] ?></td></tr><?php endforeach ?></table></div><?php endif ?></section>
      <section class="card"><h2>Kdo za ně masíroval</h2>
        <?php if (!$s['maserky']): ?><p class="muted">Žádná zaplacená masáž.</p><?php else: ?><div class="pk-t"><table class="tbl"><tr><th>Masérka</th><th class="n">Masáží</th><th class="n">Penězi</th><th class="n">Poukazem</th><th class="n">Celkem</th></tr>
        <?php foreach ($s['maserky'] as $j => $x): ?><tr><td><b><?= h($j) ?></b></td><td class="n"><?= $x['ks'] ?></td><td class="n"><?= $kc($x['penize']) ?></td><td class="n"><?= $kc($x['poukaz']) ?></td><td class="n"><b><?= eet_kc($x['penize'] + $x['poukaz']) ?></b></td></tr><?php endforeach ?></table></div>
        <p class="muted small">Když masírují dvě masérky, částka se dělí napůl.<?= $s['poukazy'] ? ' Prodej poukazů (' . eet_kc($s['poukazy']) . ') tu není, za ten zatím nikdo nemasíroval.' : '' ?></p><?php endif ?></section>
    </div>

    <?= pokladna_zdarma_karta($od, $do) ?>
    <?= predani_karta($od, $do, $pr) ?>

    <?php if (count($s['dny']) > 1): ?><section class="card" style="margin-top:14px"><h2>Po dnech</h2><div class="pk-t"><table class="tbl"><tr><th>Den</th><th class="n">Hotově</th><th class="n">QR</th><?php if ($c['sek']): ?><th class="n">Šek</th><?php endif ?><th class="n">Přijato</th><th class="n">Poukazem</th></tr>
      <?php foreach ($s['dny'] as $d => $x): ?><tr><td><a href="/?r=nastaveni&amp;sekce=pokladna&amp;o=vlastni&amp;od=<?= $d ?>&amp;do=<?= $d ?>"><?= h(datum_cz($d, false)) ?></a></td><td class="n"><?= $kc($x['hotove']) ?></td><td class="n"><?= $kc($x['qr']) ?></td><?php if ($c['sek']): ?><td class="n"><?= $kc($x['sek']) ?></td><?php endif ?><td class="n"><b><?= eet_kc($x['hotove'] + $x['qr'] + $x['sek']) ?></b></td><td class="n"><?= $kc($x['poukaz']) ?></td></tr><?php endforeach ?></table></div></section><?php endif ?>

    <section class="card" style="margin-top:14px"><h2>Jednotlivé platby</h2>
      <?php if (!$radky): ?><p class="muted">V tomhle období nic není.</p><?php else: ?><div class="pk-t"><table class="tbl"><tr><th>Kdy</th><th>Zákazník</th><th>Za co</th><th>Způsob</th><th class="n">Částka</th><th>Přijal(a)</th><th>Masírovala</th></tr>
      <?php foreach (array_reverse($radky) as $r): $odk = $r['rezervace_id'] ? '/?r=rezervace&id=' . $r['rezervace_id'] : '/?r=poukaz&id=' . $r['poukaz_id']; ?>
        <tr<?= $r['storno'] ? ' style="color:var(--err)"' : '' ?>><td style="white-space:nowrap"><?= h(date('j. n. H:i', strtotime($r['cas']))) ?></td><td><a href="<?= h($odk) ?>"><?= h($zak($r) ?: 'otevřít') ?></a></td><td><?= $r['storno'] ? '<b>Storno</b> · ' : '' ?><?= h($co($r)) ?></td><td><?= h($zpus[$r['zpusob']] ?? $r['zpusob']) ?></td>
          <td class="n"><b><?= eet_kc((int)$r['castka']) ?></b><?= $r['stav'] === 'chyba' ? '<br><span class="warn small">EET odmítlo</span>' : ($r['stav'] === 'ceka' ? '<br><span class="muted small">EET čeká</span>' : '') ?></td><td><?= h($r['kdo'] !== 'web' && $r['kdo'] !== '' ? $r['kdo'] : 'neurčeno') ?></td><td><?= h($masazF($r) ?: '—') ?></td></tr>
      <?php endforeach ?></table></div><?php endif ?></section>
    <?php paticka();
}
