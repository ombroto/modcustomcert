<?php
// This file is part of Moodle - http://moodle.org/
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
 * Privacy Subsystem implementation for customcertelement_tte.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use customcertelement_tte\signer_store;

/**
 * Privacy Subsystem for customcertelement_tte.
 *
 * Since signing officials were required to log in, this plugin records which Moodle
 * account may open each element's passphrase link. That user id is personal data of a
 * Moodle user and is what is declared, exported and deleted here.
 *
 * The passphrase itself is not exported. It belongs to the official's electronic
 * certificate rather than to their Moodle account, it is held encrypted, and handing
 * it back in a data export would be handing out a signing credential in plain text.
 * The NIK is stored on the certificate element, not against the account, and is
 * covered by mod_customcert's own provider.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /**
     * Describes the data this plugin stores about Moodle users.
     *
     * @param collection $collection the collection to add to
     * @return collection the same collection
     */
    public static function get_metadata(collection $collection): collection {
        // No passphrase is declared because none is held: BSrE forbids storing it, so
        // the only trace of one is the status saying that a passphrase was once accepted.
        $collection->add_database_table(signer_store::TABLE, [
            'userid' => 'privacy:metadata:signer:userid',
            'status' => 'privacy:metadata:signer:status',
            'attempts' => 'privacy:metadata:signer:attempts',
            'lastfailure' => 'privacy:metadata:signer:lastfailure',
            'timeverified' => 'privacy:metadata:signer:timeverified',
            'timemodified' => 'privacy:metadata:signer:timemodified',
        ], 'privacy:metadata:signer');

        return $collection;
    }

    /**
     * Returns the contexts holding a signing binding for this user.
     *
     * The context is the one the certificate template lives in, because that is where
     * the element - and so the binding - belongs.
     *
     * @param int $userid the user to look for
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT ct.contextid
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE s.userid = :userid";

        $contextlist->add_from_sql($sql, ['userid' => $userid]);

        return $contextlist;
    }

    /**
     * Returns the users bound to a signing element in this context.
     *
     * @param userlist $userlist the userlist to add to
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();

        $sql = "SELECT s.userid
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE ct.contextid = :contextid
                   AND s.userid IS NOT NULL";

        $userlist->add_from_sql('userid', $sql, ['contextid' => $context->id]);
    }

    /**
     * Exports the signing bindings held for a user.
     *
     * @param approved_contextlist $contextlist the approved contexts to export from
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        list($insql, $params) = $DB->get_in_or_equal($contextlist->get_contextids(), SQL_PARAMS_NAMED);
        $params['userid'] = $userid;

        $sql = "SELECT s.id, s.status, s.timeverified, s.timemodified, ct.contextid, ce.name
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE s.userid = :userid
                   AND ct.contextid $insql";

        foreach ($DB->get_records_sql($sql, $params) as $record) {
            $data = (object) [
                'element' => $record->name,
                'status' => $record->status,
                'timeverified' => $record->timeverified ? transform::datetime($record->timeverified) : null,
                'timemodified' => transform::datetime($record->timemodified),
            ];

            writer::with_context(\context::instance_by_id($record->contextid))->export_data(
                [get_string('pluginname', 'customcertelement_tte'), $record->id], $data);
        }
    }

    /**
     * Deletes every binding in a context.
     *
     * The row itself is kept and only the account is cleared, along with the passphrase
     * it protected. Deleting the row would take the certificate element's signing
     * configuration with it, which is the site's data rather than the user's.
     *
     * Rows that name no account are left entirely alone. They hold no personal data to
     * delete - they are the ones carried over from before signer login was required -
     * and clearing them would destroy a working passphrase, and with it the ability to
     * issue certificates that have nothing to do with anybody's deletion request.
     *
     * @param \context $context the context to delete in
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;

        $sql = "SELECT s.id
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE ct.contextid = :contextid
                   AND s.userid IS NOT NULL";

        self::unbind($DB->get_fieldset_sql($sql, ['contextid' => $context->id]));
    }

    /**
     * Deletes a user's bindings in the approved contexts.
     *
     * @param approved_contextlist $contextlist the approved contexts to delete from
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        list($insql, $params) = $DB->get_in_or_equal($contextlist->get_contextids(), SQL_PARAMS_NAMED);
        $params['userid'] = $contextlist->get_user()->id;

        $sql = "SELECT s.id
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE s.userid = :userid
                   AND ct.contextid $insql";

        self::unbind($DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Deletes the named users' bindings in one context.
     *
     * @param approved_userlist $userlist the approved users to delete
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $userids = $userlist->get_userids();

        if (empty($userids)) {
            return;
        }

        list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['contextid'] = $userlist->get_context()->id;

        $sql = "SELECT s.id
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE ct.contextid = :contextid
                   AND s.userid $insql";

        self::unbind($DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Releases the account from the given signer rows.
     *
     * @param array $rowids ids in the signer table
     */
    protected static function unbind(array $rowids): void {
        global $DB;

        if (empty($rowids)) {
            return;
        }

        list($insql, $params) = $DB->get_in_or_equal($rowids, SQL_PARAMS_NAMED);

        // The token goes with the account. It was issued to that person alone, and the
        // row returns to pending: the verified status says a named official proved a
        // passphrase, which is no longer true of a row that names nobody.
        //
        // timeverified goes too. get_metadata() declares it as a record of when this
        // person's passphrase was accepted, so leaving it would keep a timestamp of the
        // forgotten user's own action - and a pending row carrying one is a state
        // invalidate() could never produce.
        $DB->execute("UPDATE {" . signer_store::TABLE . "}
                         SET userid = NULL, token = NULL, tokenexpiry = NULL,
                             timeverified = NULL, status = :status, timemodified = :now
                       WHERE id $insql",
            $params + ['status' => signer_store::STATUS_PENDING, 'now' => time()]);
    }
}
