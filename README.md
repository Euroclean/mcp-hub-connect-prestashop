# MCP Hub Connect pro PrestaShop

Modul PrestaShopu, který bezpečně připojí e-shop k **MCP Hubu** (centrální MCP hub, přes který ChatGPT pracuje
s e-shopy, weby a dalšími službami). Hub se s e-shopem domlouvá jen přes API tohoto modulu a přes nativní
Webservice PrestaShopu; co smí číst a měnit, určují oprávnění nastavená v modulu.

- **Podporováno:** PrestaShop 9.x (jeden obchod), PHP 8.1+. Jiné verze modul odmítne.
- **Bez tajných údajů v kódu:** přístupový token vzniká až při párování, v e-shopu je uložen jen jeho otisk.
- **Bez úprav jádra, Composeru a ručních API klíčů:** vlastní Webservice účet si modul připraví sám.
- **Technický název modulu je `ecconnect`** (složka, soubor ZIP, třídy a tabulky) – zůstává z dřívějšího názvu
  „EC Connect“ záměrně: PrestaShop pozná modul podle názvu složky, změna by znamenala nový modul a nové párování.

## Instalace
1. Stáhněte `ecconnect.zip` z nejnovějšího [vydání](https://github.com/Euroclean/mcp-hub-connect-prestashop/releases).
2. PrestaShop → Moduly → Správce modulů → Nahrát modul → `ecconnect.zip` (nerozbalovat).
3. V nastavení modulu vygenerujte párovací kód a vložte ho do administrace MCP Hubu (Připojit službu → PrestaShop).
4. V modulu nastavte oprávnění oblastí (čtení / zápis / mazání).

## Aktualizace
Od 0.11.0 nabízí nové verze sám PrestaShop: **Moduly → Správce modulů → Aktualizace → Aktualizovat**
(háček `actionListModules`, stejně jako u nativních modulů PrestaShopu). Modul kontroluje `update.json`
nejvýš jednou za 12 hodin, v nastavení modulu jde kontrola spustit hned. Párování i oprávnění zůstávají.
Ruční cesta funguje dál: nahrát novější `ecconnect.zip` přes Nahrát modul (bez odinstalace).

## Vydání nové verze
1. Zvýšit verzi v `ecconnect/ecconnect.php` (`VERSION`) a `ecconnect/config_cs.xml`, přidat
   `ecconnect/upgrade/upgrade-X.Y.Z.php`, záznam níže; `php tests/harness.php` musí skončit `OK`.
2. Commit a push.
3. Vydání `vX.Y.Z` s přiloženým souborem přesně **`ecconnect.zip`** (uvnitř složka `ecconnect/`) –
   PrestaShop podle názvu souboru pozná modul.
4. Teprve potom v `update.json` zvýšit `version` (případně `prestashop_min` / `prestashop_max`) a pushnout.

`update.json` obsahuje jen verzi a podporovaný rozsah PrestaShopu. Adresu ke stažení modul skládá sám
z tohoto repozitáře, takže se nedá přesměrovat jinam. Vydání jsou neměnná (GitHub release immutability).

## Změny
- **0.11.1:** zkušební vydání – první aktualizace tlačítkem Aktualizovat ve Správci modulů; kód beze změny.
- **0.11.0:** nový název **MCP Hub Connect** (dříve EC Connect; technický název `ecconnect` beze změny) a nové logo;
  nové verze nabízí Správce modulů PrestaShopu (`actionListModules`, `update.json`, kontrola nejvýš 1× za 12 h,
  tlačítko „Zkontrolovat aktualizaci“); odkaz na starý testovací Hub nahrazen obecným pokynem; zdroj přesunut
  do samostatného veřejného repozitáře; záznam v protokolu PrestaShopu „MCP Hub Connect obrazek“.
- **0.10.8:** API modulu odpovídá i v režimu údržby obchodu (návštěvníci dál vidí stránku údržby); token,
  HTTPS a oprávnění platí beze změny.
- **0.10.7:** obrázek se před založením záznamu zkusmo otevře (GD); poškozená data se odmítnou
  (`invalid_mutation` / `image_data_corrupted`) a nic se nevytvoří.
- **0.10.6:** přesná příčina chyby obrázku v protokolu PrestaShopu (do 0.10.8 „EC Connect obrazek“); mazání rozlišuje
  `image_delete_failed` a `image_delete_files_failed`.
- **0.10.5:** obrázky produktů vracejí při chybě konkrétní důvod; nepodařené nahrání po sobě obrázek odstraní.
- **0.10.4:** změna stavu objednávky pod zámkem MySQL – dva souběžné požadavky nemohou projít oba.
- **0.10.3:** oprava aktualizace specifické ceny bez vlastní ceny; `invalid_mutation` nese krátký důvod.
- **0.10.2:** modul si sám připraví vlastní Webservice účet (seznam produktů, obrázky, sklad, cena přes nativní API).
