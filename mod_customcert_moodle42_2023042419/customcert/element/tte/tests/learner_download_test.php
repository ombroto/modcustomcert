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
 * Tests for what a learner is handed when they download a TTE certificate.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use mod_customcert\template;
use stdClass;

/**
 * Tests for what a learner is handed when they download a TTE certificate.
 *
 * @package    customcertelement_tte
 * @covers     \mod_customcert\template::generate_pdf
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class learner_download_test extends advanced_testcase {

    /**
     * Builds a certificate activity whose template has two TTE signers, and one issue for a learner.
     *
     * @return stdClass template, userid, issueid, context and the two signer element ids
     */
    protected function build_issued_certificate(): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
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

        $elementids = [];
        foreach ([1, 2] as $sequence) {
            $elementids[] = $DB->insert_record('customcert_elements', (object) [
                'pageid' => $pageid,
                'name' => 'TTE ' . $sequence,
                'element' => 'tte',
                'data' => json_encode(['nik' => '317500000000000' . $sequence, 'tampilan' => 'visible', 'height' => 30]),
                'font' => null,
                'fontsize' => null,
                'colour' => null,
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

        $issueid = $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $customcert->id,
            'userid' => $user->id,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        return (object) [
            'template' => new template($record),
            'userid' => (int) $user->id,
            'issueid' => (int) $issueid,
            'context' => $context,
            'elementids' => $elementids,
        ];
    }

    /**
     * Records a signature as having landed.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @param int $elementid the customcert_elements id that signed
     */
    protected function record_signed(stdClass $fixture, int $elementid): void {
        global $DB;

        $element = new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
        $order = signing_progress::order_of($fixture->template->get_id(), $elementid);
        signature_log::record_signed($fixture->issueid, $element, $order, 'DOC' . $elementid);
    }

    /**
     * Adds a number element to the certificate's page, so the fixture hands out numbers too.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @return int the customcert_elements id of the number element
     */
    protected function add_number_element(stdClass $fixture): int {
        global $DB;

        // The page the signers are on, not just any page of the template: the generator
        // makes one of its own and the fixture adds a second.
        $pageid = $DB->get_field('customcert_elements', 'pageid',
            ['id' => $fixture->elementids[0]], MUST_EXIST);

        return (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => 'Number',
            'element' => 'number',
            'data' => json_encode(['startfrom' => 1, 'digits' => 3, 'direction' => 'increment']),
            'font' => 'times',
            'fontsize' => 12,
            'colour' => '#000000',
            'posx' => 0,
            'posy' => 0,
            'width' => 0,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => 3,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * A certificate nobody has signed yet is handed out with the preview marks, and nothing is written.
     */
    public function test_an_unsigned_certificate_is_served_watermarked(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();

        $served = $fixture->template->generate_pdf(false, $fixture->userid, true);
        $designer = $fixture->template->generate_pdf(true, $fixture->userid, true);

        $this->assertStringStartsWith('%PDF', $served);
        $this->assertNotEquals($designer, $served);
        $this->assertSame(0, $DB->count_records('customcert_tte_signature', ['issueid' => $fixture->issueid]));
    }

    /**
     * Opening an unsigned certificate must not touch the signing service, so it cannot log a failure.
     */
    public function test_opening_an_unsigned_certificate_logs_no_failure(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();

        $fixture->template->generate_pdf(false, $fixture->userid, true);
        $fixture->template->generate_pdf(false, $fixture->userid, true);

        $this->assertSame(0, $DB->count_records('customcert_tte_signature', ['status' => 'failed']));
        $this->assertSame(0, $DB->count_records('customcert_tte_signature'));
    }

    /**
     * A stored document with a signature still missing must never reach the learner.
     */
    public function test_a_partially_signed_certificate_is_still_watermarked(): void {
        $fixture = $this->build_issued_certificate();

        $this->record_signed($fixture, $fixture->elementids[0]);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'PARTIALBYTES');

        $served = $fixture->template->generate_pdf(false, $fixture->userid, true);

        $this->assertNotSame('PARTIALBYTES', $served);
        $this->assertStringStartsWith('%PDF', $served);
    }

    /**
     * Once every signer has signed, the stored document is what the learner gets.
     */
    public function test_a_fully_signed_certificate_is_served_from_the_store(): void {
        $fixture = $this->build_issued_certificate();

        $this->record_signed($fixture, $fixture->elementids[0]);
        $this->record_signed($fixture, $fixture->elementids[1]);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'SIGNEDBYTES');

        $this->assertSame('SIGNEDBYTES', $fixture->template->generate_pdf(false, $fixture->userid, true));
    }

    /**
     * Serving a signed document must not spend anything the elements hand out.
     *
     * The stored document used to be fetched after every element had been rendered and the
     * rendering then thrown away. The number element hands out the next number in its
     * series the moment it renders, so each download of an already signed certificate burnt
     * one, and the series ran away from the certificates that had actually been issued.
     */
    public function test_serving_a_signed_document_hands_out_no_number(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();
        $elementid = $this->add_number_element($fixture);

        $this->record_signed($fixture, $fixture->elementids[0]);
        $this->record_signed($fixture, $fixture->elementids[1]);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'SIGNEDBYTES');

        $served = $fixture->template->generate_pdf(false, $fixture->userid, true);
        $fixture->template->generate_pdf(false, $fixture->userid, true);

        $this->assertSame('SIGNEDBYTES', $served);
        $this->assertSame(0, $DB->count_records('customcert_number_issued', ['elementid' => $elementid]));
    }

    /**
     * A certificate that still has to be signed is rendered, so its number is handed out once.
     *
     * The contrast with the signed case: the elements really do run here, and the number
     * they settle on belongs to this certificate from now on however often it is opened.
     */
    public function test_an_unsigned_certificate_is_numbered_once_and_keeps_it(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();
        $elementid = $this->add_number_element($fixture);

        $fixture->template->generate_pdf(false, $fixture->userid, true);
        $fixture->template->generate_pdf(false, $fixture->userid, true);

        $rows = $DB->get_records('customcert_number_issued', ['elementid' => $elementid]);

        $this->assertCount(1, $rows);
        $this->assertSame($fixture->issueid, (int) reset($rows)->issueid);
    }

    /**
     * A document signed before the signature table existed has a file and no rows, and is already complete.
     */
    public function test_a_certificate_signed_before_the_signature_table_stays_clean(): void {
        $fixture = $this->build_issued_certificate();

        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'LEGACYBYTES');
        issue_state::mark_complete($fixture->issueid, true);

        $this->assertSame('LEGACYBYTES', $fixture->template->generate_pdf(false, $fixture->userid, true));
    }
}
