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
 * Fired when the account allowed to sign through a TTE element changes.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when the account allowed to sign through a TTE element changes.
 *
 * Who a certificate says signed it is only as trustworthy as the record of who
 * decided that. This event is that record: every change of the binding, including
 * the first one, leaves a line naming the operator who made it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_user_set extends \core\event\base {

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
        $previous = $this->other['previoususerid'] ?? null;
        $new = $this->other['newuserid'] ?? null;

        return "The user with id '$this->userid' set the TTE signing account for the element with id " .
            "'$this->objectid' to user id '" . ($new ?? 'none') . "' (previously '" . ($previous ?? 'none') . "').";
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventsigneruserset', 'customcertelement_tte');
    }

    /**
     * Builds the event for an element.
     *
     * @param int $elementid the customcert_elements id
     * @param int $contextid the context of the template holding the element
     * @param int|null $previoususerid the account bound before this change
     * @param int|null $newuserid the account bound now
     * @return signer_user_set
     */
    public static function create_for_element(int $elementid, int $contextid,
            ?int $previoususerid, ?int $newuserid): signer_user_set {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'other' => [
                'previoususerid' => $previoususerid,
                'newuserid' => $newuserid,
            ],
        ]);
    }
}
