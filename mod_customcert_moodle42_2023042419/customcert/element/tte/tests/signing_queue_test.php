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
 * Tests for the queue of certificates waiting on each signing official.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

/**
 * Tests for the queue of certificates waiting on each signing official.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_queue
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signing_queue_test extends advanced_testcase {

    /**
     * Builds a certificate activity whose template carries one TTE element per binding.
     *
     * @param stdClass $course the course to put the activity in
     * @param string $name the activity name
     * @param array $bindings one entry per signer in signing order: the account bound to it, or null for nobody
     * @param int $learners how many learners hold an issued certificate
     * @return stdClass customcertid, templateid, elementids in signing order, and issueids
     */
    protected function build_activity(stdClass $course, string $name, array $bindings, int $learners = 1): stdClass {
        global $DB;

        $cm = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id, 'name' => $name]);
        $templateid = (int) $DB->get_field('customcert', 'templateid', ['id' => $cm->id], MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $templateid,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $elementids = [];
        foreach ($bindings as $position => $userid) {
            $elementid = $DB->insert_record('customcert_elements', (object) [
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
                'sequence' => $position + 1,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
            signer_store::ensure_row($elementid);
            signer_store::set_signer_user($elementid, $userid);
            $elementids[] = $elementid;
        }

        $issueids = [];
        for ($i = 0; $i < $learners; $i++) {
            $learner = $this->getDataGenerator()->create_user();
            $issueids[] = $DB->insert_record('customcert_issues', (object) [
                'userid' => $learner->id,
                'customcertid' => $cm->id,
                'code' => 'CODE' . $cm->id . 'X' . $i,
                'emailed' => 0,
                'timecreated' => time(),
            ]);
        }

        return (object) [
            'customcertid' => (int) $cm->id,
            'templateid' => $templateid,
            'elementids' => $elementids,
            'issueids' => $issueids,
        ];
    }

    /**
     * Loads an element the way the signature log wants it.
     *
     * @param int $elementid the customcert_elements id
     * @return element
     */
    protected function load_signer(int $elementid): element {
        global $DB;

        return new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
    }

    /**
     * Only the certificates of templates whose element is bound to the official are offered.
     */
    public function test_only_issues_of_templates_bound_to_me_appear(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $me = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();

        $mine = $this->build_activity($course, 'Mine', [$me->id], 3);
        $this->build_activity($course, 'Theirs', [$other->id], 2);

        $items = signing_queue::items_for_user($me->id);

        $this->assertCount(3, $items);
        foreach ($items as $item) {
            $this->assertSame($mine->elementids[0], $item->elementid);
            $this->assertSame($mine->customcertid, $item->customcertid);
            $this->assertSame($mine->templateid, $item->templateid);
        }
        $this->assertSame(3, signing_queue::count_for_user($me->id));
    }

    /**
     * Signatures stack, so the second official must not be offered a document the first has not signed.
     */
    public function test_an_issue_waiting_on_an_earlier_signer_is_not_offered_to_the_second(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $firstsigner = $this->getDataGenerator()->create_user();
        $secondsigner = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Chain', [$firstsigner->id, $secondsigner->id]);

        $this->assertSame(0, signing_queue::count_for_user($secondsigner->id));
        $this->assertSame(1, signing_queue::count_for_user($firstsigner->id));

        signature_log::record_signed($a->issueids[0], $this->load_signer($a->elementids[0]), 1, null);

        $this->assertSame(1, signing_queue::count_for_user($secondsigner->id));
        $this->assertSame(0, signing_queue::count_for_user($firstsigner->id));
    }

    /**
     * Once an official has signed, the certificate is no longer theirs to do.
     */
    public function test_an_already_signed_issue_leaves_my_queue(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $me = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Mine', [$me->id]);

        $this->assertSame(1, signing_queue::count_for_user($me->id));

        signature_log::record_signed($a->issueids[0], $this->load_signer($a->elementids[0]), 1, null);

        $this->assertSame(0, signing_queue::count_for_user($me->id));
    }

    /**
     * A failed attempt is not a signature: the official must be able to try again.
     */
    public function test_a_failed_attempt_leaves_the_issue_in_the_queue(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $me = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Mine', [$me->id]);

        signature_log::record_failed($a->issueids[0], $this->load_signer($a->elementids[0]), 1,
            new \moodle_exception('passphrasenotverified', 'customcertelement_tte'));

        $this->assertSame(1, signing_queue::count_for_user($me->id));
        $this->assertTrue(signing_queue::may_sign($me->id, $a->issueids[0], $a->elementids[0]));
    }

    /**
     * An element bound to nobody is not bound to everybody.
     */
    public function test_an_unbound_element_offers_nothing_to_anybody(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $anyuser = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Unbound', [null]);

        $this->assertSame(0, signing_queue::count_for_user($anyuser->id));
        $this->assertSame([], signing_queue::items_for_user($anyuser->id));
        $this->assertFalse(signing_queue::may_sign($anyuser->id, $a->issueids[0], $a->elementids[0]));
    }

    /**
     * The signing endpoint asks this before spending a real signing operation.
     */
    public function test_may_sign_refuses_an_account_the_element_is_not_bound_to(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $bound = $this->getDataGenerator()->create_user();
        $stranger = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Mine', [$bound->id]);
        $elsewhere = $this->build_activity($course, 'Elsewhere', [$bound->id]);

        $this->assertFalse(signing_queue::may_sign($stranger->id, $a->issueids[0], $a->elementids[0]));
        $this->assertTrue(signing_queue::may_sign($bound->id, $a->issueids[0], $a->elementids[0]));

        // An issue of another template does not carry this element, whoever asks.
        $this->assertFalse(signing_queue::may_sign($bound->id, $elsewhere->issueids[0], $a->elementids[0]));
    }

    /**
     * Choosing an activity narrows the list and the count to that activity.
     */
    public function test_the_activity_filter_narrows_the_list(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $me = $this->getDataGenerator()->create_user();
        $one = $this->build_activity($course, 'Alpha', [$me->id], 2);
        $two = $this->build_activity($course, 'Beta', [$me->id], 1);

        $items = signing_queue::items_for_user($me->id, $one->customcertid);

        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertSame($one->customcertid, $item->customcertid);
        }
        $this->assertSame(1, signing_queue::count_for_user($me->id, $two->customcertid));

        $activities = signing_queue::activities_for_user($me->id);
        $this->assertSame(['Alpha', 'Beta'], array_column($activities, 'activityname'));
        $this->assertSame([2, 1], array_column($activities, 'pending'));
    }

    /**
     * A deleted learner's certificate is neither offered nor authorised.
     */
    public function test_a_deleted_learner_is_neither_offered_nor_signable(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $me = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Mine', [$me->id]);
        $learnerid = $DB->get_field('customcert_issues', 'userid', ['id' => $a->issueids[0]], MUST_EXIST);

        $this->assertTrue(signing_queue::may_sign($me->id, $a->issueids[0], $a->elementids[0]));

        delete_user($DB->get_record('user', ['id' => $learnerid], '*', MUST_EXIST));

        $this->assertSame(0, signing_queue::count_for_user($me->id));
        $this->assertFalse(signing_queue::may_sign($me->id, $a->issueids[0], $a->elementids[0]));
    }

    /**
     * An element with no account bound strands its learners, and that can be counted.
     *
     * The queue methods above are all per-official, and an unbound element has no
     * official - which is exactly why nothing named this before. Every learner on such a
     * template waits on a PREVIEW indefinitely while cron looks healthy.
     */
    public function test_the_backlog_behind_an_unbound_element_can_be_counted(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();

        $this->assertSame(0, signing_queue::unbound_backlog()->certificates);

        $bound = $this->build_activity($course, 'Bound', [$official->id], 4);
        $this->assertSame(0, signing_queue::unbound_backlog()->certificates);

        $unbound = $this->build_activity($course, 'Unbound', [null], 3);
        $backlog = signing_queue::unbound_backlog();
        $this->assertSame(1, $backlog->elements);
        $this->assertSame(3, $backlog->certificates);

        // Binding it empties the backlog without anything else changing.
        signer_store::set_signer_user($unbound->elementids[0], (int) $official->id);
        $this->assertSame(0, signing_queue::unbound_backlog()->elements);
        $this->assertSame(0, signing_queue::unbound_backlog()->certificates);
        $this->assertSame(7, signing_queue::count_for_user((int) $official->id));
        $this->assertNotEmpty($bound->issueids);
    }

    /**
     * Finishing one position of a chain puts the next one in the same official's queue.
     *
     * The browser loop is handed its list when the page loads, so when one official
     * holds two consecutive positions the certificates their own first signature makes
     * eligible were never in that list. The loop reports "done" and the official leaves
     * with work still queued, which is why the endpoint has to be able to count what is
     * waiting for one element as well as for one activity.
     */
    public function test_a_chain_position_becomes_countable_once_its_predecessor_signs(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Chain', [$official->id, $official->id], 2);

        $first = $a->elementids[0];
        $second = $a->elementids[1];

        $this->assertSame(2, signing_queue::count_for_user((int) $official->id, null, $first));
        $this->assertSame(0, signing_queue::count_for_user((int) $official->id, null, $second));

        foreach ($a->issueids as $issueid) {
            signature_log::record_signed($issueid, $this->load_signer($first), 1, null);
        }

        $this->assertSame(0, signing_queue::count_for_user((int) $official->id, null, $first));
        $this->assertSame(2, signing_queue::count_for_user((int) $official->id, null, $second));
        $this->assertSame(2, signing_queue::count_for_user((int) $official->id));
    }
}
