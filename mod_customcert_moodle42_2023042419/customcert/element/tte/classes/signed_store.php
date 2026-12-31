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
 * What is kept is whatever has been signed so far, partial or complete: officials sign
 * on their own days, and the document the first one produced has to survive until the
 * next one signs it. So a file here is not a claim that the certificate is valid -
 * only the signed rows of customcert_tte_signature say that, and signing_progress is
 * what reads them. Nothing may treat the existence of this file as proof again.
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
            $issueid, 'id ASC', false);

        // The newest, where an ordinary issue has exactly one. Two can exist only if a
        // store was interrupted between writing the replacement and clearing what it
        // replaced, and then the newest is the one with the extra signature on it - the
        // older one is the superseded document the swap was in the middle of removing.
        return $files ? end($files) : null;
    }

    /**
     * Keeps the document an issued certificate has been signed into so far.
     *
     * Partial or complete, it is the base the next official in the chain signs; whether
     * the chain is finished is read from the signature rows, never from this file.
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
        $target = clean_filename($filename !== '' ? $filename : 'certificate.pdf');

        // Written first, under a name of its own, and only then does the old document go.
        // This used to delete the area and then create the file, which is one order of
        // operations too optimistic: a full disk, a file store that refuses the write, any
        // exception at all between the two, and the certificate the previous official
        // signed was gone while the one meant to replace it was never written. There is no
        // second copy of a signed document anywhere - it cannot be rendered again, and
        // BSrE will not sign it a second time - so that window had nothing on the far side
        // of it.
        $incoming = $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => self::FILEAREA,
            'itemid' => $issueid,
            'filepath' => '/',
            // static::, not self::: self:: does not late-static-bind, so a subclass
            // standing in for this name - which is how the test stages a write that fails -
            // would never be reached and the test would be watching the real thing while
            // believing otherwise. The same trap the signing session carries notes about.
            'filename' => static::incoming_filename(),
            'mimetype' => 'application/pdf',
        ], $content);

        // An issue holds exactly one document at a time: each official signs the previous
        // one's work, so the new version supersedes it rather than joining it. By here the
        // replacement is safely written, so the delete can only lose a superseded file.
        foreach ($fs->get_area_files($context->id, self::COMPONENT, self::FILEAREA, $issueid,
                'itemid', false) as $file) {
            if ($file->get_id() != $incoming->get_id()) {
                $file->delete();
            }
        }

        // Last, because a rename onto a name still in use would fail. Everything that held
        // that name is gone by now.
        $incoming->rename('/', $target);

        return $incoming;
    }

    /**
     * Returns the temporary name a document is written under before it supersedes the old one.
     *
     * Random, so that two requests storing for the same issue at once cannot collide on it.
     * They are not supposed to be able to - signing holds a lock per issue and element -
     * but a name that only works while that stays true is a trap for whoever changes it.
     *
     * @return string
     */
    protected static function incoming_filename(): string {
        return 'incoming-' . random_string(16) . '.pdf';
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
