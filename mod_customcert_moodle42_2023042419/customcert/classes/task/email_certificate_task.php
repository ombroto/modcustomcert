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
 * An adhoc task for emailing certificates.
 *
 * @package    mod_customcert
 * @copyright  2017 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
// ---------------------------------------------------------------------------------
// TTE DEPLOYMENT WARNING - this file is not stock mod_customcert.
//
// It refuses to send, and refuses to set emailed, while a certificate carrying
// a TTE element is not completely signed. This is the backstop: cron can still
// reach this task directly, so the check in its caller is not enough on its own.
//
// Upgrading mod_customcert overwrites this file and silently restores the unheld
// email: learners then receive, and are marked emailed = 1 for, a PDF watermarked
// "BELUM DITANDATANGANI SECARA ELEKTRONIK - DOKUMEN INI BUKAN SERTIFIKAT SAH", with
// no error anywhere and nothing left to correct it. The other three files changed for
// the TTE signing chain are:
//
//   - classes/task/issue_certificates_task.php
//   - classes/template.php
//   - classes/external.php
//
// See DEPLOY-TTE.md in the plugin root before upgrading.
// ---------------------------------------------------------------------------------

namespace mod_customcert\task;

use mod_customcert\helper;

/**
 * An adhoc task for emailing certificates per issue.
 *
 * @package    mod_customcert
 * @copyright  2017 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class email_certificate_task extends \core\task\adhoc_task {

    /**
     * Get a descriptive name for this task (shown to admins).
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskemailcertificate', 'customcert');
    }

    /**
     * Execute.
     */
    public function execute() {
        global $DB;

        $customdata = $this->get_custom_data();

        $issueid = $customdata->issueid;
        $customcertid = $customdata->customcertid;
        $sql = "SELECT c.*, ct.id as templateid, ct.name as templatename, ct.contextid, co.id as courseid,
                       co.fullname as coursefullname, co.shortname as courseshortname
                  FROM {customcert} c
                  JOIN {customcert_templates} ct ON c.templateid = ct.id
                  JOIN {course} co ON c.course = co.id
                 WHERE c.id = :id";

        $customcert = $DB->get_record_sql($sql, ['id' => $customcertid]);

        // An adhoc task outlives the thing it was queued for. Deleting the activity, the
        // template or the course leaves this task in the queue with nothing to send, and
        // the next line but one asked for the context of a row that is not there: a
        // coding_exception, which cron treats as a failure and so runs again, failing the
        // same way for ever. There is nothing to send and nothing to correct, so the task
        // is finished rather than failed.
        if (!$customcert) {
            mtrace('Certificate activity ' . $customcertid . ' no longer exists; nothing to email.');
            return;
        }

        // The renderers used for sending emails.
        $page = new \moodle_page();
        $htmlrenderer = $page->get_renderer('mod_customcert', 'email', 'htmlemail');
        $textrenderer = $page->get_renderer('mod_customcert', 'email', 'textemail');

        // Get the context.
        $context = \context::instance_by_id($customcert->contextid);

        // Get the person we are going to send this email on behalf of.
        $userfrom = \core_user::get_noreply_user();

        $courseshortname = format_string($customcert->courseshortname, true, ['context' => $context]);
        $coursefullname = format_string($customcert->coursefullname, true, ['context' => $context]);
        $certificatename = format_string($customcert->name, true, ['context' => $context]);

        // Used to create the email subject.
        $info = new \stdClass();
        $info->coursename = $courseshortname; // Added for BC, so users who have edited the string don't lose this value.
        $info->courseshortname = $courseshortname;
        $info->coursefullname = $coursefullname;
        $info->certificatename = $certificatename;

        // Get the information about the user and the certificate issue.
        $userfields = helper::get_all_user_name_fields('u');
        $sql = "SELECT u.id, u.username, $userfields, u.email, u.mailformat, ci.id as issueid, ci.emailed
                  FROM {customcert_issues} ci
                  JOIN {user} u
                    ON ci.userid = u.id
                 WHERE ci.customcertid = :customcertid
                   AND ci.id = :issueid";
        $user = $DB->get_record_sql($sql, ['customcertid' => $customcertid, 'issueid' => $issueid]);

        // The same again, one row further in. The issue can be deleted on its own - the
        // bin icon on the recipients report does exactly that - and the account the
        // certificate was issued to can be deleted with it, either of which leaves this
        // query with nothing. cron_setup_user() below is given null for a user and the
        // task fails from there on, every run.
        if (!$user) {
            mtrace('Certificate issue ' . $issueid . ' no longer exists; nothing to email.');
            return;
        }

        // Create a directory to store the PDF we will be sending.
        $tempdir = make_temp_directory('certificate/attachment');
        if (!$tempdir) {
            return;
        }

        // Setup the user for the cron. The cron helpers only moved into \core\cron in Moodle 4.2,
        // and calling the old global function there emits a deprecation notice, so pick per version.
        if (class_exists('\core\cron')) {
            \core\cron::setup_user($user);
        } else {
            cron_setup_user($user);
        }

        $userfullname = fullname($user);
        $info->userfullname = $userfullname;

        // Now, get the PDF.
        $template = new \stdClass();
        $template->id = $customcert->templateid;
        $template->name = $customcert->templatename;
        $template->contextid = $customcert->contextid;
        $template = new \mod_customcert\template($template);

        // A certificate carrying a TTE element is mailed only once every official in its
        // chain has signed. Before that the only document that can be rendered is the
        // learner's PREVIEW copy, which says in as many words that it is not a valid
        // certificate, and that is what the attachment below would carry - to the learner,
        // to the teachers and to emailothers alike, which is why this sits above all three.
        //
        // Returning leaves emailed untouched, so the issue stays eligible and the signing
        // session mails it the moment the last signature lands. It also means a row already
        // emailed = 1 is never revisited by this change: nothing here ever clears the flag,
        // and the senders below are simply skipped.
        //
        // The question is asked of signing_progress::completed_document(), which is the one
        // place the rule lives, and it is asked about THIS issue - the one this task was
        // queued for - which is also the issue generate_pdf() is told to render below. Both
        // halves matter. A learner can hold two issues for one activity: there is no unique
        // index on (userid, customcertid) and the issuing task itself calls duplicates a
        // race condition. Validating the finished issue and then attaching whatever the
        // renderer picked on its own would mail the PREVIEW copy of the other one. And a
        // row set that counts as complete with the stored file gone is not a document: it
        // would be re-rendered unsigned, which is the same PREVIEW by another route.
        //
        // class_exists() because mod_customcert ships without this subplugin nearly
        // everywhere. On a site that does not have it there is no TTE element, nothing to
        // wait for, and no class to ask - so the hold must not even be considered, and the
        // task behaves exactly as it did before.
        if (class_exists('\customcertelement_tte\signing_progress')
                && $template->has_tte_element()
                && !\customcertelement_tte\signing_progress::completed_document($context,
                    (int) $customcert->templateid, (int) $issueid)) {
            return;
        }

        try {
            // The issue this task was queued for, not whichever one the renderer would
            // pick for itself: the hold above answered for this issue, and the two must be
            // the same document or the hold means nothing.
            $filecontents = $template->generate_pdf(false, $user->id, true, false, (int) $issueid);
        } catch (\moodle_exception $e) {
            debugging('Skipping certificate email for issue ' . $issueid . ': ' . $e->getMessage());
            return;
        }

        // Set the name of the file we are going to send.
        $filename = $courseshortname . '_' . $certificatename;
        $filename = \core_text::entities_to_utf8($filename);
        $filename = strip_tags($filename);
        $filename = rtrim($filename, '.');
        $filename = str_replace('&', '_', $filename) . '.pdf';

        // Create the file we will be sending.
        $tempfile = $tempdir . '/' . md5(microtime() . $user->id) . '.pdf';
        file_put_contents($tempfile, $filecontents);

        if ($customcert->emailstudents) {
            $renderable = new \mod_customcert\output\email_certificate(true, $userfullname, $courseshortname,
                $coursefullname, $certificatename, $context->instanceid);

            $subject = get_string('emailstudentsubject', 'customcert', $info);
            $message = $textrenderer->render($renderable);
            $messagehtml = $htmlrenderer->render($renderable);
            email_to_user($user, $userfrom, html_entity_decode($subject, ENT_COMPAT), $message,
                $messagehtml, $tempfile, $filename);
        }

        if ($customcert->emailteachers) {
            $teachers = get_enrolled_users($context, 'moodle/course:update');

            $renderable = new \mod_customcert\output\email_certificate(false, $userfullname, $courseshortname,
                $coursefullname, $certificatename, $context->instanceid);

            $subject = get_string('emailnonstudentsubject', 'customcert', $info);
            $message = $textrenderer->render($renderable);
            $messagehtml = $htmlrenderer->render($renderable);
            foreach ($teachers as $teacher) {
                email_to_user($teacher, $userfrom, html_entity_decode($subject, ENT_COMPAT),
                    $message, $messagehtml, $tempfile, $filename);
            }
        }

        if (!empty($customcert->emailothers)) {
            $others = explode(',', $customcert->emailothers);
            foreach ($others as $email) {
                $email = trim($email);
                if (validate_email($email)) {
                    $renderable = new \mod_customcert\output\email_certificate(false, $userfullname,
                        $courseshortname, $coursefullname, $certificatename, $context->instanceid);

                    $subject = get_string('emailnonstudentsubject', 'customcert', $info);
                    $message = $textrenderer->render($renderable);
                    $messagehtml = $htmlrenderer->render($renderable);

                    $emailuser = new \stdClass();
                    $emailuser->id = -1;
                    $emailuser->email = $email;
                    email_to_user($emailuser, $userfrom, html_entity_decode($subject, ENT_COMPAT), $message,
                        $messagehtml, $tempfile, $filename);
                }
            }
        }

        // Set the field so that it is emailed.
        $DB->set_field('customcert_issues', 'emailed', 1, ['id' => $issueid]);
    }
}
