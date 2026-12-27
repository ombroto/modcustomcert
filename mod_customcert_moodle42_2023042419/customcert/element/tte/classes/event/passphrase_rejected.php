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
 * Fired when a passphrase check is charged against an official's attempts.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when a passphrase check is charged against an official's attempts.
 *
 * The event an administrator looks for when an official says their link stopped working:
 * five of these and the link is spent. It covers the service saying the passphrase was
 * wrong and the service refusing in terms nobody here can read, because those are exactly
 * the two outcomes that cost an attempt - the category field says which it was, so a run
 * of 'unknown' in this log is the signal that the code table needs correcting rather than
 * that an official cannot type.
 *
 * Everything that costs nothing is passphrase_check_failed instead.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passphrase_rejected extends \core\event\base {

    /**
     * Initialises the event.
     */
    protected function init() {
        $this->data['crud'] = 'u';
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
        $left = $this->other['attemptsleft'] ?? null;

        return "The user with id '$this->userid' had a passphrase refused by the TTE service " .
            "for the element with id '$this->objectid' (category '$category', HTTP $http, " .
            "service code '" . ($apicode ?? 'none') . "'), leaving " .
            ($left === null ? 'an unknown number of' : $left) . ' attempt(s).';
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventpassphraserejected', 'customcertelement_tte');
    }

    /**
     * Builds the event for an element.
     *
     * @param int $elementid the customcert_elements id the check was asked for
     * @param int $contextid the context of the template holding the element
     * @param \customcertelement_tte\api_error|null $error what the service answered, when it answered
     * @param int|null $attemptsleft how many tries remain after this one
     * @param int $userid the account whose passphrase was refused
     * @return passphrase_rejected
     */
    public static function create_for_element(int $elementid, int $contextid,
            ?\customcertelement_tte\api_error $error, ?int $attemptsleft,
            int $userid): passphrase_rejected {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'userid' => $userid,
            'other' => [
                'category' => $error ? $error->get_category() : 'unknown',
                'httpcode' => $error ? $error->get_httpcode() : 0,
                'apicode' => $error ? $error->get_apicode() : null,
                'attemptsleft' => $attemptsleft,
            ],
        ]);
    }
}
