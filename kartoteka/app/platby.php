<?php
// Platby: bankovní avíza (e-mail „přišla platba“) se čtou ze samostatné schránky (Správa → Pošta → 💳 Platby),
// z textu se vytáhne částka, VS, protiúčet a zpráva a kartotéka navrhne, ke kterému objednanému poukazu platba patří.
// Zaplaceno se poukaz označí až po potvrzení na stránce Správa → Platby (nebo automaticky, je-li to zapnuté,
// avízo přišlo od nastavené adresy banky a sedí VS i částka). Schránka se jen čte: zprávy zůstanou nepřečtené.

require_once __DIR__ . '/nedorucene.php';   // vrácené e-maily (nedoručeno zákazníkovi)

const PLATBY_INTERVALY = [15 => 'každých 15 minut', 30 => 'každých 30 minut', 60 => 'každou hodinu', 120 => 'každé 2 hodiny', 240 => 'každé 4 hodiny', 0 => 'vypnuto – jen ručně tlačítkem'];
/** Jak často se schránka plateb načítá sama (minuty, 0 = vypnuto). Výchozí 1 hodina. */
function platby_interval(): int { $m = (int)posta_n('platby.interval', '60'); return array_key_exists($m, PLATBY_INTERVALY) ? $m : 60; }
const PLATBY_STAVY = ['nova' => 'Ke spárování', 'sparovano' => 'Spárováno', 'ignorovano' => 'Nepatří k poukazu', 'odchozi' => 'Odchozí', 'nerozpoznano' => 'Nerozpoznané avízo'];

/** VS poukazu = číslo poukazu (id v kartotéce), stejné pro web i recepci. */
/** Číslo objednávky poukazu = variabilní symbol platby: dvojčíslí roku + pořadové číslo v roce (26152, 27001, 27002 …),
 *  aby se čísla mezi roky nepletla. Starší poukazy si nechávají původní číslo (do prosince 2026 to bylo jen pořadí).
 *  V roce 2026 pořadí plynule navazuje na dosavadní číslování, od dalšího roku začíná vždy od 1. */
function poukaz_vs_recepce(int $id): string
{
    $rr = date('y');
    $max = 0;
    foreach (q("SELECT vs FROM poukazy WHERE vs LIKE ? AND length(vs) >= 5 AND id <> ?", [$rr . '%', $id])->fetchAll(PDO::FETCH_COLUMN) as $v)
        if (ctype_digit((string)$v)) $max = max($max, (int)substr((string)$v, 2));
    $n = $max > 0 ? $max + 1 : ($rr === '26' ? $id : 1);
    do { $vs = $rr . str_pad((string)$n, 3, '0', STR_PAD_LEFT); $n++; } while (q1('SELECT 1 FROM poukazy WHERE vs=? AND id<>?', [$vs, $id]));
    return $vs;
}

/** Platnost poukazu v měsících od nákupu (Nastavení → Poukazy a platba). Do té doby se musí zákazník objednat. */
function poukaz_platnost_mes(): int { return max(1, min(36, (int)nastaveni('poukaz_platnost_mes', '6'))); }
function poukaz_platnost_od(string $od = 'now'): string { return date('Y-m-d', strtotime($od . ' +' . poukaz_platnost_mes() . ' months')); }

/** Číslo účtu salonu pro platby převodem (Nastavení). Formát „[předčíslí-]číslo/kód banky“. */
function salon_ucet(): string { return trim((string)nastaveni('platba_ucet', '')); }

/** Rozloží a zkontroluje české číslo účtu (modulo 11). Vrací [předčíslí, číslo, banka] nebo null. */
function ucet_rozloz(string $u): ?array
{
    $u = preg_replace('~\s+~', '', $u);
    if (!preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', $u, $m)) return null;
    $kontrola = function (string $c, array $vahy): bool {
        $c = str_pad($c, count($vahy), '0', STR_PAD_LEFT); $sum = 0;
        foreach ($vahy as $i => $v) $sum += (int)$c[$i] * $v;
        return $sum % 11 === 0;
    };
    if ($m[1] !== '' && !$kontrola($m[1], [10, 5, 8, 4, 2, 1])) return null;
    if (!$kontrola($m[2], [6, 3, 7, 9, 10, 5, 8, 4, 2, 1])) return null;
    return [$m[1], $m[2], $m[3]];
}

/** IBAN z českého čísla účtu (CZkk BBBB PPPPPP AAAAAAAAAA). */
function ucet_iban(string $u): string
{
    $r = ucet_rozloz($u);
    if (!$r) return '';
    $bban = $r[2] . str_pad($r[0], 6, '0', STR_PAD_LEFT) . str_pad($r[1], 10, '0', STR_PAD_LEFT);
    $num = $bban . '1235' . '00';   // C=12, Z=35
    $mod = 0;
    foreach (str_split($num) as $ch) $mod = ($mod * 10 + (int)$ch) % 97;
    return 'CZ' . str_pad((string)(98 - $mod), 2, '0', STR_PAD_LEFT) . $bban;
}

function platby_ucet(): array
{
    $c = [];
    foreach (['user', 'pass', 'imap_host', 'imap_port', 'webmail', 'odesilatel', 'auto'] as $p) $c[$p] = posta_n("platby.$p");
    $c['imap_port'] = (int)$c['imap_port'] ?: 993;
    return $c;
}
function platby_nastaveno(): bool { $c = platby_ucet(); return $c['imap_host'] !== '' && $c['user'] !== '' && $c['pass'] !== ''; }

/** Je odesílatel avíza na seznamu adres banky? (adresa i doména, např. „automat@fio.cz“ nebo „@csob.cz“) */
function platby_odesilatel_ok(string $from): ?bool
{
    $povolene = array_filter(array_map('trim', preg_split('~[\s,;]+~', strtolower(platby_ucet()['odesilatel'])) ?: []), 'strlen');
    if (!$povolene) return null;                                   // nenastaveno = nevíme
    $adr = preg_match('~<([^>]+)>~', $from, $m) ? strtolower(trim($m[1])) : strtolower(trim($from));
    foreach ($povolene as $p) {
        $dom = ltrim($p, '@');
        if ($adr === $p || (str_starts_with($p, '@') && (str_ends_with($adr, $p) || str_ends_with($adr, ".$dom")))) return true;   // @rb.cz i @info.rb.cz
    }
    return false;
}

// ---------- Načtení avíz ze schránky ----------

/** Projde nové zprávy ve schránce plateb, uloží avíza a spáruje je. Vrací ['ok','nove','chyba']. */
/**
 * Načte nová avíza ze schránky. $zpetDni > 0 = kontrolní průchod: projde zprávy za posledních N dní znovu bez ohledu na to,
 * kam až se už dočetlo (avízo, které se při běžném načtení nepodařilo stáhnout, se tak doplní; uložená avíza se poznají podle Message-ID).
 */
function platby_nacti(int $zpetDni = 0): array
{
    $c = platby_ucet();
    if (!platby_nastaveno()) return ['ok' => false, 'nove' => 0, 'chyba' => 'Schránka pro platby není nastavená (Správa → Pošta).'];
    $nove = 0;
    try {
        $spoj = imap_prihlas($c['imap_host'], $c['imap_port'], $c['user'], $c['pass']);
        $cmd = $spoj[1];
        $ex = $cmd('EXAMINE INBOX');                                 // jen čtení – nic se neoznačí jako přečtené
        $uv = preg_match('~UIDVALIDITY (\d+)~', $ex, $m) ? $m[1] : '0';
        $posl = $zpetDni > 0 ? 0 : (posta_n('platby.uidvalidity') === $uv ? (int)posta_n('platby.posledni_uid', '0') : 0);
        $zaklad = $posl > 0 ? 'UID SEARCH UID ' . ($posl + 1) . ':*' : 'UID SEARCH SINCE ' . date('j-M-Y', strtotime('-' . ($zpetDni > 0 ? $zpetDni : 60) . ' days'));
        $cisla = fn(string $o) => preg_match('~\* SEARCH([\d ]*)~', $o, $m) ? array_map('intval', array_filter(explode(' ', trim($m[1])), 'strlen')) : [];
        // jen zprávy od banky (když je adresa vyplněná) – v osobní schránce se nestahuje ostatní pošta.
        // Některé servery (Centrum.cz) hledání podle odesílatele neumí – pak se odesílatel zjistí z hlaviček.
        $od = array_values(array_filter(array_map(fn($x) => ltrim(trim($x), '@'), preg_split('~[\s,;]+~', $c['odesilatel']) ?: []), fn($x) => preg_match('~^[a-z0-9@._+-]+$~i', $x)));
        $uids = null;
        if ($od && posta_n('platby.bez_from') !== '1') {
            $kr = 'FROM "' . array_pop($od) . '"';
            foreach ($od as $x) $kr = 'OR FROM "' . $x . '" ' . $kr;
            try { $uids = $cisla($cmd("$zaklad $kr")); }
            catch (RuntimeException $e) { posta_uloz('platby.bez_from', '1'); }
        }
        $podleHlavicek = $c['odesilatel'] !== '' && $uids === null;
        if ($uids === null) $uids = $cisla($cmd($zaklad));
        $uids = array_values(array_filter($uids, fn($u) => $u > $posl));
        sort($uids);
        $davka = array_slice($uids, 0, ($podleHlavicek || $zpetDni > 0) ? 400 : 100);   // po dávkách, ať jedno načtení netrvá dlouho
        $nacist = $davka;
        if ($podleHlavicek && $davka) {
            $nacist = [];
            foreach (array_chunk($davka, 100) as $kus) {
                $f = $cmd('UID FETCH ' . implode(',', $kus) . ' (UID BODY.PEEK[HEADER.FIELDS (FROM)])');
                foreach (preg_split('~^\* \d+ FETCH ~m', $f) as $blok)
                    if (preg_match('~UID (\d+)~', $blok, $m) && platby_odesilatel_ok(imap_hlavicky($blok)['from'])) $nacist[] = (int)$m[1];
            }
            sort($nacist);
        }
        if ($zpetDni > 0 && $nacist) {   // kontrolní průchod: těla se stahují jen u zpráv, které ještě uložené nejsou
            $zname = [];
            foreach (array_chunk($nacist, 100) as $kus) {
                $f = $cmd('UID FETCH ' . implode(',', $kus) . ' (UID BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)])');
                foreach (preg_split('~^\* \d+ FETCH ~m', $f) as $blok)
                    if (preg_match('~UID (\d+)~', $blok, $m) && preg_match('~^Message-ID:\s*(\S+)~im', $blok, $mi) && qv('SELECT 1 FROM platby WHERE msg_id=?', [trim($mi[1])])) $zname[(int)$m[1]] = 1;
            }
            $nacist = array_values(array_filter($nacist, fn($u) => !isset($zname[$u])));
        }
        $chybne = 0;
        foreach ($nacist as $uid) {
            $f = $cmd("UID FETCH $uid (BODY.PEEK[]<0.300000>)");
            $raw = preg_match('~\{(\d+)\}\r\n~', $f, $m, PREG_OFFSET_CAPTURE) ? substr($f, $m[0][1] + strlen($m[0][0]), (int)$m[1][0]) : '';
            // chyba v jedné zprávě nesmí zastavit načítání ostatních (jinak by se na ní zaseklo navždy)
            try { if ($raw !== '' && platby_uloz_zpravu($raw, "$uv:$uid")) $nove++; }
            catch (Throwable $e) { $chybne++; error_log("platby: zpráva UID $uid: " . $e->getMessage()); }
        }
        if ($zpetDni === 0) {
            if ($davka) posta_uloz('platby.posledni_uid', (string)max($davka));
            posta_uloz('platby.uidvalidity', $uv);
        }
        imap_odhlas($spoj);
        $r = ['ok' => true, 'nove' => $nove, 'chyba' => $chybne ? "$chybne zpráv se nepodařilo přečíst (přeskočeny)." : ''];
    } catch (Throwable $e) {
        $r = ['ok' => false, 'nove' => $nove, 'chyba' => mb_substr($e->getMessage(), 0, 200)];
    }
    if ($zpetDni === 0) posta_uloz('platby.stav', json_encode($r + ['cas' => nyni()], JSON_UNESCAPED_UNICODE));
    return $r + ['prosel' => isset($nacist) ? count($nacist) : 0];
}

/** Uloží jednu zprávu jako avízo (jen pokud jde o platbu nebo je od banky). Vrací true, když přibyl nový záznam. */
function platby_uloz_zpravu(string $raw, string $klic): bool
{
    $m = mime_rozloz($raw);
    $id = trim($m['hlavicky']['message-id'] ?? '') ?: $klic;
    if (qv('SELECT 1 FROM platby WHERE msg_id=?', [$id])) return false;
    $from = imap_dekoduj($m['hlavicky']['from'] ?? '');
    $predmet = imap_dekoduj($m['hlavicky']['subject'] ?? '');
    $ts = strtotime($m['hlavicky']['date'] ?? '') ?: time();
    $overeny = platby_odesilatel_ok($from);
    if ($overeny === false) return false;                          // jiný odesílatel než banka – nezajímá nás
    $p = platby_rozpoznej($predmet . "\n" . $m['text']);
    if ($p['castka'] === null && $overeny === null) return false;   // bez nastavené banky bereme jen zprávy s částkou
    // avízo k účtu, který nepatří žádné uložené firmě (např. soukromý účet ve stejné schránce), se přeskočí;
    // příchozí platby se berou jen na účty ze Správa → Doklady → Firmy a účty. Bez uložených firem nebo bez účtu v avízu se bere vše.
    if ($p['castka'] !== null && $p['castka'] > 0 && $p['na_ucet'] !== '' && function_exists('doklad_firmy') && doklad_firmy() && !doklad_firma_uctu($p['na_ucet'])) return false;
    $stav = $p['castka'] === null ? 'nerozpoznano' : ($p['castka'] < 0 ? 'odchozi' : 'nova');
    q('INSERT INTO platby(msg_id,prijato,odesilatel,predmet,castka_hal,vs,protistrana,zprava,text,overeny,stav,na_ucet) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id, date('Y-m-d H:i:s', $ts), mb_substr($from, 0, 200), mb_substr($predmet, 0, 200), $p['castka'], $p['vs'], $p['protistrana'], $p['zprava'],
         mb_substr(trim($m['text']), 0, 3000), $overeny ? 1 : 0, $stav, $p['na_ucet']]);
    $pid = (int)db()->lastInsertId();
    if ($stav === 'nova') platby_navrh($pid);
    return true;
}

/** Vytáhne z textu avíza částku (v haléřích, záporná = odchozí), VS, protiúčet a zprávu. Formáty bank se liší – bere obvyklé popisky. */
function platby_rozpoznej(string $t): array
{
    $t = str_replace(["\xc2\xa0", "\t"], ' ', $t);
    $r = ['castka' => null, 'vs' => '', 'protistrana' => '', 'zprava' => '', 'na_ucet' => ''];
    if (preg_match('~Na\s+účet\s*:?\s*((?:\d{1,6}-)?\d{2,10}\s?/\s?\d{4})~iu', $t, $m)) $r['na_ucet'] = (string)preg_replace('~\s+~', '', $m[1]);   // účet příjemce – podle něj se pozná firma pro doklad
    $cislo = '([+\-−]?\s?\d{1,3}(?:[ .]\d{3})+(?:,\d{1,2})?|[+\-−]?\s?\d+(?:[.,]\d{1,2})?)';
    if (preg_match('~(?:částka|castka|amount|suma|připsáno|pripsano|kredit|výše platby)\b[^0-9+\-−\n]{0,40}' . $cislo . '\s*(?:CZK|Kč|Kc)?~iu', $t, $m)
        || preg_match('~' . $cislo . '\s*(?:CZK|Kč)~u', $t, $m)) {
        $n = str_replace(['−', ' '], ['-', ''], $m[1]);
        if (str_contains($n, ',')) $n = str_replace(['.', ','], ['', '.'], $n);          // 1.000,00 / 1000,00
        elseif (preg_match('~\.\d{3}$~', $n)) $n = str_replace('.', '', $n);              // 1.000 = tisíc
        $r['castka'] = (int)round((float)$n * 100);
        if (preg_match('~\b(odchozí|odchozi|odepsáno|odepsano|debet|platba kartou)\b~iu', $t) && $r['castka'] > 0 && !preg_match('~\b(příchozí|prichozi|připsáno|pripsano|kredit)\b~iu', $t)) $r['castka'] = -$r['castka'];
    }
    if (preg_match('~(?:\bVS\b|variabilní symbol|variabilni symbol|var\.\s*symbol)\s*[:.]?\s*(\d{1,10})\b~iu', $t, $m)) $r['vs'] = ltrim($m[1], '0');
    elseif (preg_match('~\bpoukaz\s+(\d{6,10})\b~iu', $t, $m)) $r['vs'] = $m[1];               // zpráva z QR platby na webu „Poukaz 2611141530“
    if (preg_match('~(?:protiúčet|protiucet|z účtu|z uctu|účet plátce|ucet platce|název protiúčtu|nazev protiuctu|plátce|platce|odesílatel platby)\s*[:]\s*([^\n]{2,120})~iu', $t, $m)) $r['protistrana'] = trim($m[1]);
    if (preg_match('~(?:zpráva pro příjemce|zprava pro prijemce|zpráva příjemci|zprava prijemci|zpráva|zprava|poznámka|poznamka)\s*[:]\s*([^\n]{1,140})~iu', $t, $m)) $r['zprava'] = trim($m[1]);
    return $r;
}

/** Platba na zrušenou objednávku: zákazník dostane e-mail, že dorazila pozdě a že se ozveme. Jen u ověřeného avíza od banky a jednou za platbu.
 *  Vrací větu do upozornění salonu. */
function platby_po_zruseni_zakaznik(array $p, array $zr): string
{
    $komu = trim((string)$zr['objednal_email']);
    if (qv("SELECT 1 FROM log WHERE akce='platba_po_zruseni' AND detail LIKE ? LIMIT 1", ["platba #$p[id] %"])) return 'Zákazník už o tom e-mail dostal.';
    if (!$p['overeny']) return 'Zákazníkovi jsme nic neposlali, odesílatel avíza není ověřený. Zkontrolujte platbu v bance.';
    if (!filter_var($komu, FILTER_VALIDATE_EMAIL)) return 'Zákazník nemá platný e-mail, zavolejte mu.';
    $c = poukaz_cislo_obj($zr); $kc = number_format($p['castka_hal'] / 100, $p['castka_hal'] % 100 ? 2 : 0, ',', ' ') . ' Kč';
    $t = ['Dobrý den,', '', "děkujeme, dorazila nám vaše platba $kc k objednávce dárkového poukazu č. $c. Objednávka už ale byla v té době zrušená, proto vám poukaz nepřišel automaticky.", '',
        'O peníze nepřijdete. Brzy se vám ozveme a domluvíme se, jestli vám poukaz vystavíme, nebo platbu vrátíme. Můžete nám to také rovnou napsat v odpovědi na tento e-mail.', '',
        'Nic dalšího prosím neplaťte.', '', 'Děkujeme.', 'Thajské masáže Most', 'SNP 2654/26, 434 01 Most', '+420 778 429 329 · salon@thaimost.cz', 'www.thaimost.cz'];
    try { $eid = posli_email($komu, "Thai Most – platba ke zrušené objednávce č. $c", implode("\n", $t) . "\n"); } catch (Throwable $e) { error_log('platba po zrušení: ' . $e->getMessage()); $eid = 0; }
    if (!$eid) return 'E-mail zákazníkovi se nepodařilo odeslat, dejte mu vědět sami.';
    q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', ['systém', 'platba_po_zruseni', "platba #$p[id] $zr[kod] e-mail → $komu"]);
    return "Zákazníkovi jsme na $komu napsali, že platba dorazila po zrušení objednávky a že se mu ozvete.";
}

/** Návrh spárování: VS + částka → poukaz ve stavu „objednáno“. */
function platby_navrh(int $id): void
{
    $p = q1('SELECT * FROM platby WHERE id=?', [$id]);
    if (!$p || $p['stav'] !== 'nova' || $p['castka_hal'] === null) return;
    $kand = $p['vs'] !== '' ? q("SELECT * FROM poukazy WHERE stav='objednano' AND vs=?", [$p['vs']])->fetchAll() : [];
    $typ = ''; $pk = null;
    // VS patří zrušenému poukazu: nic nenavrhovat (ani podle částky – mohl by to být cizí poukaz) a dát vědět salonu e-mailem
    $zr = (!$kand && $p['vs'] !== '') ? q1("SELECT * FROM poukazy WHERE stav='zruseno' AND vs=? ORDER BY id DESC", [$p['vs']]) : null;
    if ($zr) {
        q('UPDATE platby SET navrh_poukaz_id=NULL, navrh_typ=? WHERE id=?', ['', $id]);
        try {
            $kc = number_format($p['castka_hal'] / 100, 2, ',', ' ') . ' Kč';
            $txt = "Na účet přišla platba $kc s variabilním symbolem $p[vs], ale poukaz s tímto číslem objednávky je ZRUŠENÝ.\n\n"
                . "Zrušený poukaz: $zr[kod] – " . (trim((string)$zr['sluzba_text']) !== '' ? $zr['sluzba_text'] : kc((int)$zr['hodnota'])) . "\n"
                . "Objednal: $zr[objednal_jmeno], tel. $zr[objednal_tel], $zr[objednal_email]\n"
                . 'Platba přijata: ' . date('j. n. Y H:i', strtotime((string)$p['prijato'])) . (trim((string)$p['protistrana']) !== '' ? ", od: $p[protistrana]" : '') . "\n\n"
                . platby_po_zruseni_zakaznik($p, $zr) . "\n\n"
                . "Kartotéka ji s ničím nespárovala. Buď ji spárujte s novou objednávkou zákazníka, nebo peníze vraťte:\n"
                . rtrim(cfg()['url'], '/') . "/?r=nastaveni&sekce=platby\n";
            foreach (posta_upozorneni() as $adr) posli_email($adr, "Platba $kc na ZRUŠENÝ poukaz (VS $p[vs])", $txt, null, 'interni');
        } catch (Throwable $e) { error_log('platba na zrušený poukaz: ' . $e->getMessage()); }
        return;
    }
    if (count($kand) === 1) { $pk = $kand[0]; $typ = ((int)$pk['hodnota'] * 100 === (int)$p['castka_hal']) ? 'presny' : 'castka'; }
    elseif (!$kand && (int)$p['castka_hal'] % 100 === 0) {        // bez VS: jen celé koruny, stejná částka, poukaz objednaný nejvýš 45 dní před platbou
        $kand = q("SELECT * FROM poukazy WHERE stav='objednano' AND hodnota=? AND vytvoreno >= ?", [intdiv((int)$p['castka_hal'], 100), date('Y-m-d H:i:s', strtotime($p['prijato'] . ' -45 days'))])->fetchAll();
        if (count($kand) === 1) { $pk = $kand[0]; $typ = 'jen_castka'; }
    }
    q('UPDATE platby SET navrh_poukaz_id=?, navrh_typ=? WHERE id=?', [$pk['id'] ?? null, $typ, $id]);
    if ($typ === 'presny' && $p['overeny'] && platby_ucet()['auto'] === '1') platby_potvrd($id, (int)$pk['id'], 'automaticky');
}

/** Spáruje platbu s poukazem a poukaz označí jako zaplacený. Vrací chybu nebo null. */
function platby_potvrd(int $platbaId, int $poukazId, ?string $kdo = null): ?string
{
    $p = q1('SELECT * FROM platby WHERE id=?', [$platbaId]);
    $pk = q1('SELECT * FROM poukazy WHERE id=?', [$poukazId]);
    if (!$p || !$pk) return 'Platba nebo poukaz nenalezen.';
    if ($p['stav'] === 'sparovano') return 'Platba už je spárovaná.';
    $kdo = $kdo ?? kdo();
    $ted = nyni();
    q("UPDATE platby SET stav='sparovano', poukaz_id=?, sparoval=?, sparovano=? WHERE id=?", [$poukazId, $kdo, $ted, $platbaId]);
    $pozn = 'Zaplaceno převodem ' . date('j. n. Y', strtotime($p['prijato'])) . ' (' . number_format($p['castka_hal'] / 100, 2, ',', ' ') . ' Kč' . ($p['vs'] !== '' ? ', VS ' . $p['vs'] : '') . ", spároval $kdo).";
    if ($pk['stav'] === 'objednano') q("UPDATE poukazy SET stav='zaplaceno', platnost_do=COALESCE(platnost_do, ?), poznamka=TRIM(poznamka || ' ' || ?) WHERE id=?", [poukaz_platnost_od(), $pozn, $poukazId]);
    else q("UPDATE poukazy SET poznamka=TRIM(poznamka || ' ' || ?) WHERE id=?", [$pozn, $poukazId]);
    q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', [$kdo, 'platba_sparovana', "platba #$platbaId → poukaz $pk[kod]"]);   // bez session (běží i na pozadí)
    try { poukaz_razitko($poukazId); } catch (Throwable $e) { error_log('razítko za poukaz: ' . $e->getMessage()); }   // zaplacený poukaz = razítko kupujícímu
    // poukaz chtěný e-mailem: rovnou poslat zákazníkovi a aktivovat
    try { $o = poukaz_po_zaplaceni($poukazId); if ($o !== '') q('INSERT INTO log(kdo,akce,detail) VALUES(?,?,?)', [$kdo, 'poukaz_po_platbe', "$pk[kod]: $o"]); }
    catch (Throwable $e) { error_log('poukaz po platbě: ' . $e->getMessage()); }
    if (function_exists('doklad_po_platbe')) doklad_po_platbe($platbaId, $kdo);   // doklad o přijaté platbě (firma podle účtu) + e-mail zákazníkovi
    return null;
}

/**
 * Automatické načtení na pozadí (po odeslání odpovědi), nejvýš jednou za platby_interval() minut.
 * Spouští ho dotaz otevřené kartotéky (r=poplach) i dotazy tabletů v masérnách, takže běží, dokud je v salonu
 * zapnutý tablet nebo otevřená kartotéka. Atomický zámek: časové razítko v posta_nast „platby.tik“.
 */
function platby_priprav_tik(): void
{
    static $hotovo = false;
    if ($hotovo || PHP_SAPI === 'cli') return;
    $hotovo = true;
    nedor_tik();
    try {
        $min = platby_interval();
        if ($min === 0 || !platby_nastaveno()) return;
        $ted = time();
        q("INSERT OR IGNORE INTO posta_nast(klic,hodnota) VALUES('platby.tik','0')");
        if (q("UPDATE posta_nast SET hodnota=? WHERE klic='platby.tik' AND CAST(hodnota AS INTEGER) <= ?", [(string)$ted, $ted - $min * 60])->rowCount() < 1) return;
    } catch (Throwable $e) { return; }
    register_shutdown_function(function (): void {
        while (ob_get_level() > 0) @ob_end_flush();
        @flush();
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
        try { platby_nacti(); } catch (Throwable $e) { error_log('platby: ' . $e->getMessage()); }
        // jednou denně kontrolní průchod posledních 3 dnů – doplní avízo, které se při běžném načtení nepodařilo stáhnout
        try { if (posta_n('platby.kontrola_den') !== date('Y-m-d')) { posta_uloz('platby.kontrola_den', date('Y-m-d')); platby_nacti(3); } } catch (Throwable $e) { error_log('platby kontrola: ' . $e->getMessage()); }
    });
}

/** Kdy proběhne další automatické načtení (text), nebo '' když je vypnuté. */
function platby_dalsi(): string
{
    $min = platby_interval();
    if ($min === 0) return '';
    $t = (int)posta_n('platby.tik', '0') + $min * 60;
    return $t <= time() ? 'při nejbližší práci v kartotéce nebo dotazu tabletu' : 'nejdřív v ' . date('G:i', $t);
}

function platby_ke_sparovani(): int { try { return (int)qv("SELECT COUNT(*) FROM platby WHERE stav IN ('nova','nerozpoznano')"); } catch (Throwable $e) { return 0; } }

// ---------- MIME (stačí pro textová avíza bank) ----------

/** Převod textu do UTF-8. Banky často posílají windows-1250 / iso-8859-2; mbstring windows-1250 nezná, proto nejdřív iconv. */
function text_do_utf8(string $t, string $cs): string
{
    $cs = strtoupper(trim($cs));
    if ($cs === '' || $cs === 'UTF-8' || $cs === 'UTF8' || $cs === 'US-ASCII') return $t;
    $cs = ['WINDOWS-1250' => 'CP1250', 'WIN-1250' => 'CP1250', 'X-CP1250' => 'CP1250', 'WINDOWS-1252' => 'CP1252'][$cs] ?? $cs;
    if (function_exists('iconv')) { $k = @iconv($cs, 'UTF-8//IGNORE', $t); if (is_string($k) && $k !== '') return $k; }
    try { $k = mb_convert_encoding($t, 'UTF-8', $cs); if (is_string($k)) return $k; } catch (Throwable $e) {}
    return (string)mb_convert_encoding($t, 'UTF-8', 'UTF-8');     // neznámé kódování: aspoň zahodit neplatné bajty
}

/** Rozloží e-mail na hlavičky (malými písmeny) a čistý text (text/plain, jinak text/html bez značek). */
function mime_rozloz(string $raw): array
{
    [$hl, $telo] = array_pad(preg_split("~\r?\n\r?\n~", $raw, 2), 2, '');
    $hl = preg_replace("~\r?\n[ \t]+~", ' ', $hl);
    $h = [];
    foreach (preg_split("~\r?\n~", $hl) as $l) if (preg_match('~^([A-Za-z0-9-]+):\s*(.*)$~', $l, $m)) { $k = strtolower($m[1]); if (!isset($h[$k])) $h[$k] = $m[2]; }
    $typ = strtolower($h['content-type'] ?? 'text/plain');
    if (str_starts_with($typ, 'multipart/') && preg_match('~boundary="?([^";]+)"?~i', $h['content-type'], $b)) {
        $plain = ''; $html = '';
        foreach (explode('--' . $b[1], $telo) as $cast) {
            $cast = ltrim($cast, "\r\n");
            if ($cast === '' || str_starts_with($cast, '--')) continue;
            $sub = mime_rozloz($cast);
            $st = strtolower($sub['hlavicky']['content-type'] ?? 'text/plain');
            if (str_contains(strtolower($sub['hlavicky']['content-disposition'] ?? ''), 'attachment')) continue;
            if ($sub['text'] === '') continue;
            if (str_starts_with($st, 'text/html') || !empty($sub['html'])) $html .= $sub['text'] . "\n"; else $plain .= $sub['text'] . "\n";
        }
        return ['hlavicky' => $h, 'text' => trim($plain !== '' ? $plain : $html), 'html' => $plain === '' && $html !== ''];
    }
    $enc = strtolower(trim($h['content-transfer-encoding'] ?? ''));
    if ($enc === 'base64') $telo = (string)base64_decode(preg_replace('~\s+~', '', $telo));
    elseif ($enc === 'quoted-printable') $telo = quoted_printable_decode($telo);
    $cs = preg_match('~charset="?([A-Za-z0-9_-]+)~i', $h['content-type'] ?? '', $m) ? strtoupper($m[1]) : 'UTF-8';
    $telo = text_do_utf8($telo, $cs);
    $html = str_starts_with($typ, 'text/html');
    if ($html) {
        $telo = preg_replace('~<(script|style)\b.*?</\1>~is', '', $telo);
        $telo = preg_replace('~<(br|/p|/div|/tr|/h\d|/li)\b[^>]*>~i', "\n", $telo);
        $telo = preg_replace('~</t[dh]>~i', ' ', $telo);
        $telo = html_entity_decode(strip_tags($telo), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $telo = preg_replace("~[ \t]+~", ' ', $telo);
        $telo = preg_replace("~\n\s*\n+~", "\n", $telo);
    }
    if (!str_starts_with($typ, 'text/') && !str_starts_with($typ, 'multipart/')) $telo = '';
    return ['hlavicky' => $h, 'text' => trim($telo), 'html' => $html];
}

// ---------- Nastavení schránky plateb ----------

/** Akce nastavení schránky plateb (ze stránky Pošta i Platby). Vrací true, když akci zpracovala. */
function platby_akce_nastaveni(string $akce, bool $admin): bool
{
    if ($akce === 'platby_ulozit' && $admin) {
        foreach (['user', 'imap_host', 'imap_port', 'webmail', 'odesilatel'] as $p) {
            $v = trim((string)($_POST[$p] ?? ''));
            if ($p === 'imap_port') $v = $v === '' ? '' : (string)max(1, min(65535, (int)$v));
            if ($p === 'webmail' && $v !== '' && !preg_match('~^https://~', $v)) $v = '';
            if ($p === 'odesilatel') $v = implode(', ', array_filter(preg_split('~[\s,;]+~', strtolower($v)) ?: [], 'strlen'));
            posta_uloz("platby.$p", $v);
        }
        if (trim((string)($_POST['pass'] ?? '')) !== '') posta_uloz('platby.pass', trim((string)$_POST['pass']));
        if (!empty($_POST['smazat_heslo'])) posta_uloz('platby.pass', '');
        posta_uloz('platby.auto', !empty($_POST['auto']) ? '1' : '0');
        $int = (int)($_POST['interval'] ?? 60);
        posta_uloz('platby.interval', (string)(array_key_exists($int, PLATBY_INTERVALY) ? $int : 60));
        zapis_log('posta_nastaveni', 'platby');
        flash('💳 Platby: uloženo.');
        return true;
    }
    if ($akce === 'platby_nacist') {
        $r = platby_nacti();
        $r['ok'] ? flash('Schránka plateb v pořádku' . ($r['nove'] ? ", nových avíz: $r[nove]." : '.')) : flash($r['chyba'], 'err');
        return true;
    }
    return false;
}

/** Karta se stavem a nastavením schránky plateb (na stránce Pošta i Platby). */
function platby_karta(bool $admin, bool $naPlatbach, bool $otevrit = false): void
{
    $pc = platby_ucet(); $pst = json_decode(posta_n('platby.stav'), true) ?: []; ?>
    <section class="card posta-ucet" id="platby">
      <h2><?= $naPlatbach ? '⚙️ Nastavení plateb' : '💳 Platby – avíza z banky' ?> <span class="posta-stav posta-<?= !platby_nastaveno() ? 'nenastaveno' : (empty($pst) ? 'nevyzkouseno' : (!empty($pst['ok']) ? 'ok' : 'chyba')) ?>"><?= !platby_nastaveno() ? '⚪ Nenastaveno' : (empty($pst) ? '🟡 Zatím nenačteno' : (!empty($pst['ok']) ? '🟢 Schránka se čte' : '🔴 Schránku se nepodařilo přečíst')) ?></span></h2>
      <p class="muted small" style="margin-top:0">Samostatná adresa (např. platby@thaimost.cz), kterou zadáte v internetovém bankovnictví pro zasílání avíz o příchozích platbách. Kartotéka z avíz vezme částku a VS a navrhne, ke kterému objednanému poukazu platba patří. <?= $naPlatbach ? '' : 'Výsledek: <a href="/?r=nastaveni&amp;sekce=platby">Správa → Platby</a>.' ?></p>
      <?php if (platby_nastaveno()): ?>
        <p class="small">Schránka <b><?= h($pc['user']) ?></b><?= $pc['odesilatel'] ? ' · bere jen avíza od <b>' . h($pc['odesilatel']) . '</b>' : ' · <span class="warn">adresa banky není vyplněná</span>' ?> · načítání: <b><?= h(PLATBY_INTERVALY[platby_interval()]) ?></b> · automatické potvrzení: <b><?= $pc['auto'] === '1' ? 'zapnuto' : 'vypnuto' ?></b>
          <?php if ($pst): ?><br><span class="muted">Naposledy <?= h(datum_cz($pst['cas'] ?? null)) ?><?= empty($pst['ok']) ? '</span> <span class="warn">❗ ' . h($pst['chyba'] ?? '') : '' ?></span><?php endif ?>
          · ke spárování: <a href="/?r=nastaveni&amp;sekce=platby"><b><?= platby_ke_sparovani() ?></b></a></p>
        <div class="posta-akce"><form method="post" class="inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="platby_nacist"><button class="btn">Zkontrolovat schránku teď</button></form>
          <?php if ($pc['webmail']): ?><a class="btn" href="<?= h($pc['webmail']) ?>" target="_blank" rel="noopener">Otevřít poštu ↗</a><?php endif ?></div>
      <?php endif ?>
      <?php if ($admin): ?>
      <details class="rozbal"<?= platby_nastaveno() && !$otevrit ? '' : ' open' ?>><summary><h3>Nastavit schránku pro platby</h3></summary>
        <form method="post" class="platby-form" data-presety='<?= h(json_encode(POSTA_PRESETY, JSON_UNESCAPED_UNICODE)) ?>'>
          <?= csrf_pole() ?><input type="hidden" name="akce" value="platby_ulozit">
          <label>Poskytovatel (vyplní server)<select class="posta-preset"><option value="">— vlastní / ponechat —</option><?php foreach (POSTA_PRESETY as $k => $p): ?><option value="<?= h($k) ?>"><?= h($p[0]) ?></option><?php endforeach ?></select></label>
          <div class="grid3">
            <label>E-mailová adresa (přihlášení)<input type="email" name="user" value="<?= h($pc['user']) ?>" placeholder="platby@thaimost.cz" autocomplete="off" inputmode="email" autocapitalize="off"></label>
            <label>Heslo<input type="password" name="pass" value="" placeholder="<?= $pc['pass'] !== '' ? '•••••••• uloženo – prázdné = beze změny' : 'heslo ke schránce' ?>" autocomplete="new-password"></label>
            <label>Webová pošta <span class="muted small">(odkaz)</span><input type="url" name="webmail" value="<?= h($pc['webmail']) ?>" placeholder="https://email.seznam.cz"></label>
            <label>IMAP server<input name="imap_host" value="<?= h($pc['imap_host']) ?>" placeholder="imap.seznam.cz" autocapitalize="off"></label>
            <label>IMAP port <span class="muted small">(SSL)</span><input type="number" name="imap_port" value="<?= h((string)$pc['imap_port']) ?>"></label>
          </div>
          <label>Avíza chodí od <span class="muted small">(adresa, ze které banka avíza posílá – najdete ji v prvním avízu; víc adres čárkou, celá doména jako „@banka.cz“)</span><input name="odesilatel" value="<?= h($pc['odesilatel']) ?>" autocapitalize="off"></label>
          <label>Automatické načítání plateb<select name="interval"><?= moznosti(PLATBY_INTERVALY, (string)platby_interval()) ?></select>
            <span class="muted small">Běží, dokud je v salonu otevřená kartotéka nebo zapnutý tablet v masérně. Tlačítkem „Načíst avíza teď“ jde kdykoli hned.</span></label>
          <label class="chk"><input type="checkbox" name="auto" value="1" <?= $pc['auto'] === '1' ? 'checked' : '' ?>> Automaticky označit poukaz jako zaplacený, když avízo přišlo z adresy banky výše a sedí VS i částka (jinak se jen navrhne a potvrdí ručně)</label>
          <?php if ($pc['pass'] !== ''): ?><label class="chk"><input type="checkbox" name="smazat_heslo" value="1"> Smazat uložené heslo</label><?php endif ?>
          <button class="btn primary">Uložit</button>
        </form>
      </details>
      <?php endif ?>
    </section>
    <script>
    document.querySelectorAll('.platby-form').forEach(function (f) {
      var pr = JSON.parse(f.dataset.presety), sel = f.querySelector('.posta-preset');
      sel.addEventListener('change', function () { var p = pr[sel.value]; if (!p) return; f.imap_host.value = p[3]; f.imap_port.value = p[4]; if (!f.webmail.value) f.webmail.value = p[5]; });
    });
    </script>
<?php
}

// ---------- Stránka Správa → Platby (/?r=nastaveni&sekce=platby) ----------

function stranka_platby(array $u): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $akce = $_POST['akce'] ?? '';
        $id = (int)($_POST['id'] ?? 0);
        if (platby_akce_nastaveni($akce, je_admin($u))) {
        } elseif ($akce === 'nacist') {
            $r = platby_nacti();
            $r['ok'] ? flash($r['nove'] ? "Načteno nových avíz: $r[nove]." : 'Žádná nová avíza.') : flash($r['chyba'], 'err');
        } elseif ($akce === 'potvrdit') {
            $chyba = platby_potvrd($id, (int)($_POST['poukaz_id'] ?? 0));
            $chyba ? flash($chyba, 'err') : flash('Spárováno, poukaz je zaplacený.');
        } elseif ($akce === 'ignorovat') {
            q("UPDATE platby SET stav='ignorovano', sparoval=?, sparovano=? WHERE id=? AND stav IN ('nova','nerozpoznano')", [kdo(), nyni(), $id]);
            flash('Platba označena, že k poukazu nepatří.');
        } elseif ($akce === 'vratit') {
            $p = q1('SELECT * FROM platby WHERE id=?', [$id]);
            if ($p && $p['stav'] === 'sparovano' && $p['poukaz_id']) {
                q("UPDATE poukazy SET stav='objednano' WHERE id=? AND stav='zaplaceno'", [$p['poukaz_id']]);
                zapis_log('platba_vracena', "platba #$id");
            }
            q("UPDATE platby SET stav=CASE WHEN castka_hal IS NULL THEN 'nerozpoznano' ELSE 'nova' END, poukaz_id=NULL, sparoval='', sparovano=NULL WHERE id=?", [$id]);
            platby_navrh($id);
            flash('Spárování zrušeno.');
        }
        presmeruj('/?r=nastaveni&sekce=platby' . (isset($_GET['f']) ? '&f=' . urlencode($_GET['f']) : ''));
    }
    $st = json_decode(posta_n('platby.stav'), true) ?: [];

    $f = $_GET['f'] ?? 'k_vyrizeni';
    $kde = ['k_vyrizeni' => "p.stav IN ('nova','nerozpoznano')", 'sparovano' => "p.stav='sparovano'", 'vse' => '1=1'][$f] ?? "p.stav IN ('nova','nerozpoznano')";
    $rows = q("SELECT p.*, n.kod AS navrh_kod, n.hodnota AS navrh_hodnota, n.objednal_jmeno AS navrh_jmeno, n.stav AS navrh_stav, s.kod AS sp_kod
               FROM platby p LEFT JOIN poukazy n ON n.id=p.navrh_poukaz_id LEFT JOIN poukazy s ON s.id=p.poukaz_id
               WHERE $kde ORDER BY p.prijato DESC LIMIT 200")->fetchAll();
    $cekaji = q("SELECT id, kod, hodnota, vs, objednal_jmeno, vytvoreno FROM poukazy WHERE stav='objednano' ORDER BY vytvoreno DESC LIMIT 200")->fetchAll();
    $c = platby_ucet();
    $typy = ['presny' => ['✅', 'Sedí VS i částka'], 'castka' => ['⚠️', 'Sedí VS, částka ne'], 'jen_castka' => ['🔎', 'Bez VS – sedí jen částka']];
    hlavicka('Platby', 'platby'); ?>
    <p class="muted small"><a href="/?r=nastaveni">← Správa</a></p>
    <div class="cal-nav"><h1>💳 Platby</h1>
      <form method="post" class="inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="nacist"><button class="btn primary"<?= platby_nastaveno() ? '' : ' disabled' ?>>Načíst avíza teď</button></form></div>
    <?php if (!platby_nastaveno()): ?>
      <p class="flash warn">Schránka pro platby zatím není nastavená<?= je_admin($u) ? ' – vyplňte ji níže v Nastavení plateb' : ' – nastaví ji správce' ?> (adresa, na kterou banka posílá avíza o příchozích platbách).</p>
    <?php else: ?>
      <p class="muted small" style="margin-top:0">Schránka <b><?= h($c['user']) ?></b> · <?= platby_interval() ? 'načítá se sama ' . h(PLATBY_INTERVALY[platby_interval()]) . ' (další ' . h(platby_dalsi()) . ')' : 'automatické načítání je vypnuté – jen tlačítkem' ?><?= $st ? ' · naposledy ' . h(datum_cz($st['cas'] ?? null)) : '' ?>
        <?= !empty($st) && empty($st['ok']) ? '<br><span class="warn">❗ ' . h($st['chyba'] ?? '') . '</span>' : '' ?>
        <?= $c['odesilatel'] === '' ? '<br><span class="warn">Není vyplněná adresa banky – berou se všechny zprávy s částkou a nic se nepotvrzuje samo.</span>' : '' ?></p>
    <?php endif ?>
    <p class="muted small"><?php foreach (['k_vyrizeni' => 'k vyřízení', 'sparovano' => 'spárované', 'vse' => 'vše'] as $k => $t): ?><a href="/?r=nastaveni&amp;sekce=platby&amp;f=<?= $k ?>"<?= $f === $k ? ' class="on"' : '' ?>><?= $t ?></a> · <?php endforeach ?>
      Poukazů čeká na platbu: <a href="/?r=poukazy&amp;f=objednano"><?= count($cekaji) ?></a></p>

    <?php if (!platby_nastaveno() && je_admin($u)) platby_karta(true, true, true); // nenastaveno: nastavení hned nahoře ?>
    <?php if (!$rows): ?><p class="card muted"><?= $f === 'k_vyrizeni' ? 'Žádná platba nečeká na spárování.' : 'Zatím žádné platby.' ?></p><?php endif ?>
    <?php foreach ($rows as $p): ?>
    <section class="card platba platba-<?= h($p['stav']) ?>">
      <div class="platba-hl">
        <div class="platba-castka"><?= $p['castka_hal'] === null ? '—' : h(number_format($p['castka_hal'] / 100, ($p['castka_hal'] % 100) ? 2 : 0, ',', ' ')) . ' Kč' ?></div>
        <div class="grow">
          <b><?= $p['vs'] !== '' ? 'VS ' . h($p['vs']) : 'bez VS' ?></b><?= $p['protistrana'] !== '' ? ' · ' . h($p['protistrana']) : '' ?><?= $p['zprava'] !== '' ? '<br><span class="small">„' . h($p['zprava']) . '“</span>' : '' ?>
          <br><span class="muted small"><?= h(datum_cz($p['prijato'])) ?> · <?= h($p['predmet']) ?> · <?= $p['overeny'] ? '🏦 od banky' : '<span class="warn">odesílatel neověřen</span> (' . h($p['odesilatel']) . ')' ?></span>
        </div>
        <span class="tag"><?= h(PLATBY_STAVY[$p['stav']] ?? $p['stav']) ?></span>
      </div>

      <?php if ($p['stav'] === 'sparovano'): ?>
        <p>→ poukaz <a href="/?r=poukaz&amp;id=<?= (int)$p['poukaz_id'] ?>"><b><?= h($p['sp_kod']) ?></b></a> <span class="muted small">(<?= h($p['sparoval']) ?>, <?= h(datum_cz($p['sparovano'])) ?>)</span>
          <form method="post" class="inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="vratit"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn small" data-confirm="Zrušit spárování? Poukaz se vrátí do stavu Objednáno (čeká na platbu).">Zrušit spárování</button></form></p>
      <?php elseif (in_array($p['stav'], ['nova', 'nerozpoznano'], true)): ?>
        <?php if ($p['navrh_poukaz_id'] && $p['navrh_stav'] === 'objednano'): [$ik, $it] = $typy[$p['navrh_typ']] ?? ['🔎', 'Návrh']; ?>
          <form method="post" class="platba-navrh"><?= csrf_pole() ?><input type="hidden" name="akce" value="potvrdit"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="poukaz_id" value="<?= (int)$p['navrh_poukaz_id'] ?>">
            <span><?= $ik ?> <?= h($it) ?>: poukaz <a href="/?r=poukaz&amp;id=<?= (int)$p['navrh_poukaz_id'] ?>"><b><?= h($p['navrh_kod']) ?></b></a> · <?= kc($p['navrh_hodnota']) ?> · <?= h($p['navrh_jmeno']) ?></span>
            <button class="btn primary">Potvrdit – zaplaceno</button></form>
        <?php endif ?>
        <form method="post" class="platba-rucne"><?= csrf_pole() ?><input type="hidden" name="akce" value="potvrdit"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <select name="poukaz_id" required><option value="">— přiřadit k poukazu, který čeká na platbu —</option>
            <?php foreach ($cekaji as $k): ?><option value="<?= (int)$k['id'] ?>"><?= h($k['kod']) ?> · <?= kc($k['hodnota']) ?> · VS <?= h($k['vs'] ?: '—') ?> · <?= h($k['objednal_jmeno']) ?> · <?= h(date('j. n.', strtotime($k['vytvoreno']))) ?></option><?php endforeach ?>
          </select><button class="btn">Přiřadit</button></form>
        <form method="post" class="inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="ignorovat"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn small">Nepatří k poukazu</button></form>
      <?php elseif ($p['stav'] === 'ignorovano'): ?>
        <form method="post" class="inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="vratit"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn small">Vrátit ke spárování</button></form>
      <?php endif ?>
      <details><summary class="muted small">text avíza</summary><pre class="platba-text"><?= h($p['text']) ?></pre></details>
    </section>
    <?php endforeach ?>
    <?php if (platby_nastaveno() && je_admin($u)) platby_karta(true, true); // nastaveno: nastavení až pod platbami ?>
    <p class="muted small">Kartotéka čte ze schránky jen avíza o platbách (zprávy zůstanou nepřečtené). Poukaz se označí jako zaplacený až po potvrzení<?= $c['auto'] === '1' ? ' – nebo sám, když avízo přišlo od banky a sedí VS i částka' : '' ?>. VS poukazu je na jeho kartě.</p>
    <?php paticka();
}
