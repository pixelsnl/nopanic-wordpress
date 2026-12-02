# NoPanic voor WordPress

## Waarom

NoPanic ontvangt fouten van Laravel apps (`nopanic/laravel`) en straks van elke PHP app (`nopanic/php`). Pixels werkt zelf alleen met Laravel. WordPress is er voor het grote publiek: het is het grootste PHP platform, en daarmee de grootste markt voor NoPanic buiten Laravel. Een plugin die op wordpress.org staat, maakt NoPanic bereikbaar voor elke WordPress site: zonder Composer, met een instellingenscherm. Sites die met Composer werken (Bedrock) moeten dezelfde plugin net zo makkelijk kunnen gebruiken.

De plugin bouwt op `nopanic/php` en voegt alleen WordPress kennis toe.

## Doelen

* Een plugin `nopanic` in `pixelsnl/nopanic-wordpress` die te publiceren is op wordpress.org en via wpackagist (`wpackagist-plugin/nopanic`) in Bedrock te installeren is. Het is één build die beide kanalen bedient.
* Werkt op PHP 7.4 en hoger en WordPress 6.4 en hoger *(WordPress versie: eigen keuze)*.
* Meldt niet afgevangen exceptions, PHP errors en fatale fouten van de site aan NoPanic, met WordPress context.
* Instellingen staan in een eigen scherm onder Instellingen → NoPanic. Constanten in `wp-config.php` (of Bedrock's `.env`) gaan voor.
* Een optionele must-use loader laat de plugin vóór alle andere plugins starten.
* WP-CLI: `wp nopanic test` en `wp nopanic deploy`.

## Niet in scope

* **Security monitoring van WordPress core, plugins en thema's.** Dit is het tweede project. Het vraagt een nieuwe databron op de server, zoals Wordfence Intelligence.
* **Scheduled task monitoring van WP-Cron.**
* **Een aparte `nopanic/wordpress` op Packagist** waarin `nopanic/php` een gewone dependency is. Komt pas als er vraag naar is.
* **De installatie-instructie voor WordPress op nopanic.app.** Die komt nadat de plugin op wordpress.org staat, samen met taak 4 van het serverplan voor `nopanic/php`.
* **Het publiceren op wordpress.org** (aanvraag, review, SVN). Dat doet de eigenaar. De plugin levert een zip en een `readme.txt` die klaar zijn voor de review.

## Anti-doelen

* **De site breken of merkbaar vertragen.** Dezelfde regels als `nopanic/php`: nooit een exception naar de site gooien, geen PHP warnings, geen ander gedrag dan melden.
* **Botsen met andere plugins.** Twee plugins die elk een andere versie van `NoPanic\Client` meeleveren, mogen elkaar niet raken. Daarom krijgt de meegeleverde client een eigen namespace.
* **Iets versturen zonder dat de beheerder het heeft ingesteld.** Zonder key verstuurt de plugin niets. Dit is ook een eis van wordpress.org voor externe diensten.
* **WordPress' eigen fatal error afhandeling (recovery mode) vervangen of breken.**

## Approaches

### Vroeg genoeg starten

1. **Een plugin met een optionele must-use loader** (gekozen).
   * Een knop op het instellingenscherm zet een klein loaderbestand in `wp-content/mu-plugins`. Die loader start de plugin vóór alle andere plugins.
   * Zonder de knop start de plugin gewoon tijdens het laden van de plugins.
   * Bij deactiveren en verwijderen haalt de plugin de loader weg.
   * Query Monitor doet dit net zo met zijn `db.php`.
2. **Alleen een gewone plugin.** Eenvoudig, maar je mist fouten in eerder geladen plugins en in mu-plugins.
3. **Een `fatal-error-handler.php` drop-in.** Vangt alleen fatals op en botst met andere drop-ins. Afgevallen.

### PHP 7.4

1. **Rector bij de build** (gekozen).
   * De plugincode wordt met de hand in PHP 7.4 syntax geschreven.
   * Alleen de meegeleverde `nopanic/php` wordt tijdens de build met Rector omgezet naar 7.4, na het prefixen met Strauss.
   * `nopanic/php` zelf blijft PHP 8.2.
2. **PHP 8.2 als minimum.** Eenvoudiger, maar veel WordPress sites kunnen de plugin dan niet installeren.
3. **Een handmatige 7.4 fork van de client.** Dubbel onderhoud. Afgevallen.

## Ontwerp

### Pakket en structuur

* **Naam en identiteit:**
  * Slug `nopanic`, hoofdbestand `nopanic.php`, text domain `nopanic`.
  * Licentie GPL-2.0-or-later, zoals wordpress.org vereist. `nopanic/php` is MIT, en dat is compatibel.
  * Namespace `NoPanic\WordPress\` op `src/`.
  * De meegeleverde client staat in `vendor-prefixed/` onder het voorvoegsel `Pixels\`, dus `Pixels\NoPanic\Client\`, zoals de eigenaar koos. Strauss is alleen de tool die dat voorvoegsel tijdens de build toevoegt.
* **Composer bij het ontwikkelen:**
  * `nopanic/php` staat in `require`.
  * Tot het pakket op Packagist staat, komt het uit een VCS repository die naar `pixelsnl/nopanic-php-client` wijst.
  * Strauss, Rector, de test tools en PHPCS met de WordPress Coding Standards staan in `require-dev`.
* **Wat er in de zip zit:**
  * `nopanic.php`, `src/`, `vendor-prefixed/`, `assets/` (als nodig), `languages/`, `readme.txt`, `uninstall.php` en een eigen kleine autoloader.
  * Geen `vendor/`, tests of docs.

### Build

`composer build` (of een script in `bin/`) doet deze stappen, en een GitHub Action draait ze bij een tag:

1. `composer install --no-dev` in een schone map.
2. Strauss prefixt `nopanic/php` naar `vendor-prefixed/`.
3. Rector met de downgrade set naar PHP 7.4 draait op `vendor-prefixed/`.
4. `php -l` op PHP 7.4 over alle bestanden in de zip.
5. Het bouwt de zip `nopanic-{versie}.zip`.

Deployen naar de SVN van wordpress.org (bijvoorbeeld met `10up/action-wordpress-plugin-deploy`) staat klaar maar staat uit, tot de eigenaar de plugin heeft aangevraagd en de secrets heeft gezet.

### Starten

* `nopanic.php` en de must-use loader roepen allebei `NoPanic\WordPress\Plugin::boot()` aan. `boot()` werkt maar één keer per request.
* **Wat `boot()` doet:**
  1. Leest de instellingen.
  2. Doet niets zonder key.
  3. Maakt een `Client` uit de meegeleverde client.
  4. Registreert de WordPress context provider en de detector voor applicatieframes.
  5. Registreert de PHP handlers met `ErrorHandlers::register($client)`.
* **Fatale fouten en recovery mode:**
  * WordPress registreert zijn eigen fatal error handler eerder, in `wp-settings.php`, dus die draait eerst.
  * Het standaard foutscherm roept `wp_die()` aan met `'exit' => false`. Dan draait de shutdown functie van de client daarna gewoon.
  * Maar het proces kan ook eindigen, en dan draait PHP daarna geen shutdown functies meer. Dat gebeurt bij een eigen `wp_die` handler die `exit` negeert, een `php-error.php` drop-in of de redirect van recovery mode. Zonder extra werk missen we dan de fatal, en ook meldingen die eerder in die request zijn uitgesteld.
  * Echte fatals bereiken het filter `wp_should_handle_php_error` niet. Voor `E_ERROR`, `E_PARSE`, `E_USER_ERROR`, `E_COMPILE_ERROR` en `E_RECOVERABLE_ERROR` beslist WordPress zelf. Het filter draait alleen voor de andere types.
  * Daarom haakt de plugin in op het filter `wp_php_error_message`. Dat roept WordPress aan voor elke fout die het afhandelt, vlak voor `wp_die()`. Het filter `wp_should_handle_php_error` blijft ook ingehaakt, voor de andere types.
  * In beide filters roept de plugin een nieuw publiek punt van de client aan, `ErrorHandlers::handleFatal(array $error)`. Dat meldt de fatal direct, verstuurt de uitgestelde meldingen en onthoudt dat deze fatal gemeld is. De gewone shutdown functie meldt hem daardoor niet nog eens, als WordPress niet stopt.
  * Beide filters geven hun invoer ongewijzigd terug. Recovery mode en het "kritieke fout" scherm werken dus zoals altijd.
  * Niet gedekt, omdat WordPress daar geen filter aanroept voordat het proces eindigt:
    * een `php-error.php` drop-in die het proces beëindigt;
    * de redirect van recovery mode, die alleen gebeurt als een beheerder al in een recovery sessie zit.
  * `handleFatal` komt in `nopanic/php` zelf, omdat ook andere platform pakketten zo'n eigen fatal handler hebben, zoals Magento. Zie "Wijzigingen in nopanic/php". *(Eigen keuze.)*
* **De must-use loader:**
  * Het bestand heet `wp-content/mu-plugins/nopanic-loader.php`.
  * Het bevat een paar regels die `nopanic.php` laden, maar alleen als de plugin nog bestaat en actief is. Een verwijderde plugin mag de site niet breken.
  * De loader wordt geplaatst via een knop op het instellingenscherm, en weer weggehaald met dezelfde knop, bij deactiveren en in `uninstall.php`.
  * Het schrijven gebeurt met `manage_options`, een nonce en de WordPress Filesystem API.
  * Kan er niet geschreven worden, dan toont het scherm de regels om het bestand zelf te plaatsen. Dat is ook de route voor Bedrock.

### Instellingen

* **Het scherm:** Instellingen → NoPanic, gebouwd met de Settings API. De instellingen staan in één optie, `nopanic_settings`.
* **Velden:**

  | Veld | Standaard | Constante die voorgaat |
  |---|---|---|
  | Projectkey | leeg | `NOPANIC_KEY` |
  | Stage | `wp_get_environment_type()` | `NOPANIC_STAGE` |
  | Omgevingen waarin gemeld wordt | `production`, `staging` | `NOPANIC_ENABLED_ENVIRONMENTS` (komma gescheiden) |
  | E-mail van de gebruiker meesturen | uit | `NOPANIC_SEND_USER_EMAIL` |
  | Request body meesturen | uit | `NOPANIC_SEND_REQUEST_BODY` |
  | PHP warnings melden | aan | `NOPANIC_REPORT_WARNINGS` |

  "PHP warnings melden" staat standaard aan, zoals de eigenaar koos, en volgt dan de standaard `errorLevels` van de client. Uit betekent alleen fatals en niet afgevangen exceptions. Het scherm vertelt erbij dat warnings van plugins van derden meetellen voor het maandquotum. *(Dat er een veld is om ze uit te zetten, is een eigen keuze.)*

  De standaardomgevingen zijn de waarden van `wp_get_environment_type()`.
* **Constanten en omgevingsvariabelen:** de constanten mogen ook als omgevingsvariabele bestaan, zoals de client die al leest. Een constante of variabele wint van de optie. Het veld is dan alleen-lezen en toont de reden. *(Eigen keuze.)*
* **De gebruiker:** altijd met id en rollen. Het e-mailadres gaat alleen mee als de instelling aan staat. *(Eigen keuze: privacy en AVG voor een openbare plugin.)*
* **Knoppen op het scherm:**
  * "Stuur testmelding" laat het HTTP resultaat zien, net als `vendor/bin/nopanic test`.
  * "Vroeger starten" plaatst of verwijdert de must-use loader.
* **Melding bij geen key:** zonder key toont de plugin op het dashboard en de pluginpagina een melding die weg te klikken is. Die linkt naar het instellingenscherm en naar nopanic.app/register.
* **Multisite:** instellingen per site. Voor een heel netwerk raadt de readme de constanten aan. *(Eigen keuze.)*

### Wat er gemeld wordt

* **Metadata van de melding:**
  * `framework` is `wordpress` en `framework_version` is `get_bloginfo('version')`.
  * `notifier` is `nopanic/wordpress {versie} (nopanic/php {versie})`.
  * `application_version` komt uit `NOPANIC_APP_VERSION` als die bestaat.
  * De server labelt dit al als WordPress.
* **Applicatieframes:**
  * `applicationPath` is `ABSPATH`.
  * Een frame is een applicatieframe als het bestand onder `WP_CONTENT_DIR` ligt. Daar horen `plugins`, `themes` en `mu-plugins` bij.
  * Uitzonderingen zijn de plugin zelf (`.../plugins/nopanic/`) en `vendor/` mappen.
  * Core (`wp-includes`, `wp-admin`) is geen applicatie.
  * Dit gaat via `Client::applicationFrames()`.
* **Context provider `wordpress`:**
  * versie, multisite, locale, `wp_get_environment_type()`;
  * het actieve thema en het parent thema, met naam en versie;
  * de actieve plugins als `slug@versie`, maximaal 100;
  * `WP_DEBUG`.
* **Gebruiker:** zie Instellingen.
* **Entry point:** het type plus een identifier.

  | Type | Identifier |
  |---|---|
  | `web` | het pad, zoals de client het al normaliseert |
  | `admin` | `$pagenow` plus `page=` |
  | `rest` | methode en route, bijvoorbeeld `GET /wp/v2/posts/(?P<id>[\d]+)` |
  | `ajax` | de `action` |
  | `cron` | de hook die draait |
  | `cli` | het WP-CLI commando |

  De server toont onbekende types als ruwe tekst. Labels op de server zijn een kleine vervolgtaak.
* **Hooks voor ontwikkelaars:**
  * filter `nopanic_before_send(array $payload): ?array`;
  * filter `nopanic_context(array $groups): array`;
  * functie `nopanic_report(Throwable $e): void`, die niets doet als de plugin niet actief is.

  Dit is de WordPress manier, zodat thema's niet de geprefixte namespace hoeven te kennen. *(Eigen keuze.)*
* **Store voor throttling:** de standaard van de client (APCu, dan een bestand in de temp map, dan geheugen). WordPress transients zijn niet beschikbaar bij heel vroege fouten. *(Eigen keuze.)*

### Wijzigingen in nopanic/php

Die maken deel uit van dit werk, in de repo `pixelsnl/nopanic-php-client`, op een eigen branch vanaf de dan geldende basis. *(Eigen keuze.)*

* **`ErrorHandlers::handleFatal(array $error): void`.** Neemt de array van `error_get_last()`. Meldt de fatal direct, met dezelfde memory-limit verhoging en dezelfde dedupe als `handleShutdown`. Verstuurt daarna de uitgestelde meldingen. Een latere `handleShutdown` voor dezelfde fout meldt niets meer. Gooit nooit een exception.
* **Optie `clientVersion` in `Config` (`?string`).** Als die gezet is, gebruikt `ReportFactory` hem in plaats van `InstalledVersions`. In de zip bestaat `InstalledVersions` niet, en in Bedrock kent die de geprefixte kopie niet.
  * De build zet de versie van `nopanic/php` uit `composer.lock` als constante in de plugin, en de plugin geeft die door.
  * Zo klopt `nopanic/wordpress {versie} (nopanic/php {versie})`.

Volgorde bij een release: eerst `nopanic/php` taggen (doet de eigenaar), dan in de plugin pinnen op die versie. Tot die tag pint de plugin op de branch, alleen bij het ontwikkelen.

### WP-CLI

* `wp nopanic test`: hetzelfde gedrag en dezelfde meldingen als `vendor/bin/nopanic test`.
* `wp nopanic deploy [--version=] [--commit=]`: zelfde gedrag als `vendor/bin/nopanic deploy` (version, dan `NOPANIC_APP_VERSION`, dan git).

### wordpress.org

* `readme.txt` in het formaat van wordpress.org, met:
  * de sectie "External services": wat er naar `ingest.nopanic.app` gaat, wanneer, en links naar de voorwaarden en de privacyverklaring van nopanic.app;
  * installatie via wp-admin en via Bedrock (`composer require wpackagist-plugin/nopanic`), met de constanten.
* Klaar voor de review: escaping, nonces, capability checks en sanitizing volgens de WordPress Coding Standards. De plugin check (`wp plugin check`) mag geen fouten geven.
* De plugin is vertaalbaar met Engelse bronteksten. Vertalingen lopen via translate.wordpress.org.

### Testen

* **Integratietests** met de officiële WordPress test suite (`wp-phpunit`), met PHPUnit en de Yoast polyfills. Ze draaien in CI tegen MySQL.
* **Matrix:** PHP 7.4, 8.2 en 8.4 tegen WordPress 6.4 en de laatste versie. De tests draaien tegen de gebouwde, omgezette `vendor-prefixed/`, zodat de Rector uitvoer echt getest wordt.
* **Wat er getest wordt:**
  * instellingen en constanten;
  * het plaatsen en verwijderen van de must-use loader;
  * de context provider en het entry point per type;
  * de applicatieframes;
  * de testmelding.

  Meldingen gaan naar de lokale testserver van de client (`php -S`) of naar een fake sender.
* **Een smoke test van de zip:** installeren in een schone WordPress (wp-env of de test suite), een fout veroorzaken en kijken of er precies één melding aankomt.

## Aan de bouwer

* De interne indeling van de classes, de exacte teksten in het scherm, en of de build een Composer script, een shellscript of een PHP script is.
* Het formaat van de knoppen en meldingen, binnen de standaard WordPress admin stijl.
* De volgorde van het werk. Advies: eerst de build pipeline (prefixen en omzetten) met een smoke test, dan boot, context, instellingen, loader, WP-CLI en de readme.
