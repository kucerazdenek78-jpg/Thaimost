<?php
// Napojení AI asistenta Muse (Meta) na masáže: MCP server na /api/mcp (streamable HTTP, bez relací). Jen čtení.
// Jména, telefony a e-maily objednatelů jen když je admin zapne ve Správa → Muse (posta_nast „muse.osobni“, výchozí vypnuto).
// Nikdy: zdravotní údaje, poznámky, kódy poukazů (daly by se uplatnit) a jména zaměstnanců. Přístup klíčem v hlavičce
// Authorization: Bearer <klíč>; v databázi je jen jeho otisk (posta_nast „muse.otisk“). Zapíná a ruší se ve Správa → Muse (jen admin).

const MUSE_VERZE = ['2025-11-25', '2025-06-18', '2025-03-26'];

function muse_nastroje(): array
{
    $d = fn(string $t) => ['type' => 'string', 'description' => $t, 'pattern' => '^\d{4}-\d{2}-\d{2}$'];
    $c = ['type' => 'string', 'description' => 'HH:MM', 'pattern' => '^\d{2}:\d{2}$'];
    $n = fn(string $name, string $title, string $popis, array $p = [], array $req = []) => ['name' => $name, 'title' => $title, 'description' => $popis,
        'inputSchema' => ['type' => 'object', 'properties' => $p ?: new stdClass(), 'additionalProperties' => false] + ($req ? ['required' => $req] : []),
        'annotations' => ['title' => $title, 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]];
    return [
        $n('sluzby_a_ceny', 'Služby a ceny', 'Ceník salonu Thai Most: služby a jejich varianty (délka v minutách, cena v Kč). Vrací varianta_id pro volne_terminy.'),
        $n('volne_terminy', 'Volné termíny', 'Volné začátky pro zvolenou variantu služby. Nejdřív zjistěte varianta_id nástrojem sluzby_a_ceny. Termín se tím nerezervuje.',
            ['varianta_id' => ['type' => 'integer', 'description' => 'id varianty z nástroje sluzby_a_ceny'], 'datum_od' => $d('první den YYYY-MM-DD (výchozí dnes)'), 'pocet_dni' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 14, 'description' => 'počet dní, výchozí 3'], 'cas_od' => $c, 'cas_do' => $c], ['varianta_id']),
        $n('rozvrh', 'Rozvrh', 'Rezervace v daném období bez údajů o zákaznících: začátek, konec, služba, stav. Nejvýš 14 dní.', ['datum_od' => $d('výchozí dnes'), 'datum_do' => $d('výchozí stejný den')]),
        $n('prehled', 'Přehled období', 'Souhrn za období: počty rezervací podle stavu, cena proběhlých masáží, nejčastější služby a počet nevyřízených žádostí o termín z webu. Nejvýš 366 dní.', ['datum_od' => $d('výchozí dnes'), 'datum_do' => $d('výchozí stejný den')]),
        $n('co_resit', 'Co je potřeba řešit', 'Krátký souhrn, co v salonu čeká na vyřízení: žádosti o termín z webu, nezaplacené poukazy převodem, nespárované platby a nedoručené e-maily k poukazům.'),
        $n('objednavky_poukazu', 'Objednávky poukazů', 'Jednotlivé objednávky dárkových poukazů od nejnovější: číslo, datum, masáž nebo částka, stav, způsob platby a předání, kdy zaplaceno, platnost a zůstatek. Bez kódů poukazů. Poukazy placené v salonu recepce často neoznačí jako zaplacené, proto z nich nevyvozuj, že zákazník nezaplatil.',
            ['cislo' => ['type' => 'string', 'description' => 'přesné číslo objednávky (variabilní symbol)'], 'stav' => ['type' => 'string', 'enum' => array_keys(STAVY_POUKAZU), 'description' => 'objednano = čeká na platbu, vydano = aktivní'], 'platba' => ['type' => 'string', 'enum' => ['prevodem', 'v_salonu', 'darek']], 'datum_od' => $d('výchozí před 30 dny'), 'datum_do' => $d('výchozí dnes'), 'pocet' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'výchozí 50']]),
        $n('zadosti_o_termin', 'Žádosti o termín z webu', 'Žádosti o termín masáže poslané z webu: kdy přišly, jaká masáž, kdy by se to zákazníkovi hodilo a jestli už jsou vyřízené.',
            ['stav' => ['type' => 'string', 'enum' => ['nevyrizene', 'vyrizene', 'vse'], 'description' => 'výchozí nevyrizene'], 'pocet' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'výchozí 50']]),
        $n('platby', 'Platby převodem', 'Příchozí platby z banky za poukazy po dnech: počet, částka a kolik jich čeká na přiřazení k poukazu. Nejvýš 366 dní.', ['datum_od' => $d('výchozí první den měsíce'), 'datum_do' => $d('výchozí dnes')]),
        $n('poukazy_prehled', 'Přehled poukazů', 'Dárkové poukazy objednané v daném období: počty a částky podle stavu a způsobu platby. Bez kódů a jmen. Poukazy placené v salonu recepce v systému často neoznačí jako zaplacené.', ['datum_od' => $d('výchozí první den měsíce'), 'datum_do' => $d('výchozí dnes')]),
    ];
}

function muse_obdobi(array $a, string $od, string $do, int $max): array
{
    foreach (['datum_od' => &$od, 'datum_do' => &$do] as $k => &$v) if (isset($a[$k])) {
        $x = is_string($a[$k]) && preg_match('~^(\d{4})-(\d{2})-(\d{2})$~', $a[$k], $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $a[$k] : null;
        if ($x === null) throw new InvalidArgumentException("$k musí být platné datum YYYY-MM-DD.");
        $v = $x;
    }
    unset($v);
    if (isset($a['datum_od']) && !isset($a['datum_do']) && $do < $od) $do = $od;
    if ($do < $od) throw new InvalidArgumentException('datum_do je dřív než datum_od.');
    if ((strtotime($do) - strtotime($od)) / 86400 > $max - 0.5) throw new InvalidArgumentException("Období může mít nejvýš $max dní.");
    return [$od, $do, date('Y-m-d', strtotime("$do +1 day"))];
}

function muse_osobni(): bool { return posta_n('muse.osobni', '0') === '1'; }

/** Vede recepce rezervace v kartotéce? Bez jediné potvrzené rezervace v období se z ní volno ani obsazenost poznat nedá. */
function muse_kalendar_vede(string $od, string $pred): bool { return (bool)qv("SELECT 1 FROM rezervace WHERE zacatek>=? AND zacatek<? AND stav IN ('potvrzeno','probehlo') LIMIT 1", [$od, $pred]); }
const MUSE_BEZ_KALENDARE = 'POZOR: v kartotéce není na toto období žádná potvrzená rezervace. Salon je zatím vede jinde, takže z kartotéky nejde poznat, kdy je volno ani jak je obsazeno. Neříkej, že je volno. Termín potvrdí recepce na 778 429 329.';

/** Provede nástroj. Výstup nesmí obsahovat osobní údaje – sloupce se vybírají jmenovitě, nikdy SELECT * do odpovědi. */
function muse_proved(string $n, array $a): array
{
    $dnes = date('Y-m-d');
    if ($n === 'sluzby_a_ceny') {
        $o = [];
        foreach (q("SELECT v.id, v.popis, v.minuty, v.cena, s.nazev FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id WHERE v.aktivni=1 AND s.aktivni=1 ORDER BY s.poradi, v.poradi")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $o[$r['nazev']][] = ['varianta_id' => (int)$r['id'], 'popis' => $r['popis'], 'minut' => (int)$r['minuty'], 'cena_kc' => (int)$r['cena']];
        return ['otevreno' => nastaveni('oteviraci_od', '09:00') . '–' . nastaveni('oteviraci_do', '20:00'), 'sluzby' => array_map(fn($k, $v) => ['sluzba' => $k, 'varianty' => $v], array_keys($o), $o)];
    }
    if ($n === 'volne_terminy') {
        $v = q1('SELECT v.*, s.nazev FROM varianty v JOIN sluzby s ON s.id=v.sluzba_id WHERE v.id=? AND v.aktivni=1 AND s.aktivni=1', [(int)($a['varianta_id'] ?? 0)]);
        if (!$v) throw new InvalidArgumentException('Neznámé varianta_id. Zjistěte ho nástrojem sluzby_a_ceny.');
        [$od] = muse_obdobi(array_intersect_key($a, ['datum_od' => 1]), $dnes, $dnes, 1);
        foreach (['cas_od', 'cas_do'] as $k) if (isset($a[$k]) && !(is_string($a[$k]) && preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', $a[$k]))) throw new InvalidArgumentException("$k musí být HH:MM.");
        if ($od < $dnes) $od = $dnes;
        $dny = max(1, min(14, (int)($a['pocet_dni'] ?? 3)));
        if (!muse_kalendar_vede($od, date('Y-m-d', strtotime("$od +$dny days")))) return ['sluzba' => $v['nazev'] . ' – ' . $v['popis'], 'od' => $od, 'dni' => $dny, 'spolehlive' => false, 'volno' => null, 'pozn' => MUSE_BEZ_KALENDARE];
        $vol = volne_sloty($v, (int)$v['minuty'], q('SELECT * FROM maserky WHERE aktivni=1 ORDER BY poradi')->fetchAll(), $od, $dny, 30, $a['cas_od'] ?? '', $a['cas_do'] ?? '');
        $o = []; foreach ($vol as $d => $casy) $o[] = ['datum' => $d, 'zacatky' => array_map('strval', array_keys($casy))];
        return ['sluzba' => $v['nazev'] . ' – ' . $v['popis'], 'minut' => (int)$v['minuty'], 'cena_kc' => (int)$v['cena'], 'od' => $od, 'dni' => $dny, 'volno' => $o, 'pozn' => $o ? 'Termín není rezervovaný, zapisuje ho recepce.' : 'V zadaném období není volno.'];
    }
    if ($n === 'rozvrh') {
        [$od, $do, $pred] = muse_obdobi($a, $dnes, $dnes, 14);
        $r = q("SELECT r.zacatek, r.konec, r.stav, s.nazev, v.popis FROM rezervace r LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id
            WHERE r.zacatek>=? AND r.zacatek<? AND r.stav IN ('potvrzeno','probehlo','neprisel') ORDER BY r.zacatek LIMIT 500", [$od, $pred])->fetchAll(PDO::FETCH_ASSOC);
        return ['od' => $od, 'do' => $do, 'pocet' => count($r), 'rezervace' => array_map(fn($x) => ['zacatek' => substr($x['zacatek'], 0, 16), 'konec' => substr((string)$x['konec'], 0, 16), 'sluzba' => trim($x['nazev'] . ' – ' . $x['popis'], ' –'), 'stav' => STAVY[$x['stav']] ?? $x['stav']], $r)] + ($r ? [] : ['pozn' => MUSE_BEZ_KALENDARE]);
    }
    if ($n === 'prehled') {
        [$od, $do, $pred] = muse_obdobi($a, $dnes, $dnes, 366);
        $st = []; foreach (q("SELECT stav, COUNT(*) n, SUM(COALESCE(cena,0)) kc FROM rezervace WHERE zacatek>=? AND zacatek<? GROUP BY stav", [$od, $pred])->fetchAll(PDO::FETCH_ASSOC) as $x) $st[$x['stav']] = $x;
        return ['od' => $od, 'do' => $do, 'rezervace' => (object)array_map(fn($x) => (int)$x['n'], array_combine(array_map(fn($k) => STAVY[$k] ?? $k, array_keys($st)), $st)),
            'cena_probehlych_kc' => (int)($st['probehlo']['kc'] ?? 0),
            'nejcastejsi_sluzby' => q("SELECT s.nazev AS sluzba, COUNT(*) AS pocet FROM rezervace r JOIN varianty v ON v.id=r.varianta_id JOIN sluzby s ON s.id=v.sluzba_id WHERE r.zacatek>=? AND r.zacatek<? AND r.stav IN ('potvrzeno','probehlo') GROUP BY s.id ORDER BY pocet DESC LIMIT 5", [$od, $pred])->fetchAll(PDO::FETCH_ASSOC),
            'nevyrizene_zadosti_z_webu' => (int)qv("SELECT COUNT(*) FROM rezervace WHERE stav='zadost'")] + (muse_kalendar_vede($od, $pred) ? [] : ['pozn' => MUSE_BEZ_KALENDARE]);
    }
    if ($n === 'poukazy_prehled') {
        [$od, $do, $pred] = muse_obdobi($a, date('Y-m-01'), $dnes, 366);
        $o = [];
        foreach (q("SELECT stav, CASE WHEN platba='darek' THEN 'dárek' WHEN platba LIKE '%převod%' OR platba='prevod' THEN 'převodem' ELSE 'v salonu' END AS pl, COUNT(*) n, SUM(hodnota) kc FROM poukazy WHERE vytvoreno>=? AND vytvoreno<? AND zdroj<>'vzor' GROUP BY stav, pl ORDER BY n DESC", [$od, $pred])->fetchAll(PDO::FETCH_ASSOC) as $x)
            $o[] = ['stav' => STAVY_POUKAZU[$x['stav']] ?? $x['stav'], 'platba' => $x['pl'], 'pocet' => (int)$x['n'], 'castka_kc' => (int)$x['kc']];
        return ['od' => $od, 'do' => $do, 'pocet' => array_sum(array_column($o, 'pocet')), 'rozpis' => $o];
    }
    $osobni = muse_osobni(); $poc = max(1, min(200, (int)($a['pocet'] ?? 50))); $dni = fn(string $c) => (int)round((strtotime($dnes) - strtotime(substr($c, 0, 10))) / 86400);
    if ($n === 'co_resit') {
        $ned = array_values(array_filter(nedor_otevrene(), fn($x) => $x['poukazy_radky'] && poukaz_platba_prevodem($x['poukazy_radky'][0])));
        return ['zadosti_o_termin_nevyrizene' => (int)qv("SELECT COUNT(*) FROM rezervace WHERE stav='zadost'"), 'nejstarsi_zadost' => qv("SELECT MIN(vytvoreno) FROM rezervace WHERE stav='zadost'"),
            'poukazy_prevodem_cekaji_na_platbu' => (int)qv("SELECT COUNT(*) FROM poukazy WHERE stav='objednano' AND platba LIKE '%převod%'"),
            'platby_k_prirazeni' => platby_ke_sparovani(),
            'nedorucene_emaily_k_poukazum' => array_map(fn($x) => ['objednavka' => poukaz_cislo_obj($x['poukazy_radky'][0]), 'duvod' => $x['duvod'], 'zaplaceno' => $x['poukazy_radky'][0]['stav'] !== 'objednano'], $ned)];
    }
    if ($n === 'objednavky_poukazu') {
        [$od, $do, $pred] = muse_obdobi($a, date('Y-m-d', strtotime('-30 days')), $dnes, 366);
        $w = ["zdroj<>'vzor'"]; $p = [];
        if (isset($a['cislo'])) { $c = ltrim(trim((string)$a['cislo']), '0'); $w[] = "(vs=? OR (COALESCE(vs,'')='' AND CAST(id AS TEXT)=?))"; $p = [$c, $c]; } else { $w[] = 'vytvoreno>=? AND vytvoreno<?'; $p = [$od, $pred]; }
        if (isset($a['stav'])) { if (!isset(STAVY_POUKAZU[$a['stav']])) throw new InvalidArgumentException('Neznámý stav.'); $w[] = 'stav=?'; $p[] = $a['stav']; }
        $pl = "CASE WHEN platba='darek' THEN 'darek' WHEN platba LIKE '%převod%' OR platba='prevod' THEN 'prevodem' ELSE 'v_salonu' END";
        if (isset($a['platba'])) { if (!in_array($a['platba'], ['prevodem', 'v_salonu', 'darek'], true)) throw new InvalidArgumentException('Neznámý způsob platby.'); $w[] = "$pl=?"; $p[] = $a['platba']; }
        $kde = implode(' AND ', $w); $celkem = (int)qv("SELECT COUNT(*) FROM poukazy WHERE $kde", $p);
        $r = q("SELECT *, $pl AS zpusob FROM poukazy WHERE $kde ORDER BY vytvoreno DESC, id DESC LIMIT $poc", $p)->fetchAll(PDO::FETCH_ASSOC);
        return ['celkem' => $celkem, 'vypsano' => count($r), 'objednavky' => array_map(function ($x) use ($osobni, $dni) {
            $kdy = poukaz_zaplaceno_kdy($x);
            return ['cislo' => poukaz_cislo_obj($x), 'objednano' => substr($x['vytvoreno'], 0, 16), 'pred_dny' => $dni($x['vytvoreno']), 'co' => trim((string)$x['sluzba_text']) ?: 'na částku', 'castka_kc' => (int)$x['hodnota'], 'zustatek_kc' => (int)$x['zustatek'],
                'stav' => STAVY_POUKAZU[$x['stav']] ?? $x['stav'], 'platba' => ['darek' => 'dárek od salonu', 'prevodem' => 'převodem', 'v_salonu' => 'v salonu'][$x['zpusob']], 'predani' => poukaz_chce_email($x) ? 'e-mailem' : 'osobně',
                'zaplaceno' => $kdy ? substr($kdy, 0, 10) : null, 'plati_do' => $x['platnost_do'] ?: null, 'zdroj' => $x['zdroj'], 'email_nedorucen' => (bool)nedor_poukaz((int)$x['id'])]
                + ($osobni ? ['jmeno' => $x['objednal_jmeno'], 'telefon' => $x['objednal_tel'], 'email' => $x['objednal_email']] : []);
        }, $r)];
    }
    if ($n === 'zadosti_o_termin') {
        $s = $a['stav'] ?? 'nevyrizene'; $st = ['nevyrizene' => "r.stav='zadost'", 'vyrizene' => "r.stav='vyreseno'", 'vse' => "r.stav IN ('zadost','vyreseno')"][is_string($s) ? $s : ''] ?? throw new InvalidArgumentException('Neznámý stav.');
        $r = q("SELECT r.id, r.vytvoreno, r.stav, r.preferovano, s.nazev, v.popis, v.cena, z.jmeno, z.prijmeni, z.telefon, z.email FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id WHERE $st ORDER BY r.vytvoreno DESC LIMIT $poc")->fetchAll(PDO::FETCH_ASSOC);
        return ['celkem' => (int)qv("SELECT COUNT(*) FROM rezervace r WHERE $st"), 'vypsano' => count($r), 'zadosti' => array_map(fn($x) => ['cislo' => (int)$x['id'], 'prislo' => substr($x['vytvoreno'], 0, 16), 'pred_dny' => $dni($x['vytvoreno']), 'sluzba' => trim($x['nazev'] . ' – ' . $x['popis'], ' –'), 'cena_kc' => (int)$x['cena'],
            'hodi_se' => $x['preferovano'], 'vyrizeno' => $x['stav'] !== 'zadost'] + ($osobni ? ['jmeno' => trim($x['jmeno'] . ' ' . $x['prijmeni']), 'telefon' => $x['telefon'], 'email' => $x['email']] : []), $r)];
    }
    if ($n === 'platby') {
        [$od, $do, $pred] = muse_obdobi($a, date('Y-m-01'), $dnes, 366);
        $r = q("SELECT substr(prijato,1,10) AS den, COUNT(*) AS pocet, SUM(castka_hal)/100 AS castka_kc FROM platby WHERE prijato>=? AND prijato<? AND stav='sparovano' GROUP BY den ORDER BY den DESC", [$od, $pred])->fetchAll(PDO::FETCH_ASSOC);
        return ['od' => $od, 'do' => $do, 'pocet' => array_sum(array_column($r, 'pocet')), 'castka_kc' => array_sum(array_column($r, 'castka_kc')), 'ceka_na_prirazeni' => platby_ke_sparovani(), 'po_dnech' => $r, 'pozn' => 'Jen platby převodem, které přišly přes avízo z banky a jsou přiřazené k poukazu. Hotovost tu není.'];
    }
    throw new OutOfBoundsException('Neznámý nástroj.');
}

/** Jedna zpráva JSON-RPC → odpověď, nebo null u oznámení. */
function muse_zprava($z): ?array
{
    if (!is_array($z) || ($z['jsonrpc'] ?? '') !== '2.0' || !is_string($z['method'] ?? null)) return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Neplatný požadavek']];
    if (!array_key_exists('id', $z)) return null;
    $ok = fn($r) => ['jsonrpc' => '2.0', 'id' => $z['id'], 'result' => $r]; $err = fn(int $c, string $m) => ['jsonrpc' => '2.0', 'id' => $z['id'], 'error' => ['code' => $c, 'message' => $m]];
    $p = is_array($z['params'] ?? null) ? $z['params'] : [];
    switch ($z['method']) {
        case 'initialize':
            $v = in_array($p['protocolVersion'] ?? '', MUSE_VERZE, true) ? $p['protocolVersion'] : '2025-06-18';
            return $ok(['protocolVersion' => $v, 'capabilities' => ['tools' => new stdClass()], 'serverInfo' => ['name' => 'thai-most-masaze', 'title' => 'Thai Most – masáže', 'version' => '1.1.0'],
                'instructions' => 'Salon Thai Most (thajské masáže, Most). Jen čtení: došlé objednávky poukazů, žádosti o termín, platby převodem, ceník, volné termíny, rozvrh a souhrny. ' . (muse_osobni() ? 'Jména a kontakty zákazníků používej jen k vyřízení jejich objednávky, nikam je neposílej a neukládej.' : 'Jména a kontakty zákazníků tu nejsou, dohledá je recepce podle čísla objednávky.') . ' Rezervace zapisuje recepce, tel. 778 429 329. Odpovídej česky a nic si nedomýšlej.']);
        case 'ping': return $ok(new stdClass());
        case 'tools/list': return $ok(['tools' => muse_nastroje()]);
        case 'tools/call':
            $n = (string)($p['name'] ?? ''); if (!in_array($n, array_column(muse_nastroje(), 'name'), true)) return $err(-32602, 'Neznámý nástroj.');
            try { $r = muse_proved($n, is_array($p['arguments'] ?? null) ? $p['arguments'] : []); return $ok(['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]], 'structuredContent' => $r, 'isError' => false]); }
            catch (InvalidArgumentException $e) { return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]); }
            catch (Throwable $e) { error_log('muse: ' . $e->getMessage()); return $ok(['content' => [['type' => 'text', 'text' => 'Údaje se nepodařilo načíst.']], 'isError' => true]); }
    }
    return $err(-32601, 'Neznámá metoda');
}

/** /api/mcp */
function muse_api(): void
{
    header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $k = preg_match('~^Bearer\s+(\S+)$~i', trim($h), $m) ? $m[1] : trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    $ot = posta_n('muse.otisk');
    if ($ot === '' || $k === '' || !hash_equals($ot, hash('sha256', $k))) {
        if (!limit_ip('muse_klic', 60)) api_odpoved(['error' => 'Příliš mnoho pokusů.'], 429);
        header('WWW-Authenticate: Bearer realm="thai-most"'); api_odpoved(['error' => 'Chybí platný klíč.'], 401);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); api_odpoved(['error' => 'Jen POST.'], 405); }
    if (!limit_ip('muse', 600)) api_odpoved(['error' => 'Příliš mnoho dotazů, zkuste to za hodinu.'], 429);
    $raw = (string)file_get_contents('php://input', false, null, 0, 200000); $z = json_decode($raw, true);
    if (!is_array($z)) api_odpoved(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Neplatný JSON']], 400);
    require_once __DIR__ . '/layout.php'; require_once __DIR__ . '/stranky.php'; require_once __DIR__ . '/stranky_poukazy.php';   // volne_sloty() a dostupnost (na /api/ se jinak nenačítají)
    posta_uloz('muse.naposledy', nyni());
    if (array_is_list($z) && $z) $o = array_values(array_filter(array_map('muse_zprava', array_slice($z, 0, 20)))); else $o = muse_zprava($z);
    if (!$o) { http_response_code(202); exit; }
    api_odpoved($o);
}

/** Správa → Muse (jen admin): zapnutí, nový klíč, vypnutí a text pro vložení do Muse. */
function stranka_muse(array $u): void
{
    if (!je_admin($u)) { http_response_code(403); exit('Jen pro správce.'); }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $a = (string)($_POST['akce'] ?? '');
        if ($a === 'muse_klic') { $k = 'tm_' . bin2hex(random_bytes(24)); posta_uloz('muse.otisk', hash('sha256', $k)); posta_uloz('muse.vytvoreno', nyni()); $_SESSION['muse_klic'] = $k; zapis_log('muse', 'nový klíč'); }
        if ($a === 'muse_osobni') { $z = ($_POST['zap'] ?? '') === '1' ? '1' : '0'; posta_uloz('muse.osobni', $z); zapis_log('muse', 'jména a kontakty ' . ($z === '1' ? 'zapnuto' : 'vypnuto')); flash($z === '1' ? 'Muse teď vidí i jména, telefony a e-maily objednatelů.' : 'Muse už jména a kontakty nevidí.'); }
        if ($a === 'muse_vypnout') { posta_uloz('muse.otisk', null); zapis_log('muse', 'vypnuto'); flash('Napojení je vypnuté, starý klíč už neplatí.'); }
        presmeruj('/?r=nastaveni&sekce=muse');
    }
    $klic = $_SESSION['muse_klic'] ?? ''; unset($_SESSION['muse_klic']); $zap = posta_n('muse.otisk') !== ''; $nap = posta_n('muse.naposledy');
    $url = rtrim(cfg()['url'] ?? '', '/') . '/api/mcp';
    $txt = "Vytvoř mi vlastní konektor „Thai Most masáže“ na existující MCP server $url (streamable HTTP). Přihlašuje se hlavičkou Authorization: Bearer <klíč>. O klíč si řekni v zabezpečeném poli pro přihlašovací údaje, nechci ho psát do chatu. Pak vypiš dostupné nástroje a vyzkoušej ceník.";
    hlavicka('Muse', 'muse'); ?>
    <h1>🤖 Muse (AI od Mety)</h1>
    <section class="card" style="max-width:760px">
      <p><b><?= $zap ? '✅ Napojení je zapnuté' : '⚪ Napojení je vypnuté' ?></b><?= $zap ? ' · klíč z ' . h(date('j. n. Y H:i', strtotime(posta_n('muse.vytvoreno')))) . ' · ' . ($nap ? 'Muse se naposledy ptala ' . h(date('j. n. Y H:i', strtotime($nap))) : 'zatím se nikdo neptal') : '' ?></p>
      <p>Muse uvidí došlé objednávky poukazů, žádosti o termín, platby převodem, ceník, rozvrh a souhrny. Nic nemůže změnit. Kódy poukazů, poznámky ani zdravotní údaje neuvidí nikdy.</p>
      <?php if ($klic !== ''): ?><div class="flash ok"><b>Klíč (ukáže se jen teď):</b><br><input readonly id="mk" value="<?= h($klic) ?>" onclick="this.select()" style="font-family:monospace;width:100%"><button type="button" class="btn" data-kopie="mk">Zkopírovat klíč</button><br><span class="small">Vložte ho jen do pole pro přihlašovací údaje v Muse, nikam jinam.</span></div><?php endif ?>
      <form method="post" style="display:inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="muse_klic"><button class="btn primary"<?= $zap ? ' data-confirm="Vytvořit nový klíč? Starý přestane platit a v Muse ho bude potřeba vyměnit."' : '' ?>><?= $zap ? 'Vytvořit nový klíč' : 'Zapnout a vytvořit klíč' ?></button></form>
      <?php if ($zap): ?><form method="post" style="display:inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="muse_vypnout"><button class="btn danger" data-confirm="Vypnout napojení na Muse?">Vypnout</button></form><?php endif ?>
    </section>
    <?php $os = muse_osobni(); ?>
    <section class="card" style="max-width:760px"><h2>Jména a kontakty zákazníků: <?= $os ? '✅ zapnuto' : 'vypnuto' ?></h2>
      <p><?= $os ? 'Muse vidí u objednávek a žádostí jméno, telefon a e-mail.' : 'Muse vidí objednávky jen podle čísla. Zákazníka si pak dohledáte tady v kartotéce.' ?></p>
      <p class="muted small">Po zapnutí se osobní údaje zákazníků předávají firmě Meta. Mělo by to být uvedené v ochraně osobních údajů na webu.</p>
      <form method="post"><?= csrf_pole() ?><input type="hidden" name="akce" value="muse_osobni"><input type="hidden" name="zap" value="<?= $os ? '0' : '1' ?>"><button class="btn"<?= $os ? '' : ' data-confirm="Zpřístupnit Muse jména, telefony a e-maily zákazníků?"' ?>><?= $os ? 'Vypnout' : 'Zapnout' ?></button></form>
    </section>
    <section class="card" style="max-width:760px"><h2>Jak to připojit</h2>
      <ol><li>Tady vytvořte klíč a zkopírujte ho.</li><li>V Muse otevřete nový chat a vložte text níže.</li><li>Až si Muse řekne o přihlašovací údaje, vložte klíč.</li><li>Zkuste se zeptat: „Jaké objednávky poukazů dnes přišly a co čeká na vyřízení?“</li></ol>
      <p class="flash warn">Volné termíny a rozvrh fungují, až bude recepce zapisovat rezervace do kartotéky. Do té doby Muse odpoví, že volno nejde potvrdit, a pošle zákazníka na telefon.</p>
      <textarea id="mt" readonly rows="6" onclick="this.select()"><?= h($txt) ?></textarea><button type="button" class="btn" data-kopie="mt">Zkopírovat text</button>
    </section>
    <script>document.querySelectorAll('[data-kopie]').forEach(b => b.onclick = async () => { const e = document.getElementById(b.dataset.kopie); e.select(); try { await navigator.clipboard.writeText(e.value); } catch (x) { document.execCommand('copy'); } b.textContent = '✓ Zkopírováno'; });</script>
    <?php paticka();
}
