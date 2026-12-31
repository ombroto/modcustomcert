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
 * Tests finding and opening the TTE activities whose QR code leads to a login form.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

require_once(__DIR__ . '/fixtures/builds_issued_certificates.php');
require_once(__DIR__ . '/fixtures/capturing_signing_session.php');

/**
 * Tests finding and opening the TTE activities whose QR code leads to a login form.
 *
 * Held against a real database for the same reason the state report is: a listing built
 * from wrong SQL reads as "nothing to do", and here a wrong listing is worse than silent -
 * it is the set of activities whose certificates an operator is about to open to the
 * public, so an activity in it that does not belong there is a disclosure.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\public_verification
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class public_verification_test extends advanced_testcase {

    use builds_issued_certificates;

    /**
     * Sets an activity's verifyany without going through the module form.
     *
     * @param int $customcertid the activity
     * @param int $value 0 or 1
     */
    protected function set_verifyany(int $customcertid, int $value): void {
        global $DB;

        $DB->set_field('customcert', 'verifyany', $value, ['id' => $customcertid]);
    }

    /**
     * Builds a customcert whose template carries no TTE element at all.
     *
     * @return stdClass the module record
     */
    protected function build_plain_certificate(): stdClass {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $this->set_verifyany((int) $customcert->id, 0);

        // Named so a failure says which premise broke: this activity has a template and a
        // page like any other, and differs only in carrying no signing element.
        $context = \context_module::instance($customcert->cmid);
        $template = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);
        $DB->insert_record('customcert_pages', (object) [
            'templateid' => $template->id,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        return $customcert;
    }

    /**
     * An activity with a TTE element and no public verification is listed.
     */
    public function test_a_closed_tte_activity_is_listed(): void {
        $fixture = $this->build_issued_certificate(1);
        $this->set_verifyany($fixture->customcertid, 0);

        $listed = public_verification::activities(0);

        $this->assertArrayHasKey($fixture->customcertid, $listed);
        $this->assertSame(1, (int) $listed[$fixture->customcertid]->tteelements);
        $this->assertSame(1, (int) $listed[$fixture->customcertid]->issues);
        $this->assertSame($fixture->courseid, (int) $listed[$fixture->customcertid]->courseid);
    }

    /**
     * An activity that already verifies for anyone is not in the list to open.
     */
    public function test_an_open_activity_is_not_listed_to_be_opened(): void {
        $fixture = $this->build_issued_certificate(1);
        $this->set_verifyany($fixture->customcertid, 1);

        $this->assertArrayNotHasKey($fixture->customcertid, public_verification::activities(0));

        // And it is what the undo direction reads instead.
        $this->assertArrayHasKey($fixture->customcertid, public_verification::activities(1));
    }

    /**
     * An activity with no TTE element is never listed, however its verifyany stands.
     *
     * The QR code this is all about is printed by the TTE element. An activity without one
     * has no signed document to serve, so opening it would disclose its holders' names for
     * no gain at all.
     */
    public function test_an_activity_without_a_tte_element_is_never_listed(): void {
        $this->build_issued_certificate(1);
        $plain = $this->build_plain_certificate();

        $this->assertArrayNotHasKey((int) $plain->id, public_verification::activities(0));

        $this->set_verifyany((int) $plain->id, 1);
        $this->assertArrayNotHasKey((int) $plain->id, public_verification::activities(1));
    }

    /**
     * The finished count follows the signature rows, not the number of certificates issued.
     */
    public function test_the_finished_count_counts_finished_chains(): void {
        $fixture = $this->build_issued_certificate(2);
        $this->set_verifyany($fixture->customcertid, 0);

        $listed = public_verification::activities(0);
        $this->assertSame(0, (int) $listed[$fixture->customcertid]->completed);

        // One of two officials is not a finished certificate.
        $this->record_signed($fixture, 0);
        $listed = public_verification::activities(0);
        $this->assertSame(0, (int) $listed[$fixture->customcertid]->completed);

        $this->record_signed($fixture, 1);
        $listed = public_verification::activities(0);
        $this->assertSame(1, (int) $listed[$fixture->customcertid]->completed);
    }

    /**
     * A certificate finished before the signature rows existed still counts as finished.
     */
    public function test_a_stored_marker_counts_as_finished(): void {
        $fixture = $this->build_issued_certificate(2);
        $this->set_verifyany($fixture->customcertid, 0);

        issue_state::mark_complete($fixture->issueid, true);

        $listed = public_verification::activities(0);
        $this->assertSame(1, (int) $listed[$fixture->customcertid]->completed);
    }

    /**
     * Only the named activity is changed, and the others are left exactly as they were.
     */
    public function test_only_the_named_activity_is_changed(): void {
        global $DB;

        $wanted = $this->build_issued_certificate(1);
        $bystander = $this->build_issued_certificate(1);
        $this->set_verifyany($wanted->customcertid, 0);
        $this->set_verifyany($bystander->customcertid, 0);

        $result = public_verification::set([$wanted->customcertid], 1);

        $this->assertSame([$wanted->customcertid], $result['changed']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame(1, (int) $DB->get_field('customcert', 'verifyany', ['id' => $wanted->customcertid]));
        $this->assertSame(0, (int) $DB->get_field('customcert', 'verifyany', ['id' => $bystander->customcertid]));
    }

    /**
     * An id that is not a candidate is skipped rather than written to.
     *
     * Three ways to not be one, and all three are the same answer: an activity already
     * holding the target value, an activity with no signing element, and an id that is not
     * an activity at all.
     */
    public function test_an_id_that_is_not_a_candidate_is_skipped(): void {
        global $DB;

        $already = $this->build_issued_certificate(1);
        $this->set_verifyany($already->customcertid, 1);
        $plain = $this->build_plain_certificate();
        $missing = 1 + (int) $DB->get_field_sql('SELECT MAX(id) FROM {customcert}');

        $result = public_verification::set([$already->customcertid, (int) $plain->id, $missing], 1);

        $this->assertSame([], $result['changed']);
        $this->assertSame([$already->customcertid, (int) $plain->id, $missing], $result['skipped']);
        $this->assertSame(0, (int) $DB->get_field('customcert', 'verifyany', ['id' => $plain->id]));
    }

    /**
     * The change can be undone, by the same method asked for the other value.
     */
    public function test_the_change_can_be_undone(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $this->set_verifyany($fixture->customcertid, 0);

        public_verification::set([$fixture->customcertid], 1);
        $this->assertSame(1, (int) $DB->get_field('customcert', 'verifyany', ['id' => $fixture->customcertid]));

        $result = public_verification::set([$fixture->customcertid], 0);

        $this->assertSame([$fixture->customcertid], $result['changed']);
        $this->assertSame(0, (int) $DB->get_field('customcert', 'verifyany', ['id' => $fixture->customcertid]));
    }

    /**
     * Opening an activity touches its setting and nothing about its certificates.
     *
     * The signatures are what nobody may disturb, and the whole point of this change is
     * that it is a setting on the activity - so it is worth holding the signature rows and
     * the issue itself to being untouched by it.
     */
    public function test_the_certificates_themselves_are_untouched(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(2);
        $this->set_verifyany($fixture->customcertid, 0);
        $this->record_signed($fixture, 0);
        $this->record_signed($fixture, 1);

        $signaturesbefore = $DB->get_records('customcert_tte_signature', ['issueid' => $fixture->issueid],
            'id ASC');
        $issuebefore = $DB->get_record('customcert_issues', ['id' => $fixture->issueid]);

        public_verification::set([$fixture->customcertid], 1);

        $this->assertEquals($signaturesbefore,
            $DB->get_records('customcert_tte_signature', ['issueid' => $fixture->issueid], 'id ASC'));
        $this->assertEquals($issuebefore, $DB->get_record('customcert_issues', ['id' => $fixture->issueid]));
    }

    /**
     * The activity's timemodified moves, so the change is visible as a change.
     */
    public function test_the_activity_is_marked_as_modified(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $this->set_verifyany($fixture->customcertid, 0);
        $DB->set_field('customcert', 'timemodified', 1, ['id' => $fixture->customcertid]);

        public_verification::set([$fixture->customcertid], 1);

        $this->assertGreaterThan(1,
            (int) $DB->get_field('customcert', 'timemodified', ['id' => $fixture->customcertid]));
    }
}
