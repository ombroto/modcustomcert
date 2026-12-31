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
 * Tests that editing a template cannot overwrite a signature already applied.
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
 * Tests that editing a template cannot overwrite a signature already applied.
 *
 * What is signed used to be decided by the element's place in the chain: order 1 rendered
 * a fresh document. Moving an element to the front of a template is one drag in the
 * editor, and it made that element order 1 for every certificate the template had ever
 * issued - so the next official to sign rendered over a document that already carried
 * somebody else's signature. The bytes were replaced, both rows still said signed, and
 * nothing recorded that a signature had been dropped from a legally signed certificate.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_session
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class template_change_test extends advanced_testcase {

    use builds_issued_certificates;

    /** @var string the passphrase the fixture's officials sign with. */
    const PASSPHRASE = 'passphrase-not-stored';

    /**
     * Moves a signing element to the front of its page.
     *
     * One drag in the template editor, and the whole of what this guards against.
     *
     * @param stdClass $fixture the certificate built by the shared builder
     * @param int $position which signer, counting from zero, goes to the front
     */
    protected function move_to_the_front(stdClass $fixture, int $position): void {
        global $DB;

        foreach ($fixture->elementids as $index => $elementid) {
            $DB->set_field('customcert_elements', 'sequence',
                $index === $position ? 1 : $index + 2, ['id' => $elementid]);
        }
    }

    /**
     * Signs as one of the fixture's officials.
     *
     * @param stdClass $fixture the certificate built by the shared builder
     * @param int $position which signer, counting from zero
     * @return stdClass what the session answered
     */
    protected function sign_as(stdClass $fixture, int $position): stdClass {
        return capturing_signing_session::sign_one($fixture->officials[$position],
            $fixture->issueid, $fixture->elementids[$position], self::PASSPHRASE);
    }

    /**
     * Reordering the template does not throw away the signature already applied.
     */
    public function test_moving_an_element_to_the_front_keeps_the_first_signature(): void {
        $fixture = $this->build_issued_certificate(2);

        $this->assertTrue($this->sign_as($fixture, 0)->signed);
        $afterfirst = signed_store::get($fixture->context, $fixture->issueid)->get_content();
        $this->assertSame(1, signed_pdf::signature_count($afterfirst));

        // The second official's element is dragged to the front, which used to make it
        // order 1 for every certificate this template had already issued.
        $this->move_to_the_front($fixture, 1);

        $this->assertTrue($this->sign_as($fixture, 1)->signed);

        // The service was handed the document that carries the first signature, not a
        // fresh render of the template as it now stands.
        $sent = end(capturing_signing_session::$calls)['content'];
        $this->assertSame($afterfirst, $sent);

        // And the certificate now carries both signatures rather than only the second.
        $afterboth = signed_store::get($fixture->context, $fixture->issueid)->get_content();
        $this->assertSame(2, signed_pdf::signature_count($afterboth));
        $this->assertStringStartsWith($afterfirst, $afterboth);
    }

    /**
     * The first official of a chain still gets a freshly rendered document.
     */
    public function test_the_first_signature_is_rendered_fresh(): void {
        $fixture = $this->build_issued_certificate(2);

        $this->assertTrue($this->sign_as($fixture, 0)->signed);

        $sent = capturing_signing_session::$calls[0]['content'];
        $this->assertStringStartsWith('%PDF-', $sent);
        $this->assertSame(0, signed_pdf::signature_count($sent));
    }

    /**
     * An element added to the front of a template does not re-render either.
     *
     * The other half of the same hazard: the new element is order 1, and the document it
     * would have rendered carries none of the signatures already on the certificate.
     */
    public function test_an_element_added_to_the_front_extends_the_document(): void {
        global $DB;

        // Two officials, one of whom has signed: the chain is open, so an official added
        // to it is still asked to sign. A chain that has closed is a different matter and
        // frozen_chain_test is where that lives.
        $fixture = $this->build_issued_certificate(2);

        $this->assertTrue($this->sign_as($fixture, 0)->signed);
        $afterfirst = signed_store::get($fixture->context, $fixture->issueid)->get_content();

        // Another official added to the template, first in the chain.
        $pageid = (int) $DB->get_field('customcert_elements', 'pageid',
            ['id' => $fixture->elementids[0]], MUST_EXIST);
        foreach ($fixture->elementids as $index => $elementid) {
            $DB->set_field('customcert_elements', 'sequence', $index + 2, ['id' => $elementid]);
        }
        $newelement = (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => 'TTE added later',
            'element' => 'tte',
            'data' => json_encode(['nik' => '3175000000009999', 'tampilan' => 'visible', 'height' => 30]),
            'posx' => 0, 'posy' => 0, 'width' => 30, 'refpoint' => 0, 'alignment' => 'L',
            'sequence' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $newofficial = $this->getDataGenerator()->create_user();
        signer_store::ensure_row($newelement);
        signer_store::set_signer_user($newelement, (int) $newofficial->id);
        signer_store::mark_verified((int) signer_store::get_by_element($newelement)->id);

        $result = capturing_signing_session::sign_one((int) $newofficial->id, $fixture->issueid,
            $newelement, self::PASSPHRASE);
        $this->assertTrue($result->signed);

        $sent = end(capturing_signing_session::$calls)['content'];
        $this->assertSame($afterfirst, $sent);
    }

    /**
     * A signature on record with no document to extend is refused, not re-rendered.
     *
     * Rendering fresh here would spend an operation on a chain that is already part
     * signed and silently start it over, leaving a certificate that claims two signatures
     * and carries one. element/tte/cli/signing_state.php lists these for a person.
     */
    public function test_a_lost_document_is_refused_rather_than_rendered_again(): void {
        $fixture = $this->build_issued_certificate(2);

        $this->assertTrue($this->sign_as($fixture, 0)->signed);
        signed_store::delete($fixture->context, $fixture->issueid);

        $calls = count(capturing_signing_session::$calls);
        $result = $this->sign_as($fixture, 1);

        $this->assertFalse($result->signed);
        $this->assertSame(signing_session::REASON_NO_PARTIAL, $result->reason);

        // Nothing was sent: a refusal that still spends an operation is not a refusal.
        $this->assertCount($calls, capturing_signing_session::$calls);
    }

    /**
     * A kept document nobody has decided about is extended, never replaced.
     *
     * A certificate signed before the signature table existed has a document and no rows.
     * It may be finished or it may be half-signed, and the one thing that must not happen
     * is signing over it: the signatures it carries are in the document and nowhere else.
     */
    public function test_a_document_with_no_rows_is_extended(): void {
        $fixture = $this->build_issued_certificate(1);

        $legacy = capturing_signing_session::sign_bytes('legacy-document');
        signed_store::store($fixture->context, $fixture->issueid, 'certificate.pdf', $legacy);

        $this->assertTrue($this->sign_as($fixture, 0)->signed);

        $this->assertSame($legacy, capturing_signing_session::$calls[0]['content']);
    }

}
