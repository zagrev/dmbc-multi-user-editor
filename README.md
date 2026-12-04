# dmbc-multi-user-editor

A custom WebSocket synchronization provider for Gutenberg collaboration.

The plugin keeps the Gutenberg editor and replaces its default synchronization
transport with a Hocuspocus WebSocket provider. It requires the experimental
real-time collaboration feature from the Gutenberg plugin; this feature is not
enabled by default in WordPress core. Activating this plugin enables Gutenberg's
real-time collaboration experiment without changing other experiment settings.
The Gutenberg plugin must also be active. For an already-active installation,
deactivate and reactivate this plugin once to enable the experiment.

While this plugin's sync provider is active for the current post, single-user
heartbeat takeover errors do not lock the collaborative editor. Normal locking
remains in effect for other posts and when Gutenberg disables collaboration
(for example, because of incompatible meta boxes or unsupported post types).
Existing locks are not deleted, so non-collaborative editors retain protection.
Deactivation does not reset Gutenberg's saved experiment setting.

## Setup

Run `composer install` in this directory, then activate **dmbc-multi-user-editor**
in WordPress. Build the browser bundle first by running `npm ci && npm run build`
in `assets/`. Requires WordPress 6.0+ and PHP 8.0+.

Set the WebSocket server URL under **Settings → DMBC Editor**. Production
installations must use `wss://`; local `ws://localhost` is permitted for
development. Add a random `DMBC_EDITOR_JWT_SECRET` of at least 32 characters to
`wp-config.php` before the `wp-settings.php` bootstrap; the collaboration server
must use the same secret to validate the short-lived, per-post authorization
tokens. Generate the secret with a cryptographically secure random generator
(for example, `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`). Keep it out
of version control.

The companion server verifies JWT signatures/room claims and commits raw
Gutenberg Yjs updates to this plugin's WAL before application/acknowledgement.
It restores documents from checkpoints plus ordered updates. Checkpointing
retains the full update history; permanently deleting a post removes its
collaboration history.

The privileged storage API lives at `/wp-json/dmbc-editor/v1/documents`.
Configure the server's `WP_WAL_URL` to that base, `WP_JWT_ISSUER` to the exact
WordPress home URL (including trailing slash), and `WP_USER`/`WP_APP_PASSWORD`
to a service account with `manage_options` and per-post edit permission.
Use HTTPS outside local development. Both collaboration tables must use
InnoDB and the database must use `innodb_flush_log_at_trx_commit=1`; the API
refuses non-durable storage settings. Activation creates InnoDB tables but
does not convert existing tables using another engine.

The WAL does not yet mediate out-of-band post writes or compile Gutenberg
documents into `post_content`. Gutenberg's own save path remains responsible
for post content; these remaining design requirements still prevent treating
the setup as a complete server-authoritative production editor.

## Storage validation

The storage integration test creates and permanently deletes one draft in the
configured WordPress installation. Use a disposable/local database:

```powershell
$env:DMBC_WP_ROOT = 'C:\path\to\wordpress'
php tests\wal-rest.php
```

PHP CLI must have the database extensions and connection settings used by the
site. The test checks permissions, binary round trips, append retries,
sequence conflicts, bounded pagination, checkpoints and history cleanup.

Client lifecycle diagnostics are available in the browser console through
`console.debug`. They record plugin/provider initialization, connection status,
outgoing message types, and disconnects without logging tokens or message
payloads.

## Updates and releases

Git origin: `git@github.com:zagrev/dmbc-multi-user-editor.git`.

Updates use Composer-managed Plugin Update Checker and the
[GitHub repository](https://github.com/zagrev/dmbc-multi-user-editor).
Publish a versioned GitHub release with a `dmbc-multi-user-editor.zip` asset
containing the plugin folder and production `vendor/` dependencies.
Source-only archives are not accepted as updates.

See [readme.txt](readme.txt) for installation, release packaging, and development
instructions.
