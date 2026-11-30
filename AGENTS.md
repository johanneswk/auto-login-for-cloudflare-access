# AGENTS.md

Instructions for AI coding agents and new contributors. Read this before changing anything.

## What this is

**Auto Login for Cloudflare Access**: a WordPress plugin, published on WordPress.org as
[`auto-login-for-cloudflare-access`](https://wordpress.org/plugins/auto-login-for-cloudflare-access/).
When a visitor has signed in through Cloudflare Access, Cloudflare sends a signed JWT with each request.
The plugin verifies that token and logs the visitor in to the WordPress user with the same email address.

It is a maintained fork of "Auto Login with Cloudflare" by Kan-Ru Chen (closed on WordPress.org).
Keep his credit in the plugin header, `readme.txt`, `README.md` and `LICENSE`.

## Layout

| Path | Purpose |
|---|---|
| `auto-login-for-cloudflare-access.php` | Main plugin file: header, token validation, login/logout hooks, key cache, debug log, migration from the original plugin |
| `settings.php` | Settings page (Settings → Auto Login for Cloudflare Access) and settings sanitizing |
| `uninstall.php` | Removes all plugin data when the plugin is deleted |
| `readme.txt` | WordPress.org listing and **the** changelog |
| `.wordpress-org/` | WordPress.org listing images (icon, banner, screenshots); copied to SVN `assets/` on release |
| `tests/run.php` | Test suite (no WordPress needed) |
| `phpcs.xml.dist` | Lint rules: WordPress.org security and i18n rules, PHP 8.0 compatibility |
| `.github/workflows/release.yml` | CI: jobs `check` (test, lint, build), `release` and `deploy` (WordPress.org) |
| `.github/scripts/build-zip.sh` | Builds `dist/<slug>-<version>.zip`; used by CI and locally |
| `.distignore` | Files left out of the plugin zip |
| `README.md` | GitHub page for humans |

`vendor/` is not committed. `composer.lock` pins firebase/php-jwt; the release zip is built with `vendor/` included.

## Commands

```sh
composer install   # dependencies, including dev tools
composer test      # must print "failed 0"
composer lint      # must report no errors
```

Run both before every commit. CI runs them on every push and refuses to release when they fail.

To build the installable zip locally: `composer install --no-dev && .github/scripts/build-zip.sh`, then run `composer install` again to get the dev tools back.

## Rules for code changes

- **Compatibility:** PHP 8.0 and WordPress 6.3 minimum. No PHP 8.1+ syntax (enums, readonly, `never`, first-class callables). The lint enforces PHP 8.0 compatibility.
- **Namespace:** all PHP lives in the `AutoLoginWithCloudflare` namespace. Don't add global functions, constants or classes.
- **Text domain:** use `auto-login-for-cloudflare-access` for every translatable string. Don't load text domains; WordPress.org handles translations.
- **WordPress.org review rules:**
  - Sanitize all input with `wp_unslash()` plus a sanitizer.
  - Escape all output with `esc_html()`, `esc_attr()`, `esc_url()` or `wp_kses_post()`.
  - Use nonces for forms that change state.
  - Check capabilities (`manage_options`) in admin code.
  - Use `// phpcs:ignore` only with a written reason.
- **Do not rename stored data.** Existing sites depend on these names:
  - option names `AutoLoginWithCloudflare_*`;
  - transients `AutoLoginWithCloudflare_jwks` and `AutoLoginWithCloudflare_debug_logs`;
  - the `wp-config.php` constants `WP_CF_ACCESS_*`;
  - the migration from the original plugin's `wpcfajal_*` options.
- **Security rules for token validation.** Never weaken these; add a test for any change to them:
  - Only RSA keys meant for RS256 are loaded from the key set (algorithm pinning). Other algorithms must fail.
  - `exp` is required. `aud` must match, `iss` must equal `https://<auth domain>` exactly, and `email` must be a valid string.
  - Never write unverified token contents to logs.
  - Keys are fetched only with `wp_safe_remote_get`, are cached, and refetches on unknown `kid` are throttled.
- **External services:** any new outgoing request must be documented under `== External services ==` in `readme.txt` (WordPress.org requirement).
- **Dependencies:** avoid new ones. If unavoidable, add them with Composer and make sure they are GPL-compatible and PHP 8.0 compatible.
- **Tests:** add or update tests in `tests/run.php` for every behaviour change.

## Versions and changelog

**Never edit version numbers by hand.** The version lives in the plugin header (`Version:`), `readme.txt` (`Stable tag:`) and the changelog heading; the release workflow updates all three.

For every user-visible change, add a line to `readme.txt` under `= Unreleased =` at the top of `== Changelog ==`. Create the heading if it is missing:

```
== Changelog ==

= Unreleased =
* Fix: short description of the change.
```

Use the prefixes `Fix:`, `New:`, `Security:`, `Improve:`, `Removed:` or `Maintenance:`.

## Release process

Releases are done by the maintainer, never by an agent unless asked explicitly.

1. **Every push** to any branch: the `check` job runs tests and lint and builds the zip. Nothing is published.
2. **Release:** run **Actions → Build and release → Run workflow** on `main` and choose `patch`, `minor` or `major`. The workflow:
   1. runs the `check` job;
   2. bumps the version in the header and `Stable tag`, and renames `= Unreleased =` to `= <version> =`;
   3. commits `Release <version>` as github-actions[bot], tags it, and pushes both;
   4. publishes the GitHub release, using that changelog section as the notes;
   5. `deploy` job: uploads that exact release zip to WordPress.org SVN (`trunk/`, `tags/<version>/`) and mirrors `.wordpress-org/` to `assets/`. This uses the repository secrets `SVN_USERNAME` and `SVN_PASSWORD`. If only this job fails, fix the cause and use **Re-run failed jobs**; don't start a new release.
3. After a release, run `git pull` before continuing; the workflow added a commit to `main`.

Everything listed in `.distignore` stays out of the plugin zip and WordPress.org: tests, lint config, docs, CI and listing images. When you add a development-only file, add it to `.distignore`.

CI security: each job requests only the permissions it needs. Only `release` can write to the repo, and only `deploy` sees the SVN secrets. Third-party actions are pinned to a commit SHA; keep it that way when you update them.

## Git conventions

- Write short, imperative commit messages, e.g. "Fix redirect loop when …".
- **Do not add `Co-Authored-By` lines or any AI attribution** to commits or pull requests.
- Don't commit `vendor/`, `dist/`, build zips or secrets.
- Don't force-push `main` or rewrite tags; releases and WordPress.org depend on them.
