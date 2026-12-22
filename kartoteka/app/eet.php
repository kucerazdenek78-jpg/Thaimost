<?php
// EET 2.0 – evidence tržeb (zákon č. 180/2026 Sb., účinnost 1. 1. 2027). Popis rozhraní v4.1: https://eet.gov.cz
//
// Eviduje se platba přijatá NA MÍSTĚ (hotově, QR kódem v salonu, šekem/poukázkou – § 5 a 6). Platební terminál salon nemá.
// Masáž zdarma za razítka se neeviduje: žádná platba se nepřijala (§ 4). Tržba se odesílá až tlačítkem
// „Přijmout platbu“ v detailu rezervace – pole „Platba“ u rezervace se vyplňuje už při objednání, proto na něj EET navázané není.
// Poukazy:  na částku  = prodej na místě „určeno k čerpání“ + uplatnění v salonu „čerpání“ (eviduje se i u poukazu z webu),
//           na konkrétní masáž = jen prodej na místě, uplatnění se neeviduje.
// Bez odezvy se tržba uloží do fronty a posílá znovu (zákon: nejpozději do 48 hodin).
// Režim: vypnuto (výchozí – nic se nezobrazuje ani neposílá) / test (Playground) / ostry.

const EET_NS = 'http://fs.gov.cz/eet/schema/v4';
const EET_URL = ['test' => 'https://pg.trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4', 'ostry' => 'https://trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4'];
const EET_START = '2027-01-01';   // dřív se v ostrém režimu neeviduje
const EET_ZPUSOBY = ['hotove' => 'Hotově', 'qr' => 'QR kódem', 'sek' => 'Šekem / poukázkou'];
const EET_TYPY = ['masaz' => 'Masáž', 'poukaz_prodej' => 'Prodej poukazu', 'poukaz_cerpani' => 'Uplatnění poukazu', 'storno' => 'Storno'];
const EET_STAVY = ['ceka' => '⏳ čeká na odeslání', 'odeslano' => '✅ zaevidováno', 'chyba' => '❌ odmítnuto'];

function eet_tabulky(): void
{
    static $ok = false; if ($ok) return; $ok = true;
    db()->exec("CREATE TABLE IF NOT EXISTS eet_firmy (
        firma_id INTEGER PRIMARY KEY, id_jednotky TEXT NOT NULL DEFAULT '', id_pokl TEXT NOT NULL DEFAULT 'KARTOTEKA1',
        eic TEXT NOT NULL DEFAULT '', cert_do TEXT, cert_soubor TEXT NOT NULL DEFAULT ''
    )");
    db()->exec("CREATE TABLE IF NOT EXISTS eet_trzby (
        id INTEGER PRIMARY KEY, prostredi TEXT NOT NULL, firma_id INTEGER, cas TEXT NOT NULL, dat_trzby TEXT NOT NULL,
        typ TEXT NOT NULL, zpusob TEXT NOT NULL DEFAULT '', castka INTEGER NOT NULL, urceno INTEGER, cerpano INTEGER,
        eic TEXT NOT NULL, id_jednotky TEXT NOT NULL, id_pokl TEXT NOT NULL, porad_cis TEXT NOT NULL,
        rezervace_id INTEGER, poukaz_id INTEGER, storno_id INTEGER, popis TEXT NOT NULL DEFAULT '', kdo TEXT NOT NULL DEFAULT '',
        stav TEXT NOT NULL DEFAULT 'ceka', pok TEXT NOT NULL DEFAULT '', odeslano TEXT, chyba TEXT NOT NULL DEFAULT '', varovani TEXT NOT NULL DEFAULT '',
        pokusu INTEGER NOT NULL DEFAULT 0, dalsi_pokus TEXT, UNIQUE(prostredi, eic, id_pokl, porad_cis)
    )");
    db()->exec('CREATE INDEX IF NOT EXISTS eet_trzby_stav ON eet_trzby(stav)');
    db()->exec('CREATE INDEX IF NOT EXISTS eet_trzby_rez ON eet_trzby(rezervace_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS eet_trzby_pk ON eet_trzby(poukaz_id)');
}

/** Nastavení se čte přímo z DB (nastaveni() si hodnoty během požadavku pamatuje). */
function eet_n(string $k, string $vych = ''): string { $v = qv('SELECT hodnota FROM nastaveni WHERE klic=?', ['eet_' . $k]); return $v === null || $v === false ? $vych : (string)$v; }
function eet_uloz_n(string $k, string $v): void { q('INSERT INTO nastaveni(klic,hodnota) VALUES(?,?) ON CONFLICT(klic) DO UPDATE SET hodnota=excluded.hodnota', ['eet_' . $k, $v]); }

function eet_rezim(): string { $r = eet_n('rezim', 'vypnuto'); return isset(EET_URL[$r]) ? $r : 'vypnuto'; }

/** Má se teď evidovat? (ostrý režim až od účinnosti zákona) */
function eet_zapnuto(): bool { $r = eet_rezim(); return $r === 'test' || ($r === 'ostry' && date('Y-m-d') >= EET_START); }

function eet_firma(): ?array
{
    eet_tabulky();
    return q1('SELECT f.id, f.nazev, f.ico, e.id_jednotky, e.id_pokl, e.eic, e.cert_do, e.cert_soubor FROM firmy f LEFT JOIN eet_firmy e ON e.firma_id=f.id WHERE f.id=?', [(int)eet_n('firma')]) ?: null;
}

/** Údaje pokladny pro daný režim: [eic, id_jednotky, id_pokl, firma_id, pem] nebo text chyby. */
function eet_pokladna(string $rezim, ?int $firmaId = null): array|string
{
    if ($rezim === 'test') return ['eic' => 'CZ00000019', 'id_jednotky' => '11', 'id_pokl' => 'KARTOTEKA-TEST', 'firma_id' => null, 'pem' => (string)require __DIR__ . '/eet_test_cert.php'];
    eet_tabulky();
    $f = $firmaId ? q1('SELECT firma_id AS id, id_jednotky, id_pokl, eic, cert_soubor FROM eet_firmy WHERE firma_id=?', [$firmaId]) : eet_firma();
    if (!$f) return 'Není vybraná firma, která tržby přijímá (Správa → EET).';
    if (!preg_match('~^[1-9]\d{0,8}$~', (string)$f['id_jednotky'])) return 'Chybí číslo evidenční jednotky z portálu MOJE daně (Správa → EET).';
    $pem = (string)$f['cert_soubor'] !== '' ? (string)@file_get_contents(eet_cert_dir() . '/' . basename((string)$f['cert_soubor'])) : '';
    if ($pem === '' || (string)$f['eic'] === '') return 'Chybí pokladní certifikát (Správa → EET).';
    return ['eic' => (string)$f['eic'], 'id_jednotky' => (string)$f['id_jednotky'], 'id_pokl' => (string)$f['id_pokl'] ?: 'KARTOTEKA1', 'firma_id' => (int)$f['id'], 'pem' => $pem];
}

function eet_cert_dir(): string { return dirname(cfg()['db_path']) . '/eet'; }

/** Certifikát z portálu (.p12/.pfx + heslo, nebo PEM) → [pem, eic, platí do] nebo text chyby. Heslo se nikam neukládá. */
function eet_cert_nacti(string $obsah, string $heslo): array|string
{
    $c = [];
    if (str_contains($obsah, '-----BEGIN')) {
        $k = openssl_pkey_get_private($obsah, $heslo);
        if (!$k || !@openssl_x509_read($obsah)) return 'V souboru chybí certifikát nebo soukromý klíč, případně nesedí heslo.';
        openssl_pkey_export($k, $klic); openssl_x509_export($obsah, $cert); $c = ['cert' => $cert, 'pkey' => $klic];
    } elseif (!openssl_pkcs12_read($obsah, $c, $heslo)) {
        $c = eet_p12_legacy($obsah, $heslo);
        if (!$c) return 'Certifikát se nepodařilo otevřít – zkontrolujte heslo a že jde o soubor .p12 stažený z portálu MOJE daně.';
    }
    if (!openssl_x509_check_private_key($c['cert'], $c['pkey'])) return 'Soukromý klíč k certifikátu nepatří.';
    $i = openssl_x509_parse($c['cert']);
    $eic = (string)($i['subject']['CN'] ?? '');
    if (!preg_match('~^CZ\d{8,10}$~', $eic)) return 'Tohle není pokladní certifikát EET (chybí v něm EIČ).';
    if (($i['validTo_time_t'] ?? 0) < time()) return 'Certifikát už neplatí (skončil ' . date('j. n. Y', (int)$i['validTo_time_t']) . ').';
    return ['pem' => $c['cert'] . "\n" . $c['pkey'], 'eic' => $eic, 'do' => date('Y-m-d', (int)$i['validTo_time_t']), 'test' => stripos((string)($i['issuer']['CN'] ?? ''), 'playground') !== false];
}

/**
 * Otevře .p12 ve starším šifrování (SHA1 + RC2-40 / 3DES), ve kterém certifikáty vydává portál MOJE daně.
 * OpenSSL 3 v PHP ho bez „legacy“ modulu neumí a kontejner ho mít nemusí, proto je rozbalení napsané tady (RFC 7292, RFC 2268).
 */
function eet_p12_legacy(string $obsah, string $heslo): ?array
{
    try {
        $bmp = mb_convert_encoding($heslo, 'UTF-16BE', 'UTF-8') . "\0\0";
        $pfx = eet_der($obsah)[0]['deti'];
        $safe = eet_der($pfx[1]['deti'][1]['deti'][0]['data'])[0]['deti'];
        $certy = []; $klic = null;
        foreach ($safe as $ci) {
            if (bin2hex($ci['deti'][0]['data']) === '2a864886f70d010706') {         // encryptedData
                $e = $ci['deti'][1]['deti'][0]['deti'][1]['deti'];
                $t = $e[2]; $sifra = isset($t['deti']) && $t['deti'] ? implode('', array_column($t['deti'], 'data')) : $t['data'];
                $data = eet_pbe($e[1], $sifra, $bmp);
            } else $data = $ci['deti'][1]['deti'][0]['data'];
            foreach (eet_der($data)[0]['deti'] as $bag) {
                $typ = bin2hex($bag['deti'][0]['data']); $h = $bag['deti'][1]['deti'][0];
                if ($typ === '2a864886f70d010c0a0103') $certy[] = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($h['deti'][1]['deti'][0]['data']), 64, "\n") . "-----END CERTIFICATE-----\n";
                if ($typ === '2a864886f70d010c0a0102') $klic = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode(eet_pbe($h['deti'][0], $h['deti'][1]['data'], $bmp)), 64, "\n") . "-----END PRIVATE KEY-----\n";
            }
        }
        $k = $klic ? @openssl_pkey_get_private($klic) : false;
        if (!$k) return null;
        foreach ($certy as $c) if (@openssl_x509_check_private_key($c, $k)) { openssl_pkey_export($k, $kk); return ['cert' => $c, 'pkey' => $kk]; }   // ostatní jsou certifikáty autority
    } catch (Throwable $e) {}
    return null;
}

/** Jednoduchý rozbor DER: [['tag','data','deti'], …]. */
function eet_der(string $d): array
{
    $o = []; $i = 0; $n = strlen($d);
    while ($i < $n) {
        $tag = ord($d[$i++]); $l = ord($d[$i++] ?? throw new RuntimeException('DER'));
        if ($l === 0x80) throw new RuntimeException('DER');
        if ($l > 0x80) { $b = $l & 0x7f; $l = 0; while ($b--) $l = $l << 8 | ord($d[$i++] ?? throw new RuntimeException('DER')); }
        if ($i + $l > $n) throw new RuntimeException('DER');
        $x = substr($d, $i, $l); $i += $l;
        $o[] = ['tag' => $tag, 'data' => $x, 'deti' => $tag & 0x20 ? eet_der($x) : []];
    }
    return $o;
}

function eet_pbe(array $alg, string $sifra, string $bmp): string
{
    $oid = bin2hex($alg['deti'][0]['data']); $sul = $alg['deti'][1]['deti'][0]['data']; $it = (int)hexdec(bin2hex($alg['deti'][1]['deti'][1]['data']));
    $iv = eet_p12_kdf($bmp, $sul, $it, 2, 8);
    if ($oid === '2a864886f70d010c0103') $o = openssl_decrypt($sifra, 'des-ede3-cbc', eet_p12_kdf($bmp, $sul, $it, 1, 24), OPENSSL_RAW_DATA, $iv);
    elseif ($oid === '2a864886f70d010c0106') $o = eet_rc2_cbc($sifra, eet_p12_kdf($bmp, $sul, $it, 1, 5), $iv);
    else throw new RuntimeException('Neznámé šifrování .p12');
    if ($o === false) throw new RuntimeException('Heslo');
    return $o;
}

/** Odvození klíče podle PKCS#12 (SHA-1). $id: 1 = klíč, 2 = IV. */
function eet_p12_kdf(string $bmp, string $sul, int $it, int $id, int $delka): string
{
    $dopln = fn(string $x): string => $x === '' ? '' : substr(str_repeat($x, (int)ceil(64 * ceil(strlen($x) / 64) / strlen($x))), 0, 64 * (int)ceil(strlen($x) / 64));
    $I = $dopln($sul) . $dopln($bmp); $o = '';
    while (strlen($o) < $delka) {
        $A = str_repeat(chr($id), 64) . $I;
        for ($i = 0; $i < $it; $i++) $A = sha1($A, true);
        $o .= $A; $B = substr(str_repeat($A, 4), 0, 64);
        foreach ($bl = str_split($I, 64) as $k => $b) {
            $c = 1;
            for ($j = 63; $j >= 0; $j--) { $c += ord($b[$j]) + ord($B[$j]); $b[$j] = chr($c & 255); $c >>= 8; }
            $bl[$k] = $b;
        }
        $I = implode('', $bl);
    }
    return substr($o, 0, $delka);
}

/** RC2-40 v režimu CBC (jen dešifrování). */
function eet_rc2_cbc(string $d, string $klic, string $iv): string
{
    $pi = array_values(unpack('C*', hex2bin('d978f9c419ddb5ed28e9fd794aa0d89dc67e37832b76538e624c6488448bfba2179a59f587b34f1361456d8d09817d32bd8f40eb86b77b0bf09521225c6b4e8254d66593ce60b21c7356c014a78cf1dc1275ca1f3bbee4d1423dd430a33cb6266fbf0eda4669075727f21d9bbc944303f811c7f690ef3ee706c3d52fc8661ed708e8eade8052eef784aa72ac354d6a2a961ad2715a1549744b9fd05e0418a4ecc2e0416e0f51cbcc2491af50a1f47039997c3a8523b8b47afc02365b255597312d5dfa98e38a92ae05df2910676cbac9d300e6cfe19ea82c6316013f58e289a90d38341bab33ffb0bb480c5fb9b1cd2ec5f3db47e5a59c770aa62068fe7fc1ad')));
    $L = array_values(unpack('C*', $klic)); $T = count($L); $T8 = 5; $TM = 0xff;
    for ($i = $T; $i < 128; $i++) $L[$i] = $pi[($L[$i - 1] + $L[$i - $T]) & 255];
    $L[128 - $T8] = $pi[$L[128 - $T8] & $TM];
    for ($i = 127 - $T8; $i >= 0; $i--) $L[$i] = $pi[$L[$i + 1] ^ $L[$i + $T8]];
    $K = []; for ($i = 0; $i < 64; $i++) $K[$i] = $L[2 * $i] | $L[2 * $i + 1] << 8;
    $s = [1, 2, 3, 5]; $o = '';
    foreach (str_split($d, 8) as $blok) {
        if (strlen($blok) !== 8) throw new RuntimeException('RC2');
        $R = array_values(unpack('v4', $blok)); $j = 63;
        for ($kolo = 15; $kolo >= 0; $kolo--) {
            for ($i = 3; $i >= 0; $i--) {
                $R[$i] = ($R[$i] >> $s[$i] | $R[$i] << 16 - $s[$i]) & 0xffff;
                $R[$i] = ($R[$i] - $K[$j--] - ($R[($i + 3) & 3] & $R[($i + 2) & 3]) - (~$R[($i + 3) & 3] & 0xffff & $R[($i + 1) & 3])) & 0xffff;
            }
            if ($kolo === 11 || $kolo === 5) for ($i = 3; $i >= 0; $i--) $R[$i] = ($R[$i] - $K[$R[($i + 3) & 3] & 63]) & 0xffff;
        }
        $o .= pack('v4', ...$R) ^ $iv; $iv = $blok;
    }
    $v = ord($o[-1]);
    if ($v < 1 || $v > 8) throw new RuntimeException('Heslo');
    return substr($o, 0, -$v);
}

// ------------------------------------------------------------------ datová zpráva

function eet_uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 0x0f | 0x40); $b[8] = chr(ord($b[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }

function eet_castka(int $kc): string { return $kc . '.00'; }

/** Podepsaná SOAP zpráva. $t = řádek eet_trzby (nebo stejné klíče). */
function eet_zprava(array $t, string $pem, string $uuid, bool $prvni, bool $overeni = false): string
{
    $wsse = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
    $wsu = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';
    $x509 = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-x509-token-profile-1.0#X509v3';
    $c14 = 'http://www.w3.org/2001/10/xml-exc-c14n#'; $soap = 'http://schemas.xmlsoap.org/soap/envelope/'; $dsNs = 'http://www.w3.org/2000/09/xmldsig#';
    $idB = 'id-' . bin2hex(random_bytes(12)); $idT = 'X509-' . bin2hex(random_bytes(12));

    $h = ['uuid_zpravy' => $uuid, 'dat_odesl' => date('c'), 'prvni_zaslani' => $prvni ? 'true' : 'false'];
    if ($overeni) $h['overeni'] = 'true';
    $d = ['eic_popl' => $t['eic'], 'id_jednotky' => $t['id_jednotky'], 'id_pokl' => $t['id_pokl'], 'porad_cis' => $t['porad_cis'], 'dat_trzby' => $t['dat_trzby'], 'celk_trzba' => eet_castka((int)$t['castka'])];
    if ($t['urceno'] !== null) $d['urceno_cerp_zuct'] = eet_castka((int)$t['urceno']);
    if ($t['cerpano'] !== null) $d['cerp_zuct'] = eet_castka((int)$t['cerpano']);
    $atr = function (array $a): string { $o = ''; foreach ($a as $k => $v) $o .= ' ' . $k . '="' . htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES) . '"'; return $o; };

    preg_match('~-----BEGIN CERTIFICATE-----(.+?)-----END~s', $pem, $m);
    $cert = preg_replace('~\s+~', '', $m[1] ?? '');
    $doc = new DOMDocument();
    $doc->loadXML('<soap:Envelope xmlns:soap="' . $soap . '"><soap:Header><wsse:Security xmlns:wsse="' . $wsse . '" xmlns:wsu="' . $wsu . '" soap:mustUnderstand="1">'
        . '<wsse:BinarySecurityToken EncodingType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary" ValueType="' . $x509 . '" wsu:Id="' . $idT . '">' . $cert . '</wsse:BinarySecurityToken>'
        . '<ds:Signature xmlns:ds="' . $dsNs . '"><ds:SignedInfo><ds:CanonicalizationMethod Algorithm="' . $c14 . '"/><ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/>'
        . '<ds:Reference URI="#' . $idB . '"><ds:Transforms><ds:Transform Algorithm="' . $c14 . '"/></ds:Transforms><ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><ds:DigestValue></ds:DigestValue></ds:Reference></ds:SignedInfo>'
        . '<ds:SignatureValue></ds:SignatureValue><ds:KeyInfo><wsse:SecurityTokenReference><wsse:Reference URI="#' . $idT . '" ValueType="' . $x509 . '"/></wsse:SecurityTokenReference></ds:KeyInfo></ds:Signature></wsse:Security></soap:Header>'
        . '<soap:Body xmlns:wsu="' . $wsu . '" wsu:Id="' . $idB . '"><tns:Trzba xmlns:tns="' . EET_NS . '"><tns:Hlavicka' . $atr($h) . '/><tns:Data' . $atr($d) . '/></tns:Trzba></soap:Body></soap:Envelope>');
    $prvek = fn(string $ns, string $n) => $doc->getElementsByTagNameNS($ns, $n)->item(0);
    $prvek($dsNs, 'DigestValue')->textContent = base64_encode(hash('sha256', $prvek($soap, 'Body')->C14N(true), true));
    $k = openssl_pkey_get_private($pem);
    if (!$k || !openssl_sign($prvek($dsNs, 'SignedInfo')->C14N(true), $podpis, $k, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Zprávu EET se nepodařilo podepsat.');
    $prvek($dsNs, 'SignatureValue')->textContent = base64_encode($podpis);
    return (string)$doc->saveXML($doc->documentElement);
}

/** Pošle zprávu. Vrací ['ok'=>bool, 'pok', 'kod', 'text', 'varovani'=>[], 'sit'=>bool (bez odezvy – zkusit znovu)]. */
function eet_posli(string $url, string $xml, string $uuid, int $limit): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $xml, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min(4, $limit), CURLOPT_TIMEOUT => $limit,
        CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "http://fs.gov.cz/eet/OdeslaniTrzby"', 'Expect:']]);
    $o = curl_exec($c); $err = curl_error($c); $http = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    return eet_odpoved($o === false ? '' : (string)$o, $uuid, $err !== '' ? $err : "HTTP $http");
}

function eet_odpoved(string $o, string $uuid, string $popis = ''): array
{
    $v = ['ok' => false, 'pok' => '', 'kod' => null, 'text' => 'bez odezvy (' . $popis . ')', 'varovani' => [], 'sit' => true];
    $doc = new DOMDocument();
    if ($o === '' || !@$doc->loadXML($o, LIBXML_NONET)) return $v;
    $hl = $doc->getElementsByTagNameNS(EET_NS, 'Hlavicka')->item(0);
    $p = $doc->getElementsByTagNameNS(EET_NS, 'Potvrzeni')->item(0); $ch = $doc->getElementsByTagNameNS(EET_NS, 'Chyba')->item(0);
    foreach ($doc->getElementsByTagNameNS(EET_NS, 'Varovani') as $w) $v['varovani'][] = $w->getAttribute('kod_varov') . ': ' . trim($w->textContent);
    if ($p && $hl && strcasecmp($hl->getAttribute('uuid_zpravy'), $uuid) === 0) return ['ok' => true, 'pok' => $p->getAttribute('pok'), 'kod' => null, 'text' => '', 'sit' => false] + $v;
    if ($ch) { $k = (int)$ch->getAttribute('kod'); return ['kod' => $k, 'text' => trim($ch->textContent), 'sit' => $k === -1] + $v; }   // −1 = dočasná chyba, poslat znovu
    return $v;
}

// ------------------------------------------------------------------ evidence

/** Kdo má právě směnu na recepci (schválené směny) – pole jmen. */
function eet_na_smene(): array
{
    try {
        return q("SELECT DISTINCT u.jmeno FROM smeny s JOIN uzivatele u ON u.id=s.uzivatel_id WHERE u.aktivni=1 AND s.stav='schvaleno' AND s.datum=? AND s.od<=? AND s.do_>? ORDER BY u.jmeno",
            [date('Y-m-d'), date('H:i'), date('H:i')])->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { return []; }
}

/** Kdo peníze přijal: vybraný ve formuláři, jinak vedoucí podle přihlášení, jinak recepční podle směny (tablet a čtečka mohou být společné). */
function eet_prijal(): string
{
    $v = trim((string)($_POST['prijal'] ?? ''));
    if ($v !== '' && q1('SELECT 1 FROM uzivatele WHERE jmeno=? AND aktivni=1', [$v])) return $v;
    $u = uzivatel(); $ja = (string)($u['jmeno'] ?? '');
    if ($ja !== '' && smi_upravit_tym($u)) return $ja;
    $sm = eet_na_smene();
    if ($ja !== '' && in_array($ja, $sm, true)) return $ja;
    if (count($sm) === 1) return $sm[0];
    return $ja !== '' ? $ja : 'neurčeno';
}

/** Volba „Peníze přijal(a)“ / „Vydal(a)“: lidé s účtem v kartotéce, ti na směně první. Když nejde poznat, kdo to je, musí se vybrat. */
function eet_prijal_volba(string $popisek = 'Peníze přijal(a)'): string
{
    $sm = eet_na_smene(); $ja = eet_prijal();
    $lide = q('SELECT DISTINCT jmeno FROM uzivatele WHERE aktivni=1 ORDER BY jmeno')->fetchAll(PDO::FETCH_COLUMN);
    if (count($lide) < 2) return '';
    usort($lide, fn($a, $b) => [!in_array($a, $sm, true), $a] <=> [!in_array($b, $sm, true), $b]);
    $o = '<label>' . h($popisek) . '<select name="prijal" required style="max-width:260px">' . (in_array($ja, $lide, true) ? '' : '<option value="">— vyberte —</option>');
    foreach ($lide as $j) $o .= '<option' . ($j === $ja ? ' selected' : '') . ' value="' . h($j) . '">' . h($j) . (in_array($j, $sm, true) ? ' · na směně' : '') . '</option>';
    return $o . '</select></label>';
}

/** Zaeviduje tržbu a hned ji zkusí odeslat. Vrací řádek eet_trzby, null = EET vypnuté, nebo text chyby (nic se neuložilo). */
function eet_zaeviduj(string $typ, int $castka, array $x = []): array|string|null
{
    if (!eet_zapnuto()) return null;
    eet_tabulky();
    if ($castka === 0) return 'Částka je nulová.';
    $rezim = eet_rezim(); $pk = eet_pokladna($rezim);
    if (is_string($pk)) return $pk;
    $id = 0;
    for ($i = 0; $i < 5 && !$id; $i++) {   // pořadové číslo: rok + pořadí, bez mezer v řadě; souběh řeší UNIQUE
        $rok = date('y');
        $n = (int)qv('SELECT COALESCE(MAX(CAST(SUBSTR(porad_cis,4) AS INTEGER)),0) FROM eet_trzby WHERE prostredi=? AND eic=? AND id_pokl=? AND porad_cis LIKE ?', [$rezim, $pk['eic'], $pk['id_pokl'], "$rok-%"]) + 1;
        try {
            q('INSERT INTO eet_trzby(prostredi,firma_id,cas,dat_trzby,typ,zpusob,castka,urceno,cerpano,eic,id_jednotky,id_pokl,porad_cis,rezervace_id,poukaz_id,storno_id,popis,kdo) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$rezim, $pk['firma_id'], nyni(), date('c'), $typ, (string)($x['zpusob'] ?? ''), $castka, $x['urceno'] ?? null, $x['cerpano'] ?? null, $pk['eic'], $pk['id_jednotky'], $pk['id_pokl'],
                 sprintf('%s-%06d', $rok, $n), $x['rezervace_id'] ?? null, $x['poukaz_id'] ?? null, $x['storno_id'] ?? null, (string)($x['popis'] ?? ''), eet_prijal()]);
            $id = (int)db()->lastInsertId();
        } catch (PDOException $e) { if (!str_contains($e->getMessage(), 'UNIQUE')) throw $e; }
    }
    if (!$id) return 'Tržbu se nepodařilo uložit, zkuste to znovu.';
    zapis_log('eet_trzba', "#$id $typ $castka Kč ($rezim)");
    return eet_odesli($id, 6);
}

/** Odešle (nebo znovu odešle) uloženou tržbu. */
function eet_odesli(int $id, int $limit = 8): array
{
    $t = q1('SELECT * FROM eet_trzby WHERE id=?', [$id]);
    if (!$t || $t['stav'] === 'odeslano') return $t ?: [];
    $pokus = (int)$t['pokusu'] + 1;
    // zamluvit další pokus dopředu, aby tutéž tržbu neposílaly dvě stránky zároveň
    $za = min(1800, 60 * 2 ** min(5, $pokus - 1));
    q('UPDATE eet_trzby SET pokusu=?, dalsi_pokus=? WHERE id=?', [$pokus, date('Y-m-d H:i:s', time() + $za), $id]);
    $pk = eet_pokladna($t['prostredi'], $t['firma_id'] !== null ? (int)$t['firma_id'] : null);
    if (is_string($pk)) { q('UPDATE eet_trzby SET chyba=? WHERE id=?', [$pk, $id]); return q1('SELECT * FROM eet_trzby WHERE id=?', [$id]); }
    if ($t['stav'] === 'chyba') {   // odmítnutá tržba nikde zaevidovaná není → poslat s aktuálně nastavenými (opravenými) údaji
        q('UPDATE eet_trzby SET eic=?, id_jednotky=? WHERE id=?', [$pk['eic'], $pk['id_jednotky'], $id]);
        $t = ['eic' => $pk['eic'], 'id_jednotky' => $pk['id_jednotky']] + $t; $pokus = 1;
    }
    try { $uuid = eet_uuid(); $o = eet_posli(EET_URL[$t['prostredi']], eet_zprava($t, $pk['pem'], $uuid, $pokus === 1), $uuid, $limit); }
    catch (Throwable $e) { $o = ['ok' => false, 'pok' => '', 'kod' => null, 'text' => $e->getMessage(), 'varovani' => [], 'sit' => true]; }
    $var = implode(' | ', $o['varovani']);
    if ($o['ok']) q("UPDATE eet_trzby SET stav='odeslano', pok=?, odeslano=?, chyba='', varovani=?, dalsi_pokus=NULL WHERE id=?", [$o['pok'], nyni(), $var, $id]);
    else {
        if ($o['sit']) eet_uloz_n('pauza', (string)(time() + 90));   // server neodpovídá → fronta chvíli počká, ať nebrzdí stránky
        q('UPDATE eet_trzby SET stav=?, chyba=?, varovani=? WHERE id=?', [$o['sit'] ? 'ceka' : 'chyba', ($o['kod'] !== null ? "kód $o[kod]: " : '') . $o['text'], $var, $id]);
        if (!$o['sit']) eet_upozorni("EET odmítlo tržbu č. $t[porad_cis]", "Finanční správa odmítla tržbu $t[porad_cis] ($t[castka] Kč, " . date('j. n. Y H:i', strtotime($t['cas'])) . "):\n$o[text]\n\nOtevřete Správa → EET.", $t['prostredi']);
    }
    return q1('SELECT * FROM eet_trzby WHERE id=?', [$id]);
}

/** Fronta: při načtení stránky pošle nejvýš jednu čekající tržbu; když něco visí přes 12 hodin, upozorní salon. */
function eet_tik(): void
{
    if (eet_n('rezim', 'vypnuto') === 'vypnuto') return;
    eet_tabulky();
    $t = q1("SELECT id FROM eet_trzby WHERE stav='ceka' AND (dalsi_pokus IS NULL OR dalsi_pokus<=?) ORDER BY id LIMIT 1", [nyni()]);
    if ($t && time() >= (int)eet_n('pauza', '0')) eet_odesli((int)$t['id'], 6);
    $stare = q("SELECT porad_cis, castka, cas, chyba FROM eet_trzby WHERE stav='ceka' AND prostredi='ostry' AND cas<? ORDER BY id", [date('Y-m-d H:i:s', time() - 12 * 3600)])->fetchAll();
    if ($stare && eet_n('upozorneno') !== date('Y-m-d')) {
        eet_uloz_n('upozorneno', date('Y-m-d'));
        eet_upozorni('EET: ' . count($stare) . ' neodeslaných tržeb', "Tyto tržby se zatím nepodařilo odeslat (zákon: do 48 hodin):\n\n"
            . implode("\n", array_map(fn($s) => "$s[porad_cis] · $s[castka] Kč · přijato " . date('j. n. Y H:i', strtotime($s['cas'])) . " · $s[chyba]", $stare)) . "\n\nOtevřete Správa → EET.", 'ostry');
    }
}

function eet_upozorni(string $predmet, string $text, string $prostredi): void
{
    if ($prostredi !== 'ostry') return;
    foreach (posta_upozorneni() as $a) { try { posli_email($a, $predmet, $text, null, 'interni'); } catch (Throwable $e) {} }
}

/** Text pro recepci po zaevidování. */
function eet_flash(array|string|null $t): void
{
    if ($t === null) return;
    if (is_string($t)) { flash('EET: tržba NENÍ zaevidovaná – ' . $t, 'err'); return; }
    $test = $t['prostredi'] === 'test' ? ' (TEST)' : '';
    if ($t['stav'] === 'odeslano') flash("EET$test: " . eet_kc((int)$t['castka']) . ' zaevidováno.' . ($t['varovani'] !== '' ? " Finanční správa hlásí: $t[varovani]" : ''), $t['varovani'] !== '' ? 'warn' : 'ok');
    elseif ($t['stav'] === 'ceka') flash("EET$test: Finanční správa teď neodpovídá, tržba je uložená a odešle se sama. Zákazníka můžete v klidu odbavit.", 'warn');
    else flash("EET$test: tržba byla odmítnuta – $t[chyba]. Zkontrolujte Správa → EET.", 'err');
}

function eet_kc(int $c): string { return ($c < 0 ? '−' : '') . kc(abs($c)); }

/** Poukaz na konkrétní masáž (ne na částku)? Rozhoduje o tom, zda se eviduje uplatnění. */
function eet_poukaz_na_sluzbu(array $p): bool { return trim((string)($p['sluzba_text'] ?? '')) !== ''; }

/** Prodej poukazu zaplacený na místě. */
function eet_poukaz_prodej(int $id, string $zpusob): void
{
    if (!eet_zapnuto() || !($p = q1('SELECT * FROM poukazy WHERE id=?', [$id])) || $p['platba'] === 'darek') return;
    eet_tabulky();
    if (q1("SELECT 1 FROM eet_trzby t WHERE poukaz_id=? AND typ='poukaz_prodej' AND prostredi=? AND NOT EXISTS (SELECT 1 FROM eet_trzby s WHERE s.storno_id=t.id)", [$id, eet_rezim()])) return;   // už zaevidováno
    $c = (int)$p['hodnota'];
    eet_flash(eet_zaeviduj('poukaz_prodej', $c, ['zpusob' => $zpusob, 'poukaz_id' => $id, 'urceno' => eet_poukaz_na_sluzbu($p) ? null : $c, 'popis' => 'Poukaz ' . $p['kod']]));
}

/** Uplatnění poukazu v salonu: u poukazu na částku se eviduje čerpání, u poukazu na konkrétní masáž ne. */
function eet_poukaz_cerpani(array $p, int $castka, ?int $rezId = null): void
{
    if (!eet_zapnuto() || $castka < 1 || ($p['platba'] ?? '') === 'darek' || eet_poukaz_na_sluzbu($p) || eet_n('cerpani', '1') !== '1') return;
    eet_flash(eet_zaeviduj('poukaz_cerpani', $castka, ['zpusob' => 'poukaz', 'poukaz_id' => (int)$p['id'], 'rezervace_id' => $rezId, 'cerpano' => $castka, 'popis' => 'Poukaz ' . $p['kod']]));
}

/** Storno / vrácení celé tržby (záporná tržba). */
function eet_storno(int $id): array|string|null
{
    eet_tabulky();
    $t = q1('SELECT * FROM eet_trzby WHERE id=?', [$id]);
    if (!$t || $t['typ'] === 'storno') return 'Tuhle tržbu nejde stornovat.';
    if ($t['prostredi'] !== eet_rezim()) return 'Tržba je z jiného režimu.';
    if ($t['stav'] === 'chyba') return 'Tržbu Finanční správa nepřijala, není co stornovat.';
    if (q1('SELECT 1 FROM eet_trzby WHERE storno_id=?', [$id])) return 'Tržba už je stornovaná.';
    return eet_zaeviduj('storno', -(int)$t['castka'], ['zpusob' => $t['zpusob'], 'rezervace_id' => $t['rezervace_id'], 'poukaz_id' => $t['poukaz_id'], 'storno_id' => $id,
        'urceno' => $t['urceno'] !== null ? -(int)$t['urceno'] : null, 'cerpano' => $t['cerpano'] !== null ? -(int)$t['cerpano'] : null, 'popis' => 'Storno ' . $t['porad_cis']]);
}

// ------------------------------------------------------------------ karty v rezervaci a poukazu

/** Zpracuje akce eet_* z detailu rezervace / poukazu. */
function eet_post(string $zpet): void
{
    $akce = (string)($_POST['akce'] ?? '');
    if (!in_array($akce, ['eet_prijmout', 'eet_storno', 'eet_poukaz', 'eet_zdarma'], true) || !eet_zapnuto()) return;
    $zp = isset(EET_ZPUSOBY[$_POST['zpusob'] ?? '']) ? (string)$_POST['zpusob'] : '';
    if ($akce === 'eet_storno') {
        $t = eet_storno((int)($_POST['eet_id'] ?? 0));
        if (is_string($t)) flash($t, 'err'); else eet_flash($t);
    } elseif ($akce === 'eet_zdarma') {
        // masáž zdarma za razítka: stejné pravidlo jako u pole Platba „Bonus – zdarma“; do EET nejde nic
        $r = q1('SELECT * FROM rezervace WHERE id=?', [(int)($_GET['id'] ?? 0)]);
        if (!$r || $r['platba'] === 'bonus') { /* není co měnit */ }
        elseif (eet_prijato((int)$r['id']) > 0) flash('Za tuhle masáž už je přijatá platba. Nejdřív ji stornujte.', 'err');
        elseif (!empty($r['sleva_id'])) flash('Slevu z e-mailu nejde spojit s masáží zdarma.', 'err');
        elseif (!eet_ma_zdarma($r)) flash('Zákazník zatím nemá nárok na masáž zdarma.', 'err');
        else {
            q("UPDATE rezervace SET platba='bonus', cena=0, zmeneno=?, zmenil=? WHERE id=?", [nyni(), kdo(), $r['id']]);
            zapis_log('rezervace_zdarma', '#' . $r['id']); flash('Masáž zdarma z věrnostní kartičky zapsaná. Do EET se neposílá nic.');
        }
    } elseif ($zp === '') flash('Vyberte, jak zákazník zaplatil.', 'err');
    elseif ($akce === 'eet_prijmout') {
        $r = q1('SELECT id, cena, platba FROM rezervace WHERE id=?', [(int)($_GET['id'] ?? 0)]);
        $c = (int)($_POST['castka'] ?? 0);
        if (!$r || $c < 1) flash('Zadejte přijatou částku.', 'err');
        else {
            $prij = eet_prijato((int)$r['id']);
            if ($prij >= (int)$r['cena'] && empty($_POST['i_tak'])) flash('Tahle masáž už je zaplacená (' . eet_kc($prij) . '). Další platbu zaškrtněte „přijmout i tak“.', 'err');
            else {
                $t = eet_zaeviduj('masaz', $c, ['zpusob' => $zp, 'rezervace_id' => (int)$r['id'], 'popis' => 'Rezervace #' . $r['id']]);
                if (is_array($t) && $r['platba'] !== 'poukaz') q('UPDATE rezervace SET platba=?, zmeneno=?, zmenil=? WHERE id=?', [['hotove' => 'hotove', 'qr' => 'prevod', 'sek' => 'hotove'][$zp], nyni(), kdo(), $r['id']]);
                eet_flash($t);
            }
        }
    } else eet_poukaz_prodej((int)($_GET['id'] ?? 0), $zp);
    presmeruj($zpet);
}

function eet_ma_zdarma(array $r): bool { $z = q1('SELECT * FROM zakaznici WHERE id=?', [(int)$r['zakaznik_id']]); return $z && (int)zakaznik_bonus($z)['zdarma'] > 0; }

/** Kolik se za rezervaci už přijalo (platby i uplatněné poukazy, po odečtení storen). */
function eet_prijato(int $rezId): int
{
    eet_tabulky();
    // poukazy se počítají z jejich pohybů, ne z EET (uplatnění poukazu na konkrétní masáž se do EET neposílá)
    return (int)qv("SELECT COALESCE(SUM(t.castka),0) FROM eet_trzby t LEFT JOIN eet_trzby p ON p.id=t.storno_id WHERE t.rezervace_id=? AND t.prostredi=? AND t.stav<>'chyba' AND COALESCE(p.typ,t.typ)='masaz'", [$rezId, eet_rezim()])
        + eet_poukazem($rezId);
}

/** Kolik je za rezervaci uhrazeno poukazem. */
function eet_poukazem(int $rezId): int { return (int)qv('SELECT COALESCE(SUM(ABS(castka)),0) FROM poukaz_pohyby WHERE rezervace_id=?', [$rezId]); }

function eet_radky_html(array $rows): string
{
    if (!$rows) return '';
    $o = '<div style="margin:8px 0">';
    foreach ($rows as $t) {
        $lze = $t['typ'] !== 'storno' && $t['stav'] !== 'chyba' && !q1('SELECT 1 FROM eet_trzby WHERE storno_id=?', [$t['id']]);
        $o .= '<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:6px 0;border-top:1px solid var(--bd)"><b>' . eet_kc((int)$t['castka']) . '</b> <span>' . h((EET_TYPY[$t['typ']] ?? $t['typ']) . (isset(EET_ZPUSOBY[$t['zpusob']]) ? ' · ' . EET_ZPUSOBY[$t['zpusob']] : '')) . '</span>'
            . '<span class="muted small">' . h(date('j. n. H:i', strtotime($t['cas'])) . ' · č. ' . $t['porad_cis'] . ' · ' . $t['kdo']) . '</span> <span class="small">' . EET_STAVY[$t['stav']] . '</span>'
            . ($lze ? '<form method="post" class="inline">' . csrf_pole() . '<input type="hidden" name="akce" value="eet_storno"><input type="hidden" name="eet_id" value="' . (int)$t['id'] . '"><button class="btn small" data-confirm="Stornovat ' . eet_kc((int)$t['castka']) . '? Finanční správě se pošle záporná tržba. Peníze zákazníkovi vraťte ručně.">Storno</button></form>' : '')
            . ($t['pok'] !== '' ? '<span class="muted small" style="flex-basis:100%;word-break:break-all">Potvrzovací kód ' . h($t['pok']) . '</span>' : '') . ($t['chyba'] !== '' && $t['stav'] !== 'odeslano' ? '<span class="warn small" style="flex-basis:100%">' . h($t['chyba']) . '</span>' : '') . '</div>';
    }
    return $o . '</div>';
}

function eet_test_pruh(): string { return eet_rezim() === 'test' ? '<p class="flash warn" style="margin:0 0 8px"><b>EET běží v TESTU</b> – posílá se do zkušebního prostředí, tržba se tím neeviduje.</p>' : ''; }

/** Karta „Přijmout platbu“ v detailu rezervace. */
function eet_rezervace_karta(array $r): string
{
    if (!eet_zapnuto() || in_array($r['stav'], ['zadost', 'odmitnuto', 'zruseno_vcas'], true)) return '';
    eet_tabulky();
    $rows = q('SELECT * FROM eet_trzby WHERE rezervace_id=? AND prostredi=? ORDER BY id', [$r['id'], eet_rezim()])->fetchAll();
    $prij = eet_prijato((int)$r['id']); $zb = max(0, (int)$r['cena'] - $prij); $hot = $prij >= (int)$r['cena'] && $prij > 0;
    $o = '<section class="card" id="eet"><h2>💰 Platba na místě</h2>' . eet_test_pruh();
    if ($hot) $o .= '<p><b>✅ Zaplaceno ' . eet_kc($prij) . '</b></p>';
    elseif ($r['platba'] === 'bonus') return $o . '<p class="muted">Masáž zdarma z věrnostní kartičky – do EET se neposílá nic.</p></section>';
    elseif ($r['platba'] === 'darek') return $o . '<p>🎁 <b>Dárek od salonu</b> – zákazník nic neplatí, do EET se neposílá nic.</p></section>';
    elseif ($prij > 0) $o .= '<p>Přijato ' . eet_kc($prij) . ', <b>zbývá ' . eet_kc($zb) . '</b></p>';
    if (($pou = eet_poukazem((int)$r['id'])) > 0) $o .= '<p class="muted small">Z toho poukazem ' . eet_kc($pou) . '.</p>';
    $o .= eet_radky_html($rows);
    if ($prij === 0 && empty($r['sleva_id']) && eet_ma_zdarma($r)) $o .= '<form method="post" style="margin:0 0 10px;padding:10px;border-radius:8px;background:#e7f3ec">' . csrf_pole() . '<input type="hidden" name="akce" value="eet_zdarma"><p style="margin:0 0 6px"><b>🎁 Zákazník má masáž zdarma</b> – nasbíral všechna razítka.</p><button class="btn" style="min-height:48px" data-confirm="Zapsat tuhle masáž jako zdarma? Kartička se tím vyčerpá.">Uplatnit masáž zdarma</button></form>';
    $form = '<form method="post">' . csrf_pole() . '<input type="hidden" name="akce" value="eet_prijmout">' . ($hot ? '<input type="hidden" name="i_tak" value="1">' : '')
        . '<label>Přijatá částka (Kč)<input type="number" name="castka" inputmode="numeric" min="1" value="' . ($zb ?: '') . '" style="font-size:1.3rem;max-width:180px"></label>'
        . eet_prijal_volba()
        . '<p class="muted small" style="margin:6px 0">Klepněte, až když zákazník opravdu zaplatí – tržba se hned odešle Finanční správě.</p><div style="display:flex;flex-wrap:wrap;gap:8px">';
    foreach (EET_ZPUSOBY as $k => $n) $form .= '<button class="btn primary" name="zpusob" value="' . $k . '" style="min-height:52px;font-size:1.05rem">' . h($n) . '</button>';
    $form .= '</div></form>';
    return $o . ($hot ? '<details><summary class="small">Přijmout další platbu</summary>' . $form . '</details>' : $form) . '</section>';
}

/** Karta EET u poukazu. */
function eet_poukaz_karta(array $p): string
{
    if (!eet_zapnuto()) return '';
    if ($p['platba'] === 'darek') return '<section class="card" id="eet"><h2>💰 EET</h2><p>🎁 Dárek od salonu – nikdo za něj neplatil, do EET se neposílá nic (ani při uplatnění).</p></section>';
    eet_tabulky();
    $rows = q('SELECT * FROM eet_trzby WHERE poukaz_id=? AND prostredi=? ORDER BY id', [$p['id'], eet_rezim()])->fetchAll();
    $prodej = false; foreach ($rows as $t) if ($t['typ'] === 'poukaz_prodej' && !q1('SELECT 1 FROM eet_trzby WHERE storno_id=?', [$t['id']])) $prodej = true;
    $o = '<section class="card" id="eet"><h2>💰 EET</h2>' . eet_test_pruh() . eet_radky_html($rows);
    if (!$prodej && in_array($p['stav'], ['zaplaceno', 'vydano'], true)) {
        $o .= '<details><summary class="small">Zaplatil zákazník poukaz na místě a není tu zapsaný?</summary><form method="post" style="margin-top:8px">' . csrf_pole() . '<input type="hidden" name="akce" value="eet_poukaz"><p class="muted small">Poukaz zaplacený převodem z domova se neeviduje.</p>' . eet_prijal_volba() . '<div style="display:flex;flex-wrap:wrap;gap:8px">';
        foreach (EET_ZPUSOBY as $k => $n) $o .= '<button class="btn" name="zpusob" value="' . $k . '" data-confirm="Zaevidovat prodej poukazu za ' . kc((int)$p['hodnota']) . '?">' . h($n) . '</button>';
        $o .= '</div></form></details>';
    }
    return $o . '<p class="muted small" style="margin-bottom:0">' . (eet_poukaz_na_sluzbu($p) ? 'Poukaz na konkrétní masáž: eviduje se jen jeho prodej, uplatnění ne.' : 'Poukaz na částku: eviduje se prodej na místě i každé uplatnění v salonu.') . '</p></section>';
}

// ------------------------------------------------------------------ Správa → EET

/** Ověřovací režim Finanční správy: zpráva se zkontroluje, ale tržba se NEZAEVIDUJE. Vrací [v pořádku?, text]. */
function eet_over(string $rezim): array
{
    $pk = eet_pokladna($rezim);
    if (is_string($pk)) return [false, $pk];
    try {
        $uuid = eet_uuid();
        $o = eet_posli(EET_URL[$rezim], eet_zprava($pk + ['porad_cis' => 'OVERENI', 'dat_trzby' => date('c'), 'castka' => 1, 'urceno' => null, 'cerpano' => null], $pk['pem'], $uuid, true, true), $uuid, 10);
    } catch (Throwable $e) { return [false, 'Ověření se nepovedlo: ' . $e->getMessage()]; }
    if ($o['kod'] !== 0) return [false, 'Finanční správa ověření nepotvrdila: ' . ($o['kod'] !== null ? "kód $o[kod] – " : '') . $o['text']];
    if ($o['varovani']) return [false, 'Finanční správa hlásí nesrovnalost: ' . implode('; ', $o['varovani'])];
    return [true, 'Spojení s ' . ($rezim === 'ostry' ? 'ostrým' : 'testovacím') . ' prostředím funguje. Nic se nezaevidovalo.'];
}

/**
 * Zapnutí na jeden krok: soubor z DIS+ + heslo + číslo jednotky → načíst, poznat firmu, ověřit u Finanční správy, zapnout.
 * Bez souboru jen změní číslo jednotky (certifikát už nahraný). Při chybě zůstane všechno, jak bylo.
 */
function eet_spust(array $p, ?array $sb): array
{
    eet_tabulky();
    $j = preg_replace('~\s+~', '', (string)($p['id_jednotky'] ?? ''));
    if (!preg_match('~^[1-9]\d{0,8}$~', $j)) return ['Vyplňte číslo evidenční jednotky – jen číslice, najdete ho v DIS+ u založené provozovny.', 'err'];
    $c = null; $nahran = $sb && ($sb['error'] ?? 4) === UPLOAD_ERR_OK;
    if ($nahran) {
        $c = eet_cert_nacti((string)file_get_contents($sb['tmp_name']), trim((string)($p['heslo'] ?? '')));
        if (is_string($c)) return [$c, 'err'];
        if ($c['test']) return ['Tohle je testovací certifikát, pro ostrý provoz potřebujete certifikát z portálu MOJE daně.', 'err'];
    }
    // komu certifikát patří: u s.r.o. je EIČ = CZ + IČO, u živnostníka podle vyplněného DIČ, jinak podle výběru
    $fid = (int)($p['firma_id'] ?? 0);
    if ($c) {
        $shoda = q1("SELECT id FROM firmy WHERE 'CZ'||ico=? OR REPLACE(UPPER(COALESCE(dic,'')),' ','')=?", [$c['eic'], $c['eic']]);
        if ($shoda) $fid = (int)$shoda['id'];
    } elseif (!$fid) $fid = (int)eet_n('firma');
    if (!$fid || !q1('SELECT 1 FROM firmy WHERE id=?', [$fid])) return [$c ? 'Certifikát je v pořádku, jen z něj nepoznám, které firmě patří. Vyberte firmu a nahrajte ho ještě jednou.' : 'Nahrajte pokladní certifikát (.p12).', 'err'];
    $byl = q1('SELECT * FROM eet_firmy WHERE firma_id=?', [$fid]); $bylaFirma = eet_n('firma');
    if (!$c && (!$byl || $byl['cert_soubor'] === '')) return ['Nahrajte pokladní certifikát (.p12).', 'err'];

    $d = eet_cert_dir(); $soubor = $byl['cert_soubor'] ?? '';
    if ($c) {
        if (!is_dir($d) && !@mkdir($d, 0700, true)) return ['Certifikát se nepodařilo uložit.', 'err'];
        $soubor = 'pokladna-' . $fid . '-' . date('YmdHis') . '.pem';
        $um = umask(0077); $ok = file_put_contents("$d/$soubor", $c['pem']); umask($um);
        if (!$ok) return ['Certifikát se nepodařilo uložit.', 'err'];
    }
    q('INSERT INTO eet_firmy(firma_id,id_jednotky,eic,cert_do,cert_soubor) VALUES(?,?,?,?,?) ON CONFLICT(firma_id) DO UPDATE SET id_jednotky=excluded.id_jednotky, eic=excluded.eic, cert_do=excluded.cert_do, cert_soubor=excluded.cert_soubor',
        [$fid, $j, $c['eic'] ?? $byl['eic'], $c['do'] ?? $byl['cert_do'], $soubor]);
    eet_uloz_n('firma', (string)$fid);
    [$ok, $zprava] = eet_over('ostry');
    if (!$ok) {   // vrátit předchozí nastavení
        if ($byl) q('UPDATE eet_firmy SET id_jednotky=?, eic=?, cert_do=?, cert_soubor=? WHERE firma_id=?', [$byl['id_jednotky'], $byl['eic'], $byl['cert_do'], $byl['cert_soubor'], $fid]);
        else q('DELETE FROM eet_firmy WHERE firma_id=?', [$fid]);
        eet_uloz_n('firma', $bylaFirma);
        if ($c) @unlink("$d/$soubor");
        return [$zprava . ' EET zůstává, jak bylo – opravte údaje a zkuste to znovu.', 'err'];
    }
    if ($c && $byl && $byl['cert_soubor'] !== '' && $byl['cert_soubor'] !== $soubor) @unlink($d . '/' . basename($byl['cert_soubor']));
    eet_uloz_n('rezim', 'ostry'); zapis_log('eet_zapnuto', "firma $fid, jednotka $j");
    return ['Hotovo, Finanční správa certifikát ověřila a EET je zapnuté.' . (date('Y-m-d') < EET_START ? ' Evidovat začne samo 1. 1. 2027.' : ''), 'ok'];
}

function stranka_eet(array $u): void
{
    vyzaduj_tym(); eet_tabulky();
    $zpet = '/?r=nastaveni&sekce=eet';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $akce = (string)($_POST['akce'] ?? '');
        if ($akce === 'eet_storno') { $t = eet_storno((int)$_POST['eet_id']); if (is_string($t)) flash($t, 'err'); else eet_flash($t); }
        elseif ($akce === 'znovu') { $t = eet_odesli((int)($_POST['eet_id'] ?? 0)); if ($t) eet_flash($t); }
        elseif (!je_admin()) vyzaduj_admina();
        elseif ($akce === 'rezim') {
            $r = (string)($_POST['rezim'] ?? 'vypnuto');
            if ($r === 'ostry' && is_string($e = eet_pokladna('ostry'))) flash('Ostrý režim zatím nejde zapnout: ' . $e, 'err');
            else { eet_uloz_n('rezim', isset(EET_URL[$r]) ? $r : 'vypnuto'); zapis_log('eet_rezim', $r); flash('Režim EET uložen.'); }
        } elseif ($akce === 'spustit') { [$zprava, $typ] = eet_spust($_POST, $_FILES['cert'] ?? null); flash($zprava, $typ); }
        elseif ($akce === 'cerpani') { eet_uloz_n('cerpani', empty($_POST['cerpani']) ? '0' : '1'); flash('Uloženo.'); }
        elseif ($akce === 'overit') { [$ok, $zprava] = eet_over(($_POST['kam'] ?? '') === 'ostry' ? 'ostry' : 'test'); flash($zprava, $ok ? 'ok' : 'err'); }
        presmeruj($zpet . (isset($_GET['m']) ? '&m=' . urlencode((string)$_GET['m']) : ''));
    }
    $rezim = eet_rezim(); $m = preg_match('~^\d{4}-\d{2}$~', $_GET['m'] ?? '') ? $_GET['m'] : date('Y-m');
    $pr = $rezim === 'test' ? 'test' : 'ostry';
    $rows = q('SELECT * FROM eet_trzby WHERE prostredi=? AND substr(cas,1,7)=? ORDER BY id DESC', [$pr, $m])->fetchAll();
    if (isset($_GET['csv'])) {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="eet-' . $m . ($pr === 'test' ? '-TEST' : '') . '.csv"');
        echo "\xEF\xBB\xBF"; $f = fopen('php://output', 'w');
        fputcsv($f, ['Datum', 'Pořadové číslo', 'Typ', 'Způsob', 'Částka', 'Z toho určeno k čerpání', 'Z toho čerpání', 'Stav', 'Potvrzovací kód', 'Popis', 'Kdo'], ';', '"', '');
        foreach (array_reverse($rows) as $t) fputcsv($f, [date('j. n. Y H:i', strtotime($t['cas'])), $t['porad_cis'], EET_TYPY[$t['typ']] ?? $t['typ'], EET_ZPUSOBY[$t['zpusob']] ?? $t['zpusob'], $t['castka'], $t['urceno'], $t['cerpano'], $t['stav'], $t['pok'], $t['popis'], $t['kdo']], ';', '"', '');
        exit;
    }
    $f = eet_firma(); $firmy = q('SELECT id, nazev, ico FROM firmy ORDER BY id')->fetchAll();
    $soucty = ['hotove' => 0, 'qr' => 0, 'sek' => 0, 'poukaz' => 0]; $dnes = $soucty; $ceka = 0; $chyb = 0;
    foreach ($rows as $t) { if ($t['stav'] === 'chyba') { $chyb++; continue; } if ($t['stav'] === 'ceka') $ceka++; $soucty[$t['zpusob']] = ($soucty[$t['zpusob']] ?? 0) + $t['castka']; if (substr($t['cas'], 0, 10) === date('Y-m-d')) $dnes[$t['zpusob']] = ($dnes[$t['zpusob']] ?? 0) + $t['castka']; }
    $dni = $f && $f['cert_do'] ? (int)floor((strtotime($f['cert_do']) - time()) / 86400) : null;
    hlavicka('EET', 'eet'); ?>
    <h1>💰 Evidence tržeb (EET)</h1>
    <?php if ($rezim === 'vypnuto'): ?><div class="flash warn">EET je <b>vypnuté</b>. Kartotéka nic neposílá a u rezervací se nic nezobrazuje.</div>
    <?php elseif ($rezim === 'test'): ?><div class="flash warn">EET běží v <b>testu</b>: tlačítka fungují, ale data jdou do zkušebního prostředí Finanční správy. Povinnost evidovat tím <b>neplníte</b>.</div>
    <?php else: ?><div class="flash ok">EET běží <b>naostro</b><?= date('Y-m-d') < EET_START ? ' – evidovat začne 1. 1. 2027' : '' ?>.</div><?php endif ?>
    <?php if ($dni !== null && $dni < 30): ?><div class="flash err">Pokladní certifikát platí už jen do <?= h(date('j. n. Y', strtotime($f['cert_do']))) ?>. Na portálu MOJE daně vygenerujte nový a nahrajte ho níže.</div><?php endif ?>
    <?php if ($ceka || $chyb): ?><div class="flash err"><?= $ceka ? "Čeká na odeslání: <b>$ceka</b> (posílá se samo, zákon dává 48 hodin). " : '' ?><?= $chyb ? "Odmítnuto: <b>$chyb</b> – opravte příčinu a pošlete znovu." : '' ?></div><?php endif ?>

    <section class="card">
      <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center"><h2 style="margin:0">Tržby</h2>
        <form method="get" class="inline"><input type="hidden" name="r" value="nastaveni"><input type="hidden" name="sekce" value="eet"><input type="month" name="m" value="<?= h($m) ?>" onchange="this.form.submit()" aria-label="Měsíc"></form>
        <a class="btn" href="<?= h($zpet) ?>&amp;m=<?= h($m) ?>&amp;csv=1">⬇ CSV pro účetní</a></div>
      <table class="tbl"><tr><th></th><th>Hotově</th><th>QR kódem</th><th>Šekem / poukázkou</th><th>Poukazem</th></tr>
        <tr><td>Dnes</td><?php foreach (['hotove', 'qr', 'sek', 'poukaz'] as $k): ?><td><b><?= eet_kc((int)$dnes[$k]) ?></b></td><?php endforeach ?></tr>
        <tr><td>Měsíc</td><?php foreach (['hotove', 'qr', 'sek', 'poukaz'] as $k): ?><td><?= eet_kc((int)$soucty[$k]) ?></td><?php endforeach ?></tr></table>
      <?php if (!$rows): ?><p class="muted">V tomhle měsíci zatím žádná tržba.</p><?php else: ?>
      <div style="overflow-x:auto"><table class="tbl"><tr><th>Kdy</th><th>Č.</th><th>Co</th><th>Částka</th><th>Stav</th><th></th></tr>
        <?php foreach ($rows as $t): $odk = $t['rezervace_id'] ? '/?r=rezervace&id=' . $t['rezervace_id'] : '/?r=poukaz&id=' . $t['poukaz_id']; ?>
        <tr><td><?= h(date('j. n. H:i', strtotime($t['cas']))) ?></td><td><?= h($t['porad_cis']) ?></td>
          <td><a href="<?= h($odk) ?>"><?= h(EET_TYPY[$t['typ']] ?? $t['typ']) ?></a> <span class="muted small"><?= h((EET_ZPUSOBY[$t['zpusob']] ?? '') . ' ' . $t['popis'] . ' · ' . $t['kdo']) ?></span></td>
          <td><b><?= eet_kc((int)$t['castka']) ?></b></td><td><?= EET_STAVY[$t['stav']] ?><?php if ($t['chyba'] !== '' && $t['stav'] !== 'odeslano'): ?><br><span class="warn small"><?= h($t['chyba']) ?></span><?php endif ?><?php if ($t['varovani'] !== ''): ?><br><span class="muted small"><?= h($t['varovani']) ?></span><?php endif ?></td>
          <td><?php if ($t['stav'] !== 'odeslano'): ?><form method="post" class="inline"><?= csrf_pole() ?><input type="hidden" name="akce" value="znovu"><input type="hidden" name="eet_id" value="<?= (int)$t['id'] ?>"><button class="btn small">Poslat znovu</button></form><?php endif ?></td></tr>
        <?php endforeach ?></table></div><?php endif ?>
    </section>

    <?php if (je_admin()): ?>
    <?php $bezi = $rezim === 'ostry'; ?>
    <section class="card" id="zapnout"><h2><?= $bezi ? '🔑 Klíč z DIS+' : '🔑 Zapnout EET' ?></h2>
      <?php if ($f && $f['cert_do']): ?><p>✅ <?= h($f['nazev']) ?> · jednotka <?= h($f['id_jednotky']) ?> · certifikát platí do <b><?= h(date('j. n. Y', strtotime($f['cert_do']))) ?></b></p><?php endif ?>
      <?php if ($bezi): ?><details><summary>Nahrát nový certifikát</summary><?php else: ?>
      <p>V <a href="https://mojedane.gov.cz" target="_blank" rel="noopener">DIS+ (MOJE daně)</a> založte provozovnu a stáhněte pokladní certifikát. Pak už jen vyplňte tohle – zbytek proběhne samo.</p><?php endif ?>
      <form method="post" enctype="multipart/form-data" autocomplete="off"><?= csrf_pole() ?><input type="hidden" name="akce" value="spustit">
        <div class="grid3"><label>1. Soubor s certifikátem (.p12)<input type="file" name="cert"<?= $f && $f['cert_do'] ? '' : ' required' ?>></label>
        <label>2. Heslo k souboru <span class="muted small">(8 znaků z DIS+, neukládá se)</span><input type="password" name="heslo" autocomplete="new-password"></label>
        <label>3. Číslo evidenční jednotky<input name="id_jednotky" inputmode="numeric" required value="<?= h((string)($f['id_jednotky'] ?? '')) ?>" placeholder="z DIS+"></label></div>
        <label>Firma<select name="firma_id"><option value="">pozná se z certifikátu</option><?php foreach ($firmy as $x): ?><option value="<?= (int)$x['id'] ?>"><?= h($x['nazev'] . ' (IČO ' . $x['ico'] . ')') ?></option><?php endforeach ?></select></label>
        <button class="btn primary" style="min-height:52px;font-size:1.05rem">Ověřit a zapnout EET</button>
        <p class="muted small" style="margin-bottom:0">Po ověření se od 1. 1. 2027 tržby posílají Finanční správě. Když ověření neprojde, nic se nezmění.</p></form>
      <?= $bezi ? '</details>' : '' ?></section>
    <details class="card"><summary>Test, vypnutí a další nastavení</summary>
      <form method="post" style="margin-top:10px"><?= csrf_pole() ?><input type="hidden" name="akce" value="rezim">
        <?php foreach (['vypnuto' => 'Vypnuto', 'test' => 'Test – recepce si to může nanečisto vyzkoušet', 'ostry' => 'Naostro'] as $k => $n): ?><label class="check"><input type="radio" name="rezim" value="<?= $k ?>"<?= $rezim === $k ? ' checked' : '' ?>> <?= h($n) ?></label><?php endforeach ?>
        <button class="btn">Uložit režim</button></form>
      <form method="post" style="margin-top:12px"><?= csrf_pole() ?><input type="hidden" name="akce" value="cerpani">
        <label class="check"><input type="checkbox" name="cerpani" value="1"<?= eet_n('cerpani', '1') === '1' ? ' checked' : '' ?>> Evidovat i uplatnění poukazu na částku <span class="muted small">(podle metodiky Finanční správy ano; vypněte jen na radu účetní)</span></label>
        <button class="btn">Uložit</button></form>
      <form method="post" style="margin-top:12px"><?= csrf_pole() ?><input type="hidden" name="akce" value="overit"><button class="btn" name="kam" value="test">Vyzkoušet spojení s testem</button> <button class="btn" name="kam" value="ostry">Ověřit ostrý certifikát (nic nezaeviduje)</button></form>
    </details>
    <?php endif;
    paticka();
}
