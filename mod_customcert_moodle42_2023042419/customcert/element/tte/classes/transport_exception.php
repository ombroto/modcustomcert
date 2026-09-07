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
 * Raised when the TTE service could not be reached at all.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Raised when the TTE service could not be reached at all.
 *
 * Separate from the generic signing failure so callers can tell a network
 * problem apart from the service rejecting the credentials - the two deserve
 * different messages, and only the latter should count against a signer's
 * limited passphrase attempts.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class transport_exception extends \moodle_exception {

    /**
     * Constructor.
     *
     * @param string $detail the cURL error text
     */
    public function __construct(string $detail) {
        // The cURL text names the host and port of the signing service, which is not
        // something to put in front of a learner, and is nothing they could act on
        // either. It stays available to developer debugging and goes no further.
        debugging('TTE signing service unreachable: ' . $detail, DEBUG_DEVELOPER);

        parent::__construct('signtransportfailed', 'customcertelement_tte');
    }
}
