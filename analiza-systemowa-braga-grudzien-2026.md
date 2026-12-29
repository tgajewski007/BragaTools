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

## 26. Dirty values — analiza na podstawie generatora i aplikacji

Użytkownik zaakceptował kierunki z sekcji 25: po częściowym odczycie ponowić SELECT przed rozpoczęciem foreach od początku; w jawnie włączonym trybie ochrony zgłaszać wyjątek, gdy kontekst transakcji kolekcji `FOR UPDATE` wygasł. Szczegóły implementacji i migracji pozostają do projektu.

Dirty values pozostają funkcją opcjonalną („nice to have”), a nie wymogiem wykrywania konfliktów między kopiami rekordów czy automatycznej zmiany aktualnego pełnego `UPDATE`.

### Co można wiarygodnie nazwać wartością pierwotną

Odczyt obiektu daje migawkę danych widzianych przez zapytanie w danej transakcji. Po hydratacji settery mogą normalizować dane, więc pierwotna wartość na poziomie DAO nie musi być identyczna z surową wartością zwróconą przez MySQL. Zmiana przez inne połączenie, rollback, triggery lub przekształcenia w bazie powodują, że wartość zapamiętana w obiekcie nie jest gwarancją aktualnego stanu bazy. API nie powinno nazywać jej bezwarunkowo „obecną wartością w bazie”.

Wygenerowane settery w `DAOFileGenerator::generateSetter()` m.in. zamieniają określone puste wartości na `null`, formatują daty i rzutują liczby. `setAllFromDB()` wywołuje settery również podczas odczytu. W Nagare `PozycjaBlikCashflow` i `OperacjaBlikCashflow` nadpisują wybrane settery i bezpośrednio przypisują pola, bez wywołania `parent::set...`. Zatem mechanizm oparty wyłącznie na przechwyceniu wywołań generowanych setterów może przegapić rzeczywiste zmiany.

### Warianty przechowywania i wykrywania

1. **Pełna migawka pól po hydratacji; porównanie na żądanie.** Generator udostępnia znany zestaw pól i ich wartości po normalizacji; metody `isDirty`, `getChanges`, `getOriginalValue` porównują aktualny stan pól z migawką. Obejmuje nadpisane settery i bezpośrednie zmiany tych pól, jeśli porównanie rzeczywiście odczytuje wygenerowane pola, a nie tylko przechwytuje setter. Koszt pamięci rośnie z liczbą przechowywanych obiektów i pól. PHP może współdzielić niezmienione wartości poprzez mechanizm copy-on-write, ale rzeczywisty koszt tablic, dużych pól i zmian należy zmierzyć; nie zakładać prostego podwojenia pamięci.
2. **Zapisywać oryginał przy pierwszym setterze.** Potencjalnie mniej pamięci dla niezmienionych obiektów, ale nie zobaczy nadpisanych setterów i bezpośrednich zmian właściwości potomków bez przepisania lub innej kontroli. Wymaga również specjalnego traktowania hydratacji, bo `setAllFromDB()` wywołuje settery. Nie rekomendować jako jedynego mechanizmu dla obecnych aplikacji.
3. **Zawsze pełna migawka surowego wiersza MySQL.** Pozwala porównać dane bezpośrednio otrzymane ze źródła, ale surowe wartości mogą różnić się od pól DAO przez normalizację; dane źródła nie muszą nadal być aktualne w bazie. Może zwiększyć koszt pamięci i stwarza dodatkowy problem mapowania typów. Ewentualna osobna funkcja audytowa, a nie konieczny wariant bazowy.

Wstępnie rekomenduję wariant 1 jako opcjonalny mechanizm na poziomie wygenerowanych DAO, z wyraźnie wskazaną semantyką migawki po normalizacji. Powinien być aktywowany **przed odczytem**, gdy wymagany jest oryginał z bazy; włączenie na już zmienionym obiekcie nie potrafi odzyskać wcześniej utraconego stanu i mogłoby jedynie przyjąć aktualne pola jako nową lokalną migawkę. Miejsce ustawienia globalne/lokalne pozostaje do uzgodnienia.

### Cykl życia — kwestie wymagające decyzji

| Zdarzenie | Wariant proponowany do dyskusji | Ryzyko / znaczenie |
| --- | --- | --- |
| Odczyt z bazy / pierwsze `FOR UPDATE` | Po udanej hydratacji zapamiętać migawkę pól; obiekt jest czysty. | `FOR UPDATE` odświeża istniejący obiekt i celowo porzuca wcześniejsze zmiany; nowa migawka powinna odpowiadać nowym polom. |
| Setter wprowadza inną wartość | Pole jest dirty; API udostępnia oryginał i bieżącą wartość. | Porównywać wartości po normalizacji DAO. |
| Setter przywraca pierwotną wartość | Pole przestaje być dirty. | Lista zmian ma odzwierciedlać rzeczywistą różnicę, nie sam fakt wywołania settera. |
| Ponowny `FOR UPDATE` tego samego obiektu w tej samej transakcji | Nie odświeżać obiektu ani migawki. | Zachowuje uzgodnione niezapisane zmiany. |
| Udany `save()` przed `commit()` | Można przyjąć wartości obiektu jako nowy punkt odniesienia dla zmian od ostatniego zapisu, ale są tylko zapisane w transakcji. | Nie są jeszcze zatwierdzone; trigger lub normalizacja bazy mogą zmienić faktycznie zapisane wartości. |
| `commit()` | Można traktować wynik jako zatwierdzony tylko przy znanym pomyślnym commit. | Obiekt może mieć późniejsze, niezapisane settery; nie można po prostu uznać bieżących pól za zapisane. |
| `rollback()` | Cache jest czyszczony, lecz istniejący obiekt zachowuje pola PHP. | Reset dirty po `save()` mógłby pozostawić `isDirty() == false` dla danych cofniętych w bazie. Trzeba jawnie oznaczyć stan migawki po rollbacku jako nieweryfikowalny lub wymagać ponownego odczytu. |
| Nowy obiekt bez ID/wiersza | Oddzielnie reprezentować „brak migawki z bazy”. | `null` jest prawidłową wartością bazy i nie może oznaczać braku oryginału. |
| Nieudany `save()` | Nie potwierdzać nowej migawki. | Błąd SQL/wyjątek nie może usuwać informacji o zmianach. |

Najważniejsza decyzja semantyczna: czy dirty oznacza **różnicę od ostatniego odczytu**, czy **różnicę od ostatniego udanego zapisu/odczytu**. Pierwsze zachowuje wartości przed `save()` do kolejnego odczytu, ale po zapisie nadal wskazuje zmiany; drugie jest wygodne dla kolejnego zapisu, lecz transakcja i rollback wymagają osobnego stanu. Jeśli potrzebne są oba znaczenia, trzeba przechowywać i nazywać dwa różne punkty odniesienia oraz ocenić koszt pamięci — nie nazywać ich tym samym `original`.

### Wpływ na framework, generator i zgodność

Możliwe nowe metody na wygenerowanych klasach lub opcjonalny interfejs/trait z `braga/db`; nie dopisywać obowiązkowych metod do obecnego `DAO` bez decyzji. Generator zna listę pól i może wygenerować ich bezpieczny odczyt, natomiast wspólny kod w `braga/db` może obsłużyć porównanie i wynik. Nazwy pól w API muszą być jednoznaczne: właściwość PHP versus kolumna SQL, zwłaszcza gdy różnią się nazwą.

Stare, nieprzegenerowane DAO nie otrzymają mechanizmu. W klasach potomnych ręcznie dodane pola biznesowe nie stają się automatycznie polami bazy; należy jasno wykluczyć je z podstawowej listy zmian albo zaproponować jawne rozszerzenie. Dla BLOB/zasobów i niestandardowych obiektów może być potrzebna inna semantyka porównania; zbyt duże wartości oraz strumienie trzeba testować, nie zakładać ich bezpiecznego kopiowania. Nie należy zapisywać wartości pól do logów automatycznie — mogą zawierać dane wrażliwe.

### Testy i pomiary

- Hydratacja, set tej samej wartości, kilka zmian i powrót do oryginału; nadpisany setter oraz bezpośrednia zmiana chronionego pola w klasie potomnej; `null` a brak pierwotnej wartości.
- Normalizacja typów, string `0`, pusty string, daty, float/DECIMAL, JSON i BLOB; wartości zmienione przez bazę lub trigger traktować oddzielnie od migawki PHP.
- `getForUpdate` po zwykłym odczycie z lokalnymi zmianami, drugi `getForUpdate` w tej samej transakcji, cache pełny i wyłączony.
- `save` sukces/porażka, modyfikacja po save, commit, rollback, INSERT i cofnięty INSERT; w dwóch sesjach osobno sprawdzić, co rzeczywiście znajduje się w bazie.
- 100 tys. rekordów, przy domyślnym cache i cache wyłączonym: pamięć PHP i procesu oraz czas dla funkcji wyłączonej i włączonej; osobno wąskie/szerokie wiersze, wartości zmieniane i niezmieniane, referencje zatrzymywane w aplikacji.

## 27. Dirty values — dostęp z kodu aplikacji

### Decyzje użytkownika

- Wartości sprzed zmian są potrzebne do udanego `save()`; po zapisie dirty values nie muszą przechowywać poprzednich wartości. Po rollbacku cache jest czyszczony, a dane powinny zostać ponownie odczytane. Nie zakłada się automatycznego odtworzenia stanu obiektów PHP pozostających w zmiennych.
- Dirty values mają być domyślnie włączone. Zgodność sygnatur nie stanowi według użytkownika przeszkody; koszt pamięci i wpływ na duże wyniki nadal należy zmierzyć.

### Proponowane API generowane dla pól

Właściwości danych i migawki pozostają `protected` lub `private`; publiczny jest kontrolowany odczyt przez metody. Przykładowe nazwy, do uzgodnienia:

```php
$polisa = PolisaD24::getForUpdate($id);
$polisa->setStatusBlik('W_TRAKCIE');

if ($polisa->isStatusBlikDirty()) {
    $przedZmiana = $polisa->getOriginalStatusBlik();
    $poZmianie = $polisa->getStatusBlik();
}

$polisa->save();
// Po udanym save: isStatusBlikDirty() == false;
// getOriginalStatusBlik() jest zaktualizowane do wartości przyjętej jako zapisana.
```

Oryginalna wartość dla istniejącego rekordu może być `null`; stan zmienienia sprawdza się oddzielną metodą. Po udanym `save()` oryginał oznacza nowy punkt odniesienia, nie poprzednią wartość przed zapisem. To wartość po stronie DAO uznana za zapisaną, nie pewność, że serwer nie zastosował triggera, domyślnej wartości, zaokrąglenia czy innej transformacji; bez ponownego SELECT nie można obiecywać identyczności ze stanem bazy.

Możliwe też ogólne metody `isDirty(): bool` i `getChanges(): array`, np. mapa nazw pól do par `original` i `current`. Wariant generyczny `getOriginalValue('statusBlik')` daje krótszy wygenerowany kod, ale nazwy w stringach nie są sprawdzane przez IDE i wymagają rozstrzygnięcia nazwy PHP vs kolumna SQL, błędu nieznanego pola oraz prawidłowego `null`. Metody per pole dają podpowiedzi i typy, ale zwiększają rozmiar generowanego kodu i mogą kolidować z istniejącymi metodami klas potomnych; wymagają audytu nazw i testu regeneracji. Kompromis: publiczne generyczne metody i ewentualnie generowane per-pole gettery jako wygoda. Nie przesądzono API.

### Dlaczego nie publiczne pola dirty values

Publiczna tablica lub publiczne `$originalStatusBlik` pozwalałaby aplikacji przypadkowo podmienić punkt odniesienia, bez możliwości utrzymania spójności `isDirty()` i `save()`. Publiczny dostęp do odczytu przez metody daje tę samą wygodę, a framework kontroluje, kiedy oryginał jest aktualizowany. `protected` umożliwia klasom potomnym modyfikację mechanizmu; `private` lepiej chroni niezmienniki, lecz zmniejsza możliwości rozszerzania. Rekomendacja: prywatny stan wewnętrzny w DAO lub współdzielonym komponencie; `protected` kontrolowane metody rozszerzeń tylko w razie potrzeby, publiczne metody odczytu. Wartości oryginalne mogą być publicznie dostępne przez API, mimo że magazyn nie jest publiczny.

### Znaczenie `save()` i przypadki brzegowe

- Po **udanym** zapisie zmiany stają się czyste i nową migawką są wartości DAO przyjęte jako zapisane. Nie dotyczy nieudanego zapisu, wyjątku ani `save()` zwracającego false. Jako że `save()` znajduje się w klasach `obj`, a generator ich nie nadpisuje, integrację należy zaprojektować tak, aby obejmowała rzeczywiste ścieżki `create()` i `update()` oraz biznesowe nadpisania; samo dodanie kodu do wzorcowej metody `save()` nie poprawi istniejących projektów.
- `save()` wewnątrz transakcji może się powieść, a późniejszy rollback go cofnąć. Przyjęty happy path wymaga po rollbacku ponownego odczytu; stara instancja może pozostać czysta według starej migawki i mieć cofnięte dane w PHP. Dokumentować to jasno, a nie twierdzić, że `isDirty() == false` dowodzi aktualności w bazie. Ewentualne oznaczenie instancji jako nieaktualnej po rollbacku jest osobnym rozszerzeniem.
- Nowy obiekt bez odczytu z bazy nie ma wartości oryginalnej w tym samym sensie. Zdecydować, czy API zgłasza brak migawki przez osobną metodę, wyjątek czy wynik strukturalny; `null` jako jedyny sygnał jest niejednoznaczny.
- `getForUpdate()` odświeżające obiekt po zwykłym odczycie tworzy nową migawkę po odświeżeniu i gubi wcześniejsze lokalne zmiany zgodnie z uzgodnieniem. Powtórne `getForUpdate()` w tej samej transakcji, jeśli znajduje tę samą instancję w cache, nie resetuje zmian ani migawki.
- Domyślne włączenie może powodować koszt dla każdej materializacji, także dla raportów i dużych zbiorów; pomiar przed wyborem sposobu wewnętrznego przechowywania. Nie zakładać, że wyłączenie cache wyłącza dirty values.

### Przykłady testów

Istniejąca wartość `null` → setter `W_TRAKCIE` → `isDirty=true`, oryginał `null`; przywrócenie `null` → `isDirty=false`. Sukces zapisu → nowy oryginał i brak dirty; nieudany zapis → zachowany oryginał oraz dirty. Nadpisane settery i bezpośrednio modyfikowane pola potomka, nowe DAO, odczyt FOR UPDATE po zwykłym, rollback, serwerowy trigger, ucięcie wartości i pola dużych JSON. Sprawdzić kolizje nazw nowo wygenerowanych metod w innych aplikacjach.

## 28. Decyzja: uproszczony dostęp do wartości pierwotnych

Użytkownik zdecydował:

- Generator ma udostępniać publiczne `getOriginal*()` dla pól DAO; możliwe kolizje nazw z metodami aplikacji są akceptowane i mają wyjść podczas analizy statycznej oraz regeneracji.
- Wewnętrzne `setOriginal*()` mają być prywatne w wygenerowanych klasach `*DAO`. Nie należy udostępniać aplikacji możliwości dowolnego przestawiania punktu odniesienia.
- Nie generujemy obecnie `is*Dirty()`, ogólnego `isDirty()` ani `getChanges()`. Jeśli potrzebne, aplikacja sama porówna wynik `getOriginal*()` z `get*()`; zestaw metod można rozszerzyć w przyszłości.
- Funkcja domyślnie włączona. Wartości przed modyfikacją są dostępne do udanego zapisu; po nim punktem odniesienia są wartości DAO przyjęte jako zapisane. Po rollbacku programista ponownie pobiera dane.

Przykład proponowanego użycia (nazwy poglądowe; kod nie jest jeszcze zaimplementowany):

```php
$polisa = PolisaD24::getForUpdate($id);
$polisa->setStatusBlik('W_TRAKCIE');
$przed = $polisa->getOriginalStatusBlik();
$teraz = $polisa->getStatusBlik();
if ($przed !== $teraz) {
    // Działanie zależne od zmiany statusu.
}
$polisa->save();
// Przy kolejnym getOriginalStatusBlik() punktem odniesienia jest stan po save.
```

Porównanie ścisłe `!==` jest przykładem, nie wymogiem aplikacji; semantyka porównania zależy od potrzeb. Oryginał jest wartością po normalizacji DAO przy odczycie lub po stronie DAO po zapisie; nie należy obiecywać, że stan serwera nie zmienił się niezależnie lub przez trigger. Po udanym save wewnątrz transakcji i późniejszym rollbacku stara referencja może mieć migawkę i pola odpowiadające cofniętemu zapisowi; nie odczytywać ich jako gwarancji stanu bazy.

### Konsekwencje dla implementacji i testów

`setOriginal*()` jako metody prywatne w klasach DAO oraz ewentualne prywatne pola przechowujące migawkę powinny być inicjowane po udanej pełnej hydratacji oraz aktualizowane po sukcesie `create()`/`update()`, także dla istniejących klas biznesowych `obj`, których generator nie nadpisuje. `setAllFromDB()` używa setterów, również nadpisanych w `obj`, dlatego pobranie migawki po zakończeniu hydratacji obejmie rzeczywistą znormalizowaną wartość pola. Projekt musi określić zachowanie przy wyjątku w trakcie mapowania, polach generowanych przez bazę, częściowym odczycie, zmianie PK i `save()` zwracającym false. Bez ponownego odczytu nie można zakładać, że wartość po stronie serwera jest identyczna z wartością PHP.

`getOriginal*()` powinno mieć typ zgodny z polem i dopuszczać `null`, jeśli domena pola na to pozwala. Dla nowego obiektu przed pierwszym zapisem brak odczytanej wartości nie musi oznaczać tego samego co baza z wartością `null`; zachowanie API w tym przypadku nadal jest do uzgodnienia, ponieważ osobna flaga dirty nie będzie generowana. Kolizje dotyczą także prywatnych nazw metod i właściwości oraz różnic typów sygnatur; nie zakładać, że każdą wykryje analiza statyczna bez wykonania właściwego zestawu klas. Sprawdzić w narzędziu statycznym i testem ładowania PHP po regeneracji.

Pierwsze testy: oryginał `null`, aktualna wartość i powrót do oryginału, nadpisany setter, odczyt `FOR UPDATE`, udany i nieudany zapis, kolejna zmiana po zapisie, rollback i ponowny odczyt, serwerowy trigger oraz nowy obiekt. Pomiary 100 tys. rekordów pozostają wymagane — domyślnie włączona migawka może zużywać pamięć także poza cache.

## 29. Cykl życia `getOriginal*()` i integracja z istniejącymi `save()`

Użytkownik ustalił: dla nowego obiektu przed pierwszym zapisem `getOriginal*()` może zwracać `null`. Oznacza to świadomą niejednoznaczność: ten sam wynik może oznaczać brak poprzedniego odczytu albo rzeczywistą pierwotną wartość `null`. Nie dodajemy z tego powodu `isDirty()` ani innego API, o które nie proszono.

### Konkretne zachowanie do projektu

| Zdarzenie | Wartość zwracana przez `getOriginalX()` |
| --- | --- |
| Nowy obiekt, przed `save()` | `null`, także po `setX(...)`. |
| Udany odczyt istniejącego rekordu | Wartość X w DAO po udanej hydratacji i normalizacji. |
| Kolejne `setX(...)` | Nadal wartość z ostatniego udanego odczytu lub zapisu; setter jej nie przestawia. |
| Pierwszy `FOR UPDATE` w nowej transakcji przy istniejącym obiekcie w cache | Nowa migawka po skutecznym odświeżeniu obiektu; wcześniejsze lokalne zmiany zostają porzucone zgodnie z uzgodnieniem. |
| Ponowny `FOR UPDATE` tej samej instancji w tej samej transakcji | Nie zmienia migawki ani bieżących pól. |
| Udany `INSERT` / `UPDATE` | Punkt odniesienia aktualizuje się po udanym zapisie; szczegół pól generowanych przez bazę poniżej. |
| Walidacja `save()` zwraca false lub SQL kończy się błędem przed sukcesem | Poprzedni punkt odniesienia pozostaje. |
| `rollback()` po udanym zapisie | Stary obiekt PHP nie jest przywracany; jego wartości oryginalne też mogą nadal odpowiadać cofniętemu zapisowi. Cache jest czyszczony, a aplikacja powinna pobrać nowy obiekt. |

### Gdzie aktualizować migawkę

W istniejących projektach `save()` jest w klasach biznesowych `obj`, których generator nie nadpisuje. W Nagare typowe `save()` wywołuje `check()`, a następnie `create()` albo `update()` z klasy DAO; np. `ZadanieWsadowe::save()` ustawia dodatkowo datę przed `create()`. Wstępnie rekomenduję generatorowi umieścić zapis nowej migawki w wygenerowanych `create()` i `update()` **po zakończonym sukcesem SQL i potrzebnym ustawieniu wygenerowanego ID**, a nie wyłącznie w nowym szablonie `obj::save()`. Pozwoli to objąć przejrzane, typowe istniejące klasy `obj` bez ich nadpisywania.

To nie obejmuje automatycznie biznesowego `save()` zapisanego własnym SQL, metod `create()`/`update()` nadpisanych w potomku lub przypadków, w których kod po zwróceniu z `create()` zgłasza wyjątek. Trzeba znaleźć i przetestować takie przepływy w modernizowanych aplikacjach. Nie należy obiecywać, że umieszczenie kodu w DAO zapewni aktualizację po każdym dowolnym `save()`.

W `setAllFromDB()` migawkę należy ustalić po udanym mapowaniu całego wiersza, w tym po setterach nadpisanych przez potomka. Jeśli setter zgłosi wyjątek w trakcie mapowania, aktualizacja oryginałów nie powinna częściowo potwierdzać niedokończonego odczytu. Samo opóźnienie migawki do końca nie gwarantuje jednak, że pola istniejącego obiektu pozostały niezmienione; atomowe odświeżenie obiektu `FOR UPDATE` wymaga osobnego rozwiązania i testów.

### Pola generowane przez bazę i znaczenie sukcesu

Aktualny wygenerowany `create()` dla PolisaD24 pobiera wygenerowany ID przez `getLastInsertID()`, ale nie odczytuje całego rekordu po INSERT. Z tego powodu `getOriginalIdPolisaD24()` może po sukcesie odzwierciedlać znane ID, lecz wartości ustawione wyłącznie przez domyślne wartości bazy, kolumny generowane, triggery lub przekształcenia serwera nie są automatycznie znane obiektowi. Nie można nazywać migawki po zapisie gwarantowanym stanem bazy bez dodatkowego SELECT. Wstępnie rekomenduję migawkę wartości dostępnych w DAO, bez dodatkowego odczytu; osobne odświeżenie po zapisie może być późniejszą opcją. Dokumentacja API powinna jasno odróżniać migawkę DAO od aktualnego stanu serwera.

Uwaga na istniejący `mysql/DB::setRowAffected()`: dla zapytań innych niż SELECT kod zamienia `rowCount() == 0` na `1`. W konsekwencji wygenerowane `update()` może uznać wynik za sukces również w sytuacji, która wymaga osobnej analizy (np. brak zmienionych lub pasujących wierszy zależnie od konfiguracji). Mechanizm oryginałów, oparty na dotychczasowym wyniku `update()`, odziedziczy tę semantykę. Nie zmieniać jej niejawnie w ramach dirty values; przetestować faktyczne zachowanie MySQL i osobno ustalić, czy potrzebna jest korekta.

### Klucz główny i wartości oryginalne

Generowany `UPDATE` buduje warunek po bieżącej wartości PK. Jeżeli aplikacja zmieni PK przez setter, `getOriginalId...()` może pokazywać inny klucz niż użyty w WHERE. Samo dodanie oryginałów nie zmienia zachowania SQL, cache ani nie gwarantuje prawidłowej zmiany PK. Migracja kluczy i ewentualne używanie oryginalnego PK w WHERE to osobna decyzja, wymagająca testów także dla kluczy złożonych.

### Testy do planu

- Nowy obiekt i settery przed pierwszym zapisem: wszystkie `getOriginal*()` pozostają `null`; po INSERT sprawdzić pola, zwłaszcza nowy ID.
- Odczyt, wielokrotne settery i powrót do wartości oryginalnej; udany UPDATE resetuje punkt odniesienia; następny setter pokazuje poprzednio zapisany stan.
- `check()` zwraca false, błąd SQL i wyjątek w setterze podczas hydratacji: migawka nie jest potwierdzana jak po sukcesie; osobno zbadać stan aktualnych pól po niepełnej hydratacji.
- Zapis wewnątrz transakcji i rollback: stara referencja pozostaje, `get()` po wyczyszczeniu cache daje nowy odczyt; test dwóch sesji na rzeczywistej bazie.
- Baza z DEFAULT, generowaną kolumną lub triggerem: zweryfikować różnicę między migawką obiektu po save a odczytem bazy, bez zakładania automatycznej synchronizacji.
- `obj::save()` z dodatkowymi modyfikacjami, własnym SQL lub nadpisaniem metod DAO; analiza statyczna oraz test ładowania wygenerowanych klas z prywatnymi `setOriginal*()` i publicznymi `getOriginal*()`.
- UPDATE bez zmiany wartości oraz UPDATE nieistniejącego PK z różnymi ustawieniami sterownika; sprawdzić semantykę `rowCount()`/`getRowAffected()` bez wprowadzania automatycznej zmiany dotychczasowego zachowania.

## 30. Rzeczywista liczba wierszy UPDATE — PDO/MySQL

Użytkownik wskazał zamysł: `UPDATE` generowanego DAO powinien dotyczyć dokładnie jednego rekordu. Wymaga to rozróżnienia liczby **pasujących** wierszy od liczby wierszy, których wartości faktycznie zostały **zmienione**. PDO udostępnia `PDOStatement::rowCount()` dla UPDATE, ale znaczenie licznika w MySQL zależy od `PDO::MYSQL_ATTR_FOUND_ROWS`, ustawianego w opcjach tworzenia połączenia. Dokumentacja: [PDOStatement::rowCount](https://www.php.net/manual/en/pdostatement.rowcount.php), [MySQL affected rows](https://dev.mysql.com/doc/c-api/8.0/en/mysql-affected-rows.html).

### Test na udostępnionej bazie

W kontenerze PHP 8.3.38/mysqlnd i MySQL 8.4.11 utworzono własną tabelę z losowym sufiksem w schemacie `test`, dodano dwa wiersze, uruchomiono UPDATE w transakcji dla obu konfiguracji połączenia i wykonano rollback; tabela została usunięta w `finally`. Wynik `PDOStatement::rowCount()`:

| UPDATE | Domyślnie, FOUND_ROWS=false | FOUND_ROWS=true |
| --- | ---: | ---: |
| Istniejący rekord, zmiana wartości | 1 | 1 |
| Istniejący rekord, ustawienie tej samej wartości | 0 | 1 |
| Nieistniejący rekord | 0 | 0 |
| Warunek pasujący do dwóch zmienianych rekordów | 2 | 2 |

W tym środowisku tryb domyślny rozróżnia realnie zmienione wiersze, ale nie odróżnia identycznego zapisu od braku rekordu. FOUND_ROWS=true daje dla zwykłego UPDATE liczbę wierszy pasujących do warunku, także gdy wartości nie uległy zmianie. Nie oznacza to, że 1 pole zostało fizycznie zmienione. Wyniki dotyczą zwykłego UPDATE; inne polecenia, np. UPSERT, mają własne zasady i należy je testować.

### Wstępny kierunek poprawy

Dla zamysłu „dokładnie jeden rekord istnieje i pasuje do WHERE, a zapis identycznych wartości jest sukcesem” rozważyć ustawienie `PDO::MYSQL_ATTR_FOUND_ROWS => true` **podczas tworzenia PDO**, a dla zwykłego UPDATE przekazywanie rzeczywistego `rowCount()` bez obecnego uniwersalnego mapowania 0 na 1. Generator już sprawdza `== 1`: 1 byłoby sukcesem, 0 albo >1 błędem. To propozycja do uzgodnienia, nie implementacja.

Wymaga ostrożności: przełączenie atrybutu jest globalne dla wspólnego połączenia i zmieni semantykę odczytu liczby wierszy także w innych operacjach/kodzie aplikacji; nie należy mylić `FOUND_ROWS()` w istniejącym kodzie SELECT z atrybutem `MYSQL_ATTR_FOUND_ROWS`. W `setRowAffected()` obecne mapowanie dotyczy wszystkich zapytań nierozpoczynających się od `S`, nie tylko generowanego UPDATE; trzeba przejrzeć INSERT, DELETE, UPSERT i własne SQL. Istniejąca klasa DB tworzy połączenie statycznie i próbuje ustawić persistent po konstrukcji; należy przetestować nowe, już utworzone oraz ewentualnie trwałe połączenia, a nie zakładać, że zmiana opcji będzie skuteczna na istniejącym uchwycie.

PK jest zwykle unikalny, ale >1 to poprawnie wykrywalny błąd nieoczekiwanego warunku lub struktury. Stwierdzenie więcej niż jednego pasującego wiersza następuje **po wykonaniu UPDATE**; samo zgłoszenie wyjątku nie cofa zapisu. Dla atomowej ochrony potrzebna transakcja i rollback, a jeśli poza nią należy zaprojektować konsekwencje. Zmiana PK i klucze złożone pozostają do osobnego sprawdzenia. Warunek `WHERE` korzysta obecnie z bieżącego PK, a nie oryginału.

`getOriginal*()` powinno aktualizować migawkę tylko według uzgodnionego skutecznego wyniku zapisu; obecne zafałszowanie zera może powodować aktualizację po nieistniejącym rekordzie. Po naprawie wynik 0 dla braku rekordu nie może zostać potraktowany jako sukces. Nadal obowiązują uzgodnione ograniczenia po rollbacku i dla triggerów.

## 31. Wpływ `MYSQL_ATTR_FOUND_ROWS` i prawdziwego `rowCount()` na inne SQL

Użytkownik akceptuje kierunek z sekcji 30: dla generowanego UPDATE traktować dokładnie jeden pasujący wiersz jako sukces, a brak rekordu jako błąd. Poniżej analiza wpływu na resztę, bez zmian kodu frameworka.

### Zakres sprawdzenia

Przejrzano `getRowAffected()` w Nagare, generatorze oraz szablonach BragaProjectTemplate i BragaRestApiProjectTemplate. W tych fragmentach wywołania występują przede wszystkim w wygenerowanych `create()`, `update()` i `destroy()`, gdzie porównywane są z `1`. `Nagare/src/obj/Raport.php` korzysta z `SQL_CALC_FOUND_ROWS` i dodatkowego `SELECT FOUND_ROWS()` dla paginacji. Nie jest to dowód, że w pozostałych projektach lub dynamicznych wywołaniach nie ma innych zależności.

W kontenerze PHP 8.3.38/mysqlnd i MySQL 8.4.11 wykonano osobne testy PDO dla `MYSQL_ATTR_FOUND_ROWS = false` i `true`, ustawionego przy tworzeniu połączenia. Każdy wariant DML działał w osobnej transakcji z rollbackiem. Testy tworzyły własne tabele z losowymi nazwami w schemacie `test` i usuwały je w `finally`. Wyniki dotyczą **surowego PDO `rowCount()`**, nie nowej wersji frameworka, której nie zaimplementowano.

### Wyniki DML

| Operacja | FOUND_ROWS=false | FOUND_ROWS=true | Wniosek |
| --- | ---: | ---: | --- |
| INSERT nowego rekordu | 1 | 1 | Typowy INSERT jednego wiersza pozostaje sukcesem. |
| INSERT IGNORE duplikatu | 0 | 0 | Bez maskowania zera przestanie wyglądać jak dodany wiersz. |
| UPSERT: wstawienie nowego | 1 | 1 | Sukces wstawienia. |
| UPSERT: istniejący rekord, te same wartości | 0 | 1 | Ustawienie opcji zmienia licznik. |
| UPSERT: istniejący rekord, zmiana wartości | 2 | 2 | `2` nie oznacza tu dwóch zmodyfikowanych rekordów. |
| REPLACE istniejącego rekordu | 2 | 2 | `2` jest zgodne z semantyką tej operacji w teście. |
| DELETE istniejącego rekordu | 1 | 1 | Usunięto jeden. |
| DELETE nieistniejącego rekordu | 0 | 0 | Obecny wrapper zamienia zero na jeden; po poprawce brak rekordu będzie widoczny. |
| DELETE dwóch rekordów | 2 | 2 | Dla tego testu 2 usunięte rekordy. |
| UPDATE istniejącego, ta sama wartość | 0 | 1 | `true` pozwala uznać pasujący rekord za sukces. |
| UPDATE brakującego | 0 | 0 | Po usunięciu maskowania zera DAO może wykryć brak. |

Wygenerowany prosty `destroy()` sprawdza `== 1`, więc po przekazaniu prawdziwego zera operacja na nieistniejącym PK zgłosi swój istniejący wyjątek `ExecutionSqlException` zamiast zwracać sukces. Nie zmieniono kodu; to przewidywanie z kodu i testu PDO. Należy uzgodnić to jako zamierzoną zmianę zachowania i sprawdzić aplikacje zależne od idempotentnego `kill()`. Nie przyjmować ogólnej reguły „2 = dwa rekordy” dla wszystkich poleceń; UPSERT i REPLACE mają inne zasady.

### SELECT i `FOUND_ROWS()`

W osobnym teście na tabeli z trzema wierszami sprawdzono pobraną liczbę i bezpośrednio następujące `SELECT FOUND_ROWS()`:

| Zapytanie | Pobranych | `FOUND_ROWS()` przy obu ustawieniach PDO |
| --- | ---: | ---: |
| SELECT bez LIMIT | 3 | 3 |
| SELECT z LIMIT 1 | 1 | 1 |
| SELECT SQL_CALC_FOUND_ROWS z LIMIT 1 | 1 | 3 |

W tym teście `PDO::MYSQL_ATTR_FOUND_ROWS` nie zmieniło wyników `SELECT FOUND_ROWS()`. To różne mechanizmy mimo podobnej nazwy. Nie dowodzi to zgodności wszystkich typów SELECT ani zachowania frameworka przy kolejnych rewindach; ten test wykorzystywał bezpośrednie PDO, a nie `DB::query()` i `Collection`. Testowana wersja MySQL obsługiwała `SQL_CALC_FOUND_ROWS`; jego przyszłą dostępność i wpływ na wydajność trzeba rozpatrywać osobno.

### Ryzyka zmiany `getRowAffected()`

Obecne `mysql/DB::setRowAffected()` klasyfikuje SELECT po pierwszym znaku `S` i dla niego wykonuje `SELECT FOUND_ROWS()`, a dla pozostałych poleceń zamienia `rowCount() == 0` na `1`. Warunek nie rozróżnia pełnej składni SQL; np. komentarze przed SELECT albo zapytania zaczynające się od `WITH` mogą trafić na inną ścieżkę, a inne polecenia zaczynające się na S na ścieżkę SELECT. Nie jest to nowy błąd spowodowany opcją PDO, ale globalna zmiana tej logiki może zmienić zachowanie szerszej grupy zapytań. Nie proponować kolejnego uproszczonego parsera SQL jako pewnej klasyfikacji.

Usunięcie maskowania zera jest korzystne dla jednoznaczności, lecz jest **zmianą zachowania publicznego `getRowAffected()`**, także dla starych DAO i ręcznego SQL korzystających z nowego frameworka, niezależnie od regeneracji. Globalne `MYSQL_ATTR_FOUND_ROWS` zmieni ponadto wynik niezmieniającego UPSERT i zwykłego UPDATE w całej sesji. Klienci interpretujący 0 jako „nic się nie zmieniło” mogą uzyskać 1. Przy trwałych lub już otwartych połączeniach opcja musi być zastosowana przy ich tworzeniu i zweryfikowana; nie gwarantować efektu na istniejącym PDO.

Oddzielne `getRawRowCount()` albo tryb zgodności pozwalają stopniować migrację, ale jeśli stare generowane DAO nadal używa `getRowAffected()`, nie naprawią ich błędu bez regeneracji lub zmiany domyślnej semantyki. Inną opcją jest wersjonowana zmiana domyślnego zachowania w `braga/db` i przegląd aplikacji; wybór sposobu migracji pozostaje do uzgodnienia.

### Rekomendacja

1. Dla pierwszego wdrożenia MySQL przygotować obsługę PDO z `MYSQL_ATTR_FOUND_ROWS` w konstruktorze i prawdziwą liczbą z DML. Jawnie opisać nowy kontrakt: przy zwykłym UPDATE liczba **pasujących** wierszy, nie koniecznie fizycznie zmienionych; przy innych SQL interpretacja zgodna z daną operacją.
2. Przed zmianą domyślną zinwentaryzować `getRowAffected()` i UPSERT/REPLACE/INSERT IGNORE w aplikacjach, a zmianę udostępnić z jasnym mechanizmem migracji. Użytkownik zaakceptował docelową semantykę dla UPDATE, ale sposób migracji publicznego `getRowAffected()` i DELETE wymaga przeglądu.
3. Dla generowanych `create/update/destroy` potwierdzić typowe scenariusze i oczekiwaną obsługę 0, 1, >1. Błąd wykryty po >1 dotyczy już wykonanego SQL; dopiero rollback może go cofnąć, o ile operacja była w aktywnej transakcji.
4. Wynik `getOriginal*()` aktualizować tylko po sukcesie zgodnym z nowym kontraktem DAO; przypadek nieudanego/niepewnego zapisu i rollbacku pozostaje osobny. Nie zakładać, że dowolny `save()` w ręcznym `obj` idzie wygenerowanym SQL.

### Testy przed wdrożeniem

Testy integracyjne na MySQL z rzeczywistym `braga/db` oraz wygenerowanym DAO: INSERT, UPDATE zmieniony/identyczny/brak, DELETE obecny/brak i >1, UPSERT wszystkie trzy warianty, INSERT IGNORE, REPLACE; porównać tryby kompatybilności i wartości DAO po błędzie. SELECT/`count()` z LIMIT, SQL_CALC_FOUND_ROWS, bez niego, komentarzem i CTE; zweryfikować ponowną iterację. Dwie sesje dla FOR UPDATE i rollback, a także start świeżego połączenia vs istniejące oraz brak/obecność trwałych połączeń. Testy we wcześniej opisanej sekcji 30 i powyżej nie zastępują tej integracji.

## 32. Decyzja: DELETE dla nieistniejącego rekordu

Użytkownik potwierdził, że nie używa UPSERT ani REPLACE w swoich przepływach. Podane wyżej wyniki pozostają informacją o ogólnej semantyce MySQL, ale obsługa specjalnych przypadków tych poleceń nie jest nowym wymaganiem aplikacyjnym.

Wygenerowany `DELETE` ma zgłaszać błąd, jeśli usunięto 0 rekordów. Docelowo dla typowego `destroy()` po kluczu głównym: dokładnie 1 usunięty rekord oznacza sukces, 0 lub więcej niż 1 — błąd. Nie zakłada się idempotentnego sukcesu przy ponownym usuwaniu tego samego ID. Kod generatora obecnie porównuje wynik z 1, ale błędna zamiana 0 na 1 w MySQL DB maskuje brak rekordu. Poprawka powinna przekazywać faktyczną liczbę i zachować odpowiedni wyjątek DAO; to zmiana zachowania także dla starych DAO korzystających z nowej wersji sterownika.

Przy wyniku >1 błąd wykrywany jest po SQL i sam nie cofa wykonanej operacji; rollback wymaga aktywnej transakcji. Związek z centralnym cache trzeba osobno przetestować: po skutecznym DELETE wpis danego PK musi zostać unieważniony, a po nieudanym DELETE nie wolno bez uzgodnienia uznać lokalnego obiektu za prawidłowo usunięty. Wcześniejsze referencje w PHP nie znikają automatycznie.

Weryfikacja integracyjna: DELETE istniejącego rekordu, tego samego ponownie i nieistniejącego ID; wynik SQL oraz wyjątek rzeczywistego wygenerowanego DAO; zachowanie cache, rollback i wcześniejszych referencji; warunek pasujący do >1 wiersza w bezpiecznej transakcji. Nie zakładać, że wykryty po wykonaniu wyjątek sam cofa zmiany.

## 33. Spójność centralnego cache po INSERT, UPDATE i DELETE

### Dlaczego potrzebna jest osobna polityka

Wygenerowany obecnie `destroy()` wykonuje DELETE i zwraca sukces, lecz nie usuwa rekordu z `self::$instance`. Zatem późniejsze `get(id)` w tym samym procesie może zwrócić obiekt usuniętego wiersza bez SELECT. `update()` również nie rozstrzyga przypadku, w którym inna instancja tego samego PK znajduje się w cache. Nie jest to wyłącznie hipotetyczne: `PolisaD24::zablokowaneObiekty()` oraz `OperacjaBlikCashflow::znajdzDoAktualizacji()` ręcznie tworzą nowe obiekty poza cache po blokującym SELECT.

Przy centralnym cache brak gwarancji jedynej instancji jest zamierzony: pełny/wyłączony cache, jego czyszczenie, ręczne DAO i starsze klasy mogą pozostawić kilka obiektów tego samego PK. Odczytywane z `getOriginal*()` wartości tych obiektów także są niezależnymi migawkami; nie należy ich po cichu scalać.

### Przykład wymagający decyzji

1. `$a = PolisaD24::get($id)` jest w cache.
2. Ręczna metoda `znajdzPoIdInsDoAktualizacji(...)` wykonuje `FOR UPDATE`, tworzy nowy obiekt `$b` dla tego samego rekordu, bez użycia cache.
3. `$b->setStatusBlik('W_TRAKCIE')->save()` zapisuje rekord w transakcji.
4. `PolisaD24::get($id)` może nadal zwrócić `$a`, którego pola są stare.

Powyższy scenariusz wynika ze statycznego kodu; nie jest testem nowego rozwiązania. `FOR UPDATE` chroni rekord na poziomie bazy w odpowiednim czasie, ale nie odświeża automatycznie oddzielnej instancji PHP ani statycznego cache.

### Warianty reakcji na zapis wykonywany inną instancją

**A. Zostawić poprzedni wpis cache.** Najmniej zmian, lecz następny zwykły `get()` może zwrócić wartość sprzed zapisu tego samego procesu. Nie rekomenduję jako domyślnej polityki nowego cache.

**B. Zastąpić poprzedni wpis obiektem `$b`.** Kolejny `get()` zobaczy zapisany stan, lecz istniejące `$a` pozostaje bez zmian. Jeśli `$a` miało niezapisane zmiany, nie tracą się z obiektu, ale przestaje on być obiektem w cache. Wprowadza regułę, że `save()` może zmienić tożsamość obiektu zwracanego przez zwykły `get()`; zgodnie z ograniczeniem tożsamości jest to dopuszczalne tylko po świadomym opisaniu. Pola zmodyfikowane przez trigger nadal mogą się różnić od stanu `$b`.

**C. Usunąć wcześniejszy wpis danego PK.** Kolejny `get()` wykona SELECT i utworzy obiekt zgodny z widokiem bieżącej transakcji/połączenia. Nie zmienia ani `$a`, ani `$b`, nie udaje synchronizacji i nie zajmuje automatycznie miejsca w cache; zwiększa liczbę SELECT. Przy odczycie z tego samego MySQL połączenia w transakcji widać własne zapisy, ale szczegóły widoczności i triggerów wymagają testu. To rekomendowany bezpieczniejszy wariant dla **innej** instancji, pod warunkiem uzgodnienia z użytkownikiem.

**D. Przepisać zapisane pola do `$a` w miejscu.** Wszystkie referencje do `$a` zobaczą nowe dane, ale może to skasować niezapisane zmiany i wartości oryginalne `$a`, także w trakcie tej samej transakcji. Uzgodniona zgoda na utratę zmian dotyczyła pierwszego świadomego `getForUpdate`, nie ogólnie zapisu na innej instancji. Nie proponować tego bez osobnej decyzji.

### Wstępna tabela polityki

| Zdarzenie | Propozycja dla nowego centralnego cache | Skutek dla referencji |
| --- | --- | --- |
| Udany `INSERT`, nowy PK i brak wpisu | Po ustawieniu PK można umieścić zapisany obiekt w cache, jeśli jest włączony i oba limity pozwalają; inaczej nie dodawać. | Zwrócony obiekt pozostaje użyteczny niezależnie od przyjęcia do cache. |
| Udany `INSERT`, wpis tego PK już istnieje | Nie pozostawiać poprzedniego wpisu jako wiarygodnego; unieważnić go, a ewentualne wstawienie nowego obiektu omówić osobno. | Dawne referencje nadal istnieją; nie zmieniamy ich pól. |
| Udany `UPDATE`, wpis cache jest tą samą instancją | Zachować ten wpis i po sukcesie ustalić nową migawkę `getOriginal*()`. | Tożsamość w cache pozostaje; wartości serwera z triggera nie są automatycznie znane. |
| Udany `UPDATE`, w cache inny obiekt tego PK | Proponowane: usunąć wpis dla PK; nie kopiować pól między obiektami. | Kolejne `get()` zapyta bazę; stare obiekty pozostają w rękach aplikacji. |
| `UPDATE` lub `DELETE` zwraca 0 | Zgłosić uzgodniony błąd; rozważyć unieważnienie wpisu dla PK, bo w odczycie operacji rekord nie pasował. | Nie aktualizować `getOriginal*()` jak po udanym zapisie; nie modyfikować dawnych obiektów. |
| Udany `DELETE` | Usunąć wpis danego modelu/PK niezależnie od tego, czy kasujący obiekt jest tą samą instancją. | Późniejsze `get()` nie zwróci usuniętego wpisu; wcześniejsze zmienne nadal zawierają obiekt. |
| `UPDATE`/`DELETE` dotyczy >1 | Zgłosić błąd; wskazane ostrożne unieważnienie właściwego zakresu cache lub całego cache, gdy nie wiadomo, które wpisy się zmieniły. | Sam wyjątek nie cofa SQL; potrzebny rollback aktywnej transakcji. |
| SQL kończy się błędem lub wynik zapisu jest niepewny | Nie przyjmować sukcesu ani nowego oryginału; rozważyć unieważnienie właściwych wpisów, a przy niepewnej transakcji całego cache. | Istniejące obiekty nie są automatycznie cofane; zgodnie z uzgodnionym rollbackiem cache jest czyszczony. |

Bezwarunkowe wstawienie dowolnego obiektu po `UPDATE` nie jest konieczne: przy pełnym lub wyłączonym cache nie należy obchodzić ustalonych limitów. Nadpisanie istniejącego wpisu nie powiększa cache, ale jest odrębną semantyką, wymagającą decyzji B kontra C.

### Transakcje, rollback i granice gwarancji

Przed `commit()` można odczytać własne zapisy tej transakcji, ale inna sesja nie musi ich jeszcze widzieć; centralny cache nie jest współdzielonym ani transakcyjnym cache bazy. Po `rollback()` zgodnie z decyzją użytkownika czyszczony jest cały nowy cache, również wpisy powstałe po INSERT i istniejące po UPDATE. Trzymane przez aplikację instancje nie cofają pól ani oryginałów; nowy `get()` wykonuje SELECT.

Przy `commit()` wartości PHP po udanym UPDATE nie muszą odpowiadać danym zapisanym przez trigger i mogą później zdezaktualizować się przez operacje innych sesji. Zwykły cache jest domyślnie zaprojektowany tak, aby ograniczać kolejne SELECT; nie może więc obiecywać najświeższych danych wobec zewnętrznych zapisów. Pierwsze `getForUpdate()` w nowej transakcji ma ponownie uzyskać blokadę i odświeżyć wybrany obiekt w cache.

Ręczne SQL `UPDATE` / `DELETE` omijające wygenerowane DAO, inne procesy, triggery oraz stare DAO z własnym cache nie zawsze dadzą się powiązać z kluczem w centralnym magazynie. Możliwe jest jawne czyszczenie/unieważnienie po takich operacjach albo dopiero szerszy mechanizm śledzenia; nie wolno twierdzić, że sam centralny magazyn automatycznie widzi wszystkie zmiany bazy.

### Integralność kluczy

Cache powinien być indeksowany po tożsamości modelu i bezkolizyjnym kluczu złożonym. Obecny generator składa wartości PK znakiem `_`; może to tworzyć kolizje. Ponadto `UPDATE` i `DELETE` używają bieżących wartości PK z obiektu, a nie oryginału. Nie przesądzać w ramach unieważniania cache, że modyfikacja PK w obiekcie zmienia istniejący rekord; odrębnie ustalić kontrakt mutacji PK i testy. Nie usuwać przypadkowego wpisu innego rekordu z powodu błędnego klucza.

### Testy integracyjne do realizacji

- Rzeczywiste DAO plus ręczny obiekt dla tego samego PK: update przez tę samą instancję i przez inną, wynik `get()`, liczba SELECT, zachowanie dawnych referencji i `getOriginal*()`.
- Usunięcie rekordu przez instancję z cache i spoza cache; następny `get()` po sukcesie, po `DELETE=0`, po rollbacku oraz po ponownym wstawieniu tego samego PK.
- Zapis i odczyt przed commit oraz po rollback/commit, z triggerem i z dwiema sesjami; ograniczenia cache 0/pełny i ponowne włączenie.
- Wynik >1 w transakcji z rollbackiem, niepewny błąd SQL/commit, ręczne SQL poza DAO oraz stare i nowe DAO w jednym procesie.
- Zmiana PK, złożony PK i dwa zestawy wartości, które po sklejeniu `_` kolidują; wykazać, że nowe klucze wewnętrzne ich nie mylą.

## 34. Klucze główne: decyzja o unieważnianiu i dalsza analiza

Użytkownik zaakceptował unieważnienie wpisu centralnego cache po udanym zapisie przez inną instancję tego samego rekordu. Następny `get(id)` ponownie odczyta dane. Istniejące referencje do obu obiektów pozostają bez automatycznej zmiany. Polityka dla zapisu tą samą instancją oraz pozostałych błędów jest opisana w sekcji 33.

### Zmiana PK w obiekcie już odczytanym

Obecny generator tworzy settery PK. `get(id)` umieszcza obiekt w tablicy pod pierwotnym kluczem, lecz zwykły setter PK nie wywołuje `updateFactoryIndex()`. Generowany `UPDATE` nie umieszcza PK w `SET`, natomiast w `WHERE` korzysta z **bieżącej wartości pola PK**. Generowany `DELETE` również używa bieżącego PK.

Przykład hipotetyczny na podstawie kodu:

```php
$a = PolisaD24::get(10); // cache: 10 -> obiekt $a
$a->setIdPolisaD24(20);
$a->save();              // obecny UPDATE użyje WHERE id_polisa_d24 = 20
```

Nie jest to zmiana PK rekordu 10 na 20. Jeśli rekord 20 istnieje, jego pola mogą zostać zmienione danymi z obiektu pierwotnie odczytanego dla 10. Poprawne `rowCount() == 1` nie wykryje pomyłki, bo rzeczywiście dopasowano jeden rekord. `DELETE` po analogicznej zmianie PK może wybrać rekord 20. Jednocześnie cache może nadal mapować 10 na obiekt, którego getter PK zwraca 20. Przykład to wniosek z kodu, nie wykonany test; wymaga testu na izolowanej bazie.

Tożsamość transakcji/`FOR UPDATE` również musi obejmować PK: blokada rekordu 10 nie jest podstawą do oznaczenia obiektu jako zablokowanego dla 20 po zmianie pola. Sam bool lub token transakcji bez przypisania do klucza nie wystarczy.

Nie każdy setter `setId...()` zmienia PK: niektóre ustawiają klucz obcy lub zwykłe pole biznesowe. W Nagare istnieją uzasadnione ustawienia PK dla **nowego** obiektu przed INSERT, m.in. `PlikBlikCashflow::get()->setIdPlikCashflow(...)` i `KeyStore::get()->setIdKeyStore(...)`. Nie wolno ich blokować ogólną regułą zakazującą setterów ID.

### Warianty obsługi zmiany PK dla istniejącego obiektu

1. **Zakaz po odczycie/zapisie istniejącego rekordu.** Przy próbie zmiany z oryginalnego PK zgłosić wyjątek; nowy obiekt może ustawić PK przed INSERT, a framework może przypisać automatyczny ID po udanym INSERT. Zabezpiecza przed przypadkowym retargetowaniem, lecz może zmienić przepływy w istniejących aplikacjach. Nadpisane settery i bezpośredni zapis chronionych pól wymagają kontroli również przed UPDATE/DELETE, nie wyłącznie w setterze. Identyczną znormalizowaną wartość można dopuścić.
2. **Zezwolić na zmianę PK jako rzeczywistą operację bazy.** SQL musiałby używać oryginalnego PK w WHERE i nowego PK w SET; wymaga to polityki kluczy obcych, konfliktu z innym rekordem, cache, `getOriginal*()`, blokady i rollbacku. To szersza funkcja, której obecny generator nie realizuje; nie rekomenduje się wprowadzać jej niejawnie.
3. **Pozostawić obecną semantykę.** Najmniej zmian, lecz ryzyko zapisu lub usunięcia innego rekordu oraz niespójnego cache i oznaczenia blokady. Co najmniej wymagałoby diagnostyki przed SQL; nie rekomendowane jako docelowa zasada bez świadomej decyzji.

Wstępnie rekomenduję wariant 1: dopuszczać PK dla nowych obiektów, a dla już odczytanych zapisanych obiektów chronić oryginalny PK. Ze względu na zgodność ewentualny wyjątek i plan migracji wymagają uzgodnienia z użytkownikiem. Kontrola musi działać także dla obiektów pominiętych przez cache i ręcznej materializacji, w granicach nowego generatora; stare DAO nie odziedziczą nowego mechanizmu bez regeneracji.

### Jednoznaczny wewnętrzny klucz cache

Obecne generowane `getKey()` i niektóre klucze tablicy sklejają części PK przez `_`: `('a_b', 'c')` oraz `('a', 'b_c')` dają `a_b_c`. W `Collection::toArray()` użycie tego samego `getKey()` może dodatkowo nadpisać jeden element drugim, niezależnie od nowego magazynu cache.

Nowy cache powinien otrzymać uporządkowany zestaw wartości PK i zakodować granice części jednoznacznie, a nie używać publicznego sklejanego `getKey()`. Można zachować dotychczasowe publiczne `getKey()` dla kompatybilności, ale wtedy nie naprawiamy kolizji w `toArray()`; zmiana jego formatu to osobna decyzja, mogąca wpłynąć na klucze tablic i kod aplikacji.

Wewnętrzne kodowanie musi uwzględniać typ i normalizację zgodną ze schematem, tak aby `get(id)` i `getByDataSource()` reprezentowały ten sam rekord w spójny sposób (np. liczby z PDO jako napis vs int). Nie należy bezrefleksyjnie utożsamiać wszystkich postaci tekstowych: klucze tekstowe, zera wiodące i collation MySQL mogą mieć szczególne reguły. Bezkolizyjne zakodowanie części nie gwarantuje samo w sobie zgodności z regułami równości bazy, np. collation niewrażliwej na wielkość liter. Warianty normalizacji oraz możliwość dwóch reprezentacji tego samego klucza trzeba zbadać na rzeczywistych schematach; cache nie może twierdzić, że generowanie klucza PHP jest automatycznie równoważne każdej collation.

### Testy

- Nowy obiekt z PK nadanym przez aplikację i automatyczny ID po INSERT; istniejący obiekt ze zmianą i bez zmiany PK; przypadki `UPDATE` i `DELETE`, w tym istnienie obu rekordów, w izolowanej transakcji z rollbackiem.
- Zmiana PK po odczycie FOR UPDATE: sprawdzić, że nie można traktować blokady PK=10 jako blokady PK=20. Osobno setter nadpisany i zmiana chronionego pola w potomku.
- Dwa wieloczęściowe PK z separatorami, liczby int/string, zera wiodące, stringi i collation; `get`, źródło danych, unieważnienie, limit oraz dwa obiekty biznesowe/DAO.
- Kolizja w publicznym `getKey()` i `Collection::toArray()` jest oddzielnym testem zgodności; nie ogłaszać jej naprawy samą zmianą wewnętrznego klucza cache.

## 35. Decyzje: zachowawcze unieważnianie cache i niezmienny PK

### Zasada ogólna

Użytkownik akceptuje zasadę, że w razie wątpliwości co do wiarygodności wpisów cache należy je wyczyścić, aby kolejny odczyt poszedł do bazy. Czyszczenie może być selektywne dla znanych wpisów albo globalne, stosownie do kontekstu. Wyczyszczenie wpisu usuwa referencję magazynu, nie zmienia obiektu w zmiennych aplikacji; ograniczenie to dotyczy także blokady, `getOriginal*()` oraz rollbacku.

Proponowana reguła wyboru: jeśli znamy wiarygodnie model i pełny PK wszystkich wpisów, których stan mógł się zmienić, można wyczyścić tylko te wpisy. Jeżeli nie znamy pełnego zakresu skutków, niepewny jest stan transakcji/połączenia albo SQL mógł zmienić wiele nieznanych rekordów, bezpieczniejsze jest wyczyszczenie całego nowego centralnego cache. Ocena niezawodności rozpoznania wpływu SQL wymaga dalszego projektu: ręczne zapytania, triggery i zależności między tabelami mogą mieć skutki szersze niż bezpośrednio wskazany PK. Nie twierdzimy, że framework zawsze automatycznie wykryje wszystkie takie skutki.

Przykłady do projektu:

| Sytuacja | Wstępny kierunek | Istotne ograniczenie |
| --- | --- | --- |
| Udany wygenerowany `DELETE` po pewnym PK | Usuń znany wpis modelu/PK. | Jeśli działanie bazy powoduje skutki w innych encjach, trzeba wiedzieć, czy należy wyczyścić także ich wpisy. |
| Udany `UPDATE` innego obiektu tego samego PK | Usuń znany wpis zgodnie z uzgodnieniem w sekcji 34. | Stare referencje pozostają; kolejny `get` może zwrócić inną instancję. |
| `UPDATE` / `DELETE` pasuje do 0 wierszy | Rozważyć usunięcie znanego wpisu przed zgłoszeniem błędu. | Należy uwzględnić właściwe połączenie/izolację i nie uznawać obiektu za pomyślnie zapisany/usunięty. |
| Ręczny lub zbiorczy SQL o nieznanym zakresie skutków | Globalne czyszczenie, gdy wywołujący/framework wie, że stan może być nieaktualny. | Brak pełnego parsera/śledzenia zmian oznacza, że automatyczne rozpoznanie każdego takiego SQL nie jest zapewnione. |
| `rollback()` | Globalnie wyczyścić nowy cache — już uzgodnione. | Wcześniejsze obiekty PHP nadal zawierają stan w pamięci. |
| Niepewny wynik commit, utrata połączenia lub >1 wiersz | Unieważnić kontekst blokady i zachowawczo rozważyć globalne czyszczenie. | Czyszczenie cache nie ustala, czy commit się powiódł, i nie cofa SQL; >1 wymaga rollbacku aktywnej transakcji. |

Globalne lub selektywne czyszczenie w aktywnej transakcji może spowodować, że następny `getForUpdate()` nie znajdzie wcześniejszej instancji, nawet jeśli aplikacja ją trzyma. Jest to zgodne z przyjętym ograniczeniem tożsamości, ale może pozostawić niezapisane zmiany wyłącznie w starej instancji. Nie należy po cichu ich kopiować lub zakładać, że zniknęły. Dodatkowy SELECT przy cache miss podlega zwykłej izolacji transakcji; nie oznacza bezwarunkowo widoczności ostatniego commitu innej sesji.

### Niezmienność PK po odczycie lub pierwszym zapisie

Użytkownik akceptuje zasadę, że PK obiektu już odczytanego jest niezmienny. Nowy obiekt może mieć PK ustawiany przed pierwszym zapisem, a generator rozpoznaje autonumerację i dostosowuje INSERT. W szczególności nie wolno uniemożliwić ustawienia automatycznego ID przez framework po udanym INSERT. Po pierwszym udanym zapisie obiektu PK również staje się jego trwałą tożsamością; dokładny moment i sposób stosowania kontroli podczas aktualizacji migawki wymaga projektu implementacji.

Proponowana ochrona: dla istniejącego obiektu próba zmiany którejkolwiek części oryginalnego PK zgłasza błąd przed niebezpiecznym SQL. Wygenerowany setter może wykrywać ją wcześniej, ale sama kontrola w setterze nie wystarczy: klasa potomna może nadpisać setter lub bezpośrednio zmienić `protected` pole. Dlatego `UPDATE` i `DELETE` powinny dodatkowo zweryfikować bieżące PK względem znanej oryginalnej tożsamości przed wysłaniem SQL, także przy wyłączonym lub pełnym cache. Ustawienie tej samej wartości po normalizacji nie powinno być traktowane jako zmiana. Zasady porównywania typów i collation MySQL wymagają testów i ustalenia; nie zakładać automatycznej równoważności PHP i bazy.

Wewnętrzne mapowanie z bazy i odświeżenie `FOR UPDATE` muszą mieć kontrolowaną ścieżkę, która nie zablokuje inicjalnej hydratacji lub ustawienia automatycznego ID, ale też nie przeniesie obiektu na inny rekord. Znacznik blokady musi dotyczyć oryginalnego modelu/pełnego PK, transakcji i połączenia. Poprawne `rowCount() == 1` nie zastępuje walidacji tożsamości przed SQL. Zmiana PK jako operacja w bazie nie jest objęta tym projektem.

W istniejących aplikacjach settery PK mogą być nadpisane lub używane po odczycie; generowanie nowego zachowania to świadoma zmiana semantyki, wymagająca przeglądu, analizy statycznej i testu ładowania/przepływów po regeneracji. Starych DAO nie obejmie nowa walidacja bez regeneracji.

### Następne testy

- Zmiana PK już odczytanego obiektu przez setter i przez pole klasy potomnej, `UPDATE` oraz `DELETE`: wyjątek przed SQL, niezależnie od istnienia innego rekordu z proponowanym PK; odczyty obu rekordów po teście potwierdzają brak zmian.
- Nowy obiekt z PK nadanym przed INSERT i nowy obiekt z autonumeracją: `getOriginalId()` przed i po zapisie, PK w cache, rollback i ponowny odczyt.
- Złożony PK: zmiana jednej części, niezmienione wartości w innej reprezentacji PHP, kolizje tekstowe, pełna tożsamość tokenu FOR UPDATE.
- Selektywne i globalne czyszczenie, skutki INSERT/UPDATE/DELETE oraz zapisów inną instancją, czyszczenie w transakcji, błąd 0 i >1, rollback, niepewny commit i ręczny SQL. Dwie sesje MySQL dla potwierdzenia rzeczywistej blokady i skutków rollbacku.

## 36. Transakcje MySQL i opcjonalny czas oczekiwania na blokadę

Użytkownik poprosił o dodatkową, opcjonalną możliwość ustawienia czasu oczekiwania na zwolnienie blokady, z zachowaniem obecnego domyślnego zachowania, gdy opcja nie jest ustawiona. Nazwa i dokładny zakres ustawienia pozostają do uzgodnienia; nie zmieniono kodu.

### Test dwóch połączeń

Na MySQL 8.4.11, z PHP 8.3.38/PDO, wykonano test na własnych tabelach o losowych nazwach w schemacie `test`; tabele usunięto w `finally`. Pierwsza sesja rozpoczęła transakcję i wykonała `SELECT ... FOR UPDATE`, druga ustawiła sesyjnie `innodb_lock_wait_timeout = 1`, rozpoczęła transakcję i próbowała wykonać blokujący SELECT tego samego wiersza.

- Druga sesja otrzymała `SQLSTATE HY000`, MySQL `1205` po ok. 1,008 s.
- `PDO::inTransaction()` w drugiej sesji bezpośrednio po błędzie zwracało `true`; w teście wykonano następnie jawny rollback.
- Poprzednia sesyjna wartość na tym serwerze wynosiła 50 s, po teście została przywrócona do 50 s. To wynik konkretnego środowiska, nie sztywne ustawienie frameworka dla wszystkich serwerów.
- W osobnym przebiegu, gdy sesja A trzymała blokadę, UPDATE sesji B dostał timeout 1205; po commit sesji A kolejny UPDATE B objął jeden wiersz. Test potwierdza blokadę między rzeczywistymi połączeniami PDO dla użytego scenariusza.

Pierwsza próba dodatkowego testu DDL użyła `ALTER TABLE` i zakończyła się błędem uprawnień użytkownika testowego; właściwy test powtórzono przy użyciu `CREATE TABLE`. Transakcję i własne tabele posprzątano. Nie dokonano zmian w aplikacji ani danych produkcyjnych.

### Niejawny commit i stan frameworka

W powtórzonym teście A wykonała `beginTransaction()`, zmieniła wiersz, a następnie wykonała `CREATE TABLE` na własnej nowej tabeli. `PDO::inTransaction()` zmieniło się z `true` przed DDL na `false` po nim, a druga sesja widziała zmienioną wartość. W tym środowisku test potwierdza niejawne zakończenie transakcji przez tę operację DDL. Nie należy rozszerzać tego wyniku automatycznie na wszystkie SQL i serwery bez testów.

Obecny `mysql/DB` ma własny statyczny bool `inTransaction`, ustawiany przez metody frameworka. Nie aktualizuje go po każdym możliwym SQL, a `isTransactionStarted()` zwraca tylko ten bool. Po niejawnej zmianie transakcji w bazie flaga frameworka może więc nie odzwierciedlać rzeczywistego stanu PDO/serwera. Jest to wniosek z porównania istniejącego kodu z bezpośrednim testem PDO, a nie test zmodyfikowanego frameworka.

Token transakcji opisany wcześniej nie może opierać się wyłącznie na tym boolu. Przed ponownym użyciem cache jako rzekomo zablokowanego obiektu lub materializacją blokującej kolekcji trzeba ustalić wiarygodny aktywny kontekst i powiązanie z połączeniem/PK. `PDO::inTransaction()` pomaga wykryć przynajmniej zaobserwowany koniec transakcji, ale samo nie dowodzi, że dany rekord nadal jest zablokowany przy operacjach poza kontrolą frameworka. Niepewny stan powinien unieważnić uprawnienie do pominięcia SQL i uruchomić uzgodnioną zachowawczą politykę cache. Nie zakładać, że próba weryfikacji zawsze powinna automatycznie rozpoczynać nową transakcję lub odtwarzać blokady.

Obecne `startTransaction()` przy już ustawionym boolu po prostu nie rozpoczyna kolejnej transakcji; brak tu savepointów/licznika zagnieżdżeń. `commit()` i `rollback()` ustawiają bool false przed wywołaniem PDO. Obsługa nieudanego commit, przerwanego połączenia, DDL i wywołań poza frameworkiem wymaga osobnego stanu „niepewny” oraz testów. Decyzja o trybie ścisłym dla SQL bez transakcji pozostaje zgodna z wcześniejszym opt-in użytkownika; nie może to oznaczać fałszywego `isForUpdate() == true` w nowym modelu po wygaśnięciu kontekstu.

### Opcje czasu oczekiwania MySQL

MySQL InnoDB udostępnia dynamiczne sesyjne `innodb_lock_wait_timeout` w **całych sekundach**, z minimum 1; wpływa na oczekiwanie na blokady InnoDB, a nie na każdy rodzaj oczekiwania w systemie. Według dokumentacji domyślną wartością serwera jest 50 s, ale dany serwer lub sesja mogą mieć inne ustawienia. Bez ustawionej opcji framework nie powinien nadpisywać skonfigurowanej wartości. [MySQL 8.4: innodb_lock_wait_timeout](https://dev.mysql.com/doc/refman/8.4/en/innodb-parameters.html).

Możliwe zakresy API:

1. **Dla całej sesji/połączenia:** ustawić wartość przed pracą; następne operacje InnoDB na wspólnym połączeniu korzystają z niej, nie tylko `FOR UPDATE`, ale również UPDATE/DELETE. Najprostsze, lecz programista musi rozumieć szeroki zakres i reset między zadaniami.
2. **Dla transakcji:** przed rozpoczęciem zastosować sesyjne ustawienie, po końcu przywrócić poprzednie. Bezpieczniejsze pod względem zakresu, ale wymaga obsługi zagnieżdżonych prób startu transakcji, rollbacku, wyjątków, utraty połączenia i współdzielonego połączenia.
3. **Dla pojedynczego odczytu:** przed SQL ustawić wartość sesji, po jego zakończeniu/przerwaniu przywrócić poprzednią. Wymaga ochrony `try/finally`, dokładnego zachowania przy błędzie przywrócenia oraz właściwej obsługi drugiego `rewind()` kolekcji, który może wykonać SQL ponownie. Współbieżne zadania korzystające z jednej sesji nie powinny sobie zmieniać ustawień bez izolacji. MySQL 8.4 podaje, że `SET_VAR` hint nie stosuje się do tej zmiennej, więc nie należy go przyjmować jako prostego rozwiązania per-statement.

Rekomendowany kierunek do omówienia: opcjonalny parametr w konfiguracji dla **sesji DB**, z `null` oznaczającym brak zmian obecnego zachowania. Ustawić wartość po połączeniu i ponownym połączeniu; dla trwałych/współdzielonych połączeń opracować reset granicy żądania/zadania. Opcja transakcyjna lub per-query może powstać później, gdy będzie potrzebna. Poprawna obsługa jednostki i zakresu: walidować liczbę całkowitą według wspieranej wersji serwera. `0` nie jest tu równoważne bez czekania; ewentualne `NOWAIT`/`SKIP LOCKED` są osobnymi zachowaniami SQL i wymagają osobnego projektu. Nie utożsamiać tego ustawienia z `PDO::ATTR_TIMEOUT`, timeoutem sieci, blokadami metadanych czy terminem całego requestu.

### Obsługa timeoutu i błędów

Na testowanym serwerze `1205` nie zakończyło od razu transakcji PDO. Dokumentacja MySQL wskazuje, że domyślnie timeout wycofuje oczekujące polecenie, a opcja serwera może wymusić rollback całej transakcji; deadlock może wycofać całą transakcję. Nie zakładać jednego zachowania dla obu przypadków. [MySQL: InnoDB error handling](https://dev.mysql.com/doc/refman/8.0/en/innodb-error-handling.html).

`mysql/DB::translateException()` obecnie porównuje cały tekst wyjątku PDO z jednym komunikatem. Warto przeanalizować rozpoznanie błędu według SQLSTATE i numeru MySQL z `errorInfo`, przy zachowaniu publicznego typu/komunikatu błędu zgodnie z polityką zgodności. Błąd timeoutu nie może oznaczać udanego `FOR UPDATE` ani ustawiać flagi obiektu. Nie podejmować automatycznego retry bez osobnej decyzji; konieczne jest określenie czy aplikacja może/powinna ponowić statement czy całą transakcję.

### Testy przed implementacją

- Dwie sesje i `SELECT ... FOR UPDATE`: brak ustawienia pozostawia wartość środowiska; ustawione 1/krótszy zakres wpływa na czas i błąd 1205; sprawdzić realny czas w tolerancji, bez sztywnych założeń o schedulerze.
- Timeout dla UPDATE/DELETE na tym samym połączeniu: udokumentować szeroki zakres sesyjny; oddzielnie metadata lock i timeout sieci, których nie należy nazywać tą samą opcją.
- Rollback po timeout, deadlock, reconnect, niejawny commit, ponowne użycie istniejącego/trwałego połączenia, kilka zadań w workerze i poprawne przywrócenie/brak przecieku ustawień.
- `FOR UPDATE` i cache po wygaśnięciu/niepewności transakcji; brak fałszywego tokenu; pierwsza i następne iteracje kolekcji, w tym ponowne wykonanie SQL.

## 37. Czy PDO może zastąpić flagę transakcji frameworka?

Użytkownik pyta o wykorzystanie wewnętrznego stanu PDO zamiast bieżącego ręcznie utrzymywanego `DB::$inTransaction`. Akceptuje ryzyko niejawnego commitu przy `CREATE TABLE`; nie dodajemy specjalnej ochrony przed takim DDL. Wynik testu DDL z sekcji 36 pozostaje informacją o działaniu MySQL, nie nowym wymaganiem zabezpieczeń.

### PDO::inTransaction()

PDO ma `inTransaction(): bool`: zwraca informację, czy sterownik uważa połączenie za będące w transakcji. Dokumentacja: [PDO::inTransaction](https://www.php.net/manual/en/pdo.intransaction.php). Na udostępnionej bazie MySQL 8.4.11, z PHP 8.3.38/mysqlnd, bez tworzenia tabel, wykonano sekwencję:

| Etap | `PDO::inTransaction()` |
| --- | --- |
| Przed transakcją | false |
| Po `beginTransaction()` — T1 | true |
| Po `commit()` | false |
| Po kolejnym `beginTransaction()` — T2 | true |
| Po `rollBack()` | false |

Rekomendacja dla MySQL: rozważyć zastąpienie statycznego boola frameworka pytaniem o `PDO::inTransaction()` na bieżącym połączeniu, z testami bieżącej semantyki `startTransaction`/`commit`/`rollback`, braku połączenia, błędów i reconnect. Nie wywoływać bez potrzeby `connect()` tylko po to, aby odpowiedzieć na pytanie o nieistniejące połączenie. Szczegóły zachowania dla innych sterowników ocenić osobno. W testowanym środowisku PDO odnotowało także zaobserwowany implicit commit DDL, ale użytkownik nie wymaga specjalnego zabezpieczenia takiego scenariusza.

### Ograniczenie: aktywność a tożsamość transakcji

`inTransaction()` odpowiada `true/false`, nie zwraca publicznego identyfikatora T1/T2 ani listy zablokowanych rekordów. Dlatego nie może samo rozróżnić takiej sekwencji:

```php
DB::startTransaction();               // T1; PDO -> true
$a = Polisa::getForUpdate(123);       // blokada uzyskana w T1
DB::commit();                         // PDO -> false
DB::startTransaction();               // T2; PDO -> true
// Samo true nie mówi, że blokada $a należała do T1, a nie T2.
```

Jeżeli `$a->forUpdate` pozostanie `true`, to `isForUpdate = forUpdate && PDO::inTransaction()` da fałszywie dodatni wynik w T2. Podobnie stara kolekcja `FOR UPDATE` mogłaby mieć błędnie ważne oznaczenie w nowej transakcji. To nie jest problem DDL — występuje również przy zwykłym commit i kolejnym `startTransaction()`.

Możliwe rozwiązania:

1. **Niewielki kontekst/generacja transakcji.** PDO jest źródłem prawdy o tym, czy trwa transakcja; osobny identyfikator tylko wiąże obiekt i kolekcję z konkretnym rozpoczęciem oraz połączeniem. Nie jest to drugi bool utrzymujący samą aktywność. Trzeba aktualizować go przy rozpoczęciu i końcu przez API, zachowawczo traktować niepewny stan, a wyjątki i reconnect testować.
2. **Unieważnianie wszystkich obiektów i kolekcji po commit/rollback.** Bez identyfikatora można zapamiętywać obiekty/uchwyty i po końcu transakcji jawnie wygaszać ich oznaczenia. Obejmuje także stare referencje poza cache i nieużyte jeszcze kolekcje, inaczej stary obiekt znów mógłby wydawać się zablokowany przy T2. Może używać słabych referencji, ale rejestr oraz operacje resetu są również stanem do utrzymywania; przy 100 tys. obiektów należy ocenić koszt. Globalne czyszczenie samego cache nie unieważnia starych zmiennych PHP.
3. **Zawsze na nowo wykonywać SELECT FOR UPDATE.** Nie rozwiązuje samodzielnie problemu flag starych obiektów/kolekcji, a bez odpowiedniego rozróżnienia może nadpisać niezapisane zmiany przy drugim pobraniu w tej samej transakcji. Zmieniałoby też uzgodnioną optymalizację, więc nie rekomenduje się jako prostej zamiany.

Wstępnie rekomenduję PDO jako źródło stanu aktywności, a jeśli zachowujemy uzgodnione rozróżnienie T1/T2 i ponowne pobranie z cache w tej samej transakcji — najprostszy niewielki kontekst identyfikujący **konkretną** transakcję albo alternatywne bezpieczne unieważnianie. To dwie różne potrzeby: można usunąć ręczne dublowanie boola, ale aktywne `true` samo nie daje historii własności blokady.

Obsługa transakcji rozpoczętych SQL-em poza `PDO::beginTransaction()` oraz wewnętrzne szczegóły sterowników mogą być różne; dokumentacja ostrzega o ograniczeniach transakcji sterowanych poza API PDO. W założonym kontrakcie frameworka inicjowanie przez `DB::startTransaction()` i kontrola na tym samym połączeniu jest prostszą bazą testów. [Dokumentacja PDO o transakcjach](https://www.php.net/manual/en/pdo.transactions.php).

### Testy

- `DB::isTransactionStarted()` przed/po start, commit, rollback i nieudanych operacjach vs `PDO::inTransaction()` na tym samym uchwycie; obecne zagnieżdżone wywołania start/commit.
- T1 `getForUpdate`, commit, T2 `getForUpdate`: drugie pobranie musi uzyskać blokadę, nawet jeśli `$a` i stara kolekcja pozostały w pamięci. Dwie sesje MySQL potwierdzają rzeczywistą blokadę.
- Dwa pobrania w T1 z tym samym wpisem cache zachowują niezapisany setter, natomiast czyszczenie cache lub limit mogą powodować różne instancje zgodnie z akceptacją użytkownika.
- Błąd 1205, rollback, utrata i ponowne połączenie, rozróżnienie starych referencji oraz ręcznych klas DAO; bez specjalnej ochrony przed `CREATE TABLE` w transakcji.

## 38. Decyzja o PDO i zakresie transakcji

Użytkownik włączył do zakresu przejście na `PDO::inTransaction()` w miejsce ręcznie utrzymywanego stanu aktywności transakcji; framework nie ma obsługiwać wielu równoległych transakcji i nie jest to wymagane. Wprowadzona wcześniej akceptacja ryzyka `CREATE TABLE` wewnątrz transakcji pozostaje w mocy. Szczegóły zgodności metod `startTransaction`, `commit`, `rollback`, braku połączenia i testy pozostają do projektu.

### Ważne doprecyzowanie: kolejne transakcje nie są równoległe

Wcześniejszy przykład T1 → commit → T2 występuje na jednym połączeniu **kolejno**, nie równolegle. PDO w T2 zwraca `inTransaction() == true`, ale blokady T1 wygasły. W Nagare `GenerujRaportBlikJob::wykonaj()` faktycznie wywołuje `getForUpdate()` dla tego samego ID w dwóch kolejnych transakcjach; to wcześniej rozpoznany problem pierwotnego zakresu. Brak obsługi równoległych transakcji nie usuwa automatycznie tego przypadku.

Użytkownik napisał też, że kwestia „czy to ta sama transakcja” jest poza zakresem. Należy potwierdzić, czy oznacza to również rezygnację z wcześniejszego wymagania ponownego zablokowania rekordu i prawidłowej flagi po commit → nowa transakcja. Tego nie należy zakładać, ponieważ byłoby to sprzeczne z dotychczasową akceptacją dotyczącą `getForUpdate()` i blokującej kolekcji.

Jeśli wcześniejsza gwarancja dla kolejnych transakcji pozostaje, `PDO::inTransaction()` może zastąpić bool aktywności, lecz kończenie transakcji musi w jakiś sposób unieważniać uprawnienia wynikające z poprzedniej blokady, także dla obiektów trzymanych poza cache. Sposób (kontekst, unieważnienie zarejestrowanych referencji lub inna uzgodniona semantyka) pozostaje do projektu; nie oznacza wspierania równoległych transakcji. Samo czyszczenie cache nie zmienia wcześniejszych obiektów w zmiennych aplikacji.

Jeżeli użytkownik świadomie wyłączy również wymaganie ochrony między kolejnymi transakcjami, trzeba jawnie zapisać ograniczenie: przy T2 stary obiekt z historyczną flagą może nie odzwierciedlać blokady w T2; wcześniejsze testy i gwarancje z sekcji 11, 25 i 37 wymagałyby odpowiedniej korekty.

## 39. Czy czyszczenie cache po commit rozwiązuje kolejne transakcje?

Użytkownik zapytał, czy cache jest czyszczony po `commit()` i czy w ten sposób następne `getForUpdate()` uzyska nową blokadę. W dotychczasowych decyzjach wyraźnie uzgodniono globalne czyszczenie po **rollback**, natomiast globalne czyszczenie po **commit** nie było jeszcze ustalone. Obecny MySQL DB w ogóle nie czyści statycznych tablic DAO przy commit ani rollback. Należy odróżnić stan istniejący od nowej propozycji.

Jeśli nowe `commit()` wyczyści centralny cache, a nowe `getForUpdate()` pobiera wpis wyłącznie z niego i przy braku wpisu rzeczywiście wykonuje `SELECT ... FOR UPDATE`, to po rozpoczęciu następnej transakcji pobranie będzie cache miss i powinno ponownie wykonać blokujący SELECT. Działa to dla nowych DAO z centralnym magazynem przy założeniu poprawnego powiązania wspólnego połączenia i sukcesu query; bez realnego testu nie nazywać tego zaimplementowaną gwarancją. Stare, nieprzegenerowane DAO z własnym `$instance` nie zostaną przez ten centralny mechanizm automatycznie wyczyszczone.

Możliwa polityka projektu: opróżniać centralny cache po każdej zakończonej transakcji, zarówno commit, jak i rollback; przy błędzie lub niepewnym wyniku również zachowawczo unieważnić cache. Oznacza to, że zwykłe `get()` po commicie ponownie pobiera dane, nawet jeśli wcześniej były w cache. Może zwiększyć liczbę SQL, ale upraszcza kontrolę aktualności i eliminuje zwrot starego wpisu z centralnego cache w kolejnej transakcji. Koszt w długich żądaniach z wieloma transakcjami należy zmierzyć. `PDO::inTransaction()` może być źródłem informacji o aktywności, bez dodatkowego równoległego boola frameworka.

### Pozostała granica: obiekt poza cache

Przykład: `$a = getForUpdate(123)` w T1; `commit()` czyści cache, ale `$a` pozostaje w kodzie aplikacji. Jeśli rozpocznie się T2, istniejąca w `$a` historyczna flaga nie jest automatycznie wyczyszczona przez usunięcie go z magazynu. Samo `forUpdate && PDO::inTransaction()` mogłoby znów dać `true` w T2. Podobnie może przetrwać kolekcja `FOR UPDATE`, która nie została jeszcze wyiterowana. Dlatego czyszczenie cache samo w sobie rozwiązuje **ponowne pobranie przez centralny cache**, ale nie rozstrzyga wcześniejszej gwarancji `isForUpdate()`/ochrony dla starych referencji i kolekcji.

Opcje pozostają: jawnie unieważnić oznaczenia obiektów i kolekcji na końcu transakcji; stosować lekki kontekst transakcji; albo ograniczyć gwarancję ważności starej referencji i wymagać ponownego pobrania. Jeśli cachowanie jest wyłączone lub pełne, obiekt także może być poza cache już w T1, więc sam test członkostwa w cache nie potwierdzi i nie zaprzeczy rzeczywistej blokadzie. Przyjęte ograniczenie niezmiennie dotyczy tożsamości, ale nie było jednoznaczną rezygnacją z prawdziwej flagi `isForUpdate()` dla niecache'owanych obiektów.

Pytania do uzgodnienia: (1) czy czyszczenie po commit ma być globalne dla nowego cache; (2) czy stary obiekt/niezużyta kolekcja po commit mają aktywnie wykazywać brak ważnej blokady, także gdy aplikacja rozpocznie nową transakcję. Nie należy rozstrzygać drugiego pytania przez założenie, że obiekty PHP znikają z pamięci po czyszczeniu cache.

## 40. Decyzja: odpowiedzialność za obiekt po commit

Użytkownik uznał użycie wcześniej pobranego obiektu po `commit()` jako nadal zablokowanego za błąd logiczny programisty; framework nie ma dodawać specjalnej obsługi tej starej referencji. Programista odpowiada za świadomość, że `commit()` zdejmuje blokady, i w kolejnej transakcji ma ponownie pobrać obiekt do aktualizacji. Nie projektujemy w tym celu rejestru wszystkich starych referencji ani osobnego identyfikatora transakcji tylko po to, aby unieważniać ich historyczne flagi.

Podstawowy kierunek z poprzedniej tury: czyszczenie centralnego cache po `commit()` oraz uzgodnione już czyszczenie po `rollback()`; przy następnym `getForUpdate()` w nowej transakcji nowy wygenerowany DAO ma wykonać blokujący SELECT po cache miss. Jest to oczekiwana semantyka projektu, a nie funkcja istniejąca w obecnym frameworku. Ponowne zwykłe `get()` po czyszczeniu również wykona SELECT. Przypadek awarii lub niepewnego wyniku commit trzeba traktować zachowawczo; samo czyszczenie nie rozstrzyga, czy baza zatwierdziła transakcję.

`PDO::inTransaction()` jest źródłem informacji o tym, czy połączenie PDO jest aktualnie w transakcji; nie dowodzi, że **stary** obiekt uzyskał blokadę w tej transakcji. Ponieważ użytkownik wyłącza obsługę takiego starego obiektu, framework nie obiecuje, że jego historyczna flaga lub `isForUpdate()` poprawnie opisuje blokadę po commit, szczególnie po rozpoczęciu następnej transakcji. Dokumentacja API powinna jasno powiedzieć, by po zakończeniu transakcji nie używać starego DAO jako obiektu zablokowanego i pobrać go ponownie. Cache wyłączony/pełny nadal może skutkować osobnymi instancjami zgodnie z uzgodnieniem.

Odrębnie należy zachować wcześniejsze uzgodnienie **jawnie włączanej kontroli wykonania `FOR UPDATE` bez aktywnej transakcji** w sterowniku: ta kontrola dotyczy wykonanego SQL, a nie śledzenia przetrwałych referencji. Również w sekcji 25 zaakceptowano tryb ochrony dla kolekcji po wygaśnięciu transakcji; czy wyłączenie obsługi starych referencji DAO ma obejmować także to wcześniej uzgodnione zachowanie kolekcji, nie jest przesądzone. Nie zakładać, że stan aktywnej PDO w nowej T2 sam rozróżnia starą kolekcję z T1.

Starsze DAO, które nie zostały przegenerowane i nadal przechowują własne statyczne wpisy, nie korzystają z globalnego czyszczenia nowego centralnego cache; wskazać to przy migracji. Wyłączona jest obsługa równoległych transakcji i specjalna ochrona dla niejawnego commit przez `CREATE TABLE`, zgodnie z decyzjami użytkownika.

Testy: commit i rollback czyszczą nowy cache; w T2 nowe `getForUpdate()` wykonuje SQL i rzeczywiście blokuje rekord na MySQL z dwoma połączeniami; w T1 ponowny odczyt tego samego wpisu cache zachowuje zmiany; cache pełny lub wyłączony nie daje gwarancji tożsamości. Test dokumentuje, że stara referencja nadal istnieje i nie jest objęta gwarancją, zamiast wymagać jej automatycznego unieważnienia.

## 41. Kolekcja `FOR UPDATE` po zakończeniu transakcji

### Trzy różne momenty

1. Wygenerowana metoda wykonuje `query(SELECT ... FOR UPDATE)` i dopiero potem zwraca `Collection`. Gdy działa w T1, zapytanie uzyskuje blokady w T1, a wynik może pozostać w buforze PDO.
2. Przy uzgodnionej optymalizacji pierwszy `foreach` użyje jeszcze nieodczytanego wyniku `query()`, bez ponownego SQL. Drugi i następne `foreach` ponowią SQL.
3. `commit()` / `rollback()` kończy transakcję i zwalnia jej blokady; czyszczenie centralnego cache DAO nie usuwa wyniku trzymanego przez obiekt `DataSource`/kolekcję ani wcześniejszych referencji.

Stan obecnego kodu różni się od punktu 2: dziś także pierwszy foreach ponawia SQL. Ten dokument analizuje projektowaną optymalizację, nie zaimplementowane zachowanie.

### Test rzeczywistego PDO/MySQL

Na PHP 8.3.38/mysqlnd i MySQL 8.4.11 użyto dwóch niezależnych połączeń oraz własnej tabeli testowej usuniętej po próbie. W T1 połączenie A wykonało buforowany `SELECT ... FOR UPDATE` wiersza `STARY`, ale nie pobrało wiersza przez `fetch()`. A wykonało commit; B zmieniło rekord na `NOWY`; A rozpoczęło T2. Wynik:

- `PDO::inTransaction()` w T2: `true`.
- Pierwszy `fetch()` **starego statementu z T1**: `STARY`.
- Nowy `SELECT ... FOR UPDATE` w T2: `NOWY`.

To potwierdza w tym środowisku, że aktywna T2 sama nie czyni buforowanego wyniku T1 nowym lub zablokowanym w T2. Test dotyczy bezpośrednio PDO, nie zmodyfikowanej `Collection`; nie jest pomiarem pamięci ani testem wszystkich izolacji.

### Typowe scenariusze po proponowanej optymalizacji

| Sekwencja | Co następuje bez dodatkowego mechanizmu | Ryzyko |
| --- | --- | --- |
| T1: `query(FOR UPDATE)` → pierwszy foreach w T1 | Odczyt wyniku T1 bez ponownego SELECT. | Poprawny obieg przy zachowaniu transakcji i połączenia. |
| T1: query → commit → pierwszy foreach, bez T2 | Nadal można czytać stary bufor; PDO wskazuje brak aktywnej transakcji. | Blokada T1 wygasła; flaga prototypu nie jest jej dowodem. |
| T1: query → commit → T2 → pierwszy foreach | Optymalizacja może przeczytać stary bufor T1, a PDO wskazuje `true` dla T2. | Brak nowego SELECT ani nowej blokady dla wyniku T1; PDO nie odróżnia T1 od T2. |
| T1: częściowy foreach → commit → dalsze `next()` | Kolejne wiersze pochodzą z bufora T1. | Pętla trwa już bez blokady T1. |
| T1: foreach → commit → T2 → drugi foreach | W uzgodnionym zachowaniu ponowi się SQL; jeśli wykonanie T2 powiodło się, zapytanie uzyskuje blokadę w T2. | To nowy wynik, może mieć inne rekordy; nie należy przypisywać blokady przed sukcesem. W trybie opt-in sterownik musi sprawdzić transakcję przed SQL. |

### Warianty ochrony

**A. Odpowiedzialność programisty za czas życia kolekcji.** Tak jak przy starym DAO: kolekcja `FOR UPDATE` może być używana tylko w tej transakcji, w której wykonano SQL; po commit/rollback należy ją odrzucić i w nowej transakcji utworzyć nową. Nie wymaga identyfikatora transakcji ani rejestru kolekcji. Zaproponowana opt-in kontrola przy wykonywaniu SQL nadal wykrywa `FOR UPDATE` bez aktywnej transakcji, ale nie zapewnia wykrycia odczytu starego bufora T1 podczas T2. Wcześniejszy pomysł automatycznego wyjątku po wygaśnięciu transakcji musiałby zostać ograniczony; nie należy go deklarować jako gwarancji.

**B. Unieważnianie blokujących kolekcji na końcu transakcji.** Zarejestrować odpowiednie źródła lub współdzielony obiekt stanu i po `commit`/`rollback` oznaczyć je jako nieaktualne; chroniona kolekcja zgłasza wyjątek przed dalszą materializacją. Nie wymaga własnego boola aktywności, ale wymaga dodatkowego stanu i mechanizmu invalidacji, w tym dla wcześniej utworzonych kolekcji i obsługi wyjątków. Zgodne z wcześniej zaakceptowanym trybem ochrony kolekcji; semantyka w przypadku T2 i drugiego foreach musi być jawna.

**C. Identyfikator/generacja transakcji.** Źródło przechowuje kontekst wykonania, porównywany z bieżącym przed odczytem; wykrywa T1/T2 i możliwość zgłoszenia błędu. Wiąże się z dodatkowymi znacznikami, których użytkownik nie chce utrzymywać dla samej aktywności transakcji. Nie jest potrzebny, jeśli wybierzemy A; nie rozwiązuje automatycznie starych DAO i operacji poza API.

Warianty B/C wymagają sprawdzania nie tylko `rewind()`, lecz również pobierania kolejnych rekordów w trakcie pętli oraz `current()`; obiekty już przekazane aplikacji pozostają poza kontrolą. Wyłączenie obsługi starych referencji DAO nie musi automatycznie oznaczać wyłączenia ochrony kolekcji, ale wcześniej zaakceptowane wymaganie z sekcji 25 trzeba jednoznacznie uzgodnić z nową preferencją użytkownika.

### Rekomendacja do uzgodnienia

Z uwagi na świadomą decyzję użytkownika o odpowiedzialności programisty za obiekty po commit oraz chęć uniknięcia własnego śledzenia transakcji, wstępnie rekomenduję wariant **A także dla kolekcji**: używać i w całości iterować kolekcję blokującą w tej samej transakcji, w której ją utworzono; po jej końcu tworzyć nową kolekcję. Ograniczyć wcześniejsze oczekiwanie automatycznego wyjątku po commit: w trybie opt-in sprawdzać aktywną transakcję przy rzeczywistym wykonaniu SQL, bez obiecywania wykrycia użycia starego bufora po T1. To zmienia wcześniejszy zaakceptowany kierunek ochrony, dlatego wymaga wyraźnej decyzji użytkownika, a nie automatycznego przyjęcia.

Nie należy utożsamiać usunięcia odpowiedzialności frameworka ze stwierdzeniem, że stary wiersz jest aktualnie zablokowany. Dokumentacja API i testy powinny pokazywać, że trzymanie kolekcji przez commit jest błędem użycia; `isForUpdate()` po zakończeniu transakcji dla wcześniej pobranych obiektów nie jest gwarantowane.

### Testy projektowe

- Pierwszy foreach w T1 wykonuje tylko wcześniejszy SELECT z query; drugi w T1 wykonuje dodatkowy SELECT. Cache trafiony i pełny, niezapisane zmiany tego samego obiektu.
- Query w T1, commit, zewnętrzna zmiana, start T2 i stary vs nowy wynik — jak w teście PDO; odpowiednio do wybranej polityki oczekiwać wyjątku lub udokumentowanego nieobsługiwanego użycia, nigdy twierdzić, że T1 nadal blokuje rekord.
- Przerwanie i kontynuacja iteracji, brak aktywnej transakcji przy pierwszym wykonaniu oraz drugim SQL, tryb opt-in włączony/wyłączony, dwa niezależne połączenia i blokady.

## 42. Decyzja: czas życia kolekcji a transakcja

Użytkownik potwierdził, że kontrola momentu `commit()` i `rollback()` oraz niewykorzystywanie starej kolekcji `FOR UPDATE` po zakończeniu transakcji należą do programisty. Typowy przepływ rozpoczyna transakcję na początku obsługi żądania, a rollback następuje w obsłudze błędu i przy zakończeniu żądania. Framework nie musi na tym etapie śledzić czasu życia kolekcji ani automatycznie wykrywać jej użycia po końcu transakcji.

Ta decyzja **zastępuje wcześniejszą akceptację automatycznego wyjątku dla kolekcji po wygaśnięciu transakcji** z sekcji 25–26. Nie projektujemy w tym celu rejestru kolekcji ani identyfikatora transakcji. Użycie starego wyniku po commit lub rollback, także w kolejnej aktywnej transakcji, jest poza gwarancją: może on zawierać dane odczytane w poprzedniej transakcji i nie oznacza aktualnej blokady.

Pozostają aktualne pozostałe ustalenia:

- `PDO::inTransaction()` jest źródłem informacji o tym, czy na bieżącym połączeniu trwa transakcja; nie dodajemy równoległego boola frameworka dla tego stanu.
- Kontrola wykonania `FOR UPDATE` bez aktywnej transakcji pozostaje opcjonalna i początkowo domyślnie wyłączona dla zgodności. Dotyczy faktycznego wykonania SQL, także przy ponownym rewind; nie gwarantuje wykrycia użycia starego bufora przy aktywnej kolejnej transakcji.
- Pierwszy foreach z nietkniętego wyniku nie powtarza SQL, następne rewinds go powtarzają; po częściowym odczycie powtórzenie przywraca początek nowego wyniku.
- Nowy centralny cache DAO ma być czyszczony po commit i rollback. Czyszczenie nie unieważnia starych zmiennych ani bufora kolekcji.
- Po zakończeniu transakcji, przed ponowną pracą na zablokowanych danych, programista tworzy nową kolekcję / ponownie pobiera DAO w nowej transakcji. Obowiązuje zaakceptowane ograniczenie: przy pełnym lub wyłączonym cache kolejne pobrania nie gwarantują tej samej instancji PHP.

W testach sprawdzać prawidłowy cykl życia kolekcji w jednej transakcji, działanie kontroli opt-in przed SQL, commit/rollback i ponowne utworzenie kolekcji. Testy mogą dokumentować niebezpieczeństwo starego bufora, lecz nie powinny wymagać, aby framework automatycznie zgłaszał wyjątek dla takiego użycia.

## 43. Proponowany przepływ materializacji kolekcji po uzgodnionych zmianach

Status: projekt do przeglądu, nie kod wdrożony. Analiza dotyczy MySQL, nowych/przegenerowanych DAO i prawidłowego użycia kolekcji w czasie jej transakcji. Stare klasy pozostają wspierane według dawnych możliwości, a programista odpowiada za obiekty i kolekcje użyte po końcu transakcji.

### Dlaczego potrzebny jest nowy punkt integracji

`Collection` otrzymuje `DAO $prototype`, ale obecne `getByDataSource()` jest statyczne i nie czyta jego stanu. Wygenerowana metoda kolekcji ustawia `$prototype->forUpdate`, którego obecna materializacja nie przenosi. Sama zamiana tablic `$instance` na centralny `DaoCache` nie dostarczy informacji, czy dany wynik ma być materializowany w trybie `FOR UPDATE`.

Nie należy zmieniać statycznego `DAO::getByDataSource()` na instancyjne ani dopisywać nowej obowiązkowej metody do obecnego interfejsu `DAO`, bo starsze klasy przestałyby spełniać kontrakt. Nowy opcjonalny interfejs/zdolność jest osobnym rozszerzeniem, które przegenerowane klasy mogą wdrożyć; nazwy poniżej są przykładowe, nie gotowe API.

### Opcjonalny materializator prototypu

1. `braga/db` definiuje dodatkową zdolność instancyjną, np. `materializeFromDataSource(DataSource $db)`. Sygnatura i nazwa do uzgodnienia; powinna zwracać DAO zgodne z oczekiwaną klasą.
2. `Collection::materialize()` sprawdza, czy prototyp ma tę zdolność. Jeśli tak, wywołuje ją na prototypie; jeśli nie, pozostawia dotychczasowe statyczne `getByDataSource()` dla starych DAO. Konstruktor `Collection`, `foreach` i istniejący `DAO` pozostają bez zmian.
3. Generator dodaje zdolność do nowych klas, a dla generowanej kolekcji przenosi do prototypu **jawny tryb materializacji** związany z wykonanym zapytaniem, np. zwykły odczyt/`FOR UPDATE`. Samo wywołanie metody nie może zmieniać SQL; zapytanie już wykonała metoda DAO.
4. Materializator odczytuje pełny PK z aktualnego wiersza, korzysta z centralnego magazynu i tworzy/odświeża obiekt zgodnie z poniższą tabelą. Nie wykonuje oddzielnego SELECT dla każdego wiersza.

Wariant techniczny tworzenia nowej instancji: `new static()` w kodzie wygenerowanej klasy, następnie prywatna/protected hydratacja i **jawne** ustawienie potrzebnych danych kontekstu. Jest zgodny z obecnym założeniem generatora, który już używa `new static()`. Klonowanie prototypu jest alternatywą, ale przenosi także niepowiązane pola, referencje oraz ewentualne skutki `__clone()`; nie ma potrzeby przyjmować go domyślnie. W obu wariantach trzeba zachować właściwy typ klasy biznesowej i sprawdzić istniejące konstruktory/rozszerzenia.

### Proponowana tabela materializacji nowego DAO

| Wiersz | Sytuacja w centralnym cache | Proponowany wynik |
| --- | --- | --- |
| Zwykły SELECT | Wpis istnieje | Zwróć istniejący obiekt bez odświeżenia, zgodnie z domyślną polityką cache. Dane obiektu mogą zawierać niezapisane zmiany. |
| Zwykły SELECT | Brak wpisu, dostępne miejsce | Utwórz i wypełnij DAO z wiersza, utwórz migawkę `getOriginal*()`, dodaj wpis. |
| Zwykły SELECT | Cache wyłączony/pełny | Utwórz i wypełnij DAO z wiersza, nie dodawaj go do cache. |
| SELECT FOR UPDATE | Wpis istnieje, ale nie jest traktowany jako pobrany do aktualizacji w bieżącym poprawnym użyciu | Odśwież dane **tego samego obiektu** z wiersza i ustaw nowe oryginały; wcześniejsze lokalne zmiany zostają utracone zgodnie z decyzją. |
| SELECT FOR UPDATE | Ten sam wpis już pobrany do aktualizacji w tej transakcji | Zachowaj jego bieżące pola i oryginały; nie nadpisuj niezapisanych zmian przy kolejnym odczycie. SQL kolekcji nadal może być wykonany ponownie podczas kolejnego foreach. |
| SELECT FOR UPDATE | Wpisu brak, dostępne miejsce | Utwórz obiekt z wiersza, oznacz odpowiednio tryb aktualizacji i dodaj do cache. |
| SELECT FOR UPDATE | Cache wyłączony/pełny | Utwórz obiekt z wiersza bez wpisu; kolejne pobranie nie gwarantuje tej samej instancji. |

Ostatnie cztery wiersze zakładają prawidłowe użycie: blokujący SQL wykonał się w aktywnej transakcji na właściwym połączeniu, a kolekcja nie jest używana po jej zakończeniu. Zgodnie z ostatnią decyzją użytkownika framework nie śledzi życia starych referencji/zbiorów przez kolejne transakcje. Cache jest czyszczony po commit i rollback, a programista ponownie pobiera dane. W trybie opt-in sterownik odrzuca samo wykonanie FOR UPDATE bez aktywnej transakcji; tryb zgodności nie ma nowego domyślnego wyjątku. Oznaczenia historyczne poza tym poprawnym zakresem nie są dowodem blokady i nie są objęte gwarancją.

W szczególności nie wystarczy uznać samego boola na prototypie za dowód wykonania blokującego SQL. Przegenerowana metoda DAO powinna spójnie ustawić SQL i tryb materializacji, a opt-in kontrola przy wykonaniu używa `PDO::inTransaction()`. Należy udokumentować ograniczenie ręcznie skonstruowanych zapytań i prototypów; jeśli publiczny kontrakt ma pozwalać na weryfikację rzeczywistego SQL, potrzebna byłaby dodatkowa zdolność źródła z opisem wykonanego zapytania. Nie przyjmować ogólnej poprawności detekcji SQL bez zaprojektowanego parsera i testów.

### Aktualizacja w miejscu a błąd mapowania

`setAllFromDB()` wywołuje settery, w tym nadpisane w klasach biznesowych. Odświeżenie obiektu obecnego w cache może ulec awarii w połowie, pozostawiając częściowo zmieniony obiekt; jednocześnie użytkownik oczekuje, że wcześniejsze referencje zobaczą nowe dane po udanym odświeżeniu. Samo odświeżanie kolejnych pól i późniejszy zapis oryginałów nie gwarantuje atomowości.

Warianty do prototypu: przygotowanie danych/tymczasowego DAO i walidacja przed zastosowaniem, a potem kontrolowane przeniesienie pól modelu; albo dopuszczenie częściowego stanu przy wyjątku i ostrożne usunięcie wpisu cache. Pierwsze wymaga przeanalizowania setterów, pól i stanu klas potomnych; drugie jest prostsze, lecz wcześniejsze referencje nadal widzą częściowe zmiany. Nie rozstrzygnięto automatycznie, że klonowanie/tymczasowy obiekt daje pełną atomowość — testy muszą to sprawdzić.

### Rewind i zgodność wersji

Optymalizacja pierwszej iteracji jest odrębną opcjonalną zdolnością źródła danych: dla nietkniętego wyniku `query()` pierwszy foreach nie wykonuje SQL; źródła bez tej zdolności zachowują dotychczasowy `rewind()`. Po częściowym pobraniu lub przy kolejnej pętli wykonywane jest ponowne SQL. Pierwsze i następne wykonania muszą respektować opt-in walidację transakcji dla `FOR UPDATE`. Nie należy łączyć wykrywania zdolności materializacji DAO ze zdolnością źródła do pierwszego odczytu — są to dwa różne problemy.

| Framework | DAO | Oczekiwanie |
| --- | --- | --- |
| Stary | Stary | Obecne zachowanie, w tym obecne ograniczenia cache i prototypu. |
| Nowy | Stary | Stara materializacja działa przez fallback; nie otrzymuje nowego centralnego cache ani pełnych gwarancji `FOR UPDATE` bez regeneracji. Optymalizacja źródła i poprawki sterownika mogą zmienić semantykę/wyniki SQL niezależnie od wersji DAO; należy je przetestować i udokumentować. |
| Nowy | Nowy | Nowy opcjonalny materializator, centralny cache i ustalone tryby. |
| Stary | Nowy | Nie wspieramy, jeśli nowo wygenerowana klasa wymaga nowych interfejsów/metod; wersje zależności powinny to zablokować lub jasno zgłosić. |

Istniejące metody ręczne w `obj` tworzące bezpośrednio DAO lub używające statycznego `getByDataSource()` nie otrzymają automatycznie informacji o trybie `FOR UPDATE` z prototypu. Należy zaproponować jawne, zgodne z nowym DAO API dla takich ścieżek i przejrzeć projekty przy migracji. Stary statyczny punkt wejścia nie powinien niejawnie odczytywać `forUpdate` z nieistniejącego prototypu ani być traktowany jako automatyczne wykrywanie zapytania.

### Weryfikacja projektu

- Sprawdzić generowane klasy z rzeczywistą `Collection` i MySQL: wszystkie wiersze tabeli zachowań, dwie iteracje, liczba SELECT i zachowanie `getOriginal*()`; test równoległy starego i nowego DAO.
- Przy wcześniej zbuforowanym rekordzie najpierw zwykły SELECT, następnie kolekcja FOR UPDATE: ten sam obiekt jest odświeżany, jego wczesne settery celowo nadpisane; przy ponownym FOR UPDATE w tej samej poprawnej transakcji zapisane w pamięci zmiany zostają.
- Pusty/włączony/pełny/wyłączony cache; wyjątek w setterze potomka; błędna lub brakująca kolumna, kolizje PK i klasy potomne; bez dodatkowego SELECT na każdy wiersz.
- Dwie sesje MySQL dla blokady, timeoutu i poprawnego commit/rollback; opt-in walidacja przy query oraz ponownym rewind. Test starych kolekcji po transakcji dokumentuje ograniczenie, a nie wymaga automatycznego wykrycia.
- Pomiar 100 tys. rekordów oddzielnie: PDO buforowane, retencja centralnego cache, domyślnie włączone oryginały, dane i obiekty przetrzymywane przez aplikację. Wartości rzeczywiste nie są znane bez pomiarów.

## 44. Wyjaśnienie opcjonalnego mechanizmu materializacji

Materializacja to utworzenie lub wybranie obiektu DAO dla **jednego wiersza już wykonanego zapytania** i ustawienie jego pól zgodnie z polityką cache. Nie jest to oddzielne zapytanie dla każdego wiersza. `Collection` ma prototyp DAO oraz `DataSource` wskazujący bieżący wiersz.

### Obecne wywołanie

`Collection::materialize()` wykonuje `$this->prototype->getByDataSource($this->database)`. Pomimo wywołania przez obiekt metoda jest statyczna: w analizowanym wygenerowanym DAO korzysta z klasy (`new static()`), ale nie z pól konkretnego `$prototype` i go nie klonuje. Prototyp wyznacza więc m.in. klasę materializowanego DAO, lecz jego `forUpdate = true` nie trafia do metody. Ta sprawdza istniejący statyczny cache, a na trafieniu zwraca obiekt bez odświeżenia wierszem. SQL z `FOR UPDATE` mógł wykonać się poprawnie, lecz wygenerowana kolekcja nie przenosi flagi z prototypu na nowy obiekt.

### Proponowane nowe wywołanie

Nowa, odrębna **instancyjna** metoda na wygenerowanym DAO mogłaby odczytać z konkretnego prototypu tryb przygotowany dla tej kolekcji, np. zwykły odczyt albo `FOR UPDATE`. `Collection` używałaby jej tylko wtedy, gdy prototyp implementuje nowy opcjonalny interfejs. Dla starych DAO stosowałaby niezmieniony fallback do statycznego `getByDataSource()`.

Pseudokod — nazwy i sygnatura są przykładowe, a nie gotową implementacją:

```php
if ($prototype instanceof CollectionMaterializer) {
    $current = $prototype->materializeFromDataSource($db);
} else {
    $current = $prototype->getByDataSource($db);
}
```

Nowy materializator może sam, mając dostęp do bieżącego wiersza i trybu prototypu, użyć centralnego cache: zwykły odczyt na trafieniu zwraca obiekt według ustalonej polityki; `FOR UPDATE` przy pierwszym pobraniu do aktualizacji w prawidłowej transakcji odświeża istniejący obiekt w miejscu, a przy kolejnym dla tego samego buforowanego obiektu zachowuje jego niezapisane zmiany. Przy braku wpisu hydratuje nowy obiekt; przy pełnym/wyłączonym cache nie dodaje go. `getOriginal*()` jest ustawiane zgodnie z uzgodnionym cyklem. Wynik SQL i oznaczenie trybu należy powiązać w wygenerowanej metodzie; sama flaga prototypu nie jest niezależnym dowodem posiadania blokady.

### Gdzie jest używany

- Typowy `foreach` po nowej/przegenerowanej `Collection`: raz dla każdego pobranego wiersza; tryb odczytu bierze z prototypu tej kolekcji, centralną politykę cache ze wspólnego magazynu.
- Zwykła kolekcja: pozwala stosować standardową politykę cache bez dodatkowego SQL na wiersz; brak nowej funkcji nie jest przeszkodą dla zwykłego foreach starego DAO.
- Generowana kolekcja `FOR UPDATE`: główny powód — przekazanie trybu z prototypu i spójna materializacja ze stanem cache po wykonanym SQL.
- Stare DAO bez nowego interfejsu: `Collection` nadal korzysta ze statycznej metody. Nowe zachowanie centralnego cache i stanu `FOR UPDATE` nie powstanie tylko dlatego, że framework jest nowy.
- Ręczne `Class::getByDataSource($db)` i ręczne `new self(); setAllFromDB(...)`: nowy punkt `Collection` ich nie przechwytuje. Jeśli mają korzystać z trybu `FOR UPDATE` i centralnej polityki cache, wymagają jawnego API i przeglądu/migracji. `get()`, `getForUpdate()`, `save()` i `kill()` mają własne ścieżki generatora i nie stają się automatycznie poprawne dzięki interfejsowi kolekcji.

### Inne możliwości

- Dodatkowy argument lub obiekt polityki w `Collection` bez nowego interfejsu DAO: możliwy, ale musi umożliwić zgodną hydratację chronionych pól i nie zmieniać wymaganego konstruktora dla istniejących wywołań; opcjonalny argument nadal dodaje API.
- Zmiana statycznego `getByDataSource()` na instancyjne: bezpośrednio wykorzystywałaby prototyp, ale łamie dotychczasowy kontrakt `DAO` i istniejące statyczne wywołania.
- Zawsze klonować prototyp w `Collection`: samo klonowanie nie wykonuje hydratacji, nie decyduje o cache, a może kopiować niepożądany stan i wywoływać `__clone()`. Wymaga więc dalszego kontraktu.
- Dodanie opcjonalnego parametru do statycznej fabryki: generator/`Collection` muszą przekazywać kontekst jawnie i zapewnić zgodność starszych implementacji; statyczna metoda nadal nie może sama odczytać `$this` prototypu. Jest to wariant do porównania, nie automatycznie bezpieczne rozszerzenie wszystkich implementacji istniejącego interfejsu.

Wniosek: opcjonalny interfejs nie służy do zmiany kodu foreach ani nie jest sposobem pobierania danych z bazy. To most pomiędzy stanem prototypu, aktualnym wierszem a polityką DAO, z fallbackiem dla istniejących klas. Jest wstępną rekomendacją wymagającą decyzji, nie jedyną możliwą architekturą.

## 45. Obowiązkowa regeneracja DAO a materializacja

Użytkownik proponuje zasadę: aktualizacja aplikacji do nowej wersji `braga/db` wymaga regeneracji wszystkich DAO. To usuwa potrzebę zachowania przez `Collection` osobnej ścieżki fallback dla starszych wygenerowanych DAO, **pod warunkiem**, że wszystkie implementacje `DAO` używane w danej aplikacji są przegenerowane albo dostosowane i że wersje pakietów tę zależność wymuszają. Nie dotyczy automatycznie ręcznie napisanych klas implementujących `DAO`, bibliotek z własnymi DAO, testów/atrap i metod w istniejących `obj` — ich również trzeba przejrzeć. Jest to zmiana wcześniejszej strategii wdrożenia ze starego/nowego DAO w jednym procesie i wymaga świadomego przyjęcia jako kontrakt wersji.

Ważne rozróżnienie: po rezygnacji z fallbacku **nie potrzeba opcjonalnej, alternatywnej ścieżki dla starych DAO**. Nadal trzeba jednak przekazać materializatorowi bieżący wiersz oraz tryb wynikający z danego zapytania. Nie jest przesądzone, że musi to być dodatkowa metoda instancyjna; można przeprojektować istniejącą statyczną metodę, zachowując możliwość starych statycznych wywołań aplikacji.

### Wariant A — obowiązkowa metoda instancyjna plus pozostawiona statyczna

Zmodyfikować `DAO`, aby wszystkie nowe klasy miały także instancyjną metodę dla `Collection`; `Collection` wywołuje ją bez `instanceof` i fallbacku. Może używać stanu prototypu. Obecne statyczne `getByDataSource()` zostaje dla ręcznych wywołań i deleguje do odpowiedniej logiki, o ile zdefiniujemy jej kontekst. To obowiązkowe nowe API, ale nadal istnieją dwie metody, ponieważ niektóre istniejące aplikacje wywołują `Class::getByDataSource($db)` bez obiektu. Nie jest to już mechanizm *opcjonalny*.

### Wariant B — rozszerzona statyczna materializacja i jawny tryb kolekcji

Zachować `getByDataSource()` jako statyczną i rozszerzyć kontrakt tak, by otrzymywała również tryb materializacji. `Collection` przechowuje ten tryb jawnie, np. jako opcjonalny trzeci argument konstruktora domyślnie oznaczający zwykły odczyt; generowane metody kolekcji przekazują `FOR UPDATE` zgodnie z wykonanym SQL. Pseudokod koncepcyjny:

```php
new Collection($db, $prototype, $forUpdate);
// Collection dla każdego wiersza:
$prototype->getByDataSource($db, $forUpdate);
```

Metoda pozostaje statyczna: nie korzysta ze stanu prototypu, lecz dostaje potrzebny kontekst jawnie. Dla statycznych wywołań z jednym argumentem można zaprojektować domyślne `false`, dzięki czemu zachowany zostaje ich sposób wywołania; trzeba zmienić odpowiedni kontrakt i **wszystkie** implementacje DAO oraz sprawdzić nadpisania i zgodność typów. Ręczne `Class::getByDataSource($db)` po ręcznym `FOR UPDATE` nadal nie przekaże trybu, dopóki kod nie zostanie przeglądnięty i dostosowany. Rezygnuje się ze znaczenia `forUpdate` ustawionego wyłącznie na prototypie albo zachowuje je tylko tam, gdzie jest świadomie potrzebne; nie wolno zakładać, że statyczna metoda je odczyta.

Konstruktor z opcjonalnym trzecim argumentem zachowuje zwykłe istniejące dwuelementowe wywołania `new Collection($db, $prototype)`, ale dodaje kontrakt i może wpływać na klasy potomne, opakowania i ręcznie tworzone kolekcje. Trzeba określić typ kontekstu, cache, ważność blokady i sposób jawnego określenia trybu; parametr `true` jako taki nie dowodzi wykonania `FOR UPDATE`. Kolekcje skonstruowane ręcznie dla FOR UPDATE muszą przekazywać prawidłowy tryb albo użyć innego uzgodnionego sposobu. Nie przedstawiać tej propozycji jako w pełni kompatybilnej bez testów.

### Wariant C — zmiana dotychczasowej metody statycznej na instancyjną

Regeneracja może zmienić implementację i interfejs DAO, ale nie zmieni automatycznie ręcznego kodu aplikacji, w tym obecnych `PolisaD24::znajdzPoIdIns()`, `ZadanieWsadowe` i innych bezpośrednio wywołujących `Class::getByDataSource($db)`. W PHP statyczne wywołanie metody niestatycznej nie zachowuje tego samego kontraktu. Istniejące klasy `obj` generator tworzy tylko, gdy jeszcze nie istnieją, zatem nie poprawi ich automatycznie. Wariant C wymaga migracji ręcznych wywołań w każdej aplikacji i bibliotekach; nie wynika z samej regeneracji DAO.

### Wariant D — tryb w DataSource

`Collection` nadal przekazuje statycznej `getByDataSource($db)` tylko źródło, a nowa opcjonalna/obowiązkowa zdolność źródła udostępnia kontekst wykonanego zapytania. Pozwala nie dodawać metody DAO ani trzeciego argumentu, ale przesuwa zależność do `DataSource`: źródła tablicowe i inne silniki potrzebują ustalonego zachowania, ręczne SQL wymaga wiarygodnego rozpoznania trybu, a interfejs lub nowy kontrakt źródła może się zmienić. Nie należy utożsamiać samej flagi z gwarancją blokady. To inny punkt integracji, nie brak konieczności przekazywania kontekstu.

### Wstępny wniosek

Przy obowiązkowej regeneracji warto porównać **B** z **A**. B może uniknąć dodatkowej metody materializacji oraz klonowania/stanu prototypu i zachować większość statycznych wywołań z jednym argumentem, kosztem zmiany sygnatur DAO oraz jawnego kontekstu w `Collection`. A lepiej wykorzystuje prototyp, ale nadal pozostawia dwie metody, jeśli chcemy ograniczyć migrację ręcznych statycznych wywołań. C jest najczystszą zmianą kontraktu instancyjnego, lecz wymaga większej migracji kodu aplikacji. Żaden wariant nie zwalnia z wdrożenia centralnego cache, `getForUpdate`, timeoutu, `getOriginal*()`, transakcji i testów; materializacja to tylko jeden ich element.

Obowiązkowa regeneracja nie oznacza, że tylko dodanie opcji PHP może automatycznie przenieść tryb `FOR UPDATE`: trzeba przejrzeć wszystkie miejsca konstruowania kolekcji i ręcznego `getByDataSource()`, w tym klasy `obj` nieprzepisywane przez generator. Pytanie o przyjęcie nowej zasady wersjonowania pozostaje do decyzji użytkownika; w tym dokumencie poprzednia propozycja fallbacku pozostaje wariantem alternatywnym.

## 46. Decyzja: obowiązkowa regeneracja DAO i przejściowy prototyp

### Obowiązkowa migracja

Użytkownik bezwarunkowo ustalił: przejście aplikacji na nową wersję `braga/db` wymaga **zawsze i od razu regeneracji wszystkich DAO**. Ten punkt zastępuje wcześniejszą propozycję wspierania starego wygenerowanego DAO z nowym frameworkiem jako docelowej kombinacji. Nie projektujemy osobnej ścieżki materializacji dla nieprzegenerowanego DAO.

Regeneracja musi dotyczyć wszystkich DAO używanych w uruchamianej aplikacji, w tym dostarczonych przez inne pakiety; ręczne implementacje `DAO` i atrapy testowe należy dostosować. Istniejące klasy `obj` i ręczny kod SQL nie są automatycznie nadpisywane przez generator, więc nadal wymagają przeglądu. Nowy generator powinien wskazywać wymagane wersje frameworka i odwrotną zależność w dokumentacji/procesie wdrożenia; konfiguracja Composer sama nie dowodzi, że wszystkie pliki DAO zostały przegenerowane.

### Opcjonalny argument statycznej fabryki

Użytkownik proponuje zachować statyczny punkt wejścia i dodać `bool $forUpdate = false`, aby istniejące wywołania z jednym argumentem nadal działały. To upraszcza migrację **miejsc wywołań**, nie eliminuje wymaganej regeneracji implementacji interfejsu.

Test składni PHP 8.3.38 w kontenerze:

- Stary interfejs `f($x)` + nowa implementacja `f($x, bool $y = false)`: ładuje się poprawnie.
- Nowy interfejs `f($x, bool $y = false)` + stara implementacja `f($x)`: błąd zgodności deklaracji już przy ładowaniu klasy.

Zatem jeśli nowa wersja `DAO` będzie jawnie wymagać tego argumentu, stare klasy nie są z nią zgodne, co odpowiada ustalonej obowiązkowej regeneracji. Trzeba również sprawdzić nadpisane `getByDataSource()` w klasach potomnych, atrapy i różne wersje PHP. Test dotyczył samej reguły sygnatur, nie gotowego frameworka.

Przykładowy kierunek, nie gotowe API:

```php
public static function getByDataSource(DataSource $db, bool $forUpdate = false): static;
```

Ręczne `Class::getByDataSource($db)` jest składniowo nadal możliwe i oznacza tryb zwykły. Jeśli poprzedzono je ręcznym `SELECT ... FOR UPDATE`, samo `false` nie wykrywa tego faktu: taki kod wymaga jawnego `true` lub innego uzgodnionego sposobu podania kontekstu. Domyślna wartość nie naprawia automatycznie ręcznych ścieżek.

### Przejściowa obsługa `forUpdate` na prototypie

Użytkownik proponuje, aby framework przez okres przejściowy rozpoznawał ustawienie `true` na prototypie, traktował je jako deprecated i pozwolił stopniowo oczyścić kod. Po obowiązkowej regeneracji DAO nie chodzi tu o wsparcie starych klas, lecz **starego sposobu konstruowania kolekcji w ręcznym kodzie**, który może pozostać w `obj`/bibliotekach.

Potencjalna semantyka:

1. Nowy kod przekazuje tryb kolekcji jawnie i `Collection` przekazuje go do statycznej `getByDataSource($db, $forUpdate)`.
2. Gdy tryb nie został jawnie podany, `Collection` może odczytać znany, publicznie dostępny tryb ze świeżego prototypu; jeśli ma wartość `true`, używa tej wartości jako przejściowego sposobu i oznacza użycie jako deprecated. Jeśli dostęp nie jest możliwy lub klasa nie udostępnia właściwego API, zachowanie i diagnostyka wymagają jawnego określenia; nie deklarować wykrywania wszystkich ręcznych klas.
3. Jawne `false` powinno mieć pierwszeństwo przed wartością prototypu, o ile taką semantykę wybierzemy. Żeby odróżnić jawne `false` od pominiętego argumentu, konstruktor kolekcji może stosować wewnętrzny stan „nie podano” (np. `?bool`/inny sentinel) albo świadomie sprawdzić liczbę argumentów. To osobna decyzja od `bool $forUpdate = false` w **statycznej metodzie DAO**. Alternatywa: zawsze używać logicznego OR, ale wtedy jawne `false` nie może potwierdzić zwykłego odczytu, gdy prototyp ma historyczne `true`.
4. Chronione `$prototype->forUpdate` nie jest z `Collection` bezpośrednio dostępne. W analizowanych obecnych DAO Nagare jest publiczne `isForUpdate()`, ale stare DAO w szablonach nie musi go mieć. Po obowiązkowej regeneracji można zagwarantować określoną metodę poprzez nowy kontrakt albo bezpiecznie sprawdzić jej dostępność. Nie używać refleksji jako domyślnego sposobu odczytu chronionych pól.
5. Istnieje semantyczna różnica między „prototyp ma ustawiony historyczny/żądany tryb FOR UPDATE” a „konkretny rekord jest rzeczywiście zablokowany teraz”. Jeśli `isForUpdate()` w nowym projekcie miałoby oceniać rzeczywistą blokadę/aktywność transakcji, nie należy go bez zastanowienia używać jako sposobu odczytu zamiaru prototypu. Należy zachować rozpoznawalny legacy accessor lub oddzielić te znaczenia. Użytkownik zaakceptował, że stan starych obiektów po commit nie jest przez framework śledzony.

Wygenerowany odczyt powinien ustalać SQL i tryb jako jedną decyzję; `forUpdate=true` samo w sobie nie jest dowodem, że wykonano blokujące zapytanie. Opcjonalna kontrola sterownika sprawdza wykonanie `FOR UPDATE` bez transakcji, kiedy jest włączona, ale nie czyni z dowolnej flagi dowodu poprawnego SQL.

### Deprecation i kolejność usuwania

Proponowana migracja: nowy generator od razu wytwarza jawne przekazanie trybu, a stara ścieżka ustawiania trybu na prototypie jest tylko dla ręcznego kodu przez określoną wersję przejściową. Oznaczyć ją w dokumentacji i analizie statycznej; ewentualne ostrzeżenia runtime powinny być zaprojektowane ostrożnie, ponieważ aplikacje mogą zamieniać ostrzeżenia PHP w wyjątki. Nie włączać nieuzgodnionego `E_USER_DEPRECATED` jako gwarantowanie bezpiecznego rozwiązania. Po inwentaryzacji/migracji aplikacji usunąć mechanizm w kolejnej uzgodnionej wersji.

### Testy akceptacyjne

- Obowiązkowa regeneracja: nowa `braga/db` + wszystkie przegenerowane DAO, ręczne implementacje oraz atrapy; nowy interfejs + stara implementacja jest jawnie nieobsługiwany i ma zakończyć się czytelnym problemem wdrożenia.
- `getByDataSource($db)` domyślnie false, jawne true i false; stare statyczne wywołania, ręczne SQL FOR UPDATE, konwersja i zgodność typów.
- Nowy jawny tryb kolekcji; stary prototyp `true` z pominiętym trybem; brak trybu/prototyp false; konflikt jawnego false i prototypu true; klasa bez accessora; opt-in deprecation.
- Prawidłowe SQL FOR UPDATE w aktywnej transakcji i rzeczywista blokada dwóch sesji, różne warianty cache; prototyp `true` przy zwykłym SELECT nie może być automatycznie uznany za potwierdzenie blokady.
- Regeneracja DAO w całym projekcie oraz oddzielny przegląd istniejących klas `obj`, bibliotek i ręcznych statycznych wywołań; analiza statyczna i testy uruchomienia.

## 47. Potwierdzenie obecnej materializacji na rzeczywistym DAO Nagare

Użytkownik zaakceptował kierunek z sekcji 46: statyczne `getByDataSource(DataSource $db, bool $forUpdate = false)`, obowiązkowa regeneracja DAO przy aktualizacji `braga/db`, a także przejściowa obsługa starego sposobu przekazywania trybu przez prototyp jako deprecated. Szczegóły pierwszeństwa jawnego `false`, diagnostyki deprecation oraz migracji ręcznych zapytań pozostają do dopracowania; nie wprowadzono implementacji.

### Test 1: rzeczywista `Collection` i `PolisaD24DAO`

W kontenerze PHP 8.4.29 uruchomiono istniejące `Nagare/vendor/braga/db/src/Collection.php`, interfejsy i istniejące `Nagare/src/dao/PolisaD24DAO.php` oraz `src/obj/PolisaD24.php`. Zastąpiono wyłącznie źródło danych atrapą zwracającą przygotowane wiersze i dodano testową podklasę wystawiającą ustawienie `forUpdate` na prototypie. Nie wykonywano SQL ani nie zmieniano danych w bazie.

1. Dla PK 700001 najpierw umieszczono w rzeczywistym cache DAO wiersz z numerem `stara`.
2. Utworzono `Collection` z prototypem oznaczonym `forUpdate=true`; źródło zwracało PK 700001 z numerem `nowa` oraz nowy PK 700002 z numerem `druga`.
3. Wynik foreach:

| PK | Numer zwrócony | `isForUpdate()` | Ten sam obiekt co pierwotny cached |
| --- | --- | --- | --- |
| 700001 | `stara` | false | true |
| 700002 | `druga` | false | false |

W tym powtarzalnym scenariuszu potwierdzono trafienie w stare dane bez ponownej hydratacji oraz brak przeniesienia stanu prototypu zarówno dla cache hit, jak i dla nowego obiektu. Nie dowodzi to nic o rzeczywistym uzyskaniu blokady SQL — atrapa nie jest bazą danych.

### Test 2: skrót `getForUpdate()`

W osobnym procesie PHP 8.4.29 użyto rzeczywistej `PolisaD24DAO::getForUpdate()`, atrapy źródła i testowej podklasy. Wczytano do istniejącego cache obiekt PK 700003, a następnie testowa podklasa ustawiła jego chronione `forUpdate=true`, symulując wcześniej oznaczony obiekt. W procesie **nie skonfigurowano połączenia do bazy**. Wywołanie `getForUpdate(700003)` mimo tego zwróciło bez błędu dokładnie tę samą instancję, z `isForUpdate() = true` i numerem `migawka`.

To potwierdza w tym scenariuszu skrót w rzeczywistej metodzie bez wykonania potrzebnego połączenia/zapytania. Nie jest to test dwóch transakcji: wcześniejszy stan flagi został zasymulowany, a test nie wykonał SELECT ani nie sprawdził blokady. Test między transakcjami na rzeczywistej bazie nadal jest wymagany dla nowego projektu.

### Odtworzenie testu 1

Przykład poniżej uruchamia się z katalogu `Nagare` w PHP zgodnym z tą wersją klas, bez korzystania z composerowego bootstrapu aplikacji i bez połączenia z bazą. Identyfikatory są testowe i żyją tylko w pamięci danego procesu PHP.

```php
<?php
foreach ([
    'vendor/braga/db/src/ConnectionConfiguration.php',
    'vendor/braga/db/src/ConnectionConfigurationSetter.php',
    'vendor/braga/db/src/DataSource.php',
    'vendor/braga/db/src/DAO.php',
    'vendor/braga/db/src/BusinesObject.php',
    'vendor/braga/db/src/Collection.php',
    'vendor/braga/db/src/mysql/DB.php',
    'src/dao/PolisaD24DAO.php',
    'src/obj/PolisaD24.php',
] as $file) require_once $file;

class TestoweZrodlo extends \braga\db\mysql\DB {
    private int $position = -1;
    public function __construct(private array $rows) {}
    public function rewind() { $this->position = -1; return true; }
    public function nextRecord() { return isset($this->rows[++$this->position]); }
    public function f($index) { return $this->rows[$this->position][$index] ?? null; }
    public function count(): int { return count($this->rows); }
}
class TestowaPolisa extends \braga\nagare\obj\PolisaD24 {
    public static function prototypDoAktualizacji(): static {
        $p = static::get();
        $p->forUpdate = true;
        return $p;
    }
}
$stare = new TestoweZrodlo([
    ['id_polisa_d24' => 700001, 'numer_polisy' => 'stara'],
]);
$stare->nextRecord();
$cached = TestowaPolisa::getByDataSource($stare);
$nowe = new TestoweZrodlo([
    ['id_polisa_d24' => 700001, 'numer_polisy' => 'nowa'],
    ['id_polisa_d24' => 700002, 'numer_polisy' => 'druga'],
]);
foreach (new \braga\db\Collection($nowe, TestowaPolisa::prototypDoAktualizacji()) as $row) {
    var_dump($row->getNumerPolisy(), $row->isForUpdate(), $row === $cached);
}
```

### Co dalej z analizy

Te wyniki uzasadniają zmianę generatora i `Collection`, ale nie rozstrzygają fizycznej blokady, zachowania po commit/rollback ani wydajności. Plan integracyjny musi nadal użyć dwóch niezależnych połączeń MySQL, rzeczywistej blokady i nowo wygenerowanych DAO; trzeba też zmierzyć pamięć wyniku PDO i obiektów osobno. Na tym etapie nie wdrożono zmian kodu frameworka.

## 48. Pomiar pamięci PDO dla 100 000 wierszy

### Warunki testu

Na bazie testowej MySQL 8.4.11, z kontenera PHP 8.3.38/mysqlnd, bez tworzenia tabel, wykonano syntetyczny SELECT łączący pięć dziesięcioelementowych zbiorów cyfr. Wynik zawierał 100 000 różnych liczbowych ID i napis `payload` o długości 256 bajtów w każdym wierszu. To test konkretnego rozmiaru danych, nie pomiar produkcyjnej polisy z JSON ani test frameworka/DAO. Wynik odczytywano pojedynczo przez `PDOStatement::fetch(PDO::FETCH_ASSOC)`, bez gromadzenia wierszy w tablicy, bez DAO i bez `Collection`.

Wykonano dwa **oddzielne procesy**: `MYSQL_ATTR_USE_BUFFERED_QUERY = true` oraz `false`; PHP `memory_limit=256M`, Xdebug wyłączony. Zmierzono pamięć zarządzaną przez PHP i rzeczywisty RSS procesu Linux z `/proc/self/status`. Pomiary są pojedynczym eksperymentem, nie statystycznym benchmarkiem; ich wartości i czasy zależą od danych, konfiguracji i środowiska.

### Wyniki

| Pomiar | PDO buforowane | PDO niebuforowane |
| --- | ---: | ---: |
| Wierszy | 100 000 | 100 000 |
| Pamięć PHP przed SELECT | 445 040 B | 445 040 B |
| Pamięć PHP po `query()` | 30 293 528 B | 463 128 B |
| Pamięć PHP po pobraniu wszystkich wierszy | 30 294 416 B | 464 016 B |
| RSS przed SELECT | 24 768 KiB | 24 768 KiB |
| RSS po `query()` | 54 336 KiB | 24 960 KiB |
| RSS po zamknięciu wyniku | 28 472 KiB | 24 960 KiB |
| Czas `query()` / cały odczyt | 0,842 s / 0,849 s | 0,066 s / 0,824 s |

Przyrost RSS po `query()` wyniósł około 28,9 MiB dla buforowanego wyniku i około 0,19 MiB dla niebuforowanego. Zmiana czasu po stronie `query()` odzwierciedla różne rozłożenie pracy w tym pojedynczym teście; nie jest dowodem ogólnej przewagi czasu wykonania. Pamięć RSS po zamknięciu nie musi wrócić dokładnie do wartości początkowej. Wyniki nie obejmują centralnego cache DAO, `getOriginal*()`, obiektów trzymanych przez aplikację ani kosztu `toArray()`.

Wniosek: przy zaakceptowanym pozostawieniu buforowania PDO i usunięciu zbędnego pierwszego SELECT nadal trzeba liczyć się z pamięcią wyniku proporcjonalną do wielkości danych. Limity 100/10 000 ograniczą liczbę DAO w centralnym cache, nie ten bufor. Nie da się na podstawie powyższych danych wyznaczyć limitu pamięci dla wszystkich aplikacji ani uznać, że inny tryb musi zostać wdrożony w pierwszym etapie.

### Niebuforowany PDO i obecne `SELECT FOUND_ROWS()`

Na tym samym serwerze i PHP, z `MYSQL_ATTR_USE_BUFFERED_QUERY=false`, wykonano `SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3` i **przed pierwszym fetch** próbowano wykonać na tym samym PDO `SELECT FOUND_ROWS()`. Otrzymano `SQLSTATE HY000`, MySQL `2014`. Powtórzenie po częściowym odczycie dało ten sam błąd; po `closeCursor()` następne zapytanie zadziałało.

Jest to test surowego PDO, nie zmodyfikowanego frameworka. W istniejącym `mysql/DB::query()` po wykonaniu SELECT wywoływane jest `setRowAffected()` i osobny `SELECT FOUND_ROWS()` na tym samym statycznym połączeniu, przed iteracją wyniku. Dlatego nie wolno zakładać, że zmiana samego atrybutu buforowania uruchomi poprawny tryb strumieniowy obecnego frameworka. Wymagałaby także projektu `count()`, zamknięcia wyniku, przerwania pętli, ewentualnego ponownego SQL i transakcji. Użytkownik deklaruje brak dodatkowych **odczytów** w typowej pętli, ale wewnętrzne `FOUND_ROWS()` i ewentualne inne operacje nadal trzeba uwzględnić.

### Kierunek dalszej analizy

Na pierwszą wersję utrzymać zaakceptowany, buforowany sterownik i wyeliminować zbędne powtórne SQL pierwszego foreach. Opcjonalny tryb niebuforowany traktować jako osobny projekt po ustaleniu zachowania `count()`, ponownej iteracji i dostępu do współdzielonego połączenia. Alternatywnie rozważyć porcjowanie po stabilnym kluczu, także z jawną semantyką zmieniających się danych i blokad. Pomiary pełnych 100 tys. obiektów DAO z włączonymi oryginałami, różnymi limitami cache i realnymi szerokimi rekordami pozostają do wykonania po uzgodnieniu projektu/w środowisku testowym.

## 49. Opcjonalny niebuforowany wynik MySQL

### Decyzja użytkownika

Użytkownik chce dodać możliwość wyłączenia buforowania wyników PDO w jednostkowych przypadkach, np. roboczą metodą `DB::bufferRecOff()`. Domyślnie wyniki pozostają buforowane. Duże przebiegi i ewentualne problemy pamięciowe są analizowane osobno. Nazwa metody jest przykładowa; to decyzja o zakresie projektu, a nie gotowa implementacja. Ten punkt aktualizuje rekomendację z sekcji 48: tryb niebuforowany ma być przewidziany jako opcja, ale jego szczegóły semantyczne wciąż wymagają uzgodnienia.

### Wykonane próby PDO

Na MySQL 8.4.11, PHP 8.3.38/mysqlnd, bez tworzenia tabel, dla `SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3`:

| Tryb PDO | `rowCount()` przed fetch | `rowCount()` po odczytaniu całości | Odczytane wiersze |
| --- | ---: | ---: | --- |
| Buforowany | 3 | 3 | 1, 2, 3 |
| Niebuforowany | 0 | 0 | 1, 2, 3 |

W tym środowisku PDO nie zwrócił liczby rekordów niebuforowanego SELECT przez `rowCount()`, nawet po odczytaniu wyniku. Nie oznacza to, że każdy sterownik PDO działa identycznie.

Po utworzeniu połączenia ustawienie `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY = false` przez `setAttribute()` zadziałało dla kolejnego zapytania. Ponowne `execute()` **tego samego statementu** po częściowym odczycie rozpoczęło w tym teście wynik od pierwszego wiersza; nie zmierzono jednak kosztu sprzątania nieprzeczytanych danych i nie jest to gwarancja dla innych środowisk.

Przy aktywnym, częściowo odczytanym wyniku niebuforowanym ponowne ustawienie atrybutu buforowania na `true` nie zamknęło tego wyniku: inne zapytanie na tym samym połączeniu nadal zwróciło błąd `HY000/2014`; po `closeCursor()` zadziałało. Wynik potwierdza, że ponowne włączenie buforowania nie wystarcza do zwolnienia już otwartego strumienia.

### Projektowany zakres opcji

- Domyślna konfiguracja PDO: wynik buforowany, jak obecnie. Wyłączenie to jawna decyzja programisty przed wykonaniem zapytania; opcja przeciwna umożliwia powrót do buforowania. Konkretne nazwy, położenie metod i czy ustawienie ma zakres pojedynczego źródła, połączenia czy zadania są do uzgodnienia.
- Jeśli publiczne API będzie statyczne w rodzaju `DB::bufferRecOff()`, należy jasno podać, że obecne MySQL `DB` współdzieli statyczne połączenie. Ustawienie nie jest naturalnie odizolowane per instancja `DB` ani per współbieżne zadanie; długotrwały worker wymaga resetu na granicy pracy. Po nowym lub ponownym połączeniu wybrany tryb musi zostać zastosowany świadomie; zachowanie po resetowaniu i przy trwałych połączeniach wymaga testów.
- Tryb wybierany dla zapytania powinien być utrwalony dla jego wyniku: przełączenie globalne w trakcie odczytu nie może być przedstawiane jako przewinięcie, zamknięcie lub zmiana już otwartego wyniku. Zalecenie: zmieniać ustawienia pomiędzy zapytaniami, a nie podczas aktywnego strumienia.
- Tryb niebuforowany wpływa na bufor PDO, **nie** wyłącza centralnego cache DAO ani `getOriginal*()`. W dużej pętli programista może potrzebować osobno ograniczyć/wyłączyć cache i nie przechowywać obiektów w tablicach. `toArray()` z definicji zatrzymuje wszystkie obiekty.

### `FOUND_ROWS()` i `count()` — potrzebna decyzja

Obecne MySQL `DB::query()` po każdym zapytaniu rozpoznanym jako SELECT natychmiast wykonuje na tym samym połączeniu `SELECT FOUND_ROWS()` i zapisuje wynik w `rowAffected`; `Collection::count()` go zwraca. Próba w sekcji 48 pokazała w niebuforowanym PDO błąd `2014` przed pierwszym odczytem. Dlatego implementacja trybu streaming **musi zmienić tę ścieżkę**; samo `setAttribute(false)` nie wystarczy.

Możliwe zachowania:

1. **`count()` i liczba wierszy SELECT niedostępne w trybie streaming:** nie wykonywać `FOUND_ROWS()` przy otwartym strumieniu; próba `count()`/odpowiedniego `getRowAffected()` zgłasza zrozumiały wyjątek zamiast nieprawdziwego `0`. Proste, ogranicza pamięć i nie wymaga dodatkowego SQL, ale zmienia zachowanie tych metod dla jawnie wybranego trybu.
2. **Licznik przeczytanych wierszy po pełnej iteracji:** mało pamięci i po EOF znana jest liczba zwróconych wierszy. Nie jest jednak ogólnie równoważny dzisiejszemu `FOUND_ROWS()`, np. z `SQL_CALC_FOUND_ROWS` i LIMIT, a przed końcem nie daje pełnej liczby. Nie należy go podstawiać pod istniejące `count()` bez jawnie zmienionego kontraktu.
3. **Dodatkowe zapytanie liczące / oddzielne połączenie:** potencjalnie umożliwia wcześniejszą liczbę, lecz tworzenie równoważnego `COUNT` dla dowolnego SQL jest nietrywialne; osobne połączenie może widzieć inny stan i transakcję, a dodatkowy SELECT może zwiększyć koszt. Nie stosować jako przezroczystej obietnicy.
4. **Zbuforować lub wyczerpać wynik dla count:** umożliwia określenie wyniku w niektórych scenariuszach, lecz może skonsumować strumień lub utracić oszczędność pamięci i zmienić semantykę iteracji.

Wstępnie rekomenduję wariant 1, z wyraźnym wyjątkiem w trybie niebuforowanym, a zwykłe buforowane `count()` pozostawić zgodne. Ostateczna decyzja użytkownika jest potrzebna, ponieważ `Collection` implementuje `Countable`; `0` jako sygnał braku informacji byłoby mylące. Ten temat nie dotyczy DML `getRowAffected()`, którego poprawę już uzgodniono.

### Ponowna iteracja i cykl życia strumienia

Pierwszy foreach wykorzystuje wynik `query()` bez dodatkowego SQL, tak jak ustalono. Przy drugim foreach lub powrocie do początku po częściowym odczycie trzeba zakończyć/zamknąć poprzedni wynik i ponowić SQL; po `break` buforowany obiekt kolekcji może nadal żyć, więc zwolnienia nie należy zakładać na podstawie samego końca pętli. Próba ponownego wykonania tego samego statementu zakończyła się sukcesem w teście, ale semantykę zwalniania, przerwania i błędów należy zapewnić/testować w nowym kodzie na obsługiwanych sterownikach.

Jeśli programista chce wykonać inne SQL lub bezpiecznie zakończyć pracę przed wyczerpaniem strumienia, potrzebny jest jawny sposób zamknięcia wyniku, np. metoda na źródle/kolekcji z użyciem w `finally`; jej nazwa i kontrakt są do projektu. Nowa metoda nie musi być obowiązkowym dodatkiem do istniejącego interfejsu `DataSource`. Zamknięcie źródła, ponowny foreach, zwolnienie obiektu, wyjątek w pętli i drugi SQL na tym samym połączeniu wymagają osobnych testów. Nie obiecywać, że destructor wykona się natychmiast po `break`.

`FOR UPDATE` w trybie niebuforowanym wymaga testów dwóch połączeń, momentu wykonywania zapytania i pobierania wierszy, przedwczesnego zamknięcia i rollbacku; nie zakładać, że ograniczenie bufora zmniejsza czas lub liczbę blokad. Opt-in kontrola wykonania SQL i odpowiedzialność programisty za koniec transakcji pozostają aktualne.

### Testy przed akceptacją rozwiązania

- Obecne DAO + nowe `DB` i `Collection`, 100 tys. wierszy: pamięć, liczba SELECT, count, `getRowAffected`, pierwszy/drugi foreach, break, zamknięcie, ponowne użycie połączenia.
- `FOUND_ROWS`/LIMIT, pusta kolekcja, błędy fetcha, wyjątek w pętli, próba drugiego SQL, ponowne włączenie buforowania i reconnect; sprawdzić, że buforowany domyślny tryb pozostaje zgodny.
- Oddzielnie cache 0/default/pełny, `getOriginal*()`, obiekty zatrzymane przez aplikację i `toArray()`; ten sam strumień nie obiecuje ograniczenia pamięci całej aplikacji.
- Dwie sesje MySQL dla FOR UPDATE oraz zapisów, timeoutu i poprawnego kończenia transakcji; sprawdzić stan połączenia po błędzie, break i jawnym zamknięciu.

## 50. Test `SELECT SQL_CALC_FOUND_ROWS *` przy wyłączonym buforowaniu

Użytkownik poprosił o osobne sprawdzenie `SQL_CALC_FOUND_ROWS`. Wykonano test na MySQL 8.4.11, PHP 8.3.38/mysqlnd/PDO. W schemacie `test` utworzono własną tabelę z losową nazwą i czterema wierszami; usunięto ją w `finally`. Test korzystał z surowego PDO, nie ze zmodyfikowanego frameworka.

Testowano `SELECT SQL_CALC_FOUND_ROWS * FROM <tabela> ORDER BY id`, bez LIMIT oraz z `LIMIT 2`. Dla każdego przypadku osobno wykonywano `SELECT FOUND_ROWS()` natychmiast po zapytaniu, po całkowitym odczycie albo po pobraniu pierwszego wiersza i `closeCursor()`. Używano tego samego połączenia dla SELECT i FOUND_ROWS.

| PDO | LIMIT | Moment `FOUND_ROWS()` | Wynik `FOUND_ROWS()` |
| --- | --- | --- | ---: |
| Buforowane | brak / 2 | bezpośrednio po query | 4 |
| Buforowane | brak / 2 | po pełnym odczycie | 4 |
| Buforowane | brak / 2 | po częściowym odczycie i zamknięciu | 4 |
| Niebuforowane | brak / 2 | bezpośrednio po query | błąd `HY000`, MySQL `2014` |
| Niebuforowane | brak / 2 | po pełnym odczycie | 4 |
| Niebuforowane | brak / 2 | po częściowym odczycie i `closeCursor()` | 4 |

Przy LIMIT 2 surowy `PDOStatement::rowCount()` przed odczytem wynosił 2 w trybie buforowanym i 0 w niebuforowanym, a `FOUND_ROWS()` po zakończeniu niebuforowanego wyniku wskazało 4. Bez LIMIT liczby wynosiły odpowiednio 4, 0 i 4. Są to wyniki konkretnej wersji środowiska; nie należy ich uogólniać na wszystkie PDO/drivery ani na każde SQL.

### Konsekwencje dla projektu

- `SQL_CALC_FOUND_ROWS` nie umożliwia na testowanym niebuforowanym połączeniu odczytu `FOUND_ROWS()` **przed** zakończeniem pierwszego wyniku. Obecne wywołanie `FOUND_ROWS()` w `DB::query()` nadal powodowałoby błąd 2014.
- Po pełnym odczycie wyniku albo jawnym `closeCursor()` istnieje techniczna możliwość wykonania `FOUND_ROWS()` na tej samej sesji; w obu wariantach test dał 4, również po LIMIT 2. Przedwczesne `closeCursor()` kończy jednak możliwość dalszego czytania tego wyniku i jego koszt dla dużego zbioru trzeba osobno zmierzyć.
- `FOUND_ROWS()` zależy od stanu sesji. Jeśli między zakończeniem właściwego SELECT a odczytem `FOUND_ROWS()` wykonano inne zapytanie, nie należy bez sprawdzenia zakładać, że wynik nadal opisuje pierwotny SELECT. Jeżeli framework zdecyduje się obsługiwać count po zakończeniu strumienia, musi pobrać i zapamiętać odpowiedni wynik we właściwym momencie na tym samym połączeniu, przed innymi zapytaniami, oraz sprawdzić zachowanie przy rewind, błędach i `break`.
- Możliwa polityka po tym teście: `count()` **przed zakończeniem strumienia** zgłasza czytelny wyjątek; po pełnym odczycie albo jawnym zamknięciu wynik `FOUND_ROWS()` może być dostępny, jeśli został niezwłocznie i skutecznie pobrany. Trzeba odróżnić takie `count()` od liczby faktycznie wyiterowanych rekordów: dla LIMIT 2 test dał wartość 4. Decyzja o API nadal należy do użytkownika; nie należy deklarować `0` jako liczby, jeśli nie jest znana.
- Alternatywa pozostaje proste nieobsługiwanie `count()` w całym trybie niebuforowanym lub osobne API pobierające liczbę po zakończeniu strumienia. Test nie uzasadnia automatycznego buforowania dużego wyniku ani drugiego połączenia, które mogłoby mieć inny stan transakcji.
- `query('SELECT FOUND_ROWS()')` wykonane przez sam obecny wrapper `DB` również musiałoby uniknąć jego automatycznego kolejnego `FOUND_ROWS()` przy aktywnym niebuforowanym wyniku tego zapytania. Projekt musi objąć wewnętrzny mechanizm liczenia, a nie tylko przesunąć wywołanie na później.

Testy wymagane po zaprojektowaniu: rzeczywisty nowy `DB`/`Collection`, COUNT przed/po EOF/po break i `closeCursor()`, przypadek kolejnego SQL na tej samej sesji, powtórne foreach, LIMIT, pusty wynik, wyjątki i `FOR UPDATE`; buforowany tryb domyślny bez regresji. Nie ma jeszcze nowej implementacji frameworka.

## 51. Projekt `count()` w trybie niebuforowanym

Status: analiza i rekomendacja do uzgodnienia, bez implementacji. Domyślne buforowanie pozostaje bez zmian; poniższe ograniczenia dotyczą jawnie wybranego niebuforowanego wyniku MySQL.

### Co ma znaczyć wynik `count()`

Obecna `Collection::count()` deleguje do `DataSource::count()`, a MySQL DB zapamiętuje `SELECT FOUND_ROWS()` po głównym SELECT. W prostym przypadku bez `SQL_CALC_FOUND_ROWS` liczba dotyczy wierszy zwróconych przez SELECT z uwzględnieniem LIMIT. Dla `SQL_CALC_FOUND_ROWS ... LIMIT` MySQL podaje liczbę pasujących wierszy bez tego ograniczenia. Są to więc dwie liczby różniące się od liczby faktycznie przetworzonych przez pętlę wierszy.

Przykład: tabela ma 4 pasujące rekordy, SQL ma `SQL_CALC_FOUND_ROWS ... LIMIT 2`, a aplikacja przerwie pętlę po jednym wierszu. Liczba wyiterowanych to 1, maksymalny wynik SELECT to 2, a `FOUND_ROWS()` w testowanym przypadku zwraca 4. Propozycja zachowania semantyki obecnego `count()` po zakończeniu strumienia oznacza **4**, nie 1 ani 2. Bez `SQL_CALC_FOUND_ROWS` i z LIMIT 2 liczba odpowiada 2 zwróconym przez SELECT. Złożone SQL, m.in. niektóre warianty UNION, mają ograniczenia po stronie MySQL, które należy traktować zgodnie z dokumentacją i testować, nie obiecywać większej dokładności niż MySQL. [MySQL 8.4: FOUND_ROWS](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html).

### Sprawdzone ograniczenia PDO/MySQL

W testowanym PDO niebuforowanym `rowCount()` przed i po pobraniu trzech wierszy SELECT zwróciło 0. `SELECT FOUND_ROWS()` na tym samym połączeniu podczas aktywnego strumienia zakończył się błędem 2014; po EOF lub `closeCursor()` działał. Przy `SQL_CALC_FOUND_ROWS ... LIMIT 2` na tabeli z 4 wierszami po zakończeniu/ zamknięciu wyniósł 4 (sekcja 50).

Dodatkowy test: po odczytaniu strumienia z `SQL_CALC_FOUND_ROWS ... LIMIT 2` natychmiastowy `FOUND_ROWS()` zwrócił 4; po wykonaniu innego `SELECT 99` na tej samej sesji zwrócił 1. Użyto PDO MySQL 8.3.38/mysqlnd i MySQL 8.4.11, własnej tabeli z losową nazwą usuniętej po teście. To potwierdza w tym środowisku, że nie można bezpiecznie odłożyć pobrania liczby do dowolnie późniejszego `count()` po innych zapytaniach. Oficjalna dokumentacja opisuje wynik jako tymczasowy i zaleca go zapamiętać, jeśli jest potrzebny później.

### Warianty

1. **`count()` niedostępne przez cały czas w niebuforowanym trybie.** Czytelna zasada i brak dodatkowego `FOUND_ROWS()`; najprostsza implementacja, ale aplikacja nie uzyska liczby po zakończeniu iteracji, mimo że test wskazuje taką możliwość. Buforowany tryb zachowuje dotychczasowe zachowanie.
2. **Przed EOF/bez zamknięcia wyjątek; po zakończeniu lub jawnym zamknięciu liczba z zapamiętanego `FOUND_ROWS()`.** Pozwala zachować znaczenie bieżącego `count()` po zużyciu wyniku, łącznie z `SQL_CALC_FOUND_ROWS`; wymaga dodatkowego wewnętrznego SELECT we właściwym momencie i obsługi jego błędów. Rekomendowany wariant do akceptacji.
3. **Przy `count()` automatycznie zużyć/zamknąć strumień i dopiero pobrać `FOUND_ROWS()`.** Dostępne przed pętlą, ale `count()` niejawnie zakończyłoby możliwość normalnej iteracji dotychczasowego wyniku i mogłoby wymagać ponownego głównego SELECT. Nie rekomenduję ze względu na skutki uboczne.
4. **Dodatkowy `COUNT(*)` lub drugie połączenie.** Potencjalnie dostępne przed iteracją, ale automatyczne przekształcenie dowolnego SQL jest nietrywialne, a osobne połączenie może widzieć inny stan transakcji/izolacji. Może być osobną, jawnie zaprojektowaną funkcją, nie przezroczystą implementacją bieżącego `count()`.

### Rekomendowany kontrakt wariantu 2

| Stan wyniku | `count($collection)` w niebuforowanym trybie |
| --- | --- |
| Po udanym `query()`, przed pierwszym fetch | Czytelny wyjątek „liczba niedostępna przed zakończeniem lub zamknięciem wyniku”. Nie odczytuje ani nie zamyka wyniku. |
| Podczas iteracji, także po `break`, gdy wynik nadal otwarty | Ten sam wyjątek; nie przerywa strumienia i nie zwraca bieżącego licznika. |
| Po pełnym odczycie, kiedy `nextRecord()` stwierdził EOF i udało się zapamiętać `FOUND_ROWS()` | Zwraca zapamiętaną liczbę jako `int`. Powtarzanie `count()` nie wykonuje nowego SQL. |
| Po jawnym zamknięciu częściowo odczytanego wyniku i udanym zapamiętaniu `FOUND_ROWS()` | Zwraca liczbę według semantyki SQL/FOUND_ROWS, nie liczbę rekordów faktycznie przekazanych programowi. |
| `FOUND_ROWS()` nie udało się pobrać albo połączenie/stan jest niepewny | Czytelny wyjątek przy `count()`, nigdy podstawione zero lub stara liczba. Dokładna obsługa wyjątku w chwili kończenia odczytu wymaga projektu. |
| Kolejny foreach ponownie wykonuje główny SELECT | Poprzednia liczba jest unieważniana dla **nowego wykonania**. `count()` znowu niedostępne aż do jego końca/zamknięcia i uzyskania nowej liczby. |

Gdy programista przerwie pętlę przy ostatnim dostępnym obiekcie, ale nie zostanie wykonana kolejna próba `nextRecord()` zwracająca EOF, framework może jeszcze nie wiedzieć, że wynik jest wyczerpany. Dopóki EOF nie zostanie stwierdzony lub wynik jawnie zamknięty, `count()` powinno traktować go jako aktywny. Pusta kolekcja staje się zakończona dopiero po stwierdzeniu pustego wyniku; rzeczywiste zero po skutecznym pobraniu `FOUND_ROWS()` jest prawidłowym wynikiem.

### Proponowany przebieg we frameworku

1. `query()` w niebuforowanym trybie wykonuje SELECT, oznacza liczbę jako niedostępną i **nie** wykonuje od razu wewnętrznego `FOUND_ROWS()`. Pierwszy foreach korzysta z nietkniętego wyniku.
2. W momencie wykrycia EOF, zanim sterownik przekaże sterowanie innemu SQL na tym samym połączeniu, framework zamyka/kończy wynik zgodnie z faktycznym API PDO i wykonuje dokładnie raz wewnętrzne `SELECT FOUND_ROWS()`. Pobiera jedną wartość, zwalnia również jego wynik (w niebuforowanym trybie) i zapisuje ją przy **konkretnym wykonaniu** pierwotnego zapytania. Nie wywołuje generycznej ścieżki `DB::query()`, która mogłaby ponownie i rekurencyjnie uruchamiać FOUND_ROWS.
3. Po jawnym zamknięciu częściowego wyniku można analogicznie zapisać FOUND_ROWS, zgodnie z uzgodnionym zachowaniem i testem; trzeba zmierzyć koszt `closeCursor()` na dużym wyniku. Pętla przerwana przez `break` sama nie musi natychmiast zamykać obiektu wyniku.
4. Ponowne wykonanie/`query()` czyści stary wynik count przed wykonaniem; błąd nowego SELECT nie może przywrócić starej liczby jako wyniku nowego zapytania. Ustalić zachowanie bez wykonania, puste wyniki, bezpośrednie `DB::nextRecord()` i klasy inne niż `Collection`. Obsługa jednego współdzielonego połączenia i dopuszczenie innych SQL muszą gwarantować odpowiedni moment przechwycenia.

Automatyczne przechwycenie po każdym pełnym wyniku oznacza jedno dodatkowe SQL nawet jeśli `count()` nie zostanie później wywołane. To koszt zapewnienia wiarygodnego wyniku po ewentualnych innych zapytaniach. Wariant leniwego pobrania dopiero po wywołaniu `count()` jest prostszy, ale po innym SELECT może zwrócić cudzą liczbę, co w teście rzeczywiście wystąpiło. Nie należy po cichu stosować go bez gwarancji, że między zdarzeniami nie zaszło inne SQL.

### Zgodność i przyszłość MySQL

W trybie buforowanym `count()` zachowuje dotychczasowy kontrakt; wersja niebuforowana jest jawnie wybrana i powinna mieć udokumentowany wyjątek w trakcie strumienia. `Countable::count(): int` nie wymaga zwracania `0` w razie błędu — metoda może zgłosić wyjątek. `getRowAffected()` dla SELECT również musi mieć spójny kontrakt stanu niedostępnego; liczby DML i `MYSQL_ATTR_FOUND_ROWS` są osobną sprawą.

MySQL 8.4 oznacza `SQL_CALC_FOUND_ROWS` i `FOUND_ROWS()` jako deprecated oraz rekomenduje osobne `COUNT(*)`. Nie usuwa to potrzeby zgodności z aktualnym frameworkiem; warto w przyszłości zaprojektować jawne liczenie dla paginacji, ale nie twierdzić, że dowolny SQL z JOIN/UNION/GROUP/LIMIT można bezpiecznie automatycznie przekształcić. Zob. [MySQL 8.4: information functions](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html).

### Testy akceptacyjne

- 4 wiersze z `SQL_CALC_FOUND_ROWS ... LIMIT 2`: przed i w trakcie wyjątek bez utraty wierszy, pełny foreach 2 elementy, po nim `count() == 4`; powtórne count bez SQL.
- SELECT bez CALC i LIMIT 2: po pełnym wyniku count 2; brak LIMIT count 4; pusty wynik count 0 po EOF. PHP rowCount nie jest traktowane jako pełna liczba strumienia.
- `break` po jednym wierszu: `count()` wyjątek aż do jawnego zamknięcia; po zamknięciu i skutecznym przechwyceniu FOUND_ROWS count 4 dla CALC+LIMIT 2. Pomiar kosztu closeCursor przy 100 tys. rekordów.
- Po EOF wykonać inny SELECT, a następnie count — wynik z danego wykonania nadal 4, bo przechwycony wcześniej; potwierdzić liczbę wewnętrznych SQL oraz brak rekurencji FOUND_ROWS.
- Drugi foreach i zmiana danych pomiędzy zapytaniami: nowa liczba jest niedostępna do końca nowego wyniku; przy błędzie count nie może zwracać starej wartości. Sprawdzić również `query()` na tym samym DB, `nextRecord()` bez kolekcji, `current()` i `toArray()`.
- Błędy połączenia/FOUND_ROWS, wyjątek w pętli, zwolnienie wyniku, LIMIT i złożone SELECT, dwie sesje/izolacja i FOR UPDATE; wpływ FOUND_ROWS na przerywanie odczytu/żywotność transakcji. Buforowany tryb domyślny, DML i pozostałe sterowniki bez regresji.

## 52. Decyzja: `count()` w trybie niebuforowanym zawsze `-1`

Użytkownik zdecydował uprościć kontrakt: dla kolekcji z wynikiem niebuforowanym `count()` ma zawsze zwracać `-1`. Obejmuje to wywołanie przed iteracją, w trakcie, po `break`, po pełnym odczycie, po zamknięciu wyniku i po ponownej iteracji, dopóki dany wynik pozostaje niebuforowany. `-1` oznacza **liczba nieudostępniana**, nie błąd SQL ani zero rekordów. Zastępuje to wcześniejszą rekomendację z sekcji 51 dotyczącą wyjątku przed EOF i wartości FOUND_ROWS po EOF.

Próba w kontenerze PHP 8.3.38 potwierdziła, że `count()` obiektu implementującego `Countable` z metodą `count(): int` zwracającą `-1` faktycznie zwraca `-1`; nie jest zgłaszany błąd. Należy przetestować także wspierane wersje PHP i rzeczywiste `Collection` po wdrożeniu.

### Konsekwencje

- W niebuforowanym trybie `count()` nie wyczerpuje strumienia, nie zamyka wyniku, nie wykonuje dodatkowego SQL i nie oblicza liczby wyiterowanych wierszy. Rzeczywista liczba może wynosić 0, ale `count()` nadal zwraca `-1`.
- `SQL_CALC_FOUND_ROWS ... LIMIT` nie zmienia tej zasady: `count()` nadal zwraca `-1`, a framework nie musi automatycznie pobierać `FOUND_ROWS()` po EOF tylko po to, aby obsłużyć tę metodę. Sam SQL może mieć dodatkowy koszt po stronie serwera; fakt użycia nie powoduje, że `count()` poda liczbę.
- Jeśli aplikacja świadomie potrzebuje rzeczywistego `FOUND_ROWS()`, jest to osobny ręczny/nowy kontrakt: w przetestowanym PDO trzeba najpierw zakończyć lub zamknąć strumień, a potem niezwłocznie odczytać wynik na tej samej sesji, zanim inne SQL zmieni jego stan. Obecny wrapper automatycznie wykonuje kolejne `FOUND_ROWS()` po SELECT, dlatego możliwość zrobienia tego przez publiczne `DB::query()` wymaga odpowiedniej zmiany i testów; nie uznajemy jej za gotową funkcjonalność ani nie dodajemy automatycznie nowego API.
- `-1` powinno być związane z trybem **danego wykonanego wyniku**, a nie tylko z aktualnym globalnym przełącznikiem. Włączenie buforowania, gdy niebuforowany wynik nadal istnieje, nie czyni jego liczby znaną; nowy wynik buforowany ma zachować dotychczasowe `count()`. Zamknięcie i drugie wykonanie z innym trybem wymaga jasnego przypisania odpowiedniej semantyki nowemu wynikowi.
- `DB::count()` dla niebuforowanego wyniku musi umożliwiać przekazanie tej wartości przez obecne `Collection::count()`. Czy `getRowAffected()` wywołane bezpośrednio dla **SELECT** też ma zwracać `-1`, czy mieć inny kontrakt, pozostaje do projektu; nie zmieniać z tego powodu uzgodnionego rzeczywistego licznika INSERT/UPDATE/DELETE.
- Domyślny buforowany tryb i jego dotychczasowa semantyka `FOUND_ROWS()`/`SQL_CALC_FOUND_ROWS` pozostają bez zmian, o ile nie zostanie osobno ustalona poprawka.
- Jest to jawna zmiana kontraktu dla programisty, który wybiera niebuforowanie: `if (count($collection))` w PHP potraktuje `-1` jako prawdę, a `count($collection) > 0` jako fałsz. Nie używać `count()` do sprawdzania pustego niebuforowanego wyniku; należy wykonać iterację lub użyć innego uzgodnionego sposobu. Wynik `-1` musi być wyraźnie udokumentowany.

### Testy akceptacyjne

- Pusty i niepusty niebuforowany SELECT, z LIMIT i z `SQL_CALC_FOUND_ROWS`: `count()` jest `-1` przed, w trakcie i po zakończeniu/zamknięciu; wywołanie count nie konsumuje wyniku i nie wysyła SQL.
- `break`, `closeCursor`, kolejne foreach/SQL, błędy połączenia i zmiana trybu po utworzeniu wyniku: brak fałszywej wartości i brak wycieku otwartego strumienia.
- Zliczyć SQL: `DB::query()` w niebuforowanym SELECT nie wykonuje wewnętrznego `FOUND_ROWS()` na aktywnym wyniku; buforowany SELECT zachowuje obecny sposób. Sprawdzić również jawne SELECT FOUND_ROWS po zamknięciu, jeśli wsparcie takiego ręcznego użycia zostanie włączone do projektu.
- Buforowany `count` z `SQL_CALC_FOUND_ROWS` i LIMIT nadal oddaje oczekiwaną liczbę; UPDATE/DELETE nadal zwracają rzeczywistą liczbę zgodnie z zaakceptowanym kontraktem DML.

## 53. Otwarte wyniki niebuforowane a transakcje i inne SQL

### Test MySQL/PDO

Na MySQL 8.4.11, PHP 8.3.38/mysqlnd/PDO sprawdzono wynik niebuforowanego SELECT z trzema wierszami po pobraniu pierwszego. W osobnych połączeniach rozpoczęto transakcję i próbowano wykonać commit albo rollback w trzech stanach wyniku:

| Operacja | Wynik aktywny po częściowym fetch | Po `closeCursor()` | Po całkowitym odczycie |
| --- | --- | --- | --- |
| `PDO::commit()` | `HY000`, kod MySQL `2014`; `inTransaction() == true` po błędzie | sukces; transakcja zakończona | sukces; transakcja zakończona |
| `PDO::rollBack()` | `HY000`, kod MySQL `2014`; `inTransaction() == true` po błędzie | sukces; transakcja zakończona | sukces; transakcja zakończona |

To wynik testowanego PDO/MySQL, nie gwarancja każdego silnika lub każdego błędu. Po błędzie test zamykał wynik i wycofywał transakcję. Bez `closeCursor()` lub pełnego zużycia nie należy przyjmować, że rollback rzeczywiście nastąpił. Jeżeli błąd wystąpi przy obsłudze innego wyjątku, nie należy go zgubić ani fałszywie raportować pomyślnego rollbacku.

Osobny test na własnej, usuniętej po próbie tabeli InnoDB: podczas niebuforowanego SELECT po pierwszym fetch `UPDATE` na tym samym połączeniu zwrócił `HY000/2014`; po `closeCursor()` ten sam UPDATE objął jeden wiersz, a transakcję wycofano. Problem obejmuje więc również **zapisy**, nie tylko dodatkowe odczyty. Użytkownik wcześniej stwierdził, że typowo nie wykonuje dodatkowych odczytów wewnątrz foreach; nie ustalono ogólnego zakazu zapisów wewnątrz pętli.

### Decyzja użytkownika

Użytkownik akceptuje zwrócenie błędu wynikającego z takiego użycia; nie ma wymogu, aby framework automatycznie zamykał niedokończony strumień przed innym zapytaniem albo przed commit/rollback, tak aby operacja zawsze się powiodła. Należy zachować czytelną informację o przyczynie i nie udawać, że commit lub rollback się udał. Dokładne typy/tłumaczenie wyjątków zgodnie z kompatybilnością istniejących aplikacji są do zaprojektowania; test wykazuje kod SQLSTATE i numer MySQL, nie narzuca nowej publicznej klasy wyjątku.

Jeśli programista celowo przerywa strumień, powinien mieć dostęp do sposobu jawnego zamknięcia wyniku przed następnym SQL lub końcem transakcji; jego API oraz semantykę ponownej iteracji trzeba zaprojektować. Jeżeli kolekcja po `break` nadal jest w zmiennej, nie wolno zakładać, że destructor zwolni wynik w tym momencie. Ewentualny koszt `closeCursor()` przy wielu nieodczytanych wierszach wymaga pomiaru.

### Konsekwencje dla `PDO::inTransaction()` i cache

Obecne `DB::commit()`/`rollback()` ustawiają własny bool na `false` **przed** wywołaniem PDO; w zaobserwowanym błędzie 2014 mogłyby więc utracić zgodność ze stanem PDO, które po błędzie nadal wskazywało aktywną transakcję. Uzgodnione przejście na `PDO::inTransaction()` pozwoli pytać o stan bez tego zdublowanego boola, ale projekt musi sprawdzić błędy/utracone połączenie.

Uzgodnione czyszczenie centralnego cache po zakończeniu commit/rollback nie może być uznawane za dowód sukcesu operacji na bazie. Przy nieudanym/niepewnym końcu transakcji zastosować zasadę ostrożnego unieważniania cache, ale nie twierdzić, że baza zatwierdziła/cofnęła transakcję; wykorzystać stan PDO i przekazać błąd. Wyczyścić cache w taki sposób, aby nie zatrzymać lub nie zamknąć przypadkiem samego wyniku ani nie utracić informacji potrzebnej programiście do odzyskania połączenia. Jeśli po czyszczeniu ta sama transakcja wciąż trwa, ponowne pobranie może zwrócić odrębną instancję — konsekwencja uzgodnionego braku gwarancji tożsamości po czyszczeniu.

Testy przed implementacją i akceptacją: aktywny strumień + UPDATE / drugi SELECT / commit / rollback; zwrócony oryginalny błąd; zamknięcie lub wyczerpanie i ponowne wywołanie; sprawdzenie `PDO::inTransaction()`; `break`, wyjątek w pętli i cleanup; obsługa cache przy sukcesie i błędzie oraz domyślny buforowany tryb bez regresji.

## 54. Opcjonalny czas oczekiwania na blokadę — zakres i zgodność

### Co potwierdzono w rzeczywistym środowisku

Na MySQL 8.4.11, PHP 8.3.38/mysqlnd/PDO utworzono dwa niezależne połączenia. Oba początkowo miały sesyjne `innodb_lock_wait_timeout = 50`. Po `SET SESSION innodb_lock_wait_timeout = 2` na pierwszym połączeniu jego wartość wyniosła 2, a drugie pozostało przy 50. `SET` wykonano przez przygotowane PDO z nazwanym parametrem typu `PDO::PARAM_INT`; po teście pierwsze połączenie przywrócono do jego poprzedniej wartości. Nie zmieniano globalnej konfiguracji serwera.

Sprawdzono także istniejący `BragaDB/src/mysql/DB.php` w PHP 8.3.38: niezależne połączenie zablokowało wiersz własnej tabeli testowej, a DB Braga z sesyjnym limitem 1 s próbował `SELECT ... FOR UPDATE`. Aktualny `translateException()` zwrócił `braga\tools\exception\BragaException`, kod **10001**, komunikat `BR:10001 Dane są zablokowane do edycji, spróbuj ponownie za chwilę`. Frameworkowy bool pozostawał true po timeout; następnie wykonano rollback i usunięto tabelę. W teście użyto atrapy samego `Benchmark::add`; sterownik DB i jego translator były rzeczywiste. Nie jest to jeszcze test nowej opcji konfiguracji ani wszystkich wersji serwera.

### Kierunek rozwiązania

Podtrzymać wymaganie użytkownika: opcja jest jawna, a **jej brak nie zmienia dotychczasowej wartości sesji**. Nie ustawiać automatycznie sztywnej wartości 50 — w innym środowisku wartość serwera lub init połączenia może być inna. Roboczy przykład `DB::setLockWaitTimeout(2)` oznaczałby 2 sekundy; nazwa i miejsce API nie są uzgodnioną sygnaturą.

Wariant sesyjny, proponowany wcześniej w sekcji 36, dobrze pasuje do wspólnego połączenia MySQL `DB`: ustawienie wpływa na następujące operacje oczekujące na blokady InnoDB na tej sesji, w tym SELECT FOR UPDATE, UPDATE i DELETE. To nie jest timeout pojedynczego obiektu DAO, całego requestu, połączenia sieciowego ani uniwersalny limit wszystkich typów blokad. Minimalny i maksymalny zakres oraz jednostkę należy walidować dla wspieranej wersji MySQL; w dokumentacji MySQL 8.4 jednostką są całe sekundy, minimum to 1. `0` nie należy traktować jako synonimu `NOWAIT`.

Przy proponowanym sterowaniu statycznym trzeba sprecyzować kolejność:

1. **Przed pierwszym połączeniem:** zapamiętać żądaną konfigurację i zastosować ją po utworzeniu PDO, nie niszcząc dotychczasowego `initCommand` (Nagare używa go do `SET NAMES`). Gdy opcja nie została zadana, nie wykonywać żadnego ustawienia timeoutu.
2. **Po utworzeniu połączenia:** jeśli umożliwimy zmianę w trakcie requestu, zastosować `SET SESSION` na bieżącym połączeniu i potwierdzić powodzenie przed uznaniem nowej konfiguracji za aktywną. Ten sam uchwyt obsługuje wszystkie instancje `DB` i transakcję; działa to globalnie dla tej sesji, nie tylko jednej instancji DAO.
3. **Po reconnect:** ponownie zastosować jawnie wybraną opcję, ponieważ nowe połączenie ma własne ustawienia. W razie błędu nie informować, że zadany timeout został zastosowany.
4. **Długotrwały worker lub trwałe połączenie:** ustalić reset konfiguracji między zadaniami/żądaniami i zweryfikować faktyczne zachowanie puli. Nie zakładać, że wartość pozostawiona w sesji na pewno wróci do oryginału. Nie jest jeszcze ustalone, czy `null` ma cofać zmianę na tej samej sesji, a jeśli tak, czy do pierwotnej wartości sesji, czy do aktualnego domyślnego ustawienia serwera; są to różne semantyki.
5. **Otwarte wyniki niebuforowane:** `SET SESSION` jest kolejnym poleceniem na współdzielonym połączeniu. Zgodnie z zaakceptowaną przez użytkownika zasadą niedokończony strumień może spowodować błąd MySQL/PDO; framework nie powinien twierdzić, że timeout został zmieniony, gdy SQL się nie powiódł. Nie ma wymogu automatycznego zamykania strumienia.

Implementacja musi rozróżniać zapamiętaną konfigurację od informacji o **aktywności transakcji**: zachowanie wybranej wartości timeoutu na potrzeby reconnect nie oznacza powrotu do własnego boola `inTransaction`, który zgodnie z decyzją zastępujemy `PDO::inTransaction()`.

### Zachowanie istniejących wyjątków

W testowanym środowisku obecne porównanie pełnego komunikatu PDO rozpoznaje 1205 i mapuje je na `BragaException` 10001. Należy zachować ten publicznie obserwowany kontrakt, jeśli zmienimy sposób wykrywania błędu. Aktualne porównanie tekstu może być wrażliwe na szczegóły sterownika i komunikatu; numeryczny kod MySQL oraz SQLSTATE z `PDOException::errorInfo` są kandydatem do bardziej odpornego rozpoznania, wymagają testów różnych błędów i sprawdzenia fallbacku. Osobno mapowany jest deadlock 1213; nie wolno scalać tych przypadków w jeden bez decyzji.

Timeout 1205 w naszym wcześniejszym teście pozostawił transakcję PDO aktywną. Nie wykonywać nieuzgodnionego automatycznego retry ani udawanego rollbacku. Po błędzie programista obsługuje transakcję zgodnie z jej rzeczywistym stanem; ustawienia serwera mogą zmieniać zakres rollbacku, a nowe `PDO::inTransaction()` i testy mają to uwzględnić.

### Testy do planu

- Bez skonfigurowanej opcji zachować rzeczywistą sesyjną wartość z init/serwera, także jeśli różni się od 50; przed pierwszym połączeniem oraz po jego zestawieniu.
- Ustawienie 1/2 s: dwie sesje, blokujący SELECT i UPDATE, pomiar czasu w tolerancji, kod 1205 oraz zgodność wyjątku Braga 10001; niezależność konfiguracji drugiej sesji.
- Granice wartości, wartości niecałkowite i invalid, brak SQL injection; niedostępna opcja/SQL błąd nie może pozostawić sprzecznej konfiguracji frameworka i PDO.
- Reconnect, istniejące/trwałe połączenie, reset konfiguracji między zadaniami oraz zachowanie jawnego trybu buffer on/off; ustawienie timeoutu przy aktywnym niebuforowanym wyniku musi przekazać błąd, nie potwierdzić fałszywego sukcesu.
- Sprawdzenie translatora 1205 i 1213 po kodach `errorInfo`, innych wyjątków PDO i obecnie oczekiwanych typów; brak automatycznego retry.

## 55. Decyzja o timeout i analiza wykrywania `FOR UPDATE`

Użytkownik potwierdził, że na pierwszy etap wystarczy opcjonalny czas oczekiwania dla **całej sesji DB**. Brak ustawienia zachowuje wartość zastaną; wpływ na inne zapytania sesji, reconnect i otwarty strumień opisuje sekcja 54. Dokładne nazwy metod i semantyka resetu do wcześniejszej wartości pozostają do projektu. Nie dodano kodu.

### Dlaczego wykrywanie zapytania wymaga uwagi

Użytkownik wcześniej zaakceptował opcjonalną kontrolę w sterowniku: wykryty `FOR UPDATE` bez aktywnej transakcji ma zgłaszać wyjątek, początkowo tylko po jawnym włączeniu ochrony. Sprawdzenie powinno poprzedzać **każde faktyczne wykonanie** SQL, także ponowną iterację kolekcji. Wcześniejsza decyzja o odpowiedzialności programisty za kolekcję używaną po commit pozostaje aktualna: kontrola wykonania nie rozpoznaje automatycznie użycia starego bufora.

Proste wyszukiwanie fragmentu `FOR UPDATE` nie jest wiarygodne. Na MySQL 8.4.11/PDO wykonano testy składni oraz osobny test dwóch sesji na własnej tabeli InnoDB. W T1 wykonywano wskazany SELECT, a druga sesja próbowała UPDATE tego samego rekordu z limitem oczekiwania 1 s; każdą próbę posprzątano, tabelę usunięto.

| Fragment SELECT | Zachowanie drugiej sesji | Wniosek |
| --- | --- | --- |
| `FOR UPDATE` | timeout 1205 | blokada w testowanym przypadku |
| `FOR/**/UPDATE` | timeout 1205 | komentarz między słowami nie zapobiega blokadzie; prosty ciąg ze spacją go przeoczy |
| `/*!80000 FOR UPDATE */` | timeout 1205 | komentarz wykonywalny MySQL zawiera aktywną składnię |
| `/* FOR UPDATE */` | UPDATE sukces | zwykły komentarz nie jest blokadą |
| tekst `'FOR UPDATE'` w wyniku SELECT | UPDATE sukces | literal nie jest blokadą |

Dodatkowo sam serwer zaakceptował różną wielkość liter, białe znaki w tym nową linię, komentarz liniowy i powyższe warianty. Sama akceptacja SQL bez tabeli nie dowodzi blokady; blokadę potwierdza tylko osobny test na tabeli i dwóch sesjach. Szczegóły komentarzy wykonywalnych i warunku wersji opisuje [MySQL 8.4: Comments](https://dev.mysql.com/doc/refman/8.4/en/comments.html). Interpretacja literałów zależy też od trybów SQL, np. `ANSI_QUOTES` i `NO_BACKSLASH_ESCAPES`; zob. [MySQL: String Literals](https://dev.mysql.com/doc/refman/8.4/en/string-literals.html).

### Możliwe projekty kontroli

1. **Prosty napis/regex.** Niewielki koszt implementacji, ale testy powyżej wykazują zarówno przeoczenia, jak i błędne trafienia. Nie rekomendować go jako wiarygodnego egzekwowania reguły.
2. **Analiza leksykalna SQL MySQL w sterowniku.** Rozpoznawać słowa kluczowe poza literałami/zwykłymi komentarzami, obsłużyć białe znaki, komentarze wykonywalne i warianty wersji oraz warunki zależne od `sql_mode`. Przetestować pełny, jawnie określony zakres; dla niejednoznacznych składni w ścisłym opt-in trybie nie podawać fałszywej gwarancji. Wymaga utrzymania w kolejnych wersjach MySQL i może wymagać zdefiniowania obsługi wielu poleceń, dynamicznego SQL i procedur.
3. **Jawny tryb zapytania przekazywany przez generator i ręczny kod.** Najłatwiej niezawodnie obsłużyć wygenerowany kod: wywołanie deklaruje, że wykonuje odczyt blokujący, a sterownik przed SQL sprawdza `PDO::inTransaction()`. Nie obejmuje automatycznie istniejącego ręcznego `query('... FOR UPDATE')`, a użytkownik wyraził preferencję kontroli w sterowniku również dla takiego kodu. To rozwiązanie można stosować jako dodatkową informację, nie jako pełny zamiennik wykrywania ręcznego SQL bez uzgodnienia.

Wstępnie rekomenduję wariant 2 w świadomie określonym zakresie, z jawnym zachowaniem dla przypadków nierozpoznawalnych i testami. Nie twierdzić, że kontrola tekstowego SELECT automatycznie obejmuje instrukcje uruchamiane wewnątrz procedur składowanych lub dynamiczny SQL; są to osobne granice. Ewentualne odmówienie niezrozumiałego SQL w trybie ścisłym mogłoby zmienić zachowanie aplikacji i wymaga decyzji. Tryb ochrony nadal jest początkowo **opt-in**; `FOR SHARE` i inne typy blokad nie były objęte jawną decyzją użytkownika, więc nie rozszerzać zakresu po cichu.

### Związek z trybem materializacji

Uzgodnione `getByDataSource($db, bool $forUpdate = false)` oraz przejściowy odczyt trybu z prototypu przekazują **zamiar materializacji DAO**. To nie jest analizator SQL i samo `true` nie wywołuje SELECT ani nie daje blokady. Wygenerowane metody powinny wyprowadzać SQL i przekazywany tryb z tej samej decyzji; ręczne metody muszą przekazywać oba spójnie. Kontrola w sterowniku sprawdza aktywność transakcji przy rozpoznanym wykonaniu SQL i jest osobną warstwą. Użytkownik odpowiada za niewykorzystywanie starego obiektu/ kolekcji po commit.

### Testy przed wdrożeniem

- Wykonanie `FOR UPDATE` z ochroną włączoną/wyłączoną, z aktywną transakcją i bez niej; blokada faktycznie potwierdzona na dwóch sesjach. Zbadać także ponowne wykonanie przez rewind.
- Warianty z tabeli, różne odstępy i wielkość liter, komentarze liniowe, cytowane identyfikatory, słowa w literałach oraz parametrach, komentarze wykonywalne dla wersji serwera. Testować `sql_mode`, złożone SELECT i sposób obsługi niejednoznacznych przypadków.
- Nowe DAO po regeneracji, ręczne SQL i statyczne `getByDataSource` z `true`/bez niego, jawne pierwszeństwo trybu i deprecated prototyp; bez nieuzgodnionego wyjątku w domyślnym trybie zgodności.
- Timeout sesji bez nadpisywania wartości domyślnej, jawnie ustawiony timeout i zachowanie istniejącego wyjątku 10001, przy strumieniu buforowanym/niebuforowanym oraz innych błędach PDO.

## 56. Decyzja: pragmatyczne rozpoznawanie `FOR UPDATE`

Użytkownik wybrał proste rozwiązanie obejmujące typowe przypadki, zamiast pełnego parsera MySQL. Zwykle `FOR UPDATE` znajduje się na końcu SQL, jak w generatorze; użytkownik nie stosuje komentarzy w tych zapytaniach. Nietypowe przypadki mogą być obsługiwane później, gdy rzeczywiście wystąpią. To **świadome ograniczenie**, nie obietnica pełnego wykrycia blokad. Zastępuje wcześniejszą rekomendację pełniejszej analizy leksykalnej z sekcji 55.

### Proponowany zakres

W ramach domyślnie wyłączonej, opcjonalnej kontroli transakcji wykrywać na końcu SQL typowe warianty bez komentarzy: `FOR UPDATE`, `FOR UPDATE NOWAIT` oraz `FOR UPDATE SKIP LOCKED`, z dowolnymi standardowymi białymi znakami, wielkością liter i opcjonalnym końcowym średnikiem. Generowany SQL oraz występujące w Nagare `FOR UPDATE SKIP LOCKED` mieszczą się w tym założeniu. Prosty wzorzec powinien być wydzielony i testowany; użyty poniżej jest kandydatem, nie wdrożonym kodem ani parserem SQL:

```php
~\bFOR\s+UPDATE(?:\s+(?:NOWAIT|SKIP\s+LOCKED))?\s*;?\s*\z~i
```

W PHP 8.3.38 sprawdzono dopasowanie wzorca do 10 przykładów. Rozpoznał generowany SQL ze średnikiem, małe litery, nową linię, `NOWAIT` i `SKIP LOCKED`; nie rozpoznał zwykłego `SELECT 'FOR UPDATE'` jako blokady. Świadome ograniczenia potwierdzone testem: nie rozpoznaje `FOR/**/UPDATE`, `/*!80000 FOR UPDATE */` ani `FOR UPDATE` z końcowym komentarzem; może fałszywie rozpoznać komentarz liniowy zakończony tekstem `FOR UPDATE`. Wnioski o prawdziwych blokadach tych form wynikają z osobnego testu dwóch sesji w sekcji 55, nie z samego regexu.

Ograniczenia wykraczają również poza komentarze: nietypowe konstrukcje, dodatkowe klauzule po `FOR UPDATE`, kilka poleceń w jednym łańcuchu, dynamiczny SQL i procedury składowane mogą nie zostać rozpoznane; należy podać jawnie zakres w dokumentacji. Nie przedstawiać tego mechanizmu jako gwarancji wykrywania wszystkich blokujących zapytań lub jako pełnego parsera. Nie dodawać ogólnej odmowy nierozpoznanego SQL; to nie odpowiada wybranej prostocie i początkowej zgodności.

### Moment i zachowanie kontroli

- Opcja ochrony jest początkowo domyślnie wyłączona; po jawnym włączeniu, jeśli SQL pasuje do ustalonego wzorca, sprawdzamy aktywność transakcji na właściwym połączeniu przez `PDO::inTransaction()` przed jego wykonaniem. Brak transakcji oznacza czytelny wyjątek; bez względu na cache nie należy wykonać rozpoznanego SQL przed tym sprawdzeniem.
- Kontrola obejmuje faktyczne wykonanie w `query()` i późniejszym ponownym `rewind()`, gdy ponownie wykonywany jest SQL. Pierwsza optymalizowana iteracja nietkniętego wyniku nie jest nowym wykonaniem. Zgodnie z ostatnią decyzją użytkownika nie dodajemy automatycznego wykrywania użycia starej kolekcji po commit/rollback.
- `$forUpdate` przekazywany do materializacji oraz deprecated ustawienie na prototypie są odrębne od regexu i nie stanowią dowodu rzeczywistej blokady. Generator musi generować SQL i tryb spójnie; kod ręczny odpowiada za własne nietypowe SQL i poprawną transakcję.
- Wyłączenie kontroli zachowuje dotychczasową możliwość wykonania SQL bez transakcji. Nie zmieniamy zachowania DDL, nie dodajemy pełnej walidacji SQL i nie traktujemy nierozpoznania jako gwarancji braku blokady.

### Testy akceptacyjne

- `FOR UPDATE`, białe znaki/wielkość liter, średnik, `NOWAIT` i `SKIP LOCKED`; przy włączonej ochronie bez transakcji wyjątek przed wykonaniem, w transakcji prawdziwa blokada na dwóch połączeniach.
- Kontrola wyłączona, transakcja rozpoczęta/zakończona i ponowny `rewind`, zarówno buforowany, jak i niebuforowany; nie mylić istniejącego bufora z ponownym wykonaniem SQL.
- Jawnie utrwalić w testach dokumentacyjnych ograniczenia komentarzy i nietypowej składni, zamiast sugerować ich wsparcie. W przypadku późniejszego rozszerzenia zmienić zakres i testy świadomie.
- Wygenerowane DAO, ręczne statyczne `getByDataSource($db, true)` i deprecated prototyp; sprawdzić, że argument materializacji nie jest traktowany jako zastępstwo SQL FOR UPDATE.

## 57. Decyzja: tylko jednokolumnowy klucz główny w generatorze

Użytkownik zdecydował usunąć z generatora DAO obsługę PK złożonego z wielu kolumn. Przy wykryciu takiego PK generator ma jak najwcześniej zgłosić jasny błąd i **nie wygenerować ani nie nadpisać żadnego pliku** w tym przebiegu. Jeśli złożone PK okażą się potrzebne w przyszłości, temat wróci do projektu. To ograniczenie dotyczy klucza **głównego**, a nie samo w sobie liczby kolumn klucza obcego ani dodatkowego indeksu UNIQUE; użytkownik nie zlecił usunięcia obsługi wielokolumnowych FK.

Wcześniejsza analiza wewnętrznego kodowania złożonych PK i kolizji z sekcji 34 dotyczy już tylko starej implementacji lub potencjalnego przyszłego rozszerzenia, nie nowej funkcjonalności generatora. Nie należy jednak utożsamiać tego z rozwiązaniem wszystkich możliwych duplikatów `Collection::toArray()`: ręczne zapytanie może zwrócić ten sam pojedynczy PK wielokrotnie, a stare lub ręczne DAO mogą nadal mieć własne `getKey()`. Zagadnienia zgodności tekstowego PK z collation MySQL są odrębne od wielokolumnowego PK.

### Ważny wynik testu reverse engineering MySQL

`MySQLProxy::getTables()` odczytuje informację `EXTRA` w podzapytaniu skalarnym ograniczonym do kolumn z `COLUMN_KEY = 'PRI'`. Przy PK o dwóch kolumnach to podzapytanie może zwrócić dwa wiersze. W MySQL 8.4.11/PDO wykonano odizolowany test równoważnego podzapytania dla tabeli testowej z `PRIMARY KEY(a,b)`: serwer zwrócił `SQLSTATE 21000`, kod MySQL **1242** („subquery returns more than 1 row”). Testową tabelę o losowej nazwie usunięto po próbie. Był to test samego zapytania metadanych, nie pełnego uruchomienia generatora.

Wniosek: samo dodanie kontroli liczby PK późno w `DAOFileGenerator` nie wystarczy do zapewnienia czytelnego komunikatu — odczyt listy tabel może zakończyć się wcześniej nieopisowym błędem SQL. Trzeba dostosować odczyt metadanych tak, aby rozpoznać wielokolumnowy PK bez błędu podzapytania i móc przekazać użytkownikowi nazwę tabeli oraz kolumn. Nie rozstrzygamy tu konkretnego SQL ani nie zmieniamy logiki autonumeracji dla pojedynczego PK bez testów.

### Punkt walidacji i brak częściowych plików

- `ReverseCreator::GO()` najpierw zbiera definicje tabel, a dopiero później wywołuje `FilesGenerator::GO()`. `ReverseCreator::addTable()` aktualnie pomija tabelę bez PK; użytkownik nie zlecił zmiany zachowania dla **braku** PK, więc nie należy mylić go z żądaniem błędu dla **więcej niż jednej** kolumny PK.
- `FilesGenerator::GO()` wywołuje `init()`, następnie generator DAO, klasy biznesowe i `finish()`. `DAOFileGenerator::GO()` iteruje po tabelach i otwiera pliki DAO w trybie `w` — sprawdzenie dopiero dla każdej kolejnej tabeli mogłoby nadpisać wcześniejsze pliki przed wykryciem błędu. `ClassFileGenerator::GO()` tworzy katalog i brakujące klasy `obj`; `finish()` zapisuje XML projektu.
- `FilesGenerator::init()` może w niektórych ścieżkach błędu `unlink()` istniejący XML. Ponadto `readProject()` może dołączyć tabele z istniejącego XML do projektu. Aby obiecać „nic nie generować” przy wykrytym złożonym PK, projekt powinien najpierw **bez zmiany plików** złożyć pełny model wejścia (również XML), a potem sprawdzić wszystkie tabele przed pierwszym `mkdir`, otwarciem pliku do zapisu, `unlink` lub zapisem XML. Wyjątku walidacji nie wolno połknąć ani potraktować jak powodu do usunięcia XML. Następnie dopiero rozpocząć generowanie.
- Wykorzystanie publicznych `DAOFileGenerator::GO()` / `ClassFileGenerator::GO()` poza `FilesGenerator` również trzeba sprawdzić i zabezpieczyć wspólną walidacją **całego projektu przed pierwszym plikiem**. Walidacja musi działać dla wejścia z reverse engineering oraz XML/API projektu, i dla dostępnych generatorów MySQL/PostgreSQL/Oracle; błąd nie może zostać zastąpiony częściowym sukcesem.
- `Table::getPk()` zapisuje wynik w polu cache, a `addColumn()` nie unieważnia go jawnie. Walidacja musi działać na kompletnym, ostatecznym modelu kolumn; implementacja powinna sprawdzić, czy cache `getPk()` jest aktualny, zamiast zakładać, że wywołanie przed wczytaniem wszystkich kolumn jest bezpieczne.

Wymagany wynik diagnostyczny: wyjątek/niezerowy wynik polecenia z jasnym komunikatem zawierającym nazwę tabeli i kolumn PK, np. „Tabela `x`: złożony klucz główny (`a`, `b`) nie jest obsługiwany; żadne pliki nie zostały wygenerowane”. Komunikat nie powinien ujawniać poświadczeń. Określenie dokładnego typu wyjątku i interfejsu CLI należy do projektu.

### Wpływ na generator i cache

Po pełnej walidacji generator może zakładać jeden PK dla generowanych tabel i uprościć kod specyficzny dla wielu części PK. Należy zachować obsługę nadawanego przez aplikację i autonumerowanego pojedynczego PK, `get($id)`, `getForUpdate($id)`, `getOriginalId*()`, niezmienności PK po odczycie oraz centralnego cache. Każde uproszczenie trzeba sprawdzić z różnymi typami PK; PHP i MySQL mogą inaczej porównywać tekstowe wartości przy różnych collations.

Klucz obcy z wieloma kolumnami jest osobnym zagadnieniem od PK tabeli; nie usuwać go tylko dlatego, że usunięto złożony PK. Trzeba zweryfikować, które warianty generator rzeczywiście obsługuje, w tym sytuację gdy cel FK ma pojedynczy PK, a odwołanie dotyczy innego wielokolumnowego klucza unikalnego. Nie deklarować poprawności wszystkich FK bez testów. Jeżeli którakolwiek tabela przeznaczona do generacji ma złożony PK, całe uruchomienie zatrzymuje się przed modyfikacją plików, niezależnie od relacji.

### Testy akceptacyjne

1. Projekt z kilkoma tabelami, gdzie pierwsze mają pojedynczy PK, a późniejsza ma dwie lub więcej kolumn PK: czytelny błąd z tabelą/kolumnami; **żaden** wcześniej istniejący DAO, `obj`, XML ani katalog wyjściowy nie jest zmieniony/utworzony. Wykonać także z pustym katalogiem i z istniejącymi plikami, porównując zawartość, nie tylko liczbę plików.
2. Ten sam przypadek przez reverse MySQL, bezpośrednio przez `FilesGenerator`, przez publiczne generatory DAO/obj oraz przez XML/API, w różnych kolejnościach tabel; żadna ścieżka nie omija walidacji ani nie połyka błędu. Sprawdzić metadane bez błędu MySQL 1242 oraz pełne nazwy kolumn PK.
3. Pojedynczy PK liczbowy, tekstowy, autonumerowany i nadawany przez aplikację: generacja i istniejące CRUD/cache działają; tabela bez PK zachowuje dotychczasowe zachowanie reverse, o ile nie zostanie osobno zmienione.
4. Wielokolumnowy FK bez wielokolumnowego PK w generowanym modelu: przypadek faktycznie wspierany przed zmianą nie zostaje bez potrzeby odrzucony; osobno sprawdzić poprawność jego mapowania. Nie mylić FK, indeksu UNIQUE i PK.
5. Istniejący XML z błędnym PK, uszkodzony XML, błąd odczytu oraz wcześniej wywołane `getPk()` przed dodaniem kolumn: żaden błąd walidacji nie usuwa lub nie nadpisuje istniejących danych użytkownika.

Poza bezpośrednim testem podzapytania 1242 powyższe testy nie były uruchomione. Nie zmieniono kodu generatora.

## 58. Wykrywanie złożonego PK podczas odczytu schematu

Użytkownik słusznie zauważył, że reverse engineering zbiera model schematu przed generowaniem plików. `ReverseCreator::GO()` pobiera listę tabel, następnie dla każdej wywołuje `addTable()`, które m.in. pobiera PK przez `getPrimaryKeys()` i dodaje definicję tabeli do projektu; dopiero po zakończeniu pętli następuje `save()` → `FilesGenerator::GO()`. Na etapie `getPrimaryKeys()` znana jest liczba i nazwy kolumn PK, więc można wykryć `count($pk) > 1` i przerwać, zanim zacznie się generowanie plików.

Nie jest konieczne odczytanie całego schematu, aby wykryć pierwszy złożony PK: można zakończyć analizę już przy jego znalezieniu. Jeżeli chcemy wypisać wszystkie nieobsługiwane tabele w jednym komunikacie, trzeba kontynuować odczyt metadanych i zebrać błędy przed generowaniem; to wybór diagnostyki, nie warunek atomowości plików.

Należy uwzględnić dwa szczegóły:

1. W MySQL `getTables()` wykonywane **przed pętlą** zawiera podzapytanie skalarne, które dla dwóch kolumn PK w teście zwróciło błąd 1242 (sekcja 57). Trzeba dostosować ten odczyt, aby kod w ogóle dotarł do świadomej walidacji `getPrimaryKeys()` i pokazał nazwę tabeli/kolumn. Samo sprawdzenie w `addTable()` bez tego nie wystarczy.
2. `FilesGenerator` można używać także z modelem z XML lub zbudowanym programowo, bez reverse engineeringu. Ponadto `FilesGenerator::init()` może dołączyć tabele z XML. Dlatego dodatkowa wspólna walidacja **pełnego ostatecznego modelu przed jakąkolwiek modyfikacją plików** jest potrzebna również dla alternatywnych wejść. Trzeba uniknąć istniejącej ścieżki `init()` usuwającej XML przy błędzie; pełny model wejścia należy złożyć przez odczyt bez efektów ubocznych przed walidacją i zapisem.

Rekomendowana architektura: wczesny, zrozumiały błąd przy odczycie metadanych reverse oraz wspólna końcowa walidacja projektu przed rozpoczęciem generowania niezależnie od sposobu utworzenia modelu. Jest to jedna reguła użyta na dwóch granicach wejścia, nie wymóg wprowadzania dwóch różnych semantyk.

## 59. Doprecyzowanie trybu `FOR UPDATE` i migracji prototypu

Użytkownik zaakceptował sposób walidacji jednokolumnowego PK z sekcji 58: wczesne wykrycie w reverse engineering oraz wspólna walidacja ostatecznego modelu przed jakąkolwiek modyfikacją plików. Kod generatora nie został zmieniony.

### Dwa oddzielne miejsca konfiguracji

Uzgodniona metoda statyczna DAO ma przyjmować `bool $forUpdate = false`. Ten argument mówi materializatorowi, jak potraktować **już pobrany wiersz**; sam nie wykonuje SQL i nie tworzy blokady. Wywołanie z jednym argumentem nadal oznacza domyślnie zwykłą materializację.

`Collection` potrzebuje ustalić, jaką wartość przekazać tej metodzie dla swoich wierszy. Użytkownik zaakceptował przejściową obsługę starego kodu ustawiającego `forUpdate` na prototypie, jako deprecated. Kluczowe jest odróżnienie **trybu niepodanego** od **jawnego false**; oba mogłyby inaczej wyglądać, gdy prototyp ma `true`.

### Proponowane pierwszeństwo i przykładowe API

Jako wariant do przeglądu można dodać do `Collection` opcjonalny trzeci argument `?bool $forUpdate = null`. To nie zmienia uzgodnionego typu `bool $forUpdate = false` w samej statycznej metodzie DAO: `null` jest jedynie przejściowym sygnałem konstruktora, że trybu nie podano.

| Wywołanie kolekcji | Stan prototypu | Tryb przekazywany do DAO | Interpretacja |
| --- | --- | --- | --- |
| `new Collection($db, $prototype, true)` | dowolny | true | jawny tryb FOR UPDATE |
| `new Collection($db, $prototype, false)` | dowolny | false | jawny zwykły tryb; nie nadpisywać go historycznym stanem prototypu |
| `new Collection($db, $prototype)` | true | true | przejściowy sposób deprecated |
| `new Collection($db, $prototype)` | false albo brak dostępnego sposobu odczytu | false | zwykła materializacja; nie zakładać blokady |

Argument `null` przekazany jawnie oznaczałby to samo co niepodany; jeśli takie zachowanie zostanie uzgodnione, powinno być udokumentowane. Wygenerowane metody kolekcji powinny od razu przekazywać jawny bool wynikający z tej samej decyzji co SQL i nie polegać na deprecated prototypie. Przykład to propozycja, nie zaimplementowana sygnatura.

Tryb należałoby ustalić raz przy tworzeniu kolekcji: późniejsza modyfikacja prototypu nie zmieni zapytania już wykonanego przez `query()` i nie powinna nagle zmieniać interpretacji jego kolejnych wierszy. To założenie należy przetestować także po ponownym `rewind()`, kiedy SQL jest wykonywany kolejny raz. Opcjonalny argument musi zostać sprawdzony z istniejącymi podklasami `Collection`, użyciem argumentów nazwanych oraz wspieranymi wersjami PHP.

### Jak odczytać historyczny tryb

Aktualny generator tworzy `protected bool $forUpdate` i publiczne `isForUpdate(): bool`; generowana metoda ustawia pole na prototypie. `Collection` nie ma dostępu do chronionego pola. Wariant przejściowy może korzystać z uzgodnionego publicznego dostępu istniejącego przegenerowanego DAO, ale trzeba uważać na znaczenie `isForUpdate()`: dla czystego prototypu ustawionego **przed** wykonaniem SQL wyraża ono zamiar, a nie samo w sobie rzeczywistą blokadę konkretnego rekordu.

Ponieważ obowiązkowa regeneracja obejmuje generowane DAO, generator może zagwarantować potrzebny sposób dostępu. Natomiast istniejący interfejs `DAO` nie wymaga `isForUpdate()`, a ręczne implementacje i atrapy mogą go nie mieć. Należy jawnie zdefiniować ich obowiązki albo bezpiecznie obsłużyć brak publicznego accessora; samo założenie, że każda klasa implementująca DAO go ma, nie jest dowiedzione. Nie używać refleksji dla odczytu chronionych pól.

### Zgodność i deprecation

- Nowy generator powinien tworzyć jawne `new Collection(..., $forUpdate)` i pozostawić `getByDataSource($db)` ze zwykłym domyślnym `false`; dzięki temu nowe wygenerowane wywołania nie trafiają na ścieżkę deprecated.
- Wcześniejszy ręczny kod tworzący kolekcję z ustawionym prototypem może używać ścieżki przejściowej po regeneracji DAO. Nie obejmuje to jednak ręcznego `Class::getByDataSource($db)` po SELECT FOR UPDATE, gdy nie przekazuje on `true` i nie tworzy kolekcji. Te miejsca wymagają migracji.
- Deprecated oznacza planowane wycofanie, nie konieczność zgłaszania runtime warning przy każdej materializacji. Najpierw dokumentacja i analiza statyczna; ewentualna diagnostyka runtime musi uwzględnić aplikacyjne error handlery i nie drukować danych SQL/parametrów. Decyzja o jej formie pozostaje otwarta.
- Zgodnie z zaakceptowanym prostym wykrywaniem `FOR UPDATE` w sterowniku jawny lub historyczny `true` nadal sam nie stanowi dowodu, że SQL rzeczywiście było blokujące. Generator wiąże bool z SQL, a kod ręczny i granice transakcji pozostają odpowiedzialnością programisty.
- Przy obowiązkowej regeneracji stary wygenerowany DAO + nowy interfejs nie jest wspieranym zestawem. Weryfikacja statycznych wywołań, ręcznych DAO, bibliotek i istniejących klas `obj` jest częścią aktualizacji projektu.

### Testy i otwarte konsekwencje

Sprawdzić całą tabelę pierwszeństwa, przekazanie do statycznej metody i brak dodatkowego SELECT na wiersz. Jawny `false` przy prototypie `true` ma być rozstrzygany zgodnie z ostateczną decyzją, a SQL wygenerowany i parametr materializacji powinny być zgodne. Osobno: zmiana prototypu po utworzeniu kolekcji, brak publicznego accessora, ręczna klasa DAO, deprecated diagnostyka tylko w użytej ścieżce i niegenerowanie ostrzeżeń dla nowego kodu. Rzeczywista blokada: dwa połączenia MySQL, trafienie/brak/pełny cache oraz właściwa transakcja; test flagi nie zastępuje testu blokady.

## 60. Pierwszeństwo trybu i pojedynczy PK w centralnym cache

Użytkownik zaakceptował tabelę z sekcji 59: jawny `false` przekazany kolekcji wygrywa ze stanem prototypu; przy braku jawnego trybu przejściowo dopuszczamy dawny stan prototypu jako deprecated. Szczegóły sygnatur i implementacji pozostają do projektu. Obowiązkowa regeneracja DAO i kontrola jednokolumnowego PK pozostają aktualne.

### Dlaczego pojedynczy PK nadal wymaga ostrożności

Usunięcie obsługi złożonych PK eliminuje kolizję wynikającą ze sklejania **kilku** części znakiem `_`. Nie usuwa różnic między sposobem porównania argumentu w PHP a porównaniem wartości PK przez MySQL. Zbyt agresywna normalizacja klucza może spowodować trafienie w **niewłaściwy obiekt bez zapytania**.

W istniejącym generatorze dla liczbowego PK `get()` sprawdza `is_numeric()`, a generowany setter pola liczbowego używa `intval()`. Nie oznacza to, że wolno bezwarunkowo wykonać `intval()` na argumencie `get()` **przed** sprawdzeniem cache: takie uproszczenie może zmienić semantykę warunku SQL.

### Test MySQL i PHP

W PHP 8.3.38/PDO mysqlnd i MySQL 8.4.11 użyto własnej usuniętej po teście tabeli z `id INT PRIMARY KEY` i rekordem `id=1`. Parametr `:id` wiązano jako `PDO::PARAM_STR`, podobnie jak domyślny typ w obecnym DB. Wynik:

| Argument | `is_numeric()` w PHP | `intval()` | MySQL znalazł PK 1? |
| --- | --- | ---: | --- |
| `'1'` | true | 1 | tak |
| `'01'` | true | 1 | tak |
| `'1.0'` | true | 1 | tak |
| `'1e0'` | true | 1 | tak |
| `'1.5'` | true | 1 | **nie** |

Jeżeli centralny cache miałby już obiekt ID 1 i bezwarunkowo zamienił `'1.5'` na int 1, mógłby go zwrócić mimo że odpowiadający SELECT z tym argumentem w teście nie znalazł wiersza. Test dotyczy konkretnego typu INT i konfiguracji, nie wszystkich typów SQL.

Osobny wcześniejszy test tekstowego PK z `utf8mb4_0900_ai_ci`: zapytania po `'ABC'` i `'abc'` znalazły ten sam rekord zapisany jako `'ABC'`. Ścisły klucz bajtowy PHP potraktuje te argumenty jako różne. Nie da się bezpiecznie przyjąć, że proste `strtolower()` odtwarza wszystkie reguły collation MySQL.

### Warianty projektowe

1. **Agresywna normalizacja wejścia** — więcej trafień, lecz konwersja PHP może zwrócić błędny rekord i inaczej działać niż collation/typ bazy. Nie rekomendować bez dokładnego, udowodnionego odwzorowania semantyki typu.
2. **Konserwatywne klucze i odczyt przy niepewności** — jednoznaczne kodowanie typu/modelu i wartości, z normalizacją tylko tam, gdzie jest bezstratna i sprawdzona. Jeśli reprezentacji argumentu nie można bezpiecznie skojarzyć z wpisem, cache miss i zwykły SELECT. Po odczycie można wykorzystywać wartość rzeczywiście zwróconą z rekordu, a przed dodaniem sprawdzić, czy nie ma już wpisu dla tej reprezentacji. Wariant ogranicza fałszywe trafienia, ale może częściej pytać bazę, np. dla alternatywnej pisowni tego samego tekstowego PK.
3. **Mapowanie aliasów po potwierdzonym SELECT** — po odczycie z bazy pamiętać, że dany argument dopasował konkretny PK. Może zmniejszać ponowne zapytania, ale dodaje osobne wpisy/zużycie pamięci, wymaga ograniczenia ich liczby oraz unieważniania przy DELETE/UPDATE, commit, rollback i zmianach kolacji. Nie jest potrzebne jako pierwszy krok.

Rekomendacja wstępna: wariant 2 — bezpieczeństwo trafienia ma pierwszeństwo, a niepewny argument prowadzi do odczytu bazy. Cache miss dla innej reprezentacji **nie oznacza**, że rekord nie istnieje. Nie obiecywać całkowitego braku dodatkowych SELECT przy dowolnym sposobie zapisania równoważnego PK. Należy też sprawdzić duże liczby poza zakresem PHP int, obecne typowanie generowanego DAO, string `'0'`, zera wiodące i tryby PDO.

### Tożsamość modelu a podklasy

Centralny klucz musi oprócz PK rozróżniać co najmniej model oraz ustalony kontekst danych/połączenia; w przeciwnym razie identyczny PK dwóch tabel może dać błędny obiekt. Trzeba określić zachowanie podklas tego samego DAO i typu zwracanego `static`: wpis jednej klasy biznesowej nie może zostać zwrócony jako niezgodny typ innej. Możliwe jest osobne indeksowanie konkretnych klas albo kontrola zgodności i ostrożny miss; każde rozwiązanie musi uwzględnić, że unieważnienie po UPDATE/DELETE dotyczy wszystkich istotnych wariantów danej encji. To kwestia do testów i projektu, nie twierdzenie o tym, że jedna konfiguracja klas występuje we wszystkich aplikacjach.

### Testy

- Powtórzyć powyższy test z rzeczywistym nowym cache i wygenerowanym DAO: PK 1 w cache, `get('1.5')` nie może zwrócić obiektu 1, jeśli bazowy SELECT nie pasuje; porównać `get(1)`, `'1'`, `'01'`, `'1.0'`, `'1e0'` i `getByDataSource()`.
- Tekstowy PK przy collation niewrażliwej na wielkość liter, dokładny i alternatywny zapis, litery akcentowane/zera wiodące według schematu; sprawdzić liczbę SELECT i unieważnienie bez zakładania, że PHP sam odwzoruje collation.
- Dwie tabele z tym samym PK, klasy potomne, aktualizacja/usunięcie przez różne instancje, limity 100/10 000 i wyłączony cache; porównać PHP typ zwracany i wpisy po commit/rollback.
- Zakres liczbowy i błąd niepoprawnego argumentu, w tym obecne typy generatora i brak cichej utraty precyzji. Testy są oddzielne od usuniętej obsługi złożonego PK.

## 61. Doprecyzowanie: `isset($encja[$id])` i cache po INSERT

Użytkownik słusznie zwrócił uwagę, że przy materializacji `getByDataSource()` ID pochodzi z wiersza bazy, oraz wskazał nową zasadę: **po INSERT nie aktualizujemy cache nowym obiektem**. Należy odróżnić ten kierunek od obecnego generatora: w analizowanym kodzie `create()` po udanym INSERT wywołuje `updateFactoryIndex()` i dodaje obiekt do `self::$instance`. Nowa decyzja oznacza zmianę tego zachowania. Wcześniejsza propozycja dodawania obiektu po INSERT z sekcji 33 jest nieaktualna.

### Rzeczywisty odczyt z wiersza a argument `get($id)`

Dla materializacji wiersza podstawowe użycie `$encja[$db->f('id')]` jest proste i nie wymaga wymyślonej konwersji `intval()` przed lookupiem. Poprzedni przykład `intval('1.5')` z sekcji 60 był **zagrożeniem hipotetycznego projektu agresywnej normalizacji**, nie wykrytym dowodem, że istniejący kod rzeczywiście wykonuje takie `intval()` przed lookupiem cache. To rozróżnienie jest ważne.

Natomiast `get($id)` otrzymuje wartość od wywołującego i obecny generator sprawdza `self::$instance[$id]` **zanim** wykona SELECT. Przy cache miss zapisuje `new static($id)` pod kluczem z argumentu, mimo że obiekt może zawierać PK w reprezentacji zwróconej i znormalizowanej po odczycie bazy. Dane z bazy nie zmieniają faktu, że argument do pierwszego `isset()` pochodzi z kodu aplikacji.

### Test prostego `isset` i MySQL INT

Na PHP 8.3.38/PDO mysqlnd i MySQL 8.4.11 użyto własnej tabeli `id INT PRIMARY KEY` z rekordem ID 1. Do tablicy PHP dodano ten ID pobrany z bazy, następnie sprawdzono surowe `isset($cache[$id])` i wynik SELECT z argumentem przekazanym jako `PDO::PARAM_STR`. Tabelę usunięto po teście.

| Argument do `get` | Typ PHP | Prosty cache hit | MySQL znalazł ID 1 |
| --- | --- | --- | --- |
| `1` | int | tak | tak |
| `'1'` | string | tak | tak |
| `'01'` | string | nie | tak |
| `'1.5'` | string | nie | nie |
| `1.5` | float | tak | nie |

Ostatni wiersz wynika z konwersji klucza tablicy PHP `1.5` do int 1; w PHP 8.3 taka utrata precyzji może generować deprecation, którego testowa próba nie wypisywała. Obecny wygenerowany `get()` dla liczbowego PK nie ma ścisłego typu argumentu i używa `is_numeric()`, które akceptuje 1.5; zatem ta różnica jest możliwa w obecnej ścieżce, choć ułamek nie jest poprawnym ID całkowitym w przyjętym sposobie użycia. Nie należy twierdzić, że zwykłe `isset()` samo wykonuje hipotetyczną konwersję stringa `'1.5'` z poprzedniego przykładu: w teście **nie** trafia on w cache.

Przy prawidłowych i konsekwentnie typowanych ID z bazy prosty `isset()` jest właściwym i wystarczająco prostym punktem wyjścia. Reprezentacja `'01'` daje bezpieczny cache miss i ewentualny dodatkowy SELECT, nie fałszywy trafiony rekord. To samo może dotyczyć tekstowego PK o innej pisowni przy case-insensitive collation; użytkownik nie wymaga dodatkowego mechanizmu aliasów. Pseudonormalizacja wielu reprezentacji i osobne aliasy nie są konieczne do podstawowego projektu.

### Ochrona i propozycja bez nadmiernej komplikacji

Wygenerowane DAO powinno wiedzieć, czy jego pojedynczy PK jest całkowity, tekstowy itd. Dla całkowitego PK trzeba doprecyzować, jakie argumenty `get()` są dopuszczalne. Nie rekomenduję automatycznego rzutowania ułamkowego `float` przed `isset()`. Można go odrzucić z czytelnym błędem albo ominąć cache i zachować dotychczasowe sprawdzanie w bazie; to osobna decyzja o kompatybilności. Przy ścisłym API wymagającym poprawnego całkowitego ID problem nie występuje dla takiego wywołania. Tekstowe PK nie należy na siłę zamieniać na liczby ani małe litery w celu zwiększenia trafień.

Nie zakładać, że PDO zawsze zwraca identyczny typ PHP dla każdego typu SQL/ustawienia sterownika; uwzględnić typy pól generatora w testach. Dodatkowe rozwiązania dla nietypowych wariantów identyfikatorów nie powinny przesłaniać prostego cache `$model[$id]` w normalnym scenariuszu.

### INSERT i nieaktualny starszy wpis

Nowa zasada: po INSERT nie dodawać nowego obiektu do cache ani nie odświeżać jego wpisu wartościami obiektu; następny `get(id)` przy braku wpisu odczytuje bazę. Rozróżnić to od **unieważnienia** niepewnego starego wpisu, zgodnie z ogólną zasadą użytkownika o ostrożnym czyszczeniu cache. Przykład brzegowy: inny proces usunął rekord, stara kopia pozostała w lokalnym cache, a INSERT ponownie użył tego samego PK. Jeżeli framework potrafi wykryć istniejący wpis tego PK po udanym INSERT, pozostawienie go mogłoby zwrócić starą kopię. Rekomendacja do sprawdzenia: w takim przypadku usunąć stary wpis, ale **nie dodawać** nowego obiektu. Nie jest to propozycja aktualizowania cache po INSERT; ewentualne unieważnienie wielu aliasów/collation wymagałoby dalszej decyzji i nie musi prowadzić do systemu aliasów.

Przy tworzeniu obiektu z autonumerowanym PK generator nadal ma ustawić ID po INSERT oraz zaktualizować migawkę `getOriginalId*()` zgodnie z wcześniejszymi ustaleniami; to stan obiektu, nie zapis do centralnego cache. Rollback czyści centralny cache, a stare referencje pozostają w pamięci.

### Testy projektowe

- Odzwierciedlić tabelę powyżej z nowym `DaoCache` i generowanym DAO. Dla niecałkowitego float nie dopuścić niezauważonego zwrotu obiektu 1, jeżeli zostanie przyjęta walidacja/bypass; osobno testy legalnych int i stringów zgodnie z wybranym kontraktem.
- Bezwarunkowo sprawdzić, że nowy obiekt po INSERT nie jest dodawany ani podstawiany pod wpis cache; następny `get(id)` wykonuje SELECT przy braku wpisu. Test dla ID z aplikacji i autonumerowanego oraz `getOriginalId*()`.
- Istniejący stary wpis, zewnętrzne usunięcie i ponowny INSERT tego samego PK: zachowanie ewentualnego selektywnego unieważnienia, brak aktualizacji cache nowym obiektem, prawdziwy MySQL w oddzielnych sesjach.
- Typy wyników PDO, tekstowe PK i collation; sprawdzić brak błędnych trafień i zaakceptować ewentualne bezpieczne cache miss. Bez nieuzgodnionego globalnego normalizowania.

## 62. Decyzja o `isset()` i konsekwencje braku cache po INSERT

Użytkownik zaakceptował prosty lookup `isset($encja[$id])` i brak dodawania obiektu do cache po INSERT. Argumenty takie jak `'01'` lub ułamkowe `1.4` w sytuacji oczekiwania całkowitego ID są błędem logicznym programisty. Nie wprowadzamy z tego powodu mechanizmu aliasów, dodatkowej normalizacji ID ani obowiązkowej walidacji tych przykładów. Wnioski o potencjalnym zachowaniu PHP/MySQL z sekcji 61 pozostają wyjaśnieniem, nie dodatkowym wymaganiem zabezpieczeń.

Po udanym INSERT nowy obiekt uzyskuje wygenerowany ID, jeśli tabela ma autonumerację, oraz nowy punkt odniesienia `getOriginal*()` według uzgodnionych zasad. **Nie jest dopisywany do centralnego cache.** Wygenerowane obecnie `create()` wywołuje `updateFactoryIndex()`, więc generator będzie wymagał zmiany; nie osiąga się tego samą zmianą `Collection`. Nie rozstrzygamy tą decyzją osobno zalecanego usuwania niepewnego starego wpisu cache przy ponownym użyciu istniejącego PK; dodanie nowego obiektu a usunięcie niepewnego wpisu to różne operacje. Zasada ogólna użytkownika pozostaje: przy wątpliwościach czyścić cache stosownie do zakresu.

### Ponowny odczyt po INSERT

W normalnym przypadku pustego wpisu dla ID, jeśli w tej samej transakcji programista zapisze nowy obiekt `$a` i następnie wywoła `get($id)` lub `getForUpdate($id)`, nie będzie on odnaleziony w cache po samym INSERT. Konieczny jest SELECT; wynikiem może być nowy obiekt `$b`, różny od `$a`. Po zwykłym cache miss nowy obiekt może być dodany przez **odczyt** do cache, o ile limity i tryb na to pozwalają; to nie jest dodanie przez INSERT.

Jeżeli `$a` po INSERT dostanie nowy setter, ale nie zostanie ponownie zapisany, dane SQL przy późniejszym odczycie `$b` nie zawierają tej zmiany. `$a` pozostaje w pamięci z własną wartością; w uzgodnionym modelu programista odpowiada za niezależne instancje. Nie należy po cichu kopiować lokalnych setterów `$a` do `$b` ani zapewniać `$a === $b` tylko dlatego, że mają to samo PK.

### Sprawdzenie blokad na rzeczywistej bazie

Na MySQL 8.4.11, PHP 8.3.38/PDO, użyto dwóch niezależnych połączeń i własnej tabeli InnoDB z autonumerowanym PK. Sesja A w transakcji wykonała INSERT, otrzymała ID i poprawnie odczytała własny wiersz przez `SELECT ... FOR UPDATE`. Sesja B przed commitem A próbowała `SELECT ... FOR UPDATE` tego ID i po ustawionym limicie oczekiwania otrzymała MySQL 1205. Po commicie A kolejne blokujące SELECT B zwróciło wiersz. Sesję B wycofano, a tabelę usunięto w `finally`.

To test zachowania bazy dla tego konkretnego INSERT/SELECT, nie test nowego generatora, centralnego cache ani pełnego cyklu `getOriginal*()`. W szczególności nie dowodzi, że znacznik `forUpdate` na świeżo wstawionym obiekcie jest automatycznie ustawiony przez obecny framework.

### Otwarte pytanie: ponowny zapis tej samej instancji po INSERT

Obecne wygenerowane `create()` oznacza obiekt jako `readed`, natomiast `forUpdate` domyślnie pozostaje `false`. Kolejne `save()` tej samej instancji wykonuje więc `update()`, który obecnie loguje `SaveWithoutLock` przy `forUpdate=false`, ale nie odmawia zapisu. Brak wpisu po INSERT nie zmienia automatycznie tego pola. W przypadku INSERT w aktywnej transakcji baza może utrzymywać odpowiednią blokadę zapisu, co pokazuje test wyżej; nie jest to jednak to samo co wykonanie jawnego `SELECT FOR UPDATE`, ani gwarancja dla starej instancji po commit.

Możliwe kierunki: (A) wymagać pobrania istniejącego już rekordu przez `getForUpdate()` przed kolejną modyfikacją, co przy braku wpisu daje zwykle drugą instancję; (B) dopuścić ponowne zapisywanie obiektu utworzonego w tej samej aktywnej transakcji i odpowiednio potraktować diagnostykę flagi, przy jasnym ograniczeniu do czasu transakcji; (C) zachować obecne logowanie/wykonanie i nie dodawać nowego rozróżnienia. Wybór wymaga decyzji użytkownika; nie należy dopisywać automatycznego rejestru życia obiektów wbrew wcześniejszej decyzji o odpowiedzialności programisty po commit.

### Testy projektowe

- Nowa klasa DAO: INSERT poprawny, cache nie otrzymuje nowego obiektu; uzyskany ID i oryginał ustawione; następny `get` lub `getForUpdate` wykonuje SQL i może utworzyć inny obiekt.
- Setter na `$a` po zapisie bez kolejnego save, odczyt `$b`, niezależne pola i ewentualne wykonanie kolejnych save — zgodnie z ostatecznym kontraktem i bez ukrytej synchronizacji.
- Dwie sesje dla INSERT przed commit, własnego SELECT FOR UPDATE i konkurencyjnego SELECT FOR UPDATE, commit/rollback; nie przypisywać tej samej flagi po zakończeniu transakcji jako gwarancji.
- Autonumerowane i jawnie nadane pojedyncze PK, nowy rekord z tym samym PK co niepewny wpis w cache, pełny/wyłączony cache; testować chirurgiczne czyszczenie bez dodawania nowej instancji.

## 63. Decyzja: kolejny zapis po INSERT wymaga `getForUpdate()`

Użytkownik wybrał prostą zasadę: jeśli po udanym INSERT potrzebna jest dalsza modyfikacja istniejącego już rekordu, programista ma najpierw wykonać `getForUpdate()`. Nie dodajemy specjalnej obsługi polegającej na traktowaniu świeżo wstawionego obiektu jako automatycznie pobranego do aktualizacji; takie sytuacje są rzadkie.

Przykładowy zamierzony przepływ, przy aktywnej transakcji:

```php
$polisa = PolisaD24::get();
$polisa->setStatusBlik('NOWA')->save(); // INSERT

$polisa = PolisaD24::getForUpdate($polisa->getIdPolisaD24());
$polisa->setStatusBlik('W_TRAKCIE')->save(); // UPDATE
```

Ponieważ INSERT nie dodaje obiektu do cache, `getForUpdate()` przy braku wcześniejszego wpisu wykona SELECT i może zwrócić **inną instancję**. Inne zmienne zachowujące obiekt przed przypisaniem nadal wskazują poprzedni obiekt. Ewentualnych setterów wykonanych na nim po INSERT, a przed odczytem `getForUpdate()`, nie należy oczekiwać w wyniku nowego SELECT, dopóki nie zostały zapisane. Zasada dotyczy kolejnych zmian istniejącego rekordu; wypełnienie nowego obiektu przed pierwszym INSERT jest oczywiście dopuszczalne.

Użytkownik nie zlecił w tej decyzji dodatkowego mechanizmu wymuszania zapisu wyjątkiem. Obecny wygenerowany `update()` przy braku flagi loguje `SaveWithoutLock`, ale nie odmawia zapisu; ewentualne zaostrzenie egzekwowania jest osobną zmianą zachowania do uzgodnienia. Opcjonalna kontrola wykonania SQL `FOR UPDATE` bez aktywnej transakcji pozostaje niezależnym mechanizmem, początkowo domyślnie wyłączonym.

Testy: INSERT z autonumeracją i bez, brak wpisu cache; `getForUpdate()` w tej samej transakcji faktycznie wykonuje SQL i ustawia dane/oryginały nowo odczytanej instancji; drugi save używa tej instancji. Sprawdzić również odniesienia do poprzedniego obiektu i brak przeniesienia niezapisanych zmian, pełny/wyłączony cache, commit/rollback oraz dwa połączenia MySQL. Nie zakładać, że test bez bazy potwierdza blokadę.

## 64. Pomiar kosztu wartości oryginalnych w PHP

### Cel i ograniczenia

Użytkownik wybrał domyślnie włączone `getOriginal*()`. Wykonano izolowany pomiar PHP, aby porównać możliwe reprezentacje migawki i wpływ zachowywania obiektów. Nie zmieniono kodu projektu. To **nie jest pomiar wygenerowanego DAO, PDO, MySQL ani gotowej implementacji `getOriginal*()`**.

Warunki: kontener PHP 8.3.38, Xdebug wyłączony, osobny proces dla każdego wariantu, 100 000 syntetycznych obiektów, każdy z całkowitym ID i własnym tekstem długości ok. 241–245 bajtów. Warianty:

1. `base`: tylko ID i bieżący tekst, bez oryginałów.
2. `fields`: dodatkowe prywatne pola ID i tekstu oryginalnego; początkowo oba teksty wskazują tę samą wartość PHP.
3. `map`: oryginalne ID i tekst w osobnej tablicy asocjacyjnej każdego obiektu.

Scenariusz `retain` zachowuje wszystkie obiekty w tablicy aplikacji, następnie zmienia tekst w każdym. Scenariusz `stream` tworzy 100 000 obiektów, ale zachowuje tylko pierwsze 100, a potem zmienia tekst w tych zachowanych. Ten drugi wariant jedynie modeluje retencję 100 obiektów, **nie implementuje** ani nie testuje centralnego cache. Wartości są pojedynczym pomiarem, nie porównaniem statystycznym.

### Wyniki `memory_get_usage(false)`

| Zatrzymane obiekty | Reprezentacja | Po utworzeniu | Po zmianie zatrzymanych tekstów |
| ---: | --- | ---: | ---: |
| 100 000 | bez oryginałów | 43 546 840 B | 43 547 216 B |
| 100 000 | prywatne pola oryginalne | 46 746 840 B | 78 747 216 B |
| 100 000 | tablica oryginałów na obiekt | 82 746 840 B | 114 747 216 B |
| 100 | bez oryginałów | 447 744 B | 448 120 B |
| 100 | prywatne pola oryginalne | 450 944 B | 483 320 B |
| 100 | tablica oryginałów na obiekt | 486 944 B | 519 320 B |

W procesach zatrzymujących 100 000 obiektów po utworzeniu wariant prywatnych pól zużył o około 3,2 MB pamięci PHP więcej od wariantu bez oryginałów, a tablica o około 39,2 MB więcej. Po zmianie wszystkich tekstów warianty z migawką musiały zachować wcześniejsze wartości, więc w tym teście ich pamięć dodatkowo wzrosła o około 32 MB. To zachowanie zgodne z mechaniką współdzielenia i kopiowania wartości PHP; dokładna skala zależy od danych i sposobu zapisu.

RSS po utworzeniu wyniósł odpowiednio 66 240, 69 504 i 104 832 KiB dla trzech scenariuszy `retain`. Pomiar PHP i RSS nie są tym samym; nie należy ich sumować. Różnice przy 100 zachowanych obiektach były małe w tym przykładzie, ale wynik nie obejmuje bufora PDO ani innych struktur aplikacji.

### Konsekwencje dla projektu

- Warto rozważyć **generowane prywatne pola wartości oryginalnych** i prywatne `setOriginal*()` zamiast osobnej tablicy asocjacyjnej dla każdego DAO. Pasuje to do zaakceptowanego publicznego `getOriginal*()` i w tym syntetycznym teście wymagało mniej pamięci. Nie przesądza to finalnej implementacji bez testu rzeczywistej liczby pól DAO, BLOB/JSON, dziedziczenia i kolizji nazw.
- Przy domyślnym limicie 100 obiektów na encję sam cache nie musi zatrzymać wszystkich obiektów przetworzonego zbioru. Jeśli jednak aplikacja je zbiera, np. przez `toArray()` lub własną tablicę, ograniczenie cache ich nie zwolni. Niebuforowany PDO również nie zwolni obiektów przechowywanych przez aplikację.
- Jeżeli obiekt jest zmieniany, zachowanie starej wartości jest właśnie celem `getOriginal*()` i ma koszt; nie należy obiecywać stałego lub zerowego narzutu pamięci.
- `INSERT` aktualizuje oryginalne wartości w obiekcie według ustalonego kontraktu, ale nie dodaje go do cache. Po udanym UPDATE nowe oryginały mogą pozwolić PHP zwolnić poprzednią wartość, o ile nie jest ona trzymana gdzie indziej; zachowanie trzeba zmierzyć po rzeczywistej implementacji.

### Kolejne testy

Po uzgodnieniu projektu porównać wygenerowane DAO z rzeczywistą liczbą pól, różnymi rozmiarami JSON/BLOB, aktualizacją oryginałów po save, cache domyślnym/wyłączonym oraz PDO buforowanym/niebuforowanym. Osobno zmierzyć obiekty zatrzymane przez aplikację i uwzględnić pamięć procesu, nie tylko PHP. Test nie jest podstawą do zmiany decyzji o domyślnym włączeniu `getOriginal*()`.

## 65. Decyzja: prywatne pola oryginalne w DAO

Użytkownik zaakceptował przechowywanie wartości oryginalnych w prywatnych polach generowanego obiektu. Pozostają wcześniejsze ustalenia: publiczne `getOriginal*()`, prywatne `setOriginal*()`, domyślne włączenie, brak generowanych `is*Dirty()`/`getChanges()`, `null` przed pierwszym zapisem nowego obiektu i nowy punkt odniesienia po udanym zapisie.

### Typ i cykl życia pola

Generator ma dostęp do typu PHP każdej kolumny. Rekomendowany kierunek to pole prywatne dopuszczające `null`, ponieważ `getOriginal*()` nowego obiektu zwraca `null` również przed nadaniem wartości. Nazwa pola wewnętrznego nie jest częścią publicznego API; nie musi dokładnie odpowiadać nazwie metody `getOriginal*()`. Własności `getOriginal*()` są publiczne, prywatne `setOriginal*()` służą wyłącznie generowanej klasie DAO.

Punkty aktualizacji do zaprojektowania:

1. Po **pełnym udanym** mapowaniu wiersza — zapamiętać wartości bieżących pól po normalizacji; w tym również wartości ustawione przez nadpisane settery klas biznesowych. Samo wywołanie zwykłego settera przez aplikację nie zmienia oryginału.
2. Po udanym `create()` — najpierw ustawić znany ID z autonumeracji, następnie zapisać nowe wartości oryginalne; nie dodawać obiektu do cache.
3. Po udanym `update()` — przestawić oryginały na stan DAO przyjęty jako zapisany. Przy nieudanym lub niepewnym zapisie nie ogłaszać sukcesu i nie traktować poprzednich wartości jako wiarygodnie zapisanych. Przy późniejszym rollbacku istniejący obiekt PHP nie jest przywracany; zgodnie z uzgodnieniem dane należy ponownie odczytać.
4. Przy ponownym `getForUpdate()` tego samego obiektu w prawidłowej transakcji, jeśli jego wpis pozostał w cache i nie wykonujemy ponownej hydratacji, **nie resetować** oryginałów ani bieżących zmian. Przy pierwszym odświeżeniu po zwykłym odczycie oryginały zostają zastąpione wraz z danymi.

Właściwe miejsce powiązania z istniejącymi klasami biznesowymi to wygenerowane ścieżki DAO `setAllFromDB()`, `create()` i `update()`, ale ręcznie nadpisane metody lub własny SQL mogą je ominąć i wymagają przeglądu. Po INSERT i UPDATE wartość po stronie serwera może być inna przez trigger, default lub konwersję; bez dodatkowego SELECT migawka jest stanem DAO/przekazanym do zapisu, nie weryfikacją stanu serwera.

### Gettery i settery klas potomnych

`setAllFromDB()` wywołuje settery dynamicznie; Nagare ma nadpisania setterów bez `parent::set...`. Migawka zapisana po całej hydratacji ma uwzględniać końcową wartość pola, a nie wartość wejściową przed tymi setterami. Wygenerowany `update()` przekazuje parametry przez `getX()`. W szukanym fragmencie `Nagare/src/obj` nie znaleziono nadpisania zwykłych getterów kolumn, ale nie jest to dowód dla innych projektów; getter w potomku może zwracać przekształconą wartość lub mieć skutki uboczne.

Trzeba zdecydować i przetestować, czy oryginał porównywany przez aplikację z publicznym `getX()` jest zapamiętywany z tego gettera, czy z właściwości pola. Rekomendacja: dla udanego zapisu opierać się na tych samych wartościach, które faktycznie zostały przekazane jako parametry SQL, bez niepotrzebnego drugiego wywołania potencjalnie nadpisanego gettera; wartości niewysyłane do SQL i wygenerowany ID wymagają osobnego potraktowania. Przy odczycie zapewnić spójność z udokumentowanym znaczeniem `getX()` i oryginału. To cel projektowy do sprawdzenia dla nadpisań, nie przesądzenie szczegółowego kodu.

### Ryzyko kolizji nazw

Użytkownik świadomie zaakceptował możliwe kolizje publicznych nazw `getOriginal*()` i ich wykrywanie podczas analizy statycznej. Istnieje również konkretny przypadek **wewnątrz samego wygenerowanego DAO**: jeśli tabela zawiera `status` oraz `original_status`, wygenerowany zwykły getter `getOriginalStatus()` dla drugiej kolumny może kolidować z nowym getterem oryginału dla pierwszej. Analogicznie `setOriginalStatus()` może kolidować z istniejącym setterem kolumny `original_status`. Jeżeli wewnętrzną właściwość nazwiemy po prostu `$originalStatus`, może ona kolidować z istniejącą właściwością tej kolumny.

W niezależnych syntetycznych próbach PHP 8.3.38 zadeklarowanie w tej samej klasie dwóch metod `getOriginalStatus()` spowodowało fatal error `Cannot redeclare`, a zadeklarowanie jednocześnie `protected` i `private` właściwości `$originalStatus` — `Cannot redeclare` właściwości. To nie jest test pełnej generacji konkretnej tabeli; wynika jednak bezpośrednio z zasad nazewnictwa i potwierdzonych prób PHP.

Rekomendacja dla **prywatnych pól**: wybrać wewnętrzny schemat nazw, który unika kolizji z właściwościami modelu, i sprawdzić wynik z faktycznymi nazwami modelu; sam prefiks nie daje matematycznej gwarancji, jeśli model może go zawierać. Dla uzgodnionych publicznych `getOriginal*()` oraz prywatnych `setOriginal*()` kolizji istniejących nazw nie da się zawsze rozwiązać samym prefiksem pól bez zmiany API — powinna zostać wykryta analizą statyczną/testem ładowania, zgodnie z akceptacją użytkownika. Można dodatkowo rozważyć komunikat generatora przed zapisem, ale nie ustalono tego jako nowego obowiązkowego ograniczenia takiego jak złożony PK.

### Testy projektowe

- Nowy DAO: oryginały null, poprawne typy i PK nadany/autonumerowany; INSERT nie zapisuje obiektu w cache; po udanym zapisie oryginały odpowiadają przyjętemu stanowi.
- Hydratacja, nadpisany setter, wyjątek w połowie mapowania, prywatne oryginały przed/po błędzie; inne referencje do odświeżanego obiektu mogą nadal ujrzeć częściowo zmieniony stan — samo czyszczenie cache go nie cofa.
- Getter nadpisany w potomku: porównać wartość przekazaną do SQL, wynik `getX()` oraz `getOriginalX()` po odczycie i po zapisie; nie wykonywać niezamierzonych wielokrotnych wywołań gettera.
- Schema z `status` i `original_status`, różnice wielkości liter nazw metod i ręczne klasy potomne; analiza statyczna oraz faktyczne ładowanie przegenerowanych klas. Nie zmieniać cicho nazw publicznego API.
- Pomiar pamięci rzeczywistego DAO z polami prywatnymi dla szerokich wierszy i po zapisie; syntetyczne liczby z sekcji 64 pozostają jedynie wskazówką.

## 66. Akceptacja ryzyka kolizji konwencji nazw

Użytkownik akceptuje ryzyko kolizji nazw generowanych pól i metod oryginalnych wartości z nazwami wynikającymi ze schematu lub kodu aplikacji. Nie dokładamy jako wymagania automatycznego przemianowywania tych elementów ani specjalnej walidacji kolizji w generatorze. Analiza statyczna i test ładowania wygenerowanych klas pozostają zalecanymi sposobami wykrycia problemu w projekcie; w razie kolizji programista rozstrzyga ją w swoim modelu/kodzie. Wyniki syntetycznych prób PHP i przykłady z sekcji 65 pozostają dokumentacją ryzyka, nie nowym ograniczeniem generatora.

Ta decyzja nie zmienia odrębnego, bezwzględnego wymagania walidacji złożonego PK **przed jakimikolwiek zmianami plików**. API wartości oryginalnych pozostaje zgodne z ustaleniem: prywatne pola oraz `setOriginal*()`, publiczne `getOriginal*()`, bez `is*Dirty()` i `getChanges()`.


## 67. Przegląd stanu analizy — tematy pozostałe do omówienia

Dokument zapisuje kolejne tury, dlatego wcześniejsze pytania i rekomendacje nie zawsze są aktualne. Poniższe zestawienie uwzględnia późniejsze decyzje i nie stanowi zgody na implementację. Kolejność oznacza proponowany priorytet rozmowy.

### Decyzje warte omówienia przed implementacją

1. **Zapis bez `getForUpdate()`.** Ustalona konwencja wymaga odczytu do modyfikacji przez `getForUpdate()`, również po INSERT. Obecny generator przy UPDATE bez flagi loguje `SaveWithoutLock`, ale nie blokuje zapisu. Nie ustalono, czy zachować to zachowanie dla kompatybilności, czy wymuszać wyjątek, ewentualnie wprowadzić kontrolę jako opcję. Jest to niezależne od uzgodnionej opcjonalnej kontroli SQL `FOR UPDATE` bez transakcji.
2. **Znaczenie `getOriginal*()` przy nadpisanych getterach i wartościach zmienionych przez bazę.** Uzgodniono migawkę po odczycie i udanym zapisie oraz brak dodatkowego odczytu na każdy rekord. Nie ma jeszcze pełnego kontraktu dla gettera, który zwraca wartość przekształconą względem pola, oraz dla triggerów i wartości wyliczanych przez serwer: bez ponownego SELECT oryginał po zapisie nie musi być faktyczną aktualną wartością w bazie. Rekomendacja: jawnie traktować go jako ostatni znany stan odczytany lub przekazany do zapisu, doprecyzowując sposób porównania z `get*()` na przykładzie.
3. **Zmniejszenie niezerowego limitu cache w trakcie requestu.** Przy osiągnięciu limitu nowe wpisy nie są dodawane, a ustawienie zera wyłącza cache i czyści go. Nie uzgodniono przypadku, w którym nowy dodatni limit jest mniejszy niż liczba już zapisanych obiektów: zachować je i wstrzymać nowe wpisy, czy usunąć wpisy. Rekomendacja do rozmowy: wyczyścić cache przy takim zmniejszeniu, zgodnie z zasadą ostrożnego czyszczenia; oznacza to utratę tożsamości przy następnych pobraniach. Oddzielnie wybrać zapis wartości bez limitu (`null` lub `-1`).
4. **Odświeżanie obiektu po błędzie podczas pierwszego `FOR UPDATE`.** Odświeżanie tej samej instancji jest zaakceptowane, ale setter nadpisany w klasie aplikacji może zgłosić wyjątek po zmianie części pól. Usunięcie wpisu z cache nie przywraca poprzedniego stanu zmiennej `$a`; blokada SQL pozostaje do końca transakcji. Trzeba ustalić, czy wystarczy wyczyścić cache, zgłosić wyjątek i pozostawić obsługę obiektu oraz rollback programiście, czy wymagamy bardziej kosztownej ochrony przed częściowym odświeżeniem. Nie obiecywać pełnej atomowości bez sprawdzenia skutków setterów aplikacji.
5. **Kontrakt publicznego `getRowAffected()` i migracja ręcznego SQL.** Dla generowanego UPDATE/DELETE uzgodniono kontrolę dokładnie jednego dopasowanego wiersza, a dla UPDATE również sukces przy niezmienionych danych. Usunięcie obecnego maskowania zera oraz `MYSQL_ATTR_FOUND_ROWS` zmieniają jednak obserwowane wyniki także w ręcznym kodzie i bibliotekach. Trzeba potwierdzić docelowy publiczny kontrakt, szczególnie bezpośrednie `getRowAffected()` dla SELECT niebuforowanego, i zakres przeglądu aplikacji. `count()` kolekcji w tym trybie pozostaje zawsze `-1`.
6. **Granice centralnego cache dla klas i połączeń.** Trzeba doprecyzować identyfikację encji oraz sytuację różnych klas potomnych lub różnych konfiguracji bazy w jednym procesie, aby cache nie zwrócił obiektu niewłaściwego typu ani danych z innego kontekstu. To nie jest dodanie obsługi równoległych transakcji. Najpierw należy zweryfikować rzeczywiste możliwości i użycie frameworka, a dopiero później proponować zakres obsługi.

### Szczegóły do rozstrzygnięcia w projekcie technicznym

- Nazwy i dokładne sygnatury konfiguracji cache, buforowania, timeoutu oraz kontroli transakcji; przykłady w dokumencie nie są zatwierdzonym API. Dla przejściowego prototypu trzeba określić sposób oznaczenia deprecation oraz zachowanie ręcznych DAO bez publicznego `isForUpdate()`.
- Przy udanym INSERT z PK, dla którego istnieje stary wpis cache, rekomendowane jest unieważnienie starego wpisu bez dodawania nowej instancji. Trzeba sprawdzić tę sytuację i unieważnianie po UPDATE/DELETE dla faktycznych klas.
- Domknięcie kontraktu obsługi aktywnego strumienia, ponownego `rewind()`, ręcznych wywołań `nextRecord()` oraz zmiany parametrów zapytania. Decyzja o błędzie silnika przy niedokończonym wyniku niebuforowanym pozostaje aktualna; nie oznacza automatycznego zamknięcia wyniku.
- Szczegóły generatora: weryfikacja całego końcowego modelu przed jakąkolwiek modyfikacją plików przy złożonym PK, w tym ścieżek odczytu XML i błędów; migracja ręcznych wywołań materializacji i klas biznesowych. Nazwy kolidujące z `getOriginal*()` są ryzykiem zaakceptowanym przez użytkownika, nie nową wymaganą walidacją generatora.

### Nie są ponownie otwartymi pytaniami

Uzgodniono PDO i obowiązkową regenerację DAO przy aktualizacji, odświeżenie danych istniejącego wpisu przy pierwszym `FOR UPDATE`, zachowanie instancji przy kolejnym trafieniu w cache, czyszczenie cache po commit i rollback oraz odpowiedzialność programisty za stare referencje i kolekcje po zakończeniu transakcji. Uzgodniono też limity startowe 100 na encję i 10 000 globalnie, brak dodawania po INSERT, proste `isset`, pierwsze `foreach` bez ponownego SQL, kolejne `rewind()` z SQL, domyślne buforowanie, `count() = -1` bez buforowania, sesyjny opcjonalny timeout i pragmatyczne wykrywanie `FOR UPDATE`. Szczegóły podlegają nadal weryfikacji technicznej, ale decyzji tych nie należy przedstawiać jako nierozstrzygniętych tylko dlatego, że występują w starszych sekcjach.

### Weryfikacja po uzgodnieniu projektu

Przygotować testy wygenerowanych DAO i zachowania aplikacji, w tym rzeczywiste dwie sesje MySQL dla blokad, odświeżania, commit/rollback i timeoutu; testy SQL i liczby wierszy UPDATE/DELETE; wielokrotnej i częściowej iteracji; limitów i wyłączenia cache; oryginalnych wartości oraz rzeczywistego zużycia pamięci z buforowaniem i bez. Atrapy nie zastępują testów transakcyjnych. Dotychczasowe pomiary i POC nie są dowodem poprawności przyszłej implementacji.

## 68. Decyzje o zapisie, migawce, limitach i błędach — doprecyzowanie `getRowAffected()`

Użytkownik podjął następujące decyzje:

1. Zapis istniejącego obiektu bez `FOR UPDATE` domyślnie zachowuje obecne zachowanie — zalogowanie zdarzenia `SaveWithoutLock` i dalsze wykonanie. Dodać dedykowaną opcję zaostrzającą zachowanie do wyjątku. Można rozważyć wspólną konfigurację z opcjonalną kontrolą SQL `FOR UPDATE` bez transakcji, ale to dwie różne kontrole: nie uznawać włączenia jednej za automatyczne włączenie drugiej bez uzgodnienia. Szczegóły miejsca kontroli i tego, czy wyjątek pojawi się przed SQL, wymagają projektu; rekomendacja to przed wykonaniem UPDATE.
2. Po udanym zapisie `getOriginal*()` przyjmuje wartość ustawioną w obiekcie, bez ponownego odczytu bazy. Trigger lub inna modyfikacja po stronie serwera może dać inną wartość; w razie potrzeby programista wykonuje ponowny odczyt. Trzeba doprecyzować technikę dla nadpisanego gettera, aby nie zamienić samowolnie uzgodnionego stanu obiektu na inną wartość.
3. Zmniejszenie dodatniego limitu nie usuwa istniejących wpisów. Limit określa możliwość dodania następnego obiektu: np. po zmianie ze 100 na 20, gdy w cache jest już 60, dotychczasowe 60 nadal można odczytać, lecz nowych wpisów nie dodajemy do czasu, aż stan pozwoli zmieścić się w limicie. Dotyczy to niezależnie limitu encji i globalnego. `null` oznacza brak limitu, a zero wyłączenie cache z czyszczeniem zgodnie z wcześniejszą decyzją. To koryguje rekomendację czyszczenia z sekcji 67.
4. Przy wyjątku podczas odświeżania obiektu, w tym w setterze, programista odpowiada za obsługę wyjątku i dalsze postępowanie z transakcją oraz posiadanymi obiektami. Nie obiecujemy atomowego przywrócenia ich pól. Zgodnie z ogólną zasadą ostrożności rekomendowane jest unieważnienie niepewnego wpisu cache; nie cofa to zmian w już posiadanej referencji ani nie wykonuje rollbacku.
5. Cache nie powinien być dzielony według poziomu dziedziczenia: obiekt encji przechowywany jest pod PK. Jednocześnie generator deklaruje `get(...): static` i tworzy `new static()` przy miss. Jeżeli ten sam PK pobiorą dwie niezgodne klasy potomne, obiekt pierwszej z nich nie spełnia typu `static` drugiej; jego zwrócenie w PHP prowadziłoby do TypeError. Wspólny wpis po PK nie rozwiązuje tego problemu sam. Do omówienia zgodny z intencją wariant: dla niezgodnego typu potraktować wpis jako nieprzydatny, unieważnić go i ponownie odczytać obiekt żądanej klasy; nadal istnieje tylko jeden wpis PK, ale poprzednie referencje pozostają osobne. Klasa bazowa i potomna również wymagają sprawdzenia zgodności w kierunku wywoływanej klasy. Bez potwierdzenia nie przypisywać tej polityki użytkownikowi. Kontekst różnych połączeń pozostaje odrębnym zagadnieniem do sprawdzenia.

### Punkt 5 poprzedniego przeglądu: co zmienia `getRowAffected()`

Obecny sterownik dla poleceń innych niż SELECT zmienia PDO `rowCount() == 0` na `1`. W związku z tym wygenerowane DAO, które sprawdza `== 1`, traktuje również UPDATE/DELETE bez pasującego rekordu jako sukces. To nie jest liczba rzeczywiście zmienionych lub dopasowanych wierszy.

Przykład: tabela zawiera `id=1, status='NOWY'`. Przy uzgodnionym `PDO::MYSQL_ATTR_FOUND_ROWS=true` zwykły `UPDATE ... SET status='NOWY' WHERE id=1` zwraca `1` — rekord pasuje, nawet jeśli dane są identyczne; `UPDATE ... WHERE id=99` zwraca `0`; `DELETE ... WHERE id=99` zwraca `0`. Poprzedni wrapper oba wyniki zero zmieniał na 1. Dane pochodzą z wcześniejszego testu PDO opisanego w sekcjach 30–31; nowego sterownika jeszcze nie ma.

Zmiana widoczna jest również dla aplikacyjnego kodu, który bezpośrednio wywołuje `getRowAffected()`, np. masowego UPDATE. Przy `MYSQL_ATTR_FOUND_ROWS=true` otrzyma liczbę pasujących wierszy, a niekoniecznie liczbę faktycznie zmienionych. W przypadku INSERT IGNORE bez nowego wiersza otrzyma 0 zamiast maskowanego 1. Użytkownik nie korzysta z UPSERT/REPLACE. Opcja PDO `MYSQL_ATTR_FOUND_ROWS` jest niezależna od SQL `SQL_CALC_FOUND_ROWS` i `SELECT FOUND_ROWS()`.

Rekomendacja do uzgodnienia: dla DML zwracać wynik PDO bez zamiany zera, z opisem że dla zwykłego UPDATE przy włączonym `MYSQL_ATTR_FOUND_ROWS` oznacza dopasowane wiersze. Dla SELECT zachować odrębny, dotychczasowy mechanizm liczenia wyników buforowanych; `count()` niebuforowanego wyniku zawsze wynosi -1 zgodnie z decyzją. Kontrakt bezpośredniego `getRowAffected()` dla niebuforowanego SELECT pozostaje do decyzji; prosty spójny wariant to również -1. Inwentaryzacja ręcznego kodu aplikacji i testy po migracji są potrzebne, aby znaleźć zależności od poprzedniego maskowania.

## 69. Decyzje: liczba wierszy i wspólny wpis cache niezależnie od klasy

Użytkownik zaakceptował kontrakt z sekcji 68: `getRowAffected()` zwraca rzeczywisty wynik PDO dla DML bez zamiany zera na jeden; przy `MYSQL_ATTR_FOUND_ROWS=true` zwykły UPDATE zwraca liczbę pasujących wierszy, nawet jeśli ich wartości się nie zmieniły. Bezpośrednie `getRowAffected()` dla niebuforowanego SELECT zwraca `-1`, tak jak uzgodnione `count()` kolekcji. Dla buforowanego SELECT pozostaje istniejący mechanizm liczenia, z uwzględnieniem wcześniejszych ustaleń o `SQL_CALC_FOUND_ROWS`. Włączenie opcji PDO jest zmianą na poziomie połączenia, wymagającą przeglądu ręcznego SQL i testów rzeczywistych zastosowań.

Użytkownik zdecydował, że cache encji i PK nie rozróżnia klas potomnych: istniejący wpis jest zwracany bez warunkowego odczytu ani unieważniania ze względu na klasę. Programista odpowiada za to, na jakich klasach i w jakiej kolejności wykonuje odczyty. Odrzucono więc wariant unieważnienia i ponownego odczytu przy niezgodnej klasie z sekcji 68.

**Ograniczenie PHP:** obecny generator deklaruje `get(...): static`. Przy cache hit PHP nadal sprawdza typ wartości zwracanej: jeżeli obiekt zapisany pod PK nie jest instancją klasy, na której wywołano metodę, ani jej potomka, wywołanie zakończy `TypeError`. Przykładowo po `A::get(1)` wywołanie `B::get(1)` dla niepowiązanych klas potomnych nie może zwrócić obiektu `A` przy sygnaturze `: static`. Bez zmiany sygnatury nie da się jednocześnie zagwarantować bezwarunkowego zwrotu dowolnego obiektu i braku błędu typu. Decyzja użytkownika nie jest zgodą na zmianę sygnatury ani usunięcie typowania; tę konsekwencję trzeba jawnie omówić. Dla zgodnego typu zwracamy istniejący obiekt. Analogiczne sygnatury i materializację należy sprawdzić w generatorze i testach.

Testy: zgodne klasy bazowa/potomna w obu kolejnościach, klasy rodzeństwa z tym samym PK, `get()`, `getForUpdate()` i materializacja kolekcji; potwierdzić zachowanie cache, typy i `TypeError` bez dodatkowego SELECT lub unieważnienia. Osobno pozostaje zweryfikować granicę kontekstu danych różnych połączeń; nie należy utożsamiać jej z klasą potomną.

## 70. Akceptacja `: static` oraz granica cache przy ponownym połączeniu MySQL

Użytkownik zaakceptował pozostawienie deklaracji `: static` i wynikający z niej `TypeError`, jeżeli istniejący wpis cache jest niezgodny z klasą wywołującą. Programista odpowiada za użycie klas. Cache pozostaje wspólny dla encji i PK; nie rozdzielamy go według klasy potomnej ani nie usuwamy wpisu w celu uniknięcia błędu typu. To rozstrzyga pytanie z sekcji 69.

### Co wynika z istniejącego kodu MySQL

Przejrzano `C:\wwwroot\BragaDB\src\mysql\DB.php`, `ConnectionConfigurationSetter.php`, `ConnectionConfiguration.php` oraz generator `DAOFileGenerator.php`. Jest to analiza kodu, bez nowego testu reconnect:

- `mysql\DB` przechowuje uchwyt PDO w statycznym `self::$connectionObject`. Oddzielne `new DB()` w generowanym DAO są oddzielnymi obiektami źródła, ale używają tego wspólnego uchwytu; nie oznaczają niezależnych połączeń ani transakcji.
- `setConnectionConfigration()` jedynie zapisuje konfigurację. Sam nie zamyka ani nie wymienia już istniejącego PDO. Również pola samego obiektu konfiguracji można zmienić setterami, co nie oznacza, że istniejące PDO zmieniło bazę. Twierdzenie, że zmiana konfiguracji od razu przełącza połączenie, byłoby błędne.
- `connect()` tworzy PDO, gdy statyczny uchwyt jest pusty. W istniejącej ścieżce obsługi `server has gone away` poza oznaczoną transakcją kod zeruje uchwyt i ponownie łączy się z aktualną konfiguracją. Jeżeli w międzyczasie konfiguracja została zmieniona, nowy uchwyt może więc wskazywać inną bazę. Ponowne połączenie może nastąpić również do tej samej bazy; nie należy zakładać, że przez ten czas dane pozostają niezmienione.
- Obecny generator `get()` sprawdza cache przed utworzeniem DAO i wykonaniem SELECT. Cache hit sam nie wymusza sprawdzenia żywotności połączenia ani nie uruchamia reconnect. Zatem nie można obiecać wykrycia zerwanego połączenia przy samym odczycie z cache. Przy `getForUpdate()` trafienie w oznaczony jako blokowany obiekt również wymaga szczególnej uwagi: utrata sesji oznacza utratę jej blokad, ale framework może się o niej dowiedzieć dopiero podczas późniejszej operacji SQL.
- Po reconnect obecna metoda `query()` wywołuje rekurencyjnie ponownie `$this->query($sql)`, a następnie w pierwotnym bloku catch nadal wykonuje `throw $this->translateException($e)`. Wskazuje to na możliwy błąd przepływu: ponowione SQL mogło się wykonać, mimo że do wywołującego trafia wyjątek pierwotny. To obserwacja kodu, nie wynik testu ani zgoda na automatyczne ponawianie modyfikujących zapytań. Skutki błędu połączenia po wysłaniu DML mogą być niepewne, więc nie należy w projekcie obiecywać bezpieczeństwa ponawiania bez osobnej analizy.

### Rekomendacja w granicach uzgodnionego projektu

Nie wprowadzać równoległych cache według połączenia ani systemu wielobazowego. Dla aktualnego modelu jednego wspólnego kontekstu MySQL wystarczy indeks encja + PK oraz zachowawcze **globalne unieważnienie cache, gdy framework wykryje utratę/wymianę połączenia lub sam tworzy nowy uchwyt po poprzednim**. Czyszczenie oznacza wyłącznie usunięcie wpisów cache; stare referencje PHP nie są zmieniane i nie odzyskują blokad. Nie identyfikować źródła na podstawie hasła ani nie umieszczać parametrów logowania w kluczach/logach.

Zmiana samego obiektu konfiguracji nie jest dzisiaj równoważna zmianie aktywnego PDO. Należy udokumentować, że konfigurację ustawia się przed rozpoczęciem pracy, a świadome przełączanie istniejącego połączenia nie jest objęte tym projektem. Nie zmieniać po cichu `setConnectionConfigration()` w operację rozłączającą aktywną sesję. Jeśli aplikacja bezpośrednio wykona SQL zmieniający kontekst, np. `USE`, automatyczne wykrycie i obsługa takiej zmiany nie wynikają z tego modelu i wymagają osobnej decyzji; bez niej aplikacja ponosi odpowiedzialność za spójność cache.

`PDO::inTransaction()` opisuje stan dostępnego uchwytu, ale nie jest detektorem żywotności sieci ani sposobem na sprawdzenie blokady przy cache hit bez SQL. Projekt nie wprowadza dodatkowego SQL dla każdego odczytu ani gwarancji wykrywania wszystkich zrywów przed pobraniem z cache. Po wykrytej utracie trzeba też obsłużyć niepewny stan transakcji przez wyjątek; samo czyszczenie nie dowodzi rollbacku lub commitu. Przy reconnect odtworzyć jawnie skonfigurowane opcje sesji zgodnie z osobnymi ustaleniami, uwzględniając błąd ich zastosowania.

### Weryfikacja

Po implementacji: dwa niezależne schematy z tym samym PK i różnymi wartościami; potwierdzić, że zmiana konfiguracji przy istniejącym PDO sama nie przełącza bazy, oraz że po faktycznej wymianie uchwytu poprzedni wpis cache nie wraca. Zasymulować zerwanie sesji poza transakcją i w transakcji, zbadać wyjątki, liczbę wykonań SELECT/DML i stan cache; nie traktować atrapy jako dowodu zachowania połączenia. Osobno sprawdzić, że cache hit bez SQL nie udaje kontroli żywotności. Testy powinny wykorzystywać wydzielone dane i nie zawierać poświadczeń w wynikach.

## 71. Decyzja: zerwanie połączenia przerywa operację bez ponowienia i bez czyszczenia cache

Użytkownik odrzucił rekomendację z sekcji 70 dotyczącą automatycznego czyszczenia cache po wykrytej utracie połączenia. Wybrana zasada: **jeśli framework wykryje zerwanie połączenia podczas pracy, zgłasza dedykowany wyjątek (roboczo `BragaDbConnectionBroken`), nie ponawia zapytania, nie wykonuje automatycznego reconnect i nie czyści cache**. Przechwycenie wyjątku i dalsze działanie to odpowiedzialność programisty. Nazwa i przestrzeń nazw wyjątku są robocze, nie stanowią jeszcze ustalonego API.

### Stan obecny i zakres zmiany

W `C:\wwwroot\BragaDB\src\mysql\DB.php` obsługa w `query()` rzeczywiście próbuje reconnect i ponownego `query($sql)` jedynie wtedy, gdy własna flaga `self::$inTransaction` jest false oraz wyjątek spełnia istniejące sprawdzenie komunikatu `server has gone away`. W transakcji ta ścieżka nie ponawia operacji. Po rekurencyjnym wywołaniu występuje nadal `throw` oryginalnego przetłumaczonego wyjątku, co było wskazanym w sekcji 70 ryzykiem. Przyszła zmiana usuwa automatyczne ponawianie po wykrytym zerwaniu także poza transakcją; nie jest to twierdzenie o obecnym zachowaniu w transakcji.

Przełożenie błędu na dedykowany wyjątek powinno obejmować wykryte zerwanie także podczas pobierania wierszy, dalszego `rewind()`, rozpoczęcia/kończenia transakcji i wykonywania SQL, jeśli te ścieżki mogą go zgłosić. Obsługiwać kody i informacje PDO/MySQL odpowiednie dla dostępnego sterownika, zachowywać pierwotny wyjątek jako przyczynę i nie ujawniać poświadczeń. Zakres kodów wymaga potwierdzenia testami na obsługiwanych wersjach; sam ogólny SQLSTATE `HY000` nie dowodzi zerwania. Nie mapować na zerwanie każdego timeoutu blokady, deadlocka, błędu składni lub błędu aktywnego strumienia.

Zerwanie może wystąpić po wysłaniu SQL, a przed otrzymaniem odpowiedzi. Wynik UPDATE, INSERT lub COMMIT bywa wtedy niepewny: wyjątek nie dowodzi ani wykonania, ani niewykonania operacji. Zakończenie połączenia zwykle skutkuje zwolnieniem jego blokad przez serwer, lecz moment wykrycia i stan transakcji nie mogą być ustalane wyłącznie na podstawie lokalnego cache. `PDO::inTransaction()` nie jest testem żywotności sieci. Żaden wcześniej posiadany DAO nie zyskuje automatycznej pewności co do danych ani blokady.

Uzgodnione czyszczenie cache po **poprawnie zakończonym** commit/rollback nadal obowiązuje. Wyjątek spowodowany zerwaniem nie jest potwierdzeniem zakończenia i sam w sobie nie czyści cache ani nie wykonuje rollbacku; starsze rekomendacje czyszczenia przy niepewnym końcu transakcji z sekcji 53 i 70 należy w tym przypadku uznać za zastąpione obecną decyzją. Ponieważ cache hit może nie wykonywać SQL, przechwycenie wyjątku i dalsze odczyty mogą zwracać dotychczasowe obiekty; to konsekwencja przyjętej odpowiedzialności programisty. Czy samo późniejsze jawne wywołanie commit/rollback jest możliwe, zależy od stanu PDO i nie jest gwarantowane.

Od zerwania istniejącego połączenia należy odróżnić obecne maksymalnie trzy próby w `connect()` przy **pierwszym nawiązywaniu połączenia**, gdy uchwyt jeszcze nie powstał. Decyzja użytkownika dotyczy zerwania połączenia podczas pracy; nie przesądzamy bez rozmowy, czy zmienić również próby początkowego łączenia. Nie wprowadzamy przy tym odrębnego automatycznego mechanizmu przywracania sesji po zerwaniu.

### Weryfikacja po implementacji

- Na rzeczywistym MySQL przerwać sesję podczas pracy poza transakcją i w transakcji: dedykowany wyjątek, zachowana przyczyna, brak drugiego wykonania SQL i automatycznego reconnect, brak czyszczenia wpisów cache.
- Osobno sprawdzić błąd podczas wykonywania, pobierania wyniku, ponownego `rewind()` oraz commit/rollback, z uwzględnieniem ograniczeń odtwarzalności błędu.
- Zweryfikować timeout blokady, deadlock, błąd składni i niebuforowany otwarty wynik, aby nie zostały błędnie zakwalifikowane jako zerwanie.
- Sprawdzić niepewny wynik zapisu i brak podwójnej operacji; test nie może zakładać, że wyjątek dowodzi niewykonania SQL. W testach nie umieszczać poświadczeń w logach.

## 72. Decyzja: jedna próba początkowego połączenia

Użytkownik zdecydował usunąć również obecne ponawianie w `mysql\DB::connect()` przy początkowym nawiązywaniu połączenia. Docelowo pojedyncze wywołanie wykonuje jedną próbę; w przypadku niepowodzenia zgłasza błąd bez dwóch kolejnych prób i bez opóźnień `sleep(1)` pomiędzy nimi. Dotyczy to kodu przyszłej implementacji: na razie nie zmieniono frameworka.

To uzupełnia decyzję z sekcji 71 o braku automatycznego reconnect i ponawiania SQL po zerwaniu istniejącej sesji. Pojedyncza próba nie oznacza natychmiastowej odpowiedzi: czas nawiązania połączenia nadal może zależeć od timeoutów sterownika, systemu i sieci. Osobne ustawianie takich timeoutów użytkownik nie zlecił.

Należy rozróżnić błąd początkowego połączenia, kiedy sesja nie powstała, od zerwania istniejącej sesji z potencjalnie niepewnym wynikiem operacji. Dokładna struktura wyjątków i to, czy oba przypadki mają wspólną klasę bazową, pozostają szczegółem projektu; w obu należy zachować pierwotny wyjątek i nie ujawniać poświadczeń. Żadne ponowienie nie może nastąpić niejawnie w warstwie frameworka.

Testy po implementacji: niedostępny serwer i błędne dane dostępowe powodują po jednej próbie czytelny błąd bez sztucznego opóźnienia; oddzielnie zerwanie istniejącej sesji nie wywołuje nowego połączenia ani ponowienia SQL i nie czyści cache. Nie zakładać sztywnej granicy czasu sieciowego ani nie logować hasła.

## 73. Status analizy systemowej i przejście do projektu

Analiza systemowa jest zakończona **na poziomie potrzebnym do rozpoczęcia projektu zmian**: rozpoznano obecne mechanizmy, przeprowadzono opisane w dokumencie wybrane próby PDO/MySQL i pomiary, ustalono główne zachowania, ograniczenia i świadomie zaakceptowane ryzyka. Dokument jest zapisem chronologicznym; aktualne decyzje mają pierwszeństwo przed wcześniejszymi propozycjami. Nie oznacza to, że każdy przypadek został przetestowany ani że istnieje już zatwierdzony projekt techniczny lub implementacja.

Kolejny etap to projekt do przeglądu, nadal bez zmian kodu. Powinien zebrać w jednym miejscu: kontrakty i konfigurację centralnego cache; przepływy get/getForUpdate, zapisów, transakcji i oryginalnych wartości; zachowanie Collection i PDO MySQL; brak ponowień połączenia; zmiany i walidację generatora; przejściową zgodność prototypu; wpływ na aplikacje i obowiązkową regenerację; zestaw testów jednostkowych i integracyjnych MySQL, w tym blokad na dwóch połączeniach i pomiarów pamięci. Trzeba podać konkretne sygnatury i odpowiedzialności elementów jako propozycje, nie przedstawiać ich jako uprzednio zaakceptowanych.

Do dopracowania w projekcie pozostają m.in. nadpisane gettery i semantyka oryginałów, dokładny sposób wskazania encji przy wspólnym cache bez podziału według podklas, obsługa wyjątków połączenia i ich klasyfikacja, granice rzeczywistych połączeń oraz sekwencja i zgodność migracji. Jeśli szczegóły projektu ujawnią konflikt z decyzją lub nowe ryzyko, należy przedstawić je użytkownikowi do rozstrzygnięcia. Wybrane wcześniejsze testy nie zastępują przyszłych testów pełnej implementacji i rzeczywistych transakcji.

Przejście do opracowania projektu nie jest zgodą na implementację. Przed zmianami w kodzie wymagany jest przegląd i uzgodnienie projektu z użytkownikiem.
