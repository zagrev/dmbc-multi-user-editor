# dmbc-multi-user-editor

A custom WebSocket synchronization provider for Gutenberg collaboration.

The plugin keeps the Gutenberg editor and replaces its default synchronization
transport with a Hocuspocus WebSocket provider. It requires the experimental
real-time collaboration feature from the Gutenberg plugin; this feature is not
enabled by default in WordPress core. Enable it in the Gutenberg plugin's
**Settings → Writing** screen.

## Setup

Run `composer install` in this directory, then activate **dmbc-multi-user-editor**
in WordPress. Build the browser bundle first by running `npm ci && npm run build`
in `assets/`. Requires WordPress 6.0+ and PHP 8.0+.

Set the WebSocket server URL under **Settings → DMBC Editor**. Production
installations must use `wss://`; local `ws://localhost` is permitted for
development. Add a random `DMBC_EDITOR_JWT_SECRET` of at least 32 characters to
`wp-config.php`; the collaboration server must use the same secret to validate
the short-lived, per-post authorization tokens.

The plugin-side transport is implemented here; the separate server must verify
JWT signatures and room claims, persist Gutenberg's Yjs document format and WAL,
and mediate out-of-band post writes before this setup is safe for production.
The current server scaffold does not yet implement those design requirements.

## Updates and releases

Git origin: `git@github.com:zagrev/dmbc-multi-user-editor.git`.

Updates use Composer-managed Plugin Update Checker and the
[GitHub repository](https://github.com/zagrev/dmbc-multi-user-editor).
Publish a versioned GitHub release with a `dmbc-multi-user-editor.zip` asset
containing the plugin folder and production `vendor/` dependencies.
Source-only archives are not accepted as updates.

See [readme.txt](readme.txt) for installation, release packaging, and development
instructions.
