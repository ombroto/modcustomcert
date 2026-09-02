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
 * Keeps the signed PDF a certificate was issued as.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Keeps the signed PDF a certificate was issued as.
 *
 * A signed certificate is not reproducible: every trip to the TTE service spends a
 * signing operation and stamps a different time, so the document a learner was given
 * only stays that document if it is kept. Keeping it is also what lets the QR code
 * printed inside it lead back to the very file it was printed in.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signed_store {

    /** @var string the component the stored files belong to. */
    const COMPONENT = 'customcertelement_tte';

    /** @var string the file area holding one signed PDF per issue. */
    const FILEAREA = 'signedcertificate';

    /**
     * Returns the signed PDF kept for an issued certificate, if there is one.
     *
     * @param \context $context the certificate activity context
     * @param int $issueid the customcert_issues id
     * @return \stored_file|null
     */
    public static function get(\context $context, int $issueid): ?\stored_file {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $files = get_file_storage()->get_area_files($context->id, self::COMPONENT, self::FILEAREA,
            $issueid, 'itemid', false);

        return $files ? reset($files) : null;
    }

    /**
     * Keeps the signed PDF an issued certificate was handed out as.
     *
     * @param \context $context the certificate activity context
     * @param int $issueid the customcert_issues id
     * @param string $filename the certificate filename
     * @param string $content the signed PDF bytes
     * @return \stored_file
     */
    public static function store(\context $context, int $issueid, string $filename, string $content): \stored_file {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $fs = get_file_storage();

        // An issue holds exactly one signed document, so anything already there is a
        // leftover from a failed attempt rather than a second version to keep.
        $fs->delete_area_files($context->id, self::COMPONENT, self::FILEAREA, $issueid);

        return $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => self::FILEAREA,
            'itemid' => $issueid,
            'filepath' => '/',
            'filename' => clean_filename($filename !== '' ? $filename : 'certificate.pdf'),
            'mimetype' => 'application/pdf',
        ], $content);
    }

    /**
     * Removes the signed PDF kept for an issued certificate.
     *
     * @param \context $context the certificate activity context
     * @param int $issueid the customcert_issues id
     */
    public static function delete(\context $context, int $issueid): void {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        get_file_storage()->delete_area_files($context->id, self::COMPONENT, self::FILEAREA, $issueid);
    }
}
