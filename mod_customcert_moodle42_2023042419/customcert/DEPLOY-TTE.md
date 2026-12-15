# Read this before upgrading mod_customcert on a site that signs with TTE

This copy of `mod_customcert` is **not stock**. Three of its own files were changed so
that learners are never emailed a certificate that nobody has signed yet. The TTE
element (`element/tte/`) cannot do this on its own: by the time a certificate is
emailed, the decision has already been taken inside the module.

## The three files

| file | what was changed |
|---|---|
| `classes/task/email_certificate_task.php` | refuses to send, and refuses to set `emailed`, while a certificate carrying a TTE element is not completely signed |
| `classes/task/issue_certificates_task.php` | does not queue that mail when the issue is created; the mail is queued later, by the signing session, once the last official has signed |
| `classes/template.php` | serves the stored, fully signed PDF when there is one, and a watermarked PREVIEW when there is not; it no longer calls the signing service on a learner's behalf |

## What happens if you upgrade over them

**Installing a stock or newer `mod_customcert` overwrites all three and silently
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
task (`classes/task/issue_certificates_task.php:199-203`).

## If you must upgrade

1. Upgrade into a copy, not over the live tree.
2. Re-apply the three changes above. Each file carries a `TTE DEPLOYMENT WARNING`
   comment block at the top naming what must survive, so a three-way merge puts the
   warning in front of whoever resolves it.
3. Check all three before letting cron run again. The cheapest check is to issue one
   certificate on a TTE activity and confirm no mail leaves until the last official has
   signed.
4. Only then move the upgraded copy into place.

Nothing here changes behaviour for a certificate **without** a TTE element. Most
activities on this site have none, and their mail must keep flowing exactly as before —
that is why the hold is conditional on `template::has_tte_element()` rather than applied
across the board. Do not "simplify" it into an unconditional hold.
