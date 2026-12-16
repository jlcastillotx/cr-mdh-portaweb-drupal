# Next.js Canvas Bridge

This module exposes signed server-to-server routes for Drupal Canvas pages:

- `GET /api/canvas-bridge/pages/{canvas_page_id}` reads the latest revision
  after checking the mapped editor's page and field edit access. Component
  inputs are returned in Drupal Canvas's optimized, collapsed form.
- `GET /api/canvas-bridge/pages-list/{offset}` returns a paginated list of
  pages that the mapped editor can edit.
- `PATCH /api/canvas-bridge/pages/{canvas_page_id}` saves a draft revision or
  explicitly publishes one.

These are not browser APIs: callers must provide a signed, short-lived JWT in
the `X-Canvas-Bridge-Assertion` header. The custom header keeps the assertion
separate from Drupal's OAuth `Authorization: Bearer` authentication.

Configure `NEXTJS_CANVAS_BRIDGE_KEYS` as a JSON object mapping key IDs to
random secrets of at least 32 bytes, and configure
`NEXTJS_CANVAS_BRIDGE_AUDIENCE` to the exact audience used by the Next.js
server. Keep the keys in the deployment secret manager. Assertions use HS256
and must contain `iss`, `sub`, `aud`, `iat`, `exp`, `jti`, `method`, `path`,
and `body_sha256` claims. The method, path, and SHA-256 digest are verified
against the exact request. Assertions expire within 120 seconds and each
`(issuer, jti)` can only be used once. Drupal allows up to 30 seconds of
clock skew for `iat`; keep the Next.js and Drupal host clocks synchronized.

The shared assertion verifier is also used by the external identity mapping
endpoint, `POST /api/authentication-user-mapping/resolve`. Its `iss` and `sub`
claims identify the normalized external principal; the signed JSON request body
may contain an optional `email` only when the Next.js authentication layer has
verified that address. The exact HTTP method, path, and body bytes must match
the signed `method`, `path`, and `body_sha256` claims. Each assertion is
single-use, including for this endpoint. Do not send assertions from browser
code, and do not include external roles or groups as a source of Drupal access.

When `sub` is a Drupal user's UUID, the bridge resolves it directly to that
active account; no separate identity mapping is needed. Other trusted external
identities can use `identity_mappings` in `nextjs_canvas_bridge.settings`, as a
list of `issuer`, immutable `subject`, and Drupal `uid` records. The module
rejects unmapped or inactive accounts and performs entity, field, and
moderation transition checks as the resolved account.

Enabling the module installs a dedicated `canvas_page_editorial` workflow for
Canvas pages. Grant mapped editor roles `edit canvas_page` (as required by the
site's entity access configuration) and the precise transition permissions:

- `use canvas_page_editorial transition create_new_draft`
- `use canvas_page_editorial transition publish`

Draft saves create non-default revisions and preserve the current published
revision. Publishing is a separate request and creates a published revision.
The endpoint rejects stale base revision IDs, invalid component data, missing
workflow configuration, unauthorized transitions, and reused assertions
without writing content. Valid expanded default static component inputs are
normalized to Drupal Canvas's collapsed storage form before validation.

The request JSON accepts `action` (`save_draft` or `publish`) and
`baseRevisionId`. Draft saves may additionally include `title`, `components`,
`description`, `pageVariant`, or `path`, using Drupal Canvas's content field
shape. A publish request must not include content fields.

Run the Drupal HTTP-kernel smoke test against an installed local site with:

```sh
drush php:script web/modules/custom/nextjs_canvas_bridge/scripts/canvas-bridge-smoke.php
```

The script creates a minimal test page and uniquely named editor accounts. It
checks mapped page listing and reads, draft visibility to a second editor,
stale-revision rejection, draft/publish behavior, and cleanup. The temporary
page, accounts, roles, identity mappings, and workflow assignment are restored
after the run.
