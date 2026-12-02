# NoPanic voor WordPress Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Een WordPress plugin `nopanic` die fouten van een WordPress site met WordPress context aan NoPanic meldt, op PHP 7.4+, klaar voor wordpress.org en Bedrock.

**Architecture:** De plugin levert `nopanic/php` mee onder het voorvoegsel `Pixels\` (Strauss). Rector zet die kopie bij de build om naar PHP 7.4. De plugin zelf is handgeschreven PHP 7.4: `Plugin::boot()` bouwt een `Client` uit `Settings`, registreert een WordPress context provider en de PHP handlers, en haakt in op WordPress' fatal error handler. Daaromheen zitten een instellingenscherm, een optionele must-use loader en WP-CLI commando's. Taak 1 voegt twee kleine punten toe aan `nopanic/php` zelf.

**Tech Stack:** PHP 7.4 tot 8.5, WordPress 6.4+, Composer, Strauss, Rector (downgrade), PHPUnit 9.6 met `wp-phpunit` en `yoast/phpunit-polyfills`, PHPCS met WordPress Coding Standards, GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-12-02-nopanic-wordpress-design.md` in deze repo. Achtergrond over de client: `README.md` van `/Users/dannydehaan/www/nopanic-php-client`.

**Repos en branches:**
* Taak 1 werkt in `/Users/dannydehaan/www/nopanic-php-client`, op een nieuwe branch `claude/wordpress-support` vanaf `claude/php-client`.
* Taak 2 en verder werken in `/Users/dannydehaan/www/nopanic-wordpress`, op branch `claude/wordpress-plugin`.
* Niets pushen en geen PR's openen.

## Global Constraints

* **Identiteit:**
  * Slug `nopanic`, hoofdbestand `nopanic.php`, text domain `nopanic`.
  * Plugin headers: `Requires at least: 6.4`, `Requires PHP: 7.4`, `License: GPL-2.0-or-later`.
* **Namespaces en mappen:**
  * Plugin namespace `NoPanic\WordPress\` op `src/`.
  * De meegeleverde client staat onder `Pixels\NoPanic\Client\` in `vendor-prefixed/`.
* **PHP 7.4 in `nopanic.php`, `src/`, `uninstall.php` en de loader.** Daar mag niet in:
  * union types, `mixed`, `match`, `?->`, named arguments of constructor promotion;
  * `readonly`, enums of `never`;
  * `catch` zonder variabele;
  * PHP 8 functies zonder polyfill. WordPress 6.4 levert `str_contains`, `str_starts_with` en `str_ends_with` mee.
* **Nooit iets naar de site gooien.** Elke hook callback, elk admin scherm en elk CLI commando vangt `Throwable` af. Geen PHP warnings vanuit de plugin.
* **Zonder key gebeurt er niets.** Er wordt niets verstuurd, er worden geen handlers geregistreerd en er wordt niets geladen behalve de admin onderdelen.
* **Instellingen** staan in de optie `nopanic_settings`. Constanten en omgevingsvariabelen gaan voor:

  | Veld | Constante | Standaard |
  |---|---|---|
  | Projectkey | `NOPANIC_KEY` | leeg |
  | Stage | `NOPANIC_STAGE` | `wp_get_environment_type()` |
  | Omgevingen waarin gemeld wordt | `NOPANIC_ENABLED_ENVIRONMENTS` (komma gescheiden) | `production,staging` |
  | E-mail van de gebruiker meesturen | `NOPANIC_SEND_USER_EMAIL` | uit |
  | Request body meesturen | `NOPANIC_SEND_REQUEST_BODY` | uit |
  | PHP warnings melden | `NOPANIC_REPORT_WARNINGS` | aan |

* **Metadata van elke melding:**
  * `framework` is `wordpress`, `framework_version` is `get_bloginfo('version')`;
  * `notifier` is `nopanic/wordpress {pluginversie} (nopanic/php {clientversie})`;
  * `application_version` komt uit `NOPANIC_APP_VERSION`.
* **Extern:** het enige externe verkeer gaat naar de ingest endpoint, en alleen met een key.
* **Na PHP wijzigingen:**
  * plugin: `vendor/bin/phpcs` (WordPress Coding Standards) en de tests;
  * client: `vendor/bin/pint` en `vendor/bin/phpstan analyse`.
* **Commits:** gewone onderwerpregel in de gebiedende wijs, zonder Co-Authored-By trailer.

## Review Focus

1. **De plugin is verwijderd, maar de must-use loader staat er nog.** Verwacht: de site laadt normaal, zonder warning. De test staat in taak 6.
2. **Op een Bedrock site staat ook een ongeprefixte `nopanic/php` (`NoPanic\Client\Client`).** Verwacht: beide werken naast elkaar, en de plugin gebruikt zijn eigen `Pixels\` kopie. De test staat in taak 2.
3. **Er treedt een fatal op terwijl WordPress' handler `wp_die()` aanroept.** Verwacht: precies één melding van de fatal, en het foutscherm van WordPress blijft zoals het is. De test staat in taak 4.
4. **Er is een constante gedefinieerd en een beheerder slaat het formulier op.** Verwacht: de constante wint, het veld is alleen-lezen, en de optie wordt niet overschreven met een lege waarde. De test staat in taak 3.
5. **Zowel de loader als de gewone plugin laden `nopanic.php`.** Verwacht: één keer `boot()` en één set handlers, dus geen dubbele meldingen. De test staat in taak 4.

---

### Task 1: nopanic/php klaarmaken voor platform plugins

**Repo:** `/Users/dannydehaan/www/nopanic-php-client`. Maak eerst branch `claude/wordpress-support` vanaf `claude/php-client`.

**Files:**
- Modify: `src/Handlers/ErrorHandlers.php`, `src/Config.php`, `src/Report/ReportFactory.php`, `src/Client.php:25,242`, `README.md`
- Test: `tests/Feature/EndToEndTest.php` (+ een fixture script), `tests/Unit/ConfigTest.php`, `tests/Feature/ClientTest.php`

**Interfaces:**
- Produces:
  * `ErrorHandlers::handleFatal(array $error): void`. Neemt een array zoals `error_get_last()` die geeft (`type`, `message`, `file`, `line`).
    * Is het geen fatal type, of is hij al gemeld, dan doet hij niets.
    * Anders: geheugenlimiet verhogen bij geheugengebrek, de fatal melden met `sendNow`, de uitgestelde meldingen versturen, en de fout onthouden zodat `handleShutdown` hem overslaat.
    * Gooit nooit een exception.
  * `Config` krijgt de optie `clientVersion` (`?string`, ook als snake_case `client_version`). Als die gezet is, gebruikt `ReportFactory` hem in plaats van `InstalledVersions`.
  * De eigen-namespace check in `Client` gebruikt de namespace van de class zelf, niet de string `'NoPanic\\Client\\'`. Na het prefixen met Strauss klopt de check dan nog. Hetzelfde geldt voor andere letterlijke namespace strings in `src/` die het prefixen zouden missen: zoek ze op en vervang ze door `::class` of `__NAMESPACE__`.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/ConfigTest.php
it('accepts a client version for bundled copies', function () {
    expect(Config::fromArray(['clientVersion' => '0.1.0'])->clientVersion)->toBe('0.1.0')
        ->and(Config::fromArray(['client_version' => '0.2.0'])->clientVersion)->toBe('0.2.0');
});
```

* In `tests/Feature/ClientTest.php`: met `clientVersion` `0.1.0` en `notifier` `nopanic/wordpress 1.0.0` is de notifier van de melding `nopanic/wordpress 1.0.0 (nopanic/php 0.1.0)`.
* E2E script `tests/Fixtures/scripts/handle-fatal.php` doet `register_shutdown_function` vóór `NoPanic::init()`. Die shutdown functie roept `ErrorHandlers::handleFatal(error_get_last())` aan en daarna `exit`, net als WordPress. Daarna volgt een fatal (een aanroep van een functie die niet bestaat).
* De test verwacht precies één melding van de fatal.
* Een tweede script roept `handleFatal` aan zonder `exit`. Ook dan verwacht de test precies één melding, dus geen dubbele van `handleShutdown`.

- [ ] **Step 2: Run them and see them fail.** Run `vendor/bin/pest tests/Unit/ConfigTest.php tests/Feature/ClientTest.php tests/Feature/EndToEndTest.php`. Verwacht: FAIL, want `clientVersion` en `handleFatal` bestaan nog niet.
- [ ] **Step 3: Implement** volgens Interfaces. De logica van `handleShutdown` wordt gedeeld met `handleFatal`, dus niet gekopieerd. Werk de README bij met een korte sectie "Platforms with their own fatal handler".
- [ ] **Step 4: Run** de hele suite, pint en phpstan, ook met `/opt/homebrew/opt/php@8.5/bin/php` als die bestaat. Verwacht: alles groen.
- [ ] **Step 5: Commit** `"Let platform packages report a fatal and set the client version"`.

### Task 2: Pluginskelet, build pipeline en CI

**Files:**
- Create: `nopanic.php`, `src/Plugin.php` (`boot()` doet hier nog niets), `src/Autoloader.php`
- Create: `composer.json`, `rector.php`, `phpcs.xml.dist`, `phpunit.xml.dist`, `bin/build.php`, `bin/install-wp-tests.sh`
- Create: `.gitignore`, `.gitattributes`, `.distignore`, `.github/workflows/tests.yml`, `.github/workflows/release.yml`
- Test: `tests/bootstrap.php`, `tests/Integration/BuildTest.php`, `tests/Integration/CoexistenceTest.php`

**Interfaces:**
- Produces:
  * `composer.json`:
    * name `pixelsnl/nopanic-wordpress`, type `wordpress-plugin`, license `GPL-2.0-or-later`;
    * `require` `nopanic/php` uit een VCS repository `https://github.com/pixelsnl/nopanic-php-client`, op branch `dev-claude/wordpress-support` tot er een tag is;
    * `require-dev`: `brianhenryie/strauss`, `rector/rector`, `phpunit/phpunit` `^9.6`, `yoast/phpunit-polyfills`, `wp-phpunit/wp-phpunit`, `wp-coding-standards/wpcs`, `dealerdirect/phpcodesniffer-composer-installer`;
    * Strauss config onder `extra.strauss`: `namespace_prefix` `Pixels\\`, `target_directory` `vendor-prefixed`, `packages` `["nopanic/php"]`, `delete_vendor_packages` `false`;
    * scripts: `prefix` (Strauss), `downgrade` (Rector), `build` (`php bin/build.php`), `test`, `lint`.
  * `rector.php`: draait alleen op `vendor-prefixed/`, met de downgrade sets naar PHP 7.4 (`->withDowngradeSets(php74: true)`).
  * `bin/build.php`: bouwt `build/nopanic-{versie}.zip`.
    1. Kopieert de bestanden uit `.distignore`-filtering naar `build/nopanic/`.
    2. Draait daar `composer install --no-dev`, prefix en downgrade.
    3. Schrijft de clientversie uit `composer.lock` als constante `NOPANIC_CLIENT_VERSION` in `build/nopanic/src/ClientVersion.php`. Lokaal valt dat bestand terug op `'dev'`.
    4. Draait `php -l` over alle PHP bestanden.
    5. Zipt het geheel. De zip bevat geen `vendor/`, `tests/`, `docs/`, `bin/` of dotfiles.
  * `src/Autoloader.php`: een PSR-4 autoloader voor `NoPanic\WordPress\` en voor `Pixels\NoPanic\Client\` → `vendor-prefixed/nopanic/php/src/`. In de zip zit geen Composer autoloader.
  * `nopanic.php`: plugin headers zoals in Global Constraints, `Version: 0.1.0`. Registreert de autoloader en roept `NoPanic\WordPress\Plugin::boot()` aan, alleen als `ABSPATH` gedefinieerd is.
  * Tests draaien tegen de gebouwde `build/nopanic/`. `tests/bootstrap.php` laadt die via `muplugins_loaded`, zodat de omgezette kopie getest wordt.
  * `.github/workflows/tests.yml`:
    * matrix PHP `7.4`, `8.2`, `8.4` × WordPress `6.4` en `latest`;
    * MySQL service;
    * stappen: build, `install-wp-tests.sh`, phpunit, phpcs, en `php -l` op 7.4.
  * `.github/workflows/release.yml`: bouwt de zip bij een tag en hangt hem aan de GitHub release. Een SVN deploy job met `10up/action-wordpress-plugin-deploy` staat erin, maar met `if: false` en een comment dat de eigenaar die aanzet.

- [ ] **Step 1: Write the failing tests**
  * `BuildTest`: na de build bestaat `Pixels\NoPanic\Client\Client`, bestaat `NoPanic\Client\Client` niet via de plugin, en bevat geen bestand in `build/nopanic/vendor-prefixed/` nog `namespace NoPanic\Client`.
  * `CoexistenceTest`: definieer vóór het laden van de plugin een stub `NoPanic\Client\Client` (zoals een Bedrock site met de ongeprefixte client). Laad de plugin en controleer dat dat zonder fout lukt en dat de plugin `Pixels\NoPanic\Client\Client` gebruikt.
- [ ] **Step 2: Run them and see them fail.** Run `composer build && bash bin/install-wp-tests.sh wordpress_test dannydehaan '' 127.0.0.1 latest && vendor/bin/phpunit`. Verwacht: FAIL, want er bestaat nog niets.
- [ ] **Step 3: Implement** volgens Interfaces. Lokaal is alleen PHP 8.4 beschikbaar, dus PHP 7.4 wordt alleen in CI gecontroleerd. Schrijf dat in het rapport.
- [ ] **Step 4: Run** build, tests en phpcs. Verwacht: groen. Pak de zip uit en kijk of de inhoud klopt.
- [ ] **Step 5: Commit** `"Set up the plugin with a prefixed, downgraded client build"`.

### Task 3: Instellingen

**Files:**
- Create: `src/Settings.php`
- Test: `tests/Integration/SettingsTest.php`

**Interfaces:**
- Produces: `final class Settings`.
  * `public static function current(): Settings` leest de optie `nopanic_settings` en de constanten of omgevingsvariabelen uit Global Constraints.
  * Getters:
    * `key(): ?string`
    * `stage(): string`
    * `enabledEnvironments(): array` (een `list<string>`)
    * `sendUserEmail(): bool`
    * `sendRequestBody(): bool`
    * `reportWarnings(): bool`
    * `isLocked(string $field): bool`, waar als een constante of variabele het veld bepaalt
    * `isActive(): bool`, waar met een key en als de stage in `enabledEnvironments` staat
  * `public function clientOptions(): array` geeft de camelCase opties voor `Config::fromArray`:
    * `key`, `stage`, `enabledEnvironments`, `sendRequestBody`, `applicationVersion` uit `NOPANIC_APP_VERSION`;
    * `errorLevels` is de standaard van de client als warnings aan staan, en `0` als ze uit staan;
    * `framework` `wordpress`, `frameworkVersion` `get_bloginfo('version')`;
    * `notifier` `nopanic/wordpress {NOPANIC_PLUGIN_VERSION}`, `clientVersion` `NOPANIC_CLIENT_VERSION`;
    * `applicationPath` `ABSPATH`.
  * `public static function sanitize(array $input): array` is de `sanitize_callback` van de optie. Velden die vastliggen behouden hun opgeslagen waarde. De key wordt getrimd. Omgevingen worden een lijst zonder lege waarden.
  * Constanten in `nopanic.php`: `NOPANIC_PLUGIN_VERSION` en `NOPANIC_PLUGIN_FILE`.

- [ ] **Step 1: Write the failing tests**
  * De standaardwaarden uit de tabel.
  * Een optie zonder constante wordt gebruikt.
  * `define('NOPANIC_KEY', 'np_const')` wint van de optie, en dan geeft `isLocked('key')` waar.
  * Een omgevingsvariabele `NOPANIC_STAGE=prod` wint ook.
  * `sanitize()` met een constante voor de key overschrijft de opgeslagen key niet (Review Focus 4).
  * `clientOptions()` met warnings uit geeft `errorLevels` `0`.
  * `isActive()` is onwaar zonder key en onwaar in stage `local`.

  Constanten kunnen in één PHP proces niet ongedaan gemaakt worden. Zet testen met constanten daarom in een aparte proces-geïsoleerde test (`@runInSeparateProcess`).
- [ ] **Step 2: Run and see them fail.** Run `vendor/bin/phpunit --filter SettingsTest`.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** de tests en phpcs. Verwacht: groen.
- [ ] **Step 5: Commit** `"Read settings from the options and constants"`.

### Task 4: Boot, WordPress context en fatals

**Files:**
- Modify: `src/Plugin.php`
- Create: `src/WordPressContext.php`, `src/EntryPoint.php`, `src/functions.php` (de publieke functie `nopanic_report`)
- Test: `tests/Integration/BootTest.php`, `tests/Integration/WordPressContextTest.php`, `tests/Integration/FatalTest.php`
- Create: `tests/Support/IngestServer.php` en `tests/Support/ingest-server.php`. Deze worden geport uit de tests van de client en werken op PHP 7.4.

**Interfaces:**
- Consumes:
  * `Settings` uit taak 3;
  * `Pixels\NoPanic\Client\Client`, `Config::fromArray`, `ErrorHandlers::register/handleFatal`;
  * `Client::addContextProvider`, `applicationFrames`, `beforeSend`, `user`, `entryPoint`.
- Produces:
  * `Plugin::boot(): void`. Werkt maar één keer per request.
    * Zonder `Settings::current()->isActive()` registreert hij alleen de admin onderdelen (taak 5 en 6) en verder niets.
    * Anders:
      1. Maakt `new Client(Config::fromArray($settings->clientOptions()))`.
      2. Registreert de provider `WordPressContext`.
      3. Zet de applicatieframes: onder `WP_CONTENT_DIR` en niet onder `.../plugins/nopanic/` of een `/vendor/` map.
      4. Registreert `beforeSend`, die het filter `nopanic_before_send` aanroept.
      5. Roept `ErrorHandlers::register($client)` aan.
      6. Hangt op `init` de gebruiker in (`wp_get_current_user()`: id en rollen, e-mail alleen als `sendUserEmail()` aan staat) en het entry point.
      7. Hangt het filter `wp_should_handle_php_error` in. Dat roept `ErrorHandlers::handleFatal($error)` aan en geeft `$should_handle` ongewijzigd terug.
  * `Plugin::client(): ?Client`, voor taak 5 en 7.
  * `WordPressContext implements ContextProvider` geeft de groep `wordpress`:
    * `version`, `multisite`, `locale`, `environment_type`, `wp_debug`;
    * `theme` en `parent_theme`, elk met naam en versie;
    * `plugins`: de actieve plugins als `slug@versie`, maximaal 100.

    Het resultaat gaat daarna door het filter `nopanic_context`.
  * `EntryPoint::detect(): array{type: string, identifier: string}`:

    | Type | Identifier |
    |---|---|
    | `cli` | het WP-CLI commando |
    | `cron` | de hook die draait (`wp_doing_cron` plus de cron hook) |
    | `ajax` | de `action` |
    | `rest` | methode en route van de matchende REST route (op `rest_pre_dispatch`) |
    | `admin` | `$pagenow`, plus `?page=` als die er is |
    | `web` | laat de client zijn eigen pad bepalen, dus niets zetten |

  * `function nopanic_report( Throwable $e ): void` in de globale namespace. Doet niets zonder client. Wordt geladen vanuit `nopanic.php`, met een `function_exists` guard.

- [ ] **Step 1: Write the failing tests**
  * `BootTest`:
    * zonder key geen geregistreerde handlers;
    * met key en stage `production` wel;
    * tweemaal `require` van `nopanic.php` plus `boot()` geeft één client en één registratie (Review Focus 5).
  * `WordPressContextTest`:
    * de groep bevat de WordPress versie en het actieve thema, en een plugin als `slug@versie`;
    * het filter `nopanic_context` kan een groep toevoegen;
    * `EntryPoint` geeft `ajax` met de action wanneer `wp_doing_ajax()` waar is, en `rest` met de route `/wp/v2/posts/(?P<id>[\d]+)` voor een REST request op een post.
  * Een frame in `wp-content/plugins/foo/foo.php` is een applicatieframe, en een frame in `wp-includes/` niet.
  * `FatalTest` is een apart PHP proces tegen de IngestServer. Een script laadt WordPress via de test bootstrap, zet de plugin actief en veroorzaakt een fatal. WordPress' handler eindigt in `wp_die()`. Verwacht: precies één melding met `framework` `wordpress`, en de uitvoer bevat het kritieke fout scherm van WordPress (Review Focus 3).
- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** alle tests en phpcs. Verwacht: groen.
- [ ] **Step 5: Commit** `"Report errors with WordPress context"`.

### Task 5: Instellingenscherm en testmelding

**Files:**
- Create: `src/Admin/SettingsPage.php`, `src/Admin/Notices.php`, `src/Diagnostics.php`
- Test: `tests/Integration/SettingsPageTest.php`, `tests/Integration/DiagnosticsTest.php`

**Interfaces:**
- Consumes: `Settings`, `Plugin::client()`; `Pixels\NoPanic\Client\Report\ReportFactory`, `ExceptionSerializer`, `FrameCollector`, `Transport\Transport`, `Store\MemoryStore`, `Exceptions\TestException`.
- Produces:
  * `Diagnostics::sendTestReport(Settings $settings): array{ok: bool, status: ?int, message: string}`.
    * Werkt zoals `TestCommand` van de client: bouwt een melding van een `TestException`, stuurt hem met een Transport op een verse `MemoryStore`, en verstuurt ook als de stage niet actief is.
    * Meldingen (Engels, vertaalbaar):

      | Situatie | Tekst |
      |---|---|
      | geen key | `No NoPanic key. Add it below or define NOPANIC_KEY.` |
      | status 202 | `Test report sent. Check your project on nopanic.app.` |
      | status 401 | `NoPanic rejected the key.` |
      | geen antwoord | `Could not reach NoPanic.` |
      | andere status | `NoPanic responded with HTTP status {status}.` |

  * `Diagnostics::sendDeploy(Settings $settings, string $version, ?string $commit): array{ok: bool, status: ?int, message: string}`, voor taak 7. Stuurt `POST deploys` met `version`, `commit` en `stage`.
  * `SettingsPage`:
    * Pagina onder Instellingen → NoPanic (`options-general.php?page=nopanic`), alleen voor `manage_options`. Gebouwd met de Settings API op de optie `nopanic_settings`, met `Settings::sanitize`.
    * Een veld dat vastligt is `readonly` en toont `Set by NOPANIC_KEY in wp-config.php or the environment.` (met de naam van de constante).
    * De key wordt gemaskeerd getoond, op de laatste 4 tekens na.
    * Bij "PHP warnings melden" staat de quotum-uitleg uit de spec.
    * De knop "Send test report" gaat via `admin-post.php?action=nopanic_test`, met een nonce en een capability check, en toont het resultaat als admin notice.
    * In het scherm komt een plek voor de loader knop uit taak 6.
  * `Notices`: zonder key toont hij op `index.php` en `plugins.php` een notice die weg te klikken is (per gebruiker, via user meta `nopanic_dismissed_key_notice`). De notice linkt naar het scherm en naar `https://nopanic.app/register`.

- [ ] **Step 1: Write the failing tests**
  * `DiagnosticsTest` tegen de IngestServer: 202 geeft ok, met precies één request met `X-NoPanic-Key`; 401 geeft de 401 tekst; geen key geeft de tekst voor geen key zonder request.
  * `SettingsPageTest`:
    * een gebruiker zonder `manage_options` krijgt de pagina niet;
    * met een constante `NOPANIC_KEY` heeft het veld `readonly` en de uitleg;
    * de test actie zonder geldige nonce geeft `wp_die`;
    * de notice verschijnt zonder key, en niet meer na wegklikken.
- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Implement.** Escapen, nonces en sanitizing volgens WPCS.
- [ ] **Step 4: Run** de tests en phpcs. Verwacht: groen.
- [ ] **Step 5: Commit** `"Add the settings screen with a test report"`.

### Task 6: Must-use loader

**Files:**
- Create: `src/Admin/Loader.php`, `uninstall.php`
- Modify: `nopanic.php` (deactivation hook), `src/Admin/SettingsPage.php` (knop)
- Test: `tests/Integration/LoaderTest.php`

**Interfaces:**
- Produces: `Loader`, met als pad `WPMU_PLUGIN_DIR . '/nopanic-loader.php'`.
  * `isInstalled(): bool`
  * `install(): bool` via `WP_Filesystem`. Maakt `mu-plugins` aan als die ontbreekt.
  * `remove(): bool`
  * `contents(): string`: de code die het scherm toont als schrijven niet lukt, en die `install()` schrijft:
    * een header met `Plugin Name: NoPanic early loader`;
    * de code laadt `WP_PLUGIN_DIR . '/nopanic/nopanic.php'`, maar alleen als dat bestand bestaat en `nopanic/nopanic.php` in de optie `active_plugins` staat (of in `active_sitewide_plugins` op multisite).
  * Knoppen "Load NoPanic before other plugins" en "Remove early loader" via `admin-post.php?action=nopanic_loader`, met nonce en `manage_options`. Mislukt schrijven, dan toont het scherm `contents()` met de instructie om het bestand zelf te plaatsen.
  * Bij deactiveren en in `uninstall.php` wordt de loader verwijderd. `uninstall.php` verwijdert ook `nopanic_settings` en de user meta.

- [ ] **Step 1: Write the failing tests**
  * `install()` zet het bestand neer met de header.
  * `remove()` haalt het weg.
  * Bij deactiveren verdwijnt het.
  * Verwijder de pluginmap uit `WP_PLUGIN_DIR` (een kopie in een tijdelijke `WP_PLUGIN_DIR`) terwijl de loader er nog staat, en laad de loader. Er volgt geen warning of fatal en er wordt niets geladen (Review Focus 1).
  * Met de plugin inactief laadt de loader niets.
  * `uninstall.php` verwijdert de optie.
- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** de tests en phpcs. Verwacht: groen.
- [ ] **Step 5: Commit** `"Offer an early loader in mu-plugins"`.

### Task 7: WP-CLI

**Files:**
- Create: `src/Cli/Command.php`
- Modify: `src/Plugin.php` (registratie onder `WP_CLI`)
- Test: `tests/Integration/CliTest.php`

**Interfaces:**
- Consumes: `Diagnostics::sendTestReport`, `Diagnostics::sendDeploy`, `Settings`.
- Produces:
  * `wp nopanic test`: print de tekst uit `Diagnostics` met `WP_CLI::success` of `WP_CLI::error`.
  * `wp nopanic deploy [--version=<version>] [--commit=<commit>]`:
    * De versie komt uit `--version`, dan uit `NOPANIC_APP_VERSION`, dan uit de korte git commit van `ABSPATH`. De commit komt uit `--commit`, dan uit de volledige git commit, anders `null`. Git draait via `proc_open` in array vorm.
    * Zijn de settings niet actief, dan volgt een melding en exit 0 zonder request.
    * Is er geen versie, dan volgt een fout.
    * Bij succes: `Deploy {version} recorded.`

- [ ] **Step 1: Write the failing tests.** Roep de command class direct aan met een WP-CLI stub of `WP_CLI::runcommand` als WP-CLI in de testomgeving zit, tegen de IngestServer: `test` stuurt één melding; `deploy --version=2.4.0 --commit=abc` stuurt die velden; in een inactieve stage wordt niets verstuurd.
- [ ] **Step 2: Run and see them fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** de tests en phpcs. Verwacht: groen.
- [ ] **Step 5: Commit** `"Add wp nopanic test and deploy"`.

### Task 8: readme.txt, plugin check en een smoke test van de zip

**Files:**
- Create: `readme.txt`, `languages/.gitkeep`, `tests/Smoke/ZipTest.php` (of `bin/smoke.sh`)
- Modify: `.github/workflows/tests.yml` (een smoke job)

**Interfaces:**
- Produces: `readme.txt` in het formaat van wordpress.org.
  * Headers: `Contributors: pixelsnl`, `Tags: error tracking, monitoring, debugging, php errors, exceptions`, `Requires at least: 6.4`, `Tested up to:` de laatste WordPress versie, `Requires PHP: 7.4`, `Stable tag: 0.1.0`, `License: GPLv2 or later`.
  * Secties:
    * Description;
    * Installation, via wp-admin en via Bedrock (`composer require wpackagist-plugin/nopanic`), met de constanten en de loader;
    * FAQ, waaronder warnings en het quotum, multisite, en de hooks `nopanic_before_send`, `nopanic_context` en `nopanic_report()`;
    * "External services": wat er naar `https://ingest.nopanic.app` gaat (exception, frames met code rond de fout, request zonder body tenzij aangezet, WordPress context, gebruikers-id en rollen, e-mail alleen als aangezet), wanneer (alleen met een key, bij een fout, test of deploy), met links naar `https://nopanic.app/terms` en `https://nopanic.app/privacy`;
    * Changelog.
  * Smoke test:
    1. bouw de zip;
    2. installeer hem in een schone WordPress uit `install-wp-tests.sh` (of met `wp-cli` en `wp plugin install build/nopanic-0.1.0.zip --activate`);
    3. zet `NOPANIC_KEY` en `NOPANIC_ENDPOINT` naar de IngestServer;
    4. vraag een pagina op die een exception gooit, via een test mu-plugin;
    5. verwacht precies één melding.
  * `wp plugin check nopanic` (Plugin Check plugin) geeft geen errors. Draai het lokaal als dat lukt, en anders in CI.

- [ ] **Step 1: Write the failing smoke test.**
- [ ] **Step 2: Run and see it fail.**
- [ ] **Step 3: Implement** de readme en de smoke job. nopanic.app heeft nog geen pagina's voor voorwaarden en privacy. Zet `https://nopanic.app/terms` en `https://nopanic.app/privacy` in de readme en noem in het rapport dat die pagina's er moeten zijn voordat de plugin wordt ingediend.
- [ ] **Step 4: Run** de smoke test, alle tests, phpcs en de plugin check. Verwacht: groen.
- [ ] **Step 5: Commit** `"Prepare the readme and smoke test the plugin zip"`. Stop daarna: taggen, de aanvraag op wordpress.org en de SVN deploy doet de eigenaar.
