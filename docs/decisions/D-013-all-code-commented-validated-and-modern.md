# D-013: What standard must all code in every language meet?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), completing the cut-off sentence in D-012. They chose all three options offered.
**Status:** In force
**Supersedes:** none (completes the note in D-012, which is never edited)

## Question (plain words)
The owner wrote "All code, including but not limited to HTML, PHP, JavaScript, SQL, CSS, XML, etc" and stopped. What should that say?

## Answer
All code, in every language used (HTML, PHP, JavaScript, SQL, CSS, XML and any other), must be:
1. Fully commented, as standard B1 requires (header with copyright, block and line comments, links to official docs; comments stripped from browser files in production only).
2. Validated and linted automatically in CI: HTML validator, CSS and JavaScript linters, `php -l` and PHPStan, SQL checks, XML against its schemas.
3. Modern and to industry standard in each language: current features and conventions, nothing deprecated or sloppy.

## What this rules out
Uncommented code, languages with no automatic check, deprecated constructs.

## Where it is implemented
CI skeleton (#15); applies to every code issue. B1 and B2 in `.llm-rules/standards/`.
