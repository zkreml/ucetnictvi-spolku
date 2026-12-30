# Účetnictví spolku

Jednoduchá webová aplikace (PHP + MySQL/MariaDB) pro **jednoduché účetnictví malého spolku**: peněžní deník, import plateb z banky, faktury s QR platbou, potvrzení o přijatých darech, přílohy k dokladům a podklady pro účetní. Vzniklo pro potřeby jednoho konkrétního spolku a až potom bylo zobecněno.

> **Upozornění.** Není to náhrada účetní ani daňového poradce. Aplikace pomáhá udržet data v pořádku a vyrobí podklady, ale za správnost účetnictví a daní odpovídáš ty. Vzniklo za výrazné pomoci AI (kód psal jazykový model, autor ho zadával, testoval a nasazuje). Čti kód, než mu svěříš peníze spolku.

Co je nového v jednotlivých verzích: [CHANGELOG.md](CHANGELOG.md).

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
- **Kontrola zůstatku**: opíšeš zůstatek z výpisu a aplikace ukáže, jestli deník sedí s bankou, a když ne, co je nejspíš špatně.
- **Kniha pohledávek a závazků**: ruční závazky, pohledávky a půjčky (vydané faktury jsou v ní automaticky), párování úhrad s deníkem, export CSV.
- **Evidence majetku** a **Roční přehled o majetku a závazcích** k 31. 12. (příloha č. 2 vyhlášky 325/2015 Sb.), export do podkladů (ZIP).
- **Uzávěrka období**: po předání podkladů účetní zamkneš rok.
- Přihlášení heslem, volitelně 2FA (TOTP).

## Co zatím neumí

- Bankovní import jen z **Moneta** CSV. Přidat další banku znamená upravit načítání sloupců v `public/import.php` (pull requesty vítány).
- API banky jen **Moneta** (klientský token „pouze náhled“). Ostatní banky jen přes CSV.
- Odpisy majetku a podvojné účetnictví – aplikace jen sčítá, co zapíšeš, nic sama nepřeceňuje ani neodepisuje.
- Nehlídá DPH (identifikovaná osoba, plátce). Faktury mají jen poznámku v patičce.
- Otestováno v praxi na jednom malém spolku a na PHP 8.3.

## Požadavky

PHP 8.1+ (testováno 8.3) s rozšířeními `pdo_mysql` (nebo `pdo_sqlite`), `mbstring`, `curl` (ARES a API banky), `zip`, `gd` nebo `imagick` pro PDF; MySQL / MariaDB.

## Instalace

Stáhni **ZIP `ucetnictvi-spolku-vX.Y.Z.zip` z [vydání](https://github.com/zkreml/ucetnictvi-spolku/releases)**. Jsou v něm i potřebné knihovny, terminál nepotřebuješ. (Archivy „Source code“ knihovny neobsahují.)

**Cloudron:** nainstaluj aplikaci LAMP, ve File manageru nahraj ZIP přímo do `/app/data` (tam, kde vidíš složku `public`, dovnitř nevstupuj). Rozbal ho tam a existující soubory přepiš. Databáze i pošta se nastaví samy. Kdyby se ještě chvíli ukazovala výchozí stránka Cloudronu, počkej minutu a obnov ji.

**Webhosting:** rozbal ZIP do složky webu a založ prázdnou databázi MySQL / MariaDB. Webový kořen nastav na složku `public/`. Když to hosting neumí, na Apache to vyřeší přiložený `.htaccess`. Na jiném serveru (např. nginx) musí být kořenem `public/`, jinak by byly z webu dostupné přílohy a hesla.

Pak otevři web:

1. **Databáze:** vyplň přístup z administrace hostingu (na Cloudronu se přeskočí).
2. **Účet:** jméno a heslo (min. 12 znaků). Registrace se pak sama vypne, takže to udělej hned po nahrání.
3. **Průvodce:** zadej IČO a údaje spolku se doplní z ARES, pak přidej bankovní účty a podepisující osobu. Kroky jdou přeskočit a všechno se dá později změnit v **Nastavení**.
4. **Pošta:** v Nastavení → Odesílání e-mailů pošli zkušební e-mail, případně vyplň vlastní schránku.
5. (Doporučeno) zapni **2FA** a omez přístup k webu (VPN, IP, HTTP auth).
6. Pravidelné faktury a upozornění potřebují cron, přesný řádek najdeš na stránce Odesílání e-mailů.

**Aktualizace:** zálohuj databázi a složku `storage/`, pak nahraj a rozbal nový ZIP přes starý. Nastavení, hesla a přílohy v ZIPu nejsou, takže zůstanou. Nové tabulky se v databázi vytvoří samy. Změny se můžou projevit až po minutě, než si PHP načte nové soubory.

**Z gitu:** `composer install --no-dev`. Databázi jde nastavit i proměnnými `UCTO_DSN`, `UCTO_USER`, `UCTO_PASS`. ZIP sestaví `sh sestav-zip.sh`.

## Použití v kostce

- **Import z banky:** Moneta Internet Banka → export pohybů (CSV, středník) → menu Import. Nové platby jsou žlutě „k ověření“. Číslo účtu v CSV musí odpovídat účtu v aplikaci.
- **Stažení z banky (Moneta API, volitelné):** v Internet Bance → Správa API tokenů vytvoř token „Pasivní – pouze náhled“ (jeden na každý účet). Vlož ho v aplikaci na stránce **Banka (API)**, ověří se a uloží do `moneta.php` vedle složky `public/`. Když tam web nemá právo zápisu, vytvoř soubor ručně podle `moneta.sample.php` a nastav `chmod 600`. Zkouška: `php public/bank_sync.php 21 --dry` (nic nezapíše). Naostro `php public/bank_sync.php 14`, cron např. `0 2 * * * php /cesta/public/bank_sync.php 14 --mail=tvuj@email.cz`. Token nikam neposílej a nedávej do gitu. Čísla účtů v aplikaci musí odpovídat účtům v bance. Banka drží historii nejvýš 90 dní.
- **Doklad:** u výdaje přilož PDF nebo obrázek. Upozornění nahoře ukazuje výdaje bez dokladu.
- **Faktura je zaplacená**, když je v deníku záznam s dokladem rovným číslu faktury (tlačítko „Zapsat platbu“, nebo import podle VS).
- **Konec roku:** nahraj měsíční výpisy (Výpisy), vytvoř ZIP (Podklady, `export_zip.php?year=RRRR`), výkaz si ulož do PDF (`report.php?year=RRRR`), ověř zůstatky účtů k 31. 12. (Kontrola zůstatku), pak rok zamkni v Uzávěrce.
- **Zálohy:** zálohuj databázi **i** složku `storage/`. Bez ní přijdeš o přílohy a výpisy.

## Bezpečnost

- Přihlášení heslem (hash), CSRF ochrana, volitelné TOTP, změna hesla v aplikaci (Nastavení → Změna hesla) – po změně se odhlásí ostatní přihlášení.
- Po pěti chybných pokusech o přihlášení appka chvíli čeká (u jména nejdéle 60 s, u IP adresy a u kódu z 2FA nejdéle 15 minut); čekání samo postupně vyprší. Kdyby přesto vadilo, smaž ho v databázi: `DELETE FROM login_fails;`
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
