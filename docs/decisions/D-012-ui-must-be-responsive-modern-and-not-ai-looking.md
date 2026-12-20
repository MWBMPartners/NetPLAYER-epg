# D-012: What standard must the PHP user interface meet?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in a follow-up message after the planning session.
**Status:** In force (first half only; see the note at the end)
**Supersedes:** none

## Question (plain words)
What must the admin and any other PHP-built user interface look like and follow?

## Answer
Every PHP-built interface must be fully responsive (works properly on phones, tablets and desktops), use modern, professional design that does not look AI-generated or sloppy, and follow current industry standards, including valid HTML5. This sits on top of standards B3 (web), B6 (accessibility) and the polish check C6.

## What this rules out
Fixed-width desktop-only pages, template-looking generic AI styling, outdated or invalid markup.

## Where it is implemented
M8 admin UI issues (#61 to #65), M6 logo review screen (#54), Swagger viewer (#60). Checked by the C6 polish check before each PR and release.

## Note
The owner's message continued "All code, including but not limited to HTML, PHP, JavaScript, SQL, CSS, XML, etc" and was cut off. The rest is not recorded until the owner completes it (see issue #14 comment).
