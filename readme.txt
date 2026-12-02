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
enable that feature by default. Enable it in the Gutenberg plugin's Settings >
Writing screen.

== Installation ==

1. Place the dmbc-multi-user-editor folder in wp-content/plugins.
2. For a Git checkout, run composer install --no-dev --prefer-dist in that folder.
   Release ZIPs must already include the vendor directory.
3. Activate dmbc-multi-user-editor in the WordPress Plugins screen.
4. Build the client bundle from the plugin's assets directory with
   `npm ci && npm run build`.
5. In Settings > DMBC Editor, enter the collaboration server's WebSocket URL.
   Use `wss://` in production; `ws://localhost` is allowed for development.

Define `DMBC_EDITOR_JWT_SECRET` in wp-config.php as a random secret of at least
32 characters. Configure the same secret on the collaboration server so it can
verify the short-lived per-post JWTs issued by the plugin.

The companion server must verify JWT signatures and room claims, persist
Gutenberg's Yjs document format and WAL, and mediate out-of-band post writes
before production use. The current server scaffold does not yet implement
those design requirements.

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
