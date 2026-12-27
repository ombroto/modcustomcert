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
 * Finds and removes signing leftovers whose issue no longer exists.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

/**
 * Finds and removes signing leftovers whose issue no longer exists.
 *
 * Every current delete path goes through \mod_customcert\certificate::delete_issues(),
 * which takes the signed document and the signature rows with the issue. This class is
 * for what the paths that did not do that left behind: on a site that ran the report's
 * bin icon, a course reset or an activity deletion before that fix, there are signed
 * PDFs and signature rows keyed to issue ids that are simply gone.
 *
 * Finding and deleting are deliberately separate calls. Nothing here deletes anything
 * until it is asked to, so an administrator can read the list first.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class orphan_sweep {

    /**
     * Returns the signature rows whose issue no longer exists.
     *
     * @return array rows of the signature table, keyed by their own id
     */
    public static function signature_rows(): array {
        global $DB;

        $sql = "SELECT s.*
                  FROM {" . signature_log::TABLE . "} s
             LEFT JOIN {customcert_issues} i ON i.id = s.issueid
                 WHERE i.id IS NULL
              ORDER BY s.issueid ASC, s.signorder ASC";

        return $DB->get_records_sql($sql);
    }

    /**
     * Returns the stored signed documents whose issue no longer exists.
     *
     * One entry per issue, not per file: an issue holds one document at a time, and it is
     * the whole file area for that issue id that has to go.
     *
     * @return array objects carrying contextid, issueid, files and bytes, keyed "contextid:issueid"
     */
    public static function documents(): array {
        global $DB;

        // The directory record every file area carries is counted out by filename <> '.',
        // so an area that holds nothing but its own directory does not read as a document.
        $sql = "SELECT f.contextid, f.itemid AS issueid, COUNT(f.id) AS files, SUM(f.filesize) AS bytes
                  FROM {files} f
             LEFT JOIN {customcert_issues} i ON i.id = f.itemid
                 WHERE f.component = :component
                       AND f.filearea = :filearea
                       AND f.filename <> '.'
                       AND i.id IS NULL
              GROUP BY f.contextid, f.itemid
              ORDER BY f.contextid ASC, f.itemid ASC";

        $found = [];
        $records = $DB->get_recordset_sql($sql, [
            'component' => signed_store::COMPONENT,
            'filearea' => signed_store::FILEAREA,
        ]);
        foreach ($records as $record) {
            $found[$record->contextid . ':' . $record->issueid] = (object) [
                'contextid' => (int) $record->contextid,
                'issueid' => (int) $record->issueid,
                'files' => (int) $record->files,
                'bytes' => (int) $record->bytes,
            ];
        }
        $records->close();

        return $found;
    }

    /**
     * Removes everything signature_rows() and documents() report.
     *
     * It looks again rather than taking a caller's list, so that a list printed minutes
     * ago cannot be used to delete something that has since been given an issue back.
     *
     * @return array how many documents and how many rows went
     */
    public static function delete(): array {
        global $CFG, $DB;

        require_once($CFG->libdir . '/filelib.php');

        $fs = get_file_storage();
        $documents = 0;
        foreach (self::documents() as $document) {
            // The raw context id, not a \context object: the activity these documents
            // belonged to may have been deleted along with its context, and that is exactly
            // the case this sweep exists for.
            $fs->delete_area_files($document->contextid, signed_store::COMPONENT,
                signed_store::FILEAREA, $document->issueid);
            $documents++;
        }

        $rows = 0;
        $orphans = self::signature_rows();
        if ($orphans) {
            $issueids = array_values(array_unique(array_map(function($row) {
                return (int) $row->issueid;
            }, $orphans)));
            $DB->delete_records_list(signature_log::TABLE, 'issueid', $issueids);
            $rows = count($orphans);
        }

        return ['documents' => $documents, 'rows' => $rows];
    }
}
