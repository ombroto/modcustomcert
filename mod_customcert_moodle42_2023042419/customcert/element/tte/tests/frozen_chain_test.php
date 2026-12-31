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
 * Tests that a signing chain that has been signed can no longer be rearranged.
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
 * Tests that a signing chain that has been signed can no longer be rearranged.
 *
 * Every one of these operations used to go through and do real damage to certificates
 * that had already been delivered: moving an element to the front made it order 1 for
 * every certificate the template had ever issued, adding one reopened a chain that had
 * closed and put finished certificates back into a queue, and deleting one left
 * signatures on record belonging to nobody.
 *
 * The refusals are held against the template methods rather than the pages, because that
 * is what a request posted straight at edit.php reaches.
 *
 * @package    customcertelement_tte
 * @covers     \mod_customcert\template
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class frozen_chain_test extends advanced_testcase {

    use builds_issued_certificates;

    /**
     * Builds a certificate and signs the first official of its chain.
     *
     * @param int $signers how many officials the template names
     * @return stdClass the certificate, as the shared builder returns it
     */
    protected function build_signed_certificate(int $signers = 2): stdClass {
        $fixture = $this->build_issued_certificate($signers);
        $this->record_signed($fixture, 0);

        return $fixture;
    }

    /**
     * Returns the page the fixture's elements sit on.
     *
     * @param stdClass $fixture the certificate built by the shared builder
     * @return int the customcert_pages id
     */
    protected function pageid(stdClass $fixture): int {
        global $DB;

        return (int) $DB->get_field('customcert_elements', 'pageid',
            ['id' => $fixture->elementids[0]], MUST_EXIST);
    }

    /**
     * An unsigned template is still fully editable.
     */
    public function test_an_unsigned_template_is_untouched(): void {
        $fixture = $this->build_issued_certificate(2);

        $this->assertFalse($fixture->template->has_signed_certificates());

        // Every operation still goes through.
        $fixture->template->move_item('element', $fixture->elementids[1], 'up');
        $fixture->template->delete_element($fixture->elementids[1]);

        $this->assertTrue(true, 'editing an unsigned template was refused');
    }

    /**
     * A template with a signature on one certificate reports itself signed.
     */
    public function test_one_signature_freezes_the_chain(): void {
        $fixture = $this->build_signed_certificate();

        $this->assertTrue($fixture->template->has_signed_certificates());
    }

    /**
     * A certificate finished before the signature table existed freezes it too.
     *
     * It has a marker and no rows, and it is the one whose chain cannot be reconstructed
     * from anything at all.
     */
    public function test_a_legacy_certificate_freezes_the_chain(): void {
        $fixture = $this->build_issued_certificate(2);

        $this->assertFalse($fixture->template->has_signed_certificates());

        issue_state::mark_complete($fixture->issueid, true);

        $this->assertTrue($fixture->template->has_signed_certificates());
    }

    /**
     * A signature applied and not yet collected freezes it as well.
     */
    public function test_a_signature_awaiting_its_document_freezes_the_chain(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(2);
        $element = new element($DB->get_record('customcert_elements',
            ['id' => $fixture->elementids[0]], '*', MUST_EXIST));
        signature_log::record_awaiting_download($fixture->issueid, $element, 1, 'DOC-HELD');

        $this->assertTrue($fixture->template->has_signed_certificates());
    }

    /**
     * A signing element cannot be moved once the chain has been signed.
     */
    public function test_a_signing_element_cannot_be_moved(): void {
        global $DB;

        $fixture = $this->build_signed_certificate();
        $before = $DB->get_field('customcert_elements', 'sequence',
            ['id' => $fixture->elementids[1]], MUST_EXIST);

        $this->expectException(\moodle_exception::class);

        try {
            $fixture->template->move_item('element', $fixture->elementids[1], 'up');
        } finally {
            $this->assertEquals($before, $DB->get_field('customcert_elements', 'sequence',
                ['id' => $fixture->elementids[1]], MUST_EXIST));
        }
    }

    /**
     * A signing element cannot be deleted once the chain has been signed.
     */
    public function test_a_signing_element_cannot_be_deleted(): void {
        global $DB;

        $fixture = $this->build_signed_certificate();

        $this->expectException(\moodle_exception::class);

        try {
            $fixture->template->delete_element($fixture->elementids[1]);
        } finally {
            $this->assertTrue($DB->record_exists('customcert_elements',
                ['id' => $fixture->elementids[1]]));
        }
    }

    /**
     * The page the officials sit on cannot be deleted either.
     *
     * Deleting a page takes its elements with it, so it is a way of deleting an official.
     */
    public function test_the_page_carrying_the_officials_cannot_be_deleted(): void {
        global $DB;

        $fixture = $this->build_signed_certificate();
        $pageid = $this->pageid($fixture);

        $this->expectException(\moodle_exception::class);

        try {
            $fixture->template->delete_page($pageid);
        } finally {
            $this->assertTrue($DB->record_exists('customcert_pages', ['id' => $pageid]));
        }
    }

    /**
     * Another template cannot be loaded over a signed one.
     */
    public function test_a_template_cannot_be_loaded_over_a_signed_one(): void {
        global $DB;

        $fixture = $this->build_signed_certificate();

        $source = \mod_customcert\template::create('a source template',
            \context_system::instance()->id);
        $source->add_page(false);

        $pages = $DB->count_records('customcert_pages', ['templateid' => $fixture->template->get_id()]);

        $this->expectException(\moodle_exception::class);

        try {
            $source->copy_to_template($fixture->template);
        } finally {
            $this->assertSame($pages, $DB->count_records('customcert_pages',
                ['templateid' => $fixture->template->get_id()]));
        }
    }

    /**
     * An element that does not sign is still editable on a signed template.
     *
     * The guard is about the chain, not about the certificate's appearance: a signed
     * document is never rendered again, so moving a decoration cannot reach it.
     */
    public function test_an_element_that_does_not_sign_is_still_editable(): void {
        global $DB;

        $fixture = $this->build_signed_certificate(1);

        $decoration = (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $this->pageid($fixture),
            'name' => 'A line of text',
            'element' => 'text',
            'data' => 'hello',
            'posx' => 0, 'posy' => 0, 'width' => 30, 'refpoint' => 0, 'alignment' => 'L',
            'sequence' => 5, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $fixture->template->delete_element($decoration);

        $this->assertFalse($DB->record_exists('customcert_elements', ['id' => $decoration]));
    }

    /**
     * A certificate that was finished stays finished when an official is added anyway.
     *
     * The guard above refuses the addition through the interface, but a template restored
     * from a backup, or one edited before this version, arrives with the extra official
     * already in place. What must not happen then is the delivered certificate reverting
     * to a preview: its chain closed, and the learner is holding the document.
     */
    public function test_a_finished_certificate_survives_an_official_added_behind_the_guard(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);

        // Signed for real, so the marker is written by the code that writes it.
        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], 'passphrase-not-stored');
        $this->assertTrue($result->signed);
        $this->assertTrue($result->complete);
        $this->assertTrue(issue_state::is_complete($fixture->issueid));

        $templateid = (int) $fixture->template->get_id();
        $this->assertNotNull(signing_progress::completed_document($fixture->context,
            $templateid, $fixture->issueid));

        // A second official, written straight into the table the way a restore does.
        $extra = (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $this->pageid($fixture),
            'name' => 'TTE added behind the guard',
            'element' => 'tte',
            'data' => json_encode(['nik' => '3175000000008888', 'tampilan' => 'visible', 'height' => 30]),
            'posx' => 0, 'posy' => 0, 'width' => 30, 'refpoint' => 0, 'alignment' => 'L',
            'sequence' => 2, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $official = $this->getDataGenerator()->create_user();
        signer_store::ensure_row($extra);
        signer_store::set_signer_user($extra, (int) $official->id);
        signer_store::mark_verified((int) signer_store::get_by_element($extra)->id);

        // The chain as it now stands is unfinished, and that is exactly the reading the
        // marker overrides.
        $this->assertFalse(signing_progress::is_complete($templateid, $fixture->issueid));

        // The learner still gets their certificate, unwatermarked.
        $this->assertNotNull(signing_progress::completed_document($fixture->context,
            $templateid, $fixture->issueid));

        // And the new official is not asked to sign a document already delivered.
        $this->assertFalse(signing_queue::may_sign((int) $official->id, $fixture->issueid, $extra));
        $this->assertSame(0, signing_queue::count_for_user((int) $official->id));
    }

    /**
     * A page with no official on it can still be deleted.
     */
    public function test_a_page_with_no_official_is_still_deletable(): void {
        global $DB;

        $fixture = $this->build_signed_certificate(1);
        $spare = $fixture->template->add_page(false);

        $fixture->template->delete_page((int) $spare);

        $this->assertFalse($DB->record_exists('customcert_pages', ['id' => $spare]));
    }

}
