<?php
declare(strict_types=1);

/**
 * Dárkový poukaz salonu: návrh ve stylu webu 11/2026 (app/poukaz/sablona.pdf = obrázek z assets/poukaz-navrh/poukaz-navrh.html;
 * původní návrh salonu zůstává v app/poukaz/darkovy-poukaz-original.pdf) + vyplněná políčka
 * „Jméno“, „Procedura“, „Platnost“ a kód poukazu s QR.
 *
 * Jak se PDF vyrábí (bez PDF knihovny a bez rozšíření GD, na NAS běží holý php:8.3-cli):
 *  - app/poukaz/sablona.pdf je jednostránkové PDF s obrázkem návrhu (klasická xref tabulka, políčka na stejných místech jako v originálu),
 *  - k šabloně se připojí „přírůstková aktualizace“ PDF: písmo (podmnožina Gelasio, OFL), obsah stránky s texty
 *    a QR a nový objekt stránky; původní návrh se tím nijak nemění,
 *  - totéž (text + QR) umí poukaz_html() pro tisk z prohlížeče a e-mail zákazníkovi dostane PDF jako přílohu.
 */

const POUKAZ_SIRKA = 595.276;                 // šířka stránky v bodech (210 mm)
const POUKAZ_VYSKA = 283.465;                 // výška stránky v bodech (100 mm)
/** Políčka ve spodním pruhu (vzhledy 11/2026): [zleva, zprava] v bodech od levého okraje. Svisle jsou všechna stejná. */
const POUKAZ_POLE = ['pro' => [28.0, 153.0], 'od' => [160.0, 285.0], 'platnost' => [292.0, 387.0]];
const POUKAZ_POLE_Y = [184.0, 214.0];         // horní a dolní okraj políček (od horního okraje stránky)
const POUKAZ_ZAKLADNI_LINKA = 207.0;          // na které výšce (od horního okraje) leží písmo ve vyplněném políčku
const POUKAZ_ODSAZENI = 6.0;                  // odsazení textu od levé hrany políčka (pt)
const POUKAZ_VELIKOST = 11.0;                 // největší a nejmenší velikost písma v políčku (pt)
const POUKAZ_VELIKOST_MIN = 6.5;
const POUKAZ_BARVA_TEXTU = [0.16, 0.12, 0.09]; // tmavě hnědá na světlém pruhu (políčka a číslo)
/** QR kód v rámečku vpravo ve spodním pruhu: [x, y shora, strana] včetně bílého okraje (pt). */
const POUKAZ_QR = [505.0, 180.0, 62.0];
/** Číslo poukazu tmavým písmem vlevo od QR (pod popiskem „Číslo poukazu"): [x zleva, základní linka shora, velikost]. */
const POUKAZ_KOD = [401.0, 204.0, 13.0];
/** Hodnota / služba v hlavičce podle třídy vzhledu: photo = na fotce vlevo, teak = tmavý vzhled vpravo od nadpisu, center = krémový na střed.
 *  [x, šířka, na střed, barva, 1 řádek: [velikost, linka], 2 řádky: [velikost, linka 1, linka 2]]. Stejně ve voucher.js. */
const POUKAZ_HERO = ['left' => [30.0, 300.0, false, [0.96, 0.91, 0.82], [21.0, 141.0], [18.0, 131.0, 153.0]],
                     'teak' => [180.0, 372.0, false, [0.96, 0.91, 0.82], [21.0, 125.0], [18.0, 104.0, 126.0]],
                     'center' => [297.638, 500.0, true, [0.16, 0.12, 0.09], [18.0, 135.0], [13.5, 127.5, 143.0]]];

function poukaz_dir(): string { return __DIR__ . '/poukaz'; }

// ---------- Motivy a vzhledy poukazu ----------
// POUKAZ_MOTIVY = dvě skupiny (dárkový / vánoční) kvůli Nastavení (vlastní podklad) a e-mailům.
const POUKAZ_MOTIVY = ['darkovy' => 'Dárkový', 'vanocni' => 'Vánoční'];
// POUKAZ_VZHLEDY = konkrétní vzhledy, ze kterých se vybírá (web i kartotéka). [název, skupina, třída hodnoty v hlavičce].
// Podklady (JPEG 210×100 mm) se nasazují z GitHubu (POUKAZ_PODKLADY), políčka Pro/Od/Platnost + QR + číslo na pevných místech.
const POUKAZ_VZHLEDY = [
    'darkovy-1' => ['Lotos a svíčka', 'darkovy', 'left'],
    'darkovy-2' => ['Wellness', 'darkovy', 'left'],
    'darkovy-3' => ['Krémová elegance', 'darkovy', 'center'],
    'darkovy-4' => ['Teaková s lotosem', 'darkovy', 'teak'],
    'vanocni-1' => ['Vánoční lotos', 'vanocni', 'left'],
    'vanocni-2' => ['Vánoční wellness', 'vanocni', 'left'],
    'vanocni-3' => ['Vánoční krémová', 'vanocni', 'center'],
    'vanocni-4' => ['Vánoční teaková', 'vanocni', 'teak'],
];
/** Normalizuje uložený motiv na platný klíč vzhledu (staré „darkovy“/„vanocni“ → varianta 1). */
function poukaz_vzhled(string $m): string
{
    if (isset(POUKAZ_VZHLEDY[$m])) return $m;
    if ($m === 'vanocni' || $m === '') return poukaz_motiv_vychozi();
    if ($m === 'darkovy') return 'darkovy-1';
    return poukaz_motiv_vychozi();
}
/** Třída hodnoty v hlavičce (left / center) podle vzhledu. */
function poukaz_vzhled_trida(string $m): string { return POUKAZ_VZHLEDY[poukaz_vzhled($m)][2] ?? 'left'; }
/** Název vzhledu nebo skupiny pro e-maily a popisky. */
function poukaz_motiv_nazev(string $m): string { return POUKAZ_VZHLEDY[$m][0] ?? (POUKAZ_MOTIVY[$m] ?? 'Dárkový'); }
/** Vzhledy jedné skupiny (darkovy / vanocni) jako [klíč => název]. */
function poukaz_vzhledy_skupiny(string $skupina): array
{
    $out = [];
    foreach (POUKAZ_VZHLEDY as $k => [$nazev, $sk]) if ($sk === $skupina) $out[$k] = $nazev;
    return $out;
}

/** Připravený vánoční návrh (oranžový návrh salonu s vánočním nápisem a ozdobami, tools/poukaz-vanocni-oranzovy.py) – stáhne se, dokud salon nenahraje vlastní. */
const POUKAZ_VANOCNI_VYCHOZI = ['https://raw.githubusercontent.com/kucerazdenek78-jpg/thaimost/8780a2eca264c6f5a7ada8b0ba76f4892c359fa8/assets/img/poukaz-pozadi-vanocni.jpg',
    'c9673e26c7ba4c5c6d66ba023a98fcedd71241db882d9435826661ad51d039a9'];
/** Dřívější připravené vánoční návrhy: pokud je salon pořád má (nenahrál vlastní), nahradí se aktuálním. */
const POUKAZ_VANOCNI_STARE = ['c1767b1a5b97d320b788be9bf631a3c7c9f9a34ff482c9329ee363a1b0063121'];

/** Podklad vzhledu / skupiny (JPEG 210 × 100 mm), nebo null.
 *  Konkrétní vzhled = nasazený podklad z app/poukaz/motivy/ (stažený přes poukaz_podklady).
 *  Skupina (darkovy / vanocni) = vlastní podklad nahraný salonem v data/ (vánoční se případně stáhne). */
function poukaz_motiv_jpg(string $m): ?string
{
    if (isset(POUKAZ_VZHLEDY[$m])) {
        try { poukaz_podklady(); } catch (Throwable $e) { error_log('podklady vzhledu: ' . $e->getMessage()); }
        $f = poukaz_dir() . "/motivy/poukaz-$m.jpg";
        return is_file($f) ? $f : null;
    }
    if (!isset(POUKAZ_MOTIVY[$m])) return null;
    $f = dirname(cfg()['db_path']) . "/poukaz-$m.jpg";
    if ($m === 'vanocni' && is_file($f)) poukaz_vanocni_obnov($f);
    if (!is_file($f) && $m === 'vanocni') poukaz_vanocni_stahni($f);
    return is_file($f) ? $f : null;
}

/** Jednou po změně připraveného návrhu: starý připravený vánoční podklad smaže (stáhne se nový); vlastní nahraný salonem nechá. */
function poukaz_vanocni_obnov(string $f): void
{
    static $hotovo = false;
    if ($hotovo) return;
    $hotovo = true;
    try {
        $verze = POUKAZ_VANOCNI_VYCHOZI[1];
        if ((string)nastaveni('vanocni_vychozi_verze', '') === $verze) return;
        if (in_array((string)hash_file('sha256', $f), POUKAZ_VANOCNI_STARE, true)) {
            @unlink($f);
            q("DELETE FROM nastaveni WHERE klic='vanocni_pokus'");
        }
        q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['vanocni_vychozi_verze', $verze]);
    } catch (Throwable $e) { error_log('vánoční poukaz: ' . $e->getMessage()); }
}

/** Vánoční návrh z GitHubu (kontrola SHA-256). Ne, když ho salon smazal; při chybě další pokus nejdřív za hodinu. */
function poukaz_vanocni_stahni(string $cil): void
{
    static $zkouseno = false;
    if ($zkouseno) return;
    $zkouseno = true;
    try {
        if ((string)nastaveni('vanocni_vychozi_ne', '') === '1') return;
        if ((int)nastaveni('vanocni_pokus', '0') > time() - 3600) return;
        q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['vanocni_pokus', (string)time()]);
        [$url, $hash] = POUKAZ_VANOCNI_VYCHOZI;
        $data = false;
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => 'kartoteka-thaimost']);
            $data = curl_exec($c);
            if (curl_getinfo($c, CURLINFO_RESPONSE_CODE) !== 200) $data = false;
            curl_close($c);
        } elseif (ini_get('allow_url_fopen')) $data = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 25]]));
        if (!is_string($data) || !hash_equals($hash, hash('sha256', $data))) return;
        $tmp = $cil . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $data) === strlen($data)) @rename($tmp, $cil); else @unlink($tmp);
    } catch (Throwable $e) { error_log('vánoční poukaz: ' . $e->getMessage()); }
}

/** Dá se motiv / vzhled použít? Vzhled jen s nasazeným podkladem; skupina darkovy vždy, vanocni s podkladem. */
function poukaz_motiv_dostupny(string $m): bool
{
    if (isset(POUKAZ_VZHLEDY[$m])) return poukaz_motiv_jpg($m) !== null;
    return $m === 'darkovy' || poukaz_motiv_jpg($m) !== null;
}

/** Vánoční období (Nastavení → Poukazy): v něm je vánoční motiv přednastavený. Výchozí 1. 11. – 24. 12. */
function poukaz_vanoce(?string $den = null): bool
{
    $md = date('m-d', strtotime($den ?? 'today'));
    $od = (string)nastaveni('vanoce_od', '11-01'); $do = (string)nastaveni('vanoce_do', '12-24');
    return $od <= $do ? ($md >= $od && $md <= $do) : ($md >= $od || $md <= $do);
}
/** Výchozí vzhled: ve vánočním období vánoční varianta 1, jinak dárková varianta 1. */
function poukaz_motiv_vychozi(): string { return poukaz_vanoce() ? 'vanocni-1' : 'darkovy-1'; }
/** Vzhled poukazu z uloženého motivu (vždy platný klíč vzhledu). */
function poukaz_motiv(array $p): string { return poukaz_vzhled((string)($p['motiv'] ?? '')); }

/** Adresa obrázku podkladu pro náhled (veřejná kopie v public/, v názvu čas změny kvůli mezipaměti prohlížeče). */
function poukaz_motiv_url(string $m): string
{
    $jpg = poukaz_motiv_jpg($m);
    if (!$jpg) { try { poukaz_podklady(); } catch (Throwable $e) {} return '/poukaz-pozadi.jpg?v=' . substr(POUKAZ_PODKLADY['public/poukaz-pozadi.jpg'], 0, 8); }
    $jmeno = "poukaz-motiv-$m-" . filemtime($jpg) . '.jpg';
    $pub = dirname(__DIR__) . "/public/$jmeno";
    if (!is_file($pub)) {
        foreach (glob(dirname(__DIR__) . "/public/poukaz-motiv-$m-*.jpg") ?: [] as $stary) @unlink($stary);
        if (!@copy($jpg, $pub)) return '/poukaz-pozadi.jpg?v=' . substr(POUKAZ_PODKLADY['public/poukaz-pozadi.jpg'], 0, 8);
    }
    return "/$jmeno";
}

/** PDF šablona (jedna stránka s obrázkem, klasická xref – stejná stavba jako app/poukaz/sablona.pdf) z JPEG. */
function poukaz_sablona_z_jpg(string $jpg): string
{
    $info = getimagesize($jpg);
    $data = (string)file_get_contents($jpg);
    $w = poukaz_cislo(POUKAZ_SIRKA); $hh = poukaz_cislo(POUKAZ_VYSKA);
    $obsah = "q $w 0 0 $hh 0 0 cm /Im1 Do Q";
    $cs = ($info['channels'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB';
    $obj = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Contents [4 0 R] /MediaBox [0 0 $w $hh] /Parent 2 0 R /Resources << /Font << >> /XObject << /Im1 5 0 R >> /ProcSet [/PDF /ImageC] >> /Type /Page >>",
        "<< /Length " . strlen($obsah) . " >>\nstream\n$obsah\nendstream",
        "<< /Type /XObject /Subtype /Image /Width $info[0] /Height $info[1] /ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($data) . " >>\nstream\n$data\nendstream",
    ];
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $off = [];
    foreach ($obj as $i => $o) { $off[] = strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n"; }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
    foreach ($off as $o) $pdf .= sprintf("%010d 00000 n \n", $o);
    return $pdf . "trailer\n<< /Size " . (count($obj) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/** Cesta k PDF šabloně motivu: nahraný podklad (šablona se vytvoří a uloží vedle), jinak výchozí návrh. */
function poukaz_sablona(string $m): string
{
    $jpg = poukaz_motiv_jpg($m);
    if (!$jpg) return poukaz_dir() . '/sablona.pdf';
    $pdf = substr($jpg, 0, -4) . '.pdf';
    if (!is_file($pdf) || filemtime($pdf) < filemtime($jpg)) {
        $tmp = $pdf . '.tmp' . getmypid();
        if (@file_put_contents($tmp, poukaz_sablona_z_jpg($jpg)) === false || !@rename($tmp, $pdf)) { @unlink($tmp); throw new RuntimeException('Šablonu poukazu se nepodařilo uložit.'); }
    }
    return $pdf;
}

/** Uloží nahraný podklad motivu (JPEG, poměr stran 210:100). Vrací chybu nebo null. */
function poukaz_motiv_nahraj(string $m, array $soubor): ?string
{
    if (!isset(POUKAZ_MOTIVY[$m])) return 'Neznámý motiv.';
    if (($soubor['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($soubor['tmp_name'])) return 'Soubor se nenahrál (možná je moc velký).';
    if ($soubor['size'] > 8 * 1024 * 1024) return 'Soubor je větší než 8 MB.';
    $i = @getimagesize($soubor['tmp_name']);
    if (!$i || $i[2] !== IMAGETYPE_JPEG) return 'Podklad musí být obrázek JPEG (.jpg).';
    if (!empty($i['channels']) && $i['channels'] === 4) return 'JPEG v barvách CMYK neumím vložit do PDF – uložte ho jako RGB.';
    $pomer = $i[0] / $i[1];
    if ($pomer < 2.0 || $pomer > 2.2) return sprintf('Podklad má poměr stran %.2f : 1, potřeba je 2,1 : 1 (210 × 100 mm, např. 2381 × 1134 px).', $pomer);
    if ($i[0] < 1200) return 'Podklad je moc malý – pro tisk aspoň 1200 px na šířku (ideálně 2381 × 1134 px).';
    $cil = dirname(cfg()['db_path']) . "/poukaz-$m.jpg";
    if (!move_uploaded_file($soubor['tmp_name'], $cil)) return 'Podklad se nepodařilo uložit.';
    @touch($cil);
    try { poukaz_sablona($m); poukaz_motiv_url($m); } catch (Throwable $e) { return $e->getMessage(); }
    return null;
}

function poukaz_motiv_smaz(string $m): void
{
    if ($m === 'vanocni') q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['vanocni_vychozi_ne', '1']);   // připravený návrh už nestahovat
    $f = dirname(cfg()['db_path']) . "/poukaz-$m";
    @unlink("$f.jpg"); @unlink("$f.pdf");
    foreach (glob(dirname(__DIR__) . "/public/poukaz-motiv-$m-*.jpg") ?: [] as $stary) @unlink($stary);
}

/**
 * Podklady poukazu (PDF šablona, písmo, obrázek) a knihovna pro QR kód (app/qrcode.php) se nasazují spolu s kódem, ale na NAS
 * je nelze nahrát přes textové rozhraní, proto je kartotéka při prvním použití poukazu sama stáhne z GitHubu. Stahuje se pevný
 * commit (adresa se nemění) a každý soubor se před uložením ověří podle SHA-256, takže nelze podstrčit jiný obsah.
 * Soubory, které už na disku jsou, se nestahují. Při změně podkladů se tady změní commit a součty.
 */
const POUKAZ_ZDROJ = 'https://raw.githubusercontent.com/kucerazdenek78-jpg/thaimost/5381a38586c2c9e062eff7e1da9967de983b8667/kartoteka/';
const POUKAZ_PODKLADY = [   // cesta v kartotéce => SHA-256
    'app/poukaz/sablona.pdf' => '3cca0433bba07b83f97a5e76f325769d2a2a2512da78c9e3f7238c917c4207c5',
    'app/poukaz/pismo.ttf' => '795ff699ad2fdcfa5ce3585f35e0e8938b739d2cb30ae55961aeccd7fe514a19',
    'app/poukaz/pismo.json' => '5cf0f3b764a94b785a314744988e60a4f7a971dffb2c1a74411100cde768bbbb',
    'app/poukaz/darkovy-poukaz-original.pdf' => '2379a9a63d8d6f0dd0116bc4fecaccedf010f657e78d82d6aa531cf441abff6c',
    'public/poukaz-pozadi.jpg' => '0ad6943bfd6834cc3bdca949f16c3c1d1fad0de53447c1164dd57bf59b437ec1',
    'app/qrcode.php' => '839337a00e1ab8be1916ab20702d724aa41cdd7991dd7fc8187ffbc602998b4e',   // knihovna QR (MIT)
    // vzhledy poukazu (JPEG 210×100 mm) – stáhnou se při prvním použití (nelze přes textový deploy)
    'app/poukaz/motivy/poukaz-darkovy-1.jpg' => 'c567c21cb616314fc09a679f3a8d8c9846d4733a1ce811be3fe5d58a54db89cc',
    'app/poukaz/motivy/poukaz-darkovy-2.jpg' => '912022c63b1f2a076591185ce9138c5812623da875c9b8bce0e0916ecdbe7f64',
    'app/poukaz/motivy/poukaz-darkovy-3.jpg' => '85b14012b52e7e90868925352e8bb9111f678fd11e86b7fe1ac71d2181cfb219',
    'app/poukaz/motivy/poukaz-darkovy-4.jpg' => '1c44651f14178ddcde0fdcbda9bbf0136d1cb3b40a70668305751063354ff2a0',
    'app/poukaz/motivy/poukaz-vanocni-1.jpg' => '1f5f9c8612695be98b48139429ea60eec2062889765584dca820cf29b988e358',
    'app/poukaz/motivy/poukaz-vanocni-2.jpg' => '6c69d6e459b75c4938d42edef5bb0f08873ed7eb592d2448f6e05b7b1c744ad6',
    'app/poukaz/motivy/poukaz-vanocni-3.jpg' => 'd8eae66835a617dfb167ad9b056f625c14c2535bb14172327a10d4c53bcae23f',
    'app/poukaz/motivy/poukaz-vanocni-4.jpg' => '24a0e8c0ac07e92a86a3884a3655f69f0b57b8eda8e9e6ba2ff3a9d4d0332a06',
];

/** Zajistí, že všechny podklady poukazu jsou na disku; chybějící stáhne a ověří. Při neúspěchu vyhodí výjimku s návodem. */
function poukaz_podklady(): void
{
    static $hotovo = false;
    if ($hotovo) return;
    $koren = dirname(__DIR__);
    // po změně podkladů (jiný commit) se soubory na disku jednou ověří a staré (jiný součet) se stáhnou znovu
    $znacka = "$koren/app/poukaz/.zdroj";
    $overit = @file_get_contents($znacka) !== POUKAZ_ZDROJ;
    $zapsat = $overit;
    foreach (POUKAZ_PODKLADY as $cesta => $hash) {
        $f = "$koren/$cesta";
        if (is_file($f) && (!$overit || hash_equals($hash, (string)hash_file('sha256', $f)))) continue;
        $url = POUKAZ_ZDROJ . $cesta;
        $data = false;
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => 'kartoteka-thaimost']);
            $data = curl_exec($c);
            if (curl_getinfo($c, CURLINFO_RESPONSE_CODE) !== 200) $data = false;
            curl_close($c);
        } elseif (ini_get('allow_url_fopen')) {
            $data = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 40, 'user_agent' => 'kartoteka-thaimost']]));
        }
        $ruka = "Nahrajte ho ručně do složky kartotéky na NAS (je v repozitáři kucerazdenek78-jpg/thaimost jako kartoteka/$cesta).";
        $ok = is_string($data) && $data !== '' && hash_equals($hash, hash('sha256', $data));
        if (!$ok && is_file($f)) { $zapsat = false; continue; }   // starší verze na disku zůstane, zkusí se příště
        if (!is_string($data) || $data === '') throw new RuntimeException("Podklad poukazu $cesta chybí a nepodařilo se ho stáhnout z GitHubu. $ruka");
        if (!hash_equals($hash, hash('sha256', $data))) throw new RuntimeException("Podklad poukazu $cesta se stáhl poškozený (nesedí kontrolní součet). $ruka");
        if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0775, true)) throw new RuntimeException("Nejde vytvořit složku pro $cesta. $ruka");
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $f)) { @unlink($tmp); throw new RuntimeException("Podklad poukazu $cesta se nepodařilo uložit na disk. $ruka"); }
    }
    if ($zapsat && is_dir("$koren/app/poukaz")) @file_put_contents($znacka, POUKAZ_ZDROJ);
    $hotovo = true;
}

/** Metriky písma (mapa Unicode → glyf, šířky, rozměry). */
function poukaz_pismo(): array
{
    static $m = null;
    poukaz_podklady();
    return $m ??= json_decode((string)file_get_contents(poukaz_dir() . '/pismo.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** Zbaví text řídicích znaků a znaků, které písmo nemá (ty nahradí otazníkem). */
function poukaz_ocisti(string $t): string
{
    $m = poukaz_pismo();
    $t = trim((string)preg_replace('~[\s\x{00A0}]+~u', ' ', $t));
    $o = '';
    foreach (mb_str_split($t) as $ch) $o .= isset($m['gid'][(string)mb_ord($ch)]) ? $ch : '?';
    return $o;
}

/** Šířka textu v bodech při dané velikosti písma. */
function poukaz_sirka(string $t, float $velikost): float
{
    $m = poukaz_pismo();
    $w = 0;
    foreach (mb_str_split($t) as $ch) $w += $m['adv'][$m['gid'][(string)mb_ord($ch)] ?? 0];
    return $w * $velikost / $m['upm'];
}

/** Vloží text do šířky $max: nejdřív zmenší písmo, když ani to nestačí, zkrátí ho třemi tečkami. Vrací [text, velikost]. */
function poukaz_vlozit(string $t, float $max, float $velikost = POUKAZ_VELIKOST): array
{
    $t = poukaz_ocisti($t);
    for ($v = $velikost; $v >= POUKAZ_VELIKOST_MIN - 1e-6; $v -= 0.25) {
        if (poukaz_sirka($t, $v) <= $max) return [$t, $v];
    }
    $v = POUKAZ_VELIKOST_MIN;
    while (mb_strlen($t) > 1 && poukaz_sirka($t . '…', $v) > $max) $t = rtrim(mb_substr($t, 0, -1));
    return [$t . '…', $v];
}

/** Název procedury co největším písmem: na jeden řádek, dokud neklesne pod velikost dvou řádků, jinak na dva. Vrací [[text, velikost, linka], …]. */
function poukaz_hero_radky(string $t, float $max, array $h1, array $h2): array
{
    $t = poukaz_ocisti($t);
    for ($v = $h1[0]; $v >= $h2[0] - 1e-6; $v -= 0.25) if (poukaz_sirka($t, $v) <= $max) return [[$t, $v, $h1[1]]];
    $slova = preg_split('~\s+~u', $t, -1, PREG_SPLIT_NO_EMPTY);
    for ($v = $h2[0]; $v >= POUKAZ_VELIKOST_MIN - 1e-6; $v -= 0.25) {
        $nej = null;   // zalomení, při kterém jsou řádky co nejvyrovnanější; přednostně před závorkou
        for ($i = 1; $i < count($slova); $i++) {
            $a = implode(' ', array_slice($slova, 0, $i)); $b = implode(' ', array_slice($slova, $i));
            $s = max(poukaz_sirka($a, $v), poukaz_sirka($b, $v));
            if ($s > $max) continue;
            if (str_starts_with($b, '(')) $s -= 1000;
            if (preg_match('~(^|\s)(\S|\+|do|na|za)$~u', $a)) $s += 500;   // předložka ani + nezůstanou na konci řádku
            if ($nej === null || $s < $nej[0]) $nej = [$s, $a, $b];
        }
        if ($nej) return [[$nej[1], $v, $h2[1]], [$nej[2], $v, $h2[2]]];
    }
    [$t, $v] = poukaz_vlozit($t, $max, $h1[0]);
    return [[$t, $v, $h1[1]]];
}

/** Co se na poukaz vyplní: políčka Pro / Od / Platnost (spodní pruh) a hodnota / služba v hlavičce. */
function poukaz_texty(array $p): array
{
    $out = [];
    $barva = POUKAZ_BARVA_TEXTU;
    $platnost = !empty($p['platnost_do']) && strtotime((string)$p['platnost_do']) ? 'do ' . date('j. n. Y', strtotime((string)$p['platnost_do'])) : '';
    $pole = ['pro' => trim((string)($p['pro_koho'] ?? '')), 'od' => trim((string)($p['od_koho'] ?? '')), 'platnost' => $platnost];
    foreach (POUKAZ_POLE as $k => [$x0, $x1]) {
        if (($pole[$k] ?? '') === '') continue;
        [$t, $v] = poukaz_vlozit($pole[$k], ($x1 - $x0) - 2 * POUKAZ_ODSAZENI);
        $out[$k] = ['text' => $t, 'x' => $x0 + POUKAZ_ODSAZENI, 'y' => POUKAZ_ZAKLADNI_LINKA, 'velikost' => $v, 'barva' => $barva];
    }
    // hlavička: konkrétní služba, jinak „v hodnotě X Kč"
    $hero = trim((string)($p['sluzba_text'] ?? ''));
    if ($hero === '' && (int)($p['hodnota'] ?? 0) > 0) $hero = 'v hodnotě ' . kc((int)$p['hodnota']);
    if ($hero !== '') {
        [$hx, $max, $stred, $hb, $h1, $h2] = POUKAZ_HERO[poukaz_vzhled_trida(poukaz_motiv($p))];
        foreach (poukaz_hero_radky($hero, $max, $h1, $h2) as $i => [$t, $v, $y]) {
            $out['hero' . ($i ?: '')] = ['text' => $t, 'x' => $stred ? $hx - poukaz_sirka($t, $v) / 2 : $hx, 'y' => $y, 'velikost' => $v, 'barva' => $hb];
        }
    }
    return $out;
}

/** Matice QR kódu (pole řádků po bitech) pro kód poukazu. */
function poukaz_qr(string $kod): array
{
    poukaz_podklady();
    require_once __DIR__ . '/qrcode.php';
    $qr = new QRCode();
    $qr->setErrorCorrectLevel(QR_ERROR_CORRECT_LEVEL_M);
    $qr->addData($kod);
    $qr->make();
    $n = $qr->getModuleCount();
    $m = [];
    for ($r = 0; $r < $n; $r++) for ($c = 0; $c < $n; $c++) $m[$r][$c] = $qr->isDark($r, $c);
    return $m;
}

// ---------------------------------------------------------------- PDF

function poukaz_cislo(float $x): string { return rtrim(rtrim(sprintf('%.3F', $x), '0'), '.') ?: '0'; }

function poukaz_hex(string $t): string
{
    $m = poukaz_pismo();
    $h = '';
    foreach (mb_str_split($t) as $ch) $h .= sprintf('%04X', $m['gid'][(string)mb_ord($ch)] ?? 0);
    return $h;
}

/** Obsah přidané vrstvy: vyplněné texty, kód a QR. */
function poukaz_vrstva(array $p): string
{
    $h = POUKAZ_VYSKA;
    $s = "q\n";
    foreach (poukaz_texty($p) as $t) {
        [$r, $g, $b] = $t['barva'];
        $s .= sprintf("BT /FT0 %s Tf %s %s %s rg 1 0 0 1 %s %s Tm <%s> Tj ET\n", poukaz_cislo($t['velikost']), poukaz_cislo($r), poukaz_cislo($g),
            poukaz_cislo($b), poukaz_cislo($t['x']), poukaz_cislo($h - $t['y']), poukaz_hex($t['text']));
    }
    $kod = trim((string)($p['kod'] ?? ''));
    if ($kod !== '') {
        $kod = poukaz_ocisti($kod);
        [$kx, $ky, $kv] = POUKAZ_KOD;   // kx = levá hrana, ky = základní linka shora, kv = velikost písma
        // číslo poukazu tmavým písmem na světlém pruhu (pod popiskem „Číslo poukazu" v podkladu)
        [$kr, $kg, $kb] = POUKAZ_BARVA_TEXTU;
        $s .= sprintf("BT /FT0 %s Tf %s %s %s rg 1 0 0 1 %s %s Tm <%s> Tj ET\n", poukaz_cislo($kv), poukaz_cislo($kr), poukaz_cislo($kg),
            poukaz_cislo($kb), poukaz_cislo($kx), poukaz_cislo($h - $ky), poukaz_hex($kod));
        // QR: bílá podložka s tichou zónou + tmavé moduly (vodorovné pásy jedním obdélníkem, ať mezi nimi nejsou škvíry)
        [$qx, $qy, $qs] = POUKAZ_QR;
        $m = poukaz_qr($kod);
        $n = count($m);
        $mod = ($qs - 2 * 2.0) / $n;              // 2 pt bílého okraje
        $s .= sprintf("1 1 1 rg %s %s %s %s re f\n0.13 0.07 0.03 rg\n", poukaz_cislo($qx), poukaz_cislo($h - $qy - $qs), poukaz_cislo($qs), poukaz_cislo($qs));
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (!$m[$i][$j]) continue;
                $k = $j; while ($k + 1 < $n && $m[$i][$k + 1]) $k++;
                $s .= sprintf("%s %s %s %s re\n", poukaz_cislo($qx + 2.0 + $j * $mod), poukaz_cislo($h - ($qy + 2.0 + ($i + 1) * $mod)),
                    poukaz_cislo(($k - $j + 1) * $mod), poukaz_cislo($mod));
                $j = $k;
            }
        }
        $s .= "f\n";
    }
    return $s . "Q\n";
}

/**
 * Objekty vloženého písma (podmnožina Gelasio) pro PDF: soubor písma, popis, CID písmo, ToUnicode a Type0 písmo.
 * Vrací [objekty číslo => tělo, číslo objektu Type0 písma /FT0]; objekty dostanou čísla $od … $od+4.
 */
function poukaz_pismo_objekty(int $od): array
{
    $font = poukaz_pismo();
    $ttf = (string)file_get_contents(poukaz_dir() . '/pismo.ttf');
    $upm = $font['upm'];
    $k = 1000 / $upm;
    $jmeno = 'AAAAAA+Gelasio-Medium';
    $objFile = $od; $objDesc = $od + 1; $objCid = $od + 2; $objUni = $od + 3; $objFont = $od + 4;

    $w = '';
    foreach ($font['adv'] as $a) $w .= (int)round($a * $k) . ' ';
    $bf = [];
    foreach ($font['gid'] as $cp => $gid) $bf[$gid] = (int)$cp;
    ksort($bf);
    $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
        . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
    foreach (array_chunk($bf, 100, true) as $chunk) {
        $cmap .= count($chunk) . " beginbfchar\n";
        foreach ($chunk as $gid => $cp) {
            $u = $cp > 0xFFFF ? '' : sprintf('%04X', $cp);
            if ($u !== '') $cmap .= sprintf("<%04X> <%s>\n", $gid, $u);
        }
        $cmap .= "endbfchar\n";
    }
    $cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";

    $strm = fn(string $dict, string $data) => "<< $dict /Length " . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    $tf = (string)gzcompress($ttf, 9);
    $bb = $font['bbox'];
    return [[
        $objFile => $strm('/Filter /FlateDecode /Length1 ' . strlen($ttf), $tf),
        $objDesc => "<< /Type /FontDescriptor /FontName /$jmeno /Flags 34 /FontBBox [" . implode(' ', array_map(fn($v) => (int)round($v * $k), $bb)) . '] /ItalicAngle 0'
            . ' /Ascent ' . (int)round($font['ascent'] * $k) . ' /Descent ' . (int)round($font['descent'] * $k) . ' /CapHeight ' . (int)round($font['cap'] * $k)
            . " /StemV 80 /FontFile2 $objFile 0 R >>",
        $objCid => "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /$jmeno /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>"
            . " /FontDescriptor $objDesc 0 R /CIDToGIDMap /Identity /DW 500 /W [0 [" . trim($w) . ']] >>',
        $objUni => $strm('', $cmap),
        $objFont => "<< /Type /Font /Subtype /Type0 /BaseFont /$jmeno /Encoding /Identity-H /DescendantFonts [$objCid 0 R] /ToUnicode $objUni 0 R >>",
    ], $objFont];
}

/** Hotové PDF poukazu (řetězec bajtů). $tisk = verze pro tiskárnu (spadávka a ořezové značky, viz poukaz_pdf_tisk). */
function poukaz_pdf(array $p, bool $tisk = false): string
{
    if ($tisk) return poukaz_pdf_tisk($p);
    poukaz_podklady();
    $sab = (string)file_get_contents(poukaz_sablona(poukaz_motiv($p)));
    if (!preg_match('~startxref\s+(\d+)\s+%%EOF\s*$~', $sab, $m)) throw new RuntimeException('Šablona poukazu je poškozená (startxref).');
    $prev = (int)$m[1];
    $tr = substr($sab, (int)strrpos($sab, 'trailer'));
    if (!preg_match('~/Size (\d+)~', $tr, $m1) || !preg_match('~/Root (\d+) 0 R~', $tr, $m2)) throw new RuntimeException('Šablona poukazu je poškozená (trailer).');
    $size = (int)$m1[1];
    $info = preg_match('~/Info (\d+) 0 R~', $tr, $m3) ? " /Info $m3[1] 0 R" : '';
    $id = preg_match('~/ID \[[^\]]*\]~', $tr, $m4) ? ' ' . $m4[0] : '';
    // stránka: objekt se slovníkem „/Type /Page >>“ (ne /Pages); hledá se řetězcově, regulární výraz by přes celý soubor narazil na limit PCRE
    $pos = strpos($sab, '/Type /Page >>');
    $zacatek = $pos === false ? false : strrpos(substr($sab, 0, $pos), " 0 obj\n");
    $konec = $pos === false ? false : strpos($sab, "\nendobj", $pos);
    if ($zacatek === false || $konec === false) throw new RuntimeException('V šabloně poukazu chybí stránka.');
    $cisloOd = (int)strrpos(substr($sab, 0, $zacatek), "\n") + 1;
    $pgNum = (int)substr($sab, $cisloOd, $zacatek - $cisloOd);
    $pgDict = substr($sab, $zacatek + 7, $konec - $zacatek - 7);

    [$objekty, $objFont] = poukaz_pismo_objekty($size);
    $objCont = $size + 5;
    $vrstva = poukaz_vrstva($p);
    $objekty[$objCont] = "<< /Length " . strlen($vrstva) . " >>\nstream\n" . $vrstva . "\nendstream";
    // nový objekt stránky: stejný jako původní + naše vrstva a písmo FT0
    $novaStranka = preg_replace('~/Contents \[([^\]]*)\]~', '/Contents [$1 ' . $objCont . ' 0 R]', $pgDict, 1, $c1);
    $novaStranka = preg_replace('~/Font << ~', '/Font << /FT0 ' . $objFont . ' 0 R ', (string)$novaStranka, 1, $c2);
    if (!$c1 || !$c2) throw new RuntimeException('Stránku šablony poukazu se nepodařilo upravit.');

    $out = rtrim($sab, "\r\n") . "\n";
    $off = [];
    $off[$pgNum] = strlen($out);
    $out .= "$pgNum 0 obj\n$novaStranka\nendobj\n";
    foreach ($objekty as $n => $telo) {
        $off[$n] = strlen($out);
        $out .= "$n 0 obj\n$telo\nendobj\n";
    }
    $xref = strlen($out);
    ksort($off);
    $out .= "xref\n";
    $cisla = array_keys($off);
    for ($i = 0; $i < count($cisla);) {
        $j = $i;
        while ($j + 1 < count($cisla) && $cisla[$j + 1] === $cisla[$j] + 1) $j++;
        $out .= $cisla[$i] . ' ' . ($j - $i + 1) . "\n";
        for ($x = $i; $x <= $j; $x++) $out .= sprintf("%010d 00000 n \n", $off[$cisla[$x]]);
        $i = $j + 1;
    }
    $out .= 'trailer << /Size ' . ($size + count($objekty)) . " /Root $m2[1] 0 R$info$id /Prev $prev >>\nstartxref\n$xref\n%%EOF\n";
    return $out;
}

// ---------------------------------------------------------------- PDF pro tiskárnu (spadávka + ořezové značky)

const POUKAZ_SPAD = 8.504;        // spadávka 3 mm na každou stranu (pt)
const POUKAZ_ZNACKA_ODSTUP = 8.504;   // ořezové značky začínají 3 mm od čistého formátu (za spadávkou)
const POUKAZ_ZNACKA_DELKA = 14.173;   // délka ořezové značky 5 mm
const POUKAZ_TISK_OKRAJ = 34.016;     // okraj stránky kolem čistého formátu 12 mm (spad 3 + značky 3+5 + rezerva)

/**
 * Poukaz pro profesionální tisk: samostatné PDF od začátku (ne přírůstek k šabloně), stránka 234 × 124 mm.
 *  - čistý formát 210 × 100 mm (TrimBox), spadávka 3 mm (BleedBox) – podklad se nepatrně zvětší (2,9 %) ze středu,
 *    aby zasahoval do spadávky; políčka, QR a číslo se zvětší spolu s ním, takže sedí na svá místa,
 *  - ořezové značky v rozích (0,25 pt, černá) 3 mm od čistého formátu,
 *  - popisek s rozměry v dolním okraji mimo spadávku (pro tiskárnu).
 * Podklad musí být JPEG (vzhledy z app/poukaz/motivy/, vlastní podklad, nebo výchozí public/poukaz-pozadi.jpg).
 */
function poukaz_pdf_tisk(array $p): string
{
    poukaz_podklady();
    $jpg = poukaz_motiv_jpg(poukaz_motiv($p)) ?? dirname(__DIR__) . '/public/poukaz-pozadi.jpg';
    if (!is_file($jpg)) throw new RuntimeException('Podklad poukazu pro tisk chybí.');
    $info = getimagesize($jpg);
    if (!$info || $info[2] !== IMAGETYPE_JPEG) throw new RuntimeException('Podklad poukazu pro tisk musí být JPEG.');
    $obr = (string)file_get_contents($jpg);
    $cs = ($info['channels'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB';

    $W = POUKAZ_SIRKA; $H = POUKAZ_VYSKA; $M = POUKAZ_TISK_OKRAJ; $sp = POUKAZ_SPAD;
    $PW = $W + 2 * $M; $PH = $H + 2 * $M;
    $n = fn(float $x) => poukaz_cislo($x);
    // zvětšení ze středu do spadávky: s = (W+2·spad)/W; matice [s 0 0 s tx ty] s posunem, aby střed zůstal na místě
    $s = ($W + 2 * $sp) / $W;
    $tx = $W / 2 * (1 - $s); $ty = $H / 2 * (1 - $s);

    $c = "q 1 0 0 1 {$n($M)} {$n($M)} cm\n";                 // počátek = levý dolní roh čistého formátu
    $c .= "q {$n($s)} 0 0 {$n($s)} {$n($tx)} {$n($ty)} cm\n";   // zvětšení do spadávky
    $c .= "q {$n($W)} 0 0 {$n($H)} 0 0 cm /Im1 Do Q\n";
    $c .= poukaz_vrstva($p);
    $c .= "Q\n";
    // ořezové značky (v souřadnicích čistého formátu, mimo spadávku)
    $o = POUKAZ_ZNACKA_ODSTUP; $d = POUKAZ_ZNACKA_DELKA;
    $c .= "0 G 0.25 w\n";
    foreach ([[0, 0, -1, -1], [$W, 0, 1, -1], [0, $H, -1, 1], [$W, $H, 1, 1]] as [$x, $y, $sx, $sy]) {
        $c .= sprintf("%s %s m %s %s l S\n", $n($x + $sx * $o), $n($y), $n($x + $sx * ($o + $d)), $n($y));   // vodorovná
        $c .= sprintf("%s %s m %s %s l S\n", $n($x), $n($y + $sy * $o), $n($x), $n($y + $sy * ($o + $d)));   // svislá
    }
    // popisek pro tiskárnu v dolním okraji (pod značkami)
    $popis = poukaz_ocisti('Thai Most – dárkový poukaz ' . (string)($p['kod'] ?? '') . ' · čistý formát 210 × 100 mm · spadávka 3 mm · ořez na značky');
    $c .= sprintf("BT /FT0 6 Tf 0.45 G 0.45 g 1 0 0 1 0 %s Tm <%s> Tj ET\n", $n(-($o + $d + 7.0)), poukaz_hex($popis));
    $c .= "Q\n";

    [$pismo, $objFont] = poukaz_pismo_objekty(6);   // objekty 6–10
    $tb = sprintf('[%s %s %s %s]', $n($M), $n($M), $n($M + $W), $n($M + $H));
    $bb = sprintf('[%s %s %s %s]', $n($M - $sp), $n($M - $sp), $n($M + $W + $sp), $n($M + $H + $sp));
    $obj = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$n($PW)} {$n($PH)}] /TrimBox $tb /BleedBox $bb /Contents 4 0 R"
            . " /Resources << /Font << /FT0 $objFont 0 R >> /XObject << /Im1 5 0 R >> /ProcSet [/PDF /Text /ImageC] >> >>",
        4 => "<< /Length " . strlen($c) . " >>\nstream\n$c\nendstream",
        5 => "<< /Type /XObject /Subtype /Image /Width $info[0] /Height $info[1] /ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($obr) . " >>\nstream\n$obr\nendstream",
    ] + $pismo;
    $datum = date('YmdHis');
    $obj[11] = "<< /Title (Thai Most - darkovy poukaz " . preg_replace('~[^A-Za-z0-9-]~', '', (string)($p['kod'] ?? '')) . " - tisk) /Producer (kartoteka Thai Most) /CreationDate (D:$datum) >>";
    ksort($obj);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $off = [];
    foreach ($obj as $i => $o2) { $off[$i] = strlen($pdf); $pdf .= "$i 0 obj\n$o2\nendobj\n"; }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
    foreach ($off as $o2) $pdf .= sprintf("%010d 00000 n \n", $o2);
    return $pdf . "trailer\n<< /Size " . (count($obj) + 1) . " /Root 1 0 R /Info 11 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

// ---------------------------------------------------------------- záloha: všechny platné poukazy v jednom PDF

/** Platné poukazy pro zálohu: objednané (i nezaplacené), zaplacené a vydané se zůstatkem; bez vzorových, zrušených a vyčerpaných. */
function poukazy_zaloha_seznam(): array
{
    return q("SELECT * FROM poukazy WHERE zdroj<>'vzor' AND (stav IN ('objednano','zaplaceno') OR (stav='vydano' AND zustatek>0)) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Záloha poukazů v jednom PDF: nejdřív seznam (A4), pak každý poukaz na vlastní stránce 210 × 100 mm – stejný jako ten,
 * který dostává zákazník (podklad, texty, QR, číslo), takže jde znovu vytisknout nebo poslat. Podklad každého vzhledu je
 * v souboru jen jednou, proto je soubor malý i pro stovky poukazů.
 */
function poukazy_zaloha_pdf(array $poukazy): string
{
    poukaz_podklady();
    $n = fn(float $x) => poukaz_cislo($x);
    $W = POUKAZ_SIRKA; $H = POUKAZ_VYSKA;
    [$pismo, $objFont] = poukaz_pismo_objekty(3);
    $obj = [1 => '', 2 => ''] + $pismo;
    $dalsi = max(array_keys($obj)) + 1;
    $strm = fn(string $c) => '<< /Filter /FlateDecode /Length ' . strlen($z = (string)gzcompress($c, 6)) . " >>\nstream\n$z\nendstream";
    $kids = [];

    // seznam (A4 na výšku)
    $AW = 595.276; $AH = 841.89; $L = 36.0;
    $txt = function (float $x, float $y, float $v, string $t, float $seda = 0.1, ?float $max = null) use ($AH) {
        $t = poukaz_ocisti($t);
        if ($max !== null) while ($t !== '' && poukaz_sirka($t, $v) > $max) $t = mb_substr($t, 0, -2) . '…';
        return $t === '' ? '' : sprintf("BT /FT0 %s Tf %s g 1 0 0 1 %s %s Tm <%s> Tj ET\n", poukaz_cislo($v), poukaz_cislo($seda), poukaz_cislo($x), poukaz_cislo($AH - $y), poukaz_hex($t));
    };
    $stavy = ['objednano' => 'nezaplaceno', 'zaplaceno' => 'zaplaceno', 'vydano' => 'aktivní'];
    $sl = [[$L, 'Obj. č.'], [84, 'Kód'], [164, 'Hodnota'], [216, 'Zůstatek'], [268, 'Stav'], [330, 'Platí do'], [384, 'Objednal'], [478, 'Na co']];
    $naStr = 46; $stran = max(1, (int)ceil(count($poukazy) / $naStr));
    $soucet = 0; foreach ($poukazy as $p) $soucet += (int)$p['zustatek'];
    for ($st = 0; $st < $stran; $st++) {
        $c = $txt($L, 44, 15, 'Thai Most – záloha platných dárkových poukazů');
        $c .= $txt($L, 60, 9, 'Stav k ' . date('j. n. Y H:i') . ' · poukazů: ' . count($poukazy) . ' · zůstatek celkem: ' . number_format($soucet, 0, ',', ' ') . ' Kč · strana ' . ($st + 1) . ' z ' . $stran, 0.4);
        $y = 82;
        foreach ($sl as [$x, $h]) $c .= $txt($x, $y, 8, $h, 0.45);
        $c .= sprintf("0.6 G 0.5 w %s %s m %s %s l S\n", $n($L), $n($AH - $y - 4), $n($AW - $L), $n($AH - $y - 4));
        foreach (array_slice($poukazy, $st * $naStr, $naStr) as $p) {
            $y += 15.5;
            $c .= $txt($sl[0][0], $y, 8.5, poukaz_cislo_obj($p)) . $txt($sl[1][0], $y, 8.5, (string)$p['kod'])
                . $txt($sl[2][0], $y, 8.5, number_format((int)$p['hodnota'], 0, ',', ' ') . ' Kč') . $txt($sl[3][0], $y, 8.5, number_format((int)$p['zustatek'], 0, ',', ' ') . ' Kč')
                . $txt($sl[4][0], $y, 8.5, $stavy[$p['stav']] ?? (string)$p['stav'], $p['stav'] === 'objednano' ? 0.45 : 0.1)
                . $txt($sl[5][0], $y, 8.5, $p['platnost_do'] ? date('j. n. Y', strtotime((string)$p['platnost_do'])) : '—')
                . $txt($sl[6][0], $y, 8.5, trim((string)$p['objednal_jmeno']) ?: '—', 0.1, 90) . $txt($sl[7][0], $y, 8.5, trim((string)$p['sluzba_text']) ?: 'hodnota', 0.3, $AW - $L - 478);
        }
        $obj[$dalsi] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$n($AW)} {$n($AH)}] /Contents " . ($dalsi + 1) . " 0 R /Resources << /Font << /FT0 $objFont 0 R >> /ProcSet [/PDF /Text] >> >>";
        $obj[$dalsi + 1] = $strm($c);
        $kids[] = "$dalsi 0 R"; $dalsi += 2;
    }

    // poukazy – podklad každého vzhledu jako jeden sdílený obrázek
    $obrazky = [];
    foreach ($poukazy as $p) {
        $jpg = poukaz_motiv_jpg(poukaz_motiv($p)) ?? dirname(__DIR__) . '/public/poukaz-pozadi.jpg';
        if (!isset($obrazky[$jpg])) {
            $info = is_file($jpg) ? getimagesize($jpg) : false;
            if ($info && $info[2] === IMAGETYPE_JPEG) {
                $obr = (string)file_get_contents($jpg);
                $cs = ($info['channels'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB';
                $obj[$dalsi] = "<< /Type /XObject /Subtype /Image /Width $info[0] /Height $info[1] /ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($obr) . " >>\nstream\n$obr\nendstream";
                $obrazky[$jpg] = $dalsi++;
            } else $obrazky[$jpg] = 0;   // podklad chybí – stránka bude jen s texty
        }
        $im = $obrazky[$jpg];
        $c = ($im ? "q {$n($W)} 0 0 {$n($H)} 0 0 cm /Im1 Do Q\n" : '') . poukaz_vrstva($p);
        $obj[$dalsi] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$n($W)} {$n($H)}] /Contents " . ($dalsi + 1) . " 0 R /Resources << /Font << /FT0 $objFont 0 R >>"
            . ($im ? " /XObject << /Im1 $im 0 R >>" : '') . ' /ProcSet [/PDF /Text /ImageC] >> >>';
        $obj[$dalsi + 1] = $strm($c);
        $kids[] = "$dalsi 0 R"; $dalsi += 2;
    }
    $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
    $obj[$dalsi] = '<< /Title (Thai Most - zaloha poukazu ' . date('Y-m-d') . ') /Producer (kartoteka Thai Most) /CreationDate (D:' . date('YmdHis') . ') >>';
    ksort($obj);
    $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n"; $off = [];
    foreach ($obj as $i => $o2) { $off[$i] = strlen($pdf); $pdf .= "$i 0 obj\n$o2\nendobj\n"; }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
    foreach ($off as $o2) $pdf .= sprintf("%010d 00000 n \n", $o2);
    return $pdf . "trailer\n<< /Size " . (count($obj) + 1) . " /Root 1 0 R /Info $dalsi 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/** Pošle zálohu platných poukazů (PDF) na adresy pro upozornění (Správa → Pošta). Vrací [počet poukazů, velikost PDF, [adresa => stav]]. */
function poukazy_zaloha_posli(): array
{
    $pk = poukazy_zaloha_seznam();
    $pdf = poukazy_zaloha_pdf($pk);
    $soucet = 0; $nezapl = 0;
    foreach ($pk as $p) { $soucet += (int)$p['zustatek']; if ($p['stav'] === 'objednano') $nezapl++; }
    $txt = "Ranní záloha dárkových poukazů z kartotéky – stav k " . date('j. n. Y H:i') . ".\n\n"
        . 'Platných poukazů: ' . count($pk) . " (z toho nezaplacených objednávek: $nezapl)\nZůstatek celkem: " . number_format($soucet, 0, ',', ' ') . " Kč\n\n"
        . "V příloze je PDF: na prvních stranách seznam (číslo objednávky, kód, hodnota, zůstatek, stav, platnost), za ním každý poukaz na vlastní stránce\n"
        . "tak, jak ho dostal zákazník – dá se znovu vytisknout nebo poslat. Zrušené a vyčerpané poukazy v záloze nejsou.\n";
    $stavy = [];
    foreach (posta_upozorneni() as $adr) {
        $eid = posli_email($adr, 'Záloha poukazů ' . date('j. n. Y') . ' – ' . count($pk) . ' platných', $txt, ['nazev' => 'zaloha-poukazu-' . date('Y-m-d') . '.pdf', 'mime' => 'application/pdf', 'obsah' => $pdf], 'interni');
        $stavy[$adr] = $eid ? (string)(q1('SELECT stav FROM emaily WHERE id=?', [$eid])['stav'] ?? '') : 'neplatná adresa';
    }
    return [count($pk), strlen($pdf), $stavy];
}

/** Název souboru pro stažení / přílohu ($tisk = verze pro tiskárnu). */
function poukaz_soubor(array $p, bool $tisk = false): string
{
    return 'darkovy-poukaz-' . preg_replace('~[^A-Za-z0-9-]~', '', (string)$p['kod']) . ($tisk ? '-tiskarna' : '') . '.pdf';
}

// ---------------------------------------------------------------- HTML (tisk z prohlížeče, náhled)

/**
 * Poukaz jako HTML: originální návrh jako obrázek (/poukaz-pozadi.jpg) + stejná políčka a QR jako v PDF.
 * Rozměry jsou v procentech šířky, písmo v jednotkách cqw, takže se poukaz dá libovolně zvětšit i zmenšit.
 */
function poukaz_html(array $p): string
{
    $pct = fn(float $v, float $z) => poukaz_cislo($v / $z * 100) . '%';
    $m = poukaz_pismo();
    $A = $m['ascent'] / $m['upm']; $D = -$m['descent'] / $m['upm'];
    // při line-height:1 leží základní linka (1 - (A+D)) / 2 + A násobků velikosti pod horním okrajem řádku
    $horni = fn(float $zakladna, float $velikost) => $zakladna - ((1 - ($A + $D)) / 2 + $A) * $velikost;
    $motiv = poukaz_motiv($p);
    $s = '<div class="pk"><img src="' . h(poukaz_motiv_url($motiv)) . '" alt="' . h(poukaz_motiv_nazev($motiv)) . ' – dárkový poukaz Thajské masáže Most">';
    foreach (poukaz_texty($p) as $t) {
        $s .= '<span class="pk-t" style="left:' . $pct($t['x'], POUKAZ_SIRKA) . ';top:' . $pct($horni($t['y'], $t['velikost']), POUKAZ_VYSKA)
            . ';font-size:' . poukaz_cislo($t['velikost'] / POUKAZ_SIRKA * 100) . 'cqw;color:' . vsprintf('#%02x%02x%02x', array_map(fn($c) => (int)round($c * 255), $t['barva'])) . '">' . htmlspecialchars($t['text'], ENT_QUOTES, 'UTF-8') . '</span>';
    }
    $kod = poukaz_ocisti((string)($p['kod'] ?? ''));
    if ($kod !== '') {
        [$kx, $ky, $kv] = POUKAZ_KOD;
        [$cr, $cg, $cb] = POUKAZ_BARVA_TEXTU;
        $s .= '<span class="pk-t" style="left:' . $pct($kx, POUKAZ_SIRKA) . ';top:' . $pct($horni($ky, $kv), POUKAZ_VYSKA) . ';font-size:'
            . poukaz_cislo($kv / POUKAZ_SIRKA * 100) . 'cqw;color:' . sprintf('#%02x%02x%02x', (int)round($cr * 255), (int)round($cg * 255), (int)round($cb * 255))
            . '">' . htmlspecialchars($kod, ENT_QUOTES, 'UTF-8') . '</span>';
        [$qx, $qy, $qs] = POUKAZ_QR;
        $q = poukaz_qr($kod);
        $n = count($q);
        $mod = ($qs - 4.0) / $n;                  // velikost jednoho modulu v bodech; 2 pt okraj kolem
        $okraj = 2.0 / $mod; $celek = $qs / $mod;  // totéž v jednotkách modulů (pro viewBox)
        $d = '';
        for ($i = 0; $i < $n; $i++) for ($j = 0; $j < $n; $j++) {
            if (!$q[$i][$j]) continue;
            $k = $j; while ($k + 1 < $n && $q[$i][$k + 1]) $k++;
            $d .= "M$j {$i}h" . ($k - $j + 1) . 'v1h-' . ($k - $j + 1) . 'z';
            $j = $k;
        }
        $vb = poukaz_cislo(-$okraj) . ' ' . poukaz_cislo(-$okraj) . ' ' . poukaz_cislo($celek) . ' ' . poukaz_cislo($celek);
        $s .= '<svg class="pk-qr" style="left:' . $pct($qx, POUKAZ_SIRKA) . ';top:' . $pct($qy, POUKAZ_VYSKA) . ';width:' . $pct($qs, POUKAZ_SIRKA)
            . '" viewBox="' . $vb . '" shape-rendering="crispEdges"><rect x="' . poukaz_cislo(-$okraj) . '" y="' . poukaz_cislo(-$okraj) . '" width="'
            . poukaz_cislo($celek) . '" height="' . poukaz_cislo($celek) . '" fill="#fff"/><path d="' . $d . '" fill="#211208"/></svg>';
    }
    return $s . '</div>';
}

/** Styl pro poukaz_html(); písmo se vkládá přímo do stránky, aby nebylo třeba další soubor. */
function poukaz_css(): string
{
    poukaz_podklady();
    $font = base64_encode((string)file_get_contents(poukaz_dir() . '/pismo.ttf'));
    [$r, $g, $b] = POUKAZ_BARVA_TEXTU;
    $barva = sprintf('#%02x%02x%02x', (int)round($r * 255), (int)round($g * 255), (int)round($b * 255));
    return "@font-face{font-family:PoukazPismo;src:url(data:font/ttf;base64,$font) format('truetype')}"
        . ".pk{position:relative;width:100%;aspect-ratio:" . poukaz_cislo(POUKAZ_SIRKA) . '/' . poukaz_cislo(POUKAZ_VYSKA) . ";container-type:inline-size;line-height:1;"
        . "-webkit-print-color-adjust:exact;print-color-adjust:exact}"
        . ".pk img{display:block;width:100%;height:100%}"
        . ".pk-t,.pk-k{position:absolute;font-family:PoukazPismo,Georgia,serif;white-space:nowrap}"
        . ".pk-t{color:$barva}"
        . ".pk-k{color:#fff;letter-spacing:.04em}"
        . ".pk-qr{position:absolute;aspect-ratio:1;height:auto}";
}

/** Náhled pro kartu poukazu: styl + poukaz, a když se podklady nepovedlo zajistit, srozumitelné upozornění místo pádu stránky. */
function poukaz_nahled(array $p): string
{
    try {
        return '<style>' . poukaz_css() . '</style><div style="max-width:720px">' . poukaz_html($p) . '</div>';
    } catch (Throwable $e) {
        return '<p class="muted">Náhled poukazu není k dispozici: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    }
}
