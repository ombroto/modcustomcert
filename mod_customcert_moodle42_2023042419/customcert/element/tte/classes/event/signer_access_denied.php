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
 * Fired when someone other than the named signer opens a TTE passphrase link.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when someone other than the named signer opens a TTE passphrase link.
 *
 * A link that reaches the wrong hands is the failure this whole login requirement
 * exists to catch, so it is worth a line in the log even though nothing went wrong
 * for the site: it is how an administrator finds out a link was forwarded.
 *
 * The refusal costs the holder nothing - it does not spend the signer's attempt
 * budget - which is exactly why the log is the only trace it leaves.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_access_denied extends \core\event\base {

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
        $expected = $this->other['expecteduserid'] ?? null;
        $page = $this->other['page'] ?? 'passphrase';

        return "The user with id '$this->userid' opened the TTE $page page for the element with id " .
            "'$this->objectid', which is reserved for user id '" . ($expected ?? 'none') . "'.";
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventsigneraccessdenied', 'customcertelement_tte');
    }

    /**
     * Builds the event for an element.
     *
     * @param int $elementid the customcert_elements id
     * @param int $contextid the context of the template holding the element
     * @param int|null $expecteduserid the account the link was issued to
     * @param string $page which endpoint was opened, 'passphrase' or 'preview'
     * @return signer_access_denied
     */
    public static function create_for_element(int $elementid, int $contextid,
            ?int $expecteduserid, string $page): signer_access_denied {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'other' => [
                'expecteduserid' => $expecteduserid,
                'page' => $page,
            ],
        ]);
    }
}
