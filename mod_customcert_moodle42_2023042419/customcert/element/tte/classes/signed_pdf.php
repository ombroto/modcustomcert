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
 * Tells whether bytes that arrived from the signing service are a signed document.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Tells whether bytes that arrived from the signing service are a signed document.
 *
 * The service's answer used to be believed on the strength of its Content-Type alone: a
 * header saying application/pdf was enough, so a truncated body, an empty body or a proxy's
 * error page served under that header was accepted, stored over the document the previous
 * official had signed, and written into the log as a signature. Nothing downstream could
 * tell afterwards: the row said signed, the file existed, and the signatures that had been
 * on it were gone.
 *
 * So the bytes are read instead of the header. Three questions, each of which a broken
 * answer fails and a real certificate passes:
 *
 * - it begins with %PDF-, which no error page and no empty body does;
 * - it ends with %%EOF, which a truncated download does not - this is the one that catches
 *   a connection cut halfway, where the beginning is perfectly valid;
 * - it carries a signature dictionary, which an unsigned document does not. The service's
 *   only job is to add one, so an answer without one did not do it.
 *
 * None of this validates the cryptography. It cannot: the certificate chain belongs to
 * BSrE and verifying it here would mean carrying their roots around. What it does is
 * separate a document from rubbish, which is the distinction that was being got wrong.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signed_pdf {

    /** @var string what every PDF starts with. */
    const MAGIC = '%PDF-';

    /** @var string what every complete PDF ends with. */
    const TRAILER = '%%EOF';

    /**
     * @var int how far from the end the final %%EOF may sit, in bytes.
     *
     * A PDF ends with %%EOF followed by at most a newline, but signing tools append their
     * own trailing bytes and some writers leave padding. Generous on purpose: this is here
     * to catch a document that was cut off, not to police whitespace.
     */
    const TRAILER_WINDOW = 1024;

    /**
     * @var int the smallest size worth looking at, in bytes.
     *
     * No signed certificate is anywhere near this small. It exists so that an empty or
     * near-empty body is refused by something that says what it means, rather than
     * incidentally by one of the checks below.
     */
    const MINIMUM_SIZE = 1024;

    /**
     * Tells whether these bytes are a complete PDF document.
     *
     * @param string $content the bytes that arrived
     * @return bool
     */
    public static function is_pdf(string $content): bool {
        if (strlen($content) < self::MINIMUM_SIZE) {
            return false;
        }

        if (strncmp($content, self::MAGIC, strlen(self::MAGIC)) !== 0) {
            return false;
        }

        // Only the tail is searched. A document that happens to contain the marker in the
        // middle - a PDF attached to another PDF, say - is not evidence that this one was
        // delivered whole, and the end is the part a cut-off download loses.
        $tail = substr($content, -min(strlen($content), self::TRAILER_WINDOW));

        return strpos($tail, self::TRAILER) !== false;
    }

    /**
     * Counts the signatures on a PDF.
     *
     * Counted by the /ByteRange entries, which is what every signature dictionary carries
     * and what the next signature adds another of. This is a lower bound rather than a
     * precise count - a signature inside a compressed object stream would not be seen -
     * and it is used only to ask whether a signature was added, where a lower bound that
     * cannot go up by accident is exactly what is wanted.
     *
     * @param string $content the PDF bytes
     * @return int how many signatures can be seen
     */
    public static function signature_count(string $content): int {
        return preg_match_all('#/ByteRange\s*\[#', $content);
    }

    /**
     * Tells whether these bytes are a PDF carrying at least one signature.
     *
     * @param string $content the bytes that arrived
     * @return bool
     */
    public static function is_signed(string $content): bool {
        return self::is_pdf($content) && self::signature_count($content) > 0;
    }

    /**
     * Tells whether a document came back with a signature it did not have before.
     *
     * The question the second official onwards needs answered. Their base already carries
     * signatures, so "is it signed" is true of the document that was sent and proves
     * nothing about the one that came back; a service that echoed the request body
     * unchanged, or handed back a cached copy of the previous round, would pass it.
     *
     * @param string $before the document that was sent to be signed
     * @param string $after the document that came back
     * @return bool
     */
    public static function gained_a_signature(string $before, string $after): bool {
        if (!self::is_signed($after)) {
            return false;
        }

        return self::signature_count($after) > self::signature_count($before);
    }
}
