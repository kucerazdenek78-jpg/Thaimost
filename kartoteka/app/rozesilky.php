<?php
// Správa → Rozesílky: hromadné e-maily zákazníkům (volná místa, pozvánka, přání, poděkování …).
// - příjemci z kartotéky: zákazníci s e-mailem a objednatelé poukazů; výběr skupiny + odškrtnutí jednotlivců,
// - připravené e-maily (šablony), které jde upravit a doplnit vlastní,
// - každý e-mail má na konci odkaz na odhlášení (/api/odhlasit); odhlášeným se už nic neposílá,
// - odesílá se postupně na pozadí (pár e-mailů za minutu, strop za hodinu), aby poštovní server rozesílku neodmítl.
// Adresa: /?r=nastaveni&sekce=rozesilky (admin a hlavní pracovník). Tabulky se zakládají samy při prvním otevření.

const ROZ_DAVKA = 5;            // kolik e-mailů se pošle při jednom průchodu (nejvýš jednou za minutu)
const ROZ_ZA_HODINU = 120;      // výchozí strop za hodinu (jde změnit na stránce)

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
    if (!(int)$pdo->query('SELECT COUNT(*) FROM rozesilky_sablony')->fetchColumn()) {
        $ins = $pdo->prepare('INSERT INTO rozesilky_sablony(nazev,predmet,text,poradi) VALUES(?,?,?,?)');
        foreach (roz_vychozi_sablony() as $i => [$n, $p, $t]) $ins->execute([$n, $p, $t, $i + 1]);
    }
}

function roz_vychozi_sablony(): array
{
    return [
        ['Volná místa na masáže', 'Thai Most – tento týden máme volné termíny',
            "Dobrý den,\n\ntento týden se nám uvolnilo několik termínů na masáže. Pokud jste se k nám chystali, je teď dobrá chvíle.\n\nTermín si domluvíte na telefonu +420 778 429 329 nebo přes web www.thaimost.cz.\n\nTěšíme se na Vás.\nVaše Thai Most"],
        ['Dopřejte si odpočinek', 'Nechcete si odpočinout? Objednejte si masáž',
            "Dobrý den,\n\nuž je to nějaký čas, co jste u nás byli. Bolí záda, šíje, nebo si jen potřebujete na hodinu odpočinout?\n\nPřijďte na tradiční thajskou masáž, olejovou masáž nebo masáž zad a šíje. Termín si domluvíte na telefonu +420 778 429 329 nebo přes web www.thaimost.cz.\n\nTěšíme se na Vás.\nVaše Thai Most"],
        ['Dárkové poukazy', 'Tip na dárek: poukaz na thajskou masáž',
            "Dobrý den,\n\nhledáte dárek, který opravdu potěší? Dárkový poukaz na masáž objednáte během chvilky na www.thaimost.cz – přijde Vám e-mailem k vytištění, nebo si ho vyzvednete u nás v salonu.\n\nPoukaz může být na konkrétní masáž, nebo na částku podle Vašeho výběru.\n\nS pozdravem\nVaše Thai Most"],
        ['Vánoční přání', 'Krásné Vánoce přeje Thai Most',
            "Dobrý den,\n\nděkujeme, že jste s námi byli i letos. Přejeme Vám klidné a pohodové Vánoce v kruhu blízkých a hodně zdraví.\n\nTěšíme se na Vás zase po svátcích.\nVaše Thai Most"],
        ['Přání do nového roku', 'Šťastný nový rok přeje Thai Most',
            "Dobrý den,\n\ndo nového roku Vám přejeme hlavně zdraví, pohodu a čas na sebe. Budeme rádi, když ho kousek strávíte u nás.\n\nDěkujeme za Vaši přízeň.\nVaše Thai Most"],
        ['Poděkování', 'Děkujeme, že k nám chodíte',
            "Dobrý den,\n\nchceme Vám poděkovat za Vaši návštěvu a důvěru. Vážíme si každého, kdo se k nám vrací.\n\nKdybyste měli chuť napsat nám pár slov, co se Vám líbilo nebo co můžeme zlepšit, stačí odpovědět na tento e-mail.\n\nS díky\nVaše Thai Most"],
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
function roz_text(string $text, string $email): string
{
    return rtrim($text) . "\n\n--\nThajské masáže Most · SNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n\n"
        . "Tento e-mail jste dostali, protože jste naším zákazníkem. Nechcete-li od nás další e-maily dostávat, odhlaste se zde:\n" . roz_odkaz_odhlaseni($email) . "\n";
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
    foreach (q("SELECT p.*, r.predmet, r.text FROM rozesilky_prijemci p JOIN rozesilky r ON r.id=p.rozesilka_id
                WHERE r.stav='odesila' AND p.vybran=1 AND p.stav='ceka' ORDER BY p.id LIMIT " . (int)$max)->fetchAll() as $p) {
        if (q1('SELECT 1 FROM rozesilky_odhlaseni WHERE email=?', [mb_strtolower($p['email'])])) { q("UPDATE rozesilky_prijemci SET stav='odhlaseno' WHERE id=?", [$p['id']]); continue; }
        q("UPDATE rozesilky_prijemci SET stav='odesilam' WHERE id=? AND stav='ceka'", [$p['id']]);   // pojistka proti dvojímu odeslání při souběhu
        $eid = posli_email($p['email'], $p['predmet'], roz_text($p['text'], $p['email']));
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

/** Průběžné odesílání: volá se při každém načtení stránky, pošle dávku nejvýš jednou za minutu, až po odeslání odpovědi. */
function roz_tik(): void
{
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
        $sk = isset(roz_skupiny()[$_POST['skupina'] ?? '']) ? (string)$_POST['skupina'] : 'vsichni';
        $s = q1('SELECT * FROM rozesilky_sablony WHERE id=?', [(int)($_POST['sablona'] ?? 0)]);
        q('INSERT INTO rozesilky(predmet,text,skupina,vytvoril) VALUES(?,?,?,?)', [$s['predmet'] ?? '', $s['text'] ?? "Dobrý den,\n\n\n\nVaše Thai Most", $sk, kdo()]);
        $rid = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT OR IGNORE INTO rozesilky_prijemci(rozesilka_id,email,jmeno,puvod) VALUES(?,?,?,?)');
        foreach (roz_prijemci($sk) as $p) $ins->execute([$rid, $p['email'], $p['jmeno'], $p['puvod']]);
        presmeruj("$zpet&id=$rid");
    }
    if ($r && in_array($a, ['uloz', 'zkouska', 'odeslat'], true) && $r['stav'] === 'koncept') {
        $predmet = trim(preg_replace('~\s+~u', ' ', (string)($_POST['predmet'] ?? '')));
        $text = trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? '')));
        q('UPDATE rozesilky SET predmet=?, text=? WHERE id=?', [mb_substr($predmet, 0, 150), mb_substr($text, 0, 5000), $id]);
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
                $eid = posli_email($adr, 'ZKOUŠKA: ' . $predmet, roz_text($text, $adr));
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
        elseif ($sid) { q('UPDATE rozesilky_sablony SET nazev=?, predmet=?, text=? WHERE id=?', [...$d, $sid]); flash('Uloženo.'); }
        else { q('INSERT INTO rozesilky_sablony(nazev,predmet,text,poradi) VALUES(?,?,?,(SELECT COALESCE(MAX(poradi),0)+1 FROM rozesilky_sablony))', $d); flash('Připravený e-mail přidán.'); }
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
      <section class="card"><h2>✏️ Nová rozesílka – <?= h(roz_skupiny()[$r['skupina']][0] ?? $r['skupina']) ?></h2>
        <label>Předmět e-mailu<input name="predmet" value="<?= h($r['predmet']) ?>" maxlength="150" required></label>
        <label>Text e-mailu<textarea class="rz" name="text" required><?= h($r['text']) ?></textarea></label>
        <p class="muted small">Na konec se sama přidá patička: kontakt na salon a odkaz, kterým se příjemce může odhlásit. Odesílá se z adresy salonu (Správa → Pošta, komunikace se zákazníky).</p>
        <button class="btn" name="akce" value="uloz">Uložit</button>
        <button class="btn" name="akce" value="zkouska">📨 Poslat zkoušku na adresu salonu</button>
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
        <h3>Text</h3><div class="rz-nahled"><?= h(roz_text($r['text'], 'zakaznik@example.cz')) ?></div>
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
        <form method="post" class="grid3" style="align-items:end"><?= csrf_pole() ?><input type="hidden" name="akce" value="nova">
          <label>Komu<select name="skupina"><?php foreach (roz_skupiny() as $k => [$n, $pop]): ?><option value="<?= $k ?>"><?= h($n) ?> (<?= count(roz_prijemci($k)) ?>)</option><?php endforeach ?></select></label>
          <label>Připravený e-mail<select name="sablona"><?php foreach ($sablony as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['nazev']) ?></option><?php endforeach ?><option value="0">– prázdný, napíšu vlastní –</option></select></label>
          <label>&nbsp;<button class="btn primary" style="width:100%">Pokračovat →</button></label>
        </form>
        <p class="muted small" style="margin-top:10px">Číslo v závorce = kolik lidí ve skupině má e-mail a není odhlášených.</p>
      </section>
      <section class="card"><h2>Rozesílky</h2>
        <?php if ($vse): ?><div style="overflow-x:auto"><table class="tbl rz-tbl"><tr><th>Kdy</th><th>Předmět</th><th>Komu</th><th>Stav</th><th>Odesláno</th></tr>
          <?php foreach ($vse as $x): $pc = roz_pocty((int)$x['id']); ?>
          <tr onclick="location='<?= $zakl ?>&id=<?= (int)$x['id'] ?>'" style="cursor:pointer"><td style="white-space:nowrap"><?= h(datum_cz((string)($x['spusteno'] ?: $x['vytvoreno']))) ?></td>
            <td><a href="<?= $zakl ?>&amp;id=<?= (int)$x['id'] ?>"><?= h($x['predmet'] !== '' ? $x['predmet'] : '(bez předmětu)') ?></a></td>
            <td><?= h(roz_skupiny()[$x['skupina']][0] ?? $x['skupina']) ?></td><td><?= $stavy[$x['stav']] ?? h($x['stav']) ?></td>
            <td><?= $x['stav'] === 'koncept' ? '—' : $pc['odeslano'] . ' z ' . $pc['vybrano'] . ($pc['chyba'] ? ' · ⚠️ ' . $pc['chyba'] : '') ?></td></tr>
          <?php endforeach ?></table></div>
        <?php else: ?><p class="muted">Zatím žádná rozesílka.</p><?php endif ?>
      </section>
    <?php endif;
    paticka();
}
