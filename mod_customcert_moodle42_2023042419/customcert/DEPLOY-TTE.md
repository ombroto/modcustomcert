# Read this before upgrading mod_customcert on a site that signs with TTE

This copy of `mod_customcert` is **not stock**. Four of its own files were changed for
the TTE signing chain. Three of them exist so that learners are never emailed a
certificate that nobody has signed yet; the fourth cleans up after a deleted issue. The
TTE element (`element/tte/`) cannot do any of this on its own: by the time a certificate
is emailed, or an issue is deleted, the decision has already been taken inside the
module.

## The four files

| file | what was changed |
|---|---|
| `classes/task/email_certificate_task.php` | refuses to send, and refuses to set `emailed`, while a certificate carrying a TTE element is not completely signed |
| `classes/task/issue_certificates_task.php` | does not queue that mail when the issue is created; the mail is queued later, by the signing session, once the last official has signed |
| `classes/template.php` | serves the stored, fully signed PDF when there is one, and a watermarked PREVIEW when there is not; it no longer calls the signing service on a learner's behalf |
| `classes/external.php` | `delete_issue()` removes the signed document and the signature rows belonging to the issue it deletes, so neither is left behind with nothing pointing at it |

Each of the four reaches into `customcertelement_tte`, and none of them may do so
unguarded: `mod_customcert` ships without the subplugin nearly everywhere, and an
unguarded call there is a fatal error. Three of them use
`class_exists('\customcertelement_tte\signing_progress')`
(`email_certificate_task.php`, `issue_certificates_task.php`, `external.php`);
`template.php` is guarded differently, by `$e instanceof \customcertelement_tte\element`
collecting nothing when the class is absent, so the block that calls into the subplugin
is never entered. Either way the rule is the same: **no call into `element/tte/` from
this module without a guard in front of it.**

The `class_exists()` near the top of `classes/external.php` is **not** that guard: it is
about `core_external\external_api` on Moodle 4.1 and has nothing to do with TTE.

## What happens if you upgrade over them

**Installing a stock or newer `mod_customcert` overwrites all four and silently
restores the unheld email.** There is no error, no warning and nothing in the logs.
What you would see instead, days later, is this:

- learners receive, by email, a PDF stamped diagonally **PREVIEW** and banded along the
  bottom with **"BELUM DITANDATANGANI SECARA ELEKTRONIK — DOKUMEN INI BUKAN SERTIFIKAT
  SAH"**;
- each of those issues is marked `emailed = 1`, so nothing ever sends the real
  certificate afterwards. The correction has to be made by hand, per row;
- `element/tte/` keeps working perfectly throughout, so every check pointed at the TTE
  plugin looks healthy.

On this site the blast radius is not hypothetical: 243 of 269 activities have
`emailstudents = 1`, and `customcert/useadhoc = 0`, which means
`issue_certificates_task` runs the mail **inline** inside cron rather than as an adhoc
task (`classes/task/issue_certificates_task.php:228-232`).

Deleting an issue from the report is the one that does not wait for days: with
`classes/external.php` back to stock, the signed PDF and the signature rows of a deleted
issue stay behind, and a later issue for the same learner can be served that document
instead of its own.

## If you must upgrade

1. Upgrade into a copy, not over the live tree.
2. Re-apply the four changes above. Each file carries a `TTE DEPLOYMENT WARNING`
   comment block at the top naming what must survive, so a three-way merge puts the
   warning in front of whoever resolves it.
3. Check all four before letting cron run again. The cheapest check is to issue one
   certificate on a TTE activity and confirm no mail leaves until the last official has
   signed; then delete an issue of a signed certificate and confirm its stored PDF and
   its signature rows go with it.
4. Only then move the upgraded copy into place.

## The element's cache definitions

`element/tte/db/caches.php` declares the rate counters the plugin uses, including
`signfailurerate`, the hourly per-element signing-failure ceiling. Moodle only rescans a
plugin's `caches.php` when it detects an upgrade - `cache_helper::update_definitions()`
runs from inside `upgrade_noncore()` and nowhere else - so **a new cache definition needs
a version bump, or it is never registered.** `element/tte/version.php` is bumped whenever
`db/caches.php` gains a definition, which is the only thing that makes the definition
exist on a site that already holds the previous version. Do not "tidy up" a version bump
that looks like it changed nothing else.

If signing fails with `coding_exception: The requested cache definition does not exist.`,
that is this and nothing else: the site is running code that asks for a definition its
installed version never registered. Visit **Site administration → Notifications** to let
the upgrade run. If the version is already current and the error persists, purge caches
(**Site administration → Development → Purge caches**). Signing is refused while this is
true; nothing is signed wrongly and nothing is lost.

Nothing here changes behaviour for a certificate **without** a TTE element. Most
activities on this site have none, and their mail must keep flowing exactly as before —
that is why the hold is conditional on `template::has_tte_element()` rather than applied
across the board. Do not "simplify" it into an unconditional hold.
