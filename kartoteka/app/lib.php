<?php
// Pomocné funkce kartotéky.

function cfg(): array
{
    static $c = null;
    if ($c) return $c;
    $f = dirname(__DIR__) . '/config.php';
    if (!is_file($f)) $f = dirname(__DIR__) . '/config.example.php';
    $c = require $f;
    return $c;
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function kc($n): string { return $n === null || $n === '' ? '—' : number_format((int)$n, 0, ',', ' ') . ' Kč'; }
function nyni(): string { return date('Y-m-d H:i:s'); }

function datum_cz(?string $dt, bool $cas = true): string
{
    if (!$dt) return '—';
    $t = strtotime($dt);
    $dny = ['ne', 'po', 'út', 'st', 'čt', 'pá', 'so'];
    return $dny[(int)date('w', $t)] . ' ' . date('j. n. Y', $t) . ($cas ? date(' H:i', $t) : '');
}

/** Telefon na jednotný tvar +420XXXXXXXXX (zahraniční ponechá s +). Vrací '' pokud nesedí. */
function telefon_norm(string $t): string
{
    $t = preg_replace('~[^\d+]~', '', $t);
    if (str_starts_with($t, '00')) $t = '+' . substr($t, 2);
    if (preg_match('~^\d{9}$~', $t)) $t = '+420' . $t;
    elseif (preg_match('~^420\d{9}$~', $t)) $t = '+' . $t;   // předvolba bez plusu (420777…)
    if (!preg_match('~^\+\d{9,15}$~', $t)) return '';
    return $t;
}
function telefon_cz(string $t): string
{
    if (preg_match('~^\+420(\d{3})(\d{3})(\d{3})$~', $t, $m)) return "$m[1] $m[2] $m[3]";
    return $t;
}

// ---------- Přihlášení ----------
function session_start_safe(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    session_name('tmk');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_save_path(dirname(cfg()['db_path']));
    session_start();
}
function uzivatel(): ?array
{
    session_start_safe();
    if (empty($_SESSION['uid'])) prihlaseni_z_cookie();
    if (empty($_SESSION['uid'])) return null;
    static $u = false;
    if ($u === false && firemni_odhlasit()) return null;
    if ($u === false) $u = q1('SELECT * FROM uzivatele WHERE id=? AND aktivni=1', [$_SESSION['uid']]);
    return $u;
}
function vyzaduj_prihlaseni(): array
{
    $u = uzivatel();
    if (!$u) {
        // po přihlášení zpět na stránku, kam člověk šel (např. aplikace asistenta)
        $kam = $_SERVER['REQUEST_URI'] ?? '';
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('~^/\?r=[a-z_]+[^\s]*$~', $kam)) $_SESSION['po_prihlaseni'] = $kam;
        header('Location: /?r=login'); exit;
    }
    return $u;
}

// ---------- Trvalé přihlášení („Zůstat přihlášen“, hlavně pro aplikaci v telefonu) ----------
const TRVALE_COOKIE = 'tmk_trvale';
// prohlížeče drží cookie nejvýš ~400 dní; platnost se při každém použití prodlužuje,
// takže kdo kartotéku používá, zůstane přihlášený natrvalo (do odhlášení)
const TRVALE_DNI = 400;

function trvale_cookie(string $hodnota, int $expirace): void
{
    if (headers_sent()) return;
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    setcookie(TRVALE_COOKIE, $hodnota, ['expires' => $expirace, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
}

/** Po úspěšném přihlášení se zaškrtnutým „Zůstat přihlášen“: náhodný token v cookie, v databázi jen jeho hash. */
function trvale_prihlaseni_vytvor(int $uid): void
{
    $token = bin2hex(random_bytes(32));
    $exp = time() + TRVALE_DNI * 86400;
    q('INSERT INTO prihlaseni_trvale(uzivatel_id,token_hash,zarizeni,expirace) VALUES(?,?,?,?)',
        [$uid, hash('sha256', $token), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), date('Y-m-d H:i:s', $exp)]);
    trvale_cookie(db()->lastInsertId() . ':' . $token, $exp);
}

function prihlaseni_z_cookie(): void
{
    $c = (string)($_COOKIE[TRVALE_COOKIE] ?? '');
    if (!preg_match('~^(\d+):([0-9a-f]{64})$~', $c, $m)) return;
    try {
        $t = q1('SELECT t.*, u.aktivni FROM prihlaseni_trvale t JOIN uzivatele u ON u.id=t.uzivatel_id WHERE t.id=?', [(int)$m[1]]);
    } catch (Throwable $e) { return; }   // tabulka ještě neexistuje (před migrací)
    if (!$t || !hash_equals($t['token_hash'], hash('sha256', $m[2])) || $t['expirace'] < nyni() || !(int)$t['aktivni']) {
        if ($t && $t['expirace'] < nyni()) q('DELETE FROM prihlaseni_trvale WHERE id=?', [$t['id']]);
        trvale_cookie('', time() - 3600);
        return;
    }
    if (!headers_sent()) session_regenerate_id(true);
    $_SESSION['uid'] = (int)$t['uzivatel_id'];
    // klouzavá platnost: při používání se prodlužuje
    $exp = time() + TRVALE_DNI * 86400;
    q('UPDATE prihlaseni_trvale SET posledni=?, expirace=? WHERE id=?', [nyni(), date('Y-m-d H:i:s', $exp), $t['id']]);
    trvale_cookie($c, $exp);
}

function trvale_prihlaseni_zrus(): void
{
    $c = (string)($_COOKIE[TRVALE_COOKIE] ?? '');
    if (preg_match('~^(\d+):~', $c, $m)) { try { q('DELETE FROM prihlaseni_trvale WHERE id=?', [(int)$m[1]]); } catch (Throwable $e) {} }
    trvale_cookie('', time() - 3600);
}

// ---------- Firemní telefon: při střídání směny se odhlásí ten, kdo už na směně není ----------
const FIREMNI_COOKIE = 'tmk_firemni';
function firemni_zarizeni(): bool { return ($_COOKIE[FIREMNI_COOKIE] ?? '') === '1'; }
function firemni_nastav(bool $ano): void
{
    if (headers_sent()) return;
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    setcookie(FIREMNI_COOKIE, $ano ? '1' : '', ['expires' => time() + ($ano ? TRVALE_DNI * 86400 : -3600), 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
}

/** Čas poslední výměny na recepci, která přihlášeného vystřídala (0 = nikdo jiný právě směnu nemá, nebo ji má i on). */
function firemni_vystridan(int $uid): int
{
    try { $sm = q("SELECT uzivatel_id, od, do_ FROM smeny WHERE stav='schvaleno' AND datum=? AND od<=?", [date('Y-m-d'), date('H:i')])->fetchAll(); }
    catch (Throwable $e) { return 0; }
    $ted = date('H:i'); $jiny = false; $zmena = '';
    foreach ($sm as $s) {
        $bezi = $s['do_'] > $ted;
        if ((int)$s['uzivatel_id'] === $uid) { if ($bezi) return 0; $zmena = max($zmena, $s['do_']); }
        elseif ($bezi) { $jiny = true; $zmena = max($zmena, $s['od']); }
    }
    return $jiny ? (int)strtotime(date('Y-m-d ') . $zmena) : 0;
}

/**
 * Na firemním telefonu odhlásí toho, koho vystřídala jiná směna. Kdo se přihlásil až po střídání (záskok, vedení), zůstane do další výměny.
 * Rozepsaný formulář se nezahodí: 15 minut po střídání se odeslání ještě přijme.
 */
function firemni_odhlasit(): bool
{
    if (!firemni_zarizeni()) return false;
    if (empty($_SESSION['prihl_cas'])) {   // přihlášení z trvalé cookie: platí čas, kdy se člověk opravdu přihlásil
        $v = preg_match('~^(\d+):~', (string)($_COOKIE[TRVALE_COOKIE] ?? ''), $m) ? qv('SELECT vytvoreno FROM prihlaseni_trvale WHERE id=?', [(int)$m[1]]) : null;
        $_SESSION['prihl_cas'] = $v ? (int)strtotime($v) : time();
    }
    $zmena = firemni_vystridan((int)$_SESSION['uid']);
    if (!$zmena || $_SESSION['prihl_cas'] >= $zmena) return false;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && time() - $zmena < 900) return false;
    $j = (string)qv('SELECT jmeno FROM uzivatele WHERE id=?', [$_SESSION['uid']]);
    trvale_prihlaseni_zrus(); unset($_COOKIE[TRVALE_COOKIE], $_SESSION['uid'], $_SESSION['prihl_cas']);
    if (!headers_sent()) session_regenerate_id(true);
    q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', [$j, 'odhlaseni', 'firemní telefon – střídání směny']);
    flash("$j: odhlášeno, na směně je teď někdo jiný. Přihlaste se prosím svým jménem.", 'warn');
    return true;
}

// ---------- Prodejna (čtečka na recepci): odemčení PINem bez přihlášení ----------
const PRODEJNA_COOKIE = 'tmk_prodejna';
/** Tajný token čtečky pro trvalé odemčení na zařízení = hash(PIN + sůl). Při změně PINu se staré cookies zneplatní. */
function prodejna_token(string $pin): string
{
    $salt = (string)nastaveni('prodejna_salt', '');
    return hash('sha256', 'prodejna|' . $pin . '|' . $salt);
}
/** Je čtečka na tomto zařízení odemčená? Přihlášený člověk (admin/recepce) vidí Prodejnu vždy. */
function prodejna_odemceno(string $pin): bool
{
    if (uzivatel()) return true;
    if ($pin === '') return false;
    if (!empty($_SESSION['prodejna'])) return true;
    $c = (string)($_COOKIE[PRODEJNA_COOKIE] ?? '');
    return $c !== '' && hash_equals(prodejna_token($pin), $c);
}
function prodejna_cookie(string $hodnota, int $expirace): void
{
    if (headers_sent()) return;
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    setcookie(PRODEJNA_COOKIE, $hodnota, ['expires' => $expirace, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
}

/** Role: admin (vše) · hlavni (hlavní pracovník – upravuje masérky) · recepce. */
function je_admin(?array $u = null): bool { return (($u ?? uzivatel())['role'] ?? '') === 'admin'; }
function smi_upravit_tym(?array $u = null): bool { return in_array(($u ?? uzivatel())['role'] ?? '', ['admin', 'hlavni'], true); }
function vyzaduj_admina(): void { if (!je_admin()) { http_response_code(403); exit('Tuto akci smí jen admin.'); } }
function vyzaduj_tym(): void { if (!smi_upravit_tym()) { http_response_code(403); exit('Tuto akci smí jen admin nebo hlavní pracovník.'); } }
function kdo(): string { return uzivatel()['jmeno'] ?? 'web'; }

function csrf(): string
{
    session_start_safe();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_pole(): string { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function over_csrf(): void
{
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Neplatný formulář – obnovte stránku.'); }
}

function flash(?string $msg = null, string $typ = 'ok')
{
    session_start_safe();
    if ($msg !== null) { $_SESSION['flash'][] = [$typ, $msg]; return null; }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}
function presmeruj(string $url): void { header('Location: ' . $url); exit; }

function zapis_log(string $akce, string $detail = '', ?string $kdo = null): void
{
    q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', [$kdo ?? kdo(), $akce, $detail]);
}

// ---------- Zákazník: statistiky, štítky, bonus ----------
const STAVY = [
    'zadost' => 'Žádost z webu',
    'potvrzeno' => 'Potvrzeno',
    'probehlo' => 'Proběhlo',
    'neprisel' => 'Nepřišel',
    'zruseno_vcas' => 'Zrušeno včas',
    'zruseno_pozde' => 'Zrušeno pozdě',
    'odmitnuto' => 'Odmítnuto',
    'vyreseno' => 'Vyřešeno',
];
const PLATBY = [
    '' => '— neurčeno —',
    'hotove' => 'Hotově',
    'karta' => 'Kartou',
    'prevod' => 'Převodem',
    'poukaz' => 'Poukazem',
    'bonus' => 'Bonus – zdarma',
    'darek' => '🎁 Dárek od salonu',
];
/** Způsoby platby pro výběr: „Dárek od salonu“ smí dát jen vedoucí a admin (u rezervace, která dárkem už je, zůstane v nabídce všem). */
function platby_volby(string $aktualni = ''): array
{
    $u = uzivatel();
    return ($u && smi_upravit_tym($u)) || $aktualni === 'darek' ? PLATBY : array_diff_key(PLATBY, ['darek' => 1]);
}
const TLAK = ['' => '—', 'jemne' => 'jemně', 'stredne' => 'středně', 'silne' => 'silně'];

/** Atmosféry tematické masérny (projekce na zeď + hudba). Klíč se ukládá k rezervaci (rezervace.atmosfera) a chodí i z webu. */
const ATMOSFERY = [
    'prales'  => ['nazev' => 'Prales',  'en' => 'Rainforest', 'ikona' => '🌿', 'popis' => 'mlha, zeleň a zpěv ptáků'],
    'plaz'    => ['nazev' => 'Pláž',    'en' => 'Beach',      'ikona' => '🏝', 'popis' => 'šum moře při západu slunce'],
    'vodopad' => ['nazev' => 'Vodopád', 'en' => 'Waterfall',  'ikona' => '💧', 'popis' => 'tekoucí voda a klid'],
    'chram'   => ['nazev' => 'Chrám',   'en' => 'Temple',     'ikona' => '🪷', 'popis' => 'lotosy, svíčky a večerní klid'],
];
/** Krátký štítek atmosféry („🌿 Prales“), prázdný pro neznámý klíč. */
function atmosfera_html(?string $klic, bool $en = false): string
{
    $a = ATMOSFERY[(string)$klic] ?? null;
    return $a ? $a['ikona'] . ' ' . h($en ? $a['en'] : $a['nazev']) : '';
}
/** Existuje aspoň jedna tematická masérna? (jinak se výběr atmosféry nikde nenabízí) */
function tematicka_maserna_je(): bool
{
    static $je = null;
    return $je ??= (bool)qv('SELECT 1 FROM mistnosti WHERE aktivni=1 AND tematicka=1 LIMIT 1');
}

/** Proběhlo se nastaví samo jen tam, kde masérka masáž spustila na tabletu (START) – to je důkaz, že klient přišel.
 *  Ostatní potvrzené termíny, které už skončily, zůstanou „ke kontrole“ v přehledu Dnes, aby se nepřišel
 *  zapomenutý klient nepočítal jako návštěva (a nedostal razítko do bonusu). */
function uzavri_probehle(): void
{
    q("UPDATE rezervace SET stav='probehlo', zmeneno=?, zmenil='automaticky (tablet)'
       WHERE stav='potvrzeno' AND konec IS NOT NULL AND konec < ?
         AND EXISTS (SELECT 1 FROM sezeni s WHERE s.rezervace_id=rezervace.id AND s.start IS NOT NULL)", [nyni(), nyni()]);
}

/** Potvrzené termíny, které už skončily a nikdo neoznačil, jestli klient přišel. */
function ke_kontrole(): array
{
    return q("SELECT r.*, z.jmeno, z.prijmeni, z.telefon, s.nazev AS sluzba, v.popis AS var_popis, m.jmeno AS maserka
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        LEFT JOIN sluzby s ON s.id=v.sluzba_id LEFT JOIN maserky m ON m.id=r.maserka_id
        WHERE r.stav='potvrzeno' AND r.konec IS NOT NULL AND r.konec < ? ORDER BY r.zacatek", [nyni()])->fetchAll();
}

function zakaznik_statistika(int $id): array
{
    $navstevy = q("SELECT r.*, v.popis AS var_popis, s.nazev AS sluzba, m.jmeno AS maserka
        FROM rezervace r LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id
        LEFT JOIN maserky m ON m.id=r.maserka_id
        WHERE r.zakaznik_id=? AND r.stav='probehlo' ORDER BY r.zacatek DESC", [$id])->fetchAll();
    $pocet = count($navstevy);
    $posledni = $navstevy[0] ?? null;

    // obvyklý interval mezi návštěvami
    $interval = null;
    if ($pocet >= 2) {
        $t1 = strtotime($navstevy[0]['zacatek']); $t2 = strtotime($navstevy[$pocet - 1]['zacatek']);
        $interval = (int)round(($t1 - $t2) / 86400 / ($pocet - 1));
    }
    $nejSluzba = qv("SELECT s.nazev FROM rezervace r JOIN varianty v ON v.id=r.varianta_id JOIN sluzby s ON s.id=v.sluzba_id
        WHERE r.zakaznik_id=? AND r.stav='probehlo' GROUP BY s.id ORDER BY COUNT(*) DESC LIMIT 1", [$id]);
    $nejMaserka = qv("SELECT m.jmeno FROM rezervace r JOIN maserky m ON m.id=r.maserka_id
        WHERE r.zakaznik_id=? AND r.stav='probehlo' GROUP BY m.id ORDER BY COUNT(*) DESC LIMIT 1", [$id]);
    $neprisel = (int)qv("SELECT COUNT(*) FROM rezervace WHERE zakaznik_id=? AND stav IN ('neprisel','zruseno_pozde')
        AND COALESCE(zacatek,vytvoreno) >= ?", [$id, date('Y-m-d', strtotime('-12 months'))]);
    $za6m = (int)qv("SELECT COUNT(*) FROM rezervace WHERE zakaznik_id=? AND stav='probehlo' AND zacatek >= ?",
        [$id, date('Y-m-d', strtotime('-6 months'))]);

    return compact('navstevy', 'pocet', 'posledni', 'interval', 'nejSluzba', 'nejMaserka', 'neprisel', 'za6m');
}

/** Automatické štítky podle historie + ruční štítky recepce. Vrací [[text, třída, popis], ...] */
function zakaznik_stitky(array $z, array $st): array
{
    $out = [];
    if (($z['zdroj'] ?? '') === 'vzor') $out[] = ['🧪 VZOR', 'vzor', 'vzorový zákazník – smaže se v Nastavení'];
    $prahStaly = (int)nastaveni('prah_staly_navstev', 6);
    $prahSpici = (int)nastaveni('prah_spici_dni', 90);
    $prahNesp = (int)nastaveni('prah_nespolehlivy', 2);
    $dniOdPosledni = $st['posledni'] ? (int)floor((time() - strtotime($st['posledni']['zacatek'])) / 86400) : null;

    if ($st['pocet'] <= 1) $out[] = ['🆕 Nový', 'nove', 'nejvýš 1 návštěva'];
    if ($st['za6m'] >= $prahStaly) $out[] = ['⭐ Stálý', 'staly', "$st[za6m] návštěv za 6 měsíců"];
    elseif ($st['pocet'] >= $prahStaly && $dniOdPosledni !== null && $dniOdPosledni >= $prahSpici)
        $out[] = ['💤 Spící', 'spici', "naposledy před $dniOdPosledni dny"];
    if ($st['neprisel'] >= $prahNesp) $out[] = ['⚠️ Nespolehlivý', 'nesp', "$st[neprisel]× nepřišel / pozdní storno za 12 měsíců"];
    if ($z['volny_termin']) $out[] = ['⏱ Vezme i volný termín', 'volny', $z['volny_kdy']];
    if ($z['blokovany']) $out[] = ['⛔ Blokovaný', 'blok', 'online jen žádost, rozhodne recepce'];
    if (!empty($z['pap_karta_od'])) $out[] = ['📇 Papírová kartička', 'pap', 'po zaplacené masáži orazítkovat kartičku'];
    return $out;
}

/**
 * Kdo si objednal poukaz (web i recepce), má být v zákaznících hned – ne až po zaplacení – aby se dostal do Google kontaktů
 * a při hovoru bylo vidět jméno. Založí chybějící zákazníky podle telefonu objednatele (existujícím jen doplní prázdné jméno/e-mail).
 * Zrušené a vzorové poukazy se neberou. Volá se po objednávce z webu a před každou synchronizací kontaktů. Vrací počet nově založených.
 */
function poukazy_kupujici_do_zakazniku(?int $jenPoukaz = null): int
{
    $n = 0;
    try {
        $rows = q("SELECT p.id, p.objednal_tel, p.objednal_jmeno, p.objednal_email, p.zdroj FROM poukazy p
            WHERE p.zdroj <> 'vzor' AND p.stav <> 'zruseno' AND TRIM(p.objednal_tel) <> '' AND TRIM(p.objednal_jmeno) <> ''" . ($jenPoukaz ? ' AND p.id=' . (int)$jenPoukaz : '') . "
              AND NOT EXISTS (SELECT 1 FROM zakaznici z WHERE z.telefon = p.objednal_tel AND z.jmeno <> '') ORDER BY p.id")->fetchAll();
        foreach ($rows as $p) {
            $tel = telefon_norm((string)$p['objednal_tel']);
            if ($tel === '') continue;
            $jm = preg_split('~\s+~', trim((string)$p['objednal_jmeno']), 2);
            $byl = (bool)q1('SELECT 1 FROM zakaznici WHERE telefon=?', [$tel]);
            zakaznik_najdi_nebo_zaloz($tel, $jm[0] ?? '', $jm[1] ?? '', filter_var($p['objednal_email'], FILTER_VALIDATE_EMAIL) ? (string)$p['objednal_email'] : '', $p['zdroj'] === 'web' ? 'web' : 'recepce');
            if (!$byl) $n++;
        }
    } catch (Throwable $e) { error_log('kupující poukazů do zákazníků: ' . $e->getMessage()); }
    return $n;
}

/** Poukazy, které si zákazník objednal/koupil (podle telefonu objednatele), nejnovější první; bez zrušených. */
function zakaznik_koupene_poukazy(string $tel, int $limit = 3): array
{
    if ($tel === '') return [];
    return q("SELECT * FROM poukazy WHERE objednal_tel=? AND zdroj<>'vzor' AND stav<>'zruseno' ORDER BY vytvoreno DESC LIMIT " . (int)$limit, [$tel])->fetchAll();
}

/**
 * Razítko za nákup poukazu: dostane ho kupující (podle telefonu objednatele; když v kartotéce není, založí se),
 * a to jednou, jakmile je poukaz zaplacený. Vrací id zákazníka nebo null.
 */
function poukaz_razitko(int $poukazId): ?int
{
    $p = q1('SELECT * FROM poukazy WHERE id=?', [$poukazId]);
    if ($p && $p['platba'] === 'darek') return null;   // poukaz darovaný salonem: nikdo ho nekoupil, razítko není
    if (!$p || !empty($p['razitko_zak_id']) || !in_array($p['stav'], ['zaplaceno', 'vydano', 'uplatneno'], true)) return $p['razitko_zak_id'] ?? null;
    $tel = telefon_norm((string)$p['objednal_tel']);
    if ($tel === '') return null;
    $jm = preg_split('~\s+~', trim((string)$p['objednal_jmeno']), 2);
    $zid = zakaznik_najdi_nebo_zaloz($tel, $jm[0] ?? '', $jm[1] ?? '', (string)$p['objednal_email']);
    if (!$zid) return null;
    q('UPDATE poukazy SET razitko_zak_id=? WHERE id=? AND razitko_zak_id IS NULL', [$zid, $poukazId]);
    return $zid;
}

/**
 * Vlastní fotky služeb pro web (Nastavení → Ceník → Fotky služeb). Uložené v data/sluzby-foto/<kód>.<jpg|webp|png>,
 * na web jdou přes veřejnou kopii v public/ (v názvu čas změny kvůli mezipaměti). Web je dostane v /api/stav (fotky)
 * a u služby s vlastní fotkou už nepíše „Ilustrační foto“. Prohlížeč fotku před nahráním zmenší (max. 1600 px).
 */
const SLUZBA_FOTO_TYPY = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_PNG => 'png'];

function sluzba_foto_dir(): string { return dirname(cfg()['db_path']) . '/sluzby-foto'; }

function sluzba_foto_soubor(string $kod): ?string
{
    if (!preg_match('~^[a-z0-9-]{1,40}$~', $kod)) return null;
    foreach (SLUZBA_FOTO_TYPY as $ext) { $f = sluzba_foto_dir() . "/$kod.$ext"; if (is_file($f)) return $f; }
    return null;
}

/** Adresa veřejné kopie (relativní, např. /sluzba-foto-tradicni-1794000000.jpg), nebo null. */
function sluzba_foto_url(string $kod): ?string
{
    $f = sluzba_foto_soubor($kod);
    if (!$f) return null;
    $ext = pathinfo($f, PATHINFO_EXTENSION);
    $jmeno = "sluzba-foto-$kod-" . filemtime($f) . ".$ext";
    $pub = dirname(__DIR__) . "/public/$jmeno";
    if (!is_file($pub)) {
        foreach (glob(dirname(__DIR__) . "/public/sluzba-foto-$kod-*") ?: [] as $stary) @unlink($stary);
        if (!@copy($f, $pub)) return null;
    }
    return "/$jmeno";
}

/** Všechny vlastní fotky pro web: [kód služby => absolutní adresa]. */
function sluzby_fotky_web(): array
{
    $o = [];
    foreach (q('SELECT kod FROM sluzby WHERE kod IS NOT NULL AND aktivni=1')->fetchAll(PDO::FETCH_COLUMN) as $kod) {
        $u = sluzba_foto_url((string)$kod);
        if ($u) $o[$kod] = rtrim(cfg()['url'] ?? '', '/') . $u;
    }
    return $o;
}

function sluzba_foto_nahraj(string $kod, array $soubor): ?string
{
    if (!preg_match('~^[a-z0-9-]{1,40}$~', $kod) || !qv('SELECT 1 FROM sluzby WHERE kod=?', [$kod])) return 'Neznámá služba.';
    if (($soubor['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($soubor['tmp_name'])) return 'Fotka se nenahrála (možná je moc velká – zkuste menší).';
    if ($soubor['size'] > 6 * 1024 * 1024) return 'Fotka je větší než 6 MB.';
    $i = @getimagesize($soubor['tmp_name']);
    if (!$i || !isset(SLUZBA_FOTO_TYPY[$i[2]])) return 'Fotka musí být JPG, WebP nebo PNG.';
    if ($i[0] < 600 || $i[1] < 400) return 'Fotka je moc malá – aspoň 600 × 400 px (ideálně na šířku, 3 : 2).';
    if (!is_dir(sluzba_foto_dir()) && !@mkdir(sluzba_foto_dir(), 0775, true)) return 'Nejde vytvořit složku pro fotky.';
    sluzba_foto_smaz($kod);
    $cil = sluzba_foto_dir() . "/$kod." . SLUZBA_FOTO_TYPY[$i[2]];
    if (!move_uploaded_file($soubor['tmp_name'], $cil)) return 'Fotku se nepodařilo uložit.';
    @chmod($cil, 0664);
    sluzba_foto_url($kod);
    return null;
}

function sluzba_foto_smaz(string $kod): void
{
    if (!preg_match('~^[a-z0-9-]{1,40}$~', $kod)) return;
    foreach (SLUZBA_FOTO_TYPY as $ext) @unlink(sluzba_foto_dir() . "/$kod.$ext");
    foreach (glob(dirname(__DIR__) . "/public/sluzba-foto-$kod-*") ?: [] as $stary) @unlink($stary);
}

/** Chce zákazník poukaz poslat e-mailem? / Platí převodem? (texty voleb z webu se ukládají česky) */
function poukaz_chce_email(array $p): bool { return mb_stripos((string)$p['prevzeti'], 'e-mail') !== false; }
function poukaz_platba_prevodem(array $p): bool { return mb_stripos((string)$p['platba'], 'převod') !== false; }

/** Číslo objednávky poukazu, jak ho zná zákazník z e-mailu (= variabilní symbol platby). */
function poukaz_cislo_obj(array $p): string
{
    return trim((string)($p['vs'] ?? '')) !== '' ? (string)$p['vs'] : (string)$p['id'];
}

/**
 * Potvrzení objednávky poukazu z webu zákazníkovi (bez poukazu – ten platí až po zaplacení):
 *  - převodem: údaje k platbě, poukaz přijde e-mailem do 90 minut od připsání platby;
 *  - hotově / vyzvednutí: ať se pro poukaz zastaví na recepci v otevírací době a zaplatí hotově.
 */
function poukaz_email_objednavka(int $pid): void
{
    $p = q1('SELECT * FROM poukazy WHERE id=?', [$pid]);
    if (!$p || !filter_var($p['objednal_email'], FILTER_VALIDATE_EMAIL)) return;
    $popis = trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] . ' (' . kc((int)$p['hodnota']) . ')' : 'na částku ' . kc((int)$p['hodnota']);
    $cislo = $p['vs'] !== '' ? $p['vs'] : (string)$p['id'];
    $r = ['Dobrý den,', '', "děkujeme za objednávku dárkového poukazu č. $cislo – $popis" . (trim((string)$p['pro_koho']) !== '' ? ', pro: ' . trim($p['pro_koho']) : '') . '.', ''];
    $ucet = salon_ucet();
    if (poukaz_platba_prevodem($p) && $ucet !== '') {
        array_push($r, 'Prosíme o úhradu převodem:', "  Účet: $ucet", '  IBAN: ' . ucet_iban($ucet), '  Částka: ' . kc((int)$p['hodnota']), "  Variabilní symbol: $cislo", '',
            poukaz_chce_email($p)
                ? 'Jakmile platba dorazí na náš účet, pošleme vám poukaz e-mailem – obvykle do 90 minut od připsání platby (převod z jiné banky může trvat až do dalšího pracovního dne).'
                : 'Jakmile platba dorazí na náš účet, poukaz pro vás připravíme na recepci.');
        if (function_exists('storno_do') && ($do = storno_do($p))) array_push($r, '', 'Zaplaťte prosím do ' . storno_datum($do) . '. Když platba do té doby nepřijde, objednávka se sama zruší a nemusíte nic dělat.');
    } else {
        array_push($r, 'Pro poukaz se prosím zastavte na recepci v otevírací době (Po–Pá 9–20 h) a zaplaťte ho v hotovosti – ' . kc((int)$p['hodnota']) . '.',
            "Stačí říct číslo objednávky $cislo.");
    }
    if (!empty($p['platnost_do'])) array_push($r, '', 'Poukaz platí do ' . date('j. n. Y', strtotime((string)$p['platnost_do'])) . ' – do té doby je potřeba se na masáž objednat (telefon 778 429 329).');
    // poučení o odstoupení jen u poukazu koupeného online převodem (vyzvednutý na prodejně se kupuje až v salonu)
    if (($p['zdroj'] ?? '') === 'web' && poukaz_platba_prevodem($p)) array_push($r, '', 'Od smlouvy můžete do 14 dnů od zakoupení odstoupit, dokud poukaz není uplatněn – online na https://www.thaimost.cz/odstoupeni-od-smlouvy/ nebo e-mailem na salon@thaimost.cz.');
    array_push($r, '', 'Děkujeme a těšíme se na vás.', 'Thajské masáže Most', 'SNP 2654/26, 434 01 Most', '+420 778 429 329 · salon@thaimost.cz', 'www.thaimost.cz', '', 'Uložte si nás do telefonu, ať při hovoru vidíte, kdo volá: https://www.thaimost.cz/thai-most.vcf');
    posli_email($p['objednal_email'], "Thai Most – objednávka dárkového poukazu č. $cislo", implode("\n", $r) . "\n");
}

/** Poděkování po uplatnění celého poukazu: e-mail tomu, kdo poukaz objednal (jiný kontakt u poukazu není).
 *  $pred = řádek poukazu PŘED uplatněním; pošle se jen při přechodu z platného poukazu na „uplatněno“. Nikdy neshodí stránku. */
function poukaz_email_uplatneno(array $pred): bool
{
    try {
        if (!in_array($pred['stav'] ?? '', ['zaplaceno', 'vydano'], true)) return false;
        $p = q1('SELECT * FROM poukazy WHERE id=?', [(int)$pred['id']]);
        if (!$p || $p['stav'] !== 'uplatneno' || !filter_var($p['objednal_email'], FILTER_VALIDATE_EMAIL)) return false;
        $popis = trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] : 'na částku ' . kc((int)$p['hodnota']);
        $r = ['Dobrý den,', '', "dárkový poukaz $p[kod] – $popis" . (trim((string)$p['pro_koho']) !== '' ? ', pro: ' . trim($p['pro_koho']) : '') . ', který jste u nás zakoupili, byl dnes uplatněn.',
            '', 'Děkujeme, že jste si vybrali Thai Most, a těšíme se na další návštěvu.', '',
            'Thajské masáže Most', 'SNP 2654/26, 434 01 Most', '+420 778 429 329 · salon@thaimost.cz', 'www.thaimost.cz'];
        return posli_email($p['objednal_email'], "Thai Most – váš dárkový poukaz $p[kod] byl uplatněn", implode("\n", $r) . "\n") > 0;
    } catch (Throwable $e) { error_log('e-mail o uplatnění poukazu: ' . $e->getMessage()); return false; }
}

/** Zrušení poukazu v kartotéce: zákazník dostane e-mail, že je objednávka zrušená. U nezaplacené objednávky i s výzvou, ať neplatí.
 *  $predtim = stav před zrušením. Vrací true, když se e-mail odeslal. */
function poukaz_email_zruseno(int $pid, string $predtim, string $duvod = ''): bool
{
    $p = q1('SELECT * FROM poukazy WHERE id=?', [$pid]);
    if (!$p || !filter_var($p['objednal_email'], FILTER_VALIDATE_EMAIL)) return false;
    $popis = trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] . ' (' . kc((int)$p['hodnota']) . ')' : 'na částku ' . kc((int)$p['hodnota']);
    $cislo = poukaz_cislo_obj($p);
    $r = ['Dobrý den,', '', "objednávku dárkového poukazu č. $cislo – $popis – jsme zrušili" . ($duvod !== '' ? ", $duvod" : '') . '.'];
    if ($predtim === 'objednano') array_push($r, '', 'Nic prosím neplaťte. Pokud jste platbu už odeslali, dejte nám vědět a domluvíme se na dalším postupu.' . ($duvod !== '' ? ' Pokud poukaz ještě chcete, stačí ho na www.thaimost.cz objednat znovu.' : ''));
    else array_push($r, '', 'V případě dotazů nám prosím zavolejte nebo napište.');
    array_push($r, '', 'Děkujeme za pochopení.', 'Thajské masáže Most', 'SNP 2654/26, 434 01 Most', '+420 778 429 329 · salon@thaimost.cz', 'www.thaimost.cz');
    return posli_email($p['objednal_email'], "Thai Most – zrušení objednávky dárkového poukazu č. $cislo", implode("\n", $r) . "\n") > 0;
}

/**
 * Po spárování platby převodem: poukaz se aktivuje (stav „vydáno“) a když ho zákazník chtěl e-mailem, rovnou se mu pošle.
 * Vrací text do poznámky / logu.
 */
function poukaz_po_zaplaceni(int $pid): string
{
    $p = q1('SELECT * FROM poukazy WHERE id=?', [$pid]);
    if (!$p || $p['stav'] !== 'zaplaceno') return '';
    if (!poukaz_chce_email($p)) return '';
    if (!filter_var($p['objednal_email'], FILTER_VALIDATE_EMAIL)) return 'Poukaz chtěl e-mailem, ale e-mail chybí – pošlete ho ručně.';
    if (!function_exists('poukaz_posli_emailem')) return '';
    [$txt, $typ] = poukaz_posli_emailem($p, $p['objednal_email']);
    if ($typ === 'ok') {
        q("UPDATE poukazy SET stav='vydano', poznamka=TRIM(poznamka || ' ' || ?) WHERE id=? AND stav='zaplaceno'", ['Poukaz odeslán e-mailem ' . date('j. n. Y H:i') . ' na ' . $p['objednal_email'] . ' (po spárování platby) – aktivní.', $pid]);
        zapis_log('poukaz_vydan_email', $p['kod'], 'systém');
        return "poukaz odeslán na $p[objednal_email] a aktivován";
    }
    q("UPDATE poukazy SET poznamka=TRIM(poznamka || ' ' || ?) WHERE id=?", ['⚠ Automatické odeslání poukazu se nepovedlo: ' . $txt, $pid]);
    foreach (posta_upozorneni() as $adr) posli_email($adr, "Poukaz $p[kod] se nepodařilo odeslat zákazníkovi", "Platba za poukaz $p[kod] je spárovaná, ale poukaz se nepodařilo poslat na $p[objednal_email]:\n$txt\n\n" . rtrim(cfg()['url'], '/') . "/?r=poukaz&id=$pid\n", null, 'interni');
    return 'odeslání poukazu selhalo: ' . $txt;
}

/** Slevový kód z rozesílky, jak ho recepce opíše z e-mailu (velká písmena, bez mezer). */
function sleva_kod_norm(string $k): string { return strtoupper(preg_replace('~[^A-Za-z0-9-]~', '', $k)); }

/** Platné a ještě neuplatněné slevy zákazníka (podle karty zákazníka nebo jeho e-mailu). */
function slevy_zakaznika(array $z): array
{
    try {
        return q("SELECT * FROM slevy WHERE rezervace_id IS NULL AND plati_do>=? AND (zakaznik_id=? OR (email<>'' AND LOWER(email)=?)) ORDER BY plati_do",
            [date('Y-m-d'), (int)$z['id'], mb_strtolower(trim((string)($z['email'] ?? ''))) ?: '-'])->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Platby, za které se dává razítko (masáž na poukaz jen když je to v nastavení zapnuté). Masáž se slevou z e-mailu (sleva_id) razítko nedostává. */
function bonus_platby(): array
{
    $p = ['hotove', 'karta', 'prevod'];
    if (nastaveni('bonus_pocita_poukaz') === '1') $p[] = 'poukaz';
    return $p;
}

/**
 * Papírová věrnostní kartička (starší zákazníci bez internetu): elektronicky víme, kolik razítek na ní má být.
 * Vrací položky od vydání kartičky, které recepce ještě na papír nevyznačila:
 * zaplacené masáže (už začaly / proběhly), koupené dárkové poukazy (razítko kupujícímu) a masáže zdarma (výměna plné kartičky).
 */
function pap_neorazitkovane(array $z): array
{
    if (empty($z['pap_karta_od'])) return [];
    $in = "'" . implode("','", bonus_platby()) . "'";
    $o = [];
    foreach (q("SELECT r.id, r.zacatek, r.platba, s.nazev AS sluzba, v.popis AS var_popis FROM rezervace r
        LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id
        WHERE r.zakaznik_id=? AND r.pap_razitko IS NULL AND r.zacatek>=? AND r.zacatek<=?
          AND (r.stav='probehlo' OR r.stav='potvrzeno') AND (r.platba IN ($in) OR r.platba='bonus') AND r.sleva_id IS NULL
        ORDER BY r.zacatek", [$z['id'], $z['pap_karta_od'], nyni()])->fetchAll() as $r)
        $o[] = ['typ' => 'rez', 'id' => (int)$r['id'], 'kdy' => $r['zacatek'], 'zdarma' => $r['platba'] === 'bonus',
                'popis' => trim(($r['sluzba'] ?? 'masáž') . ' ' . ($r['var_popis'] ?? ''))];
    try {
        foreach (q("SELECT id, kod, vytvoreno FROM poukazy WHERE razitko_zak_id=? AND pap_razitko IS NULL
            AND stav IN ('zaplaceno','vydano','uplatneno') AND vytvoreno>=? ORDER BY vytvoreno", [$z['id'], $z['pap_karta_od']])->fetchAll() as $p)
            $o[] = ['typ' => 'pk', 'id' => (int)$p['id'], 'kdy' => $p['vytvoreno'], 'zdarma' => false, 'popis' => 'nákup poukazu ' . $p['kod']];
    } catch (Throwable $e) {}
    usort($o, fn($a, $b) => strcmp($a['kdy'], $b['kdy']));
    return $o;
}

/** Recepce vyznačila položku na papírové kartičce. */
function pap_orazitkuj(string $typ, int $id): void
{
    $t = $typ === 'pk' ? 'poukazy' : 'rezervace';
    q("UPDATE $t SET pap_razitko=? WHERE id=? AND pap_razitko IS NULL", [nyni(), $id]);
}

/** Akce s papírovou kartičkou z karty zákazníka / rezervace (POST akce=pap_*). Vrací true, když akci obsloužila. */
function pap_post(string $zpet): bool
{
    $akce = (string)($_POST['akce'] ?? '');
    if (strncmp($akce, 'pap_', 4) !== 0) return false;
    $zid = (int)($_POST['zid'] ?? 0);
    $z = $zid ? q1('SELECT * FROM zakaznici WHERE id=?', [$zid]) : null;
    if (!$z) { flash('Zákazník nenalezen.', 'err'); presmeruj($zpet); }
    if ($akce === 'pap_zapnout') {
        q('UPDATE zakaznici SET pap_karta_od=? WHERE id=? AND pap_karta_od IS NULL', [nyni(), $zid]);
        if (($_POST['razitka'] ?? '') !== '') q('UPDATE zakaznici SET pocatecni_razitka=? WHERE id=?', [max(0, (int)$_POST['razitka']), $zid]);
        zapis_log('pap_karta', "zákazník #$zid – má papírovou kartičku");
        flash('Zapsáno: zákazník má papírovou kartičku. Od teď vám kartotéka připomene, kdy ji orazítkovat.');
    } elseif ($akce === 'pap_vypnout') {
        q('UPDATE zakaznici SET pap_karta_od=NULL WHERE id=?', [$zid]);
        zapis_log('pap_karta', "zákazník #$zid – papírová kartička zrušena");
        flash('Papírová kartička zrušena (razítka v kartotéce zůstávají).');
    } elseif ($akce === 'pap_razitko') {
        pap_orazitkuj((string)($_POST['typ'] ?? ''), (int)($_POST['id'] ?? 0));
        zapis_log('pap_razitko', "zákazník #$zid");
        flash('Zapsáno – papírová kartička orazítkována.');
    } elseif ($akce === 'pap_vse') {
        $n = 0;
        foreach (pap_neorazitkovane($z) as $x) { pap_orazitkuj($x['typ'], $x['id']); $n++; }
        zapis_log('pap_razitko', "zákazník #$zid – vše ($n)");
        flash("Zapsáno – orazítkováno $n×.");
    }
    presmeruj($zpet);
    return true;
}

/** Kolik razítek má být teď na papírové kartičce + text pro recepci. */
function pap_stav(array $b): array
{
    // plná kartička čeká na masáž zdarma → na kartičce je všech N razítek
    $na = $b['zdarma'] > 0 ? $b['po'] : $b['razitka'];
    return ['na' => $na, 'po' => $b['po'], 'plna' => $b['zdarma'] > 0];
}

/**
 * Bonus: každá N-tá zaplacená masáž zdarma.
 * Věrnostní karta platí nastaveni('bonus_platnost_mesicu') měsíců od poslední zapsané masáže (nebo nákupu poukazu);
 * když zákazník tak dlouho nepřijde, nasbíraná razítka propadnou a karta začíná od nuly (0 = bez expirace).
 */
function zakaznik_bonus(array $z): array
{
    $po = max(1, (int)nastaveni('bonus_po', 5));
    $platnostM = max(0, (int)nastaveni('bonus_platnost_mesicu', 12));
    $in = "'" . implode("','", bonus_platby()) . "'";

    // chronologický seznam bonusových událostí (zaplacené proběhlé masáže + nákupy poukazů)
    $ud = [];
    foreach (q("SELECT zacatek AS kdy FROM rezervace WHERE zakaznik_id=? AND stav='probehlo' AND platba IN ($in) AND sleva_id IS NULL", [$z['id']])->fetchAll() as $r)
        $ud[] = (string)$r['kdy'];
    try {
        foreach (q("SELECT vytvoreno AS kdy FROM poukazy WHERE razitko_zak_id=? AND stav IN ('zaplaceno','vydano','uplatneno')", [$z['id']])->fetchAll() as $p)
            $ud[] = (string)$p['kdy'];
    } catch (Throwable $e) {}
    sort($ud);

    $vyuzite = (int)qv("SELECT COUNT(*) FROM rezervace WHERE zakaznik_id=? AND stav IN ('probehlo','potvrzeno') AND platba='bonus'", [$z['id']]);

    $posledni = $ud ? end($ud) : null;
    $zaplacene = count($ud);     // bez expirace: všechny události
    $resetnuto = false;          // došlo k propadnutí kvůli delší pauze
    $plati_do = null;
    $prosle = false;

    if ($platnostM > 0 && $posledni) {
        // začátek aktuálního „streaku“ = poslední událost, před níž byla pauza delší než platnost
        $start = 0;
        for ($i = 1, $n = count($ud); $i < $n; $i++) {
            if (strtotime($ud[$i]) > strtotime($ud[$i - 1] . " +$platnostM months")) { $start = $i; $resetnuto = true; }
        }
        $zaplacene = count($ud) - $start;                                   // jen události v aktuálním streaku
        $plati_do = date('Y-m-d', strtotime($posledni . " +$platnostM months"));
        if (nyni() > date('Y-m-d H:i:s', strtotime($posledni . " +$platnostM months"))) $prosle = true;
    }

    // papírová razítka počítáme jen pokud nedošlo k propadnutí
    $pocat = $resetnuto ? 0 : (int)$z['pocatecni_razitka'];
    $razitka = $prosle ? 0 : ($pocat + $zaplacene);
    $zdarma = $prosle ? 0 : max(0, intdiv($razitka, $po) - $vyuzite);

    return ['razitka' => $razitka % $po, 'po' => $po, 'zdarma' => $zdarma, 'celkem' => $razitka,
            'prosle' => $prosle, 'posledni' => $posledni, 'plati_do' => $plati_do, 'platnost_m' => $platnostM];
}

function zakaznik_poukazy(int $id): array
{
    return q("SELECT * FROM poukazy WHERE zakaznik_id=? AND stav IN ('zaplaceno','vydano') AND zustatek>0 ORDER BY platnost_do", [$id])->fetchAll();
}

function jmeno_z(array $z): string { return trim(($z['jmeno'] ?? '') . ' ' . ($z['prijmeni'] ?? '')) ?: telefon_cz($z['telefon'] ?? ''); }

/** Najde zákazníka podle telefonu, nebo založí nového. Prázdná jména u existujícího doplní, nepřepisuje. */
function zakaznik_najdi_nebo_zaloz(string $tel, string $jmeno, string $prijmeni, string $email = '', string $zdroj = 'recepce'): int
{
    $z = q1('SELECT * FROM zakaznici WHERE telefon=?', [$tel]);
    if ($z) {
        $upd = [];
        if ($z['jmeno'] === '' && $jmeno !== '') $upd['jmeno'] = $jmeno;
        if ($z['prijmeni'] === '' && $prijmeni !== '') $upd['prijmeni'] = $prijmeni;
        if ($z['email'] === '' && $email !== '') $upd['email'] = $email;
        foreach ($upd as $k => $v) q("UPDATE zakaznici SET $k=? WHERE id=?", [$v, $z['id']]);
        return (int)$z['id'];
    }
    q('INSERT INTO zakaznici(telefon,jmeno,prijmeni,email,zdroj) VALUES(?,?,?,?,?)', [$tel, $jmeno, $prijmeni, $email, $zdroj]);
    return (int)db()->lastInsertId();
}

// ---------- Rezervace ----------
function varianty_select(?int $vybrana = null): string
{
    $rows = q("SELECT v.id, v.popis, v.cena, s.nazev, s.kat FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id
        WHERE v.aktivni=1 AND s.aktivni=1 ORDER BY s.poradi, v.poradi")->fetchAll();
    $o = '<option value="">— vyberte —</option>';
    $kat = null;
    foreach ($rows as $r) {
        if ($r['kat'] !== $kat) { if ($kat !== null) $o .= '</optgroup>'; $kat = $r['kat']; $o .= '<optgroup label="' . ($kat === 'wellness' ? 'Wellness a rituály' : 'Masáže') . '">'; }
        $o .= '<option value="' . $r['id'] . '"' . ($vybrana == $r['id'] ? ' selected' : '') . '>' . h($r['nazev'] . ' – ' . $r['popis'] . ' – ' . kc($r['cena'])) . '</option>';
    }
    return $o . '</optgroup>';
}

/** Kolize: jiná aktivní rezervace, kde je masérka (jako první nebo druhá) ve stejném čase. U párové masérky končí dřív (masaz_konec). */
function prestavka(): int { return max(0, min(60, (int)nastaveni('prestavka_min', '10'))); }

function kolize(int $maserka, string $od, string $do, int $mimoId = 0): array
{
    $pm = prestavka();   // čas na výměnu: masérka musí mít mezi dvěma masážemi aspoň tolik minut
    return q("SELECT r.*, z.jmeno, z.prijmeni, z.telefon, COALESCE(r.masaz_konec, r.konec) AS m_konec FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id
        WHERE (r.maserka_id=? OR r.maserka2_id=?) AND r.stav IN ('potvrzeno','probehlo') AND r.id<>? AND r.zacatek < datetime(?, '+$pm minutes') AND datetime(COALESCE(r.masaz_konec, r.konec), '+$pm minutes') > ?",
        [$maserka, $maserka, $mimoId, $do, $od])->fetchAll();
}

/** Do kdy jsou u rezervace potřeba masérky. */
function rez_masaz_konec(array $r): string { return $r['masaz_konec'] ?: $r['konec']; }

function rezervace_detail(int $id): ?array
{
    return q1("SELECT r.*, v.popis AS var_popis, v.minuty, v.cena AS var_cena, v.maserky AS var_maserky, v.maserky_min, v.wellness_mistnost,
        s.nazev AS sluzba, m.jmeno AS maserka, m2.jmeno AS maserka2, z.jmeno, z.prijmeni, z.telefon, z.email
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id
        LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id
        LEFT JOIN maserky m ON m.id=r.maserka_id LEFT JOIN maserky m2 ON m2.id=r.maserka2_id WHERE r.id=?", [$id]);
}

// ---------- Poukazy ----------
function poukaz_kod(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $k = 'TM-' . date('y') . '-';
        for ($i = 0; $i < 5; $i++) $k .= $abc[random_int(0, strlen($abc) - 1)];
    } while (qv('SELECT 1 FROM poukazy WHERE kod=?', [$k]));
    return $k;
}
/** Hledání poukazu podle kódu bez ohledu na pomlčky, mezery a velikost písmen („tm 0123“ = „TM-0123“). Vrací řádek nebo null. */
function poukaz_podle_kodu(string $k): ?array
{
    $klic = preg_replace('~[^A-Z0-9]~', '', strtoupper($k));
    if ($klic === '') return null;
    $ocisti = fn($sl) => "REPLACE(REPLACE(REPLACE(REPLACE(UPPER($sl),'-',''),' ',''),'/',''),'.','')";
    // najde podle vlastního kódu poukazu, čísla objednávky (variabilní symbol – recepce ho píše na předtištěný poukaz) i čísla předtištěného poukazu
    return q1("SELECT * FROM poukazy WHERE {$ocisti('kod')}=? OR (vs<>'' AND vs=?) OR (cislo_tisteny<>'' AND {$ocisti('cislo_tisteny')}=?)
               ORDER BY CASE WHEN {$ocisti('kod')}=? THEN 0 WHEN vs=? THEN 1 ELSE 2 END, id DESC LIMIT 1", [$klic, $klic, $klic, $klic, $klic]);
}

/** Kód poukazu tak, jak se ukládá a hledá: velká písmena, bez mezer (i ručně opsané kódy z vytištěných poukazů). */
function poukaz_kod_norm(string $k): string
{
    return mb_substr(preg_replace('~[^A-Z0-9/._-]~', '', strtoupper(preg_replace('~\s+~', '', $k))), 0, 40);
}
const STAVY_POUKAZU = [
    'objednano' => 'Objednáno (čeká na platbu)',
    'zaplaceno' => 'Zaplaceno',
    'vydano' => 'Aktivní (vydáno)',
    'uplatneno' => 'Uplatněno',
    'propadle' => 'Propadlé',
    'zruseno' => 'Zrušeno',
];

/** Kód(y) poukazu, které chce zákazník u žádosti uplatnit (z webu). Každý kód dohledá v kartotéce –
 *  když existuje, ukáže odkaz na poukaz se stavem a zůstatkem; jinak odkaz do hledání poukazů. */
function poukaz_kod_html(string $kod): string
{
    $kusy = preg_split('~[\s,;]+~', trim($kod), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = [];
    foreach (array_slice($kusy, 0, 3) as $k) {
        if (($p = poukaz_podle_kodu($k))) {
            $out[] = '<a href="/?r=poukaz&id=' . (int)$p['id'] . '"><b>' . h($p['kod']) . '</b></a> <span class="muted small">'
                . h(STAVY_POUKAZU[$p['stav']] ?? $p['stav']) . ' · zůstatek ' . kc($p['zustatek'])
                . ($p['platnost_do'] ? ' · platí do ' . date('j. n. Y', strtotime($p['platnost_do'])) : '') . '</span>';
        } else {
            $out[] = '<a href="/?r=poukazy&amp;q=' . urlencode($k) . '">' . h($k) . '</a> <span class="muted small">v kartotéce nenalezen (starší řada?)</span>';
        }
    }
    return implode('<br>', $out);
}

// ---------- E-maily ----------
require_once __DIR__ . '/posta.php';
require_once __DIR__ . '/platby.php';

/**
 * Zařadí e-mail do fronty a (je-li účet nastavený) hned ho odešle. Vrací číslo ve frontě, 0 = neplatná adresa.
 * $ucet: 'zakaznici' = komunikace se zákazníky, 'interni' = ostatní (upozornění pro salon, směny…). Účty: Správa → Pošta.
 */
function posli_email(string $komu, string $predmet, string $text, ?array $priloha = null, string $ucet = 'zakaznici'): int
{
    if (!filter_var($komu, FILTER_VALIDATE_EMAIL)) return 0;
    if (!isset(POSTA_UCTY[$ucet])) $ucet = 'zakaznici';
    q('INSERT INTO emaily(komu,predmet,text,priloha_nazev,priloha_mime,priloha_obsah,ucet) VALUES(?,?,?,?,?,?,?)',
        [$komu, $predmet, $text, $priloha['nazev'] ?? '', $priloha['mime'] ?? '', $priloha['obsah'] ?? '', $ucet]);
    $id = (int)db()->lastInsertId();
    odesli_frontu($id);
    return $id;
}

function odesli_frontu(?int $jenId = null): void
{
    $rows = $jenId ? q("SELECT * FROM emaily WHERE id=? AND stav<>'odeslano'", [$jenId])->fetchAll()
                   : q("SELECT * FROM emaily WHERE stav<>'odeslano' ORDER BY id LIMIT 20")->fetchAll();
    if (!$rows) return;
    require_once __DIR__ . '/smtp.php';
    foreach ($rows as $e) {
        $smtp = posta_ucet($e['ucet'] ?? 'zakaznici');
        if ($smtp['host'] === '') continue; // účet nenastavený – e-mail čeká ve frontě
        try {
            smtp_send($smtp, $e['komu'], $e['predmet'], $e['text'],
                $e['priloha_obsah'] !== '' ? ['nazev' => $e['priloha_nazev'], 'mime' => $e['priloha_mime'], 'obsah' => $e['priloha_obsah']] : null);
            q("UPDATE emaily SET stav='odeslano', odeslano=?, chyba='' WHERE id=?", [nyni(), $e['id']]);
        } catch (Throwable $ex) {
            q("UPDATE emaily SET stav='chyba', chyba=? WHERE id=?", [mb_substr($ex->getMessage(), 0, 300), $e['id']]);
        }
    }
}

// ---------- Ochrana veřejného API ----------
function limit_ip(string $akce, int $max): bool
{
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $okno = date('Y-m-d H');
    $klic = $akce . ':' . hash('sha256', $ip . $okno . __FILE__);
    q("DELETE FROM limit_ip WHERE okno < ?", [date('Y-m-d H', strtotime('-2 hours'))]);
    $r = q1('SELECT pocet FROM limit_ip WHERE klic=?', [$klic]);
    if ($r && $r['pocet'] >= $max) return false;
    if ($r) q('UPDATE limit_ip SET pocet=pocet+1 WHERE klic=?', [$klic]);
    else q('INSERT INTO limit_ip(klic,pocet,okno) VALUES(?,1,?)', [$klic, $okno]);
    return true;
}

// Zámek přihlášení: po 5 chybných heslech k jednomu loginu se přihlášení na ten login na 2 minuty zamkne
// (bez ohledu na to, z jaké IP pokusy jdou). Chyby starší 15 minut se nepočítají, úspěšné přihlášení počítadlo smaže.
// Ukládá se do tabulky limit_ip (klic „zamek:…“, okno = čas poslední chyby).
const ZAMEK_LOGINU_CHYB = 5;
const ZAMEK_LOGINU_SEKUND = 120;

function zamek_loginu_klic(string $login): string
{
    return 'zamek:' . hash('sha256', mb_strtolower(trim($login)) . __FILE__);
}

/** Kolik sekund ještě zbývá do odemčení (0 = není zamčeno). */
function zamek_loginu_zbyva(string $login): int
{
    if (trim($login) === '') return 0;
    $r = q1('SELECT pocet, okno FROM limit_ip WHERE klic=?', [zamek_loginu_klic($login)]);
    if (!$r || $r['pocet'] < ZAMEK_LOGINU_CHYB) return 0;
    $zbyva = (int)strtotime($r['okno']) + ZAMEK_LOGINU_SEKUND - time();
    if ($zbyva <= 0) { q('DELETE FROM limit_ip WHERE klic=?', [zamek_loginu_klic($login)]); return 0; }
    return $zbyva;
}

/** Zapíše chybný pokus; vrátí true, když se tím login právě zamkl. */
function zamek_loginu_chyba(string $login): bool
{
    if (trim($login) === '') return false;
    $klic = zamek_loginu_klic($login);
    $ted = date('Y-m-d H:i:s');
    $r = q1('SELECT pocet, okno FROM limit_ip WHERE klic=?', [$klic]);
    if ($r && (int)strtotime($r['okno']) < time() - 900) { q('DELETE FROM limit_ip WHERE klic=?', [$klic]); $r = null; }
    if ($r) q('UPDATE limit_ip SET pocet=pocet+1, okno=? WHERE klic=?', [$ted, $klic]);
    else q('INSERT INTO limit_ip(klic,pocet,okno) VALUES(?,1,?)', [$klic, $ted]);
    return (($r['pocet'] ?? 0) + 1) >= ZAMEK_LOGINU_CHYB;
}

function zamek_loginu_smaz(string $login): void
{
    q('DELETE FROM limit_ip WHERE klic=?', [zamek_loginu_klic($login)]);
}
