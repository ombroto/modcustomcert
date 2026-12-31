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
 * Works out how far an issued certificate has got along its chain of signers.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Works out how far an issued certificate has got along its chain of signers.
 *
 * Each official signs the document the previous one produced, so a signer may only
 * go when everyone before them has, and the certificate is only finished when the
 * last one has. The answer is always read from the signature log against the
 * template as it is now, never remembered: an official added to the template after
 * others have signed reopens the chain, and an answer frozen at issue time would
 * hide that.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_progress {

    /** @var string every official the template names has signed; this is a valid certificate. */
    const STATE_SIGNED = 'signed';

    /** @var string some officials have signed and some have not; the document is not valid yet. */
    const STATE_PARTIAL = 'partial';

    /** @var string nobody has signed; what the learner can download is stamped PREVIEW. */
    const STATE_PREVIEW = 'preview';

    /**
     * Returns the template's TTE element ids in the order they sign.
     *
     * @param int $templateid the customcert_templates id
     * @return int[] element ids, counting from position zero
     */
    public static function signer_elementids(int $templateid): array {
        global $DB;

        // The same traversal mod_customcert\template::generate_pdf() uses to collect
        // the signers it sends to the service: pages by sequence, then elements by
        // sequence. If the two ever disagree a certificate is signed out of order.
        $records = $DB->get_records_sql(
            "SELECT ce.id
               FROM {customcert_elements} ce
               JOIN {customcert_pages} cp ON ce.pageid = cp.id
              WHERE cp.templateid = :templateid AND ce.element = :element
           ORDER BY cp.sequence ASC, ce.sequence ASC",
            ['templateid' => $templateid, 'element' => 'tte']
        );

        return array_map('intval', array_keys($records));
    }

    /**
     * Returns an element's place in the signing chain.
     *
     * @param int $templateid the customcert_templates id
     * @param int $elementid the customcert_elements id
     * @return int|null the place counting from one, or null when it is not a TTE element of this template
     */
    public static function order_of(int $templateid, int $elementid): ?int {
        $position = array_search($elementid, self::signer_elementids($templateid), true);

        return $position === false ? null : $position + 1;
    }

    /**
     * Returns the elements that have signed an issued certificate.
     *
     * @param int $issueid the customcert_issues id
     * @return int[] element ids
     */
    public static function signed_elementids(int $issueid): array {
        global $DB;

        $records = $DB->get_records_sql(
            "SELECT DISTINCT elementid
               FROM {" . signature_log::TABLE . "}
              WHERE issueid = :issueid AND status = :status",
            ['issueid' => $issueid, 'status' => signature_log::STATUS_SIGNED]
        );

        return array_map('intval', array_keys($records));
    }

    /**
     * Tells whether one official has signed an issued certificate.
     *
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @return bool
     */
    public static function is_signed(int $issueid, int $elementid): bool {
        return in_array($elementid, self::signed_elementids($issueid), true);
    }

    /**
     * Tells whether everyone ahead of an official in the chain has signed.
     *
     * @param int $templateid the customcert_templates id
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id of the official about to sign
     * @return bool false also when the element is not a signer of this template
     */
    public static function predecessors_signed(int $templateid, int $issueid, int $elementid): bool {
        return self::predecessors_in(self::signer_elementids($templateid), $elementid, self::signed_elementids($issueid));
    }

    /**
     * Applies the order rule to a chain and a signed set already in hand.
     *
     * Pure, so a caller gating many issues can read the chain once per template and the
     * signatures in bulk without keeping a second copy of the rule that could drift.
     *
     * @param int[] $chain the template's element ids in signing order
     * @param int $elementid the customcert_elements id of the official about to sign
     * @param int[] $signed the element ids that have signed this issue
     * @return bool false also when the element is not in the chain
     */
    public static function predecessors_in(array $chain, int $elementid, array $signed): bool {
        $position = array_search($elementid, $chain, true);
        if ($position === false) {
            return false;
        }

        return !array_diff(array_slice($chain, 0, $position), $signed);
    }

    /**
     * Tells whether every official the template names has signed.
     *
     * @param int $templateid the customcert_templates id
     * @param int $issueid the customcert_issues id
     * @return bool false for a template with nothing to sign: no signatures is not a finished chain
     */
    public static function is_complete(int $templateid, int $issueid): bool {
        $chain = self::signer_elementids($templateid);

        return $chain && self::signed_count($templateid, $issueid) === count($chain);
    }

    /**
     * Counts how many of the template's officials have signed.
     *
     * @param int $templateid the customcert_templates id
     * @param int $issueid the customcert_issues id
     * @return int
     */
    public static function signed_count(int $templateid, int $issueid): int {
        // Counted against the chain as it stands, so a signature by an official since
        // removed from the template cannot make the certificate look further along.
        return count(array_intersect(self::signer_elementids($templateid), self::signed_elementids($issueid)));
    }

    /**
     * Returns the finished certificate for an issue, or null when there is not one yet.
     *
     * The one place the rule lives, and every reader of it calls this: the learner's
     * download, through \mod_customcert\template::get_certificate_document(), and the
     * certificate email, through \mod_customcert\task\email_certificate_task. Written
     * twice it would drift, and the two readers disagreeing is exactly the bug that matters
     * - one of them would hand out a PREVIEW as the legal document, or hold a valid one
     * forever.
     *
     * Both halves are needed. The stored file alone proves nothing: it may hold only the
     * first official's signature, which is why the file's existence is no longer the mark
     * of a valid certificate. The rows alone prove nothing either: a certificate issued
     * before the signature table has none, and a certificate whose chain closed before
     * somebody added another official to the template no longer counts to the full chain.
     * Both of those are what customcert_tte_issue records, written once when the chain
     * closes and never rewritten. A row set that is complete with the file gone yields
     * null, and the certificate waits visibly rather than being mailed as a PREVIEW.
     *
     * @param \context $context the certificate activity context
     * @param int $templateid the customcert_templates id
     * @param int $issueid the customcert_issues id
     * @return \stored_file|null the finished document, or null
     */
    public static function completed_document(\context $context, int $templateid, int $issueid): ?\stored_file {
        $stored = signed_store::get($context, $issueid);
        if (!$stored) {
            return null;
        }

        // The marker first. A chain that has closed stays closed whatever the template is
        // changed to afterwards, and a certificate signed before the signature table
        // existed has no rows for is_complete() to count.
        if (issue_state::is_complete($issueid) || self::is_complete($templateid, $issueid)) {
            return $stored;
        }

        return null;
    }

    /**
     * Tells whether a certificate was fully signed before signatures were logged.
     *
     * The participant-driven code this replaced kept a signed file only when every
     * signature had succeeded, so a kept file with no log rows was fully signed by
     * construction - its rows simply predate the table. That inference used to be made
     * here, on every call, and it was fragile in a way that cost learners their
     * certificates: one failed attempt against such an issue meant the rows were no
     * longer absent, the inference collapsed, and a valid certificate went back to being
     * a PREVIEW with no way to put it right.
     *
     * So it is made once, by the upgrade step that created customcert_tte_issue, and read
     * from there afterwards. The context is no longer needed and is kept only so that
     * every caller of this does not have to change; it is deliberately unused.
     *
     * @param \context $context the certificate activity context, no longer read
     * @param int $issueid the customcert_issues id
     * @return bool
     */
    public static function is_legacy_complete(\context $context, int $issueid): bool {
        return issue_state::is_legacy_complete($issueid);
    }

    /**
     * Tells whether any certificate this template has issued carries a signature.
     *
     * Asked before the template's signing chain is edited. A template whose certificates
     * are signed cannot have that chain rearranged: the officials who signed did so in an
     * order the document records, and the certificates already delivered cannot be made to
     * agree with a different one. The answer to wanting a different chain is a new
     * template, which leaves what was signed alone.
     *
     * A signature awaiting its document counts. It was applied at the service and the only
     * thing missing is the file.
     *
     * @param int $templateid the customcert_templates id
     * @return bool
     */
    public static function template_has_signatures(int $templateid): bool {
        global $DB;

        $params = [
            'templateid' => $templateid,
            'signed' => signature_log::STATUS_SIGNED,
            'awaiting' => signature_log::STATUS_AWAITING_DOWNLOAD,
        ];

        $signed = "SELECT 1
                     FROM {" . signature_log::TABLE . "} sig
                     JOIN {customcert_issues} ci ON ci.id = sig.issueid
                     JOIN {customcert} c ON c.id = ci.customcertid
                    WHERE c.templateid = :templateid
                      AND sig.status IN (:signed, :awaiting)";

        if ($DB->record_exists_sql($signed, $params)) {
            return true;
        }

        // And the certificates finished before any of that was recorded: they have a
        // marker and no rows, and they are the ones whose chain cannot be reconstructed
        // from anything at all.
        $marked = "SELECT 1
                     FROM {" . issue_state::TABLE . "} st
                     JOIN {customcert_issues} ci ON ci.id = st.issueid
                     JOIN {customcert} c ON c.id = ci.customcertid
                    WHERE c.templateid = :templateid AND st.completed = 1";

        return $DB->record_exists_sql($marked, ['templateid' => $templateid]);
    }

    /**
     * Returns which of the given issues already bear a signature.
     *
     * "Bear a signature" is deliberately wider than is_complete(): one official out of
     * three is enough. A partly signed certificate cost real signing operations at BSrE
     * and holds a document that cannot be produced again - the service stamps a new time
     * on every trip and will not re-sign what it has signed - so it is exactly as
     * unrecoverable as a finished one. This is what gates the delete of a single issue.
     *
     * Both halves are read, for the same reason completed_document() reads both: rows are
     * the authority, but a certificate signed before the log table existed has a kept file
     * and no rows, and losing one of those to a bin icon is the loss this prevents.
     *
     * Asked in bulk because the report lists a page of issues at a time, and a per-row
     * query behind a per-row icon is how a report with fifty learners on it becomes slow.
     *
     * @param \context $context the certificate activity context
     * @param int[] $issueids the customcert_issues ids to ask about
     * @return int[] the subset that carries at least one signature, in no particular order
     */
    public static function signed_issueids(\context $context, array $issueids): array {
        global $DB;

        $issueids = array_values(array_unique(array_map('intval', $issueids)));
        if (!$issueids) {
            return [];
        }

        // Both statuses that mean an operation was spent. A signature waiting to be
        // downloaded exists at BSrE whether or not its document ever reached this site, so
        // the issue holding it is no more deletable than a finished one - and deleting it
        // would throw away the one record of the document id that can still fetch it.
        [$rowsql, $rowparams] = $DB->get_in_or_equal($issueids, SQL_PARAMS_NAMED, 'issue');
        [$statussql, $statusparams] = $DB->get_in_or_equal(
            [signature_log::STATUS_SIGNED, signature_log::STATUS_AWAITING_DOWNLOAD],
            SQL_PARAMS_NAMED, 'status');
        $signed = $DB->get_fieldset_sql(
            "SELECT DISTINCT issueid
               FROM {" . signature_log::TABLE . "}
              WHERE issueid $rowsql AND status $statussql",
            $rowparams + $statusparams
        );

        [$filesql, $fileparams] = $DB->get_in_or_equal($issueids, SQL_PARAMS_NAMED, 'item');
        $fileparams['contextid'] = $context->id;
        $fileparams['component'] = signed_store::COMPONENT;
        $fileparams['filearea'] = signed_store::FILEAREA;
        $kept = $DB->get_fieldset_sql(
            "SELECT DISTINCT itemid
               FROM {files}
              WHERE contextid = :contextid
                AND component = :component
                AND filearea = :filearea
                AND filename <> '.'
                AND itemid $filesql",
            $fileparams
        );

        return array_values(array_unique(array_merge(
            array_map('intval', $signed),
            array_map('intval', $kept)
        )));
    }

    /**
     * Says how far along its chain each of the given issues has got.
     *
     * This is the three-state answer the verification page gives, told for a list rather
     * than for one code: signed, partly signed, or not signed at all. The middle state is
     * the one that must not be rounded off - a certificate two officials into a chain of
     * three is unmarked and not valid, and calling it either "signed" or "preview" is a
     * lie to whoever reads the report and decides whether the learner can be given it.
     *
     * The chain is read as the template stands now, like everything else here: an official
     * added after others have signed reopens the chain, and a count frozen at issue time
     * would hide that.
     *
     * @param \context $context the certificate activity context
     * @param int $templateid the customcert_templates id
     * @param int[] $issueids the customcert_issues ids to ask about
     * @return \stdClass[] keyed by issue id: state (one of the STATE_ constants), signed
     *                     and total (ints, the chain's progress) and label (the sentence
     *                     to show). Every id asked about is answered.
     */
    public static function statuses(\context $context, int $templateid, array $issueids): array {
        global $DB;

        $issueids = array_values(array_unique(array_map('intval', $issueids)));
        if (!$issueids) {
            return [];
        }

        $chain = self::signer_elementids($templateid);
        $total = count($chain);

        [$insql, $params] = $DB->get_in_or_equal($issueids, SQL_PARAMS_NAMED, 'issue');
        $params['status'] = signature_log::STATUS_SIGNED;
        // A recordset, not get_records_sql(): that keys the array by the first column, so
        // every row of an issue but one would be thrown away and a certificate signed by
        // three officials would read as signed by one.
        $rows = $DB->get_recordset_sql(
            "SELECT DISTINCT issueid, elementid
               FROM {" . signature_log::TABLE . "}
              WHERE issueid $insql AND status = :status",
            $params
        );

        // Counted against the chain, so a signature by an official since removed from the
        // template cannot make a certificate look further along than it is.
        $counts = array_fill_keys($issueids, 0);
        foreach ($rows as $row) {
            if (in_array((int) $row->elementid, $chain, true)) {
                $counts[(int) $row->issueid]++;
            }
        }
        $rows->close();

        $statuses = [];
        foreach ($issueids as $issueid) {
            $signed = $counts[$issueid];

            // A certificate whose chain has closed is finished whatever the chain looks
            // like now, and a certificate signed before the log table existed has no rows
            // at all. issue_state is the one place either fact lives; the file area is
            // not asked, because a half-signed document that was kept has a file too.
            if (issue_state::is_complete($issueid)) {
                $statuses[$issueid] = (object) [
                    'state' => self::STATE_SIGNED,
                    'signed' => $total,
                    'total' => $total,
                    'label' => get_string('statussigned', 'customcertelement_tte'),
                ];
                continue;
            }

            if ($total && $signed === $total) {
                $state = self::STATE_SIGNED;
                $label = get_string('statussigned', 'customcertelement_tte');
            } else if ($signed) {
                $state = self::STATE_PARTIAL;
                $label = get_string('statuspartial', 'customcertelement_tte',
                    (object) ['signed' => $signed, 'total' => $total]);
            } else {
                $state = self::STATE_PREVIEW;
                $label = get_string('statuspreview', 'customcertelement_tte');
            }

            $statuses[$issueid] = (object) [
                'state' => $state,
                'signed' => $signed,
                'total' => $total,
                'label' => $label,
            ];
        }

        return $statuses;
    }
}
