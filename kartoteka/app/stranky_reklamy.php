<?php
// Správa → Reklamní materiály: hotové reklamy (obrázky, videa, texty) na jednom místě, ke stažení a zkopírování.
// Soubory leží v repu webu (assets/reklamy/, assets/video/) a načítají se z GitHub Pages, takže se nemusí nahrávat na NAS.

const REKLAMY_WEB = 'https://www.thaimost.cz/'; // přímo, ne přes github.io (ten přesměrovává na http:// a prohlížeč by to mohl blokovat)

function reklamy_seznam(): array
{
    $w = REKLAMY_WEB;
    $p = $w . 'assets/reklamy/vanocni-prani-2026/';
    return [
        // ——— Štědrý den 2026: přání a poděkování zákazníkům (AI Magnific + hudba Chrám) ———
        [
            'nazev' => 'Reel – Vánoční přání a poděkování', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 17 s',
            'kde' => 'Facebook Reels a Stories, WhatsApp stav i zpráva', 'pridano' => '24. 12. 2026',
            'soubor' => $p . 'vanocni-prani-reel-9x16.mp4?v=2', 'nahled' => $p . 'vanocni-prani-reel-9x16.jpg',
            'pozn' => 'Krásné Vánoce, Děkujeme, Přejeme vám klid a zdraví + kontakt na konci, naše hudba Chrám. Má pod 16 MB, takže projde i WhatsAppem.',
            'texty' => reklamy_texty_prani(),
        ],
        [
            'nazev' => 'Vánoční přání – Krásné Vánoce', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'Facebook příspěvek', 'pridano' => '24. 12. 2026',
            'soubor' => $p . 'prani-feed-4x5.jpg',
            'odkaz' => $p . 'prani-story-9x16.jpg', 'odkaz_text' => 'Verze na výšku 9:16',
            'pozn' => 'Druhé tlačítko je verze na výšku pro Stories a WhatsApp stav.',
            'texty' => reklamy_texty_prani('Facebook – přání', 'WhatsApp – stav'),
        ],
        [
            'nazev' => 'Vánoční poděkování – Děkujeme', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'Facebook příspěvek', 'pridano' => '24. 12. 2026',
            'soubor' => $p . 'podekovani-feed-4x5.jpg',
            'odkaz' => $p . 'podekovani-story-9x16.jpg', 'odkaz_text' => 'Verze na výšku 9:16',
            'pozn' => 'Druhé tlačítko je verze na výšku pro Stories a WhatsApp stav.',
            'texty' => reklamy_texty_prani('Facebook – poděkování', 'WhatsApp – stav'),
        ],
        [
            'nazev' => 'Vánoční přání do WhatsApp zprávy', 'typ' => 'obrazek', 'format' => '1:1 · 1080×1080',
            'kde' => 'WhatsApp zpráva, Facebook', 'pridano' => '24. 12. 2026',
            'soubor' => $p . 'whatsapp-1x1.jpg',
            'odkaz' => $p . 'texty-vanocni-prani.txt', 'odkaz_text' => 'Všechny texty (.txt)',
            'pozn' => 'Čtverec, ve WhatsApp konverzaci je vidět celý.',
            'texty' => reklamy_texty_prani('WhatsApp – zpráva zákazníkům', 'WhatsApp – stav'),
        ],
        // ——— Prosinec 2026: reel pro zákazníky (nabídka + co chystáme) ———
        [
            'nazev' => 'Reel – Kdy jste naposledy opravdu vypnuli?', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 35 s',
            'kde' => 'Facebook a Instagram Reels a Stories', 'pridano' => '22. 12. 2026',
            'soubor' => $w . 'assets/reklamy/chystame-2026/thaimost-reel-chystame.mp4', 'nahled' => $w . 'assets/reklamy/chystame-2026/thaimost-reel-chystame.jpg',
            'pozn' => 'Představení salonu pro zákazníky + naše hudba Chrám. Tematická masérna a online rezervace jsou v něm jako „Chystáme“ – až se spustí, reel vyměnit. Po Vánocích z textu vynechat řádek s dárkem.',
            'texty' => ['Hlavní text' => reklamy_text_chystame(), 'Nadpis' => 'Kdy jste naposledy opravdu vypnuli?',
                        'Popis' => 'Thajské masáže Most · od roku 2004', 'Tlačítko' => 'Zobrazit web'],
        ],
        [
            'nazev' => 'Reel – Kolik práce dá nový Thai Most (170 hodin)', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 40 s',
            'kde' => 'Facebook a Instagram Reels a Stories', 'pridano' => '22. 12. 2026',
            'soubor' => $w . 'assets/reklamy/chystame-2026/thaimost-reel-170-hodin.mp4', 'nahled' => $w . 'assets/reklamy/chystame-2026/thaimost-reel-170-hodin.jpg',
            'pozn' => 'Pohled do zákulisí pro zákazníky + naše hudba Chrám. 170 hodin je horní odhad, proto je v reelu i textu „odhadem až“. Tematická masérna a online rezervace jsou jako „Chystáme“.',
            'texty' => ['Hlavní text' => reklamy_text_170(), 'Nadpis' => 'Víte, kolik práce dá nový Thai Most?',
                        'Popis' => 'Thajské masáže Most · od roku 2004', 'Tlačítko' => 'Zobrazit web'],
        ],
        // ——— Mikuláš 2026: čert jako masér (AI Magnific + český dabing + lip-sync) ———
        [
            'nazev' => 'Reel – Mikuláš (čert masíruje)', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 8 s',
            'kde' => 'Facebook a Instagram Reels a Stories', 'pridano' => '30. 11. 2026',
            'soubor' => $w . 'assets/reklamy/mikulas-2026/mikulas-reel-9x16.mp4', 'nahled' => $w . 'assets/reklamy/mikulas-2026/mikulas-reel-9x16.jpg',
            'pozn' => 'Mikuláš 2026. Humorné AI video (Magnific) – čert jako masér v thajském salonu, český dabing + lip-sync (ElevenLabs). Hláška „Nejlepší masáže v Mostě? Jenom u nás – Thajské masáže, třída SNP!“ Značkový end card: logo, tř. SNP 2654/26, 778 429 329, thaimost.cz.',
            'texty' => ['Hlavní text' => reklamy_text_mikulas(), 'Nadpis' => 'Nejlepší masáže v Mostě – Thai Most',
                        'Popis' => 'Mikulášská nadílka pro vaše tělo', 'Tlačítko' => 'Zobrazit web'],
        ],
        // ——— Vánoce 2026: dárkové poukazy (foto + reel, AI Magnific + hudba Chrám) ———
        [
            'nazev' => 'Reel – Vánoční dárkový poukaz', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 8 s',
            'kde' => 'Facebook a Instagram Reels a Stories', 'pridano' => '29. 11. 2026',
            'soubor' => $w . 'assets/reklamy/vanoce-2026/vanoce-reel-9x16.mp4', 'nahled' => $w . 'assets/reklamy/vanoce-2026/vanoce-reel-9x16.jpg',
            'pozn' => 'Vánoce 2026. AI video (Magnific) – festivní scéna se svíčkami, lotosem a baňkami + naše hudba Chrám. Dárkový poukaz na masáž jako vánoční dárek.',
            'texty' => ['Hlavní text' => reklamy_text_vanoce(), 'Nadpis' => 'Vánoční dárkový poukaz na masáž',
                        'Popis' => 'Dárek k Vánocům · online, e-mailem i na prodejně', 'Tlačítko' => 'Koupit poukaz'],
        ],
        [
            'nazev' => 'Příspěvek – Vánoční dárkový poukaz', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'Facebook a Instagram feed', 'pridano' => '29. 11. 2026',
            'soubor' => $w . 'assets/reklamy/vanoce-2026/vanoce-feed-4x5.jpg',
            'odkaz' => $w . 'assets/reklamy/vanoce-2026/vanoce-story-9x16.jpg', 'odkaz_text' => 'Verze Stories 9:16',
            'pozn' => 'Vánoce 2026. Festivní foto (AI Magnific) se značkovým textem. Dárkový poukaz na thajskou masáž, rituál či wellness.',
            'texty' => ['Hlavní text' => reklamy_text_vanoce(), 'Nadpis' => 'Vánoční dárkový poukaz na masáž',
                        'Popis' => 'Dárek k Vánocům · online, e-mailem i na prodejně', 'Tlačítko' => 'Koupit poukaz'],
        ],
        [
            'nazev' => 'Stories – Vánoční dárkový poukaz', 'typ' => 'obrazek', 'format' => '9:16 · 1080×1920',
            'kde' => 'Facebook a Instagram Stories', 'pridano' => '29. 11. 2026',
            'soubor' => $w . 'assets/reklamy/vanoce-2026/vanoce-story-9x16.jpg',
            'pozn' => 'Vánoce 2026. Stories verze festivního foto se značkovým textem.',
            'texty' => ['Hlavní text' => reklamy_text_vanoce(), 'Nadpis' => 'Vánoční dárkový poukaz na masáž',
                        'Popis' => 'Dárek k Vánocům', 'Tlačítko' => 'Koupit poukaz'],
        ],
        [
            'nazev' => 'Reel – Nová éra (spuštění online objednávek)', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 35 s',
            'kde' => 'Facebook a Instagram Reels a Stories', 'pridano' => '16. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nova-era/thaimost-reel-nova-era.mp4', 'nahled' => $w . 'assets/reklamy/nova-era/thaimost-reel-nova-era-poster.jpg',
            'pozn' => 'AI video (Magnific Kling) + naše hudba Chrám. Oznamuje spuštění online objednávek masáží i poukazů, nový e-book, web v AJ/NJ, největší salon a chystané novinky.',
            'texty' => ['Hlavní text' => reklamy_text_novaera(), 'Nadpis' => 'Thai Most spouští novou éru',
                        'Popis' => 'Online objednávky · dárkové poukazy · novinky', 'Tlačítko' => 'Zobrazit web'],
        ],
        [
            'nazev' => 'Příspěvek – Spouštíme online objednávky', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'FB/IG feed, Meta reklama', 'pridano' => '16. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nova-era/start-4x5.png',
            'odkaz' => $w . 'assets/reklamy/nova-era/start-9x16.png', 'odkaz_text' => 'Verze Story 9:16',
            'texty' => ['Hlavní text' => reklamy_text_novaera(), 'Nadpis' => 'Objednejte masáž online', 'Tlačítko' => 'Zobrazit web'],
        ],
        [
            'nazev' => 'Příspěvek – Dárkové poukazy online', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'FB/IG feed, Meta reklama', 'pridano' => '16. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nova-era/poukazy-4x5.png',
            'odkaz' => $w . 'assets/reklamy/nova-era/poukazy-9x16.png', 'odkaz_text' => 'Verze Story 9:16',
            'texty' => ['Hlavní text' => reklamy_text_novaera(), 'Nadpis' => 'Dárkové a vánoční poukazy online', 'Tlačítko' => 'Zobrazit web'],
        ],
        [
            'nazev' => 'Příspěvek – Největší salon + nový e-book', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'FB/IG feed', 'pridano' => '16. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nova-era/salon-4x5.png',
            'odkaz' => $w . 'assets/reklamy/nova-era/salon-9x16.png', 'odkaz_text' => 'Verze Story 9:16',
            'texty' => ['Hlavní text' => reklamy_text_novaera()],
        ],
        [
            'nazev' => 'Příspěvek – Chystáme novinky (teaser)', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'FB/IG feed a Stories', 'pridano' => '16. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nova-era/novinky-4x5.png',
            'odkaz' => $w . 'assets/reklamy/nova-era/novinky-9x16.png', 'odkaz_text' => 'Verze Story 9:16',
            'texty' => ['Hlavní text' => reklamy_text_novaera()],
        ],
        [
            'nazev' => 'Nabídka masáží – příspěvek 4:5', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'Facebook a Instagram feed, Meta reklama', 'pridano' => '15. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nabidka/nabidka-feed-4x5.png',
            'pozn' => 'Propaguje e-book s celou nabídkou masáží ke stažení na webu (nabidka-masazi.pdf, CZ/EN/DE). E-book je teď „živý“: online verze má u každé masáže rozpohybované video, tištěná/PDF verze má u každé masáže QR kód, který vede na stránku masáže s ukázkovým videem a online objednáním. Grafika nemá ceny, při změně ceníku se nemusí upravovat.',
            'texty' => ['Hlavní text' => reklamy_text_nabidka(), 'Nadpis' => 'Celá nabídka masáží ke stažení',
                        'Popis' => 'Thajské masáže Most · od roku 2004', 'Tlačítko' => 'Zobrazit web'],
        ],
        [
            'nazev' => 'Nabídka masáží – story / reel 9:16', 'typ' => 'obrazek', 'format' => '9:16 · 1080×1920',
            'kde' => 'Facebook a Instagram Stories a Reels', 'pridano' => '15. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nabidka/nabidka-story-9x16.png',
            'texty' => ['Hlavní text' => reklamy_text_nabidka(), 'Nadpis' => 'Celá nabídka masáží ke stažení',
                        'Popis' => 'Thajské masáže Most · od roku 2004', 'Tlačítko' => 'Zobrazit web'],
        ],
        [
            'nazev' => 'Nabídka masáží – čtverec 1:1', 'typ' => 'obrazek', 'format' => '1:1 · 1080×1080',
            'kde' => 'Facebook a Instagram feed', 'pridano' => '15. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nabidka/nabidka-ctverec-1x1.png',
        ],
        [
            'nazev' => 'Nabídka masáží – banner 16:9', 'typ' => 'obrazek', 'format' => '16:9 · 1920×1080',
            'kde' => 'Web, Facebook banner, širší plochy', 'pridano' => '15. 11. 2026',
            'soubor' => $w . 'assets/reklamy/nabidka/nabidka-banner-16x9.png',
        ],
        [
            'nazev' => 'Reel – Dárkové poukazy (svíčky, ručníky, hudba Chrám)', 'typ' => 'video', 'format' => '9:16 · 1080×1920 · 26 s',
            'kde' => 'Facebook a Instagram Reels, Stories', 'pridano' => '5. 11. 2026',
            'soubor' => $w . 'assets/reklamy/poukaz-reel-9x16.mp4', 'nahled' => $w . 'assets/reklamy/poukaz-reel-9x16.jpg',
            'pozn' => 'Hudba je naše vlastní z Magnificu (téma Chrám), stejná jako na webu.',
            'texty' => ['Hlavní text' => reklamy_text_poukaz(), 'Nadpis' => 'Dárkový poukaz na libovolnou částku',
                        'Popis' => 'Thajské masáže Most · od roku 2004', 'Tlačítko' => 'Zavolat (778 429 329)'],
        ],
        [
            'nazev' => 'Příspěvek – Dárkové poukazy', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'Facebook a Instagram feed, Meta reklama', 'pridano' => '7. 10. 2026',
            'soubor' => $w . 'assets/reklamy/darkove-poukazy-1080x1350.jpg',
            'texty' => ['Hlavní text' => reklamy_text_poukaz(), 'Nadpis' => 'Dárkový poukaz na libovolnou částku',
                        'Popis' => 'Thajské masáže Most · od roku 2004', 'Tlačítko' => 'Zavolat (778 429 329)'],
        ],
        [
            'nazev' => 'Příspěvek – Bonus program', 'typ' => 'obrazek', 'format' => '4:5 · 1080×1350',
            'kde' => 'Facebook a Instagram feed, Meta reklama', 'pridano' => '7. 10. 2026',
            'soubor' => $w . 'assets/reklamy/bonus-program-1080x1350.jpg',
            'pozn' => 'Cena „od 790 Kč“ odpovídá ceníku na webu k 5. 11. 2026. Při změně ceníku obrázek upravit.',
        ],
        [
            'nazev' => 'Stories – Dárkový poukaz (foto se svíčkami)', 'typ' => 'obrazek', 'format' => '9:16 · 1080×1920',
            'kde' => 'Facebook a Instagram Stories', 'pridano' => '7. 10. 2026',
            'odkaz' => 'https://canva.link/6p3xdez40g7ow5k', 'odkaz_text' => 'Upravit v Canvě',
            'soubor' => $w . 'assets/reklamy/poukaz-stories-1080x1920.jpg',
            'pozn' => 'Statická verze s veškerým textem (na stories, kde se dá zastavit). Na reel je lepší video výše – má velké písmo. Úpravy v Canvě (účet Zdeněk).',
        ],
        [
            'nazev' => 'Úvodní video webu', 'typ' => 'video', 'format' => '16:9 · 15 s · bez zvuku',
            'kde' => 'Web (úvod), Facebook příspěvek', 'pridano' => '3. 11. 2026',
            'soubor' => $w . 'assets/video/thaimost-uvod.mp4', 'nahled' => $w . 'assets/video/thaimost-uvod-poster.jpg',
        ],
        [
            'nazev' => 'Reel – Tematická masérna (4 atmosféry)', 'typ' => 'video', 'format' => '720p · s titulky',
            'kde' => 'Web (sekce Atmosféry), Facebook, Instagram', 'pridano' => '4. 11. 2026',
            'soubor' => $w . 'assets/video/tematicka-maserna.mp4', 'nahled' => $w . 'assets/video/tematicka-maserna-poster.jpg',
            'pozn' => 'Delší reel pro recepci (84 s) a verze 9:16 jsou zatím jen na notebooku ve složce Videos\\ThaiMost-maserny.',
        ],
    ];
}

/** Vánoční přání a poděkování 24. 12. 2026: texty pro Facebook a WhatsApp (stejné jsou v assets/reklamy/vanocni-prani-2026/texty-vanocni-prani.txt). */
function reklamy_texty_prani(string ...$klice): array
{
    $t = [
        'Facebook – přání' => "Krásné Vánoce z Thai Most 🪷✨\n\nPřejeme vám klid, teplo domova a chvíle jen pro sebe. A děkujeme, že k nám chodíte. Bez vás by to nebylo ono.\n\nTým Thai Most\n📍 tř. SNP 2654/26, Most\n🌐 www.thaimost.cz\n\n#thaimost #thajskemasaze #most #vanoce",
        'Facebook – poděkování' => "Děkujeme 🙏🪷\n\nZa vaši důvěru, za každou návštěvu i za milá slova, která u nás necháváte. Moc si toho vážíme.\n\nKrásné a klidné Vánoce vám přeje tým Thai Most ✨\n\n📍 tř. SNP 2654/26, Most\n🌐 www.thaimost.cz",
        'WhatsApp – zpráva zákazníkům' => "Dobrý den,\nkrásné Vánoce, klid a pohodu vám přeje tým Thai Most 🪷✨\nDěkujeme za vaši důvěru a za každou návštěvu.\n\nThajské masáže Most\nwww.thaimost.cz",
        'WhatsApp – stav' => "Krásné Vánoce a děkujeme, že jste s námi 🪷✨ Tým Thai Most",
    ];
    return $klice ? array_intersect_key($t, array_flip($klice)) : $t;
}

function reklamy_text_chystame(): string
{
    return "Kdy jste naposledy opravdu vypnuli? \u{1FAB7}\n\n"
         . "Thajské masáže Most: rodilé Thajky a Filipínky, privátní vířivka a sauna a každá šestá masáž od nás.\n\n"
         . "\u{2728} A co pro vás chystáme? Tematickou masérnu, kde si vyberete prales, pláž, vodopád nebo thajský chrám, a online rezervaci termínu přímo na webu.\n\n"
         . "\u{1F381} Sháníte ještě dárek? Poukaz objednáte na webu a pošleme ho e-mailem.\n\n"
         . "\u{1F4DE} 778 429 329\n\u{1F310} www.thaimost.cz\n\u{1F4CD} SNP 2654/26, Most";
}

/** Interní videa (jen po přihlášení): v repu leží zašifrovaná (assets/reklamy/interni/<id>.bin = IV 12 B + značka 16 B + AES-256-GCM),
 *  klíč a název jsou jen na NASu v data/interni-videa.json. Rozšifrované video se uloží do data/interni/ a posílá se jen přihlášeným. */
function interni_videa(): array
{
    $j = json_decode((string)@file_get_contents(dirname(cfg()['db_path']) . '/interni-videa.json'), true);
    return is_array($j) ? array_filter($j, fn($v, $id) => preg_match('~^[a-f0-9]{12}$~', (string)$id) && is_array($v), ARRAY_FILTER_USE_BOTH) : [];
}

function interni_video_soubor(string $id, array $v): ?string
{
    $dir = dirname(cfg()['db_path']) . '/interni';
    $f = "$dir/$id.mp4";
    if (is_file($f) && filesize($f) > 0) return $f;
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    $c = curl_init(REKLAMY_WEB . "assets/reklamy/interni/$id.bin");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 90]);
    $b = curl_exec($c); curl_close($c);
    if (!is_string($b) || strlen($b) < 29) return null;
    $d = openssl_decrypt(substr($b, 28), 'aes-256-gcm', (string)@hex2bin((string)($v['klic'] ?? '')), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
    unset($b);
    if ($d === false || !hash_equals((string)($v['sha256'] ?? ''), hash('sha256', $d))) return null;
    $t = "$f." . bin2hex(random_bytes(4));
    if (@file_put_contents($t, $d) !== strlen($d) || !@rename($t, $f)) { @unlink($t); return null; }
    return $f;
}

function posli_interni_video(string $id): never
{
    $v = interni_videa()[$id] ?? null;
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $f = $v ? interni_video_soubor($id, $v) : null;
    if (!$f) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Video se nepodařilo načíst, zkuste to prosím za chvíli.'); }
    while (ob_get_level()) ob_end_clean();
    $n = filesize($f); $od = 0; $do = $n - 1;
    if (preg_match('~^bytes=(\d*)-(\d*)$~', $_SERVER['HTTP_RANGE'] ?? '', $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $od = max(0, $n - (int)$m[2]);
        else { $od = (int)$m[1]; if ($m[2] !== '') $do = min($do, (int)$m[2]); }
        if ($od > $do) { http_response_code(416); header("Content-Range: bytes */$n"); exit; }
        http_response_code(206); header("Content-Range: bytes $od-$do/$n");
    }
    header('Content-Type: video/mp4'); header('Accept-Ranges: bytes'); header('Cache-Control: private, no-store');
    header('Content-Length: ' . ($do - $od + 1));
    header('Content-Disposition: inline; filename="' . preg_replace('~[^A-Za-z0-9._-]~', '_', (string)($v['soubor'] ?? 'video.mp4')) . '"');
    $h = fopen($f, 'rb'); fseek($h, $od);
    for ($z = $do - $od + 1; $z > 0 && !connection_aborted(); $z -= strlen($x)) { $x = fread($h, min(262144, $z)); if ($x === false || $x === '') break; echo $x; flush(); }
    exit;
}

function reklamy_text_170(): string
{
    return "Víte, kolik práce dá nový Thai Most? \u{1FAB7}\n\n"
         . "Odhadem až 170 hodin. To je 7 dní a nocí u počítače nonstop, nebo 21 běžných pracovních dní.\n\n"
         . "Proč to děláme? Aby to pro vás bylo jednodušší. Máme nový web česky, anglicky a německy a dárkové poukazy, které vám pošleme e-mailem.\n\n"
         . "\u{2728} A ještě nekončíme. Chystáme tematickou masérnu a online rezervaci termínu přímo na webu.\n\n"
         . "\u{1F4DE} 778 429 329\n\u{1F310} www.thaimost.cz\n\u{1F4CD} SNP 2654/26, Most";
}

function reklamy_text_novaera(): string
{
    return "Jistě jste postřehli, že náš web teď prochází rozsáhlou rekonstrukcí a momentálně není dostupný. "
         . "Vydržte – do 24 hodin bude všechno jinak. Lepší, a ještě lepší.\n\n"
         . "Thai Most prochází největší změnou ve své historii. Spouštíme úplně nový web, kde si nově objednáte "
         . "masáže i dárkové a vánoční poukazy online, najdete e-book s celou nabídkou a web je teď i v angličtině "
         . "a němčině. Jsme největší thajský salon široko daleko – 5 zkušených masérek.\n\n"
         . "A změnou webu to teprve začíná. Chystáme novinky, jaké v ČR zatím nikdo nenabízí.\n\n"
         . "Sledujte nás – už za 24 hodin. thaimost.cz · Facebook Thai Most · 778 429 329";
}

function reklamy_text_nabidka(): string
{
    return 'Objevte celou naši nabídku thajských masáží na jednom místě. 19 masáží a rituálů – tradiční thajská, '
         . 'olejová, aroma i bylinná masáž, rituály nebo privátní wellness s vířivkou a saunou. '
         . 'Masírují rodilé Thajky a Filipínky s certifikací chrámové školy Wat Pho. '
         . 'Přehlednou nabídku si stáhnete na thaimost.cz nebo zavolejte na 778 429 329.';
}

function reklamy_text_poukaz(): string
{
    return 'Hledáte dárek, který opravdu potěší? Darujte dárkový poukaz do Thai Most, a to na libovolnou částku. '
         . 'Tradiční thajská masáž, aroma masáž, rituály nebo vířivka se saunou. '
         . 'Masírují rodilé Thajky a Filipínky s certifikací chrámové školy Wat Pho. '
         . 'Poukaz objednáte osobně v salonu, poštou i e-mailem. Informace na tel. 778 429 329.';
}

function reklamy_text_vanoce(): string
{
    return "\u{1F381} Vánoční dárek, který opravdu potěší – dárkový poukaz do Thai Most. "
         . 'Darujte svým blízkým chvíle klidu: tradiční thajskou masáž, aroma masáž, rituály nebo privátní wellness s vířivkou a saunou. '
         . 'Masírují rodilé Thajky a Filipínky s certifikací chrámové školy Wat Pho. '
         . 'Poukaz na libovolnou částku i na konkrétní masáž. Objednáte online, e-mailem i osobně na prodejně. '
         . 'Stihněte vánoční dárek včas – tel. 778 429 329 · thaimost.cz';
}

function reklamy_text_mikulas(): string
{
    return "\u{1F608}\u{1F385} Nejlepší masáže v Mostě? Jenom u nás! "
         . 'Mikulášská nadílka pro vaše tělo – dopřejte si nebo darujte tradiční thajskou masáž, aroma masáž, rituály nebo privátní wellness s vířivkou a saunou v Thai Most. '
         . 'Masírují rodilé Thajky a Filipínky s certifikací chrámové školy Wat Pho. '
         . 'tř. SNP 2654/26, Most · objednávky na thaimost.cz · 778 429 329';
}

function stranka_reklamy(array $u): void
{
    if (!smi_upravit_tym($u)) { http_response_code(403); exit('Reklamní materiály vidí jen admin nebo hlavní pracovník.'); }
    if (isset($_GET['video'])) posli_interni_video((string)$_GET['video']);
    $interni = [];
    foreach (interni_videa() as $id => $v) $interni[] = ['nazev' => (string)($v['nazev'] ?? 'Interní video'), 'typ' => 'video', 'format' => '9:16', 'kde' => 'jen v kartotéce, nedávat na Facebook',
        'pridano' => '22. 12. 2026', 'soubor' => '/?r=nastaveni&sekce=reklamy&video=' . $id, 'nahled' => REKLAMY_WEB . 'assets/video/sluzby/whirlpool.jpg'];
    hlavicka('Reklamní materiály', 'nastaveni'); ?>
    <p><a href="/?r=nastaveni">← Správa</a></p>
    <h1>📣 Reklamní materiály</h1>
    <p class="muted" style="max-width:760px">Hotové reklamy na jednom místě. Obrázek nebo video stáhnete tlačítkem <b>Stáhnout</b>,
      texty zkopírujete tlačítkem <b>Kopírovat</b> a vložíte do reklamy na Facebooku, Instagramu nebo do příspěvku.</p>
    <div class="rk-grid">
    <?php foreach (array_merge($interni, reklamy_seznam()) as $i => $r): ?>
      <section class="card rk">
        <div class="rk-media">
          <?php if ($r['typ'] === 'video'): ?>
            <video src="<?= h($r['soubor']) ?>" poster="<?= h($r['nahled'] ?? '') ?>" controls muted playsinline preload="none"></video>
          <?php elseif ($r['typ'] === 'obrazek'): ?>
            <a href="<?= h($r['soubor']) ?>" target="_blank" rel="noopener"><img src="<?= h($r['soubor']) ?>" alt="<?= h($r['nazev']) ?>" loading="lazy"></a>
          <?php else: ?>
            <a class="rk-odkaz" href="<?= h($r['odkaz']) ?>" target="_blank" rel="noopener">🎨<span><?= h($r['odkaz_text']) ?></span></a>
          <?php endif ?>
        </div>
        <h2><?= h($r['nazev']) ?></h2>
        <p class="small muted" style="margin:.2rem 0 .6rem"><?= h($r['format']) ?> · <?= h($r['kde']) ?> · přidáno <?= h($r['pridano']) ?></p>
        <?php if (!empty($r['pozn'])): ?><p class="small" style="margin:.2rem 0 .6rem"><?= h($r['pozn']) ?></p><?php endif ?>
        <p>
          <?php if (!empty($r['soubor'])): ?><a class="btn primary" href="<?= h($r['soubor']) ?>" download target="_blank" rel="noopener">⬇ Stáhnout</a><?php endif ?>
          <?php if (!empty($r['odkaz'])): ?><a class="btn primary" href="<?= h($r['odkaz']) ?>" target="_blank" rel="noopener"><?= h($r['odkaz_text']) ?></a><?php endif ?>
        </p>
        <?php if (!empty($r['texty'])): ?>
          <details class="rozbal"><summary><b>Texty do reklamy</b></summary>
            <?php foreach ($r['texty'] as $k => $t): ?>
              <div class="rk-text"><div class="small muted"><?= h($k) ?></div><div class="rk-t"><?= h($t) ?></div>
                <button type="button" class="btn rk-kop" data-t="<?= h($t) ?>">Kopírovat</button>
                <button type="button" class="btn rk-txt" data-n="<?= h($r['nazev'] . ' - ' . $k) ?>" data-t="<?= h($t) ?>">⬇ Text (.txt)</button></div>
            <?php endforeach ?>
          </details>
        <?php endif ?>
      </section>
    <?php endforeach ?>
    </div>
    <style>
      .rk-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:18px}
      .rk h2{margin:.7rem 0 0;font-size:1.1rem}
      .rk-media{background:#1c130d;border-radius:10px;overflow:hidden;display:flex;justify-content:center;align-items:center;height:340px}
      .rk-media video,.rk-media img{max-width:100%;max-height:340px;display:block}
      .rk-odkaz{display:flex;flex-direction:column;align-items:center;gap:10px;color:#e8dccb;font-size:3rem;text-decoration:none}
      .rk-odkaz span{font-size:1rem}
      .rk-text{border-top:1px solid rgba(0,0,0,.08);padding:.6rem 0}
      .rk-t{margin:.2rem 0 .4rem;white-space:pre-line}
    </style>
    <script>
    document.querySelectorAll('.rk-kop').forEach(function(b){b.addEventListener('click',function(){
      var t=b.getAttribute('data-t');
      (navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent='Zkopírováno ✓';setTimeout(function(){b.textContent='Kopírovat'},1800)},
        function(){var a=document.createElement('textarea');a.value=t;document.body.appendChild(a);a.select();document.execCommand('copy');a.remove();b.textContent='Zkopírováno ✓';});
    });});
    document.querySelectorAll('.rk-txt').forEach(function(b){b.addEventListener('click',function(){
      var a=document.createElement('a');a.href=URL.createObjectURL(new Blob(['\ufeff'+b.getAttribute('data-t').replace(/\n/g,'\r\n')],{type:'text/plain;charset=utf-8'}));
      a.download=b.getAttribute('data-n').replace(/[^\p{L}\p{N} ()-]+/gu,'').replace(/ +/g,' ').trim()+'.txt';
      document.body.appendChild(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(a.href)},4000);
    });});
    </script>
    <?php paticka();
}
