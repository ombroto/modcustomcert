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
    const DEFAULT_SIGN_TIMEOUT = 60;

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

        $curl = self::new_curl($username, $password, self::get_sign_timeout());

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

        $response = $curl->post(rtrim($apiurl, '/') . '/api/sign/pdf', $params);

        // A non-zero errno means the request never completed - timeout, DNS
        // failure, connection refused. That is a network problem, not the
        // service turning the credentials down, and callers treat it differently.
        if ($curl->get_errno()) {
            throw new transport_exception($curl->error);
        }

        $info = $curl->get_info();
        $httpcode = (int) ($info['http_code'] ?? 0);

        // 401/403 is the service turning down this site's own API account. That is
        // decided before it ever reads the signer's passphrase out of the request body,
        // so it must not be reported - or counted - as a bad passphrase.
        if ($httpcode === 401 || $httpcode === 403) {
            throw new service_auth_exception(self::describe_failure($httpcode, $response, $signerinfo));
        }

        if ($httpcode < 200 || $httpcode >= 300) {
            throw new \moodle_exception('signfailed', 'customcertelement_tte', '',
                self::describe_failure($httpcode, $response, $signerinfo));
        }

        // The service either hands the signed PDF straight back, or answers with an
        // id_dokumen header and keeps the file for a separate download call. Either way
        // the id is reported back to the caller, which writes it into the signature log.
        $documentid = self::find_document_id($curl->getResponse());
        if ($documentid !== null && strpos($response, '%PDF') !== 0) {
            return self::download_signed_pdf($apiurl, $username, $password, $documentid);
        }

        return self::extract_signed_pdf($response, $info['content_type'] ?? '');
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
    private static function download_signed_pdf(string $apiurl, string $username, string $password,
            string $documentid): string {
        $curl = self::new_curl($username, $password, self::get_sign_timeout());

        $response = $curl->get(rtrim($apiurl, '/') . '/api/sign/download/' . rawurlencode($documentid));

        if ($curl->get_errno()) {
            throw new transport_exception($curl->error);
        }

        $info = $curl->get_info();
        $httpcode = (int) ($info['http_code'] ?? 0);
        if ($httpcode < 200 || $httpcode >= 300) {
            throw new \moodle_exception('signfailed', 'customcertelement_tte', '',
                self::describe_failure($httpcode, $response) . " (document $documentid)");
        }

        return self::extract_signed_pdf($response, $info['content_type'] ?? '');
    }

    /**
     * Checks a NIK and passphrase by signing a throwaway one-page PDF with them.
     *
     * The TTE service has no dedicated credential-check endpoint, so a real but
     * meaningless signing request is the only way to find out whether a
     * passphrase works before certificates start depending on it.
     *
     * @param string $nik the signer's NIK
     * @param string $passphrase the passphrase to check
     * @throws transport_exception if the service could not be reached
     * @throws service_auth_exception if the service refused this site's API account
     * @throws passphrase_rejected_exception if the service turned the passphrase down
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

        try {
            self::sign_pdf($pdf->Output('', 'S'), 'verify.pdf', [
                'nik' => $nik,
                'passphrase' => $passphrase,
                'tampilan' => 'invisible',
            ]);
        } catch (transport_exception | service_auth_exception $e) {
            // Neither of these is about the passphrase - one is the network, the other
            // this site's own account - and both are already worded for their reader.
            throw $e;
        } catch (\moodle_exception $e) {
            // Anything else here is the service turning this passphrase down. The
            // generic signing message would send the official to an administrator who,
            // on this page, can never see more than they can; and it would be built
            // from a reply that may quote the passphrase straight back.
            throw new passphrase_rejected_exception($e->errorcode);
        }
    }

    /**
     * Describes a failed request without handing anyone the secrets it carried.
     *
     * The body of the answer is written by another system and may repeat back what was
     * sent to it, which on this endpoint includes the signing passphrase. These messages
     * are shown to whoever triggered the download - usually a learner - so the raw text
     * goes only to the people who configure the integration, and the secrets are struck
     * out even for them.
     *
     * @param int $httpcode the status the service answered with
     * @param string $response the raw response body
     * @param array $signerinfo the signer info the request was built from, if any
     * @return string a message safe to put in front of whoever is looking
     */
    private static function describe_failure(int $httpcode, string $response, array $signerinfo = []): string {
        $detail = "HTTP $httpcode";

        if (has_capability('moodle/site:config', \context_system::instance())) {
            $detail .= ': ' . self::redact_secrets($response, $signerinfo);
        } else {
            $detail .= '. ' . get_string('detailswithheld', 'customcertelement_tte');
        }

        return $detail . self::describe_placement($signerinfo);
    }

    /**
     * Strikes the signer credentials out of text coming back from the service.
     *
     * @param string $text the text to clean
     * @param array $signerinfo the signer info the request was built from
     * @return string
     */
    private static function redact_secrets(string $text, array $signerinfo): string {
        $secrets = [];

        foreach (['passphrase', 'nik'] as $key) {
            $secret = (string) ($signerinfo[$key] ?? '');

            // Short values would match far too much of an ordinary sentence.
            if (strlen($secret) >= 4) {
                $secrets[] = $secret;
            }
        }

        return $secrets ? str_replace($secrets, '[redacted]', $text) : $text;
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
     * @param string $response the raw HTTP response body
     * @param string $contenttype the Content-Type header of the response
     * @return string the signed PDF bytes
     * @throws \moodle_exception if the response format is not recognised
     */
    private static function extract_signed_pdf(string $response, string $contenttype): string {
        if (strpos($response, '%PDF') === 0 || strpos($contenttype, 'application/pdf') !== false) {
            return $response;
        }

        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            foreach (['data', 'file', 'result', 'pdf'] as $key) {
                if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                    $binary = base64_decode($decoded[$key], true);
                    if ($binary !== false && strpos($binary, '%PDF') === 0) {
                        return $binary;
                    }
                }
            }
        }

        throw new \moodle_exception('signfailed', 'customcertelement_tte', '',
            'Unexpected response format from TTE service');
    }
}
