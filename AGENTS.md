# TAO Schedule Update

## Working on Phase 1

- Use `Syberspace/tao-schedule-update` and branch `modernization/wordpress-7.2`, based on version 1.15. Keep commits focused. Leave `master` unchanged and avoid opening pull requests or publishing releases unless the maintainer requests it.
- Keep modernization notes here. Both public readmes retain their version 1.15 contents. Phase 1 requires WordPress 6.8 and PHP 8.3 at minimum and has been tested through WordPress 7.2.
- Preserve the MIT license, existing identifiers, settings, hooks and filters. Use common WordPress API functions. Avoid direct SQL, internal core classes and new runtime dependencies.
- Add regression coverage for significant fixes. Make routine implementation decisions independently and ask the maintainer about consequential architectural, behavioral or design changes.

## Code map

- `tao-schedule-update.php` handles permissions, editing, scheduling, synchronization and publication. Preserve the `tao_sc_publish` status and the `tao_publish_post` cron hook with its named `ID` argument.
- `options.php` manages `tsu_options`. The editor date picker lives in `js/publish-datepicker.js`.
- `tests/Integration` exercises the plugin against installed WordPress. The shared action in `.github/actions/wordpress` uses `tests/ci/install.sh` to prepare disposable WordPress sites.

## Phase 1 compatibility and testing

The plugin targets WordPress 6.8+ and PHP 8.3+. See the [WordPress release archive](https://wordpress.org/download/releases/) and [PHP support schedule](https://www.php.net/supported-versions.php).

Run the integration suite **only on a disposable WordPress site** with the plugin active, an administrator at user ID 1, WP_DEBUG enabled and automatic WP-Cron disabled. It creates users, posts, metadata, terms and events, changes options, and exercises deletion. Discard the database after testing. Use a symlink from wp-content/plugins/tao-schedule-update to this checkout so Xdebug and error reporting can identify the source files.

From the checkout, run the following commands.

```bash
composer install
composer test:unit
export TAO_WP_ROOT=/absolute/path/to/disposable/wordpress
composer test:integration
composer test -- --order-by=random
vendor/bin/phpunit --filter SchedulingTest
XDEBUG_MODE=coverage composer test:coverage
```

Leave TAO_WP_ROOT unset for standalone diagnostic policy tests. Run a specific shuffle again with `--order-by=random --random-order-seed=SEED`. Use the seed printed by PHPUnit. Coverage requires Xdebug and writes HTML and Clover reports under quality-reports.

The installed site keeps the real plugin activation, cron hooks, current database driver and WordPress version under test. Avoid a second WordPress test installation or database reset. Each integration case starts with a published original and a scheduled copy. Register temporary hooks with `hook()` and track fixtures for cleanup in tests/Support/WordPressTestCase.php. Keep changes to production code out of test refactors.

The original 56 checks are split across SecurityTest (settings, nonce scope and capabilities), SchedulingTest (local times, retries, blank dates and trash), EditorTest (controls and offsets), PublishingTest (copying, synchronization, rollback and missing originals), LockingTest (contention and recovery) and CronTest (legacy arguments, revoked permissions and KSES). The end-to-end workflow also verifies publication in separate PHP processes.
Additional cases cover OptionsTest (settings registration, persistence and escaping), InitializationTest (custom post types and visibility), AdminInterfaceTest (list actions and controls), AdminActionTest (permissions and redirects), MetadataTest and TaxonomyTest (partial writes and rollback), and TimezoneTest (fractional offsets and half-hour transitions). A failed copy deletion after a successful post update leaves both the changed original and scheduled copy. Inspect the original before retrying.

## Scheduling behavior

- Existing status, options, post metadata and cron event arguments remain in place. No migration is required.
- The editor uses the site timezone. Invalid dates and skipped local times leave the prior schedule intact. Repeated local times use the first occurrence unless the stored timestamp already identifies the second.
- Manual publication requires permission to edit both posts and publish that post type. Cron rechecks the copy author and recorded last editor. A failed one-shot event leaves the copy available for inspection and manual rescheduling.
- The load_pubdate AJAX action expects postid and an _ajax_nonce generated for load_pubdate. The editor exposes this as TAOScheduleUpdate.nonce.
- New copies track the original metadata keys so removing a copied field can remove it from the original. For legacy copies, destination-only fields are retained. The plugin excludes workflow, lock, trash and history keys. Rollback uses WordPress APIs and cannot undo arbitrary side effects of third-party hooks.

### Publishing lock

Manual and cron publication share a private post metadata key on the original. Each worker adds a unique token with a one-hour expiry, verifies sole ownership, and deletes only its own token on exit. The next attempt removes expired claims. WordPress checks metadata uniqueness before insertion, so simultaneous claims can both be declined. In that case the copy remains available for manual retry or rescheduling. Publication must finish within the hour. Transients can disappear early and provide no atomic create-if-absent operation.

### GitHub Actions

- **Core compatibility** (`plugin-tests.yml`) runs on every push and pull request. Both MySQL 8.4 and MariaDB 11.4 run all 15 pairings supported by [WordPress core](https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/) across WordPress 6.8–7.2 and PHP 8.3–8.6. The installer resolves the latest maintenance release per series. Keep the matrix exclusions in sync with the extended workflow.
- **Extended compatibility** (`extended.yml`, 03:27 UTC) runs the remaining five pairings and WordPress nightly with PHP 8.6 on both primary databases. MySQL 8.0, MariaDB 10.11 and MariaDB 11.8 each cover 6.8/8.3 and 7.2/8.6. SQLite Database Integration covers 7.2/8.4 and nightly/8.6. These 20 jobs are advisory. Inspect individual conclusions even when the workflow passes.
- Seven additional extended jobs check cross-process Redis and Memcached persistence and locking, Multisite event isolation, German dates across three timezones, custom capabilities and taxonomy, Advanced Custom Fields and WooCommerce. These jobs must pass for the extended workflow to succeed.
- **End-to-end tests** (`e2e.yml`, 03:47 UTC) use Chrome via Playwright to save and reload schedules in Classic Editor and the built-in block editor. Separate jobs exercise the lock with competing PHP processes and run `wp-cron.php` after a real scheduled minute boundary. The clock test may wait up to 65 seconds.
- The extended and end-to-end workflows also run on pushes changing their respective workflow, shared installer or scenario scripts. GitHub enables scheduled runs and manual dispatch once workflow files reach the default branch. The integration plugins, browsers and services are test-only dependencies.

### Regression diagnostics

PHPUnit runs in random order and continues after individual failures. Every regression job checks its JUnit report against the discovered test count and uploads results for seven days. The WordPress 7.2, PHP 8.4, MySQL 8.4 job also checks plugin line coverage against a 99.63% floor (553 of 555 lines at adoption) and publishes HTML and Clover artifacts. Review the baseline in tests/ci/report.php as coverage improves. Require 95% of changed executable lines in the plugin files. The two admin redirect exits are live code verified by separate PHP workers. PHPUnit intercepts redirects before termination. The editor jobs report date picker function coverage from Chromium separately. Run `XDEBUG_MODE=coverage composer test:branches` to collect branch and path coverage. The auto-prepended filter must run before PHPUnit compiles. Filtering only at WordPress bootstrap can exhaust memory. Path coverage counts combinations of branches, including combinations that may be infeasible.

Coverage diagnostics run separately on Mondays, on manual dispatch and on changes to their configuration. Both jobs are advisory. The scheduled triggers become active on the default branch. Branch reports include HTML. Mutation reports identify surviving changes to negation and fallback logic. Review survivors for missing assertions, equivalent behavior or untested inputs before changing code.

For a local mutation run, use PHP 8.4 with Xdebug and a fresh disposable site. Install the root test dependencies first. The isolated tool lock keeps Infection and its dependencies out of the compatibility matrix. Keep one worker per site because overlapping mutations share data.

```bash
composer --working-dir=tests/ci/mutation install --no-plugins --no-scripts
mkdir -p quality-reports
XDEBUG_MODE=coverage tests/ci/mutation/vendor/bin/infection --threads=1 --no-interaction options.php tao-schedule-update.php
```

Only external PHP deprecations in WordPress core or other plugins become deduplicated warnings. Plugin and test deprecations, unknown sources, warnings, notices and failed assertions remain strict. Inspect advisory job summaries for incomplete runs. Changes to PHPUnit tests, configuration and Composer dependencies also trigger extended coverage.

## Code quality

Use PHP 8.4 with Composer 2 and Node.js 24 for development tools. Run `composer install` and `npm ci --ignore-scripts` from the repository root. Commit both lockfiles when changing dependencies. The plugin does not load Composer or Node dependencies at runtime.

- Run `composer validate --strict` and `composer lint` for the database API policy and WordPress Coding Standards. Run `composer lint:fix` for automatic PHP fixes, then review the diff and rerun lint. PHPCBF can exit with status 1 when it fixes files.
- Run `composer compat` for PHPCompatibilityWP (PHP 8.3 and newer), and `composer analyse` for PHPStan level 5 against WordPress 6.8 stubs. The PHPCompatibility packages are pinned prereleases. Check their release notes before updating.
- The PHPStan baseline records 12 findings in the plugin entry point. Eight concern the named cron arguments, one concerns passing a WP_Post to wp_update_post, and three concern defensive checks for unexpected insert, filter and deletion results. Review baseline changes individually and remove entries when no longer needed. Preserve the cron argument shape for existing events.
- Use `npm run lint` and `npm run lint:fix` for JavaScript. Run `npm run lint:all` for both languages or `npm run watch` to recheck PHP and JavaScript on edits. ESLint uses the WordPress recommended configuration for browser code. Some transitive ESLint plugins still advertise older peer ranges. Keep checking the locked installation on Node 24.
- Run `actionlint`, `shellcheck tests/ci/*.sh` and `git diff --check` before pushing. The database guard scans root plugin PHP files for direct database API usage and common SQL patterns. Review changes manually too, especially if introducing new source paths.
- The Code quality workflow runs five required jobs on pushes and pull requests. Failed checks upload reports and available patches for seven days. Inspect the patch first. For a PHP patch, run `patch --dry-run -p0 < phpcbf.diff`, then `patch -p0 < phpcbf.diff`. For JavaScript use `git apply --check eslint.diff` before `git apply eslint.diff`.
- Daily (04:17 UTC) and manually dispatched Composer and npm audits are advisory once the workflow is on the default branch. Run `composer audit --locked` and `npm audit --package-lock-only` locally.
