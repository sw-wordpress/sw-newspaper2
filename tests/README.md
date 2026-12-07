# Tests

Line coverage of productive code must be **greater than 80 %** for PHP and JavaScript
each; exactly 80 % fails (see `AGENTS.md`).

Standalone regressions (no database):

```sh
php tests/coverage-gate.php
php tests/bootstrap.php
php tests/legacy-import.php
php tests/deletion.php    # Current/older/final issue, failed deletion and dFlip fallback.
composer cs
npm ci && npm test        # Node >= 20, assets/admin.js
```

## WordPress scenarios

`archive-performance.php` and `admin-workflows.php` require WordPress core, the PHP
extensions `mysqli`, `curl` and `imagick`, and a **disposable** MariaDB/MySQL database.
`wordpress.php` installs WordPress under the `swnp_test_` prefix. Never use production
credentials or a production database. Fixtures are deleted in `finally` blocks; the
disposable WordPress tables remain.

```sh
WP_ROOT=/tmp/wordpress WP_DB_NAME=newspaper_test \
  WP_DB_HOST=127.0.0.1:3306 WP_DB_USER=root WP_DB_PASSWORD='' \
  composer test            # = php tests/run.php, all scenarios in separate processes
```

`archive-performance.php` creates 1,000 PDF/cover attachment pairs (no files on disk)
and checks cold-cache frontend rendering at 10/100/1,000 issues and the admin archive.
Query budgets detect per-cover SQL growth without wall-clock timings; asset registration
without a shortcode must not enqueue CSS or query the archive. Archives still render
every selected issue; pagination remains a separate compatibility-sensitive change.

`admin-workflows.php` covers settings, upload validation, the upload service, cover
rendering, folder/dFlip integration (registered stand-ins), admin views, nonces and
capabilities of all handlers, deletion, shortcodes and uninstall. Successful uploads
need real multipart requests (`is_uploaded_file()`), so the scenario starts PHP's
built-in server on a random local port with `upload-endpoint.php` as router (query
flags enable test-only filters). Covers are rendered from PNG payloads, independent
of Ghostscript and the host's ImageMagick PDF policy; a real PDF goes through the
admin handler as well.

CI runs all scenarios against WordPress 6.4 and the current release.

`deletion-wordpress.php` checks current/older/final issue deletion and a PDF-only
deletion veto against real WordPress posts and warm caches, including dFlip metadata.

## Coverage

```sh
XDEBUG_MODE=coverage composer test:coverage   # = php tests/run.php --coverage
npm run test:coverage
```

PHP needs Xdebug or PCOV and the database variables above. Each process, and each
request of the upload server, writes its own fragment; the runner merges only
fragments of the current invocation into `coverage/clover.xml`. Unexecuted production
files stay in the denominator. `coverage/report.php` fails through `coverage/gate.php`
unless covered × 100 > 80 × executable lines.

JavaScript uses Vitest (jsdom, V8 coverage over `assets/**/*.js`, reports in
`coverage/js/`). `js/check-coverage.mjs` enforces the strict gate, since Vitest
thresholds accept exactly 80 %. Both gates have boundary tests.

## SonarQube

The Actions workflow analyzes same-repository PRs and imports
`coverage/clover.xml` and `coverage/js/lcov.info`. Configure `SONAR_TOKEN` as an Actions
secret and `SONAR_ORGANIZATION` as an Actions variable. Fork PRs run tests without the
scanner token. Project mapping: `sonar-project.properties`. Coverage and scanner output
are development artifacts, never production plugin files.

## Verifizierte Updates

Einmalig `composer install --working-dir=tests/wp` ausführen. Der Updatevertrag
(`tests/wp/tests/VerifiedUpdatesTest.php`, adaptiert aus ChurchTools Suite
`49dc66f`) verwendet eine eigene WordPress-Installation unter `tests/wp/vendor/`,
Wegwerfschlüssel und simuliertes HTTP. Native Einzel-/AJAX-/Sammel-Upgrades
schreiben ausschließlich in deren Pluginordner. `PeerIsolationTest` lädt eine
zweite, separat präfixierte SW-Providerkopie als Kollisionsfixture.

Für lokale Gesamtläufe eine neue private MariaDB starten:

```sh
bash bin/test-db.sh start
WP_ROOT="$PWD/tests/wp/vendor/johnpbloch/wordpress-core" \
  WP_DB_HOST=127.0.0.1:33112 WP_DB_USER=swnewspaper2 WP_DB_PASSWORD=swnewspaper2 \
  XDEBUG_MODE=coverage composer test:coverage
npm run test:coverage
node tests/js/updates-browser.mjs
make dist
php tests/release.php dist/sw-newspaper2-*.zip
bash bin/test-db.sh stop
```

Der Runner führt alle DB-Szenarien einschließlich Single-Site und Multisite
sequenziell aus; Coverage zählt auch `includes/`. Updates haben einen eigenen
DB-Namen (`swnewspaper2_wp_tests`); beide Testdatenbanken sind wegwerfbar.
`SWNEWSPAPER2_TEST_DB_*` konfiguriert nur die private Update-Testumgebung.
`tests/policy.php` prüft WP-CLI/REST und deaktiviertes Sodium/ZIP in Unterprozessen.
Die Browserprüfung nutzt Playwright Chromium (`npx playwright-core install chromium`).
Der Artefakttest prüft die drei wörtlichen Betriebsblöcke in Bash/Zsh mit isolierten
Pfaden und einer lokalen `gh`-Attrappe; keine produktiven Schlüssel oder Secrets.
CI-Suiten laufen ausschließlich auf Pull Requests; der Release-Workflow validiert
Artefakte mit den Laufzeitprüfern, ohne eine Testsuite zu starten.
