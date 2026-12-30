# Changelog

Přehled změn v jednotlivých verzích Účetnictví spolku, nejnovější verze nahoře.

## 0.5.0 – 2026-12-30

### Nové

- **Kniha pohledávek a závazků**: ruční závazky, pohledávky a půjčky (vydané faktury se do ní zařadí samy), spárování úhrady s deníkem jedním klikem, export do CSV.
- **Evidence majetku** a **Roční přehled o majetku a závazcích** k 31. 12. (příloha č. 2 vyhlášky 325/2015 Sb.), včetně exportu do podkladů (ZIP). Koupený majetek se zapisuje přes deník (výdaj druhu „Dlouhodobý majetek“) a odtud se převezme; ručně se zakládá jen přijatý dar nebo majetek pořízený ještě před vedením deníku.
- **Změna hesla** přímo v appce (Nastavení → Změna hesla). Po změně se automaticky odhlásí všechna ostatní přihlášení – jiné prohlížeče i zařízení.

### Bezpečnost

- Přihlášení (heslo i kód z dvoufázového ověření) si teď pamatuje chybné pokusy v databázi, ne jen v prohlížeči. Po 5 chybách se musí počkat, čekání s dalšími chybami roste až na 15 minut, ale účet nejde zamknout natrvalo.
- Exporty do CSV (deník, kniha pohledávek a závazků, podklady ZIP) jsou ošetřené proti takzvané CSV injection – text, který by se po otevření v Excelu nebo Calcu mohl chovat jako vzorec, se bezpečně ošetří. Čísla a data se tím nijak nemění.
- Přidány bezpečnostní HTTP hlavičky, které znemožní vložení appky do cizí stránky (např. kvůli phishingu přes neviditelný rámeček).
- Ochrana proti CSRF (padělaným formulářům odjinud) teď odmítne i prázdný nebo chybějící bezpečnostní token.
- Aktualizované knihovny pro odesílání e-mailů a tvorbu PDF na novější verze bez známých bezpečnostních děr.

### Opraveno

- **Pokladnu** jde přidat i uložit bez čísla účtu (hotovost žádné nemá). U bankovního účtu zůstává číslo povinné a účet bez čísla se nikdy nespáruje s platbou při importu z banky.
- Tlačítko v Ročním přehledu přejmenováno z „Přidat do podkladů (ZIP)“ na „Stáhnout podklady (ZIP)“ – nic se nikam nepřidávalo, jen se stáhl soubor.
- Když se úhrada z knihy pohledávek a závazků nespárovala kvůli stornované nebo smazané položce, appka chybně hlásila „opačný směr“. Teď napíše skutečný důvod.
- Kontrola zůstatku a Roční přehled mají jasnější vysvětlující text – co přesně se porovnává a co znamenají řádky A a B.

### Jak aktualizovat

1. Zálohuj databázi, složku `storage/` (přílohy, výpisy) a svoje nastavení.
2. Nahraj a rozbal nový ZIP přes starou verzi appky (přepiš existující soubory).
3. Nic dalšího není potřeba – nové tabulky a sloupce v databázi appka doplní sama při prvním načtení, stávající data zůstanou beze změny.

## 0.4.0 – 2026-12-29

- Instalace appky přímo ze ZIPu bez terminálu, nastavení odesílání e-mailů v appce, Kontrola zůstatku (porovnání deníku se zůstatkem z banky).

## 0.3.0 – 2026-12-29

- Průvodce prvním nastavením a doplnění údajů spolku z veřejného registru ARES podle IČO.

## 0.2.1 – 2026-12-28

- Vnitřní úprava appky (automatické testy), bez dopadu na používání.

## 0.2.0 – 2026-12-28

- Stažení plateb přímo z Moneta API a nastavení přístupového tokenu v appce (dřív šel jen ruční import z CSV).

## 0.1.0 – 2026-12-22

- První vydaná verze: jednoduché účetnictví spolku – peněžní deník, import plateb z banky, faktury, potvrzení o darech.
