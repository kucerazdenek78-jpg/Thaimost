<?php
// Aktualizace souborů kartotéky z GitHubu přes soubor (když nejde terminál kontejneru), stejně jako vzorová data:
// do data/ (nebo nasazeni-tmp/) se nahraje aktualizace.json  {"commit": "<sha commitu>", "soubory": {"app/lib.php": "<sha256 souboru>", …}}
// Při nejbližším načtení stránky se všechny soubory stáhnou z raw.githubusercontent.com (pevný commit), ověří se
// jejich SHA-256 a teprve když sedí VŠECHNY, zapíší se (staré verze do zálohy). Výsledek je v aktualizace-vysledek.txt.
// Spouštěcí soubor se zkusí smazat; když to práva nedovolí (Synology ACL), hotový commit se označí v aktualizace-hotovo.txt,
// aby se nasazení nespouštělo pořád dokola. Soubor může vložit jen ten, kdo má přístup k NAS.

const AKTUALIZACE_REPO = 'kucerazdenek78-jpg/Thaimost';

/** Výpis webových poukazů „e-mailem, ale s platbou hotově" (chyba formuláře do 2. 12. 2026) pro dořešení:
 *  spouští se souborem data/vypis-poukazy.req (vloží jen ten, kdo má přístup k NAS), výsledek je v data/vypis-poukazy.json. */
function vypis_poukazu_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/vypis-poukazy.req";
    if (!is_file($f)) return;
    @unlink($f);
    try {
        $r = q("SELECT * FROM poukazy WHERE zdroj='web' AND prevzeti LIKE '%e-mail%' AND platba NOT LIKE '%převod%' ORDER BY vytvoreno")->fetchAll(PDO::FETCH_ASSOC);
        @file_put_contents("$dir/vypis-poukazy.json", json_encode(['cas' => date('Y-m-d H:i:s'), 'poukazy' => $r], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    } catch (Throwable $e) { @file_put_contents("$dir/vypis-poukazy.json", json_encode(['chyba' => $e->getMessage()])); }
}

/** Stav synchronizace Google kontaktů pro kontrolu (bez tajných údajů): spouští se souborem data/gk-stav.req, výsledek je v data/gk-stav.json. */
function gk_stav_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/gk-stav.req";
    if (!is_file($f)) return;
    @unlink($f);
    try {
        $n = [];
        foreach (['auto', 'spojeni', 'posledni_chyba', 'posledni_sync', 'posledni_kontrola', 'posledni_vysledek', 'prvni_sync', 'auto_cas', 'ucet_overeny', 'jmeno_maserka'] as $k)
            $n[$k] = (string)(q1('SELECT hodnota FROM google_nast WHERE klic=?', [$k])['hodnota'] ?? '');
        if ($n['auto_cas'] !== '') $n['auto_cas'] = date('Y-m-d H:i:s', (int)$n['auto_cas']);
        $n['pripojeno'] = (bool)q1("SELECT 1 FROM google_nast WHERE klic='refresh_token' AND hodnota<>''");
        $c = fn($sql) => (int)(q1($sql)['n'] ?? 0);
        $o = ['cas' => date('Y-m-d H:i:s'), 'nastaveni' => $n,
            'zakazniku' => $c("SELECT COUNT(*) AS n FROM zakaznici WHERE zdroj<>'vzor'"),
            'zakazniku_bez_jmena' => $c("SELECT COUNT(*) AS n FROM zakaznici WHERE zdroj<>'vzor' AND TRIM(jmeno)='' AND TRIM(prijmeni)=''"),
            'zakazniku_podle_zdroje' => q("SELECT zdroj, COUNT(*) AS n FROM zakaznici GROUP BY zdroj")->fetchAll(PDO::FETCH_KEY_PAIR),
            'vazeb_na_google' => $c('SELECT COUNT(*) AS n FROM google_kontakty'),
            'vazeb_smazanych_v_google' => $c("SELECT COUNT(*) AS n FROM google_kontakty WHERE etag='smazano'"),
            'zakazniku_bez_vazby' => $c("SELECT COUNT(*) AS n FROM zakaznici z WHERE z.zdroj NOT IN ('vzor','google') AND NOT EXISTS (SELECT 1 FROM google_kontakty g WHERE g.zakaznik_id=z.id)"),
            'posledni_zapis_do_google' => (string)(q1('SELECT MAX(synchronizovano) AS n FROM google_kontakty')['n'] ?? ''),
            'poukazu_s_telefonem' => $c("SELECT COUNT(*) AS n FROM poukazy WHERE zdroj<>'vzor' AND stav<>'zruseno' AND TRIM(objednal_tel)<>''"),
            'kupujicich_poukazu_mimo_zakazniky' => $c("SELECT COUNT(DISTINCT objednal_tel) AS n FROM poukazy p WHERE zdroj<>'vzor' AND stav<>'zruseno' AND TRIM(objednal_tel)<>'' AND NOT EXISTS (SELECT 1 FROM zakaznici z WHERE z.telefon=p.objednal_tel)"),
        ];
        @file_put_contents("$dir/gk-stav.json", json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    } catch (Throwable $e) { @file_put_contents("$dir/gk-stav.json", json_encode(['chyba' => $e->getMessage()])); }
}

/** Kontrola párování plateb (jen čtení, bez hesel): spouští se souborem data/platby-stav.req, výsledek je v data/platby-stav.json. */
function platby_stav_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/platby-stav.req";
    if (!is_file($f)) return;
    $obsah = trim((string)@file_get_contents($f));
    $dni = max(1, min(120, (int)$obsah ?: 3));   // obsah souboru = kolik dní zpět [mezera a den RRRR-MM-DD, jehož avíza se vypíšou celá]
    $den = preg_match('~\s(\d{4}-\d{2}-\d{2})$~', $obsah, $mm) ? $mm[1] : '';
    @unlink($f);
    try {
        $od = date('Y-m-d', strtotime("-$dni days"));
        $n = [];
        foreach (['platby.auto', 'platby.tik', 'platby.posledni_uid', 'platby.uidvalidity', 'platby.interval', 'platby.odesilatel', 'platby.posledni_chyba', 'platby.posledni_nacteni'] as $k)
            $n[$k] = (string)(q1('SELECT hodnota FROM posta_nast WHERE klic=?', [$k])['hodnota'] ?? '');
        if (ctype_digit($n['platby.tik']) && (int)$n['platby.tik'] > 0) $n['platby.tik'] = date('Y-m-d H:i:s', (int)$n['platby.tik']);
        $o = ['cas' => date('Y-m-d H:i:s'), 'nastaveni' => $n, 'nastaveno' => function_exists('platby_nastaveno') ? platby_nastaveno() : null,
            'poukazy' => q("SELECT id, vs, stav, hodnota, zustatek, sluzba_text, vytvoreno, platnost_do, objednal_jmeno, objednal_email, prevzeti, platba, zdroj, cislo_tisteny, poznamka
                            FROM poukazy WHERE zdroj<>'vzor' AND vytvoreno >= ? ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC),
            'duplicitni_vs' => q("SELECT vs, COUNT(*) AS n, GROUP_CONCAT(id) AS id FROM poukazy WHERE vs<>'' GROUP BY vs HAVING COUNT(*)>1")->fetchAll(PDO::FETCH_ASSOC),
            'platby' => q("SELECT id, prijato, odesilatel, predmet, castka_hal, vs, protistrana, zprava, overeny, stav, navrh_poukaz_id, navrh_typ, poukaz_id, sparoval, sparovano, vytvoreno, na_ucet
                           FROM platby WHERE prijato >= ? OR vytvoreno >= ? ORDER BY id", [$od, $od])->fetchAll(PDO::FETCH_ASSOC),
            'emaily' => q("SELECT id, komu, predmet, stav, chyba, vytvoreno, odeslano, ucet, priloha_nazev FROM emaily WHERE vytvoreno >= ? AND (predmet LIKE '%oukaz%' OR predmet LIKE '%latb%') ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC),
            'firmy' => q('SELECT id, ucet, ico, nazev, platce_dph, rada FROM firmy')->fetchAll(PDO::FETCH_ASSOC),
            'doklady' => (int)(q1('SELECT COUNT(*) AS n FROM doklady')['n'] ?? 0),
            'doklady_seznam' => q('SELECT d.cislo, d.firma_id, d.platba_id, d.poukaz_id, d.vs, d.castka_hal, d.na_ucet, d.zaplaceno, d.vystaveno, d.odeslano, d.storno FROM doklady d WHERE d.vystaveno >= ? ORDER BY d.id', [$od])->fetchAll(PDO::FETCH_ASSOC),
            'emaily_doklady' => q("SELECT id, komu, predmet, stav, chyba, vytvoreno, odeslano FROM emaily WHERE vytvoreno >= ? AND predmet LIKE '%doklad%' ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC),
            'emaily_chyby' => q("SELECT id, komu, predmet, stav, chyba, vytvoreno FROM emaily WHERE vytvoreno >= ? AND stav <> 'odeslano' ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC),
            'kontrola_den' => (string)(q1("SELECT hodnota FROM posta_nast WHERE klic='platby.kontrola_den'")['hodnota'] ?? ''),
            'platby_stav' => (string)(q1("SELECT hodnota FROM posta_nast WHERE klic='platby.stav'")['hodnota'] ?? ''),
            'nesparovane' => q("SELECT id, prijato, castka_hal, vs, protistrana, zprava, stav, na_ucet, navrh_poukaz_id, navrh_typ, substr(text,1,700) AS text FROM platby WHERE prijato >= ? AND stav NOT IN ('sparovano','odchozi') ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC),
            'den' => $den === '' ? [] : q('SELECT id, msg_id, prijato, vytvoreno, castka_hal, vs, stav, poukaz_id, na_ucet, text FROM platby WHERE substr(prijato,1,10)=? ORDER BY id', [$den])->fetchAll(PDO::FETCH_ASSOC),
            'ukazka' => q("SELECT id, prijato, predmet, text FROM platby WHERE castka_hal > 0 ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_ASSOC),
            'ucet' => (string)nastaveni('platba_ucet', ''),
            'log' => q("SELECT cas, kdo, akce, detail FROM log WHERE cas >= ? AND (akce LIKE '%platb%' OR akce LIKE '%poukaz%') ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC),
        ];
        @file_put_contents("$dir/platby-stav.json", json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
    } catch (Throwable $e) { @file_put_contents("$dir/platby-stav.json", json_encode(['chyba' => $e->getMessage()])); }
}

/** Jednorázová omluva za zpoždění poukazů (výpadek avíz 16. 12. 2026): spouští se souborem data/omluva.req s JSON {"ids":[čísla poukazů]},
 *  pošle se jen na objednávky, které jsou pořád „objednáno“ a platí se převodem; jeden e-mail na adresu. Výsledek je v data/omluva.json. */
function omluva_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/omluva.req";
    if (!is_file($f)) return;
    $zad = json_decode((string)@file_get_contents($f), true);
    @unlink($f);
    $hash = hash('sha256', json_encode($zad));
    if (is_file("$dir/omluva.json") && str_contains((string)@file_get_contents("$dir/omluva.json"), $hash)) return;   // totéž zadání už bylo odesláno
    $vysl = ['cas' => date('Y-m-d H:i:s'), 'zadani' => $hash, 'odeslano' => [], 'vynechano' => []];
    try {
        $sk = [];
        foreach (array_unique(array_map('intval', (array)($zad['ids'] ?? []))) as $id) {
            $p = q1('SELECT * FROM poukazy WHERE id=?', [$id]);
            if (!$p || $p['stav'] !== 'objednano' || mb_stripos((string)$p['platba'], 'převod') === false || !filter_var($p['objednal_email'], FILTER_VALIDATE_EMAIL)) { $vysl['vynechano'][] = $id; continue; }
            $sk[mb_strtolower(trim((string)$p['objednal_email']))][] = poukaz_cislo_obj($p);
        }
        foreach ($sk as $adr => $cisla) {
            $c = count($cisla) > 1 ? 'k objednávkám č. ' . implode(' a ', $cisla) : 'k objednávce č. ' . $cisla[0];
            $txt = "Dobrý den,\n\nomlouváme se, dnes jsme měli technický výpadek při zpracování plateb, a proto Vám dárkový poukaz $c ještě nedorazil.\n\n"
                . "Pokud jste platbu už odeslali, nic dalšího dělat nemusíte. Poukaz Vám pošleme e-mailem nejpozději zítra ráno.\n\n"
                . "Pokud jste ještě neplatili, platební údaje z původního e-mailu platí dál.\n\n"
                . "Děkujeme za pochopení a přejeme krásné Vánoce.\nThai Most – thajské masáže\nSNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n";
            $eid = posli_email($adr, 'Thai Most – omluva za zpoždění dárkového poukazu', $txt);
            $r = $eid ? q1('SELECT stav, chyba FROM emaily WHERE id=?', [$eid]) : null;
            $vysl['odeslano'][] = ['cisla' => $cisla, 'email_id' => $eid, 'stav' => $r['stav'] ?? '', 'chyba' => $r['chyba'] ?? ''];
        }
        q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', ['Claude', 'omluva_poukazy', 'omluva za zpoždění: ' . count($sk) . ' e-mailů']);
    } catch (Throwable $e) { $vysl['chyba'] = $e->getMessage(); }
    @file_put_contents("$dir/omluva.json", json_encode($vysl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/** Ruční označení zaplacených objednávek (platba ověřená na výpisu z banky, bez avíza): soubor data/zaplaceno.req s JSON
 *  {"vs":["26200",…],"datum":"2026-12-16"}. Jen objednávky ve stavu „objednáno“: zaplaceno → poukaz e-mailem + aktivace → doklad (firma účtu pro nové
 *  objednávky) + e-mail s dokladem. Výsledek je v data/zaplaceno.json. */
function zaplaceno_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/zaplaceno.req";
    if (!is_file($f)) return;
    $zad = json_decode((string)@file_get_contents($f), true);
    @unlink($f);
    $dat = preg_match('~^\d{4}-\d{2}-\d{2}$~', (string)($zad['datum'] ?? '')) ? (string)$zad['datum'] : date('Y-m-d');
    $vysl = ['cas' => date('Y-m-d H:i:s'), 'umi_poslat' => function_exists('poukaz_posli_emailem'), 'umi_doklad' => function_exists('doklad_vystav'), 'polozky' => []];
    foreach (array_unique(array_map('strval', (array)($zad['vs'] ?? []))) as $vs) {
        $r = ['vs' => $vs];
        try {
            $p = q1('SELECT * FROM poukazy WHERE vs=?', [$vs]);
            if (!$p) { $r['chyba'] = 'objednávka nenalezena'; $vysl['polozky'][] = $r; continue; }
            $r += ['id' => (int)$p['id'], 'kod' => $p['kod'], 'hodnota' => (int)$p['hodnota'], 'jmeno' => $p['objednal_jmeno'], 'prevzeti' => $p['prevzeti'], 'stav_pred' => $p['stav']];
            if (!in_array($p['stav'], ['objednano', 'zaplaceno'], true)) { $r['chyba'] = 'není ve stavu objednáno ani zaplaceno – vynecháno'; $vysl['polozky'][] = $r; continue; }
            if (!$vysl['umi_poslat']) { $r['chyba'] = 'chybí funkce pro odeslání poukazu – nic nezměněno'; $vysl['polozky'][] = $r; continue; }
            $pozn = 'Zaplaceno převodem ' . date('j. n. Y', strtotime($dat)) . ' (' . number_format((int)$p['hodnota'], 2, ',', ' ') . " Kč, VS $vs, ověřeno na výpisu z banky, označeno ručně).";
            q("UPDATE poukazy SET stav='zaplaceno', platnost_do=COALESCE(platnost_do, ?), poznamka=TRIM(poznamka || ' ' || ?) WHERE id=? AND stav='objednano'", [poukaz_platnost_od(), $pozn, $p['id']]);
            if ($p['stav'] === 'objednano') q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', ['Claude', 'poukaz_zaplaceno_rucne', "$p[kod] (VS $vs) – platba ověřena na výpisu"]);
            else q("UPDATE poukazy SET platnost_do=COALESCE(platnost_do, ?), poznamka=TRIM(poznamka || ' ' || ?) WHERE id=?", [poukaz_platnost_od(), $pozn, $p['id']]);
            try { poukaz_razitko((int)$p['id']); } catch (Throwable $e) {}
            $r['poukaz'] = poukaz_po_zaplaceni((int)$p['id']);
            if ($vysl['umi_doklad']) {
                $firma = doklad_firma_uctu(trim((string)($zad['ucet'] ?? '')) !== '' ? (string)$zad['ucet'] : salon_ucet());
                if (!$firma) $r['doklad'] = 'účet nemá přiřazenou firmu – doklad nevystaven';
                else {
                    [$did, $ch] = doklad_vystav(q1('SELECT * FROM poukazy WHERE id=?', [$p['id']]), $firma, null, $dat . ' 12:00:00', (int)$p['hodnota'] * 100, 'Claude');
                    if (!$did) $r['doklad'] = (string)$ch;
                    else { $r['doklad'] = (string)q1('SELECT cislo FROM doklady WHERE id=?', [$did])['cislo']; $r['doklad_email'] = doklad_posli($did)[0]; }
                }
            }
            $r['stav_po'] = (string)q1('SELECT stav FROM poukazy WHERE id=?', [$p['id']])['stav'];
        } catch (Throwable $e) { $r['chyba'] = $e->getMessage(); }
        $vysl['polozky'][] = $r;
    }
    // doklad ke spárované platbě z avíza (firma podle účtu v avízu) + odeslání zákazníkovi
    foreach (array_unique(array_map('intval', (array)($zad['platby'] ?? []))) as $pid) {
        $r = ['platba' => $pid];
        try {
            $pl = q1('SELECT * FROM platby WHERE id=?', [$pid]);
            $pk = $pl && $pl['poukaz_id'] ? q1('SELECT * FROM poukazy WHERE id=?', [$pl['poukaz_id']]) : null;
            $firma = $pl ? doklad_firma_platby($pl) : null;
            if (!$pl || $pl['stav'] !== 'sparovano' || !$pk || !$firma) $r['chyba'] = 'platba není spárovaná nebo účet nemá firmu';
            else {
                [$did, $ch] = doklad_vystav($pk, $firma, $pl, (string)$pl['prijato'], (int)$pl['castka_hal'], 'Claude');
                if (!$did) $r['chyba'] = (string)$ch;
                else { $r['vs'] = $pl['vs']; $r['doklad'] = (string)q1('SELECT cislo FROM doklady WHERE id=?', [$did])['cislo']; $r['doklad_email'] = doklad_posli($did)[0]; }
            }
        } catch (Throwable $e) { $r['chyba'] = $e->getMessage(); }
        $vysl['polozky'][] = $r;
    }
    @file_put_contents("$dir/zaplaceno.json", json_encode($vysl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/** Kontrolní průchod schránky plateb za posledních N dní (N = obsah souboru data/platby-zpetne.req), výsledek v data/platby-zpetne.json. */
function platby_zpetne_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/platby-zpetne.req";
    if (!is_file($f)) return;
    $dni = max(1, min(60, (int)trim((string)@file_get_contents($f)) ?: 3));
    @unlink($f);
    $pred = (int)(q1('SELECT MAX(id) AS n FROM platby')['n'] ?? 0);
    try { $r = platby_nacti($dni); } catch (Throwable $e) { $r = ['chyba' => $e->getMessage()]; }
    $r['nova_avisa'] = q('SELECT id, prijato, castka_hal, vs, stav, poukaz_id, na_ucet, protistrana FROM platby WHERE id > ? ORDER BY id', [$pred])->fetchAll(PDO::FETCH_ASSOC);
    $r['doklady'] = q('SELECT d.cislo, d.vs, d.castka_hal, d.odeslano FROM doklady d JOIN platby p ON p.id=d.platba_id WHERE p.id > ?', [$pred])->fetchAll(PDO::FETCH_ASSOC);
    @file_put_contents("$dir/platby-zpetne.json", json_encode(['cas' => date('Y-m-d H:i:s'), 'dni' => $dni] + $r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/** Ukázka e-mailu s dokladem pro salon: soubor data/doklad-ukazka.req (obsah = číslo dokladu, prázdné = poslední). Pošle přesně ten e-mail,
 *  který dostává zákazník, ale jen na adresy pro upozornění (Správa → Pošta), s předmětem „UKÁZKA“. Zákazníkovi nejde nic. */
function doklad_ukazka_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/doklad-ukazka.req";
    if (!is_file($f)) return;
    $c = trim((string)@file_get_contents($f));
    @unlink($f);
    $v = ['cas' => date('Y-m-d H:i:s')];
    try {
        $d = $c !== '' ? q1('SELECT * FROM doklady WHERE cislo=?', [$c]) : q1('SELECT * FROM doklady ORDER BY id DESC LIMIT 1');
        if (!$d) $v['chyba'] = 'doklad nenalezen';
        else {
            $pdf = doklady_pdf([$d]);
            $txt = "(UKÁZKA pro salon – takto vypadá e-mail, který dostal zákazník $d[odberatel_email].)\n\n"
                . "Dobrý den,\n\nv příloze posíláme doklad o zaplacení č. $d[cislo] – " . $d['popis'] . ', ' . doklad_kc((int)$d['castka_hal']) . ".\n\n"
                . "Děkujeme.\nThajské masáže Most\nSNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n";
            $v['doklad'] = $d['cislo']; $v['komu'] = [];
            foreach (posta_upozorneni() as $adr) {
                $eid = posli_email($adr, 'UKÁZKA: Thai Most – doklad o zaplacení č. ' . $d['cislo'], $txt, ['nazev' => doklad_soubor($d), 'mime' => 'application/pdf', 'obsah' => $pdf], 'interni');
                $r = $eid ? q1('SELECT stav, chyba FROM emaily WHERE id=?', [$eid]) : null;
                $v['komu'][] = ['adresa' => $adr, 'stav' => $r['stav'] ?? '', 'chyba' => $r['chyba'] ?? ''];
            }
        }
    } catch (Throwable $e) { $v['chyba'] = $e->getMessage(); }
    @file_put_contents("$dir/doklad-ukazka.json", json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/** Ranní záloha platných poukazů e-mailem (PDF): jednou denně po 5:00 při prvním načtení stránky; běží až po odeslání odpovědi.
 *  Ručně: soubor data/poukazy-zaloha.req (pošle hned). Výsledek posledního běhu je v data/poukazy-zaloha.json. */
function poukazy_zaloha_tik(): void
{
    if (!function_exists('poukazy_zaloha_posli')) return;
    $dir = dirname(cfg()['db_path']);
    $rucne = is_file("$dir/poukazy-zaloha.req");
    if ($rucne) @unlink("$dir/poukazy-zaloha.req");
    elseif ((int)date('G') < 5 || nastaveni('poukazy_zaloha_den', '') === date('Y-m-d')) return;
    q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['poukazy_zaloha_den', date('Y-m-d')]);
    register_shutdown_function(function () use ($dir, $rucne) {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        @ignore_user_abort(true); @set_time_limit(300);
        try { [$pocet, $bajtu, $stavy] = poukazy_zaloha_posli(); $v = ['cas' => date('Y-m-d H:i:s'), 'rucne' => $rucne, 'poukazu' => $pocet, 'pdf_bajtu' => $bajtu, 'odeslano' => $stavy]; }
        catch (Throwable $e) { $v = ['cas' => date('Y-m-d H:i:s'), 'chyba' => $e->getMessage()]; }
        @file_put_contents("$dir/poukazy-zaloha.json", json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    });
}

function aktualizace_spust(): void
{
    try { if (function_exists('roz_tik')) roz_tik(); } catch (Throwable $e) {}   // postupné odesílání rozesílek (app/rozesilky.php)
    try { if (function_exists('eet_tik')) eet_tik(); } catch (Throwable $e) {}   // EET: doposlání tržeb bez odezvy (app/eet.php)
    try { poukazy_zaloha_tik(); } catch (Throwable $e) {}
    try { doklad_ukazka_spust(); } catch (Throwable $e) {}
    try { platby_zpetne_spust(); } catch (Throwable $e) {}
    try { zaplaceno_spust(); } catch (Throwable $e) {}
    try { omluva_spust(); } catch (Throwable $e) {}
    try { if (function_exists('nedor_spust')) nedor_spust(); } catch (Throwable $e) {}
    try { platby_stav_spust(); } catch (Throwable $e) {}
    try { vypis_poukazu_spust(); } catch (Throwable $e) {}
    try { gk_stav_spust(); } catch (Throwable $e) {}
    // zadání může ležet v data/ (File Station) nebo v nasazeni-tmp/ (složka přístupná přes MCP připojení k NASu)
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/aktualizace.json";
    if (!is_file($f)) { $dir = dirname(__DIR__) . '/nasazeni-tmp'; $f = "$dir/aktualizace.json"; }
    if (!is_file($f)) return;
    $zadani = json_decode((string)file_get_contents($f), true);
    $commit = (string)($zadani['commit'] ?? '');
    // Spouštěč se zkusí smazat; když to nejde (práva), nasazený commit se poznačí zvlášť, ať se nespouští dokola.
    $hotovoF = "$dir/aktualizace-hotovo.txt";
    $smazano = @unlink($f);
    if (!$smazano && $commit !== '' && is_file($hotovoF) && trim((string)@file_get_contents($hotovoF)) === $commit) return;
    $vysl = "$dir/aktualizace-vysledek.txt";
    $log = function (string $t) use ($vysl) { @file_put_contents($vysl, date('Y-m-d H:i:s') . "  $t\n", FILE_APPEND); };
    try {
        $soubory = $zadani['soubory'] ?? [];
        if (!preg_match('~^[0-9a-f]{7,40}$~', $commit) || !is_array($soubory) || !$soubory) throw new RuntimeException('špatné zadání (commit, soubory)');
        $root = dirname(__DIR__);
        $stazeno = [];
        foreach ($soubory as $cesta => $sha) {
            if (!preg_match('~^(app|public)/[A-Za-z0-9_.-]+\.(php|css|js|json|apk|pdf|png|jpg)$~', (string)$cesta)) throw new RuntimeException("nepovolená cesta $cesta");
            $url = 'https://raw.githubusercontent.com/' . AKTUALIZACE_REPO . "/$commit/kartoteka/$cesta";
            $ctx = stream_context_create(['http' => ['timeout' => 30, 'header' => "User-Agent: thaimost-kartoteka\r\n"]]);
            $obsah = @file_get_contents($url, false, $ctx);
            if ($obsah === false || $obsah === '') throw new RuntimeException("stažení selhalo: $cesta");
            if (!hash_equals(strtolower((string)$sha), hash('sha256', $obsah))) throw new RuntimeException("nesedí SHA-256: $cesta");
            $stazeno[$cesta] = $obsah;
        }
        // záloha je best-effort: nasazeni-tmp, nebo data/, jinak bez zálohy – nasazení kvůli ní nepadá
        $zal = "$root/nasazeni-tmp/zaloha-" . date('Ymd-His');
        if (!@mkdir($zal, 0775, true) && !is_dir($zal)) { $zal = "$dir/zaloha-" . date('Ymd-His'); if (!@mkdir($zal, 0775, true) && !is_dir($zal)) $zal = ''; }
        foreach ($stazeno as $cesta => $obsah) {
            $cil = "$root/$cesta";
            if ($zal !== '' && is_file($cil)) @copy($cil, $zal . '/' . basename($cesta));
            if (@file_put_contents($cil, $obsah) === false) throw new RuntimeException("zápis selhal: $cesta (zbytek nezapsán" . ($zal !== '' ? ", záloha v $zal" : '') . ")");
        }
        @file_put_contents($hotovoF, $commit);   // nasazené označíme (kdyby nešel spouštěč smazat)
        $log("OK commit $commit: " . implode(', ', array_keys($stazeno)) . ($zal !== '' ? " (záloha $zal)" : " (bez zálohy)"));
    } catch (Throwable $e) {
        $log('CHYBA: ' . $e->getMessage());
    }
}
