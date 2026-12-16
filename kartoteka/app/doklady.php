<?php
// Správa → Doklady: doklady o přijaté platbě za dárkové poukazy placené převodem.
// - Firmy a účty: ke každému bankovnímu účtu patří firma (IČO → údaje z ARES). Podle účtu, na který platba přišla
//   (řádek „Na účet“ v avízu banky), se pozná, která firma doklad vystavuje. Každá firma má vlastní číselnou řadu.
// - Po spárování platby s poukazem se doklad vystaví sám a (je-li to zapnuté) pošle se zákazníkovi e-mailem v PDF.
// - Pro účetní: přehled po měsících a firmách, stažení CSV a všech dokladů měsíce v jednom PDF.
// Tabulky firmy a doklady + sloupec platby.na_ucet zakládá migrace v27 (app/db.php).

const DOKLAD_PROVOZOVNA = 'Thajské masáže Most, SNP 2654/26, 434 01 Most';

function doklad_ucet_norm(string $u): string
{
    $u = preg_replace('~\s+~', '', $u);
    if (!preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', (string)$u, $m)) return '';
    $pred = ltrim($m[1], '0');
    return ($pred !== '' ? $pred . '-' : '') . ltrim($m[2], '0') . '/' . $m[3];
}

function doklad_firmy(): array { try { return q('SELECT * FROM firmy ORDER BY id')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; } }

/** Firma, které patří účet (porovnává se číslo bez mezer a úvodních nul). */
function doklad_firma_uctu(string $ucet): ?array
{
    $n = doklad_ucet_norm($ucet);
    if ($n === '') return null;
    foreach (doklad_firmy() as $f) if (doklad_ucet_norm((string)$f['ucet']) === $n) return $f;
    return null;
}

/** Účet příjemce z textu avíza („Na účet 1234567890/5500“). */
function doklad_ucet_z_textu(string $t): string
{
    $t = str_replace(["\xc2\xa0", "\t", "\r"], ' ', $t);
    return preg_match('~Na\s+účet\s*:?\s*((?:\d{1,6}-)?\d{2,10}\s?/\s?\d{4})~iu', $t, $m) ? (string)preg_replace('~\s+~', '', $m[1]) : '';
}

/** Firma pro platbu: podle účtu z avíza; když v avízu účet není, podle účtu nastaveného pro nové objednávky. */
function doklad_firma_platby(array $platba): ?array
{
    $u = trim((string)($platba['na_ucet'] ?? ''));
    if ($u === '') $u = doklad_ucet_z_textu((string)($platba['predmet'] ?? '') . "\n" . (string)($platba['text'] ?? ''));
    if ($u !== '') return doklad_firma_uctu($u);
    return doklad_firma_uctu(salon_ucet());
}

/** Údaje firmy z ARES podle IČO. Vrací [nazev, sidlo, dic, platce_dph] nebo text chyby. */
function doklad_ares(string $ico)
{
    $ico = preg_replace('~\D~', '', $ico);
    if (strlen((string)$ico) < 6 || strlen($ico) > 8) return 'IČO má mít 8 číslic.';
    $ico = str_pad($ico, 8, '0', STR_PAD_LEFT);
    $url = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/' . $ico;
    $telo = false; $kod = 0;
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'thaimost-kartoteka']);
        $telo = curl_exec($c); $kod = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "Accept: application/json\r\nUser-Agent: thaimost-kartoteka\r\n", 'ignore_errors' => true]]);
        $telo = @file_get_contents($url, false, $ctx);
        $kod = isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m) ? (int)$m[1] : 0;
    }
    if ($kod === 404) return "IČO $ico v ARES není.";
    $d = is_string($telo) ? json_decode($telo, true) : null;
    if ($kod !== 200 || !is_array($d) || empty($d['obchodniJmeno'])) return 'ARES teď neodpovídá (kód ' . $kod . '). Zkuste to za chvíli, nebo údaje vyplňte ručně.';
    return ['ico' => $ico, 'nazev' => (string)$d['obchodniJmeno'], 'sidlo' => (string)($d['sidlo']['textovaAdresa'] ?? ''),
            'dic' => (string)($d['dic'] ?? ''), 'platce_dph' => (($d['seznamRegistraci']['stavZdrojeDph'] ?? '') === 'AKTIVNI') ? 1 : 0];
}

function doklad_kc(int $hal): string { return number_format($hal / 100, 2, ',', ' ') . ' Kč'; }

/** Co je na dokladu jako položka. */
function doklad_popis(array $pk): string
{
    $sl = trim((string)($pk['sluzba_text'] ?? ''));
    return 'Dárkový poukaz ' . ($sl !== '' ? '– ' . $sl : 'v hodnotě ' . kc((int)$pk['hodnota'])) . ' (objednávka č. ' . poukaz_cislo_obj($pk) . ')';
}

/**
 * Vystaví doklad k poukazu. $platba = řádek z platby (nebo null u ručního vystavení), $zaplaceno = datum a čas přijetí platby.
 * Vrací [id dokladu, null] nebo [0, chyba].
 */
function doklad_vystav(array $pk, array $firma, ?array $platba, string $zaplaceno, int $castkaHal, ?string $kdo = null): array
{
    if ($castkaHal <= 0) return [0, 'Částka musí být kladná.'];
    if ($platba && q1('SELECT 1 FROM doklady WHERE platba_id=? AND storno=0', [$platba['id']])) return [0, 'K této platbě už doklad je.'];
    if (!$platba && q1('SELECT 1 FROM doklady WHERE poukaz_id=? AND storno=0', [$pk['id']])) return [0, 'K tomuto poukazu už doklad je.'];
    $rok = (int)date('Y');
    $rada = trim((string)$firma['rada']) !== '' ? trim((string)$firma['rada']) : 'PD' . $firma['id'];
    $snap = json_encode(['nazev' => $firma['nazev'], 'ico' => $firma['ico'], 'dic' => $firma['dic'], 'sidlo' => $firma['sidlo'],
        'platce_dph' => (int)$firma['platce_dph'], 'ucet' => $firma['ucet'], 'poznamka' => $firma['poznamka']], JSON_UNESCAPED_UNICODE);
    $ucet = trim((string)($platba['na_ucet'] ?? '')) !== '' ? (string)$platba['na_ucet'] : (string)$firma['ucet'];
    for ($pokus = 0; $pokus < 5; $pokus++) {
        $poradi = (int)(q1('SELECT MAX(poradi) AS n FROM doklady WHERE firma_id=? AND rok=?', [$firma['id'], $rok])['n'] ?? 0) + 1;
        $cislo = sprintf('%s-%02d-%04d', $rada, $rok % 100, $poradi);
        try {
            q('INSERT INTO doklady(cislo,firma_id,rok,poradi,poukaz_id,platba_id,vystaveno,zaplaceno,castka_hal,vs,na_ucet,odberatel,odberatel_email,popis,dodavatel,vystavil)
               VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
              [$cislo, $firma['id'], $rok, $poradi, $pk['id'], $platba['id'] ?? null, nyni(), $zaplaceno, $castkaHal, poukaz_cislo_obj($pk), $ucet,
               trim((string)$pk['objednal_jmeno']), trim((string)$pk['objednal_email']), doklad_popis($pk), $snap, $kdo ?? kdo()]);
            $id = (int)db()->lastInsertId();
            q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', [$kdo ?? kdo(), 'doklad_vystaven', "$cislo → poukaz $pk[kod]"]);
            return [$id, null];
        } catch (Throwable $e) { if ($pokus === 4) return [0, 'Doklad se nepodařilo uložit: ' . $e->getMessage()]; }
    }
    return [0, 'Doklad se nepodařilo uložit.'];
}

/** Po spárování platby: vystaví doklad a (když je to zapnuté) pošle ho zákazníkovi. Nikdy nevyhodí výjimku ven. */
function doklad_po_platbe(int $platbaId, ?string $kdo = null): void
{
    try {
        $p = q1('SELECT * FROM platby WHERE id=?', [$platbaId]);
        if (!$p || $p['stav'] !== 'sparovano' || (int)$p['castka_hal'] <= 0 || !$p['poukaz_id']) return;
        $pk = q1('SELECT * FROM poukazy WHERE id=?', [$p['poukaz_id']]);
        $firma = doklad_firma_platby($p);
        if (!$pk || !$firma) return;   // firma k účtu není nastavená – platba zůstane v „Bez dokladu“
        [$id, $ch] = doklad_vystav($pk, $firma, $p, (string)$p['prijato'], (int)$p['castka_hal'], $kdo);
        if ($id && nastaveni('doklady_posilat', '1') === '1') doklad_posli($id);
    } catch (Throwable $e) { error_log('doklad po platbě: ' . $e->getMessage()); }
}

function doklad_soubor(array $d): string { return 'doklad-' . preg_replace('~[^A-Za-z0-9-]~', '', (string)$d['cislo']) . '.pdf'; }

/** Pošle doklad zákazníkovi e-mailem. Vrací [text, 'ok'|'err']. */
function doklad_posli(int $id): array
{
    $d = q1('SELECT * FROM doklady WHERE id=?', [$id]);
    if (!$d) return ['Doklad nenalezen.', 'err'];
    if (!filter_var($d['odberatel_email'], FILTER_VALIDATE_EMAIL)) return ['U dokladu ' . $d['cislo'] . ' není e-mail zákazníka.', 'err'];
    try { $pdf = doklady_pdf([$d]); } catch (Throwable $e) { return ['PDF dokladu se nepodařilo vytvořit: ' . $e->getMessage(), 'err']; }
    $txt = "Dobrý den,\n\nv příloze posíláme doklad o zaplacení č. $d[cislo] – " . $d['popis'] . ', ' . doklad_kc((int)$d['castka_hal']) . ".\n\n"
        . "Děkujeme.\nThajské masáže Most\nSNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n";
    $eid = posli_email($d['odberatel_email'], 'Thai Most – doklad o zaplacení č. ' . $d['cislo'], $txt, ['nazev' => doklad_soubor($d), 'mime' => 'application/pdf', 'obsah' => $pdf]);
    if ($eid === 0) return ['Neplatná e-mailová adresa.', 'err'];
    $r = q1('SELECT stav, chyba FROM emaily WHERE id=?', [$eid]);
    if (($r['stav'] ?? '') === 'chyba') return ['Odeslání se nepovedlo: ' . ($r['chyba'] ?: 'neznámá chyba') . ' E-mail zůstává ve frontě.', 'err'];
    if (($r['stav'] ?? '') !== 'odeslano') return ['E-mail s dokladem ' . $d['cislo'] . ' je připravený ve frontě, ale zatím neodešel.', 'err'];
    q('UPDATE doklady SET odeslano=? WHERE id=?', [nyni(), $id]);
    return ["Doklad $d[cislo] odeslán na $d[odberatel_email].", 'ok'];
}

// ---------------------------------------------------------------- PDF (A4, jeden doklad na stránku)

/** Rozdělí text na řádky do šířky $max při velikosti $v. */
function doklad_zalom(string $t, float $max, float $v): array
{
    $out = []; $r = '';
    foreach (explode(' ', poukaz_ocisti($t)) as $slovo) {
        $zk = $r === '' ? $slovo : $r . ' ' . $slovo;
        if ($r !== '' && poukaz_sirka($zk, $v) > $max) { $out[] = $r; $r = $slovo; } else $r = $zk;
    }
    if ($r !== '') $out[] = $r;
    return $out ?: [''];
}

/** Obsah jedné stránky dokladu (PDF operátory). */
function doklad_stranka(array $d): string
{
    $H = 841.89; $L = 56.0; $R = 539.0;
    $f = json_decode((string)$d['dodavatel'], true) ?: [];
    $s = '';
    $txt = function (float $x, float $y, float $v, string $t, float $seda = 0.1, bool $vpravo = false) use (&$s, $H) {
        $t = poukaz_ocisti($t);
        if ($t === '') return;
        if ($vpravo) $x -= poukaz_sirka($t, $v);
        $s .= sprintf("BT /FT0 %s Tf %s g 1 0 0 1 %s %s Tm <%s> Tj ET\n", poukaz_cislo($v), poukaz_cislo($seda), poukaz_cislo($x), poukaz_cislo($H - $y), poukaz_hex($t));
    };
    $cara = function (float $y, float $sila = 0.6, float $seda = 0.55) use (&$s, $H, $L, $R) {
        $s .= sprintf("%s G %s w %s %s m %s %s l S\n", poukaz_cislo($seda), poukaz_cislo($sila), poukaz_cislo($L), poukaz_cislo($H - $y), poukaz_cislo($R), poukaz_cislo($H - $y));
    };
    $datum = fn(string $x, bool $cas = false) => strtotime($x) ? date($cas ? 'j. n. Y H:i' : 'j. n. Y', strtotime($x)) : '';

    $txt($L, 78, 21, 'Doklad o přijaté platbě');
    $txt($R, 78, 13, 'č. ' . $d['cislo'], 0.1, true);
    if (!empty($d['storno'])) $txt($R, 98, 12, 'STORNOVÁNO', 0.35, true);
    $cara(92, 1.0, 0.2);

    // dodavatel / odběratel
    $y = 120; $txt($L, $y, 9, 'DODAVATEL', 0.45); $txt(320, $y, 9, 'ODBĚRATEL', 0.45);
    $yl = $y + 18;
    foreach (doklad_zalom((string)($f['nazev'] ?? ''), 240, 12.5) as $r) { $txt($L, $yl, 12.5, $r); $yl += 16; }
    foreach (doklad_zalom((string)($f['sidlo'] ?? ''), 240, 10.5) as $r) { $txt($L, $yl, 10.5, $r, 0.2); $yl += 14; }
    $txt($L, $yl, 10.5, 'IČO: ' . ($f['ico'] ?? ''), 0.2); $yl += 14;
    if (trim((string)($f['dic'] ?? '')) !== '' && !empty($f['platce_dph'])) { $txt($L, $yl, 10.5, 'DIČ: ' . $f['dic'], 0.2); $yl += 14; }
    $txt($L, $yl, 10.5, !empty($f['platce_dph']) ? 'Plátce DPH' : 'Neplátce DPH', 0.2); $yl += 14;
    foreach (doklad_zalom('Provozovna: ' . DOKLAD_PROVOZOVNA, 240, 9.5) as $r) { $txt($L, $yl, 9.5, $r, 0.4); $yl += 13; }
    $yr = $y + 18;
    foreach (doklad_zalom((string)$d['odberatel'] !== '' ? (string)$d['odberatel'] : '—', 215, 12.5) as $r) { $txt(320, $yr, 12.5, $r); $yr += 16; }
    foreach (doklad_zalom((string)$d['odberatel_email'], 215, 10.5) as $r) { $txt(320, $yr, 10.5, $r, 0.2); $yr += 14; }

    // údaje o platbě
    $y = max($yl, $yr) + 14; $cara($y); $y += 22;
    $radky = [['Datum vystavení', $datum((string)$d['vystaveno'])], ['Datum přijetí platby', $datum((string)$d['zaplaceno'])],
              ['Způsob úhrady', 'bankovním převodem'], ['Na účet', (string)$d['na_ucet']], ['Variabilní symbol', (string)$d['vs']]];
    foreach ($radky as [$k, $v]) { if ($v === '') continue; $txt($L, $y, 10.5, $k, 0.4); $txt(200, $y, 10.5, $v); $y += 17; }

    // položka
    $y += 8; $cara($y); $y += 18;
    $txt($L, $y, 9, 'POLOŽKA', 0.45); $txt($R, $y, 9, 'ČÁSTKA', 0.45, true); $y += 8; $cara($y, 0.4, 0.75); $y += 20;
    $prvni = true;
    foreach (doklad_zalom((string)$d['popis'], 360, 11.5) as $r) {
        $txt($L, $y, 11.5, $r);
        if ($prvni) { $txt($R, $y, 11.5, doklad_kc((int)$d['castka_hal']), 0.1, true); $prvni = false; }
        $y += 16;
    }
    $y += 6; $cara($y, 1.0, 0.2); $y += 26;
    $txt(330, $y, 12, 'Celkem uhrazeno', 0.2); $txt($R, $y, 16, doklad_kc((int)$d['castka_hal']), 0.05, true);
    $y += 34;
    foreach (doklad_zalom(trim((string)($f['poznamka'] ?? '')), $R - $L, 9.5) as $r) { $txt($L, $y, 9.5, $r, 0.35); $y += 13; }

    $cara(790, 0.4, 0.75);
    $txt($L, 806, 8.5, 'Doklad byl vystaven elektronicky a je platný bez podpisu. Thai Most – www.thaimost.cz', 0.45);
    return $s;
}

/** PDF s doklady (každý na vlastní stránce A4). */
function doklady_pdf(array $doklady): string
{
    poukaz_podklady();
    $font = poukaz_pismo();
    $ttf = (string)file_get_contents(poukaz_dir() . '/pismo.ttf');
    $k = 1000 / $font['upm'];
    $jmeno = 'AAAAAA+Gelasio-Medium';
    $w = '';
    foreach ($font['adv'] as $a) $w .= (int)round($a * $k) . ' ';
    $bf = [];
    foreach ($font['gid'] as $cp => $gid) $bf[$gid] = (int)$cp;
    ksort($bf);
    $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
        . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
    foreach (array_chunk($bf, 100, true) as $chunk) {
        $radky = '';  $n = 0;
        foreach ($chunk as $gid => $cp) if ($cp <= 0xFFFF) { $radky .= sprintf("<%04X> <%04X>\n", $gid, $cp); $n++; }
        if ($n) $cmap .= "$n beginbfchar\n$radky" . "endbfchar\n";
    }
    $cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    $strm = fn(string $dict, string $data) => '<< ' . ($dict !== '' ? $dict . ' ' : '') . '/Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    $bb = $font['bbox'];
    $obj = [
        1 => '',   // Catalog (doplní se)
        2 => '',   // Pages
        3 => $strm('/Filter /FlateDecode /Length1 ' . strlen($ttf), (string)gzcompress($ttf, 9)),
        4 => "<< /Type /FontDescriptor /FontName /$jmeno /Flags 34 /FontBBox [" . implode(' ', array_map(fn($v) => (int)round($v * $k), $bb)) . '] /ItalicAngle 0'
            . ' /Ascent ' . (int)round($font['ascent'] * $k) . ' /Descent ' . (int)round($font['descent'] * $k) . ' /CapHeight ' . (int)round($font['cap'] * $k) . ' /StemV 80 /FontFile2 3 0 R >>',
        5 => "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /$jmeno /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>"
            . ' /FontDescriptor 4 0 R /CIDToGIDMap /Identity /DW 500 /W [0 [' . trim($w) . ']] >>',
        6 => $strm('', $cmap),
        7 => "<< /Type /Font /Subtype /Type0 /BaseFont /$jmeno /Encoding /Identity-H /DescendantFonts [5 0 R] /ToUnicode 6 0 R >>",
    ];
    $kids = [];
    $n = 8;
    foreach ($doklady as $d) {
        $obsah = (string)gzcompress(doklad_stranka($d), 9);
        $obj[$n] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.276 841.89] /Resources << /Font << /FT0 7 0 R >> >> /Contents " . ($n + 1) . ' 0 R >>';
        $obj[$n + 1] = $strm('/Filter /FlateDecode', $obsah);
        $kids[] = "$n 0 R";
        $n += 2;
    }
    $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
    ksort($obj);
    $out = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
    $off = [];
    foreach ($obj as $i => $telo) { $off[$i] = strlen($out); $out .= "$i 0 obj\n$telo\nendobj\n"; }
    $xref = strlen($out);
    $out .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
    foreach ($off as $o) $out .= sprintf("%010d 00000 n \n", $o);
    return $out . 'trailer << /Size ' . (count($obj) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

function doklady_posli_pdf(string $pdf, string $nazev, bool $stahnout): void
{
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . ($stahnout ? 'attachment' : 'inline') . '; filename="' . $nazev . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit;
}

/** Jeden doklad v PDF (odkaz z přehledu). */
function stranka_doklad_pdf(array $u): void
{
    vyzaduj_tym();
    $d = q1('SELECT * FROM doklady WHERE id=?', [(int)($_GET['id'] ?? 0)]);
    if (!$d) { http_response_code(404); exit('Doklad nenalezen.'); }
    try { $pdf = doklady_pdf([$d]); } catch (Throwable $e) { http_response_code(500); exit('PDF dokladu se nepodařilo vytvořit: ' . h($e->getMessage())); }
    doklady_posli_pdf($pdf, doklad_soubor($d), isset($_GET['stahnout']));
}

// ---------------------------------------------------------------- stránka Správa → Doklady

/** Spárované příchozí platby, ke kterým ještě není doklad. */
function doklady_bez_dokladu(): array
{
    return q("SELECT p.* FROM platby p WHERE p.stav='sparovano' AND p.castka_hal > 0 AND p.poukaz_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM doklady d WHERE d.platba_id=p.id AND d.storno=0) ORDER BY p.prijato, p.id")->fetchAll(PDO::FETCH_ASSOC);
}

function doklady_akce(array $u): void
{
    $akce = (string)($_POST['akce'] ?? '');
    $admin = je_admin($u);
    $zpet = '/?r=doklady' . (isset($_POST['zpet']) && preg_match('~^[a-z0-9=&;_-]*$~i', (string)$_POST['zpet']) ? '&' . $_POST['zpet'] : '');
    if ($akce === 'firma' && $admin) {
        $id = (int)($_POST['id'] ?? 0);
        $ucet = preg_replace('~\s+~', '', (string)($_POST['ucet'] ?? ''));
        $ico = preg_replace('~\D~', '', (string)($_POST['ico'] ?? ''));
        $d = ['nazev' => trim((string)($_POST['nazev'] ?? '')), 'sidlo' => trim((string)($_POST['sidlo'] ?? '')), 'dic' => trim((string)($_POST['dic'] ?? '')),
              'platce_dph' => !empty($_POST['platce_dph']) ? 1 : 0];
        if ($ucet === '' || !ucet_rozloz($ucet)) { flash('Číslo účtu „' . $ucet . '“ není platné (formát 123456789/0100). Firma se neuložila.', 'err'); presmeruj('/?r=doklady&karta=firmy'); }
        foreach (doklad_firmy() as $f) if ((int)$f['id'] !== $id && doklad_ucet_norm((string)$f['ucet']) === doklad_ucet_norm($ucet)) { flash('Účet ' . $ucet . ' už patří firmě ' . $f['nazev'] . '.', 'err'); presmeruj('/?r=doklady&karta=firmy'); }
        if (isset($_POST['ares'])) {
            $a = doklad_ares($ico);
            if (is_string($a)) { flash($a, 'err'); }
            else { $d = ['nazev' => $a['nazev'], 'sidlo' => $a['sidlo'], 'dic' => $a['dic'], 'platce_dph' => $a['platce_dph']]; $ico = $a['ico']; flash('Načteno z ARES: ' . $a['nazev'] . ', ' . $a['sidlo'] . ($a['platce_dph'] ? ' – plátce DPH' : ' – neplátce DPH') . '. Zkontrolujte a případně upravte.'); }
        }
        if ($d['nazev'] === '' && !isset($_POST['ares'])) { flash('Vyplňte název firmy, nebo ho načtěte z ARES podle IČO.', 'err'); }
        $rada = preg_replace('~[^A-Za-z0-9]~', '', (string)($_POST['rada'] ?? ''));
        $pozn = trim((string)($_POST['poznamka'] ?? ''));
        if ($id > 0) {
            $stara = q1('SELECT * FROM firmy WHERE id=?', [$id]);
            if ($stara && $rada !== (string)$stara['rada'] && q1('SELECT 1 FROM doklady WHERE firma_id=?', [$id])) { $rada = (string)$stara['rada']; flash('Řada dokladů už se používá, proto zůstala beze změny.', 'err'); }
            q('UPDATE firmy SET ucet=?, ico=?, nazev=?, sidlo=?, dic=?, platce_dph=?, rada=?, poznamka=? WHERE id=?', [$ucet, $ico, $d['nazev'], $d['sidlo'], $d['dic'], $d['platce_dph'], $rada, $pozn, $id]);
        } else {
            q('INSERT INTO firmy(ucet,ico,nazev,sidlo,dic,platce_dph,rada,poznamka) VALUES(?,?,?,?,?,?,?,?)', [$ucet, $ico, $d['nazev'], $d['sidlo'], $d['dic'], $d['platce_dph'], $rada, $pozn]);
            $id = (int)db()->lastInsertId();
            if ($rada === '') q('UPDATE firmy SET rada=? WHERE id=?', ['PD' . $id, $id]);
        }
        zapis_log('doklady_firma', "firma #$id, účet $ucet, IČO $ico");
        presmeruj('/?r=doklady&karta=firmy');
    }
    if ($akce === 'pouzit' && $admin) {   // přepnutí účtu pro nové objednávky (e-mail s platebními údaji, QR platba na webu) na účet firmy
        $f = q1('SELECT * FROM firmy WHERE id=?', [(int)($_POST['id'] ?? 0)]);
        if (!$f || !ucet_rozloz((string)$f['ucet']) || ucet_iban((string)$f['ucet']) === '') flash('Účet této firmy není platný, přepnout nejde.', 'err');
        else {
            $stary = salon_ucet();
            q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['platba_ucet', $f['ucet']]);
            zapis_log('platba_ucet', "přepnuto z $stary na $f[ucet] ($f[nazev])");
            flash("Přepnuto: nové objednávky poukazů se platí na účet $f[ucet] – $f[nazev]. Doklady k platbám na tento účet se vystavují na tuto firmu.");
        }
        presmeruj('/?r=doklady&karta=firmy');
    }
    if ($akce === 'firma_smaz' && $admin) {
        $id = (int)($_POST['id'] ?? 0);
        if (q1('SELECT 1 FROM doklady WHERE firma_id=?', [$id])) flash('Firma už má vystavené doklady, smazat nejde.', 'err');
        else { q('DELETE FROM firmy WHERE id=?', [$id]); flash('Firma smazána.'); }
        presmeruj('/?r=doklady&karta=firmy');
    }
    if ($akce === 'posilat' && $admin) {
        q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['doklady_posilat', !empty($_POST['posilat']) ? '1' : '0']);
        flash(!empty($_POST['posilat']) ? 'Doklady se budou po spárování platby posílat zákazníkům samy.' : 'Automatické posílání dokladů zákazníkům je vypnuté.');
        presmeruj('/?r=doklady&karta=firmy');
    }
    if ($akce === 'zpetne' && $admin) {
        $n = 0; $bez = 0;
        foreach (doklady_bez_dokladu() as $p) {
            $pk = q1('SELECT * FROM poukazy WHERE id=?', [$p['poukaz_id']]);
            $firma = doklad_firma_platby($p);
            if (!$pk || !$firma) { $bez++; continue; }
            [$id] = doklad_vystav($pk, $firma, $p, (string)$p['prijato'], (int)$p['castka_hal']);
            if ($id) $n++;
        }
        flash("Zpětně vystaveno dokladů: $n." . ($bez ? " Bez dokladu zůstalo $bez plateb – účet, na který přišly, nemá přiřazenou firmu." : '') . ' Zákazníkům se nic neposlalo.');
        presmeruj('/?r=doklady');
    }
    if ($akce === 'rucne') {
        $cislo = trim((string)($_POST['cislo'] ?? ''));
        $pk = q1('SELECT * FROM poukazy WHERE vs=? OR kod=? ORDER BY id DESC', [$cislo, strtoupper($cislo)]);
        $firma = q1('SELECT * FROM firmy WHERE id=?', [(int)($_POST['firma'] ?? 0)]);
        $dat = (string)($_POST['datum'] ?? '');
        if (!$pk) flash("Poukaz s číslem objednávky nebo kódem „{$cislo}“ jsem nenašel.", 'err');
        elseif (!$firma) flash('Vyberte firmu.', 'err');
        elseif (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $dat)) flash('Vyplňte datum přijetí platby.', 'err');
        else {
            [$id, $ch] = doklad_vystav($pk, $firma, null, $dat . ' 12:00:00', (int)$pk['hodnota'] * 100);
            if (!$id) flash((string)$ch, 'err');
            else {
                $d = q1('SELECT cislo FROM doklady WHERE id=?', [$id]);
                $t = "Doklad $d[cislo] vystaven.";
                if (!empty($_POST['poslat'])) { [$tt, $typ] = doklad_posli($id); $t .= ' ' . $tt; if ($typ !== 'ok') { flash($t, 'err'); presmeruj($zpet); } }
                flash($t);
            }
        }
        presmeruj($zpet);
    }
    if ($akce === 'poslat') {
        [$t, $typ] = doklad_posli((int)($_POST['id'] ?? 0));
        flash($t, $typ === 'ok' ? 'ok' : 'err');
        presmeruj($zpet);
    }
    if ($akce === 'storno' && $admin) {
        $d = q1('SELECT * FROM doklady WHERE id=?', [(int)($_POST['id'] ?? 0)]);
        if ($d && !$d['storno']) { q('UPDATE doklady SET storno=1 WHERE id=?', [$d['id']]); zapis_log('doklad_storno', $d['cislo']); flash("Doklad $d[cislo] je stornovaný. Číslo zůstává v řadě, v přehledu a v exportu je označený jako storno."); }
        presmeruj($zpet);
    }
    presmeruj('/?r=doklady');
}

function stranka_doklady(array $u): void
{
    vyzaduj_tym();   // admin nebo hlavní pracovník; firmy a účty mění jen admin
    $admin = je_admin($u);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') doklady_akce($u);

    $firmy = doklad_firmy();
    $fid = (int)($_GET['firma'] ?? 0);
    $mesic = preg_match('~^\d{4}-\d{2}$~', (string)($_GET['mesic'] ?? '')) ? (string)$_GET['mesic'] : date('Y-m');
    $kde = "substr(d.zaplaceno,1,7)=?"; $par = [$mesic];
    if ($fid) { $kde .= ' AND d.firma_id=?'; $par[] = $fid; }
    $doklady = q("SELECT d.*, f.nazev AS firma_nazev, pk.kod AS poukaz_kod FROM doklady d LEFT JOIN firmy f ON f.id=d.firma_id LEFT JOIN poukazy pk ON pk.id=d.poukaz_id
                  WHERE $kde ORDER BY d.firma_id, d.poradi", $par)->fetchAll(PDO::FETCH_ASSOC);

    // export pro účetní
    $ex = (string)($_GET['export'] ?? '');
    if ($ex === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="doklady-' . $mesic . ($fid ? '-firma' . $fid : '') . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF");
        fputcsv($o, ['Číslo dokladu', 'Datum vystavení', 'Datum přijetí platby', 'Firma', 'IČO', 'Na účet', 'Variabilní symbol', 'Částka Kč', 'Odběratel', 'E-mail', 'Položka', 'Kód poukazu', 'Storno'], ';');
        foreach ($doklady as $d) {
            $f = json_decode((string)$d['dodavatel'], true) ?: [];
            fputcsv($o, [$d['cislo'], date('j.n.Y', strtotime($d['vystaveno'])), date('j.n.Y', strtotime($d['zaplaceno'])), $f['nazev'] ?? '', $f['ico'] ?? '', $d['na_ucet'], $d['vs'],
                number_format($d['castka_hal'] / 100, 2, ',', ''), $d['odberatel'], $d['odberatel_email'], $d['popis'], $d['poukaz_kod'], $d['storno'] ? 'ano' : ''], ';');
        }
        exit;
    }
    if ($ex === 'pdf') {
        if (!$doklady) { flash('V tomto výběru nejsou žádné doklady.', 'err'); presmeruj('/?r=doklady&mesic=' . $mesic . ($fid ? '&firma=' . $fid : '')); }
        try { $pdf = doklady_pdf($doklady); } catch (Throwable $e) { http_response_code(500); exit('PDF se nepodařilo vytvořit: ' . h($e->getMessage())); }
        doklady_posli_pdf($pdf, 'doklady-' . $mesic . ($fid ? '-firma' . $fid : '') . '.pdf', true);
    }

    $karta = ($_GET['karta'] ?? '') === 'firmy' ? 'firmy' : 'doklady';
    $bez = doklady_bez_dokladu();
    $bezFirmy = ['ano' => 0, 'ne' => 0, 'ucty' => []];
    foreach ($bez as $p) { $f = doklad_firma_platby($p); if ($f) $bezFirmy['ano']++; else { $bezFirmy['ne']++; $bezFirmy['ucty'][(string)($p['na_ucet'] ?: 'účet v avízu chybí')] = 1; } }
    $mesice = q("SELECT DISTINCT substr(zaplaceno,1,7) AS m FROM doklady ORDER BY m DESC")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array($mesic, $mesice, true)) array_unshift($mesice, $mesic);
    $zpet = 'mesic=' . $mesic . ($fid ? '&firma=' . $fid : '');
    $aktUcet = salon_ucet(); $aktFirma = doklad_firma_uctu($aktUcet);
    hlavicka('Doklady', 'doklady'); ?>
    <style>
      .dk-tabs{display:flex;gap:8px;margin:0 0 12px}.dk-tabs a{flex:1;text-align:center}
      .dk-tbl td,.dk-tbl th{padding:8px 10px;text-align:left;vertical-align:middle}.dk-tbl td.c,.dk-tbl th.c{text-align:right;white-space:nowrap}
      .dk-wrap{overflow-x:auto}.dk-storno td{color:#9ca3af;text-decoration:line-through}.dk-storno td.akce{text-decoration:none}
      .dk-firma{border:1px solid #e5ded3;border-radius:12px;padding:14px;margin:0 0 14px}
      .dk-var{background:#fff7e6;border:1px solid #f0d9a8;border-radius:10px;padding:10px 12px;margin:10px 0}
      .dk-akce form{display:inline}
      .dk-prep{background:#f6f3ee;border-radius:12px;padding:14px;margin:0 0 16px}
      .dk-prep-r{display:flex;align-items:center;justify-content:space-between;gap:10px;background:#fff;border:1px solid #e5ded3;border-radius:10px;padding:10px 12px;margin:0 0 8px}
      .dk-prep-r.akt{border-color:#15803d;background:#f0fdf4}.dk-akt{color:#15803d;font-weight:700;white-space:nowrap}
    </style>
    <div class="dk-tabs">
      <a class="btn <?= $karta === 'doklady' ? 'primary' : '' ?>" href="/?r=doklady">🧾 Doklady</a>
      <a class="btn <?= $karta === 'firmy' ? 'primary' : '' ?>" href="/?r=doklady&amp;karta=firmy">🏢 Firmy a účty</a>
    </div>
    <?php if (!$firmy): ?>
      <div class="dk-var">Zatím není nastavená žádná firma. Doklady se začnou vystavovat, až na kartě <a href="/?r=doklady&amp;karta=firmy">Firmy a účty</a> přiřadíte firmu k bankovnímu účtu.</div>
    <?php elseif ($aktUcet !== '' && !$aktFirma): ?>
      <div class="dk-var">Účet pro nové objednávky <b><?= h($aktUcet) ?></b> (Nastavení → Poukazy a platba) nemá přiřazenou firmu – k platbám na něj se doklad nevystaví. <a href="/?r=doklady&amp;karta=firmy">Doplnit</a></div>
    <?php endif; ?>

    <?php if ($karta === 'firmy'): ?>
    <section class="card">
      <h2>🏢 Firmy a účty</h2>
      <p class="muted small">Ke každému bankovnímu účtu patří firma, která na něj přijímá platby. Podle účtu z avíza banky kartotéka pozná, na kterou firmu doklad vystavit. Každá firma má vlastní číselnou řadu dokladů.
        Účet, který se ukazuje zákazníkům u nových objednávek, se nastavuje v <a href="/?r=nastaveni#poukazy-platba">Nastavení → Poukazy a platba</a><?= $aktUcet !== '' ? ' (teď <b>' . h($aktUcet) . '</b>' . ($aktFirma ? ' – ' . h($aktFirma['nazev']) : '') . ')' : '' ?>.</p>
      <?php if (!$admin): ?><p class="muted">Firmy a účty může měnit jen admin.</p><?php endif; ?>
      <?php if ($firmy): ?>
      <div class="dk-prep">
        <h3 style="margin:0 0 8px">🔀 Na který účet se platí nové objednávky</h3>
        <?php foreach ($firmy as $f): $akt = $aktFirma && (int)$aktFirma['id'] === (int)$f['id']; ?>
        <form method="post" class="dk-prep-r <?= $akt ? 'akt' : '' ?>"><?= csrf_pole() ?><input type="hidden" name="akce" value="pouzit"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
          <div><b><?= h($f['nazev'] !== '' ? $f['nazev'] : 'Firma bez názvu') ?></b><div class="muted small"><?= h($f['ucet']) ?> · IČO <?= h($f['ico']) ?></div></div>
          <?php if ($akt): ?><span class="dk-akt">✅ Používá se</span>
          <?php elseif ($admin): ?><button class="btn primary" data-confirm="Přepnout platby za nové objednávky na účet <?= h($f['ucet']) ?> (<?= h($f['nazev']) ?>)?">Přepnout sem</button><?php endif; ?>
        </form>
        <?php endforeach; ?>
        <p class="muted small" style="margin:8px 0 0">Přepnutí platí hned pro nové objednávky: číslo účtu a QR platba v e-mailu i na webu. Dříve odeslané objednávky mají v e-mailu původní účet – zaplatí-li zákazník na něj, platba se spáruje stejně a doklad se vystaví na firmu toho účtu. Na obou účtech musí být v bance zapnuté posílání avíz.</p>
      </div>
      <?php endif; ?>
      <?php foreach (array_merge($firmy, $admin ? [['id' => 0, 'ucet' => '', 'ico' => '', 'nazev' => '', 'sidlo' => '', 'dic' => '', 'platce_dph' => 0, 'rada' => '', 'poznamka' => '']] : []) as $f):
          $pocet = $f['id'] ? (int)(q1('SELECT COUNT(*) AS n FROM doklady WHERE firma_id=?', [$f['id']])['n'] ?? 0) : 0; ?>
      <form method="post" class="dk-firma"><?= csrf_pole() ?>
        <input type="hidden" name="akce" value="firma"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
        <h3 style="margin-top:0"><?= $f['id'] ? h($f['nazev'] !== '' ? $f['nazev'] : 'Firma bez názvu') . ' <span class="muted small">· vystaveno dokladů: ' . $pocet . '</span>' : '➕ Přidat firmu a účet' ?></h3>
        <div class="grid3">
          <label>Číslo účtu<input name="ucet" value="<?= h($f['ucet']) ?>" placeholder="123456789/5500" inputmode="numeric" autocomplete="off" <?= $admin ? 'required' : 'disabled' ?>></label>
          <label>IČO<input name="ico" value="<?= h($f['ico']) ?>" placeholder="12345678" inputmode="numeric" maxlength="8" autocomplete="off" <?= $admin ? '' : 'disabled' ?>></label>
          <?php if ($admin): ?><label>&nbsp;<button class="btn" name="ares" value="1" style="width:100%">🔎 Načíst z ARES</button></label><?php endif; ?>
        </div>
        <div class="grid3">
          <label>Název firmy / jméno<input name="nazev" value="<?= h($f['nazev']) ?>" <?= $admin ? '' : 'disabled' ?>></label>
          <label>Sídlo<input name="sidlo" value="<?= h($f['sidlo']) ?>" <?= $admin ? '' : 'disabled' ?>></label>
          <label>DIČ<input name="dic" value="<?= h($f['dic']) ?>" <?= $admin ? '' : 'disabled' ?>></label>
        </div>
        <div class="grid3">
          <label class="check"><input type="checkbox" name="platce_dph" value="1" <?= $f['platce_dph'] ? 'checked' : '' ?> <?= $admin ? '' : 'disabled' ?>> Plátce DPH</label>
          <label>Řada dokladů (písmena a číslice)<input name="rada" value="<?= h($f['rada']) ?>" placeholder="<?= $f['id'] ? '' : 'doplní se sama, např. PD1' ?>" maxlength="8" <?= $admin && !$pocet ? '' : 'readonly' ?>></label>
        </div>
        <label>Text pod částkou na dokladu (nepovinné – např. poznámka od účetní)<input name="poznamka" value="<?= h($f['poznamka']) ?>" maxlength="300" <?= $admin ? '' : 'disabled' ?>></label>
        <?php if ($f['id']): ?><p class="muted small">Číslo dokladu: <b><?= h(($f['rada'] !== '' ? $f['rada'] : 'PD' . $f['id']) . '-' . date('y') . '-0001') ?></b>, další pořadové číslo se přidává samo, každý rok od 0001.</p><?php endif; ?>
        <?php if ($admin): ?><button class="btn primary"><?= $f['id'] ? 'Uložit' : 'Přidat' ?></button><?php endif; ?>
      </form>
      <?php if ($admin && $f['id'] && !$pocet): ?><form method="post" style="margin:-8px 0 14px"><?= csrf_pole() ?><input type="hidden" name="akce" value="firma_smaz"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="btn small" data-confirm="Smazat firmu <?= h($f['nazev']) ?>?">Smazat tuto firmu</button></form><?php endif; ?>
      <?php endforeach; ?>
    </section>
    <?php if ($admin): ?>
    <section class="card">
      <h2>✉️ Posílání zákazníkům</h2>
      <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="posilat">
        <label class="check"><input type="checkbox" name="posilat" value="1" <?= nastaveni('doklady_posilat', '1') === '1' ? 'checked' : '' ?>> Po spárování platby poslat doklad zákazníkovi e-mailem (PDF v příloze, samostatný e-mail vedle poukazu)</label>
        <button class="btn">Uložit</button>
      </form>
    </section>
    <?php endif; ?>

    <?php else: ?>
    <?php if ($bez): ?>
    <section class="card">
      <h2>⏳ Spárované platby bez dokladu: <?= count($bez) ?></h2>
      <p>Pro <b><?= $bezFirmy['ano'] ?></b> z nich je známá firma (podle účtu, na který platba přišla)<?= $bezFirmy['ne'] ? ', u <b>' . $bezFirmy['ne'] . '</b> ne – účet nemá přiřazenou firmu: ' . h(implode(', ', array_keys($bezFirmy['ucty']))) : '' ?>.</p>
      <?php if ($admin && $bezFirmy['ano']): ?>
      <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="zpetne">
        <button class="btn primary" data-confirm="Vystavit zpětně <?= $bezFirmy['ano'] ?> dokladů? Čísla se přidělí podle data platby. Zákazníkům se nic nepošle.">Vystavit <?= $bezFirmy['ano'] ?> dokladů zpětně</button>
        <span class="muted small">Zákazníkům se nic neposílá – jednotlivý doklad pošlete tlačítkem v přehledu.</span>
      </form>
      <?php elseif (!$admin): ?><p class="muted small">Zpětné vystavení může spustit jen admin.</p><?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="card">
      <h2>🧾 Doklady o přijaté platbě</h2>
      <form method="get" class="grid3" style="align-items:end">
        <input type="hidden" name="r" value="doklady">
        <label>Měsíc (podle data platby)<select name="mesic" onchange="this.form.submit()"><?php foreach ($mesice as $m): ?><option value="<?= h($m) ?>" <?= $m === $mesic ? 'selected' : '' ?>><?= h(date('n/Y', strtotime($m . '-01'))) ?></option><?php endforeach; ?></select></label>
        <label>Firma<select name="firma" onchange="this.form.submit()"><option value="0">všechny</option><?php foreach ($firmy as $f): ?><option value="<?= (int)$f['id'] ?>" <?= $fid === (int)$f['id'] ? 'selected' : '' ?>><?= h($f['nazev']) ?> (<?= h($f['ucet']) ?>)</option><?php endforeach; ?></select></label>
        <noscript><button class="btn">Zobrazit</button></noscript>
      </form>
      <?php $soucet = 0; $pocet = 0; $poFirmach = [];
        foreach ($doklady as $d) if (!$d['storno']) { $soucet += (int)$d['castka_hal']; $pocet++; $poFirmach[(string)$d['firma_nazev']] = ($poFirmach[(string)$d['firma_nazev']] ?? 0) + (int)$d['castka_hal']; } ?>
      <p><b><?= $pocet ?></b> dokladů, celkem <b><?= h(doklad_kc($soucet)) ?></b><?php if (count($poFirmach) > 1) foreach ($poFirmach as $n => $kc) echo ' · ' . h($n) . ': ' . h(doklad_kc($kc)); ?></p>
      <?php if ($doklady): ?>
      <p><a class="btn" href="/?r=doklady&amp;<?= h($zpet) ?>&amp;export=pdf">⬇️ Všechny doklady v PDF</a>
         <a class="btn" href="/?r=doklady&amp;<?= h($zpet) ?>&amp;export=csv">⬇️ Výpis pro účetní (CSV, otevře Excel)</a></p>
      <div class="dk-wrap"><table class="tbl dk-tbl">
        <tr><th>Číslo</th><th>Platba</th><th>Odběratel</th><th>Položka</th><th class="c">Částka</th><th>Firma</th><th></th></tr>
        <?php foreach ($doklady as $d): ?>
        <tr class="<?= $d['storno'] ? 'dk-storno' : '' ?>">
          <td style="white-space:nowrap"><a href="/?r=doklad_pdf&amp;id=<?= (int)$d['id'] ?>" target="_blank"><?= h($d['cislo']) ?></a></td>
          <td style="white-space:nowrap"><?= h(date('j. n.', strtotime($d['zaplaceno']))) ?><div class="muted small">VS <?= h($d['vs']) ?></div></td>
          <td><?= h($d['odberatel']) ?><div class="muted small"><?= h($d['odberatel_email']) ?></div></td>
          <td><a href="/?r=poukaz&amp;id=<?= (int)$d['poukaz_id'] ?>"><?= h($d['popis']) ?></a></td>
          <td class="c"><?= h(doklad_kc((int)$d['castka_hal'])) ?></td>
          <td><?= h($d['firma_nazev']) ?></td>
          <td class="akce dk-akce" style="white-space:nowrap">
            <?php if ($d['storno']): ?>storno<?php else: ?>
            <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="poslat"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="zpet" value="<?= h($zpet) ?>">
              <button class="btn small" data-confirm="Poslat doklad <?= h($d['cislo']) ?> na <?= h($d['odberatel_email']) ?>?"><?= $d['odeslano'] ? '✉️ Poslat znovu' : '✉️ Poslat' ?></button></form>
            <?php if ($admin): ?><form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="storno"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="zpet" value="<?= h($zpet) ?>">
              <button class="btn small" data-confirm="Stornovat doklad <?= h($d['cislo']) ?>? Číslo zůstane v řadě.">Storno</button></form><?php endif; ?>
            <?php if ($d['odeslano']): ?><div class="muted small">odesláno <?= h(date('j. n. H:i', strtotime($d['odeslano']))) ?></div><?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </table></div>
      <?php else: ?><p class="muted">V tomto měsíci zatím žádný doklad není.</p><?php endif; ?>
    </section>
    <?php if ($firmy): ?>
    <section class="card">
      <h2>✍️ Vystavit doklad ručně</h2>
      <p class="muted small">Pro platbu převodem, kterou jste označili jako zaplacenou ručně (kartotéka k ní nemá avízo z banky). Částka se vezme z hodnoty poukazu.</p>
      <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="rucne"><input type="hidden" name="zpet" value="<?= h($zpet) ?>">
        <div class="grid3">
          <label>Číslo objednávky (VS) nebo kód poukazu<input name="cislo" required autocomplete="off" placeholder="26203"></label>
          <label>Firma (účet, na který platba přišla)<select name="firma"><?php foreach ($firmy as $f): ?><option value="<?= (int)$f['id'] ?>" <?= $aktFirma && (int)$aktFirma['id'] === (int)$f['id'] ? 'selected' : '' ?>><?= h($f['nazev']) ?> (<?= h($f['ucet']) ?>)</option><?php endforeach; ?></select></label>
          <label>Datum přijetí platby<input type="date" name="datum" value="<?= h(date('Y-m-d')) ?>" required></label>
        </div>
        <label class="check"><input type="checkbox" name="poslat" value="1"> Rovnou poslat zákazníkovi e-mailem</label>
        <button class="btn primary">Vystavit doklad</button>
      </form>
    </section>
    <?php endif; ?>
    <?php endif;
    paticka();
}
