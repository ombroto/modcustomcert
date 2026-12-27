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
 * Raised when the service refused the request for a reason that is not the passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Raised when the service refused the request for a reason that is not the passphrase.
 *
 * The signer having no issued certificate is the case this was written for. Retyping a
 * passphrase cannot fix it, so the official is not asked to - and it does not cost them
 * an attempt, because the budget exists to limit guessing and this is not a guess.
 *
 * Separate from service_failure_exception because the request is the thing at fault here,
 * not the service: trying again later will produce the same answer, and somebody has to
 * go and change something.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_refused_exception extends \moodle_exception {

    use has_api_error;

    /**
     * Constructor.
     *
     * @param api_error $error what the service answered
     */
    public function __construct(api_error $error) {
        $this->apierror = $error;

        // Two codes from one class, because the difference is what the reader can do.
        // A refusal this plugin recognises can be named; one it does not must not be
        // dressed up as though it were understood - and only the second kind costs the
        // official an attempt, on the grounds that a wrong passphrase cannot be ruled
        // out. The errorcode is also what signature_log writes into the row, so the two
        // stay apart in the record an administrator reads later.
        $known = $error->get_category() === api_error::CATEGORY_REFUSED;

        parent::__construct($known ? 'signrequestrefused' : 'signrefusedunknown',
            'customcertelement_tte', '', $error->describe_codes());
    }
}
