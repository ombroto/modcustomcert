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
 * Tests that signing and collecting the document share one timeout budget.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;

require_once(__DIR__ . '/api_failure_test.php');

/**
 * Tests that signing and collecting the document share one timeout budget.
 *
 * Each request used to be given the whole timeout. Fifty seconds of signing plus fifty of
 * downloading is a hundred, and the reverse proxy in front of this site gives up at sixty:
 * the official's browser was handed a 504 for a signature that had been applied, which
 * reads as a failure and invites them to spend another operation on a certificate that
 * already carries one.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\api_client
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signing_budget_test extends advanced_testcase {

    /**
     * Prepares a site with credentials and a short budget.
     *
     * @param int $timeout the budget to configure, in seconds
     */
    protected function configure(int $timeout): void {
        $this->resetAfterTest();
        answering_api_client::reset();

        set_config('apiurl', 'https://example.invalid', 'customcertelement_tte');
        set_config('apiusername', 'user', 'customcertelement_tte');
        set_config('apipassword', 'secret', 'customcertelement_tte');
        set_config('signtimeout', $timeout, 'customcertelement_tte');
    }

    /**
     * Returns a document that passes the checks a real answer passes.
     *
     * @param int $signatures how many signatures it carries
     * @return string
     */
    protected function document(int $signatures = 1): string {
        return "%PDF-1.4\n" . str_repeat("/ByteRange [0 1 2 3]\n", $signatures)
            . str_repeat("% padding\n", 128) . "%%EOF\n";
    }

    /**
     * The timeout each request was given, in the order they were made.
     *
     * @return int[]
     */
    protected function timeouts(): array {
        return array_map(fn($call) => (int) $call[4], answering_api_client::$calls);
    }

    /**
     * A signing request alone is given the whole budget.
     */
    public function test_a_signing_request_is_given_the_whole_budget(): void {
        $this->configure(30);
        answering_api_client::will_answer($this->document());

        answering_api_client::sign_pdf('%PDF-1.4 base', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'x', 'tampilan' => 'invisible']);

        $this->assertSame([30], $this->timeouts());
    }

    /**
     * The download is given what the signing request left, never the budget again.
     */
    public function test_the_download_is_given_only_what_is_left(): void {
        $this->configure(8);

        // Nothing but an id comes back, so the document has to be collected.
        answering_api_client::will_answer('{"status":"ok"}', 200, 'application/json',
            ['id_dokumen' => 'DOC-1']);
        answering_api_client::will_answer($this->document());

        // The signing request takes time, as a real one does.
        answering_api_client::$delay = 2.0;

        answering_api_client::sign_pdf('%PDF-1.4 base', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'x', 'tampilan' => 'invisible']);

        $timeouts = $this->timeouts();
        $this->assertCount(2, $timeouts, 'the document was not collected');
        $this->assertSame(8, $timeouts[0]);

        // Whatever is left of the eight seconds after two of them went on signing, and
        // under no reading the whole eight again.
        $this->assertLessThan($timeouts[0], $timeouts[1]);
        $this->assertLessThanOrEqual(6, $timeouts[1]);
        $this->assertGreaterThanOrEqual(api_client::MINIMUM_TIMEOUT, $timeouts[1]);
    }

    /**
     * A budget already spent still makes the request, with the floor.
     *
     * Skipping it would throw away the one chance of collecting a document the service
     * has already signed. If it does fail, the signature is recorded as awaiting its
     * document and the next attempt collects it rather than signing again.
     */
    public function test_a_spent_budget_still_asks_for_the_document(): void {
        $this->configure(5);

        answering_api_client::will_answer('{"status":"ok"}', 200, 'application/json',
            ['id_dokumen' => 'DOC-1']);
        answering_api_client::will_answer($this->document());

        // Longer than the whole budget.
        answering_api_client::$delay = 5.5;

        answering_api_client::sign_pdf('%PDF-1.4 base', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'x', 'tampilan' => 'invisible']);

        $timeouts = $this->timeouts();
        $this->assertCount(2, $timeouts);
        $this->assertSame(api_client::MINIMUM_TIMEOUT, $timeouts[1]);
    }

    /**
     * Collecting a document on its own later gets a budget of its own.
     */
    public function test_a_later_collection_gets_its_own_budget(): void {
        $this->configure(20);
        answering_api_client::will_answer($this->document());

        answering_api_client::fetch_signed_pdf('DOC-HELD-1');

        $this->assertSame([20], $this->timeouts());
    }

}
