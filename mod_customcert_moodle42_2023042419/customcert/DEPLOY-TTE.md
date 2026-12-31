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
| `classes/task/email_certificate_task.php` | refuses to send, and refuses to set `emailed`, while a certificate carrying a TTE element is not completely signed. It also returns early when the activity or the issue it was queued for has since been deleted - **that part has nothing to do with TTE**, so whoever re-applies this file after an upgrade must not drop it as subplugin-specific: without it a task for a deleted certificate throws, cron reads the throw as a failure, and it runs again every cron run for ever |
| `classes/task/issue_certificates_task.php` | does not queue that mail when the issue is created; the mail is queued later, by the signing session, once the last official has signed |
| `classes/template.php` | serves the stored, fully signed PDF when there is one, and a watermarked PREVIEW when there is not; it no longer calls the signing service on a learner's behalf |

### Deleting an issue

An issue owns two things outside its own row: a signed PDF in the
`customcertelement_tte/signedcertificate` file area and a set of rows in
`customcert_tte_signature`, both keyed by the issue id. Deleting the row alone leaves
both behind with nothing pointing at them, and because issue ids are reused when a site
is restored, a later learner's certificate can then be served a document signed for
somebody else.

It also owns a row in `customcert_number_issued` if the template has a number element, and
that one is deliberately *not* deleted with it. See **Numbering a certificate** below for
why, because the two rules pull in opposite directions and the reason matters.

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

### Refusing to delete a signed issue

A signed certificate cannot be deleted one issue at a time. The document it stands for
cannot be produced again: each trip to the TTE service spends a signing operation the
institution paid for, stamps a time that cannot be reproduced, and needs the official
present with their passphrase, and BSrE will not re-sign what it has already signed. The
bin icon in the report was one click beside a learner's name, and the undo for that click
was gathering the officials again.

**One signature is enough to lock an issue.** Partly signed is as unrecoverable as
finished, so the rule is "carries any signature", not "is complete" - which is the
opposite reading from the verification page, where only a complete chain counts.

| file | what was changed |
|---|---|
| `element/tte/classes/signing_progress.php` | `signed_issueids()` answers, for a page of issues at once, which carry a signed row or a kept document |
| `classes/certificate.php` | `signed_issueids()` and `issue_is_signed()` hold the rule for the module, behind the usual `class_exists()` guard |
| `classes/report_table.php` | reads the page's answer once in `query_db()`; `col_actions()` draws no bin icon for a signed issue |
| `view.php` | the URL that icon pointed at refuses a signed issue, so a bookmarked or hand-typed link cannot do what the missing icon would not |
| `classes/external.php` | `delete_issue()` refuses one too; it is what the mobile app's bin icon calls |
| `classes/output/mobile.php`, `templates/mobile_view_activity_page_*.mustache` | the app's bin icon is drawn only for issues the service would accept |

**The bulk paths are deliberately untouched.** Deleting the activity, resetting the course
and erasing a learner's data still take signed issues with them: each is a deliberate
administrative act with its own confirmation, and an erasure request must be obeyed
whether or not an official signed the certificate.

`element/tte/tests/signed_issue_undeletable_test.php` holds this, including the other
direction - unsigned issues still delete, and the bulk paths still clear signed ones.

### A signature that was applied and never arrived

The service may answer a signing request with an `id_dokumen` header instead of the
document, and keep the file for a second call. When that second call failed, the attempt
was written down as an ordinary failure and the id was thrown away - so the next attempt
started from the beginning, spent another signing operation, and put a second signature by
the same official onto a certificate that already carried theirs.

The id is now written down **before** the download, under a status of its own,
`awaitingdownload`, in `customcert_tte_signature`. A row in that state means: the
signature exists at BSrE, the operation has been spent, and this site has no file. The
next attempt on that issue and element downloads that document and never asks for a
signature; `signing_session::collect_awaited_document()` is the whole of that path.

Two distinctions this depends on, and neither is cosmetic:

- **Nothing came back** (the client threw) with an id in hand → `awaitingdownload`.
  **Something came back and was refused** (not a document, or no new signature) → an
  ordinary failure. Asking the service again for bytes it has already handed over would
  return the same useless bytes for ever, and the certificate would be stuck with no way
  to sign it.
- A download costs no operation, so a failed one charges nothing to the hourly ceiling and
  writes no new row. The row already says what is true.

An issue holding such a row **cannot be deleted**: the operation was spent, and the row is
the only record of the id that can still fetch the document. It is not shown as signed in
the report, because nothing signed can be served for it yet.

`element/tte/tests/download_resume_test.php` holds this, including the one that matters
most - that a second attempt sends nothing to be signed.

### Saying which certificates are signed

A signed certificate, one part way along its chain and one nobody has signed look
identical in a list of names and dates, while only the first is a valid document and the
last downloads stamped PREVIEW. The report therefore carries a **Signature** column, and
it is the same three-state answer the public verification page gives - signed, signed by
*n* of *m*, or preview - so the report and that page cannot drift apart. The middle state
is the one that must not be rounded off: a certificate two officials into a chain of three
is unmarked, perfectly real, and not valid.

| file | what was changed |
|---|---|
| `element/tte/classes/signing_progress.php` | `statuses()` answers for a page of issues at once, against the chain as the template stands now |
| `classes/certificate.php` | `tte_issue_statuses()` forwards to it behind the usual `class_exists()` guard |
| `classes/report_table.php` | adds the column, but only when the template actually has a TTE element; reads the statuses once per page in `query_db()` |
| `element/tte/lang/{en,id}/customcertelement_tte.php` | `statusheading`, `statussigned`, `statuspartial`, `statuspreview` |

The column is in the CSV and Excel downloads too, as plain words. It is not sortable: the
status is read from the signature log per page rather than selected by the query this
table sorts, so a sortable header would sort by nothing.

### Numbering a certificate

The number element (`element/number`) prints a running number on each certificate and
writes it down in `customcert_number_issued`, one row per certificate. Two things about it
are not obvious and both have already gone wrong in production.

**A number is never handed out twice, and never handed back.** The next number is the
highest (or lowest) one on record, not a count of rows, so the record has to outlive the
certificate. When an issue is deleted its row therefore **stays**, with `timevoided` set to
the moment the issue went. Nothing reads that date to decide anything; it is there so that
anyone reading the table can see why a number has no certificate behind it. Deleting the
row instead would drop the series back onto a number that is already printed on a
certificate somebody is holding, and the two would then be impossible to tell apart.
`certificate::delete_issues()` does the voiding, behind
`class_exists('\customcertelement_number\number_store')`. The only place rows are really
deleted is `number_store::delete_for_element()`, when the element itself goes and there is
no next number left to protect.

An issue id that comes back - which is what a restored backup does - is served the number
it already carries rather than a second one. The rule is about other certificates, not
about this one.

**Numbering runs under a lock.** Working the next number out is a read followed by a
write, and two requests that read before either writes arrive at the same number. The
unique index catches the loser, and retrying five times used to be the whole answer; a
class of fifty finishing together was enough to exhaust it and seventeen learners were
told their certificate could not be numbered. The read and the write now happen inside
`\core\lock\lock_config::get_lock_factory('customcertelement_number')`, keyed by the
element and the activity together, waiting up to ten seconds. The index and the retrying
are both still there, as the last line of defence rather than the first.

| file | what was changed |
|---|---|
| `element/number/classes/number_store.php` | holds the lock, the retry loop and `void_for_issues()`. The rule about burnt numbers is written out in full above that method |
| `classes/certificate.php` | `delete_issues()` burns the numbers of the issues it deletes, instead of leaving the rows to be read as live |
| `classes/template.php` | `generate_pdf()` hands over an already signed TTE document **before** any element is rendered. It used to render everything and then throw the drawing away, and each download of a signed certificate burnt another number |

`php element/number/cli/number_load_test.php --processes=50` asks one series for fifty
numbers from fifty processes at once, which is the failure this was all for and the one
thing PHPUnit cannot reproduce - a test process holds one database connection, where the
lock is re-entrant and every acquire succeeds. It numbers a scratch series of its own
(element 0 of activity 0) and clears up after itself, so it is safe to run on a live site.
With the lock removed it refuses roughly half the fifty; with the lock it hands out fifty
consecutive numbers in about a second.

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

## A certificate that was finished before any of this was recorded

The oldest signed certificates on this site have a kept document and **not one signature
row**: the code that signed them stored a document only when the whole chain had
succeeded, so nothing was written per official. Completeness was therefore inferred, every
time it was asked, from the shape itself - a document and no rows means finished.

That inference broke on contact with a single failed attempt. One official pressing sign
against such a certificate wrote a `failed` row, the rows were no longer absent, and the
inference flipped to PREVIEW **for ever**: the learner's valid certificate went back to
being watermarked, re-entered an official's queue, and the next signature overwrote the
document that was already in their hands. Nothing could put it right from the interface.

So the inference is made **once**, by the upgrade, and written down.

| File | What it does |
|---|---|
| `element/tte/db/install.xml` | adds `customcert_tte_issue`: one row per issue, `completed`, `legacy`, `completedtime` |
| `element/tte/db/upgrade.php` | creates the table, then back-fills a `legacy` row for every issue that has a document in `customcertelement_tte/signedcertificate` and no signature row. Safe to run again: it inserts nothing it has already inserted, and it skips issues that no longer exist |
| `element/tte/classes/issue_state.php` | the only reader and writer. `mark_complete()` writes once and never moves `completedtime` - the first time a chain closed is the time that belongs on the certificate |
| `element/tte/classes/signing_progress.php` | `is_legacy_complete()` and `statuses()` read the marker instead of the file area |
| `element/tte/classes/signing_queue.php` | `waiting()`, `may_sign()` and `unbound_backlog()` all exclude a marked issue, so a finished certificate cannot re-enter a queue |
| `classes/certificate.php` | `delete_issues()` deletes the marker with the issue. Issue ids are reused when a site is restored, and a surviving row would tell a brand new certificate it was already signed |
| `element/tte/classes/privacy/provider.php` | declares the table. It holds no name, account or NIK, and every erasure path goes through `delete_issues()` |

**The file area is no longer read to decide completeness, and that is the point.** A
half-signed document that was kept also has a file; reading the file area would mail it to
the learner as the real thing.

### What the upgrade deliberately does not decide

Two shapes are left for a person:

- a document whose **only** signature rows are failures. Something did go to the service,
  so "a document and no rows" does not describe it, and whether the service signed it is
  not knowable from here.
- a document that appears **after** the upgrade with no rows and no marker.

`php element/tte/cli/signing_state.php` lists both, plus signatures awaiting their
document and signatures whose document is missing. **It only reads.** It has no option
that changes anything, because every state it lists is one where guessing either throws
away a document the institution paid for or signs one that is already in a learner's
hands. `element/tte/cli/orphan_signatures.php` remains the script for leftovers whose
issue is gone.

On this site at the time of writing: 3 issues had a document and no rows (2 of them still
on a TTE template, behind an element bound to nobody), and 0 had a document with only
failed rows.

## Editing a template after a certificate has been signed

What gets sent to the service used to be decided by the element's place in the chain:
`$order === 1` rendered a fresh document, anything later extended the stored one. Moving a
TTE element to the front of a template is **one drag in the editor**, and it made that
element order 1 for every certificate the template had ever issued. The next official to
sign therefore re-rendered over a document that already carried somebody else's signature,
the applied signature was gone, both rows still said signed, and nothing anywhere recorded
that it had happened.

`element/tte/classes/signing_session.php` now decides from what the certificate already
carries, inside the signing lock:

| What is there | What happens |
|---|---|
| a signature row, or a kept document, or both | the kept document is signed again, so the chain is extended |
| a signature row and **no** document | refused as `nopartialdocument`. Nothing is sent, so no operation is spent. `element/tte/cli/signing_state.php` lists these |
| neither | rendered fresh, with the PREVIEW watermark suppressed |

A kept document with no rows is extended rather than replaced on purpose: whether it is a
finished certificate or an abandoned half-signed one is not knowable from here, and the
signatures it carries are in the document and nowhere else.

The chain order itself is still read from the template, by
`signing_progress::predecessors_signed()`. Reordering a template therefore still changes
whose turn it is next; what it can no longer do is destroy a signature that has already
been applied.

## A chain that has closed stays closed

Completeness is read from the template as it stands now - every official it names has
signed - and that reading is right for a certificate nobody has finished. It was wrong for
one that was finished weeks ago: adding an official to the template made every delivered
certificate incomplete again. The learner's copy went back to carrying **BELUM
DITANDATANGANI SECARA ELEKTRONIK**, their email was held again, and the new official was
asked to sign a document already in their hands.

`signing_session::finish_signature()` now calls `issue_state::mark_complete()` the moment a
chain closes, and `signing_progress::completed_document()` reads the marker first. That one
method is what the learner's download, the certificate email, `element/tte/signed.php` and
the public verification page all ask, so the four cannot disagree.

### And the editing operations are refused

| Operation | What now happens on a template with signed certificates |
|---|---|
| move a TTE element, or any element sharing its page | refused: `cannoteditsignedchain` |
| move a page carrying a TTE element, or the page it would swap with | refused |
| delete a TTE element | refused |
| delete a page carrying a TTE element | refused |
| load another template over it | refused: `cannotloadoversignedchain` |
| add another TTE element | refused on the element form: `cannotaddsignedchain` |
| everything else - page size, margins, an element's position, elements that do not sign | allowed, because a signed document is never rendered again |

The refusals are in `classes/template.php` (`has_signed_certificates()` and
`refuse_signed_chain_change()`) and in `element/tte/classes/element.php`, not in the page
that draws the buttons, so a request posted straight at `edit.php` meets the same answer.
`classes/edit_form.php` additionally stops drawing those icons and says once why.

**The bulk paths are untouched**, as everywhere else here: deleting the activity,
resetting the course and erasing a learner's data are deliberate administrative acts with
their own confirmation.

A template restored from a backup, or one edited before this version, can still arrive with
an extra official already in place. The marker is what holds the line there - the delivered
certificate stays complete and the extra official is never offered it.

## One typo, one check

`amd/src/signing_session.js` asked the server about every element in the official's queue
in turn, and `signing_request::verify()` answers about a **NIK**: an official named on five
templates under one NIK meant five requests, five charged attempts and five of the hour's
checks for a single typo. Past fifteen elements `rate_limiter::VERIFIES_PER_HOUR` shut the
official out of a queue they had not begun.

`verify()` now reports which elements its answer speaks for, as `covered`, and the browser
records the verdict against all of them and asks about none of them again. **Element ids
only** - the NIK is never sent to a browser, which `no_passphrase_storage_test` holds
separately. An element registered to a different NIK is not in the list, which is the case
the per-element loop existed for in the first place: a typo in one element's NIK means an
answer about the other is not an answer about this one.

The server-side safeguards are untouched: `signer_store::MAX_ATTEMPTS`, the hourly verify
ceiling, and the binding check that refuses an element this account does not hold.

## Supporting work

| What | Where | Why |
|---|---|---|
| sign and download share one timeout budget | `element/tte/classes/api_client.php`, `start_sign_budget()` and `remaining_sign_budget()` | each request used to get the whole timeout; 50 + 50 is past the reverse proxy's 60, so the browser got a 504 for a signature that had been applied. The download now gets what the signing request left, never less than `MINIMUM_TIMEOUT` seconds - a failure there is recorded as awaiting its document and collected next time |
| the NIK must be exactly 16 digits | `element/tte/classes/element.php`, `validate_form_elements()` | the service answers "signer not registered" to anything else, which arrives much later as a failure the official is blamed for. Whitespace pasted in from a spreadsheet is cleaned rather than refused |
| the issue being rendered is named | `classes/template.php` (`current_issue()`), `element/tte/classes/element.php` (`get_verification_url()`), `element/code` and `element/qrcode` | `customcert_issues` has no unique index on (userid, customcertid) and the issuing task can run twice. A QR code or code naming the learner's other issue is stamped into the signed document for good. This site has no duplicate issues today; this is prevention |

### Reported, not changed

- **Duplicate issues.** None on this site at the time of writing. The unique index is not
  added here: adding one to a table that may hold duplicates on another site fails the
  upgrade, and deciding which of two issues to keep is not a decision code should make.
- **Backup and restore.** `backup/moodle2/` does not mention TTE at all, so a course backup
  carries the template and its elements but neither the signed documents nor the signature
  history. A restored course therefore looks like a template nobody has signed. Restoring a
  course on the same site keeps the file area, since the documents belong to the activity
  context; a restore to another site does not.

## The QR code on a signed certificate, and who may read it

The QR stamped into a signed certificate leads to
`mod/customcert/element/tte/signed.php?code=...`, which deliberately has no
`require_login` at the top: the paper has to work in the hands of a prospective employer
who has no account on this site. But the page then defers to the activity's own
`verifyany` setting, exactly as the ordinary verification page does:

```php
if (!$issue->verifyany) {
    require_login($course, false, $cm);
    require_capability('mod/customcert:verifycertificate', $context);
}
```

So on an activity with `verifyany = 0` the QR leads to a login form instead of the
document. Nothing is broken; the activity simply says its certificates are not for the
public, and the QR obeys it. **The two settings have to agree, and only a person can say
which way.** Printing a QR and then closing the activity is a contradiction; opening an
activity so a QR works also lets anyone holding a certificate code see the holder's name
and issue date without logging in, because `verify_certificate.php` reads the same field.

| What | Where |
|---|---|
| the reading, and the change | `element/tte/classes/public_verification.php` |
| the operator's end of it | `element/tte/cli/public_verification.php` |
| the tests | `element/tte/tests/public_verification_test.php` |

### Finding them

```
php mod/customcert/element/tte/cli/public_verification.php
```

Lists the activities whose template carries a TTE element and whose `verifyany` is 0,
with the course, the activity, how many certificates have been issued and how many of
those are finished. The finished count goes through the same predicate `signed.php`
itself uses - a stored completion marker, or a finished chain of signature rows - rather
than a second copy of that rule written in SQL, so the number says how many QR codes
would actually serve a document.

Activities with no TTE element are never listed, whatever their `verifyany`. There is no
signed document behind them, so opening one would disclose its holders' names for nothing.

### Changing them

The script changes nothing unless told to twice over: `--apply`, **and** `--activities`
naming exactly which ids.

```
php mod/customcert/element/tte/cli/public_verification.php --apply --activities=271,286,288,290,292
php mod/customcert/element/tte/cli/public_verification.php --set=0 --apply --activities=271   # undo
```

`--activities=all` means every id in the list, and is the only way to avoid naming them.
It is not the default on purpose: this is a disclosure decision per activity, and an
operator who meant three of five should not get five by typing one flag fewer.

`public_verification::set()` looks the activities up again rather than trusting whatever
the listing printed, so an activity opened by hand, stripped of its TTE element or deleted
in between is skipped instead of written to on a stale reading. Each change updates
`timemodified` and raises `\core\event\course_module_updated`, so the site's own log says
who opened an activity's certificates and when. The setting is not part of the course
module cache, so nothing needs rebuilding after it. The signature rows, the stored
documents and the issues are not touched at all - this is a setting on the activity, and
`test_the_certificates_themselves_are_untouched` holds it to that.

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
