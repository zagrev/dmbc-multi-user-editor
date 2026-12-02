# Research: Existing Tools for a Multi-User Gutenberg Replacement Editor

**Research date:** 2026-11-29

Goal: identify existing tools, libraries, and projects that could support building a
web-based **multi-user (real-time collaborative) editor** that acts as a **drop-in
replacement for the Gutenberg block editor** in WordPress.

## Summary

- **Gutenberg can be embedded outside WordPress.** All the core packages are
  GPL-2.0-or-later and actively released. Isolated Block Editor, Blocks Everywhere,
  Gutenberg Desktop, and Laraberg all do this.
- **WordPress core now ships collaboration infrastructure for Gutenberg, but not a
  finished feature.** Real-time collaboration (RTC) was pulled from WordPress 7.0 in
  May 2026 and remains an experiment in the Gutenberg plugin. Core direction has
  shifted to a server-aware approach, prototyped in `WordPress/gutenberg-sync-engines`.
- **The most direct path is probably to extend Gutenberg, not replace it.** Keep
  Gutenberg's editor and use its `sync.providers` filter to plug in a Yjs WebSocket
  backend (Hocuspocus or y-websocket-server) with WordPress-issued JWTs.
  Automattic's open-source VIP RTC plugin already does exactly this.
- **If you want a different editor, the ready-made collaborative stack is Tiptap or
  BlockNote with Hocuspocus.** Neither speaks Gutenberg's block grammar, so it is
  not a drop-in replacement without a serializer/parser.

---

## 1. Gutenberg as a reusable library and WordPress's own RTC work

### 1.1 Gutenberg npm packages

| Package | Latest | Published | License | Weekly downloads |
|---|---|---|---|---|
| `@wordpress/block-editor` | 20.1.0 | 2026-11-18 | GPL-2.0-or-later | ~329k |
| `@wordpress/blocks` | 17.2.0 | 2026-11-18 | GPL-2.0-or-later | — |
| `@wordpress/components` | 45.0.0 | 2026-11-18 | GPL-2.0-or-later | ~852k |
| `@wordpress/block-library` | 12.2.0 | 2026-11-18 | GPL-2.0-or-later | — |
| `@wordpress/editor` | 16.2.0 | 2026-11-18 | GPL-2.0-or-later | — |
| `@wordpress/core-data` | 9.2.0 | 2026-11-18 | GPL-2.0-or-later | — |
| `@wordpress/sync` | 3.2.0 | 2026-11-18 | GPL-2.0-or-later | — |

- Roughly two-week release cadence; `WordPress/gutenberg` has ~11.8k stars and is
  actively developed.
- **Requirements:** `@wordpress/block-editor` needs React 18 or 19 as a peer
  dependency and Node >= 22.13 for tooling.
- **Standalone use is feasible.** GPL-2.0-or-later means a distributed product built
  on it must itself be GPL-compatible.
- **Dependency risk:** Gutenberg relies on private APIs. For example,
  `@wordpress/sync` was un-registered as a WordPress script and is now bundled per
  consumer (sync CHANGELOG 2.0.0, 2026-10-07).

### 1.2 Projects that embed Gutenberg

**Isolated Block Editor (IBE)** — `Automattic/isolated-block-editor`

- v2.31.0 (2026-10-21), GPL-2.0-or-later, ~412 stars, ~1k weekly npm downloads.
- Maintained but low-velocity; README says "experimental". Pins
  `@wordpress/block-editor` 14.19.0, lagging current Gutenberg (20.x) by several majors.
- Supports multiple on-screen instances; the `iso-gutenberg.php` loader can run it
  on a WordPress site outside wp-admin.
- **Its Yjs collaboration code was removed in 2023** (issue #201). Open collab-era
  issues (#58, #113) document the hard problems:
  - active rich-text formats reset on peer edits;
  - concurrent editing of nested lists unsupported;
  - caret flicker in Columns/Group blocks.
- **Fit:** useful as a reference for non-wp-admin hosting; lags current Gutenberg
  and has no collaboration.

**Other embedders**

| Project | Notes |
|---|---|
| Blocks Everywhere (`Automattic/blocks-everywhere`, GPL-3.0) | Active (pushed 2026-10-21) |
| Gutenberg Everywhere (Chrome extension) | Pushed 2026-09-11 |
| Gutenberg Desktop (GPL-2.0) | Pushed 2026-08-07 |
| P2 | Automattic product built on IBE |
| Laraberg (`VanOns/laraberg`, GPL-3.0) | Gutenberg in Laravel; 1,370 stars but last push 2024-12-17 (low activity) |
| Drupal Gutenberg (Frontkom) | Maps blocks to Drupal fields; no collaboration |

### 1.3 WordPress's own RTC: `@wordpress/sync` and core-data

**Architecture** (from `packages/sync/CODE.md`):

- Each synced entity gets its own `Y.Doc` with two root `Y.Map` entries:
  `document` (the record) and `state` (schema version plus `savedAt`/`savedBy`).
- Providers are **pluggable via the `sync.providers` filter**.
- Persistence stores a serialized Conflict-free Replicated Data Type (CRDT) doc in post meta `_crdt_document`.
- Undo uses a per-entity Yjs `UndoManager`.

**Block binding** (`packages/core-data/src/utils/crdt-blocks.ts`, `YBlockRecord`):

- Blocks are a `Y.Array` of `Y.Map` entries; each block has `attributes` as a
  `Y.Map` and `innerBlocks` as a nested `Y.Array`.
- Rich-text attributes are stored as `Y.Text` and converted to/from Gutenberg's
  `RichTextData`. This is a custom binding, not y-prosemirror.
- **This is the main reference implementation for binding Yjs to a Gutenberg-style
  block tree.**

**Default transport** (HTTP polling provider):

- Polls a single REST endpoint, `POST /wp-sync/v1/updates`; 4 s interval alone,
  1 s with collaborators. Server compacts after 50 stored updates.
- Updates are opaque base64 Yjs binary — the PHP side cannot parse them.
- Permission check is `current_user_can('edit_post', $id)`.
- Awareness is stored per room and expires after 30 s of no polling.

**Provider contract:**

- A provider creator takes `{objectType, objectId, ydoc, awareness, Y}` and
  returns `{destroy, on}`; `on` emits `connecting` / `connected` / `disconnected`.
- A provider **must use the editor's Yjs instance (`Y`)**, not its own copy. Two
  Yjs instances on one doc cause silent corruption (yjs/yjs#438).

**Timeline:**

| Date | Event |
|---|---|
| 2023-07 | Tracking issue `WordPress/gutenberg#52593` "Sync Engine and Real-Time Collaboration" opened (still open) |
| 2025-01 | Kevin Jahns (Yjs author) PR #68483 "Reliable sync with the backend" (still open) |
| 2025-10 | WordPress VIP customers get RTC beta |
| 2026-03-10 | RTC dev note: collaboration disabled with classic meta boxes; only registered post meta with `show_in_rest` is synced |
| 2026-04-01 | Dev note on building a custom sync provider (y-websocket example + token-auth pattern) |
| 2026-05-08 | **RTC removed from WordPress 7.0** (race conditions, server load, fuzz-test bugs) |
| 2026-05-08 | Performance analysis: custom-table storage ~52% faster than post-meta |
| 2026-06-03 | 7.1 collaborative-editing outreach program announced |
| 2026-09-18 | "Moving to a server-aware approach for collaboration" |
| 2026-10-14 | Sync-engines guide published |

**Server-aware prototypes** (`WordPress/gutenberg-sync-engines`, created 2026-08):

- **yjs-server:** Yjs in browsers with a PHP port (`alecgeatches/y-php`, a
  byte-compatible PHP port of Yjs 13.6.31) validating on the server.
- **DE-RTC:** three-way merge on autosave (~every 10 s), not live-cursor.
- **intent-log:** OT-style intent messages with a server-held log.
- Transports: HTTP polling + WebRTC advisory channel, SSE, SSE daemon, bundled PHP
  websocket daemon (`wp collaboration sync-server`). Requires WP 7.0+ and the
  Presence API plugin; ships a modified Gutenberg copy.
- Explicitly "a decision tool, not a solution" — APIs may change.

**`WordPress/presence-api`** (v0.20.2, GPL-2.0, active):

- Dedicated `wp_presence` table with 150 s TTL; moves post locks out of post meta;
  admin-bar presence UI.

**Assessment:** the client-side Yjs infrastructure is real, usable now, and
replaceable (pluggable transport). The core-blessed server story is undecided —
a moving target, but also an opportunity. Core's concerns identify what a custom
backend must handle: per-edit authorization and a plan for edits made outside the
editor.

---

## 2. CRDT and sync engines

| Tool | What it is | Maturity (2026-11) | License | Fit |
|---|---|---|---|---|
| **Yjs** | CRDT with shared types (Text/Map/Array/XML) | 23.1k stars, v13.6.33, ~16.4M weekly downloads | MIT | **Best.** Gutenberg's sync layer is built on it; every major editor has a binding |
| **y-websocket / y-websocket-server** | Reference WebSocket provider + basic server | y-websocket 3.1.0, ~1.5M weekly downloads | MIT | Good; named by core docs, deployed by WordPress VIP. Server has no built-in auth/persistence |
| **y-webrtc** | Peer-to-peer provider | Last push 2024-04 | MIT | WordPress docs advise against it; shared-password access control is bypassable |
| **Hocuspocus** (Tiptap) | Yjs WebSocket server with auth hooks, persistence, Redis scaling, webhooks | v4.9.0, 2.7k stars, ~2.2M weekly downloads | MIT | **Best production server** for a custom provider (`onAuthenticate`, persistence hooks; runs on Node/Bun/Deno/CF Workers) |
| **y-sweet** (Jamsocket) | Rust Yjs server persisted to S3 | 1k stars, slower activity | MIT | Simple, self-hostable; maintenance risk |
| **y-crdt / Yrs** | Rust port of Yjs | 2.2k stars, active | MIT | Useful for a native server; Python binding `ypy` is archived |
| **PartyKit** | Cloudflare Durable Object framework with `y-partykit` | 5.8k stars, slow release cadence | MIT / ISC | Edge-hosted option; post-acquisition roadmap unverified |
| **Liveblocks** | Hosted realtime platform with Yjs provider, comments, presence | `@liveblocks/yjs` 3.25.2, ~246k weekly downloads | Client Apache-2.0; service proprietary SaaS | Fastest to ship; third-party dependency, per-seat cost, data leaves your infra |
| **Automerge / automerge-repo** | JSON-document CRDT (Rust core) | automerge 3.5.0 | MIT | Strong versioning/history; small editor-binding ecosystem |
| **Loro** | Rust CRDT with rich-text and tree types | 1.19.1, 6.3k stars, ~272k weekly downloads | MIT | Best-maintained non-Yjs option; ProseMirror binding pre-1.0; smaller ecosystem |
| **ElectricSQL** | Postgres-to-client sync | Active | Apache-2.0 | Row/shape sync, not a text CRDT; doesn't fit WordPress/MySQL or block-level text collab |

**Key takeaway:** Yjs dominates. Lexical's, Slate's, Tiptap's, BlockNote's, Plate's
and Gutenberg's collaboration are all Yjs-based. If Gutenberg is in the stack, Yjs
is effectively mandatory because `@wordpress/sync` is Yjs-based.

**Warning:** Yjs "hides" conflicts — one user's change silently wins for same-field
edits. WordPress's server-aware approach exists partly because of this.

---

## 3. Rich-text and block editor frameworks with collaboration

| Framework | Block model | Collaboration | Maturity (2026-11) | License | Fit |
|---|---|---|---|---|---|
| **Tiptap v3** (ProseMirror) | Headless nodes/marks; blocks are what you build | Official `@tiptap/extension-collaboration` + `-collaboration-caret` via `@tiptap/y-tiptap`; Hocuspocus backend; paid Cloud option | 3.35.1, 39k stars, ~35.9M weekly downloads | MIT (core + collab) | **Best collaborative foundation**; you build the Gutenberg-style block UI yourself |
| **BlockNote** | Notion-style blocks, JSON document | Built in: `withCollaboration` with a Yjs provider, cursors, comments | 0.57.0, 10.4k stars, ~1.08M weekly downloads | Core MPL-2.0; "XL" packages GPL-3.0/commercial | **Best out-of-the-box block UX with collab.** Not Gutenberg-compatible; pre-1.0 API churn |
| **Lexical** (Meta) | Node tree | `@lexical/yjs` (~7.8M weekly downloads) | 0.53.0, 24k stars, very active | MIT | Solid; you build the block UX; collab is lower-level than Tiptap's |
| **Slate / Plate** | JSON tree | `@slate-yjs/core` (community); `@platejs/yjs` | Slate pre-1.0 "beta"; Plate 16.7k stars | MIT | Block-friendly data model; slate-yjs community-maintained |
| **Editor.js** | Block editor, JSON output | **No official collaboration** | 2.31.7, 32k stars | Apache-2.0 | Closest to Gutenberg's UX idea, but no sync layer — weak fit |
| **ProseMirror** | Schema-based document | `prosemirror-collab` (OT, stale); in practice y-prosemirror | y-prosemirror 1.3.7; new `@y/prosemirror` 2.0 pre-release | MIT | Foundation for Tiptap and BlockNote |

**None of these implements WordPress's serialized block grammar**
(`<!-- wp:paragraph -->`). Saving into `post_content` requires a converter, and
anything outside Gutenberg's core blocks (third-party and server-rendered blocks)
would have to be re-implemented. That is the central cost of replacing the editor.

---

## 4. Prior art for collaborative WordPress editing

- **`Automattic/vip-real-time-collaboration`** (active, 38 stars) —
  **the closest existing reference for this project.**
  - Requires WP 6.7+, PHP 8.2+, Gutenberg v23.8.0+. Node WebSocket server lives in
    the repo, deployed separately.
  - Replaces the polling provider via `sync.providers`; uses y-websocket with JWT
    tokens minted from a WordPress REST endpoint.
  - Per-post permission checked via `edit_post` through a `sync_post` capability.
  - v0.2.1 is stable; will only receive critical security fixes.
- **WordSocket** (WP.org, 0 installs): registers a WebSocket Yjs provider when RTC
  is available, but connects to the hosted WPSignal service.
- **Multicollab** (~300 installs): inline comments and editorial workflow, not
  real-time co-editing.
- **`pento/claudaborative-editing`** (GPL-2.0): MCP server for real-time co-editing
  between Claude Code and humans in Gutenberg — shows how an external agent can
  join an RTC session.
- **Post locking:** core's default single-user model; presence-api modernizes it.
- **IBE's Yjs code (2021–2023):** the Automattic precedent for Yjs-on-Gutenberg;
  hit hard problems with nested blocks and formatting, later removed.
- **Not found:** any mature third-party plugin providing production multi-user
  Gutenberg editing independent of the core RTC experiment. **That gap is the
  opportunity.**

---

## 5. Backend and server pieces

### Authentication and authorization (ranked)

1. **Short-lived JWT from a WordPress REST endpoint, verified by the WebSocket
   server.** Tokens encode user ID, entity type/ID, and permitted actions;
   re-auth on reconnect and rotate tokens. This is the documented WP pattern and
   what the VIP plugin does.
2. **WordPress cookie + nonce** for REST calls (`wp.apiFetch` carries the nonce).
   Use only to mint the token, never on the WebSocket itself.
3. **Application Passwords** for non-browser clients (CLI, agents, scripts).

### Server options

- **Hocuspocus:** best match — `onAuthenticate`, `onLoadDocument`,
  `onStoreDocument` hooks; MIT; Redis extension for scale-out.
- **y-websocket-server:** simplest; you add auth and persistence yourself.
- **y-sweet / Liveblocks:** managed persistence at the cost of a new vendor.
- **PHP-only (no Node):** the polling provider works on any host (1–4 s latency,
  PHP-worker load). A dedicated table with object-cache-backed awareness was ~52%
  faster than post meta in core's tests. `y-php` + the gutenberg-sync-engines PHP
  websocket daemon are early.

### Persistence of Yjs documents

- **In WordPress:** core-data stores a serialized CRDT doc in post meta
  `_crdt_document` (opt-in), protected by an `edit_post` auth callback.
- **External:** Hocuspocus database or S3 hooks.
- **Always:** reconcile with `post_content` on save. The Yjs doc and
  `post_content` diverge if anything edits the post outside the editor (REST,
  WP-CLI, imports). This is the main problem core's server-aware pivot names.

### Awareness and presence

- Use Yjs `Awareness` (y-protocols) carried by the provider; Gutenberg owns the UI.
- `WordPress/presence-api` covers site-wide presence, separate from per-document cursors.

### Security considerations (from core's own analysis)

- Per-edit attribution; capability checks (content laundering by
  non-`unfiltered_html` users); server-side validation of Yjs updates.

---

## Synthesis: most promising stack combinations

1. **Gutenberg + Yjs + a WebSocket backend** *(lowest risk, strongest compatibility — recommended)*
   - Keep Gutenberg; add a custom `sync.providers` provider.
   - Hocuspocus or y-websocket-server, with JWTs minted from a WP REST endpoint.
   - Reuse core-data's block-to-Yjs mapping and `_crdt_document` persistence.
   - Study `Automattic/vip-real-time-collaboration` as a working reference; pair
     with `presence-api` for post-level presence.
   - **Caveat:** depends on the RTC experiment, which core is redesigning. Pin
     Gutenberg versions and watch `gutenberg-sync-engines`.

2. **Gutenberg + Isolated Block Editor + your own Yjs layer** — only if you must
   run outside wp-admin. IBE lags Gutenberg and has no collaboration; you would
   re-implement what core-data now provides.

3. **Tiptap + Hocuspocus + custom block layer** — a real replacement editor, if
   Gutenberg compatibility can be dropped. Cost: block library, inserter,
   inspector, and a Gutenberg-grammar serializer/parser (the biggest work item).
   Gains: mature MIT collaboration, cursors and comments out of the box.

4. **BlockNote + Hocuspocus** — fastest block UX with collab out of the box.
   Needs a Gutenberg-block converter; pre-1.0; XL features GPL-3.0/commercial.

5. **Hosted shortcut:** Liveblocks or Tiptap Cloud instead of a self-hosted
   server. Tradeoffs: cost, data residency, vendor lock-in.

### Mapping to this project

- **`dmbc-multi-user-editor` (this plugin):** register a custom sync provider via
  the `sync.providers` filter and expose a REST endpoint that mints short-lived
  JWTs with per-post `edit_post` checks.
- **`dmbc-editor-server`:** host the Yjs WebSocket server (Hocuspocus recommended)
  that verifies those JWTs and persists documents.

---

## Gaps and uncertainties

- Not verified: Laraberg's pinned Gutenberg version; Drupal Gutenberg release
  cadence; Lexical collab docs (404); Plate's Yjs integration depth; Editor.js
  third-party collab bindings; Tiptap Cloud pricing; Liveblocks' exact
  open-source scope; PartyKit's post-Cloudflare roadmap.
- Several repos show "NOASSERTION" licenses on GitHub (Gutenberg, BlockNote, Yjs,
  y-sweet, Liveblocks); most were resolved via `package.json`, npm, or LICENSE files.
- `gutenberg-sync-engines` is "in active development" and "a decision tool, not a
  solution"; its API and design may change.

### Suggested follow-ups

- Read the VIP RTC plugin's `websocket-server/` and `inc/Auth/` code in detail.
- Prototype a Hocuspocus-backed provider against the current Gutenberg plugin.
- Read `docs/engine-comparison.md` in `gutenberg-sync-engines`.

## Key sources

- https://make.wordpress.org/core/2026/05/08/rtc-removed-from-7-0/
- https://make.wordpress.org/core/2026/06/03/announcing-a-collaborative-editing-outreach-effort-for-7-1/
- https://make.wordpress.org/core/2026/09/18/moving-to-a-server-aware-approach-for-collaboration/
- https://make.wordpress.org/core/2026/10/14/real-time-collaboration-a-guide-to-sync-engines/
- https://make.wordpress.org/core/2026/04/01/building-a-custom-sync-provider-for-real-time-collaboration/
- https://make.wordpress.org/core/2026/03/10/real-time-collaboration-in-the-block-editor/
- https://make.wordpress.org/core/2026/05/08/results-real-time-collaboration-performance-testing-analysis/
- https://github.com/WordPress/gutenberg (issue #52593, PR #68483, `packages/sync`, `packages/core-data`)
- https://github.com/WordPress/gutenberg-sync-engines
- https://github.com/WordPress/presence-api
- https://github.com/Automattic/vip-real-time-collaboration
- https://github.com/Automattic/isolated-block-editor
- https://github.com/ueberdosis/hocuspocus
- https://github.com/yjs/yjs
- https://www.blocknotejs.org/docs/features/collaboration
