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

        if (self::$throw) {
            throw self::$throw;
        }

        $documentid = 'DOC-' . count(self::$calls);

        return self::$answer === null ? self::sign_bytes($content) : self::$answer;
    }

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
