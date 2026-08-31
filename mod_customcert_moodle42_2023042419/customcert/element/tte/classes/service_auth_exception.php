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
 * Raised when the TTE service rejects this site's own API account.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Raised when the TTE service rejects this site's own API account.
 *
 * This is the site's Basic Auth credentials being turned down, which happens
 * before the service ever looks at the signer's NIK and passphrase. It is an
 * administrator's problem, so - like a network failure, and unlike a rejected
 * passphrase - it must not count against a signer's limited attempts, or a
 * misconfigured site would lock the official out of their own signing link.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_auth_exception extends \moodle_exception {

    /**
     * Constructor.
     *
     * @param string $detail what the service said
     */
    public function __construct(string $detail) {
        parent::__construct('signauthfailed', 'customcertelement_tte', '', $detail);
    }
}
