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
 * Tests for the TTE API client.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for the TTE API client.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\api_client
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_client_test extends advanced_testcase {

    /** @var array a valid signer_info payload. */
    const SIGNER = ['nik' => '3175000000000001', 'passphrase' => 'rahasia123', 'tampilan' => 'invisible'];

    /**
     * Gives the site a complete service account before each test.
     *
     * Every test in here drives a mocked response, so what the credentials are does not
     * matter - only that both halves are present. get_credentials() refuses outright when
     * either is missing, and three tests that meant to exercise the response handling were
     * being answered by that refusal instead, never reaching the code they name.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->resetAfterTest();

        set_config('apiurl', 'http://tte.example.com', 'customcertelement_tte');
        set_config('apiusername', 'siteaccount', 'customcertelement_tte');
        set_config('apipassword', 'sitesecret', 'customcertelement_tte');
    }

    /**
     * Returns bytes of the shape the service hands back: a complete, signed PDF.
     *
     * The old fakes here were the string "%PDF-1.4 signed", which is neither complete nor
     * signed. They passed because the response used to be believed on its first four
     * bytes; now that the bytes decide, a test fake has to be the shape of the real thing
     * or it would only ever exercise the refusal.
     *
     * @param string $note something recognisable to put inside it
     * @param int $signatures how many signatures it carries
     * @return string
     */
    protected function document(string $note = 'signed', int $signatures = 1): string {
        $pdf = "%PDF-1.4\n% " . $note . "\n" . str_repeat("% padding\n", 128);
        for ($i = 0; $i < $signatures; $i++) {
            $pdf .= "/ByteRange [0 1 2 3]\n";
        }

        return $pdf . "%%EOF\n";
    }

    /**
     * A response carrying a PDF body comes back as the signed document.
     */
    public function test_sign_pdf_returns_pdf_body(): void {
        \curl::mock_response($this->document());

        $result = api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);

        $this->assertStringStartsWith('%PDF', $result);
        $this->assertTrue(signed_pdf::is_signed($result));
    }

    /**
     * A base64 PDF wrapped in json is unwrapped rather than handed back as text.
     */
    public function test_sign_pdf_unwraps_json_payload(): void {
        \curl::mock_response(json_encode(['data' => base64_encode($this->document())]));

        $result = api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);

        $this->assertEquals($this->document(), $result);
    }

    /**
     * A response that is neither a PDF nor a recognised json wrapper is refused.
     */
    public function test_sign_pdf_rejects_unknown_response(): void {
        \curl::mock_response('something went wrong');

        $this->expectException(\moodle_exception::class);
        api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);
    }

    /**
     * Signing without a configured endpoint fails before any request is attempted.
     */
    public function test_sign_pdf_requires_configured_url(): void {
        set_config('apiurl', '', 'customcertelement_tte');

        $this->expectException(\moodle_exception::class);
        api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);
    }

    /**
     * Verifying a passphrase succeeds quietly when the service signs the throwaway PDF.
     */
    public function test_verify_passphrase_accepts_a_signed_response(): void {
        \curl::mock_response($this->document());

        api_client::verify_passphrase('3175000000000001', 'rahasia123');

        $this->expectNotToPerformAssertions();
    }

    /**
     * An empty body under a PDF content type is not the signed certificate.
     */
    public function test_sign_pdf_rejects_an_empty_body(): void {
        \curl::mock_response('');

        $this->expectException(service_failure_exception::class);
        api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);
    }

    /**
     * A document that was cut off part way through is refused.
     */
    public function test_sign_pdf_rejects_a_truncated_document(): void {
        $whole = $this->document();
        \curl::mock_response(substr($whole, 0, (int) (strlen($whole) * 0.8)));

        $this->expectException(service_failure_exception::class);
        api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);
    }

    /**
     * A complete PDF that carries no signature is refused.
     */
    public function test_sign_pdf_rejects_an_unsigned_document(): void {
        \curl::mock_response($this->document('nothing was signed', 0));

        $this->expectException(service_failure_exception::class);
        api_client::sign_pdf($this->document('unsigned', 0), 'cert.pdf', self::SIGNER);
    }
}
