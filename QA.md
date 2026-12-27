# Atlas Cache · ověření pracovní verze 1.0.2

Požadavky s Accept pro text/markdown, text/x-markdown a application/markdown obcházejí čtení i zápis HTML. Integrační test MarkdownPress ověřuje HTML a Markdown na stejné adrese po zahřátí cache. Po aktualizaci ověřte na hostingu i výměnu vlastního drop-inu a chování CDN.

## Základní sada 1.0.0 nad cdd85e3

Správce řídí pravidla a mazání cache. Veřejný návštěvník smí dostat pouze sdílené HTML. Zákaznické účty a košíky ve zkouškách obsahují syntetická data. Testy neběží na zákaznické databázi.

- Při změně veřejného příspěvku na neveřejný, chráněný heslem nebo při jeho odstranění se synchronně maže celé uložené HTML včetně archivů. Další požadavky mohou být pomalejší. Nastavení a média zůstávají.
- Odpověď s X-Robots-Tag se neukládá. Test přímého načtení kontroluje zachování title, canonical a robots. Soukromé odpovědi a požadavky přihlášených návštěvníků obcházejí cache.
- V oddělené instalaci prošly testy dvou účtů a jejich uložení košíků ve WooCommerce, pravidel Apache, chování Nginxu bez .htaccess, návratu konfigurace a odebrání vlastního advanced-cache.php. Načtení drop-inu a zápisové pravidlo se kontrolují odděleně.
- Před vydáním ověř dokončení objednávky se dvěma prohlížeči a skutečnou konfigurací hostingu včetně nadřazené cache. Vlastníkem kontroly je správce testovacího obchodu.

## Výjimky při instalaci

První aktivace doplní běžný seznam pravidel o mapy webu a při aktivním WooCommerce o aktuální adresy košíku, pokladny, účtu a souvisejících akcí. Po změně adres, struktury odkazů nebo pozdějším přidání WooCommerce je potřeba pravidla zkontrolovat ručně. Odstraněné řádky se při další aktivaci nevracejí. Zápis ve tvaru =/ znamená výhradně domovskou stránku.

Integrační test ověřuje vnořené adresy, vlastní endpointy, přesné ID stránky, zachování vlastních změn, čtení přes drop-in a odmítnutí interní obnovy i starší úlohy ve frontě. Po instalaci kontroluje počet volání filtru pro zjištění adresy košíku. Očekává nulu.

## Zástupné znaky v cestách

V integračním testu drop-in.php se pravidla s hvězdičkou ukládají do nastavení oddělené instalace. Test porovnává časné načtení existujícího HTML, zápis, interní obnovu a zařazení do fronty. Pokrývá vnořené cesty, chybějící koncové lomítko, rozdílnou velikost písmen, doslovné znaky jako tečka a plus, URL s parametry i návrat k běžnému načítání po odstranění pravidla.

## Integrační testy administrace

V místním projektu spusťte `ATLAS_ADMIN_ONLY=1 ./atlas frontend`. Sada `tests/integration/actions.php` běží na dočasném webu. Ověřuje soukromé odpovědi při obnovení cache, výjimky pro příspěvky, změny šablon, vnořené sitemapy a náhradní seznam publikovaného obsahu. Kontroluje také zámky a opakování úloh, mazání starých logů, kolize s jiným pluginem, zachování vlastního WP_CACHE a odinstalaci. Pro měření včetně veřejného webu použijte `./atlas coverage`.
