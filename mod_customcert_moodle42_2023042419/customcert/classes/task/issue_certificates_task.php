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
 * A scheduled task for issuing certificates that have requested someone get emailed.
 *
 * @package    mod_customcert
 * @copyright  2024 Oscar Nadjar <oscar.nadjar@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
// ---------------------------------------------------------------------------------
// TTE DEPLOYMENT WARNING - this file is not stock mod_customcert.
//
// It does not queue the certificate mail when the issue is created if the
// template carries a TTE element. That mail is queued later, by the signing
// session, the moment the last official signs.
//
// Upgrading mod_customcert overwrites this file and silently restores the unheld
// email: learners then receive, and are marked emailed = 1 for, a PDF watermarked
// "BELUM DITANDATANGANI SECARA ELEKTRONIK - DOKUMEN INI BUKAN SERTIFIKAT SAH", with
// no error anywhere and nothing left to correct it. The other three files changed for
// the TTE signing chain are:
//
//   - classes/task/email_certificate_task.php
//   - classes/template.php
//   - classes/external.php
//
// See DEPLOY-TTE.md in the plugin root before upgrading.
// ---------------------------------------------------------------------------------

namespace mod_customcert\task;

/**
 * A scheduled task for issuing certificates that have requested someone get emailed.
 *
 * @package    mod_customcert
 * @copyright  2024 Oscar Nadjar <oscar.nadjar@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class issue_certificates_task extends \core\task\scheduled_task {

    /**
     * Get a descriptive name for this task (shown to admins).
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskissuecertificate', 'customcert');
    }

    /**
     * Execute.
     */
    public function execute() {
        global $CFG, $DB;

        // Get the certificatesperrun, includeinnotvisiblecourses, and certificateexecutionperiod configurations.
        $certificatesperrun = (int)get_config('customcert', 'certificatesperrun');
        $includeinnotvisiblecourses = (bool)get_config('customcert', 'includeinnotvisiblecourses');
        $certificateexecutionperiod = (int)get_config('customcert', 'certificateexecutionperiod');
        $offset = (int)get_config('customcert', 'certificate_offset');

        if ($CFG->dbtype === 'oci') {
            // For Oracle, convert the CLOB to a VARCHAR2 (limiting to 4000 characters) since we are using DISTINCT.
            $emailothersselect = "DBMS_LOB.SUBSTR(c.emailothers, 4000, 1) AS emailothers";
            $emailotherslengthsql = "DBMS_LOB.GETLENGTH(c.emailothers)";
        } else {
            $emailothersselect = "c.emailothers";
            $emailotherslengthsql = $DB->sql_length('c.emailothers');
        }

        $emailotherslengthsql = $DB->sql_length('c.emailothers');
        $sql = "SELECT DISTINCT c.id, c.templateid, c.course, c.requiredtime, c.emailstudents, c.emailteachers, $emailothersselect,
                       ct.id AS templateid, ct.name AS templatename, ct.contextid, co.id AS courseid,
                       co.fullname AS coursefullname, co.shortname AS courseshortname
                  FROM {customcert} c
                  JOIN {customcert_templates} ct
                    ON c.templateid = ct.id
                  JOIN {course} co
                    ON c.course = co.id
                  JOIN {course_categories} cat
                    ON co.category = cat.id
             LEFT JOIN {customcert_issues} ci
                    ON c.id = ci.customcertid
                 WHERE (c.emailstudents = :emailstudents
                    OR c.emailteachers = :emailteachers
                    OR $emailotherslengthsql >= 3)";

        $params = ['emailstudents' => 1, 'emailteachers' => 1];

        // Check the includeinnotvisiblecourses configuration.
        if (!$includeinnotvisiblecourses) {
            // Exclude certificates from hidden courses.
            $sql .= " AND co.visible = 1 AND cat.visible = 1";
        }

        // Add condition based on certificate execution period.
        if ($certificateexecutionperiod > 0) {
            // Include courses with no end date or end date greater than the specified period.
            $sql .= " AND (co.enddate > :enddate OR (co.enddate = 0 AND (ci.timecreated > :enddate2 OR ci.timecreated IS NULL)))";
            $params['enddate'] = time() - $certificateexecutionperiod;
            $params['enddate2'] = $params['enddate'];
        }

        // Execute the SQL query.
        $customcerts = $DB->get_records_sql($sql, $params, $offset, $certificatesperrun);

        // When we get to the end of the list, reset the offset.
        set_config('certificate_offset', !empty($customcerts) ? $offset + $certificatesperrun : 0, 'customcert');

        if (empty($customcerts)) {
            return;
        }

        foreach ($customcerts as $customcert) {
            // Check if the certificate is hidden, quit early.
            $cm = get_course_and_cm_from_instance($customcert->id, 'customcert', $customcert->course)[1];
            if (!$cm->visible) {
                continue;
            }

            // Do not process an empty certificate.
            $sql = "SELECT ce.*
                      FROM {customcert_elements} ce
                      JOIN {customcert_pages} cp
                        ON cp.id = ce.pageid
                      JOIN {customcert_templates} ct
                        ON ct.id = cp.templateid
                     WHERE ct.contextid = :contextid";
            if (!$DB->record_exists_sql($sql, ['contextid' => $customcert->contextid])) {
                continue;
            }

            // Get the context.
            $context = \context::instance_by_id($customcert->contextid);

            // Worked out once per activity rather than once per learner: whether this
            // certificate's mail waits for signatures is a property of the template, and
            // asking inside the user loop would repeat the query for every candidate.
            $emailwaits = self::email_waits_for_signatures($customcert);

            // Get a list of all the issues.
            $sql = "SELECT u.id
                      FROM {customcert_issues} ci
                      JOIN {user} u
                        ON ci.userid = u.id
                     WHERE ci.customcertid = :customcertid
                           AND ci.emailed = 1";
            $issuedusers = $DB->get_records_sql($sql, ['customcertid' => $customcert->id]);

            // Now, get a list of users who can Manage the certificate.
            $userswithmanage = get_users_by_capability($context, 'mod/customcert:manage', 'u.id');

            // Get the context of the Custom Certificate module.
            $cmcontext = \context_module::instance($cm->id);

            // Now, get a list of users who can view and issue the certificate but have not yet.
            // Get users with the mod/customcert:receiveissue capability in the Custom Certificate module context.
            $userswithissue = get_users_by_capability($cmcontext, 'mod/customcert:receiveissue');
            // Get users with mod/customcert:view capability.
            $userswithview = get_users_by_capability($cmcontext, 'mod/customcert:view');
            // Users with both mod/customcert:view and mod/customcert:receiveissue cabapilities.
            $userswithissueview = array_intersect_key($userswithissue, $userswithview);

            // Filter the remaining users by determining whether they can actually see the CM or not
            // (Note: filter_user_list only takes into account those availability condition which actually implement
            // this function, so the second check with get_fast_modinfo must be still performed - but we can reduce the
            // size of the users list here already).
            $infomodule = new \core_availability\info_module($cm);
            $filteredusers = $infomodule->filter_user_list($userswithissueview);

            foreach ($filteredusers as $filtereduser) {
                // Check if the user has already been issued and emailed.
                if (in_array($filtereduser->id, array_keys((array)$issuedusers))) {
                    continue;
                }

                // Don't want to issue to teachers.
                if (in_array($filtereduser->id, array_keys((array)$userswithmanage))) {
                    continue;
                }

                // Now check if the certificate is not visible to the current user.
                $cm = get_fast_modinfo($customcert->courseid, $filtereduser->id)->instances['customcert'][$customcert->id];
                if (!$cm->uservisible) {
                    continue;
                }

                // Check that they have passed the required time.
                if (!empty($customcert->requiredtime)) {
                    if (\mod_customcert\certificate::get_course_time($customcert->courseid,
                            $filtereduser->id) < ($customcert->requiredtime * 60)) {
                        continue;
                    }
                }

                // Ensure the cert hasn't already been issued, e.g via the UI (view.php) - a race condition.
                $issue = $DB->get_record('customcert_issues',
                    ['userid' => $filtereduser->id, 'customcertid' => $customcert->id], 'id, emailed');

                // Ok, issue them the certificate.
                $issueid = empty($issue) ?
                    \mod_customcert\certificate::issue_certificate($customcert->id, $filtereduser->id) : $issue->id;

                // Validate issueid and one last check for emailed. A certificate whose
                // template carries a TTE element is issued exactly as before - the learner
                // can download the PREVIEW copy from the activity page at any time - but
                // its mail is not sent here: at issue time not one signature exists, so
                // every address on it would receive the PREVIEW and never the valid
                // certificate. emailed stays 0, so the issue is still picked up by the
                // signing session once the chain closes.
                if (!empty($issueid) && empty($issue->emailed) && !$emailwaits) {
                    // We create a new adhoc task to send the email.
                    $task = new \mod_customcert\task\email_certificate_task();
                    $task->set_custom_data(['issueid' => $issueid, 'customcertid' => $customcert->id]);
                    $useadhoc = get_config('customcert', 'useadhoc');
                    if ($useadhoc) {
                        \core\task\manager::queue_adhoc_task($task);
                    } else {
                        $task->execute();
                    }
                }
            }
        }
    }

    /**
     * Tells whether this certificate's mail waits for the officials to sign it.
     *
     * True only for a template that carries a TTE element: those certificates are signed
     * by officials after the issue exists, so there is nothing valid to attach yet. For
     * every other template - the overwhelming majority of activities on any site - this is
     * false and the mail goes out exactly as it always has.
     *
     * class_exists() because mod_customcert ships without the customcertelement_tte
     * subplugin almost everywhere. Where it is absent no element of that kind can be
     * rendered or signed, so holding a certificate's mail on the strength of a leftover
     * row would hold it for a signature nothing can ever deliver.
     *
     * @param \stdClass $customcert the certificate activity, carrying templateid, templatename and contextid
     * @return bool
     */
    protected static function email_waits_for_signatures(\stdClass $customcert): bool {
        if (!class_exists('\\customcertelement_tte\\signing_progress')) {
            return false;
        }

        $template = new \mod_customcert\template((object) [
            'id' => $customcert->templateid,
            'name' => $customcert->templatename,
            'contextid' => $customcert->contextid,
        ]);

        return $template->has_tte_element();
    }
}
