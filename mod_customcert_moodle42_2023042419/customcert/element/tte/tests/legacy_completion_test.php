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
 * Tests that a certificate finished before signatures were logged stays finished.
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
 * Tests that a certificate finished before signatures were logged stays finished.
 *
 * The oldest certificates on this site were signed when nothing wrote a signature row,
 * so all they have is a kept document. Completeness was inferred from that every time it
 * was asked - a document and no rows means finished - and one failed attempt against such
 * a certificate destroyed the inference for ever, because the rows were then no longer
 * absent. The learner's valid certificate became a PREVIEW, re-entered an official's
 * queue, and the next signature overwrote the document that was already in their hands.
 *
 * So the inference is made once, by the upgrade, and written down. What follows holds
 * that the writing-down survives the things that used to break it.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\issue_state
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class legacy_completion_test extends advanced_testcase {

    use builds_issued_certificates;

    /** @var int the version the legacy marker arrived in. */
    const MARKER_VERSION = 2026123104;

    /**
     * Builds a certificate that was signed before any of this was recorded.
     *
     * A kept document, not one signature row, and an official bound to the element: the
     * exact shape that used to walk back into a queue.
     *
     * @return stdClass the certificate, as the shared builder returns it
     */
    protected function build_legacy_certificate(): stdClass {
        $fixture = $this->build_issued_certificate(1);

        signed_store::store($fixture->context, $fixture->issueid, 'certificate.pdf',
            "%PDF-1.4\n/ByteRange [0 1 2 3]\n" . str_repeat('x', 1024) . "\n%%EOF");

        return $fixture;
    }

    /**
     * Runs the marker upgrade step over a site that has not had it.
     */
    protected function run_the_marker_step(): void {
        global $CFG, $DB;

        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/customcert/element/tte/db/upgrade.php');

        // A fresh install already has the table and the recorded version, so the step
        // has to be offered the version before it or upgrade_plugin_savepoint() refuses.
        set_config('version', self::MARKER_VERSION - 1, 'customcertelement_tte');
        $DB->delete_records(issue_state::TABLE);

        $this->assertTrue(xmldb_customcertelement_tte_upgrade(self::MARKER_VERSION - 1));
    }

    /**
     * The upgrade recognises a document with no rows behind it and writes it down.
     */
    public function test_the_upgrade_marks_a_document_with_no_rows_as_finished(): void {
        $fixture = $this->build_legacy_certificate();

        $this->assertFalse(issue_state::is_complete($fixture->issueid));

        $this->run_the_marker_step();

        $this->assertTrue(issue_state::is_complete($fixture->issueid));
        $this->assertTrue(issue_state::is_legacy_complete($fixture->issueid));
        $this->assertTrue(signing_progress::is_legacy_complete($fixture->context, $fixture->issueid));
    }

    /**
     * A certificate that has signature rows is not mistaken for a legacy one.
     */
    public function test_the_upgrade_leaves_a_certificate_with_rows_alone(): void {
        $fixture = $this->build_legacy_certificate();
        $this->record_signed($fixture, 0);

        $this->run_the_marker_step();

        $this->assertFalse(issue_state::is_complete($fixture->issueid));
    }

    /**
     * A certificate with no kept document is not marked either.
     */
    public function test_the_upgrade_leaves_a_certificate_with_no_document_alone(): void {
        $fixture = $this->build_issued_certificate(1);

        $this->run_the_marker_step();

        $this->assertFalse(issue_state::is_complete($fixture->issueid));
    }

    /**
     * Running the upgrade twice writes one row, not two.
     */
    public function test_the_upgrade_can_be_run_again(): void {
        global $DB;

        $fixture = $this->build_legacy_certificate();
        $this->run_the_marker_step();

        // The savepoint, not the rows: Moodle offers the same step again when it died
        // between creating the table and recording that it had.
        set_config('version', self::MARKER_VERSION - 1, 'customcertelement_tte');
        $this->assertTrue(xmldb_customcertelement_tte_upgrade(self::MARKER_VERSION - 1));

        $this->assertSame(1, $DB->count_records(issue_state::TABLE, ['issueid' => $fixture->issueid]));
    }

    /**
     * A failed attempt no longer takes a finished certificate's completeness away.
     *
     * This is the whole reason the marker exists. Before it, the failed row was enough:
     * the rows were no longer absent, so the inference said PREVIEW.
     */
    public function test_a_failed_attempt_does_not_unfinish_it(): void {
        global $DB;

        $fixture = $this->build_legacy_certificate();
        $this->run_the_marker_step();

        $element = new element($DB->get_record('customcert_elements',
            ['id' => $fixture->elementids[0]], '*', MUST_EXIST));
        signature_log::record_failed($fixture->issueid, $element, 1,
            new \moodle_exception('signfailed', 'customcertelement_tte'));

        $this->assertTrue(issue_state::is_complete($fixture->issueid));
        $this->assertTrue(signing_progress::is_legacy_complete($fixture->context, $fixture->issueid));
    }

    /**
     * A finished certificate is not offered to the official it is bound to.
     */
    public function test_a_finished_certificate_leaves_the_queue(): void {
        $fixture = $this->build_legacy_certificate();
        $official = $fixture->officials[0];

        // Without the marker it is waiting: a bound official, no signature row, a
        // document nobody can account for. That is the state this fixes.
        $this->assertSame(1, signing_queue::count_for_user($official));

        $this->run_the_marker_step();

        $this->assertSame(0, signing_queue::count_for_user($official));
        $this->assertSame([], signing_queue::items_for_user($official));
        $this->assertSame([], signing_queue::activities_for_user($official));
    }

    /**
     * The endpoint refuses a finished certificate even when a browser names it.
     */
    public function test_the_endpoint_refuses_a_finished_certificate(): void {
        $fixture = $this->build_legacy_certificate();
        $official = $fixture->officials[0];
        $elementid = $fixture->elementids[0];

        $this->assertTrue(signing_queue::may_sign($official, $fixture->issueid, $elementid));

        $this->run_the_marker_step();

        $this->assertFalse(signing_queue::may_sign($official, $fixture->issueid, $elementid));
    }

    /**
     * A finished certificate is not counted as waiting behind an unbound element.
     */
    public function test_a_finished_certificate_is_not_an_unbound_backlog(): void {
        global $DB;

        $fixture = $this->build_legacy_certificate();

        // Nobody is bound to the element any more, which is the state the backlog report
        // is about: 19 of this site's 19 TTE elements were in it.
        $DB->set_field(signer_store::TABLE, 'userid', null, ['elementid' => $fixture->elementids[0]]);

        $before = signing_queue::unbound_backlog();
        $this->assertSame(1, $before->elements);
        $this->assertSame(1, $before->certificates);

        $this->run_the_marker_step();

        $after = signing_queue::unbound_backlog();
        $this->assertSame(0, $after->elements);
        $this->assertSame(0, $after->certificates);
    }

    /**
     * Marking a chain closed twice keeps the first time it closed.
     */
    public function test_the_first_time_a_chain_closed_is_the_one_kept(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);

        issue_state::mark_complete($fixture->issueid, false, 1700000000);
        issue_state::mark_complete($fixture->issueid, false, 1800000000);

        $rows = $DB->get_records(issue_state::TABLE, ['issueid' => $fixture->issueid]);
        $this->assertCount(1, $rows);

        $row = reset($rows);
        $this->assertSame(1700000000, (int) $row->completedtime);
        $this->assertSame(1, (int) $row->completed);
        $this->assertSame(0, (int) $row->legacy);
    }

    /**
     * A finished certificate reports itself finished in bulk as well as one at a time.
     */
    public function test_the_finished_ones_can_be_asked_for_together(): void {
        $finished = $this->build_issued_certificate(1);
        $unfinished = $this->build_issued_certificate(1);

        issue_state::mark_complete($finished->issueid);

        $this->assertSame([$finished->issueid],
            issue_state::completed_issueids([$finished->issueid, $unfinished->issueid]));
        $this->assertSame([], issue_state::completed_issueids([]));
    }

    /**
     * Deleting the issue takes its marker with it.
     *
     * A row that outlived its issue would be read by whatever issue is given that id
     * next on a restored site, and would tell a brand new certificate it was signed.
     */
    public function test_deleting_the_issue_forgets_the_marker(): void {
        global $DB;

        $fixture = $this->build_legacy_certificate();
        $this->run_the_marker_step();
        $this->assertTrue(issue_state::is_complete($fixture->issueid));

        \mod_customcert\certificate::delete_issues([$fixture->issueid], $fixture->context);

        $this->assertFalse($DB->record_exists(issue_state::TABLE, ['issueid' => $fixture->issueid]));
    }

}
