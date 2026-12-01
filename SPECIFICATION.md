# Lighter Images – zadání pluginu

Plugin zdarma pro WordPress, který převádí obrázky (JPG, JPEG, PNG, GIF) do moderních formátů **WebP** a **AVIF**. Cíl: jeden kvalitní, stabilní plugin – **bez placených funkcí, bez cloudu, bez API klíčů**.

Autor: Jakub Šarm, https://jakubsarm.eu/. Inspirací byly čtyři pluginy: *Images to WebP* a *Images to AVIF* (KubiQ), *Image Converter for WebP* (badasswp) a *Imagify* (WP Media). Plugin je samostatný projekt a s jejich autory nijak nesouvisí.

Tohle je zadání, ne dokumentace: ne všechno z něj je hotové. Současný stav popisuje [README.md](README.md).

---

## 1. Motivace a klíčový princip

Hromadný převod obrázků přímo na webhostingu naráží na několik typických problémů, kterým se má plugin vyhnout:

1. **Velké obrázky** (např. 16 MB PNG) vyčerpají paměť nebo časový limit.
2. **Celá složka v jednom požadavku** – u mnoha obrázků vyprší čas a nedokončí se nic.
3. **Obnova po chybě** – bez skutečné fronty není kde pokračovat.
4. **Neuvolněná paměť** – obrázky v GD i Imagicku je nutné uvolnit i po chybě.
5. **Celý výstup v paměti** – výsledek má jít rovnou na disk (`writeImage()`).
6. **Pevně daný `memory_limit`** – na serverech s menší pamětí nepomůže, je potřeba odhad předem.
7. **WebP a AVIF zvlášť** – dvojí nastavení, dvojí pravidla a dvojí výběr složek.

### Klíčové pravidlo pluginu

> **Jeden obrázek = jeden HTTP požadavek. Žádné hromadné zpracování v rámci jednoho requestu.**

Každý obrázek se konvertuje v samostatném AJAX / cron / WP-CLI volání. Pokud jeden obrázek spadne, ostatní pokračují. Fronta je persistentní v databázi.

---

## 2. Funkce (feature list)

### 2.1 Konverze
- [x] JPG/JPEG → WebP
- [x] JPG/JPEG → AVIF
- [x] PNG → WebP (s průhledností)
- [x] PNG → AVIF (s průhledností)
- [x] GIF → WebP (první snímek, statický)
- [x] GIF → AVIF (první snímek, statický)
- [ ] Volitelně WebP → AVIF (úspora navíc)
- [x] Na výstupu **oba formáty současně** (prohlížeč si vybere přes `Accept` header)

### 2.2 Kdy konvertovat
- **Při uploadu** (nová příloha) – přes `wp_update_attachment_metadata`, ale **asynchronně** (cron za 30 s), aby to nezpomalilo upload.
- **Hromadně – existující obrázky v Media Library** (podle attachment ID, včetně všech sizes).
- **Hromadně – libovolná složka na serveru** (jstree výběr, rekurzivně, s ochranou proti path traversal).
- **Přes WP-CLI** (`wp lighter-images run`, `wp lighter-images queue`).

### 2.3 Doručování (serving)
- **Apache**: automatická instalace `.htaccess` pravidel (rewrite na `.webp` / `.avif` podle `Accept` headeru, AVIF má prioritu před WebP).
- **Nginx**: vygeneruje snippet ke zkopírování + detailní instrukce (autor nemá jak zapsat do nginx.conf).
- **URL se nemění** – prohlížeč si dál říká o `obrazek.jpg`, server mu podle toho, co umí, pošle `obrazek.jpg.avif`, `obrazek.jpg.webp` nebo originál. V obsahu webu ani v šabloně se nic nepřepisuje.
- **Ladění** – parametr `no_avif` nebo `no_webp` v adrese vynechá daný formát, oba dohromady vrátí originál.
- **Alternativa pro prostředí, kde rewrite nelze** – `<picture>` tag přes output buffer. Defaultně vypnuto, jen jako fallback.

### 2.4 Správa
- Stav fronty (kolik čeká, zpracováno, chyb).
- Seznam chyb s možností zkusit znovu / přeskočit.
- Statistiky (úspora MB, průměrný poměr komprese, počet přeskočených kvůli „větší než originál").
- Tlačítko **„Smazat vygenerované `.webp` / `.avif` soubory"** – nikdy nesmaže poslední použitelnou kopii obrázku.
- Tlačítko **„Přegenerovat vše"** (např. po změně kvality).

---

## 3. Konkrétní řešení typických problémů

| Problém | Řešení v pluginu |
|---|---|
| Pád na 16 MB obrázku | Preflight: `getimagesize()` spočítá odhad paměti (`width * height * channels * bit_depth`). Pokud > dostupná paměť, obrázek se označí jako „skipped – too large", nezpracuje se, ale nezablokuje frontu. Uživatel má v UI checkbox „zkusit zpracovat i velké (riziko pádu)". |
| Neuvolněná paměť v GD | Obrázek se vždy uvolní ve `finally {}` bloku. |
| Neuvolněná paměť v Imagick | `$image->clear(); $image->destroy();` ve `finally`. |
| Imagick přes blob | `$image->writeImage($output)` místo `file_put_contents( $image->getImageBlob() )`. |
| AJAX zpracovává celou složku | AJAX zpracuje **jeden soubor**, vrátí progress, JS volá další request. Fronta v custom DB tabulce (`wp_lighter_images_queue`). |
| Timeout na celé složce | Každý request má vlastní 120 s limit, stačí to na jeden obrázek i na pomalém serveru. |
| Žádná obnova po chybě | Položka ve frontě má stav (`pending`, `processing`, `done`, `failed`, `skipped`) + `attempts` + `last_error`. Po `MAX_ATTEMPTS` (default 3) jde do `failed`. |
| Málo paměti na serveru | Limit se zkusí navýšit (nikdy snížit), ale spoléháme na preflight check. |
| WebP a AVIF zvlášť | Jeden plugin, jedno nastavení, jedna fronta, dvě výstupní varianty na obrázek. |
| Stav uložený v souboru | Stav je v DB tabulce (dotazovatelné, resetovatelné, vidí to uživatel v UI). |
| Chybí tlačítko pro smazání výstupů | Je v UI, s potvrzovacím dialogem. |
| AVIF v GD bez kontroly | Aktivace zkontroluje `function_exists('imageavif')` (PHP 8.1+) a verzi `libavif`. Pokud chybí, AVIF se v UI skryje, WebP funguje dál. |
| Žádný log | Každá chyba do `wp_lighter_images_log` (s rotací, max např. 1000 záznamů), dostupné v UI. |

---

## 4. Architektura

```
lighter-images/
├── lighter-images.php           # bootstrap, aktivace/deaktivace/odinstalace
├── readme.txt                         # WP.org readme
├── SPECIFICATION.md                   # tento soubor
├── uninstall.php                      # drop tables, delete options
├── includes/
│   ├── class-plugin.php               # hlavní třída
│   ├── class-settings.php             # nastavení (get/set, defaults, sanitize)
│   ├── class-queue.php                # práce s wp_lighter_images_queue
│   ├── class-logger.php               # práce s wp_lighter_images_log
│   ├── class-server-config.php        # pravidla pro .htaccess a úsek pro Nginx
│   ├── class-variants.php             # jediné místo, které maže originály a převedené soubory
│   ├── class-variant-file.php         # pozná neúplný převedený soubor
│   ├── class-folders.php              # složky pro výběr, nikdy mimo kořen webu
│   ├── class-conversion.php           # limity a kontrola velikosti společné pro všechny workery
│   ├── class-preflight.php            # odhad paměti, kontrola GD/Imagick schopností
│   ├── converters/
│   │   ├── interface-converter.php    # convert( string $src, string $dest, int $quality, string $format ): ConverterResult
│   │   ├── class-gd-converter.php
│   │   ├── class-imagick-converter.php
│   │   ├── class-temp-file.php        # výstup se zapisuje do dočasného souboru
│   │   └── class-converter-result.php # { success, size_before, size_after, error?, skipped_reason? }
│   ├── workers/
│   │   └── class-ajax-worker.php      # zpracuje 1 položku per request
│   ├── integrations/
│   │   ├── class-upload-hook.php      # nové přílohy do fronty, zpracování přes WP-Cron
│   │   ├── class-attachment-guard.php # přílohy, jejichž originály už neexistují
│   │   └── class-media-library.php    # sloupec, přegenerování, stav přílohy
│   ├── cli/
│   │   └── class-cli.php              # wp lighter-images *
│   └── admin/
│       ├── class-admin.php            # menu, enqueue
│       ├── class-tab-general.php      # nastavení
│       ├── class-tab-bulk.php         # hromadná konverze (Media + složky)
│       ├── class-tab-queue.php        # stav fronty, chyby, retry
│       └── class-tab-tools.php        # smazat výstupy, úsek pro Nginx, log
├── assets/
│   ├── admin.css
│   ├── admin.js                       # fronta, progress, AJAX smyčka
│   ├── jstree/                        # strom složek (knihovna jsTree, MIT)
│   └── icon.svg
└── languages/
    └── lighter-images.pot
```

### 4.1 Tabulka fronty

```sql
CREATE TABLE wp_lighter_images_queue (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_path  VARCHAR(512) NOT NULL,         -- absolutní cesta k originálu
    target_format ENUM('webp','avif') NOT NULL,
    attachment_id BIGINT UNSIGNED NULL,         -- pokud je to WP attachment
    status       ENUM('pending','processing','done','failed','skipped') NOT NULL DEFAULT 'pending',
    priority     TINYINT NOT NULL DEFAULT 10,   -- upload má 5, bulk 10
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error   TEXT NULL,
    size_before  INT UNSIGNED NULL,
    size_after   INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL,
    processed_at DATETIME NULL,
    INDEX idx_status_priority (status, priority, id),
    UNIQUE KEY uniq_src_fmt (source_path(255), target_format)
);
```

### 4.2 Životní cyklus obrázku

1. **Enqueue** – něco (upload / bulk / CLI) zavolá `Queue::add( $path, $format )`. Pokud už je tam, neduplikovat.
2. **Claim** – worker atomicky vezme `pending`, nastaví `processing` (s timestampem, aby šlo detekovat zamrzlé „processing" starší než 10 min a vrátit je do `pending`).
3. **Preflight** – `Preflight::can_process( $path )` zkontroluje existenci, rozměr, odhad paměti. Při selhání → `skipped` s důvodem.
4. **Convert** – konvertor dostane zdroj, cíl, kvalitu. Vrací `ConverterResult`.
5. **Post-check** – pokud `size_after >= size_before` (WebP/AVIF je větší), výstup se smaže, položka → `skipped` (důvod: „output larger than original").
6. **Save state** – `done` nebo `failed` (retry do `MAX_ATTEMPTS`).

### 4.3 Defaultní nastavení

```php
[
    'formats'          => ['webp', 'avif'],   // co generovat
    'webp_quality'     => 82,
    'avif_quality'     => 60,                 // AVIF dělá podobnou kvalitu při nižším čísle
    'method'           => 'auto',             // auto|gd|imagick
    'extensions'       => ['jpg','jpeg','png','gif'],
    'upload_convert'   => true,
    'delete_originals' => false,              // NEDOPORUČUJEME, velké varování v UI
    'skip_larger'      => true,               // nepoužívat výstup pokud je větší než originál
    'max_source_mb'    => 20,                 // obrázek větší než 20 MB se přeskočí
    'force_large'      => false,              // uživatel může vypnout preflight skip
    'concurrent_jobs'  => 1,                  // JS dělá 1 request v čase (opatrné), lze zvýšit
    'serve_method'     => 'rewrite',          // rewrite|picture|none
    'log_enabled'      => true,
    'log_max_rows'     => 1000,
]
```

---

## 5. UI / UX (admin)

Menu **Media → Lighter Images**, karty:

1. **Settings** – kvalita, povolené přípony, metoda (GD/Imagick/Auto), auto-convert při uploadu, serve method, mazání originálů (s velkým varováním).
2. **Bulk Convert** – dvě podkarty:
   - **Media Library** (podle attachmentů – rychlejší, zná sizes).
   - **Custom Folders** (strom složek, fronta image-per-image).
3. **Queue** – tabulka (pending / processing / done / failed / skipped), filtr podle statusu, tlačítka „Retry failed", „Clear done", „Reset all".
4. **Tools** – „Delete generated WebP", „Delete generated AVIF", „Regenerate everything", export/import nastavení, server info (GD verze, Imagick verze, PHP verze, AVIF podpora, memory_limit, max_execution_time).
5. **Logs** – posledních N chyb s timestamp, source path, target format, stack.

### Progress UI při hromadné konverzi

- Progress bar (N / celkem).
- Aktuální soubor.
- Live stats (ušetřeno MB).
- Tlačítko **Pause / Resume** (pauza jen zastaví JS smyčku, fronta zůstává).
- Smí se zavřít okno – cron to dokončí na pozadí.

---

## 6. Bezpečnost

- `current_user_can('manage_options')` na všech admin akcích.
- Nonce na všech AJAX + formulářích.
- **Path traversal** – cesta od prohlížeče se prochází po jednotlivých názvech a každý krok musí skončit ve složce uvnitř kořene webu; symbolický odkaz ani `..` ven nevede.
- Sanitize `$_POST['folder']`, `$_POST['format']`, `$_POST['only_missing']`.
- `wp_delete_file()` místo `unlink()`; originál se maže, jen když zůstane použitelná varianta, a naopak.
- Filter `lighter_images_abspath` pro Bedrock a podobná custom layouts.
- Při deaktivaci: **nevymazat** výstupní `.webp` / `.avif` soubory (web by vypadl). Je to volba v Tools.
- Při odinstalaci (`uninstall.php`): drop tabulky, delete options, **ponechat výstupní soubory** – dokumentovat v readme.

---

## 7. Hooks pro vývojáře

### Filtry
- `lighter_images_abspath( $path )` – složka, kterou výběr složek nesmí opustit.
- `lighter_images_htaccess( $block )` – úprava bloku pro `.htaccess`.
- `lighter_images_quality( $quality, $format, $path )` – kvalita per obrázek.

### Akce
- `lighter_images_before_convert( $path, $format )`
- `lighter_images_after_convert( $result, $path, $format )` – `$result` je `Lighter_Images_Converter_Result`.

---

## 8. Kompatibilita

- **PHP**: 7.4+ (AVIF v GD vyžaduje 8.1+, AVIF se v UI skryje pokud není podpora).
- **WordPress**: 5.5+.
- **GD nebo Imagick** s podporou WebP (AVIF volitelně).
- **Apache + mod_rewrite** pro serve-rewrite, jinak Nginx snippet.
- **Multisite**: zatím ne.
- **Testováno na**: WP 6.9+, PHP 7.4 / 8.0 / 8.1 / 8.2 / 8.3.

---

## 9. Licence a publikace

- **GPLv2 or later** (povinnost pro WP.org repo).
- **Text domain**: `lighter-images`.
- **Plugin slug**: `lighter-images`.
- **Autor**: Jakub Šarm, https://jakubsarm.eu/.
- **Zdarma**, bez cloudu, bez API, bez placené verze. Cílem je kvalitní open-source alternativa k placeným službám.

---

## 10. Milníky implementace

### Fáze 1 – MVP (funkční základ)
1. Struktura repozitáře + autoload.
2. Settings + admin menu se záložkou General.
3. Preflight (kontrola schopností serveru).
4. Konvertory GD + Imagick, rozhraní `Converter`.
5. Fronta (DB tabulka, CRUD).
6. AJAX worker – 1 obrázek per request.
7. Bulk Media Library tab.
8. Auto-convert při uploadu (přes cron, ne blokující).
9. `.htaccess` rewrite pro Apache.

### Fáze 2 – robustnost
10. Queue tab (stav, retry, reset).
11. Logger.
12. Tools tab (smazat výstupy, přegenerovat).
13. Bulk Custom Folders tab (jstree).
14. Detekce zamrzlých `processing` jobů.

### Fáze 3 – pokročilé
15. Nginx instrukce + copy-to-clipboard.
16. `<picture>` output buffer fallback.
17. WP-CLI.
18. Další integrace podle potřeby.
19. Multisite tests.
20. i18n – .pot soubor, překlady CS / SK / EN.

### Fáze 4 – publikace
21. PHPUnit testy (konvertor, fronta, preflight).
22. readme.txt ve formátu WP.org.
23. Screenshoty.
24. Submission na WordPress.org.

---

## 11. Co do pluginu **nejde**

Aby zadání bylo ostré, evidujeme co nechceme:

- ❌ Cloudová konverze (žádné API, žádné klíče, žádné accounts).
- ❌ Placená verze / pro funkce.
- ❌ Tracking / telemetrie.
- ❌ Modifikace originálních obrázků jinak než volitelným smazáním.
- ❌ Konverze videí.
- ❌ Lazy loading (to už WP dělá sám od 5.5).
- ❌ CDN integrace (jiný scope).

---

## 12. Otevřené otázky k vyjasnění před kódováním

1. **Název pluginu** – správný anglický tvar je `Optimization`, slug `image-optimization` ale na WP.org patří jinému pluginu. **Od verze 2.0.0 se plugin jmenuje Lighter Images a slug, složka i text domain jsou `lighter-images`.**
2. **AVIF priorita nad WebP** – default `Accept: image/avif,image/webp` → vrací AVIF. Má být toto default, nebo uživatel volí? **Doporučení: AVIF má prioritu, pokud existuje soubor.**
3. **Default kvalita** – WebP 82, AVIF 60. Ok?
4. **Formát cílových souborů** – `foto.jpg.webp` (přípona se připojuje, srcset-safe) nebo `foto.webp` (čistější)? **Doporučení: `foto.jpg.webp` – kompatibilita s rewrite, nepřepisuje originál pokud by měl stejný basename.**
5. **Minimální velikost zdroje** – pod X kB nekonvertovat (malé ikonky, overhead AVIF hlavičky často větší než úspora)? **Doporučení: skip pod 10 kB.**

---

*Soubor slouží jako technické zadání.*
