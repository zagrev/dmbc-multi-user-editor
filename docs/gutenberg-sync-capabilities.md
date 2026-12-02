# Synchronization Capabilities in the Gutenberg WordPress Editor

**Research date:** 2026-11-29

A description of how real-time synchronization works in the Gutenberg block
editor today, based on the research in
[existing-tools-research.md](./existing-tools-research.md).

## Status: experimental, not shipped

Real-time collaboration (RTC) was slated for WordPress 7.0 but was **removed in
May 2026**, citing race conditions, server load, memory efficiency, and bugs
found through fuzz testing. It remains available as an **opt-in experiment in
the Gutenberg plugin** (Settings → Writing), and the underlying infrastructure
ships in the npm packages (`@wordpress/sync`, `@wordpress/core-data`).

## Architecture: `@wordpress/sync` + `@wordpress/core-data`

### Document model (Yjs CRDT)

- Each synced entity (e.g., a post) gets its own `Y.Doc` with two root maps:
  - `document` — the actual record
  - `state` — schema version plus `savedAt` / `savedBy`
- A sync manager handles `load`, `update`, `unload`, `getAwareness`, and
  `createPersistedCRDTDoc`.
- Undo/redo uses a per-entity Yjs `UndoManager`, so a user only undoes their
  *own* edits, not collaborators'.

### Block binding (`crdt-blocks.ts` in core-data)

- The block tree maps to a `Y.Array` of `Y.Map` entries.
- Each block's `attributes` is a `Y.Map`; `innerBlocks` is a nested `Y.Array`
  (recursion handles arbitrary nesting).
- Rich-text attributes are stored as `Y.Text` and converted to/from Gutenberg's
  `RichTextData`. This is a custom binding — not y-prosemirror — and gives
  character-level merging inside paragraphs.
- `YBlockRecord` in core-data is the main reference implementation for binding
  Yjs to a Gutenberg-style block tree.

## Transport: pluggable, HTTP polling by default

- Providers are swappable via the **`sync.providers` filter** — this is the key
  extension point for custom backends.
- The **default provider is HTTP polling**:
  - `POST /wp-sync/v1/updates`
  - 4 s interval when editing alone, 1 s with collaborators
  - the server compacts updates once more than 50 are stored
- Updates travel as opaque base64 Yjs binary — the PHP side cannot inspect or
  validate them (a known weakness).
- Permission check on the endpoint is `current_user_can('edit_post', $id)`.

### Provider contract

- A provider creator receives `{objectType, objectId, ydoc, awareness, Y}` and
  must return `{destroy, on}`.
- `on` must emit `connecting`, `connected`, or `disconnected`.
- A provider **must use the editor's own Yjs instance (`Y`)**, not its own copy.
  Two Yjs instances operating on one doc cause silent corruption
  (see [yjs/yjs#438](https://github.com/yjs/yjs/issues/438)).

## Presence and awareness

- Yjs's `Awareness` protocol (y-protocols) carries cursors and user presence;
  the editor renders collaborator carets and avatars.
- With the polling provider, awareness state expires after 30 s of inactivity.
- The separate [`WordPress/presence-api`](https://github.com/WordPress/presence-api)
  plugin adds a dedicated `wp_presence` table (150 s TTL), moves post locking
  out of post meta, and provides an admin-bar presence UI.

## Persistence and security

- The serialized CRDT doc is stored in post meta `_crdt_document` (opt-in),
  guarded by an `edit_post` capability check.
- **Known gap:** the Yjs doc and `post_content` can diverge if anything edits
  the post outside the editor (REST, WP-CLI, imports).
- Only registered post meta with `show_in_rest` is synced.
- Collaboration is disabled when classic meta boxes are present.
- Core's own performance testing found a dedicated custom table with
  object-cache-backed awareness was ~52% faster than post-meta storage.

## Where it's heading: server-aware sync

Core concluded that browser-only CRDT merging has three unsolved problems:

1. the server cannot attribute who wrote what ("content laundering");
2. non-browser clients (REST, WP-CLI, scripts) cannot participate;
3. the server cannot mediate dropped connections.

The current direction is **server-aware synchronization**, prototyped in
[`WordPress/gutenberg-sync-engines`](https://github.com/WordPress/gutenberg-sync-engines)
with three candidate engines:

| Engine | Approach |
|---|---|
| **yjs-server** | Yjs in browsers with server-side validation via a PHP port of Yjs (`alecgeatches/y-php`) |
| **DE-RTC** | Three-way merge on autosave (~every 10 s); not live-cursor |
| **intent-log** | OT-style intent messages with a server-held log |

Transports under evaluation: HTTP polling with a WebRTC advisory channel, SSE,
an SSE daemon, and a bundled PHP websocket daemon
(`wp collaboration sync-server`). The repo is explicitly "a decision tool, not
a solution" — its APIs may change.

## Practical upshot for this project

The client-side machinery — Yjs document model, block binding, undo,
awareness, and pluggable providers — is real and usable now. The unstable part
is the server story, which is exactly where a custom WebSocket backend (the
`dmbc-editor-server` repo) can plug in via the `sync.providers` filter, with
WordPress minting short-lived JWTs for authentication (the pattern used by
[`Automattic/vip-real-time-collaboration`](https://github.com/Automattic/vip-real-time-collaboration)).

## Key sources

- https://make.wordpress.org/core/2026/05/08/rtc-removed-from-7-0/
- https://make.wordpress.org/core/2026/03/10/real-time-collaboration-in-the-block-editor/
- https://make.wordpress.org/core/2026/04/01/building-a-custom-sync-provider-for-real-time-collaboration/
- https://make.wordpress.org/core/2026/09/18/moving-to-a-server-aware-approach-for-collaboration/
- https://make.wordpress.org/core/2026/10/14/real-time-collaboration-a-guide-to-sync-engines/
- https://make.wordpress.org/core/2026/05/08/results-real-time-collaboration-performance-testing-analysis/
- `WordPress/gutenberg` — `packages/sync/CODE.md`,
  `packages/core-data/src/utils/crdt-blocks.ts`,
  `packages/sync/src/providers/http-polling/README.md`
