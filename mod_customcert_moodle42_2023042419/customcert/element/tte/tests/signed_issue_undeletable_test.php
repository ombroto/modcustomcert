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
 * Tests that a signed certificate can no longer be deleted one issue at a time.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

global $CFG;
require_once($CFG->dirroot . '/mod/customcert/lib.php');

/**
 * Tests that a signed certificate can no longer be deleted one issue at a time.
 *
 * A signed document cannot be made again: every trip to the TTE service spends a signing
 * operation, stamps a time that cannot be reproduced, and needs the official present with
 * their passphrase. The report's bin icon was one click next to a learner's name, so the
 * icon is not drawn for a signed issue and both per-issue delete paths refuse one.
 *
 * What the tests watch for in the other direction is over-reach: an unsigned issue must
 * still be deletable, and the bulk paths - deleting the activity, resetting the course,
 * erasing a learner's data - must still take signed issues with them.
 *
 * @package    customcertelement_tte
 * @covers     \mod_customcert\certificate::signed_issueids
 * @covers     \mod_customcert\certificate::issue_is_signed
 * @covers     \customcertelement_tte\signing_progress::signed_issueids
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signed_issue_undeletable_test extends advanced_testcase {

    /**
     * Builds a certificate activity carrying one TTE element, with issues left unsigned.
     *
     * @param int $learners how many enrolled learners get an issue
     * @return stdClass course, customcert, context, element, learnerids and issueids
     */
    protected function build_certificate(int $learners = 2): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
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

        $elementid = $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => 'TTE',
            'element' => 'tte',
            'data' => json_encode(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 30]),
            'width' => 30,
            'refpoint' => 0,
            'posx' => 0,
            'posy' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $result = (object) [
            'course' => $course,
            'customcert' => $customcert,
            'cmid' => $customcert->cmid,
            'context' => $context,
            'templateid' => (int) $template->id,
            'element' => new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST)),
            'learnerids' => [],
            'issueids' => [],
        ];

        for ($i = 0; $i < $learners; $i++) {
            $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $result->learnerids[] = (int) $learner->id;
            $result->issueids[] = (int) $DB->insert_record('customcert_issues', (object) [
                'userid' => $learner->id,
                'customcertid' => $customcert->id,
                'code' => \mod_customcert\certificate::generate_code(),
                'emailed' => 0,
                'timecreated' => time(),
            ]);
        }

        return $result;
    }

    /**
     * Signs one of the fixture's issues the way the signing loop would.
     *
     * @param stdClass $fixture what build_certificate() returned
     * @param int $issueid the issue to sign
     */
    protected function sign(stdClass $fixture, int $issueid): void {
        signed_store::store($fixture->context, $issueid, 'certificate.pdf', 'signed-pdf-for-' . $issueid);
        signature_log::record_signed($issueid, $fixture->element, 1, 'DOC-' . $issueid,
            (int) $fixture->learnerids[0]);
    }

    /**
     * An issue nobody has signed is reported as deletable.
     */
    public function test_an_unsigned_issue_is_not_reported_as_signed(): void {
        $fixture = $this->build_certificate();

        $this->assertSame([], \mod_customcert\certificate::signed_issueids($fixture->issueids, $fixture->context));
        $this->assertFalse(\mod_customcert\certificate::issue_is_signed($fixture->issueids[0], $fixture->context));
    }

    /**
     * One signature out of a chain is enough to make an issue undeletable.
     *
     * A certificate two officials into a chain of three is as unrecoverable as a finished
     * one, so the rule cannot be "complete".
     */
    public function test_one_signature_is_enough(): void {
        $fixture = $this->build_certificate();
        $this->sign($fixture, $fixture->issueids[0]);

        // Deliberately not complete: a second TTE element of the template has not signed.
        $this->assertTrue(\mod_customcert\certificate::issue_is_signed($fixture->issueids[0], $fixture->context));
        $this->assertFalse(\mod_customcert\certificate::issue_is_signed($fixture->issueids[1], $fixture->context));
        $this->assertSame([$fixture->issueids[0]],
            \mod_customcert\certificate::signed_issueids($fixture->issueids, $fixture->context));
    }

    /**
     * A certificate signed before the log table existed counts as signed.
     *
     * Its signatures are in the document and nowhere else, which is precisely why losing
     * it to a bin icon would be unrecoverable.
     */
    public function test_a_kept_document_with_no_rows_counts_as_signed(): void {
        $fixture = $this->build_certificate();

        signed_store::store($fixture->context, $fixture->issueids[0], 'certificate.pdf', 'legacy-signed');

        $this->assertTrue(\mod_customcert\certificate::issue_is_signed($fixture->issueids[0], $fixture->context));
    }

    /**
     * A signature that failed does not lock the issue.
     */
    public function test_a_failed_signature_leaves_the_issue_deletable(): void {
        $fixture = $this->build_certificate();

        signature_log::record_failed($fixture->issueids[0], $fixture->element, 1,
            new \moodle_exception('signfailed', 'customcertelement_tte'));

        $this->assertFalse(\mod_customcert\certificate::issue_is_signed($fixture->issueids[0], $fixture->context));
    }

    /**
     * The web service refuses to delete a signed issue, and keeps everything it owns.
     */
    public function test_the_web_service_refuses_a_signed_issue(): void {
        global $DB;

        $fixture = $this->build_certificate();
        $signed = $fixture->issueids[0];
        $this->sign($fixture, $signed);

        try {
            \mod_customcert\external::delete_issue((int) $fixture->customcert->id, $signed);
            $this->fail('the web service deleted a signed certificate');
        } catch (\moodle_exception $e) {
            $this->assertSame(get_string('deleteissuesigned', 'customcert'), $e->getMessage());
        }

        $this->assertTrue($DB->record_exists('customcert_issues', ['id' => $signed]));
        $this->assertNotNull(signed_store::get($fixture->context, $signed));
        $this->assertCount(1, signature_log::get_for_issue($signed));
    }

    /**
     * The web service still deletes an unsigned issue.
     */
    public function test_the_web_service_still_deletes_an_unsigned_issue(): void {
        global $DB;

        $fixture = $this->build_certificate();
        $this->sign($fixture, $fixture->issueids[0]);

        \mod_customcert\external::delete_issue((int) $fixture->customcert->id, $fixture->issueids[1]);

        $this->assertFalse($DB->record_exists('customcert_issues', ['id' => $fixture->issueids[1]]));
        $this->assertTrue($DB->record_exists('customcert_issues', ['id' => $fixture->issueids[0]]));
    }

    /**
     * The report draws the bin icon for an unsigned issue and withholds it from a signed one.
     */
    public function test_the_report_draws_the_bin_icon_only_for_an_unsigned_issue(): void {
        $fixture = $this->build_certificate();
        $this->sign($fixture, $fixture->issueids[0]);

        $cm = get_coursemodule_from_id('customcert', $fixture->cmid, 0, false, MUST_EXIST);
        $table = new \mod_customcert\report_table((int) $fixture->customcert->id, $cm, false);
        $table->define_baseurl(new \moodle_url('/mod/customcert/view.php', ['id' => $fixture->cmid]));
        $table->setup();
        $table->query_db(10, false);

        $rows = [];
        foreach ($table->rawdata as $row) {
            $rows[(int) $row->issueid] = $table->col_actions($row);
        }

        $this->assertSame('', $rows[$fixture->issueids[0]],
            'the report offered to delete a signed certificate');
        $this->assertStringContainsString('deleteissue=' . $fixture->issueids[1], $rows[$fixture->issueids[1]],
            'the report stopped offering to delete an unsigned certificate');
    }

    /**
     * The bulk paths still take signed issues with them.
     *
     * Deleting the activity, resetting the course and erasing a learner's data are
     * deliberate acts with their own confirmation - and an erasure request has to be
     * obeyed whether or not an official signed the certificate.
     */
    public function test_the_bulk_paths_still_remove_signed_issues(): void {
        global $DB;

        $fixture = $this->build_certificate();
        foreach ($fixture->issueids as $issueid) {
            $this->sign($fixture, $issueid);
        }

        \mod_customcert\privacy\provider::delete_data_for_user(
            new \core_privacy\local\request\approved_contextlist(
                \core_user::get_user($fixture->learnerids[0]), 'mod_customcert', [$fixture->context->id]));

        $this->assertFalse($DB->record_exists('customcert_issues', ['id' => $fixture->issueids[0]]),
            'an erasure request was refused because the certificate was signed');

        customcert_delete_instance((int) $fixture->customcert->id);

        $this->assertFalse($DB->record_exists('customcert_issues', ['id' => $fixture->issueids[1]]),
            'deleting the activity left a signed issue behind');
    }

    /**
     * Without the activity context nothing is reported as signed, and nothing fatals.
     *
     * The documents cannot be located without it, so the honest answer is the stock one.
     */
    public function test_without_a_context_nothing_is_reported_as_signed(): void {
        $fixture = $this->build_certificate();
        $this->sign($fixture, $fixture->issueids[0]);

        $this->assertSame([], \mod_customcert\certificate::signed_issueids($fixture->issueids));
    }
}
