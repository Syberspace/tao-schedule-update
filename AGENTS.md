# TAO Schedule Update

## Working on Phase 1

- Use `Syberspace/tao-schedule-update` and branch `modernization/wordpress-7.2`, based on version 1.15. Keep commits focused. Leave `master` unchanged and avoid opening pull requests or publishing releases unless the maintainer requests it.
- Keep modernization notes here. Keep readme.txt at version 1.15. The README.md badges track successful Core compatibility runs on modernization/wordpress-7.2. CI writes only generated SVGs and a report link under that branch name on coverage-badges. Keep the publication allowlist and README paths aligned when adding another branch. Phase 1 requires WordPress 6.8 and PHP 8.3 at minimum and has been tested through WordPress 7.2.
- Preserve the MIT license, existing identifiers, settings, hooks and filters. Use common WordPress API functions. Avoid direct SQL, internal core classes and new runtime dependencies.
- Add regression coverage for significant fixes. Make routine implementation decisions independently and ask the maintainer about consequential architectural, behavioral or design changes.

## Code map

- `tao-schedule-update.php` handles permissions, editing, scheduling, synchronization and publication. Preserve the `tao_sc_publish` status and the `tao_publish_post` cron hook with its named `ID` argument.
- `options.php` manages `tsu_options`. Gutenberg uses `js/block-editor.js`. Only Classic Editor uses `js/publish-datepicker.js`.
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

Use `WordPressTestCase` for settings, registration and time zone formatting. Extend `ScheduledUpdateTestCase` for workflows that need a published original and a scheduled copy. Register temporary hooks with `hook()` and track additional posts with `trackPost()`. PHPUnit flags unexpected output. Capture intentional HTML with `renderHtml()`.

The browser and worker tests exercise separate requests, real cron events, overlapping publications and redirect termination. A failed copy deletion after a successful post update leaves both the changed original and scheduled copy. Inspect the original before retrying.

## Scheduling behavior

- At publication, `tsu_preserve_author` and `tsu_preserve_date` independently default to `on` and inherit any previous `tsu_preserve_original` preference. Turning off author preservation uses the scheduled copy’s author. Turning off date preservation uses the current time. The publication date filter can override the date. Cron authorization still uses the scheduled copy.

- Existing status, options, post metadata and cron event arguments remain in place. No migration is required.
- Gutenberg uses WordPress’s Date, Schedule, Save and Switch to draft controls. A draft can hold a proposed future date without a cron event. Schedule confirms it, saving a date change reschedules it, and reverting to draft cancels it. Publish Now in the posts list remains the immediate publication action. The no-date policy still applies to undated saves.
- The block editor sees draft or future only in its single-copy edit response. The X-TAO-Editor header scopes the integration and grants no permissions. The initial WordPress preload uses the block editor screen. Keep ordinary REST responses, autosaves, stored status and the live original independent of this presentation. Never let a copy enter WordPress’s publish_future_post queue.
- Validate before saving, keep the proposed change on the REST request via WeakMap, and update the existing event only after the save succeeds. A schedule write error can leave saved content on the copy with its earlier release time. Check both the response and event in tests.
- The editor uses the site timezone. Invalid dates and skipped local times leave the prior schedule intact. Repeated local times use the first occurrence unless the stored timestamp already identifies the second.
- Manual publication requires permission to edit both posts and publish that post type. Cron rechecks the copy author and recorded last editor. A failed one-shot event leaves the copy available for inspection and manual rescheduling.
- The load_pubdate AJAX action expects postid and an _ajax_nonce generated for load_pubdate. Classic Editor exposes this as TAOScheduleUpdate.nonce.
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

CI runs PHPUnit in random order and continues after individual failures. Every regression job checks the JUnit case count against test discovery and uploads results for seven days. The WordPress 7.2, PHP 8.4, MySQL 8.4 job enforces 95% overall plugin line coverage and publishes the phpunit-coverage artifact with HTML, Clover and both coverage badges. The two redirect exits run in separate workers. Editor jobs report script function coverage separately.

Branch and mutation diagnostics are advisory. They run on Mondays, on manual dispatch and on configuration changes. Neither path counts nor mutation scores block the compatibility matrix.

- Run `XDEBUG_MODE=coverage composer test:branches` for branch and path reports. The Xdebug filter must load before PHPUnit to limit memory use.
- Run `bash tests/ci/mutation.sh` with PHP 8.4, Xdebug and TAO_WP_ROOT pointing to a fresh disposable site. The script downloads the standalone Infection PHAR and verifies its SHA-256. Update the version and checksum together against the official Infection release. Run one worker per site to avoid concurrent data changes.

Only external PHP deprecations in WordPress core or other plugins become deduplicated warnings. Plugin and test deprecations, unknown sources, warnings, notices and failed assertions remain strict. Inspect advisory job summaries for incomplete runs. Changes to PHPUnit tests, configuration and Composer dependencies also trigger extended coverage.

## Code quality

Use PHP 8.4 with Composer 2 and Node.js 24 for development tools. Run `composer install` and `npm ci --ignore-scripts` from the repository root. Commit both lockfiles when changing dependencies. The plugin does not load Composer or Node dependencies at runtime.

- Run `composer validate --strict` and `composer lint` for the database API policy and WordPress Coding Standards. Run `composer lint:fix` for automatic PHP fixes, then review the diff and rerun lint. PHPCBF can exit with status 1 when it fixes files.
- Run `composer compat` for PHPCompatibilityWP (PHP 8.3 and newer), and `composer analyse` for PHPStan level 5 against WordPress 6.8 stubs. The PHPCompatibility packages are pinned prereleases. Check their release notes before updating.
- The PHPStan baseline records 12 findings in the plugin entry point. Eight concern the named cron arguments, one concerns passing a WP_Post to wp_update_post, and three concern defensive checks for unexpected insert, filter and deletion results. Review baseline changes individually and remove entries when no longer needed. Preserve the cron argument shape for existing events.
- Use `npm run lint` and `npm run lint:fix` for JavaScript. Run `npm run lint:all` for both languages or `npm run watch` to recheck PHP and JavaScript on edits. ESLint uses the WordPress recommended configuration for browser code. Some transitive ESLint plugins still advertise older peer ranges. Keep checking the locked installation on Node 24.
- Run `actionlint`, `shellcheck tests/ci/*.sh` and `git diff --check` before pushing. The database guard scans root plugin PHP files for direct database API usage and common SQL patterns. Review changes manually too, especially if introducing new source paths.
- The Code quality workflow runs five required jobs on pushes and pull requests. Read findings in each job log. Available PHP and JavaScript fix patches are kept for seven days. Inspect the patch first. For a PHP patch, run `patch --dry-run -p0 < phpcbf.diff`, then `patch -p0 < phpcbf.diff`. For JavaScript use `git apply --check eslint.diff` before `git apply eslint.diff`.
- Daily (04:17 UTC) and manually dispatched Composer and npm audits are advisory once the workflow is on the default branch. Run `composer audit --locked` and `npm audit --package-lock-only` locally.

## Upstream synchronization filters (PR #39)

Both `TAO_ScheduleUpdate\can_copy_metadata` and `TAO_ScheduleUpdate\can_copy_taxonomy` receive the current boolean decision, key or taxonomy name, source post ID and destination post ID. Return false to exclude a field or taxonomy. The source is the live post on initial copy and the scheduled copy at publication. Exclusions apply before writes and rollback tracking. Only included metadata enters a new copy’s deletion baseline. Keep built-in workflow exclusions mandatory. WordPress may still assign default terms on insertion or reapply existing categories on save.
