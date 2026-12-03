# Security policy

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Use GitHub's private vulnerability reporting: open the
[Security tab of the repository](https://github.com/presentkim-pm/libdb/security) and choose **Report a vulnerability**
(direct link: <https://github.com/presentkim-pm/libdb/security/advisories/new>). Only the maintainer can see the report.
Say which libdb version you used, what you did, and what happened; a failing test or a short plugin that shows it helps
most.

A confirmed problem is fixed in a patch version and published as a GitHub
security advisory, with an entry in the [Changelog](CHANGELOG.md).

## Supported versions

Fixes go into the latest minor version, and security fixes may also be released for the previous minor, see
[Stability](docs/stability.md#support-window).

## What counts

A vulnerability is a way to make libdb run SQL that the plugin did not write (for example through a name, a list
parameter or a value that is not bound as a parameter), to read or change another plugin's data through libdb, or to leak
the database password (for example in an exception message or a log). Data-loss bugs without an attacker are fixed the
same way and flagged in the Changelog, see [Stability](docs/stability.md#security-reports-and-data-loss-fixes).
