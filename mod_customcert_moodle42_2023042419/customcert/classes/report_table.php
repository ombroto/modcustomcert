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
 * The report that displays issued certificates.
 *
 * @package    mod_customcert
 * @copyright  2016 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_customcert;

use customcertelement_expiry\element as expiry_element;

defined('MOODLE_INTERNAL') || die;

global $CFG;

require_once($CFG->libdir . '/tablelib.php');

/**
 * Class for the report that displays issued certificates.
 *
 * @package    mod_customcert
 * @copyright  2016 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_table extends \table_sql {

    /**
     * @var int $customcertid The custom certificate id
     */
    protected $customcertid;

    /**
     * @var \stdClass $cm The course module.
     */
    protected $cm;

    /**
     * @var bool $groupmode are we in group mode?
     */
    protected $groupmode;

    /**
     * @var int[] the issue ids on the current page that carry a signature.
     */
    protected $signedissueids = [];

    /**
     * @var int the customcert_templates id the certificate is built from.
     */
    protected $templateid;

    /**
     * @var bool whether this certificate is signed, and so has a signature status to show.
     */
    protected $showttestatus = false;

    /**
     * @var \stdClass[] the signing status of each issue on the current page, keyed by issue id.
     */
    protected $ttestatuses = [];

    /**
     * Sets up the table.
     *
     * @param int $customcertid
     * @param \stdClass $cm the course module
     * @param bool $groupmode are we in group mode?
     * @param string|null $download The file type, null if we are not downloading
     */
    public function __construct($customcertid, $cm, $groupmode, $download = null) {
        global $DB;

        parent::__construct('mod_customcert_report_table');

        $context = \context_module::instance($cm->id);
        $extrafields = \core_user\fields::for_identity($context)->get_required_fields();
        $showexpiry = false;

        if (class_exists('\customcertelement_expiry\element')) {
            $showexpiry = expiry_element::has_expiry($customcertid);
        }

        // Whether this certificate is signed at all decides whether the column exists. On
        // a certificate with no TTE element there is no such thing as a signature, and a
        // column saying "Preview" about every row would answer a question nobody asked.
        $customcert = $DB->get_record('customcert', ['id' => $customcertid], '*', MUST_EXIST);
        $this->templateid = (int) $customcert->templateid;
        $this->showttestatus = class_exists('\customcertelement_tte\signing_progress')
            && (new template($DB->get_record('customcert_templates', ['id' => $this->templateid],
                '*', MUST_EXIST)))->has_tte_element();

        $columns = [];
        $columns[] = 'fullname';
        foreach ($extrafields as $extrafield) {
            $columns[] = $extrafield;
        }
        $columns[] = 'timecreated';

        if ($showexpiry) {
            $columns[] = 'timeexpires';
        }

        $columns[] = 'code';

        if ($this->showttestatus) {
            $columns[] = 'ttestatus';
        }

        $headers = [];
        $headers[] = get_string('fullname');
        foreach ($extrafields as $extrafield) {
            $headers[] = \core_user\fields::get_display_name($extrafield);
        }
        $headers[] = get_string('receiveddate', 'customcert');

        if ($showexpiry) {
            $headers[] = get_string('expireson', 'customcertelement_expiry');
        }

        $headers[] = get_string('code', 'customcert');

        if ($this->showttestatus) {
            $headers[] = get_string('statusheading', 'customcertelement_tte');
        }

        // Check if we were passed a filename, which means we want to download it.
        if ($download) {
            $this->is_downloading($download, 'customcert-report');
        }

        if (!$this->is_downloading()) {
            $columns[] = 'download';
            $headers[] = get_string('file');
        }

        if (!$this->is_downloading() && has_capability('mod/customcert:manage', $context)) {
            $columns[] = 'actions';
            $headers[] = '';
        }

        $this->define_columns($columns);
        $this->define_headers($headers);
        $this->collapsible(false);
        $this->sortable(true);
        $this->no_sorting('code');
        $this->no_sorting('download');
        // Not sortable: the status is read from the signature log per page, not selected
        // from the query this table sorts, so a column header offering to sort by it would
        // sort by nothing.
        $this->no_sorting('ttestatus');
        $this->is_downloadable(true);

        $this->customcertid = $customcertid;
        $this->cm = $cm;
        $this->groupmode = $groupmode;
    }

    /**
     * Generate the fullname column.
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_fullname($user) {
        global $OUTPUT;

        if (!$this->is_downloading()) {
            return $OUTPUT->user_picture($user) . ' ' . fullname($user);
        } else {
            return fullname($user);
        }
    }

    /**
     * Generate the certificate time created column.
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_timecreated($user) {
        if ($this->is_downloading() === '') {
            return userdate($user->timecreated);
        }
        $format = '%Y-%m-%d %H:%M';
        return userdate($user->timecreated, $format);
    }

    /**
     * Generate the optional certificate expires time column.
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_timeexpires($user) {
        if ($this->is_downloading() === '') {
            return expiry_element::get_expiry_html($this->customcertid, $user->id);
        }
        $format = '%Y-%m-%d %H:%M';
        return userdate(expiry_element::get_expiry_date($this->customcertid, $user->id), $format);
    }

    /**
     * Generate the code column.
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_code($user) {
        return $user->code;
    }

    /**
     * Generate the download column.
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_download($user) {
        global $OUTPUT;

        $icon = new \pix_icon('download', get_string('download'), 'customcert');
        $link = new \moodle_url('/mod/customcert/view.php',
            [
                'id' => $this->cm->id,
                'downloadissue' => $user->id,
            ]
        );

        return $OUTPUT->action_link($link, '', null, null, $icon);
    }

    /**
     * Generate the signature status column.
     *
     * Three states, not two. A certificate part way along its chain of officials is
     * neither signed nor a preview: it is unmarked, perfectly real, and not valid yet, and
     * rounding it to either word misleads whoever reads this report and decides whether
     * the learner can be given their certificate. See
     * \customcertelement_tte\signing_progress::statuses().
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_ttestatus($user) {
        $status = $this->ttestatuses[(int) $user->issueid] ?? null;
        if (!$status) {
            return '';
        }

        if ($this->is_downloading()) {
            return $status->label;
        }

        $classes = [
            \customcertelement_tte\signing_progress::STATE_SIGNED => 'text-success font-weight-bold',
            // Bold rather than coloured: Bootstrap's warning yellow on white is about
            // 1.6:1 against the page, which is unreadable for the people most likely to be
            // reading a status column carefully. The words carry the meaning anyway.
            \customcertelement_tte\signing_progress::STATE_PARTIAL => 'font-weight-bold',
            \customcertelement_tte\signing_progress::STATE_PREVIEW => 'text-muted',
        ];

        return \html_writer::span($status->label, $classes[$status->state] ?? '');
    }

    /**
     * Generate the actions column.
     *
     * @param \stdClass $user
     * @return string
     */
    public function col_actions($user) {
        global $OUTPUT;

        // A signed certificate has no bin icon. The document it stands for cannot be
        // produced again, so the one-click delete next to a learner's name is withheld
        // rather than confirmed; see \mod_customcert\certificate::signed_issueids().
        if (in_array((int) $user->issueid, $this->signedissueids, true)) {
            return '';
        }

        $icon = new \pix_icon('i/delete', get_string('delete'));
        $link = new \moodle_url('/mod/customcert/view.php',
            [
                'id' => $this->cm->id,
                'deleteissue' => $user->issueid,
                'sesskey' => sesskey(),
            ]
        );

        return $OUTPUT->action_icon($link, $icon, null, ['class' => 'action-icon delete-icon']);
    }

    /**
     * Query the reader.
     *
     * @param int $pagesize size of page for paginated displayed table.
     * @param bool $useinitialsbar do you want to use the initials bar.
     */
    public function query_db($pagesize, $useinitialsbar = true) {
        $total = \mod_customcert\certificate::get_number_of_issues($this->customcertid, $this->cm, $this->groupmode);

        $this->pagesize($pagesize, $total);

        $this->rawdata = \mod_customcert\certificate::get_issues($this->customcertid, $this->groupmode, $this->cm,
            $this->get_page_start(), $this->get_page_size(), $this->get_sql_sort());

        // Read once for the whole page: col_actions() runs per row, and asking the
        // signature table and the file table per row is what makes a report of fifty
        // learners crawl.
        $issueids = [];
        foreach ($this->rawdata as $row) {
            $issueids[] = (int) $row->issueid;
        }
        $this->signedissueids = \mod_customcert\certificate::signed_issueids($issueids,
            \context_module::instance($this->cm->id));

        if ($this->showttestatus) {
            $this->ttestatuses = \mod_customcert\certificate::tte_issue_statuses($issueids,
                $this->templateid, \context_module::instance($this->cm->id));
        }

        // Set initial bars.
        if ($useinitialsbar) {
            $this->initialbars($total > $pagesize);
        }
    }

    /**
     * Download the data.
     */
    public function download() {
        \core\session\manager::write_close();
        $total = \mod_customcert\certificate::get_number_of_issues($this->customcertid, $this->cm, $this->groupmode);
        $this->out($total, false);
        exit;
    }
}
