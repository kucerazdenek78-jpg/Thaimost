<?php
// Odstoupení od smlouvy online (§ 1830a občanského zákoníku, účinnost 1. 1. 2027): zákazník na webu thaimost.cz vyplní
// formulář a potvrdí ho tlačítkem „Potvrdit odstoupení od smlouvy“. Tady se prohlášení uloží, zákazníkovi odejde
// potvrzení přijetí e-mailem (obsah + čas) a salon dostane upozornění. Jasnou nezaplacenou objednávku zruší po 2 hodinách
// systém sám (ods_tik), vrácení platby a zrušení zaplaceného poukazu řeší recepce ručně.

function ods_tabulka(): void
{
    static $ok = false; if ($ok) return; $ok = true;
    db()->exec("CREATE TABLE IF NOT EXISTS odstoupeni (
        id INTEGER PRIMARY KEY, cas TEXT NOT NULL, jmeno TEXT NOT NULL, email TEXT NOT NULL, cislo TEXT NOT NULL, poznamka TEXT NOT NULL DEFAULT '',
        poukaz_id INTEGER, ip TEXT NOT NULL DEFAULT '', stav TEXT NOT NULL DEFAULT 'nove', vyrizeno TEXT, vyridil TEXT NOT NULL DEFAULT ''
    )");
}

/** POST /api/odstoupeni {jmeno, email, cislo, poznamka?, potvrzeno} – prohlášení o odstoupení od smlouvy z webu. */
function api_odstoupeni(): void
{
    $d = api_vstup();
    if (!empty($d['web'])) api_odpoved(['ok' => true]);   // past na roboty
    if (!limit_ip('odstoupeni', 6)) api_odpoved(['ok' => false, 'chyba' => 'Příliš mnoho pokusů, zkuste to prosím později nebo napište na salon@thaimost.cz.'], 429);
    $cisti = fn($s, $max) => trim(mb_substr(preg_replace('~\s+~u', ' ', (string)$s), 0, $max));
    $jmeno = $cisti($d['jmeno'] ?? '', 80); $cislo = $cisti($d['cislo'] ?? '', 40); $pozn = $cisti($d['poznamka'] ?? '', 500);
    $email = filter_var(trim((string)($d['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: '';
    if ($jmeno === '' || $cislo === '' || $email === '') api_odpoved(['ok' => false, 'chyba' => 'Vyplňte prosím jméno, číslo objednávky nebo poukazu a platný e-mail.'], 422);
    if (empty($d['potvrzeno'])) api_odpoved(['ok' => false, 'chyba' => 'Odstoupení je potřeba potvrdit tlačítkem „Potvrdit odstoupení od smlouvy“.'], 422);

    ods_tabulka();
    $cas = nyni();
    $pk = poukaz_podle_kodu($cislo);
    q('INSERT INTO odstoupeni(cas,jmeno,email,cislo,poznamka,poukaz_id,ip) VALUES(?,?,?,?,?,?,?)',
        [$cas, $jmeno, $email, $cislo, $pozn, $pk['id'] ?? null, (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '')]);
    $oid = (int)db()->lastInsertId();
    zapis_log('odstoupeni', "#$oid č. $cislo" . ($pk ? " poukaz $pk[kod]" : ' (poukaz nenalezen)'));
    $kdy = date('j. n. Y', strtotime($cas)) . ' v ' . date('H:i', strtotime($cas));

    // potvrzení zákazníkovi (zákon: bez zbytečného odkladu, v textové podobě, s obsahem prohlášení a časem přijetí)
    $t = ["Dobrý den,", "", "potvrzujeme, že jsme dne $kdy přijali Vaše odstoupení od smlouvy.", "",
          "Obsah prohlášení:", "Jméno: $jmeno", "Číslo objednávky / poukazu: $cislo", "E-mail: $email"];
    if ($pozn !== '') $t[] = "Poznámka: $pozn";
    array_push($t, "", "Pokud jste objednávku ještě nezaplatili, už ji prosím neplaťte. Bez platby se sama zruší a nemusíte nic dělat.",
        "", "Pokud jste poukaz už zaplatili převodem, odstoupení bylo podáno do 14 dnů od zakoupení a poukaz nebyl uplatněn, vrátíme Vám přijatou platbu do 14 dnů od odstoupení. Kvůli vrácení platby se Vám případně ozveme.",
        "", "Odstoupení se týká jen poukazů koupených online a zaplacených převodem. Neplatí pro poukazy vyzvednuté a zaplacené na prodejně.",
        "", "Pokud jste odstoupení neodeslali Vy, napište nám prosím na salon@thaimost.cz nebo zavolejte na +420 778 429 329.",
        "", "Thajské masáže Most", "SNP 2654/26, 434 01 Most", "+420 778 429 329 · salon@thaimost.cz", "www.thaimost.cz");
    $stavZak = 'neodesláno';
    try { $eid = posli_email($email, 'Thai Most – potvrzení přijetí odstoupení od smlouvy', implode("\n", $t) . "\n");
          $stavZak = $eid ? (string)qv('SELECT stav FROM emaily WHERE id=?', [$eid]) : 'neplatná adresa'; } catch (Throwable $e) { error_log('odstoupení – potvrzení: ' . $e->getMessage()); }

    // číslo nesedí → dohledat podle e-mailu (jen pro upozornění salonu, v kartotéce se to ukáže taky)
    $dohl = $pk ? [] : (fn($x) => $x[0] === 'email' ? $x[1] : [])(ods_poukazy(['poukaz_id' => null, 'cislo' => $cislo, 'email' => $email, 'jmeno' => $jmeno, 'cas' => $cas]));
    // upozornění salonu
    $s = "Zákazník odeslal přes web odstoupení od smlouvy ($kdy).\n\nJméno: $jmeno\nE-mail: $email\nČíslo objednávky / poukazu: $cislo\n" . ($pozn !== '' ? "Poznámka: $pozn\n" : '') . "\n";
    if ($pk) {
        $s .= "Poukaz v kartotéce: $pk[kod] · " . (STAVY_POUKAZU[$pk['stav']] ?? $pk['stav']) . ' · hodnota ' . kc((int)$pk['hodnota']) . ' · zůstatek ' . kc((int)$pk['zustatek'])
            . " · objednal $pk[objednal_jmeno] · vytvořen " . date('j. n. Y', strtotime((string)$pk['vytvoreno'])) . "\n" . rtrim(cfg()['url'], '/') . "/?r=poukaz&id=$pk[id]\n\n";
    } elseif ($dohl) {
        $s .= "Zákazník nezapsal správné číslo. Podle e-mailu může jít o:\n";
        foreach ($dohl as $x) $s .= "- $x[kod] · VS $x[vs] · " . (STAVY_POUKAZU[$x['stav']] ?? $x['stav']) . ' · ' . kc((int)$x['hodnota']) . ' · objednáno ' . date('j. n. Y H:i', strtotime((string)$x['vytvoreno'])) . "\n";
        $s .= "\n";
    } else $s .= "Poukaz s tímto číslem v kartotéce NENÍ – ověřte u zákazníka, o jakou objednávku jde.\n\n";
    $s .= "Co s tím: ověřte, že jde o poukaz koupený online (zaplacený převodem, ne na prodejně), že je to do 14 dnů od zakoupení a že nebyl uplatněn. Pak vraťte platbu do 14 dnů od odstoupení (nejpozději " . date('j. n. Y', strtotime($cas . ' +14 days')) . "), poukaz v kartotéce zrušte a v Poukazech označte odstoupení jako vyřízené.\n"
        . "Potvrzení přijetí zákazníkovi: $stavZak.\n";
    foreach (posta_upozorneni() as $adr) { try { posli_email($adr, "ODSTOUPENÍ OD SMLOUVY – $jmeno, č. $cislo", $s, null, 'interni'); } catch (Throwable $e) {} }

    api_odpoved(['ok' => true, 'cas' => $kdy, 'email' => $email]);
}

/** Nevyřízená odstoupení (nejnovější první). */
function ods_nevyrizene(?int $poukazId = null): array
{
    try { ods_tabulka();
        return $poukazId === null ? q("SELECT * FROM odstoupeni WHERE stav='nove' ORDER BY id DESC")->fetchAll()
                                  : q("SELECT * FROM odstoupeni WHERE poukaz_id=? ORDER BY id DESC", [$poukazId])->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Zpracování tlačítka „Vyřízeno“ (volá se na začátku stránek poukazů). */
function ods_akce(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($_POST['akce'] ?? '', ['ods_vyrizeno', 'ods_zrusit'], true)) return;
    over_csrf(); ods_tabulka();
    if ($_POST['akce'] === 'ods_zrusit') {   // nezaplacená objednávka: zrušit, dát vědět zákazníkovi a odstoupení uzavřít
        $r = q1("SELECT * FROM odstoupeni WHERE id=? AND stav='nove'", [(int)($_POST['ods_id'] ?? 0)]); $pid = (int)($_POST['poukaz_id'] ?? 0);
        $p = $r ? (array_values(array_filter(ods_poukazy($r)[1], fn($x) => (int)$x['id'] === $pid))[0] ?? null) : null;
        $ok = $p ? ods_zrus($r, $p, kdo()) : null;
        if ($ok === null) flash('Objednávku nejde zrušit, mezitím se změnila. Otevřete ji a zkontrolujte.', 'err');
        else { flash('Objednávka zrušená, odstoupení vyřízené.'); $ok ? flash('Zákazníkovi odešel e-mail o zrušení na ' . $p['objednal_email'] . '.') : flash('E-mail o zrušení se nepodařilo odeslat – dejte zákazníkovi vědět sami.', 'err'); }
        presmeruj('/?r=poukazy');
    }
    q("UPDATE odstoupeni SET stav='vyrizeno', vyrizeno=?, vyridil=? WHERE id=? AND stav='nove'", [nyni(), kdo(), (int)($_POST['ods_id'] ?? 0)]);
    zapis_log('odstoupeni_vyrizeno', '#' . (int)($_POST['ods_id'] ?? 0));
    flash('Odstoupení označeno jako vyřízené.');
    presmeruj($_SERVER['REQUEST_URI'] ?? '/?r=poukazy');
}

/** Poukazy, kterých se odstoupení může týkat: podle zapsaného čísla; když nesedí, podle e-mailu, pak podle jména.
 *  Podle e-mailu a jména jen objednávky, které v době odstoupení existovaly (kdo si objedná až potom, od té nové neodstoupil). Vrací [jak nalezeno, poukazy]. */
function ods_poukazy(array $r): array
{
    $pole = 'SELECT * FROM poukazy WHERE ';
    if ($r['poukaz_id'] && ($p = q1($pole . 'id=?', [(int)$r['poukaz_id']]))) return ['cislo', [$p]];
    if ($p = poukaz_podle_kodu((string)$r['cislo'])) return ['cislo', [$p]];
    foreach (array_unique([$r['email'], $r['cislo']]) as $m) if (str_contains($m, '@')
        && ($n = q($pole . "zdroj<>'vzor' AND vytvoreno<=? AND LOWER(TRIM(objednal_email))=LOWER(?) ORDER BY id DESC LIMIT 6", [$r['cas'], trim($m)])->fetchAll())) return ['email', $n];
    $jm = mb_strtolower(preg_replace('~\s+~u', ' ', trim($r['jmeno'])));
    $n = array_filter(q($pole . "zdroj<>'vzor' AND vytvoreno<=? ORDER BY id DESC LIMIT 1500", [$r['cas']])->fetchAll(), fn($p) => mb_strtolower(preg_replace('~\s+~u', ' ', trim((string)$p['objednal_jmeno']))) === $jm);
    return ['jmeno', array_slice(array_values($n), 0, 6)];
}

/** Id poukazů, od kterých zákazník odstoupil (podle čísla nebo e-mailu) – na ty se systém už sám neptá. */
function ods_poukazy_id(): array
{
    ods_tabulka(); $o = [];
    foreach (q('SELECT * FROM odstoupeni WHERE cas>=?', [date('Y-m-d H:i:s', strtotime('-60 days'))])->fetchAll() as $r) {
        [$jak, $pks] = ods_poukazy($r);
        if ($jak !== 'jmeno') foreach ($pks as $p) $o[(int)$p['id']] = true;
    }
    return $o;
}

/** Za jak dlouho po odstoupení se jasná nezaplacená objednávka zruší sama (aby stihlo dorazit avízo o platbě). */
const ODS_AUTO_ZA = 7200;

/**
 * Jasný případ pro automatické zrušení: v době odstoupení měl zákazník jedinou objednávku, je nezaplacená, placená převodem a posílaná e-mailem
 * (u vyzvednutí v salonu recepce platbu nemusela zapsat) a odstoupení přišlo ze stejného e-mailu jako objednávka (číslo cizí objednávky může napsat kdokoli).
 */
function ods_jasny(array $r): ?array
{
    if ($r['stav'] !== 'nove') return null;
    [$jak, $pks] = ods_poukazy($r);
    if ($jak === 'jmeno') return null;
    $pks = array_values(array_filter($pks, fn($p) => $p['stav'] !== 'zruseno'));
    if (count($pks) !== 1) return null;
    $p = $pks[0];
    if ($p['stav'] !== 'objednano' || mb_strtolower(trim((string)$p['objednal_email'])) !== mb_strtolower(trim($r['email']))) return null;
    if (!poukaz_platba_prevodem($p) || !poukaz_chce_email($p) || trim((string)($p['cislo_tisteny'] ?? '')) !== '') return null;
    // přišla platba, která by k ní mohla patřit (i jen podle částky) → nechat na lidech
    if (storno_platba_ceka($p)) return null;
    return $p;
}

/** Zruší nezaplacenou objednávku, napíše zákazníkovi a odstoupení uzavře. Vrací null = nešlo zrušit, jinak jestli odešel e-mail. */
function ods_zrus(array $r, array $p, string $kdo): ?bool
{
    if (!q("UPDATE poukazy SET stav='zruseno' WHERE id=? AND stav='objednano'", [(int)$p['id']])->rowCount()) return null;
    q("UPDATE odstoupeni SET stav='vyrizeno', vyrizeno=?, vyridil=?, poukaz_id=? WHERE id=? AND stav='nove'", [nyni(), $kdo, (int)$p['id'], (int)$r['id']]);
    zapis_log('poukaz_stav', "$p[kod] zruseno", $kdo); zapis_log('odstoupeni_vyrizeno', "#$r[id] $p[kod]", $kdo);
    try { return poukaz_email_zruseno((int)$p['id'], 'objednano'); } catch (Throwable $e) { error_log('odstoupení – zrušení: ' . $e->getMessage()); return false; }
}

/** Na pozadí: jasné případy zruší samo. Jen když se od odstoupení načetly platby z banky bez chyby. */
function ods_tik(): void
{
    ods_tabulka();
    foreach (q("SELECT * FROM odstoupeni WHERE stav='nove' AND cas<=? ORDER BY id LIMIT 20", [date('Y-m-d H:i:s', time() - ODS_AUTO_ZA)])->fetchAll() as $r) {
        $pl = json_decode((string)posta_n('platby.stav', ''), true) ?: [];
        if (empty($pl['ok']) || (int)strtotime((string)($pl['cas'] ?? '')) < strtotime($r['cas']) + ODS_AUTO_ZA / 2) return;
        if (!($p = ods_jasny($r)) || ($ok = ods_zrus($r, $p, 'systém')) === null) continue;
        $t = "Zákazník odstoupil od nezaplacené objednávky, systém ji proto sám zrušil. Nic nevracíte a nic dalšího není potřeba.\n\nZákazník: $r[jmeno] ($r[email])\nObjednávka: $p[kod] · VS $p[vs] · " . kc((int)$p['hodnota'])
            . "\nObjednáno: " . date('j. n. Y H:i', strtotime((string)$p['vytvoreno'])) . "\nOdstoupení: " . date('j. n. Y H:i', strtotime($r['cas'])) . "\nE-mail zákazníkovi o zrušení: " . ($ok ? 'odeslán' : 'NEODEŠEL, dejte mu vědět') . "\n" . rtrim(cfg()['url'] ?? '', '/') . "/?r=poukaz&id=$p[id]\n";
        foreach (posta_upozorneni() as $adr) { try { posli_email($adr, "Odstoupení vyřízeno samo – $r[jmeno], VS $p[vs]", $t, null, 'interni'); } catch (Throwable $e) {} }
    }
}

/** Karta zákazníka k odstoupení: podle nalezeného poukazu, jinak jediný zákazník s tímto e-mailem. 0 = není. */
function ods_zakaznik(array $r, string $jak, array $pks): int
{
    if ($jak !== 'jmeno') foreach ($pks as $p) if ($id = poukaz_objednatel_id($p)) return $id;
    $z = q('SELECT id FROM zakaznici WHERE LOWER(TRIM(email))=LOWER(?) LIMIT 2', [trim($r['email'])])->fetchAll();
    if (count($z) === 1) return (int)$z[0]['id'];
    $ids = array_values(array_unique(array_filter(array_map('poukaz_objednatel_id', $pks))));
    return count($ids) === 1 ? $ids[0] : 0;
}

/** Tlačítko zpět na odstoupení: na kartě zákazníka i poukazu, dokud se člověk nevrátí na seznam poukazů. */
function ods_zpet_html(): string
{
    if (isset($_GET['ods'])) $_SESSION['ods_zpet'] = time();
    if (time() - (int)($_SESSION['ods_zpet'] ?? 0) > 3600) return '';
    return '<a class="btn primary" href="/?r=poukazy#odstoupeni" style="position:fixed;left:12px;bottom:calc(84px + env(safe-area-inset-bottom));z-index:60;min-height:48px;display:inline-flex;align-items:center;box-shadow:0 3px 12px rgba(0,0,0,.3)">‹ Zpět na odstoupení</a>';
}

/** Řádky poukazu s údaji pro dohledání platby v bance (VS, částka, kdy přišla). */
function ods_poukaz_html(array $p, array $r): string
{
    $o = '<div style="margin-top:8px;padding:10px 12px;background:#fff;border:1px solid #f0d4d1;border-radius:10px">🎁 <a href="/?r=poukaz&amp;id=' . (int)$p['id'] . '&amp;ods=1"><b>' . h($p['kod']) . '</b></a> · ' . h(STAVY_POUKAZU[$p['stav']] ?? $p['stav'])
        . ' · ' . h(trim((string)$p['sluzba_text']) !== '' ? $p['sluzba_text'] : 'na částku') . '<br>VS <b style="font-size:1.15em;user-select:all">' . h(trim((string)$p['vs']) ?: '—') . '</b> · částka <b>' . kc((int)$p['hodnota']) . '</b>';
    $pl = q("SELECT prijato, castka_hal, vs, protistrana FROM platby WHERE poukaz_id=? AND stav='sparovano' ORDER BY prijato", [(int)$p['id']])->fetchAll();
    foreach ($pl as $x) $o .= '<br>💳 <b>Platba přišla ' . h(date('j. n. Y', strtotime($x['prijato']))) . '</b> · ' . h(kc((int)round($x['castka_hal'] / 100)))
        . (trim($x['vs']) !== '' && trim($x['vs']) !== trim((string)$p['vs']) ? ' · v bance s VS <b>' . h($x['vs']) . '</b>' : '') . (trim($x['protistrana']) !== '' ? ' · od ' . h($x['protistrana']) : '');
    if (!$pl && ($p['stav'] !== 'objednano' || poukaz_platba_prevodem($p))) {
        $kdy = $p['stav'] === 'objednano' ? null : poukaz_zaplaceno_kdy($p);
        $o .= '<br>' . ($p['stav'] === 'objednano' ? '<b class="warn">Platba nepřišla, není co vracet.</b> <span class="muted small">Pro jistotu ověřte VS v bance.</span>' : ($kdy ? 'Označeno jako zaplacené ' . h(date('j. n. Y', strtotime($kdy))) . ', platba z banky není připojená.' : 'Platba z banky není připojená.'));
    }
    if (!poukaz_platba_prevodem($p)) $o .= '<br><b class="warn">🏠 Poukaz placený na prodejně – nebyl koupený online, odstoupení se ho netýká.</b> <span class="muted small">Dejte to zákazníkovi vědět.</span>';
    $mo = trim((string)$p['objednal_email']);
    if ($mo !== '' && mb_strtolower($mo) !== mb_strtolower(trim($r['email']))) $o .= '<br><b class="warn">Pozor, objednávka má jiný e-mail (' . h($mo) . ') – ověřte, že odstoupil opravdu její zákazník.</b>';
    return $o . '<br><span class="muted small">Objednáno ' . h(date('j. n. Y H:i', strtotime((string)$p['vytvoreno']))) . (trim((string)$p['objednal_jmeno']) !== '' ? ' · ' . h($p['objednal_jmeno']) : '') . '</span>'
        . ((strtotime($r['cas']) - strtotime((string)$p['vytvoreno'])) > 14 * 86400 + 86399 ? ' · <b class="warn">víc než 14 dní od objednání</b>' : '')
        . ($p['stav'] === 'objednano' && $r['stav'] === 'nove' && poukaz_platba_prevodem($p) ? '<form method="post" action="/?r=poukazy" style="margin-top:8px">' . csrf_pole() . '<input type="hidden" name="akce" value="ods_zrusit"><input type="hidden" name="ods_id" value="' . (int)$r['id'] . '"><input type="hidden" name="poukaz_id" value="' . (int)$p['id'] . '">'
            . '<button class="btn danger" onclick="return confirm(\'Zrušit nezaplacenou objednávku VS ' . h($p['vs']) . ' a uzavřít odstoupení? Zákazníkovi odejde e-mail, že je zrušená a nemá nic platit.\')">🚫 Zrušit nezaplacenou objednávku</button></form>' : '') . '</div>';
}

/** Rámeček s odstoupeními: na seznamu poukazů všechna nevyřízená, v kartě poukazu všechna k tomu poukazu. */
function ods_html(?int $poukazId = null): string
{
    $rows = ods_nevyrizene($poukazId);
    if ($poukazId === null) unset($_SESSION['ods_zpet']);
    if (!$rows) return '';
    $o = '<section class="card" id="odstoupeni" style="scroll-margin-top:110px;border:2px solid #b3261e;background:#fdf3f2"><h2 style="margin-top:0">↩️ Odstoupení od smlouvy' . ($poukazId === null ? ' – k vyřízení (' . count($rows) . ')' : '') . '</h2>';
    foreach ($rows as $r) {
        $nove = $r['stav'] === 'nove';
        [$jak, $pks] = ods_poukazy($r); $zid = ods_zakaznik($r, $jak, $pks);
        $jmeno = $zid ? '<a href="/?r=zakaznik&amp;id=' . $zid . '&amp;ods=1#poukazy" title="Otevřít kartu zákazníka"><b>' . h($r['jmeno']) . '</b></a>' : '<b>' . h($r['jmeno']) . '</b> <span class="muted small">(v zákaznících není)</span>';
        $o .= '<div style="padding:8px 0;border-top:1px solid #f0d4d1">' . $jmeno . ' · <a href="mailto:' . h($r['email']) . '">' . h($r['email']) . '</a>' . ($r['cislo'] !== $r['email'] ? ' · zapsané číslo <b>' . h($r['cislo']) . '</b>' : '')
            . ' · přijato ' . h(date('j. n. Y H:i', strtotime($r['cas'])))
            . ($nove && $pks && !array_filter($pks, 'poukaz_platba_prevodem') ? ' · <b>nebyl koupený online, odstoupení neplatí</b>' : '')
            . ($nove && $pks && !array_filter($pks, 'poukaz_platba_prevodem') ? '' : ($nove && $jak !== 'jmeno' && $pks && !array_filter($pks, fn($p) => $p['stav'] !== 'objednano' || !poukaz_platba_prevodem($p)) ? ' · <b>nezaplaceno, není co vracet</b>' : ($nove ? ' · <b>platbu vrátit do ' . h(date('j. n. Y', strtotime($r['cas'] . ' +14 days'))) . '</b>' : ' · <span class="muted">vyřízeno ' . h(date('j. n. Y', strtotime((string)$r['vyrizeno']))) . ' (' . h($r['vyridil']) . ')</span>')))
            . ($r['poznamka'] !== '' ? '<br><span class="muted">Poznámka zákazníka: ' . h($r['poznamka']) . '</span>' : '');
        if ($poukazId === null) {
            if (!$pks) $o .= '<br><b class="warn">Poukaz jsme nenašli podle čísla, e-mailu ani jména – ověřte u zákazníka.</b>';
            elseif ($jak !== 'cislo') $o .= '<br><b class="warn">Zákazník nezapsal správné číslo.</b> Podle ' . ($jak === 'email' ? 'e-mailu' : 'jména') . ' to ' . (count($pks) > 1 ? 'mohou být tyto poukazy – ověřte, kterého se to týká:' : 'je nejspíš tenhle poukaz:');
            $potom = array_filter(q("SELECT id, kod, vs, hodnota, vytvoreno FROM poukazy WHERE zdroj<>'vzor' AND vytvoreno>? AND LOWER(TRIM(objednal_email))=LOWER(?) ORDER BY id LIMIT 5", [$r['cas'], trim($r['email'])])->fetchAll(), fn($p) => !in_array($p['id'], array_column($pks, 'id')));
            if ($jak === 'email' && count($pks) === 1 && $potom) {   // závěr z časů: druhá objednávka vznikla až po odstoupení
                $x = $pks[0]; $d = reset($potom); $c = fn($t) => date(substr($t, 0, 10) === substr($r['cas'], 0, 10) ? 'H:i' : 'j. n. H:i', strtotime($t));
                $o .= '<div style="margin-top:8px;padding:10px 12px;background:#e7f3ec;border-radius:10px"><b>✅ Podle času jde o objednávku VS ' . h($x['vs']) . ' (' . kc((int)$x['hodnota']) . ').</b><br>'
                    . h($c($x['vytvoreno'])) . ' objednal VS ' . h($x['vs']) . ' → ' . h($c($r['cas'])) . ' odstoupil → ' . h($c($d['vytvoreno'])) . ' objednal nový VS ' . h($d['vs']) . '</div>';
            }
            if ($nove && ods_jasny($r)) $o .= '<br><span class="small">🤖 Nezaplacenou objednávku zruší systém sám ' . (strtotime($r['cas']) + ODS_AUTO_ZA > time() ? 'po ' . date('H:i', strtotime($r['cas']) + ODS_AUTO_ZA) : 'během několika minut') . ' a napíše zákazníkovi. Nemusíte nic dělat.</span>';
            foreach ($pks as $p) $o .= ods_poukaz_html($p, $r);
            foreach ($potom as $p) $o .= '<p class="small" style="margin:8px 0 0">Poukaz <a href="/?r=poukaz&amp;id=' . (int)$p['id'] . '&amp;ods=1">' . h($p['kod']) . '</a> (VS ' . h($p['vs']) . ', ' . kc((int)$p['hodnota']) . ') si objednal až po odstoupení, ' . h(date('j. n. Y H:i', strtotime($p['vytvoreno']))) . '. Toho se odstoupení netýká.</p>';
        }
        if ($nove) $o .= '<form method="post" class="inline" style="margin-top:6px">' . csrf_pole() . '<input type="hidden" name="akce" value="ods_vyrizeno"><input type="hidden" name="ods_id" value="' . (int)$r['id'] . '">'
            . '<button class="btn" onclick="return confirm(\'Označit odstoupení jako vyřízené? (Platbu a zrušení poukazu řešíte ručně.)\')">✓ Vyřízeno</button></form>';
        $o .= '</div>';
    }
    return $o . '<p class="muted small" style="margin-bottom:0">Zákazník odstoupil přes web (thaimost.cz → Odstoupit od smlouvy). Nezaplacenou objednávku v jasném případě zruší systém sám. U zaplaceného poukazu nedělá sám nic: ověřte lhůtu 14 dnů a že poukaz nebyl uplatněn, vraťte platbu a poukaz zrušte.</p></section>';
}
