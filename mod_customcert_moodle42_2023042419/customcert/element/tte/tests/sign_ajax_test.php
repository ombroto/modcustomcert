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
 * Tests for the authority behind the signing session's endpoint.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

require_once(__DIR__ . '/fixtures/capturing_signing_session.php');
require_once(__DIR__ . '/fixtures/answering_signing_request.php');

/**
 * Tests for the authority behind the signing session's endpoint.
 *
 * The endpoint itself is a dozen lines of transport: require_login, require_sesskey,
 * POST only, HTTPS, three parameters and json_encode. What is worth a test is the
 * authority it leans on and the promises the page around it makes to an official -
 * that a stranger cannot sign, that a refused passphrase costs an attempt and stops
 * before the loop, and that closing the tab halfway leaves the signed ones signed and
 * the rest queued. Those are exercised here through the same calls the endpoint and
 * the page make, so a change that breaks them breaks this file.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_session
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sign_ajax_test extends advanced_testcase {

    /** @var string the passphrase these tests type; it must never land anywhere. */
    const PASSPHRASE = 'RAHASIA123';

    /**
     * Builds an activity whose single-signer template has certificates waiting.
     *
     * @param int $learners how many issued certificates are waiting
     * @return stdClass context, elementid, officialid, signerrowid and issueids
     */
    protected function build_queue(int $learners = 5): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        capturing_signing_session::reset();

        $course = $this->getDataGenerator()->create_course();
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($customcert->cmid);
        $record = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $record->id,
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
            'font' => null,
            'fontsize' => null,
            'colour' => null,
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
        $signerrow = signer_store::get_by_element($elementid);
        signer_store::mark_verified((int) $signerrow->id);

        $issueids = [];
        for ($i = 0; $i < $learners; $i++) {
            $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $issueids[] = (int) $DB->insert_record('customcert_issues', (object) [
                'customcertid' => $customcert->id,
                'userid' => $learner->id,
                'code' => \mod_customcert\certificate::generate_code(),
                'emailed' => 0,
                'timecreated' => time(),
            ]);
        }

        return (object) [
            'context' => $context,
            'customcertid' => (int) $customcert->id,
            'elementid' => $elementid,
            'officialid' => (int) $official->id,
            'signerrowid' => (int) $signerrow->id,
            'issueids' => $issueids,
        ];
    }

    /**
     * An account the element is not bound to is refused, whatever it posts.
     *
     * The endpoint believes nothing the browser sends but the three ids, so this is the
     * only thing standing between a logged in stranger and a signing operation spent on
     * somebody else's certificate.
     */
    public function test_an_unbound_account_is_refused(): void {
        $fixture = $this->build_queue(1);
        $stranger = $this->getDataGenerator()->create_user();

        $result = capturing_signing_session::sign_one((int) $stranger->id, $fixture->issueids[0],
            $fixture->elementid, self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame(signing_session::REASON_NOT_BOUND, $result->reason);
        $this->assertSame([], capturing_signing_session::$calls);
        $this->assertFalse(signing_queue::may_sign((int) $stranger->id, $fixture->issueids[0], $fixture->elementid));
    }

    /**
     * A refused passphrase costs one attempt and leaves the queue untouched.
     *
     * This is why the page verifies once before the loop: a passphrase the service will
     * turn down must not be tried against three hundred certificates, because every try
     * spends one of the five attempts the official's link has.
     */
    public function test_a_rejected_passphrase_spends_an_attempt_and_stops_before_the_loop(): void {
        global $DB;

        $fixture = $this->build_queue(3);
        $before = signer_store::attempts_left($fixture->signerrowid);

        // The verification itself spends the attempt. Nothing here records one: delete
        // the record_failed_attempt() call from signing_request::verify() and this test
        // fails, which is the whole point of calling the real thing.
        answering_signing_request::reset();
        answering_signing_request::$throw = new passphrase_rejected_exception('servicesaidno');

        $answer = answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        $this->assertFalse($answer['verified']);
        $this->assertSame($before - 1, $answer['attemptsleft']);
        $this->assertCount(1, answering_signing_request::$calls);
        $this->assertSame(self::PASSPHRASE, answering_signing_request::$calls[0]['passphrase']);
        $this->assertSame($before - 1, signer_store::attempts_left($fixture->signerrowid));
        $this->assertSame(0, $DB->count_records(signature_log::TABLE, ['elementid' => $fixture->elementid]));
        $this->assertSame(3, signing_queue::count_for_user($fixture->officialid));
        $this->assertSame([], capturing_signing_session::$calls);

        // The attempt row records a code, never the words the service chose or the
        // passphrase they can quote back.
        $row = $DB->get_record(signer_store::TABLE, ['id' => $fixture->signerrowid], '*', MUST_EXIST);
        // The code the service's refusal carried, which is what verify() passes on.
        $this->assertSame('servicesaidno', $row->lastfailure);
        foreach ((array) $row as $value) {
            $this->assertStringNotContainsString(self::PASSPHRASE, (string) $value);
        }
    }

    /**
     * A tab closed halfway leaves the signed ones stored and the rest queued.
     *
     * The interface promises this in so many words (signingkeeptabopen), and it is only
     * true because each request signs one certificate and stores it before the next is
     * asked for.
     */
    public function test_a_closed_tab_leaves_the_signed_ones_stored_and_the_rest_queued(): void {
        $fixture = $this->build_queue(5);

        foreach (array_slice($fixture->issueids, 0, 2) as $issueid) {
            $result = capturing_signing_session::sign_one($fixture->officialid, $issueid,
                $fixture->elementid, self::PASSPHRASE);
            $this->assertTrue($result->signed);
        }

        // The tab is closed here: nothing else is asked for.
        foreach (array_slice($fixture->issueids, 0, 2) as $issueid) {
            $this->assertNotNull(signed_store::get($fixture->context, $issueid));
        }
        foreach (array_slice($fixture->issueids, 2) as $issueid) {
            $this->assertNull(signed_store::get($fixture->context, $issueid));
        }

        $this->assertSame(3, signing_queue::count_for_user($fixture->officialid));
        $this->assertCount(3, signing_queue::items_for_user($fixture->officialid));
    }

    /**
     * Every refusal the engine can answer with has a string in both language packs.
     *
     * The page and the loop both render get_string('reason_' . $code), so a code without
     * a string is an exception thrown at the official instead of an explanation.
     */
    public function test_every_refusal_code_can_be_shown_to_the_official(): void {
        $this->resetAfterTest();

        $codes = [
            signing_session::REASON_NOT_BOUND,
            signing_session::REASON_ALREADY_SIGNED,
            signing_session::REASON_PREDECESSOR_UNSIGNED,
            signing_session::REASON_NOT_VERIFIED,
            signing_session::REASON_NO_PARTIAL,
            signing_session::REASON_NOT_SIGNABLE,
            signing_session::REASON_SIGNING_IN_PROGRESS,
        ];

        foreach ($codes as $code) {
            foreach (['en', 'id'] as $lang) {
                $string = get_string_manager()->get_string('reason_' . $code, 'customcertelement_tte', null, $lang);
                $this->assertNotEmpty($string);
                $this->assertStringNotContainsString('[[', $string);
            }
        }
    }

    /**
     * The signing path refuses to run over plain HTTP.
     *
     * Both the page and the endpoint ask this one question, because the passphrase is in
     * the body of every request the loop makes.
     */
    public function test_plain_http_is_refused_unless_a_developer_is_debugging(): void {
        global $CFG;

        $this->resetAfterTest();

        $CFG->wwwroot = 'https://example.com';
        unset($CFG->debugdeveloper);
        $this->assertTrue(signing_session::transport_is_secure());

        $CFG->wwwroot = 'http://example.com';
        $this->assertFalse(signing_session::transport_is_secure());

        // Turning on developer debugging to chase an unrelated bug is ordinary
        // administration. It must not put every official's passphrase on the wire.
        $CFG->debugdeveloper = true;
        $this->assertFalse(signing_session::transport_is_secure());

        // A loopback host is the one place there is no network to watch.
        foreach (['http://localhost', 'http://localhost:8080', 'http://127.0.0.1/moodle'] as $local) {
            $CFG->wwwroot = $local;
            $this->assertTrue(signing_session::transport_is_secure());
        }

        // Not a loopback host, however it is spelled.
        foreach (['http://localhost.example.com', 'http://127.0.0.1.example.com'] as $remote) {
            $CFG->wwwroot = $remote;
            $this->assertFalse(signing_session::transport_is_secure());
        }
    }

    /**
     * An account the element is not bound to cannot spend another official's attempts.
     *
     * The element id is a number the browser chose, so this is the only thing standing
     * between a logged in stranger and five refused attempts against somebody else's
     * link - which would lock its owner out of their own queue.
     */
    public function test_verifying_against_an_element_of_somebody_elses_is_refused(): void {
        $fixture = $this->build_queue(1);
        $stranger = $this->getDataGenerator()->create_user();
        $before = signer_store::attempts_left($fixture->signerrowid);

        answering_signing_request::reset();
        $answer = answering_signing_request::verify((int) $stranger->id, $fixture->elementid,
            self::PASSPHRASE);

        $this->assertFalse($answer['verified']);
        $this->assertSame(signing_session::REASON_NOT_BOUND, $answer['reason']);
        $this->assertSame([], answering_signing_request::$calls);
        $this->assertSame($before, signer_store::attempts_left($fixture->signerrowid));
    }

    /**
     * The session lock is released before the request goes anywhere near the service.
     *
     * A signing request that holds it for the length of the round trip - up to the
     * signing timeout, 60 seconds by default - freezes every other Moodle tab the
     * official has open, and a three hundred certificate run does that for hours. The
     * official's way out of a frozen tab is to close it, which is the one thing the
     * signing page tells them not to do.
     *
     * Asserted on the order of the statements rather than on the behaviour, because the
     * endpoint is a script: there is no seam to call and no return value that says when
     * the lock went. What matters is that write_close() stands after require_sesskey(),
     * which reads the key out of the session, and before either of the two calls that can
     * reach the service.
     */
    public function test_the_session_lock_is_released_before_the_service_is_called(): void {
        $source = file_get_contents(__DIR__ . '/../sign_ajax.php');

        $close = strpos($source, '\\core\\session\\manager::write_close();');
        $sesskey = strpos($source, 'require_sesskey();');
        $sign = strpos($source, 'signing_session::sign_one(');
        $verify = strpos($source, 'signing_request::verify(');

        $this->assertNotFalse($close, 'sign_ajax.php must release the session lock');
        $this->assertNotFalse($sesskey);
        $this->assertNotFalse($sign);
        $this->assertNotFalse($verify);

        $this->assertGreaterThan($sesskey, $close, 'the sesskey is read out of the session');
        $this->assertLessThan($sign, $close, 'the lock must not be held across a signature');
        $this->assertLessThan($verify, $close, 'nor across a verification');
    }

    /**
     * The browser loop verifies per element, and the shipped build is what src says.
     *
     * The loop itself cannot be exercised from here - it is a browser module, and this
     * suite has no way to run one. What can be asserted is the two things a later edit
     * most easily gets wrong: that verification is no longer keyed to the first item of
     * the queue, which stranded an official holding elements under two NIKs; and that
     * amd/build is still a byte-for-byte copy of amd/src, because on this plugin it is a
     * plain copy and a src-only edit would ship nothing at all.
     */
    public function test_the_browser_loop_verifies_per_element_and_the_build_matches(): void {
        $src = __DIR__ . '/../amd/src/signing_session.js';
        $build = __DIR__ . '/../amd/build/signing_session.min.js';

        $this->assertFileExists($src);
        $this->assertFileExists($build);
        $this->assertSame(md5_file($src), md5_file($build),
            'amd/build must be a byte-for-byte copy of amd/src');

        $code = file_get_contents($src);
        $this->assertStringNotContainsString('config.items[0].elementid', $code,
            'verification must not be keyed to the first item of the queue');
        $this->assertStringContainsString('verdicts[item.elementid]', $code,
            'the loop must carry a verdict for each element');
    }

    /**
     * The loop is told the scope it is running in, so it can be told when more arrives.
     *
     * An official holding two consecutive positions in a chain makes their own second
     * position eligible by finishing the first, and those certificates were not in the
     * list the page handed the loop. Without the scope travelling with the loop the
     * endpoint cannot count what is still waiting in the same terms the page used, and
     * the official is told "done" with work still queued.
     */
    public function test_the_loop_carries_the_scope_its_page_narrowed_to(): void {
        $fixture = $this->build_queue(1);
        $items = signing_queue::items_for_user($fixture->officialid);
        $this->assertNotEmpty($items);

        $all = signing_loop::config($items);
        $this->assertSame(0, $all['scopecustomcertid']);
        $this->assertSame(0, $all['scopeelementid']);

        $filtered = signing_loop::config($items, $fixture->customcertid);
        $this->assertSame($fixture->customcertid, $filtered['scopecustomcertid']);

        $token = signing_loop::config($items, null, $fixture->elementid);
        $this->assertSame($fixture->elementid, $token['scopeelementid']);
        $this->assertSame(0, $token['scopecustomcertid']);

        // Both of the strings this wave added have to reach the browser, or the loop
        // renders a bare error code at an official.
        $this->assertArrayHasKey('morequeued', $all['strings']);
        $this->assertArrayHasKey(signing_session::REASON_TOO_MANY_FAILURES, $all['reasons']);
    }
}
