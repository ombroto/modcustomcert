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
 * Tests the read-only report of signing states that need a person to decide.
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
 * Tests the read-only report of signing states that need a person to decide.
 *
 * Held against a real database because the failure this catches is SQL that returns
 * nothing: a report of states a person must decide about reads as "no problems" when it
 * is broken, and nobody goes looking for the states it was meant to find.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_state_report
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signing_state_report_test extends advanced_testcase {

    use builds_issued_certificates;

    /** @var string a document that looks like one the service returned. */
    const DOCUMENT = "%PDF-1.4\n/ByteRange [0 1 2 3]\n";

    /**
     * Keeps a signed document for an issue.
     *
     * @param stdClass $fixture the certificate built by the shared builder
     */
    protected function keep_a_document(stdClass $fixture): void {
        signed_store::store($fixture->context, $fixture->issueid, 'certificate.pdf',
            self::DOCUMENT . str_repeat('x', 1024) . "\n%%EOF");
    }

    /**
     * Loads a signing element the way the signature log wants it.
     *
     * @param int $elementid the customcert_elements id
     * @return element
     */
    protected function load_element(int $elementid): element {
        global $DB;

        return new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
    }

    /**
     * A clean site reports nothing at all under every heading.
     */
    public function test_a_clean_site_reports_nothing(): void {
        $this->build_issued_certificate(1);

        $this->assertSame([], signing_state_report::undecided_documents());
        $this->assertSame([], signing_state_report::documents_with_only_failures());
        $this->assertSame([], signing_state_report::awaiting_download());
        $this->assertSame([], signing_state_report::signatures_without_a_document());
    }

    /**
     * A document with no rows and no marker is listed, and stops being listed once marked.
     */
    public function test_a_document_nobody_has_decided_about_is_listed(): void {
        $fixture = $this->build_issued_certificate(1);
        $this->keep_a_document($fixture);

        $listed = signing_state_report::undecided_documents();
        $this->assertSame([$fixture->issueid], array_map('intval', array_keys($listed)));
        $this->assertSame($fixture->learnerid, (int) reset($listed)->userid);

        issue_state::mark_complete($fixture->issueid, true);

        $this->assertSame([], signing_state_report::undecided_documents());
    }

    /**
     * A document whose only rows are failures is listed under its own heading.
     */
    public function test_a_document_with_only_failures_is_listed(): void {
        $fixture = $this->build_issued_certificate(1);
        $this->keep_a_document($fixture);
        signature_log::record_failed($fixture->issueid, $this->load_element($fixture->elementids[0]), 1,
            new \moodle_exception('signfailed', 'customcertelement_tte'));

        $listed = signing_state_report::documents_with_only_failures();
        $this->assertSame([$fixture->issueid], array_map('intval', array_keys($listed)));
        $this->assertSame(1, (int) reset($listed)->failures);

        // And not under the first heading: it has rows, so no inference ever covered it.
        $this->assertSame([], signing_state_report::undecided_documents());
    }

    /**
     * One real signature is enough to keep a certificate out of the failures list.
     */
    public function test_a_document_with_a_real_signature_is_not_listed(): void {
        $fixture = $this->build_issued_certificate(2);
        $this->keep_a_document($fixture);
        signature_log::record_failed($fixture->issueid, $this->load_element($fixture->elementids[0]), 1,
            new \moodle_exception('signfailed', 'customcertelement_tte'));
        $this->record_signed($fixture, 1);

        $this->assertSame([], signing_state_report::documents_with_only_failures());
    }

    /**
     * A signature the service applied whose document never arrived is listed.
     */
    public function test_a_signature_awaiting_its_document_is_listed(): void {
        $fixture = $this->build_issued_certificate(1);
        signature_log::record_awaiting_download($fixture->issueid,
            $this->load_element($fixture->elementids[0]), 1, 'DOC-HELD-1');

        $listed = signing_state_report::awaiting_download();
        $this->assertCount(1, $listed);

        $row = reset($listed);
        $this->assertSame($fixture->issueid, (int) $row->issueid);
        $this->assertSame('DOC-HELD-1', $row->documentid);
    }

    /**
     * A signature on record with no document behind it is listed.
     */
    public function test_a_signature_with_no_document_is_listed(): void {
        $fixture = $this->build_issued_certificate(1);
        $this->record_signed($fixture, 0);

        $listed = signing_state_report::signatures_without_a_document();
        $this->assertSame([$fixture->issueid], array_map('intval', array_keys($listed)));
        $this->assertSame(1, (int) reset($listed)->signatures);

        // The document arriving is what takes it off the list.
        $this->keep_a_document($fixture);
        $this->assertSame([], signing_state_report::signatures_without_a_document());
    }

    /**
     * A signature whose issue is gone belongs to the orphan script, not to this report.
     */
    public function test_an_orphan_is_left_to_the_orphan_script(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $this->record_signed($fixture, 0);
        $DB->delete_records('customcert_issues', ['id' => $fixture->issueid]);

        $this->assertSame([], signing_state_report::signatures_without_a_document());
    }

}
