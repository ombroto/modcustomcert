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
 * Tests that deleting an issue takes its signed document and its signature rows with it.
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
 * Tests that deleting an issue takes its signed document and its signature rows with it.
 *
 * An issue owns two things outside its own row: a signed PDF in the
 * customcertelement_tte/signedcertificate file area and a set of rows in
 * customcert_tte_signature, both keyed by the issue id. Four paths delete issues - the
 * report's bin icon in view.php, the web service, deleting the activity, and resetting
 * the course - and each of the last three used to delete the row alone.
 *
 * What a leftover costs is not disk: issue ids are reused when a site is restored, so a
 * later learner's certificate can be served a document signed for somebody else.
 *
 * Every test here deletes one learner out of two and checks the other is untouched,
 * because the cheapest way to pass "nothing is left behind" is to delete too much.
 *
 * @package    customcertelement_tte
 * @covers     \mod_customcert\certificate::delete_issues
 * @covers     \customcertelement_tte\orphan_sweep
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class issue_deletion_test extends advanced_testcase {

    /**
     * Builds a certificate activity carrying one TTE element, with signed issues.
     *
     * @param int $learners how many enrolled learners get an issue
     * @return stdClass course, customcert, context, element, learnerids and issueids
     */
    protected function build_signed_certificate(int $learners = 2): stdClass {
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

        // Read back rather than reused: the table fills in font, fontsize and colour, and
        // \mod_customcert\element::__construct() reads all three off the object it is given.
        $element = new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));

        $result = (object) [
            'course' => $course,
            'customcert' => $customcert,
            'context' => $context,
            'element' => $element,
            'learnerids' => [],
            'issueids' => [],
        ];

        for ($i = 0; $i < $learners; $i++) {
            $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $issueid = (int) $DB->insert_record('customcert_issues', (object) [
                'userid' => $learner->id,
                'customcertid' => $customcert->id,
                'code' => \mod_customcert\certificate::generate_code(),
                'emailed' => 0,
                'timecreated' => time(),
            ]);

            signed_store::store($context, $issueid, 'certificate.pdf', 'signed-pdf-for-' . $issueid);
            signature_log::record_signed($issueid, $element, 1, 'DOC-' . $issueid, (int) $learner->id);

            $result->learnerids[] = (int) $learner->id;
            $result->issueids[] = $issueid;
        }

        return $result;
    }

    /**
     * Asserts an issue still holds its document and its signature rows.
     *
     * @param stdClass $fixture what build_signed_certificate() returned
     * @param int $issueid the issue that must be intact
     */
    protected function assert_issue_intact(stdClass $fixture, int $issueid): void {
        global $DB;

        $this->assertTrue($DB->record_exists('customcert_issues', ['id' => $issueid]),
            'the other learner\'s issue was deleted too');
        $this->assertNotNull(signed_store::get($fixture->context, $issueid),
            'the other learner\'s signed document was deleted too');
        $this->assertCount(1, signature_log::get_for_issue($issueid),
            'the other learner\'s signature rows were deleted too');
    }

    /**
     * Asserts an issue, its document and its signature rows are all gone.
     *
     * @param stdClass $fixture what build_signed_certificate() returned
     * @param int $issueid the issue that must be gone
     */
    protected function assert_issue_gone(stdClass $fixture, int $issueid): void {
        global $DB;

        $this->assertFalse($DB->record_exists('customcert_issues', ['id' => $issueid]),
            'the issue row is still there');
        $this->assertNull(signed_store::get($fixture->context, $issueid),
            'the signed PDF was left in the file area');
        $this->assertSame([], signature_log::get_for_issue($issueid),
            'the signature rows were left in the table');
    }

    /**
     * The shared method - what view.php's bin icon runs - takes all three.
     */
    public function test_the_shared_delete_takes_the_document_and_the_rows(): void {
        $fixture = $this->build_signed_certificate();

        \mod_customcert\certificate::delete_issues([$fixture->issueids[0]], $fixture->context);

        $this->assert_issue_gone($fixture, $fixture->issueids[0]);
        $this->assert_issue_intact($fixture, $fixture->issueids[1]);
    }

    /**
     * The web service no longer deletes a signed issue at all.
     *
     * This test used to delete one and check nothing was left behind. A signed document
     * cannot be made again, so the per-issue deletes now refuse one outright and the
     * leftovers this file is about can no longer arise on this path; what the refusal
     * itself is worth is tested in signed_issue_undeletable_test. The web service still
     * deletes unsigned issues, and when it does it goes through the shared method, which
     * the first test here covers.
     */
    public function test_the_web_service_will_not_delete_a_signed_issue(): void {
        $fixture = $this->build_signed_certificate();

        $this->expectException(\moodle_exception::class);
        try {
            \mod_customcert\external::delete_issue((int) $fixture->customcert->id, $fixture->issueids[0]);
        } finally {
            $this->assert_issue_intact($fixture, $fixture->issueids[0]);
            $this->assert_issue_intact($fixture, $fixture->issueids[1]);
        }
    }

    /**
     * Deleting the activity takes every issue's document and rows with it.
     */
    public function test_deleting_the_activity_takes_every_document_and_row(): void {
        $fixture = $this->build_signed_certificate();
        $other = $this->build_signed_certificate();

        customcert_delete_instance((int) $fixture->customcert->id);

        foreach ($fixture->issueids as $issueid) {
            $this->assert_issue_gone($fixture, $issueid);
        }

        // A second activity, in its own course, is what proves the delete was scoped. The
        // signature table is keyed by issue id alone, so a delete written without the
        // issue ids in front of it empties the table for the whole site.
        foreach ($other->issueids as $issueid) {
            $this->assert_issue_intact($other, $issueid);
        }
    }

    /**
     * Resetting the course takes every issue's document and rows with it.
     */
    public function test_resetting_the_course_takes_every_document_and_row(): void {
        global $DB;

        $fixture = $this->build_signed_certificate();
        $other = $this->build_signed_certificate();

        customcert_reset_userdata((object) [
            'courseid' => $fixture->course->id,
            'reset_customcert' => 1,
        ]);

        foreach ($fixture->issueids as $issueid) {
            $this->assert_issue_gone($fixture, $issueid);
        }
        foreach ($other->issueids as $issueid) {
            $this->assert_issue_intact($other, $issueid);
        }

        // Reset empties the issues, it does not remove the activity, so the certificate is
        // still there to be earned again.
        $this->assertTrue($DB->record_exists('customcert', ['id' => $fixture->customcert->id]));
    }

    /**
     * A reset that is not asked to clear issues clears nothing.
     */
    public function test_a_reset_that_was_not_asked_to_clear_issues_clears_nothing(): void {
        $fixture = $this->build_signed_certificate();

        customcert_reset_userdata((object) ['courseid' => $fixture->course->id]);

        foreach ($fixture->issueids as $issueid) {
            $this->assert_issue_intact($fixture, $issueid);
        }
    }

    /**
     * Erasing one learner's data takes that learner's document and rows.
     */
    public function test_erasing_one_learner_takes_their_document_and_rows(): void {
        $fixture = $this->build_signed_certificate();

        \mod_customcert\privacy\provider::delete_data_for_user(
            new \core_privacy\local\request\approved_contextlist(
                \core_user::get_user($fixture->learnerids[0]), 'mod_customcert', [$fixture->context->id]));

        $this->assert_issue_gone($fixture, $fixture->issueids[0]);
        $this->assert_issue_intact($fixture, $fixture->issueids[1]);
    }

    /**
     * Erasing a named set of learners takes their documents and rows, and only theirs.
     */
    public function test_erasing_a_set_of_learners_takes_their_documents_and_rows(): void {
        $fixture = $this->build_signed_certificate(3);

        \mod_customcert\privacy\provider::delete_data_for_users(
            new \core_privacy\local\request\approved_userlist($fixture->context, 'mod_customcert',
                [$fixture->learnerids[0], $fixture->learnerids[2]]));

        $this->assert_issue_gone($fixture, $fixture->issueids[0]);
        $this->assert_issue_intact($fixture, $fixture->issueids[1]);
        $this->assert_issue_gone($fixture, $fixture->issueids[2]);
    }

    /**
     * Erasing the whole activity's data takes every document and row in it.
     *
     * A signed PDF left behind by an erasure request is not disk waste: it is the learner's
     * certificate, with their name on it, still there after they asked for it to be gone.
     */
    public function test_erasing_the_activity_takes_every_document_and_row(): void {
        $fixture = $this->build_signed_certificate();
        $other = $this->build_signed_certificate();

        \mod_customcert\privacy\provider::delete_data_for_all_users_in_context($fixture->context);

        foreach ($fixture->issueids as $issueid) {
            $this->assert_issue_gone($fixture, $issueid);
        }
        foreach ($other->issueids as $issueid) {
            $this->assert_issue_intact($other, $issueid);
        }
    }

    /**
     * Nothing a current delete path leaves behind is reported as an orphan.
     */
    public function test_the_sweep_finds_nothing_after_an_ordinary_delete(): void {
        $fixture = $this->build_signed_certificate();

        \mod_customcert\certificate::delete_issues([$fixture->issueids[0]], $fixture->context);

        $this->assertSame([], orphan_sweep::documents());
        $this->assertSame([], orphan_sweep::signature_rows());
    }

    /**
     * The sweep reports, and then removes, what the old delete paths left behind.
     */
    public function test_the_sweep_reports_and_then_removes_old_leftovers(): void {
        global $DB;

        $fixture = $this->build_signed_certificate();
        $orphaned = $fixture->issueids[0];
        $kept = $fixture->issueids[1];

        // Exactly what the stock delete did: the row alone.
        $DB->delete_records('customcert_issues', ['id' => $orphaned]);

        $documents = orphan_sweep::documents();
        $this->assertCount(1, $documents);
        $document = reset($documents);
        $this->assertSame($orphaned, $document->issueid);
        $this->assertSame((int) $fixture->context->id, $document->contextid);
        $this->assertSame(1, $document->files);

        $rows = orphan_sweep::signature_rows();
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame($orphaned, (int) $row->issueid);

        // Reporting on its own changes nothing: an administrator reads the list first.
        $this->assertNotNull(signed_store::get($fixture->context, $orphaned));
        $this->assertCount(1, signature_log::get_for_issue($orphaned));

        $deleted = orphan_sweep::delete();

        $this->assertSame(['documents' => 1, 'rows' => 1], $deleted);
        $this->assertNull(signed_store::get($fixture->context, $orphaned));
        $this->assertSame([], signature_log::get_for_issue($orphaned));
        $this->assertSame([], orphan_sweep::documents());
        $this->assertSame([], orphan_sweep::signature_rows());

        // The issue that still exists is not an orphan and must survive the sweep.
        $this->assert_issue_intact($fixture, $kept);
    }

    /**
     * No path deletes an issue row without going through the shared method.
     *
     * This is the guard the bug needed. view.php cannot be run from a test - it is a page,
     * not a function - so the four paths are checked here as source: a bare
     * delete_records() on customcert_issues anywhere in the module is the defect coming
     * back, whoever writes it and whichever file they write it in.
     */
    public function test_no_file_in_the_module_deletes_an_issue_row_on_its_own(): void {
        global $CFG;

        $root = $CFG->dirroot . '/mod/customcert';
        $offenders = [];

        $directory = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($directory as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());

            // The tests are where a bare delete is the point: this file writes one itself,
            // to make the leftovers the sweep then has to find.
            if (strpos($path, '/tests/') !== false) {
                continue;
            }

            // The subplugins keep their own tables and are allowed to delete from them;
            // what is being guarded here is the module's own issue deletes.
            if (strpos($path, '/element/') !== false) {
                continue;
            }

            // certificate.php is the shared method. It is the one place allowed to do this,
            // and it is the place every other path is supposed to call.
            if (substr($path, -strlen('/classes/certificate.php')) === '/classes/certificate.php') {
                continue;
            }

            // db/upgrade.php is history. Its steps describe what they did on the day they
            // ran, every site has run them already, and rewriting one of them to delete more
            // than it did would be a lie about the past rather than a fix.
            if (substr($path, -strlen('/db/upgrade.php')) === '/db/upgrade.php') {
                continue;
            }

            // Comments are stripped first. Several of these files explain in prose what the
            // bare delete they replaced looked like, and a guard that cannot tell an
            // explanation from the thing it warns about teaches people to stop explaining.
            $source = self::strip_comments(file_get_contents($file->getPathname()));
            if (preg_match('/delete_records(_select|_list)?\s*\(\s*.customcert_issues/', $source)) {
                $offenders[] = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
            }
        }

        $this->assertSame([], $offenders,
            'these files delete issues or signature rows directly instead of calling ' .
            '\mod_customcert\certificate::delete_issues()');
    }

    /**
     * Returns PHP source with its comments taken out.
     *
     * @param string $source the file's contents
     * @return string the same source, with every comment replaced by a space
     */
    protected static function strip_comments(string $source): string {
        $kept = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $kept .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1];
            } else {
                $kept .= $token;
            }
        }

        return $kept;
    }
}
