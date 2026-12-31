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
use customcertelement_tte\issue_state;
use customcertelement_tte\signature_log;
use customcertelement_tte\signed_store;
use customcertelement_tte\signer_store;
use customcertelement_tte\task\notify_signers;

/**
 * Privacy Subsystem for customcertelement_tte.
 *
 * This plugin holds personal data about two different people, and they are not deleted
 * the same way.
 *
 * The signing official: since officials were required to log in, each TTE element
 * records which Moodle account may open it and sign with it, along with that account's
 * verification state and refused attempts. On erasure the row is kept and the account
 * is released, because the row is the certificate element's signing configuration -
 * the site's data - rather than the official's. The official is also the only person
 * this plugin messages, and the only one it keeps a preference for.
 *
 * The learner: once signing became the official's own act, the document signed so far
 * has to be kept between one official's day and the next, so this plugin stores a PDF
 * of each learner's certificate under its own component. That file is the learner's
 * personal data in the activity context, and nothing else deletes it: mod_customcert's
 * provider removes the customcert_issues row and never touches another component's
 * file area, so an erasure that ignored it would leave a named, downloadable
 * certificate behind in the files table.
 *
 * No passphrase is declared, exported or deleted, because none is stored anywhere -
 * BSrE forbids it. It only ever lives in memory, inside the request the official typed
 * it into.
 *
 * The NIK is stored on the certificate element, not against the account, and is
 * covered by mod_customcert's own provider.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\user_preference_provider,
        \core_privacy\local\request\plugin\provider {

    /** @var string the subcontext the stored certificate is exported under. */
    const EXPORT_PATH = 'privacy:path:signedcertificate';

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
            'lastfailurehttp' => 'privacy:metadata:signer:lastfailurehttp',
            'lastfailurecode' => 'privacy:metadata:signer:lastfailurecode',
            'timeverified' => 'privacy:metadata:signer:timeverified',
            'timemodified' => 'privacy:metadata:signer:timemodified',
        ], 'privacy:metadata:signer');

        // One row per signature attempt on an issued certificate. It names the official
        // by NIK - a national identity number - and names the learner's certificate
        // through issueid, so it is personal data of both and has to be declared.
        //
        // Declared but NOT deleted on erasure, deliberately, and this is not an omission
        // to tidy up later:
        //
        // 1. These rows are what signing_progress::is_complete() counts. Deleting them
        //    turns a validly signed certificate back into an incomplete one - the learner's
        //    copy is re-watermarked "BELUM DITANDATANGANI SECARA ELEKTRONIK" and their
        //    email is held again, for a certificate that was properly signed.
        // 2. A record attesting that a legal document was validly signed plausibly carries
        //    a retention obligation that outlives an erasure request. Whether it does is a
        //    lawful-basis question for whoever runs the site, not one to settle in code.
        //
        // So do not add a delete here, and do not call signature_log::delete_for_issue()
        // from any privacy path, without that decision being taken first.
        $collection->add_database_table(signature_log::TABLE, [
            'issueid' => 'privacy:metadata:signature:issueid',
            'elementid' => 'privacy:metadata:signature:elementid',
            'nik' => 'privacy:metadata:signature:nik',
            'tampilan' => 'privacy:metadata:signature:tampilan',
            'signorder' => 'privacy:metadata:signature:signorder',
            'status' => 'privacy:metadata:signature:status',
            'documentid' => 'privacy:metadata:signature:documentid',
            'reason' => 'privacy:metadata:signature:reason',
            'httpcode' => 'privacy:metadata:signature:httpcode',
            'apicode' => 'privacy:metadata:signature:apicode',
            'userid' => 'privacy:metadata:signature:userid',
            'timecreated' => 'privacy:metadata:signature:timecreated',
        ], 'privacy:metadata:signature');

        // One row per issued certificate whose signing chain has closed. It is about a
        // certificate rather than about a person - no name, no account, no NIK - and it
        // is declared because it is keyed to a learner's issue and because an erasure
        // request removes it with everything else the issue owns.
        $collection->add_database_table(issue_state::TABLE, [
            'issueid' => 'privacy:metadata:issuestate:issueid',
            'completed' => 'privacy:metadata:issuestate:completed',
            'legacy' => 'privacy:metadata:issuestate:legacy',
            'completedtime' => 'privacy:metadata:issuestate:completedtime',
        ], 'privacy:metadata:issuestate');

        // The certificate as it has been signed so far, kept per issued certificate
        // under this plugin's own component. Partial or complete, it is a document
        // carrying a named learner, so it is declared even though the row describing
        // the issue belongs to mod_customcert.
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');

        // Written by the notify_signers task: when this official was last told, and how
        // many certificates that message counted. Nothing else, and never a passphrase.
        $collection->add_user_preference(notify_signers::PREFERENCE,
            'privacy:metadata:preference:signernotice');

        // That same task is the only thing here that messages anybody, and it messages
        // only the official whose queue it counted.
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

        return $collection;
    }

    /**
     * Exports the reminder bookkeeping kept for a signing official.
     *
     * @param int $userid the user to export for
     */
    public static function export_user_preferences(int $userid) {
        $stored = get_user_preferences(notify_signers::PREFERENCE, null, $userid);

        if ($stored === null) {
            return;
        }

        writer::export_user_preference('customcertelement_tte', notify_signers::PREFERENCE,
            (string) $stored, get_string('privacy:metadata:preference:signernotice',
                'customcertelement_tte'));
    }

    /**
     * Returns the contexts holding a signing binding for this user.
     *
     * Returns the contexts holding data about this user, as an official or as a learner.
     *
     * For a binding, the context is the one the certificate template lives in, because
     * that is where the element - and so the binding - belongs. For a stored document it
     * is the activity context the file was written into, which the file row names
     * itself, so a context is only reported when a document is actually there.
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

        $contextlist->add_from_sql("SELECT f.contextid
                                      FROM {files} f
                                      JOIN {customcert_issues} ci ON ci.id = f.itemid
                                     WHERE f.component = :component
                                       AND f.filearea = :filearea
                                       AND f.filename <> '.'
                                       AND ci.userid = :userid", self::file_params() + ['userid' => $userid]);

        return $contextlist;
    }

    /**
     * The query parameters naming this plugin's stored documents.
     *
     * @return array
     */
    protected static function file_params(): array {
        return ['component' => signed_store::COMPONENT, 'filearea' => signed_store::FILEAREA];
    }

    /**
     * Returns the ids of the issued certificates a user holds in one activity context.
     *
     * @param \context $context an activity context
     * @param int[] $userids the users to look for
     * @return int[] customcert_issues ids
     */
    protected static function issue_ids(\context $context, array $userids): array {
        global $DB;

        if (!$context instanceof \context_module || empty($userids)) {
            return [];
        }

        if (!$cm = get_coursemodule_from_id('customcert', $context->instanceid, 0, false, IGNORE_MISSING)) {
            return [];
        }

        list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        return $DB->get_fieldset_select('customcert_issues', 'id',
            "customcertid = :customcertid AND userid $insql", $params + ['customcertid' => $cm->instance]);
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

        // And the learners whose signed or part-signed certificate is kept here.
        $userlist->add_from_sql('userid', "SELECT ci.userid
                                             FROM {files} f
                                             JOIN {customcert_issues} ci ON ci.id = f.itemid
                                            WHERE f.contextid = :contextid
                                              AND f.component = :component
                                              AND f.filearea = :filearea
                                              AND f.filename <> '.'", self::file_params() + ['contextid' => $context->id]);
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

        // The certificate itself, as far as it has been signed. It is exported under its
        // own path rather than beside the bindings, because a signer row id and an issue
        // id are both small integers and the same number in the same context would
        // otherwise be one folder holding two unrelated people's data.
        foreach ($contextlist->get_contexts() as $context) {
            foreach (self::issue_ids($context, [$userid]) as $issueid) {
                writer::with_context($context)->export_area_files([
                    get_string('pluginname', 'customcertelement_tte'),
                    get_string(self::EXPORT_PATH, 'customcertelement_tte'),
                    $issueid,
                ], signed_store::COMPONENT, signed_store::FILEAREA, $issueid);
            }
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
        global $CFG, $DB;

        $sql = "SELECT s.id
                  FROM {" . signer_store::TABLE . "} s
                  JOIN {customcert_elements} ce ON ce.id = s.elementid
                  JOIN {customcert_pages} cp ON cp.id = ce.pageid
                  JOIN {customcert_templates} ct ON ct.id = cp.templateid
                 WHERE ct.contextid = :contextid
                   AND s.userid IS NOT NULL";

        self::unbind($DB->get_fieldset_sql($sql, ['contextid' => $context->id]));

        // Every document in this area belongs to an issued certificate of this very
        // activity, so clearing the context clears all of them: no itemid is given,
        // which is how delete_area_files() is told to take the whole area.
        if ($context instanceof \context_module) {
            require_once($CFG->libdir . '/filelib.php');
            get_file_storage()->delete_area_files($context->id, signed_store::COMPONENT,
                signed_store::FILEAREA);
        }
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
        self::forget_documents($contextlist->get_contexts(), [(int) $contextlist->get_user()->id]);
        self::forget_notice((int) $contextlist->get_user()->id);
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
        self::forget_documents([$userlist->get_context()], array_map('intval', $userids));
        foreach ($userids as $userid) {
            self::forget_notice((int) $userid);
        }
    }

    /**
     * Removes the stored certificates of the given users in the given contexts.
     *
     * @param \context[] $contexts the approved contexts
     * @param int[] $userids the users whose certificates go
     */
    protected static function forget_documents(array $contexts, array $userids): void {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        foreach ($contexts as $context) {
            foreach (self::issue_ids($context, $userids) as $issueid) {
                signed_store::delete($context, (int) $issueid);
            }
        }
    }

    /**
     * Forgets that this official was told about their queue.
     *
     * The preference is site-wide, so it goes in full even when a single context was
     * approved. Losing it costs the official one earlier reminder and nothing else,
     * whereas keeping it would leave a declared record of when this person was last
     * written to - the same reason timeverified does not survive an erasure.
     *
     * @param int $userid the user to forget
     */
    protected static function forget_notice(int $userid): void {
        if (get_user_preferences(notify_signers::PREFERENCE, null, $userid) !== null) {
            unset_user_preference(notify_signers::PREFERENCE, $userid);
        }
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
