# Analiza i projekt podziału tools.php

Status: propozycja do uzgodnienia, 17.11.2026. Dokument opisuje projekt, a nie wdrożone API.

## Cel i stan obecny

`src/tools/tools.php` zawiera 42 funkcje globalne, a nie klasę. Composer ładuje go automatycznie przez `autoload.files`; funkcje są dostępne po dołączeniu autoloadera bez inicjalizacji. Plik miesza m.in. formatowanie, walidację, komunikaty, tekst i operacje na datach. Nowe API ma grupować implementacje tematycznie i poprawić nazwy. Plik `tools.php` pozostaje w obecnej lokalizacji jako warstwa zgodności, z oryginalnymi funkcjami delegującymi do klas. Nie jest potrzebne żadne `init()` ani zmiana konfiguracji Composera.

Zakres kompatybilności obejmuje dotychczasowe wywołania po załadowaniu pliku, również przez bezpośredni `require`, o ile dostępny jest autoloader klas. Bez autoloadera sama wydmuszka nie załaduje nowych klas — przed wdrożeniem trzeba sprawdzić, czy taki sposób użycia występuje w aplikacjach. Istniejących konsumentów zewnętrznych nie zinwentaryzowano.

## Proponowane API

Propozycja: publiczne metody statyczne w przestrzeni `braga\tools\tools`, zgodnie z obecną strukturą PSR-4 (`src/tools/`). Nazwy poniżej są propozycją do zatwierdzenia. W tabeli „stara funkcja” oznacza globalny adapter w `tools.php`. Nazwy metod opisują obecne zachowanie, nie stanowią obietnicy szerszego zakresu.

| Stara funkcja | Proponowana klasa i metoda | Uwagi |
|---|---|---|
| `groupCollection` | `CollectionGrouper::groupByMethod()` | Iterator, nazwa metody elementu i zachowane klucze. |
| `addMonth` | `DateCalculator::addMonths()` | Wejście to timestamp; docelowo format z konfiguracji `Formatter`. |
| `isEmail` | `EmailValidator::isValid()` | `filter_var`, bez zmiany reguł. |
| `formatText` | `Formatter::addLineBreaks()` | `nl2br`, nie escape HTML. |
| `formatHtmlText` | `Formatter::decodeHtmlEntities()` | Dekodowanie encji, nie sanityzacja HTML. |
| `formatBoolean` | `Formatter::formatBoolean()` | Zwraca polskie Tak/Nie. |
| `formatBytes` | `Formatter::formatBytes()` | Obsługuje jednostki do TiB. |
| `formatDate` | `Formatter::formatDate()` | Opcja Dzisiaj/Wczoraj. |
| `formatDateForRaport` | `Formatter::formatDateAsSpreadsheetText()` | Zwraca formułę tekstową Excela, nie formatuje daty. |
| `formatDateTime` | `Formatter::formatDateTime()` | Opcja Dzisiaj/Wczoraj. |
| `sizeFileFormat` | `Formatter::formatFileSize()` | Osobna metoda: jednostki tylko do GiB, wynik może różnić się od `formatBytes`. |
| `formatMonney` | `Formatter::formatMoney()` | Polski format; poprawiona literówka w nowym API. |
| `formatNrb` | `Formatter::formatNrb()` | Grupowanie znaków, bez walidacji. |
| `formatKodPocztowy` | `Formatter::formatPolishPostalCode()` | Istniejące obcinanie i wstawianie myślnika. |
| `getMonthName` | `Formatter::getPolishMonthName()` | Nazwy polskie, indeks 1–12. |
| `roundFloor` | `Formatter::roundFloor()` | Zachować również typ wyniku i zachowanie liczb ujemnych. |
| `getHashPass` | `LegacyPasswordHash::hash()` | Zachować historyczny hash i domyślny algorytm; nie rekomendować do nowych haseł. |
| `addAlert` | `MessageNotifier::alert()` | Logowanie i zapis komunikatu. |
| `addDebugInfo` | `MessageNotifier::debug()` | Tylko logowanie; serializacja obiektów i tablic. |
| `addMsg` | `MessageNotifier::info()` | Poziom notice i typ info. |
| `addSQLError` | `MessageNotifier::sqlError()` | Poziom emergency i typ SQL. |
| `addWarn` | `MessageNotifier::warning()` | Logowanie i zapis komunikatu. |
| `checkNIP` | `PolishIdentifierValidator::isValidNip()` | Istniejący algorytm i normalizacja. |
| `checkNrb` | `PolishIdentifierValidator::isValidNrb()` | Istniejący algorytm. |
| `CheckPESEL` | `PolishIdentifierValidator::isValidPesel()` | Istniejący algorytm sumy kontrolnej. |
| `checkREGON` | `PolishIdentifierValidator::isValidRegon()` | Istniejący algorytm. |
| `isLandingPhoneNumber` | `PolishPhoneValidator::isLandline()` | Poprawiona nazwa; historyczna lista prefiksów. |
| `isMobile` | `PolishPhoneValidator::isMobile()` | Historyczna lista prefiksów. |
| `getRandomString` | `RandomString::alphanumeric()` | Zachować `rand()` i alfabet. |
| `getRandomStringLetterOnly` | `RandomString::lowercaseLetters()` | Zachować `rand()` i alfabet. |
| `getRemoteIp` | `RequestInfo::getRemoteIp()` | Zachować obecną kolejność źródeł i wartość domyślną. |
| `cleanFullTextSearch` | `SearchTextCleaner::forFullTextSearch()` | Zachować bieżące wyrażenia regularne. |
| `cleanVariableForLikeParam` | `SearchTextCleaner::forLikeParameter()` | Usuwa `%` i pozostawia pierwszy fragment przed spacją. |
| `sortByLength` | `TextComparator::byLength()` | Komparator rosnący. |
| `reverseSortByLength` | `TextComparator::byLengthDescending()` | Komparator malejący. |
| `textToLines` | `TextLines::split()` | Zachować typy, wartości domyślne, BOM i obsługę pustych linii. |
| `cleanToNumbers` | `TextNormalizer::digitsOnly()` | Zachować obecną definicję cyfr z `\D`. |
| `plCharset` | `TextNormalizer::normalize()` | Zachować dokładne reguły zastępowania. |
| `toTag` | `TextNormalizer::toTag()` | Korzysta z normalizacji jak `plCharset`. |
| `getmicrotime` | `TimeUtils::getMicrotime()` | Zachować wynik w sekundach jako float. |
| `checkTime` | `TimeValidator::containsTime()` | `preg_match` zwraca 1, 0 lub false; wzorzec nie jest zakotwiczony. |
| `stripUrl` | `UrlNormalizer::withHttpScheme()` | Usuwa wystąpienia http/https i dodaje http; nie jest ogólną walidacją URL. |

Wszystkie operacje formatowania znajdują się w klasie `Formatter`. Włączono do niej również `roundFloor` zgodnie z pierwotnym przypisaniem do formattera, choć operacja zwraca liczbę, a nie tekst; jej nazwę i miejsce warto jeszcze ocenić po sprawdzeniu przypadków dla wartości ujemnych. Pozostałe klasy grupują operacje według odpowiedzialności.

## Istniejące klasy i zależności

- `Message` przechowuje i importuje komunikaty, natomiast funkcje `add*` dodatkowo logują i kodują tekst. Osobny `MessageNotifier` zachowuje te odpowiedzialności bez rozbudowy obiektu komunikatu. `addDebugInfo` nie zapisuje komunikatu, więc jego miejsce w tej klasie jest kompromisem; można wydzielić je do klasy logującej.
- `FileInfo` jest obiektem informacji o konkretnym pliku, a `formatBytes` i `sizeFileFormat` działają na dowolnej liczbie bajtów. Dlatego proponowany jest `Formatter`; `FileInfo` może z niego korzystać.
- `RequestUrl` obsługuje URL bieżącego żądania, a nie adres klienta ani dowolny URL. Nie należy dokładać do niego tych operacji tylko z powodu podobnej nazwy.
- `EmailAddress` reprezentuje adres i już korzysta z `isEmail`; po migracji powinien wywoływać `EmailValidator`. Obecna `Utils::isValidEDoreczeniaAddress()` jest metodą instancyjną odrębnej walidacji. Można ją w przyszłości przenieść do dedykowanego walidatora z zachowaniem zgodności, ale nie jest to konieczne dla tego zadania.
- Wywołania wewnętrzne do zmiany: `benchmark/Item.php` — `getmicrotime`; `tools/EmailAddress.php` — `isEmail`; `tools/FileInfo.php` — `plCharset`, `getRandomStringLetterOnly`, `formatBytes`; `tools/UploadFileManager.php` — `plCharset`. Zależność `toTag` od `plCharset` powinna zostać zastąpiona wywołaniem nowej metody. Testy funkcji globalnych należy pozostawić jako testy zgodności.

## Kontrakt zgodności

1. Każda funkcja zachowuje nazwę, kolejność i **nazwy parametrów** (argumenty nazwane), wartości domyślne, typy, referencje i typ zwracany zgodnie z oryginałem. Adapter jawnie przekazuje argumenty i zwraca wynik, o ile pierwotna funkcja go zwracała; funkcje bez wartości zwrotnej nie powinny dostać nowego kontraktu.
2. Implementację przenosimy bez jednoczesnego poprawiania algorytmów, błędów, wyjątków, ostrzeżeń, efektów ubocznych lub reguł typowania. W szczególności dodatkowe typy czy `declare(strict_types=1)` w nowym pliku mogą zmienić zachowanie; należy je rozpatrywać na podstawie testów, a nie dodawać mechanicznie.
3. Adaptery oznaczamy PHPDoc `@deprecated` ze wskazaniem odpowiednika. Sam PHPDoc nie emituje ostrzeżeń w runtime. Nie dodajemy automatycznych ostrzeżeń, które mogłyby zmienić działanie aplikacji.
4. Nie stosujemy `function_exists` jako domyślnego sposobu rozwiązywania kolizji: ukrywałby konflikt i zmieniał obecne zachowanie. Nie używamy `eval` ani dynamicznego generowania funkcji.
5. Usunięcie adapterów to osobna zmiana zrywająca zgodność. Wyszukiwanie wywołań tekstowych nie wykryje wszystkich użyć dynamicznych, callbacków i zewnętrznych aplikacji. Decyzję o usunięciu należy podjąć po inwentaryzacji konsumentów i migracji, zgodnie z przyjętą polityką wersjonowania.

## Ryzyka wymagające osobnych decyzji

- `getRemoteIp` ufa nagłówkowi `HTTP_X_FORWARDED_FOR`; klient może go podrobić, jeśli infrastruktura nie zapewnia zaufanego proxy. Refaktoryzacja nie powinna po cichu zmieniać wyniku, lecz nowe zastosowania wymagają odrębnego projektu zaufanych proxy.
- Generatory używają `rand()`, a `getHashPass` to pojedynczy hash. Nie są odpowiednim nowym API do generowania sekretów i przechowywania haseł; bezpieczne zamienniki wymagają osobnego projektu i migracji danych. Nazwa `LegacyPasswordHash` sygnalizuje ograniczenie.
- Walidacja numerów telefonów ma listy według stanu z 2020 r.; ich aktualizacja zmieniłaby wyniki. `checkTime` dopasowuje fragment i zwraca wynik `preg_match`, a nie zawsze bool. `checkNIP` i pozostałe algorytmy trzeba testować jako istniejące zachowanie, bez zakładania poprawności merytorycznej.
- `formatDateForRaport` tworzy formułę z wejścia; ewentualna zmiana sposobu eksportu lub zabezpieczenie danych to osobne zadanie. `formatText` i `formatHtmlText` nie zapewniają bezpieczeństwa HTML.
- `addMonth` obecnie korzysta z globalnej stałej formatu, strefy czasowej i zachowania `mktime`; `formatDate*` zależy od bieżącego czasu. Zachować graniczne przypadki i zależności środowiskowe.
- Podobne `formatBytes` i `sizeFileFormat` nie są równoważne dla większych jednostek. Nie scalać ich bez analizy.

## Kolejność i weryfikacja

1. Uzgodnić tabelę, w szczególności pozostały podział klas, nazwę `MessageNotifier` oraz umiejscowienie `roundFloor`, oraz zakres wsparcia bezpośredniego `require`.
2. Przed przeniesieniem uzupełnić testy charakteryzujące zachowanie grup funkcji, w tym przypadki brzegowe i efekty uboczne. Istniejące testy obejmują tylko część operacji; niektóre używają starej klasy PHPUnit i wymagają sprawdzenia uruchamialności w obecnym środowisku.
3. Przenosić grupami implementacje do klas, zachować adaptery w `tools.php` i przepiąć wewnętrzne wywołania na nowe API. Nie zmieniać jednocześnie zasad działania.
4. Uruchomić testy starych wywołań i nowych metod, w tym argumentów nazwanych, wartości domyślnych, typów wyników, callbacków komparatorów, efektów ubocznych komunikatów oraz załadowania przez Composer. Testy zgodności powinny porównywać wyniki z wcześniej utrwalonymi oczekiwaniami, a nie wyłącznie adapter z metodą, do której deleguje.
5. Udokumentować nowe API i oznaczenia deprecated; oddzielnie ustalić harmonogram i kryteria wycofania adapterów.

## Eliminacja zewnętrznych stałych — przyjęty kierunek

Zakres przeglądu: sześć repozytoriów workspace (`BragaTools`, `BragaDaoGenerator`, `BragaGrayLogger`, `BragaWidgets`, oba szablony) oraz wybrane kopie `vendor/braga` w szablonach i generatorze. Wyniki dotyczą dostępnych wersji; inne aplikacje, inne wersje pakietów, kod dynamiczny i już wygenerowane klasy wymagają oddzielnej inwentaryzacji. Stałe klasowe należące do bibliotek i stałe wbudowane PHP nie są celem tej zmiany.

### Konfiguracja formatu

Przyjęty kierunek: `Formatter` ma domyślne formaty daty `Y-m-d`, czasu `H:i:s` i daty z czasem `Y-m-d H:i:s`. Działa bez inicjalizacji; aplikacja z innymi potrzebami ustawia je na starcie. Proponowana sygnatura do uzgodnienia:

```php
Formatter::initDateFormat(
    dateFormat: 'Y-m-d',
    timeFormat: 'H:i:s',
    dateTimeFormat: 'Y-m-d H:i:s'
);
```

Trzy niezależne wartości zachowują możliwość ustawienia dowolnego separatora i formatu daty z czasem. Proponowane domyślne argumenty pozwalają ustawić wybrane formaty argumentami nazwanymi; każda inicjalizacja ustawia komplet wartości. Dostęp do konfiguracji zapewnią jawne metody `getDateFormat()`, `getTimeFormat()`, `getDateTimeFormat()` albo odpowiednie metody formatujące; wybór ostatecznego API wymaga uwzględnienia generatora. Inicjalizacja następuje po załadowaniu autoloadera, przed pierwszym użyciem. Stan jest współdzielony w procesie, dlatego testy i procesy długotrwałe muszą jawnie go inicjalizować lub resetować.

Ustalona konsekwencja: po przejściu kodu na `Formatter` stałe nie są automatycznie odczytywane. Aplikacja, która wcześniej miała inne wartości, otrzyma domyślne formaty, dopóki nie wywoła `initDateFormat()`; jest to akceptowana zmiana zachowania. Zachowanie adapterów funkcji dotyczy ich nazw i wywołań, lecz w tym zakresie nie gwarantuje poprzedniego formatu. Sama aktualizacja biblioteki nie usunie jednak zależności już wygenerowanego kodu aplikacji od stałych.

Istniejące `formatDate` i `formatDateTime` mają dziś na sztywno odpowiednio `Y-m-d` i `Y-m-d H:i:s`. Zmiana ich na konfigurowalne zmieniłaby wynik przy niestandardowej konfiguracji także dla ich adapterów; wymaga osobnej decyzji i testów. `formatDateForRaport` jedynie opakowuje wejście i nie powinno automatycznie zmieniać zachowania.

### Miejsca wymagające migracji formatów

| Komponent | Użycie | Projekt zmiany |
|---|---|---|
| BragaTools: `tools.php` | `addMonth()` używa `PHP_DATE_FORMAT` | Adapter deleguje do nowego API, które używa formatu `Formatter`; usunąć odczyt stałej. |
| BragaTools: `Retval::getAjax()` | `PHP_DATETIME_FORMAT` w atrybucie XML | Użyć konfiguracji `Formatter`, bez zmiany pozostałej struktury XML. |
| BragaTools: `tests/ToolsTest.php` | Definiuje `PHP_DATE_FORMAT` | Testować wartości domyślne i własną konfigurację bez definiowania stałej. |
| BragaDaoGenerator: `DAOFileGenerator` | Generuje użycia wszystkich trzech stałych w setterach DATE, TIME i DATETIME | Generować odwołania do nowego API; zachować dotychczasową obsługę `empty`, `strtotime` i `date`. Sprawdzić, że projekt docelowy ma zgodną wersję `braga/tools`: sam generator obecnie nie deklaruje go jako bezpośredniej zależności. |
| BragaProjectTemplate: `src/base/Retval.php` | Nadpisuje `getAjax()` i samodzielnie używa `PHP_DATETIME_FORMAT` | Zmienić także nadpisanie; sprawdzić możliwość ponownego użycia kodu rodzica bez zmiany efektów ubocznych. |
| Oba szablony: `setEnv.php` | Definiują trzy stałe | Po migracji pozostałego kodu usunąć je; konfiguracja domyślna nie wymaga wywołania init, niestandardowa wymaga jawnego init. |
| BragaDaoGenerator: `Doc/readme.doc` | Dokumentuje definicje trzech stałych | Zaktualizować wraz z migracją generatora. |
| Istniejące aplikacje i wygenerowane DAO | Mogą nadal odwoływać się bezpośrednio do stałych | Wyszukać, zmigrować lub bezpiecznie wygenerować ponownie; aktualizacja generatora nie zmienia istniejących plików. |

Przed usunięciem stałych z konkretnego projektu trzeba zaktualizować wersje zależności, sprawdzić jego kod i kod wygenerowany oraz przetestować uruchomienie bez stałych. Projekty można migrować niezależnie. Nie edytować kopii w `vendor`; aktualizować pakiety przez ich źródła i Composer. Starsze wersje bibliotek w `vendor` nadal wymagają stałych, niezależnie od zmian w lokalnych repozytoriach.

### Pozostałe znalezione stałe zewnętrzne

| Stałe | Użycia i wniosek |
|---|---|
| `DB_SCHEMA` | `BragaDaoGenerator` używa jej w proxy MySQL, PostgreSQL i Oracle; oba szablony także w `KeyStoreDAO` i `KeyStore`. Jest również ustawiana w skryptach generatora oraz szablonach. Usunięcie wymaga przeprojektowania dostępu do schematu i kodu generowanego. |
| `DB_NAME` | Proxy PostgreSQL generatora używa nazwy katalogu bazy; ustawiana w skryptach generatora. Powinna trafić do konfiguracji przekazywanej proxy. |
| `DB_CONNECTION_STRING`, `DB_USER`, `DB_PASS` | Definiowane przez skrypty generatora i szablon projektu; znaleziona starsza kopia `braga/db` w `BragaProjectTemplate/vendor` korzysta z nich w implementacjach MySQL, PostgreSQL i Oracle. Ich usunięcie wymaga analizy właściwych wersji `braga/db` i konfiguracji połączeń, nie tylko usunięcia `define()`. |

Skrypty generatora korzystają już z `ConfigReader`, a szablon REST przekazuje parametry połączenia do `ConnectionConfiguration`; są to punkty wyjścia do osobnego projektu, nie dowód, że wszystkie sterowniki i odbiorcy są już niezależni od stałych. `DB_SCHEMA` bywa też emitowana jako nazwa stałej do generowanego kodu — trzeba zbadać konfigurację generatora i projekty odbiorców. Nie ustalono bezpiecznej wartości domyślnej dla parametrów bazy: błędny schemat lub połączenie nie powinny być dobierane po cichu. Nie usuwać tych stałych w ramach samej migracji formattera bez osobnego projektu.

### Kolejność i testy

1. Ustalić sygnaturę trzech formatów, sposób udostępnienia ich generatorowi i zakres wpływu konfiguracji na istniejące `formatDate*`.
2. Wdrożyć oraz wydać `Formatter` i zmiany BragaTools; przetestować domyślne i niestandardowe formaty, `addMonth` oraz XML `Retval`, w tym przypadek z istniejącymi stałymi o innych wartościach — konfiguracja `Formatter` ma mieć pierwszeństwo.
3. Dostosować generator, przetestować generowany kod DATE/TIME/DATETIME po załadowaniu właściwej wersji biblioteki, w tym puste i niepoprawne dane. Dostosować nadpisanie `Retval` w szablonie.
4. Dla każdego projektu sprawdzić wygenerowany i ręczny kod, zależności Composer i formaty; dopiero potem usunąć stałe w tym projekcie i uruchomić testy bez nich.
5. Oddzielnie przeanalizować migrację `DB_*`, w tym wersje `braga/db`, proxy i generowany kod. Weryfikację zakończenia oprzeć na przeszukaniu źródeł, generatorów i projektów docelowych, a nie samych sześciu repozytoriów.
