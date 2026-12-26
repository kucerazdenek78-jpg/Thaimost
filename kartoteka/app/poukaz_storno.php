<?php
// Nezaplacená online objednávka poukazu se po lhůtě sama zruší (rozhodl Zdeněk 26. 12. 2026).
// Jen objednávky z webu placené převodem s poukazem na e-mail. Vyzvednutí a placení na prodejně ne: recepce mohla poukaz vydat a nezapsat to.
// Lhůta 5 dnů: 98 % plateb chodí do 2 dnů, zbytek zdrží víkendy a svátky, kdy převody mezi bankami stojí.

const STORNO_DNI = 5;

/** Od kdy pravidlo platí (první spuštění). Starší objednávky ne – zákazníci o lhůtě nevěděli. */
function storno_od(): string
{
    $od = (string)posta_n('storno.od', '');
    if ($od === '') { q("INSERT OR IGNORE INTO posta_nast(klic,hodnota) VALUES('storno.od',?)", [nyni()]); $od = (string)qv("SELECT hodnota FROM posta_nast WHERE klic='storno.od'"); }
    return $od;
}

/** Poslední den na zaplacení (Y-m-d), nebo null, když se objednávka sama neruší. Kdo si ji na náš dotaz nechal, má lhůtu od své odpovědi. */
function storno_do(array $p): ?string
{
    if (($p['stav'] ?? '') !== 'objednano' || ($p['zdroj'] ?? '') !== 'web' || !dotaz_vhodny($p)) return null;
    $od = (string)$p['vytvoreno'];
    if (($d = dotaz_poukaz((int)$p['id'])) && $d['odpoved'] === 'nechat' && (string)$d['odpoved_cas'] > $od) $od = (string)$d['odpoved_cas'];
    return $od < storno_od() ? null : date('Y-m-d', strtotime(substr($od, 0, 10) . ' +' . STORNO_DNI . ' days'));
}

function storno_datum(string $d): string { return date('j. n. Y', strtotime($d)); }

/** Čeká v platbách něco, co by k objednávce mohlo patřit (stejný VS, stejná částka, nebo platba, kterou systém nepřečetl)? */
function storno_platba_ceka(array $p): bool
{
    $od = substr((string)$p['vytvoreno'], 0, 10);
    return (bool)q1("SELECT 1 FROM platby WHERE stav NOT IN ('odchozi','ignorovano') AND (poukaz_id=? OR (poukaz_id IS NULL AND ((vs<>'' AND vs=?) OR (prijato>=? AND (castka_hal=? OR castka_hal IS NULL))))) LIMIT 1",
        [(int)$p['id'], (string)$p['vs'], $od, (int)$p['hodnota'] * 100]);
}

/** Na pozadí: 9–20 h, nejvýš 5 najednou, jen když se dnes platby z banky načetly bez chyby. */
function storno_tik(): void
{
    $od = storno_od();
    if ((int)date('G') < 9 || (int)date('G') >= 20) return;
    $pl = json_decode((string)posta_n('platby.stav', ''), true) ?: [];
    if (empty($pl['ok']) || (int)strtotime((string)($pl['cas'] ?? '')) < strtotime('today 08:00')) return;
    $n = 0;
    // starší objednávky, které si zákazník na dotaz nechal, mají novou lhůtu → vybírá se i podle odpovědi
    foreach (q("SELECT * FROM poukazy WHERE stav='objednano' AND zdroj='web' AND (vytvoreno>=? OR id IN (SELECT poukaz_id FROM poukaz_dotazy WHERE odpoved='nechat')) ORDER BY id", [$od])->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $do = storno_do($p);
        if ($do === null || $do >= date('Y-m-d') || storno_platba_ceka($p)) continue;
        if (!q("UPDATE poukazy SET stav='zruseno', poznamka=TRIM(COALESCE(poznamka,'') || ' ' || ?) WHERE id=? AND stav='objednano'", ['Zrušeno automaticky ' . date('j. n. Y') . ', platba nepřišla do ' . storno_datum($do) . '.', (int)$p['id']])->rowCount()) continue;
        zapis_log('poukaz_stav', "$p[kod] zruseno", 'systém (nezaplaceno)');
        try { poukaz_email_zruseno((int)$p['id'], 'objednano', 'protože k ní do ' . storno_datum($do) . ' nepřišla platba'); } catch (Throwable $e) { error_log('storno: ' . $e->getMessage()); }
        if (++$n >= 5) break;
    }
}

/** Řádek na kartě poukazu: do kdy čeká na platbu. */
function storno_html(array $p): string
{
    return ($d = storno_do($p)) === null ? '' : '<p class="small" style="margin:6px 0">⏳ Na platbu čeká do <b>' . h(storno_datum($d)) . '</b>, potom se objednávka sama zruší a zákazník dostane e-mail.</p>';
}
