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
 * Client for the external TTE (electronic signature) signing service.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Client for the external TTE (electronic signature) signing service.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_client {

    /** @var int seconds to wait for the service to answer the door. */
    const CONNECT_TIMEOUT = 10;

    /** @var int seconds allowed for a status lookup, which blocks an editing form. */
    const STATUS_TIMEOUT = 10;

    /** @var int seconds allowed for signing when the setting says nothing usable. */
    const DEFAULT_SIGN_TIMEOUT = 50;

    /**
     * @var int the least a single request is ever given, in seconds.
     *
     * A request with no time left is still made rather than skipped: the service may
     * answer at once, and if it does not, the failure is recorded as a signature awaiting
     * its document, which the next attempt collects.
     */
    const MINIMUM_TIMEOUT = 2;

    /** @var float|null when the current signing operation's budget runs out. */
    private static $signdeadline = null;

    /**
     * Sends a PDF to the TTE signing service and returns the signed PDF.
     *
     * @param string $pdfcontent the raw, unsigned PDF bytes
     * @param string $filename the filename to send the PDF as
     * @param array $signerinfo ['nik' => string, 'passphrase' => string,
     *                           'tampilan' => 'visible'|'invisible', 'linkqr' => string (optional),
     *                           'placement' => array (optional, visible signatures only)]
     * @param string|null $documentid set to the id the service reported, when it reported one
     * @return string the signed PDF bytes
     * @throws \moodle_exception if the signing request fails or the response cannot be understood
     */
    public static function sign_pdf(string $pdfcontent, string $filename, array $signerinfo,
            ?string &$documentid = null): string {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        list($apiurl, $username, $password) = self::get_credentials();

        $tmpdir = make_request_directory();
        $tmpfile = $tmpdir . '/' . clean_filename($filename !== '' ? $filename : 'certificate.pdf');
        file_put_contents($tmpfile, $pdfcontent);

        $params = [
            'file' => new \CURLFile($tmpfile, 'application/pdf', basename($tmpfile)),
            'nik' => $signerinfo['nik'] ?? '',
            'passphrase' => $signerinfo['passphrase'] ?? '',
            'tampilan' => $signerinfo['tampilan'] ?? 'invisible',
        ];

        // Only a visible signature carries a QR code, and the service refuses one
        // without a target ("Link QR harus diisi"). An invisible signature has no
        // QR code at all, so the parameter is left out rather than sent empty.
        if (!empty($signerinfo['linkqr'])) {
            $params['linkQR'] = $signerinfo['linkqr'];
        }

        // A visible signature also has to be placed on a page; the service refuses one
        // without it ("Page/Halaman/Tag Koordinat harus ditentukan"). An invisible
        // signature is not drawn anywhere, so it carries no placement at all.
        if (!empty($signerinfo['placement'])) {
            $params = array_merge($params, $signerinfo['placement']);
        }

        // Documented as one of the main parameters. Sent whenever it has been decided
        // on - which is for visible signatures - even when the designer left it blank,
        // because a parameter that is present and empty is not the same to the service
        // as one that never arrived.
        if (isset($signerinfo['text'])) {
            $params['text'] = $signerinfo['text'];
        }

        // static::, not self::, here and at the three calls below. The suite cannot drive
        // a 500, a 401 or a timeout through \curl::mock_response(), which answers every
        // mocked request with HTTP 200 and so can only ever exercise the success path.
        // send() is the seam a test subclass replaces to answer with a real status; self::
        // would not late-static-bind to it, and the tests built on it would be exercising
        // the real transport while believing otherwise.
        // Signing and collecting the document share one budget; see start_sign_budget().
        self::start_sign_budget();

        list($response, $httpcode, $contenttype, $headers) = static::send($username, $password,
            self::remaining_sign_budget(), 'post', rtrim($apiurl, '/') . '/api/sign/pdf', $params);

        if ($httpcode < 200 || $httpcode >= 300) {
            throw static::failure_for(api_error::from_response($httpcode, $response), $signerinfo);
        }

        // The service either hands the signed PDF straight back, or answers with an
        // id_dokumen header and keeps the file for a separate download call. Either way
        // the id is reported back to the caller, which writes it into the signature log.
        $documentid = self::find_document_id($headers);
        if ($documentid !== null && !signed_pdf::is_signed($response)) {
            return static::download_signed_pdf($apiurl, $username, $password, $documentid);
        }

        return static::extract_signed_pdf($response, $contenttype, $httpcode);
    }

    /**
     * Makes one request to the signing service and reports what came back.
     *
     * Every byte this plugin exchanges with BSrE goes through here, and that is the
     * point: it is the one seam a test can stand in for, so the suite can answer a
     * signing request with a 500, a 401 carrying a JSON body, a document, or a timeout
     * without a real signing operation being spent. Moodle's own \curl::mock_response()
     * cannot do it - it hands back whatever body it was given under a hard-coded HTTP
     * 200, so every failure path in this class would be unreachable from a test.
     *
     * The cURL errno check lives in here rather than in the callers because it is part of
     * the same question: either an answer arrived or it did not, and a caller should only
     * ever be handed one that did.
     *
     * @param string $username the api account username
     * @param string $password the api account password
     * @param int $timeout seconds allowed for the whole request
     * @param string $method 'post' or 'get'
     * @param string $url the full url to call
     * @param array $params the POST parameters, if any
     * @return array [body, http status, content type, response headers]
     * @throws transport_exception if the request never completed
     */
    protected static function send(string $username, string $password, int $timeout,
            string $method, string $url, array $params = []): array {
        $curl = self::new_curl($username, $password, $timeout);

        $response = $method === 'post' ? $curl->post($url, $params) : $curl->get($url);

        // A non-zero errno means the request never completed - timeout, DNS
        // failure, connection refused. That is a network problem, not the
        // service turning the credentials down, and callers treat it differently.
        if ($curl->get_errno()) {
            throw new transport_exception($curl->error);
        }

        $info = $curl->get_info();

        return [
            (string) $response,
            (int) ($info['http_code'] ?? 0),
            (string) ($info['content_type'] ?? ''),
            $curl->getResponse(),
        ];
    }

    /**
     * Turns a refusal into the exception that says what kind of refusal it was.
     *
     * The whole point of routing every failure through here is that the decision is made
     * once, from api_error's table, instead of each call site reading the HTTP status and
     * drawing its own conclusion. A service code outranks the status, so a body that says
     * "wrong passphrase" is reported as one whatever status carried it, and a bare 401 is
     * reported with a hedge rather than as a verdict on the site's API account.
     *
     * @param api_error $error what the service answered, reduced to codes
     * @param array $signerinfo the signer info the request was built from, if any
     * @return \moodle_exception ready to throw, never thrown here
     */
    protected static function failure_for(api_error $error, array $signerinfo = []): \moodle_exception {
        switch ($error->get_category()) {
            case api_error::CATEGORY_WRONG_PASSPHRASE:
                return new passphrase_rejected_exception($error);

            case api_error::CATEGORY_ACCOUNT:
                return new service_auth_exception(self::describe_failure($error, $signerinfo), $error);

            case api_error::CATEGORY_SERVICE:
                return new service_failure_exception($error);

            default:
                // Both a recognised non-passphrase refusal and one nobody here recognises.
                // The exception tells them apart by its errorcode; the api_error it carries
                // is what decides whether the official pays an attempt for it.
                return new request_refused_exception($error);
        }
    }

    /**
     * Reads the site's TTE service credentials, refusing to go on without them.
     *
     * @return array [$apiurl, $username, $password]
     * @throws \moodle_exception if the endpoint has not been configured
     * @throws service_auth_exception if either half of the account is missing
     */
    private static function get_credentials(): array {
        $apiurl = trim((string) get_config('customcertelement_tte', 'apiurl'));
        $username = (string) get_config('customcertelement_tte', 'apiusername');
        $password = (string) get_config('customcertelement_tte', 'apipassword');

        if (empty($apiurl)) {
            throw new \moodle_exception('signfailed', 'customcertelement_tte', '',
                get_string('apiurl', 'customcertelement_tte') . ' is not configured');
        }

        // Basic Auth with a blank half looks exactly like wrong credentials once the
        // service answers, so name the missing setting rather than let it become a 401.
        if ($username === '' || $password === '') {
            throw new service_auth_exception(get_string('apicredentialsmissing', 'customcertelement_tte'));
        }

        return [$apiurl, $username, $password];
    }

    /**
     * Builds a cURL handle authenticated as this site's TTE service account.
     *
     * The endpoint is a site-admin-only setting, not a user-supplied URL, so the cURL
     * security blocklist is waived - it would otherwise reject the internal addresses
     * these signing services are normally hosted on.
     *
     * @param string $username the api account username
     * @param string $password the api account password
     * @param int $timeout seconds to allow for the whole request
     * @return \curl
     */
    private static function new_curl(string $username, string $password, int $timeout): \curl {
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setopt([
            'CURLOPT_USERPWD' => $username . ':' . $password,
            // Moodle caps only the connection, never the request itself, so a service
            // that answers the door and then stalls would hold this open until PHP gives
            // up - with a learner waiting on the far end of it.
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_CONNECTTIMEOUT' => self::CONNECT_TIMEOUT,
            // Moodle leaves peer verification off by default. Every request here carries
            // the signing passphrase, so an unverified peer means anyone who can answer
            // for that address collects it - encryption without identity is no defence.
            'CURLOPT_SSL_VERIFYPEER' => self::verifies_tls() ? 1 : 0,
        ]);

        return $curl;
    }

    /**
     * Starts the budget one signing operation has to finish in.
     *
     * Signing and collecting the document are two requests to the service, and each used
     * to be given the whole timeout. Fifty seconds of signing plus fifty of downloading is
     * a hundred, and the reverse proxy in front of this site gives up at sixty: the
     * official's browser was handed a 504 for a signature that had been applied, which
     * reads as a failure and invites them to spend another one.
     *
     * So the pair share a budget. Whatever the signing request did not use is what is left
     * for the download, never more.
     *
     * @return void
     */
    private static function start_sign_budget(): void {
        self::$signdeadline = microtime(true) + self::get_sign_timeout();
    }

    /**
     * How many seconds the current operation has left, as a timeout for one request.
     *
     * Never zero: a timeout of zero means wait for ever, which is the thing being avoided.
     * A download given one second will usually fail, and failing is the right answer at
     * that point - the signature was applied and signature_log records it as awaiting its
     * document, so the next attempt collects it instead of signing again.
     *
     * @return int seconds
     */
    private static function remaining_sign_budget(): int {
        if (self::$signdeadline === null) {
            return self::get_sign_timeout();
        }

        // Rounded up, not down: the first request of an operation asks a fraction of a
        // millisecond after the budget was started, and rounding down would quietly give
        // it one second less than the site configured.
        return max(self::MINIMUM_TIMEOUT, (int) ceil(self::$signdeadline - microtime(true)));
    }

    /**
     * How long to let a signing request run before giving up on it.
     *
     * @return int seconds
     */
    private static function get_sign_timeout(): int {
        $configured = (int) get_config('customcertelement_tte', 'signtimeout');

        // Zero would mean waiting for ever, which is the problem being avoided here.
        return $configured >= 5 ? $configured : self::DEFAULT_SIGN_TIMEOUT;
    }

    /**
     * Whether the signing service has to prove who it is.
     *
     * @return bool
     */
    private static function verifies_tls(): bool {
        $setting = get_config('customcertelement_tte', 'verifytls');

        // Unset means this site upgraded before the setting existed. Verifying is the
        // safe reading of silence, and it costs nothing on a plain HTTP endpoint.
        return $setting === false || (bool) $setting;
    }

    /**
     * Asks the service whether a NIK has a usable electronic certificate.
     *
     * Three outcomes, and the difference matters: the NIK is known, the service says
     * it has never heard of it, or nothing could be established at all. Only the
     * middle one is evidence about the NIK - a refused account or an unreachable
     * server says nothing, and callers must not read it as "not registered".
     *
     * @param string $nik the NIK to look up
     * @return bool|null true if registered, false if the service denies it, null if unknown
     */
    public static function user_is_registered(string $nik): ?bool {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $nik = trim($nik);
        if ($nik === '') {
            return null;
        }

        try {
            list($apiurl, $username, $password) = self::get_credentials();
        } catch (\moodle_exception $e) {
            // Nothing was asked, so nothing is known.
            return null;
        }

        // Short, because this one runs while somebody is waiting on an editing form.
        $curl = self::new_curl($username, $password, self::STATUS_TIMEOUT);
        $curl->get(rtrim($apiurl, '/') . '/api/user/status/' . rawurlencode($nik));

        if ($curl->get_errno()) {
            return null;
        }

        $httpcode = (int) ($curl->get_info()['http_code'] ?? 0);

        if ($httpcode >= 200 && $httpcode < 300) {
            return true;
        }

        return $httpcode === 404 ? false : null;
    }

    /**
     * Finds the signed document's id among the response headers, if there is one.
     *
     * @param array $headers the response headers, as curl::getResponse() returns them
     * @return string|null the document id, or null when the response carried none
     */
    private static function find_document_id(array $headers): ?string {
        foreach ($headers as $name => $value) {
            if (strcasecmp(trim((string) $name), 'id_dokumen') !== 0) {
                continue;
            }

            $value = trim((string) (is_array($value) ? reset($value) : $value));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Fetches a document the service is holding, named by its id alone.
     *
     * The way back from a signature that was applied and never arrived. The operation has
     * already been spent and the service is holding the result, so this asks for that
     * result and nothing else - no document is sent, no passphrase is involved, and no
     * new signature can come of it.
     *
     * @param string $documentid the id the signing response reported
     * @return string the signed PDF bytes
     * @throws transport_exception if the service could not be reached
     * @throws \moodle_exception if the download was refused or is not a signed document
     */
    public static function fetch_signed_pdf(string $documentid): string {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        list($apiurl, $username, $password) = self::get_credentials();

        // A fresh budget: this is a request of its own, made long after the signature was
        // applied, and it has the whole of the allowance to collect one document.
        self::start_sign_budget();

        return static::download_signed_pdf($apiurl, $username, $password, $documentid);
    }

    /**
     * Fetches a signed PDF the service kept back behind a document id.
     *
     * @param string $apiurl the service base url
     * @param string $username the api account username
     * @param string $password the api account password
     * @param string $documentid the id the signing response reported
     * @return string the signed PDF bytes
     * @throws transport_exception if the service could not be reached
     * @throws \moodle_exception if the download was refused or is not a PDF
     */
    protected static function download_signed_pdf(string $apiurl, string $username, string $password,
            string $documentid): string {
        list($response, $httpcode, $contenttype) = static::send($username, $password,
            self::remaining_sign_budget(), 'get',
            rtrim($apiurl, '/') . '/api/sign/download/' . rawurlencode($documentid));

        if ($httpcode < 200 || $httpcode >= 300) {
            // Same table as the signing call, deliberately. A download that is refused
            // after the signature was already applied is a service problem far more often
            // than a credential one, but it is not this method's place to decide that -
            // the codes say what happened, and the one mapping says what that means.
            throw static::failure_for(api_error::from_response($httpcode, $response));
        }

        return static::extract_signed_pdf($response, $contenttype, $httpcode);
    }

    /**
     * Checks a NIK and passphrase by signing a throwaway one-page PDF with them.
     *
     * The TTE service has no dedicated credential-check endpoint, so a real but
     * meaningless signing request is the only way to find out whether a
     * passphrase works before certificates start depending on it.
     *
     * What comes back out of here is whatever sign_pdf() decided this was, unchanged.
     * It used to be flattened: everything that was not the network or this site's own
     * account became "wrong passphrase", so a sick service, an unregistered NIK and a
     * genuinely mistyped passphrase all told the official the same untrue thing and all
     * cost them one of five attempts. The caller now gets the real kind and decides for
     * itself what to say and what to charge.
     *
     * @param string $nik the signer's NIK
     * @param string $passphrase the passphrase to check
     * @throws transport_exception if the service could not be reached
     * @throws service_auth_exception if the service refused this site's API account
     * @throws service_failure_exception if the service is unwell or answered with nonsense
     * @throws request_refused_exception if the service refused for some other reason
     * @throws passphrase_rejected_exception if the service actually said the passphrase is wrong
     */
    public static function verify_passphrase(string $nik, string $passphrase): void {
        global $CFG;

        require_once($CFG->libdir . '/pdflib.php');

        $pdf = new \pdf();
        $pdf->SetPrintHeader(false);
        $pdf->SetPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 12);
        $pdf->Write(0, 'TTE passphrase verification');

        // Nothing is caught here on purpose. Every failure sign_pdf() can raise already
        // says what kind it is and carries the codes it was decided from, and the one
        // thing this method must never do is improve on that.
        static::sign_pdf($pdf->Output('', 'S'), 'verify.pdf', [
            'nik' => $nik,
            'passphrase' => $passphrase,
            'tampilan' => 'invisible',
        ]);
    }

    /**
     * Describes a failed request without handing anyone the secrets it carried.
     *
     * Only the codes, for everyone, administrators included. The body of the answer is
     * written by another system and is echoed back from a request that carried the
     * signing passphrase, so it is never put into a message: a message is shown, copied
     * into a ticket, and written to a row, and each of those is somewhere a passphrase
     * must never reach. Striking the known secrets out of it was the old approach and it
     * only works against the secrets this side happens to know it sent. The codes are
     * validated digits, which cannot carry one at all.
     *
     * @param api_error $error what the service answered, reduced to codes
     * @param array $signerinfo the signer info the request was built from, if any
     * @return string a message safe to put in front of whoever is looking
     */
    private static function describe_failure(api_error $error, array $signerinfo = []): string {
        return $error->describe_codes() . self::describe_placement($signerinfo);
    }

    /**
     * Summarises the placement values that were sent, for error messages.
     *
     * The service says a placement is invalid without saying what it received, so
     * the numbers have to be reported from this side to be of any use. Carries no
     * NIK and no passphrase on purpose: these messages are shown to whoever is
     * downloading the certificate.
     *
     * @param array $signerinfo the signer info the request was built from
     * @return string a bracketed summary, or an empty string when nothing was placed
     */
    private static function describe_placement(array $signerinfo): string {
        if (empty($signerinfo['placement'])) {
            return '';
        }

        $parts = [];
        foreach ($signerinfo['placement'] as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        return ' [sent: tampilan=' . ($signerinfo['tampilan'] ?? '') . ', ' . implode(', ', $parts) . ']';
    }

    /**
     * Pulls the signed PDF bytes out of a TTE service response, whether the
     * service responds with the raw PDF or a JSON payload wrapping it.
     *
     * The bytes decide, never the Content-Type. This used to return the body whole on the
     * strength of the header alone, so an empty body, a truncated download or a proxy's
     * error page served as application/pdf was accepted as the signed certificate - and
     * then stored over the document the previous official had signed, with a row saying
     * signed written beside it. signed_pdf says what a document has to look like; what is
     * refused here reaches the caller as a service failure, which costs the official
     * nothing and leaves the stored document alone.
     *
     * @param string $response the raw HTTP response body
     * @param string $contenttype the Content-Type header of the response
     * @param int $httpcode the status that carried this body, for the failure record
     * @return string the signed PDF bytes
     * @throws service_failure_exception if the response format is not recognised
     */
    protected static function extract_signed_pdf(string $response, string $contenttype, int $httpcode): string {
        if (signed_pdf::is_signed($response)) {
            return $response;
        }

        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            foreach (['data', 'file', 'result', 'pdf'] as $key) {
                if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                    $binary = base64_decode($decoded[$key], true);
                    if ($binary !== false && signed_pdf::is_signed($binary)) {
                        return $binary;
                    }
                }
            }
        }

        // A success status carrying something that is not a document is the service
        // misbehaving, not the signer: whatever is wrong, no passphrase would have
        // fixed it, so this must never cost an official one of their five attempts.
        // The body may still have carried a code; it is read for the record, because a
        // code arriving on a 200 is exactly the sort of thing worth seeing in the log.
        throw new service_failure_exception(api_error::service_failure($httpcode, $response));
    }
}
