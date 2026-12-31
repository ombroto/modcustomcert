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
 * Tests what the signing session does with an answer that is not a signed document.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/capturing_signing_session.php');
require_once(__DIR__ . '/fixtures/builds_issued_certificates.php');

/**
 * Tests what the signing session does with an answer that is not a signed document.
 *
 * All of these arrive as a successful response - a 200, a body, no error anywhere - which
 * is what made them dangerous: the body was stored as the certificate and a row saying
 * signed was written beside it. The previous official's signature went with it.
 *
 * Every test asks the same two questions: was it refused, and is the document that was
 * already there still exactly as it was.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_session
 * @covers     \customcertelement_tte\signed_pdf
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class service_answer_test extends \advanced_testcase {

    use builds_issued_certificates;

    /** @var string the passphrase these tests type; it must never land anywhere. */
    const PASSPHRASE = 'RAHASIA123';

    /**
     * Signs as the first official with the service answering with these bytes.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @param string $answer what the service hands back
     * @return stdClass the signing result
     */
    protected function sign_with_answer(stdClass $fixture, string $answer): stdClass {
        capturing_signing_session::$answer = $answer;

        return capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
    }

    /**
     * An empty body is not stored and not called a signature.
     */
    public function test_an_empty_answer_is_refused(): void {
        $fixture = $this->build_issued_certificate();

        $result = $this->sign_with_answer($fixture, '');

        $this->assertFalse($result->signed);
        $this->assertSame('signservicefailed', $result->reason);
        $this->assertNull(signed_store::get($fixture->context, $fixture->issueid),
            'an empty body was stored as the signed certificate');
        $this->assertSame([], signing_progress::signed_elementids($fixture->issueid));
    }

    /**
     * A gateway's error page is not stored and not called a signature.
     */
    public function test_an_error_page_is_refused(): void {
        $fixture = $this->build_issued_certificate();

        $result = $this->sign_with_answer($fixture,
            '<html><body>' . str_repeat('504 Gateway Timeout. ', 200) . '</body></html>');

        $this->assertFalse($result->signed);
        $this->assertNull(signed_store::get($fixture->context, $fixture->issueid));
    }

    /**
     * A refused answer is recorded as a failed attempt, with the service named as the cause.
     *
     * The operation may well have been spent, so it is not a free refusal: it goes in the
     * log and it counts against the hourly ceiling, exactly like any other failure of an
     * attempt that reached the service.
     */
    public function test_a_refused_answer_is_logged_as_a_failed_attempt(): void {
        $fixture = $this->build_issued_certificate();

        $this->sign_with_answer($fixture, '');

        $rows = signature_log::get_for_issue($fixture->issueid);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame(signature_log::STATUS_FAILED, $row->status);
        $this->assertSame('signservicefailed', $row->reason);
    }

    /**
     * The document the previous official signed survives a bad answer to the next one.
     *
     * This is the loss the whole check exists to prevent: the second official's attempt
     * comes back as rubbish, and the first official's signature is still in the store.
     */
    public function test_a_bad_answer_leaves_the_previous_signature_alone(): void {
        $fixture = $this->build_issued_certificate();

        // The first official signs for real, through the fixture's own answer.
        capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
        $partial = signed_store::get($fixture->context, $fixture->issueid)->get_content();
        $this->assertNotSame('', $partial);

        capturing_signing_session::$answer = '';
        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame($partial, signed_store::get($fixture->context, $fixture->issueid)->get_content(),
            'the first official\'s signed document was replaced by a failed answer');
        $this->assertSame([$fixture->elementids[0]], signing_progress::signed_elementids($fixture->issueid));
    }

    /**
     * An answer carrying no new signature is refused, however valid it looks.
     *
     * A service that echoes the request body back, or hands over a cached copy of the
     * round before, answers with a real signed PDF - just not one this official signed.
     */
    public function test_an_answer_that_added_no_signature_is_refused(): void {
        $fixture = $this->build_issued_certificate();

        capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
        $partial = signed_store::get($fixture->context, $fixture->issueid)->get_content();

        // Exactly what was sent, handed straight back.
        capturing_signing_session::$answer = $partial;
        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame('signservicefailed', $result->reason);
        $this->assertSame($partial, signed_store::get($fixture->context, $fixture->issueid)->get_content());
    }

    /**
     * A good answer still signs, so the check does not refuse the ordinary case.
     */
    public function test_a_real_answer_still_signs(): void {
        $fixture = $this->build_issued_certificate();

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertTrue(signed_pdf::is_signed(
            signed_store::get($fixture->context, $fixture->issueid)->get_content()));
    }
}
