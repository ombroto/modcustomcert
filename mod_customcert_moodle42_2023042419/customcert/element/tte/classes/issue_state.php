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
 * Remembers that an issued certificate's signing chain has closed.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Remembers that an issued certificate's signing chain has closed.
 *
 * Everything else about signing is read from the signature rows against the template as
 * it stands now, and deliberately so: an official added to a template reopens its chain,
 * which is what should happen to certificates nobody has finished yet. This is the one
 * fact that cannot be read that way, for two reasons that arrive from opposite
 * directions.
 *
 * A certificate signed before the signature table existed has no rows at all. Its
 * completeness lived in a single inference - a kept document and no rows means it was
 * finished - and one failed attempt against it was enough to destroy that inference for
 * ever, because the rows are then no longer absent. The learner's valid certificate went
 * back to being a PREVIEW and nothing could put it right.
 *
 * And a certificate that was finished, delivered and relied upon does not become unsigned
 * because somebody edited the template afterwards. The chain it closed is the chain it
 * closed. Without this it reopened, re-entered an official's queue, and asked for a
 * signature on a document that was already in the learner's hands.
 *
 * One row per issue, written once, never rewritten by a later change to the template.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class issue_state {

    /** @var string the table holding one row per finished certificate. */
    const TABLE = 'customcert_tte_issue';

    /**
     * Tells whether an issue's signing chain has been recorded as closed.
     *
     * @param int $issueid the customcert_issues id
     * @return bool
     */
    public static function is_complete(int $issueid): bool {
        global $DB;

        return $DB->record_exists(self::TABLE, ['issueid' => $issueid, 'completed' => 1]);
    }

    /**
     * Tells whether an issue was finished before signatures were logged.
     *
     * @param int $issueid the customcert_issues id
     * @return bool
     */
    public static function is_legacy_complete(int $issueid): bool {
        global $DB;

        return $DB->record_exists(self::TABLE,
            ['issueid' => $issueid, 'completed' => 1, 'legacy' => 1]);
    }

    /**
     * Returns which of the given issues are recorded as finished.
     *
     * @param int[] $issueids the customcert_issues ids to ask about
     * @return int[] the subset that is finished
     */
    public static function completed_issueids(array $issueids): array {
        global $DB;

        $issueids = array_values(array_unique(array_map('intval', $issueids)));
        if (!$issueids) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($issueids, SQL_PARAMS_NAMED, 'issue');

        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT issueid FROM {" . self::TABLE . "} WHERE completed = 1 AND issueid $insql",
            $params
        ));
    }

    /**
     * Records that an issue's signing chain has closed.
     *
     * Writes once and then leaves the row alone. The first time a chain closes is the
     * time that belongs on the certificate; a second call - a template given another
     * official, signed again, closing again - must not move it, or the record of when the
     * learner's document became valid would follow the template around.
     *
     * @param int $issueid the customcert_issues id
     * @param bool $legacy whether this was inferred from a document rather than from rows
     * @param int|null $time when the chain closed; now, when the caller does not know
     */
    public static function mark_complete(int $issueid, bool $legacy = false, ?int $time = null): void {
        global $DB;

        if ($DB->record_exists(self::TABLE, ['issueid' => $issueid])) {
            // Only ever upwards: a row that exists as not-complete - which nothing writes
            // today, and which a later state might - becomes complete, and a row that is
            // already complete is left exactly as it is.
            $DB->execute(
                "UPDATE {" . self::TABLE . "}
                    SET completed = 1, completedtime = COALESCE(completedtime, :time),
                        timemodified = :now
                  WHERE issueid = :issueid AND completed = 0",
                ['time' => $time ?? time(), 'now' => time(), 'issueid' => $issueid]
            );

            return;
        }

        $now = time();
        $DB->insert_record(self::TABLE, (object) [
            'issueid' => $issueid,
            'completed' => 1,
            'legacy' => $legacy ? 1 : 0,
            'completedtime' => $time ?? $now,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Forgets what was recorded about an issue.
     *
     * Called only when the issue itself is deleted. Everything else an issue owns is
     * removed with it, and a row here that outlived its issue would be read by the next
     * issue to be given that id on a restored site - which would tell a brand new
     * certificate that it was already signed.
     *
     * @param int[] $issueids the customcert_issues ids being deleted
     */
    public static function delete_for_issues(array $issueids): void {
        global $DB;

        $issueids = array_values(array_unique(array_map('intval', $issueids)));
        if ($issueids) {
            $DB->delete_records_list(self::TABLE, 'issueid', $issueids);
        }
    }
}
