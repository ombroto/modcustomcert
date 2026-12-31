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
 * Finds the signing states that nobody can decide automatically.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Finds the signing states that nobody can decide automatically.
 *
 * Every method here only reads. These are the states where the right answer depends on
 * what the TTE service actually did, which this site cannot know: guessing either throws
 * away a document the institution paid for, or signs one that is already in a learner's
 * hands. So they are listed for a person to decide, and element/tte/cli/signing_state.php
 * is the listing; nothing acts on them.
 *
 * The queries live here rather than in the script so they can be run against a real
 * database by a test. A report that silently returns nothing because its SQL is wrong is
 * worse than no report: it reads as "no problems".
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_state_report {

    /**
     * Issues holding a document with no signature row and no completion marker.
     *
     * Before the marker existed, this shape was read as finished every time it was
     * asked. The upgrade wrote those down once, so anything here arrived afterwards and
     * no inference covers it.
     *
     * @return \stdClass[] id, userid, customcertid and filetime, by issue
     */
    public static function undecided_documents(): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT ci.id, ci.userid, ci.customcertid, MIN(f.timecreated) AS filetime
               FROM {customcert_issues} ci
               JOIN {files} f ON f.itemid = ci.id AND f.component = :component
                    AND f.filearea = :filearea AND f.filename <> '.'
              WHERE NOT EXISTS (SELECT 1 FROM {" . signature_log::TABLE . "} sig
                                 WHERE sig.issueid = ci.id)
                AND NOT EXISTS (SELECT 1 FROM {" . issue_state::TABLE . "} st
                                 WHERE st.issueid = ci.id)
           GROUP BY ci.id, ci.userid, ci.customcertid
           ORDER BY ci.id",
            ['component' => signed_store::COMPONENT, 'filearea' => signed_store::FILEAREA]
        );
    }

    /**
     * Issues holding a document whose only signature rows are failures.
     *
     * The upgrade leaves these alone deliberately. A failed row means something did go to
     * the service, so "a document and no rows" does not describe them.
     *
     * @return \stdClass[] id, userid, customcertid and failures, by issue
     */
    public static function documents_with_only_failures(): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT ci.id, ci.userid, ci.customcertid, COUNT(sig.id) AS failures
               FROM {customcert_issues} ci
               JOIN {files} f ON f.itemid = ci.id AND f.component = :component
                    AND f.filearea = :filearea AND f.filename <> '.'
               JOIN {" . signature_log::TABLE . "} sig
                 ON sig.issueid = ci.id AND sig.status = :failed
              WHERE NOT EXISTS (SELECT 1 FROM {" . signature_log::TABLE . "} other
                                 WHERE other.issueid = ci.id AND other.status <> :otherfailed)
           GROUP BY ci.id, ci.userid, ci.customcertid
           ORDER BY ci.id",
            [
                'component' => signed_store::COMPONENT,
                'filearea' => signed_store::FILEAREA,
                'failed' => signature_log::STATUS_FAILED,
                'otherfailed' => signature_log::STATUS_FAILED,
            ]
        );
    }

    /**
     * Signatures the service applied whose document has not been collected.
     *
     * The official opening the certificate again collects it without signing twice, so
     * these usually resolve themselves. One that is days old does not: a document id the
     * service no longer serves cannot be fetched by anybody.
     *
     * @return \stdClass[] id, issueid, elementid, documentid and timecreated, oldest first
     */
    public static function awaiting_download(): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT sig.id, sig.issueid, sig.elementid, sig.documentid, sig.timecreated
               FROM {" . signature_log::TABLE . "} sig
              WHERE sig.status = :awaiting
           ORDER BY sig.timecreated, sig.id",
            ['awaiting' => signature_log::STATUS_AWAITING_DOWNLOAD]
        );
    }

    /**
     * Issues with a signature on record and no document to serve.
     *
     * The one state where a learner is told their certificate is signed while there is
     * nothing to give them. Signing again would start a fresh chain and spend operations
     * on a certificate that has already had them.
     *
     * @return \stdClass[] issueid and signatures, by issue
     */
    public static function signatures_without_a_document(): array {
        global $DB;

        return $DB->get_records_sql(
            "SELECT sig.issueid, COUNT(sig.id) AS signatures
               FROM {" . signature_log::TABLE . "} sig
              WHERE sig.status = :signed
                AND EXISTS (SELECT 1 FROM {customcert_issues} ci WHERE ci.id = sig.issueid)
                AND NOT EXISTS (SELECT 1 FROM {files} f
                                 WHERE f.itemid = sig.issueid AND f.component = :component
                                   AND f.filearea = :filearea AND f.filename <> '.')
           GROUP BY sig.issueid
           ORDER BY sig.issueid",
            [
                'signed' => signature_log::STATUS_SIGNED,
                'component' => signed_store::COMPONENT,
                'filearea' => signed_store::FILEAREA,
            ]
        );
    }
}
