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
 * Works out which certificates are waiting for a given signing official.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Works out which certificates are waiting for a given signing official.
 *
 * Signatures stack: each official signs the document the previous one produced. A
 * certificate therefore enters an official's queue only once everyone before them in
 * the chain has signed, otherwise two officials would sign in parallel from different
 * base documents and one signature would be silently lost. A failed attempt is not a
 * signature, so only rows with the signed status ever take a certificate out of a
 * queue or let the next official in.
 *
 * A certificate whose chain has closed never comes back, however the template is edited
 * afterwards: customcert_tte_issue remembers that it finished, and signing_queue leaves
 * it out of every queue and every backlog. The certificates signed before that table
 * existed are in it too, which is what stops them being offered up for signing again.
 *
 * Only a recipient's certificate is worth signing. The Recipients report leaves out
 * everyone who can manage the activity, and every site administrator, because their
 * issue rows come from opening the certificate to look at it rather than from earning
 * it; the queue applies that same rule, so the two agree and no signing operation is
 * spent on a preview.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_queue {

    /** @var int issue ids per query when reading signatures, kept under the limits of IN lists. */
    const ISSUE_CHUNK = 500;

    /**
     * Lists the accounts that are bound to a signing element and could have a queue.
     *
     * This is the inverse of the per-user methods below: it starts from the signer
     * table, which holds a handful of officials, and not from the user table, which
     * holds thousands of people who have never signed anything. It only narrows who is
     * worth asking; whether anything is waiting is still decided by the per-user
     * methods, so the order gate and the deleted-learner rule live in one place.
     * Deleted and suspended accounts are left out because no one can act as them.
     *
     * @return int[] distinct Moodle account ids, ascending
     */
    public static function officials(): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT s.userid
               FROM {" . signer_store::TABLE . "} s
               JOIN {user} u ON u.id = s.userid
              WHERE s.userid IS NOT NULL AND u.deleted = 0 AND u.suspended = 0
           ORDER BY s.userid ASC"
        ));
    }

    /**
     * Counts the certificates stranded behind signing elements with no account bound.
     *
     * officials() can only start from a signer row that names somebody, so an element
     * with no account bound to it produces no official, no queue and no message. The
     * learners on that template sit on a PREVIEW for ever and their mail is held
     * indefinitely, while every run of the notify task looks perfectly healthy and
     * nothing anywhere names the cause. This is what lets the task name it.
     *
     * The order gate is deliberately not applied. A certificate queued behind an
     * unbound element is stranded whether or not its own turn has come, and an element
     * whose predecessor is unbound would otherwise be reported as nothing at all.
     *
     * @return \stdClass elements (how many are unbound) and certificates (how many wait behind them)
     */
    public static function unbound_backlog(): \stdClass {
        global $DB;

        $row = $DB->get_record_sql(
            "SELECT COUNT(DISTINCT ce.id) AS elements, COUNT(1) AS certificates
               FROM {customcert_issues} ci
               JOIN {customcert} c ON ci.customcertid = c.id
               JOIN {customcert_templates} ct ON c.templateid = ct.id
               JOIN {customcert_pages} cp ON cp.templateid = ct.id
               JOIN {customcert_elements} ce ON ce.pageid = cp.id AND ce.element = :element
               JOIN {user} u ON ci.userid = u.id
          LEFT JOIN {" . signer_store::TABLE . "} s ON s.elementid = ce.id
              WHERE u.deleted = 0
                AND (s.id IS NULL OR s.userid IS NULL)
                AND NOT EXISTS (SELECT 1
                                  FROM {" . signature_log::TABLE . "} sig
                                 WHERE sig.issueid = ci.id AND sig.elementid = ce.id
                                       AND sig.status = :signedstatus)
                AND NOT EXISTS (SELECT 1
                                  FROM {" . issue_state::TABLE . "} st
                                 WHERE st.issueid = ci.id AND st.completed = 1)",
            ['element' => 'tte', 'signedstatus' => signature_log::STATUS_SIGNED]
        );

        return (object) [
            'elements' => $row ? (int) $row->elements : 0,
            'certificates' => $row ? (int) $row->certificates : 0,
        ];
    }

    /**
     * Lists the activities that have certificates waiting for an official.
     *
     * @param int $userid the signing official's Moodle account
     * @return \stdClass[] customcertid, coursename, activityname and pending, by course then activity name
     */
    public static function activities_for_user(int $userid): array {
        $activities = [];
        foreach (self::waiting($userid, null) as $row) {
            if (!isset($activities[$row->customcertid])) {
                $activities[$row->customcertid] = (object) [
                    'customcertid' => $row->customcertid,
                    'coursename' => $row->coursename,
                    'activityname' => $row->activityname,
                    'pending' => 0,
                ];
            }
            $activities[$row->customcertid]->pending++;
        }

        return array_values($activities);
    }

    /**
     * Lists the certificates waiting for an official.
     *
     * @param int $userid the signing official's Moodle account
     * @param int|null $customcertid narrow the list to one activity
     * @param int $limit the most rows to return, or zero for all
     * @return \stdClass[] issueid, elementid, customcertid, templateid, contextid, signorder and learnername
     */
    public static function items_for_user(int $userid, ?int $customcertid = null, int $limit = 0): array {
        $items = [];
        foreach (self::waiting($userid, $customcertid) as $row) {
            $items[] = (object) [
                'issueid' => $row->issueid,
                'elementid' => $row->elementid,
                'customcertid' => $row->customcertid,
                'templateid' => $row->templateid,
                'contextid' => $row->contextid,
                'signorder' => $row->signorder,
                'learnername' => $row->learnername,
            ];
        }

        // Cut after the order gate, not in the query: rows the gate rejects must not
        // use up the limit.
        return $limit > 0 ? array_slice($items, 0, $limit) : $items;
    }

    /**
     * Counts the certificates waiting for an official.
     *
     * @param int $userid the signing official's Moodle account
     * @param int|null $customcertid narrow the count to one activity
     * @param int|null $elementid narrow the count to one signing element
     * @return int
     */
    public static function count_for_user(int $userid, ?int $customcertid = null,
            ?int $elementid = null): int {
        // static::, not self::: this class's seam is waiting(), and self:: does not
        // late-static-bind, so a stand-in for it is never reached through it. Two lock
        // fixtures on this branch were inert for exactly that reason and the tests built
        // on them were exercising the real thing while believing otherwise.
        $rows = static::waiting($userid, $customcertid);

        if ($elementid === null) {
            return count($rows);
        }

        // Filtered here rather than in the query, for the same reason the activity limit
        // is: the order gate has to have run first, or the count would include
        // certificates whose turn has not come.
        return count(array_filter($rows, fn($row) => (int) $row->elementid === $elementid));
    }

    /**
     * Tells whether an official may sign an issued certificate right now.
     *
     * The signing endpoint asks this before it spends a real signing operation, so
     * every condition is read from the database here and nothing a browser sent is
     * believed: the element is bound to this account, the issue belongs to a template
     * that carries the element, the element has not already signed it, and everyone
     * before it in the chain has.
     *
     * @param int $userid the account asking to sign
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id of the TTE element to sign as
     * @return bool
     */
    public static function may_sign(int $userid, int $issueid, int $elementid): bool {
        global $DB;

        $signer = signer_store::get_by_element($elementid);
        if (!$signer || !signer_store::user_may_open($signer, $userid)) {
            return false;
        }

        $issue = $DB->get_record_sql(
            "SELECT ci.id, ct.id AS templateid, c.id AS customcertid, ci.userid AS learnerid
               FROM {customcert_issues} ci
               JOIN {customcert} c ON ci.customcertid = c.id
               JOIN {customcert_templates} ct ON c.templateid = ct.id
               JOIN {customcert_pages} cp ON cp.templateid = ct.id
               JOIN {customcert_elements} ce ON ce.pageid = cp.id AND ce.element = :element
               JOIN {user} u ON ci.userid = u.id AND u.deleted = 0
              WHERE ci.id = :issueid AND ce.id = :elementid",
            ['element' => 'tte', 'issueid' => $issueid, 'elementid' => $elementid]
        );
        if (!$issue) {
            return false;
        }

        // The queue never offers a previewer's certificate, so the endpoint must refuse
        // one even when a browser names its issue anyway: this is the last point before a
        // real signing operation is spent, and spending one on a preview wastes it.
        $previewers = self::previewers((int) $issue->customcertid);
        if (isset($previewers[(int) $issue->learnerid])) {
            return false;
        }

        // A certificate whose chain has already closed is finished, whatever the template
        // has been changed to since. Without this an element added to a template after
        // the fact could sign a document that was issued, delivered and relied upon weeks
        // ago - and the first thing that signature would do is overwrite it.
        if (issue_state::is_complete($issueid)) {
            return false;
        }

        return !signing_progress::is_signed($issueid, $elementid)
            && signing_progress::predecessors_signed((int) $issue->templateid, $issueid, $elementid);
    }

    /**
     * Finds every certificate waiting for an official, with the order gate applied.
     *
     * The chain is read once per template and the signatures once per batch of issues,
     * so the cost is one query for the candidates, one per template touched and one
     * per ISSUE_CHUNK issues, however many certificates are waiting.
     *
     * @param int $userid the signing official's Moodle account
     * @param int|null $customcertid narrow the search to one activity
     * @return \stdClass[] by course, activity name, then issue; each row also carries learnerid
     */
    protected static function waiting(int $userid, ?int $customcertid): array {
        global $DB;

        // No account is no official. A signer row bound to nobody has a null userid and
        // can never equal a real id, so an unbound element offers its certificates to
        // no one; this guard only spares a pointless query.
        if ($userid <= 0) {
            return [];
        }

        list($namefields, $nameparams) = \core_user\fields::get_sql_fullname('u');
        $params = $nameparams + [
            'element' => 'tte',
            'userid' => $userid,
            'signedstatus' => signature_log::STATUS_SIGNED,
        ];
        $activitysql = '';
        if ($customcertid !== null) {
            $activitysql = ' AND c.id = :customcertid';
            $params['customcertid'] = $customcertid;
        }

        // A deleted account's certificate is not worth a real signing operation.
        $candidates = $DB->get_recordset_sql(
            "SELECT ci.id AS issueid, ce.id AS elementid, c.id AS customcertid, ct.id AS templateid,
                    ct.contextid, c.name AS activityname, co.fullname AS coursename,
                    ci.userid AS learnerid, $namefields AS learnername
               FROM {customcert_issues} ci
               JOIN {customcert} c ON ci.customcertid = c.id
               JOIN {course} co ON c.course = co.id
               JOIN {customcert_templates} ct ON c.templateid = ct.id
               JOIN {customcert_pages} cp ON cp.templateid = ct.id
               JOIN {customcert_elements} ce ON ce.pageid = cp.id AND ce.element = :element
               JOIN {" . signer_store::TABLE . "} s ON s.elementid = ce.id
               JOIN {user} u ON ci.userid = u.id
              WHERE s.userid = :userid AND u.deleted = 0 $activitysql
                AND NOT EXISTS (SELECT 1
                                  FROM {" . signature_log::TABLE . "} sig
                                 WHERE sig.issueid = ci.id AND sig.elementid = ce.id
                                       AND sig.status = :signedstatus)
                AND NOT EXISTS (SELECT 1
                                  FROM {" . issue_state::TABLE . "} st
                                 WHERE st.issueid = ci.id AND st.completed = 1)
           ORDER BY co.fullname ASC, c.name ASC, ci.id ASC, ce.id ASC",
            $params
        );
        $rows = [];
        foreach ($candidates as $row) {
            $rows[] = $row;
        }
        $candidates->close();

        if (!$rows) {
            return [];
        }

        $signed = self::signed_by_issue(array_unique(array_map(fn($row) => (int) $row->issueid, $rows)));

        // Applied here rather than in SQL: the chain order comes from two sequence
        // columns, and signing_progress already owns that rule.
        //
        // The previewer rule is applied here too, and read once per activity rather than
        // once per certificate: it costs a capability query, and a queue of three hundred
        // certificates from one diklat would otherwise ask the same question three hundred
        // times. This is the gate may_sign() mirrors - the two have to agree, or an
        // official is offered a certificate in their queue that the endpoint then refuses
        // one by one with no reason they can act on.
        $chains = [];
        $previewers = [];
        $waiting = [];
        foreach ($rows as $row) {
            $customcertid = (int) $row->customcertid;
            $previewers[$customcertid] ??= self::previewers($customcertid);
            if (isset($previewers[$customcertid][(int) $row->learnerid])) {
                continue;
            }

            $templateid = (int) $row->templateid;
            $chains[$templateid] ??= signing_progress::signer_elementids($templateid);
            $position = array_search((int) $row->elementid, $chains[$templateid], true);
            if ($position === false) {
                continue;
            }

            if (!signing_progress::predecessors_in($chains[$templateid], (int) $row->elementid,
                    $signed[(int) $row->issueid] ?? [])) {
                continue;
            }

            $row->issueid = (int) $row->issueid;
            $row->elementid = (int) $row->elementid;
            $row->customcertid = (int) $row->customcertid;
            $row->templateid = $templateid;
            $row->contextid = (int) $row->contextid;
            $row->signorder = $position + 1;
            $waiting[] = $row;
        }

        return $waiting;
    }

    /**
     * Lists the accounts whose issue rows on an activity are previews, not earned certificates.
     *
     * Anyone who can manage the certificate activity gets an issue row the moment they
     * open it to look at it, and so does every site administrator. Those rows are not
     * awards: mod_customcert leaves exactly these two sets out of its Recipients report,
     * in \mod_customcert\certificate::get_conditional_issues_sql(), and this reads them
     * the same way so the queue and that report cannot disagree about who earned what.
     *
     * Signing one of them would spend a real signing operation from the national service
     * on a document nobody was awarded - and would stamp a manager's name onto a
     * legally signed certificate they only ever previewed.
     *
     * @param int $customcertid the customcert activity id
     * @return array true, keyed by user id, so callers can ask about one id with isset()
     */
    protected static function previewers(int $customcertid): array {
        $cm = get_coursemodule_from_instance('customcert', $customcertid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            // No activity means no context to ask about, and an issue that names one that
            // is gone is not signable anyway. Empty rather than an exception: this is read
            // on the queue path, where one broken row must not take the whole queue down.
            return [];
        }

        $context = \context_module::instance($cm->id);

        $ids = array_keys(get_users_by_capability($context, 'mod/customcert:manage', 'u.id'));
        $ids = array_merge($ids, array_keys(get_admins()));

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Reads which elements have signed each of a set of issues.
     *
     * @param int[] $issueids the customcert_issues ids
     * @return array element ids that have signed, keyed by issue id
     */
    protected static function signed_by_issue(array $issueids): array {
        global $DB;

        $signed = [];
        foreach (array_chunk($issueids, self::ISSUE_CHUNK) as $chunk) {
            list($insql, $inparams) = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'issue');
            $records = $DB->get_recordset_sql(
                "SELECT issueid, elementid
                   FROM {" . signature_log::TABLE . "}
                  WHERE status = :signedstatus AND issueid $insql",
                $inparams + ['signedstatus' => signature_log::STATUS_SIGNED]
            );
            foreach ($records as $record) {
                $signed[(int) $record->issueid][] = (int) $record->elementid;
            }
            $records->close();
        }

        return $signed;
    }
}
