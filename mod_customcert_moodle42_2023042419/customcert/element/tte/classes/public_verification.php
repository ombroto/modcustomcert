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

namespace customcertelement_tte;

/**
 * Which activities serve a signed certificate to whoever scanned its QR code, and which do not.
 *
 * The QR stamped into a signed certificate leads to signed.php, which has no require_login
 * at the top precisely so the paper works in a stranger's hands - but then defers to the
 * activity's own verifyany setting. On an activity with verifyany = 0 the reader is sent to
 * a login form instead of the document, which is the opposite of what printing a QR on a
 * certificate is for. This class finds those activities and can flip the setting, and it
 * flips nothing else: the field is read by the ordinary verification page too, so opening
 * it is a decision about the activity, not a repair of the QR alone.
 *
 * @package    customcertelement_tte
 * @copyright  2026 onwards
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class public_verification {

    /** @var string the element that puts a QR code to signed.php on a certificate. */
    const ELEMENT = 'tte';

    /**
     * The activities whose template carries a TTE element and whose verifyany is the given value.
     *
     * Asking for 0 lists what a QR code cannot currently reach; asking for 1 lists what is
     * already open, which is what the undo direction needs to read.
     *
     * @param int $verifyany 0 or 1
     * @return array records keyed by customcert id, each with the counts a person needs to judge it
     */
    public static function activities(int $verifyany): array {
        global $DB;

        $sql = "SELECT c.id,
                       c.name,
                       c.verifyany,
                       c.templateid,
                       co.id AS courseid,
                       co.shortname AS courseshortname,
                       co.fullname AS coursefullname,
                       cm.id AS cmid,
                       (SELECT COUNT(1)
                          FROM {customcert_elements} e
                          JOIN {customcert_pages} p ON p.id = e.pageid
                         WHERE p.templateid = c.templateid
                           AND e.element = :element) AS tteelements,
                       (SELECT COUNT(1)
                          FROM {customcert_issues} ci
                         WHERE ci.customcertid = c.id) AS issues
                  FROM {customcert} c
                  JOIN {course} co ON co.id = c.course
                  JOIN {customcert_templates} ct ON ct.id = c.templateid
             LEFT JOIN {course_modules} cm
                    ON cm.instance = c.id
                   AND cm.module = (SELECT m.id FROM {modules} m WHERE m.name = 'customcert')
                 WHERE c.verifyany = :verifyany
              ORDER BY co.fullname, c.name, c.id";

        $records = $DB->get_records_sql($sql, ['element' => self::ELEMENT, 'verifyany' => $verifyany]);

        $activities = [];
        foreach ($records as $record) {
            if ($record->tteelements < 1) {
                continue;
            }
            $record->completed = self::completed_count((int) $record->templateid, (int) $record->id);
            $activities[(int) $record->id] = $record;
        }

        return $activities;
    }

    /**
     * How many of an activity's certificates a QR code would actually serve a document for.
     *
     * Counted through the same predicate signed.php uses - a stored completion marker, or a
     * finished chain of signature rows - rather than a second version of that rule written in
     * SQL. The file itself is not fetched, so this says how many are finished, not how many
     * are still on disk; signing_state.php is where a missing document shows up.
     *
     * @param int $templateid the activity's template
     * @param int $customcertid the activity
     * @return int
     */
    protected static function completed_count(int $templateid, int $customcertid): int {
        global $DB;

        $issueids = $DB->get_fieldset_select('customcert_issues', 'id', 'customcertid = :cid',
            ['cid' => $customcertid]);

        $completed = 0;
        foreach ($issueids as $issueid) {
            if (issue_state::is_complete((int) $issueid)
                    || signing_progress::is_complete($templateid, (int) $issueid)) {
                $completed++;
            }
        }

        return $completed;
    }

    /**
     * Sets verifyany on the named activities, and on no others.
     *
     * The ids are checked against a fresh reading rather than against whatever a caller
     * printed a moment ago: an activity that has since been opened by hand, had its TTE
     * element removed, or been deleted is simply not among them, and is skipped instead of
     * written to. Each change is logged as a course module update, so the site's own log
     * says who opened an activity's certificates to the public and when.
     *
     * @param array $customcertids the activities to change
     * @param int $verifyany the value to set, 0 or 1
     * @return array ['changed' => int[], 'skipped' => int[]] ids that were written and ids that were not
     */
    public static function set(array $customcertids, int $verifyany): array {
        global $DB;

        // Candidates for a change to $verifyany are the activities that currently hold the
        // other value - setting a field to what it already says is not a change to make.
        $candidates = self::activities($verifyany === 1 ? 0 : 1);

        $changed = [];
        $skipped = [];
        $now = time();

        foreach ($customcertids as $customcertid) {
            $customcertid = (int) $customcertid;
            if (!isset($candidates[$customcertid])) {
                $skipped[] = $customcertid;
                continue;
            }

            $DB->set_field('customcert', 'verifyany', $verifyany, ['id' => $customcertid]);
            $DB->set_field('customcert', 'timemodified', $now, ['id' => $customcertid]);
            $changed[] = $customcertid;

            self::log_change($candidates[$customcertid]);
        }

        return ['changed' => $changed, 'skipped' => $skipped];
    }

    /**
     * Records the change in the site's log, the way editing the activity's form would.
     *
     * Guarded rather than assumed: an activity whose course module row is missing is still
     * worth setting the field on, and losing the log entry is a smaller loss than refusing
     * the change. The setting is not part of the course module cache, so nothing needs
     * rebuilding after it.
     *
     * @param \stdClass $activity a record from activities(), carrying cmid
     */
    protected static function log_change(\stdClass $activity): void {
        if (empty($activity->cmid)) {
            return;
        }

        try {
            $cm = get_coursemodule_from_id('customcert', (int) $activity->cmid, 0, false, MUST_EXIST);
            $event = \core\event\course_module_updated::create_from_cm($cm,
                \context_module::instance((int) $activity->cmid));
            $event->trigger();
        } catch (\Throwable $e) {
            // A change that happened is not undone because it could not be announced.
            debugging('Could not log the verifyany change for course module ' . $activity->cmid
                . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
