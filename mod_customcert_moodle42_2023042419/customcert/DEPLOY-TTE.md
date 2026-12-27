# Read this before upgrading mod_customcert on a site that signs with TTE

This copy of `mod_customcert` is **not stock**. Several of its own files were changed for
the TTE signing chain, in three groups: so that learners are never emailed a certificate
that nobody has signed yet, so that deleting an issue also deletes what was signed for it,
and so that the verification page does not call an unsigned certificate verified. The TTE
element (`element/tte/`) cannot do any of this on its own: by the time a certificate is
emailed, an issue is deleted or a code is verified, the decision has already been taken
inside the module.

The count is deliberately not in this heading. It has been wrong twice.

## The files that are not stock

### Holding the email

| file | what was changed |
|---|---|
| `classes/task/email_certificate_task.php` | refuses to send, and refuses to set `emailed`, while a certificate carrying a TTE element is not completely signed |
| `classes/task/issue_certificates_task.php` | does not queue that mail when the issue is created; the mail is queued later, by the signing session, once the last official has signed |
| `classes/template.php` | serves the stored, fully signed PDF when there is one, and a watermarked PREVIEW when there is not; it no longer calls the signing service on a learner's behalf |

### Deleting an issue

An issue owns two things outside its own row: a signed PDF in the
`customcertelement_tte/signedcertificate` file area and a set of rows in
`customcert_tte_signature`, both keyed by the issue id. Deleting the row alone leaves
both behind with nothing pointing at them, and because issue ids are reused when a site
is restored, a later learner's certificate can then be served a document signed for
somebody else.

| file | what was changed |
|---|---|
| `classes/certificate.php` | **holds the shared method, `certificate::delete_issues()`.** It deletes the issue rows, the signed documents and the signature rows together, and it is the only place in the module allowed to delete an issue row directly |
| `view.php` | the report's bin icon - the ordinary way issues are deleted on this site - calls that method instead of `delete_records('customcert_issues', ...)` |
| `classes/external.php` | `delete_issue()` calls it too |
| `lib.php` | `customcert_delete_instance()` and `customcert_reset_userdata()` call it. The reset loops per activity, because the signed documents live in the activity context |
| `classes/privacy/provider.php` | all three deletion methods call it. An erasure request that leaves the signed PDF behind has not erased the certificate: the document carries the learner's name |

That is five files for one method on purpose. **Adding a sixth path that deletes an issue
means calling `certificate::delete_issues()`, not writing another `delete_records()`.**
`element/tte/tests/issue_deletion_test.php` enforces this: one of its tests reads every
PHP file in the module, comments stripped, and fails on a bare
`delete_records('customcert_issues', ...)` anywhere but `classes/certificate.php` and
`db/upgrade.php` (whose steps are history and already ran).

Each of the changed files reaches into `customcertelement_tte`, and none of them may do
so unguarded: `mod_customcert` ships without the subplugin nearly everywhere, and an
unguarded call there is a fatal error. Most use
`class_exists('\customcertelement_tte\signing_progress')`
(`email_certificate_task.php`, `issue_certificates_task.php`) or
`class_exists('\customcertelement_tte\signed_store')` (`certificate.php`);
`template.php` is guarded differently, by `$e instanceof \customcertelement_tte\element`
collecting nothing when the class is absent, so the block that calls into the subplugin
is never entered. `view.php`, `lib.php`, `external.php` and `privacy/provider.php` need
no guard of their own, because the only thing they call is `certificate::delete_issues()`,
which carries one. Either way the rule is the same: **no call into `element/tte/` from
this module without a guard in front of it.**

### Verifying a certificate

Stock `verify_certificate.php` treats a code found in `customcert_issues` as proof and
says **Verified**. On a TTE template that row exists from the day the certificate is
issued, days or weeks before anybody signs it, so the one endpoint whose entire purpose is
attesting that a document is genuine was vouching for documents that were not. A partly
signed chain is the same problem: the stored PDF is real, unmarked, and not valid.

| file | what was changed |
|---|---|
| `classes/certificate.php` | also holds `certificate::describe_tte_signature()`, the one place that asks whether a verified code names a finished document. Returns null for a certificate with no TTE element, so those verify exactly as before |
| `verify_certificate.php` | selects the template id, its context id and the issue code, and asks that method about every match. This covers both the activity page and the site-wide form, which share the query |
| `classes/output/verify_certificate_results.php` | carries a third state, `pending`: the code is real, the certificate is not signed yet. One unfinished match withholds "Verified" from the whole answer |
| `classes/output/verify_certificate_result.php` | carries the link to the signed document, for a certificate that has one |
| `templates/verify_certificate_results.mustache` | shows `pending` as a warning rather than green success or red failure |
| `templates/verify_certificate_result.mustache` | renders that link |

The warning text and the link label come from `customcertelement_tte`'s own language
files, in English and Indonesian, and travel to the templates as plain strings. **Do not
replace them with a `{{#str}}` naming `customcertelement_tte`:** these templates render on
a page that serves guests on a site that may not have the subplugin, and a `{{#str}}` for a
missing component is a fatal error there.

There is no mobile output to change: `mobile/` holds only `pluginfile.php` and
`styles.css`, and the app has no verification screen for this module.

`element/tte/signed.php` already refused to serve an unfinished document and redirected to
the verification page instead. Before this change that redirect landed on a page saying
**Verified**, which was the worst of both: the reader was sent away from the file and then
told the file was genuine.

The `class_exists()` near the top of `classes/external.php` is **not** that guard: it is
about `core_external\external_api` on Moodle 4.1 and has nothing to do with TTE.

## What happens if you upgrade over them

**Installing a stock or newer `mod_customcert` overwrites all of them and silently
restores the unheld email, the leftover signed documents and the false "Verified".** There is no error, no warning and nothing in the logs.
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

Deleting an issue is the one that does not wait for days: with `classes/certificate.php`
and its callers back to stock, the signed PDF and the signature rows of a deleted issue
stay behind, and a later issue for the same learner can be served that document instead of
its own. That applies to every route - the report's bin icon, the web service, deleting
the activity, resetting the course and an erasure request - because stock has them all
deleting the row and nothing else.

If you are reading this on a site that has already been running without the fix, the
leftovers are still there. List them, and then remove them, with:

```
php mod/customcert/element/tte/cli/orphan_signatures.php
php mod/customcert/element/tte/cli/orphan_signatures.php --delete
```

Without `--delete` it only prints, and even with it, it asks before deleting anything.

## If you must upgrade

1. Upgrade into a copy, not over the live tree.
2. Re-apply every change above. Each file carries a `TTE DEPLOYMENT WARNING`
   comment block at the top naming what must survive, so a three-way merge puts the
   warning in front of whoever resolves it.
3. Check all of them before letting cron run again. Running
   `element/tte/tests/issue_deletion_test.php` and
   `element/tte/tests/verification_test.php` is the cheapest check on the deletion and
   verification files; the first fails on a reverted one by name. The cheapest check is to issue one
   certificate on a TTE activity and confirm no mail leaves until the last official has
   signed; then delete an issue of a signed certificate and confirm its stored PDF and
   its signature rows go with it.
4. Only then move the upgraded copy into place.

## The element's cache definitions

`element/tte/db/caches.php` declares the rate counters the plugin uses, including
`signfailurerate`, the hourly per-element signing-failure ceiling. Moodle only rescans a
plugin's `caches.php` as part of an upgrade - `cache_helper::update_definitions()` runs
from inside `upgrade_noncore()` and nowhere else - so **a new cache definition needs a
version bump, or the first code that asks for it is what discovers it is missing.**
`element/tte/version.php` is bumped whenever `db/caches.php` gains a definition. Do not
"tidy up" a version bump that looks like it changed nothing else.

Without the bump signing does not break outright - `cache_factory::create_definition()`
notices the missing definition, resets the whole cache, reparses every plugin's
`caches.php` and finds it. The cost is that the reset is triggered from inside an
official's signing request: **the site's entire cache is purged mid-signature**, once, and
a `DEBUG_DEVELOPER` warning is logged whose own text says to bump the version number. That
is a surprise site-wide purge caused by somebody doing their job, which is reason enough.
The `coding_exception` that follows in core only fires if the definition is still absent
after the reparse, which means the file genuinely does not declare it.

So if you see either `Cache definitions reparsed causing cache reset` in the logs or
`coding_exception: The requested cache definition does not exist.`, the first thing to
check is the version: visit **Site administration → Notifications** and let the upgrade
run. If the installed version already matches `element/tte/version.php`, purge caches
(**Site administration → Development → Purge caches**) and raise it - at that point the
definition really is missing from the file, which is a bug, not a deployment step.

Nothing here changes behaviour for a certificate **without** a TTE element. Most
activities on this site have none, and their mail must keep flowing exactly as before —
that is why the hold is conditional on `template::has_tte_element()` rather than applied
across the board. Do not "simplify" it into an unconditional hold.
