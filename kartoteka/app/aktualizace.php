<?php
// Aktualizace souborů kartotéky z GitHubu přes soubor (když nejde terminál kontejneru), stejně jako vzorová data:
// do data/ (nebo nasazeni-tmp/) se nahraje aktualizace.json  {"commit": "<sha commitu>", "soubory": {"app/lib.php": "<sha256 souboru>", …}}
// Při nejbližším načtení stránky se všechny soubory stáhnou z raw.githubusercontent.com (pevný commit), ověří se
// jejich SHA-256 a teprve když sedí VŠECHNY, zapíší se (staré verze do zálohy). Výsledek je v aktualizace-vysledek.txt.
// Spouštěcí soubor se zkusí smazat; když to práva nedovolí (Synology ACL), hotový commit se označí v aktualizace-hotovo.txt,
// aby se nasazení nespouštělo pořád dokola. Soubor může vložit jen ten, kdo má přístup k NAS.

const AKTUALIZACE_REPO = 'kucerazdenek78-jpg/Thaimost';

/** Výpis webových poukazů „e-mailem, ale s platbou hotově" (chyba formuláře do 2. 12. 2026) pro dořešení:
 *  spouští se souborem data/vypis-poukazy.req (vloží jen ten, kdo má přístup k NAS), výsledek je v data/vypis-poukazy.json. */
function vypis_poukazu_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/vypis-poukazy.req";
    if (!is_file($f)) return;
    @unlink($f);
    try {
        $r = q("SELECT * FROM poukazy WHERE zdroj='web' AND prevzeti LIKE '%e-mail%' AND platba NOT LIKE '%převod%' ORDER BY vytvoreno")->fetchAll(PDO::FETCH_ASSOC);
        @file_put_contents("$dir/vypis-poukazy.json", json_encode(['cas' => date('Y-m-d H:i:s'), 'poukazy' => $r], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    } catch (Throwable $e) { @file_put_contents("$dir/vypis-poukazy.json", json_encode(['chyba' => $e->getMessage()])); }
}

/** Stav synchronizace Google kontaktů pro kontrolu (bez tajných údajů): spouští se souborem data/gk-stav.req, výsledek je v data/gk-stav.json. */
function gk_stav_spust(): void
{
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/gk-stav.req";
    if (!is_file($f)) return;
    @unlink($f);
    try {
        $n = [];
        foreach (['auto', 'spojeni', 'posledni_chyba', 'posledni_sync', 'posledni_kontrola', 'posledni_vysledek', 'prvni_sync', 'auto_cas', 'ucet_overeny', 'jmeno_maserka'] as $k)
            $n[$k] = (string)(q1('SELECT hodnota FROM google_nast WHERE klic=?', [$k])['hodnota'] ?? '');
        if ($n['auto_cas'] !== '') $n['auto_cas'] = date('Y-m-d H:i:s', (int)$n['auto_cas']);
        $n['pripojeno'] = (bool)q1("SELECT 1 FROM google_nast WHERE klic='refresh_token' AND hodnota<>''");
        $c = fn($sql) => (int)(q1($sql)['n'] ?? 0);
        $o = ['cas' => date('Y-m-d H:i:s'), 'nastaveni' => $n,
            'zakazniku' => $c("SELECT COUNT(*) AS n FROM zakaznici WHERE zdroj<>'vzor'"),
            'zakazniku_bez_jmena' => $c("SELECT COUNT(*) AS n FROM zakaznici WHERE zdroj<>'vzor' AND TRIM(jmeno)='' AND TRIM(prijmeni)=''"),
            'zakazniku_podle_zdroje' => q("SELECT zdroj, COUNT(*) AS n FROM zakaznici GROUP BY zdroj")->fetchAll(PDO::FETCH_KEY_PAIR),
            'vazeb_na_google' => $c('SELECT COUNT(*) AS n FROM google_kontakty'),
            'vazeb_smazanych_v_google' => $c("SELECT COUNT(*) AS n FROM google_kontakty WHERE etag='smazano'"),
            'zakazniku_bez_vazby' => $c("SELECT COUNT(*) AS n FROM zakaznici z WHERE z.zdroj NOT IN ('vzor','google') AND NOT EXISTS (SELECT 1 FROM google_kontakty g WHERE g.zakaznik_id=z.id)"),
            'posledni_zapis_do_google' => (string)(q1('SELECT MAX(synchronizovano) AS n FROM google_kontakty')['n'] ?? ''),
            'poukazu_s_telefonem' => $c("SELECT COUNT(*) AS n FROM poukazy WHERE zdroj<>'vzor' AND stav<>'zruseno' AND TRIM(objednal_tel)<>''"),
            'kupujicich_poukazu_mimo_zakazniky' => $c("SELECT COUNT(DISTINCT objednal_tel) AS n FROM poukazy p WHERE zdroj<>'vzor' AND stav<>'zruseno' AND TRIM(objednal_tel)<>'' AND NOT EXISTS (SELECT 1 FROM zakaznici z WHERE z.telefon=p.objednal_tel)"),
        ];
        @file_put_contents("$dir/gk-stav.json", json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    } catch (Throwable $e) { @file_put_contents("$dir/gk-stav.json", json_encode(['chyba' => $e->getMessage()])); }
}

function aktualizace_spust(): void
{
    try { vypis_poukazu_spust(); } catch (Throwable $e) {}
    try { gk_stav_spust(); } catch (Throwable $e) {}
    // zadání může ležet v data/ (File Station) nebo v nasazeni-tmp/ (složka přístupná přes MCP připojení k NASu)
    $dir = dirname(cfg()['db_path']);
    $f = "$dir/aktualizace.json";
    if (!is_file($f)) { $dir = dirname(__DIR__) . '/nasazeni-tmp'; $f = "$dir/aktualizace.json"; }
    if (!is_file($f)) return;
    $zadani = json_decode((string)file_get_contents($f), true);
    $commit = (string)($zadani['commit'] ?? '');
    // Spouštěč se zkusí smazat; když to nejde (práva), nasazený commit se poznačí zvlášť, ať se nespouští dokola.
    $hotovoF = "$dir/aktualizace-hotovo.txt";
    $smazano = @unlink($f);
    if (!$smazano && $commit !== '' && is_file($hotovoF) && trim((string)@file_get_contents($hotovoF)) === $commit) return;
    $vysl = "$dir/aktualizace-vysledek.txt";
    $log = function (string $t) use ($vysl) { @file_put_contents($vysl, date('Y-m-d H:i:s') . "  $t\n", FILE_APPEND); };
    try {
        $soubory = $zadani['soubory'] ?? [];
        if (!preg_match('~^[0-9a-f]{7,40}$~', $commit) || !is_array($soubory) || !$soubory) throw new RuntimeException('špatné zadání (commit, soubory)');
        $root = dirname(__DIR__);
        $stazeno = [];
        foreach ($soubory as $cesta => $sha) {
            if (!preg_match('~^(app|public)/[A-Za-z0-9_.-]+\.(php|css|js|json|apk|pdf|png|jpg)$~', (string)$cesta)) throw new RuntimeException("nepovolená cesta $cesta");
            $url = 'https://raw.githubusercontent.com/' . AKTUALIZACE_REPO . "/$commit/kartoteka/$cesta";
            $ctx = stream_context_create(['http' => ['timeout' => 30, 'header' => "User-Agent: thaimost-kartoteka\r\n"]]);
            $obsah = @file_get_contents($url, false, $ctx);
            if ($obsah === false || $obsah === '') throw new RuntimeException("stažení selhalo: $cesta");
            if (!hash_equals(strtolower((string)$sha), hash('sha256', $obsah))) throw new RuntimeException("nesedí SHA-256: $cesta");
            $stazeno[$cesta] = $obsah;
        }
        // záloha je best-effort: nasazeni-tmp, nebo data/, jinak bez zálohy – nasazení kvůli ní nepadá
        $zal = "$root/nasazeni-tmp/zaloha-" . date('Ymd-His');
        if (!@mkdir($zal, 0775, true) && !is_dir($zal)) { $zal = "$dir/zaloha-" . date('Ymd-His'); if (!@mkdir($zal, 0775, true) && !is_dir($zal)) $zal = ''; }
        foreach ($stazeno as $cesta => $obsah) {
            $cil = "$root/$cesta";
            if ($zal !== '' && is_file($cil)) @copy($cil, $zal . '/' . basename($cesta));
            if (@file_put_contents($cil, $obsah) === false) throw new RuntimeException("zápis selhal: $cesta (zbytek nezapsán" . ($zal !== '' ? ", záloha v $zal" : '') . ")");
        }
        @file_put_contents($hotovoF, $commit);   // nasazené označíme (kdyby nešel spouštěč smazat)
        $log("OK commit $commit: " . implode(', ', array_keys($stazeno)) . ($zal !== '' ? " (záloha $zal)" : " (bez zálohy)"));
    } catch (Throwable $e) {
        $log('CHYBA: ' . $e->getMessage());
    }
}
