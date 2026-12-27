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
 * Tests for the log this plugin writes about passphrases and signatures.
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
 * Tests for the log this plugin writes about passphrases and signatures.
 *
 * The events are the only record of the whole class of failure that leaves no mark on
 * any row: a service that was down, a site account turned away, a signer the service
 * will not sign for. None of those cost the official an attempt, which is correct and
 * which is also why, without these lines, an outage would look from the log exactly
 * like nobody having tried to sign at all.
 *
 * Driven through the real verify() and sign_one() rather than by constructing events
 * directly. An event class that is only ever built by its own test proves that the
 * class works, not that anything ever fires it.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\event\passphrase_verified
 * @covers     \customcertelement_tte\event\passphrase_rejected
 * @covers     \customcertelement_tte\event\passphrase_check_failed
 * @covers     \customcertelement_tte\event\certificate_signed
 * @covers     \customcertelement_tte\event\certificate_sign_failed
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class event_test extends advanced_testcase {

    /** @var string the passphrase these tests type; it must never reach the log. */
    const PASSPHRASE = 'RAHASIA-123-abc';

    /** @var string the NIK on the element; it must never reach the log either. */
    const NIK = '3175000000000001';

    /**
     * Builds an activity whose single-signer template has certificates waiting.
     *
     * @param int $learners how many issued certificates are waiting
     * @param int|null $officialid an official to reuse, so two activities can share one
     * @return stdClass context, elementid, officialid, signerrowid, learnerids and issueids
     */
    protected function build_queue(int $learners = 2, ?int $officialid = null): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        capturing_signing_session::reset();
        answering_signing_request::reset();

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
            'data' => json_encode(['nik' => self::NIK, 'tampilan' => 'visible', 'height' => 30]),
            'font' => 'times',
            'fontsize' => 12,
            'colour' => '#000000',
            'posx' => 0,
            'posy' => 0,
            'width' => 30,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $officialid = $officialid ?? (int) $this->getDataGenerator()->create_user()->id;
        signer_store::ensure_row($elementid);
        signer_store::set_signer_user($elementid, $officialid);
        $signerrow = signer_store::get_by_element($elementid);
        signer_store::mark_verified((int) $signerrow->id);

        $issueids = [];
        $learnerids = [];
        for ($i = 0; $i < $learners; $i++) {
            $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $learnerids[] = (int) $learner->id;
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
            'contextid' => (int) $context->id,
            'customcertid' => (int) $customcert->id,
            'elementid' => $elementid,
            'officialid' => $officialid,
            'signerrowid' => (int) $signerrow->id,
            'learnerids' => $learnerids,
            'issueids' => $issueids,
        ];
    }

    /**
     * Returns the events of one class out of a sink.
     *
     * @param \phpunit_event_sink $sink the sink the events went to
     * @param string $class the fully qualified event class
     * @return array the matching events, in order
     */
    protected function events_of(\phpunit_event_sink $sink, string $class): array {
        return array_values(array_filter($sink->get_events(),
            fn($event) => $event instanceof $class));
    }

    /**
     * An accepted passphrase writes one line, naming who and which element.
     */
    public function test_an_accepted_passphrase_is_logged_once(): void {
        $fixture = $this->build_queue(1);
        $sink = $this->redirectEvents();

        answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        $events = $this->events_of($sink, event\passphrase_verified::class);
        $this->assertCount(1, $events);
        $this->assertSame($fixture->officialid, (int) $events[0]->userid);
        $this->assertSame($fixture->elementid, (int) $events[0]->objectid);
        $this->assertSame($fixture->contextid, (int) $events[0]->contextid);
        $this->assertSame(1, (int) $events[0]->other['rowcount']);
        $this->assertNotEmpty($events[0]->get_description());
    }

    /**
     * Two elements sharing one NIK produce one acceptance, not two.
     *
     * One answer from the service verified both rows, and logging it twice would read
     * as the official having been asked twice - which is the question this log exists
     * to answer honestly.
     */
    public function test_one_check_across_two_elements_logs_one_acceptance(): void {
        $fixture = $this->build_queue(1);

        // A second activity, not a second element on the same template. Two TTE elements
        // on one certificate are a chain: the second is not signable, and so not queued,
        // until the first has signed - so a fixture built that way would have exactly one
        // row to verify and would prove nothing. Two activities give the official two
        // live rows for the same NIK, which is the real shape this behaviour is for.
        $second = $this->build_queue(1, $fixture->officialid);

        $sink = $this->redirectEvents();

        $answer = answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        $this->assertTrue($answer['verified']);

        $events = $this->events_of($sink, event\passphrase_verified::class);
        $this->assertCount(1, $events, 'one check, one line');
        $this->assertSame(2, (int) $events[0]->other['rowcount'],
            'the one line still says how far the answer reached');

        // Both rows really were verified, so the single line is not hiding a second check.
        $this->assertSame(signer_store::STATUS_VERIFIED,
            signer_store::get_by_element($second->elementid)->status);
    }

    /**
     * A refused passphrase is logged with its codes and what it cost.
     */
    public function test_a_refused_passphrase_is_logged_with_its_codes(): void {
        $fixture = $this->build_queue(1);
        answering_signing_request::$throw = new passphrase_rejected_exception(
            new api_error(400, '2031'));

        $sink = $this->redirectEvents();
        answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        $events = $this->events_of($sink, event\passphrase_rejected::class);
        $this->assertCount(1, $events);
        $this->assertSame(api_error::CATEGORY_WRONG_PASSPHRASE, $events[0]->other['category']);
        $this->assertSame(400, (int) $events[0]->other['httpcode']);
        $this->assertSame('2031', $events[0]->other['apicode']);
        $this->assertSame(signer_store::MAX_ATTEMPTS - 1, (int) $events[0]->other['attemptsleft']);

        // The other kind of line must not also have been written: these two events are
        // how a reader tells "it cost them an attempt" from "it cost them nothing".
        $this->assertCount(0, $this->events_of($sink, event\passphrase_check_failed::class));
    }

    /**
     * A service failure is logged as a failure that cost the official nothing.
     */
    public function test_a_service_failure_is_logged_without_charging_an_attempt(): void {
        $fixture = $this->build_queue(1);
        answering_signing_request::$throw = new service_failure_exception(new api_error(500));

        $sink = $this->redirectEvents();
        answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        $events = $this->events_of($sink, event\passphrase_check_failed::class);
        $this->assertCount(1, $events);
        $this->assertSame('signservicefailed', $events[0]->other['reason']);
        $this->assertSame(api_error::CATEGORY_SERVICE, $events[0]->other['category']);
        $this->assertSame(500, (int) $events[0]->other['httpcode']);
        $this->assertNull($events[0]->other['apicode']);

        $this->assertCount(0, $this->events_of($sink, event\passphrase_rejected::class));
        $this->assertSame(signer_store::MAX_ATTEMPTS,
            signer_store::attempts_left($fixture->signerrowid));
    }

    /**
     * A service nobody could reach is logged with no codes at all.
     *
     * Null rather than zero, so a reader can tell "nothing answered" from "something
     * answered and refused" - which are different problems with different owners.
     */
    public function test_an_unreachable_service_is_logged_without_codes(): void {
        $fixture = $this->build_queue(1);
        answering_signing_request::$throw = new transport_exception('Connection refused');
        $this->assertDebuggingCalled();

        $sink = $this->redirectEvents();
        answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        $events = $this->events_of($sink, event\passphrase_check_failed::class);
        $this->assertCount(1, $events);
        $this->assertSame('signtransportfailed', $events[0]->other['reason']);
        $this->assertNull($events[0]->other['category']);
        $this->assertNull($events[0]->other['httpcode']);
        $this->assertSame(signer_store::MAX_ATTEMPTS,
            signer_store::attempts_left($fixture->signerrowid));
    }

    /**
     * A signature writes one line naming the learner, the issue and the order.
     */
    public function test_a_signature_is_logged_against_the_learner(): void {
        $fixture = $this->build_queue(1);
        $sink = $this->redirectEvents();

        $result = capturing_signing_session::sign_one($fixture->officialid,
            $fixture->issueids[0], $fixture->elementid, self::PASSPHRASE);

        $this->assertTrue($result->signed);

        $events = $this->events_of($sink, event\certificate_signed::class);
        $this->assertCount(1, $events);
        $this->assertSame($fixture->officialid, (int) $events[0]->userid);
        $this->assertSame($fixture->learnerids[0], (int) $events[0]->relateduserid);
        $this->assertSame($fixture->issueids[0], (int) $events[0]->other['issueid']);
        $this->assertSame(1, (int) $events[0]->other['signorder']);
        $this->assertSame('DOC-1', $events[0]->other['documentid']);
        $this->assertNotEmpty($events[0]->get_description());
    }

    /**
     * A failed signature is logged with the codes the service answered with.
     */
    public function test_a_failed_signature_is_logged_with_its_codes(): void {
        $fixture = $this->build_queue(1);
        capturing_signing_session::$throw = new service_failure_exception(new api_error(503));

        $sink = $this->redirectEvents();
        $result = capturing_signing_session::sign_one($fixture->officialid,
            $fixture->issueids[0], $fixture->elementid, self::PASSPHRASE);

        $this->assertFalse($result->signed);

        $events = $this->events_of($sink, event\certificate_sign_failed::class);
        $this->assertCount(1, $events);
        $this->assertSame($fixture->learnerids[0], (int) $events[0]->relateduserid);
        $this->assertSame('signservicefailed', $events[0]->other['reason']);
        $this->assertSame(api_error::CATEGORY_SERVICE, $events[0]->other['category']);
        $this->assertSame(503, (int) $events[0]->other['httpcode']);
        $this->assertCount(0, $this->events_of($sink, event\certificate_signed::class));
    }

    /**
     * The same codes reach the signature row, not only the log.
     *
     * The log can be turned off, trimmed, or shipped elsewhere. The row is what an
     * administrator still has months later when an official asks why one certificate in
     * a batch of three hundred never got signed.
     */
    public function test_a_failed_signature_records_its_codes_on_the_row(): void {
        global $DB;

        $fixture = $this->build_queue(1);
        capturing_signing_session::$throw = new request_refused_exception(
            new api_error(400, '2011'));

        capturing_signing_session::sign_one($fixture->officialid, $fixture->issueids[0],
            $fixture->elementid, self::PASSPHRASE);

        $row = $DB->get_record(signature_log::TABLE, ['issueid' => $fixture->issueids[0]],
            '*', MUST_EXIST);
        $this->assertSame(signature_log::STATUS_FAILED, $row->status);
        $this->assertSame('signrequestrefused', $row->reason);
        $this->assertSame(400, (int) $row->httpcode);
        $this->assertSame('2011', $row->apicode);
        $this->assertSame($fixture->officialid, (int) $row->userid);
    }

    /**
     * A successful signature records the Moodle account that made it.
     *
     * The NIK was always here and names the person BSrE knows. This names the person
     * this site knows, which is the half a Moodle administrator can actually act on.
     */
    public function test_a_signature_records_the_account_that_made_it(): void {
        global $DB;

        $fixture = $this->build_queue(1);

        capturing_signing_session::sign_one($fixture->officialid, $fixture->issueids[0],
            $fixture->elementid, self::PASSPHRASE);

        $row = $DB->get_record(signature_log::TABLE, ['issueid' => $fixture->issueids[0]],
            '*', MUST_EXIST);
        $this->assertSame(signature_log::STATUS_SIGNED, $row->status);
        $this->assertSame($fixture->officialid, (int) $row->userid);
        $this->assertNull($row->httpcode);
        $this->assertNull($row->apicode);
    }

    /**
     * Nothing any event carries contains the passphrase or the NIK.
     *
     * The NIK as well as the passphrase, deliberately. A national identity number in an
     * event is readable by everyone who may read the site's log, which is a wider circle
     * than the people who may read the element it came from - so the element id is the
     * handle these events use, and the NIK stays where it was.
     */
    public function test_no_event_carries_the_passphrase_or_the_nik(): void {
        $fixture = $this->build_queue(2);
        $sink = $this->redirectEvents();

        // One of each: an acceptance, a signature, a refusal and a failed signature.
        answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);
        capturing_signing_session::sign_one($fixture->officialid, $fixture->issueids[0],
            $fixture->elementid, self::PASSPHRASE);

        answering_signing_request::$throw = new passphrase_rejected_exception(
            new api_error(400, '2031'));
        answering_signing_request::verify($fixture->officialid, $fixture->elementid,
            self::PASSPHRASE);

        capturing_signing_session::$throw = new service_failure_exception(new api_error(500));
        capturing_signing_session::sign_one($fixture->officialid, $fixture->issueids[1],
            $fixture->elementid, self::PASSPHRASE);

        $events = $sink->get_events();
        $this->assertGreaterThanOrEqual(4, count($events), 'all four kinds were driven');

        foreach ($events as $event) {
            $haystack = var_export($event->get_data(), true) . $event->get_description();

            $this->assertStringNotContainsString(self::PASSPHRASE, $haystack,
                get_class($event) . ' carries the passphrase');
            $this->assertStringNotContainsString(self::NIK, $haystack,
                get_class($event) . ' carries the NIK');
        }
    }

    /**
     * A log store that throws cannot undo a signature that is already stored.
     *
     * The failure this whole wrapper exists for. By the time the event is built, the
     * document is stored and the signature row is in; letting the exception out would
     * tell the official their signature failed while the database says it did not, and
     * send them back to spend a second real signing operation on it.
     */
    public function test_a_failing_log_store_does_not_undo_a_signature(): void {
        global $DB, $CFG;

        $fixture = $this->build_queue(1);

        // A log store that cannot be loaded. Moodle resolves the list at trigger time,
        // so this makes the trigger itself throw rather than anything before it.
        $CFG->tool_log_enabled_stores = json_encode(['logstore_nosuchthing']);

        $result = capturing_signing_session::sign_one($fixture->officialid,
            $fixture->issueids[0], $fixture->elementid, self::PASSPHRASE);

        $this->assertTrue($result->signed, 'the signature survived the log store');
        $this->assertSame(1, $DB->count_records(signature_log::TABLE,
            ['issueid' => $fixture->issueids[0], 'status' => signature_log::STATUS_SIGNED]));
    }
}
