# TAO Schedule Update

## Working on Phase 1

- Use `Syberspace/tao-schedule-update` and branch `modernization/wordpress-7.2`, based on version 1.15. Keep commits focused. Leave `master` unchanged and avoid opening pull requests or publishing releases unless the maintainer requests it.
- Keep modernization notes here. Both public readmes retain their version 1.15 contents. Phase 1 requires WordPress 6.8 and PHP 8.3 at minimum and has been tested through WordPress 7.2.
- Preserve the MIT license, existing identifiers, settings, hooks and filters. Use common WordPress API functions. Avoid direct SQL, internal core classes and new runtime dependencies.
- Add regression coverage for significant fixes. Make routine implementation decisions independently and ask the maintainer about consequential architectural, behavioral or design changes.

## Code map

- `tao-schedule-update.php` handles permissions, editing, scheduling, synchronization and publication. Preserve the `tao_sc_publish` status and the `tao_publish_post` cron hook with its named `ID` argument.
- `options.php` manages `tsu_options`. The editor date picker lives in `js/publish-datepicker.js`.
- `tests/regression.php` exercises the plugin against installed WordPress. The shared action in `.github/actions/wordpress` uses `tests/ci/install.sh` to prepare disposable WordPress sites.

## Phase 1 compatibility and testing

The plugin targets WordPress 6.8+ and PHP 8.3+. See the [WordPress release archive](https://wordpress.org/download/releases/) and [PHP support schedule](https://www.php.net/supported-versions.php).

Run the integration suite **only on a disposable WordPress site** with the plugin active, an administrator at user ID 1, WP_DEBUG enabled and automatic WP-Cron disabled. It creates users, posts, metadata, terms and events, changes options, and exercises deletion. Discard the database after testing. No Composer packages are required.

From the WordPress root, run

```sh
php wp-content/plugins/tao-schedule-update/tests/regression.php
```

A successful run reaches the legacy cron and KSES check and prints `TAO regression suite complete`. The suite simulates cron with the original associative event arguments. The end-to-end workflow also verifies publication in separate PHP processes.

### Scheduling behavior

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

The regression harness counts assertions directly, including checks inside output buffers. It writes a summary on shutdown, including partial counts on failure. Only external PHP deprecations in WordPress core or other plugins become deduplicated warnings. Plugin and test deprecations, unknown sources, warnings, notices and failed assertions remain strict. An advisory job can fail without blocking the workflow. Check its completion message and summary before claiming coverage. Run php tests/regression-policy.php to test the policy independently. Changes to tests/regression*.php also trigger extended coverage.
