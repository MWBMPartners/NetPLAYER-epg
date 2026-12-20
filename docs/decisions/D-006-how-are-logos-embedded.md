# D-006: How are logos embedded?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in answer to a question in the first planning session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
How are logos embedded?

## Answer
Logo web addresses by default. Separate 'with-logos' files and an API option (?embed=logos) carry base64 copies as well. SVG (vector) preferred everywhere.

## What this rules out
Embedding in every file; never embedding. (XMLTV's icon field officially takes only a web address.)

## Where it is implemented
M6 logos, M7 exporters (#51, #55). Discussed on issue #55.
