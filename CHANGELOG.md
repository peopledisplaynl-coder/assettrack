# Changelog

Alle noemenswaardige wijzigingen in AssetTrack. Opmaak volgens
[Keep a Changelog](https://keepachangelog.com/nl/1.1.0/), versies volgens
[Semantic Versioning](https://semver.org/lang/nl/).

## [4.7.0] - 2026-12-26

### Toegevoegd
- **Scannen en labelen** (bij Labels): scan de streepjescode met het serienummer van de fabrikant. AssetTrack zoekt
  het apparaat op, zet het in de gekozen ruimte en print meteen het label. Een deel van het serienummer typen kan
  ook. Staat het apparaat bij een andere locatie, dan kun je het verplaatsen; staat het er nog niet in, dan voeg je
  het toe met het serienummer al ingevuld. Loopt er een inventarisatie, dan telt het apparaat meteen mee.
- **Importeren uit Intune en Google Workspace**: de kolommen worden herkend, net als het scheidingsteken en de
  datumnotaties. Soort en status zijn in één keer voor alle nieuwe apparaten te kiezen. Uitgeschreven Chromebooks
  worden overgeslagen. Merknamen als "Dell Inc." en "LENOVO" worden gelijkgetrokken.
- **Import werkt bestaande apparaten bij**, herkend aan het serienummer: alleen lege velden aanvullen, gegevens
  overnemen of overslaan. Vooraf zie je per apparaat wat er verandert. Een lege cel wist nooit iets.

### Gewijzigd
- Importeren kan nu met 2000 rijen per bestand (was 500).
- Op de labelpagina kun je ook op serienummer zoeken.

## [4.6.0] - 2026-12-25

### Toegevoegd
- **Uitleen**: leen een apparaat uit met inleverdatum, opmerking, voorwaarden en eventueel een
  handtekening op het scherm, en druk het uitleenformulier af. Overzicht van wat uit is, wat te laat is
  en wat is ingeleverd. Status en "In gebruik bij" lopen mee en komen na inname terug. Er is een
  eigen recht "Uitlenen en innemen".
- **Meldingen en reparaties**: meld een defect op de pagina van het apparaat of door het label te
  scannen. Houd bij wie repareert, wat het kost en wat er is gedaan, met de historie per apparaat.
- Melden zonder inloggen (standaard uit): wie het label scant, kan een defect melden zonder gegevens van
  het apparaat te zien. Ook mogelijk: een mail bij elke nieuwe melding.
- Het dashboard en de herinneringsmail tonen openstaande meldingen en apparaten die te laat terug zijn.

### Opgelost
- Inventarisatie: typen en een handscanner werken direct, ook als de camerabibliotheek nog laadt of
  geblokkeerd is. Voorheen kon de eerste scan dan verloren gaan.
- `npm run deploy`: verbreekt de server de verbinding, dan logt het script opnieuw in en gaat het verder.
  Klopt de map niet, dan staat erbij wat er wel in staat.

## [4.5.0] - 2026-12-25

### Toegevoegd
- **Inventarisatie**: start een ronde voor een hele locatie, een ruimte of een soort en scan de labels met
  de camera, een handscanner of door het nummer te typen. Daarna zie je wat gevonden, vermist of
  onverwacht is en wat in een andere ruimte staat; de ruimte is in één keer bij te werken. Met CSV-export,
  afdrukken en opmerkingen. Er is een eigen recht "Inventarisatie uitvoeren".
- Op de detailpagina staat wanneer en waar een apparaat het laatst is geteld.
- **Herinneringen per e-mail** (Instellingen → Herinneringen): aflopende garanties, vervanging, einde van
  automatische updates en lange reparaties, wekelijks of maandelijks. Met ontvangers voor alle locaties
  en per locatie, en een testmail. Hiervoor is een geplande taak bij de hosting nodig (`cron.php`).

## [4.4.0] - 2026-12-25

### Toegevoegd
- Locatierechten van bestaande gebruikers zijn te wijzigen bij **Gebruiker bewerken**.
- CSV-import koppelt bekende kolomnamen vanzelf; "Vervaldatum autoupdate" is ook te importeren.
- Dashboardtegels zijn aanklikbaar en openen de bijbehorende apparaten.
- Filter op merk in de rapporten. De ruimtefilter toont ook ruimtes die alleen bij assets voorkomen.
- Vervangingsdatum (handmatig) staat nu ook in het bewerkscherm.
- Het logboek bevat ook importeren, gebruikers, rechten en het hernoemen van ruimtes, in gewone taal.

### Opgelost
- CSV-import: eigen velden worden opgeslagen; "In reparatie sinds", "Buiten gebruik sinds" en
  Ja/Nee bij Bedrijfskritisch werken; dubbele assetnummers in het bestand worden gemeld; ruimtes
  worden pas aangemaakt bij het echte importeren.
- Dashboard "Vervangen binnen 6 maanden" telt nu alle apparaten die aan vervanging toe zijn. Een
  handmatige vervangingsdatum gaat overal voor aankoopdatum + afschrijvingstermijn.
- Afgevoerde assets tellen niet meer mee bij verlopen garanties en vervanging.
- Ruimte hernoemen past de assets in die ruimte mee aan; dubbele ruimtenamen worden geweigerd.
- Bewerkscherm: na een foutmelding blijft staan wat je had ingevuld, en een ruimte die niet in de
  ruimtelijst staat verdwijnt niet meer bij het opslaan.
- Instellingen, kennisbank en gebruikers passen op een telefoonscherm.
- Zonder internet verschijnt een duidelijke melding. Pagina's met gegevens worden niet meer op het
  apparaat bewaard.
- Merk "Prowse" heet nu "Prowise", ook bij bestaande assets.

### Beveiliging
- Logo's: SVG wordt niet meer geaccepteerd en het bestand wordt echt gecontroleerd.
- Datumfilter van het logboek kan niet meer worden misbruikt voor databaseopdrachten.

## [4.3.2] - 2026-12-25

### Beveiliging
- Gebruikersbeheer volgt nu de locaties: een beheerder kan alleen accounts wijzigen, een nieuw
  wachtwoord geven of (de)activeren als hij op alle locaties van dat account minstens dezelfde
  rechten heeft. Voor de andere accounts is een superadmin nodig. De lijst toont alleen
  accounts die een locatie met de beheerder delen, of nog geen locatie hebben.
- Van gekoppelde assets op een locatie zonder toegang zijn nummer, merk en model niet meer te
  zien, op de detailpagina en bij het bewerken van een kennisbankartikel. De koppeling blijft.
- Asset-soorten (de)activeren of verwijderen en kennisbankcategorieën verwijderen kan niet
  meer via een losse link.

### Gewijzigd
- `npm run deploy` werkt met gewone FTP-accounts (altijd versleuteld met TLS), zoals de losse
  FTP-accounts per site in Plesk. SFTP kan nog met `"protocol": "sftp"`.

### Opgelost
- `npm run deploy -- <doel> --compare`: bestanden die op de server ontbreken, worden bij de
  volgende deploy altijd meegestuurd, ook na een verhuizing naar een andere server.

## [4.3.1] - 2026-12-24
Beveiligingsversie. Bijwerken wordt aangeraden voor iedereen met meerdere locaties of
gebruikers met beperkte rechten.

### Beveiliging
- Locatierechten worden nu op de server gecontroleerd bij elke actie op een asset: bekijken,
  scannen, foto's, bulk bewerken, velden kopiëren, template synchroniseren, koppelen, labels
  en verwijderen. Voorheen kon dit via het assetnummer in het adres ook bij andere locaties.
- "Alleen bekijken" op een locatie geldt nu ook voor toevoegen, importeren en bulkacties.
- Na 10 mislukte inlogpogingen is inloggen op dat account 15 minuten geblokkeerd.
- Deactiveren, een andere rol of een nieuw wachtwoord werkt direct: lopende sessies en
  "30 dagen ingelogd" op andere apparaten vervallen.
- Niemand kan een hogere rol toekennen dan de eigen rol, of zichzelf buitensluiten.
- De rechten "Data exporteren" en "Kennisbank lezen" worden echt gecontroleerd.
- Script-injectie via het adres van een rapport en via opgeslagen links is dichtgezet.
- Sessiecookie met `Secure` en `SameSite`, extra beveiligingsheaders, en geen technische
  databasemelding meer voor bezoekers.

### Opgelost
- Volledige backup: mislukt de database-export, dan volgt een duidelijke melding in plaats van
  een zip met een lege database. De map `migrations/` en `favicon.ico` zitten nu in de backup.
- Bulk bewerken: een ongeldige waarde geeft een melding in plaats van een foutpagina; datums,
  getallen, MAC- en IP-adressen worden gecontroleerd en er wordt niets half opgeslagen.
- Foutpagina op de locatiekeuze als de sessie was verlopen met "30 dagen ingelogd" aan.
- Foto's worden van de server verwijderd als je één asset verwijdert.
- Statuswijziging en verplaatsing in bulk vanuit het overzicht staan nu in het logboek.
- Geen verouderde PHP-functies meer die onder PHP 8.4 en 8.5 meldingen geven.

### Toegevoegd
- `tools/demo/make-sql.php`: de demoschool als SQL-bestand voor een openbare testsite.
- Tests per rol en locatie (`tests/e2e/security.spec.js`).

## [4.3.0] - 2026-10-24
### Toegevoegd
- Nieuwe Nederlandse gebruikershandleiding (`docs/handleiding/`) met 40 schermafbeeldingen
  uit de demo-omgeving, als PDF en Word. Opnieuw te maken met `npm run screenshots` en
  `npm run docs`.
- Templates: knop **+ Nieuw asset** opent het formulier met de gegevens van het template
  (kon voorheen alleen via een handmatige URL).

### Opgelost
- CSV-import: een bestand uit Excel als "CSV UTF-8" (met byte-order mark) gaf de eerste
  kolom de naam `"Assetnummer"` met aanhalingstekens.

### Gewijzigd
- Demo-gegevens realistischer: gespreide aankoopdatums, vervangingsdatums, laatste login;
  de demo-CSV bevat nieuwe serienummers zodat een proefimport slaagt.

## [4.2.1] - 2026-10-24
### Beveiliging
- Deploy-script: het SFTP-wachtwoord werd in Windows PowerShell leesbaar getoond tijdens
  het intypen. Het wachtwoord wordt nu verborgen ingelezen (elke toets als `*`), en zonder
  interactieve terminal vraagt het script er niet om (gebruik dan `AT_DEPLOY_PASSWORD`).

## [4.2.0] - 2026-10-23
Fundament voor verder bouwen. De werking van de app blijft gelijk.

### Toegevoegd
- Automatische database-updates: genummerde migraties in `migrations/` worden bij het
  eerste paginabezoek na een update uitgevoerd (tabel `schema_migrations`). De losse
  `migratie_*.sql`-bestanden zijn vervangen; ze zijn veilig voor databases waarop die
  SQL al met de hand is uitgevoerd.
- Deploy-script `npm run deploy` (SFTP): uploadt alleen gewijzigde bestanden, overschrijft
  nooit `includes/config.php` of `assets/uploads/`, uploadt `install/` nooit naar een
  bestaande server en verwijdert niets. `--compare` vergelijkt elk bestand met de server,
  `--dry-run` en `--stale` om vooraf te controleren.
- `npm run package`: ZIP voor een nieuwe installatie.
- Demomodus met een verzonnen schoolstichting (3 scholen, ±220 apparaten) en een
  verzonnen import-CSV (`tools/demo/`).
- Tests: `php -l` op alle bestanden, PHP-tests (validatie, demo-gegevens, migraties) en
  Playwright end-to-end tests (inloggen, zoeken, asset toevoegen, rapporten, alle
  hoofdpagina's, automatische migratie, telefoonbreedte, nieuwe installatie).
- `CLAUDE.md`, `docs/ARCHITECTURE.md` en dit changelog.

### Gewijzigd
- Versienummer staat op één plek (`includes/version.php`) en wordt gecontroleerd tegen
  `package.json`, README en changelog.

### Beveiliging
- Installatiewizard: `?reinstall=1` kon zonder inloggen `includes/config.php` verwijderen.
  Opnieuw installeren kan nu alleen door `config.php` zelf via FTP te verwijderen, en de
  wizard schakelt zichzelf uit na een geslaagde installatie.

## [4.1.0] - 2026-10-23
### Gewijzigd
- De werkmap `D:\PeopleDisplay_ASSET_install\assettrack` is leidend gemaakt en GitHub is
  daarmee gelijkgetrokken. Op GitHub ontbraken: "30 dagen ingelogd blijven",
  MAC-adres zonder scheidingstekens, ontkoppelknop bij gekoppelde assets, eigen
  PWA-iconen en favicon, organisaties/locaties verwijderen met link naar het
  locatie-overzicht, en bulk bewerken met filter op elk veld, bulk verwijderen en zonder
  limiet van 200.
- Versienummer centraal in `includes/version.php`; werkende `.gitignore`.

### Verwijderd
- Losse hulpbestanden uit de repository (icoon-generatoren, PWA-testpagina's, oude
  migratie-SQL, oude handleiding v3.1) en `demo_import.csv` met gegevens van een echte
  school.

## [4.0] - 2026-09-11
- Rapporten met kolomkeuze, custom-veldfilter en PDF-export; bulk bewerken uitgebreid;
  Mijn profiel; Dymo 11355-labels; centrale versie. Zie de git-historie voor details.
