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
 * Tests for the task that tells signing officials they have certificates waiting.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use customcertelement_tte\task\notify_signers;
use stdClass;

/**
 * Tests for the task that tells signing officials they have certificates waiting.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\task\notify_signers
 * @covers     \customcertelement_tte\notice_policy
 * @covers     \customcertelement_tte\signing_queue::officials
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class notify_signers_test extends advanced_testcase {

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
     * Runs the task and returns what it sent.
     *
     * @param \phpunit_message_sink $sink the sink capturing messages
     * @return stdClass[] the messages sent during this run only
     */
    protected function run_task(\phpunit_message_sink $sink): array {
        $sink->clear();
        ob_start();
        (new notify_signers())->execute();
        ob_end_clean();

        return $sink->get_messages();
    }

    /**
     * The text the message says for a count, so a test compares against the string and not a copy of it.
     *
     * @param int $count certificates waiting
     * @return string
     */
    protected function said_for(int $count): string {
        return get_string('signerqueuemessage', 'customcertelement_tte', $count);
    }

    /**
     * An official with a queue hears about it once, with the count and the link.
     */
    public function test_an_official_with_a_queue_is_messaged_once(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Pelatihan A', [$official->id], 3);

        $sent = $this->run_task($sink);

        $this->assertCount(1, $sent);
        $this->assertEquals($official->id, $sent[0]->useridto);
        $this->assertStringContainsString($this->said_for(3), $sent[0]->fullmessage);
        $this->assertStringContainsString('Pelatihan A', $sent[0]->fullmessage);
        $this->assertStringContainsString('/mod/customcert/element/tte/sign.php', $sent[0]->fullmessage);
        $this->assertStringContainsString('/mod/customcert/element/tte/sign.php', $sent[0]->contexturl);
    }

    /**
     * Nothing waiting, nothing said.
     */
    public function test_an_official_with_an_empty_queue_is_not_messaged(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Kosong', [$official->id], 0);

        $this->assertCount(0, $this->run_task($sink));
    }

    /**
     * Two officials, two counts: neither hears the other's number.
     */
    public function test_each_official_hears_only_about_their_own_queue(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $one = $this->getDataGenerator()->create_user();
        $two = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Satu', [$one->id], 2);
        $this->build_activity($course, 'Dua', [$two->id], 5);

        $sent = $this->run_task($sink);

        $this->assertCount(2, $sent);
        $byuser = [];
        foreach ($sent as $message) {
            $byuser[(int) $message->useridto] = $message->fullmessage;
        }
        $this->assertStringContainsString($this->said_for(2), $byuser[$one->id]);
        $this->assertStringContainsString('Satu', $byuser[$one->id]);
        $this->assertStringNotContainsString('Dua', $byuser[$one->id]);
        $this->assertStringContainsString($this->said_for(5), $byuser[$two->id]);
        $this->assertStringNotContainsString('Satu', $byuser[$two->id]);
    }

    /**
     * An official whose passphrase was never verified still needs the message: verifying is how they start.
     */
    public function test_an_unverified_official_is_still_messaged(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Baru', [$official->id], 1);

        $row = signer_store::get_by_element($a->elementids[0]);
        $this->assertSame(signer_store::STATUS_PENDING, $row->status);
        $this->assertCount(1, $this->run_task($sink));
    }

    /**
     * An official whose only learner was deleted has nothing they can act on, so hears nothing.
     */
    public function test_an_official_whose_only_learner_was_deleted_is_not_messaged(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Hapus', [$official->id], 1);
        $learnerid = (int) $DB->get_field('customcert_issues', 'userid', ['id' => $a->issueids[0]], MUST_EXIST);
        delete_user($DB->get_record('user', ['id' => $learnerid], '*', MUST_EXIST));

        $this->assertSame(0, signing_queue::count_for_user($official->id));
        $this->assertCount(0, $this->run_task($sink));
    }

    /**
     * A second official in a chain is not told until the first has signed: nothing is theirs to do yet.
     */
    public function test_a_later_signer_is_not_messaged_until_the_earlier_one_has_signed(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Berantai', [$first->id, $second->id]);

        $sent = $this->run_task($sink);

        $this->assertCount(1, $sent);
        $this->assertEquals($first->id, $sent[0]->useridto);
    }

    /**
     * The same queue is not announced again the next day.
     */
    public function test_an_unchanged_queue_is_not_repeated_within_the_interval(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Sekali', [$official->id], 2);

        $this->assertCount(1, $this->run_task($sink));
        $this->assertCount(0, $this->run_task($sink));
    }

    /**
     * Once the interval has passed, a still-waiting queue is reminded about.
     */
    public function test_a_queue_still_waiting_is_reminded_after_the_interval(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Pengingat', [$official->id], 2);

        $this->assertCount(1, $this->run_task($sink));
        set_user_preference(notify_signers::PREFERENCE,
            notice_policy::format(['time' => time() - 8 * DAYSECS, 'count' => 2]), $official->id);

        $this->assertCount(1, $this->run_task($sink));
    }

    /**
     * New work is news at once, without waiting out the interval.
     */
    public function test_a_queue_that_grew_is_announced_at_once(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Lama', [$official->id], 1);
        $this->assertCount(1, $this->run_task($sink));

        $this->build_activity($course, 'Baru', [$official->id], 1);
        $sent = $this->run_task($sink);

        $this->assertCount(1, $sent);
        $this->assertStringContainsString($this->said_for(2), $sent[0]->fullmessage);
    }

    /**
     * The message is a count, a list and a link: nothing that opens or stands in for a signing session.
     */
    public function test_the_message_carries_no_token_and_no_passphrase(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $course = $this->getDataGenerator()->create_course();
        $official = $this->getDataGenerator()->create_user();
        $a = $this->build_activity($course, 'Rahasia', [$official->id], 1);
        $token = signer_store::get_by_element($a->elementids[0])->token;
        $this->assertNotEmpty($token);

        $sent = $this->run_task($sink);

        $this->assertCount(1, $sent);
        foreach (['fullmessage', 'fullmessagehtml', 'subject', 'smallmessage', 'contexturl'] as $field) {
            $this->assertStringNotContainsString($token, (string) $sent[0]->$field, $field);
            $this->assertStringNotContainsString('passphrase.php', (string) $sent[0]->$field, $field);
        }
    }

    /**
     * Only accounts that can act are candidates: bound, not deleted, not suspended.
     */
    public function test_officials_lists_only_accounts_that_could_sign(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $live = $this->getDataGenerator()->create_user();
        $suspended = $this->getDataGenerator()->create_user(['suspended' => 1]);
        $gone = $this->getDataGenerator()->create_user();
        $this->build_activity($course, 'Hidup', [$live->id]);
        $this->build_activity($course, 'Ditangguhkan', [$suspended->id]);
        $this->build_activity($course, 'Terhapus', [$gone->id]);
        $this->build_activity($course, 'Tak terikat', [null]);
        delete_user($gone);

        $this->assertSame([(int) $live->id], signing_queue::officials());
    }

    /**
     * The policy, on its own: when a message goes out and what is remembered.
     */
    public function test_the_policy_decides_send_and_state(): void {
        $day = DAYSECS;
        $week = 7 * $day;
        $now = 1000000;

        // Nothing waiting: silent, and forgets.
        $this->assertSame(['send' => false, 'state' => null], notice_policy::decide(0, ['time' => $now - 1, 'count' => 4], $now, $week));
        // Never told: send.
        $this->assertTrue(notice_policy::decide(3, null, $now, $week)['send']);
        // Same count yesterday: quiet, time kept.
        $quiet = notice_policy::decide(3, ['time' => $now - $day, 'count' => 3], $now, $week);
        $this->assertFalse($quiet['send']);
        $this->assertSame($now - $day, $quiet['state']['time']);
        // More than last time: send at once.
        $this->assertTrue(notice_policy::decide(4, ['time' => $now - $day, 'count' => 3], $now, $week)['send']);
        // A week on, with the drift of a few seconds: send.
        $this->assertTrue(notice_policy::decide(3, ['time' => $now - $week + 5, 'count' => 3], $now, $week)['send']);
        // Fewer than last time: quiet, and the lower figure is the new baseline.
        $lower = notice_policy::decide(1, ['time' => $now - $day, 'count' => 3], $now, $week);
        $this->assertFalse($lower['send']);
        $this->assertSame(1, $lower['state']['count']);
        // Unreadable or absent record, and a nonsense interval.
        $this->assertNull(notice_policy::parse('garbage'));
        $this->assertNull(notice_policy::parse(null));
        $this->assertSame(7 * $day, notice_policy::remind_after_seconds(0));
        $this->assertSame(2 * $day, notice_policy::remind_after_seconds(2));
    }
}
