<?php
// Dotaz na zapomenutou objednávku poukazu: zákazník má nezaplacenou objednávku a vedle ní jiný, už zaplacený poukaz
// (typicky překlep v e-mailu a nová objednávka). Na e-mail ze ZAPLACENÉHO poukazu odejde dotaz s tlačítky Zrušit / Nechat.
// Odkaz jen otevře stránku; změna se udělá až tlačítkem na ní (odkazy v poště otevírají i antiviry). Automatika: posta_nast „dotaz.auto“.

function dotaz_tabulka(): void
{
    static $ok = false; if ($ok) return; $ok = true;
    db()->exec("CREATE TABLE IF NOT EXISTS poukaz_dotazy (id INTEGER PRIMARY KEY, poukaz_id INTEGER UNIQUE NOT NULL, druhy_id INTEGER NOT NULL, token TEXT UNIQUE NOT NULL,
        email TEXT NOT NULL, email_id INTEGER, poslano TEXT NOT NULL, poslal TEXT NOT NULL DEFAULT '', odpoved TEXT NOT NULL DEFAULT '', odpoved_cas TEXT)");
    // víc zapomenutých objednávek jednoho zákazníka = jeden e-mail; skupina = klíč (token) prvního řádku, ten je i v odkazu
    if (!in_array('skupina', array_column(q('PRAGMA table_info(poukaz_dotazy)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) db()->exec("ALTER TABLE poukaz_dotazy ADD COLUMN skupina TEXT NOT NULL DEFAULT ''");
}

function dotaz_poukaz(int $id): ?array { dotaz_tabulka(); return q1('SELECT * FROM poukaz_dotazy WHERE poukaz_id=?', [$id]) ?: null; }

/** Jen poukazy placené převodem a posílané e-mailem. Vyzvednutí a placení v salonu ne: recepce mohla poukaz vydat a zapomněla to označit. */
function dotaz_vhodny(array $p): bool
{
    return poukaz_platba_prevodem($p) && poukaz_chce_email($p) && trim((string)($p['cislo_tisteny'] ?? '')) === '';
}

/** Zaplacený poukaz téhož zákazníka s použitelným e-mailem (přednost má shoda telefonu, pak e-mail; samotné jméno nestačí), nebo null. */
function dotaz_druhy(array $p): ?array
{
    if ($p['stav'] !== 'objednano' || !dotaz_vhodny($p)) return null;
    $tel = nedor_tel($p['objednal_tel']); $podleMailu = null;
    foreach (array_reverse(nedor_dalsi($p)) as $x) {
        if (!in_array($x['stav'], ['zaplaceno', 'vydano', 'uplatneno'], true)) continue;
        $m = mb_strtolower(trim((string)$x['objednal_email']));
        if (!filter_var($m, FILTER_VALIDATE_EMAIL) || qv('SELECT 1 FROM nedorucene WHERE adresa=? LIMIT 1', [$m])) continue;
        if ($tel !== '' && $tel === nedor_tel($x['objednal_tel'])) return $x;   // nejnovější se stejným telefonem
        if (!$podleMailu && $m === mb_strtolower(trim((string)$p['objednal_email']))) $podleMailu = $x;
    }
    return $podleMailu;
}

/** Nezaplacené objednávky starší než den, na které se ještě nikdo neptal: [[poukaz, zaplacený poukaz], …]. */
function dotaz_kandidati(): array
{
    static $mem = null; if ($mem !== null) return $mem;
    try {
        dotaz_tabulka(); nedor_tabulka(); $o = []; $ods = [];
        if (is_file(__DIR__ . '/odstoupeni.php')) { require_once __DIR__ . '/odstoupeni.php'; $ods = ods_poukazy_id(); }   // odstoupil sám → neptat se
        foreach (q("SELECT * FROM poukazy WHERE stav='objednano' AND vytvoreno<=? AND id NOT IN (SELECT poukaz_id FROM poukaz_dotazy) ORDER BY vytvoreno DESC LIMIT 200", [date('Y-m-d H:i:s', time() - 86400)])->fetchAll(PDO::FETCH_ASSOC) as $p)
            if (!isset($ods[(int)$p['id']]) && ($d = dotaz_druhy($p))) $o[] = [$p, $d];
        return $mem = $o;
    } catch (Throwable $e) { error_log('dotaz: ' . $e->getMessage()); return $mem = []; }
}

function dotaz_url(string $token, string $a = ''): string { return rtrim(cfg()['url'] ?? '', '/') . '/api/poukaz-dotaz?t=' . $token . ($a !== '' ? '&a=' . $a : ''); }
function dotaz_co(array $p): string { return trim((string)($p['sluzba_text'] ?? '')) !== '' ? $p['sluzba_text'] . ' (' . kc((int)$p['hodnota']) . ')' : 'poukaz na částku ' . kc((int)$p['hodnota']); }

/** Co už má zákazník zaplacené (stejný telefon nebo e-mail jako zaplacený poukaz $d), od nejstaršího. */
function dotaz_zaplacene(array $d): array
{
    $t = nedor_tel($d['objednal_tel']); $m = mb_strtolower(trim((string)$d['objednal_email']));
    return array_values(array_filter(q("SELECT * FROM poukazy WHERE stav IN ('zaplaceno','vydano','uplatneno') AND zdroj<>'vzor' AND COALESCE(platba,'')<>'darek' ORDER BY vytvoreno")->fetchAll(PDO::FETCH_ASSOC),
        fn($x) => (int)$x['id'] === (int)$d['id'] || ($t !== '' && nedor_tel($x['objednal_tel']) === $t) || ($m !== '' && mb_strtolower(trim((string)$x['objednal_email'])) === $m)));
}
function dotaz_radek(array $p): string { return 'č. ' . poukaz_cislo_obj($p) . ' ze dne ' . date('j. n. Y', strtotime($p['vytvoreno'])) . ' – ' . dotaz_co($p) . ($p['stav'] === 'uplatneno' ? ', už využitý' : ''); }

/** E-mail: [předmět, text, html]. $ps = všechny zapomenuté objednávky zákazníka, $d = jeho zaplacený poukaz. */
function dotaz_email(array $ps, array $d, string $token): array
{
    $vic = count($ps) > 1; $c = poukaz_cislo_obj($ps[0]); $za = array_map('dotaz_radek', dotaz_zaplacene($d)); $rad = array_map('dotaz_radek', $ps);
    $u1 = 'Dobrý den,'; $u2 = 'děkujeme za vaši objednávku dárkového poukazu. Prosíme jen o dořešení ' . ($vic ? 'objednávek, které zůstaly nezaplacené' : 'jedné objednávky, která zůstala nezaplacená') . '.';
    $n1 = count($za) > 1 ? 'Tyto objednávky už máte zaplacené:' : 'Tuto objednávku už máte zaplacenou:'; $n2 = $vic ? 'Tyto zbývá dořešit (nezaplacené):' : 'Tuto zbývá dořešit (nezaplacená):';
    $ot = $vic ? 'Nejspíš vznikly omylem, když jste objednávali znovu. Můžeme je zrušit?' : 'Nejspíš vznikla omylem, když jste objednávali znovu. Můžeme ji zrušit?';
    $do = function_exists('storno_do') ? array_filter(array_map('storno_do', $ps)) : [];
    $kon = 'Zaplacených poukazů se to netýká, ty platí dál beze změny.' . (count($do) === count($ps) ? ' Když neodpovíte a nezaplatíte, ' . ($vic ? 'nezaplacené objednávky se samy zruší.' : 'nezaplacená objednávka se po ' . storno_datum(max($do)) . ' sama zruší.') : '');
    $b1 = $vic ? 'Zrušit všechny nezaplacené' : "Zrušit objednávku č. $c"; $b2 = $vic ? 'Některou si chci nechat' : 'Chci si ji nechat a zaplatit';
    $text = "$u1\n\n$u2\n\n$n1\n- " . implode("\n- ", $za) . "\n\n$n2\n- " . implode("\n- ", $rad) . "\n\n$ot\n\n$b1:\n" . dotaz_url($token, 'zrusit') . "\n\n$b2:\n" . dotaz_url($token, 'nechat') . "\n\n$kon\n\nDěkujeme.\nThajské masáže Most\nSNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz\nwww.thaimost.cz\n";
    $blok = fn(string $n, array $l, string $zn, string $bg, string $f) => '<span style="display:block;background:' . $bg . ';border-radius:10px;padding:12px 16px"><b style="color:' . $f . '">' . h($n) . '</b><br>' . implode('<br>', array_map(fn($x) => $zn . ' ' . h($x), $l)) . '</span>';
    $od = [h($u1), h($u2), $blok($n1, $za, '✅', '#e7f3ec', '#1f6b45'), $blok($n2, $rad, '⏳', '#fff3dc', '#8a5200'), h($ot)];
    $tl = fn(string $t, string $u, string $bg, string $f) => '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 12px"><tr><td style="background:' . $bg . ';border:1px solid #b07a3b;border-radius:10px"><a href="' . h($u) . '" style="display:inline-block;padding:13px 26px;color:' . $f . ';font-size:16px;font-weight:bold;text-decoration:none;font-family:Arial,Helvetica,sans-serif">' . h($t) . '</a></td></tr></table>';
    $html = '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Thai Most</title></head><body style="margin:0;padding:0;background:#f3ece2;font-family:Arial,Helvetica,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3ece2"><tr><td align="center" style="padding:24px 12px"><table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#fff;border-radius:14px;overflow:hidden">'
        . '<tr><td align="center" style="background:#3b2a1a;padding:18px 24px"><div style="font-family:Georgia,serif;font-size:26px;color:#e8c98a;letter-spacing:1px">Thai Most</div><div style="font-size:11px;color:#cdb893;letter-spacing:3px;text-transform:uppercase;margin-top:3px">thajské masáže Most</div></td></tr>'
        . '<tr><td style="padding:28px 30px 14px">' . implode('', array_map(fn($x) => '<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#3b2a1a">' . $x . '</p>', $od))
        . $tl($b1, dotaz_url($token, 'zrusit'), '#b07a3b', '#ffffff') . $tl($b2, dotaz_url($token, 'nechat'), '#ffffff', '#8a5a22')
        . '<p style="margin:12px 0 16px;font-size:14px;line-height:1.6;color:#7a6a58">' . h($kon) . '</p></td></tr>'
        . '<tr><td align="center" style="padding:16px 30px 24px;font-size:13px;line-height:1.6;color:#7a6a58;border-top:1px solid #eadfce"><b style="color:#3b2a1a">Thajské masáže Most</b><br>SNP 2654/26, 434 01 Most<br>+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz</td></tr></table></td></tr></table></body></html>';
    return [$vic ? 'Thai Most – potřebujete ještě další nezaplacené objednávky?' : "Thai Most – potřebujete ještě objednávku č. $c?", $text, $html];
}

/** Pošle dotaz k poukazu a rovnou i ke všem dalším zapomenutým objednávkám na stejný e-mail (jeden e-mail, ke každé objednávce jen jednou). Vrací chybu nebo null. */
function dotaz_posli(int $id, string $kdo): ?string
{
    dotaz_tabulka(); nedor_tabulka();
    $p = q1('SELECT * FROM poukazy WHERE id=?', [$id]);
    if (!$p || $p['stav'] !== 'objednano') return 'Objednávka už nečeká na platbu.';
    if (dotaz_poukaz($id)) return 'Dotaz už byl poslaný.';
    if (!($d = dotaz_druhy($p))) return 'Zákazník nemá jiný zaplacený poukaz s platným e-mailem.';
    $komu = trim($d['objednal_email']); $ps = [$id => $p];
    foreach (dotaz_kandidati() as [$x, $y]) if (mb_strtolower(trim($y['objednal_email'])) === mb_strtolower($komu)) $ps[$x['id']] ??= $x;
    $d = q1('SELECT * FROM poukazy WHERE id=?', [$d['id']]); $sk = bin2hex(random_bytes(16)); $jde = [];
    // nejdřív zapsat (UNIQUE poukaz_id), ať dva souběžné běhy nepošlou dotaz dvakrát
    foreach ($ps as $x) {
        $tok = $jde ? bin2hex(random_bytes(16)) : $sk;
        if (q("INSERT OR IGNORE INTO poukaz_dotazy(poukaz_id,druhy_id,token,skupina,email,poslano,poslal) SELECT ?,?,?,?,?,?,? WHERE EXISTS (SELECT 1 FROM poukazy WHERE id=? AND stav='objednano')", [$x['id'], $d['id'], $tok, $sk, $komu, nyni(), $kdo, $x['id']])->rowCount() > 0) $jde[] = $x;
    }
    if (!$jde) return 'Dotaz už byl poslaný.';
    [$pr, $t, $html] = dotaz_email($jde, $d, $sk);
    $eid = posli_email($komu, $pr, $t, ['nazev' => '__html__', 'mime' => 'text/html', 'obsah' => $html]);
    if (qv('SELECT stav FROM emaily WHERE id=?', [$eid]) !== 'odeslano') {
        q('DELETE FROM poukaz_dotazy WHERE skupina=?', [$sk]);
        q("DELETE FROM emaily WHERE id=? AND stav<>'odeslano'", [$eid]);   // jinak by z fronty později odešel odkaz, který už neplatí
        return 'E-mail se nepodařilo odeslat, zkuste to znovu.';
    }
    q('UPDATE poukaz_dotazy SET email_id=? WHERE skupina=?', [$eid, $sk]);
    foreach ($jde as $x) zapis_log('poukaz_dotaz', $x['kod'] . ' dotaz na zrušení → ' . $komu, $kdo);
    return null;
}

/** Na pozadí po kontrole vrácených e-mailů: jen se zapnutou automatikou, 8–20 h, nejvýš 5 najednou. */
function dotaz_tik(): void
{
    if (posta_n('dotaz.auto', '0') !== '1' || (int)date('G') < 8 || (int)date('G') >= 20) return;
    $n = 0;
    foreach (dotaz_kandidati() as [$p]) {
        if (dotaz_poukaz((int)$p['id'])) continue;   // už šel ve společném e-mailu
        if ($e = dotaz_posli((int)$p['id'], 'systém')) error_log("dotaz $p[kod]: $e");
        if (++$n >= 5) break;
    }
}

/** Veřejná stránka z e-mailu (/api/poukaz-dotaz?t=…): GET jen ukáže objednávku, POST provede volbu. */
function dotaz_stranka(): void
{
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
    $token = (string)($_GET['t'] ?? ''); $a = (string)($_POST['a'] ?? '');
    dotaz_tabulka();
    $q = preg_match('~^[a-f0-9]{32}$~', $token) ? q1('SELECT * FROM poukaz_dotazy WHERE token=?', [$token]) : null;
    $nacti = fn() => $q ? q("SELECT d.id AS did, d.odpoved, d.email AS demail, p.* FROM poukaz_dotazy d JOIN poukazy p ON p.id=d.poukaz_id WHERE d.skupina=? ORDER BY p.vytvoreno", [$q['skupina'] ?: $q['token']])->fetchAll(PDO::FETCH_ASSOC) : [];
    $ps = $nacti(); $jen = (int)($_POST['id'] ?? 0);
    $tel = '<p class="m">Potřebujete poradit? Zavolejte nám na <a href="tel:+420778429329">778 429 329</a>.</p>';
    if (!$ps) { http_response_code(404); $h = '<h1>Odkaz neplatí</h1><p>Tenhle odkaz jsme nenašli.</p>' . $tel; }
    else {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            foreach ($ps as $p) {
                if ($p['stav'] !== 'objednano' || !dotaz_vhodny($p) || ($jen && $jen !== (int)$p['id'])) continue;
                if ($a === 'zrusit') {
                    if (!$jen && $p['odpoved'] === 'nechat') continue;   // „zrušit všechny“ nesahá na tu, kterou si zákazník nechal
                    if (!q("UPDATE poukazy SET stav='zruseno', poznamka=TRIM(COALESCE(poznamka,'') || ' ' || ?) WHERE id=? AND stav='objednano'", ['Zrušil zákazník přes odkaz v e-mailu ' . date('j. n. Y H:i') . '.', $p['id']])->rowCount()) continue;
                    q("UPDATE poukaz_dotazy SET odpoved='zrusit', odpoved_cas=? WHERE id=?", [nyni(), $p['did']]);
                    zapis_log('poukaz_stav', $p['kod'] . ' zruseno', 'zákazník (e-mail)');
                } elseif ($a === 'nechat' && $jen && $p['odpoved'] === '') {
                    if (!q("UPDATE poukaz_dotazy SET odpoved='nechat', odpoved_cas=? WHERE id=? AND odpoved=''", [nyni(), $p['did']])->rowCount()) continue;
                    q('UPDATE poukazy SET objednal_email=? WHERE id=?', [$p['demail'], $p['id']]);   // poukaz pak přijde na adresu, která funguje
                    zapis_log('poukaz_upraven', "$p[kod] zákazník si objednávku nechává, e-mail → $p[demail]", 'zákazník (e-mail)');
                    poukaz_email_objednavka((int)$p['id']);
                }
            }
            $ps = $nacti();
        }
        $ucet = salon_ucet(); $ceka = array_filter($ps, fn($p) => $p['stav'] === 'objednano' && $p['odpoved'] !== 'nechat' && dotaz_vhodny($p));
        $tl = fn(string $a, int $id, string $t, string $c) => '<form method="post"><input type="hidden" name="a" value="' . $a . '"><input type="hidden" name="id" value="' . $id . '"><button class="' . $c . '">' . $t . '</button></form>';
        $h = $ceka ? '<h1>' . (count($ps) > 1 ? 'Nezaplacené objednávky' : 'Nezaplacená objednávka') . '</h1>' : '<h1>Hotovo, děkujeme</h1>';
        if (count($ceka) > 1) $h .= $tl('zrusit', 0, 'Zrušit všechny (' . count($ceka) . ')', 'p') . '<p class="m">Nebo vyberte jednotlivě:</p>';
        if ($dp = q1('SELECT * FROM poukazy WHERE id=?', [$q['druhy_id']])) $h = '<div class="za"><b>Už máte zaplaceno:</b><br>' . implode('<br>', array_map(fn($x) => '✅ ' . h(dotaz_radek($x)), dotaz_zaplacene($dp))) . '</div>' . $h;
        foreach ($ps as $p) {
            $c = h(poukaz_cislo_obj($p)); $id = (int)$p['id'];
            $h .= '<section><b>Objednávka č. ' . $c . '</b><br>' . h(dotaz_co($p)) . '<br>objednáno ' . date('j. n. Y', strtotime($p['vytvoreno']));
            if ($p['stav'] === 'zruseno') $h .= '<p class="ok">✓ Zrušená, nic neplaťte.</p>';
            elseif ($p['stav'] !== 'objednano') $h .= '<p class="ok">✓ Už zaplacená, zrušit ji tady nejde.</p>';
            elseif (!dotaz_vhodny($p)) $h .= '<p>Poukaz na vyzvednutí v salonu. Pokud ho už máte, je vše v pořádku a nic nedělejte. Chcete-li ho zrušit, zavolejte nám na <a href="tel:+420778429329">778 429 329</a>.</p>';
            elseif ($p['odpoved'] === 'nechat') $h .= '<p class="ok">✓ Zůstává. Údaje k platbě jsme vám poslali na ' . h($p['demail']) . '.</p>' . ($ucet !== '' ? '<p>Účet: <b>' . h($ucet) . '</b><br>Částka: <b>' . h(kc((int)$p['hodnota'])) . "</b><br>Variabilní symbol: <b>$c</b></p>" : '') . $tl('zrusit', $id, 'Přece jen zrušit', 's');
            else $h .= $tl('zrusit', $id, 'Zrušit objednávku', count($ceka) > 1 ? 's' : 'p') . $tl('nechat', $id, 'Chci si ji nechat a zaplatit', 's');
            $h .= '</section>';
        }
        $h .= '<p class="m">Zaplacených poukazů se to netýká, ty platí dál.</p>' . $tel;
    }
    echo '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Thai Most – objednávka poukazu</title><style>body{margin:0;background:#f3ece2;font:17px/1.6 Arial,Helvetica,sans-serif;color:#3b2a1a}main{max-width:480px;margin:32px auto;background:#fff;border-radius:14px;overflow:hidden}header{background:#3b2a1a;color:#e8c98a;text-align:center;font:26px Georgia,serif;padding:18px}div{padding:22px 26px}h1{font-size:22px;line-height:1.3;margin:0 0 12px}button{width:100%;min-height:52px;font:bold 17px Arial;border-radius:10px;border:1px solid #b07a3b;margin:6px 0;cursor:pointer}.p{background:#9a6a2f;color:#fff}.s{background:#fff;color:#8a5a22}main .za{background:#e7f3ec;border-radius:10px;padding:12px 16px;margin-bottom:18px;font-size:15px}section{border-top:1px solid #eadfce;padding:14px 0}.ok{color:#1f6b45;font-weight:bold;margin:8px 0}.m{font-size:14px;color:#6b5c4b}a{color:#8a5a22}</style></head><body><main><header>Thai Most</header><div>' . $h . '</div></main></body></html>';
    exit;
}

/** Akce ze seznamu poukazů / stránky poukazu. */
function dotaz_akce(array $u): void
{
    $a = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['akce'] ?? '') : '';
    if (!in_array($a, ['dotaz_auto', 'dotaz_posli'], true)) return;
    over_csrf();
    if ($a === 'dotaz_auto' && smi_upravit_tym($u)) {
        $z = ($_POST['zap'] ?? '') === '1' ? '1' : '0'; posta_uloz('dotaz.auto', $z); zapis_log('dotaz_auto', $z === '1' ? 'zapnuto' : 'vypnuto');
        flash($z === '1' ? 'Dotazy na zapomenuté objednávky se budou posílat samy.' : 'Automatické dotazy jsou vypnuté.'); presmeruj('/?r=poukazy&f=objednano');
    }
    if ($a === 'dotaz_posli') {
        $e = dotaz_posli((int)($_POST['id'] ?? 0), kdo()); flash($e ?? 'Dotaz odeslán. Když ho zákazník potvrdí, objednávka se zruší sama.', $e ? 'err' : 'ok');
        presmeruj('/?r=poukaz&id=' . (int)($_POST['id'] ?? 0));
    }
}

/** Stav dotazu / tlačítko k jednomu poukazu. */
function dotaz_html(array $p): string
{
    if ($p['stav'] !== 'objednano') return '';
    if (!dotaz_vhodny($p)) return '';
    if ($q = dotaz_poukaz((int)$p['id'])) return '<p class="small" style="margin:6px 0"><b>' . ($q['odpoved'] === 'nechat' ? '💬 Zákazník si objednávku nechává (' . date('j. n. H:i', strtotime($q['odpoved_cas'])) . ')' : '✉ Dotaz na zrušení poslán ' . date('j. n. H:i', strtotime($q['poslano'])) . ' na ' . h($q['email']) . ', čeká na odpověď') . '</b></p>';
    if (!($d = dotaz_druhy($p))) return '';
    return '<form method="post" action="/?r=poukazy" style="margin:8px 0">' . csrf_pole() . '<input type="hidden" name="akce" value="dotaz_posli"><input type="hidden" name="id" value="' . (int)$p['id'] . '"><button class="btn" data-confirm="Poslat zákazníkovi na ' . h($d['objednal_email']) . ' dotaz, jestli objednávku zrušit?">✉ Zeptat se zákazníka, jestli zrušit</button></form>';
}

/** Rámeček v „čekají na platbu“: zapomenuté objednávky a přepínač automatiky. */
function dotaz_prehled(array $u): string
{
    $k = dotaz_kandidati(); $auto = posta_n('dotaz.auto', '0') === '1';
    $o = '<section class="card"><h2>🔁 Zapomenuté objednávky (' . count($k) . ')</h2><p class="muted small">Nezaplacené objednávky placené převodem, u kterých má stejný zákazník jiný poukaz už zaplacený. Poukazy na vyzvednutí v salonu tu nejsou, ty mohla recepce jen zapomenout označit. Na e-mail ze zaplaceného poukazu odejde dotaz s tlačítkem na zrušení, vždy jen jednou.</p>';
    foreach ($k as [$p, $d]) $o .= '<div style="border-top:1px solid var(--bd);padding:8px 0"><a href="/?r=poukaz&amp;id=' . (int)$p['id'] . '"><b>' . h($p['objednal_jmeno'] ?: $p['kod']) . '</b></a> · č. ' . h(poukaz_cislo_obj($p)) . ' · ' . h(kc((int)$p['hodnota'])) . ' · ' . h(nedor_stari($p['vytvoreno'])) . '<br><span class="small">zaplaceno: <a href="/?r=poukaz&amp;id=' . (int)$d['id'] . '">' . h($d['kod']) . '</a> · ' . h($d['objednal_email']) . '</span>' . dotaz_html($p) . '</div>';
    if (smi_upravit_tym($u)) $o .= '<form method="post" action="/?r=poukazy" style="border-top:1px solid var(--bd);padding-top:10px">' . csrf_pole() . '<input type="hidden" name="akce" value="dotaz_auto"><input type="hidden" name="zap" value="' . ($auto ? '0' : '1') . '"><b>Posílat automaticky: ' . ($auto ? '✅ zapnuto' : 'vypnuto') . '</b> <button class="btn">' . ($auto ? 'Vypnout' : 'Zapnout') . '</button></form>';
    return $o . '</section>';
}

/** Omluva za dotaz poslaný omylem k poukazům na vyzvednutí v salonu: objednávky zrušené přes odkaz se vrátí do původního stavu a odejde jeden e-mail.
 *  Spouští se souborem data/dotaz-omluva.req, ke každé skupině jen jednou (odpoved='omyl'). */
function dotaz_omluva_spust(): void
{
    $dir = dirname(cfg()['db_path']); if (!is_file("$dir/dotaz-omluva.req")) return;
    @unlink("$dir/dotaz-omluva.req"); if (is_file("$dir/dotaz-omluva.req")) return;   // nejde smazat = neposílat dokola
    dotaz_tabulka(); $sk = []; $v = [];
    foreach (q("SELECT d.id AS did, d.skupina, d.email AS demail, d.odpoved, p.* FROM poukaz_dotazy d JOIN poukazy p ON p.id=d.poukaz_id WHERE d.odpoved<>'omyl' ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC) as $p)
        if (!dotaz_vhodny($p)) $sk[$p['skupina']][] = $p;
    foreach ($sk as $k => $ps) {
        foreach ($ps as $p) {
            if ($p['stav'] === 'zruseno' && $p['odpoved'] === 'zrusit') {
                q("UPDATE poukazy SET stav='objednano', poznamka=TRIM(poznamka || ' ' || ?) WHERE id=? AND stav='zruseno'", ['Dotaz na zrušení odešel omylem (vyzvednutí v salonu), vráceno do původního stavu ' . date('j. n. Y') . '.', $p['id']]);
                zapis_log('poukaz_stav', $p['kod'] . ' objednano', 'Claude na pokyn vedení');
            }
            q("UPDATE poukaz_dotazy SET odpoved='omyl', odpoved_cas=? WHERE id=?", [nyni(), $p['did']]);
        }
        $c = array_map('poukaz_cislo_obj', $ps); $cis = count($c) > 1 ? 'objednávkách č. ' . implode(', ', array_slice($c, 0, -1)) . ' a ' . end($c) : 'objednávce č. ' . $c[0];
        $t = "Dobrý den,\n\nomlouváme se za náš předchozí e-mail o nezaplacených $cis. Odešel vám omylem, protože šlo o poukazy na vyzvednutí v salonu.\n\n"
            . "Pokud jste si je u nás vyzvedli a zaplatili, platí dál beze změny a nemusíte nic dělat, i když jste v e-mailu potvrdili jejich zrušení. Pokud jste si je nevyzvedli a už je nechcete, také není potřeba nic řešit.\n\n"
            . "S čímkoli vám rádi pomůžeme na 778 429 329.\n\nDěkujeme za pochopení a přejeme krásné Vánoce.\nThajské masáže Most\nSNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n";
        $e = q1('SELECT id, komu, stav, chyba, text FROM emaily WHERE id=?', [posli_email($ps[0]['demail'], 'Thai Most – omluva za e-mail o nezaplacených objednávkách', $t)]);
        zapis_log('poukaz_dotaz_omluva', implode(', ', array_column($ps, 'kod')) . ' → ' . $ps[0]['demail'], 'Claude na pokyn vedení');
        $v[] = ['email' => $e, 'poukazy' => array_map(fn($p) => q1('SELECT kod, stav FROM poukazy WHERE id=?', [$p['id']]), $ps)];
    }
    @file_put_contents("$dir/dotaz-omluva.json", json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

/** Výpis pro kontrolu: data/dotaz.req → dotaz.json (nic neposílá). {"auto":1} v .req zapne automatiku. */
function dotaz_spust(): void
{
    $dir = dirname(cfg()['db_path']); if (!is_file("$dir/dotaz.req")) return;
    $z = json_decode((string)@file_get_contents("$dir/dotaz.req"), true); @unlink("$dir/dotaz.req");
    if (isset($z['auto'])) { posta_uloz('dotaz.auto', $z['auto'] ? '1' : '0'); zapis_log('dotaz_auto', $z['auto'] ? 'zapnuto' : 'vypnuto', 'Claude na pokyn vedení'); if ($z['auto']) dotaz_tik(); }
    dotaz_tabulka();
    @file_put_contents("$dir/dotaz.json", json_encode(['cas' => nyni(), 'auto' => posta_n('dotaz.auto', '0'), 'url' => cfg()['url'] ?? '',
        'kandidati' => array_map(fn($x) => ['kod' => $x[0]['kod'], 'vs' => $x[0]['vs'], 'jmeno' => $x[0]['objednal_jmeno'], 'hodnota' => $x[0]['hodnota'], 'z' => $x[0]['vytvoreno'], 'zaplaceny' => $x[1]], dotaz_kandidati()),
        'zpusob' => q("SELECT id, kod, vs, objednal_jmeno, objednal_tel, stav, platba, prevzeti, cislo_tisteny, zdroj, hodnota, sluzba_text, vytvoreno, poznamka FROM poukazy WHERE stav='objednano' OR id IN (SELECT poukaz_id FROM poukaz_dotazy) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
        'dotazy' => q('SELECT d.poukaz_id, p.kod, p.stav, d.email, d.poslano, d.poslal, d.odpoved, d.odpoved_cas FROM poukaz_dotazy d JOIN poukazy p ON p.id=d.poukaz_id')->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
