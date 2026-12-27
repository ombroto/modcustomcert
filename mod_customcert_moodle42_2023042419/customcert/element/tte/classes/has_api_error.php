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
 * Lets a signing exception carry the codes the service answered with.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Lets a signing exception carry the codes the service answered with.
 *
 * The codes travel as data rather than inside the message, because every reader of them
 * wants them apart: a row wants them in two columns, an event wants them as two fields,
 * and the person at the screen wants a sentence that does not contain either. A message
 * that has to be parsed back apart is a message that will be parsed wrongly.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait has_api_error {

    /** @var api_error|null what the service answered, when it answered at all. */
    protected $apierror = null;

    /**
     * Returns what the service answered.
     *
     * @return api_error|null null when nothing was ever heard back, as on a timeout
     */
    public function get_api_error(): ?api_error {
        return $this->apierror;
    }

    /**
     * Returns the HTTP status the service answered with.
     *
     * @return int|null null when the request never produced one
     */
    public function get_httpcode(): ?int {
        return $this->apierror ? $this->apierror->get_httpcode() : null;
    }

    /**
     * Returns the service's own code, when the body carried one.
     *
     * @return string|null digits only, never the service's own words
     */
    public function get_apicode(): ?string {
        return $this->apierror ? $this->apierror->get_apicode() : null;
    }
}
