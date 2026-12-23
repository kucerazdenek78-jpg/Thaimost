<?php
// Karta zákazníka → ✉️ Napsat e-mail: zpráva jednomu zákazníkovi z účtu pro zákazníky (Správa → Pošta, salon@thaimost.cz)
// a přehled e-mailů, které mu systém poslal. Není to rozesílka – odhlášení z hromadných e-mailů se na ni nevztahuje.

const ZAK_EMAIL_PODPIS = "\n\n--\nThajské masáže Most · SNP 2654/26, 434 01 Most\n+420 778 429 329 · salon@thaimost.cz · www.thaimost.cz\n";
const ZAK_EMAIL_STAVY = ['odeslano' => '✅ odesláno', 'ceka' => '⏳ čeká na odeslání', 'chyba' => '❌ neodesláno'];

/** Zpracuje akci zak_email z karty zákazníka (a přesměruje zpět). */
function zak_email_post(array $z): void
{
    if (($_POST['akce'] ?? '') === 'nedor_zak') {
        foreach (nedor_otevrene() as $n) if ($n['adresa'] === mb_strtolower(trim((string)$z['email'])) && !$n['poukazy_radky'])
            q('UPDATE nedorucene SET vyreseno=?, vyresil=? WHERE vyreseno IS NULL AND adresa=?', [nyni(), kdo(), $n['adresa']]);
        flash('Označeno jako vyřešené.'); presmeruj('/?r=zakaznik&id=' . (int)$z['id'] . '#email');
    }
    if (($_POST['akce'] ?? '') !== 'zak_email') return;
    $zpet = '/?r=zakaznik&id=' . (int)$z['id'];
    $komu = trim((string)$z['email']);
    $predmet = mb_substr(trim(preg_replace('~\s+~u', ' ', (string)($_POST['predmet'] ?? ''))), 0, 150);
    $text = mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? ''))), 0, 10000);
    $chyba = !filter_var($komu, FILTER_VALIDATE_EMAIL) ? 'Zákazník nemá platný e-mail. Doplňte ho v údajích a uložte.'
        : ($predmet === '' ? 'Vyplňte předmět e-mailu.' : ($text === '' || $text === 'Dobrý den,' ? 'Napište zprávu.' : ''));
    if ($chyba !== '') {
        $_SESSION['zak_email'] = ['id' => (int)$z['id'], 'predmet' => $predmet, 'text' => $text];   // rozepsaný text se neztratí
        flash($chyba, 'err'); presmeruj($zpet . '#email');
    }
    $cely = $text . ZAK_EMAIL_PODPIS;
    if (q1('SELECT 1 FROM emaily WHERE komu=? AND predmet=? AND text=? AND vytvoreno>=?', [$komu, $predmet, $cely, date('Y-m-d H:i:s', time() - 300)])) {
        flash('Tenhle e-mail už byl před chvílí odeslaný, podruhé se neposlal.', 'warn'); presmeruj($zpet . '#email');
    }
    $id = posli_email($komu, $predmet, $cely);
    zapis_log('zakaznik_email', '#' . $z['id'] . ' e-mail ' . $id);
    $e = q1('SELECT stav, chyba FROM emaily WHERE id=?', [$id]);
    if (($e['stav'] ?? '') === 'odeslano') flash("E-mail odeslán na $komu.");
    else flash('E-mail se teď nepodařilo odeslat, zůstal ve frontě. ' . ($e['chyba'] ?? '') . ' Zkontrolujte Správa → Pošta.', 'err');
    presmeruj($zpet . '#email');
}

function zak_email_karta(array $z): string
{
    $komu = trim((string)$z['email']); $platny = (bool)filter_var($komu, FILTER_VALIDATE_EMAIL);
    $roz = $_SESSION['zak_email'] ?? null; unset($_SESSION['zak_email']);
    if (($roz['id'] ?? 0) !== (int)$z['id']) $roz = null;
    $u = posta_ucet('zakaznici');
    $o = '<section class="card side" id="email"><h3>✉️ E-mail zákazníkovi</h3>' . nedor_zak_html($komu);
    if (!$platny) $o .= '<p class="muted">' . ($komu === '' ? 'Zákazník nemá vyplněný e-mail.' : 'E-mail ' . h($komu) . ' není platný.') . ' Doplňte ho v údajích a uložte.</p>';
    else {
        $o .= '<details' . ($roz ? ' open' : '') . '><summary class="btn primary" style="display:inline-block;list-style:none;cursor:pointer">Napsat e-mail</summary>'
            . '<form method="post" style="margin-top:12px" onsubmit="var b=this.querySelector(\'button\');setTimeout(function(){b.disabled=true;b.textContent=\'Odesílám…\'},0)">' . csrf_pole() . '<input type="hidden" name="akce" value="zak_email">'
            . '<p class="small" style="margin:0 0 8px">Komu: <b>' . h($komu) . '</b>' . ($u['user'] ?? '' ? '<br><span class="muted">Odejde z ' . h($u['user']) . '</span>' : '') . '</p>'
            . '<label>Předmět<input name="predmet" required maxlength="150" value="' . h($roz['predmet'] ?? 'Zpráva od Thai Most') . '"></label>'
            . '<label>Zpráva<textarea name="text" required rows="8" maxlength="10000">' . h($roz['text'] ?? "Dobrý den,\n\n") . '</textarea></label>'
            . '<p class="muted small">Podpis salonu s adresou a telefonem se přidá sám.</p>'
            . '<button class="btn primary">Odeslat e-mail</button></form></details>';
    }
    $rows = $komu === '' ? [] : q('SELECT id, predmet, text, stav, chyba, vytvoreno, priloha_nazev FROM emaily WHERE LOWER(komu)=LOWER(?) ORDER BY id DESC LIMIT 10', [$komu])->fetchAll();
    if ($rows) {
        $o .= '<h3 style="margin-top:14px">Poslané e-maily</h3>';
        foreach ($rows as $e) { $nd = nedor_email((int)$e['id']); $o .= '<details style="border-top:1px solid var(--bd);padding:6px 0"><summary style="cursor:pointer"><span class="muted small">' . h(date('j. n. Y H:i', strtotime($e['vytvoreno']))) . '</span> ' . h($e['predmet'])
            . ' <span class="small">' . ($nd ? (nedor_hromadny($nd) ? '<span class="muted">nedoručeno (rozesílka, nedůležité)</span>' : '<b style="color:var(--err)">⚠️ nedoručeno – ' . h($nd['duvod']) . '</b>') : (ZAK_EMAIL_STAVY[$e['stav']] ?? h($e['stav']))) . '</span></summary><p class="small" style="white-space:pre-wrap;overflow-wrap:anywhere">' . h($e['text']) . '</p>'
            . ($e['priloha_nazev'] !== '' && $e['priloha_nazev'] !== '__html__' ? '<p class="small">📎 ' . h($e['priloha_nazev']) . '</p>' : '')
            . ($e['stav'] === 'chyba' ? '<p class="warn small">' . h($e['chyba']) . '</p>' : '') . '</details>'; }
    }
    return $o . '</section>';
}

/** Karta zákazníka, který poukaz objednal: podle telefonu, jinak podle e-mailu (jen když ho má jediný zákazník). 0 = v kartotéce není. */
function poukaz_objednatel_id(array $p): int
{
    $tel = telefon_norm((string)($p['objednal_tel'] ?? ''));
    if ($tel !== '' && ($id = (int)qv('SELECT id FROM zakaznici WHERE telefon=?', [$tel]))) return $id;
    $mail = trim((string)($p['objednal_email'] ?? ''));
    if ($mail === '') return 0;
    $r = q('SELECT id FROM zakaznici WHERE LOWER(email)=LOWER(?) LIMIT 2', [$mail])->fetchAll();
    return count($r) === 1 ? (int)$r[0]['id'] : 0;
}

/** Jméno objednatele poukazu jako odkaz na jeho kartu (když v kartotéce je). */
function poukaz_objednatel_html(array $p): string
{
    $jm = trim((string)$p['objednal_jmeno']);
    $id = poukaz_objednatel_id($p);
    return $id ? '<a href="/?r=zakaznik&amp;id=' . $id . '" title="Otevřít kartu zákazníka" onclick="event.stopPropagation()">' . h($jm !== '' ? $jm : 'karta zákazníka') . '</a>' : h($jm);
}
