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
 * Fired when the signing service accepts an official's passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when the signing service accepts an official's passphrase.
 *
 * One line per check, not per signer row. An official holding several elements for the
 * same NIK has them all marked verified by a single answer from the service, and logging
 * that as several acceptances would read as several checks having been made.
 *
 * Carries no NIK and, obviously, no passphrase. The element id is the handle: anyone who
 * may read this log may also read the element, so putting a national identity number in
 * here would widen who can see it for no gain at all.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passphrase_verified extends \core\event\base {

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
        $rows = (int) ($this->other['rowcount'] ?? 1);

        return "The user with id '$this->userid' had a passphrase accepted by the TTE service " .
            "for the element with id '$this->objectid', which verified $rows signer row(s).";
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventpassphraseverified', 'customcertelement_tte');
    }

    /**
     * Builds the event for an element.
     *
     * @param int $elementid the customcert_elements id the check was asked for
     * @param int $contextid the context of the template holding the element
     * @param int $rowcount how many signer rows this one answer verified
     * @param int $userid the account whose passphrase was checked
     * @return passphrase_verified
     */
    public static function create_for_element(int $elementid, int $contextid,
            int $rowcount, int $userid): passphrase_verified {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'userid' => $userid,
            'other' => [
                'rowcount' => $rowcount,
            ],
        ]);
    }
}
