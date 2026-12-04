=== dmbc-multi-user-editor ===
Contributors: sbetts
Tags: editor, collaboration, multi-user
Requires at least: 6.0
Requires PHP: 8.0
Stable tag: 0.2.0
License: Apache-2.0
License URI: https://www.apache.org/licenses/LICENSE-2.0

Experimental Gutenberg synchronization using a custom WebSocket provider.

== Description ==

The plugin leaves Gutenberg in place and replaces its default sync transport
with a Hocuspocus WebSocket provider. It requires the Gutenberg plugin's
experimental real-time collaboration feature; core WordPress does not currently
enable that feature by default. Activation enables Gutenberg's real-time
collaboration experiment, preserving other experiment settings. The Gutenberg
plugin must also be active. Deactivate and reactivate an already-active
installation once to apply this setting.

Single-user heartbeat takeover errors are ignored only while this plugin's sync
provider is active for the current post. Other posts and editors that fall back
to single-user editing retain normal locking. Existing locks are not deleted.
Deactivation leaves Gutenberg's experiment setting unchanged.

== Installation ==

1. Place the dmbc-multi-user-editor folder in wp-content/plugins.
2. For a Git checkout, run composer install --no-dev --prefer-dist in that folder.
   Release ZIPs must already include the vendor directory.
3. Activate dmbc-multi-user-editor in the WordPress Plugins screen.
4. Build the client bundle from the plugin's assets directory with
   `npm ci && npm run build`.
5. In Settings > DMBC Editor, enter the collaboration server's WebSocket URL.
   Use `wss://` in production; `ws://localhost` is allowed for development.

Define `DMBC_EDITOR_JWT_SECRET` in wp-config.php before the wp-settings.php
bootstrap as a cryptographically random secret of at least 32 characters.
For example, generate one with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
Keep it out of version control. Configure the same secret on the collaboration
server so it can verify the short-lived per-post JWTs issued by the plugin.

The companion server verifies JWT claims and journals Gutenberg's binary Yjs
updates before applying or acknowledging them. It recovers checkpoints and
ordered log tails through /wp-json/dmbc-editor/v1/documents. Configure that base
as WP_WAL_URL, the exact WordPress home URL as WP_JWT_ISSUER, and a privileged
Application Password via WP_USER and WP_APP_PASSWORD on the server. The service
needs manage_options and permission to edit each post. Use HTTPS in production.

Both storage tables must use InnoDB with innodb_flush_log_at_trx_commit=1.
Activation creates InnoDB tables; existing tables using another engine need
administrator conversion. Checkpoints retain all updates for audit and retry
safety. Permanently deleting a post purges its collaboration history.

Server-side post_content projection and interception of out-of-band WordPress
writes are not implemented. Gutenberg retains its normal save path; this is
not yet a complete production server-authoritative editor.

If dependencies are missing, an administrator notice explains how to install
them and the plugin does not initialize.

== Updates ==

Git origin: git@github.com:zagrev/dmbc-multi-user-editor.git
Update repository: https://github.com/zagrev/dmbc-multi-user-editor
Default branch: main

Updates are provided by yahnis-elsts/plugin-update-checker, installed through
Composer. No Git executable or SSH key is required on the WordPress server for
public repository updates.

To publish an update, keep the plugin header version and Stable tag in sync,
create a matching GitHub version tag/release (for example, v0.1.0), and attach
dmbc-multi-user-editor.zip. The ZIP must contain a top-level
dmbc-multi-user-editor folder with the plugin files and production vendor
dependencies installed using composer install --no-dev --prefer-dist
--optimize-autoloader.

Only the named release ZIP is accepted for updates. GitHub's generated source
archives omit vendor and are not suitable for installation. Versions without
the required release asset are not offered as updates.

== Development ==

Run composer install to install the locked dependencies.
Run composer validate --strict to validate the Composer configuration.
Run composer lint to check the plugin PHP files' syntax.
Run `npm test` in the assets directory to test collaborative post locking.
Set DMBC_WP_ROOT to a local/test WordPress root and run php tests/wal-rest.php
to test transactional storage. This creates/deletes a draft and requires PHP
CLI database connection settings matching that installation.
Run `npm ci && npm run build` in the assets directory to build the Gutenberg
sync provider bundle. The generated `assets/editor-bundle.min.js` is included
in release ZIPs but is not committed.
Commit composer.json and composer.lock, but not vendor.
The existing LICENSE file contains the Apache License 2.0 terms.

== Changelog ==

= 0.1.0 =
* Initial plugin scaffold with Composer-managed GitHub updates.

= 0.2.0 =
* Replace the standalone editor scaffold with a Gutenberg WebSocket sync provider.
* Add per-post REST authorization tokens and collaboration server settings.
