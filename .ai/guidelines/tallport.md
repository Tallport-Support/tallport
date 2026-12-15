# Tallport

Tallport is a fork of the FreeScout help desk, upgraded from Laravel 5.5 to Laravel 13. Production runs MariaDB. The minimum PHP version is 8.5 (`require.php` and `config.platform.php` in composer.json), so PHP 8.5 features may be used.

## Domain skills

Use the relevant skill in `.agents/skills/` whenever working in its domain.

## Keep changes small

- Make the smallest change that does the job. Don't bundle refactors, cleanups or dependency bumps into a fix or feature.
- Match the surrounding code: FreeScout style, comment density, naming, the `\Helper`/`\Eventy` facades and global helpers it already uses.
- Tooling stays PHP/Laravel-native. No Node-based test tools (no TypeScript, no Playwright).

## Purposely opinionated

- For most things there is a right way; Tallport does it that way instead of offering a setting. Email shows as email, chats as chats.
- Add a setting only when people genuinely work differently, and keep its options few. Every setting confuses people and allows combinations that don't work and aren't tested.

## Dependencies and vendor/

- `vendor/` is committed and ships with every release. It must equal what `composer install --ignore-platform-reqs` produces, which a CI job checks. Never edit files in `vendor/`. The root composer.json must not have development-only packages, because they would end up in `vendor/`.
- The committed `vendor/composer/autoload_*.php` classmap lists app classes too (optimized autoloader). After adding, moving or deleting a class, run `composer dump-autoload` and commit the result, or CI's vendor check fails.
- Patched vendor files live in `overrides/`, mirroring the vendor path. composer.json maps them in `autoload.psr-4` and lists the originals in `exclude-from-classmap`.
- Packages whose Laravel constraints were too narrow are redefined as `type: package` entries in composer.json `repositories`, with the same code.
- To update dependencies, run `composer update <package> --ignore-platform-req='ext-*'`. Then reinstall cleanly so `vendor/` matches a fresh install.
- Development tools live in separate Composer projects that are not shipped: `dev/` (phpunit, mockery, faker, chrome-php) and `dev/boost/` (Laravel Boost, loaded by `AppServiceProvider::registerDevBoost()` when present). `composer install` in the root installs both (`dev/install.php`). Add new dev tools there, not to the root `require-dev`.

## Incoming mail

- Mailboxes are fetched with webklex/php-imap 6 (`Webklex\PHPIMAP`, installed normally) through `App\Incoming\ImapClient` (`MailHelper::getMailboxClient()`). A message webklex can't make is fetched raw (`App\Incoming\FetchedMessage`).
- Every incoming email, fetched or received from the mail server (`tallport:receive`), is read by `App\Incoming\Parser`: webklex/php-imap 6 plus Tallport's own code in `app/Incoming` (`Webklex6Message`, `HeaderText`, `Address::parseList()`). Fix reading problems there, with a test (`tests/Messages` holds real-world emails; `IncomingMailSnapshotTest` snapshots what is saved).
- Don't patch webklex/php-imap in `vendor/` or `overrides/`; work around it in `app/Incoming`.

## FreeScout modules

- `Modules/` holds FreeScout modules. It is not part of the repository, and production runs modules that are not available locally.
- Modules rely on Laravel 5.5 behaviour that Tallport keeps. Don't remove any of it:
  - `route()` filling missing parameters with null;
  - the `Input` facade;
  - `Event::fire()`;
  - the `str_*`/`array_*` helpers;
  - Laravel 8 Model method signatures;
  - `Mail::failures()`;
  - model `$dates` (cast to Carbon) and the "Y-m-d H:i:s" date serialization.
- Keep Eventy hooks (`\Eventy::filter`/`action` names and arguments) stable. Modules depend on them.
- `config('app.compatibility_version')` is the FreeScout version reported to modules. `config('app.version')` is Tallport's own version.

## User interface

- Tallport follows Apple's Human Interface Guidelines (https://developer.apple.com/design/human-interface-guidelines/), as FruitUI does.
- Screens are drawn in the browser by the app in `public/js/app` (ES modules, no build step): Preact with `@preact/signals` and `htm` (`public/js/lib`, fetched by `dev/js-libs.php`), FruitUI's Preact components (`fruitui/preact`) and its `f-*` classes inside a `.fruit-ui` scope. The app reads and changes data through the JMAP API (`app/Jmap`, `js/app/api.js`), and `js/app/router.js` opens pages in place. Modules' own pages are the server's (a view on `layouts/app` with FruitUI's `x-fruit::` Blade components, `fruitui/fruitui`, from GitHub), shown in the window the app draws (`js/app/modulepage.js`). The app's pages may not run text as code (CSP without `'unsafe-eval'`), nor may the web chat's window (`public/js/webchat.js`), which websites frame: it uses FruitUI's one-file Preact build (`preact.global.js`), as its script is one file beside it (`/t/j`). jQuery, Bootstrap, Livewire and Alpine are gone; don't bring them back.
- Icons are Lucide, as Blade components in `resources/views/components/icon` (`<x-icon.sparkles class="f-icon" aria-hidden="true" />`); add one by copying its SVG from Lucide, then run `php dev/js-icons.php` for the browser app's `js/app/icons.js`.
- Change FruitUI itself (in its own repository) when a component is missing or wrong, rather than working around it in Tallport. Its strings and their translations belong to FruitUI.
- Light and dark appearances follow the system; don't force one.

## Translations

- Tallport supports the languages in `config('app.locales')`. Every user-facing string (`__()`, `@lang()`, `trans()`) needs a translation in each of them: in `resources/lang/<locale>.json`, keyed by the English text, and for Laravel's messages in `resources/lang/<locale>/{auth,passwords,validation}.php`.
- When adding or changing text, add the translations in the same change, matching each language's existing terminology and form of address. Keep placeholders (`:name`, `%a_start%`, `{name}`) and HTML exactly as in English.
- `tests/Unit/TranslationsTest.php` fails on a missing translation or a changed placeholder; there is no translation editor in the app.

## Testing

- Run tests with `./test.sh`, never `php artisan test` or `vendor/bin/phpunit`. The script installs the dev tools. The `testing` connection uses in-memory SQLite by default; `DB_TEST_DRIVER=mysql ./test.sh` runs the suite on MariaDB. Tests using `Tests\Concerns\UsesMariaDB` always use the separate `testing_mariadb` connection and skip when its `freescout-test` database is unavailable. See `test.sh` for setup and connection overrides.
- Use `./test.sh --filter=SomeTest` or `./test.sh tests/Feature/SomeTest.php` while working. Run the full `./test.sh` with no arguments before finishing.
- The full run checks PHPCS, PHPStan, PHPUnit, and whether every route, ajax action, console command and job is exercised by a test or listed in `tests/inventory-exclusions.php`. New endpoints and commands need a test.
- Feature tests extend `Tests\FeatureTestCase`. It provides:
  - transactions;
  - captured outgoing mail (`Tests\Support\CapturedEmail`);
  - `postAjax()`, `receiveEmail()` and `makeEmail()`;
  - `StubCommand` with `assertCommandCalled()` for destructive artisan commands.
- What people do in the app every day is tested in a real Chrome, driven from PHP (chrome-php/chrome): `tests/Browser`, extending `Tests\BrowserTestCase` (`open()`, `click()`, `waitForElement()`…; each test has its own site and database). `./test.sh --testsuite Browser` runs them; they are skipped without Chrome, and releases need them. Change or add one when an everyday flow changes. Wait for what the page shows, never for a time. A failed test leaves a screenshot in `coverage/browser`. They don't count for the inventory.
- Tests create models with the builders in `tests/Concerns/CreatesModels.php`, not Laravel model factories.
- A bug found while testing gets an entry in `KNOWN_BUGS.md` and an intended-behaviour test that calls `$this->knownBug('ID')`.

## Releases and production

- Releases are made with `./release.sh <version> -m "notes"` from main. It rebuilds and checks committed dependencies and published assets, audits Composer projects, and runs the MariaDB checks and full suite before publishing; CI reports on the push afterwards. `SKIP_TESTS=1 SKIP_TESTS_REASON="reason"` skips tests only and records the reason in the release notes. Installations pick releases up through the built-in updater.
- After an update, `php artisan tallport:after-app-update` must run from the command line.
- After changing `.env` or config, run `php artisan tallport:clear-cache`.
