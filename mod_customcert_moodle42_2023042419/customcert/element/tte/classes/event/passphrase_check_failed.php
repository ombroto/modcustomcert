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
 * Fired when a passphrase check fails for a reason that is not the passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when a passphrase check fails for a reason that is not the passphrase.
 *
 * An unreachable service, a site API account turned away, a 5xx, a signer the service
 * will not sign for. None of these cost the official an attempt, which is the right
 * behaviour and also the reason this event has to exist: without it, the whole class of
 * failure that leaves no mark on any row would leave no mark anywhere, and an outage
 * would look from the log exactly like nobody having tried to sign at all.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passphrase_check_failed extends \core\event\base {

    /**
     * Initialises the event.
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'customcert_elements';
    }

    /**
     * Returns non-localised description of what happened.
     *
     * @return string
     */
    public function get_description() {
        $category = $this->other['category'] ?? 'unknown';
        $http = $this->other['httpcode'] ?? 0;
        $apicode = $this->other['apicode'] ?? null;
        $reason = $this->other['reason'] ?? '';

        return "The user with id '$this->userid' could not have a passphrase checked by the " .
            "TTE service for the element with id '$this->objectid' (reason '$reason', " .
            "category '$category', HTTP $http, service code '" . ($apicode ?? 'none') .
            "'). No attempt was charged.";
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventpassphrasecheckfailed', 'customcertelement_tte');
    }

    /**
     * Builds the event for an element.
     *
     * @param int $elementid the customcert_elements id the check was asked for
     * @param int $contextid the context of the template holding the element
     * @param string $reason the exception's error code, never the service's own words
     * @param \customcertelement_tte\api_error|null $error what the service answered, if it answered
     * @param int $userid the account whose check this was
     * @return passphrase_check_failed
     */
    public static function create_for_element(int $elementid, int $contextid, string $reason,
            ?\customcertelement_tte\api_error $error, int $userid): passphrase_check_failed {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'userid' => $userid,
            'other' => [
                'reason' => $reason,
                // Null when nothing was ever heard back - a timeout, a refused
                // connection - which is itself worth being able to tell apart from a
                // service that answered and said no.
                'category' => $error ? $error->get_category() : null,
                'httpcode' => $error ? $error->get_httpcode() : null,
                'apicode' => $error ? $error->get_apicode() : null,
            ],
        ]);
    }
}
