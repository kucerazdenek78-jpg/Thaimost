<?php
// Historie poukazu: kdo ho vystavil, vydal, uplatnil… Skládá se z logu, plateb, čerpání – proto je vidět i u starších poukazů.

/** Jméno z logu pro lidi: čtečka Prodejna je bez přihlášení, u starších záznamů se ukáže, kdo měl směnu. */
function ph_kdo(string $kdo, string $cas, string $akce = ''): string
{
    if ($kdo !== '' && !in_array($kdo, ['web', 'neurčeno'], true)) return $kdo;
    if ($akce !== 'poukaz_vydan_prodejna') return $kdo === 'neurčeno' ? 'neurčeno' : 'systém';
    $sm = function_exists('rh_na_smene') ? rh_na_smene($cas) : '';
    return 'čtečka Prodejna' . ($sm !== '' ? ' (na směně ' . $sm . ')' : ' (jméno se tehdy nezapisovalo)');
}

/** Události poukazu od nejstarší: [['cas', 'text', 'kdo', 'vydani' => bool], …]. */
function poukaz_historie(array $p): array
{
    $id = (int)$p['id']; $kod = (string)$p['kod']; $o = [];
    $log = q("SELECT cas, kdo, akce, detail FROM log WHERE akce LIKE 'poukaz_%' AND akce<>'poukaz_motivy' AND (detail=? OR substr(detail,1,?) IN (?,?)) ORDER BY id",
        [$kod, mb_strlen($kod) + 1, $kod . ' ', $kod . ':'])->fetchAll();
    $maVydani = false; $novy = null;
    foreach ($log as $l) {
        $d = trim(mb_substr($l['detail'], mb_strlen($kod) + 1)); $kdo = ph_kdo((string)$l['kdo'], $l['cas'], $l['akce']); $v = false;
        switch ($l['akce']) {
            case 'poukaz_novy': $novy = count($o); $t = ($p['platba'] === 'darek' ? '🎁 Vystaven jako dárek od salonu' : 'Vystaven na recepci') . ($d === 'vydano' ? ' a rovnou vydán zákazníkovi' : ''); $v = $d === 'vydano'; break;
            case 'poukaz_stav': $t = 'Stav změněn na „' . (STAVY_POUKAZU[$d] ?? $d) . '“'; $v = $d === 'vydano'; break;
            case 'poukaz_vydan_recepce': case 'poukaz_vydan_prodejna': $t = 'Vydán zákazníkovi, ' . $d . ($l['akce'] === 'poukaz_vydan_prodejna' ? ' · přes Prodejnu' : ''); $v = true; break;
            case 'poukaz_vydan_email': $t = 'Aktivován po zaplacení a poslán e-mailem'; $v = true; break;
            case 'poukaz_email': $t = 'Poslán e-mailem ' . $d; break;
            case 'poukaz_upraven': $t = 'Upraveny údaje: ' . $d; break;
            case 'poukaz_cislo': $t = 'Zapsáno číslo tištěného poukazu ' . $d; $v = true; break;
            case 'poukaz_po_platbe': $v = str_contains($d, 'aktivován') && !array_filter($log, fn($x) => $x['akce'] === 'poukaz_vydan_email'); $t = $v ? 'Aktivován po zaplacení a poslán e-mailem' : 'Po platbě: ' . $d; if ($v) $kdo = 'systém'; break;
            default: continue 2;   // uplatnění je v pohybech
        }
        $maVydani = $maVydani || $v;
        $o[] = ['cas' => $l['cas'], 'text' => $t, 'kdo' => $kdo, 'vydani' => $v];
    }
    // dřív se u poukazu vystaveného na recepci jako „zaplaceno a předáno“ vydání zvlášť nezapisovalo
    if (!$maVydani && $novy !== null && in_array($p['stav'], ['vydano', 'uplatneno', 'propadle'], true)) { $o[$novy]['text'] = 'Vystaven na recepci a vydán zákazníkovi'; $o[$novy]['vydani'] = true; }
    if ($novy === null) $o[] = ['cas' => $p['vytvoreno'], 'text' => ($p['zdroj'] ?? '') === 'web' ? 'Objednán na webu' : 'Vytvořen', 'kdo' => ($p['zdroj'] ?? '') === 'web' ? (trim((string)$p['objednal_jmeno']) ?: 'zákazník') : 'neurčeno', 'vydani' => false];
    foreach (q("SELECT prijato, sparovano, sparoval, castka_hal FROM platby WHERE poukaz_id=? AND stav='sparovano'", [$id])->fetchAll() as $x)
        $o[] = ['cas' => $x['sparovano'], 'text' => 'Zaplacen převodem ' . kc((int)round($x['castka_hal'] / 100)) . ' (přišlo ' . date('j. n. Y', strtotime($x['prijato'])) . ')', 'kdo' => ph_kdo((string)$x['sparoval'], $x['sparovano']), 'vydani' => false];
    if (function_exists('eet_tabulky')) { eet_tabulky();
        foreach (q("SELECT cas, castka, zpusob, kdo, typ FROM eet_trzby WHERE poukaz_id=? AND prostredi='ostry' AND typ IN ('poukaz_prodej','storno') AND cerpano IS NULL", [$id])->fetchAll() as $x)
            $o[] = ['cas' => $x['cas'], 'text' => ($x['typ'] === 'storno' ? 'Storno platby ' : 'Peníze přijaty na místě: ') . eet_kc((int)$x['castka']) . ' · ' . (EET_ZPUSOBY[$x['zpusob']] ?? $x['zpusob']), 'kdo' => $x['kdo'], 'vydani' => false]; }
    foreach (q('SELECT * FROM poukaz_pohyby WHERE poukaz_id=?', [$id])->fetchAll() as $x)
        $o[] = ['cas' => $x['cas'], 'text' => 'Čerpáno ' . kc(abs((int)$x['castka'])) . ($x['poznamka'] !== '' ? ' – ' . $x['poznamka'] : ''), 'kdo' => ph_kdo((string)$x['kdo'], $x['cas']), 'vydani' => false, 'rez' => $x['rezervace_id']];
    foreach ($o as $i => &$e) $e['i'] = $i; unset($e);
    usort($o, fn($a, $b) => [$a['cas'], $a['i']] <=> [$b['cas'], $b['i']]);
    return $o;
}

/** Kdo poukaz vydal (poslední vydání): [kdo, čas] nebo null. */
function poukaz_vydal(array $historie): ?array
{
    foreach (array_reverse($historie) as $e) if ($e['vydani']) return [$e['kdo'], $e['cas']];
    return null;
}

/** Pro seznam poukazů: [kód => kdo vydal] jedním dotazem. */
function poukaz_vydal_mapa(): array
{
    static $m = null; if ($m !== null) return $m; $m = [];
    foreach (q("SELECT cas, kdo, akce, detail FROM log WHERE akce IN ('poukaz_novy','poukaz_stav','poukaz_vydan_recepce','poukaz_vydan_prodejna','poukaz_vydan_email','poukaz_cislo','poukaz_po_platbe') ORDER BY id")->fetchAll() as $l) {
        [$kod, $d] = array_pad(explode(' ', $l['detail'], 2), 2, ''); $kod = rtrim($kod, ':');
        if ($l['akce'] === 'poukaz_stav' && $d !== 'vydano') continue;
        if ($l['akce'] === 'poukaz_po_platbe') { if (str_contains($d, 'aktivován')) $m[$kod] = 'systém'; continue; }
        $m[$kod] = $l['akce'] === 'poukaz_vydan_prodejna' && $l['kdo'] === 'web' ? 'čtečka Prodejna' : ph_kdo((string)$l['kdo'], $l['cas'], $l['akce']);
    }
    return $m;
}

function poukaz_historie_karta(array $h): string
{
    $o = '<section class="card" id="historie"><h2>🕘 Historie poukazu</h2><table class="tbl"><tr><th>Kdy</th><th>Co</th><th>Kdo</th></tr>';
    foreach (array_reverse($h) as $e) $o .= '<tr><td style="white-space:nowrap">' . h(date('j. n. Y H:i', strtotime($e['cas']))) . '</td><td>' . ($e['vydani'] ? '<b>' . h($e['text']) . '</b>' : h($e['text']))
        . (!empty($e['rez']) ? ' · <a href="/?r=rezervace&amp;id=' . (int)$e['rez'] . '">otevřít</a>' : '') . '</td><td><b>' . h($e['kdo']) . '</b></td></tr>';
    return $o . '</table></section>';
}
