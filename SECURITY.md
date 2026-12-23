# Security Policy

## Supported versions

Support starts at `2.0.0`. `middag-io/wordpress` is part of the `middag-php-*` library family, which shares the MAJOR version ([Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility)). Security fixes go to the latest MINOR of the current MAJOR. When the next MAJOR ships, the last MINOR of the previous MAJOR receives critical and high severity security fixes for 6 months, or until the end of life of the PHP or host version that motivated the new MAJOR, whichever comes first.

## Reporting a vulnerability

Do not open public issues, pull requests or discussions for security problems.

Report privately through either:

- GitHub private vulnerability reporting: **Report a vulnerability** under the repository's **Security** tab, or
- email to **security@middag.io**.

Include a description and its impact, steps to reproduce or a proof of concept, and the affected versions.

## What to expect

- **Acknowledgement** within 5 business days.
- **Triage:** we confirm whether the report is accepted and share our plan for a fix. There is no fixed deadline for the fix.
- **Coordinated disclosure:** please keep the report confidential until a fix is released.
- **Credit:** we credit reporters who want it once the issue is resolved.

## What the library does not defend against

- **Other code on the same site.** Every plugin runs in the same PHP process, with the same database user and the same files. The library does not isolate a plugin from another one.
- **Callbacks it did not register.** The library checks access on the routes and the callbacks that go through it. A hook, an AJAX action or a page that the plugin registers directly with WordPress checks its own access.
- **Requests outside its HTTP client.** The destination guard covers the client that the container provides, and not a direct call to `wp_remote_get()` or to cURL. See [Outgoing HTTP](API-STABILITY.md#outgoing-http-s11).
- **Files read outside the web server's rules.** The protected store encrypts and signs nothing. See [Protected store](API-STABILITY.md#protected-store).
- **What a message carries.** The queue and the failure table keep the content of a message in the database, in clear text. A payload carries ids, never personal data or a secret; the retention and the eraser are the plugin's. See [Messenger guarantees](API-STABILITY.md#messenger-guarantees).

This section adds no promise. What the library does guarantee, with the tests that prove it, is in [`API-STABILITY.md`](API-STABILITY.md), starting at [Access and CSRF guarantees](API-STABILITY.md#access-and-csrf-guarantees).
