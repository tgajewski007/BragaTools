# Prefiksy wyjątków Braga

Kod ma postać `BR:XXXYY` w komunikacie i `XXXYY` w kodzie wyjątku. Prefiks `XXX` jest przypisany klasie, a `YY` wskazuje błąd w tej klasie. Przy dodawaniu nowych wyjątków należy zachować niepowtarzalność prefiksu klasy w ramach frameworka.

| Zakres | Pakiet |
| --- | --- |
| 100–199 | braga/db |
| 200–399 | braga/tools |
| 400–499 | braga/dao-generator |
| 500–699 | braga/widgets |

Zajęte prefiksy: `100` mysql\DB, `101` pgsql\DB, `102` DaoCache, `103` ArrayToDBBridge, `104` CollectionDB, `105` oracle\DB; `201` BaseRestController, `202` RestClient, `203` RestController, `204` Controler, `205` CookieManager, `206` EmailAddress, `207` RequestUrl, `208` Rrso, `209` UploadFileManager, `210` UploadFileManagerAjax, `211` Jwk, `212` OAuth2PublicKey, `213` OAuth2Token, `214` Security; `400` ConfigReader, `401` ReverseCreator, `402` Table, `403` FilesGenerator.

Prefiksy `404` i `405` oznaczają odpowiednio zapis plików DAO/klas oraz głównego pliku przez generator.

Generowane DAO aplikacji używają prefiksu projektu `ZZ:` z dwóch liter i dwukropka, na przykład `BP:`. Każda tabela w modelu ma prefiks `ZZ:XXX`, na przykład `BP:101`, z niepowtarzalnym trzycyfrowym numerem w danym projekcie. W pełnym komunikacie, np. `BP:10105 ...`, końcowe dwie cyfry oznaczają błąd, a `getCode()` zwraca `10105`. Generator weryfikuje konfigurację przed zapisem plików; istniejące konfiguracje z innym formatem wymagają poprawy w `dbConfig.json` i XML modelu. Reverse zachowuje dotychczasowe przydzielanie numerów tabel od 101. Oryginalny `PDOException` może być przekazany dalej zgodnie z kontraktem sterownika.
