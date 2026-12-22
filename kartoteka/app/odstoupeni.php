<?php
// Odstoupení od smlouvy online (§ 1830a občanského zákoníku, účinnost 1. 1. 2027): zákazník na webu thaimost.cz vyplní
// formulář a potvrdí ho tlačítkem „Potvrdit odstoupení od smlouvy“. Tady se prohlášení uloží, zákazníkovi odejde
// potvrzení přijetí e-mailem (obsah + čas) a salon dostane upozornění. S poukazem ani s penězi se samo nic neděje –
// vrácení platby a zrušení poukazu řeší recepce ručně.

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
    array_push($t, "", "Odstoupení teď zpracujeme. Bylo-li podáno do 14 dnů od zakoupení poukazu a poukaz nebyl uplatněn, vrátíme Vám přijatou platbu do 14 dnů od odstoupení. Kvůli vrácení platby se Vám případně ozveme.",
        "", "Pokud jste odstoupení neodeslali Vy, napište nám prosím na salon@thaimost.cz nebo zavolejte na +420 778 429 329.",
        "", "Thajské masáže Most", "SNP 2654/26, 434 01 Most", "+420 778 429 329 · salon@thaimost.cz", "www.thaimost.cz");
    $stavZak = 'neodesláno';
    try { $eid = posli_email($email, 'Thai Most – potvrzení přijetí odstoupení od smlouvy', implode("\n", $t) . "\n");
          $stavZak = $eid ? (string)qv('SELECT stav FROM emaily WHERE id=?', [$eid]) : 'neplatná adresa'; } catch (Throwable $e) { error_log('odstoupení – potvrzení: ' . $e->getMessage()); }

    // upozornění salonu
    $s = "Zákazník odeslal přes web odstoupení od smlouvy ($kdy).\n\nJméno: $jmeno\nE-mail: $email\nČíslo objednávky / poukazu: $cislo\n" . ($pozn !== '' ? "Poznámka: $pozn\n" : '') . "\n";
    if ($pk) {
        $s .= "Poukaz v kartotéce: $pk[kod] · " . (STAVY_POUKAZU[$pk['stav']] ?? $pk['stav']) . ' · hodnota ' . kc((int)$pk['hodnota']) . ' · zůstatek ' . kc((int)$pk['zustatek'])
            . " · objednal $pk[objednal_jmeno] · vytvořen " . date('j. n. Y', strtotime((string)$pk['vytvoreno'])) . "\n" . rtrim(cfg()['url'], '/') . "/?r=poukaz&id=$pk[id]\n\n";
    } else $s .= "Poukaz s tímto číslem v kartotéce NENÍ – ověřte u zákazníka, o jakou objednávku jde.\n\n";
    $s .= "Co s tím: ověřte, že jde o poukaz koupený online, že je to do 14 dnů od zakoupení a že nebyl uplatněn. Pak vraťte platbu do 14 dnů od odstoupení (nejpozději " . date('j. n. Y', strtotime($cas . ' +14 days')) . "), poukaz v kartotéce zrušte a v Poukazech označte odstoupení jako vyřízené.\n"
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
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['akce'] ?? '') !== 'ods_vyrizeno') return;
    over_csrf(); ods_tabulka();
    q("UPDATE odstoupeni SET stav='vyrizeno', vyrizeno=?, vyridil=? WHERE id=? AND stav='nove'", [nyni(), kdo(), (int)($_POST['ods_id'] ?? 0)]);
    zapis_log('odstoupeni_vyrizeno', '#' . (int)($_POST['ods_id'] ?? 0));
    flash('Odstoupení označeno jako vyřízené.');
    presmeruj($_SERVER['REQUEST_URI'] ?? '/?r=poukazy');
}

/** Rámeček s odstoupeními: na seznamu poukazů všechna nevyřízená, v kartě poukazu všechna k tomu poukazu. */
function ods_html(?int $poukazId = null): string
{
    $rows = ods_nevyrizene($poukazId);
    if (!$rows) return '';
    $o = '<section class="card" style="border:2px solid #b3261e;background:#fdf3f2"><h2 style="margin-top:0">↩️ Odstoupení od smlouvy' . ($poukazId === null ? ' – k vyřízení (' . count($rows) . ')' : '') . '</h2>';
    foreach ($rows as $r) {
        $nove = $r['stav'] === 'nove';
        $pk = $r['poukaz_id'] ? q1('SELECT id, kod, stav, hodnota, vytvoreno FROM poukazy WHERE id=?', [(int)$r['poukaz_id']]) : null;
        $o .= '<div style="padding:8px 0;border-top:1px solid #f0d4d1"><b>' . h($r['jmeno']) . '</b> · <a href="mailto:' . h($r['email']) . '">' . h($r['email']) . '</a> · č. <b>' . h($r['cislo']) . '</b>'
            . ' · přijato ' . h(date('j. n. Y H:i', strtotime($r['cas'])))
            . ($nove ? ' · <b>platbu vrátit do ' . h(date('j. n. Y', strtotime($r['cas'] . ' +14 days'))) . '</b>' : ' · <span class="muted">vyřízeno ' . h(date('j. n. Y', strtotime((string)$r['vyrizeno']))) . ' (' . h($r['vyridil']) . ')</span>')
            . ($r['poznamka'] !== '' ? '<br><span class="muted">Poznámka zákazníka: ' . h($r['poznamka']) . '</span>' : '');
        if ($poukazId === null) $o .= '<br>' . ($pk ? 'Poukaz <a href="/?r=poukaz&amp;id=' . (int)$pk['id'] . '"><b>' . h($pk['kod']) . '</b></a> · ' . h(STAVY_POUKAZU[$pk['stav']] ?? $pk['stav']) . ' · ' . kc((int)$pk['hodnota']) . ' · vytvořen ' . h(date('j. n. Y', strtotime((string)$pk['vytvoreno'])))
                                             . ((strtotime($r['cas']) - strtotime((string)$pk['vytvoreno'])) > 14 * 86400 + 86399 ? ' · <b class="warn">víc než 14 dní od objednání</b>' : '')
                                           : '<b class="warn">Poukaz s tímto číslem v kartotéce není – ověřte u zákazníka.</b>');
        if ($nove) $o .= '<form method="post" class="inline" style="margin-top:6px">' . csrf_pole() . '<input type="hidden" name="akce" value="ods_vyrizeno"><input type="hidden" name="ods_id" value="' . (int)$r['id'] . '">'
            . '<button class="btn" onclick="return confirm(\'Označit odstoupení jako vyřízené? (Platbu a zrušení poukazu řešíte ručně.)\')">✓ Vyřízeno</button></form>';
        $o .= '</div>';
    }
    return $o . '<p class="muted small" style="margin-bottom:0">Zákazník odstoupil přes web (thaimost.cz → Odstoupit od smlouvy). Kartotéka s poukazem ani s penězi sama nic nedělá: ověřte lhůtu 14 dnů a že poukaz nebyl uplatněn, vraťte platbu a poukaz zrušte.</p></section>';
}
