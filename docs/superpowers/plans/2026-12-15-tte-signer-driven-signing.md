# TTE Signer-Driven Signing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stop storing the BSrE signing passphrase anywhere, and move the act of signing from the learner who opens a certificate to the signing official who types their passphrase once per session.

**Architecture:** The passphrase becomes request-scoped: it is typed on a central signing-session page, verified once against BSrE, then held only in the browser's JavaScript memory while the browser drives a one-certificate-per-request AJAX loop. The server signs a single document per request and forgets the passphrase when the request ends. Learners never trigger a signature any more: they get the rendered PDF with a PREVIEW watermark until `customcert_tte_signature` says every TTE element on their template has signed, at which point they get the stored BSrE document. Because officials now sign on their own schedule, partially signed documents must persist, so "is this certificate valid" moves off file existence and onto the signature table.

**Tech Stack:** Moodle 4.2 subplugin (`customcertelement_tte`), XMLDB, TCPDF via Moodle's `\pdf`, Moodle AMD (plain `define()`, no transpile), Moodle message API, `core\task` scheduled + adhoc tasks.

**Spec:** `docs/spec-tte-signer-driven-signing.md`

## Global Constraints

- Source tree is `mod_customcert_moodle42_2023042419/customcert/`. Shorthand below: **SRC** = that directory, **TTE** = `SRC/element/tte`.
- Never edit `C:\laragon\www\limasdiklat\mod\customcert` — it is a deploy target, not a source.
- `$plugin->requires` in `TTE/version.php` stays `2022112800` (Moodle 4.1 floor). Only `$plugin->version` moves.
- Every new user-visible string goes in **both** `TTE/lang/en/customcertelement_tte.php` and `TTE/lang/id/customcertelement_tte.php`, with identical key sets.
- The passphrase must never reach: a database column, `$SESSION`, MUC/cache, a file, a Moodle log, an exception message, or `debugging()`. No "temporary", "encrypted" or "short-lived" storage is acceptable — that is the whole point of the change.
- Do not touch `api_client::sign_pdf()`'s request flow or `api_client::verify_passphrase()`'s contract.
- Do not couple anything to the `NIK_NIP` custom profile field.
- Keep the single uniform error message for missing/expired/exhausted tokens (`passphraselinkinvalid`). Never reveal which tokens exist.
- Keep `preview.php` behaviour: 404 on bad token, 429 on rate limit, `rate_limiter::allow_preview()`.
- The signer-login work from `docs/plan-tte-signer-login.md` (account binding, `require_login()`, `user_may_open()`) stays; build on it, do not unpick it.
- **PHPUnit cannot run on this machine** (no `vendor/`, no test dataroot, and PHP extensions are blocked by Windows Application Control). Every task therefore verifies with: `php -l` on changed files, a pure-PHP harness under the scratchpad for pure logic, `simplexml_load_file` for schema, and a lang-parity script. The PHPUnit tests this plan writes are shipped unexecuted — say so plainly in the final report, do not claim they pass.
- `php -l` emits `PHP Startup` extension warnings on this machine; filter with `grep -v 'PHP Startup'` and judge only on `No syntax errors detected`.

## Review Focus

1. **A template whose TTE element has no bound account at all.** Its certificates can never be signed by anyone, so every learner sits on PREVIEW forever with nothing in the UI saying why. A reasonable operator expects the element's status panel to say so loudly. *(Test added in Task 5, Step 1: `test_an_unbound_element_offers_nothing_to_anybody`.)*
2. **An issue that was signed before `customcert_tte_signature` existed** (anything issued under a plugin version below `2026080720`): it has a stored BSrE document but no signature rows, so `is_complete()` says no and a learner who already holds a clean, legally signed certificate is suddenly served a PREVIEW of it. The same reading bites **a template whose TTE element list changed** between two signatures. Both are the completeness check judging yesterday's work by today's element list. A reasonable person expects a document that was validly signed to stay valid. *(Tests added in Task 1, Step 1: `test_adding_an_element_after_signing_reopens_the_chain`, `test_a_stored_document_from_before_the_signature_table_is_honoured`.)*
3. **Two browser tabs, or one tab reloaded, signing the same issue concurrently.** Both read the same partial document and both POST; the second overwrites the first's stored file and spends a real BSrE operation on a document that already has that signature. *(Test added in Task 6, Step 1: `test_signing_the_same_element_twice_is_refused`.)*
4. **A signature row with `status = failed` from the old participant-driven era.** The queue must treat it as "not signed" and offer the certificate again, not as a terminal state that hides it forever. *(Tests added in Task 1 and Task 5: `test_a_failed_row_does_not_count_as_signed`, `test_a_failed_attempt_leaves_the_issue_in_the_queue`.)*
5. **`emailstudents` turned on for a TTE activity whose officials never sign.** The email is held indefinitely with no visible backlog anywhere; an administrator expects to be able to see that N issues are waiting on a signature rather than lost. *(Test added in Task 9, Step 1: `test_a_held_issue_stays_eligible_and_countable`.)*

---

### Task 1: Signing progress — reading the chain from `customcert_tte_signature`

**Files:**
- Create: `TTE/classes/signing_progress.php`
- Test: `TTE/tests/signing_progress_test.php`

**Interfaces:**
- Consumes: `signature_log::TABLE`, `signature_log::STATUS_SIGNED`.
- Produces, all in `customcertelement_tte\signing_progress`:
  - `public static function signer_elementids(int $templateid): array` — the template's TTE element ids in signing order (pages by `sequence ASC`, then elements by `sequence ASC`), values are ints, keys are 0-based positions.
  - `public static function order_of(int $templateid, int $elementid): ?int` — 1-based place in the chain, null when the element is not a TTE element of that template.
  - `public static function signed_elementids(int $issueid): array` — element ids with a `STATUS_SIGNED` row for that issue.
  - `public static function is_signed(int $issueid, int $elementid): bool`
  - `public static function predecessors_signed(int $templateid, int $issueid, int $elementid): bool` — true when every element before `$elementid` in the chain has signed.
  - `public static function is_complete(int $templateid, int $issueid): bool` — true when the template has at least one TTE element and all of them have signed.
  - `public static function signed_count(int $templateid, int $issueid): int`
  - `public static function is_legacy_complete(\context $context, int $issueid): bool` — true when the issue has **no** signature rows at all and `signed_store::get()` finds a document. The old participant-driven code stored a file only when every signature had landed, so such a file is by construction fully signed; the rows simply predate the table. Returns false as soon as the issue has any row, because then the rows are the authority.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/signing_progress_test.php — class signing_progress_test extends \advanced_testcase
public function test_chain_order_follows_page_then_element_sequence(): void
    // two pages, TTE elements at (page1,seq2) and (page2,seq1)
    // assert signing_progress::signer_elementids($templateid) === [$first, $second]
    // assert signing_progress::order_of($templateid, $second) === 2
    // assert signing_progress::order_of($templateid, $nonttelementid) === null

public function test_predecessors_signed_gates_the_second_signer(): void
    // no rows at all
    // assert predecessors_signed($t, $i, $first) === true     // nothing before it
    // assert predecessors_signed($t, $i, $second) === false
    // record_signed for $first, then
    // assert predecessors_signed($t, $i, $second) === true

public function test_a_failed_row_does_not_count_as_signed(): void
    // signature_log::record_failed(...) for $first
    // assert is_signed($i, $first) === false
    // assert predecessors_signed($t, $i, $second) === false

public function test_is_complete_requires_every_tte_element(): void
    // sign $first only -> is_complete === false, signed_count === 1
    // sign $second     -> is_complete === true,  signed_count === 2

public function test_a_template_with_no_tte_element_is_never_complete(): void
    // assert is_complete($plaintemplateid, $issueid) === false

public function test_adding_an_element_after_signing_reopens_the_chain(): void
    // sign both elements of a two-signer template -> is_complete === true
    // insert a third TTE element on a later page
    // assert is_complete === false and predecessors_signed($t, $i, $third) === true
    // this is the Review Focus #2 case: the answer is honest, not frozen

public function test_a_stored_document_from_before_the_signature_table_is_honoured(): void
    // no signature rows at all, but a stored document exists
    // assert is_legacy_complete($context, $issueid) === true
    // add one signed row -> assert is_legacy_complete(...) === false, because the issue
    // is now being tracked and the row count is the authority
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/signing_progress_test.php 2>&1 | grep -v 'PHP Startup'`
Expected: `No syntax errors detected`, and `TTE/classes/signing_progress.php` does not exist — the class the test names is absent. (PHPUnit itself cannot run here; see Global Constraints.)

- [ ] **Step 3: Implement `signing_progress` in `TTE/classes/signing_progress.php`**

`signer_elementids()` uses one SQL join of `{customcert_elements} ce` to `{customcert_pages} cp ON ce.pageid = cp.id` filtered on `cp.templateid = :templateid AND ce.element = 'tte'`, ordered `cp.sequence ASC, ce.sequence ASC` — this is the same traversal `template::generate_pdf()` uses, and the chain order must not diverge from the order the signers were collected in. `signed_elementids()` reads `{customcert_tte_signature}` for `issueid` with `status = signature_log::STATUS_SIGNED`. Everything else composes those two.

- [ ] **Step 4: Verify**

Run: `php -l TTE/classes/signing_progress.php 2>&1 | grep -v 'PHP Startup'`
Expected: `No syntax errors detected`

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/classes/signing_progress.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/signing_progress_test.php
git commit -m "feat(tte): read signing chain progress from the signature table"
```

---

### Task 2: The PREVIEW watermark

**Files:**
- Create: `TTE/classes/watermark.php`
- Modify: `TTE/lang/en/customcertelement_tte.php`, `TTE/lang/id/customcertelement_tte.php`
- Test: `TTE/tests/watermark_test.php`

**Interfaces:**
- Produces: `customcertelement_tte\watermark::apply(\pdf $pdf): void` — stamps every page already in `$pdf`, leaves the current page selection as it found it.

**Strings** (identical Indonesian text in both packs — this is fixed legal copy, not a translation):
- `watermarkpreview` = `PREVIEW`
- `watermarkbanner` = `BELUM DITANDATANGANI SECARA ELEKTRONIK — DOKUMEN INI BUKAN SERTIFIKAT SAH`

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/watermark_test.php
public function test_every_page_gets_the_banner(): void
    // build a \pdf with three AddPage() calls, apply(), assert $pdf->getNumPages() === 3
    // and that the output bytes grew: strlen($after) > strlen($before)

public function test_apply_restores_the_page_pointer(): void
    // AddPage x2, $pdf->setPage(1), apply(), assert $pdf->getPage() === 1
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/watermark_test.php 2>&1 | grep -v 'PHP Startup'`
Expected: `No syntax errors detected`; `TTE/classes/watermark.php` absent.

- [ ] **Step 3: Implement `watermark::apply()`**

For each page `1..getNumPages()`: `setPage($i)`, then
- the diagonal word: `StartTransform()`, `Rotate(-32, $w/2, $h/2)`, `setAlpha(0.20)`, a large bold `Cell`/`Text` of `watermarkpreview` centred on the page, `setAlpha(1)`, `StopTransform()`;
- the foot banner: a filled rectangle spanning the full page width at the bottom with `SetFillColor(190, 30, 30)` and `SetTextColor(255, 255, 255)`, carrying `watermarkbanner`.

Save and restore font, colours and alpha around the whole thing so a caller that keeps drawing afterwards is unaffected. Draw no QR code of any kind — the real QR is stamped by BSrE and a lookalike would be a forgery.

- [ ] **Step 4: Verify**

Run: `php -l TTE/classes/watermark.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`
Run the lang-parity script (see Task 11 Step 4) → equal key counts, 0 missing, 0 extra.

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/classes/watermark.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/watermark_test.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/lang
git commit -m "feat(tte): stamp a PREVIEW watermark and an unsigned-document banner"
```

---

### Task 3: The learner's path never calls BSrE again

**Files:**
- Modify: `SRC/classes/template.php` — `get_signed_certificate()` (currently lines 490-540) and `has_tte_element()` (line 462)
- Test: `TTE/tests/learner_download_test.php`

**Interfaces:**
- Consumes: `signing_progress::is_complete()`, `watermark::apply()`, `signed_store::get()`.
- Produces: `mod_customcert\template::has_tte_element(): bool` becomes **public** (Task 9 calls it from the email task).

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/learner_download_test.php
public function test_an_unsigned_certificate_is_served_watermarked(): void
    // no signature rows; generate_pdf(false, $userid, true)
    // assert the returned bytes are a PDF and differ from the same template rendered as a preview
    // assert $DB->count_records('customcert_tte_signature', ['issueid' => $issueid]) === 0

public function test_opening_an_unsigned_certificate_logs_no_failure(): void
    // generate_pdf twice
    // assert count_records('customcert_tte_signature', ['status' => 'failed']) === 0

public function test_a_partially_signed_certificate_is_still_watermarked(): void
    // sign only the first of two elements, store a partial document
    // assert the bytes returned are NOT the stored partial document

public function test_a_fully_signed_certificate_is_served_from_the_store(): void
    // sign both elements, signed_store::store(...'SIGNEDBYTES')
    // assert generate_pdf(false, $userid, true) === 'SIGNEDBYTES'

public function test_a_certificate_signed_before_the_signature_table_stays_clean(): void
    // stored document, zero signature rows
    // assert generate_pdf(false, $userid, true) === the stored bytes, unwatermarked
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/learner_download_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; the behaviour it describes is absent because `get_signed_certificate()` still calls `api_client::sign_pdf()`.

- [ ] **Step 3: Rewrite `get_signed_certificate()`**

New body, in order: find the issue as today; if there is an issue **and** `signed_store::get($context, $issueid)` exists **and** either `signing_progress::is_complete($this->id, $issueid)` or `signing_progress::is_legacy_complete($context, $issueid)`, return that file's content. Otherwise `watermark::apply($pdf)` and `return $pdf->Output('', 'S')`. Delete the signer loop, the `signature_log` calls and the `$complete` bookkeeping from this method entirely — signing now happens only in `signing_session` (Task 6). Keep the `$ttesigners` parameter for signature compatibility but it is no longer read; note that in the docblock.

Change `protected function has_tte_element()` to `public function has_tte_element()`.

This one method is every learner download path: `view.php:214`, `my_certificates.php:70`, `certificate::download_all_issues_for_instance()` (`classes/certificate.php:327`) and `certificate::download_all_for_site()` (`:381`) all reach it through `generate_pdf()`, so none of them needs its own change. Confirm that in Step 4 rather than editing four files. The designer's own preview (`$preview = true`, used by `element/tte/preview.php:85`) never enters this method and keeps its current behaviour.

- [ ] **Step 4: Verify**

Run: `php -l SRC/classes/template.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`
Run: `grep -n 'api_client\|signature_log' SRC/classes/template.php` → **no matches**. This is the spec's central safety property: no learner download path can reach the service.

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/classes/template.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/learner_download_test.php
git commit -m "feat(tte): serve learners a watermarked preview until every signature lands"
```

---

### Task 4: Delete passphrase storage

**Files:**
- Modify: `TTE/db/install.xml`, `TTE/db/upgrade.php`, `TTE/version.php`, `TTE/settings.php`
- Modify: `TTE/classes/signer_store.php`, `TTE/classes/element.php`
- Delete: `TTE/expire.php`
- Test: `TTE/tests/no_passphrase_storage_test.php`; update `TTE/tests/signer_store_test.php`

**Interfaces:**
- Removed from `signer_store`: `store_verified_passphrase()`, `get_passphrase()`, `passphrase_expiry()`, `has_expired()`, `expire()`, `get_passphrase_lifetime()`, `STATUS_EXPIRED`.
- Changed: `element::get_signer_info(\stdClass $user, string $passphrase): array` — the passphrase is now an argument, supplied by the request that collected it. The method no longer reads any store.
- New: `signer_store::mark_verified(int $rowid): void` — records `status = STATUS_VERIFIED`, `timeverified = time()`, clears `attempts` and `lastfailure`, and **keeps the token live** (the link is now the way into the queue, so it must survive verification).
- Version: `$plugin->version` → `2026121540`.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/no_passphrase_storage_test.php
public function test_the_signer_table_has_no_passphrase_column(): void
    // assert !$DB->get_manager()->field_exists('customcert_tte_signer', 'passphrase')

public function test_signer_store_exposes_no_passphrase_accessor(): void
    foreach (['store_verified_passphrase', 'get_passphrase', 'expire', 'has_expired', 'passphrase_expiry'] as $gone) {
        $this->assertFalse(method_exists(\customcertelement_tte\signer_store::class, $gone), $gone);
    }
    $this->assertFalse(defined(\customcertelement_tte\signer_store::class . '::STATUS_EXPIRED'));

public function test_verifying_a_passphrase_writes_nothing_that_contains_it(): void
    // signer_store::mark_verified($rowid) having "RAHASIA123" in hand
    // assert no column of the reloaded row contains 'RAHASIA123'
    // assert $SESSION has no property whose value contains it
    // assert cache::make('customcertelement_tte', 'previewrate') and 'lookuprate' hold nothing containing it

public function test_mark_verified_keeps_the_token_live(): void
    // assert signer_store::token_is_live($reloaded) === true
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/no_passphrase_storage_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; the `passphrase` column and the five methods are all still present.

- [ ] **Step 3: Remove the storage**

1. `TTE/db/install.xml`: drop the `passphrase` `<FIELD>`; bump the file's `VERSION` attribute to `20261215`.
2. `TTE/db/upgrade.php`: inside the existing `if ($oldversion < 2026080700)` block, delete the `store_verified_passphrase()` call — keep the `unset($data['passphrase'])` strip and the `set_field`, so a site upgrading from the very beginning still gets the plaintext passphrase removed from the JSON. Add a new block:

```php
if ($oldversion < 2026121540) {
    // BSrE forbids storing the passphrase at all, so the column goes, and with it
    // every row's stored secret. Rows whose status was 'expired' only ever meant
    // "the stored passphrase aged out"; with nothing stored there is nothing to
    // age, so they return to 'pending'.
    $DB->set_field('customcert_tte_signer', 'status', 'pending', ['status' => 'expired']);

    $table = new xmldb_table('customcert_tte_signer');
    $field = new xmldb_field('passphrase');
    if ($dbman->field_exists($table, $field)) {
        $dbman->drop_field($table, $field);
    }

    upgrade_plugin_savepoint(true, 2026121540, 'customcertelement', 'tte');
}
```

3. `TTE/version.php`: `$plugin->version = 2026121540;`. `$plugin->requires` unchanged.
4. `TTE/settings.php`: remove the `passphrasevaliditydays` setting.
5. `TTE/classes/signer_store.php`: delete the methods and constant listed in Interfaces; add `mark_verified()`; drop `$record->passphrase = null;` from `ensure_row()` and `invalidate()`.
6. `TTE/classes/element.php`: `get_signer_info()` takes the passphrase as its second parameter; `render_status_panel()` loses the `STATUS_EXPIRED` branch, the `passphrase_expiry()` block and the "Expire passphrase now" button.
7. `git rm TTE/expire.php`.
8. Retire the now-dead strings from both lang packs: `passphraseexpired`, `passphraseexpiredon`, `passphraseexpirenow`, `passphraseexpirednow`, `passphrasevaliditydays`, `passphrasevaliditydays_desc`, `passphrasevaliduntil`, `passphraseunreadable`.

- [ ] **Step 4: Verify**

Run: `php -l` over every changed PHP file → `No syntax errors detected` for each.
Run a one-liner that loads `TTE/db/install.xml` with `simplexml_load_file` and prints the first table's field names → the list contains `userid` and **not** `passphrase`.
Run: `grep -rn 'passphrase' TTE/db/install.xml` → no match.
Run: `grep -rn 'get_passphrase\|store_verified_passphrase\|STATUS_EXPIRED\|expire.php' SRC` → no match outside `db/upgrade.php` comments.

- [ ] **Step 5: Commit**

```bash
git add -A mod_customcert_moodle42_2023042419/customcert
git commit -m "feat(tte)!: drop the stored passphrase column and every accessor to it"
```

---

### Task 5: The queue — what is waiting for this official

**Files:**
- Create: `TTE/classes/signing_queue.php`
- Test: `TTE/tests/signing_queue_test.php`

**Interfaces:**
- Consumes: `signing_progress`, `signer_store::TABLE`.
- Produces, in `customcertelement_tte\signing_queue`:
  - `public static function activities_for_user(int $userid): array` — one `\stdClass` per activity with pending work: `customcertid`, `coursename`, `activityname`, `pending` (int). Ordered by course then activity name.
  - `public static function items_for_user(int $userid, ?int $customcertid = null, int $limit = 0): array` — one row per certificate waiting, each `\stdClass` with `issueid`, `elementid`, `customcertid`, `templateid`, `contextid`, `signorder`, `learnername`.
  - `public static function count_for_user(int $userid, ?int $customcertid = null): int`
  - `public static function may_sign(int $userid, int $issueid, int $elementid): bool` — the single authority the AJAX endpoint asks: the element is bound to this user, the issue belongs to a template carrying that element, the element has not signed this issue yet, and every predecessor has.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/signing_queue_test.php
public function test_only_issues_of_templates_bound_to_me_appear(): void
    // two activities, one bound to me, one to someone else
    // assert every items_for_user(me) row's elementid is mine, and count === issues of my activity

public function test_an_issue_waiting_on_an_earlier_signer_is_not_offered_to_the_second(): void
    // chain of two, nothing signed
    // assert count_for_user($secondsigner) === 0
    // assert count_for_user($firstsigner)  === 1
    // sign the first, then assert count_for_user($secondsigner) === 1

public function test_an_already_signed_issue_leaves_my_queue(): void
    // sign mine -> count_for_user(me) === 0

public function test_a_failed_attempt_leaves_the_issue_in_the_queue(): void
    // signature_log::record_failed(...) -> count_for_user(me) === 1

public function test_an_unbound_element_offers_nothing_to_anybody(): void
    // signer row with userid null -> count_for_user($anyuser) === 0

public function test_may_sign_refuses_an_account_the_element_is_not_bound_to(): void
    // assert may_sign($stranger, $issueid, $elementid) === false
    // assert may_sign($bound, $issueid, $elementid) === true

public function test_the_activity_filter_narrows_the_list(): void
    // two of my activities -> items_for_user(me, $one) only returns that one's issues
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/signing_queue_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; `signing_queue` absent.

- [ ] **Step 3: Implement `signing_queue`**

One SQL that joins `{customcert_issues} ci` → `{customcert} c` → `{customcert_templates} ct` → `{customcert_pages} cp` → `{customcert_elements} ce` (`ce.element = 'tte'`) → `{customcert_tte_signer} s ON s.elementid = ce.id`, filtered `s.userid = :userid`, and excluding issues that already have a `STATUS_SIGNED` row for that element with `NOT EXISTS`. Apply the predecessor gate in PHP via `signing_progress::predecessors_signed()` rather than in SQL — the chain order comes from two sequence columns and expressing "all earlier ones signed" in portable SQL is not worth it. `may_sign()` re-derives every condition from the database; it must not trust anything the browser sent.

- [ ] **Step 4: Verify**

Run: `php -l TTE/classes/signing_queue.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/classes/signing_queue.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/signing_queue_test.php
git commit -m "feat(tte): build each official's signing queue from the chain and the binding"
```

---

### Task 6: Signing one certificate, then forgetting the passphrase

**Files:**
- Create: `TTE/classes/signing_session.php`
- Modify: `TTE/classes/signed_store.php`
- Test: `TTE/tests/signing_session_test.php`

**Interfaces:**
- Consumes: `signing_queue::may_sign()`, `signing_progress`, `element::get_signer_info($user, $passphrase)`, `api_client::sign_pdf()`, `signature_log`.
- Produces:
  - `signing_session::sign_one(int $userid, int $issueid, int $elementid, string $passphrase): \stdClass` — returns `(object) ['signed' => bool, 'complete' => bool, 'reason' => ?string]`. `reason` is an error **code**, never a message, and never anything derived from the passphrase.
  - `signed_store::store()` keeps its signature and is now documented as holding whatever has been signed so far, partial or complete.

**Where the bytes come from** — the rule the spec is emphatic about: if `signing_progress::order_of()` says this element is first in the chain, render fresh with `$template->generate_pdf(false, $issue->userid, true)`; otherwise read the partial document out of `signed_store::get()` and sign **that**. Re-rendering for a later signer would throw away the earlier signatures. If a later signer finds no stored document, that is a failure (`nopartialdocument`), not a reason to re-render.

**The partial/complete distinction** lives in `customcert_tte_signature`, not in the file area: the spec's own closing instruction is to stop treating file existence as "valid". `signed_store` therefore gains no second writer; it stores the latest document whatever its state, and `signing_progress::is_complete()` is the only thing allowed to call a document valid.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/signing_session_test.php
public function test_the_first_signer_signs_a_freshly_rendered_document(): void
    // fake api_client capture: assert the bytes it received are a PDF, not the stored file

public function test_the_second_signer_signs_the_stored_partial_document(): void
    // store 'PARTIAL-FROM-SIGNER-ONE', sign order 2
    // assert the bytes handed to the service === 'PARTIAL-FROM-SIGNER-ONE'

public function test_a_partial_result_is_stored_so_the_next_signer_can_find_it(): void
    // sign order 1 of 2; assert signed_store::get(...)->get_content() === the service's output
    // assert signing_progress::is_complete(...) === false

public function test_completing_the_chain_reports_complete(): void
    // sign order 2 of 2 -> result->complete === true, is_complete === true

public function test_an_account_the_element_is_not_bound_to_cannot_sign(): void
    // assert sign_one($stranger, ...)->signed === false and reason === 'signernotbound'
    // assert the service was never called

public function test_a_service_failure_records_a_code_and_not_the_passphrase(): void
    // make api_client throw; assert the signature row's reason is an error code
    // assert no row of any table contains 'RAHASIA123'

public function test_signing_the_same_element_twice_is_refused(): void
    // sign order 1, then sign order 1 again -> signed === false, reason === 'alreadysigned'
    // Review Focus #3: this is what stops two tabs spending two BSrE operations
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/signing_session_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; `signing_session` absent.

- [ ] **Step 3: Implement `signing_session::sign_one()`**

Order of operations: `may_sign()` first — refuse with `signernotbound` / `alreadysigned` / `predecessorunsigned` before anything else happens, because this is the only server-side authority on the request. Then pick the bytes per the rule above, call `api_client::sign_pdf()` with `get_signer_info($learner, $passphrase)`, `signed_store::store()` the result, `signature_log::record_signed()`, and ask `signing_progress::is_complete()` whether the chain finished. On a thrown `moodle_exception`, `signature_log::record_failed()` and return `signed => false` with the exception's `errorcode`. Never put `$passphrase` into an exception, a log, a cache or a return value; it exists only as a local and a call argument.

Guard against two tabs racing the same issue: re-check `is_signed()` immediately before calling the service, and write the `signature_log` row only after the service answers, so the second request finds the first's row and refuses.

- [ ] **Step 4: Verify**

Run: `php -l TTE/classes/signing_session.php TTE/classes/signed_store.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected` for both.
Run: `grep -n 'passphrase' TTE/classes/signing_session.php` → every hit is a parameter, a local, or a call argument; none is an assignment into `$DB`, `$SESSION`, a cache or a log.

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/classes/signing_session.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/classes/signed_store.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/signing_session_test.php
git commit -m "feat(tte): sign one certificate per request and keep the partial document"
```

---

### Task 7: The signing-session page, its AJAX endpoint and its browser loop

**Files:**
- Create: `TTE/sign.php`, `TTE/sign_ajax.php`, `TTE/amd/src/signing_session.js`, `TTE/amd/build/signing_session.min.js`
- Modify: both lang packs
- Test: `TTE/tests/sign_ajax_test.php`

**Interfaces:**
- Consumes: `signing_queue`, `signing_session::sign_one()`, `api_client::verify_passphrase()`, `signer_store::record_failed_attempt()` / `attempts_left()` / `mark_verified()`.
- Produces: `POST TTE/sign_ajax.php` taking `sesskey`, `issueid`, `elementid`, `passphrase`; answering `{"signed":bool,"complete":bool,"reason":string|null}` as `application/json`.

**Page contract:** `sign.php` requires login, refuses outright when `$CFG->wwwroot` does not start with `https://` unless `debugdeveloper` is on (string `signinghttpsrequired`), shows `signing_queue::activities_for_user()` as a filter plus a total count, carries one `passwordunmask` passphrase field, and states plainly that the tab must stay open (`signingkeeptabopen`). Progress reads "`{$a->done} dari {$a->total}`" (`signingprogress`).

**Verification happens on `sign.php`, once, before the loop** — the form's submit posts the passphrase to `sign.php`, which calls `api_client::verify_passphrase()` against the NIK of the first queued element. On rejection: `signer_store::record_failed_attempt()`, show the attempts left, and do **not** start the loop. On acceptance: `mark_verified()` and hand the passphrase to the JS module as the module's init argument, never into a hidden field that a browser would offer to save.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/sign_ajax_test.php — exercising the endpoint's authority, not its transport
public function test_an_unbound_account_is_refused(): void
    // assert signing_session::sign_one($stranger, ...)->reason === 'signernotbound'

public function test_a_rejected_passphrase_spends_an_attempt_and_stops_before_the_loop(): void
    // assert attempts_left() dropped by exactly one and no signature row exists

public function test_a_closed_tab_leaves_the_signed_ones_stored_and_the_rest_queued(): void
    // sign 2 of 5, stop
    // assert signed_store::get() exists for those 2
    // assert count_for_user(me) === 3
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/sign_ajax_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; `sign.php` and `sign_ajax.php` absent.

- [ ] **Step 3: Write `sign_ajax.php`**

`require_login()`, `require_sesskey()`, refuse anything but POST, refuse non-HTTPS on the same rule as the page, read the three ints and `$passphrase = required_param('passphrase', PARAM_RAW)`, call `signing_session::sign_one((int) $USER->id, ...)`, `echo json_encode($result)` with `header('Content-Type: application/json')`. No `debugging()`, no exception message in the body — only the code `sign_one()` returned. A plain endpoint rather than an external function: the only caller is this page's own loop, and `external_api` would add a services declaration and a parameter-description layer around a three-field POST without adding a check that `sign_one()` does not already make.

- [ ] **Step 4: Write `sign.php`** to the page contract above, calling `$PAGE->requires->js_call_amd('customcertelement_tte/signing_session', 'init', [$config])` only once a passphrase has been accepted.

- [ ] **Step 5: Write the AMD module**

`TTE/amd/src/signing_session.js` as a plain `define([], function () { ... })` module using `fetch`, so no transpile step is needed; copy it verbatim to `TTE/amd/build/signing_session.min.js` so a production site with `cachejs` on still finds a file. It keeps the passphrase in a closure variable, walks the queue one `POST` at a time, updates the progress text, and on finish sets that variable to `null` and renders the success/failure tally. It must never write the passphrase to `sessionStorage`, `localStorage`, a cookie, a URL or the DOM.

- [ ] **Step 6: Verify**

Run: `php -l TTE/sign.php TTE/sign_ajax.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected` for both.
Run: `node --check TTE/amd/src/signing_session.js` → exits 0.
Run: `grep -n 'localStorage\|sessionStorage\|document.cookie' TTE/amd/src/signing_session.js` → no match.
Run: `diff TTE/amd/src/signing_session.js TTE/amd/build/signing_session.min.js` → no output.

- [ ] **Step 7: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/sign.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/sign_ajax.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/amd \
        mod_customcert_moodle42_2023042419/customcert/element/tte/lang \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/sign_ajax_test.php
git commit -m "feat(tte): add the signing session page and its browser-driven loop"
```

---

### Task 8: `passphrase.php` becomes the way into one element's queue

**Files:**
- Modify: `TTE/passphrase.php`, `TTE/classes/element.php` (status panel copy), both lang packs
- Test: update `TTE/tests/signer_access_test.php`

**Interfaces:** consumes Task 7's page. The token link keeps working and keeps its uniform invalid-token message; what changes is where a verified passphrase goes.

- [ ] **Step 1: Write the failing test** — extend `signer_access_test.php`:

```php
public function test_a_verified_passphrase_is_not_written_anywhere(): void
    // after the page's verify branch runs, assert no column of the signer row contains it

public function test_the_token_survives_verification(): void
    // assert signer_store::token_is_live($reloaded) === true, so the official can come back
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/signer_access_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; `passphrase.php` still calls `store_verified_passphrase()`, which Task 4 deleted, so the file is broken until this task lands.

- [ ] **Step 3: Rewrite the submit branch of `passphrase.php`**

Replace `signer_store::store_verified_passphrase($record->id, $data->passphrase)` with `signer_store::mark_verified($record->id)` followed by handing the passphrase straight to the same AMD module Task 7 uses, scoped to this one element's queue (`signing_queue::items_for_user($USER->id)` filtered to `$record->elementid`). Keep every existing guard above it untouched: the logout branch, `require_login()`, the uniform `passphraselinkinvalid` message, the `user_may_open()` gate with its rationed `signer_access_denied` event, the masked NIK, the preview iframe. Replace the `passphrasestored` success string with one that says the signing session has started.

Add the link to the central `sign.php` in `element::render_status_panel()` beside the token link, so an operator can point an official at either.

- [ ] **Step 4: Verify**

Run: `php -l TTE/passphrase.php TTE/classes/element.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`
Run: `grep -n 'passphraselinkinvalid\|require_login\|user_may_open\|allow_denial_log' TTE/passphrase.php` → all four still present.

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/passphrase.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/classes/element.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/lang \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/signer_access_test.php
git commit -m "feat(tte): turn the passphrase link into a one-element signing session"
```

---

### Task 9: Hold the email until the certificate is genuinely signed

**Files:**
- Modify: `SRC/classes/task/email_certificate_task.php`, `SRC/classes/task/issue_certificates_task.php`, `TTE/classes/signing_session.php`
- Test: `TTE/tests/email_hold_test.php`

**Interfaces:**
- Consumes: `template::has_tte_element()` (made public in Task 3), `signing_progress::is_complete()`.
- Produces: `signing_session::queue_certificate_email(int $issueid, int $customcertid): void` — queues `\mod_customcert\task\email_certificate_task` as an **adhoc** task, and only when the issue's `emailed` is still 0.

**The rule that must not be broken:** the hold applies **only** when the template carries a TTE element. Most activities on this site do not, and a blanket hold would stop their mail forever.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/email_hold_test.php
public function test_a_certificate_without_a_tte_element_is_emailed_as_before(): void
    // run issue_certificates_task; assert the issue's emailed === 1

public function test_a_tte_certificate_is_not_emailed_when_the_issue_is_created(): void
    // assert emailed === 0 and no message was sent

public function test_the_email_task_refuses_an_incomplete_tte_certificate(): void
    // execute email_certificate_task directly
    // assert emailed is still 0 and no mail was sent -- the second layer of defence

public function test_completing_the_chain_queues_the_email(): void
    // sign every element via signing_session
    // assert an adhoc email_certificate_task exists for that issueid

public function test_an_issue_already_emailed_is_never_emailed_again(): void
    // emailed = 1 beforehand; complete the chain
    // assert no new adhoc task was queued

public function test_a_held_issue_stays_eligible_and_countable(): void
    // Review Focus #5: hold three issues, then
    // assert signing_queue::count_for_user($official) === 3 and every emailed === 0
    // so the backlog is visible rather than lost
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/email_hold_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; today the email goes out at issue time regardless.

- [ ] **Step 3: Add the hold in both places**

In `issue_certificates_task.php` (the block at lines 193-203): before queueing or executing the task, build the template and skip the email entirely when `has_tte_element()` is true — the issue is still created, only the mail waits. In `email_certificate_task::execute()`, after `$customcert` is loaded and **before** `generate_pdf()` is called, return early when the template carries a TTE element and neither `signing_progress::is_complete()` nor `is_legacy_complete()` holds — the same combined rule Task 3 serves on, so the two never disagree about whether a document is valid; the early return must happen before the `set_field('customcert_issues', 'emailed', 1, ...)` at the end, so a held issue stays eligible. Guard `signing_progress` behind `class_exists()` so the module still works if the subplugin is removed.

Because the early return sits above every `email_to_user()` call in the method, it holds the learner's mail, the teachers' mail and `emailothers` in one stroke — none of them may receive a PREVIEW. It also leaves `emailed` untouched, so an issue that was already `emailed = 1` before this change is never picked up again.

In `signing_session::sign_one()`, when the result is `complete`, call `queue_certificate_email()`.

Nothing here touches the learner's own access: they can still download the PREVIEW from the activity page whenever they like. Only the email waits.

- [ ] **Step 4: Verify**

Run: `php -l` on the three changed files → `No syntax errors detected` for each.
Run: `grep -n 'has_tte_element' SRC/classes/task/*.php` → one hit in each task file.

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/classes/task \
        mod_customcert_moodle42_2023042419/customcert/element/tte/classes/signing_session.php \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/email_hold_test.php
git commit -m "feat(tte): hold certificate email until every signature has landed"
```

---

### Task 10: Tell the officials there is a queue waiting

**Files:**
- Create: `TTE/db/tasks.php`, `TTE/db/messages.php`, `TTE/classes/task/notify_signers.php`
- Modify: both lang packs
- Test: `TTE/tests/notify_signers_test.php`

**Interfaces:**
- Consumes: `signing_queue::count_for_user()`, `signing_queue::activities_for_user()`.
- Produces: scheduled task `customcertelement_tte\task\notify_signers`, daily at 07:00, and message provider `customcertelement_tte/signerqueue`.

- [ ] **Step 1: Write the failing test**

```php
// TTE/tests/notify_signers_test.php
public function test_an_official_with_a_queue_is_messaged_once(): void
    // assert exactly one message to that user, and its body contains the count and a link to sign.php

public function test_an_official_with_an_empty_queue_is_not_messaged(): void
    // assert zero messages

public function test_each_official_hears_only_about_their_own_queue(): void
    // two officials, different counts; assert each message carries its own number
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/notify_signers_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; the task class is absent.

- [ ] **Step 3: Implement**

`db/messages.php` declares `signerqueue` with `defaults` of `MESSAGE_PERMITTED + MESSAGE_DEFAULT_LOGGEDOFF + MESSAGE_DEFAULT_LOGGEDIN` for `popup` and `email`. `db/tasks.php` declares the scheduled task at minute `0`, hour `7`, every day. `notify_signers::execute()` collects the distinct `userid`s from `{customcert_tte_signer}` where `userid IS NOT NULL`, asks `count_for_user()` for each, skips zeros, and sends a `\core\message\message` with `component = 'customcertelement_tte'`, `name = 'signerqueue'`, `userfrom = \core_user::get_noreply_user()`, a `contexturl` of `/mod/customcert/element/tte/sign.php`, and a body built from `signerqueuemessage` carrying the count.

- [ ] **Step 4: Verify**

Run: `php -l TTE/db/tasks.php TTE/db/messages.php TTE/classes/task/notify_signers.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected` for each.
Run a one-liner that includes `TTE/db/messages.php` and reports whether `$messageproviders` has the `signerqueue` key → `OK`.

- [ ] **Step 5: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte/db \
        mod_customcert_moodle42_2023042419/customcert/element/tte/classes/task \
        mod_customcert_moodle42_2023042419/customcert/element/tte/lang \
        mod_customcert_moodle42_2023042419/customcert/element/tte/tests/notify_signers_test.php
git commit -m "feat(tte): message officials daily about the certificates awaiting them"
```

---

### Task 11: Privacy, string parity, and the packaged zip

**Files:**
- Modify: `TTE/classes/privacy/provider.php`, `TTE/tests/privacy_provider_test.php`, both lang packs
- Build: `dist/mod_customcert_tte_moodle42.zip` via `tools/package-plugins.ps1`

**Interfaces:** consumes nothing new; closes out the plan.

- [ ] **Step 1: Write the failing test** — extend `privacy_provider_test.php`:

```php
public function test_the_metadata_no_longer_claims_a_passphrase_column(): void
    // assert the customcert_tte_signer collection has no 'passphrase' key

public function test_the_metadata_declares_the_stored_signed_document(): void
    // assert a file-area item for customcertelement_tte/signedcertificate is declared

public function test_deleting_a_user_removes_their_partially_signed_documents(): void
    // store a partial document for the user's issue, run delete_data_for_user
    // assert signed_store::get(...) === null
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php -l TTE/tests/privacy_provider_test.php 2>&1 | grep -v 'PHP Startup'` → `No syntax errors detected`; the provider still declares `passphrase`.

- [ ] **Step 3: Update the provider**

Remove the `passphrase` column from `get_metadata()` and the matching `privacy:metadata:*` strings from both packs. Add the `signedcertificate` file area to the metadata, and make `export_user_data()`, `delete_data_for_user()`, `delete_data_for_users()` and `delete_data_for_all_users_in_context()` account for the stored document, partial or complete. Keep the `AND s.userid IS NOT NULL` guard that stops a context-wide delete from touching legacy unbound rows.

- [ ] **Step 4: Verify the whole plugin**

Run `php -l` over every `.php` under `TTE` and over `SRC/classes/template.php` and `SRC/classes/task/*.php` → `No syntax errors detected` for all.
Run the lang-parity script: count `^$string` in both packs, diff the key sets, and check `{$a` placeholder agreement → equal counts, 0 missing, 0 extra, 0 placeholder mismatches.
Run a `get_string()` audit: extract every `'...', 'customcertelement_tte'` key referenced across `TTE` and assert each is defined in both packs → 0 undefined.
Run: `grep -rn "passphrase" TTE/db/ SRC/classes/template.php` → no hit that stores one.

- [ ] **Step 5: Build the zips**

Run: `& 'c:\laragon\www\moodlePlugin\tools\package-plugins.ps1' -RepoRoot 'c:\laragon\www\moodlePlugin'`
(`powershell -File` fails here: `$PSScriptRoot` comes through empty, so `Split-Path` has nothing to bind. Invoke with `&` and an explicit `-RepoRoot`.)
Expected: `dist/` rebuilt. Then verify the archive lists `element/tte/sign.php`, `element/tte/amd/build/signing_session.min.js`, `element/tte/db/messages.php`, **no** `element/tte/expire.php`, and `version.php` carrying `2026121540`.

- [ ] **Step 6: Commit**

```bash
git add mod_customcert_moodle42_2023042419/customcert/element/tte dist
git commit -m "feat(tte): drop the passphrase from the privacy metadata and declare the stored document"
```
