<?php
// Správa → Rozesílky: hromadné e-maily zákazníkům (volná místa, pozvánka, přání, poděkování …).
// - příjemci z kartotéky: zákazníci s e-mailem a objednatelé poukazů; výběr skupiny + odškrtnutí jednotlivců,
// - připravené e-maily (šablony), které jde upravit a doplnit vlastní,
// - každý e-mail má na konci odkaz na odhlášení (/api/odhlasit); odhlášeným se už nic neposílá,
// - odesílá se postupně na pozadí (pár e-mailů za minutu, strop za hodinu), aby poštovní server rozesílku neodmítl.
// Adresa: /?r=nastaveni&sekce=rozesilky (admin a hlavní pracovník). Tabulky se zakládají samy při prvním otevření.

const ROZ_DAVKA = 5;            // kolik e-mailů se pošle při jednom průchodu (nejvýš jednou za minutu)
const ROZ_ZA_HODINU = 120;      // výchozí strop za hodinu (jde změnit na stránce)

/** Připravený e-mail pro ty, kdo poptávali určitý den; {den} se při založení rozesílky nahradí („zítra (pondělí 28. 12.)“). */
const ROZ_SABLONA_DEN = ['Volné místo na den, který jste chtěli', 'Thai Most – máme volné místo {den}',
    "Dobrý den,\n\npsali jste nám, že byste k nám chtěli na masáž. Máme pro Vás dobrou zprávu – {den} máme volné místo.\n\nJestli o něj máte zájem, zavolejte nám prosím co nejdřív na +420 778 429 329. Termín platí až po domluvě, volná místa rychle mizí.\n\nPokud už termín máte domluvený, berte prosím tento e-mail jako bezpředmětný.\n\nTěšíme se na Vás.\nVaše Thai Most", 'volna-mista', 'Zavolat 778 429 329', 'https://www.thaimost.cz/'];

function roz_tabulky(): void
{
    static $hotovo = false;
    if ($hotovo) return;
    $hotovo = true;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS rozesilky (
        id INTEGER PRIMARY KEY, predmet TEXT NOT NULL DEFAULT '', text TEXT NOT NULL DEFAULT '', skupina TEXT NOT NULL DEFAULT '',
        stav TEXT NOT NULL DEFAULT 'koncept', vytvoril TEXT NOT NULL DEFAULT '', vytvoreno TEXT NOT NULL DEFAULT (datetime('now','localtime')), spusteno TEXT, dokonceno TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rozesilky_prijemci (
        id INTEGER PRIMARY KEY, rozesilka_id INTEGER NOT NULL, email TEXT NOT NULL, jmeno TEXT NOT NULL DEFAULT '', puvod TEXT NOT NULL DEFAULT '',
        vybran INTEGER NOT NULL DEFAULT 1, stav TEXT NOT NULL DEFAULT 'ceka', chyba TEXT NOT NULL DEFAULT '', odeslano TEXT, UNIQUE(rozesilka_id, email))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rozesilky_odhlaseni (email TEXT PRIMARY KEY, kdy TEXT NOT NULL DEFAULT (datetime('now','localtime')), jak TEXT NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rozesilky_sablony (id INTEGER PRIMARY KEY, nazev TEXT NOT NULL, predmet TEXT NOT NULL, text TEXT NOT NULL, poradi INTEGER NOT NULL DEFAULT 0)");
    foreach (['rozesilky', 'rozesilky_sablony'] as $tab) {   // obrázek v záhlaví a tlačítko (HTML podoba e-mailu)
        $sl = array_column($pdo->query("PRAGMA table_info($tab)")->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['obrazek', 'tl_text', 'tl_url'] as $c) if (!in_array($c, $sl, true)) $pdo->exec("ALTER TABLE $tab ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
        // sleva v e-mailu: kolik procent (0 = bez slevy) a kolik dní od odeslání platí
        if (!in_array('sleva_proc', $sl, true)) $pdo->exec("ALTER TABLE $tab ADD COLUMN sleva_proc INTEGER NOT NULL DEFAULT 0");
        if (!in_array('sleva_dni', $sl, true)) $pdo->exec("ALTER TABLE $tab ADD COLUMN sleva_dni INTEGER NOT NULL DEFAULT 30");
    }
    // připravený e-mail k poptávkám na den – jednou doplnit k už založeným (když ho někdo smaže, nevrací se)
    if (!qv("SELECT 1 FROM nastaveni WHERE klic='roz_sablona_den'")) {
        $pdo->exec("INSERT OR IGNORE INTO nastaveni(klic,hodnota) VALUES('roz_sablona_den','1')");
        if ((int)$pdo->query('SELECT COUNT(*) FROM rozesilky_sablony')->fetchColumn()) { [$n, $p, $t, $o, $tt, $tu] = ROZ_SABLONA_DEN;
            $pdo->prepare('INSERT INTO rozesilky_sablony(nazev,predmet,text,poradi,obrazek,tl_text,tl_url) VALUES(?,?,?,0,?,?,?)')->execute([$n, $p, $t, $o, $tt, $tu]); }
    }
    // oprava vánočního přání: salon masíruje i o svátcích (jednorázově přepíše starou větu, i v rozpracovaných konceptech)
    foreach (['rozesilky_sablony', "rozesilky WHERE stav='koncept'"] as $kde) { [$tab, $pod] = array_pad(explode(' WHERE ', $kde), 2, '1');
        $pdo->prepare("UPDATE $tab SET text=REPLACE(text, ?, ?) WHERE $pod AND text LIKE ?")->execute(['Těšíme se na Vás zase po svátcích.', 'Těšíme se na Vás – masírujeme i o svátcích.', '%Těšíme se na Vás zase po svátcích.%']); }
    if (!(int)$pdo->query('SELECT COUNT(*) FROM rozesilky_sablony')->fetchColumn()) {
        $ins = $pdo->prepare('INSERT INTO rozesilky_sablony(nazev,predmet,text,poradi,obrazek,tl_text,tl_url,sleva_proc,sleva_dni) VALUES(?,?,?,?,?,?,?,?,?)');
        foreach (roz_vychozi_sablony() as $i => $x) { [$n, $p, $t, $o, $tt, $tu] = $x; $ins->execute([$n, $p, $t, $i + 1, $o, $tt, $tu, $x[6] ?? 0, $x[7] ?? 30]); }
    }
}

function roz_vychozi_sablony(): array
{
    return [
        ['Dlouho jsme Vás neviděli – sleva', 'Thai Most – dlouho jsme Vás neviděli, máme pro Vás slevu',
            "Dobrý den,\n\nuž je to delší doba, co jste u nás byli naposledy, a rádi bychom Vás zase viděli. Jako pozvánku pro Vás máme slevu na jednu masáž podle Vašeho výběru – kód najdete níže.\n\nTermín si domluvíte na telefonu +420 778 429 329 nebo přes web www.thaimost.cz. Slevový kód nám řekněte při objednání nebo na recepci.\n\nTěšíme se na Vás.\nVaše Thai Most", 'odpocinek', 'Objednat masáž', 'https://www.thaimost.cz/', 10, 30],
        ROZ_SABLONA_DEN,
        ['Volná místa na masáže', 'Thai Most – tento týden máme volné termíny',
            "Dobrý den,\n\ntento týden se nám uvolnilo několik termínů na masáže. Pokud jste se k nám chystali, je teď dobrá chvíle.\n\nTermín si domluvíte na telefonu +420 778 429 329 nebo přes web www.thaimost.cz.\n\nTěšíme se na Vás.\nVaše Thai Most", 'volna-mista', 'Objednat masáž', 'https://www.thaimost.cz/'],
        ['Dopřejte si odpočinek', 'Nechcete si odpočinout? Objednejte si masáž',
            "Dobrý den,\n\nuž je to nějaký čas, co jste u nás byli. Bolí záda, šíje, nebo si jen potřebujete na hodinu odpočinout?\n\nPřijďte na tradiční thajskou masáž, olejovou masáž nebo masáž zad a šíje. Termín si domluvíte na telefonu +420 778 429 329 nebo přes web www.thaimost.cz.\n\nTěšíme se na Vás.\nVaše Thai Most", 'odpocinek', 'Objednat masáž', 'https://www.thaimost.cz/'],
        ['Dárkové poukazy', 'Tip na dárek: poukaz na thajskou masáž',
            "Dobrý den,\n\nhledáte dárek, který opravdu potěší? Dárkový poukaz na masáž objednáte během chvilky na www.thaimost.cz – přijde Vám e-mailem k vytištění, nebo si ho vyzvednete u nás v salonu.\n\nPoukaz může být na konkrétní masáž, nebo na částku podle Vašeho výběru.\n\nS pozdravem\nVaše Thai Most", 'poukaz', 'Objednat poukaz', 'https://www.thaimost.cz/darkove-poukazy/'],
        ['Vánoční přání', 'Krásné Vánoce přeje Thai Most',
            "Dobrý den,\n\nděkujeme, že jste s námi byli i letos. Přejeme Vám klidné a pohodové Vánoce v kruhu blízkých a hodně zdraví.\n\nTěšíme se na Vás – masírujeme i o svátcích.\nVaše Thai Most", 'vanoce', '', ''],
        ['Přání do nového roku', 'Šťastný nový rok přeje Thai Most',
            "Dobrý den,\n\ndo nového roku Vám přejeme hlavně zdraví, pohodu a čas na sebe. Budeme rádi, když ho kousek strávíte u nás.\n\nDěkujeme za Vaši přízeň.\nVaše Thai Most", 'novy-rok', '', ''],
        ['Poděkování', 'Děkujeme, že k nám chodíte',
            "Dobrý den,\n\nchceme Vám poděkovat za Vaši návštěvu a důvěru. Vážíme si každého, kdo se k nám vrací.\n\nKdybyste měli chuť napsat nám pár slov, co se Vám líbilo nebo co můžeme zlepšit, stačí odpovědět na tento e-mail.\n\nS díky\nVaše Thai Most", 'podekovani', '', ''],
    ];
}

/** Skupiny příjemců: klíč => [název, popis]. */
function roz_skupiny(): array
{
    return [
        'vsichni' => ['Všichni s e-mailem', 'zákazníci z kartotéky i objednatelé poukazů'],
        'zakaznici' => ['Zákazníci z kartotéky', 'všichni uložení zákazníci, kteří mají e-mail'],
        'masaze' => ['Byli na masáži', 'aspoň jedna proběhlá masáž'],
        'masaze6' => ['Byli na masáži za poslední půlrok', 'proběhlá masáž v posledních 6 měsících'],
        'spici' => ['Dlouho nebyli', 'byli na masáži, ale naposledy před více než 3 měsíci'],
        'stali' => ['Stálí zákazníci', 'tři a více proběhlých masáží'],
        'poukazy' => ['Objednali dárkový poukaz', 'objednatelé poukazů (mimo zrušené)'],
        'poptavky' => ['Poslali poptávku z webu', 'žádost o termín z webu'],
        'bez' => ['Ještě u nás nebyli', 'zákazníci s e-mailem bez proběhlé masáže'],
    ];
}

// ---------- Kdo poptával termín na určitý den (žádosti z webu, den je v textu „po 28. 12. 2026, dopoledne“) ----------
const ROZ_DEN_ZPET = ['zpet3' => 3, 'zpet7' => 7];   // „chtěli přijít v posledních … dnech a je to nevyřízené“

/** Den z textu poptávky (Y-m-d), '' když zákazník den nevybral. */
function roz_den_z(string $pref): string
{
    return preg_match('~(\d{1,2})\.\s*(\d{1,2})\.\s*(20\d{2})~', $pref, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : '';
}

/** Poptávky po skupinách: 'den:2026-12-28', 'den:kdykoli', 'den:zpet3', 'den:zpet7' => [zákazník => řádek]. Bez blokovaných a bez těch, kdo už na ten den (nebo na později) rezervaci mají. */
function roz_poptavky(): array
{
    static $o = null;
    if ($o !== null) return $o;
    $o = []; $dnes = date('Y-m-d');
    $ma = [];
    foreach (q("SELECT zakaznik_id, substr(zacatek,1,10) AS d FROM rezervace WHERE stav='potvrzeno' AND zacatek>=?", [$dnes])->fetchAll() as $x) $ma[(int)$x['zakaznik_id']][] = $x['d'];
    foreach (q("SELECT r.id, r.zakaznik_id, r.stav, r.preferovano, r.vytvoreno, z.jmeno, z.prijmeni, z.email, z.telefon, s.nazev AS sluzba, v.popis AS var_popis
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id LEFT JOIN sluzby s ON s.id=v.sluzba_id
        WHERE r.stav IN ('zadost','vyreseno') AND z.blokovany=0 ORDER BY r.stav='vyreseno', r.vytvoreno DESC")->fetchAll() as $r) {
        $zid = (int)$r['zakaznik_id']; $d = roz_den_z((string)$r['preferovano']); $nove = $r['stav'] === 'zadost';
        if ($d === '') $ks = $nove && substr((string)$r['vytvoreno'], 0, 10) >= date('Y-m-d', strtotime('-30 days')) ? ['kdykoli'] : [];
        elseif ($d >= $dnes) $ks = [$d];
        else $ks = $nove ? array_keys(array_filter(ROZ_DEN_ZPET, fn($n) => $d >= date('Y-m-d', strtotime("-$n days")))) : [];
        foreach ($ks as $k) {
            if (isset($o["den:$k"][$zid])) continue;
            if (ctype_digit($k[0]) ? in_array($k, $ma[$zid] ?? [], true) : !empty($ma[$zid])) continue;
            $o["den:$k"][$zid] = $r;
        }
    }
    uksort($o, fn($a, $b) => (ctype_digit($a[4]) ? $a : "x$a") <=> (ctype_digit($b[4]) ? $b : "x$b"));
    return $o;
}

/** „dnes (neděle 27. 12.)“, „zítra (pondělí 28. 12.)“, „v úterý 29. 12.“ */
function roz_den_nazev(string $d, bool $veta = false): string
{
    $w = (int)date('w', strtotime($d)); $c = date('j. n.', strtotime($d)) . (substr($d, 0, 4) !== date('Y') ? ' ' . substr($d, 0, 4) : '');
    $n = ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'][$w];
    if ($d === date('Y-m-d')) return "dnes ($n $c)";
    if ($d === date('Y-m-d', strtotime('+1 day'))) return "zítra ($n $c)";
    return $veta ? ['v neděli', 'v pondělí', 'v úterý', 've středu', 've čtvrtek', 'v pátek', 'v sobotu'][$w] . " $c" : "$n $c";
}

function roz_den_skupina(string $k): string
{
    $k = substr($k, 4);
    return $k === 'kdykoli' ? 'poptávka „kdykoli“' : (isset(ROZ_DEN_ZPET[$k]) ? 'chtěli v posledních ' . ROZ_DEN_ZPET[$k] . ' dnech' : 'poptávka na ' . date('j. n.', strtotime($k)));
}

/** Klíče dnů z výběru; do kterých dnů se poptávalo, do textu e-mailu místo {den}. */
function roz_den_text(array $skupiny): string
{
    $d = array_values(array_filter($skupiny, fn($k) => str_starts_with($k, 'den:')));
    return count($d) === 1 && ctype_digit($d[0][4]) ? roz_den_nazev(substr($d[0], 4), true) : 'v nejbližších dnech';
}

/** Poptávající bez e-mailu – jen k zavolání. */
function roz_bez_emailu(array $skupiny): array
{
    $o = [];
    foreach ($skupiny as $k) foreach (roz_poptavky()[$k] ?? [] as $zid => $r) if (!filter_var(trim((string)$r['email']), FILTER_VALIDATE_EMAIL)) $o[$zid] ??= $r;
    return $o;
}

/** Název výběru příjemců: jedna skupina nebo víc skupin najednou (klíče oddělené čárkou). */
function roz_skupina_nazev(string $sk): string
{
    $n = [];
    foreach (explode(',', $sk) as $k) $n[] = str_starts_with($k, 'den:') ? roz_den_skupina($k) : (roz_skupiny()[$k][0] ?? $k);
    return implode(' + ', $n);
}

/** Příjemci víc skupin dohromady – každá adresa jen jednou. */
function roz_prijemci_vice(array $skupiny): array
{
    $o = [];
    foreach ($skupiny as $sk) foreach (roz_prijemci($sk) as $k => $p) {
        if (!isset($o[$k])) $o[$k] = $p;
        elseif ($p['vybran'] ?? 1) $o[$k]['vybran'] = 1;
    }
    return $o;
}

/** Příjemci skupiny: [email(lower) => [email, jmeno, puvod]]; bez odhlášených, blokovaných a neplatných adres. */
function roz_prijemci(string $sk): array
{
    roz_tabulky();
    $o = [];
    $pridej = function (string $email, string $jmeno, string $puvod) use (&$o) {
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return;
        $k = mb_strtolower($email);
        if (!isset($o[$k])) $o[$k] = ['email' => $email, 'jmeno' => trim($jmeno), 'puvod' => $puvod];
    };
    if (str_starts_with($sk, 'den:'))   // poptávka na den: už vyřízené jsou v seznamu, ale nezaškrtnuté (nejspíš termín mají)
        foreach (roz_poptavky()[$sk] ?? [] as $z) {
            $pridej((string)$z['email'], trim($z['jmeno'] . ' ' . $z['prijmeni']), 'chce ' . $z['preferovano'] . ' · ' . trim($z['sluzba'] . ' ' . $z['var_popis']) . ($z['stav'] === 'vyreseno' ? ' · UŽ VYŘÍZENO' : ''));
            $k = mb_strtolower(trim((string)$z['email'])); if (isset($o[$k]) && $z['stav'] === 'vyreseno' && str_ends_with($o[$k]['puvod'], 'UŽ VYŘÍZENO')) $o[$k]['vybran'] = 0;
        }
    $navstev = "(SELECT COUNT(*) FROM rezervace r WHERE r.zakaznik_id=z.id AND r.stav='probehlo')";
    $posl = "(SELECT MAX(zacatek) FROM rezervace r WHERE r.zakaznik_id=z.id AND r.stav='probehlo')";
    $kde = ['vsichni' => '1', 'zakaznici' => '1', 'masaze' => "$navstev > 0", 'masaze6' => "$posl >= date('now','localtime','-6 months')",
            'spici' => "$navstev > 0 AND $posl < date('now','localtime','-3 months')", 'stali' => "$navstev >= 3", 'bez' => "$navstev = 0",
            'poptavky' => "EXISTS (SELECT 1 FROM rezervace rr WHERE rr.zakaznik_id=z.id AND (rr.stav IN ('zadost','vyreseno') OR rr.zdroj='web'))"];
    if (isset($kde[$sk]))
        foreach (q("SELECT z.email, z.jmeno, z.prijmeni FROM zakaznici z WHERE z.email<>'' AND z.blokovany=0 AND " . $kde[$sk] . ' ORDER BY z.prijmeni, z.jmeno')->fetchAll() as $z)
            $pridej((string)$z['email'], trim($z['jmeno'] . ' ' . $z['prijmeni']), 'kartotéka');
    if ($sk === 'vsichni' || $sk === 'poukazy')
        foreach (q("SELECT objednal_email, objednal_jmeno FROM poukazy WHERE objednal_email<>'' AND zdroj<>'vzor' AND stav<>'zruseno' ORDER BY id DESC")->fetchAll() as $p)
            $pridej((string)$p['objednal_email'], (string)$p['objednal_jmeno'], 'poukaz');
    foreach (q('SELECT email FROM rozesilky_odhlaseni')->fetchAll(PDO::FETCH_COLUMN) as $e) unset($o[mb_strtolower((string)$e)]);
    return $o;
}

function roz_tajemstvi(): string
{
    static $t = null;
    if ($t !== null) return $t;
    $t = (string)(q1("SELECT hodnota FROM nastaveni WHERE klic='rozesilky_tajemstvi'")['hodnota'] ?? '');   // přímo z DB – nastaveni() si hodnoty pamatuje
    if ($t === '') {
        $t = bin2hex(random_bytes(24));
        q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['rozesilky_tajemstvi', $t]);
    }
    return $t;
}

function roz_podpis(string $email): string { return substr(hash_hmac('sha256', mb_strtolower(trim($email)), roz_tajemstvi()), 0, 24); }

function roz_odkaz_odhlaseni(string $email): string
{
    return rtrim(cfg()['url'] ?? '', '/') . '/api/odhlasit?e=' . rtrim(strtr(base64_encode(mb_strtolower(trim($email))), '+/', '-_'), '=') . '&k=' . roz_podpis($email);
}

/** Celý text e-mailu pro jednoho příjemce (text rozesílky + patička s kontaktem a odhlášením). */
function roz_text(string $text, string $email, ?array $sleva = null): string
{
    if ($sleva) $text = rtrim($text) . "\n\n*** SLEVA {$sleva['procent']} % NA MASÁŽ ***\nVáš kód: {$sleva['kod']}\nPlatí do " . date('j. n. Y', strtotime($sleva['plati_do']))
        . " na jednu masáž. Kód nám řekněte při objednání nebo na recepci.\n" . ROZ_SLEVA_POZN;
    return rtrim($text) . "\n\n--\nThajské masáže Most · SNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n\n"
        . "Tento e-mail jste dostali, protože jste naším zákazníkem. Nechcete-li od nás další e-maily dostávat, odhlaste se zde:\n" . roz_odkaz_odhlaseni($email) . "\n";
}

const ROZ_SLEVA_POZN = 'Za masáž se slevou se nedává razítko do věrnostní kartičky.';
const ROZ_SLEVY = [0 => 'bez slevy', 5 => '5 %', 10 => '10 %', 15 => '15 %', 20 => '20 %'];

/** Ukázková sleva pro náhled a zkušební e-mail (žádný kód se nezakládá). */
function roz_sleva_ukazka(array $r): ?array
{
    $pr = (int)($r['sleva_proc'] ?? 0);
    return $pr > 0 ? ['kod' => 'SL-UKAZKA', 'procent' => $pr, 'plati_do' => date('Y-m-d', strtotime('+' . max(1, (int)($r['sleva_dni'] ?? 30)) . ' days'))] : null;
}

/** Slevový kód jednoho příjemce rozesílky: každý dostane vlastní, při opakovaném odeslání stejný. */
function roz_sleva_vystav(int $rozId, string $email, int $proc, int $dni): ?array
{
    if ($proc <= 0) return null;
    $email = mb_strtolower(trim($email));
    if ($s = q1('SELECT * FROM slevy WHERE rozesilka_id=? AND email=?', [$rozId, $email])) return $s;
    $zid = qv("SELECT id FROM zakaznici WHERE email<>'' AND LOWER(email)=? ORDER BY id LIMIT 1", [$email]);
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($i = 0; $i < 20; $i++) {
        $kod = 'SL-'; for ($k = 0; $k < 6; $k++) $kod .= $abc[random_int(0, 31)];
        if (!q1('SELECT 1 FROM slevy WHERE kod=?', [$kod])) break;
    }
    q('INSERT INTO slevy(kod,procent,plati_do,email,zakaznik_id,rozesilka_id) VALUES(?,?,?,?,?,?)',
        [$kod, min(90, $proc), date('Y-m-d', strtotime('+' . max(1, $dni) . ' days')), $email, $zid ?: null, $rozId]);
    return q1('SELECT * FROM slevy WHERE kod=?', [$kod]);
}

/** Obrázky do záhlaví e-mailu: klíč => název. Soubory jsou na webu salonu (assets/img/email/<klíč>.jpg, 1200 × 560 px). */
function roz_obrazky(): array
{
    return ['volna-mista' => 'Masérna', 'odpocinek' => 'Bylinky a olej', 'poukaz' => 'Dárek s lotosem', 'vanoce' => 'Vánoce', 'novy-rok' => 'Nový rok', 'podekovani' => 'Lotos na vodě'];
}

function roz_obrazek_url(string $k): string { return isset(roz_obrazky()[$k]) ? 'https://www.thaimost.cz/assets/img/email/' . $k . '.jpg' : ''; }

/** HTML podoba e-mailu (záhlaví, obrázek, text, tlačítko, patička s odhlášením). $r = rozesílka nebo šablona (text, obrazek, tl_text, tl_url, predmet). */
function roz_html(array $r, string $email, ?array $sleva = null): string
{
    $kupon = $sleva ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:6px 0 20px"><tr><td align="center" style="border:2px dashed #b07a3b;border-radius:12px;background:#fbf5ea;padding:18px 16px">'
        . '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:24px;color:#3b2a1a">Sleva ' . (int)$sleva['procent'] . ' % na masáž</div>'
        . '<div style="font-size:13px;color:#7a6a58;margin-top:10px">Váš kód</div>'
        . '<div style="font-family:\'Courier New\',monospace;font-size:26px;font-weight:bold;letter-spacing:3px;color:#9a6a2f;margin-top:2px">' . h($sleva['kod']) . '</div>'
        . '<div style="font-size:14px;color:#3b2a1a;margin-top:10px">Platí do <b>' . date('j. n. Y', strtotime($sleva['plati_do'])) . '</b> na jednu masáž. Kód nám řekněte při objednání nebo na recepci.</div>'
        . '<div style="font-size:12px;color:#7a6a58;margin-top:8px">' . h(ROZ_SLEVA_POZN) . '</div></td></tr></table>' : '';
    $odkazy = fn(string $t) => preg_replace_callback('~(https?://[^\s<]+|www\.[^\s<]+\.[a-z]{2,}[^\s<,]*)~iu',
        function ($m) { $a = rtrim($m[1], '.,;:!?)'); $za = substr($m[1], strlen($a));   // tečka za adresou do odkazu nepatří
            return '<a href="' . (str_starts_with(strtolower($a), 'http') ? $a : 'https://' . $a) . '" style="color:#9a6a2f">' . $a . '</a>' . $za; }, $t);
    $odst = '';
    foreach (preg_split('~\n\s*\n~u', trim(str_replace("\r\n", "\n", (string)$r['text']))) as $o)
        if (trim($o) !== '') $odst .= '<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#3b2a1a">' . nl2br($odkazy(h(trim($o)))) . '</p>';
    $obr = roz_obrazek_url((string)($r['obrazek'] ?? ''));
    $tt = trim((string)($r['tl_text'] ?? '')); $tu = trim((string)($r['tl_url'] ?? ''));
    $tl = ($tt !== '' && preg_match('~^https://[^\s"<>]+$~', $tu))
        ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 12px"><tr><td style="background:#b07a3b;border-radius:10px"><a href="' . h($tu) . '" style="display:inline-block;padding:13px 26px;color:#ffffff;font-size:16px;font-weight:bold;text-decoration:none;font-family:Arial,Helvetica,sans-serif">' . h($tt) . '</a></td></tr></table>' : '';
    return '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h((string)($r['predmet'] ?? 'Thai Most')) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f3ece2;font-family:Arial,Helvetica,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3ece2"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden">'
        . '<tr><td align="center" style="background:#3b2a1a;padding:18px 24px"><div style="font-family:Georgia,\'Times New Roman\',serif;font-size:26px;color:#e8c98a;letter-spacing:1px">Thai Most</div>'
        . '<div style="font-size:11px;color:#cdb893;letter-spacing:3px;text-transform:uppercase;margin-top:3px">thajské masáže Most</div></td></tr>'
        . ($obr !== '' ? '<tr><td><img src="' . h($obr) . '" width="600" alt="" style="display:block;width:100%;max-width:600px;height:auto;border:0"></td></tr>' : '')
        . '<tr><td style="padding:28px 30px 14px">' . $odst . $kupon . $tl . '</td></tr>'
        . '<tr><td style="padding:0 30px"><div style="border-top:1px solid #eadfce"></div></td></tr>'
        . '<tr><td align="center" style="padding:18px 30px 24px;font-size:13px;line-height:1.6;color:#7a6a58">'
        . '<b style="color:#3b2a1a">Thajské masáže Most</b><br>SNP 2654/26, 434 01 Most<br>'
        . '<a href="tel:+420778429329" style="color:#9a6a2f;text-decoration:none">+420 778 429 329</a> · <a href="mailto:salon@thaimost.cz" style="color:#9a6a2f;text-decoration:none">salon@thaimost.cz</a> · <a href="https://www.thaimost.cz/" style="color:#9a6a2f;text-decoration:none">www.thaimost.cz</a></td></tr>'
        . '</table>'
        . '<div style="max-width:600px;padding:14px 12px 0;font-size:12px;line-height:1.5;color:#9a8b78">Tento e-mail jste dostali, protože jste naším zákazníkem. Nechcete-li od nás další e-maily dostávat, <a href="' . h(roz_odkaz_odhlaseni($email)) . '" style="color:#9a8b78">odhlaste se zde</a>.</div>'
        . '</td></tr></table></body></html>';
}

/** Odešle jeden e-mail rozesílky (text + HTML s obrázkem). Vrací id v tabulce emaily (0 = neplatná adresa). */
function roz_posli(array $r, string $email, string $predmet, ?array $sleva = null): int
{
    return posli_email($email, $predmet, roz_text((string)$r['text'], $email, $sleva), ['nazev' => '__html__', 'mime' => 'text/html', 'obsah' => roz_html($r, $email, $sleva)]);
}

/** Veřejná stránka odhlášení (volá se z /api/odhlasit, bez přihlášení). GET ukáže potvrzení, POST odhlásí. */
function roz_odhlasit_stranka(): void
{
    roz_tabulky();
    $e = (string)base64_decode(strtr((string)($_GET['e'] ?? ''), '-_', '+/'), true);
    $k = (string)($_GET['k'] ?? '');
    $ok = filter_var($e, FILTER_VALIDATE_EMAIL) && hash_equals(roz_podpis($e), $k);
    $hotovo = false;
    if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
        q('INSERT OR IGNORE INTO rozesilky_odhlaseni(email, jak) VALUES(?,?)', [mb_strtolower($e), 'odkaz v e-mailu']);
        q("UPDATE rozesilky_prijemci SET stav='odhlaseno' WHERE lower(email)=? AND stav='ceka'", [mb_strtolower($e)]);
        $hotovo = true;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    $u = '/api/odhlasit?e=' . h((string)($_GET['e'] ?? '')) . '&amp;k=' . h($k);
    echo '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Odhlášení – Thai Most</title>'
       . '<style>body{font-family:system-ui,sans-serif;background:#f6f1ea;color:#3b2a1a;margin:0;padding:24px}main{max-width:460px;margin:8vh auto;background:#fff;border-radius:16px;padding:28px;box-shadow:0 2px 12px rgba(0,0,0,.06)}h1{font-size:22px;margin:0 0 12px}button{background:#b07a3b;color:#fff;border:0;border-radius:10px;padding:12px 18px;font-size:16px;cursor:pointer}p{line-height:1.5}</style></head><body><main>';
    if (!$ok) echo '<h1>Odkaz není platný</h1><p>Odhlášení se nepovedlo. Napište nám prosím na salon@thaimost.cz a z rozesílek Vás vyřadíme.</p>';
    elseif ($hotovo) echo '<h1>Jste odhlášeni</h1><p>Na adresu <b>' . h($e) . '</b> už od nás žádné nabídky a přání chodit nebudou. E-maily k Vašim objednávkám a rezervacím chodí dál.</p>';
    else echo '<h1>Odhlášení z e-mailů Thai Most</h1><p>Opravdu už nechcete na adresu <b>' . h($e) . '</b> dostávat naše nabídky a přání?</p><form method="post" action="' . $u . '"><button>Ano, odhlásit</button></form>';
    echo '</main></body></html>';
    exit;
}

/** Kolik rozesílkových e-mailů odešlo za poslední hodinu. */
function roz_odeslano_hodina(): int
{
    return (int)(q1("SELECT COUNT(*) AS n FROM rozesilky_prijemci WHERE stav='odeslano' AND odeslano >= datetime('now','localtime','-1 hour')")['n'] ?? 0);
}

/** Pošle další dávku běžících rozesílek. Vrací počet odeslaných. */
function roz_davka(int $max = ROZ_DAVKA): int
{
    roz_tabulky();
    $strop = max(10, (int)nastaveni('rozesilky_za_hodinu', (string)ROZ_ZA_HODINU));
    $max = min($max, $strop - roz_odeslano_hodina());
    if ($max <= 0) return 0;
    $n = 0;
    foreach (q("SELECT p.*, r.predmet, r.text, r.obrazek, r.tl_text, r.tl_url, r.sleva_proc, r.sleva_dni FROM rozesilky_prijemci p JOIN rozesilky r ON r.id=p.rozesilka_id
                WHERE r.stav='odesila' AND p.vybran=1 AND p.stav='ceka' ORDER BY p.id LIMIT " . (int)$max)->fetchAll() as $p) {
        if (q1('SELECT 1 FROM rozesilky_odhlaseni WHERE email=?', [mb_strtolower($p['email'])])) { q("UPDATE rozesilky_prijemci SET stav='odhlaseno' WHERE id=?", [$p['id']]); continue; }
        q("UPDATE rozesilky_prijemci SET stav='odesilam' WHERE id=? AND stav='ceka'", [$p['id']]);   // pojistka proti dvojímu odeslání při souběhu
        $eid = roz_posli($p, $p['email'], $p['predmet'], roz_sleva_vystav((int)$p['rozesilka_id'], $p['email'], (int)$p['sleva_proc'], (int)$p['sleva_dni']));
        $r = $eid ? q1('SELECT stav, chyba FROM emaily WHERE id=?', [$eid]) : null;
        if (($r['stav'] ?? '') === 'odeslano') { q("UPDATE rozesilky_prijemci SET stav='odeslano', odeslano=?, chyba='' WHERE id=?", [nyni(), $p['id']]); $n++; }
        else {
            if ($eid) q("DELETE FROM emaily WHERE id=? AND stav<>'odeslano'", [$eid]);   // ať to fronta neposílá znovu sama – chybu řeší rozesílka
            q("UPDATE rozesilky_prijemci SET stav='chyba', chyba=? WHERE id=?", [mb_substr((string)($r['chyba'] ?? 'neplatná adresa'), 0, 200), $p['id']]);
        }
    }
    foreach (q("SELECT id FROM rozesilky WHERE stav='odesila'")->fetchAll(PDO::FETCH_COLUMN) as $rid)
        if (!q1("SELECT 1 FROM rozesilky_prijemci WHERE rozesilka_id=? AND vybran=1 AND stav IN ('ceka','odesilam')", [$rid])) q("UPDATE rozesilky SET stav='hotovo', dokonceno=? WHERE id=?", [nyni(), $rid]);
    return $n;
}

/** Zkušební e-mail salonu bez přihlášení do kartotéky: soubor data/rozesilka-zkouska.req (obsah = část názvu připraveného e-mailu,
 *  prázdné = první). Pošle ho jen na adresy pro upozornění (Správa → Pošta) s předmětem „ZKOUŠKA“, slevový kód je ukázkový.
 *  Zákazníkům nejde nic. Výsledek: data/rozesilka-zkouska.json. */
function roz_zkouska_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/rozesilka-zkouska.req";
    if (!is_file($f)) return;
    $c = trim((string)@file_get_contents($f));
    @unlink($f);
    roz_tabulky();
    $v = ['cas' => date('Y-m-d H:i:s')];
    $s = $c !== '' ? q1('SELECT * FROM rozesilky_sablony WHERE nazev LIKE ? ORDER BY poradi LIMIT 1', ['%' . $c . '%']) : q1('SELECT * FROM rozesilky_sablony ORDER BY poradi LIMIT 1');
    if (!$s) $v['chyba'] = 'připravený e-mail nenalezen';
    else {
        $v['sablona'] = $s['nazev'];
        foreach (posta_upozorneni() as $adr) {
            $eid = roz_posli($s, $adr, 'ZKOUŠKA: ' . $s['predmet'], roz_sleva_ukazka($s));
            $st = $eid ? q1('SELECT stav, chyba FROM emaily WHERE id=?', [$eid]) : null;
            $v['odeslano'][$adr] = ($st['stav'] ?? 'neplatná adresa') . (($st['chyba'] ?? '') !== '' ? ': ' . $st['chyba'] : '');
        }
    }
    @file_put_contents("$dir/rozesilka-zkouska.json", json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/** Průběžné odesílání: volá se při každém načtení stránky, pošle dávku nejvýš jednou za minutu, až po odeslání odpovědi. */
function roz_tik(): void
{
    try { roz_zkouska_spust(); } catch (Throwable $e) { error_log('zkouška rozesílky: ' . $e->getMessage()); }
    $posl = (int)nastaveni('rozesilky_tik', '0');
    if (time() - $posl < 60) return;
    try { if (!q1("SELECT 1 FROM rozesilky WHERE stav='odesila' LIMIT 1")) return; } catch (Throwable $e) { return; }   // tabulky ještě nejsou = žádná rozesílka
    q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['rozesilky_tik', (string)time()]);
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        @ignore_user_abort(true); @set_time_limit(120);
        try { roz_davka(); } catch (Throwable $e) { error_log('rozesílka: ' . $e->getMessage()); }
    });
}

function roz_pocty(int $rid): array
{
    $o = ['vybrano' => 0, 'ceka' => 0, 'odeslano' => 0, 'chyba' => 0, 'odhlaseno' => 0, 'vse' => 0];
    foreach (q('SELECT vybran, stav, COUNT(*) AS n FROM rozesilky_prijemci WHERE rozesilka_id=? GROUP BY vybran, stav', [$rid])->fetchAll() as $r) {
        $o['vse'] += $r['n'];
        if (!$r['vybran']) continue;
        $o['vybrano'] += $r['n'];
        $k = $r['stav'] === 'odesilam' ? 'ceka' : $r['stav'];
        if (isset($o[$k])) $o[$k] += $r['n'];
    }
    return $o;
}

function roz_akce(array $u): void
{
    $a = (string)($_POST['akce'] ?? '');
    $zpet = '/?r=nastaveni&sekce=rozesilky';
    $id = (int)($_POST['id'] ?? 0);
    $r = $id ? q1('SELECT * FROM rozesilky WHERE id=?', [$id]) : null;
    if ($a === 'nova') {
        $skup = array_values(array_intersect(array_merge(array_keys(roz_poptavky()), array_keys(roz_skupiny())), array_map('strval', (array)($_POST['skupina'] ?? []))));
        if (!$skup) { flash('Zaškrtněte aspoň jeden den nebo skupinu, komu e-mail poslat.', 'err'); presmeruj($zpet); }
        if (in_array('vsichni', $skup, true)) $skup = ['vsichni'];   // „všichni“ už ostatní skupiny obsahuje
        $sk = implode(',', $skup);
        $s = q1('SELECT * FROM rozesilky_sablony WHERE id=?', [(int)($_POST['sablona'] ?? 0)]);
        q('INSERT INTO rozesilky(predmet,text,skupina,vytvoril,obrazek,tl_text,tl_url,sleva_proc,sleva_dni) VALUES(?,?,?,?,?,?,?,?,?)',
            [str_replace('{den}', roz_den_text($skup), $s['predmet'] ?? ''), isset($s['text']) ? str_replace('{den}', roz_den_text($skup), $s['text']) : "Dobrý den,\n\n\n\nVaše Thai Most", $sk, kdo(), $s['obrazek'] ?? '', $s['tl_text'] ?? '', $s['tl_url'] ?? '', (int)($s['sleva_proc'] ?? 0), (int)($s['sleva_dni'] ?? 30)]);
        $rid = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT OR IGNORE INTO rozesilky_prijemci(rozesilka_id,email,jmeno,puvod,vybran) VALUES(?,?,?,?,?)');
        foreach (roz_prijemci_vice($skup) as $p) $ins->execute([$rid, $p['email'], $p['jmeno'], $p['puvod'], $p['vybran'] ?? 1]);
        presmeruj("$zpet&id=$rid");
    }
    if ($r && in_array($a, ['uloz', 'zkouska', 'odeslat'], true) && $r['stav'] === 'koncept') {
        $predmet = trim(preg_replace('~\s+~u', ' ', (string)($_POST['predmet'] ?? '')));
        $text = trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? '')));
        $obr = isset(roz_obrazky()[$_POST['obrazek'] ?? '']) ? (string)$_POST['obrazek'] : '';
        $tlT = mb_substr(trim((string)($_POST['tl_text'] ?? '')), 0, 40); $tlU = trim((string)($_POST['tl_url'] ?? ''));
        if ($tlU !== '' && !preg_match('~^https://[^\s"<>]+$~', $tlU)) { flash('Odkaz tlačítka musí začínat https:// – tlačítko se v e-mailu neukáže.', 'err'); }
        $slP = isset(ROZ_SLEVY[(int)($_POST['sleva_proc'] ?? 0)]) ? (int)$_POST['sleva_proc'] : 0; $slD = max(1, min(365, (int)($_POST['sleva_dni'] ?? 30)));
        q('UPDATE rozesilky SET predmet=?, text=?, obrazek=?, tl_text=?, tl_url=?, sleva_proc=?, sleva_dni=? WHERE id=?', [mb_substr($predmet, 0, 150), mb_substr($text, 0, 5000), $obr, $tlT, mb_substr($tlU, 0, 300), $slP, $slD, $id]);
        $r = q1('SELECT * FROM rozesilky WHERE id=?', [$id]);
        if (isset($_POST['prijemci_odeslani'])) {   // seznam se zaškrtávátky byl ve formuláři
            $vyb = array_map('intval', (array)($_POST['p'] ?? []));
            q('UPDATE rozesilky_prijemci SET vybran=0 WHERE rozesilka_id=?', [$id]);
            foreach (array_chunk($vyb, 400) as $kus) q('UPDATE rozesilky_prijemci SET vybran=1 WHERE rozesilka_id=? AND id IN (' . implode(',', $kus ?: [0]) . ')', [$id]);
        }
        $extra = 0;
        foreach (preg_split('~[\s,;]+~', (string)($_POST['pridat'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $e)
            if (filter_var($e, FILTER_VALIDATE_EMAIL) && !q1('SELECT 1 FROM rozesilky_odhlaseni WHERE email=?', [mb_strtolower($e)])) {
                q("INSERT OR IGNORE INTO rozesilky_prijemci(rozesilka_id,email,puvod) VALUES(?,?,'ručně')", [$id, $e]); $extra++;
            }
        if ($predmet === '' || $text === '') { flash('Vyplňte předmět i text e-mailu.', 'err'); presmeruj("$zpet&id=$id"); }
        if ($a === 'uloz') { flash('Uloženo.' . ($extra ? " Přidáno adres: $extra." : '')); presmeruj("$zpet&id=$id"); }
        if ($a === 'zkouska') {
            $ok = 0; $chyba = '';
            foreach (posta_upozorneni() as $adr) {
                $eid = roz_posli($r, $adr, 'ZKOUŠKA: ' . $predmet, roz_sleva_ukazka($r));
                $st = $eid ? q1('SELECT stav, chyba FROM emaily WHERE id=?', [$eid]) : null;
                if (($st['stav'] ?? '') === 'odeslano') $ok++; else $chyba = (string)($st['chyba'] ?? 'chyba');
            }
            flash($ok ? 'Zkušební e-mail odešel na ' . implode(', ', posta_upozorneni()) . '. Zákazníkům zatím nic nešlo.' : 'Zkušební e-mail se nepodařilo odeslat: ' . $chyba, $ok ? 'ok' : 'err');
            presmeruj("$zpet&id=$id");
        }
        $n = roz_pocty($id)['vybrano'];
        if ($n === 0) { flash('Není vybraný žádný příjemce.', 'err'); presmeruj("$zpet&id=$id"); }
        q("UPDATE rozesilky SET stav='odesila', spusteno=? WHERE id=?", [nyni(), $id]);
        zapis_log('rozesilka_spustena', "#$id „{$predmet}“ → $n příjemců");
        flash("Rozesílka běží: $n příjemců. Odesílá se postupně na pozadí, stav uvidíte tady.");
        presmeruj("$zpet&id=$id");
    }
    if ($r && $a === 'zastavit' && $r['stav'] === 'odesila') { q("UPDATE rozesilky SET stav='zastaveno' WHERE id=?", [$id]); zapis_log('rozesilka_zastavena', "#$id"); flash('Rozesílka je zastavená. Co už odešlo, odešlo.'); presmeruj("$zpet&id=$id"); }
    if ($r && $a === 'znovu' && in_array($r['stav'], ['hotovo', 'zastaveno', 'odesila'], true)) {
        q("UPDATE rozesilky_prijemci SET stav='ceka', chyba='' WHERE rozesilka_id=? AND vybran=1 AND stav='chyba'", [$id]);
        q("UPDATE rozesilky SET stav='odesila', dokonceno=NULL WHERE id=?", [$id]);
        flash('Adresy s chybou se zkusí odeslat znovu.'); presmeruj("$zpet&id=$id");
    }
    if ($r && $a === 'pokracovat' && $r['stav'] === 'zastaveno') { q("UPDATE rozesilky SET stav='odesila' WHERE id=?", [$id]); flash('Rozesílka pokračuje.'); presmeruj("$zpet&id=$id"); }
    if ($r && $a === 'smazat' && $r['stav'] === 'koncept') { q('DELETE FROM rozesilky_prijemci WHERE rozesilka_id=?', [$id]); q('DELETE FROM rozesilky WHERE id=?', [$id]); flash('Koncept smazán.'); presmeruj($zpet); }
    if ($a === 'sablona') {
        $sid = (int)($_POST['sid'] ?? 0);
        $d = [trim((string)($_POST['nazev'] ?? '')), trim((string)($_POST['predmet'] ?? '')), trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? '')))];
        if (isset($_POST['smaz']) && $sid) { q('DELETE FROM rozesilky_sablony WHERE id=?', [$sid]); flash('Připravený e-mail smazán.'); }
        elseif ($d[0] === '' || $d[1] === '' || $d[2] === '') flash('Vyplňte název, předmět i text.', 'err');
        else {
            $x = [isset(roz_obrazky()[$_POST['obrazek'] ?? '']) ? (string)$_POST['obrazek'] : '', mb_substr(trim((string)($_POST['tl_text'] ?? '')), 0, 40), mb_substr(trim((string)($_POST['tl_url'] ?? '')), 0, 300),
                  isset(ROZ_SLEVY[(int)($_POST['sleva_proc'] ?? 0)]) ? (int)$_POST['sleva_proc'] : 0, max(1, min(365, (int)($_POST['sleva_dni'] ?? 30)))];
            if ($sid) { q('UPDATE rozesilky_sablony SET nazev=?, predmet=?, text=?, obrazek=?, tl_text=?, tl_url=?, sleva_proc=?, sleva_dni=? WHERE id=?', [...$d, ...$x, $sid]); flash('Uloženo.'); }
            else { q('INSERT INTO rozesilky_sablony(nazev,predmet,text,obrazek,tl_text,tl_url,sleva_proc,sleva_dni,poradi) VALUES(?,?,?,?,?,?,?,?,(SELECT COALESCE(MAX(poradi),0)+1 FROM rozesilky_sablony))', [...$d, ...$x]); flash('Připravený e-mail přidán.'); }
        }
        presmeruj("$zpet&karta=sablony");
    }
    if ($a === 'odhlas') {
        $e = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        if (isset($_POST['vratit'])) { q('DELETE FROM rozesilky_odhlaseni WHERE email=?', [$e]); flash("$e zase může dostávat rozesílky."); }
        elseif (filter_var($e, FILTER_VALIDATE_EMAIL)) { q('INSERT OR IGNORE INTO rozesilky_odhlaseni(email, jak) VALUES(?,?)', [$e, 'ručně: ' . kdo()]); flash("$e už rozesílky dostávat nebude."); }
        else flash('To není platná e-mailová adresa.', 'err');
        presmeruj("$zpet&karta=odhlaseni");
    }
    if ($a === 'strop' && je_admin($u)) {
        q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['rozesilky_za_hodinu', (string)max(10, min(1000, (int)($_POST['strop'] ?? ROZ_ZA_HODINU)))]);
        flash('Uloženo.'); presmeruj("$zpet&karta=odhlaseni");
    }
    presmeruj($zpet);
}

/** Pole formuláře: výběr obrázku do záhlaví a tlačítko. */
function roz_pole_vzhled(array $r): string
{
    $o = '<div class="rz-obr"><span class="muted small" style="display:block;margin-bottom:6px">Obrázek v záhlaví e-mailu</span>';
    foreach (['' => 'bez obrázku'] + roz_obrazky() as $k => $n)
        $o .= '<label><input type="radio" name="obrazek" value="' . h($k) . '"' . ((string)($r['obrazek'] ?? '') === $k ? ' checked' : '') . '>'
            . ($k !== '' ? '<img src="' . h(roz_obrazek_url($k)) . '" alt="" loading="lazy">' : '<span class="rz-nic">✕</span>') . '<span>' . h($n) . '</span></label>';
    return $o . '</div><div class="grid3"><label>Tlačítko – nápis (nepovinné)<input name="tl_text" value="' . h((string)($r['tl_text'] ?? '')) . '" maxlength="40" placeholder="Objednat masáž"></label>'
        . '<label style="grid-column:span 2">Tlačítko – kam vede<input name="tl_url" value="' . h((string)($r['tl_url'] ?? '')) . '" placeholder="https://www.thaimost.cz/"></label></div>'
        . '<div class="grid3"><label>🏷 Sleva na masáž v e-mailu<select name="sleva_proc">' . moznosti(ROZ_SLEVY, (string)(int)($r['sleva_proc'] ?? 0)) . '</select></label>'
        . '<label>Sleva platí (dní od odeslání)<input type="number" name="sleva_dni" min="1" max="365" value="' . (int)($r['sleva_dni'] ?? 30) . '"></label></div>'
        . '<p class="muted small">Se slevou dostane každý příjemce vlastní kód na jednu masáž. Recepce ho zapíše do rezervace (pole „Slevový kód z e-mailu“), cena se sníží sama a za tu masáž se nedává razítko do kartičky.</p>';
}

function stranka_rozesilky(array $u): void
{
    vyzaduj_tym();
    roz_tabulky();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') roz_akce($u);
    $karta = in_array($_GET['karta'] ?? '', ['sablony', 'odhlaseni'], true) ? $_GET['karta'] : 'rozesilky';
    $id = (int)($_GET['id'] ?? 0);
    $r = $id ? q1('SELECT * FROM rozesilky WHERE id=?', [$id]) : null;
    $sablony = q('SELECT * FROM rozesilky_sablony ORDER BY poradi, id')->fetchAll();
    $stavy = ['koncept' => '✏️ koncept', 'odesila' => '📤 odesílá se', 'hotovo' => '✅ odesláno', 'zastaveno' => '⏸ zastaveno'];
    $zakl = '/?r=nastaveni&sekce=rozesilky';
    hlavicka('Rozesílky', 'rozesilky'); ?>
    <style>
      .rz-tabs{display:flex;gap:8px;margin:0 0 12px}.rz-tabs a{flex:1;text-align:center}
      .rz-list{max-height:420px;overflow:auto;border:1px solid var(--bd);border-radius:10px;background:#fff}
      .rz-list label{display:flex;gap:10px;align-items:center;padding:7px 12px;border-bottom:1px solid var(--bd);margin:0;font-weight:400}
      .rz-list label:last-child{border-bottom:0}.rz-list .em{color:var(--muted);font-size:13px;margin-left:auto;text-align:right;word-break:break-all}
      .rz-list input{width:auto;flex:0 0 auto}.rz-tbl td,.rz-tbl th{padding:8px 10px;text-align:left}
      .rz-st{display:flex;flex-wrap:wrap;gap:10px;margin:10px 0}.rz-st div{flex:1 1 110px;background:#f6f3ee;border-radius:12px;padding:10px 12px}.rz-st b{display:block;font-size:22px}
      .rz-nahled{white-space:pre-wrap;background:#fff;border:1px solid var(--bd);border-radius:10px;padding:14px;font-size:14px}
      textarea.rz{min-height:230px;font-family:inherit}
      .rz-skup{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:8px;margin-bottom:10px}
      .rz-skup label{display:block;border:1px solid var(--bd);border-radius:10px;padding:8px 10px;margin:0;font-weight:400;cursor:pointer;line-height:1.4;color:inherit}
      .rz-skup input{width:auto;display:inline;margin:0 6px 0 0;vertical-align:middle}.rz-skup label:has(input:checked){border-color:#b07a3b;background:#fbf5ea}
      .rz-obr{margin:4px 0 14px}.rz-obr label{display:inline-block;width:118px;margin:0 8px 8px 0;text-align:center;font-weight:400;font-size:12px;cursor:pointer;vertical-align:top}
      .rz-obr input{position:absolute;opacity:0;width:0}.rz-obr img,.rz-obr .rz-nic{display:block;width:118px;height:55px;object-fit:cover;border-radius:8px;border:3px solid transparent;box-sizing:border-box;background:#f0e9de;line-height:49px;color:#a89782;font-size:20px}
      .rz-obr input:checked + img,.rz-obr input:checked + .rz-nic{border-color:#b07a3b}
      .rz-2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;align-items:start}@media (max-width:1000px){.rz-2{grid-template-columns:1fr}}
      iframe.rz-pre{width:100%;height:720px;border:1px solid var(--bd);border-radius:12px;background:#f3ece2}
    </style>
    <p class="muted small"><a href="/?r=nastaveni">← Správa</a></p>
    <div class="rz-tabs">
      <a class="btn <?= $karta === 'rozesilky' ? 'primary' : '' ?>" href="<?= $zakl ?>">✉️ Rozesílky</a>
      <a class="btn <?= $karta === 'sablony' ? 'primary' : '' ?>" href="<?= $zakl ?>&amp;karta=sablony">📝 Připravené e-maily</a>
      <a class="btn <?= $karta === 'odhlaseni' ? 'primary' : '' ?>" href="<?= $zakl ?>&amp;karta=odhlaseni">🚫 Odhlášení a limit</a>
    </div>

    <?php if ($karta === 'sablony'): ?>
      <section class="card"><h2>📝 Připravené e-maily</h2>
        <p class="muted small">Texty, ze kterých se vybírá při zakládání rozesílky. Před odesláním jdou vždy ještě upravit. Patička s kontaktem a odkazem na odhlášení se přidává sama.</p>
        <?php foreach (array_merge($sablony, [['id' => 0, 'nazev' => '', 'predmet' => '', 'text' => '']]) as $s): ?>
        <details <?= $s['id'] ? '' : 'open' ?> style="margin:0 0 10px;border:1px solid var(--bd);border-radius:10px;padding:10px 12px">
          <summary style="cursor:pointer;font-weight:700"><?= $s['id'] ? h($s['nazev']) . ' <span class="muted small" style="font-weight:400">– ' . h($s['predmet']) . '</span>' : '➕ Nový připravený e-mail' ?></summary>
          <form method="post" style="margin-top:10px"><?= csrf_pole() ?><input type="hidden" name="akce" value="sablona"><input type="hidden" name="sid" value="<?= (int)$s['id'] ?>">
            <div class="grid3"><label>Název (jen pro vás)<input name="nazev" value="<?= h($s['nazev']) ?>" maxlength="60"></label><label style="grid-column:span 2">Předmět e-mailu<input name="predmet" value="<?= h($s['predmet']) ?>" maxlength="150"></label></div>
            <label>Text<textarea class="rz" name="text" style="min-height:170px"><?= h($s['text']) ?></textarea></label>
            <?= roz_pole_vzhled($s) ?>
            <button class="btn primary"><?= $s['id'] ? 'Uložit' : 'Přidat' ?></button>
            <?php if ($s['id']): ?><button class="btn" name="smaz" value="1" data-confirm="Smazat připravený e-mail „<?= h($s['nazev']) ?>“?">Smazat</button><?php endif ?>
          </form>
        </details>
        <?php endforeach ?>
      </section>

    <?php elseif ($karta === 'odhlaseni'): $odhl = q('SELECT * FROM rozesilky_odhlaseni ORDER BY kdy DESC')->fetchAll(); ?>
      <section class="card"><h2>🚫 Odhlášení z rozesílek (<?= count($odhl) ?>)</h2>
        <p class="muted small">Kdo klikne v e-mailu na odhlášení, je tady a žádná další rozesílka mu nepřijde. E-maily k objednávkám a rezervacím chodí dál. Když vám někdo řekne, že už e-maily nechce, přidejte ho sem ručně.</p>
        <form method="post" class="grid3" style="align-items:end"><?= csrf_pole() ?><input type="hidden" name="akce" value="odhlas">
          <label style="grid-column:span 2">E-mail<input name="email" type="email" required placeholder="jmeno@seznam.cz"></label><label>&nbsp;<button class="btn primary" style="width:100%">Odhlásit</button></label></form>
        <?php if ($odhl): ?><table class="tbl rz-tbl"><tr><th>E-mail</th><th>Kdy</th><th>Jak</th><th></th></tr>
          <?php foreach ($odhl as $o): ?><tr><td><?= h($o['email']) ?></td><td><?= h(datum_cz($o['kdy'])) ?></td><td><?= h($o['jak']) ?></td>
            <td><form method="post" style="margin:0"><?= csrf_pole() ?><input type="hidden" name="akce" value="odhlas"><input type="hidden" name="email" value="<?= h($o['email']) ?>"><button class="btn small" name="vratit" value="1" data-confirm="Vrátit <?= h($o['email']) ?> mezi příjemce? Jen když o to sám požádal.">Vrátit</button></form></td></tr><?php endforeach ?>
        </table><?php endif ?>
      </section>
      <?php if (je_admin($u)): ?><section class="card"><h2>⏱ Rychlost odesílání</h2>
        <p class="muted small">Rozesílka odchází postupně, <?= ROZ_DAVKA ?> e-mailů za minutu, nejvýš tolik za hodinu, kolik je tady. Poštovní server by příliš rychlou rozesílku mohl odmítnout nebo označit za spam.</p>
        <form method="post" class="grid3" style="align-items:end"><?= csrf_pole() ?><input type="hidden" name="akce" value="strop">
          <label>Nejvýš e-mailů za hodinu<input type="number" name="strop" min="10" max="1000" value="<?= (int)nastaveni('rozesilky_za_hodinu', (string)ROZ_ZA_HODINU) ?>"></label><label>&nbsp;<button class="btn">Uložit</button></label></form>
      </section><?php endif ?>

    <?php elseif ($r): $poc = roz_pocty($id); $koncept = $r['stav'] === 'koncept';
        $prij = q('SELECT * FROM rozesilky_prijemci WHERE rozesilka_id=? ORDER BY ' . ($koncept ? 'jmeno, email' : "CASE stav WHEN 'chyba' THEN 0 ELSE 1 END, id"), [$id])->fetchAll(); ?>
      <p class="muted small"><a href="<?= $zakl ?>">← všechny rozesílky</a></p>
      <?php if ($koncept): ?>
      <form method="post" id="rzForm"><?= csrf_pole() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="prijemci_odeslani" value="1">
      <section class="card"><h2>✏️ Nová rozesílka – <?= h(roz_skupina_nazev($r['skupina'])) ?></h2>
        <div class="rz-2"><div>
          <label>Předmět e-mailu<input name="predmet" value="<?= h($r['predmet']) ?>" maxlength="150" required></label>
          <label>Text e-mailu<textarea class="rz" name="text" required><?= h($r['text']) ?></textarea></label>
          <?= roz_pole_vzhled($r) ?>
          <p class="muted small">Záhlaví Thai Most, patička s kontaktem a odkaz na odhlášení se přidají samy. Odesílá se z adresy salonu (Správa → Pošta, komunikace se zákazníky).</p>
          <button class="btn primary" name="akce" value="uloz">Uložit a obnovit náhled</button>
          <button class="btn" name="akce" value="zkouska">📨 Poslat zkoušku na adresu salonu</button>
        </div><div>
          <span class="muted small" style="display:block;margin-bottom:6px">Náhled – takhle e-mail uvidí zákazník (po uložení)</span>
          <iframe class="rz-pre" sandbox="" srcdoc="<?= h(roz_html($r, 'zakaznik@example.cz', roz_sleva_ukazka($r))) ?>"></iframe>
        </div></div>
      </section>
      <section class="card"><h2>👥 Příjemci: <span id="rzPocet"><?= $poc['vybrano'] ?></span> z <?= $poc['vse'] ?></h2>
        <p class="muted small">Odškrtněte, komu e-mail poslat nechcete. Odhlášení a blokovaní zákazníci v seznamu nejsou, každá adresa je tu jen jednou.
          <a href="#" onclick="rzVse(true);return false">vybrat všechny</a> · <a href="#" onclick="rzVse(false);return false">zrušit výběr</a></p>
        <div class="rz-list"><?php foreach ($prij as $p): ?>
          <label><input type="checkbox" name="p[]" value="<?= (int)$p['id'] ?>" <?= $p['vybran'] ? 'checked' : '' ?> onchange="rzPocitej()"><span><?= h($p['jmeno'] !== '' ? $p['jmeno'] : '—') ?> <span class="muted small">· <?= h($p['puvod']) ?></span></span><span class="em"><?= h($p['email']) ?></span></label>
        <?php endforeach ?><?php if (!$prij): ?><p class="muted" style="padding:12px;margin:0">V této skupině není nikdo s e-mailem.</p><?php endif ?></div>
        <label style="margin-top:12px">Přidat další adresy (oddělené čárkou nebo mezerou)<input name="pridat" placeholder="jmeno@seznam.cz, druhy@email.cz"></label>
        <p style="margin-top:14px"><button class="btn primary" name="akce" value="odeslat" id="rzOdeslat" data-confirm="Opravdu odeslat tento e-mail vybraným zákazníkům? Nejde to vzít zpět.">📤 Odeslat vybraným</button>
          <button class="btn" name="akce" value="smazat" data-confirm="Smazat tento koncept?">Smazat koncept</button></p>
      </section></form>
      <?php if ($bez = roz_bez_emailu(explode(',', $r['skupina']))): ?>
      <section class="card"><h2>📞 Nechali jen telefon (<?= count($bez) ?>)</h2>
        <p class="muted small">Do poptávky nenapsali e-mail, rozesílka jim nepřijde. Volné místo jim nabídněte telefonem.</p>
        <div class="rz-list"><?php foreach ($bez as $b): ?>
          <label><span><b><?= h(trim($b['jmeno'] . ' ' . $b['prijmeni'])) ?></b> <span class="muted small">· chce <?= h($b['preferovano']) ?> · <?= h(trim($b['sluzba'] . ' ' . $b['var_popis'])) ?><?= $b['stav'] === 'vyreseno' ? ' · UŽ VYŘÍZENO' : '' ?></span></span><span class="em"><a href="tel:<?= h($b['telefon']) ?>"><?= h(telefon_cz($b['telefon'])) ?></a></span></label>
        <?php endforeach ?></div>
      </section><?php endif ?>
      <script>
      function rzPocitej(){var n=document.querySelectorAll('.rz-list input:checked').length;document.getElementById('rzPocet').textContent=n;document.getElementById('rzOdeslat').textContent='📤 Odeslat '+n+' '+(n===1?'příjemci':'příjemcům');}
      function rzVse(z){document.querySelectorAll('.rz-list input').forEach(function(i){i.checked=z});rzPocitej();}
      rzPocitej();
      </script>
      <?php else: ?>
      <section class="card"><h2><?= $stavy[$r['stav']] ?? h($r['stav']) ?> · <?= h($r['predmet']) ?></h2>
        <div class="rz-st"><div><span class="muted small">Příjemců</span><b><?= $poc['vybrano'] ?></b></div><div><span class="muted small">Odesláno</span><b><?= $poc['odeslano'] ?></b></div>
          <div><span class="muted small">Čeká</span><b><?= $poc['ceka'] ?></b></div><div><span class="muted small">Chyba</span><b><?= $poc['chyba'] ?></b></div><div><span class="muted small">Odhlásili se</span><b><?= $poc['odhlaseno'] ?></b></div></div>
        <p class="muted small">Spuštěno <?= h(datum_cz((string)$r['spusteno'])) ?><?= $r['dokonceno'] ? ', dokončeno ' . h(datum_cz($r['dokonceno'])) : '' ?> · založil(a) <?= h($r['vytvoril']) ?>.
          <?= $r['stav'] === 'odesila' ? 'Odesílá se postupně na pozadí, i když stránku zavřete (' . ROZ_DAVKA . ' e-mailů za minutu, nejvýš ' . (int)nastaveni('rozesilky_za_hodinu', (string)ROZ_ZA_HODINU) . ' za hodinu).' : '' ?></p>
        <form method="post"><?= csrf_pole() ?><input type="hidden" name="id" value="<?= $id ?>">
          <?php if ($r['stav'] === 'odesila'): ?><button class="btn" name="akce" value="zastavit" data-confirm="Zastavit rozesílku? Co už odešlo, odešlo.">⏸ Zastavit</button>
          <?php elseif ($r['stav'] === 'zastaveno'): ?><button class="btn primary" name="akce" value="pokracovat">▶ Pokračovat</button><?php endif ?>
          <?php if ($poc['chyba']): ?><button class="btn" name="akce" value="znovu">🔁 Zkusit znovu <?= $poc['chyba'] ?> s chybou</button><?php endif ?></form>
        <?php if ((int)$r['sleva_proc'] > 0): $slv = q1('SELECT COUNT(*) AS n, SUM(rezervace_id IS NOT NULL) AS u FROM slevy WHERE rozesilka_id=?', [$r['id']]); ?>
          <p>🏷 <b>Sleva <?= (int)$r['sleva_proc'] ?> %</b> · rozesláno kódů: <?= (int)$slv['n'] ?> · uplatněno: <b><?= (int)$slv['u'] ?></b> · kódy platí <?= (int)$r['sleva_dni'] ?> dní od odeslání</p>
        <?php endif ?>
        <h3>Odeslaný e-mail</h3><iframe class="rz-pre" style="max-width:660px" sandbox="" srcdoc="<?= h(roz_html($r, 'zakaznik@example.cz', roz_sleva_ukazka($r))) ?>"></iframe>
        <h3>Příjemci</h3>
        <div class="rz-list"><?php foreach ($prij as $p): if (!$p['vybran']) continue; ?>
          <label><span><?= ['odeslano' => '✅', 'ceka' => '⏳', 'odesilam' => '⏳', 'chyba' => '⚠️', 'odhlaseno' => '🚫'][$p['stav']] ?? '' ?> <?= h($p['jmeno'] !== '' ? $p['jmeno'] : '—') ?><?= $p['stav'] === 'chyba' ? ' <span class="muted small">· ' . h($p['chyba']) . '</span>' : '' ?></span><span class="em"><?= h($p['email']) ?></span></label>
        <?php endforeach ?></div>
      </section>
      <?php if ($r['stav'] === 'odesila'): ?><script>setTimeout(function(){location.reload()},30000);</script><?php endif ?>
      <?php endif ?>

    <?php else: $vse = q('SELECT * FROM rozesilky ORDER BY id DESC LIMIT 60')->fetchAll(); ?>
      <section class="card"><h2>✉️ Nová rozesílka</h2>
        <p class="muted small">Vyberte, komu a co chcete poslat. V dalším kroku text upravíte, odškrtnete jednotlivé lidi a pošlete si zkoušku. Zákazníkům nic neodejde, dokud nezmáčknete „Odeslat“.</p>
        <form method="post" id="rzNova"><?= csrf_pole() ?><input type="hidden" name="akce" value="nova">
          <?php $pop = roz_poptavky(); $dny = [date('Y-m-d'), date('Y-m-d', strtotime('+1 day'))];
            foreach (array_keys($pop) as $k) if (ctype_digit($k[4])) $dny[] = substr($k, 4);
            $dny = array_values(array_unique($dny)); sort($dny); ?>
          <h3 style="margin:6px 0 4px">📅 Kdo chtěl přijít v určitý den</h3>
          <p class="muted small" style="margin:0 0 8px">Poptávky z webu podle dne, který si zákazník vybral. Hodí se, když máte volná místa. Kdo už má na ten den rezervaci v kalendáři, tady není.</p>
          <p style="margin:0 0 8px;display:flex;flex-wrap:wrap;gap:6px" id="rzRychle">
            <button type="button" class="btn small" data-do="0">Jen dnes</button><button type="button" class="btn small" data-do="1">Dnes a zítra</button><button type="button" class="btn small" data-do="3">Dnes + 3 dny</button><button type="button" class="btn small" data-do="7">Dnes + týden</button><button type="button" class="btn small" data-do="-1">Zrušit výběr dnů</button></p>
          <div class="rz-skup rz-dny"><?php foreach (array_merge(array_map(fn($d) => "den:$d", $dny), ['den:zpet3', 'den:zpet7', 'den:kdykoli']) as $k): $zp = ROZ_DEN_ZPET[substr($k, 4)] ?? 0;
              $lide = $pop[$k] ?? []; $pr = roz_prijemci($k); $bez = count(roz_bez_emailu([$k])); $vyr = count(array_filter($lide, fn($x) => $x['stav'] === 'vyreseno')); ?>
            <label<?= $lide ? '' : ' style="opacity:.55"' ?>><input type="checkbox" name="skupina[]" value="<?= h($k) ?>" data-den="<?= ctype_digit($k[4]) ? (int)round((strtotime(substr($k, 4)) - strtotime('today')) / 86400) : '' ?>" data-e="<?= h(implode(',', array_keys(array_filter($pr, fn($x) => $x['vybran'] ?? 1)))) ?>"<?= $lide ? '' : ' disabled' ?>> <b><?= h($k === 'den:kdykoli' ? 'Napsali „kdykoli“' : ($zp ? ($zp === 7 ? 'Zpětně týden' : "Zpětně $zp dny") : mb_convert_case(mb_substr(roz_den_nazev(substr($k, 4)), 0, 1), MB_CASE_UPPER) . mb_substr(roz_den_nazev(substr($k, 4)), 1))) ?></b> <span class="muted">(<?= count($lide) ?>)</span><br>
              <span class="muted small"><?= !$lide ? 'nikdo' : h(implode(' · ', array_filter(['e-mail: ' . count($pr), $bez ? "jen telefon: $bez" : '', $vyr ? "už vyřízeno: $vyr" : '', $zp ? 'chtěli dřív, nevyřízeno' : '', $k === 'den:kdykoli' ? 'posledních 30 dní' : '']))) ?></span></label>
          <?php endforeach ?></div>
          <h3 style="margin:14px 0 4px">👥 Ostatní skupiny</h3>
          <span class="muted small" style="display:block;margin-bottom:6px">Komu – můžete zaškrtnout víc skupin najednou (kdo je ve více skupinách, dostane e-mail jen jednou)</span>
          <div class="rz-skup"><?php foreach (roz_skupiny() as $k => [$n, $pop]): $pr = roz_prijemci($k); ?>
            <label title="<?= h($pop) ?>"><input type="checkbox" name="skupina[]" value="<?= $k ?>" data-e="<?= h(implode(',', array_keys($pr))) ?>"> <b><?= h($n) ?></b> <span class="muted">(<?= count($pr) ?>)</span><br><span class="muted small"><?= h($pop) ?></span></label>
          <?php endforeach ?></div>
          <p><b>Celkem příjemců: <span id="rzCelkem">0</span></b></p>
          <div class="grid3" style="align-items:end">
          <label>Připravený e-mail<select name="sablona"><?php foreach ($sablony as $s): ?><option value="<?= (int)$s['id'] ?>"<?= str_contains($s['predmet'] . $s['text'], '{den}') ? ' data-den="1"' : '' ?>><?= h($s['nazev']) ?></option><?php endforeach ?><option value="0">– prázdný, napíšu vlastní –</option></select></label>
          <label>&nbsp;<button class="btn primary" style="width:100%">Pokračovat →</button></label>
          </div>
        </form>
        <script>
        (function () {   // průběžný součet: sjednocení adres zaškrtnutých skupin
          var f = document.getElementById('rzNova'), c = document.getElementById('rzCelkem');
          function p() { var s = {}; f.querySelectorAll('input[name="skupina[]"]:checked').forEach(function (i) { (i.dataset.e || '').split(',').forEach(function (e) { if (e) s[e] = 1; }); }); c.textContent = Object.keys(s).length; }
          f.addEventListener('change', p); p();
          // zaškrtnutý den → nabídnout e-mail o volném místě; bez dne zase jiný (dokud si ho člověk nevybere sám)
          var sel = f.querySelector('select[name=sablona]'), den = sel.querySelector('[data-den]'), rucne = false, jiny = sel.querySelector('option:not([data-den])');
          sel.addEventListener('change', function () { rucne = true; });
          function sab() { if (!den || rucne) return; sel.value = (f.querySelector('.rz-dny input:checked') ? den : jiny).value; }
          f.addEventListener('change', function (e) { if (e.target.name === 'skupina[]') sab(); }); sab();
          // rychlá volba: zaškrtne dny od dneška do zvoleného dne; zpětné dny a „kdykoli“ nechá, jak jsou
          document.getElementById('rzRychle').addEventListener('click', function (e) {
            var b = e.target.closest('button'); if (!b) return; var n = +b.dataset.do;
            f.querySelectorAll('.rz-dny input').forEach(function (i) { if (n < 0) i.checked = false; else if (i.dataset.den !== '') i.checked = !i.disabled && +i.dataset.den <= n; });
            f.dispatchEvent(new Event('change')); sab();
          });
          f.addEventListener('submit', function (e) { if (!f.querySelector('input[name="skupina[]"]:checked')) { e.preventDefault(); c.parentNode.insertAdjacentHTML('beforeend', ' <span style="color:#b3261e;font-weight:400">– zaškrtněte aspoň jeden den nebo skupinu</span>'); } });
        })();
        </script>
        <p class="muted small" style="margin-top:10px">Číslo v závorce = kolik lidí ve skupině má e-mail a není odhlášených.</p>
      </section>
      <section class="card"><h2>Rozesílky</h2>
        <?php if ($vse): ?><div style="overflow-x:auto"><table class="tbl rz-tbl"><tr><th>Kdy</th><th>Předmět</th><th>Komu</th><th>Stav</th><th>Odesláno</th></tr>
          <?php foreach ($vse as $x): $pc = roz_pocty((int)$x['id']); ?>
          <tr onclick="location='<?= $zakl ?>&id=<?= (int)$x['id'] ?>'" style="cursor:pointer"><td style="white-space:nowrap"><?= h(datum_cz((string)($x['spusteno'] ?: $x['vytvoreno']))) ?></td>
            <td><a href="<?= $zakl ?>&amp;id=<?= (int)$x['id'] ?>"><?= h($x['predmet'] !== '' ? $x['predmet'] : '(bez předmětu)') ?></a></td>
            <td><?= h(roz_skupina_nazev($x['skupina'])) ?></td><td><?= $stavy[$x['stav']] ?? h($x['stav']) ?></td>
            <td><?= $x['stav'] === 'koncept' ? '—' : $pc['odeslano'] . ' z ' . $pc['vybrano'] . ($pc['chyba'] ? ' · ⚠️ ' . $pc['chyba'] : '') ?></td></tr>
          <?php endforeach ?></table></div>
        <?php else: ?><p class="muted">Zatím žádná rozesílka.</p><?php endif ?>
      </section>
    <?php endif;
    paticka();
}
