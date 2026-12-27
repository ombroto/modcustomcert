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
 * Raised when the service turns down the passphrase an official supplied.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Raised when the service turns down the passphrase an official supplied.
 *
 * Verifying a passphrase is the one request whose failure the person at the screen
 * can actually act on, so it gets its own exception rather than the generic signing
 * failure. The service's own words are deliberately left behind: a reply can repeat
 * back what was sent to it, and what was sent was the passphrase.
 *
 * How many tries remain is not known here - that belongs to the signer row - so the
 * page that catches this adds it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passphrase_rejected_exception extends \moodle_exception {

    use has_api_error;

    /**
     * Constructor.
     *
     * Only raised when the service's own code says the passphrase is the thing that was
     * wrong. It used to be raised for every refusal that was not a network or account
     * failure, which meant a 500, an unregistered signer and an answer in an unexpected
     * format were all reported to the official as "your passphrase is wrong" - and each
     * of them took one of the five tries they get.
     *
     * @param api_error $error what the service answered
     */
    public function __construct(api_error $error) {
        $this->apierror = $error;

        parent::__construct('passphraserejected', 'customcertelement_tte');
    }

    /**
     * Returns the failure in the form the signer row stores it.
     *
     * Kept for the administrator's record, never shown to the official. Carries the
     * category and the two codes, and nothing the service wrote in words.
     *
     * @return string
     */
    public function get_underlying_code(): string {
        return $this->apierror->to_stored_reason();
    }
}
