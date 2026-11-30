# Auto Login for Cloudflare Access

WordPress plugin: users who signed in through [Cloudflare Access](https://developers.cloudflare.com/cloudflare-one/applications/configure-apps/self-hosted-apps/) are logged in to WordPress automatically, matched by email address.

Actively maintained fork of [Auto Login with Cloudflare](https://github.com/kanru/auto-login-with-cloudflare) by Kan-Ru Chen, which is no longer available. Settings of that plugin are migrated on activation.

Not affiliated with or endorsed by Cloudflare, Inc.

![Settings page](assets/screenshot-settings.png)

## Features

- Verifies the Cloudflare Access JWT: RS256 signature against your team's published keys, expiry, audience and issuer
- Handles Cloudflare's signing key rotation
- Optional redirect of `wp-login.php` to Cloudflare Access, and Access logout on WordPress logout
- Debug log on the settings page
- Configuration via the settings page or `wp-config.php`:

```php
define('WP_CF_ACCESS_AUTH_DOMAIN', 'yourteam.cloudflareaccess.com');
define('WP_CF_ACCESS_JWT_AUD', 'your-aud-tag');
define('WP_CF_ACCESS_REDIRECT_LOGIN', true);
define('WP_CF_ACCESS_DEBUG_MODE', false);
```

## Installation

Download the latest `.zip` from [Releases](https://github.com/johanneswk/auto-login-for-cloudflare-access/releases) and upload it under **Plugins → Add New → Upload Plugin**. Then configure it under **Settings → Auto Login for Cloudflare Access**.

See [`readme.txt`](readme.txt) for full documentation, FAQ and changelog (it is also the WordPress.org listing).

## Development

Requires PHP 8.0+ and Composer. Dependencies are not committed; `composer.lock` pins them.

```sh
composer install
composer test   # test suite, no WordPress needed
composer lint   # WordPress.org review rules and PHP 8.0 compatibility
```

Contributor and AI-agent instructions (rules, release process, conventions) are in [`AGENTS.md`](AGENTS.md).

### Releasing

Never edit version numbers by hand.

1. While working, add changelog lines to `readme.txt` under an `= Unreleased =` heading at the top of `== Changelog ==`.
2. Every push runs the tests and lint and builds the zip in GitHub Actions; nothing is published.
3. To release: **Actions → Build and release → Run workflow** on `main`, and choose **patch**, **minor** or **major**. The workflow bumps the version in the plugin header and `Stable tag`, turns `= Unreleased =` into the version heading, commits and tags it, publishes the GitHub release, and deploys it to WordPress.org (SVN `trunk`, `tags/<version>` and `assets`).

To build a zip locally for testing: `composer install --no-dev && .github/scripts/build-zip.sh`.

Deploying needs the repository secrets `SVN_USERNAME` and `SVN_PASSWORD` (your WordPress.org SVN password).

`.wordpress-org/` holds the WordPress.org listing images (icon, banner, screenshots). They are not part of the plugin zip; releases copy them to SVN `assets/`.

## License

GPL-2.0-or-later. Copyright (C) 2021 Kan-Ru Chen, (C) 2025-2026 Johannes Kistemaker.
