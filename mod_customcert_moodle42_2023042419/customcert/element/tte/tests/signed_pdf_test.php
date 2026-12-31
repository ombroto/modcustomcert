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
 * Tests that only a signed document is accepted as one.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests that only a signed document is accepted as one.
 *
 * The service's answer used to be believed on its Content-Type, so an empty body, a
 * truncated download or a gateway's error page served as application/pdf was stored over
 * the document the previous official had signed and written into the log as a signature.
 * Each test here is one of the shapes that got through.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signed_pdf
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signed_pdf_test extends advanced_testcase {

    /**
     * Returns a document of the shape the service hands back.
     *
     * @param int $signatures how many signatures it carries
     * @param int $padding how many filler lines to give it a realistic size
     * @return string
     */
    protected function document(int $signatures = 1, int $padding = 128): string {
        $pdf = "%PDF-1.4\n" . str_repeat("% padding\n", $padding);
        for ($i = 0; $i < $signatures; $i++) {
            $pdf .= "/ByteRange [0 1 2 3]\n";
        }

        return $pdf . "%%EOF\n";
    }

    /**
     * A real signed document is accepted.
     */
    public function test_a_signed_document_is_accepted(): void {
        $this->assertTrue(signed_pdf::is_pdf($this->document()));
        $this->assertTrue(signed_pdf::is_signed($this->document()));
        $this->assertSame(1, signed_pdf::signature_count($this->document()));
        $this->assertSame(3, signed_pdf::signature_count($this->document(3)));
    }

    /**
     * An empty body is not a certificate, whatever header carried it.
     *
     * This is the one that cost a signature: zero bytes under a Content-Type of
     * application/pdf was stored over a signed document and logged as signed.
     */
    public function test_an_empty_body_is_refused(): void {
        $this->assertFalse(signed_pdf::is_pdf(''));
        $this->assertFalse(signed_pdf::is_signed(''));
    }

    /**
     * A gateway's error page is refused even when it is long and plausible.
     */
    public function test_an_error_page_is_refused(): void {
        $page = '<html><body>' . str_repeat('504 Gateway Timeout. ', 200) . '</body></html>';

        $this->assertFalse(signed_pdf::is_pdf($page));
    }

    /**
     * A download that was cut off part way is refused.
     *
     * The beginning of a truncated PDF is a perfectly valid PDF beginning, which is why
     * the end is what gets checked.
     */
    public function test_a_truncated_document_is_refused(): void {
        $whole = $this->document();
        $cut = substr($whole, 0, (int) (strlen($whole) * 0.8));

        $this->assertTrue(signed_pdf::is_pdf($whole));
        $this->assertFalse(signed_pdf::is_pdf($cut), 'a half-delivered document passed as whole');
    }

    /**
     * A complete but unsigned PDF is not a signed certificate.
     *
     * Adding the signature is the service's entire job, so an answer without one did not
     * do it - and storing it would replace the document with one nobody signed.
     */
    public function test_an_unsigned_document_is_refused(): void {
        $unsigned = $this->document(0);

        $this->assertTrue(signed_pdf::is_pdf($unsigned));
        $this->assertFalse(signed_pdf::is_signed($unsigned));
    }

    /**
     * A document that comes back with no new signature is refused.
     *
     * What this catches is a service that echoes the request body, or hands over a cached
     * copy of the round before: valid, signed, and not signed by the official who just
     * spent an operation on it.
     */
    public function test_an_answer_that_added_nothing_is_refused(): void {
        $before = $this->document(1);

        $this->assertTrue(signed_pdf::gained_a_signature($before, $this->document(2)));
        $this->assertFalse(signed_pdf::gained_a_signature($before, $before),
            'the request body echoed back passed as a new signature');
        $this->assertFalse(signed_pdf::gained_a_signature($before, $this->document(1)));
    }

    /**
     * The first official's answer has to carry a signature the fresh render did not.
     */
    public function test_the_first_signature_must_appear(): void {
        $fresh = $this->document(0);

        $this->assertTrue(signed_pdf::gained_a_signature($fresh, $this->document(1)));
        $this->assertFalse(signed_pdf::gained_a_signature($fresh, $fresh));
    }
}
