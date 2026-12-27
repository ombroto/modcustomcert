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
 * Fired when an attempt to sign one certificate fails.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when an attempt to sign one certificate fails.
 *
 * The signing loop walks a queue, so a failure here is one certificate out of many and
 * the official sees it go past. The log is where it stops being a thing that scrolled by:
 * the category and the two codes say whether the queue stopped because the service was
 * down, because this one document was refused, or because the passphrase stopped being
 * accepted part-way through a run.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class certificate_sign_failed extends \core\event\base {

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
        $issueid = $this->other['issueid'] ?? 0;
        $order = $this->other['signorder'] ?? 0;
        $reason = $this->other['reason'] ?? '';
        $category = $this->other['category'] ?? null;
        $http = $this->other['httpcode'] ?? null;
        $apicode = $this->other['apicode'] ?? null;

        return "The user with id '$this->userid' failed to sign the certificate issue with id " .
            "'$issueid' for the user with id '$this->relateduserid', as signature number " .
            "$order of the element with id '$this->objectid' (reason '$reason', category '" .
            ($category ?? 'none') . "', HTTP " . ($http ?? 'none') . ", service code '" .
            ($apicode ?? 'none') . "').";
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventcertificatesignfailed', 'customcertelement_tte');
    }

    /**
     * Builds the event for one failed signature.
     *
     * @param int $elementid the TTE element that was being signed as
     * @param int $contextid the context of the template holding the element
     * @param int $issueid the customcert_issues row that was being signed
     * @param int $learnerid the learner the certificate belongs to
     * @param int $signorder this signature's place in the chain, counting from one
     * @param string $reason the error code, never the service's own words
     * @param \customcertelement_tte\api_error|null $error what the service answered, if it answered
     * @param int $userid the account that tried to sign
     * @return certificate_sign_failed
     */
    public static function create_for_failure(int $elementid, int $contextid, int $issueid,
            int $learnerid, int $signorder, string $reason,
            ?\customcertelement_tte\api_error $error, int $userid): certificate_sign_failed {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'userid' => $userid,
            'relateduserid' => $learnerid,
            'other' => [
                'issueid' => $issueid,
                'signorder' => $signorder,
                'reason' => $reason,
                'category' => $error ? $error->get_category() : null,
                'httpcode' => $error ? $error->get_httpcode() : null,
                'apicode' => $error ? $error->get_apicode() : null,
            ],
        ]);
    }
}
