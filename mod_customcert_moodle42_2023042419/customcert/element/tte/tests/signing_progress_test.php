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
 * Tests for reading signing progress from the signature table.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

/**
 * Tests for reading signing progress from the signature table.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_progress
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signing_progress_test extends advanced_testcase {

    /** @var int the issue the signatures are recorded against. */
    const ISSUEID = 7;

    /**
     * Adds a page to a template.
     *
     * @param int $templateid the customcert_templates id
     * @param int $sequence the page's place in the template
     * @return int the page id
     */
    protected function add_page(int $templateid, int $sequence): int {
        global $DB;

        return $DB->insert_record('customcert_pages', (object) [
            'templateid' => $templateid,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => $sequence,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Adds an element to a page.
     *
     * @param int $pageid the customcert_pages id
     * @param int $sequence the element's place on the page
     * @param string $type the element type
     * @return int the element id
     */
    protected function add_element(int $pageid, int $sequence, string $type = 'tte'): int {
        global $DB;

        return $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => strtoupper($type),
            'element' => $type,
            'data' => json_encode(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 30]),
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
     * Builds a template whose signers are laid out so that page order and element order disagree with insertion order.
     *
     * @return stdClass templateid, first and second signer element ids, and the page ids
     */
    protected function build_two_signer_template(): stdClass {
        global $DB;

        $templateid = $DB->insert_record('customcert_templates', (object) [
            'name' => 'Chain',
            'contextid' => \context_system::instance()->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        // Inserted second-page-first so that id order cannot masquerade as signing order.
        $page2 = $this->add_page($templateid, 2);
        $page1 = $this->add_page($templateid, 1);

        $second = $this->add_element($page2, 1);
        $this->add_element($page1, 1, 'text');
        $first = $this->add_element($page1, 2);

        return (object) [
            'templateid' => $templateid,
            'first' => $first,
            'second' => $second,
            'page1' => $page1,
            'page2' => $page2,
        ];
    }

    /**
     * The chain follows the order the PDF is generated in: pages, then elements within a page.
     */
    public function test_chain_order_follows_page_then_element_sequence(): void {
        $this->resetAfterTest();
        $t = $this->build_two_signer_template();
        $text = $this->add_element($t->page1, 3, 'text');

        $this->assertSame([$t->first, $t->second], signing_progress::signer_elementids($t->templateid));
        $this->assertSame(2, signing_progress::order_of($t->templateid, $t->second));
        $this->assertNull(signing_progress::order_of($t->templateid, $text));
    }

    /**
     * The second official cannot sign until the first has.
     */
    public function test_predecessors_signed_gates_the_second_signer(): void {
        $this->resetAfterTest();
        $t = $this->build_two_signer_template();

        $this->assertTrue(signing_progress::predecessors_signed($t->templateid, self::ISSUEID, $t->first));
        $this->assertFalse(signing_progress::predecessors_signed($t->templateid, self::ISSUEID, $t->second));

        signature_log::record_signed(self::ISSUEID, $this->load_signer($t->first), 1, null);

        $this->assertTrue(signing_progress::predecessors_signed($t->templateid, self::ISSUEID, $t->second));
    }

    /**
     * An attempt that failed leaves the chain where it was.
     */
    public function test_a_failed_row_does_not_count_as_signed(): void {
        $this->resetAfterTest();
        $t = $this->build_two_signer_template();

        signature_log::record_failed(self::ISSUEID, $this->load_signer($t->first), 1,
            new \moodle_exception('passphrasenotverified', 'customcertelement_tte'));

        $this->assertFalse(signing_progress::is_signed(self::ISSUEID, $t->first));
        $this->assertFalse(signing_progress::predecessors_signed($t->templateid, self::ISSUEID, $t->second));
    }

    /**
     * A certificate is complete only when every official has signed.
     */
    public function test_is_complete_requires_every_tte_element(): void {
        $this->resetAfterTest();
        $t = $this->build_two_signer_template();

        signature_log::record_signed(self::ISSUEID, $this->load_signer($t->first), 1, null);
        $this->assertFalse(signing_progress::is_complete($t->templateid, self::ISSUEID));
        $this->assertSame(1, signing_progress::signed_count($t->templateid, self::ISSUEID));

        signature_log::record_signed(self::ISSUEID, $this->load_signer($t->second), 2, null);
        $this->assertTrue(signing_progress::is_complete($t->templateid, self::ISSUEID));
        $this->assertSame(2, signing_progress::signed_count($t->templateid, self::ISSUEID));
    }

    /**
     * Nothing to sign is not the same as everything signed.
     */
    public function test_a_template_with_no_tte_element_is_never_complete(): void {
        global $DB;
        $this->resetAfterTest();

        $templateid = $DB->insert_record('customcert_templates', (object) [
            'name' => 'Plain',
            'contextid' => \context_system::instance()->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $this->add_element($this->add_page($templateid, 1), 1, 'text');

        $this->assertFalse(signing_progress::is_complete($templateid, self::ISSUEID));
    }

    /**
     * An element added after signing reopens the chain; the answer is not frozen at issue time.
     */
    public function test_adding_an_element_after_signing_reopens_the_chain(): void {
        $this->resetAfterTest();
        $t = $this->build_two_signer_template();

        signature_log::record_signed(self::ISSUEID, $this->load_signer($t->first), 1, null);
        signature_log::record_signed(self::ISSUEID, $this->load_signer($t->second), 2, null);
        $this->assertTrue(signing_progress::is_complete($t->templateid, self::ISSUEID));

        $third = $this->add_element($this->add_page($t->templateid, 3), 1);

        $this->assertFalse(signing_progress::is_complete($t->templateid, self::ISSUEID));
        $this->assertTrue(signing_progress::predecessors_signed($t->templateid, self::ISSUEID, $third));
    }

    /**
     * A certificate finished before the signature table existed is read from its marker.
     *
     * It used to be read from the file area instead - a kept document and not one
     * signature row - and a single attempt against such a certificate destroyed that
     * inference for ever, because the rows were then no longer absent. The upgrade makes
     * the inference once and writes it down; see issue_state, and legacy_completion_test
     * for the upgrade that writes it.
     */
    public function test_a_certificate_from_before_the_signature_table_is_honoured(): void {
        $this->resetAfterTest();
        $t = $this->build_two_signer_template();

        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($cm->cmid);

        // A kept document on its own decides nothing now. Whether it is a finished
        // certificate or an abandoned half-signed one is not readable from here, and
        // guessing it wrong either way costs somebody their certificate.
        signed_store::store($context, self::ISSUEID, 'certificate.pdf', '%PDF-1.4 signed');
        $this->assertFalse(signing_progress::is_legacy_complete($context, self::ISSUEID));

        issue_state::mark_complete(self::ISSUEID, true);
        $this->assertTrue(signing_progress::is_legacy_complete($context, self::ISSUEID));

        // And an attempt afterwards leaves it alone. This is the line the old inference
        // could not hold: the learner's valid certificate became a PREVIEW again.
        signature_log::record_signed(self::ISSUEID, $this->load_signer($t->first), 1, null);

        $this->assertTrue(signing_progress::is_legacy_complete($context, self::ISSUEID));
    }
}
