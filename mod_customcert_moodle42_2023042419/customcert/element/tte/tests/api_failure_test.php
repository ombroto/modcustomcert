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
 * Tests that each kind of service failure is told apart from the others.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * An api_client whose transport answers whatever a test told it to.
 *
 * Replaces send(), the one method that touches the network. Every request this plugin
 * makes to BSrE is a real signing operation against a real national signing service, so
 * no test in this file may be allowed to make one - and Moodle's own
 * \curl::mock_response() cannot stand in here, because it answers every mocked request
 * with a hard-coded HTTP 200 and the whole subject of this file is what happens when the
 * status is something else.
 *
 * What was sent is kept, so a test can show the passphrase did travel - a test that
 * asserts a passphrase was not stored proves nothing unless one was there to store.
 */
class answering_api_client extends api_client {

    /** @var array the queued answers, each [body, httpcode, contenttype, headers]. */
    public static $answers = [];

    /** @var \Throwable|null thrown instead of answering, for a transport failure. */
    public static $throw = null;

    /** @var array every call made, as [username, method, url, params, timeout]. */
    public static $calls = [];

    /**
     * @var float how long each answer pretends to take, in seconds.
     *
     * For the budget the signing request and the download share: a download handed the
     * whole timeout again can run the pair past the reverse proxy's sixty seconds, and
     * the only way to see that the second request is given what the first left is to have
     * the first take some time.
     */
    public static $delay = 0.0;

    /**
     * Clears the queue between tests.
     */
    public static function reset(): void {
        self::$answers = [];
        self::$throw = null;
        self::$calls = [];
        self::$delay = 0.0;
    }

    /**
     * Queues one answer.
     *
     * @param string $body the response body
     * @param int $httpcode the status to answer with
     * @param string $contenttype the content type to answer with
     * @param array $headers the response headers
     */
    public static function will_answer(string $body, int $httpcode = 200,
            string $contenttype = 'application/pdf', array $headers = []): void {
        self::$answers[] = [$body, $httpcode, $contenttype, $headers];
    }

    /**
     * Answers from the queue instead of calling the service.
     *
     * @param string $username the api account username
     * @param string $password the api account password
     * @param int $timeout seconds allowed for the whole request
     * @param string $method 'post' or 'get'
     * @param string $url the full url to call
     * @param array $params the POST parameters, if any
     * @return array [body, http status, content type, response headers]
     */
    protected static function send(string $username, string $password, int $timeout,
            string $method, string $url, array $params = []): array {
        self::$calls[] = [$username, $method, $url, $params, $timeout];

        if (self::$delay > 0) {
            usleep((int) round(self::$delay * 1000000));
        }

        if (self::$throw !== null) {
            throw self::$throw;
        }

        if (!self::$answers) {
            throw new \coding_exception('the test queued no answer for ' . $url);
        }

        return array_shift(self::$answers);
    }
}

/**
 * Tests that each kind of service failure is told apart from the others.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\api_error
 * @covers     \customcertelement_tte\api_client
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_failure_test extends advanced_testcase {

    /** @var string the passphrase every test in here sends. */
    const PASSPHRASE = 'RAHASIA-123-abc';

    /** @var array a complete signer_info payload. */
    const SIGNER = [
        'nik' => '3175000000000001',
        'passphrase' => self::PASSPHRASE,
        'tampilan' => 'invisible',
    ];

    /**
     * Gives the site a service account and an empty answer queue.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->resetAfterTest();
        answering_api_client::reset();

        set_config('apiurl', 'http://tte.example.com', 'customcertelement_tte');
        set_config('apiusername', 'siteaccount', 'customcertelement_tte');
        set_config('apipassword', 'sitesecret', 'customcertelement_tte');
    }

    /**
     * Code 2031 is the one refusal the official may be told is their passphrase.
     *
     * The status alongside it is a 400, which on its own would say nothing about the
     * passphrase at all: the code is what decides, and this is the test that holds it
     * to that.
     */
    public function test_code_2031_is_a_wrong_passphrase(): void {
        answering_api_client::will_answer(
            json_encode(['error' => 'Passphrase salah', 'status_code' => 2031]), 400,
            'application/json');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a refused passphrase should have been raised');
        } catch (passphrase_rejected_exception $e) {
            $this->assertSame(400, $e->get_httpcode());
            $this->assertSame('2031', $e->get_apicode());
            $this->assertTrue($e->get_api_error()->costs_an_attempt());
            $this->assertTrue($e->get_api_error()->blames_the_passphrase());
        }
    }

    /**
     * The same code as a string of digits is read the same way.
     *
     * Observed in the wild both ways round, and a plugin that recognised only one of
     * them would silently fall back to "we do not know what this is" for the other -
     * which reads to the official as a different problem entirely.
     */
    public function test_code_2031_as_a_string_is_a_wrong_passphrase(): void {
        answering_api_client::will_answer(
            json_encode(['error' => 'Passphrase salah', 'status_code' => '2031']), 400,
            'application/json');

        $this->expectException(passphrase_rejected_exception::class);
        answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
    }

    /**
     * Code 2031 is believed whatever status carried it.
     *
     * The service has been seen answering with statuses that do not match what the body
     * says, so the code outranks the status. Here that means a 200 body saying 2031 is
     * still a refused passphrase rather than a successful signature.
     */
    public function test_code_2031_outranks_the_http_status(): void {
        answering_api_client::will_answer(
            json_encode(['error' => 'Passphrase salah', 'status_code' => 2031]), 500,
            'application/json');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a refused passphrase should have been raised');
        } catch (passphrase_rejected_exception $e) {
            $this->assertSame(500, $e->get_httpcode());
            $this->assertSame('2031', $e->get_apicode());
        }
    }

    /**
     * Code 2011 is recorded but never blamed on the passphrase.
     *
     * Still a guess at the time of writing, which is exactly why it must not cost the
     * official an attempt: if it does mean the signer is not registered, telling them to
     * retype their passphrase would spend their five tries on something only an
     * administrator can fix.
     */
    public function test_code_2011_is_refused_without_costing_an_attempt(): void {
        answering_api_client::will_answer(
            json_encode(['error' => 'Penandatangan tidak terdaftar', 'status_code' => 2011]), 400,
            'application/json');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a refusal should have been raised');
        } catch (request_refused_exception $e) {
            $this->assertSame('signrequestrefused', $e->errorcode);
            $this->assertSame('2011', $e->get_apicode());
            $this->assertFalse($e->get_api_error()->costs_an_attempt());
            $this->assertFalse($e->get_api_error()->blames_the_passphrase());
        }
    }

    /**
     * A 500 is the service's problem and costs the official nothing.
     */
    public function test_http_500_is_a_service_failure(): void {
        answering_api_client::will_answer('Internal Server Error', 500, 'text/html');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a service failure should have been raised');
        } catch (service_failure_exception $e) {
            $this->assertSame('signservicefailed', $e->errorcode);
            $this->assertSame(500, $e->get_httpcode());
            $this->assertNull($e->get_apicode());
            $this->assertFalse($e->get_api_error()->costs_an_attempt());
        }
    }

    /**
     * A bare 401 is reported as the site's account, and costs the official nothing.
     */
    public function test_http_401_without_a_code_is_an_account_problem(): void {
        answering_api_client::will_answer('Unauthorized', 401, 'text/plain');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('an account failure should have been raised');
        } catch (service_auth_exception $e) {
            $this->assertSame('signauthfailed', $e->errorcode);
            $this->assertSame(401, $e->get_httpcode());
            $this->assertFalse($e->get_api_error()->costs_an_attempt());
        }
    }

    /**
     * A 403 is read the same way as a 401.
     */
    public function test_http_403_without_a_code_is_an_account_problem(): void {
        answering_api_client::will_answer('Forbidden', 403, 'text/plain');

        $this->expectException(service_auth_exception::class);
        answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
    }

    /**
     * A 401 carrying a code is judged by the code, not by the status.
     *
     * The published guidance has used 401 for "the signer's certificate has not been
     * issued", which is not a statement about this site's API account at all. Where the
     * body says what happened, the body wins.
     */
    public function test_http_401_with_a_json_code_is_judged_by_the_code(): void {
        answering_api_client::will_answer(
            json_encode(['error' => 'Sertifikat belum diterbitkan', 'status_code' => 2011]), 401,
            'application/json');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a refusal should have been raised');
        } catch (request_refused_exception $e) {
            $this->assertSame(401, $e->get_httpcode());
            $this->assertSame('2011', $e->get_apicode());
            $this->assertFalse($e->get_api_error()->costs_an_attempt());
        }
    }

    /**
     * A code nobody here recognises is recorded and charged, but never explained.
     *
     * Charged because a wrong passphrase cannot be ruled out, and a budget that unknown
     * answers walked past would be no budget. Never explained, because inventing a
     * meaning for a code this plugin has never seen is how "wrong passphrase" came to be
     * shown for outages in the first place.
     */
    public function test_an_unknown_code_is_recorded_and_charged_but_not_explained(): void {
        answering_api_client::will_answer(
            json_encode(['error' => 'Sesuatu terjadi', 'status_code' => 9999]), 400,
            'application/json');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a refusal should have been raised');
        } catch (request_refused_exception $e) {
            $this->assertSame('signrefusedunknown', $e->errorcode);
            $this->assertSame('9999', $e->get_apicode());
            $this->assertSame(api_error::CATEGORY_UNKNOWN, $e->get_api_error()->get_category());
            $this->assertTrue($e->get_api_error()->costs_an_attempt());
            $this->assertFalse($e->get_api_error()->blames_the_passphrase());
        }
    }

    /**
     * A timeout is a transport failure and never a verdict on the passphrase.
     */
    public function test_a_timeout_is_a_transport_failure(): void {
        answering_api_client::$throw = new transport_exception(
            'Operation timed out after 60000 milliseconds');

        // Building one writes a developer line, by design: a service nobody can reach is
        // something the site's own logs should say out loud. Asserted here so the test
        // does not simply absorb it.
        $this->assertDebuggingCalled();

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a transport failure should have been raised');
        } catch (transport_exception $e) {
            // Nothing was heard back, so there is no status and no code to record - and
            // null here is what later tells a reader that apart from a service that
            // answered and refused.
            $this->assertSame('signtransportfailed', $e->errorcode);
        }
    }

    /**
     * A 200 carrying something that is not a document is the service misbehaving.
     *
     * The status says everything went fine and the body says otherwise. Whatever is
     * wrong, no passphrase would have fixed it, so this must not cost an attempt.
     */
    public function test_a_non_pdf_success_is_a_service_failure(): void {
        answering_api_client::will_answer('<html>maintenance</html>', 200, 'text/html');

        try {
            answering_api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf', self::SIGNER);
            $this->fail('a service failure should have been raised');
        } catch (service_failure_exception $e) {
            $this->assertSame(api_error::CATEGORY_SERVICE, $e->get_api_error()->get_category());
            $this->assertFalse($e->get_api_error()->costs_an_attempt());
        }
    }

    /**
     * Returns bytes of the shape the service hands back: a complete, signed PDF.
     *
     * "%PDF-1.4 signed" is neither, and it only ever passed because the response used to
     * be judged by its first four bytes and its Content-Type. The tests that drive a
     * successful answer have to drive a real-shaped one or they are exercising a path the
     * service's answers never take.
     *
     * @param int $signatures how many signatures it carries
     * @return string
     */
    protected function document(int $signatures = 1): string {
        $pdf = "%PDF-1.4\n" . str_repeat("% padding\n", 128);
        for ($i = 0; $i < $signatures; $i++) {
            $pdf .= "/ByteRange [0 1 2 3]\n";
        }

        return $pdf . "%%EOF\n";
    }

    /**
     * A signature that works returns the document and spends nothing.
     */
    public function test_a_successful_signature_returns_the_document(): void {
        answering_api_client::will_answer($this->document(), 200, 'application/pdf');

        $documentid = null;
        $result = answering_api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf', self::SIGNER,
            $documentid);

        $this->assertSame($this->document(), $result);
        $this->assertNull($documentid);
    }

    /**
     * A signature held behind a document id is fetched with a second call.
     */
    public function test_a_document_id_response_is_downloaded(): void {
        answering_api_client::will_answer('{"message":"ok"}', 200, 'application/json',
            ['id_dokumen' => 'DOC-123']);
        answering_api_client::will_answer($this->document(), 200, 'application/pdf');

        $documentid = null;
        $result = answering_api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf', self::SIGNER,
            $documentid);

        $this->assertSame($this->document(), $result);
        $this->assertSame('DOC-123', $documentid);
        $this->assertCount(2, answering_api_client::$calls);
        $this->assertStringContainsString('/api/sign/download/DOC-123',
            answering_api_client::$calls[1][2]);
    }

    /**
     * A verification the service accepts raises nothing.
     */
    public function test_a_successful_verification_is_quiet(): void {
        answering_api_client::will_answer($this->document(), 200, 'application/pdf');

        answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);

        $this->assertCount(1, answering_api_client::$calls);
    }

    /**
     * A reply that quotes the passphrase back leaves none of it in the exception.
     *
     * The failure this whole design is built around. BSrE's failure body is a sentence
     * written by another system, echoed back from a request that carried the passphrase,
     * and the old code put that sentence into the exception message - where it was shown
     * on screen, copied into tickets and written to rows. Nothing but validated digits
     * comes out of here now, so the sentence has nowhere to go.
     */
    public function test_a_reply_that_echoes_the_passphrase_leaks_none_of_it(): void {
        answering_api_client::will_answer(json_encode([
            'error' => 'Passphrase "' . self::PASSPHRASE . '" tidak dikenali untuk NIK ini',
            'status_code' => 2031,
        ]), 400, 'application/json');

        try {
            answering_api_client::verify_passphrase('3175000000000001', self::PASSPHRASE);
            $this->fail('a refused passphrase should have been raised');
        } catch (passphrase_rejected_exception $e) {
            // The passphrase really was sent, so there was something to leak.
            $this->assertSame(self::PASSPHRASE,
                answering_api_client::$calls[0][3]['passphrase']);

            $this->assertStringNotContainsString(self::PASSPHRASE, $e->getMessage());
            $this->assertStringNotContainsString(self::PASSPHRASE, $e->errorcode);
            $this->assertStringNotContainsString(self::PASSPHRASE, (string) $e->debuginfo);
            $this->assertStringNotContainsString(self::PASSPHRASE,
                $e->get_api_error()->to_stored_reason());
            $this->assertStringNotContainsString(self::PASSPHRASE,
                $e->get_api_error()->describe_codes());
            $this->assertStringNotContainsString(self::PASSPHRASE,
                var_export($e->get_api_error(), true));
        }
    }

    /**
     * A body that is not the documented shape yields no code at all.
     *
     * Rather than a code made up from whatever the body happened to contain. The column
     * these end up in is read by an administrator deciding what to tell BSrE, and a value
     * in it has to have come from BSrE.
     */
    public function test_a_body_without_a_usable_code_yields_none(): void {
        $bodies = [
            'not json at all',
            json_encode(['error' => 'no code here']),
            json_encode(['status_code' => 'two thousand']),
            json_encode(['status_code' => '2031; DROP TABLE']),
            json_encode(['status_code' => ['2031']]),
            json_encode(['status_code' => 123456789]),
        ];

        foreach ($bodies as $body) {
            $error = api_error::from_response(400, $body);
            $this->assertNull($error->get_apicode(), 'body: ' . $body);
            $this->assertSame(api_error::CATEGORY_UNKNOWN, $error->get_category());
        }
    }

    /**
     * Everything a failure is stored or shown as is short and free of the service's words.
     */
    public function test_stored_and_shown_failures_carry_only_codes(): void {
        $error = api_error::from_response(400,
            json_encode(['error' => 'something very long indeed', 'status_code' => 2031]));

        $this->assertSame('HTTP 400, kode 2031', $error->describe_codes());
        $this->assertSame('wrongpassphrase:HTTP 400, kode 2031', $error->to_stored_reason());
        $this->assertStringNotContainsString('something very long', $error->get_message());

        // The stored form has to fit the columns that hold it, with room to spare.
        $this->assertLessThanOrEqual(255, strlen($error->to_stored_reason()));
        $this->assertLessThanOrEqual(8, strlen((string) $error->get_apicode()));
    }
}
