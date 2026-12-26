<?php
// Nedoručené e-maily: ze schránky pro zákazníky (Správa → Pošta) se čtou jen vrácené zprávy („Mailer Daemon“, „Nedoručitelná zpráva“),
// přiřadí se k odeslanému e-mailu a u poukazu / zákazníka se ukáže ⚠️ E-mail nedoručen. Ze schránky se jen čte (EXAMINE, BODY.PEEK), nic se nemaže ani neoznačuje.

if (is_file(__DIR__ . '/poukaz_storno.php')) require_once __DIR__ . '/poukaz_storno.php';   // nezaplacená online objednávka se po 5 dnech sama zruší
require_once __DIR__ . '/poukaz_dotaz.php';   // dotaz zákazníkovi na zapomenutou objednávku

function nedor_tabulka(): void
{
    static $ok = false; if ($ok) return; $ok = true;
    db()->exec("CREATE TABLE IF NOT EXISTS nedorucene (id INTEGER PRIMARY KEY, msg_id TEXT UNIQUE NOT NULL, prijato TEXT NOT NULL, adresa TEXT NOT NULL,
        predmet TEXT NOT NULL DEFAULT '', duvod TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '', email_id INTEGER, vyreseno TEXT, vyresil TEXT NOT NULL DEFAULT '')");
}

/** Je to vrácená zpráva? (podle odesílatele a předmětu) */
function nedor_je(string $from, string $predmet): bool
{
    return (bool)preg_match('~mailer.?daemon|postmaster@|mail delivery (sub)?system~i', $from)
        || (bool)preg_match('~undeliver|undelivered|delivery status notification|returned to sender|returned mail|delivery (has )?failed|failure notice|nedoručiteln|nedoručen~iu', $predmet);
}

/** Vrácená zpráva → [adresa, předmět původního e-mailu, důvod lidsky, technický detail] nebo null (nejde poznat adresu / jen zdržení). */
function nedor_rozbor(string $raw): ?array
{
    $spoj = preg_replace("~\r?\n[ \t]+~", ' ', $raw);
    $pul = preg_split("~\r?\n\r?\n~", $spoj, 2)[1] ?? '';
    // delivery-status bývá v příloze; některé servery ho i původní hlavičky posílají v base64
    foreach (preg_split('~^--[^\r\n]+\r?$~m', $pul) as $c)
        if (preg_match('~^content-transfer-encoding:\s*base64~mi', $c) && preg_match('~^content-type:\s*(message|text)/~mi', $c))
            $pul .= "\n" . preg_replace("~\r?\n[ \t]+~", ' ', (string)base64_decode(preg_replace('~\s+~', '', preg_split("~\r?\n\r?\n~", ltrim($c), 2)[1] ?? '')));
    $text = mime_rozloz($raw)['text'];
    if (preg_match('~^Action:\s*(delayed|delivered|relayed|expanded)~mi', $pul)) return null;   // jen zpráva o zdržení, server to zkouší dál
    $adr = '';
    if (preg_match('~^(?:Final|Original)-Recipient:\s*[^;]*;\s*<?([^\s<>]+@[^\s<>]+?)>?\s*$~mi', $pul, $m)) $adr = $m[1];
    elseif (preg_match('~(?:zpráva pro|message to|recipient[^<\n]{0,40})\s*<([^\s<>]+@[^\s<>]+)>~iu', $text, $m)) $adr = $m[1];
    elseif (preg_match('~<([^\s<>]+@[^\s<>]+)>\s*:~', $text, $m)) $adr = $m[1];
    $adr = mb_strtolower(trim($adr));
    if (!filter_var($adr, FILTER_VALIDATE_EMAIL)) return null;
    $predmet = preg_match_all('~^Subject:\s*(.+)$~mi', $pul, $m) ? trim(imap_dekoduj(trim(end($m[1])))) : '';
    $stav = preg_match('~^Status:\s*(\d\.\d{1,3}\.\d{1,3})~mi', $pul, $m) ? $m[1] : '';
    $diag = preg_match('~^Diagnostic-Code:\s*(?:[a-z-]+;\s*)?(.+)$~mi', $pul, $m) ? trim($m[1]) : '';
    if ($stav === '' && preg_match('~\b([45]\.\d\.\d{1,3})\b~', $diag . ' ' . $text, $m)) $stav = $m[1];
    $v = $diag !== '' ? $diag : $text;
    if (preg_match('~^5\.1\.[12310]|^5\.1\.1|^5\.1\.10~', $stav) || preg_match('~(user|mailbox|recipient|address|account)[^.\n]{0,40}(unknown|not found|does(n.t| not) exist|invalid|unavailable|rejected)|no such (user|mailbox)|unknown (user|recipient)|neexist|host or domain name not found~iu', $v)) $d = 'adresa neexistuje (překlep?)';
    elseif (preg_match('~^[45]\.2\.2~', $stav) || preg_match('~quota|mailbox (is )?full|over ?quota|plná schránka|přeplněn~iu', $v)) $d = 'zákazník má plnou schránku';
    elseif (preg_match('~^5\.7~', $stav) || preg_match('~spam|blocked|blacklist|policy|reputation|dmarc|spf~i', $v)) $d = 'server příjemce zprávu odmítl (ochrana proti spamu)';
    elseif (str_starts_with($stav, '4') || preg_match('~timed? ?out|connection|expired|temporar~i', $v)) $d = 'server příjemce zprávu dlouho nepřijal';
    else $d = 'server příjemce zprávu nepřijal';
    return ['adresa' => $adr, 'predmet' => mb_substr($predmet, 0, 200), 'duvod' => $d, 'detail' => mb_substr(trim(preg_replace('~\s+~u', ' ', ($stav !== '' ? $stav . ' ' : '') . $v)), 0, 400)];
}

/** Uloží vrácenou zprávu, když patří k něčemu v kartotéce. true = nový záznam. */
function nedor_uloz(string $raw, string $klic): bool
{
    $h = mime_rozloz($raw)['hlavicky'];
    $id = trim($h['message-id'] ?? '') ?: $klic;
    if (qv('SELECT 1 FROM nedorucene WHERE msg_id=?', [$id]) || !($r = nedor_rozbor($raw))) return false;
    $cas = date('Y-m-d H:i:s', strtotime($h['date'] ?? '') ?: time());
    $e = $r['predmet'] !== '' ? qv('SELECT id FROM emaily WHERE LOWER(komu)=? AND predmet=? AND vytvoreno<=? ORDER BY id DESC LIMIT 1', [$r['adresa'], $r['predmet'], $cas]) : null;
    if (!$e) $e = qv('SELECT id FROM emaily WHERE LOWER(komu)=? AND vytvoreno<=? AND vytvoreno>=? ORDER BY id DESC LIMIT 1', [$r['adresa'], $cas, date('Y-m-d H:i:s', strtotime($cas . ' -8 days'))]);
    if (!$e && !qv('SELECT 1 FROM zakaznici WHERE LOWER(email)=? UNION SELECT 1 FROM poukazy WHERE LOWER(objednal_email)=?', [$r['adresa'], $r['adresa']])) return false;
    q('INSERT INTO nedorucene(msg_id,prijato,adresa,predmet,duvod,detail,email_id) VALUES(?,?,?,?,?,?,?)', [$id, $cas, $r['adresa'], $r['predmet'], $r['duvod'], $r['detail'], $e ?: null]);
    return true;
}

/** Přečte ze schránky nové vrácené zprávy (poprvé 21 dní zpět). U ostatní pošty se čte jen odesílatel a předmět. */
function nedor_nacti(bool $znovu = false): array
{
    nedor_tabulka();
    $c = posta_ucet('zakaznici'); $nove = 0; $videno = 0;
    $host = $c['imap_host'] !== '' ? $c['imap_host'] : (str_starts_with((string)$c['host'], 'smtp.') ? 'imap.' . substr($c['host'], 5) : '');
    if ($host === '' || $c['user'] === '' || $c['pass'] === '') return ['ok' => false, 'nove' => 0, 'chyba' => 'Schránka pro zákazníky není nastavená (Správa → Pošta).'];
    try {
        $spoj = imap_prihlas($host, (int)$c['imap_port'] ?: 993, $c['user'], $c['pass']);
        $cmd = $spoj[1];
        $uv = preg_match('~UIDVALIDITY (\d+)~', $cmd('EXAMINE INBOX'), $m) ? $m[1] : '0';
        $posl = !$znovu && posta_n('nedor.uidvalidity') === $uv ? (int)posta_n('nedor.uid', '0') : 0;
        $o = $cmd($posl > 0 ? 'UID SEARCH UID ' . ($posl + 1) . ':*' : 'UID SEARCH SINCE ' . date('j-M-Y', strtotime('-21 days')));
        $uids = preg_match('~\* SEARCH([\d ]*)~', $o, $m) ? array_map('intval', array_filter(explode(' ', trim($m[1])), 'strlen')) : [];
        $uids = array_values(array_filter($uids, fn($u) => $u > $posl)); sort($uids);
        $uids = array_slice($uids, 0, 1500);
        $vrac = [];
        foreach (array_chunk($uids, 100) as $kus)
            foreach (preg_split('~^\* \d+ FETCH ~m', $cmd('UID FETCH ' . implode(',', $kus) . ' (UID BODY.PEEK[HEADER.FIELDS (FROM SUBJECT)])')) as $b)
                if (preg_match('~UID (\d+)~', $b, $m) && ($hl = imap_hlavicky($b)) && nedor_je($hl['from'], $hl['subject'])) $vrac[] = (int)$m[1];
        foreach ($vrac as $uid) {
            $videno++;
            $f = $cmd("UID FETCH $uid (BODY.PEEK[]<0.60000>)");
            $raw = preg_match('~\{(\d+)\}\r\n~', $f, $m, PREG_OFFSET_CAPTURE) ? substr($f, $m[0][1] + strlen($m[0][0]), (int)$m[1][0]) : '';
            try { if ($raw !== '' && nedor_uloz($raw, "$uv:$uid")) $nove++; } catch (Throwable $e) { error_log("nedoručené: UID $uid: " . $e->getMessage()); }
        }
        if ($uids) posta_uloz('nedor.uid', (string)max($uids));
        posta_uloz('nedor.uidvalidity', $uv);
        imap_odhlas($spoj);
        $r = ['ok' => true, 'nove' => $nove, 'vracenych' => $videno, 'prosel' => count($uids), 'chyba' => ''];
    } catch (Throwable $e) { $r = ['ok' => false, 'nove' => $nove, 'chyba' => mb_substr($e->getMessage(), 0, 200)]; }
    try { $r['opraveno'] = nedor_oprav(); nedor_overene(); } catch (Throwable $e) { error_log('nedoručené – oprava: ' . $e->getMessage()); }
    posta_uloz('nedor.stav', json_encode($r + ['cas' => nyni()], JSON_UNESCAPED_UNICODE));
    return $r;
}

/** Telefon pro párování: posledních 9 číslic, nebo ''. */
function nedor_tel($t): string { $c = preg_replace('~\D~', '', (string)$t); return strlen($c) >= 9 ? substr($c, -9) : ''; }

/** E-mail na kartě zákazníka podle posledního zadání (páruje se telefonem). Adresa, která se už jednou vrátila, dobrou nepřepíše.
 *  Fungující adresu na kartě přepíše jen ověřená ($overeno = e-mail na ni odešel a nevrátil se, viz nedor_overene). */
function zakaznik_email_posledni(string $tel, string $email, bool $overeno = false): void
{
    try {
        $email = trim($email); nedor_tabulka();
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || qv('SELECT 1 FROM nedorucene WHERE adresa=? LIMIT 1', [mb_strtolower($email)])) return;
        $z = q1('SELECT id, email FROM zakaznici WHERE telefon=?', [$tel]);
        if (!$z || mb_strtolower(trim((string)$z['email'])) === mb_strtolower($email)) return;
        if (!$overeno && trim((string)$z['email']) !== '' && !qv('SELECT 1 FROM nedorucene WHERE adresa=? LIMIT 1', [mb_strtolower(trim($z['email']))])) return;
        q('UPDATE zakaznici SET email=? WHERE id=?', [$email, $z['id']]);
        if (trim((string)$z['email']) !== '') zapis_log('zakaznik_email_zmena', '#' . $z['id'] . ' ' . $z['email'] . ' → ' . $email . ' (poslední zadaný, který funguje)', 'systém');
    } catch (Throwable $e) { error_log('e-mail podle posledního zadání: ' . $e->getMessage()); }
}

/** Karty zákazníků: e-mail z nejnovější objednávky poukazu za posledních 7 dní, jakmile je ověřený (něco na něj odešlo před víc než hodinou a nevrátilo se). */
function nedor_overene(): void
{
    $posl = [];
    foreach (q("SELECT objednal_tel, objednal_email FROM poukazy WHERE vytvoreno>=? AND zdroj<>'vzor' AND TRIM(COALESCE(objednal_email,''))<>'' ORDER BY vytvoreno", [date('Y-m-d H:i:s', strtotime('-7 days'))])->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $m = trim($p['objednal_email']);
        if (($t = telefon_norm((string)$p['objednal_tel'])) !== '' && qv("SELECT 1 FROM emaily WHERE LOWER(komu)=? AND stav='odeslano' AND odeslano<=? LIMIT 1", [mb_strtolower($m), date('Y-m-d H:i:s', time() - 3600)])
            && !qv('SELECT 1 FROM nedorucene WHERE adresa=? LIMIT 1', [mb_strtolower($m)])) $posl[$t] = $m;
    }
    foreach ($posl as $t => $m) zakaznik_email_posledni((string)$t, $m, true);
}

/** Oprava nefunkční adresy podle posledního zadání: když má stejný TELEFON i jinou objednávku s e-mailem, který se nevrátil (bere se nejnovější),
 *  přepíše se u starší objednávky i na kartě zákazníka. Plná schránka není špatná adresa, ta se nemění. Vrací počet oprav. */
function nedor_oprav(): int
{
    $n = 0;
    foreach (q("SELECT DISTINCT adresa FROM nedorucene WHERE duvod NOT LIKE '%plnou schránku%'")->fetchAll(PDO::FETCH_COLUMN) as $adr)
        foreach (q('SELECT id, kod, objednal_tel, vytvoreno FROM poukazy WHERE LOWER(objednal_email)=?', [$adr])->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if (($t = nedor_tel($p['objednal_tel'])) === '') continue;
            foreach (q("SELECT objednal_tel, objednal_email FROM poukazy WHERE id<>? AND TRIM(COALESCE(objednal_email,''))<>'' ORDER BY vytvoreno DESC", [$p['id']])->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $m = trim($x['objednal_email']);
                if (nedor_tel($x['objednal_tel']) !== $t || !filter_var($m, FILTER_VALIDATE_EMAIL) || qv('SELECT 1 FROM nedorucene WHERE adresa=? LIMIT 1', [mb_strtolower($m)])) continue;
                q('UPDATE poukazy SET objednal_email=? WHERE id=?', [$m, $p['id']]);
                foreach (q('SELECT id, telefon FROM zakaznici WHERE LOWER(email)=?', [$adr])->fetchAll(PDO::FETCH_ASSOC) as $z) if (nedor_tel($z['telefon']) === $t) q('UPDATE zakaznici SET email=? WHERE id=?', [$m, $z['id']]);
                zapis_log('poukaz_upraven', "$p[kod] e-mail $adr → $m (podle poslední objednávky se stejným telefonem)", 'systém'); $n++;
                break;
            }
        }
    return $n;
}

/** Na pozadí nejvýš jednou za 15 minut (spouští ho otevřená kartotéka a tablety, stejně jako platby). */
function nedor_tik(): void
{
    try {
        q("INSERT OR IGNORE INTO posta_nast(klic,hodnota) VALUES('nedor.tik','0')");
        if (q("UPDATE posta_nast SET hodnota=? WHERE klic='nedor.tik' AND CAST(hodnota AS INTEGER) <= ?", [(string)time(), time() - 900])->rowCount() < 1) return;
    } catch (Throwable $e) { return; }
    register_shutdown_function(function (): void {
        while (ob_get_level() > 0) @ob_end_flush();
        @flush();
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
        try { nedor_nacti(); } catch (Throwable $e) { error_log('nedoručené: ' . $e->getMessage()); }
        try { if (is_file(__DIR__ . '/odstoupeni.php')) { require_once __DIR__ . '/odstoupeni.php'; ods_tik(); } } catch (Throwable $e) { error_log('odstoupení: ' . $e->getMessage()); }
        try { if (function_exists('storno_tik')) { dotaz_tabulka(); storno_tik(); } } catch (Throwable $e) { error_log('storno: ' . $e->getMessage()); }
        try { dotaz_tik(); } catch (Throwable $e) { error_log('dotaz: ' . $e->getMessage()); }
    });
}

/** Ruční spuštění a výpis pro kontrolu: data/nedorucene.req → data/nedorucene.json. */
function nedor_spust(): void
{
    try { dotaz_omluva_spust(); } catch (Throwable $e) { error_log('dotaz omluva: ' . $e->getMessage()); }
    try { dotaz_spust(); } catch (Throwable $e) { error_log('dotaz: ' . $e->getMessage()); }
    $dir = dirname(cfg()['db_path']);
    if (!is_file("$dir/nedorucene.req")) return;
    @unlink("$dir/nedorucene.req");
    $r = nedor_nacti(true);
    $r['otevrene'] = array_map(fn($x) => $x + ['poukazy' => array_column($x['poukazy_radky'], 'kod'), 'dalsi' => array_merge(...array_map('nedor_dalsi', $x['poukazy_radky']) ?: [[]])], nedor_otevrene());
    foreach ($r['otevrene'] as &$x) unset($x['poukazy_radky']);
    unset($x);
    $r['vse'] = q('SELECT prijato, adresa, predmet, duvod, detail, email_id, vyreseno, vyresil FROM nedorucene ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    @file_put_contents("$dir/nedorucene.json", json_encode(['cas' => nyni()] + $r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Poukazy, kterých se vrácený e-mail opravdu týká (kód poukazu nebo číslo objednávky v předmětu). Vánoční přání apod. o poukazu nic neříká. */
function nedor_poukazy(array $n): array
{
    $pr = (string)$n['predmet'];
    if (preg_match('~\b(TM-[A-Z0-9-]+)\b~', $pr, $m)) return q('SELECT * FROM poukazy WHERE kod=?', [$m[1]])->fetchAll();
    if (preg_match('~poukazu\s+č\.\s*(\d{1,10})\b~u', $pr, $m)) return q("SELECT * FROM poukazy WHERE vs=? OR (COALESCE(vs,'')='' AND CAST(id AS TEXT)=?)", [$m[1], $m[1]])->fetchAll();
    return [];
}

/** Vrátil se jen e-mail z rozesílky (přání, sleva)? Ten je nedůležitý – o poukaz ani termín nejde. */
function nedor_hromadny(array $n): bool
{
    if (nedor_poukazy($n)) return false;
    if ($n['email_id'] && qv("SELECT 1 FROM emaily WHERE id=? AND priloha_nazev='__html__'", [$n['email_id']])) return true;
    try { return (bool)qv('SELECT 1 FROM rozesilky WHERE predmet=? LIMIT 1', [$n['predmet']]); } catch (Throwable $e) { return false; }
}

/** Nevyřešené vrácené e-maily: jeden řádek na poukaz (poukazy_radky) a jeden na adresu u ostatní pošty.
 *  Vyřešené je i to, co už odešlo znovu na jinou adresu, která se nevrátila, nebo kde už je v kartě jiný e-mail. 'hromadny' = přání, slevy (jen na kartě zákazníka). */
function nedor_otevrene(): array
{
    static $mem = null; if ($mem !== null) return $mem;
    try {
        nedor_tabulka(); $pouk = []; $ost = [];
        foreach (q('SELECT * FROM nedorucene WHERE vyreseno IS NULL ORDER BY prijato DESC')->fetchAll(PDO::FETCH_ASSOC) as $n) {
            foreach ($pk = nedor_poukazy($n) as $p) {
                if (isset($pouk[$p['id']]) || in_array($p['stav'], ['zruseno', 'uplatneno', 'propadle'], true)) continue;
                // nezaplacená objednávka s už opraveným e-mailem: není co hlásit
                if ($p['stav'] === 'objednano' && trim((string)$p['objednal_email']) !== '' && mb_strtolower(trim($p['objednal_email'])) !== $n['adresa']) continue;
                $jinam = qv("SELECT 1 FROM emaily e WHERE (e.predmet LIKE ? OR (?<>'' AND e.predmet LIKE ?)) AND LOWER(e.komu)<>? AND e.ucet='zakaznici' AND e.stav='odeslano' AND e.id>?
                    AND NOT EXISTS (SELECT 1 FROM nedorucene x WHERE x.email_id=e.id) LIMIT 1", ['%' . $p['kod'] . '%', (string)$p['vs'], '%poukazu č. ' . $p['vs'], $n['adresa'], (int)$n['email_id']]);
                // objednávka se vrátila, ale novější e-mail k poukazu na stejnou adresu už prošel (třeba po uvolnění plné schránky)
                $proslo = $jinam ?: qv("SELECT 1 FROM emaily e WHERE e.predmet LIKE ? AND LOWER(e.komu)=? AND e.stav='odeslano' AND e.id>? AND e.odeslano<? AND NOT EXISTS (SELECT 1 FROM nedorucene x WHERE x.email_id=e.id) LIMIT 1",
                    ['%' . $p['kod'] . '%', $n['adresa'], (int)$n['email_id'], date('Y-m-d H:i:s', time() - 7200)]);
                if (!$proslo) $pouk[$p['id']] = ['poukazy_radky' => [$p], 'hromadny' => false] + $n;
            }
            if ($pk || isset($ost[$n['adresa']]) || !qv('SELECT 1 FROM zakaznici WHERE LOWER(email)=?', [$n['adresa']])) continue;
            $ost[$n['adresa']] = ['poukazy_radky' => [], 'hromadny' => nedor_hromadny($n) || str_contains($n['predmet'], 'doklad o zaplacení')] + $n;
        }
        foreach ($pouk as $x) unset($ost[$x['adresa']]);
        return $mem = array_merge(array_values($pouk), array_values($ost));
    } catch (Throwable $e) { error_log('nedoručené: ' . $e->getMessage()); return $mem = []; }
}

/** Vrácený e-mail k poukazu, nebo null. */
function nedor_poukaz(int $id): ?array
{
    foreach (nedor_otevrene() as $n) foreach ($n['poukazy_radky'] as $p) if ((int)$p['id'] === $id) return $n;
    return null;
}

/** Vrátil se tenhle odeslaný e-mail? */
function nedor_email(int $emailId): ?array
{
    try { nedor_tabulka(); return q1('SELECT * FROM nedorucene WHERE email_id=? ORDER BY id DESC LIMIT 1', [$emailId]) ?: null; } catch (Throwable $e) { return null; }
}

/** Rámeček na kartě zákazníka u e-mailu, který se vrátil a netýká se poukazu. */
function nedor_zak_html(string $adresa): string
{
    foreach (nedor_otevrene() as $n) if ($n['adresa'] === mb_strtolower($adresa) && !$n['poukazy_radky'])
        if ($n['hromadny'] && nedor_hromadny($n)) return '<p class="muted small">Nedůležité: vrátil se e-mail z rozesílky „' . h($n['predmet']) . '“ (' . h($n['duvod']) . ').</p>';
        else return '<div class="flash err">⚠️ <b>E-mail nedoručen</b> – ' . h($n['duvod']) . '. Zavolejte zákazníkovi a opravte e-mail v údajích.<form method="post" style="margin-top:8px">' . csrf_pole()
            . '<input type="hidden" name="akce" value="nedor_zak"><button class="btn">Vyřešeno</button></form></div>';
    return '';
}

/** Datum a stáří: „17. 12. 2026 (před 6 dny)“. */
function nedor_stari(string $cas): string
{
    $d = (int)round((strtotime(date('Y-m-d')) - strtotime(substr($cas, 0, 10))) / 86400);
    return date('j. n. Y', strtotime($cas)) . ' (' . ($d <= 0 ? 'dnes v ' . date('G:i', strtotime($cas)) : ($d === 1 ? 'včera' : "před $d dny")) . ')';
}

/** Jméno pro porovnání: bez diakritiky, malými písmeny, slova podle abecedy („Vorlíková Nela“ = „Nela Vorlikova“). */
function nedor_jmeno(string $j): string
{
    $j = strtr(mb_strtolower($j), ['á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n','ó'=>'o','ř'=>'r','š'=>'s','ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z','ä'=>'a','ö'=>'o','ü'=>'u']);
    $w = preg_split('~[^a-z]+~', $j, -1, PREG_SPLIT_NO_EMPTY); sort($w);
    return count($w) > 1 ? implode(' ', $w) : '';
}

/** Další poukazy téhož zákazníka (stejný telefon, e-mail nebo jméno) objednané od den předtím dál – nejspíš objednal znovu. */
function nedor_dalsi(array $p): array
{
    $t = fn($x) => strlen($c = preg_replace('~\D~', '', (string)$x)) >= 9 ? substr($c, -9) : '';
    $tel = $t($p['objednal_tel']); $mail = mb_strtolower(trim((string)$p['objednal_email'])); $jm = nedor_jmeno((string)$p['objednal_jmeno']); $o = [];
    foreach (q("SELECT id, kod, vs, stav, hodnota, platba, prevzeti, vytvoreno, objednal_tel, objednal_email, objednal_jmeno FROM poukazy WHERE id<>? AND stav<>'zruseno' AND vytvoreno>=? ORDER BY vytvoreno", [$p['id'], date('Y-m-d H:i:s', strtotime($p['vytvoreno'] . ' -1 day'))])->fetchAll(PDO::FETCH_ASSOC) as $x)
        if (($tel !== '' && $t($x['objednal_tel']) === $tel) || ($mail !== '' && mb_strtolower(trim((string)$x['objednal_email'])) === $mail) || ($jm !== '' && nedor_jmeno((string)$x['objednal_jmeno']) === $jm)) $o[] = $x;
    return $o;
}

/** Text „objednal znovu“ do rámečku, nebo ''. */
function nedor_dalsi_html(array $p): string
{
    if (!($d = nedor_dalsi($p))) return '';
    $o = '<div style="background:#fff;border-radius:8px;padding:8px 10px;margin:6px 0;color:#3b2a18"><b>🔁 Stejný zákazník má i další poukaz:</b>'; $zapl = false;
    foreach ($d as $x) {
        $z = $x['stav'] !== 'objednano'; $zapl = $zapl || $z;
        $o .= '<br><a href="/?r=poukaz&amp;id=' . (int)$x['id'] . '">' . h($x['kod']) . '</a> · ' . h(kc((int)$x['hodnota'])) . ' · ' . h(nedor_stari($x['vytvoreno'])) . ' · <b>' . ($z ? '✅ zaplaceno' : '⏳ nezaplaceno') . '</b>';
    }
    return $o . ($p['stav'] === 'objednano' && $zapl ? '<br><span class="small">' . (dotaz_vhodny($p) ? 'Nejspíš objednal znovu a zaplatil. Ověřte to a tenhle nezaplacený pak zrušte.' : 'Tenhle je na vyzvednutí v salonu: ověřte, jestli ho recepce už nevydala a jen to neoznačila.') . '</span>' : '') . dotaz_html($p) . '</div>';
}

/** Upozornění nahoře v Poukazech a v Přišlo z webu: jen poukazy, zaplacené první. Ostatní vrácená pošta je na kartě zákazníka. */
function nedor_banner(): string
{
    // objednávky na placení v salonu se nehlídají (recepce je v systému neoznačuje); nezaplacená objednávka převodem se ukáže až po 2 hodinách – do té doby může platba jen čekat na spárování
    $l = array_values(array_filter(nedor_otevrene(), fn($n) => $n['poukazy_radky'] && !($n['poukazy_radky'][0]['stav'] === 'objednano' && !poukaz_platba_prevodem($n['poukazy_radky'][0])) && ($n['poukazy_radky'][0]['stav'] !== 'objednano' || $n['poukazy_radky'][0]['vytvoreno'] <= date('Y-m-d H:i:s', time() - 7200))));
    if (!$l) return '';
    $rad = fn(array $n): int => $n['poukazy_radky'][0]['stav'] === 'objednano' ? 1 : (str_contains($n['predmet'], $n['poukazy_radky'][0]['kod']) ? 0 : 2);
    usort($l, fn($a, $b) => [$rad($a), $b['prijato']] <=> [$rad($b), $a['prijato']]);
    $o = '<div class="flash err" style="border:2px solid var(--err);border-left-width:8px"><b style="font-size:1.1rem">❗ DŮLEŽITÉ – e-mail k poukazu nedorazil (' . count($l) . ')</b><br><span class="small">Zavolejte zákazníkovi a opravte adresu.</span><ul style="list-style:none;margin:6px 0 0;padding:0">';
    foreach ($l as $n) {
        $p = $n['poukazy_radky'][0];
        [$stit, $barva] = [['ZAPLACENO, NEMÁ POUKAZ', '#b3261e'], ['NEZAPLACENO, ŠPATNÝ E-MAIL', '#b45309'], ['ŠPATNÝ E-MAIL', '#6b7280']][$rad($n)];
        $o .= '<li style="padding:8px 0;border-top:1px solid rgba(179,38,30,.25)"><span style="display:inline-block;background:' . $barva . ';color:#fff;font-weight:700;font-size:.75rem;padding:2px 8px;border-radius:6px;margin-bottom:4px">' . $stit . '</span><br>'
            . '<a href="/?r=poukaz&amp;id=' . (int)$p['id'] . '"><b>' . h(trim($p['objednal_jmeno']) ?: $p['kod']) . '</b></a> · ' . h($p['kod']) . ' · ' . h(kc((int)$p['hodnota']))
            . (trim((string)$p['objednal_tel']) !== '' ? ' · <a href="tel:' . h($p['objednal_tel']) . '">📞 ' . h(telefon_cz($p['objednal_tel'])) . '</a>' : '')
            . '<br><b>📅 ' . (($p['zdroj'] ?? '') === 'web' ? 'Objednáno ' : 'Vystaveno ') . h(nedor_stari($p['vytvoreno'])) . '</b><br>' . nedor_dalsi_html($p)
            . '<span class="small">' . h($n['adresa']) . ' – ' . h($n['duvod']) . '</span></li>';
    }
    return $o . '</ul></div>';
}

/** Rámeček na stránce poukazu: co se vrátilo, a rovnou oprava adresy s novým odesláním. */
function nedor_poukaz_html(array $p): string
{
    if (!($n = nedor_poukaz((int)$p['id']))) return '';
    $plat = $p['stav'] !== 'objednano';
    return '<section class="card" style="background:#fbe9e7;border-color:#e6b0aa"><h2 style="color:#8e1d15">❗ DŮLEŽITÉ – e-mail nedoručen</h2>'
        . '<p><b>📅 ' . (($p['zdroj'] ?? '') === 'web' ? 'Objednáno ' : 'Vystaveno ') . h(nedor_stari($p['vytvoreno'])) . '</b></p>' . nedor_dalsi_html($p) . '<p>Zpráva pro <b>' . h($n['adresa']) . '</b> se ' . h(date('j. n. Y', strtotime($n['prijato']))) . ' vrátila: ' . h($n['duvod']) . '. ' . ($plat ? (str_contains($n['predmet'], $p['kod']) ? 'Zákazník poukaz nejspíš nemá.' : 'Bylo to jen potvrzení objednávky – ověřte, že zákazník poukaz má.') : 'Údaje k platbě viděl jen na webu po objednání, e-mail s nimi nemá. Kdyby zaplatil, poukaz by na tuhle adresu nedorazil.') . '</p>'
        . (trim((string)$p['objednal_tel']) !== '' ? '<p><a class="btn" style="min-height:48px;display:inline-flex;align-items:center" href="tel:' . h($p['objednal_tel']) . '">📞 Zavolat ' . h(telefon_cz($p['objednal_tel'])) . '</a></p>' : '')
        . '<form method="post">' . csrf_pole() . '<input type="hidden" name="akce" value="nedor_posli"><label>Správný e-mail<input type="email" name="email" required value="' . h($n['adresa']) . '"></label>'
        . '<button class="btn primary">✉ Opravit a ' . ($plat ? 'poslat poukaz' : 'poslat údaje k platbě') . '</button></form>'
        . '<form method="post" style="margin-top:10px">' . csrf_pole() . '<input type="hidden" name="akce" value="nedor_hotovo"><button class="btn">Vyřešeno jinak (předáno osobně, WhatsApp…)</button></form>'
        . '<details style="margin-top:8px"><summary class="muted small" style="cursor:pointer">Co přesně napsal server</summary><p class="small" style="overflow-wrap:anywhere">' . h($n['detail']) . '</p></details></section>';
}

/** Akce z rámečku. Vrací true, když ji zpracovala. */
function nedor_poukaz_akce(string $akce, array $p): bool
{
    if (!in_array($akce, ['nedor_posli', 'nedor_hotovo'], true)) return false;
    $n = nedor_poukaz((int)$p['id']);
    if (!$n) { flash('Už je vyřešeno.'); return true; }
    if ($akce === 'nedor_posli') {
        $novy = trim((string)($_POST['email'] ?? '')); $stary = $n['adresa'];
        if (!filter_var($novy, FILTER_VALIDATE_EMAIL)) { flash('Zadejte platnou e-mailovou adresu.', 'err'); return true; }
        // opravit adresu všude, kde byla ta špatná (poukazy a karta zákazníka)
        if (mb_strtolower($novy) !== $stary) {
            q('UPDATE poukazy SET objednal_email=? WHERE id=? OR LOWER(objednal_email)=?', [$novy, $p['id'], $stary]);
            q('UPDATE zakaznici SET email=? WHERE LOWER(email)=?', [$novy, $stary]);
            zapis_log('poukaz_upraven', "$p[kod] e-mail $stary → $novy");
        }
        $p = q1('SELECT * FROM poukazy WHERE id=?', [$p['id']]);
        if ($p['stav'] === 'objednano') {
            poukaz_email_objednavka((int)$p['id']);
            $e = q1('SELECT stav, chyba FROM emaily WHERE LOWER(komu)=LOWER(?) ORDER BY id DESC LIMIT 1', [$novy]);
            $ok = ($e['stav'] ?? '') === 'odeslano'; flash($ok ? "Údaje k platbě odeslány na $novy." : 'Odeslání se nepovedlo: ' . ($e['chyba'] ?? ''), $ok ? 'ok' : 'err');
        } else { [$t, $typ] = poukaz_posli_emailem($p, $novy); $ok = $typ === 'ok'; flash($t, $typ); }
        if (!$ok) return true;
    } else flash('Označeno jako vyřešené.');
    // vyřešit jen zprávy k tomuto poukazu (stejná adresa může mít víc poukazů)
    foreach (q('SELECT * FROM nedorucene WHERE vyreseno IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $x)
        if (in_array((int)$p['id'], array_map('intval', array_column(nedor_poukazy($x), 'id')), true)) q('UPDATE nedorucene SET vyreseno=?, vyresil=? WHERE id=?', [nyni(), kdo(), $x['id']]);
    zapis_log('nedoruceny_email', $p['kod'] . ($akce === 'nedor_posli' ? ' posláno znovu' : ' vyřešeno jinak'));
    return true;
}
