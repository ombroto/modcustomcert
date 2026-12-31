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
 * Tests for holding the certificate email until every signature has landed.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

require_once(__DIR__ . '/fixtures/capturing_signing_session.php');

/**
 * Tests for holding the certificate email until every signature has landed.
 *
 * The rule these guard is narrow and easy to break in either direction. A certificate
 * carrying a TTE element must not be mailed before its chain closes, because the only
 * document that exists until then is the PREVIEW copy. A certificate without one must
 * be mailed exactly as before - most activities on a site have no TTE element and a
 * blanket hold would stop their mail forever. And a row already emailed = 1 must never
 * be mailed again, whatever happens to its signatures afterwards.
 *
 * @package    customcertelement_tte
 * @covers     \mod_customcert\task\email_certificate_task::execute
 * @covers     \mod_customcert\task\issue_certificates_task::execute
 * @covers     \customcertelement_tte\signing_session::queue_certificate_email
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class email_hold_test extends advanced_testcase {

    /** @var string the passphrase an official types to sign; it must never land anywhere. */
    const PASSPHRASE = 'RAHASIA123';

    /**
     * Builds a certificate activity with one issue, with or without TTE signers.
     *
     * @param int $signers how many TTE elements the template carries; zero builds an ordinary certificate
     * @param int $learners how many enrolled learners the activity has
     * @return stdClass template, context, customcert, issueid, learnerid, elementids and officials
     */
    protected function build_certificate(int $signers = 2, int $learners = 1): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        capturing_signing_session::reset();

        $course = $this->getDataGenerator()->create_course();
        $customcert = $this->getDataGenerator()->create_module('customcert',
            ['course' => $course->id, 'emailstudents' => 1]);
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

        // Every template gets one ordinary element, so the issuing task does not dismiss
        // the activity as an empty certificate. On a template with no TTE element this is
        // the whole template, and it is the control the hold must stay away from.
        $this->add_element($pageid, 'text', 0, json_encode(['text' => 'Sertifikat']));

        $elementids = [];
        $officials = [];
        for ($sequence = 1; $sequence <= $signers; $sequence++) {
            $elementid = $this->add_element($pageid, 'tte', $sequence,
                json_encode(['nik' => '317500000000000' . $sequence, 'tampilan' => 'visible', 'height' => 30]));

            $official = $this->getDataGenerator()->create_user();
            signer_store::ensure_row($elementid);
            signer_store::set_signer_user($elementid, (int) $official->id);
            signer_store::mark_verified((int) signer_store::get_by_element($elementid)->id);

            $elementids[] = $elementid;
            $officials[] = (int) $official->id;
        }

        $learnerids = [];
        $issueids = [];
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
            'course' => $course,
            'customcert' => $customcert,
            'template' => new \mod_customcert\template($record),
            'context' => $context,
            'pageid' => (int) $pageid,
            'issueid' => $issueids ? $issueids[0] : 0,
            'issueids' => $issueids,
            'learnerid' => $learnerids ? $learnerids[0] : 0,
            'learnerids' => $learnerids,
            'elementids' => $elementids,
            'officials' => $officials,
        ];
    }

    /**
     * Adds one element to a page.
     *
     * @param int $pageid the customcert_pages id
     * @param string $element the element plugin name
     * @param int $sequence the element's place on the page
     * @param string $data the element's stored data
     * @return int the customcert_elements id
     */
    protected function add_element(int $pageid, string $element, int $sequence, string $data): int {
        global $DB;

        return (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => $element . ' ' . $sequence,
            'element' => $element,
            'data' => $data,
            // A real font, because this helper also builds the text elements these
            // certificates are rendered from, and element_helper::get_font() indexes
            // straight into the string it is given. The edit form never leaves a drawn
            // element without one, so null here was a shape production cannot produce.
            'font' => 'times',
            'fontsize' => 12,
            'colour' => '#000000',
            'posx' => 0,
            'posy' => 0,
            'width' => 30,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => $sequence,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Runs the sender directly for one issue, with the mail caught rather than sent.
     *
     * @param stdClass $fixture the certificate built by build_certificate()
     * @param int|null $issueid the issue to send, the fixture's first by default
     * @return int how many messages were sent
     */
    protected function run_email_task(stdClass $fixture, ?int $issueid = null): int {
        $sink = $this->redirectEmails();

        $task = new \mod_customcert\task\email_certificate_task();
        $task->set_custom_data([
            'issueid' => $issueid ?? $fixture->issueid,
            'customcertid' => $fixture->customcert->id,
        ]);
        $task->execute();

        $count = $sink->count();
        $sink->close();

        return $count;
    }

    /**
     * Notes a signature as already landed, without going near the service.
     *
     * @param stdClass $fixture the certificate built by build_certificate()
     * @param int $position the chain position that signed, counting from zero
     * @param int|null $issueid the issue that was signed, the fixture's first by default
     */
    protected function record_signed(stdClass $fixture, int $position, ?int $issueid = null): void {
        global $DB;

        $elementid = $fixture->elementids[$position];
        $element = new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
        signature_log::record_signed($issueid ?? $fixture->issueid, $element, $position + 1, 'DOCOLD' . $elementid);
    }

    /**
     * Returns the issueids of the adhoc email tasks waiting in the queue.
     *
     * @return int[]
     */
    protected function queued_email_issueids(): array {
        global $DB;

        $issueids = [];
        $records = $DB->get_records('task_adhoc',
            ['classname' => '\mod_customcert\task\email_certificate_task']);
        foreach ($records as $record) {
            $issueids[] = (int) json_decode($record->customdata)->issueid;
        }

        sort($issueids);

        return $issueids;
    }

    /**
     * Reads an issue's emailed flag back out of the database.
     *
     * @param int $issueid the customcert_issues id
     * @return int
     */
    protected function emailed(int $issueid): int {
        global $DB;

        return (int) $DB->get_field('customcert_issues', 'emailed', ['id' => $issueid], MUST_EXIST);
    }

    /**
     * A certificate with no TTE element is issued and mailed exactly as it was before.
     */
    public function test_a_certificate_without_a_tte_element_is_emailed_as_before(): void {
        global $DB;

        // No issue made up front: the issuing task must create it and mail it in one run,
        // which is the behaviour the hold may not disturb.
        $fixture = $this->build_certificate(0, 1);
        $DB->delete_records('customcert_issues', ['customcertid' => $fixture->customcert->id]);
        $sink = $this->redirectEmails();

        (new \mod_customcert\task\issue_certificates_task())->execute();

        $messages = $sink->count();
        $sink->close();
        $issue = $DB->get_record('customcert_issues',
            ['customcertid' => $fixture->customcert->id, 'userid' => $fixture->learnerid], '*', MUST_EXIST);

        $this->assertSame(1, (int) $issue->emailed);
        $this->assertGreaterThan(0, $messages);
    }

    /**
     * A certificate carrying a TTE element is issued, but its mail is not sent at issue time.
     */
    public function test_a_tte_certificate_is_not_emailed_when_the_issue_is_created(): void {
        global $DB;

        $fixture = $this->build_certificate(2, 1);
        $DB->delete_records('customcert_issues', ['customcertid' => $fixture->customcert->id]);
        $sink = $this->redirectEmails();

        (new \mod_customcert\task\issue_certificates_task())->execute();

        $messages = $sink->count();
        $sink->close();
        $issue = $DB->get_record('customcert_issues',
            ['customcertid' => $fixture->customcert->id, 'userid' => $fixture->learnerid], '*', MUST_EXIST);

        // The certificate is still issued - only the mail waits.
        $this->assertSame(0, (int) $issue->emailed);
        $this->assertSame(0, $messages);
        $this->assertSame([], $this->queued_email_issueids());
    }

    /**
     * The sender itself refuses an unfinished TTE certificate, because cron can still call it.
     */
    public function test_the_email_task_refuses_an_incomplete_tte_certificate(): void {
        $fixture = $this->build_certificate(2, 1);

        $this->record_signed($fixture, 0);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'PARTIALBYTES');

        $messages = $this->run_email_task($fixture);

        $this->assertSame(0, $messages);
        // Untouched, so the issue stays eligible for the mail it has not had yet.
        $this->assertSame(0, $this->emailed($fixture->issueid));
    }

    /**
     * A TTE certificate whose chain has closed is mailed when the sender is asked to.
     */
    public function test_the_email_task_sends_a_fully_signed_tte_certificate(): void {
        $fixture = $this->build_certificate(2, 1);

        $this->record_signed($fixture, 0);
        $this->record_signed($fixture, 1);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'SIGNEDBYTES');

        $messages = $this->run_email_task($fixture);

        $this->assertGreaterThan(0, $messages);
        $this->assertSame(1, $this->emailed($fixture->issueid));
    }

    /**
     * A certificate signed before the signature table existed has no rows, and is mailed.
     *
     * The code this replaced stored a document only when the whole chain had succeeded,
     * so such a certificate is finished and its marker says so - written once by the
     * upgrade, from the file area, and never read from the file area again. Without this
     * half of the rule every certificate from before the upgrade would be held for a
     * signature that can never arrive.
     */
    public function test_the_email_task_sends_a_certificate_signed_before_the_table_existed(): void {
        $fixture = $this->build_certificate(2, 1);

        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'LEGACYBYTES');
        issue_state::mark_complete($fixture->issueid, true);

        $messages = $this->run_email_task($fixture);

        $this->assertGreaterThan(0, $messages);
        $this->assertSame(1, $this->emailed($fixture->issueid));
    }

    /**
     * A document nobody has decided about yet is still held back.
     *
     * The counterpart of the test above, and the reason the marker is a marker rather
     * than a reading of the file area: a half-signed document that was kept after one
     * official of two signed also has a file, and mailing it would send a certificate
     * carrying "BELUM DITANDATANGANI SECARA ELEKTRONIK" to the learner as the real thing.
     */
    public function test_the_email_task_holds_a_document_with_no_marker(): void {
        $fixture = $this->build_certificate(2, 1);

        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'HALFBYTES');

        $this->assertSame(0, $this->run_email_task($fixture));
        $this->assertSame(0, $this->emailed($fixture->issueid));
    }

    /**
     * Signing the last element of the chain queues the mail the issuing task held back.
     */
    public function test_completing_the_chain_queues_the_email(): void {
        $fixture = $this->build_certificate(2, 1);

        foreach ($fixture->elementids as $position => $elementid) {
            $result = capturing_signing_session::sign_one($fixture->officials[$position],
                $fixture->issueid, $elementid, self::PASSPHRASE);
            $this->assertTrue($result->signed, 'the official could not sign at position ' . $position);
        }

        $this->assertSame([$fixture->issueid], $this->queued_email_issueids());
        // The sender has not run, so the flag is still untouched.
        $this->assertSame(0, $this->emailed($fixture->issueid));
    }

    /**
     * A chain only part-way along queues nothing: the learner has no valid certificate yet.
     */
    public function test_a_partly_signed_chain_queues_no_email(): void {
        $fixture = $this->build_certificate(2, 1);

        $result = capturing_signing_session::sign_one($fixture->officials[0],
            $fixture->issueid, $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertFalse($result->complete);
        $this->assertSame([], $this->queued_email_issueids());
    }

    /**
     * An issue already marked emailed is never mailed again, however its chain ends.
     *
     * A site upgrading to this branch has a backlog of rows marked emailed = 1 from the
     * participant-driven flow. Mailing the corrected copy now would blast that entire
     * history at its learners, so the spec forbids it outright.
     */
    public function test_an_issue_already_emailed_is_never_emailed_again(): void {
        global $DB;

        $fixture = $this->build_certificate(2, 1);
        $DB->set_field('customcert_issues', 'emailed', 1, ['id' => $fixture->issueid]);

        foreach ($fixture->elementids as $position => $elementid) {
            capturing_signing_session::sign_one($fixture->officials[$position],
                $fixture->issueid, $elementid, self::PASSPHRASE);
        }

        $this->assertSame([], $this->queued_email_issueids());
        $this->assertSame(1, $this->emailed($fixture->issueid));
    }

    /**
     * A held issue stays in the official's queue and is still counted there.
     *
     * Review Focus #5: the hold must leave a visible backlog rather than losing the work.
     */
    public function test_a_held_issue_stays_eligible_and_countable(): void {
        $fixture = $this->build_certificate(2, 3);

        foreach ($fixture->issueids as $issueid) {
            $this->assertSame(0, $this->emailed($issueid), 'issue ' . $issueid . ' was mailed while held');
        }

        $this->assertSame(3, signing_queue::count_for_user($fixture->officials[0]));
    }

    /**
     * A second, newer issue for the same learner must never be mailed as the signed one.
     *
     * customcert_issues has no unique index on (userid, customcertid), and
     * issue_certificates_task's own comment calls a second issue a race condition. The
     * sender validates the issue it was queued for, so the document it attaches has to be
     * that issue's too - otherwise a learner holding a finished issue and a newer unsigned
     * one is mailed the PREVIEW copy of a certificate the sender has just called valid.
     */
    public function test_a_duplicate_newer_issue_is_never_mailed_as_the_signed_one(): void {
        global $DB;

        $fixture = $this->build_certificate(2, 1);
        $this->record_signed($fixture, 0);
        $this->record_signed($fixture, 1);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'SIGNEDBYTES');

        $newer = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $fixture->customcert->id,
            'userid' => $fixture->learnerid,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        // The renderer answers for the issue it is given, and for the newest when it is
        // given none - which is what the learner's own download has always had.
        $this->assertSame('SIGNEDBYTES',
            $fixture->template->generate_pdf(false, $fixture->learnerid, true, false, $fixture->issueid));
        $this->assertNotSame('SIGNEDBYTES',
            $fixture->template->generate_pdf(false, $fixture->learnerid, true, false, $newer));
        $this->assertNotSame('SIGNEDBYTES',
            $fixture->template->generate_pdf(false, $fixture->learnerid, true));

        // And the sender refuses the newer issue outright.
        $this->assertSame(0, $this->run_email_task($fixture, $newer));
        $this->assertSame(0, $this->emailed($newer));
    }

    /**
     * Rows that count as complete with the stored document gone are held, not re-rendered.
     *
     * Re-rendering would produce an unsigned certificate, and attaching that is the same
     * PREVIEW by another route. The accepted cost is that such an issue waits for an
     * administrator rather than being mailed wrong.
     */
    public function test_complete_rows_with_the_stored_file_gone_are_held(): void {
        $fixture = $this->build_certificate(2, 1);

        $this->record_signed($fixture, 0);
        $this->record_signed($fixture, 1);

        $this->assertTrue(signing_progress::is_complete($fixture->template->get_id(), $fixture->issueid));
        $this->assertNull(signing_progress::completed_document($fixture->context,
            $fixture->template->get_id(), $fixture->issueid));
        $this->assertSame(0, $this->run_email_task($fixture));
        $this->assertSame(0, $this->emailed($fixture->issueid));
    }

    /**
     * A chain that closes twice mails the certificate once.
     *
     * A template given another TTE element after the chain closed but before cron drains
     * the queue reopens it, and the next official closes it again while emailed is still 0.
     * Two queued tasks would mean the learner, every teacher and every emailothers address
     * are sent the certificate twice.
     */
    public function test_completing_the_chain_twice_queues_one_email(): void {
        $fixture = $this->build_certificate(2, 1);

        signing_session::queue_certificate_email($fixture->issueid, (int) $fixture->customcert->id);
        signing_session::queue_certificate_email($fixture->issueid, (int) $fixture->customcert->id);

        $this->assertSame([$fixture->issueid], $this->queued_email_issueids());
    }

    /**
     * A partially signed document is not a certificate, whoever asks for it.
     *
     * The public verification route serves whatever completed_document() returns, and with
     * verifyany it answers without a login: the printed code is the whole credential. Since
     * signing became the officials' own work a document is stored after every signature, so
     * a two-of-three chain has a real, unwatermarked PDF in the store - and handing that to
     * a verifier would attest that an unfinished certificate is genuine.
     */
    public function test_a_partially_signed_document_is_not_a_valid_certificate(): void {
        $fixture = $this->build_certificate(3, 1);

        $this->record_signed($fixture, 0);
        $this->record_signed($fixture, 1);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'PARTIALBYTES');

        // The file is there, and real, and it is not an answer.
        $this->assertNotNull(signed_store::get($fixture->context, $fixture->issueid));
        $this->assertNull(signing_progress::completed_document($fixture->context,
            $fixture->template->get_id(), $fixture->issueid));

        $this->record_signed($fixture, 2);

        $this->assertSame('PARTIALBYTES', signing_progress::completed_document($fixture->context,
            $fixture->template->get_id(), $fixture->issueid)->get_content());
    }

    /**
     * Queueing is asked for by issue, and an issue that does not exist earns no task.
     */
    public function test_a_missing_issue_queues_nothing(): void {
        $fixture = $this->build_certificate(2, 1);

        signing_session::queue_certificate_email($fixture->issueid + 100000, (int) $fixture->customcert->id);

        $this->assertSame([], $this->queued_email_issueids());
    }
}
