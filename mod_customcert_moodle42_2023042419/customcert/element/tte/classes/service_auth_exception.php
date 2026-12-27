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

    use has_api_error;

    /**
     * Constructor.
     *
     * Raised for a 401 or 403 that carried no code this plugin could read, and for a
     * service account that was never filled in. The wording it points at is hedged on
     * purpose: the service has been observed answering 401 for things that are not about
     * this site's account at all - an older version of the published guidance used it for
     * a signer whose certificate has not been issued yet - so an administrator is asked
     * to check, not told what is wrong.
     *
     * @param string $detail what is known, already free of anything the service wrote
     * @param api_error|null $error the codes the service answered with, when there were any
     */
    public function __construct(string $detail, ?api_error $error = null) {
        $this->apierror = $error;

        parent::__construct('signauthfailed', 'customcertelement_tte', '', $detail);
    }
}
