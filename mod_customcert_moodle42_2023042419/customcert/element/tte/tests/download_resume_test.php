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
 * Tests that a signature whose document did not arrive is fetched, never signed again.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/capturing_signing_session.php');
require_once(__DIR__ . '/fixtures/builds_issued_certificates.php');

/**
 * Tests that a signature whose document did not arrive is fetched, never signed again.
 *
 * The service can answer a signing request with an id instead of a document and keep the
 * file for a second call. When that second call failed, the attempt was recorded as a
 * plain failure and the id was thrown away - so the next attempt started from the
 * beginning, spent another operation, and put a second signature by the same official on
 * a certificate that already carried theirs.
 *
 * The id is written down first now, under a status of its own, and what follows is a
 * download. Each test here asks the same thing: was a second signature asked for.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_session
 * @covers     \customcertelement_tte\signature_log
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class download_resume_test extends advanced_testcase {

    use builds_issued_certificates;

    /** @var string the passphrase these tests type; it must never land anywhere. */
    const PASSPHRASE = 'RAHASIA123';

    /**
     * Signs as the first official with the download failing after the service signed.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @return stdClass the signing result
     */
    protected function sign_with_a_failed_download(stdClass $fixture): stdClass {
        capturing_signing_session::$documentid = 'DOC-HELD-1';
        capturing_signing_session::$throw = new service_failure_exception(
            api_error::service_failure(500, ''));

        return capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
    }

    /**
     * Returns the signature rows of an issue, newest first.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @return stdClass[]
     */
    protected function rows(stdClass $fixture): array {
        return array_values(signature_log::get_for_issue($fixture->issueid));
    }

    /**
     * A signature the service applied is recorded with its id, not as a failure.
     */
    public function test_a_signature_whose_document_did_not_arrive_keeps_its_id(): void {
        $fixture = $this->build_issued_certificate();

        $result = $this->sign_with_a_failed_download($fixture);

        $this->assertFalse($result->signed);
        $this->assertSame(signing_session::REASON_AWAITING_DOWNLOAD, $result->reason);

        $rows = $this->rows($fixture);
        $this->assertCount(1, $rows);
        $this->assertSame(signature_log::STATUS_AWAITING_DOWNLOAD, $rows[0]->status);
        $this->assertSame('DOC-HELD-1', $rows[0]->documentid);

        // Nothing to serve yet, and nothing that claims the certificate is signed.
        $this->assertNull(signed_store::get($fixture->context, $fixture->issueid));
        $this->assertSame([], signing_progress::signed_elementids($fixture->issueid));
    }

    /**
     * The next attempt downloads that document and does not ask for a signature.
     *
     * This is the whole point: one operation, one signature, however many times the
     * official comes back to it.
     */
    public function test_the_next_attempt_only_downloads(): void {
        $fixture = $this->build_issued_certificate();
        $this->sign_with_a_failed_download($fixture);

        capturing_signing_session::$throw = null;
        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertCount(1, capturing_signing_session::$calls,
            'the certificate was sent to be signed a second time');
        $this->assertSame(['DOC-HELD-1'], capturing_signing_session::$downloads);

        // One row, flipped to signed, still carrying the id it was signed under.
        $rows = $this->rows($fixture);
        $this->assertCount(1, $rows);
        $this->assertSame(signature_log::STATUS_SIGNED, $rows[0]->status);
        $this->assertSame('DOC-HELD-1', $rows[0]->documentid);
        $this->assertNotNull(signed_store::get($fixture->context, $fixture->issueid));
    }

    /**
     * A download that fails again changes nothing and still asks for no signature.
     */
    public function test_a_download_that_fails_again_leaves_the_row_alone(): void {
        $fixture = $this->build_issued_certificate();
        $this->sign_with_a_failed_download($fixture);

        capturing_signing_session::$throw = null;
        capturing_signing_session::$downloadthrow = new transport_exception('no route to host');

        // transport_exception reports itself to debugging, which is how an administrator
        // finds a service that cannot be reached. Building one in a test is not that.
        $this->assertDebuggingCalled();

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame(signing_session::REASON_AWAITING_DOWNLOAD, $result->reason);
        $this->assertCount(1, capturing_signing_session::$calls);

        $rows = $this->rows($fixture);
        $this->assertCount(1, $rows, 'a second row was written for one signature');
        $this->assertSame(signature_log::STATUS_AWAITING_DOWNLOAD, $rows[0]->status);
    }

    /**
     * A download that hands back rubbish is refused and stores nothing.
     */
    public function test_a_download_that_is_not_a_document_is_refused(): void {
        $fixture = $this->build_issued_certificate();
        $this->sign_with_a_failed_download($fixture);

        capturing_signing_session::$throw = null;
        capturing_signing_session::$downloadanswer = '';
        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertNull(signed_store::get($fixture->context, $fixture->issueid));
        $this->assertSame(signature_log::STATUS_AWAITING_DOWNLOAD, $this->rows($fixture)[0]->status);
    }

    /**
     * The certificate cannot be deleted while a signature of it waits at the service.
     *
     * The operation was spent and the row is the only record of the id that can still
     * fetch the document. A bin icon that took it would take that with it.
     */
    public function test_an_issue_waiting_for_its_document_cannot_be_deleted(): void {
        $fixture = $this->build_issued_certificate();
        $this->sign_with_a_failed_download($fixture);

        $this->assertTrue(\mod_customcert\certificate::issue_is_signed($fixture->issueid,
            $fixture->context));
    }

    /**
     * The second official still signs normally once the first one's document is in.
     */
    public function test_the_chain_carries_on_after_a_recovered_signature(): void {
        $fixture = $this->build_issued_certificate();
        $this->sign_with_a_failed_download($fixture);

        capturing_signing_session::$throw = null;
        capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        capturing_signing_session::$documentid = null;
        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertTrue($result->complete);
        $this->assertCount(2, capturing_signing_session::$calls);
    }
}
