<?php
// This file is part of the customcert module for Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Proves the passphrase is never kept anywhere.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use cache;
use stdClass;

require_once(__DIR__ . '/fixtures/answering_signing_request.php');
require_once(__DIR__ . '/fixtures/capturing_signing_session.php');

/**
 * Proves the passphrase is never kept anywhere.
 *
 * BSrE forbids "applying any mechanism for storing the passphrase in the
 * application, database or session". Two halves are guarded here. The structural half
 * asserts absence - re-adding the column or an accessor breaks it even if the new code
 * works perfectly. The end-to-end half drives a real passphrase through a whole
 * verify-and-sign, the way the signing session does, and then sweeps every place a
 * copy could have landed: every table of the database, every property of $SESSION,
 * every cache this plugin defines, the stored documents, the whole dataroot and the
 * debugging stream. That sweep is the only test that ever covers the session and MUC
 * half of the rule, because it is the only one with a passphrase in its hands.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_store
 * @covers     \customcertelement_tte\signing_request
 * @covers     \customcertelement_tte\signing_session
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class no_passphrase_storage_test extends advanced_testcase {

    /** @var string the secret the structural assertions look for. */
    const SECRET = 'RAHASIA123';

    /**
     * @var string the passphrase the end-to-end test actually types.
     *
     * Deliberately awkward: the slash and the non-ASCII character are escaped by
     * json_encode and by a URL, so a sweep that only looked for the raw bytes would
     * walk past a copy that had been written through either.
     */
    const TYPED = 'RAHASIA/123-ü';

    /**
     * The signer table has no column that could hold a passphrase.
     */
    public function test_the_signer_table_has_no_passphrase_column(): void {
        global $DB;

        $this->resetAfterTest();

        $this->assertFalse($DB->get_manager()->field_exists(signer_store::TABLE, 'passphrase'));
    }

    /**
     * Nothing on the store offers to hand a passphrase back.
     */
    public function test_signer_store_exposes_no_passphrase_accessor(): void {
        $gone = [
            'store_verified_passphrase',
            'get_passphrase',
            'expire',
            'has_expired',
            'passphrase_expiry',
            'get_passphrase_lifetime',
        ];

        foreach ($gone as $method) {
            $this->assertFalse(method_exists(signer_store::class, $method), $method);
        }

        // 'expired' only ever meant "the stored passphrase aged out", so with nothing
        // stored the status itself has no meaning left.
        $this->assertFalse(defined(signer_store::class . '::STATUS_EXPIRED'));
    }

    /**
     * Verifying writes a status and a timestamp, and nothing else at all.
     *
     * This checks the shape of what verifying leaves behind, and only that. It used to
     * carry $SESSION and cache assertions as well; they searched for a secret no test
     * here ever typed, so they could not fire, and a guard that cannot fire is worse
     * than none - the next person reading this file for assurance counts it as one.
     * They are gone. The real sweep is
     * test_a_whole_verify_and_sign_leaves_the_passphrase_nowhere below, which is the
     * only test in this plugin with a passphrase in its hands.
     */
    public function test_verifying_leaves_behind_only_a_status_and_a_timestamp(): void {
        global $DB;

        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);

        // mark_verified() is given no passphrase, because there is no parameter to give
        // one to. That absent parameter is the point: it is what makes storing one
        // impossible rather than merely absent from this call.
        signer_store::mark_verified($record->id);

        // Asserted positively, because "no passphrase here" is not something this test
        // can honestly claim - it never typed one. What it can say is exactly which
        // columns verifying touches, so a column that started holding something new
        // would have to be added here before this passes again.
        $reloaded = $DB->get_record(signer_store::TABLE, ['id' => $record->id]);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $reloaded->status);
        $this->assertNotEmpty($reloaded->timeverified);
        $this->assertEquals(0, (int) $reloaded->attempts);
        $this->assertNull($reloaded->lastfailure);

        // The two failure-detail columns are cleared by the same call, and asserted null
        // here for the same reason the three above are: verifying is the moment the row
        // stops describing a failure, and a code left behind would be an administrator
        // reading last week's outage against this week's accepted passphrase.
        $this->assertNull($reloaded->lastfailurehttp);
        $this->assertNull($reloaded->lastfailurecode);
        $this->assertEquals(['id', 'elementid', 'userid', 'status', 'token', 'tokenexpiry',
            'attempts', 'lastfailure', 'lastfailurehttp', 'lastfailurecode', 'timeverified',
            'timecreated', 'timemodified'],
            array_keys((array) $reloaded), 'a new column on this table needs a new sweep');
    }

    /**
     * Verifying leaves the link usable.
     *
     * The link is now how an official reaches their signing queue, so killing it the
     * moment they first prove the passphrase would lock them out of the very thing
     * verifying was for.
     */
    public function test_mark_verified_keeps_the_token_live(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        $token = $record->token;

        signer_store::mark_verified($record->id);

        $reloaded = signer_store::get_by_element(42);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $reloaded->status);
        $this->assertEquals($token, $reloaded->token);
        $this->assertTrue(signer_store::token_is_live($reloaded));
    }

    /**
     * Builds an issued certificate with one TTE element, bound to one official.
     *
     * @return stdClass context, issueid, elementid and the official's account
     */
    protected function build_issued_certificate(): stdClass {
        global $DB;

        $this->setAdminUser();
        answering_signing_request::reset();
        capturing_signing_session::reset();

        $course = $this->getDataGenerator()->create_course();
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($customcert->cmid);
        $template = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $template->id,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $elementid = (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => 'TTE',
            'element' => 'tte',
            'data' => json_encode(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 30]),
            'posx' => 0,
            'posy' => 0,
            'width' => 30,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $official = $this->getDataGenerator()->create_user();
        signer_store::ensure_row($elementid);
        signer_store::set_signer_user($elementid, (int) $official->id);

        $issueid = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $customcert->id,
            'userid' => $learner->id,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        return (object) [
            'context' => $context,
            'issueid' => $issueid,
            'elementid' => $elementid,
            'official' => (int) $official->id,
        ];
    }

    /**
     * Every form a copy of the passphrase could have been written in.
     *
     * Encodings first, because a value that went through json_encode, a URL or HTML
     * escaping is still the passphrase. Then the two digests, because "we only keep a
     * hash of it" is a storage mechanism too, and the rule forbids any.
     *
     * @param string $secret the passphrase that was typed
     * @return string[]
     */
    protected function needles(string $secret): array {
        return array_values(array_unique([
            $secret,
            trim(json_encode($secret), '"'),
            rawurlencode($secret),
            urlencode($secret),
            htmlspecialchars($secret, ENT_QUOTES),
            base64_encode($secret),
            md5($secret),
            sha1($secret),
        ]));
    }

    /**
     * Renders anything a store handed back as text that can be searched.
     *
     * json_encode() returns false on invalid UTF-8, and (string) false is the empty
     * string - which contains no needle, so a row of non-UTF-8 bytes would have been
     * waved through by a sweep that trusted it. That is precisely the shape this test
     * exists to catch: a sweep that passes while a copy survives. Invalid bytes are
     * substituted rather than refused, and serialize() is appended because the
     * substitution itself destroys the bytes it replaces - a passphrase mangled by
     * JSON_INVALID_UTF8_SUBSTITUTE would still be intact in the serialised form.
     *
     * @param mixed $value whatever was read out of a store
     * @return string
     */
    protected function searchable($value): string {
        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return ($json === false ? '' : $json) . '|' . serialize($value);
    }

    /**
     * Fails if a haystack holds the passphrase in any form.
     *
     * @param mixed $value whatever was read out of a store
     * @param string $where what is being swept, for the failure message
     */
    protected function assert_free_of_the_passphrase($value, string $where): void {
        $haystack = is_string($value) ? $value . '|' . $this->searchable($value) : $this->searchable($value);

        // No "the haystack is not empty" assertion here on purpose: serialize() never
        // returns an empty string, so such an assertion could not fire, and this file
        // has just had one set of un-fireable guards removed for exactly that reason.
        // What makes the haystack trustworthy is that serialize() cannot lose bytes,
        // not an assertion about its length.
        foreach ($this->needles(self::TYPED) as $needle) {
            $this->assertStringNotContainsString($needle, $haystack, $where);
        }
    }

    /**
     * A whole verify-and-sign leaves the passphrase in no store of any kind.
     *
     * This is the test the rule actually needs, and the one that could not be written
     * until the signing session existed. It types a passphrase, has the real
     * signing_request check it - the binding, the rows marked, the attempt accounting
     * are all the real class's - and then has the real signing_session sign a real
     * rendered certificate with it. Only the two calls that would reach BSrE are
     * answered locally.
     *
     * Then it looks everywhere: every table of the database rather than the signer row
     * alone, because a copy "somewhere safe" would be in some other table; every
     * property of $SESSION and every cache this plugin defines, which is the half of
     * the rule no other test reaches; the documents that were stored; the entire
     * dataroot, which covers a file written anywhere under it; and the debugging
     * stream, because an exception message quoting the service's reply would land there.
     */
    public function test_a_whole_verify_and_sign_leaves_the_passphrase_nowhere(): void {
        global $DB, $SESSION, $USER, $CFG;

        $this->resetAfterTest();

        $fixture = $this->build_issued_certificate();

        // The passphrase is typed once and used twice, exactly as the browser loop uses
        // it: once to be checked, once to sign with.
        $answer = answering_signing_request::verify($fixture->official, $fixture->elementid, self::TYPED);
        $result = capturing_signing_session::sign_one($fixture->official, $fixture->issueid,
            $fixture->elementid, self::TYPED);

        // Proof that the sweep below is hunting for something this process really held:
        // both halves ran, both were given the passphrase, and a document was signed
        // with it. Without these the sweep would pass on a run where nothing happened.
        $this->assertTrue($answer['verified'], 'the verification ran');
        $this->assertEquals(self::TYPED, answering_signing_request::$calls[0]['passphrase']);
        $this->assertTrue($result->signed, 'a certificate was signed');
        $this->assertCount(1, capturing_signing_session::$calls);
        $this->assertEquals(self::TYPED,
            capturing_signing_session::$calls[0]['signerinfo']['passphrase'] ?? null,
            'the passphrase reached the service payload, which is where it is allowed to be');

        // 1. The database, all of it. The signer row is only the obvious place.
        foreach ($DB->get_tables() as $table) {
            foreach ($DB->get_records($table) as $row) {
                $this->assert_free_of_the_passphrase($row, 'table ' . $table);
            }
        }

        // 2. The session, which the rule names explicitly.
        foreach ((array) $SESSION as $property => $value) {
            $this->assert_free_of_the_passphrase($value, '$SESSION->' . $property);
        }
        foreach ((array) $USER as $property => $value) {
            $this->assert_free_of_the_passphrase($value, '$USER->' . $property);
        }

        // 3. MUC, which the rule names too. Every cache this plugin defines, probed on
        // every key this run could plausibly have used.
        $caches = [];
        require($CFG->dirroot . '/mod/customcert/element/tte/db/caches.php');
        foreach (array_keys($caches) as $cachename) {
            $cache = cache::make('customcertelement_tte', $cachename);
            foreach ([$fixture->elementid, $fixture->official, $fixture->issueid] as $key) {
                $this->assert_free_of_the_passphrase($cache->get($key), $cachename);
                $this->assert_free_of_the_passphrase($cache->get((string) $key), $cachename);
            }
        }

        // 4. The documents that were kept, read back as bytes.
        $files = get_file_storage()->get_area_files($fixture->context->id, signed_store::COMPONENT,
            signed_store::FILEAREA, $fixture->issueid, 'itemid', false);
        $this->assertNotEmpty($files, 'the partially signed document was stored');
        foreach ($files as $file) {
            $this->assert_free_of_the_passphrase($file->get_content(), 'stored document');
            $this->assert_free_of_the_passphrase($file->get_filename(), 'stored filename');
        }

        // 5. Every file under the dataroot, which is where a log file, a temp file or a
        // cache file would be.
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($CFG->dataroot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY);
        $swept = 0;
        $unreadable = [];
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getSize() > 4 * 1024 * 1024) {
                continue;
            }

            // Windows refuses a read on a file another handle holds with a deny-read
            // share, and this test runs while the process still holds some of its own.
            // The read is attempted anyway and the path kept: a file this sweep could
            // not look inside is not a file it may quietly call clean, so the paths are
            // asserted about below rather than skipped.
            $content = @file_get_contents($file->getPathname());
            if ($content === false) {
                $unreadable[] = $file->getPathname();
                continue;
            }

            $swept++;
            $this->assert_free_of_the_passphrase((string) $content, 'file ' . $file->getPathname());
        }
        $this->assertGreaterThan(0, $swept, 'the dataroot sweep read something');

        // Only Moodle's own lock files may be unreadable. Anything else that could not be
        // opened is a hole in the sweep, and the sweep is the only check in this plugin
        // that ever covers the dataroot.
        foreach ($unreadable as $path) {
            $this->assertMatchesRegularExpression('#[\\\\/]lock[\\\\/]#', $path,
                'the dataroot sweep could not read ' . $path . ', so it cannot vouch for it');
        }

        // 6. The debugging stream: a service reply can quote the passphrase straight
        // back, and an exception message carrying it would surface here.
        foreach ($this->getDebuggingMessages() as $message) {
            $this->assert_free_of_the_passphrase((string) $message->message, 'debugging');
        }
        $this->resetDebugging();
    }

    /**
     * Returns a file's code with every comment removed.
     *
     * The guard below matches text, and text cannot tell prose from code. Its first
     * version asserted that '$SESSION' did not appear in the source at all, and
     * passphrase.php contains the words "Setting $SESSION->wantsurl here" in a comment
     * explaining why it does not do that - so the guard was red on a clean checkout,
     * and a compliance guard that cries wolf on a clean checkout is a guard somebody
     * deletes. Rewording the comment would only have postponed it until the next one.
     *
     * @param string $path the file to read
     * @return string the code, with no comments in it
     */
    protected function code_only(string $path): string {
        $code = '';
        foreach (token_get_all(file_get_contents($path)) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }

        return $code;
    }

    /**
     * Nothing on the signing path reaches for a cache or the session at all.
     *
     * The sweep above can only look at keys it can name. This closes the gap from the
     * other side: no file on the path a passphrase travels asks MUC or $SESSION for
     * anything, so there is no store for a later edit to put one in. The two rate
     * counters are the exception the spec names, and they are keyed by token and
     * account and hold a count.
     *
     * The list includes the two files that actually hold the passphrase as a value -
     * api_client, which is the HTTP boundary, and element, whose get_signer_info() puts
     * it in the payload. Leaving the boundary out would have defeated the point: those
     * are the files with something to stash.
     */
    public function test_nothing_on_the_signing_path_touches_a_cache_or_the_session(): void {
        $root = __DIR__ . '/..';
        $onpath = [
            '/passphrase.php',
            '/sign.php',
            '/sign_ajax.php',
            '/classes/signing_request.php',
            '/classes/signing_session.php',
            '/classes/signing_loop.php',
            '/classes/signer_store.php',
            '/classes/form/signing_form.php',
            '/classes/api_client.php',
            '/classes/element.php',
        ];

        foreach ($onpath as $relative) {
            // Comments stripped first, so what is asserted about is code.
            $code = $this->code_only($root . $relative);

            $this->assertDoesNotMatchRegularExpression('/cache::make|cache_helper|get_cache/', $code,
                $relative . ' must not keep anything in MUC');
            $this->assertDoesNotMatchRegularExpression('/\$SESSION\s*(->|\[)/', $code,
                $relative . ' must not keep anything in the session');
            $this->assertDoesNotMatchRegularExpression('/error_log\(|mtrace\(/', $code,
                $relative . ' must not write to a log of its own');
        }

        // The guard above is only worth having if it can fail, and the comment-stripping
        // is the part a later edit is most likely to break quietly. The control is a
        // real file of this module's that really does write to the session - nothing
        // written here, and nothing appended to it, because a pattern matched against a
        // literal this test supplied would only prove the literal was supplied.
        $control = $root . '/../../classes/output/mobile.php';
        $this->assertMatchesRegularExpression('/\$SESSION\s*(->|\[)/',
            $this->code_only($control), 'the pattern must match a real use of the session');

        // And the other way: the comment in passphrase.php that explains why the page
        // does NOT set $SESSION->wantsurl must not be mistaken for a use of it. The
        // second assertion is what stops the first from passing because the comment was
        // quietly reworded away.
        $this->assertDoesNotMatchRegularExpression('/\$SESSION\s*(->|\[)/',
            $this->code_only($root . '/passphrase.php'),
            'a comment mentioning the session is prose, not code');
        $this->assertStringContainsString('$SESSION->wantsurl',
            file_get_contents($root . '/passphrase.php'),
            'the prose is still there, so the assertion above is not vacuous');
    }
}
