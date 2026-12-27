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
 * Fired when one official's electronic signature is applied to a certificate.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\event;

/**
 * Fired when one official's electronic signature is applied to a certificate.
 *
 * One per signature, not per certificate: a certificate that three officials sign
 * produces three of these, told apart by their signing order. The learner the
 * certificate belongs to is the related user, so the log answers "who signed what for
 * whom" from either end.
 *
 * This is a record of something that has already happened and been stored. Nothing here
 * may be allowed to undo it - see the caller, which is why this is triggered outside the
 * work rather than inside it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class certificate_signed extends \core\event\base {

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
        $issueid = $this->other['issueid'] ?? 0;
        $order = $this->other['signorder'] ?? 0;
        $documentid = $this->other['documentid'] ?? null;

        return "The user with id '$this->userid' signed the certificate issue with id " .
            "'$issueid' for the user with id '$this->relateduserid', as signature number " .
            "$order of the element with id '$this->objectid' (service document id '" .
            ($documentid ?? 'none') . "').";
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventcertificatesigned', 'customcertelement_tte');
    }

    /**
     * Builds the event for one applied signature.
     *
     * @param int $elementid the TTE element that was signed as
     * @param int $contextid the context of the template holding the element
     * @param int $issueid the customcert_issues row that was signed
     * @param int $learnerid the learner the certificate belongs to
     * @param int $signorder this signature's place in the chain, counting from one
     * @param string|null $documentid the id the service gave the signed document, if any
     * @param int $userid the account that signed
     * @return certificate_signed
     */
    public static function create_for_signature(int $elementid, int $contextid, int $issueid,
            int $learnerid, int $signorder, ?string $documentid,
            int $userid): certificate_signed {
        return self::create([
            'contextid' => $contextid,
            'objectid' => $elementid,
            'userid' => $userid,
            'relateduserid' => $learnerid,
            'other' => [
                'issueid' => $issueid,
                'signorder' => $signorder,
                'documentid' => $documentid,
            ],
        ]);
    }
}
