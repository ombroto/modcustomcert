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
 * A signing session that answers for the TTE service instead of calling it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

/**
 * A signing session that answers for the TTE service instead of calling it.
 *
 * The only seam the tests need: it records the bytes that would have gone to BSrE, so
 * they can prove the first official signs a fresh render and the second signs the
 * document the first produced. Everything else is the real code.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class capturing_signing_session extends signing_session {

    /** @var array one entry per call: content, filename and signerinfo. */
    public static $calls = [];

    /** @var \Throwable|null thrown instead of answering, when set. */
    public static $throw = null;

    /**
     * @var string|null handed back instead of a signed document, when set.
     *
     * For the answers a real service gives when something is wrong with it rather than
     * with the request: an empty body, a gateway's error page, the request echoed back.
     * Those arrive as a perfectly ordinary successful response, which is what made them
     * dangerous, so a test needs to be able to produce one.
     */
    public static $answer = null;

    /**
     * Resets the capture between tests.
     */
    public static function reset(): void {
        self::$calls = [];
        self::$throw = null;
        self::$answer = null;
        self::$downloads = [];
        self::$downloadthrow = null;
        self::$downloadanswer = null;
        self::$documentid = null;
        self::$heldbase = '';
    }

    /**
     * Records the request and answers with a recognisable signed document.
     *
     * The answer has to survive the checks a real answer does - a complete PDF carrying
     * one more signature than the document that was sent - or every test in the suite
     * would be driving a path the service's real answers never take. It is built by
     * appending to what it was given, exactly as incremental signing does, so a chain of
     * officials produces a document whose signature count climbs with the chain.
     *
     * @param string $content the document to sign
     * @param string $filename the certificate filename
     * @param array $signerinfo the signer payload
     * @param string|null $documentid set to the id the service reported
     * @return string the signed bytes
     */
    protected static function send_to_service(string $content, string $filename, array $signerinfo,
            ?string &$documentid = null): string {
        self::$calls[] = ['content' => $content, 'filename' => $filename, 'signerinfo' => $signerinfo];

        // Reported before anything can go wrong, because that is the order the real client
        // works in: the id comes out of the signing response, and the download that may
        // fail happens after it. A test that sets an id and then throws is staging exactly
        // the case this matters for - the signature was applied, the document was not
        // delivered. A test that throws without setting one is staging a request that
        // never got that far, and must still be recorded as a plain failure.
        if (self::$documentid !== null) {
            $documentid = self::$documentid;

            // What the service is holding, so a later download hands back the document
            // that signature was applied to.
            self::$heldbase = $content;
        }

        if (self::$throw) {
            throw self::$throw;
        }

        $documentid = self::$documentid ?? 'DOC-' . count(self::$calls);
        self::$heldbase = $content;

        return self::$answer === null ? self::sign_bytes($content) : self::$answer;
    }

    /** @var array one entry per document fetched after the fact: the document id. */
    public static $downloads = [];

    /** @var \Throwable|null thrown instead of handing over a held document, when set. */
    public static $downloadthrow = null;

    /** @var string|null handed back by a download instead of a signed document, when set. */
    public static $downloadanswer = null;

    /**
     * @var string|null what the service reports as the document id, when it reports one.
     *
     * A service that keeps the file back answers with this and nothing else; the signing
     * path then has to fetch it. Left null, the fixture hands the document straight over
     * like a service that does not hold anything back.
     */
    public static $documentid = null;

    /**
     * Fetches a document the service is holding.
     *
     * @param string $documentid the id the service reported
     * @return string the signed document
     */
    protected static function fetch_document(string $documentid): string {
        self::$downloads[] = $documentid;

        if (self::$downloadthrow) {
            throw self::$downloadthrow;
        }

        return self::$downloadanswer === null
            ? self::sign_bytes(self::$heldbase)
            : self::$downloadanswer;
    }

    /** @var string the document the held signature was applied to, as the service has it. */
    public static $heldbase = '';

    /**
     * Returns the document the service would hand back for these bytes.
     *
     * Public so a test can say what the stored document ought to be without repeating the
     * shape of it.
     *
     * @param string $content the document that was sent
     * @return string
     */
    public static function sign_bytes(string $content): string {
        // A base that is already a PDF is extended; anything else is given a document to
        // be the signature of, so a test that sends a short string still gets a plausible
        // certificate back rather than a document that fails on its size alone.
        $base = strncmp($content, '%PDF-', 5) === 0
            ? $content
            : "%PDF-1.4\n% SIGNED[" . $content . "]\n" . str_repeat("% padding\n", 128);

        return $base . "\n/ByteRange [0 1 2 3]\n%%EOF\n";
    }
}
