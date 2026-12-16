<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/app/lib.php';
require $root . '/app/db.php';

date_default_timezone_set(cfg()['casova_zona'] ?? 'Europe/Prague');
header('X-Frame-Options: SAMEORIGIN');   // okno asistenta je iframe ze stejné adresy; cizí weby kartotéku vložit nesmí
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$cesta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

if (str_starts_with($cesta, '/api/')) {
    require $root . '/app/api.php';
    try { api_route($cesta); }
    catch (Throwable $e) { error_log((string)$e); api_odpoved(['ok' => false, 'chyba' => 'Chyba serveru, zkuste to prosím později nebo zavolejte.'], 500); }
}

// návrat z přihlášení ke Googlu (Google vyžaduje pevnou adresu bez ?r=…)
if ($cesta === '/google-zpet') { $cesta = '/'; $_GET['r'] = 'google_zpet'; }

if ($cesta !== '/') { http_response_code(404); exit('Nenalezeno'); }

require $root . '/app/layout.php';
require $root . '/app/stranky.php';
require $root . '/app/plan.php';
require $root . '/app/poukaz_pdf.php';
require $root . '/app/prehled.php';
require $root . '/app/google_kontakty.php';
require $root . '/app/recepce_hodnoceni.php';   // hodnocení recepce na tabletu u vchodu + přehled ve Správě
require $root . '/app/prehledy.php';   // Správa → Přehledy (měsíční čísla a grafy)
require $root . '/app/doklady.php';   // Správa → Doklady (doklady o přijaté platbě za poukazy, firmy a účty)
require $root . '/app/konkurence.php';   // Správa → Konkurence (týdenní srovnání cen a hodnocení, e-mail salonu)
require $root . '/app/hlas.php';   // hlasový správce (box v kanceláři) – čtení s klíčem, 27. 11. 2026

// Spouštěč vzorových dat přes soubor (když nejde terminál kontejneru): nahrát do data/ prázdný soubor
// „vzor-nahrat“ nebo „vzor-smazat“ (File Station). Při nejbližším načtení stránky se akce provede,
// soubor se smaže a výsledek se zapíše do data/vzor-vysledek.txt. Soubor může vložit jen ten, kdo má přístup k NAS.
foreach (['nahrat' => 'demo_nahrat', 'smazat' => 'demo_smazat', 'obnovit' => fn() => demo_smazat() . ' ' . demo_nahrat()] as $k => $fn) {
    $f = dirname(cfg()['db_path']) . "/vzor-$k";
    foreach ([$f, "$f.txt"] as $ff) {
        if (!is_file($ff) || !@unlink($ff)) continue;
        try { $txt = $fn(); } catch (Throwable $e) { $txt = 'CHYBA: ' . $e->getMessage(); }
        @file_put_contents(dirname($f) . '/vzor-vysledek.txt', date('Y-m-d H:i:s') . "  $txt\n", FILE_APPEND);
        break 2;
    }
}

// Aktualizace souborů z GitHubu přes soubor data/aktualizace.json (viz app/aktualizace.php)
require $root . '/app/aktualizace.php';
aktualizace_spust();
try { konkurence_tik(); } catch (Throwable $e) {}   // převzetí data/konkurence-nove.json (viz app/konkurence.php)

$r = preg_replace('~[^a-z_]~', '', $_GET['r'] ?? 'dnes');
if ($r === 'login') { stranka_login(); exit; }
if ($r === 'ical') { stranka_ical(); }   // kalendářový odkaz chráněný tokenem, bez přihlášení
// hlasový správce (box v kanceláři): bez přihlášení, jen s klíčem v hlavičce X-Hlas-Key, jen čtení (app/hlas.php)
if ($r === 'hlas') { stranka_hlas(); }
// tablet v masérně: bez přihlášení, pozná se tajným tokenem místnosti (neplatný token = 403/404)
// (odkaz s tokenem tabletu u vchodu = hodnocení recepce; má stejnou adresu kvůli aplikaci Thai Most Tablet)
if ($r === 'tablet' && rh_je_token((string)($_GET['t'] ?? ''))) { stranka_recepce_kiosk(); exit; }
if ($r === 'tablet') { stranka_tablet(); }
// věrnostní karta zákazníka (QR): bez přihlášení, pozná se tajným kódem karty
if ($r === 'karta') { stranka_karta(); }
// zpětná vazba zákazníka (odkaz z e-mailu po masáži): bez přihlášení, pozná se tajným tokenem
if ($r === 'hodnoceni') { stranka_hodnoceni(); }
// opportunní rozeslání dotazů na hodnocení po proběhlých masážích (max 1× za 30 min, řeší si gate uvnitř)
try { hodnoceni_davka(); } catch (Throwable $e) { /* nikdy nesmí shodit stránku */ }
if ($r === 'tablet_api') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Metoda není povolena'); }
    require $root . '/app/api.php';
    // automatické posílání rezervací na tablety: spouští ho i dotaz tabletu (jen s platným tokenem), takže funguje i bez otevřené recepce
    $vstup = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($vstup) && mistnost_podle_tokenu((string)($vstup['t'] ?? ''))) tablet_auto();
    try { stranka_tablet_api(); }
    catch (Throwable $e) { error_log((string)$e); api_odpoved(['ok' => false, 'chyba' => 'Chyba serveru.'], 500); }
}
if ($r === 'logout') { session_start_safe(); trvale_prihlaseni_zrus(); session_destroy(); presmeruj('/?r=login'); }
// Prodejna: režim „čtečka“ na recepci bez přihlášení, chráněný jen PINem (nastaví admin ve Správě → Aplikace)
if ($r === 'prodejna') {
    // i když je otevřená jen Prodejna (bez kartotéky), mají se kontakty do telefonu dosynchronizovat (nejvýš 1× za 5 min, po odeslání stránky)
    try { if (uzivatel() || prodejna_odemceno((string)nastaveni('prodejna_pin', ''))) gk_priprav_tik(); } catch (Throwable $e) {}
    stranka_prodejna(); exit;
}
// tablet u vchodu s hodnocením recepce: bez přihlášení, chráněný tajným odkazem (Správa → Hodnocení recepce)
if ($r === 'recepce_kiosk') { stranka_recepce_kiosk(); exit; }
// manifest instalovatelné aplikace (Android/PC: Chrome → Nainstalovat aplikaci). Otevírá se rovnou na hlavní kartotéku
// (Masérny) s plovoucí ikonou 🤖 Asistenta v rohu – ne do chatu asistenta.
if ($r === 'manifest') {
    header('Content-Type: application/manifest+json; charset=utf-8');
    $ikony = 'https://cdn.jsdelivr.net/gh/kucerazdenek78-jpg/Thaimost@20462c0/kartoteka/public/';
    echo json_encode([
        'name' => 'Kartotéka Thai Most', 'short_name' => 'Kartotéka', 'id' => '/?r=dnes&pwa=1',
        'description' => 'Kartotéka salonu Thai Most – masérny, kalendář, zákazníci, poukazy a správa (s AI asistentem)',
        'start_url' => '/?r=dnes&pwa=1', 'scope' => '/', 'display' => 'standalone', 'orientation' => 'any',
        'background_color' => '#f6f1ea', 'theme_color' => '#6b4a2b', 'lang' => 'cs',
        'icons' => [
            ['src' => $ikony . 'kartoteka-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => $ikony . 'kartoteka-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
            ['src' => $ikony . 'kartoteka-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$u = vyzaduj_prihlaseni();
uzavri_probehle();

$stranky = [
    'web' => 'stranka_web', 'dnes' => 'stranka_prehled', 'dnes_stary' => 'stranka_dnes', 'kalendar' => 'stranka_kalendar',
    'rez_nova' => 'stranka_rez_nova', 'rezervace' => 'stranka_rezervace',
    'zakaznici' => 'stranka_zakaznici', 'zakaznik' => 'stranka_zakaznik', 'hledat' => 'stranka_hledat',
    'poukazy' => 'stranka_poukazy', 'poukaz' => 'stranka_poukaz', 'poukaz_novy' => 'stranka_poukaz_novy',
    'nastaveni' => 'stranka_nastaveni', 'aplikace' => 'stranka_aplikace', 'emaily' => 'stranka_emaily',
    'masterny' => 'stranka_masterny', 'odmena' => 'stranka_odmena',
    'tym' => 'stranka_maserky', 'maserky' => 'stranka_maserky', 'maserka' => 'stranka_maserka', 'recepcni' => 'stranka_recepcni', 'uzivatele' => 'stranka_recepcni', 'smeny' => 'stranka_smeny',
    'hledej_zak' => 'stranka_hledej_zak', 'karty' => 'stranka_karty', 'karty_tisk' => 'stranka_karty_tisk',
    'volno' => 'stranka_volno', 'den_obs' => 'stranka_den_obs', 'poplach' => 'stranka_poplach', 'dostupnost' => 'stranka_dostupnost', 'import' => 'stranka_import', 'poukaz_tisk' => 'stranka_poukaz_tisk', 'poukaz_pdf' => 'stranka_poukaz_pdf',
    'ai' => 'stranka_ai', 'ai_pravidla' => 'stranka_ai_pravidla', 'ai_log' => 'stranka_ai_log',
    'google' => 'stranka_google', 'google_zpet' => 'stranka_google_zpet',
    'hlas_klic' => 'stranka_hlas_klic',
    'prehledy' => 'stranka_prehledy', 'recepce_hodnoceni' => 'stranka_recepce_hodnoceni', 'konkurence' => 'stranka_konkurence', 'doklady' => 'stranka_doklady', 'doklad_pdf' => 'stranka_doklad_pdf',
];
if (!isset($stranky[$r])) { http_response_code(404); $r = 'dnes'; }
if ($r === 'poplach') gk_priprav_tik();   // automatická synchronizace Google kontaktů (po odeslání odpovědi; jen když je zapnutá a je na čase)
if ($_SERVER['REQUEST_METHOD'] === 'POST') over_csrf();
$stranky[$r]($u);
