<?php
// Kontrola na pozadí proti robotům u veřejných formulářů webu (25. 12. 2026). Zákazník nic neopisuje ani nevidí.
// Prohlížeč si z /api/overeni vyzvedne podepsanou značku (assets/js/api.js) a přiloží ji k formuláři v poli _ov. Tady se ověří podpis,
// stáří (nejmíň 2 sekundy, nejvíc 24 hodin) a počet použití, a to dřív, než se cokoli uloží nebo pošle e-mail.
// Přepínač data/overeni.json: {"rezim":"zapis"} = jen zapisuje do data/overeni.log, {"rezim":"ostry"} = odmítá, {"rezim":"vypnuto"} = nic.
// Když se ověření samo pokazí (soubor, databáze), formulář se PŘIJME – žádost o termín je důležitější než ochrana.

const OV_MIN_S = 2;
const OV_MAX_S = 86400;
const OV_MAX_POUZITI = 30;

function ov_dir(): string { return dirname(cfg()['db_path']); }

/** Tajný klíč pro podpis; při prvním použití se sám vytvoří v data/. Prázdný text = nejde (pak se nic neodmítá). */
function ov_klic(): string
{
    $f = ov_dir() . '/overeni-klic.txt';
    $cti = fn() => strlen($k = trim((string)@file_get_contents($f))) >= 32 ? $k : '';
    if (is_file($f) && ($k = $cti()) !== '') return $k;
    $h = @fopen($f, 'x');
    if (!$h) { usleep(50000); return $cti(); }   // právě ho zapisuje jiný požadavek
    $k = bin2hex(random_bytes(32));
    fwrite($h, $k); fclose($h); @chmod($f, 0600);
    return $k;
}

function ov_podpis(string $klic, string $cas, string $nahoda): string
{
    return substr(hash_hmac('sha256', "ov1|$cas|$nahoda", $klic), 0, 32);
}

function ov_vydej(): string
{
    $k = ov_klic();
    if ($k === '') return '';
    $c = (string)time(); $n = bin2hex(random_bytes(8));
    return "$c.$n." . ov_podpis($k, $c, $n);
}

/** '' = v pořádku, jinak důvod. */
function ov_over(string $znacka): string
{
    $k = ov_klic();
    if ($k === '') return '';
    if ($znacka === '') return 'chybi';
    if (!preg_match('/^(\d{9,11})\.([0-9a-f]{16})\.([0-9a-f]{32})$/', $znacka, $m) || !hash_equals(ov_podpis($k, $m[1], $m[2]), $m[3])) return 'podpis';
    $stari = time() - (int)$m[1];
    if ($stari < OV_MIN_S) return 'rychle';
    if ($stari > OV_MAX_S) return 'stare';
    try {
        q('CREATE TABLE IF NOT EXISTS overeni_pouziti (nahoda TEXT PRIMARY KEY, cas INTEGER, pocet INTEGER)');
        if (random_int(1, 50) === 1) q('DELETE FROM overeni_pouziti WHERE cas < ?', [time() - 2 * OV_MAX_S]);
        q('INSERT INTO overeni_pouziti(nahoda,cas,pocet) VALUES(?,?,1) ON CONFLICT(nahoda) DO UPDATE SET pocet=pocet+1', [$m[2], time()]);
        if ((int)qv('SELECT pocet FROM overeni_pouziti WHERE nahoda=?', [$m[2]]) > OV_MAX_POUZITI) return 'opakovane';
    } catch (Throwable $e) { error_log('overeni DB: ' . $e->getMessage()); }
    return '';
}

/** Zavolá se před zpracováním veřejného formuláře; robota odmítne odpovědí 403 {kod: overeni}, na kterou si web sám vezme novou značku. */
function ov_hlidej(string $formular): void
{
    $n = json_decode((string)@file_get_contents(ov_dir() . '/overeni.json'), true);
    $rezim = is_array($n) ? (string)($n['rezim'] ?? 'zapis') : 'zapis';
    if ($rezim === 'vypnuto') return;
    $d = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($d)) $d = $_POST;
    if (!empty($d['web'])) return;   // skryté políčko: formulář robotovi odpoví, že je vše v pořádku, a nic neuloží
    $duvod = ov_over(is_string($d['_ov'] ?? null) ? $d['_ov'] : '');
    $odmitni = $duvod !== '' && $rezim === 'ostry';
    $f = ov_dir() . '/overeni.log';
    if (is_file($f) && filesize($f) > 1000000) @rename($f, "$f.1");
    @file_put_contents($f, date('Y-m-d H:i:s') . " $formular " . ($duvod === '' ? 'ok' : $duvod) . ($odmitni ? ' ODMITNUTO' : '') . "\n", FILE_APPEND);
    if ($odmitni) api_odpoved(['ok' => false, 'kod' => 'overeni', 'chyba' => 'Odeslání se nepodařilo ověřit. Obnovte prosím stránku a zkuste to znovu, nebo zavolejte na 778 429 329.'], 403);
}
