<?php
// Správa → Konkurence: týdenní srovnání s konkurencí (cena tradiční thajské masáže 60 min + hodnocení na Google Mapách).
// Data nesbírá kartotéka sama: každé pondělí je do data/konkurence-nove.json vloží naplánovaná úloha (přes přístup k NAS).
// Při nejbližším načtení stránky se soubor převezme, porovná s minulým během, uloží do data/konkurence.json
// a souhrn se pošle e-mailem na adresy pro upozornění (Správa → Pošta). Soubor může vložit jen ten, kdo má přístup k NAS.
//
// Tvar souboru: {"datum":"2026-12-21","shrnuti":"…","zmeny":["…"],"poznamka":"…",
//   "salony":[{"nazev":"…","mesto":"…","nase":true,"cena60":800,"hvezdy":4.8,"recenzi":243,"web":"https://…"}, …]}
// cena60 / hvezdy / recenzi = null, když se údaj nepodařilo načíst.

function konkurence_soubor(): string { return dirname(cfg()['db_path']) . '/konkurence.json'; }

function konkurence_stav(): array
{
    $s = json_decode((string)@file_get_contents(konkurence_soubor()), true);
    return is_array($s) && isset($s['behy']) && is_array($s['behy']) ? $s : ['behy' => [], 'hash' => ''];
}

/** Očistí jeden běh z nahraného souboru; null = soubor není použitelný. */
function konkurence_ocisti(array $d): ?array
{
    $txt = fn($v, int $max) => mb_substr(trim(preg_replace('~\s+~u', ' ', strip_tags((string)$v))), 0, $max);
    $salony = [];
    foreach ((array)($d['salony'] ?? []) as $s) {
        if (!is_array($s) || $txt($s['nazev'] ?? '', 60) === '') continue;
        $web = (string)($s['web'] ?? '');
        $salony[] = [
            'nazev' => $txt($s['nazev'], 60), 'mesto' => $txt($s['mesto'] ?? '', 40), 'nase' => !empty($s['nase']),
            'cena60' => is_numeric($s['cena60'] ?? null) ? (int)$s['cena60'] : null,
            'hvezdy' => is_numeric($s['hvezdy'] ?? null) ? round((float)$s['hvezdy'], 1) : null,
            'recenzi' => is_numeric($s['recenzi'] ?? null) ? (int)$s['recenzi'] : null,
            'web' => preg_match('~^https://[^\s"<>]+$~', $web) ? mb_substr($web, 0, 300) : '',
        ];
        if (count($salony) >= 30) break;
    }
    if (!$salony) return null;
    $datum = (string)($d['datum'] ?? '');
    if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $datum)) $datum = date('Y-m-d');
    $zmeny = [];
    foreach ((array)($d['zmeny'] ?? []) as $z) { $z = $txt($z, 300); if ($z !== '') $zmeny[] = $z; if (count($zmeny) >= 40) break; }
    return ['datum' => $datum, 'prijato' => date('Y-m-d H:i:s'), 'shrnuti' => $txt($d['shrnuti'] ?? '', 300),
            'zmeny' => $zmeny, 'poznamka' => $txt($d['poznamka'] ?? '', 600), 'salony' => $salony];
}

/** K salonům aktuálního běhu doplní rozdíly proti minulému běhu (dcena, dhvezdy, drecenzi; null = není s čím srovnat). */
function konkurence_rozdily(array $beh, ?array $minule): array
{
    $stare = [];
    foreach ((array)($minule['salony'] ?? []) as $s) $stare[mb_strtolower($s['nazev'])] = $s;
    foreach ($beh['salony'] as &$s) {
        $m = $stare[mb_strtolower($s['nazev'])] ?? null;
        foreach (['cena60' => 'dcena', 'hvezdy' => 'dhvezdy', 'recenzi' => 'drecenzi'] as $k => $dk)
            $s[$dk] = ($m && $s[$k] !== null && ($m[$k] ?? null) !== null) ? round($s[$k] - $m[$k], 1) : null;
    }
    unset($s);
    return $beh;
}

/** Pořadí našeho salonu: [místo podle ceny (1 = nejlevnější), místo podle hvězdiček, místo podle počtu recenzí, počet salonů]. */
function konkurence_poradi(array $beh): array
{
    $my = null;
    foreach ($beh['salony'] as $s) if ($s['nase']) { $my = $s; break; }
    if (!$my) return [null, null, null, count($beh['salony'])];
    $misto = function (string $k, bool $min) use ($beh, $my) {
        if ($my[$k] === null) return null;
        $p = 1;
        foreach ($beh['salony'] as $s) if (!$s['nase'] && $s[$k] !== null && ($min ? $s[$k] < $my[$k] : $s[$k] > $my[$k])) $p++;
        return $p;
    };
    return [$misto('cena60', true), $misto('hvezdy', false), $misto('recenzi', false), count($beh['salony'])];
}

function konkurence_znam(?float $d, string $j = ''): string
{
    if ($d === null) return '';
    if (abs($d) < 0.05) return 'beze změny';
    return ($d > 0 ? '+' : '−') . str_replace('.', ',', (string)abs($d)) . $j;
}

/** Text e-mailu se souhrnem běhu. */
function konkurence_email_text(array $beh): string
{
    [$pc, $ph, $pr, $n] = konkurence_poradi($beh);
    $r = ['Týdenní kontrola konkurence – ' . date('j. n. Y', strtotime($beh['datum'])), ''];
    if ($beh['shrnuti'] !== '') { $r[] = $beh['shrnuti']; $r[] = ''; }
    if ($beh['zmeny']) { $r[] = 'CO SE ZMĚNILO'; foreach ($beh['zmeny'] as $z) $r[] = ' • ' . $z; $r[] = ''; }
    $r[] = 'JAK SI STOJÍME';
    if ($pc) $r[] = " • cena tradiční thajské 60 min: $pc. nejlevnější z $n salonů";
    if ($ph) $r[] = " • hvězdičky na Googlu: $ph. místo z $n";
    if ($pr) $r[] = " • počet recenzí na Googlu: $pr. místo z $n";
    $r[] = '';
    $r[] = 'CENA TRADIČNÍ THAJSKÉ MASÁŽE 60 MIN';
    $s1 = $beh['salony'];
    usort($s1, fn($a, $b) => ($a['cena60'] ?? 99999) <=> ($b['cena60'] ?? 99999));
    foreach ($s1 as $s) {
        $d = konkurence_znam($s['dcena'] ?? null, ' Kč');
        $r[] = ' • ' . ($s['nase'] ? '>> ' : '') . $s['nazev'] . ($s['mesto'] !== '' ? " ({$s['mesto']})" : '') . ': '
             . ($s['cena60'] === null ? 'nenačteno' : $s['cena60'] . ' Kč') . ($d !== '' && $d !== 'beze změny' ? "  [$d]" : '');
    }
    $r[] = '';
    $r[] = 'HODNOCENÍ NA GOOGLE MAPÁCH';
    $s2 = $beh['salony'];
    usort($s2, fn($a, $b) => [($b['hvezdy'] ?? 0), ($b['recenzi'] ?? 0)] <=> [($a['hvezdy'] ?? 0), ($a['recenzi'] ?? 0)]);
    foreach ($s2 as $s) {
        $x = [];
        $dh = konkurence_znam($s['dhvezdy'] ?? null); if ($dh !== '' && $dh !== 'beze změny') $x[] = "hvězdičky $dh";
        $dr = $s['drecenzi'] ?? null; if ($dr !== null && abs($dr) >= 1) $x[] = konkurence_znam($dr) . ' recenzí za týden';
        $r[] = ' • ' . ($s['nase'] ? '>> ' : '') . $s['nazev'] . ($s['mesto'] !== '' ? " ({$s['mesto']})" : '') . ': '
             . ($s['hvezdy'] === null ? 'nenačteno' : str_replace('.', ',', number_format($s['hvezdy'], 1)) . ' ★, ' . (int)$s['recenzi'] . ' recenzí')
             . ($x ? '  [' . implode(', ', $x) . ']' : '');
    }
    if ($beh['poznamka'] !== '') { $r[] = ''; $r[] = 'Poznámka: ' . $beh['poznamka']; }
    $r[] = '';
    $r[] = '>> = Thai Most. Celý přehled s historií: Správa → Konkurence (/?r=konkurence).';
    return implode("\n", $r);
}

/** Převezme nově nahraný soubor data/konkurence-nove.json (volá se při každém načtení stránky; bez souboru nedělá nic). */
function konkurence_tik(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/konkurence-nove.json";
    if (!is_file($f)) return;
    $obsah = (string)@file_get_contents($f);
    $hash = hash('sha256', $obsah);
    $stav = konkurence_stav();
    $smazano = @unlink($f);
    if (($stav['hash'] ?? '') === $hash) return;   // už převzato (soubor nešel smazat – práva na NAS)
    $stav['hash'] = $hash;
    $beh = konkurence_ocisti((array)json_decode($obsah, true));
    if ($beh) {
        $beh = konkurence_rozdily($beh, $stav['behy'][0] ?? null);
        array_unshift($stav['behy'], $beh);
        $stav['behy'] = array_slice($stav['behy'], 0, 60);
    }
    $stav['posledni'] = date('Y-m-d H:i:s') . ($beh ? ' převzato' : ' soubor není použitelný') . ($smazano ? '' : ' (soubor nešel smazat)');
    @file_put_contents(konkurence_soubor(), json_encode($stav, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    if (!$beh) return;
    try {
        $predmet = 'Konkurence ' . date('j. n.', strtotime($beh['datum'])) . ' – ' . ($beh['shrnuti'] !== '' ? $beh['shrnuti'] : 'týdenní kontrola');
        foreach (posta_upozorneni() as $adr) posli_email($adr, mb_substr($predmet, 0, 150), konkurence_email_text($beh), null, 'interni');
    } catch (Throwable $e) {}
}

function stranka_konkurence(array $u): void
{
    vyzaduj_tym();   // admin nebo hlavní pracovník
    $stav = konkurence_stav();
    $beh = $stav['behy'][0] ?? null;
    $cs = fn($v) => str_replace('.', ',', number_format((float)$v, 1));
    $sipka = function ($d, string $j, bool $rustJeDobre) {
        if ($d === null || abs($d) < 0.05) return '';
        $dobre = ($d > 0) === $rustJeDobre;
        return ' <span style="font-weight:700;color:' . ($dobre ? '#15803d' : '#b91c1c') . '">' . ($d > 0 ? '▲ +' : '▼ −') . str_replace('.', ',', (string)abs($d)) . $j . '</span>';
    };
    hlavicka('Konkurence', 'konkurence'); ?>
    <style>
      .kk-tbl td,.kk-tbl th{padding:8px 10px;text-align:left;vertical-align:middle}
      .kk-tbl td.c,.kk-tbl th.c{text-align:right;white-space:nowrap}
      .kk-my td{background:#fff7e6;font-weight:700}
      .kk-bar{height:8px;border-radius:4px;background:#e5e7eb;min-width:80px;overflow:hidden}
      .kk-bar i{display:block;height:100%;background:#9ca3af}.kk-my .kk-bar i{background:#d97706}
      .kk-dl{display:flex;flex-wrap:wrap;gap:10px;margin:10px 0}
      .kk-dl div{flex:1 1 150px;background:#f6f3ee;border-radius:12px;padding:12px 14px}
      .kk-dl b{display:block;font-size:26px;line-height:1.1}.kk-wrap{overflow-x:auto}
    </style>
    <section class="card">
      <h2>🔎 Konkurence – ceny a hodnocení</h2>
      <p class="muted small">Každé pondělí ráno se porovná cena tradiční thajské masáže na 60 minut a hodnocení na Google Mapách u salonů v Mostě, Litvínově a Žatci.
        Souhrn přijde e-mailem na adresy pro upozornění (<a href="/?r=nastaveni&amp;sekce=posta">Správa → Pošta</a>).</p>
      <?php if (!$beh): ?>
        <p>Zatím nepřišla žádná data. První přehled se objeví po nejbližší pondělní kontrole.</p>
      <?php else: [$pc, $ph, $pr, $n] = konkurence_poradi($beh); ?>
        <p><b>Stav k <?= h(date('j. n. Y', strtotime($beh['datum']))) ?>.</b> <?= h($beh['shrnuti']) ?></p>
        <div class="kk-dl">
          <div><span class="muted small">Cena 60 min</span><b><?= $pc ? $pc . '.' : '–' ?></b><span class="small">nejlevnější z <?= $n ?></span></div>
          <div><span class="muted small">Hvězdičky Google</span><b><?= $ph ? $ph . '.' : '–' ?></b><span class="small">místo z <?= $n ?></span></div>
          <div><span class="muted small">Počet recenzí</span><b><?= $pr ? $pr . '.' : '–' ?></b><span class="small">místo z <?= $n ?></span></div>
        </div>
        <?php if ($beh['zmeny']): ?><h3>Co se změnilo</h3><ul><?php foreach ($beh['zmeny'] as $z): ?><li><?= h($z) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php endif; ?>
    </section>
    <?php if ($beh):
        $s1 = $beh['salony']; usort($s1, fn($a, $b) => ($a['cena60'] ?? 99999) <=> ($b['cena60'] ?? 99999));
        $maxC = max(1, max(array_map(fn($s) => (int)$s['cena60'], $s1)));
        $s2 = $beh['salony']; usort($s2, fn($a, $b) => [($b['hvezdy'] ?? 0), ($b['recenzi'] ?? 0)] <=> [($a['hvezdy'] ?? 0), ($a['recenzi'] ?? 0)]);
        $maxR = max(1, max(array_map(fn($s) => (int)$s['recenzi'], $s2))); ?>
    <section class="card">
      <h2>Cena tradiční thajské masáže 60 min</h2>
      <div class="kk-wrap"><table class="tbl kk-tbl">
        <tr><th>Salon</th><th>Město</th><th class="c">Cena</th><th style="width:35%"></th></tr>
        <?php foreach ($s1 as $s): ?>
        <tr class="<?= $s['nase'] ? 'kk-my' : '' ?>">
          <td><?= $s['web'] !== '' && !$s['nase'] ? '<a href="' . h($s['web']) . '" target="_blank" rel="noopener noreferrer">' . h($s['nazev']) . '</a>' : h($s['nazev']) ?></td>
          <td><?= h($s['mesto']) ?></td>
          <td class="c"><?= $s['cena60'] === null ? '<span class="muted">nenačteno</span>' : (int)$s['cena60'] . ' Kč' . $sipka($s['dcena'] ?? null, ' Kč', (bool)!$s['nase']) ?></td>
          <td><?php if ($s['cena60'] !== null): ?><div class="kk-bar"><i style="width:<?= round($s['cena60'] / $maxC * 100) ?>%"></i></div><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
      <p class="muted small">Zelená šipka = změna v náš prospěch (konkurent zdražil), červená = konkurent zlevnil.</p>
    </section>
    <section class="card">
      <h2>Hodnocení na Google Mapách</h2>
      <div class="kk-wrap"><table class="tbl kk-tbl">
        <tr><th>Salon</th><th>Město</th><th class="c">Hvězdičky</th><th class="c">Recenzí</th><th style="width:30%"></th></tr>
        <?php foreach ($s2 as $s): ?>
        <tr class="<?= $s['nase'] ? 'kk-my' : '' ?>">
          <td><?= h($s['nazev']) ?></td>
          <td><?= h($s['mesto']) ?></td>
          <td class="c"><?= $s['hvezdy'] === null ? '<span class="muted">nenačteno</span>' : $cs($s['hvezdy']) . ' ★' . $sipka($s['dhvezdy'] ?? null, '', (bool)$s['nase']) ?></td>
          <td class="c"><?= $s['recenzi'] === null ? '' : (int)$s['recenzi'] . $sipka($s['drecenzi'] ?? null, '', (bool)$s['nase']) ?></td>
          <td><?php if ($s['recenzi'] !== null): ?><div class="kk-bar"><i style="width:<?= round($s['recenzi'] / $maxR * 100) ?>%"></i></div><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
      <p class="muted small">Zdroj: Google Mapy. Pruh ukazuje počet recenzí.</p>
      <?php if ($beh['poznamka'] !== ''): ?><p class="muted small">Poznámka: <?= h($beh['poznamka']) ?></p><?php endif; ?>
    </section>
    <?php if (count($stav['behy']) > 1): ?>
    <section class="card">
      <h2>Historie kontrol</h2>
      <div class="kk-wrap"><table class="tbl kk-tbl">
        <tr><th>Datum</th><th>Souhrn</th><th class="c">Naše cena</th><th class="c">Naše hodnocení</th></tr>
        <?php foreach ($stav['behy'] as $b): $my = null; foreach ($b['salony'] as $s) if ($s['nase']) $my = $s; ?>
        <tr><td style="white-space:nowrap"><?= h(date('j. n. Y', strtotime($b['datum']))) ?></td>
          <td><?= h($b['shrnuti']) ?><?php if ($b['zmeny']): ?><div class="muted small"><?= h(implode(' · ', $b['zmeny'])) ?></div><?php endif; ?></td>
          <td class="c"><?= $my && $my['cena60'] !== null ? (int)$my['cena60'] . ' Kč' : '' ?></td>
          <td class="c"><?= $my && $my['hvezdy'] !== null ? $cs($my['hvezdy']) . ' ★ / ' . (int)$my['recenzi'] : '' ?></td></tr>
        <?php endforeach; ?>
      </table></div>
    </section>
    <?php endif; endif;
    paticka();
}
