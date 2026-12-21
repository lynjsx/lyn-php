# Security Policy

## Reporting a vulnerability

Please do not open a public issue for security problems.

Report vulnerabilities privately through GitHub's private vulnerability reporting:
open https://github.com/lynjsx/lyn-php/security/advisories/new (or the **Security** tab of
the repository, then **Report a vulnerability**).

Include the affected version or commit, a description of the problem, and steps or a
proof of concept to reproduce it. We aim to acknowledge reports within 5 working days,
and to agree a disclosure date with you once a fix is ready.

## Supported versions

Security fixes are made on the latest release line only.

| Version | Supported |
|---------|-----------|
| 0.11.x  | Yes       |
| < 0.11  | No        |

## Scope

This policy covers the Composer package `lynjsx/lyn-php` (`src/`, the `lyn` CLI in `bin/`,
the Laravel integration in `src/Laravel`), the browser runtime in `runtime/`, the `lyn-hmr`
binary in `hmr/`. The editor extensions live in their own repositories,
[lynjsx/lyn-vscode](https://github.com/lynjsx/lyn-vscode) and [lynjsx/lyn-editors](https://github.com/lynjsx/lyn-editors). The apps in `examples/` and
`bench/` are demos: report problems in them too, but they are not supported releases.

Security-relevant defaults and what changed in recent audits are described in
`feedback/feedback3.md` and `feedback/hardening-baseline.md`.
