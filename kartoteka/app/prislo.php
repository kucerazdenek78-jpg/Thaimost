<?php
// „Poptávky" (dříve „Přišlo") – samostatné menu: nové žádosti o termín a objednávky poukazů z webu.
// Route 'web' míří sem (viz public/index.php). Oproti původní stranka_web (prehled.php) přibyla
// tlačítka „Vyřešit" (zavoláno a zapsáno ručně – žádost spadne dolů) a „Naplánovat do kalendáře",
// u vyřízených „Vrátit". Žádosti se řadí od nejnovějších. Platí jen do spuštění online objednávání (2. fáze).

function stranka_prislo(array $u): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $id = (int)($_POST['id'] ?? 0);
        $akce = (string)($_POST['akce'] ?? '');
        if ($akce === 'vyresit' && $id) {
            q("UPDATE rezervace SET stav='vyreseno', zmeneno=?, zmenil=? WHERE id=? AND stav='zadost'", [nyni(), kdo(), $id]);
            zapis_log('zadost_vyresena', "#$id (web, rucne)");
            flash('Označeno jako vyřešeno.');
        } elseif ($akce === 'vratit' && $id) {
            q("UPDATE rezervace SET stav='zadost', zmeneno=?, zmenil=? WHERE id=? AND stav='vyreseno'", [nyni(), kdo(), $id]);
            zapis_log('zadost_vraceno', "#$id (web)");
            flash('Vráceno mezi nevyřízené.');
        }
        presmeruj('/?r=web');
    }
    $zadosti = q("SELECT r.*, z.jmeno, z.prijmeni, z.telefon, s.nazev AS sluzba, v.popis AS var_popis
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        LEFT JOIN sluzby s ON s.id=v.sluzba_id WHERE r.stav='zadost' ORDER BY r.vytvoreno DESC")->fetchAll();
    $webPoukazy = array_values(array_filter(
        q("SELECT * FROM poukazy WHERE zdroj='web' AND stav IN ('objednano','zaplaceno') ORDER BY vytvoreno DESC")->fetchAll(),
        fn($p) => $p['stav'] === 'objednano' || !poukaz_chce_email($p)));
    $vyrizene = q("SELECT r.*, z.jmeno, z.prijmeni, z.telefon, s.nazev AS sluzba, v.popis AS var_popis
        FROM rezervace r JOIN zakaznici z ON z.id=r.zakaznik_id LEFT JOIN varianty v ON v.id=r.varianta_id
        LEFT JOIN sluzby s ON s.id=v.sluzba_id WHERE r.stav='vyreseno' ORDER BY r.vytvoreno DESC LIMIT 30")->fetchAll();
    hlavicka('Poptávky', 'web'); ?>
    <style>
      /* Poptávky: na počítači přes celou šířku obrazovky, položky jako karty ve sloupcích; na mobilu pod sebou */
      @media (min-width:901px){ main{max-width:1800px} }
      .pri-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(430px,1fr));gap:10px}
      .pri-grid .row-item{border:1px solid var(--bd);border-radius:12px;padding:12px 14px;background:#fff;align-items:flex-start;justify-content:space-between}
      .pri-grid .row-item:first-of-type{border-top:1px solid var(--bd)}
      .pri-grid .row-item > div:first-child{flex:1 1 auto;min-width:0}
      .pri-grid .pri-akce{display:flex;flex-direction:column;gap:6px;flex:0 0 auto;min-width:190px}
      .pri-grid .pri-akce .btn{width:100%;text-align:center;box-sizing:border-box}
      @media (max-width:760px){ .pri-grid{grid-template-columns:1fr} .pri-grid .pri-akce{min-width:0;width:100%;flex-direction:row;flex-wrap:wrap} .pri-grid .pri-akce > *{flex:1 1 140px} }
    </style>
    <h1 style="margin:.2em 0 0">📥 Poptávky z webu</h1>
    <p class="muted small">Nové žádosti o termín a objednávky poukazů z webu. Žádosti se zatím jen vyřizují (zavoláte zákazníkovi) – online plánování masáží přibude ve 2. fázi od nového roku. <b>Vyřešit</b> = zavoláno a termín zapsán ručně; <b>Naplánovat do kalendáře</b> otevře termín. Vyřízené zůstanou vidět dole.</p>
    <?php if (!$zadosti && !$webPoukazy): ?>
      <p class="flash ok" style="margin-top:12px">Nic nového z webu. ✓</p>
    <?php endif ?>

    <?php if ($zadosti): ?>
    <section class="card" id="zadosti">
      <h2>Žádosti o termín <span class="muted">(<?= count($zadosti) ?>)</span></h2>
      <?php if (smi_upravit_tym($u)): ?><p style="margin:-4px 0 10px"><a class="btn small" href="/?r=nastaveni&amp;sekce=rozesilky">📅 Nabídnout volná místa podle dne</a></p><?php endif ?>
      <div class="pri-grid">
      <?php foreach ($zadosti as $r): $z = q1('SELECT * FROM zakaznici WHERE id=?', [$r['zakaznik_id']]); ?>
        <div class="row-item">
          <div>
            <b><?= h(jmeno_z($r)) ?></b> · <a href="tel:<?= h($r['telefon']) ?>"><?= h(telefon_cz($r['telefon'])) ?></a>
            <?= stitky_html(zakaznik_stitky($z, zakaznik_statistika((int)$z['id']))) ?><br>
            <?= h($r['sluzba'] . ' – ' . $r['var_popis']) ?> · <b>hodí se:</b> <?= h($r['preferovano'] ?: '—') ?><?= ($r['atmosfera'] ?? '') !== '' ? ' · ' . atmosfera_html($r['atmosfera']) : '' ?>
            <?php if (trim((string)($r['poukaz_kod'] ?? '')) !== ''): ?><br>🎁 <b>poukaz k uplatnění:</b> <?= poukaz_kod_html($r['poukaz_kod']) ?><?php endif ?>
            <?php if ($r['poznamka_zakaznik']): ?><br><span class="muted">„<?= h($r['poznamka_zakaznik']) ?>“</span><?php endif ?>
            <br><span class="muted small">přišlo <?= h(datum_cz($r['vytvoreno'])) ?></span>
          </div>
          <div class="pri-akce">
            <form method="post" style="margin:0">
              <?= csrf_pole() ?><input type="hidden" name="akce" value="vyresit"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button class="btn primary" style="width:100%">✓ Vyřešit</button>
            </form>
            <a class="btn small" href="/?r=rezervace&id=<?= (int)$r['id'] ?>">📅 Naplánovat do kalendáře</a>
          </div>
        </div>
      <?php endforeach ?>
      </div>
    </section>
    <?php endif ?>

    <?php if ($webPoukazy): ?>
    <section class="card" id="web-poukazy">
      <h2>🎁 Poukazy z webu <span class="muted">(<?= count($webPoukazy) ?>)</span></h2>
      <p class="muted small" style="margin-top:-4px">Objednávky poukazů z webu, které ještě nejsou vyřízené. Osobní vyzvednutí drží v seznamu, dokud poukaz nevydáte na recepci (zapíšete číslo předtištěného poukazu) – i když je zaplacené převodem.</p>
      <div class="pri-grid">
      <?php foreach ($webPoukazy as $p):
          $email = poukaz_chce_email($p);
          if ($p['stav'] === 'zaplaceno') $stav = '✅ zaplaceno převodem · 🏠 čeká na vyzvednutí na recepci';
          elseif ($email) $stav = '✉️ e-mailem · čeká na platbu (' . (poukaz_platba_prevodem($p) ? 'převodem' : 'hotově') . ')';
          else $stav = '🏠 na recepci · platí hotově při vyzvednutí'; ?>
        <div class="row-item">
          <div>
            <b><?= poukaz_objednatel_html($p) ?: 'bez jména' ?></b>
            <?php if (trim((string)$p['objednal_tel']) !== ''): ?> · <a href="tel:<?= h($p['objednal_tel']) ?>"><?= h(telefon_cz($p['objednal_tel'])) ?></a><?php endif ?>
            · <b><?= number_format((int)$p['hodnota'], 0, ',', ' ') ?> Kč</b>
            <b>· obj. č. <?= h(poukaz_cislo_obj($p)) ?></b> <span class="muted small">(<?= h($p['kod']) ?>)</span><br>
            <?= $stav ?><?php if (trim((string)$p['pro_koho']) !== ''): ?> · pro <?= h($p['pro_koho']) ?><?php endif ?>
            <span class="muted small">· objednáno <?= h(datum_cz(substr($p['vytvoreno'], 0, 10), false)) ?></span>
          </div>
          <div class="pri-akce"><a class="btn primary" href="/?r=poukaz&id=<?= (int)$p['id'] ?>"><?= $email ? 'Otevřít poukaz' : '🏠 Vydat na recepci' ?></a></div>
        </div>
      <?php endforeach ?>
      </div>
    </section>
    <?php endif ?>

    <?php if ($vyrizene): ?>
    <section class="card" id="vyrizene" style="opacity:.82">
      <h2>✓ Vyřízené z webu <span class="muted">(<?= count($vyrizene) ?>)</span></h2>
      <p class="muted small" style="margin-top:-4px">Žádosti, které už někdo vyřídil (zavolal zákazníkovi) – tady tlačítkem „Vyřešit", nebo na Prodejně. Když to bylo omylem, vraťte je zpět tlačítkem „Vrátit".</p>
      <div class="pri-grid">
      <?php foreach ($vyrizene as $r): ?>
        <div class="row-item">
          <div>
            <span style="color:#3f7d53;font-weight:700">✓ vyřešeno</span> · <b><?= h(jmeno_z($r)) ?></b> · <a href="tel:<?= h($r['telefon']) ?>"><?= h(telefon_cz($r['telefon'])) ?></a><br>
            <span class="muted small"><?= h(trim($r['sluzba'] . ' – ' . $r['var_popis'], ' –')) ?> · <?= h(datum_cz($r['vytvoreno'], false)) ?></span>
          </div>
          <form method="post" style="margin:0;flex-shrink:0">
            <?= csrf_pole() ?><input type="hidden" name="akce" value="vratit"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <button class="btn small">↩ Vrátit</button>
          </form>
        </div>
      <?php endforeach ?>
      </div>
    </section>
    <?php endif ?>
    <script>
    // lehka samoobnova kvuli novym polozkam z webu (kdyz se zrovna needituje)
    setInterval(function(){var a=document.activeElement; if(!a||!/INPUT|TEXTAREA|SELECT/.test(a.tagName)) location.reload();}, 60000);
    </script>
    <?php paticka();
}
