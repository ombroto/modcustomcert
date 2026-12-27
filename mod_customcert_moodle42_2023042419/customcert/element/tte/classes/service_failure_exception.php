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
 * Raised when the signing service itself is unwell.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Raised when the signing service itself is unwell.
 *
 * A 5xx, or an answer that is not a document and not a refusal this plugin can read.
 * Neither says anything about the passphrase that was sent, so this must never cost the
 * official one of their five attempts - an outage would otherwise work through every
 * official on the site and lock each of them out of their own queue in turn.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_failure_exception extends \moodle_exception {

    use has_api_error;

    /**
     * Constructor.
     *
     * @param api_error $error what the service answered
     */
    public function __construct(api_error $error) {
        $this->apierror = $error;

        parent::__construct('signservicefailed', 'customcertelement_tte', '',
            $error->describe_codes());
    }
}
