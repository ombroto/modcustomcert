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
     * @param int|null $userid the Moodle account that signed, when it is known
     */
    public static function record_signed(int $issueid, element $signer, int $order,
            ?string $documentid, ?int $userid = null): void {
        self::record($issueid, $signer, $order, self::STATUS_SIGNED, $documentid, null, null, null,
            $userid);
    }

    /**
     * Notes that an official was asked to sign and did not.
     *
     * @param int $issueid the customcert_issues id being signed
     * @param element $signer the element naming the official
     * @param int $order this signature's place in the chain, counting from one
     * @param \Throwable $error what stopped it
     * @param int|null $userid the Moodle account that tried to sign, when it is known
     */
    public static function record_failed(int $issueid, element $signer, int $order,
            \Throwable $error, ?int $userid = null): void {
        // The error code rather than the message: a message can carry whatever the
        // signing service chose to echo back, and this row outlives the request it
        // came from. The code says what went wrong without repeating any of it.
        $reason = $error instanceof \moodle_exception ? $error->errorcode : get_class($error);

        // The codes beside it, when the exception was carrying any. 'signfailed' on its
        // own was the whole record of a failure until now, and it is the same word for a
        // service that fell over and a signer the service will not sign for.
        $apierror = method_exists($error, 'get_api_error') ? $error->get_api_error() : null;

        self::record($issueid, $signer, $order, self::STATUS_FAILED, null, $reason,
            $apierror ? $apierror->get_httpcode() : null,
            $apierror ? $apierror->get_apicode() : null,
            $userid);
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
     * @param int|null $httpcode the HTTP status the service answered a failure with
     * @param string|null $apicode the service's own numeric code, already validated as digits
     * @param int|null $userid the Moodle account that signed or tried to
     */
    protected static function record(int $issueid, element $signer, int $order, string $status,
            ?string $documentid, ?string $reason, ?int $httpcode = null, ?string $apicode = null,
            ?int $userid = null): void {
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
            'httpcode' => $httpcode,
            'apicode' => $apicode,
            // The Moodle account, beside the NIK that was already here. The NIK names the
            // person BSrE knows; this names the person this site knows, and when a
            // signature is ever queried they are the two halves of the same answer.
            'userid' => $userid,
            'timecreated' => time(),
        ]);
    }
}
