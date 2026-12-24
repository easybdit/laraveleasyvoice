# Security Policy

## Supported versions

Security fixes go into the latest release. Before 1.0, that is the latest 0.x minor.

| Version | Supported |
|---------|-----------|
| 0.4.x | ✅ |
| older 0.x | upgrade to the latest 0.x |

## Reporting a vulnerability

**Please do not open a public issue for a security problem.**

Report it privately on GitHub: open the repository's **Security** tab and click **Report a vulnerability**
(<https://github.com/easybdit/laraveleasyvoice/security/advisories/new>).

Please include:

- the package version and Laravel/PHP versions,
- what an attacker can do, and the steps to reproduce,
- any suggested fix, if you have one.

You will get a first answer within 7 days. Once a fix is released, the advisory is published with credit to you,
unless you prefer to stay anonymous.

## Scope

In scope: this package's code - the HTTP routes, session ownership and tenant checks, `AuthorizedTool`,
audio upload and playback, queued turns, realtime token minting, the browser clients.

Out of scope: problems in the speech or AI providers' own services, and an app's own configuration
(for example a public audio disk, or guest access switched on with `VOICE_ROUTES_ALLOW_GUEST=true`).
