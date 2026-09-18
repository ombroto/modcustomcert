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
 * Records every signature applied to a certificate, and every one that was not.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Records every signature applied to a certificate, and every one that was not.
 *
 * A certificate can require several officials, and the learner is handed whatever
 * has been signed by the time the chain stops - so nothing in the document itself
 * says a signature is missing. This log is where that shows, and it is the only
 * place an administrator can see which official did not get through and why.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signature_log {

    /** @var string the table holding one row per signature attempt. */
    const TABLE = 'customcert_tte_signature';

    /** @var string the service accepted the signature. */
    const STATUS_SIGNED = 'signed';

    /** @var string the signature was asked for and did not happen. */
    const STATUS_FAILED = 'failed';

    /**
     * Notes that an official signed the certificate.
     *
     * @param int $issueid the customcert_issues id being signed
     * @param element $signer the element naming the official
     * @param int $order this signature's place in the chain, counting from one
     * @param string|null $documentid the id the service reported, when it reported one
     */
    public static function record_signed(int $issueid, element $signer, int $order, ?string $documentid): void {
        self::record($issueid, $signer, $order, self::STATUS_SIGNED, $documentid, null);
    }

    /**
     * Notes that an official was asked to sign and did not.
     *
     * @param int $issueid the customcert_issues id being signed
     * @param element $signer the element naming the official
     * @param int $order this signature's place in the chain, counting from one
     * @param \Throwable $error what stopped it
     */
    public static function record_failed(int $issueid, element $signer, int $order, \Throwable $error): void {
        // The error code rather than the message: a message can carry whatever the
        // signing service chose to echo back, and this row outlives the request it
        // came from. The code says what went wrong without repeating any of it.
        $reason = $error instanceof \moodle_exception ? $error->errorcode : get_class($error);

        self::record($issueid, $signer, $order, self::STATUS_FAILED, null, $reason);
    }

    /**
     * Returns every signature attempt made on an issued certificate, in order.
     *
     * @param int $issueid the customcert_issues id
     * @return array the rows, keyed by id
     */
    public static function get_for_issue(int $issueid): array {
        global $DB;

        return $DB->get_records(self::TABLE, ['issueid' => $issueid], 'signorder ASC');
    }

    /**
     * Forgets the signature history of an issued certificate.
     *
     * @param int $issueid the customcert_issues id
     */
    public static function delete_for_issue(int $issueid): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['issueid' => $issueid]);
    }

    /**
     * Writes one row.
     *
     * @param int $issueid the customcert_issues id being signed
     * @param element $signer the element naming the official
     * @param int $order this signature's place in the chain, counting from one
     * @param string $status one of the STATUS_ constants
     * @param string|null $documentid the id the service reported, if any
     * @param string|null $reason why it failed, if it did
     */
    protected static function record(int $issueid, element $signer, int $order, string $status,
            ?string $documentid, ?string $reason): void {
        global $DB;

        $DB->insert_record(self::TABLE, (object) [
            'issueid' => $issueid,
            'elementid' => (int) $signer->get_id(),
            'nik' => $signer->get_nik(),
            'tampilan' => $signer->get_tampilan(),
            'signorder' => $order,
            'status' => $status,
            'documentid' => $documentid,
            'reason' => $reason,
            'timecreated' => time(),
        ]);
    }
}
