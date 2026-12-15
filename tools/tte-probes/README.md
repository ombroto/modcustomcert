# TTE probe scripts — partial, executed evidence

These are the hand-built probe scripts and one-line mutants used to verify the
**final fix wave** of the `tte-no-stored-passphrase` branch (the six review
findings plus the version bump: commits `78297a4`..`086f16b`).

## Read this before you trust them

**They are not a test suite and they are not this branch's coverage.**

- They cover **only the final fix wave**. The probes written for tasks 1–11 ran
  in per-session scratch directories that have since been cleared and are gone.
  What survives here is one wave's worth out of a branch's worth.
- They are **not run by CI** and nothing keeps them in step with the code. A
  probe that still passes a year from now may be passing because it no longer
  reaches the code it names.
- They are kept under `tools/` deliberately: `tools/` is excluded from every
  release zip, so none of this reaches a Moodle site.

## Why they exist at all

**Every PHPUnit test on this branch shipped unexecuted.** PHPUnit cannot run on
the machine this branch was written on: no `vendor/`, no test dataroot, and
`fileinfo`, `gd`, `mbstring`, `openssl`, `sodium` and `sqlite3` are blocked by
Windows Application Control. So the PHPUnit tests in `element/tte/tests/` are
unverified by anything, and these probes are the only code on the branch that
was ever actually executed against the real implementation.

A probe here imports and calls the real class. Where it asserts a predicate, the
accompanying `mutants*.py` breaks that real line and shows the probe going RED,
then restores it — because twice on this branch a probe hand-copied the predicate
it claimed to test, stayed green when the real predicate was mutated, and proved
nothing.

A live `pdo_mysql` connection to the local Laragon MySQL 8.4.3 does work from
that PHP build, so the queue and ordering probes ran against a real database
with the real SQL, not stubs. The browser-side probes (`probe4.js`, `probe5.js`)
stub `fetch`, `FormData` and `setTimeout` and have **never run in a browser**.

## The standing requirement

None of this replaces running the suite. Before this reaches learners, the
PHPUnit tests need to run once on a machine that can run them.
