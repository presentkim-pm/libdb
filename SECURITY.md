# Security policy

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Use GitHub's private vulnerability reporting: open the
[Security tab of the repository](https://github.com/presentkim-pm/libdb/security) and choose **Report a vulnerability**
(direct link: <https://github.com/presentkim-pm/libdb/security/advisories/new>). Only the maintainer can see the report.
Say which libdb version you used, what you did, and what happened; a failing test or a short plugin that shows it helps
most.

## What to expect

libdb has one maintainer, so these are best-effort targets, not guarantees:

| Step | Target |
|------|--------|
| You get an answer that the report arrived | within 7 days |
| You hear whether it is confirmed, and how serious it is | within 14 days |
| A fix is released, or an advisory with a workaround is published | within 90 days of the report |

A confirmed problem is fixed in a patch version and published as a GitHub security advisory, with an entry in the
[Changelog](CHANGELOG.md). The advisory is made public when the fix is released, or after 90 days at the latest; if you
plan to publish your own write-up, please wait until then and tell me the date you have in mind. If the 90 days are
not enough for a hard problem, I will say so in the report before they run out. You are credited in the advisory unless
you ask not to be.

## Supported versions

Only the **latest minor version** (`0.x` while libdb is pre-1.0) gets fixes, security fixes included: when `0.3.0` is out,
`0.2.x` gets no more releases. A security or data-loss fix may also be released for the previous minor when the upgrade is
not trivial, and the advisory says so. See [Stability](docs/stability.md#support-window).

## What counts

A vulnerability is a way to make libdb run SQL that the plugin did not write (for example through a name, a list
parameter or a value that is not bound as a parameter), to read or change another plugin's data through libdb, or to leak
the database password (for example in an exception message or a log). Data-loss bugs without an attacker are fixed the
same way and flagged in the Changelog, see [Stability](docs/stability.md#security-reports-and-data-loss-fixes).

How to write queries that cannot be injected (and the few things libdb cannot check for you, such as SQL that you build by
concatenation) is in [Injection-safe queries](docs/security.md). A report about such a case in a plugin is not a libdb
vulnerability; one about libdb sending text as SQL that your code passed as a value is.
