# Analiza systemowa braga/db i generatora DAO — grudzień 2026

Status: analiza w toku, projekt do uzgodnienia. Dokument jest zapisem kolejnych tur; nie stanowi zgody na implementację.

**Aktualizacja po turze 2:** cache DAO ma być domyślnie włączony, z możliwością globalnego wyłączenia; lokalne sterowanie jest opcjonalne. Wstępny kierunek z sekcji 4 należy czytać z uwzględnieniem tej decyzji, a aktualną rekomendację podaje sekcja 8.

## Cele i założenia

- `foreach` na obiektach modelu bazy i minimum ręcznego mapowania SQL na DAO.
- Przetwarzanie dużych zbiorów, np. 100 000 rekordów, przy kontrolowanym zużyciu pamięci.
- Możliwość zmiany silnika bazy z możliwie małym wpływem na kod aplikacji.
- Zachowanie istniejących kontraktów `Collection` i `DAO` jako silna preferencja; zmiany są możliwe po uzgodnieniu. Wygenerowane klasy DAO można przegenerować.
- Wspólna tożsamość PHP dla tego samego PK nie jest wymagana przez autora; identyczność rekordów jest ustalana przez PK. Potencjalny wpływ obecnego współdzielenia stanu wymaga przeglądu.
- Dirty values są opcjonalnym tematem analizy, nie warunkiem pierwszej poprawki.

## Zakres i wiarygodność ustaleń

Przejrzano kod `C:\wwwroot\BragaDB`, `C:\wwwroot\BragaDaoGenerator`, kopię `braga/db` i DAO w Nagare oraz przykłady w BragaProjectTemplate i BragaRestApiProjectTemplate. Jest to przegląd wybranych miejsc, a nie audyt wszystkich aplikacji. Nagare ma w `composer.lock` `braga/db` 4.5.0 i generator 4.4.5, natomiast nagłówek analizowanego DAO wskazuje generator 4.0.14; należy ustalić faktyczny proces regeneracji i różnice wersji.

Ustalenia poniżej wynikają ze statycznego odczytu kodu. W dostępnym środowisku nie znaleziono wykonywalnego PHP, a WSL odmówił dostępu; nie wykonano jeszcze przykładu PHP, pomiaru pamięci ani testu transakcji na bazie. Wniosków o działaniu produkcyjnym nie należy przedstawiać jako wyników tych testów.

## 1. Obecne kontrakty i materializacja

`braga/db/src/DAO.php` wymaga statycznych `get()` i `getByDataSource(DataSource $db)` oraz instancyjnego `getKey()`. `Collection` przyjmuje `DataSource` i `DAO`, implementuje `Iterator` i `Countable`, wywołuje `getByDataSource()` przez obiekt prototypu, a klucz bierze z `getKey()`. `toArray()` zachowuje wszystkie obiekty w tablicy, indeksowane ich kluczem.

Wywoływana metoda jest statyczna. W aktualnie analizowanym wygenerowanym DAO korzysta z klasy przez `new static()`, ale nie czyta stanu prototypu ani go nie klonuje. Ustawienie `forUpdate` na prototypie przez `getAllByOperacjaBlikCashflow()` nie przenosi flagi na tworzony obiekt. Na trafieniu w cache obiekt zachowuje wcześniejszy stan.

Ważne dla kompatybilności: `Collection::rewind()` woła `DataSource::rewind()`, po czym przechodzi do pierwszego wiersza. W MySQL `rewind()` ponownie wykonuje statement: pierwsze `foreach` po `query()` również prowadzi do kolejnego wykonania zapytania. Ponowna iteracja może więc widzieć inne dane lub ponowić blokujące SELECT; to nie jest po prostu przewinięcie zapisanego zbioru.

Punkty kodu: `BragaDB/src/Collection.php:30`, `BragaDB/src/DAO.php:10`, `BragaDB/src/mysql/DB.php:37`, `Nagare/src/dao/PolisaD24DAO.php:154,924`.

## 2. Cache, świeżość i blokady

W wygenerowanym `PolisaD24DAO` `getByDataSource()` hydratuje tylko na braku PK w statycznym cache. Przy trafieniu dane bieżącego wiersza nie są kopiowane. Sam fakt, że SQL pobrał nowy wiersz lub go zablokował, nie zapewnia aktualności zwróconego obiektu. W `get($id)` trafienie w cache również pomija odczyt bazy.

`getForUpdate($id)` usuwa wcześniejszy obiekt bez flagi i wykonuje blokujący SELECT; istniejące referencje do usuniętego obiektu nadal istnieją. Jeśli jednak obiekt w cache ma `forUpdate = true`, metoda zwraca go bez SQL. MySQL `commit()` i `rollback()` nie unieważniają tej flagi ani statycznego cache. W kolejnej transakcji może to prowadzić do zwrócenia starych danych bez uzyskania nowej blokady.

Konkretny scenariusz: `Nagare/src/job/GenerujRaportBlikJob.php:29` pobiera raport przez `getForUpdate()`, zapisuje i zatwierdza transakcję; następnie w tym samym zadaniu rozpoczyna drugą transakcję i ponownie wywołuje `Raport::getForUpdate()` (`:46–52`). Przy zachowaniu obiektu w cache druga kontrola może wykonać się na starym obiekcie bez SELECT FOR UPDATE. To wniosek z kodu, jeszcze bez testu integracyjnego.

Flaga nie jest sama w sobie blokadą SQL. W aktualnym generowanym `update()` brak flagi powoduje logowanie, nie odmowę zapisu. Ponadto `FOR UPDATE` wymaga oceny w kontekście aktywnej transakcji, połączenia i konkretnego silnika; po commit lub rollback wcześniejsza blokada nie jest dowodem blokady w nowej transakcji.

Ręczne `PolisaD24::zablokowaneObiekty()` tworzy i hydratuje niezależne obiekty. To pozwala otrzymać wiersz z wyniku bieżącego zapytania, ale starszy wpis cache może nadal być zwracany przez inne metody. Ręczne metody innych klas również bezpośrednio korzystają z `getByDataSource()` lub same hydratują obiekty; wymagają przeglądu przy migracji.

W starszym `BragaProjectTemplate/src/dao/KeyStoreDAO.php` `get()` czyści cache po przekroczeniu 100 wpisów, a `getForUpdate()` usuwa wpis i wykonuje SQL bez opisanego wyżej skrótu po fladze. Ta wersja również używa statycznego cache w `getByDataSource()`. Nie można więc zakładać, że wszystkie aplikacje lub wersje generatora zachowują się identycznie; dodatkowo limit czyszczony w `get()` nie dowodzi ograniczenia liczby wpisów podczas samej iteracji przez `getByDataSource()`.

## 3. Pamięć: trzy oddzielne warstwy

1. Sterownik: `BragaDB/src/mysql/DB.php:290` jawnie włącza PDO buffered query. Rozmiar wyniku może wpływać na pamięć jeszcze przed materializacją DAO. Nie wyciągamy z tego automatycznych wniosków o PostgreSQL i Oracle — ich sterowniki i konfigurację trzeba zmierzyć osobno.
2. Materializacja: `Collection` trzyma prototyp i bieżący obiekt; tworzy lub pobiera DAO podczas iteracji. Aplikacja może dodatkowo zachować obiekty, a `toArray()` celowo utrzymuje cały zbiór.
3. Cache: w aktualnym DAO statyczna tablica przechowuje silne referencje do materializowanych obiektów. Iteracja po unikalnych PK może więc pozostawić 100 000 DAO w pamięci procesu po zakończeniu pętli.

Usunięcie cache rozwiązuje wyłącznie warstwę 3. Nie ogranicza bufora PDO ani danych zachowanych przez aplikację. Tryb niebuforowany może utrudnić dodatkowe zapytania w trakcie iteracji na tym samym połączeniu; obecny MySQL `query()` dodatkowo wykonuje `SELECT FOUND_ROWS()` i `count()` bazuje na tej wartości. Należy zmierzyć oraz zaprojektować `count()`, rewind, przerwanie iteracji, ponowne zapytania i blokady razem, a nie tylko zmienić parametr PDO.

## 4. Warianty do dalszej oceny

### A. Bez zmiany kontraktu: zmienić generowane statyczne fabryki

Generator może tworzyć nowe DAO z wiersza i nie zapisywać ich w statycznym cache. Dotychczasowy `Collection` nadal zadziała i zwykła iteracja nie będzie utrzymywać każdego obiektu w cache. Można analogicznie zmienić `get($id)` i `getForUpdate()`. Konsekwencja: zmienia się widoczność niezapisanych zmian między różnymi referencjami i liczba zapytań; należy sprawdzić insert oraz `updateFactoryIndex()`, aby nie przywracały trwałego cache inną drogą.

Ograniczenie: istniejący statyczny kontrakt nie przekazuje stanu prototypu. Sama zmiana `getByDataSource()` nie rozróżni kolekcji zwykłej i `FOR UPDATE` ani nie przeniesie flagi. Potrzebny jest dodatkowy mechanizm poza tą statyczną sygnaturą.

### B. Opcjonalna instancyjna materializacja dla nowego DAO

Zachować interfejs `DAO` i publiczny konstruktor `Collection`; rozszerzyć zachowanie `Collection`, aby rozpoznawało osobny opcjonalny interfejs/metodę materializacji. Nowy generator dostarcza metodę instancyjną, która może odczytać politykę prototypu i utworzyć obiekt ze świeżych danych. Stare DAO zostają na istniejącej ścieżce statycznej. To dodatkowy kontrakt, lecz bez zmiany wymagań obecnego `DAO`; semantyka starego DAO pozostaje stara aż do migracji.

### C. Klonowanie prototypu

Opcjonalna metoda może klonować prototyp i hydratować klon. Przekazuje to flagi lub konfigurację, lecz również inne pola, referencje i skutki `__clone()`. Trzeba ustalić, czy prototyp jest zawsze czysty, i zresetować stan rekordu. Alternatywa: stworzyć nową instancję właściwej klasy oraz jawnie przekazać tylko kontekst. Żaden wariant nie zwalnia z oddzielnego rozwiązania cache i cyklu transakcji.

### D. Cache selektywny lub ograniczony

Można zachować cache dla wybranych ścieżek, ograniczyć go rozmiarem lub stosować go w zakresie transakcji. Każdy wariant wymaga jawnego określenia świeżości, unieważniania oraz zachowania niezapisanych zmian. Limit zmniejsza retencję, ale sam nie gwarantuje aktualności. Słabe referencje wymagają także oceny zachowania obiektów nadal trzymanych przez aplikację i nie naprawiają flagi blokady.

### Wstępny kierunek, jeszcze bez decyzji

Pierwotnie rozważano jako wariant bazowy tworzenie niezależnych obiektów bez długowiecznego cache. Po odpowiedzi autora nie jest to domyślna rekomendacja: cache ma pozostać domyślnie włączony. Nadal warto zbadać opcjonalną instancyjną materializację prototypu z zachowaniem obecnego `DAO` i sposobu tworzenia `Collection`. Dla odczytu do aktualizacji wymagane jest rzeczywiste zapytanie w bieżącej transakcji; oznaczenie obiektu musi odzwierciedlać cykl transakcji. Dla zgodności starych wygenerowanych klas potrzebna jest ścieżka przejściowa i jawne ograniczenie jej gwarancji.

Należy rozważyć semantykę istniejących starych referencji: odczyt nowego obiektu nie odświeży automatycznie wcześniej pobranego obiektu; taki obiekt może zawierać niezapisane zmiany. Porównanie po PK nie rozwiązuje konfliktów zapisu.

## 5. Dirty values — opcjonalnie

Rozróżnić wartość pierwotną obiektu (po odczycie lub zapisaniu według uzgodnionej semantyki), wartość bieżącą i listę różnic. Wartość pierwotna jest migawką, nie gwarancją aktualnego stanu bazy, ponieważ inna transakcja może ją zmienić.

Do porównania: pełny snapshot przy hydratacji; zapisywanie wartości przed pierwszą zmianą; porównywanie bieżących pól z oryginałem na żądanie. Pierwszy wariant może kosztować dużo pamięci dla szerokich wierszy, drugi zależy od przechwycenia wszystkich zmian, trzeci również potrzebuje wartości referencyjnych. Koszt trzeba zmierzyć na reprezentatywnych danych, a nie zakładać liczby bajtów.

Istotne: `setAllFromDB()` wywołuje settery; niektóre klasy biznesowe je nadpisują, np. `Nagare/src/obj/PozycjaBlikCashflow.php:17`. Mechanizm oparty wyłącznie na kodzie wygenerowanych setterów może nie zauważyć takich zmian; bezpośredni zapis do pól przez klasy potomne również go omija. Trzeba przemyśleć normalizację typów, `null`, wartość przywróconą do pierwotnej, nowe obiekty, zmianę PK, pola generowane przez DB oraz reset po zapisie, commicie i rollbacku. `UPDATE` całego wiersza i częściowy `UPDATE` to osobna decyzja; dirty tracking sam nie rozwiązuje współbieżności.

## 6. Plan dalszych prac i weryfikacji

- Sporządzić macierz scenariuszy: zwykły odczyt, drugi odczyt, cache z niezapisanymi zmianami, `FOR UPDATE`, zapis, commit, rollback i ponowna transakcja; opisać oczekiwane dane i referencje.
- Rozszerzyć przegląd aplikacji o konkretne przepływy zależne od współdzielonego obiektu, ręczne DAO, nadpisy setterów, dostęp do pól oraz użycie `count()`, ponownej iteracji i zagnieżdżonych zapytań. Wyszukiwanie tekstowe nie dowiedzie braku zależności.
- Przygotować mały powtarzalny przykład wykorzystujący rzeczywiste DAO i `Collection` ze źródłem testowym; uruchomić po uzyskaniu dostępnego PHP. Oddzielić wynik testu od przewidywań.
- Na rzeczywistym MySQL, w odizolowanej bazie testowej i dwóch niezależnych połączeniach sprawdzić blokowanie, timeout/czekanie, commit, rollback, dane zmienione między transakcjami i faktyczne wykonanie SQL. Testować również dwa kolejne odczyty do aktualizacji w tym samym procesie. Następnie zaplanować odpowiedniki dla wspieranych silników.
- Zmierzyć szczyt pamięci PHP i pamięć procesu dla 100 tys. rekordów: sam bufor sterownika, iteracja z cache, bez cache, kolekcja zachowana przez aplikację, `toArray()`, a następnie opcjonalnie dirty values. Pomiary w osobnych procesach i przy znanych rozmiarach danych; osobno czas i liczba zapytań.
- Przedstawić macierz kompatybilności wersji frameworka, generatora i wygenerowanych klas oraz projekt testów regeneracji. Nie edytować wygenerowanego DAO jako docelowej poprawki.

## 7. Pytania do uzgodnienia — tura 1

1. Dla zwykłego `get($id)` czy preferowana jest świeża migawka z zapytania przy każdym wywołaniu, nawet kosztem większej liczby zapytań, czy dopuszczalny jest jawny tryb cache o ograniczonym czasie życia? Świeżość wyniku nadal zależy od izolacji transakcji bazy.
2. Jeśli dwa niezależne obiekty tego samego PK mają różne niezapisane zmiany, czy pierwszy zakres prac ma zachować obecny pełny `UPDATE` z ryzykiem nadpisania innych pól, czy uwzględnić wykrywanie konfliktu jako wymaganie projektu? Częściowy `UPDATE` i blokady to odrębne mechanizmy.

Odpowiedzi: (1) cache domyślnie włączony; globalne wyłączenie wymagane, lokalne nice to have. MySQL jest pierwszym analizowanym silnikiem; pozostałe będą dostosowywane później. (2) Wykrywanie konfliktów nie wchodzi obecnie do zakresu; przy wyłączonym cache programista odpowiada za niezależne obiekty i sprzeczne zmiany.

## 8. Tura 2 — polityka cache i konfiguracja MySQL

### Co wiemy o połączeniu

`ConnectionConfiguration` przyjmuje DSN, użytkownika, hasło i opcjonalne polecenie inicjalizujące; nie udostępnia ogólnej tablicy opcji PDO. Nagare konfiguruje `SET NAMES 'utf8mb4' COLLATE 'utf8mb4_polish_ci'` (`Nagare/src/config/setEnv.php:36`). Nie analizowano ani nie zapisywano wartości poświadczeń.

`mysql/DB.php:277–291` tworzy obiekt PDO ze wskazanym poleceniem inicjalizującym, ustawia tryb wyjątków i jawnie włącza buforowanie wyników. Kod próbuje też ustawić `PDO::ATTR_PERSISTENT` po skonstruowaniu PDO; nie stwierdzono, czy to rzeczywiście daje trwałe połączenie w używanym środowisku. To trzeba zweryfikować osobno, bez przyjmowania samej obecności wywołania za dowód. `DB` ma statyczny obiekt połączenia i statyczną flagę transakcji: wiele instancji `DB` korzysta z tego samego uchwytu w tym kontekście PHP. Zmiana zapisanej konfiguracji nie resetuje jawnie już utworzonego uchwytu.

Nie należy utożsamiać cache DAO z buforem wyników PDO, cache serwera MySQL ani trwałością połączenia. Wyłączenie cache DAO wymusza wykonanie ścieżki odczytu, ale wynik zwykłego SELECT zależy m.in. od izolacji, momentu utworzenia migawki, ustawień transakcji i tego, czy odczyt jest blokujący. Nie obiecujemy, że ponowny SELECT w każdej aktywnej transakcji zobaczy ostatni commit innej sesji.

### Proponowana semantyka globalnego przełącznika

Domyślnie włączony; wyłączenie obejmuje wszystkie **nowo wygenerowane lub przegenerowane** klasy korzystające ze wspólnej polityki. Publiczne API i miejsce konfiguracji pozostają do uzgodnienia; szkic w rodzaju `DaoCache::disable()` jest jedynie ilustracją. Starsze DAO z własnym statycznym cache nie zaczną respektować przełącznika bez regeneracji lub jawnej migracji.

Przy wyłączonym cache:

| Operacja | Proponowane zachowanie |
| --- | --- |
| `get($id)` | Nie korzysta z wpisu DAO ani go nie tworzy; wykonuje SELECT i tworzy obiekt. `get()` bez ID nadal tworzy pusty obiekt bez SELECT. |
| `getByDataSource($db)` | Hydratuje nowy obiekt z bieżącego wiersza, bez kolejnego SELECT na rekord i bez wpisu cache. Zapytanie kolekcji już dostarczyło wiersz. |
| `getForUpdate($id)` | Wykonuje blokujący SELECT w odpowiedniej transakcji, tworzy obiekt z wyniku i nie wpisuje go do trwałego cache. |
| `INSERT` | Nie rejestruje nowego obiektu w cache; trzeba objąć też obecne `updateFactoryIndex()`. |
| `UPDATE` / `DELETE` | Nadal wykonują operację bazy; nie mogą przywracać wpisu cache. Odpowiedzialność za niezależne obiekty i ich zmiany spoczywa na programiście. |
| Kolekcja | Każdy wiersz daje obiekt bez zachowania w statycznym cache, o ile nie zatrzyma go kod aplikacji. Flaga `forUpdate` wymaga przekazania kontekstu odczytu osobnym mechanizmem. |

Przy włączonym cache zwykły `get($id)` zachowuje obecne oszczędzanie zapytań. Również kolekcja może pozostawiać obiekty w cache, zatem przetwarzanie 100 tys. rekordów z domyślną polityką nadal może zużywać dużą ilość pamięci. Globalne wyłączenie cache to narzędzie do tych przebiegów, ale nie usuwa bufora PDO. W kolejnej turze należy ocenić, czy lokalne wyłączenie dla jednej kolekcji byłoby wystarczająco wartościowe mimo statusu nice to have.

Warianty przełączania w trakcie działania:

- **A — wymagać ustawienia na początku żądania/zadania.** Najłatwiejsze do zrozumienia; należy zdecydować, co robić przy próbie zmiany po pierwszym odczycie. Dla procesów obsługujących wiele zadań potrzebny jawny reset granicy pracy.
- **B — dopuszczać zmianę i unieważniać poprzednie wpisy przez generację/epokę.** Każda zmiana polityki zwiększa numer epoki; DAO ignorują wpisy z poprzedniej epoki i zwalniają je przy dostępie. Aby faktycznie szybko zwolnić pamięć wszystkich klas, potrzebny jest wspólny rejestr cache albo inny mechanizm aktywnego czyszczenia; samo podniesienie epoki nie zwalnia referencji. Stare referencje aplikacji pozostają.
- **C — scentralizować cache nowych wygenerowanych DAO.** Centralna polityka i natychmiastowe czyszczenie w jednym miejscu są prostsze w użyciu, ale jest to większa zmiana generatora oraz zachowania insert/delete/PK, z potencjalnym wpływem na klasy potomne korzystające z chronionego `$instance`.

Rekomendacja do rozważenia: wspólna kontrola polityki w `braga/db`, przechowywanie i unieważnianie zdefiniowane jawnie, a wygenerowane klasy podporządkowane tej polityce we wszystkich ścieżkach. Trzeba ustalić granicę życia przełącznika i wpisów dla zwykłego żądania, CLI i długotrwałego workera; nie zakładać, że każde zadanie to nowy proces PHP. Samo statyczne ustawienie nie izoluje współbieżnych zadań w tym samym procesie.

### `FOR UPDATE`, gdy cache jest włączony

To szczególny przypadek niezależny od zwykłego `get()`: blokujący odczyt musi wykonać SQL w aktywnej transakcji, również gdy obiekt jest już w cache lub był oznaczony w poprzedniej transakcji. Dane zwrócone aplikacji powinny pochodzić z wiersza po tym odczycie. Ponieważ tożsamość PHP nie jest wymagana i wykrywanie konfliktów nie jest teraz wymaganiem, wstępnie rekomendowany jest nowy obiekt zamiast cichego nadpisania niezapisanych zmian istniejącej referencji.

Pozostaje decyzja o starym wpisie zwykłego cache: pozostawienie go pozwala na późniejszy odczyt nieaktualnych danych; zastąpienie lub usunięcie zmieni wynik kolejnego `get()`, ale nie zmieni obiektów już zachowanych przez aplikację. Także po rollbacku lub commit trzeba zdefiniować unieważnienie wpisów i ważności flagi — pole bool samo nie identyfikuje połączenia ani transakcji. Nie zakładamy automatycznego odtworzenia stanu obiektów PHP po rollbacku.

Przy włączonym cache zwykłe odczyty mogą zachowywać stare dane z założenia; odczyt do aktualizacji ma silniejszy wymóg. Dla wygenerowanych kolekcji dodatkowo należy uwzględnić, że obecne `query()` i `Collection::rewind()` wykonują SELECT dwa razy: moment blokowania i moment pobrania wiersza oraz `count()` trzeba sprawdzić w integracji.

### Dodatkowe testy tej decyzji

- Domyślny cache: dwa `get(id)` i liczba SELECT; bez cache: dwa SELECT; `getByDataSource()` bez dodatkowego SELECT na wiersz.
- Wyłączenie po wcześniejszym zapełnieniu cache, ponowne włączenie, pamięć i obserwacja istniejących referencji; również INSERT, UPDATE, DELETE oraz złożone PK.
- Nowe i stare wygenerowane DAO w tej samej aplikacji: wykazać, które klasy respektują przełącznik. Przetestować inicjalizację każdego zadania workera i reset po wyjątkach.
- MySQL: sprawdzić efektywny tryb buforowania, autocommit, izolację, wersję sterownika i serwera, działanie inicjalizacji oraz rzeczywiste zachowanie ustawienia persistent w testowym środowisku; nie ujawniać poświadczeń.
- W dwóch sesjach porównać zwykły SELECT i SELECT FOR UPDATE przed zmianą oraz po commit i rollback, przy obu ustawieniach cache. Warunki i oczekiwania odnieść do faktycznego poziomu izolacji.

### Pytania do uzgodnienia — tura 2

1. Czy globalny przełącznik ma być ustawiany raz na początku żądania lub zadania, czy przewidujesz wyłączanie i ponowne włączanie cache w trakcie jego wykonywania?
2. Gdy `FOR UPDATE` pobierze nowy obiekt dla PK obecnego w cache, czy kolejny zwykły `get(id)` powinien dostać ten nowy obiekt/dane, czy ma najpierw wykonać kolejny SELECT? W obu przypadkach wcześniejsze referencje w kodzie pozostają niezależne.

## 9. Tura 3 — przełączanie cache i projekt `FOR UPDATE`

### Uzgodnione wymagania cache

Globalne wyłączenie może nastąpić w dowolnym momencie. Zalecane użycie to początek żądania, przed `DB::startTransaction()`, ale programista może wybrać inny moment i bierze pod uwagę konsekwencje. Od momentu wyłączenia DAO nie odczytują wpisów istniejących w `$instance` ani nie dodają nowych obiektów do cache. Dotyczy to również `getByDataSource()` oraz rejestracji po `INSERT`. Wcześniej zwrócone obiekty zachowują swój stan i referencje w kodzie aplikacji.

To wymaganie nie przesądza jeszcze, czy istniejące wpisy mają być fizycznie usuwane, czy tylko pomijane, ani co nastąpi po ponownym włączeniu. Samo pomijanie nie zwalnia pamięci zajętej przez silne referencje. Wstępna rekomendacja to unieważnić stare wpisy przy zmianie trybu i nie przywracać ich po ponownym włączeniu; jeśli celem jest natychmiastowe zwolnienie pamięci, potrzebne jest fizyczne usunięcie referencji. Zmiana trybu nie może zmieniać już posiadanych obiektów. Szczegóły wymagają decyzji użytkownika.

### Jak PHP traktuje wcześniejsze przypisania

Załóżmy, że `$a = Polisa::get(1); $b = $a;`. Zmienne `$a` i `$b` wskazują ten sam obiekt. Zmiana pól tego obiektu jest widoczna przez obie zmienne. Jeśli jednak cache pod kluczem `1` zostanie zastąpiony **nowym** obiektem, `$a` i `$b` nadal wskazują stary obiekt; jedynie późniejsze pobranie z cache zobaczy nowy. `unset` wpisu cache również nie zmienia istniejących zmiennych i nie usuwa obiektu, dopóki ktoś go trzyma.

To wyjaśnia sedno wyboru: zachowanie aktualności wcześniejszych referencji wymaga zmiany tego samego obiektu albo wprowadzenia pośrednictwa we wszystkich odczytach pól. Samo podmienienie elementu tablicy `$instance` nie zaktualizuje dawnych referencji.

### Warianty `FOR UPDATE` przy włączonym cache

**A. Odświeżenie obiektu w miejscu.** Po poprawnym SELECT FOR UPDATE hydratować istniejący obiekt z wiersza, ustawić ważne w bieżącej transakcji oznaczenie i zwrócić ten sam obiekt. Wszystkie referencje do niego zobaczą nowe pola. Zysk: intuicyjne współdzielenie stanu i brak dwóch instancji z tego samego wpisu cache. Koszt: wszystkie niezapisane zmiany tego obiektu zostaną zastąpione wartościami odczytanymi z bazy; hydratacja przez settery może wywoływać logikę lub efekty uboczne. Pola i referencje z klas potomnych, których `setAllFromDB` nie resetuje, mogą pozostać nieaktualne. Brak lub błąd zapytania nie może częściowo zmienić obiektu; trzeba rozważyć awarię w trakcie mapowania. Po wyłączeniu cache lub wcześniejszej podmianie mogą już istnieć inne obiekty tego PK i ich wariant A nie zaktualizuje.

**B. Nowy obiekt i zastąpienie wpisu cache.** Wykonać SELECT FOR UPDATE, utworzyć obiekt z wiersza i podmienić wpis po udanej hydratacji. Kolejny `get(id)` otrzyma nowy obiekt; stare `$a` i `$b` zachowają pierwotną migawkę i niezapisane zmiany. Zysk: brak cichego niszczenia starego obiektu, prostszy przebieg przy błędzie mapowania. Koszt: jednocześnie istnieją różne stany tego samego PK, a późniejszy zapis starego obiektu może nadpisać zmiany. To już jest możliwe w obecnym `getForUpdate()`, gdy cache zawiera obiekt bez flagi. Dodatkowo po rollbacku lub commit wpis nowego obiektu może zawierać stan nieważny lub nieaktualny; potrzebna polityka końca transakcji.

**C. Wspólny kontener stanu lub proxy.** Wszystkie instancje tego samego PK odczytują dane poprzez wspólny obiekt stanu, który można odświeżyć. Może zaktualizować referencje mimo wielu fasad, o ile wszystkie obiekty rzeczywiście współdzielą właściwy kontener. Jednak obecne DAO i klasy potomne mają pola oraz bezpośrednio je odczytują i zapisują; migracja wymagałaby dużych zmian generowanych klas i być może ręcznych klas aplikacji. Problem utraty niezapisanych zmian pozostaje. Po wyłączeniu cache trzeba określić, czy nowe obiekty dalej współdzielą stan. Nie rekomendujemy jako pierwszego kroku.

**D. Wybór jawny przez API.** Domyślna polityka A lub B, dodatkowa metoda jawnie odświeżająca istniejący obiekt albo pobierająca nowy. Dzięki temu kod biznesowy może ujawnić zamiar, ale API i dokumentacja są bardziej rozbudowane. Sama dodatkowa metoda nie rozwiązuje tego, co ma robić dotychczasowe `getForUpdate()`.

### Wstępna rekomendacja do dyskusji

Preferować **B jako domyślną semantykę**: wykonać blokujący odczyt, hydratować nowy obiekt, po sukcesie zastąpić wpis cache, a stare obiekty pozostawić bez zmian. Jest zgodna z przyjętym założeniem, że tożsamość PHP nie jest kontraktem, i nie usuwa po cichu niezapisanych zmian. Kosztem jest możliwość użycia starej migawki, dlatego należy ją wyraźnie udokumentować i zapewnić, by dawne obiekty nie twierdziły, że mają ważną blokadę po zakończeniu transakcji. Opcjonalne jawne odświeżenie istniejącego obiektu można rozważyć później; musi ostrzegać w kontrakcie, że zastępuje niezapisane pola.

Rekomendacja nie usuwa problemów pełnego UPDATE ani nie zapobiega konfliktom — te zgodnie z odpowiedzią użytkownika nie są teraz wymaganiem. Również wariant A nie daje gwarancji odświeżenia wszystkich obiektów tego samego PK po wyłączeniu cache, po wcześniejszej podmianie lub przy ręcznej materializacji.

### Cykl transakcji i użycie flagi

Flaga blokady musi odnosić się do aktywnej transakcji oraz właściwego połączenia. Możliwy projekt to token/generacja transakcji generowana przy udanym `startTransaction()`, sprawdzana przy `isForUpdate()` i ewentualnie przy zapisie; token traci ważność po końcu lub niepewnym wyniku transakcji. W szczególności rollback nie przywraca automatycznie pól w istniejących obiektach PHP. Zachowanie `update()` — dziś loguje przy braku flagi — trzeba uzgodnić osobno; automatyczna odmowa zapisu zmieniałaby zachowanie aplikacji.

Wersja z tokenem wymaga dokładnego projektu awarii commit/rollback, utraty lub wymiany połączenia, zagnieżdżonych wywołań `startTransaction()` (obecnie kolejne wywołanie przy aktywnej transakcji jest pomijane), ręcznego SQL i operacji poza API frameworka. Odczyt `FOR UPDATE` bez jawnej transakcji nie może być uznany za trwałe oznaczenie blokady; zachowanie API w takim przypadku pozostaje do uzgodnienia.

Nie wystarczy wymienić cache przy `FOR UPDATE`: kolekcje, metody ręcznie wykonujące SQL, zwykłe `get()` po zmianach w bazie oraz commit/rollback mogą tworzyć rozbieżności. Plan musi objąć także to, czy wpisy w cache po rollbacku są unieważniane i jak zwalniane są referencje do nieaktualnych obiektów.

### Testy do dopisania

- `$a = get(id); $b = $a; $c = getForUpdate(id)` dla wcześniej zmienionego `$a`: sprawdzić dane i identyczność `$a`, `$b`, `$c`, wpis cache i brak niezamierzonego nadpisania zmian; osobno przy braku zmian i przy błędzie SQL/mapowania.
- Poprzedni obiekt z flagą po commit i rollback, transakcja kolejna, wyłączenie i włączenie cache, ręcznie utworzony DAO oraz relacje z klasą potomną posiadającą dodatkowy stan.
- Dwie rzeczywiste sesje MySQL potwierdzające wykonanie SELECT FOR UPDATE i utrzymywanie blokady do końca transakcji. Symulacja referencji PHP nie dowodzi blokady.

## 10. Tura 4 — krytyczna analiza zasady „najpierw blokada, potem zmiana”

Użytkownik proponuje zasadę: istniejący rekord odczytany zwykłym `get()` służy do odczytu; zamiar modyfikacji powinien zaczynać się od `FOR UPDATE`, a zmiany dokonane przed nim są wbrew tej logice. Użytkownik skłania się do „zastąpienia”, ale znaczenie wymaga doprecyzowania: **zastąpienie danych w tym samym obiekcie** aktualizuje wcześniejsze referencje; **zastąpienie obiektu w cache** nie aktualizuje wcześniejszych referencji. Dalsza rekomendacja przedstawia oba przypadki, bez przypisywania decyzji użytkownikowi.

Uzgodniono również, że po ponownym włączeniu globalnego cache poprzednie wpisy nie mają wracać. Przy istniejących rozproszonych statycznych tablicach trzeba zaprojektować fizyczne czyszczenie lub zapewnić, by dawne wpisy nigdy ponownie nie były dostępne; samo pomijanie nie zwalnia pamięci. Zmiana trybu nie modyfikuje dawnych obiektów trzymanych przez aplikację.

### Co daje zaproponowana zasada

Jest spójna dla istniejącego rekordu: w aktywnej transakcji odczytać bieżący wiersz z blokadą, dopiero potem podjąć decyzję i ustawić pola, zapisać, zakończyć transakcję. Nie wymaga wykrywania konfliktów między dowolnymi odłączonymi kopiami, co pozostaje poza zakresem. Nowy obiekt bez rekordu w bazie jest odrębnym przypadkiem: naturalnie trzeba ustawić pola przed `INSERT`; nie można uprzednio zablokować nieistniejącego rekordu przez jego PK w taki sam sposób.

Krytyczne doprecyzowanie: **setter bez wcześniejszego FOR UPDATE jest obecnie technicznie dozwolony**. Wygenerowany `update()` tylko loguje brak flagi i mimo to wykonuje UPDATE. Dlatego traktowanie takich zmian jako błędu wymaga nowej zasady użycia i migracji; nie jest to gwarancja obecnego frameworka. Bez sprawdzenia istniejących przepływów ciche skasowanie takich zmian podczas odświeżenia jest zmianą zachowania. W Nagare `SynchronizacjaD24Service` pobiera istniejący stan przez `pobierzStan()` i następnie go modyfikuje; należy sprawdzić pełny kontekst wywołania i blokowania przed kwalifikacją tego przepływu. Wyniki wyszukiwania nie stanowią audytu wszystkich aplikacji.

### Kluczowy przypadek: drugie `FOR UPDATE` w tej samej transakcji

1. Rozpoczynamy transakcję, `getForUpdate(1)` zwraca obiekt.
2. `setStatus('NOWY')` zmienia go w pamięci, ale jeszcze nie wykonano `save()`.
3. Inna metoda wywołuje `getForUpdate(1)` dla tego samego PK w tej samej transakcji.

Bezwarunkowe ponowne odświeżenie z bazy skasuje `'NOWY'` również wtedy, gdy programista wykonał wszystko zgodnie z nową zasadą. To nie jest konflikt zmian sprzed blokady. Dlatego wcześniejsze ogólne zalecenie „zawsze ponowić SQL i zmaterializować świeży obiekt” jest zbyt uproszczone.

Możliwa polityka dla cache włączonego: przy pierwszym pobraniu w danej transakcji zawsze wykonać SQL i odświeżyć wybrany obiekt; przy kolejnym pobraniu **tego samego obiektu** oznaczonego ważnym tokenem tej samej transakcji i połączenia zwrócić go bez ponownego odświeżenia. Opcjonalne ponowne SQL bez hydratacji to inna semantyka i wymaga oceny; nie powinno być domyślnym sposobem odzyskiwania stanu obiektu. Optymalizacja jest dopuszczalna tylko, gdy framework potrafi wiarygodnie wykazać ciągłość blokady; nie wystarcza `forUpdate = true`. Obejmuje to commit/rollback, utratę połączenia, niepewny wynik operacji, operacje poza kontrolą frameworka oraz przypadki, w których transakcję lub blokadę zakończył sam serwer. Jeśli pewności brak, framework nie powinien twierdzić, że blokada nadal istnieje.

Gdy cache jest wyłączony, kolejne `getForUpdate(id)` mogą dać odrębne obiekty i nowy SELECT; zgodnie z decyzją użytkownika programista odpowiada za ich niezależne zmiany. Także przy cache włączonym ręczne metody omijające politykę cache mogą utworzyć inny obiekt i nie powinny być traktowane jako automatycznie zsynchronizowane.

### Co się dzieje na granicy transakcji

- Pierwszy `FOR UPDATE` w nowej transakcji zawsze musi ponownie uzyskać blokadę, także gdy obiekt ma historyczną flagę.
- Przy commit: blokada wygasa; obiekt może pozostać w pamięci, ale nie powinien twierdzić, że nadal posiada blokadę. Cache zwykłego odczytu może zawierać migawkę; gwarancja aktualności po zmianie przez inną sesję jest osobną polityką.
- Przy rollback: PHP nie cofa obiektów. Obiekt oraz wpis cache mogą zawierać zmiany, których baza nie zatwierdziła. Unieważnienie wpisów dotyczących transakcji powoduje następny SELECT, ale nie zmienia wcześniejszych referencji; ich ponowny zapis wymaga nowego pobrania do aktualizacji. Decyzja o czyszczeniu wszystkich wpisów albo tylko dotkniętych rekordów wymaga uwzględnienia istniejących przepływów i kosztu.
- `isForUpdate()` powinno sprawdzać bieżącą ważność, a nie historyczny bool. Token frameworka nie jest sam w sobie dowodem stanu serwera po operacjach wykonanych poza frameworkiem. `DELETE`, błędy transakcyjne, reconnect i niektóre operacje SQL wymagają osobnego sprawdzenia zachowania na docelowym MySQL.
- Nie wystarczy utrzymywać transakcję przy `FOR UPDATE`: decyzje dotyczące danych powinny być podejmowane po odczycie z blokadą. Wartość odczytana przed blokadą mogła się zmienić w innej sesji.

### Odświeżanie obiektu w miejscu — konsekwencje techniczne

Przy pierwszym blokującym odczycie tej transakcji można odświeżyć istniejący obiekt w `$instance`, jeśli jego stan ma zostać zastąpiony danymi z wyniku; wcześniejsze `$a = $dao` zobaczą nowe pola. Zwrócony obiekt będzie tym samym uchwytem. Jednak ta gwarancja dotyczy tylko referencji do konkretnego obiektu w cache, nie wszystkich obiektów o tym samym PK. Mogły powstać przy wyłączonym cache, z ręcznego kodu albo przed wcześniejszą podmianą.

`setAllFromDB()` wywołuje publiczne settery, w tym nadpisania klas biznesowych. W Nagare `OperacjaBlikCashflow::setIdPozycjiBledu()` może zgłosić wyjątek. Odświeżanie pól kolejno może więc zostawić istniejący obiekt częściowo zmieniony, jeśli hydratacja się nie powiedzie. Możliwy wariant: najpierw przygotować i zweryfikować nowy obiekt, a dopiero później skopiować stan wygenerowanych pól do istniejącego; nadal trzeba rozważyć pola potomne, referencje, `__clone`, konwersje i gwarancję, że zastosowanie zmiany nie wykona zawodnej logiki. To hipoteza projektowa do prototypu, nie gotowa gwarancja atomowości.

Przy nowym obiekcie zamiast odświeżenia ryzyko utraty zmian przez sam odczyt znika, ale starsze zmienne pozostają z poprzednią migawką. W obu wariantach nie można uznać, że posiadanie obiektu lub historycznej flagi daje prawo do zapisu po transakcji.

### Egzekwowanie nowej zasady — warianty wdrożenia

1. **Konwencja i dokumentacja:** bez zmiany zachowania `save()`. Najbardziej zgodne, ale błędy pozostają możliwe.
2. **Diagnostyka:** zachować zapis, poprawić rozpoznawanie ważnej transakcji i logować zapis bez niej. Wspiera migrację, ale log nie chroni danych. Dziś logowanie już istnieje, lecz używa nieważnego czasowo boola.
3. **Tryb ścisły:** dla istniejących rekordów odmówić zapisu bez ważnego kontekstu blokady; dla nowych dopuścić INSERT. Może wykryć błędy wcześniej, ale zmieni zachowanie aplikacji, wymaga pokrycia ręcznych metod `FOR UPDATE`, `DELETE`, zapisów SQL i przepływów tworzonych przez generator. Chroni wyłącznie w granicach poprawnie rozpoznanego kontekstu i współpracujących wywołań; nie jest ogólnym mechanizmem wykrywania konfliktów.

Wstępnie rekomendowany etap to diagnostyka i testy zgodności przed ewentualnym trybem ścisłym; nie egzekwować go globalnie bez osobnej decyzji. Ograniczenia dla nowych rekordów i zapisów zbiorczych trzeba omówić osobno.

### Ręczne odczyty i szczególny przypadek kolekcji

Nagare ma ręczne metody, które tworzą nowy obiekt bez cache po zapytaniu (`OperacjaBlikCashflow::znajdzDoAktualizacji`, `PolisaD24::zablokowaneObiekty`), oraz metodę `ZadanieWsadowe::pobierzDoWykonania()`, która po `FOR UPDATE SKIP LOCKED` używa statycznego `getByDataSource()` i ręcznie ustawia bool. Druga metoda przy trafieniu w cache może nadal użyć starych danych. Żadna zmiana samej wygenerowanej `getForUpdate()` nie wystarczy do objęcia tych ścieżek.

Przy kolekcji blokującej SQL i materializacja nie muszą następować w tym samym momencie: `query()` wykonuje SELECT, a `foreach` przez `rewind()` wykonuje go ponownie. Zwłaszcza kolekcja utworzona w transakcji, a iterowana po commit, nie powinna bezwarunkowo przypisywać ważnej blokady obiektom. Należy określić moment wykonania, kontekst transakcji i zachowanie w przypadku iteracji po jej zakończeniu.

### Testy priorytetowe

- Zwykły odczyt, modyfikacja przed blokadą, następnie pierwsze `FOR UPDATE`: sprawdzić uzgodnioną politykę względem zmian i dawnych referencji.
- `FOR UPDATE`, setter, ponowne `FOR UPDATE` w tej samej transakcji: niezapisana zmiana nie może zniknąć przy zalecanym obiegu.
- Ta sama sekwencja po `save()`, po commit i po rollback; dwie rzeczywiste sesje MySQL, rejestr SQL, próba drugiej sesji i obserwacja blokady.
- Ręczne SELECT FOR UPDATE i kolekcja: przed transakcją, w trakcie, po zakończeniu transakcji i ponowna iteracja; dodatkowo awaria settera w trakcie hydratacji.
- `INSERT` nowego obiektu, rekord usunięty lub nieistniejący, reconnect i nieudany commit/rollback; tryb cache włączony i wyłączony.

## 11. Tura 5 — uzgodniony kierunek odświeżania i ochrony transakcji

### Decyzje użytkownika

- Przy pierwszym odczycie `FOR UPDATE` istniejącego rekordu w nowej transakcji preferowane jest **zastąpienie danych w obiekcie już znajdującym się w cache**. Wcześniejsze referencje do tego obiektu zobaczą nowe dane. Niezapisane wartości ustawione na tym zwykłym obiekcie przed odczytem blokującym mogą zostać utracone — zmiany należy rozpoczynać po `FOR UPDATE`.
- Ponowne pobranie do aktualizacji tego samego obiektu w tej samej transakcji powinno zwracać tę samą instancję z cache i zachować zmiany dokonane po pierwszym odczycie. Dotyczy to aktywnego cache i potwierdzonego kontekstu tej samej transakcji/połączenia; obiekty powstałe poza cache nie są automatycznie synchronizowane.
- Odczyt `FOR UPDATE` bez `DB::startTransaction()` ma docelowo powodować wyjątek, z kontrolą w sterowniku. Dla zgodności początkowo ochrona ma być domyślnie wyłączona i jawnie włączana. W kolejnej wersji kierunek domyślny ma zostać odwrócony, z możliwością wyłączenia ochrony.

### Dokładna semantyka tożsamości

Przy włączonym cache, bez jego czyszczenia ani podmiany wpisu, w jednej aktywnej transakcji:

```php
DB::startTransaction();
$a = Polisa::getForUpdate(123);
$a->setStatus('NOWY');
$b = Polisa::getForUpdate(123);
// Oczekiwane: $a === $b oraz $b->getStatus() === 'NOWY'.
```

Tożsamość w tym szczególnym przypadku wynika z konkretnego modelu cache i jest potrzebna do zachowania niezapisanych zmian; nie zmienia wcześniejszego ogólnego założenia, że aplikacje powinny porównywać rekordy po PK. Przy wyłączonym cache kolejne odczyty mogą dać odrębne instancje. Także po wyłączeniu, czyszczeniu lub ponownym włączeniu cache i przy ręcznych metodach omijających jego politykę stare referencje nie muszą wskazywać obiektu w aktualnym cache.

Jeśli wcześniej wykonano `$x = Polisa::get(123); $y = $x`, a `$x` nadal znajduje się pod tym PK w aktywnym cache, pierwszy `getForUpdate(123)` ma odświeżyć pola tego właśnie obiektu: `$x === $y` i `$x === $a`; odczytane wartości zastępują wcześniejsze niezapisane wartości. Jeżeli wiersz nie istnieje albo SQL zawiedzie, nie należy oznaczać obiektu jako zablokowanego ani zmieniać jego stanu. Mapowanie może samo zawieść: potrzeba projektu zabezpieczającego przed częściowym odświeżeniem, w tym przy nadpisanych setterach i polach klas potomnych.

### Warianty kontroli transakcji w sterowniku MySQL

Sterownik to dobre wspólne miejsce na kontrolę zarówno zapytań generowanych, jak i wykonywanych ręcznie przez `DB::query()`. Nie obejmie jednak bezpośrednich wywołań PDO lub innych sterowników/połączeń poza tym API. Kontrola powinna nastąpić **przed wykonaniem** blokującego statementu; `Collection::rewind()` wykonuje zapytanie ponownie, dlatego trzeba kontrolować również tę ścieżkę, a nie tylko pierwsze `query()`.

Warianty rozpoznawania:

1. Parsowanie SQL lub świadomy kontekst operacji przekazany sterownikowi. Pozwala rozpoznać semantykę poprawniej, ale wymaga mechanizmu dla ręcznych SQL i uwzględnienia składni wspieranych wersji MySQL.
2. Leksykalne rozpoznawanie sekwencji tokenów `FOR UPDATE` poza komentarzami i literałami, niezależnie od wielkości liter i białych znaków. Prostsze niż pełny parser, ale należy zaprojektować obsługę dialektu, komentarzy MySQL, cytowania, podzapytań i innych wariantów blokującego odczytu. Proste `stripos($sql, 'FOR UPDATE')` nie jest wiarygodne: może znaleźć tekst w literalach lub komentarzach, a przeoczyć inną pisownię odstępów.
3. Jawne oznaczenie zapytania jako blokującego w wywołującym DAO. Najprostsze do kontroli wygenerowanego kodu, ale nie obejmuje automatycznie istniejącego ręcznego SQL, którego użytkownik chce chronić w sterowniku.

Rekomendacja do dalszej analizy: centralna kontrola w `mysql/DB` obejmująca rzeczywiste wykonanie zapytania oraz starannie określony rozpoznawany podzbiór SQL; nie obiecywać wykrycia każdego wariantu bez testów i decyzji o parserze. Dodatkowo rozważyć inne składnie blokujące (`FOR SHARE`, starsze warianty i opcje `NOWAIT`/`SKIP LOCKED`) jako osobny, jasno określony zakres. Przykład Nagare z `FOR UPDATE SKIP LOCKED` musi przejść kontrolę.

Przełącznik kompatybilności jest oddzielny od przełącznika cache. W pierwszej wersji domyślne `false` zachowuje możliwość wcześniejszego zachowania; `true` zgłasza wyjątek przed wykonaniem wykrytego SELECT FOR UPDATE bez jawnej aktywnej transakcji frameworka. Zmiana domyślnej wartości w kolejnej wersji wymaga komunikatu o zmianie i planu migracji. Należy ustalić reset konfiguracji dla długotrwałych workerów i znaczenie globalne w środowisku ze współbieżnymi zadaniami.

### Warunki ważności blokady i ograniczenia

`DB::startTransaction()` ustawia obecnie statyczną flagę, ale sam bool DAO nie identyfikuje transakcji. Rozważany token musi być związany z generacją połączenia i transakcji oraz unieważniany w razie końca lub niepewnego stanu. Dodatkowo należy sprawdzić, czy wewnętrzny stan frameworka odpowiada stanowi PDO i serwera, m.in. dla błędów transakcji, niejawnych commitów i kodu poza API. Jeśli nie da się tego wykazać, nie wolno bezwarunkowo korzystać z optymalizacji pomijającej SQL.

Kolekcja `FOR UPDATE` wymaga propagacji tej samej polityki i kontekstu do materializacji; należy określić zachowanie, gdy kolekcja powstała w jednej transakcji, a iteracja następuje w kolejnej lub poza transakcją. Chronione zapytanie musi być sprawdzane przy każdym wykonaniu, również przy `rewind()`; nowa walidacja może ujawnić istniejący kod wykonujący iterację po zakończeniu transakcji.

### Testy akceptacyjne

- `$a = get(id); $a->setX('lokalna'); $b = getForUpdate(id)` — przy aktywnym cache `$a === $b`, dane w `$a` pochodzą z blokującego odczytu i wcześniejsza lokalna zmiana znika.
- Pierwszy i drugi `getForUpdate(id)` w tej samej transakcji: ta sama instancja, zachowany niezapisany setter, liczba i momenty SQL zgodne z przyjętym projektem; osobno po save, po commit, po rollback, po reconnect i przy cache wyłączonym.
- Ochrona wyłączona i włączona: `FOR UPDATE` poza transakcją, w transakcji, po commit i po rollback; wygenerowane i ręczne SQL, `SKIP LOCKED`, różne odstępy, wielkość liter, komentarze i literały oraz ponowne wykonanie przez kolekcję. Zweryfikować, że wyjątek poprzedza wykonanie SQL.
- Na prawdziwym MySQL, w dwóch niezależnych połączeniach: odczyt do aktualizacji blokuje konkurencyjny zapis do commit/rollback; druga transakcja po zakończeniu pierwszej ponownie pobiera blokadę. Osobno sprawdzić realne zachowanie w razie utraty połączenia i błędów transakcji.

## 12. Tura 6 — projekt przełącznika cache i granice transakcji

Użytkownik zaakceptował kierunek z sekcji 11: odświeżanie danych obiektu w cache przy pierwszym `FOR UPDATE`, zachowanie instancji przy ponownym pobraniu w tej samej transakcji oraz opt-in kontroli `FOR UPDATE` bez transakcji na poziomie sterownika. Szczegóły poniżej są propozycją do uzgodnienia, nie decyzją implementacyjną.

### Model stanu obiektu — proponowany

| Sytuacja | Bieżące działanie proponowane dla DAO po regeneracji |
| --- | --- |
| Zwykły `get(id)`, cache włączony, trafienie | Zwróć obiekt z cache bez SQL, również jeśli zawiera lokalne zmiany. |
| Pierwszy `getForUpdate(id)` w transakcji, obiekt w cache | Wykonaj blokujący SELECT. Po udanym odczycie i przygotowaniu danych odśwież ten sam obiekt; wcześniejsze lokalne zmiany ulegają utracie. Przypisz mu kontekst transakcji. |
| Następny `getForUpdate(id)` w tej samej ważnej transakcji, ten sam wpis cache | Zwróć tę samą instancję bez odświeżenia, zachowując settery. Pominięcie SQL tylko przy wiarygodnym potwierdzeniu ważności kontekstu. |
| Nowa transakcja po commit/rollback | Stare oznaczenie blokady nie jest ważne. Pierwszy `getForUpdate(id)` ponownie wykonuje SQL i odświeża właściwy obiekt, jeżeli wpis cache nadal istnieje. |
| Cache wyłączony | `get(id)` wykonuje SELECT, a materializacja z już pobranego wiersza tworzy obiekt bez kolejnego SELECT na rekord i bez wpisu cache; `getForUpdate` wykonuje blokujący SELECT. Instancje nie są automatycznie współdzielone. |
| Brak rekordu lub błąd SQL | Nie odświeżaj obiektu ani nie oznaczaj go jako zablokowanego. Zwróć błąd zgodnie z kontraktem danej metody. |

Należy rozdzielić awarię SQL od awarii **po pobraniu danych**, np. w nadpisanym setterze podczas hydratacji. Ta druga może obecnie częściowo zmienić obiekt; prawidłowe wdrożenie wymaga projektu przygotowania i bezpiecznego zastosowania wszystkich pól oraz uwzględnienia stanu klas potomnych.

### Globalne sterowanie rozproszonym cache

Obecnie każda wygenerowana klasa ma własne `protected static $instance`, a `get()`, `getByDataSource()`, `getForUpdate()` i `updateFactoryIndex()` odwołują się do niego bez centralnego rejestru. Wygenerowany `create()` wywołuje `updateFactoryIndex()`, więc wyłączenie samego odczytu cache byłoby niepełne. `destroy()` także wymaga ustalenia unieważniania usuniętego PK. Przed zmianą trzeba przeszukać klasy potomne, bo `$instance` jest chronione i teoretycznie może być przez nie używane.

| Wariant | Czyszczenie i zgodność | Koszt lub ograniczenie |
| --- | --- | --- |
| A. Wspólny magazyn DAO | Jeden punkt w `braga/db` może opróżnić wszystkie nowe wpisy i fizycznie zwolnić własne referencje. Generator kieruje wszystkie ścieżki do magazynu. | Największa zmiana organizacji cache; trzeba uwzględnić przestrzeń klas, klucze złożone, podklasy, różne połączenia oraz ewentualne użycie chronionego `$instance`. |
| B. Rozproszone tablice i rejestr klas z metodą czyszczenia | Po pierwszym użyciu nowa klasa DAO rejestruje w zarządcy procedurę czyszczącą. `disable`/`enable` może oczyścić tablice zarejestrowanych klas. Interfejsy `DAO` i `Collection` pozostają bez zmian. | Potrzebne konsekwentne zarejestrowanie każdej ścieżki zapisu do cache; starsze DAO bez regeneracji pozostają poza rejestrem. Długotrwały proces wymaga testów cyklu życia i kosztu rejestru. |
| C. Numer generacji i leniwe czyszczenie | Zmiana trybu zwiększa generację; klasa przed kolejnym dostępem usuwa swoją tablicę i nie przywraca dawnych wpisów. | Nie zwalnia natychmiast pamięci klas, do których już nie wrócimy. Aby spełnić cel szybkiego zwalniania pamięci, potrzebne aktywne czyszczenie. |

Wstępnie rekomenduję **B jako wariant do prototypu**, bo zachowuje obecny układ tablic w przegenerowanych klasach i pozwala centralnie je oczyścić bez narzucania nowego interfejsu `DAO`. To jeszcze nie dowód pełnej zgodności: konieczne są testy klasy potomnej, wielokrotnej rejestracji, wyjątków, starych i nowych klas oraz zmiany klucza. Nazwa `DB::disableCache()` może być wygodną fasadą do wspólnego zarządcy; polityka DAO pozostaje pojęciowo oddzielna od PDO i MySQL.

Proponowana domyślna obsługa przełączenia: wyłączenie czyści istniejące wpisy nowych DAO, potem ignoruje ich cache i nie dodaje obiektów; włączenie zaczyna od pustego cache. Czyszczenie usuwa jedynie referencje w cache, a nie zmienne aplikacji. Jeśli zmiana trybu nastąpi w aktywnej transakcji, dawny obiekt może nadal istnieć z ważnym kontekstem blokady, lecz ponowne pobranie nie musi zwrócić tej samej instancji — jest to konsekwencja wybranego momentu zmiany trybu. Koszt takiego zachowania i zgodność z założeniem użytkownika należy potwierdzić.

### Transakcje MySQL — stan obecny i propozycja

MySQL `DB` ma jeden statyczny uchwyt PDO i jedną statyczną flagę `inTransaction` w aktualnym kontekście PHP. `startTransaction()` nie tworzy zagnieżdżonej transakcji: jeśli flaga jest już prawdziwa, nie wykonuje nic. To nie jest licznik zagnieżdżeń ani savepoint. `commit()` i `rollback()` ustawiają flagę `false` przed wywołaniem PDO; w razie wyjątku lub niepewnego wyniku samo pole nie opisuje wiarygodnie stanu serwera. Stan trzeba modelować ostrożnie, bez przyjmowania, że nieudany commit oznacza określony wynik w bazie.

Propozycja tokenu: nowy niepowtarzalny identyfikator skutecznie rozpoczętej transakcji wraz z identyfikatorem generacji połączenia. Kontekst DAO ważny tylko, gdy token oraz generacja są zgodne z bieżącym potwierdzonym stanem; po commit, rollback, błędzie lub niepewnej utracie połączenia kontekst blokady jest unieważniany. Token nie dowodzi sam z siebie, że serwer nie przerwał transakcji w wyniku operacji poza kontrolą frameworka. Przed optymalizacją należy sprawdzić rzeczywiste zachowanie PDO/MySQL dla używanych scenariuszy oraz zdefiniować reakcję na rozbieżność. Nie proponuje się automatycznego ponownego użycia tokenu po błędzie.

Zagnieżdżone użycie wymaga szczególnej uwagi: jeśli zewnętrzna funkcja zaczyna transakcję, a wewnętrzna ponownie wywołuje `startTransaction()` i następnie `commit()`, obecny kod wewnętrznym commitem kończy wspólną transakcję. Nowy token musi odzwierciedlić to faktyczne zachowanie; ewentualne savepointy lub licznik byłyby osobną zmianą kontraktu.

### Rollback i cache — decyzja otwarta

Przykład: blokujemy obiekt, zmieniamy i zapisujemy go, a następnie baza cofa transakcję. Pola PHP nadal zawierają zmienione dane. Możliwe polityki:

1. **Nie czyścić cache**: zgodność z aktualnym zwykłym cache, ale kolejny `get(id)` może pokazać dane cofnięte w bazie.
2. **Wyczyścić cały cache po rollbacku**: proste, daje ponowny SELECT dla kolejnych `get(id)` i usuwa inne wpisy, także niezwiązane z transakcją. Nie zmienia dawnych referencji i może zwiększyć liczbę zapytań.
3. **Unieważnić tylko obiekty dotknięte transakcją**: ogranicza koszt, ale wymaga wiarygodnego śledzenia modyfikacji i ręcznego SQL; w pierwszym etapie łatwo coś pominąć.

Wstępnie rekomenduję opcję 2, z traktowaniem niepewnego wyniku commit co najmniej tak ostrożnie jak rollback. Nie oznacza to automatycznego przywrócenia wartości w istniejących zmiennych PHP. Rozważyć także INSERT wycofany przez rollback: obiekt w rękach aplikacji może nadal mieć nadany identyfikator i `readed=true`.

### Kolekcje blokujące — dodatkowa konsekwencja

Zwrócenie kolekcji z `FOR UPDATE` musi przekazać materializatorowi fakt, że wiersz pochodzi z poprawnie wykonanego blokującego zapytania w bieżącej transakcji. Sam bool ustawiony na prototypie tego nie udowadnia: kolekcja może zostać przetrzymana po commit lub wykonana ponownie w innej transakcji. Ochrona w sterowniku może wykryć brak transakcji przy `rewind()`, lecz nie ustala sama, czy iteracja w innej aktywnej transakcji ma być dozwolona. Ponowne wykonanie blokującego SELECT może też wybrać inne rekordy; trzeba zdecydować semantykę i testować ją z rzeczywistą bazą.

Generator `ClassFileGenerator::GO()` tworzy klasę biznesową `obj` tylko, jeśli jeszcze nie istnieje. Regeneracja DAO zatem nie poprawi ręcznych metod w istniejących klasach biznesowych. `ZadanieWsadowe::pobierzDoWykonania()` jest przykładem ręcznego blokującego SELECT, następnie `getByDataSource()` i ręcznego ustawienia boola; wymaga osobnego sposobu bezpiecznego materializowania z kontekstem transakcji oraz migracji.

### Pytania do uzgodnienia — tura 6

1. Czy po `rollback()` mamy **czyścić cały cache DAO**, tak aby następny zwykły `get(id)` odczytał rekord z bazy? Istniejące zmienne obiektowe pozostałyby bez zmian.
2. Czy akceptujesz, że wyłączenie cache w trakcie transakcji oczyści wpisy od razu i tym samym kolejne pobranie tego samego PK może zwrócić inną instancję, nawet jeśli wcześniejszy obiekt nadal jest w rękach aplikacji? To jest proponowana konsekwencja swobodnego przełączania trybu.

## 13. Tura 7 — rollback i obiekty zachowane przez aplikację

Użytkownik potwierdził czyszczenie całego cache DAO po rollbacku. Pytanie o konsekwencje zmiany trybu cache w aktywnej transakcji pozostaje otwarte.

W proponowanej podstawowej semantyce `rollback()` cofa transakcję bazy i usuwa referencje z cache, lecz **nie zmienia pól obiektów trzymanych przez aplikację**. Jeśli `$a` i `$b` wskazują ten sam obiekt, nadal go wskazują; wartości pozostają takie, jakie ostatnio miały w pamięci, w tym settery niezapisane lub zmiany wysłane do bazy, a następnie cofnięte. Nie stają się automatycznie wartościami pierwotnymi ani `null`. Token ważności blokady wygasa, więc po wdrożeniu proponowanego mechanizmu `isForUpdate()` powinno zwrócić `false`.

Kolejny `get(id)` przy włączonym i już wyczyszczonym cache utworzy inny obiekt i wykona zwykły odczyt. Oczekujemy danych widocznych w bieżącym kontekście MySQL po wycofaniu, przy uwzględnieniu współbieżnych zmian i izolacji. `$a` pozostaje starym obiektem; `$a = get(id)` zmienia tylko zmienną `$a`, nie inne referencje, np. `$b`.

Przy wycofanym INSERT nowy obiekt może nadal mieć nadane przez bazę ID i flagę `readed` w pamięci mimo braku zatwierdzonego rekordu. Automatyczne przywrócenie całych obiektów wymagałoby śledzenia ich przez transakcję, migawki stanu, obsługi obiektów i setterów klas potomnych, insertów, delete i zewnętrznych referencji. Dirty values mogą pomóc w śledzeniu części danych, ale same nie rozwiązują semantyki transakcyjnego przywracania. Nie zakłada się tego mechanizmu w pierwszym etapie.

Ważna granica: utrata ważności `isForUpdate()` nie uniemożliwia zapisu w obecnym frameworku; `update()` tylko loguje brak blokady i kontynuuje. Ewentualna odmowa zapisu odłączonego obiektu jest osobną, potencjalnie niekompatybilną decyzją. Zalecenie użycia po rollbacku: ponownie pobrać dane, a przed kolejną modyfikacją użyć `getForUpdate()` w nowej transakcji; nie wykonywać `save()` na starej instancji bez ponownego ustalenia jej stanu.
## 14. Tura 8 — centralny magazyn cache DAO

Użytkownik zaproponował osobną klasę generowaną, przykładowo `DAOCacheDAO`, jako wspólne miejsce przechowywania wszystkich obiektów DAO. To realnie upraszcza globalne zarządzanie cache i zasługuje na ponowne porównanie z rejestrem rozproszonych tablic z sekcji 12. Nazwa i miejsce klasy nie są jeszcze uzgodnione; niżej używamy nazwy roboczej `DaoCache`.

### Zasada działania

Zamiast tablicy `$instance` w każdej klasie, przegenerowane klasy wywoływałyby wspólny magazyn, logicznie indeksowany przez tożsamość modelu/DAO oraz pełny klucz główny. Wartością jest **ten sam obiekt PHP**, nie kopia danych. Umożliwia to zwrócenie tej samej instancji przy ponownym `getForUpdate()` i odświeżenie jej pól przy pierwszym pobraniu do aktualizacji. Magazyn może też udostępnić globalne `clear`, `disable`, `enable` i usunięcie konkretnego wpisu.

Przykład poglądowy API, nie projekt końcowy: `DaoCache::get($model, $key)`, `DaoCache::put($model, $key, $obj)`, `DaoCache::clear()`. To nie jest tabela bazy, więc nazwa z końcówką `DAO` może sugerować mylącą rolę; `DaoCache` lub `DaoRegistry` lepiej oddaje przeznaczenie.

### Skutki względem rejestru klas

- Jedno opróżnienie zwalnia wszystkie referencje trzymane przez centralny magazyn, bez rejestrowania callbacków każdej wygenerowanej klasy. Referencje w aplikacji pozostają.
- Globalna polityka wyłączenia jest łatwiejsza do wymuszenia we wszystkich ścieżkach nowych DAO, w tym po INSERT; cache nadal trzeba konsekwentnie wywoływać przy `get`, materializacji, `FOR UPDATE`, zmianie PK, zapisie i usunięciu.
- Po rollbacku centralny magazyn można opróżnić w jednym miejscu. Wyłączenie cache w aktywnej transakcji powoduje opisane wcześniej odłączenie instancji od cache; transakcja i blokada nie znikają wyłącznie dlatego, że wpis został wyczyszczony.
- Centralizacja sama nie redukuje pamięci, gdy cache jest włączony: 100 tys. obiektów w jednej tablicy nadal pozostaje w pamięci. Przy wyłączonym cache nie należy ich umieszczać w magazynie.
- Starsze DAO, które nadal używają własnego `$instance`, pozostają poza centralnym magazynem i jego `clear`/`disable` aż do regeneracji lub osobnej obsługi. Nie wolno przedstawiać mieszanego wdrożenia jako pełnego globalnego wyłączenia.

### Gdzie umieścić klasę

**A. Jedna implementacja `DaoCache` w `braga/db`, generator tworzy wywołania.** Najłatwiej powiązać globalne przełączanie i rollback ze wspólną instancją; jeden kod do utrzymania w projektach. Wymaga wydania wersji `braga/db` przed regeneracją oraz jawnej minimalnej wersji zależności wygenerowanego kodu. Sama klasa przechowująca dane nie musi być generowana, ale kod każdej klasy DAO korzystającej z niej już tak.

**B. Generator tworzy kompletną klasę `DaoCache` w każdym projekcie.** Mniej kodu wspólnego w frameworku, ale sposób integracji `DB::disableCache()` i `rollback()` z projektem oraz przypadek wielu wygenerowanych modeli/pakietów w jednym procesie trzeba rozwiązać jawnie. Kopie logiki mogą mieć różne wersje i wymagać regeneracji po zmianie; lokalny magazyn nie jest automatycznie globalny wobec innych projektów w tym procesie.

**C. Generator tworzy cienką klasę projektu delegującą do `braga/db`.** Pozwala zachować widoczny, generowany punkt integracji, ale wprowadza dodatkową klasę. Każda instancja fasady musi wskazywać wspólną politykę i wspólny mechanizm czyszczenia; o zakresie izolacji magazynów decyduje ich projekt.

Wstępnie rekomenduję **A**, z możliwością C, jeśli wygenerowana klasa projektu ma wartość dla konfiguracji lub czytelności. Jest to zmiana wcześniejszej wstępnej preferencji rejestru rozproszonych tablic: centralny magazyn lepiej odpowiada uzgodnionemu czyszczeniu i globalnemu przełączaniu, pod warunkiem przeglądu zgodności i przegenerowania DAO. Rejestr pozostaje wariantem alternatywnym.

### Szczegóły wymagające projektu i testów

1. **Klucz cache.** Trzeba określić klasę reprezentującą model, kontekst bazy/połączenia oraz wszystkie części PK bez kolizji. Obecny generator skleja części złożonego PK znakiem `_`; przykładowo `['a_b', 'c']` i `['a', 'b_c']` dają taki sam tekst. Wewnętrzny klucz magazynu może być strukturalny i jednoznaczny bez zmiany publicznego `getKey()`, lecz trzeba przetestować typy PK, kolejność i podklasy. Klasa bazowa DAO oraz klasa biznesowa nie mogą przypadkowo wygenerować niezgodnych tożsamości albo oddać obiektu niezgodnego z typem `static`.
2. **Połączenie/tenant.** Obecne tablice w wygenerowanych klasach nie rozróżniają połączeń; centralizacja jest okazją, by określić zakres. Obecny MySQL DB ma jeden statyczny uchwyt, a `setConnectionConfigration()` nie odłącza go jawnie. Nie obiecywać obsługi wielu jednoczesnych baz bez projektu połączeń i testów.
3. **Transakcja.** Magazyn nie zastępuje tokenu transakcji i połączenia ani nie dowodzi blokady na serwerze. `rollback`/niepewny wynik mają unieważnić odpowiednią politykę cache i blokady; dawne referencje nie są cofane.
4. **Regeneracja i klasy potomne.** Zbadać użycia chronionego `$instance` i `updateFactoryIndex()` w rzeczywistych aplikacjach. Przegląd wybranych folderów `obj` Nagare i obu szablonów nie znalazł bezpośrednich odwołań tym wyszukiwaniem, co nie dowodzi braku użyć gdzie indziej. Istniejące `obj` nie są przez generator automatycznie nadpisywane.
5. **Powiązanie wersji.** Nowe DAO zależą od nowego `braga/db`; przetestować stare DAO + nowe `braga/db`, nowe DAO + właściwa wersja `braga/db`, częściową regenerację i błąd niezgodnej wersji. Globalne gwarancje obejmują tylko klasy zgodne z nowym magazynem.
6. **Testy.** Wyłączenie po zapełnieniu wielu klas, włączenie bez powrotu starych wpisów, rollback, pamięć i słabe/silne referencje, `INSERT`/`DELETE`, zmiana PK, złożone klucze, różne klasy i podklasy oraz `FOR UPDATE` z tą samą transakcją. Testy blokad nadal wymagają prawdziwej bazy MySQL.

## 15. Tura 9 — centralny cache i limity

### Decyzje użytkownika

- Wspólny magazyn znajdzie się w `braga/db`; wygenerowane DAO będą z niego korzystać. Pozwala to uniknąć generowania klasy cache o kolidującej nazwie w projektach.
- Stare klasy DAO, które nie zostały przegenerowane, nie muszą korzystać z nowego mechanizmu. Użytkownik przegeneruje DAO w aktualizowanych projektach; potrzebna jest dokumentacja ograniczeń mieszanego wdrożenia.
- Analizujemy dwa niezależnie konfigurowane limity: liczba wpisów na encję i łączna liczba wpisów. Wyłączenie cache ma być możliwe przez ustawienie rozmiaru na zero. Podane przez użytkownika nazwy i sygnatury są opisem koncepcji, nie ustalonym API.

### Jak rozumieć dwa limity — propozycja

Jednostką jest **liczba obiektów przechowywanych przez cache**, nie bajty i nie liczba rekordów w całej bazie. Limit na encję dotyczy jednej tożsamości modelu/DAO, limit globalny sumy wszystkich wpisów w tym magazynie. Przykładowo limit 2 na encję i 3 globalnie daje najwyżej 2 polisy w cache i najwyżej 3 wpisy łącznie. Wpisy usunięte z cache mogą nadal istnieć w zmiennych aplikacji; liczba wpisów nie ogranicza łącznej pamięci PHP ani bufora PDO.

Możliwa semantyka: oba dodatnie limity obowiązują równocześnie; `null` oznacza brak limitu w danym wymiarze, a zero oznacza wyłączenie cache w odpowiednim zakresie. Dla zgodności z decyzją o globalnym wyłączeniu można przyjąć globalny limit 0 jako wyłączenie całego magazynu, czyszczące go natychmiast. Znaczenie zera dla limitu na encję oraz nazwa i sygnatura API wymagają uzgodnienia: może oznaczać wyłączenie dla wszystkich encji, lub tylko dla konkretnej encji, jeśli dopuszczamy per-encja konfigurację. Rozróżnić jeden domyślny limit stosowany osobno do każdej encji od mapy osobnych limitów konfigurowanych dla różnych klas; użytkownik nie przesądził tej szczegółowej semantyki.

Ustawienie mniejszego limitu podczas działania powinno mieć zdefiniowany skutek natychmiastowy albo odroczony; wstępnie proponuję natychmiastowe usunięcie nadmiaru wpisów według określonej polityki. Wzrost limitu lub ponowne włączenie nie przywraca usuniętych obiektów. Przełączenie ustawień globalnych w długotrwałym workerze wymaga resetu na początku zadania i nie izoluje równoległych zadań w tym samym procesie.

### Polityka usuwania — propozycja LRU

Po przekroczeniu limitu usunąć najmniej niedawno używany wpis: najpierw w obrębie przekraczającej limit encji, a następnie globalnie, jeśli to potrzebne. Trzeba jawnie określić, czy zwykłe pobranie z cache, `getByDataSource`, `FOR UPDATE`, zapis i insert odświeżają kolejność. LRU wymaga dodatkowych struktur i kosztów operacji; przy 100 tys. rekordów należy mierzyć czas oraz pamięć, a nie zakładać, że ta implementacja jest darmowa. Alternatywy FIFO lub brak limitu są prostsze, ale inaczej zachowują często wykorzystywane obiekty.

### Istotna sprzeczność: ograniczony cache i `FOR UPDATE`

W uzgodnionym scenariuszu dwa `getForUpdate(id)` w tej samej transakcji mają zwrócić tę samą instancję i zachować niezapisane zmiany. Bezwarunkowe usuwanie wg LRU może ten wpis usunąć pomiędzy wywołaniami. Drugie pobranie utworzy wtedy inny obiekt i może odczytać z bazy stan sprzed niezapisanego settera. Dotyczy to również limitu na encję, limitu globalnego, obniżenia limitu w trakcie transakcji i jawnego czyszczenia.

Warianty:

1. **Limity są twarde, brak wyjątku dla blokad.** Najlepszy przewidywalny rozmiar cache, ale wcześniejsza gwarancja `$a === $b` obowiązuje tylko dopóki wpis nie został usunięty. Programista musi utrzymać tę samą referencję i nie zakładać, że kolejne wyszukanie ją odzyska.
2. **Przypinać obiekty `FOR UPDATE` do końca transakcji.** Drugie pobranie może odnaleźć tę samą instancję i zachować zmiany. Aby obsłużyć więcej blokowanych obiektów niż limit, trzeba jednak pozwolić przekroczyć limit, odrzucić nowe pobranie, albo wprowadzić osobny rejestr silnych referencji, który nadal zużywa pamięć. Samo przeniesienie przypiętych obiektów do innej tablicy nie ogranicza łącznej retencji. Duża kolekcja `FOR UPDATE` może w ten sposób przechowywać cały zbiór do końca transakcji.
3. **Słabe referencje do blokowanych obiektów poza zwykłym cache.** Jeśli aplikacja nadal trzyma `$a`, rejestr może odnaleźć tę samą instancję bez zatrzymywania jej przy życiu; jeśli nikt jej już nie trzyma, może zniknąć. To wymaga osobnego projektu dla PHP, usuwania wygasłych referencji, kontekstu transakcji i pamięci rejestru. W szczególności nie rozwiązuje automatycznie spójności niezapisanych zmian, które nie są już osiągalne, ani nie dowodzi blokady SQL. Testować również przy wyłączonym cache, bo użytkownik oczekuje w tym trybie niezależnych obiektów.

Wstępnie rekomenduję nie podejmować wyboru bez świadomego ustalenia priorytetu. Jeśli ważniejsza jest stała górna granica **liczby silnie przechowywanych obiektów**, wariant 1 jest prosty i uczciwy, ale osłabia wcześniej omawianą tożsamość. Jeśli ważniejsza jest tożsamość przez całą transakcję, wariant 2 lub 3 wymaga wyraźnej polityki pamięci i zmian kontraktu. Żaden wariant nie ogranicza wszystkich źródeł pamięci PHP.

### Testy limitów

- Oddzielne i łączne przekroczenie limitów przez różne encje; kolejność usuwania i operacje uznawane za użycie; zerowy, dodatni i nieograniczony limit.
- Zmiana limitów w górę i w dół, wyłączenie i ponowne włączenie, rollback; stare referencje nadal istnieją.
- Kolekcja 100 tys. unikalnych rekordów z różnymi limitami; zmierzyć liczbę wpisów, peak PHP, pamięć procesu, czas, bufor PDO i liczbę SELECT.
- Dwie operacje `getForUpdate` w tej samej transakcji rozdzielone wypełnieniem cache, ze zmianą i bez zapisu; analogicznie dla kolekcji blokującej oraz zera i zmiany limitu w transakcji.
- Wiele aplikacyjnych klas DAO, klucze złożone, transakcje, ręczne DAO, nieskończone pętle workerów oraz pamięć struktur sterujących.

## 16. Tura 10 — cache po osiągnięciu limitu

### Kierunek wskazany przez użytkownika

Zamiast usuwać wszystkie dotychczasowe wpisy lub stosować LRU po osiągnięciu limitu, nowe obiekty nie są dopisywane, dopóki brak miejsca. Istniejące wpisy pozostają dostępne. Wartości startowe proponowane przez użytkownika: 100 wpisów na encję i 10 000 globalnie; później dobór eksperymentalny. Wartość specjalna (`null` albo `-1`, do ustalenia) ma oznaczać brak limitu. Zero służy wyłączeniu cache. Nazwy metod są robocze, nie przesądzają implementacji.

Aktualizacja: wcześniejsza propozycja LRU w sekcji 15 nie jest rekomendowanym założeniem. Domyślne wartości 100 i 10 000 są zmianą istniejącej semantyki, nie gwarantują zachowania wszystkich obiektów w cache; przeprowadzić migrację i pomiary. Nie rozstrzygają kosztu obiektów trzymanych przez aplikację ani bufora MySQL.

### Proponowane działanie magazynu

- `get(model, PK)` zwraca znajdujący się pod tym kluczem obiekt albo sygnał braku wpisu. Jeśli cache jest wyłączony, wynik jest zawsze brakiem wpisu. Operacja nie czyści istniejącego cache z powodu pełnej pojemności.
- Przy braku wpisu `DAO::get(id)` wykonuje SELECT i buduje obiekt. `getByDataSource()` buduje go z aktualnego wiersza, bez dodatkowego SELECT. DAO próbuje dołączyć obiekt do cache; jeśli nie ma miejsca lub cache jest wyłączony, nadal zwraca odczytany obiekt, bez wpisu.
- Nowy wpis jest dopuszczony tylko, gdy po jego dodaniu spełniony jest limit dla encji **i** globalny. Osiągnięcie limitu jednej encji nie wyklucza zapisu innych encji, o ile limit globalny nie jest pełny. Aktualizacja istniejącego wpisu nie powinna być traktowana jak dodanie nowego; zachowanie dla innego obiektu z tym samym kluczem musi być określone razem z `FOR UPDATE` i zapisem.
- Wewnętrzny brak wpisu można reprezentować `null`, ponieważ prawidłowy wpis jest obiektem. Nie oznacza on, że rekord nie istnieje w bazie; wynik DAO zależy od SELECT. Wyjątek przy zwykłym braku wpisu nie jest potrzebny — to normalny przepływ, a nie błąd. Brak rekordu w bazie zachowuje dotychczasową semantykę wyjątku właściwej metody.
- Globalne zero: pominąć odczyt i zapis cache, a istniejące wpisy oczyścić zgodnie z uzgodnieniem o ponownym włączeniu. Semantykę zera w limicie na encję trzeba jeszcze ustalić. Nieograniczony limit oznacza brak limitu liczby wpisów magazynu, nie faktycznie nieskończoną pamięć.

Sama pojemność jako powód odmowy wpisu może być dla kodu aplikacji przezroczysta; diagnostycznie przydatne mogą być liczniki trafień, braków i odmów bez logu na każdy rekord, zwłaszcza w dużych pętlach. To opcja do rozważenia, nie obowiązkowe API.

### Konsekwencja `FOR UPDATE` przy pełnym cache

Ten wariant chroni **wpisy, które już są w cache**, przed usunięciem z powodu kolejnych dopisań. Nie rozwiązuje przypadku, w którym `FOR UPDATE` dotyczy rekordu jeszcze nieobecnego, a limit już jest pełny. Obiekt zostanie zablokowany i zwrócony, ale nie będzie wpisany do cache. Drugie `getForUpdate(id)` w tej samej transakcji nie znajdzie go w zwykłym magazynie i bez dodatkowego mechanizmu może zwrócić inną instancję, tracąc widoczność niezapisanych zmian pierwszej.

Zatem wcześniejsze oczekiwanie `$a === $b` może obowiązywać albo **warunkowo: gdy obiekt jest w cache**, albo bezwarunkowo przy włączonym cache po dodaniu dodatkowego mechanizmu dla obiektów blokowanych. Dodatkowy rejestr silnych referencji obchodzi twarde limity pamięci; rejestr słabych referencji wymaga odrębnej analizy i testów. Wyłączony cache ma zgodnie z wcześniejszym założeniem zwracać niezależne instancje; nie należy go przypadkiem włączyć ponownie przez rejestr transakcyjny.

### Zmiana limitów w trakcie pracy — kwestia do ustalenia

Przy obniżeniu dodatniego limitu poniżej liczby obecnych wpisów możliwe są: natychmiastowe usunięcie nadmiaru według określonej kolejności, albo zachowanie obecnych wpisów i odmowa nowych do chwili, gdy liczba spadnie. Ta druga opcja najwierniej zachowuje założenie o nieusuwaniu istniejących danych, lecz nowy limit jest wtedy czasowo przekroczony; `0` globalne pozostaje osobnym, uzgodnionym wyłączeniem i czyszczeniem. Ponowne zwiększenie nie przywraca usuniętych wpisów.

### Testy

- Wypełnienie pojedynczej encji i całego magazynu, potwierdzenie zachowania starych wpisów, braku nowych i dostępu do innych encji przy wolnej pojemności globalnej.
- Brak wpisu jest `null` wyłącznie w API magazynu; wygenerowany `get(id)` rzeczywiście pyta bazę, a materializacja istniejącego wiersza nie robi SELECT dla każdego rekordu.
- `0`, dwa dodatnie limity, brak limitu; obniżenie i podwyższenie limitów, odłączenie istniejących referencji oraz rollback.
- `FOR UPDATE` po wyczerpaniu limitu: powtórne pobranie przed i po setterze, a także w kolejnej transakcji; sprawdzić tożsamość zgodnie z uzgodnioną polityką i rzeczywistą blokadę na MySQL.
- Domyślne 100/10 000: zbiór ponad 100 tys., pamięć, liczba zapytań i wpływ kolejności danych. Strategia pierwszych wpisów może uprzywilejować dane dawno nieużywane; porównać eksperymentalnie z alternatywami.

## 17. Tura 11 — uzgodniona tożsamość i duże wyniki MySQL

Użytkownik akceptuje, że powtórne `getForUpdate(id)` daje tę samą instancję tylko, jeśli pierwszy obiekt jest nadal w cache; programista musi znać to ograniczenie. Obejmuje to brak wpisu wynikający z pełnego cache oraz przypadki jego wyłączenia, wyczyszczenia lub rollbacku. Jeżeli przy pełnym cache programista nadal trzyma pierwszy obiekt i zmienia go bez zapisu, ponowne pobranie może zwrócić odrębny obiekt i nie zobaczyć jego niezapisanych zmian. To konsekwencja uzgodniona, nie błąd do naprawienia ukrytym rejestrem silnych referencji.

### Co ograniczają ustalone limity

Domyślne 100 na encję i 10 000 globalnie ograniczają **liczbę obiektów przechowywanych przez nowy cache**, pod warunkiem że wszystkie używane DAO po regeneracji korzystają z centralnego magazynu i limity nie są przejściowo przekroczone po obniżeniu. Nie ograniczają rozmiaru pojedynczego obiektu ani pól typu JSON/BLOB, tablic aplikacji, obiektów utrzymywanych przez zmienne użytkownika, buforów PDO i narzędzi raportowych. Przykład: 100 obiektów z dużymi polami może zajmować więcej pamięci niż tysiące małych.

### Obecne wykonanie kolekcji MySQL

1. Metoda tworząca kolekcję wykonuje `DB::query()`. `query()` przygotowuje statement, wywołuje `rewind()` (`execute()`), a następnie dla SELECT wykonuje osobne `SELECT FOUND_ROWS()` i zapisuje wynik w `rowAffected`.
2. `foreach` wywołuje `Collection::rewind()`, które znowu woła `DB::rewind()`, tj. ponownie `execute()` tego samego statementu, i pobiera pierwszy wiersz.
3. `nextRecord()` pojedynczo wykonuje `fetch()`, ale MySQL PDO ma jawnie włączony `MYSQL_ATTR_USE_BUFFERED_QUERY`, więc pobieranie wierszy w PHP pojedynczo nie dowodzi strumieniowania całego wyniku ze sterownika.
4. `Collection::count()` deleguje do `DB::count()` i zapisanego `rowAffected`. Przy ponownym `rewind()` wynik `rowAffected` nie jest w tym kodzie ponownie wyliczany, mimo ponownego wykonania zapytania. Wniosek: liczba po ponownym wykonaniu może pochodzić z pierwszego wykonania; nie określa to jeszcze zachowania `FOUND_ROWS()` dla wszystkich rodzajów SQL — wymaga testów z konkretną wersją MySQL.

Pierwsze wykonanie i ponowne wykonanie mogą różnić się nie tylko kosztem, ale także wynikiem pod wpływem współbieżności, izolacji, zmiany parametrów lub stanu bazy. Przy `FOR UPDATE` pierwsze wykonanie następuje już podczas tworzenia kolekcji; drugie podczas iteracji. Projekt powinien jasno określić moment blokowania i zakres transakcji. Sama zmiana `Collection::rewind()` może zmienić semantykę istniejących aplikacji i innych `DataSource`, dlatego nie należy jej proponować bez testów i ustalenia kontraktu.

### Warianty przetwarzania 100 tys. rekordów

**A. Zostawić buforowany wynik PDO i ograniczyć cache DAO.** Minimalny wpływ na `foreach`, `count()`, wielokrotną iterację i dodatkowe zapytania. Rozwiązuje rosnącą liczbę DAO w cache, ale bufor całego wyniku nadal może być duży. Dla umiarkowanych wierszy może być wystarczający — wymaga pomiaru, nie założenia.

**B. Oddzielny jawny tryb zapytania niebuforowanego.** Zachować dotychczasowe zachowanie jako domyślne, a dla dużych odczytów oferować opcję strumieniową. Podczas aktywnego wyniku trzeba zaprojektować obsługę innych zapytań na tym samym połączeniu, przerwania pętli, zwolnienia statementu, wyjątku, `count()` i ponownej iteracji. Szczególnie istotne: obecny `query()` wykonuje `SELECT FOUND_ROWS()` na tym samym statycznym PDO przed zużyciem pierwszego wyniku, co może kolidować z niebuforowanym wynikiem. Nie rozwiązuje tego samo ustawienie atrybutu. Oddzielne połączenie zmienia semantykę transakcji/blokad i nie jest przezroczystym zamiennikiem dla `FOR UPDATE`.

**C. Przetwarzanie stronami w obrębie modeli DAO.** Zwracać porcje wyników po stabilnym kluczu i dla każdej użyć normalnego `foreach`. Może ograniczyć wielkość bufora PDO bez nowego sterownika niebuforowanego. Wymaga jawnego porządku, semantyki dodania/usunięcia rekordów pomiędzy stronami, obsługi PK złożonych oraz decyzji o czasie trwania transakcji i blokad. Offset ma inne koszty i zachowanie pod zmianami danych. Metoda stronicowania nie jest automatycznie zgodna z istniejącym `count()` i powtórnym `foreach`.

Wstępna rekomendacja: nie zmieniać buforowania domyślnie. Zmierzyć wariant A na reprezentatywnych 100 tys. rekordów, a niezależnie zaprojektować B albo C jako jawne rozwiązanie dla zbiorów, które nadal przekraczają budżet pamięci. Dla każdej opcji osobno przetestować scenariusze zagnieżdżonych zapytań i blokad.

### Pomiary

Testy na odizolowanej bazie MySQL, bez danych produkcyjnych; co najmniej wąskie i szerokie wiersze z JSON, 100 tys. różnych PK. Każdy wariant w nowym procesie: limit cache 0, domyślny 100/10 000 i bez limitu; pomiar przed `query`, po `query`, po rozpoczęciu `foreach`, co pewną liczbę wierszy i po zwolnieniu kolekcji. Raportować `memory_get_usage`/peak oraz pamięć procesu, licznik obiektów w cache, czas i liczbę wykonań SQL; zapisać wersję PHP, PDO driver, MySQL, ustawienia izolacji i buforowania. Pomiar pamięci PHP może nie obejmować identycznie wszystkich alokacji sterownika — zestawiać go z pamięcią procesu.

Oddzielne testy: `toArray()` i aplikacja utrzymująca obiekty, kolejny `foreach`, przerwanie pętli, dodatkowe SQL w pętli, `count()` przed i po iteracji, transakcja `FOR UPDATE` i rollback. Raportowanie w Nagare `RaportBlikExcel` samo buduje arkusz, więc jego pamięć nie może być przypisana wyłącznie DAO.

Nie uruchomiono tych pomiarów: PHP i testowa baza MySQL nie są dostępne w dotychczasowym środowisku analizy. Na tym etapie nie można podać rzeczywistych wartości pamięci ani przesądzić, że zmiana buforowania jest konieczna w konkretnym wdrożeniu.

## 18. Tura 12 — dwukrotne wykonanie i dodatkowe odczyty

Użytkownik wskazał, że podczas iteracji, niezależnie od liczby rekordów, nie wykonuje dodatkowych odczytów z bazy. To upraszcza rozważenie trybu niebuforowanego, ale nie rozstrzyga jeszcze, czy w pętli bywają wykonywane zapisy lub inne zapytania; należy to potwierdzić przed określeniem ograniczeń nowego trybu.

### Potwierdzona ścieżka

Dla `PolisaD24::pobierzDoRaportu()` i innych metod, które wywołują `query()` przed skonstruowaniem `Collection`:

1. `PolisaD24.php:45` wywołuje `query(SELECT ...)`.
2. `mysql/DB.php:58` wywołuje `rewind()`, a to wykonuje `PDOStatement::execute()` (`:44`). To pierwsze wykonanie SELECT.
3. `query()` uruchamia także osobne `SELECT FOUND_ROWS()` dla wyliczenia liczby; jest to inne zapytanie niż powyższy SELECT.
4. Pierwszy `foreach` wywołuje `Collection::rewind()` (`Collection.php:73–77`), a ono ponownie `DB::rewind()` i `PDOStatement::execute()`. To drugie wykonanie tego samego SELECT, a nie odczyt raz zbuforowanego wyniku.

Tak wynika ze statycznego kodu; logu serwera MySQL ani pomiarów czasu i pamięci jeszcze nie mamy. Nie da się na tej podstawie przypisać konkretnego kosztu ani twierdzić, że sterownik eliminuje drugie wykonanie. Może działać cache stron danych, planów lub inne mechanizmy na serwerze, ale nie jest to gwarantowane ani równoznaczne z pominięciem `execute()`. Buforowanie wyniku PDO odpowiada za sposób przechowywania wyniku po stronie klienta; nie usuwa drugiego jawnego `execute()` w kodzie frameworka.

Zagrożenia do pomiaru: dwa uruchomienia zapytania i wynikający z tego czas/obciążenie/transfer; przy dużym buforowanym wyniku również duża pamięć. Nie zakładamy, że dwa pełne bufory jednocześnie pozostają w pamięci ani że szczyt jest dokładnie dwukrotny: to zależy od implementacji i czasu zwolnienia zasobów. Przy FOR UPDATE dwa wykonania w tej samej transakcji mogą mieć konsekwencje dla czasu i zakresu blokad; fakty trzeba wykazać testem.

### Kierunki korekty pierwszego `foreach`

**Wariant A — wykorzystać już wykonany wynik dla pierwszej iteracji.** Po `query()` statement jest przygotowany i wykonany; pierwszy `Collection::rewind()` mógłby rozpocząć pobieranie bez ponownego `execute()`. Kolejny `foreach` mógłby zachować dotychczasowe ponowne wykonanie. Należy zdefiniować zachowanie, gdy źródło przed utworzeniem kolekcji zostało już częściowo użyte przez `nextRecord()` lub `current()`; nie zakładać, że pierwszy `rewind` zawsze oznacza nietknięty wynik. Trzeba uwzględnić wszystkie implementacje `DataSource`, a nie tylko MySQL, ponieważ `Collection` jest ogólna.

**Wariant B — opóźnić wykonanie SELECT do pierwszej iteracji.** W naturalny sposób usuwa pierwsze zbędne wykonanie, ale zmienia moment błędów, zapytania, dostępności `count()` i uzyskania blokad. Szczególnie istotne przy `FOR UPDATE`, które dziś wykonuje się już w `query()`. Nie rekomendować jako przezroczystej poprawki bez decyzji.

**Wariant C — zachować obecną semantykę i udostępnić nowy jawny tryb.** Mniejsze ryzyko zmiany istniejących ścieżek, ale podwójne wykonanie pozostaje domyślnie. Wymaga API trybu, które nie komplikuje typowego użycia.

Wstępnie rekomendować analizę A: utrzymać wykonanie i blokadę w `query()`, a uniknąć ponownego wykonania podczas pierwszego `foreach`, gdy można udowodnić, że wynik nie był używany. Ustalić semantykę ponownej iteracji i częściowo zużytego źródła; odczyt wiersza, `count()`, iteracja bez wcześniejszego `query()`, wyjątki i źródła inne niż MySQL wymagają testów. Może być potrzebny nowy opcjonalny kontrakt lub mechanizm w źródle danych, bez zmiany obecnego interfejsu; szczegóły pozostają otwarte.

### Testy

- Test integracyjny z licznikiem zapytań lub logiem kontrolowanego MySQL: po `query` i pierwszym `foreach` policzyć wykonania głównego SELECT oraz `FOUND_ROWS()` osobno, następnie powtórzyć `foreach`.
- Pierwszy wynik i ponowny SELECT przy świadomie zmienionym stanie bazy, z ustalonym poziomem izolacji; odczyt i blokujący odczyt w dwóch niezależnych sesjach.
- `query`, ręczne `nextRecord`, następnie kolekcja; `current()` przed foreach; `count()` przed i po; przerwanie i druga iteracja; źródła tablicowe i `CollectionDB`.
- Mierzyć czas, liczbę zapytań i pamięć procesu przy wąskich i szerokich wierszach. Nie przyjmować skali oszczędności przed uruchomieniem.

## 19. Tura 13 — ponowny `foreach` bez kolejnego SELECT

Jest to możliwe, jeśli wynik zostanie zachowany w postaci pozwalającej ponownie odczytać wiersze. Aktualny MySQL DB używa `PDO::CURSOR_FWDONLY` i implementuje `rewind()` przez ponowne `execute()`. Sam fakt buforowania wyniku PDO nie dowodzi, że publiczne API bieżącego sterownika PDO MySQL umożliwia przestawienie wskaźnika na pierwszy wiersz bez SQL. PDO definiuje ogólną opcję `PDO::CURSOR_SCROLL`, ale trzeba sprawdzić jej rzeczywiste wsparcie w używanej wersji PDO MySQL; nie można zakładać, że wystarczy zmienić stałą. Źródła: [PDO constants](https://www.php.net/manual/en/pdo.constants.php), [PDOStatement::fetch](https://www.php.net/manual/en/pdostatement.fetch.php).

### Warianty

1. **Przewijany bufor wyniku na poziomie sterownika.** Jeśli dostępny i sprawdzony dla docelowego sterownika, pierwszy SELECT tworzy bufor, a każde `foreach` przestawia wskaźnik na początek. Wymaga utrzymania w pamięci buforowanego wyniku przez życie kolekcji. Dokumentacja MySQLi opisuje jawne `data_seek()` dla buforowanego wyniku, ale obecny framework korzysta z PDO; zmiana na MySQLi oznacza zmianę implementacji sterownika i testy zgodności parametrów, transakcji i wyjątków. [mysqli_stmt::data_seek](https://www.php.net/manual/en/mysqli-stmt.data-seek.php).
2. **Buforowanie surowych wierszy w `braga/db`.** Zapisać wiersze jako tablice i przewijać pozycję we własnym buforze; DAO nadal mogą być tworzone pojedynczo. Zużycie pamięci rośnie wraz z wielkością wyniku; równoległy bufor PDO i tablice PHP mogą podnieść szczyt pamięci. Wynik należy jawnie zwolnić po zakończeniu użytkowania. Nie należy mylić tego z cache obiektów DAO.
3. **Zapis wyniku w tymczasowym pliku.** Pozwala ograniczyć pamięć RAM i przewijać bez drugiego SQL, ale wymaga bezpiecznej obsługi plików, sprzątania także po błędach, limitu dysku i oceny kosztu I/O oraz poufności danych. Nie jest obecnie rekomendowany jako domyślny.
4. **Strumień jednokrotnego przejścia.** Najmniej retencji wyniku, ale bez zachowania wierszy nie można powtórzyć iteracji po tej samej migawce; trzeba odrzucić drugą iterację albo jawnie ponowić SELECT. To różne semantyki, które należy udostępnić i opisać.

### Konsekwencje semantyczne

- Ponowna iteracja bufora zwraca **ten sam zestaw surowych wierszy** z pierwszego zapytania. Nie jest odświeżeniem bazy; nowe, zmienione i usunięte rekordy od tamtego czasu nie będą w nim odzwierciedlone. Jeżeli potrzebny jest aktualny wynik, musi istnieć jawne ponowne wykonanie zapytania.
- Ponowne odczytanie tych samych wierszy nie gwarantuje identycznych wartości pól w DAO: przy cache `getByDataSource()` może zwrócić istniejący zmieniony obiekt; przy cache wyłączonym powstanie kolejny obiekt. Kontrakt materializacji i polityki cache wymagają niezależnego doprecyzowania.
- `FOR UPDATE`: powtórne przeczytanie wierszy z bufora **nie uzyskuje ponownie blokady**. Po commit/rollback iteracja nie może dawać obiektom ważnej flagi; w kolejnej transakcji wymagane ponowne blokujące SQL. Iteracja w tej samej transakcji również zależy od ważności połączenia i blokady.
- Częściowe czytanie, `current()` przed foreach, drugi foreach po `break`, pusta kolekcja, współbieżne iteratory i `count()` wymagają jawnych testów. Dodatkowo zmienia się dotychczasowe zachowanie, w którym `foreach` ponawia SQL i może zobaczyć inny zbiór.

Wstępna rekomendacja: najpierw sprawdzić technicznie możliwość przewinięcia buforowanego wyniku PDO MySQL w docelowej wersji PHP. Jeżeli brak wsparcia, porównać koszt bufora własnego z ewentualnym sterownikiem MySQLi; nie przyjmować żadnej z nich jako pewnej bez prototypu. Równolegle zachować możliwość jawnego odświeżenia SQL i określić zachowanie zbiorów większych niż budżet pamięci. Nie wykonano testów PHP/MySQL w obecnym środowisku.

## 20. Przygotowanie testu PDO MySQL

Po uzyskaniu dostępu do WSL poza sandboxem potwierdzono działające Ubuntu i kontener `php83`; `docker exec php83 php -v` wskazuje PHP 8.3.38, a lista rozszerzeń obejmuje `PDO`, `pdo_mysql`, `mysqlnd` i `mysqli`. Wcześniejsze uwagi o niedostępnym PHP dotyczyły wyłącznie dostępu z pierwotnego sandboxa i nie są już aktualne. Połączenia z bazą nie przetestowano; potrzeba wskazania konfiguracji połączenia lub danych dostępowych bez ujawniania hasła w czacie.

Pierwszy test można wykonać wyłącznie SELECT-em zwracającym kilka stałych wierszy: sprawdzić PDO forward-only, próbę kursora przewijanego i orientacji fetch, a także MySQLi buffered `data_seek`, przy osobnym odnotowaniu wersji PHP/sterownika/serwera, zachowania i błędów. Test nie musi tworzyć ani modyfikować tabel. Pomiar liczby rzeczywistych zapytań i integracja z `Collection` wymagają dodatkowej obserwacji lub odpowiednio zaaranżowanego eksperymentu, a test blokad wymaga dwóch połączeń oraz wyizolowanych danych testowych i ustalenia uprawnień.

## 21. Wyniki testu PHP 8.3 i MySQL — kursor oraz `Collection`

Test wykonano na udostępnionym przez użytkownika MySQL `server.home.arpa`, schemat `test`, z kontenera `php83`. Środowisko: PHP 8.3.38, PDO MySQL z mysqlnd 8.3.38, serwer MySQL 8.4.11. Użyto SELECT ze stałymi oraz zmiennej sesyjnej; nie tworzono tabel ani nie zmieniano danych w schemacie.

### PDO i MySQLi

Zapytanie testowe: `SELECT 10 AS n UNION ALL SELECT 20 UNION ALL SELECT 30`. Dla buforowanego PDO wynik dla `CURSOR_FWDONLY` i `CURSOR_SCROLL`: pierwsze `fetchAll(PDO::FETCH_COLUMN)` dało `[10,20,30]`; po wyczerpaniu wyniku `fetch(PDO::FETCH_ASSOC, PDO::FETCH_ORI_ABS, 0)` zwróciło `false`, podobnie kolejny `fetch()`.

Dodatkowo po ponownym wykonaniu SELECT w trybie `CURSOR_SCROLL`: zwykły pierwszy fetch zwrócił `10`, następny fetch z orientacją `FETCH_ORI_ABS, 0` zwrócił `20`, a `FETCH_ORI_FIRST` zwrócił `30`. Ten sam wynik uzyskano przy `PDO::ATTR_EMULATE_PREPARES = true` i `false`. W tym środowisku testowane orientacje działały więc jak kolejne odczyty do przodu, a nie jak przewijanie do początku. Jest to wynik konkretnego sterownika i testu, nie twierdzenie o każdej wersji PDO MySQL.

Buforowany MySQLi: `query($sql, MYSQLI_STORE_RESULT)`, `fetch_all()`, następnie `data_seek(0)` zwróciło `true`, a drugie `fetch_all()` zwróciło ponownie wiersze `10,20,30`, bez ponownego jawnego wywołania SELECT. Wyniki PDO i MySQLi używały oddzielnych połączeń; porównano funkcję przewijania, nie koszt pamięci ani pełną kompatybilność sterowników.

### Rzeczywista `braga/db/Collection`

Uruchomiono istniejące `BragaDB/src/Collection.php` i `BragaDB/src/mysql/DB.php` z małą atrapą DAO oraz atrapą samego `Benchmark::add`. Zapytanie składało się z trzech wierszy, każdy zwiększał zmienną sesyjną `@braga_test_counter` o 1. Tak można odróżnić kolejne wykonania bez zapisywania do tabel:

| Etap | Wartość zmiennej | Obiekty otrzymane w pętli |
| --- | ---: | --- |
| po `DB::query()` | 3 | — |
| po pierwszym `foreach` | 6 | 4, 5, 6 |
| po drugim `foreach` | 9 | 7, 8, 9 |

To potwierdza w tym środowisku, że SELECT został wykonany raz podczas `query()` i ponownie przy każdym `foreach`. Nie mierzy liczby ani czasu zapytań `FOUND_ROWS()` i nie testuje produkcyjnego DAO, blokad, pamięci 100 tys. rekordów ani równoległych transakcji.

### Wniosek do projektu

Bezpośrednie przewinięcie przez sprawdzone wywołania PDO MySQL nie zadziałało; prosta zmiana `CURSOR_FWDONLY` na `CURSOR_SCROLL` nie jest w tym środowisku rozwiązaniem. MySQLi z buforowanym wynikiem ma działające przewijanie, ale zmiana sterownika wymaga osobnego sprawdzenia zgodności i skutków transakcyjnych. Alternatywą jest jawny bufor wierszy lub tryb jednorazowego strumienia. Nadal konieczne są testy zachowania `FOR UPDATE`, aktualności wyniku, zużycia pamięci oraz rzeczywistej liczby wykonywanych SQL.

## 22. Działający POC: `foreach` z przewijaniem wyniku

Plik: `BragaTools/poc/przewijana-kolekcja-mysqli.php`. Jest to osobny eksperyment, nie zmiana `braga/db` ani generatora. `BufferedRows` implementuje `Iterator` i `Countable`: `rewind()` dla niepustego wyniku wywołuje `mysqli_result::data_seek(0)`, a `next()` pobiera kolejny wiersz. Pusty wynik jest obsłużony osobno. Wynik SQL jest buforowany przez `MYSQLI_STORE_RESULT`; POC nie tworzy ani nie modyfikuje tabel. Hasło pobiera ze zmiennej środowiskowej `BRAGA_POC_PASSWORD`; host, port, użytkownik i schemat również można ustawić zmiennymi `BRAGA_POC_*`.

Uruchomiono w kontenerze PHP 8.3.38 przeciw MySQL 8.4.11. Główny SELECT zwraca trzy wiersze i zwiększa zmienną sesyjną raz na wiersz. Wynik: pierwsza pętla `[1,2,3]`, druga `[1,2,3]`, pętla przerwana po pierwszym wierszu `[1]`, następna pełna `[1,2,3]`; liczba wyliczeń zmiennej wyniosła nadal 3. Pusta kolekcja działała w dwóch pętlach, `count()` wskazał odpowiednio 3 i 0. POC zakończył się `OK`. To potwierdza w tym środowisku, że te pętle odczytały ten sam bufor bez ponownego wykonania głównego SELECT; osobne zapytania testu obejmowały ustawienie i odczyt zmiennej oraz sprawdzenie pustego zbioru.

Ograniczenia: POC zwraca tablice, nie DAO; używa MySQLi, a nie aktualnego PDO MySQL; wynik w całości pozostaje w buforze klienta. Nie bada jednoczesnych/zagnieżdżonych iteracji po tej samej instancji, pamięci dużych wyników, parametrów zapytania, wyjątków, transakcji ani `FOR UPDATE`. Samo przewinięcie wyniku nie odnawia blokady i nie pobiera nowych danych. Rozważenie zmian we frameworku i generatorze następuje osobno.

## 23. Analiza wdrożenia przewijalnego wyniku z zachowaniem zgodności

### Zakres i kryteria zgodności

POC pokazuje możliwość przewinięcia **buforowanego wyniku MySQLi** bez kolejnego SELECT, a nie gotową implementację `DataSource`. Analiza poniżej obejmuje zmiany we frameworku, generatorze i istniejących aplikacjach. Zmiany kodu nie zostały wykonane. Cel: zachować istniejące `foreach`, `new Collection($db, $prototype)`, `DAO`, typy zwracane i dotychczasowe aplikacje; nową semantykę wybierać jawnie, dopóki nie zostanie uzgodniona zmiana domyślna.

Ważne rozróżnienie: zachowanie **sygnatur** nie zapewnia zgodności **zachowania**. Dzisiaj `rewind()` ponownie wykonuje SQL, a POC ponownie czyta wynik poprzedniego SQL. Ten sam kod aplikacji mógłby więc otrzymać inne dane po aktualizacji bazy. To świadoma zmiana semantyki, także jeśli interfejs PHP pozostaje identyczny.

### Obecne zależności utrudniające bezpośrednią podmianę PDO na MySQLi

- `mysql/DB.php` przechowuje statyczne połączenie typu `?PDO` oraz `?PDOStatement`; różne instancje `DB` i wywołania statyczne `startTransaction`/`commit`/`rollback` korzystają z tego samego uchwytu.
- Generator i ręczny kod jawnie importują `braga\db\mysql\DB` i tworzą `new DB()`. Metody biznesowe również wywołują statyczne transakcje tej klasy. Samo przestawienie generatora na inną klasę nie zmieni ręcznych metod w `obj` ani wywołań transakcji.
- `setParam($name, $value, int $type = PDO::PARAM_STR)` jest w `DataSource` i kodzie DAO, które generuje nazwane znaczniki `:ID` oraz `PDO::PARAM_LOB`. Przeniesienie do MySQLi wymaga bezpiecznej obsługi nazwanych parametrów, ich powtórzeń, kolejności, typów i danych binarnych. Naiwne zastępowanie tekstu może zmienić literały i komentarze; nie interpolować niezaufanych wartości do SQL. Rozwiązanie wymaga własnego poprawnego leksera albo sprawdzonej warstwy parametrów i testów. Nie zakładamy, że API PDO i MySQLi da się zamienić samą zmianą nazwy klasy.
- `MySQLMetaData` przyjmuje `PDOStatement` i używa `getColumnMeta()`; potrzebny odpowiednik mapujący metadane MySQLi do istniejącego `DataSourceMetaData`, z porównaniem nazw, długości, typów, aliasów i powtórzonych nazw kolumn.
- `f($index)` dziś działa zarówno dla indeksów liczbowych, jak i nazw, bo domyślne `PDOStatement::fetch()` zwraca `PDO::FETCH_BOTH`. POC używa `fetch_assoc()` i nie zachowuje tej cechy. Dopasować kształt i typy wyników, zachowanie `null`, duplikatów kolumn, DECIMAL, BLOB, dat, UTF-8 i dużych liczb.
- `getRowAffected()`/`count()`, `getLastInsertID()`, obsługa parametrów, `setLimit()`, inicjalizacja połączenia, ponowne połączenie oraz tłumaczenie wyjątków muszą przejść testy równoważności. Obecny MySQL DB dla SELECT korzysta z `SELECT FOUND_ROWS()` i zapisuje wynik przy `query()`; nie należy bez analizy utożsamić tego zawsze z `mysqli_result::num_rows`, zwłaszcza dla `LIMIT` i specjalnych zapytań. Dla DML obecny kod mapuje `rowCount() == 0` na `1`, co może być wykorzystywane przez wygenerowane DAO; zachować lub osobno uzgodnić zmianę, nie przenosić nieświadomie.
- `composer.json` frameworka wymaga `ext-pdo`, ale nie deklaruje `ext-mysqli`. Wariant MySQLi wymaga odpowiedniej zależności/warunku instalacji oraz zasad działania, gdy rozszerzenie jest nieobecne.

Najpoważniejsze ryzyko: PDO i MySQLi oznaczają **osobne połączenia**. Jeśli `DB::startTransaction()` rozpocznie transakcję na PDO, a SELECT FOR UPDATE kolekcji odbędzie się przez MySQLi, to blokada nie należy do tej transakcji. Trzeba używać jednego spójnego połączenia i jednego zarządcy transakcji dla wszystkich operacji w danej jednostce pracy. Dzielenie połączenia wyłącznie dlatego, by łatwo przewijać wynik, nie jest zgodnym rozwiązaniem dla `FOR UPDATE`.

### Wariant A — PDO i własny bufor surowych wierszy

Pozostawić dotychczasowe połączenie i wykonywanie SQL przez PDO. Dodać opcjonalne źródło danych lub tryb `mysql/DB`, które po jednym `query()` zachowuje surowe wiersze wraz z metadanymi w strukturze umożliwiającej ustawienie pozycji na początek; `rewind()` przewija bufor, `nextRecord()` ustawia bieżący wiersz, `f()` udostępnia kolumny. `Collection` może zachować obecny publiczny konstruktor i interfejs `DAO`; jej obecne `rewind()` będzie wywoływać przewijanie danego źródła, a nie nowe SQL.

Plusy: to samo połączenie PDO i ta sama transakcja, istniejące parametry i wykonanie SQL, brak przepisywania całego sterownika do MySQLi. Minusy: dodatkowa reprezentacja wierszy w PHP, możliwe jednoczesne istnienie bufora PDO i bufora frameworka, wzrost i szczyt pamięci zależne od typu danych; potrzeba testów i zamknięcia zasobów. Można badać sposób ograniczenia podwójnego buforowania, ale nie obiecywać braku podwójnej pamięci ani niebuforowanego transferu bez pomiarów. Bufor musi przechować nie tylko pola widziane przez DAO, ale również zgodność `f()` i metadane; wiersze nie są tym samym co cache DAO.

Sposoby udostępnienia: opcjonalny wrapper `DataSource` po `query()` albo jawny tryb instancji `DB` ustawiony przed wykonaniem zapytania; dokładne API pozostaje do projektu. Wrapper musi uwzględnić, że interfejs `DataSource` zawiera statyczne metody transakcyjne i konfiguracji, aby nie sugerować innego połączenia. Rozmiar wyniku nie może niejawnie przełączać semantyki ponownej iteracji: po przekroczeniu budżetu jawny błąd lub osobno wybrany tryb są czytelniejsze niż ciche ponowienie SELECT.

### Wariant B — pełny adapter MySQLi na jednym połączeniu

Zbudować implementację `DataSource` opartą o MySQLi: `query()` wykonuje SQL i zachowuje buforowany wynik, `rewind()` przewija `mysqli_result`, `nextRecord()` czyta wiersz, `f()` zachowuje zgodny kształt, a transakcje korzystają z **tego samego uchwytu MySQLi**. To rozwinięcie POC, ale zakres jest szerszy: parametry, wyjątki, metadane, liczba wierszy, init, transakcje, insert ID, typy i zależności z poprzedniej sekcji.

Możliwa jest nowa klasa wybierana jawnie dla całej jednostki pracy albo wewnętrzny backend pod istniejącą fasadą `mysql\DB` wybierany przed rozpoczęciem użycia. Zastąpienie tylko SELECT-ów lub samych wygenerowanych DAO nie gwarantuje transakcyjności; istniejący kod aplikacji i wygenerowany muszą używać tego samego zaplecza. Konfiguracja starego DSN PDO musi zostać jawnie odwzorowana lub rozszerzona bez ujawniania poświadczeń. Migrację klas ręcznych, typowań i konfiguracji trzeba oszacować w projektach.

Nie należy zakładać, że `mysqli_result::data_seek()` z POC automatycznie rozwiązuje wszystkie warianty prepared statements i parametrów. POC używał `mysqli::query()` bez parametrów. Trzeba przetestować także `mysqli_stmt` dla nazwanych parametrów przeniesionych z API, `store_result`/`get_result`, puste wyniki, BLOB, sterownik mysqlnd, błędy i żywotność statementu.

### Wariant C — istniejące PDO i ponowne SQL

Pozostawić obecne działanie dla starych wywołań i ewentualnie ograniczyć tylko pierwsze zbędne wykonanie, wykorzystując jeszcze nieprzeczytany wynik `query()` na pierwszym `foreach`. Kolejne przebiegi nadal wykonują SQL; wariant nie realizuje wymogu ponownej iteracji **bez** zapytania, ale stanowi kompatybilny punkt odniesienia do migracji i kosztów. Przypadek częściowo zużytego `DataSource` wymaga sprecyzowania.

### Porównanie

| Kryterium | A: PDO + bufor frameworka | B: MySQLi na całej jednostce pracy | C: obecne PDO |
| --- | --- | --- | --- |
| Powtórny foreach bez SQL | Tak, po przygotowaniu bufora | Tak, dla przetestowanego bufora; pełny adapter wymaga testów | Nie |
| Ta sama transakcja co istniejący PDO DB | Tak, jeśli bufor powstaje z tego uchwytu | Tylko gdy wszystkie operacje jednostki pracy używają tego samego MySQLi | Tak, w obecnym modelu |
| Kompatybilność parametrów i metadanych | W dużej mierze wykorzystuje istniejące wykonanie; bufor i metadane należy sprawdzić | Wymaga warstwy zgodności i testów | Istniejąca |
| Pamięć | Wynik w pamięci, możliwy koszt dodatkowej kopii PHP | Bufor wyniku MySQLi; rzeczywisty koszt do pomiaru | Bufor PDO, bez własnego bufora |
| Wpływ na kod aplikacji | Potencjalnie opt-in w miejscu tworzenia źródła, nowe API jeśli potrzebne | Potencjalnie szeroka zmiana konfiguracji/backendu i ręcznego kodu | Minimalny |

### `FOR UPDATE`, transakcja oraz wyniki buforowane

Przewijanie bufora nie wykonuje SQL i **nie odnawia ani nie uzyskuje ponownie blokady**. Dla kolekcji z `FOR UPDATE` potrzebne jest potwierdzenie, że wynik pochodzi z poprawnie wykonanego SQL na tym samym połączeniu, a od jego wykonania trwa ta sama ważna transakcja. Po commit/rollback lub wymianie połączenia bufor można rozważać jako zwykłą historyczną migawkę, ale nie wolno oznaczać odczytanych z niego DAO jako aktualnie zablokowanych.

Rekomendowany bezpieczny wariant do uzgodnienia: blokująca kolekcja powinna odrzucić ponowną materializację po wygaśnięciu pierwotnego kontekstu transakcji, zamiast po cichu tworzyć obiekty z `forUpdate=true`. Aby uzyskać nową blokadę, programista uruchamia nowe zapytanie `FOR UPDATE` w nowej transakcji. Jest to osobna decyzja od opt-in wyjątku dla wykonania `FOR UPDATE` bez transakcji; należy zapewnić zgodność starych ścieżek i opis migracji.

Przy aktywnym cache i ponownym odczycie wiersza w tej samej transakcji nie wolno ponownie nadpisywać obiektu już oznaczonego ważnym tokenem, bo utracilibyśmy jego niezapisane zmiany. Przy nieobecnym wpisie (pełny/wyłączony cache) możliwe są niezależne instancje zgodnie z uzgodnionym ograniczeniem. Surowe wiersze bufora to migawka; wartości DAO mogą różnić się od niej na skutek cache i setterów. Należy udokumentować obie warstwy.

### Zmiany w `Collection` i kontraktach

Jeśli nowe źródło implementuje istniejące `DataSource` z `rewind()` rozumianym jako przesunięcie wskaźnika, sama sygnatura `Collection` i `DAO` może pozostać bez zmian; obecne wywołanie `database->rewind()` już tworzy punkt integracji. Nie oznacza to automatycznie zgodności semantycznej starych źródeł: ich `rewind()` nadal wykonuje SQL. Jawny wybór trybu jest potrzebny, by aplikacja wiedziała, czy otrzyma migawkę, czy nowy wynik. Możliwe jest dodanie opcjonalnego interfejsu zdolności tylko dla nowych źródeł, bez dopisywania metod do istniejących implementacji `DataSource`; zaprojektować tylko jeśli rzeczywiście potrzebny.

`Collection` jest sama jednym iteratorem: dwa zagnieżdżone `foreach` na tej samej instancji współdzielą pozycję i zakłócają się. POC również nie rozwiązuje tego problemu. Niezależne kursory mogłyby wymagać `IteratorAggregate` lub osobnych iteratorów, co jest odrębną zmianą kontraktu i nie powinno być niejawnie obiecywane. Określić `current()` przed pętlą, częściowe użycie źródła, pusty wynik, `break`, drugi przebieg, `count()` i `toArray()`; ta ostatnia celowo przechowuje obiekty w tablicy.

Osobny wątek: obecna statyczna materializacja przez prototyp nie przenosi kontekstu `forUpdate`. Opcjonalny instancyjny kontrakt lub jawna strategia generowanego DAO nadal jest potrzebna do uzgodnionego traktowania blokad; przewijany `DataSource` sam tego nie naprawia. Nie zmieniać statycznej sygnatury starego `DAO` na instancyjną bez migracji.

### Zmiany w generatorze i migracja aplikacji

1. Dla zwykłego przewijalnego wyniku z nowym źródłem `DataSource` generator nie musi zmieniać samej pętli ani istniejących sygnatur DAO. Trzeba jednak wskazać, **kto wybiera tryb** w miejscach `new DB()` i `query()`: konfiguracja źródła, metoda fabrykująca lub nowe generowane ustawienie. Globalna zmiana domyślna zmieni semantykę iteracji istniejących aplikacji.
2. Wygenerowane DAO należy dostosować do centralnego cache, limitów, odświeżania `FOR UPDATE` i tokenu transakcji; to osobny zakres od przewijania. Kod DAO musi działać z nowym źródłem wierszy oraz zachować PK, dane i tożsamość zgodnie z ustaleniami.
3. Generator `ClassFileGenerator::GO()` nie nadpisuje istniejących `obj`, więc ich ręczne `new DB()`, odczyty i flagi pozostaną bez zmian po regeneracji DAO. Trzeba je zidentyfikować i migrować jawnie tam, gdzie oczekiwana jest nowa semantyka. Automatyczna regeneracja nie wystarczy do zmiany wszystkich kolekcji aplikacji.
4. Wydać najpierw `braga/db` z funkcją i zgodnymi ścieżkami starymi, potem generator deklarujący/udokumentowujący minimalną wersję `braga/db`, następnie regenerować DAO i przeglądać różnice. Stare DAO + nowy framework nadal korzystają ze starych tablic cache i domyślnej semantyki, o ile nie wybiorą nowego trybu; nowe DAO nie mogą być wdrażane ze starszą wersją frameworka, jeśli odwołują się do brakujących klas/metod. Należy sprawdzić scenariusz częściowej regeneracji w jednym projekcie.
5. Inne silniki zachowują dotychczasowe implementacje i zachowanie do osobnego dostosowania; wspólny `DataSource` nie powinien deklarować nowej gwarancji przewijania dla nich bez implementacji i testów.

### Rekomendacja i plan weryfikacji

Rekomenduję etapowy eksperyment **A: PDO z opcjonalnym buforem wierszy**, bo unika natychmiastowej przebudowy połączeń, parametrów i transakcji oraz może zachować interfejsy `Collection` i `DAO`. To rekomendacja do POC i pomiarów, nie potwierdzenie, że będzie oszczędniejszy od MySQLi ani że nada się domyślnie do 100 tys. szerokich wierszy. MySQLi pozostaje wartościowym wariantem B do porównania; nie wdrażać go jedynie dla SELECT-ów z `FOR UPDATE` na oddzielnym połączeniu.

Testy wymagane przed wyborem: rzeczywisty wygenerowany DAO + istniejąca `Collection`; pierwszy/drugi foreach, `break`, pusty wynik, wartości po zmianie bazy i odświeżenie; zmierzyć liczbę wykonań SELECT i osobnego `FOUND_ROWS()`. Dane: nazwane i powtórzone parametry, null, liczby, daty, Unicode, JSON/BLOB, kolumny po numerze i nazwie, metadane, `count` i DML. Testy zgodności starych klas, sterowników i PHP. Na MySQL: dwie sesje, pierwsza i kolejna transakcja, blokada aż do commit/rollback, utrata kontekstu przy przewijaniu; sprawdzić cache pełny i wyłączony. Pomiary 100 tys. wąskich i szerokich rekordów: pamięć PHP i procesu, czas, czas zwolnienia, liczba zapytań i ewentualna podwójna retencja; `toArray()` i pamięć aplikacji osobno. Żaden z tych testów integracyjnych wariantu A lub B nie został jeszcze wykonany.

## 24. Decyzja: PDO i pominięcie pierwszego ponownego SELECT

Użytkownik akceptuje ponowne wykonanie SQL przy drugim i kolejnych wywołaniach `rewind()`; są rzadkie. Pierwsze rozpoczęcie iteracji kolekcji ma wykorzystać wynik SQL wykonanego wcześniej przez `query()` i nie wykonywać go ponownie. PDO pozostaje obecnym sterownikiem. Nie ma potrzeby wprowadzać MySQLi ani własnego pełnego bufora wierszy tylko po to, aby realizować powtórne iteracje bez SQL; wcześniej rekomendowany POC własnego bufora PDO z sekcji 23 nie jest wymagany do tego celu.

### Oczekiwany przebieg typowy

1. `query($sql)` wykonuje SQL tak jak dotychczas; dla SELECT obecny kod dodatkowo wykonuje `SELECT FOUND_ROWS()`.
2. Utworzenie `Collection` nie wykonuje dodatkowego zapytania.
3. Pierwszy `foreach` rozpoczyna odczyt jeszcze nieużytego wyniku `query()` bez ponownego głównego SELECT.
4. Drugi i kolejne `foreach` wykonują ten SELECT ponownie i przechodzą po wyniku nowego wykonania. Mogą zobaczyć inny zbiór, zależnie od transakcji, izolacji i zmian danych; cache DAO może również wpływać na wartości obiektów.

Zachowanie interfejsów `DAO`, `DataSource` i publicznego konstruktora `Collection` pozostaje preferencją. Decyzja dotyczy semantyki **pierwszego rozpoczęcia iteracji nad nietkniętym wynikiem**, nie zwalnia z doprecyzowania wcześniejszego ręcznego pobrania wierszy.

### Możliwe miejsce implementacji

- **Stan w MySQL `DB`:** rozróżnić wynik wykonany i jeszcze niepobrany od wyniku, którego czytanie już rozpoczęto. `rewind()` wykorzystywane przez `query()` nie może pomylić wewnętrznego pierwszego wykonania z przewinięciem używanym przez `Collection`; potrzebny osobny wewnętrzny krok wykonania lub równoważny model stanu. Dla nietkniętego wyniku pierwszy rewind nie wykonuje SQL; po rozpoczęciu czytania kolejny rewind wykonuje SQL. Sama zmiana `Collection` nie powinna bezwarunkowo zakładać, że wszystkie implementacje `DataSource` są w takim samym stanie.
- **Opcjonalna zdolność źródła i obsługa w `Collection`:** nowe API wewnętrzne informuje, czy można bezpiecznie rozpocząć z już wykonanego i nietkniętego wyniku; stare `DataSource` nadal używają dotychczasowego `rewind()`. Zwiększa liczbę elementów, ale wyraźniej ogranicza zmianę zachowania innych źródeł. Należy sprawdzić, czy taki kontrakt faktycznie konieczny zamiast lokalnej zmiany `mysql/DB`.

Nie należy utożsamiać pierwszego wywołania `rewind()` z pierwszym nietkniętym wynikiem bez uwzględnienia `query()`/`nextRecord()` i ewentualnej zmiany parametrów. Przy ponownym `query()` na tym samym `DB` stan musi być zresetowany. Jeśli przed pierwszym `foreach` kod bezpośrednio wykonał `nextRecord()` albo `Collection::current()` już pobrało wiersz, bez ponownego SELECT PDO nie umożliwi powrotu do początku w przetestowanym środowisku; zachowanie dla tego przypadku wymaga decyzji i testów. Puste wyniki, błąd `execute()`, `break` przed końcem i ponowna iteracja też wymagają uwagi.

### Liczba rekordów i `FOR UPDATE`

Po drugim wykonaniu zapytania dotychczasowa `rowAffected` może nadal odzwierciedlać pierwsze `query()`. Projekt musi oddzielnie ustalić, czy i jak aktualizować `count()` po ponownym wykonaniu; nie należy niejawnie zmieniać znaczenia `FOUND_ROWS()` i `LIMIT` bez testów zgodności.

Przy `FOR UPDATE` pierwsza blokada powstaje w czasie `query()`, a pierwszy `foreach` tylko zużywa wynik; po zakończeniu transakcji nie wolno sugerować, że obiekty otrzymane ze starego wyniku nadal są zablokowane. Drugi foreach uruchamia SQL ponownie, dlatego opcjonalna walidacja transakcji musi być wykonywana przed tym wykonaniem. Należy rozstrzygnąć, co zrobić z pierwszym czytaniem wyniku po commit/rollback oraz z drugim foreach w innej transakcji, bez wprowadzania automatycznie nieważnej flagi.

### Testy akceptacyjne

- Rzeczywista `Collection` i MySQL DB: `query()` + pierwszy `foreach` => jeden główny SELECT; drugi i trzeci `foreach` => po jednym dodatkowym SELECT. `SELECT FOUND_ROWS()` liczyć osobno.
- `break`, pusty wynik, częściowo odczytane źródło przed kolekcją, `current()` przed foreach, ponowne `query()`, zmiana parametrów i błąd wykonania; sprawdzić właściwy pierwszy wiersz.
- `count()` przed i po kolejnych przebiegach, w tym zmiana danych oraz LIMIT; testy istniejących tablicowych `DataSource` i innych sterowników bez zmiany ich zachowania.
- Wykonanie `FOR UPDATE` w dwóch niezależnych sesjach MySQL, pierwsza i następna iteracja, commit/rollback między wykonaniem a iteracją, walidacja aktywnej transakcji; sprawdzić aktualność DAO oraz liczby rzeczywistych SQL.
- 100 tys. wąskich i szerokich wierszy: czas, liczba SQL, pamięć PHP i procesu z domyślnym cache i cache wyłączonym. PDO nadal buforuje wynik; optymalizacja pierwszego foreach nie usuwa tego bufora.

## 25. Częściowy odczyt, `rewind()` i `FOR UPDATE` po transakcji

Status: warianty i rekomendacja do uzgodnienia. Poniższe to analiza kodu i konsekwencji, nie wyniki nowych testów transakcyjnych. Nie zmieniono kodu frameworka ani generatora.

### Co dziś robią metody

`mysql/DB::query()` wykonuje SELECT i zapisuje `rowAffected`; `DB::rewind()` bezwarunkowo wiąże bieżące parametry i wykonuje statement ponownie. `DB::nextRecord()` pobiera kolejny wiersz; jeśli fetch zwróci `false`, dotychczasowe `$row` nie jest w tym kodzie jawnie czyszczone. `Collection::current()` na niezainicjowanej kolekcji woła `next()`, które z kolei wykonuje `nextRecord()` i materializuje obiekt. `Collection::rewind()` zawsze woła `database->rewind()` i `next()`.

W przejrzanym fragmencie Nagare istnieją zarówno ręczne `nextRecord()`, jak i tworzenie kolekcji, ale samo wyszukiwanie tekstowe nie dowodzi, czy w innych projektach źródło jest częściowo konsumowane przed przekazaniem do kolekcji. `ArrayToDBBridge` i `CollectionDB` mają inne implementacje `rewind()`; zmiana ogólnej `Collection` nie powinna zakładać, że każde źródło jest PDO albo ma stan nieodczytanego zapytania.

### Granica optymalizacji: wynik nietknięty

Rekomendowana reguła: pierwsze rozpoczęcie iteracji bez dodatkowego SQL jest możliwe tylko wtedy, gdy bieżący wynik SELECT został poprawnie wykonany przez `query()` i **nie podjęto jeszcze próby pobrania wiersza**. Dotyczy to również próby `fetch()` kończącej się brakiem wierszy: wynik został już użyty i następny rewind powinien przywrócić początek według ustalonej polityki. `count()` i metadane mogą być odczytane bez konsumowania wierszy, o ile dana implementacja to gwarantuje; trzeba to sprawdzić. Sam konstruktor `Collection` nie konsumuje wyniku.

Tabela proponowanego zachowania dla MySQL PDO przy niezmienionym zapytaniu i parametrach:

| Sekwencja | Pierwszy wiersz foreach | Dodatkowy główny SELECT przy foreach | Powód |
| --- | --- | --- | --- |
| `query(); foreach` | pierwszy wiersz pierwszego wykonania | 0 | wynik nie był użyty |
| `query(); count(); foreach` | pierwszy wiersz pierwszego wykonania | 0, jeśli count nie konsumuje wyniku | count nie jest iteracją |
| `query(); nextRecord(); foreach` | pierwszy wiersz **nowego wykonania** | 1 | wcześniejszy wiersz został pobrany; nie można przesunąć PDO do początku |
| `query(); $collection->current(); foreach` | pierwszy wiersz **nowego wykonania** | 1 | `current()` już wywołało `nextRecord()` |
| `query(); foreach { break; }; foreach` | pierwszy wiersz nowego wykonania | 1 dla drugiej pętli | wynik jest częściowo wykorzystany |
| `query(); foreach` dla pustego wyniku; drugi `foreach` | brak wierszy, z nowego wykonania | 1 dla drugiej pętli | pierwsza próba fetch była wykonana |
| `query(A); query(B); foreach` | pierwszy wiersz B | 0 przy pierwszej pętli B | nowy wynik ma własny stan |

Ta rekomendacja zachowuje oczekiwanie, że `foreach` zaczyna od początku, zamiast cicho pomijać wcześniej przeczytane wiersze. Wynik nowego wykonania może różnić się od poprzedniego, zgodnie z poziomem izolacji i bieżącym stanem bazy. To jest zgodne z akceptacją użytkownika, że drugi i kolejne rewinds wykonują SQL; w częściowym odczycie dodatkowy SELECT jest niezbędny do zapewnienia początku wyniku przy obecnym PDO.

### Warianty częściowego odczytu

1. **Ponowić SELECT przed foreach** — rekomendowany wariant zgodności: otrzymujemy pierwszy wiersz nowego wykonania, ewentualnie inne dane i jeden dodatkowy SQL. Konieczna walidacja transakcji przy `FOR UPDATE`.
2. **Kontynuować od bieżącej pozycji** — bez dodatkowego SQL, ale `foreach` pominie już odczytane rekordy, a `current()` przed pętlą zmieni jej zawartość. Niezgodne z typowym rozumieniem rewind; nie rekomenduję domyślnie.
3. **Zwrócić wyjątek po częściowym odczycie** — nie ukrywa kosztu i pomyłek, ale wprowadza nowy błąd w istniejącym użyciu. Możliwa diagnostyka/tryb ścisły, nie domyślna rekomendacja.
4. **Buforować wiersze** — możliwy powrót do pierwotnego wyniku bez SQL, lecz użytkownik zaakceptował ponowne zapytanie; dodatkowa pamięć i implementacja nie są potrzebne do uzgodnionego celu.

Parametry: `setParam()` po `query()` może obecnie wpłynąć na następny `rewind()`, bo bind następuje przy ponownym wykonaniu. Proponuję oznaczyć wynik jako niemogący skorzystać z optymalizacji, jeżeli parametry zostaną zmienione po `query()`; pierwszy foreach ponowi SQL z aktualnymi parametrami. Alternatywa to jawne wymaganie ponownego `query()` i wyjątek, ale to większa zmiana. Przypadek tej samej wartości parametru oraz `setLimit()` trzeba zdefiniować i testować; sam `setLimit()` dziś wpływa na `prepare()` przy `query()`, a nie na już przygotowany statement.

### Gdzie umieścić stan

Opcja A: zmienić semantykę publicznego `mysql/DB::rewind()`, by dla nietkniętego wyniku pierwszy raz nie wykonywał SQL. To proste, ale bezpośredni użytkownicy `DB::rewind()` mogą obecnie oczekiwać odświeżenia, a `query()` samo wywołuje `rewind()` do pierwszego wykonania. Jest to zmiana zachowania publicznej metody, mimo zachowania jej sygnatury.

Opcja B: dodać **opcjonalną zdolność źródła** do rozpoczęcia iteracji od aktualnego wyniku tylko wtedy, gdy jest nietknięty; `Collection` rozpoznaje tę zdolność, w innym przypadku woła stare `rewind()`. Samo `DB::rewind()` pozostaje jawnym ponownym wykonaniem SQL. Istniejące `DataSource` i `DAO` nie muszą implementować nowej metody. Zdolność musi zarządzać stanem na poziomie źródła, nie tylko flagą w `Collection`, bo to samo źródło mogło być odczytane bezpośrednio lub współdzielone między kolekcjami. Zmiana w `Collection` nadal wymaga testów istniejących źródeł i zgodności zachowania PHP Iterator.

Wstępnie rekomenduję B jako bezpieczniejszą granicę: optymalizuje typową kolekcję, nie zmienia domyślnego znaczenia bezpośredniego `DB::rewind()` i pozostawia starszym źródłom dotychczasowe zachowanie. Nowy kontrakt pomocniczy musi definiować zachowanie po błędzie, `query()`, `setParam()`, EOF oraz przy jednoczesnych kolekcjach na tym samym źródle. Jedno źródło z jednym statementem nie daje niezależnych pozycji dwóm jednoczesnym iteratorom; nie wolno obiecywać ich bez osobnego projektu.

### `FOR UPDATE`: wykonanie i wykorzystanie wyniku

Przy prawidłowej transakcji `query(SELECT ... FOR UPDATE)` wykonuje blokujący SQL już podczas utworzenia wyniku. Pierwsza optymalizowana iteracja tylko czyta otrzymane wiersze — nie odnawia blokady. `commit()`/`rollback()` kończą kontekst transakcji, a obiekty PHP i bufor wyniku mogą wciąż istnieć. Historyczny bool prototypu nie jest dowodem blokady. Dlatego nie wolno propagować `forUpdate=true` z samego prototypu; potrzebny wiarygodny kontekst wykonania: identyfikator transakcji i połączenia, moment udanego SQL oraz odpowiednio rozpoznana semantyka zapytania. Weryfikacja musi nastąpić przed wydaniem kolejnego obiektu, nie tylko przed SQL.

Scenariusze do rozstrzygnięcia i rekomendowany kierunek **nowego, jawnie włączonego trybu ochrony**:

| Sekwencja | Rekomendacja w trybie ochrony | Uwagi |
| --- | --- | --- |
| T1: `query(FOR UPDATE)` → pierwszy foreach w T1 | Wykorzystać nietknięty wynik, materializować z kontekstem T1 | bez drugiego SQL; blokada nadal musi być ważna |
| T1: `query` → `commit/rollback` → pierwszy foreach bez T2 | Wyjątek przed udostępnieniem wiersza jako zablokowanego | SQL odbył się, ale blokada wygasła; samo sprawdzanie `query()` nie wystarcza |
| T1: `query` → koniec T1 → start T2 → pierwszy foreach bez nowego SQL | Wyjątek; utworzyć nową blokującą kolekcję w T2 | aktywna transakcja T2 nie czyni starego wyniku zablokowanym w T2 |
| T1: częściowy foreach → koniec T1 → próba `next()` / `current()` | Wyjątek przy dalszym udostępnianiu wyników blokującej kolekcji | istniejące zmienne DAO pozostają, ich token wygasa; nie można unieważnić referencji PHP |
| T1: pierwsza pętla → druga w T1 | Ponowny SELECT `FOR UPDATE`, po walidacji T1 | jeśli obiekt jest już zablokowany w T1 i w cache, nie nadpisywać jego niezapisanych zmian; wynik może mieć inne wiersze |
| T1: pierwsza pętla → koniec T1 → T2 → drugi foreach | Warianty: ponowić blokujące SQL w T2 i powiązać nowy wynik z T2 albo wymagać nowej kolekcji; rekomendacja poniżej | to faktyczne nowe wykonanie, nie odczyt starego bufora |

Rekomenduję w nowym trybie ochrony **wiązać blokującą kolekcję z transakcją, w której wykonano jej zapytanie**, i po wygaśnięciu T1 wymagać utworzenia nowej kolekcji także wtedy, gdy drugie `foreach` mogłoby ponowić SELECT w T2. Jest to prostszy kontrakt i unika przypadkowego użycia starego zestawu/parametrów jako nowego zamiaru aktualizacji. Alternatywa z jawnym odświeżeniem kolekcji w T2 jest możliwa, ale musi atomowo wykonać nowe SQL, przypisać nowy kontekst i nie potwierdzać blokady przed sukcesem. Oba warianty różnią się wpływem na istniejący kod.

Zgodność wsteczna: użytkownik wcześniej zdecydował, że wyjątek dla `FOR UPDATE` bez transakcji będzie początkowo **opt-in**. Nie zakładać zatem domyślnego wyjątku także dla historycznego wyniku po końcu transakcji. W trybie zgodności można umożliwić historyczny odczyt, ale DAO nie może przedstawiać wygasłej blokady jako aktywnej (`isForUpdate()` false); dodatkową diagnostykę oraz zachowanie starych, nieprzegenerowanych klas trzeba określić. Wygaszenie nowego tokenu nie zmieni automatycznie boola ani implementacji `isForUpdate()` w starych DAO. Tryb ochrony musi być opisany jako obejmujący zarówno wykonanie, jak i późniejsze odczytanie wyniku; nie przedstawiać go jako istniejącej funkcji.

Po wyjęciu pojedynczego obiektu z kolekcji nie można cofnąć udostępnienia ani zapobiec użyciu wcześniej trzymanej referencji. Jeśli transakcja kończy się podczas pętli lub po `current()`, kolejne pobranie z chronionego źródła powinno wykryć utratę kontekstu, zaś wcześniej przekazany obiekt powinien wykazywać brak ważnej blokady przez token. Obecny `update()` tylko loguje brak blokady i nadal wykonuje SQL; wymuszenie odmowy zapisu jest osobną decyzją.

### Testy przed implementacją i akceptacją

- Licznik wykonań głównego SELECT oraz `FOUND_ROWS()` osobno: pełna tabela przypadków częściowego odczytu, puste wyniki, błąd i nowe query, `setParam()` po query, bezpośrednie `DB::rewind()` i pozostałe DataSource.
- Przy rzeczywistej bazie MySQL i **dwóch niezależnych połączeniach**: w T1 wykonać SELECT FOR UPDATE, potwierdzić blokadę konkurencyjnego UPDATE, po commit/rollback potwierdzić jej wygaśnięcie; przetestować pierwszy i drugi foreach przed/po końcu transakcji i po rozpoczęciu T2.
- Przy wyłączonej i włączonej ochronie: brak transakcji przed query, koniec T1 przed pierwszą pętlą, koniec T1 w pętli, `current()` przed końcem i po końcu, SQL w T2. Osobno stary wygenerowany DAO i nowy DAO, pełny/wyłączony cache i token bloku.
- Powtórne uruchomienie `FOR UPDATE` w tej samej transakcji z wcześniej zmodyfikowanym obiektem w cache i bez cache: zgodnie z ustaleniem nie gubić zmian tego samego buforowanego obiektu, a brak gwarancji tożsamości przy pełnym cache pokazać w testach.
- `count()` i `FOUND_ROWS()` przy zmianie liczby rekordów między wykonaniami, LIMIT i count przed pierwszą pętlą; nie twierdzić, że wynik liczony przez pierwsze wykonanie jest automatycznie zgodny z drugim.

