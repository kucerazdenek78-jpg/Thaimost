<?php
// Správa → Přehledy: měsíční čísla salonu (poukazy, žádosti z webu, návštěvy, noví zákazníci) s grafy.
// Jen čtení z kartotéky, nic se nezapisuje. Vzorová data (zdroj = 'vzor') se nepočítají. Pro admina a hlavního pracovníka.

/** Klíče měsíců „YYYY-MM“ za posledních $n měsíců včetně aktuálního, od nejstaršího. */
function prehledy_mesice(int $n): array
{
    $out = [];
    $d = new DateTime('first day of this month');
    $d->modify('-' . ($n - 1) . ' months');
    for ($i = 0; $i < $n; $i++) { $out[] = $d->format('Y-m'); $d->modify('+1 month'); }
    return $out;
}

/** Dotaz „mesic, sloupce…“ → pole [mesic => řádek]. */
function prehledy_dotaz(string $sql, array $p = []): array
{
    $out = [];
    foreach (q($sql, $p)->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['m']] = $r;
    return $out;
}

function prehledy_mesic_txt(string $m, bool $kratky = false): string
{
    $nazvy = $kratky ? ['led', 'úno', 'bře', 'dub', 'kvě', 'čvn', 'čvc', 'srp', 'zář', 'říj', 'lis', 'pro']
                     : ['leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];
    [$r, $mm] = explode('-', $m);
    return $nazvy[(int)$mm - 1] . ($kratky ? ' ' . substr($r, 2) : ' ' . $r);
}

/** Sloupcový graf (SVG): $rady = [['nazev' => …, 'barva' => …, 'data' => [mesic => číslo]], …] – řady se skládají na sebe. */
function prehledy_graf(array $mesice, array $rady, string $jednotka = ''): string
{
    $W = 720; $H = 220; $L = 8; $P = 8; $T = 22; $B = 30;
    $n = count($mesice);
    $max = 0;
    foreach ($mesice as $m) { $s = 0; foreach ($rady as $r) $s += (float)($r['data'][$m] ?? 0); $max = max($max, $s); }
    if ($max <= 0) return '<p class="muted small">Zatím žádná data.</p>';
    $krok = ($W - $L - $P) / $n; $sirka = min(42, $krok * 0.66);
    $vyska = $H - $T - $B;
    $fmt = fn($v) => number_format((float)$v, 0, ',', ' ');
    $s = '<svg class="ph-graf" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" preserveAspectRatio="xMidYMid meet">';
    $s .= '<line x1="' . $L . '" y1="' . ($H - $B) . '" x2="' . ($W - $P) . '" y2="' . ($H - $B) . '" stroke="#e4d9cc"/>';
    foreach ($mesice as $i => $m) {
        $x = $L + $i * $krok + ($krok - $sirka) / 2; $y = $H - $B; $soucet = 0; $tip = [];
        foreach ($rady as $r) {
            $v = (float)($r['data'][$m] ?? 0); if ($v <= 0) continue;
            $h = $v / $max * $vyska; $y -= $h; $soucet += $v;
            $tip[] = $r['nazev'] . ': ' . $fmt($v) . ($jednotka ? ' ' . $jednotka : '');
            $s .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($sirka, 1) . '" height="' . round($h, 1) . '" rx="3" fill="' . $r['barva'] . '"><title>' . h(prehledy_mesic_txt($m) . ' – ' . $r['nazev'] . ': ' . $fmt($v) . ($jednotka ? ' ' . $jednotka : '')) . '</title></rect>';
        }
        if ($soucet > 0) $s .= '<text x="' . round($x + $sirka / 2, 1) . '" y="' . round($y - 5, 1) . '" text-anchor="middle" font-size="11" fill="#2b2520">' . h($soucet >= 10000 ? number_format($soucet / 1000, $soucet >= 100000 ? 0 : 1, ',', ' ') . ' tis.' : $fmt($soucet)) . '</text>';
        $s .= '<text x="' . round($x + $sirka / 2, 1) . '" y="' . ($H - 10) . '" text-anchor="middle" font-size="11" fill="#7d7067">' . h(prehledy_mesic_txt($m, true)) . '</text>';
    }
    $s .= '</svg>';
    if (count($rady) > 1) {
        $s .= '<p class="ph-leg">';
        foreach ($rady as $r) $s .= '<span><i style="background:' . $r['barva'] . '"></i>' . h($r['nazev']) . '</span>';
        $s .= '</p>';
    }
    return $s;
}

/** Dlaždice: hodnota tohoto měsíce + srovnání s minulým měsícem. */
function prehledy_dlazdice(string $nazev, $ted, $minule, string $jednotka = '', string $pozn = ''): string
{
    $fmt = fn($v) => number_format((float)$v, 0, ',', ' ') . ($jednotka ? ' ' . $jednotka : '');
    $ted = (float)$ted; $minule = (float)$minule;
    if ($minule > 0) { $p = round(($ted - $minule) / $minule * 100); $zm = ($p > 0 ? '▲ +' : ($p < 0 ? '▼ ' : '• ')) . $p . ' %'; $tr = $p > 0 ? 'nahoru' : ($p < 0 ? 'dolu' : ''); }
    else { $zm = $ted > 0 ? '▲ nově' : '•'; $tr = $ted > 0 ? 'nahoru' : ''; }
    return '<div class="ph-dl"><span class="ph-n">' . h($nazev) . '</span><b>' . h($fmt($ted)) . '</b>'
        . '<span class="ph-zm ' . $tr . '">' . h($zm) . '</span> <span class="muted small">minulý měsíc ' . h($fmt($minule)) . '</span>'
        . ($pozn !== '' ? '<br><span class="muted small">' . h($pozn) . '</span>' : '') . '</div>';
}

function stranka_prehledy(array $u): void
{
    vyzaduj_tym();   // admin nebo hlavní pracovník
    $n = (int)($_GET['m'] ?? 12);
    if (!in_array($n, [6, 12, 24], true)) $n = 12;
    $mesice = prehledy_mesice($n);
    $od = $mesice[0] . '-01';

    // Poukazy podle měsíce objednání. „Prodané“ = zaplacené (zaplaceno / vydáno / uplatněno / propadlé).
    $pk = prehledy_dotaz("SELECT strftime('%Y-%m', vytvoreno) AS m,
            SUM(CASE WHEN stav IN ('zaplaceno','vydano','uplatneno','propadle') THEN 1 ELSE 0 END) AS ks,
            SUM(CASE WHEN stav IN ('zaplaceno','vydano','uplatneno','propadle') THEN hodnota ELSE 0 END) AS kc,
            SUM(CASE WHEN stav IN ('zaplaceno','vydano','uplatneno','propadle') AND zdroj='web' THEN 1 ELSE 0 END) AS ks_web,
            SUM(CASE WHEN stav IN ('zaplaceno','vydano','uplatneno','propadle') AND zdroj='web' THEN hodnota ELSE 0 END) AS kc_web,
            SUM(CASE WHEN stav='objednano' THEN 1 ELSE 0 END) AS ceka_ks,
            SUM(CASE WHEN stav='objednano' THEN hodnota ELSE 0 END) AS ceka_kc,
            SUM(CASE WHEN stav='objednano' AND platba LIKE '%převod%' THEN 1 ELSE 0 END) AS ceka_prevod_ks,
            SUM(CASE WHEN stav='objednano' AND platba LIKE '%převod%' THEN hodnota ELSE 0 END) AS ceka_prevod_kc,
            SUM(CASE WHEN stav='zruseno' THEN 1 ELSE 0 END) AS zruseno_ks
        FROM poukazy WHERE zdroj<>'vzor' AND COALESCE(platba,'')<>'darek' AND vytvoreno >= ? GROUP BY m", [$od]);
    // Uplatněné poukazy (čerpání) podle měsíce, kdy se čerpalo
    $cerp = prehledy_dotaz("SELECT strftime('%Y-%m', pp.cas) AS m, -SUM(pp.castka) AS kc, COUNT(DISTINCT pp.poukaz_id) AS ks
        FROM poukaz_pohyby pp JOIN poukazy p ON p.id=pp.poukaz_id WHERE pp.castka < 0 AND p.zdroj<>'vzor' AND COALESCE(p.platba,'')<>'darek' AND pp.cas >= ? GROUP BY m", [$od]);
    // Žádosti o masáž z webu podle měsíce, kdy přišly; hodnota = cena z rezervace, jinak z ceníku vybrané masáže
    $web = prehledy_dotaz("SELECT strftime('%Y-%m', r.vytvoreno) AS m, COUNT(*) AS ks, SUM(COALESCE(r.cena, v.cena, 0)) AS kc,
            SUM(CASE WHEN r.stav IN ('potvrzeno','probehlo') THEN 1 ELSE 0 END) AS domluveno,
            SUM(CASE WHEN r.stav='zadost' THEN 1 ELSE 0 END) AS ceka
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        WHERE r.zdroj='web' AND z.zdroj<>'vzor' AND r.vytvoreno >= ? GROUP BY m", [$od]);
    // Proběhlé masáže zapsané v kartotéce podle měsíce termínu
    $nav = prehledy_dotaz("SELECT strftime('%Y-%m', r.zacatek) AS m, COUNT(*) AS ks, COUNT(DISTINCT r.zakaznik_id) AS lidi, SUM(COALESCE(r.cena, v.cena, 0)) AS kc
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        WHERE r.stav='probehlo' AND z.zdroj<>'vzor' AND r.zacatek >= ? GROUP BY m", [$od]);
    $novi = prehledy_dotaz("SELECT strftime('%Y-%m', vytvoreno) AS m, COUNT(*) AS ks FROM zakaznici WHERE zdroj<>'vzor' AND vytvoreno >= ? GROUP BY m", [$od]);

    $sl = fn(array $a, string $k) => array_map(fn($r) => (float)($r[$k] ?? 0), $a);
    $ted = end($mesice); $min = $mesice[count($mesice) - 2] ?? $ted;
    $v = fn(array $a, string $m, string $k) => (float)($a[$m][$k] ?? 0);
    $den = (int)date('j'); $dniVMesici = (int)date('t');

    hlavicka('Přehledy', 'prehledy'); ?>
    <style>
      .ph-dlazdice{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-bottom:14px}
      .ph-dl{background:var(--pap);border:1px solid var(--bd);border-radius:10px;padding:14px}
      .ph-dl .ph-n{display:block;font-size:.82rem;color:var(--mut)}
      .ph-dl b{display:block;font-size:1.6rem;line-height:1.25}
      .ph-zm{font-size:.85rem;font-weight:600;color:var(--mut)}.ph-zm.nahoru{color:var(--ok)}.ph-zm.dolu{color:var(--err)}
      .ph-graf{width:100%;height:auto;display:block}
      .ph-leg{margin:4px 0 0;font-size:.82rem;color:var(--mut)}.ph-leg span{margin-right:14px;white-space:nowrap}.ph-leg i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:5px;vertical-align:-1px}
      .ph-tbl-wrap{overflow-x:auto}.ph-tbl td,.ph-tbl th{white-space:nowrap;text-align:right}.ph-tbl td:first-child,.ph-tbl th:first-child{text-align:left}
      .ph-tbl tr.ted td{font-weight:600;background:#faf6f0}
    </style>
    <div class="cal-nav">
      <h1>📊 Přehledy</h1>
      <span class="grow"></span>
      <?php foreach ([6 => '6 měsíců', 12 => '12 měsíců', 24 => '2 roky'] as $k => $t): ?>
        <a class="btn<?= $n === $k ? ' primary' : '' ?>" href="/?r=prehledy&amp;m=<?= $k ?>"><?= $t ?></a>
      <?php endforeach ?>
    </div>
    <p class="muted small">Čísla z kartotéky po měsících. <?= h(ucfirst(prehledy_mesic_txt($ted))) ?> ještě běží (je <?= $den ?>. den z <?= $dniVMesici ?>), srovnání s minulým měsícem je proto u něj jen orientační.</p>

    <div class="ph-dlazdice">
      <?= prehledy_dlazdice('Prodané poukazy – ' . prehledy_mesic_txt($ted), $v($pk, $ted, 'kc'), $v($pk, $min, 'kc'), 'Kč', (int)$v($pk, $ted, 'ks') . ' ks, z toho z webu ' . (int)$v($pk, $ted, 'ks_web') . ' ks') ?>
      <?= prehledy_dlazdice('Nezaplacené poukazy – ' . prehledy_mesic_txt($ted), $v($pk, $ted, 'ceka_kc'), $v($pk, $min, 'ceka_kc'), 'Kč', (int)$v($pk, $ted, 'ceka_ks') . ' ks: hotově v salonu ' . (int)($v($pk, $ted, 'ceka_ks') - $v($pk, $ted, 'ceka_prevod_ks')) . ' ks, převodem ' . (int)$v($pk, $ted, 'ceka_prevod_ks') . ' ks') ?>
      <?= prehledy_dlazdice('Žádosti o masáž z webu', $v($web, $ted, 'ks'), $v($web, $min, 'ks'), '', 'v hodnotě ' . kc((int)$v($web, $ted, 'kc'))) ?>
      <?= prehledy_dlazdice('Proběhlé masáže v kartotéce', $v($nav, $ted, 'ks'), $v($nav, $min, 'ks'), '', (int)$v($nav, $ted, 'lidi') . ' různých zákazníků') ?>
      <?= prehledy_dlazdice('Noví zákazníci', $v($novi, $ted, 'ks'), $v($novi, $min, 'ks')) ?>
    </div>

    <section class="card">
      <h2>🎁 Poukazy – prodané a nezaplacené (Kč)</h2>
      <?php $webKc = $sl($pk, 'kc_web'); $recKc = []; foreach ($pk as $m => $r) $recKc[$m] = (float)$r['kc'] - (float)$r['kc_web'];
            $cekPrev = $sl($pk, 'ceka_prevod_kc'); $cekHot = []; foreach ($pk as $m => $r) $cekHot[$m] = (float)$r['ceka_kc'] - (float)$r['ceka_prevod_kc']; ?>
      <?= prehledy_graf($mesice, [['nazev' => 'zaplacené – z webu', 'barva' => '#b07a3a', 'data' => $webKc], ['nazev' => 'zaplacené – na recepci', 'barva' => '#6b4a2b', 'data' => $recKc],
          ['nazev' => 'nezaplacené – hotově v salonu', 'barva' => '#d9b98a', 'data' => $cekHot], ['nazev' => 'nezaplacené – převodem', 'barva' => '#c9c2b8', 'data' => $cekPrev]], 'Kč') ?>
      <p class="muted small">Podle měsíce, kdy byl poukaz objednán. Číslo nad sloupcem je součet zaplacených i nezaplacených. „Nezaplacené“ jsou poukazy ve stavu Objednáno – u plateb hotově v salonu to znamená, že je recepce ještě neoznačila jako zaplacené. Zrušené poukazy se nepočítají.</p>
    </section>

    <section class="card">
      <h2>📥 Žádosti o masáž z webu (počet)</h2>
      <?php $dom = $sl($web, 'domluveno'); $ost = []; foreach ($web as $m => $r) $ost[$m] = (float)$r['ks'] - (float)$r['domluveno']; ?>
      <?= prehledy_graf($mesice, [['nazev' => 'zapsané do kalendáře (potvrzeno / proběhlo)', 'barva' => '#2e7d4f', 'data' => $dom], ['nazev' => 'ostatní (čeká, vyřešeno telefonem, odmítnuto…)', 'barva' => '#c9b79f', 'data' => $ost]]) ?>
      <p class="muted small">Podle měsíce, kdy žádost přišla. Hodnota žádostí (v tabulce dole) je cena vybrané masáže podle ceníku – je to poptávka, ne tržba.</p>
    </section>

    <section class="card">
      <h2>💆 Proběhlé masáže zapsané v kartotéce (počet)</h2>
      <?= prehledy_graf($mesice, [['nazev' => 'proběhlé masáže', 'barva' => '#6b4a2b', 'data' => $sl($nav, 'ks')]]) ?>
      <p class="muted small">Jen rezervace, které jsou v kartotéce ve stavu „Proběhlo“. Masáže vedené mimo kartotéku tu nejsou.</p>
    </section>

    <section class="card">
      <h2>📣 Odkud přišly objednávky z webu (posledních <?= $n ?> měsíců)</h2>
      <?php
      $zdroje = [];
      try {
          foreach (q("SELECT CASE WHEN TRIM(kampan)='' THEN '(nezjištěno / přímo)' ELSE kampan END AS k, COUNT(*) AS n,
                    SUM(CASE WHEN stav IN ('zaplaceno','vydano','uplatneno','propadle') THEN 1 ELSE 0 END) AS zapl,
                    SUM(CASE WHEN stav IN ('zaplaceno','vydano','uplatneno','propadle') THEN hodnota ELSE 0 END) AS kc, SUM(hodnota) AS kc_vse
                FROM poukazy WHERE zdroj='web' AND stav<>'zruseno' AND vytvoreno >= ? GROUP BY k", [$od])->fetchAll() as $r) $zdroje[$r['k']] = ['p' => $r, 'z' => 0];
          foreach (q("SELECT CASE WHEN TRIM(r.kampan)='' THEN '(nezjištěno / přímo)' ELSE r.kampan END AS k, COUNT(*) AS n
                FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id WHERE r.zdroj='web' AND z.zdroj<>'vzor' AND r.vytvoreno >= ? GROUP BY k", [$od])->fetchAll() as $r) {
              $zdroje[$r['k']] ??= ['p' => ['n' => 0, 'zapl' => 0, 'kc' => 0, 'kc_vse' => 0], 'z' => 0];
              $zdroje[$r['k']]['z'] = (int)$r['n'];
          }
      } catch (Throwable $e) {}
      uasort($zdroje, fn($a, $b) => [$b['p']['kc_vse'], $b['z']] <=> [$a['p']['kc_vse'], $a['z']]);
      if (!$zdroje): ?><p class="muted">Zatím žádné objednávky z webu.</p><?php else: ?>
      <div class="ph-tbl-wrap"><table class="tbl ph-tbl">
        <tr><th>Odkud</th><th>Objednané poukazy</th><th>v hodnotě</th><th>z toho zaplacené</th><th>zaplaceno Kč</th><th>Žádosti o masáž</th></tr>
        <?php foreach ($zdroje as $k => $x): ?>
          <tr><td><?= h($k) ?></td><td><?= (int)$x['p']['n'] ?> ks</td><td><?= kc((int)$x['p']['kc_vse']) ?></td><td><?= (int)$x['p']['zapl'] ?> ks</td><td><?= kc((int)$x['p']['kc']) ?></td><td><?= (int)$x['z'] ?></td></tr>
        <?php endforeach ?>
      </table></div>
      <?php endif ?>
      <p class="muted small">Web si pamatuje, odkud návštěvník přišel, a pošle to s objednávkou. „facebook / název“ = klik na reklamu s označeným odkazem, „facebook (klik)“ = klik z Facebooku nebo Instagramu bez označení (reklama i běžný příspěvek). Měří se od 14. 12. 2026, starší objednávky jsou v řádku „nezjištěno“. Zdroj se pamatuje jen po dobu jedné návštěvy webu – kdo klikne na reklamu a objedná až jindy, spadne do „nezjištěno“.</p>
    </section>

    <section class="card">
      <h2>Tabulka po měsících</h2>
      <div class="ph-tbl-wrap">
      <table class="tbl ph-tbl">
        <tr><th>Měsíc</th><th>Poukazy prodané</th><th>z toho web</th><th>Nezaplacené – hotově v salonu</th><th>Nezaplacené – převodem</th><th>Zrušené</th><th>Čerpáno z poukazů</th><th>Žádosti z webu</th><th>hodnota žádostí</th><th>Proběhlé masáže</th><th>různých zákazníků</th><th>hodnota masáží</th><th>Noví zákazníci</th></tr>
        <?php $s = array_fill_keys(['ks', 'kc', 'ks_web', 'kc_web', 'ceka_ks', 'ceka_kc', 'cp_ks', 'cp_kc', 'zr', 'cerp', 'web_ks', 'web_kc', 'nav_ks', 'nav_kc', 'novi'], 0);
        foreach (array_reverse($mesice) as $m):
            $s['ks'] += $v($pk, $m, 'ks'); $s['kc'] += $v($pk, $m, 'kc'); $s['ks_web'] += $v($pk, $m, 'ks_web'); $s['kc_web'] += $v($pk, $m, 'kc_web');
            $s['ceka_ks'] += $v($pk, $m, 'ceka_ks'); $s['ceka_kc'] += $v($pk, $m, 'ceka_kc'); $s['cp_ks'] += $v($pk, $m, 'ceka_prevod_ks'); $s['cp_kc'] += $v($pk, $m, 'ceka_prevod_kc'); $s['zr'] += $v($pk, $m, 'zruseno_ks'); $s['cerp'] += $v($cerp, $m, 'kc');
            $s['web_ks'] += $v($web, $m, 'ks'); $s['web_kc'] += $v($web, $m, 'kc'); $s['nav_ks'] += $v($nav, $m, 'ks'); $s['nav_kc'] += $v($nav, $m, 'kc'); $s['novi'] += $v($novi, $m, 'ks'); ?>
          <tr<?= $m === $ted ? ' class="ted"' : '' ?>>
            <td><?= h(prehledy_mesic_txt($m)) ?><?= $m === $ted ? ' (běží)' : '' ?></td>
            <td><?= (int)$v($pk, $m, 'ks') ?> ks · <?= kc((int)$v($pk, $m, 'kc')) ?></td>
            <td><?= (int)$v($pk, $m, 'ks_web') ?> ks · <?= kc((int)$v($pk, $m, 'kc_web')) ?></td>
            <td><?= (int)($v($pk, $m, 'ceka_ks') - $v($pk, $m, 'ceka_prevod_ks')) ?> ks · <?= kc((int)($v($pk, $m, 'ceka_kc') - $v($pk, $m, 'ceka_prevod_kc'))) ?></td>
            <td><?= (int)$v($pk, $m, 'ceka_prevod_ks') ?> ks · <?= kc((int)$v($pk, $m, 'ceka_prevod_kc')) ?></td>
            <td><?= (int)$v($pk, $m, 'zruseno_ks') ?> ks</td>
            <td><?= kc((int)$v($cerp, $m, 'kc')) ?></td>
            <td><?= (int)$v($web, $m, 'ks') ?></td>
            <td><?= kc((int)$v($web, $m, 'kc')) ?></td>
            <td><?= (int)$v($nav, $m, 'ks') ?></td>
            <td><?= (int)$v($nav, $m, 'lidi') ?></td>
            <td><?= kc((int)$v($nav, $m, 'kc')) ?></td>
            <td><?= (int)$v($novi, $m, 'ks') ?></td>
          </tr>
        <?php endforeach ?>
        <tr><th>Celkem</th><th><?= (int)$s['ks'] ?> ks · <?= kc((int)$s['kc']) ?></th><th><?= (int)$s['ks_web'] ?> ks · <?= kc((int)$s['kc_web']) ?></th><th><?= (int)($s['ceka_ks'] - $s['cp_ks']) ?> ks · <?= kc((int)($s['ceka_kc'] - $s['cp_kc'])) ?></th><th><?= (int)$s['cp_ks'] ?> ks · <?= kc((int)$s['cp_kc']) ?></th><th><?= (int)$s['zr'] ?> ks</th><th><?= kc((int)$s['cerp']) ?></th><th><?= (int)$s['web_ks'] ?></th><th><?= kc((int)$s['web_kc']) ?></th><th><?= (int)$s['nav_ks'] ?></th><th>—</th><th><?= kc((int)$s['nav_kc']) ?></th><th><?= (int)$s['novi'] ?></th></tr>
      </table>
      </div>
      <p class="muted small">Návštěvnost webových stránek (kolik lidí si web prohlédlo) kartotéka neměří – na webu zatím není žádné počítadlo.</p>
    </section>
    <?php paticka();
}
