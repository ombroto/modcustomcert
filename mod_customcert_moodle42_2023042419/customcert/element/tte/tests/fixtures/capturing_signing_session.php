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
     * Resets the capture between tests.
     */
    public static function reset(): void {
        self::$calls = [];
        self::$throw = null;
    }

    /**
     * Records the request and answers with a recognisable signed document.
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

        return 'SIGNED[' . $content . ']';
    }
}
