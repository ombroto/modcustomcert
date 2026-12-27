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
 * Tests that deleting a certificate does not put its number back into the series.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use mod_customcert\certificate;
use stdClass;

/**
 * Tests that deleting a certificate does not put its number back into the series.
 *
 * @package    customcertelement_number
 * @covers     \customcertelement_number\number_store::void_for_issues
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class issue_deletion_test extends advanced_testcase {

    /**
     * Builds an activity with a number element and numbers three certificates from it.
     *
     * @return stdClass elementid, customcertid, context and the three issue ids
     */
    protected function build_numbered_certificates(): stdClass {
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
            'name' => 'Number',
            'element' => 'number',
            'data' => json_encode(['startfrom' => 1, 'digits' => 3, 'direction' => 'increment']),
            'font' => 'times',
            'fontsize' => 12,
            'colour' => '#000000',
            'width' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $issueids = [];
        foreach ([1, 2, 3] as $index) {
            $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $issueid = (int) $DB->insert_record('customcert_issues', (object) [
                'customcertid' => $customcert->id,
                'userid' => $user->id,
                'code' => certificate::generate_code(),
                'emailed' => 0,
                'timecreated' => time(),
            ]);

            number_store::get_number($elementid, (int) $customcert->id, $issueid, 1, true);
            $issueids[] = $issueid;
        }

        return (object) [
            'elementid' => (int) $elementid,
            'customcertid' => (int) $customcert->id,
            'context' => $context,
            'issueids' => $issueids,
        ];
    }

    /**
     * Deleting a certificate through the module's own path burns its number.
     *
     * The number on it has been printed and may be in somebody's hand, so the next
     * certificate out of the series must step past it rather than onto it.
     */
    public function test_deleting_an_issue_burns_its_number(): void {
        global $DB;

        $fixture = $this->build_numbered_certificates();

        certificate::delete_issues([$fixture->issueids[1]], $fixture->context);

        $row = $DB->get_record(number_store::TABLE,
            ['elementid' => $fixture->elementid, 'issueid' => $fixture->issueids[1]], '*', MUST_EXIST);
        $this->assertGreaterThan(0, $row->timevoided);
        $this->assertSame(2, (int) $row->number);
    }

    /**
     * The certificate issued after a deletion gets a number no certificate has carried.
     */
    public function test_the_next_certificate_does_not_reuse_a_deleted_number(): void {
        global $DB;

        $fixture = $this->build_numbered_certificates();

        certificate::delete_issues([$fixture->issueids[2]], $fixture->context);

        $course = $DB->get_record('course',
            ['id' => $DB->get_field('customcert', 'course', ['id' => $fixture->customcertid])], '*', MUST_EXIST);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $issueid = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $fixture->customcertid,
            'userid' => $user->id,
            'code' => certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        $number = number_store::get_number($fixture->elementid, $fixture->customcertid, $issueid, 1, true);

        $this->assertSame(4, $number);
    }

    /**
     * Deleting one certificate leaves every other certificate's number alone.
     */
    public function test_deleting_one_issue_leaves_the_others_numbered(): void {
        global $DB;

        $fixture = $this->build_numbered_certificates();

        certificate::delete_issues([$fixture->issueids[1]], $fixture->context);

        $this->assertSame(1, (int) $DB->get_field(number_store::TABLE, 'number',
            ['elementid' => $fixture->elementid, 'issueid' => $fixture->issueids[0]]));
        $this->assertSame(3, (int) $DB->get_field(number_store::TABLE, 'number',
            ['elementid' => $fixture->elementid, 'issueid' => $fixture->issueids[2]]));
        $this->assertSame(1, $DB->count_records_select(number_store::TABLE, 'timevoided > 0'));
    }

    /**
     * Resetting the course burns every number it handed out, rather than dropping the rows.
     *
     * A reset empties the activity but keeps it, so the series carries on afterwards from
     * where it got to. The rows are what tell it where that is.
     */
    public function test_resetting_the_course_burns_every_number(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/customcert/lib.php');

        $fixture = $this->build_numbered_certificates();
        $courseid = (int) $DB->get_field('customcert', 'course', ['id' => $fixture->customcertid]);

        customcert_reset_userdata((object) ['courseid' => $courseid, 'reset_customcert' => 1]);

        $this->assertSame(0, $DB->count_records('customcert_issues', ['customcertid' => $fixture->customcertid]));
        $this->assertSame(3, $DB->count_records(number_store::TABLE, ['elementid' => $fixture->elementid]));
        $this->assertSame(3, $DB->count_records_select(number_store::TABLE, 'timevoided > 0'));

        // The series picks up where it stopped: 1, 2 and 3 have been printed.
        $user = $this->getDataGenerator()->create_user();
        $issueid = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $fixture->customcertid,
            'userid' => $user->id,
            'code' => certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        $this->assertSame(4,
            number_store::get_number($fixture->elementid, $fixture->customcertid, $issueid, 1, true));
    }

    /**
     * Deleting the element itself forgets the series, because there is no next number left to protect.
     */
    public function test_deleting_the_element_forgets_the_series(): void {
        global $DB;

        $fixture = $this->build_numbered_certificates();

        $record = $DB->get_record('customcert_elements', ['id' => $fixture->elementid], '*', MUST_EXIST);
        (new element($record))->delete();

        $this->assertSame(0, $DB->count_records(number_store::TABLE, ['elementid' => $fixture->elementid]));
    }
}
