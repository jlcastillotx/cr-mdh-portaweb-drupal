# Authentication User Mapping

This module resolves trusted external identities to Drupal users. Enable it
alongside `nextjs_canvas_bridge` to register the endpoint and its notification
queue worker.

## Resolve an identity

`POST /api/authentication-user-mapping/resolve` is a server-to-server endpoint.
Every request must include a short-lived signed assertion in the
`X-Canvas-Bridge-Assertion` header. The assertion must bind `iss`, `sub`,
`method`, `path`, and the SHA-256 digest of the exact request body. Assertions
are single-use. See the [Canvas bridge README](../nextjs_canvas_bridge/README.md)
for signing keys, audience, and the complete assertion contract. Never send
assertions or signing keys from browser code.

The body must be an empty JSON object or contain only an optional email:

```json
{"email":"verified.user@example.com"}
```

Only include an email when the authenticated frontend has verified it. Email
does not identify or link accounts. If another Drupal account already uses it,
the endpoint returns a conflict for manual review.

Successful responses do not disclose the Drupal UID:

```json
{"status":"pending","roles":[]}
```

```json
{"status":"active","roles":["approved_role"]}
```

An unknown identity creates an inactive account with no assigned roles and a
persistent issuer-subject mapping. Existing inactive accounts return `pending`
with no roles. Active accounts return their current Drupal role machine names,
excluding `anonymous` and `authenticated`. Roles or groups in external claims
are ignored. Existing `nextjs_canvas_bridge.settings:identity_mappings`
entries remain readable as legacy mappings; the module does not migrate or
rewrite them.

Common error statuses:

- `400`: malformed JSON, unsupported fields, invalid email, or query parameters.
- `401`: missing, invalid, expired, or request-mismatched assertion.
- `409`: replayed assertion, identity/email lock contention, duplicate email,
  conflicting mappings, or a mapping to a deleted account.
- `503`: the signed bridge or legacy mapping configuration is unavailable or
  invalid.
- `500`: identity persistence failed.

## Approve pending accounts

Administrators receive one notification for each newly provisioned identity at
the site email configured in **Configuration > System > Basic site settings**
(`system.site:mail`). The message links to the account's Drupal edit form. To
approve a user, review the account, assign only the required Drupal roles, and
activate it. The next identity-resolution request returns the current approved
roles. Duplicate-email conflicts must be reviewed manually; the module never
links accounts by email.

Notifications are queued as `authentication_user_mapping_notifications` so a
mail-delivery failure does not turn account creation into an ambiguous request.
Drupal cron must run to process them. For local development, run `drush cron`;
deployed environments should schedule Drupal cron or use the site's standard
queue runner. If the site email address is missing or mail delivery fails, the
queue item remains available for a later retry.

**Uninstalling this module deletes its identity-mapping table and all mappings
stored there.** Export or reconcile those links before uninstalling. Existing
legacy Canvas mappings are not stored in this table and are not removed.
