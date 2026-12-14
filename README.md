tao-schedule-update
====================

A simple Wordpress Plugin to Schedule Content Updates

Motivation
----------

These days Wordpress is scarcely used as a pure blog. Most of the time it is used as a full blown CMS with many additional requirements. Especially the publishing workflow for posts and pages as well as their changes becomes demanding. Using plugins like visual composer or advaced custom fields with their flexbox addon it becomes common to build huge startpages, subsites and langpages using a simple, understandable visual editor insted of bolting them together using custom post types. If this is a good and DRY way to go is not to discuss here :) 

A Problem arises as soon as you try updating such a complex single page at a specific date in the future - there is no easy way so schedule changes to already published wordpress pages inside the wordpress core functionality. Existing plugins that try to tackle this problem are often far from feature complete and try to re-use the revision system. The experience we made with our customers showed, that the revisions approach is hard to grasp for less technical users and also rather error prone.

These are the main reasons for us to brew our own solution.

Features
--------

TAO Scheduled change is a really small plugin. It only does one thing, but tries to do this the right way: Take a copy of an arbitrary post/page/cpt, change it and make it replace the original post at a given date and time in the future.

![Feature](https://raw.githubusercontent.com/tao-software/tao-schedule-update/master/tao-schedule-update.gif)

Installation 
------------

Like every Wordpress plugin either place it in wp-content/plugins or use the integrated plugin installer.



## Phase 1 compatibility and testing

The plugin targets WordPress 6.8+ and PHP 8.3+. See the [WordPress release archive](https://wordpress.org/download/releases/) and [PHP support schedule](https://www.php.net/supported-versions.php).

Run the integration suite **only on a disposable WordPress site** with the plugin active, an administrator at user ID 1, WP_DEBUG enabled and automatic WP-Cron disabled. It creates users, posts, metadata, terms and events, changes options, and exercises deletion. Discard the database after testing. No Composer packages are required.

From the WordPress root, run

```sh
php wp-content/plugins/tao-schedule-update/tests/regression.php
```

A successful run reaches the legacy cron and KSES check. The suite simulates cron with the original associative event arguments. For a separate concurrency check, pause a worker in the before_publish_post action and invoke publish_post for the same copy in a second PHP process. The second call should return false while the first finishes normally.

### Scheduling behavior

- Existing status, options, post metadata and cron event arguments remain in place. No migration is required.
- The editor uses the site timezone. Invalid dates and skipped local times leave the prior schedule intact. Repeated local times use the first occurrence unless the stored timestamp already identifies the second.
- Manual publication requires permission to edit both posts and publish that post type. Cron rechecks the copy author and recorded last editor. A failed one-shot event leaves the copy available for inspection and manual rescheduling.
- The load_pubdate AJAX action expects postid and an _ajax_nonce generated for load_pubdate. The editor exposes this as TAOScheduleUpdate.nonce.
- New copies track the original metadata keys so removing a copied field can remove it from the original. For legacy copies, destination-only fields are retained. The plugin excludes workflow, lock, trash and history keys. Rollback uses WordPress APIs and cannot undo arbitrary side effects of third-party hooks.

### Publishing lock

Manual and cron publication share a private post metadata key on the original. Each worker adds a unique token with a one-hour expiry, verifies sole ownership, and deletes only its own token on exit. The next attempt removes expired claims. WordPress checks metadata uniqueness before insertion, so simultaneous claims can both be declined. In that case the copy remains available for manual retry or rescheduling. Publication must finish within the hour. Transients can disappear early and provide no atomic create-if-absent operation.

### GitHub Actions

The Plugin tests workflow runs on pushes, pull requests, manual dispatch and daily at 03:27 UTC. GitHub enables scheduled runs and manual dispatch once the workflow is on the default branch. Each job checks PHP and JavaScript syntax, installs a disposable WordPress site, activates the plugin and runs the regression suite. A missing completion message fails the job even if WordPress exits with status zero.

- MySQL 8.4 covers the latest maintenance releases of WordPress 6.8, 6.9, 7.0, 7.1 and 7.2 with PHP 8.3 through 8.6.
- MariaDB 11.4 covers WordPress 6.8 with PHP 8.3 and WordPress 7.2 with PHP 8.6.
- WordPress nightly with PHP 8.6 and the five pairings outside [core's compatibility table](https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/) are advisory. Their failures leave the workflow passing if all required jobs succeed. Review the advisory list when updating the matrix.
