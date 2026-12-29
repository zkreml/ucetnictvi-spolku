# Účetnictví spolku

Jednoduchá webová aplikace (PHP + MySQL/MariaDB) pro **jednoduché účetnictví malého spolku**: peněžní deník, import plateb z banky, faktury s QR platbou, potvrzení o přijatých darech, přílohy k dokladům a podklady pro účetní. Vzniklo pro potřeby jednoho konkrétního spolku a až potom bylo zobecněno.

> **Upozornění.** Není to náhrada účetní ani daňového poradce. Aplikace pomáhá udržet data v pořádku a vyrobí podklady, ale za správnost účetnictví a daní odpovídáš ty. Vzniklo za výrazné pomoci AI (kód psal jazykový model, autor ho zadával, testoval a nasazuje). Čti kód, než mu svěříš peníze spolku.

## Co umí

- **Peněžní deník** (cash basis): příjem / výdaj, hlavní × vedlejší (hospodářská) činnost, druh, doklad, ověřeno / k ověření.
- **Společné výdaje**: podíl na vedlejší činnost v procentech.
- **Import z banky** z CSV exportu **Moneta** a automatické stažení plateb přes **Moneta API** (jen čtení; jiné banky zatím ne, viz níže). Duplicity se hlídají podle bankovní reference, ruční záznamy se spárují podle částky a data, platby s variabilním symbolem se spárují s fakturami.
- **Faktury** s QR platbou, PDF, odeslání e-mailem, pravidelné faktury (cron).
- **Potvrzení o daru** (PDF), kontakty, ceník.
- **Průvodce prvním nastavením** a doplnění údajů z veřejného registru **ARES** podle IČO nebo názvu (spolek, kontakty, faktury). Do ARES se posílá jen hledané IČO nebo název.
- **Import výplat ze Stripe** (přepíše čistou výplatu na hrubou částku a doplní poplatky).
- **Přílohy** k záznamům a **bankovní výpisy** po měsících.
- **Výkaz** příjmů a výdajů za rok, **Podklady (ZIP)**: deník CSV, doklady, faktury, výpisy.
- **Uzávěrka období**: po předání podkladů účetní zamkneš rok.
- Přihlášení heslem, volitelně 2FA (TOTP).

## Co zatím neumí

- Bankovní import jen z **Moneta** CSV. Přidat další banku znamená upravit načítání sloupců v `public/import.php` (pull requesty vítány).
- API banky jen **Moneta** (klientský token „pouze náhled“). Ostatní banky jen přes CSV.
- Majetek, odpisy, závazky a pohledávky, pokladna, podvojné účetnictví.
- Nehlídá DPH (identifikovaná osoba, plátce). Faktury mají jen poznámku v patičce.
- Otestováno v praxi na jednom malém spolku a na PHP 8.3.

## Požadavky

PHP 8.1+ (testováno 8.3) s rozšířeními `pdo_mysql` (nebo `pdo_sqlite`), `mbstring`, `curl` (ARES a API banky), `zip`, `gd` nebo `imagick` pro PDF; MySQL / MariaDB; Composer (jen kvůli PDF a e-mailům).

## Instalace

1. Nahraj obsah repozitáře na server. **Webový kořen musí být složka `public/`.** Složky `storage/` (přílohy) a `vendor/` mají být mimo web.
2. V kořeni projektu: `composer install --no-dev` (nainstaluje dompdf a PHPMailer).
3. Databáze:
   - Cloudron (aplikace LAMP): proměnné `CLOUDRON_MYSQL_*` se načtou samy.
   - Jinde: zkopíruj `public/config.sample.php` jako `public/config.local.php` a vyplň přístup k databázi. Nebo nastav proměnné prostředí `UCTO_DSN`, `UCTO_USER`, `UCTO_PASS`.
   Tabulky se vytvoří samy při prvním otevření.
4. Otevři web, vytvoř účet (heslo min. 12 znaků). Registrace se pak sama vypne.
5. Spustí se **průvodce**: zadej IČO a údaje spolku se doplní z ARES, pak přidej bankovní účty a podepisující osobu. Kroky jdou přeskočit a všechno se dá později změnit v **Nastavení**.
6. (Doporučeno) zapni **2FA** v Nastavení a omez přístup k webu (VPN, IP, HTTP auth).
7. Odchozí e-maily: bez nastavení jde pošta přes `mail()` serveru. Pro vlastní schránku zkopíruj `smtp.sample.php` jako `smtp.php` (vedle `public/`, mimo web) a vyplň ji.
8. Pravidelné faktury a upozornění: cron `0 7 * * * php /cesta/cron_daily.php tvuj@email.cz`.

## Použití v kostce

- **Import z banky:** Moneta Internet Banka → export pohybů (CSV, středník) → menu Import. Nové platby jsou žlutě „k ověření“. Číslo účtu v CSV musí odpovídat účtu v aplikaci.
- **Stažení z banky (Moneta API, volitelné):** v Internet Bance → Správa API tokenů vytvoř token „Pasivní – pouze náhled“ (jeden na každý účet). Vlož ho v aplikaci na stránce **Banka (API)**, ověří se a uloží do `moneta.php` vedle složky `public/`. Když tam web nemá právo zápisu, vytvoř soubor ručně podle `moneta.sample.php` a nastav `chmod 600`. Zkouška: `php public/bank_sync.php 21 --dry` (nic nezapíše). Naostro `php public/bank_sync.php 14`, cron např. `0 2 * * * php /cesta/public/bank_sync.php 14 --mail=tvuj@email.cz`. Token nikam neposílej a nedávej do gitu. Čísla účtů v aplikaci musí odpovídat účtům v bance. Banka drží historii nejvýš 90 dní.
- **Doklad:** u výdaje přilož PDF nebo obrázek. Upozornění nahoře ukazuje výdaje bez dokladu.
- **Faktura je zaplacená**, když je v deníku záznam s dokladem rovným číslu faktury (tlačítko „Zapsat platbu“, nebo import podle VS).
- **Konec roku:** nahraj měsíční výpisy (Výpisy), vytvoř ZIP (Podklady, `export_zip.php?year=RRRR`), výkaz si ulož do PDF (`report.php?year=RRRR`), pak rok zamkni v Uzávěrce.
- **Zálohy:** zálohuj databázi **i** složku `storage/`. Bez ní přijdeš o přílohy a výpisy.

## Bezpečnost

- Přihlášení heslem (hash), CSRF ochrana, volitelné TOTP.
- `storage/` s přílohami musí ležet mimo veřejný kořen, `.htaccess` v `public/` zakazuje čtení konfigurace.
- Aplikace pracuje s finančními údaji. Provozuj ji za HTTPS a nejlépe jen z vnitřní sítě / VPN.
- Chyby a nedostatky v zabezpečení hlas soukromě autorovi, ne jako veřejný issue.

## Testy

```
php tests/run.php
```

Používá dočasnou SQLite databázi, nepotřebuje nic nainstalovat. Kontroluje vykreslení stránek, import z banky (duplicity, blokace, vlastní převody), párování faktur podle VS a uzávěrku.

## Kde je kód a kam hlásit chyby

- Hlavní repozitář: [git.oscloud.cz/archos/ucetnictvi-spolku](https://git.oscloud.cz/archos/ucetnictvi-spolku)
- Co se chystá: [issues na Forgejo](https://git.oscloud.cz/archos/ucetnictvi-spolku/issues)
- Našel jsi chybu nebo máš nápad? Napiš ji na [GitHub](https://github.com/zkreml/ucetnictvi-spolku/issues). Je to zrcadlo a běží na něm i automatické testy.

## Licence

[GNU AGPL-3.0](LICENSE). Kdo aplikaci upraví a nabízí ji ostatním jako službu, musí zveřejnit své úpravy. Přibalená knihovna `public/vendor/chillerlan` (QR kódy) má vlastní licence ve svých složkách.
