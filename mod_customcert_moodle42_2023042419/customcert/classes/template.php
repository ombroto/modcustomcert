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
 * Class represents a customcert template.
 *
 * @package    mod_customcert
 * @copyright  2016 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// ---------------------------------------------------------------------------------
// TTE DEPLOYMENT WARNING - this file is not stock mod_customcert.
//
// get_signed_certificate() serves the stored, fully signed PDF when there is
// one and a watermarked PREVIEW when there is not. It no longer calls the signing
// service on a learner's behalf - BSrE forbids storing the passphrase that would
// take, so only an official can trigger a signature now.
//
// Upgrading mod_customcert overwrites this file and silently restores the unheld
// email: learners then receive, and are marked emailed = 1 for, a PDF watermarked
// "BELUM DITANDATANGANI SECARA ELEKTRONIK - DOKUMEN INI BUKAN SERTIFIKAT SAH", with
// no error anywhere and nothing left to correct it. The other three files changed for
// the TTE signing chain are:
//
//   - classes/task/email_certificate_task.php
//   - classes/task/issue_certificates_task.php
//   - classes/external.php
//
// See DEPLOY-TTE.md in the plugin root before upgrading.
// ---------------------------------------------------------------------------------

namespace mod_customcert;

/**
 * Class represents a customcert template.
 *
 * @package    mod_customcert
 * @copyright  2016 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class template {

    /**
     * @var \stdClass|null The issue the render under way is for, while one is under way.
     *
     * Elements are handed the user, not the issue, and several of them then look the issue
     * up from the user alone. customcert_issues has no unique index on
     * (userid, customcertid) and the issuing task can run twice, so that lookup can answer
     * with a different issue from the one the caller is rendering - and the code or QR code
     * printed on the document would then name the other certificate. Printed once into a
     * signed PDF, it cannot be corrected.
     *
     * Set for the length of one render and cleared afterwards, so an element asking about
     * it outside a render gets nothing rather than a stale answer. See current_issue().
     */
    protected static $renderissue = null;

    /**
     * @var int $id The id of the template.
     */
    protected $id;

    /**
     * @var string $name The name of this template
     */
    protected $name;

    /**
     * @var int $contextid The context id of this template
     */
    protected $contextid;

    /**
     * The constructor.
     *
     * @param \stdClass $template
     */
    public function __construct($template) {
        $this->id = $template->id;
        $this->name = $template->name;
        $this->contextid = $template->contextid;
    }

    /**
     * Handles saving data.
     *
     * @param \stdClass $data the template data
     */
    public function save($data) {
        global $DB;

        $savedata = new \stdClass();
        $savedata->id = $this->id;
        $savedata->name = $data->name;
        $savedata->timemodified = time();

        $DB->update_record('customcert_templates', $savedata);

        // Only trigger event if the name has changed.
        if ($this->get_name() != $data->name) {
            \mod_customcert\event\template_updated::create_from_template($this)->trigger();
        }
    }

    /**
     * Handles adding another page to the template.
     *
     * @param bool $triggertemplateupdatedevent
     * @return int the id of the page
     */
    public function add_page(bool $triggertemplateupdatedevent = true) {
        global $DB;

        // Set the page number to 1 to begin with.
        $sequence = 1;
        // Get the max page number.
        $sql = "SELECT MAX(sequence) as maxpage
                  FROM {customcert_pages} cp
                 WHERE cp.templateid = :templateid";
        if ($maxpage = $DB->get_record_sql($sql, ['templateid' => $this->id])) {
            $sequence = $maxpage->maxpage + 1;
        }

        // New page creation.
        $page = new \stdClass();
        $page->templateid = $this->id;
        $page->width = '210';
        $page->height = '297';
        $page->sequence = $sequence;
        $page->timecreated = time();
        $page->timemodified = $page->timecreated;

        // Insert the page.
        $pageid = $DB->insert_record('customcert_pages', $page);

        $page->id = $pageid;

        \mod_customcert\event\page_created::create_from_page($page, $this)->trigger();

        if ($triggertemplateupdatedevent) {
            \mod_customcert\event\template_updated::create_from_template($this)->trigger();
        }

        return $page->id;
    }

    /**
     * Handles saving page data.
     *
     * @param \stdClass $data the template data
     */
    public function save_page($data) {
        global $DB;

        // Set the time to a variable.
        $time = time();

        // Get the existing pages and save the page data.
        if ($pages = $DB->get_records('customcert_pages', ['templateid' => $data->tid])) {
            // Loop through existing pages.
            foreach ($pages as $page) {
                // Only update if there is a difference.
                if ($this->has_page_been_updated($page, $data)) {
                    $width = 'pagewidth_' . $page->id;
                    $height = 'pageheight_' . $page->id;
                    $leftmargin = 'pageleftmargin_' . $page->id;
                    $rightmargin = 'pagerightmargin_' . $page->id;

                    $p = new \stdClass();
                    $p->id = $page->id;
                    $p->width = $data->$width;
                    $p->height = $data->$height;
                    $p->leftmargin = $data->$leftmargin;
                    $p->rightmargin = $data->$rightmargin;
                    $p->timemodified = $time;

                    // Update the page.
                    $DB->update_record('customcert_pages', $p);

                    // Calling code is expected to trigger template_updated
                    // after this method.
                    \mod_customcert\event\page_updated::create_from_page($p, $this)->trigger();
                }
            }
        }
    }

    /**
     * Handles deleting the template.
     *
     * @return bool return true if the deletion was successful, false otherwise
     */
    public function delete() {
        global $DB;

        // Delete the pages.
        if ($pages = $DB->get_records('customcert_pages', ['templateid' => $this->id])) {
            foreach ($pages as $page) {
                $this->delete_page($page->id, false);
            }
        }

        // Now, finally delete the actual template.
        if (!$DB->delete_records('customcert_templates', ['id' => $this->id])) {
            return false;
        }

        \mod_customcert\event\template_deleted::create_from_template($this)->trigger();

        return true;
    }

    /**
     * Handles deleting a page from the template.
     *
     * @param int $pageid the template page
     * @param bool $triggertemplateupdatedevent False if page is being deleted
     * during deletion of template.
     */
    public function delete_page(int $pageid, bool $triggertemplateupdatedevent = true): void {
        global $DB;

        // Get the page.
        $page = $DB->get_record('customcert_pages', ['id' => $pageid], '*', MUST_EXIST);

        // Deleting a page takes its elements with it, so a page carrying an official is a
        // way of deleting that official. See has_signed_certificates().
        $this->refuse_signed_chain_change($this->page_carries_a_signature((int) $page->id));

        // The element may have some extra tasks it needs to complete to completely delete itself.
        if ($elements = $DB->get_records('customcert_elements', ['pageid' => $page->id])) {
            foreach ($elements as $element) {
                // Get an instance of the element class.
                if ($e = \mod_customcert\element_factory::get_element_instance($element)) {
                    $e->delete();
                } else {
                    // The plugin files are missing, so just remove the entry from the DB.
                    $DB->delete_records('customcert_elements', ['id' => $element->id]);
                }
            }
        }

        // Delete this page.
        $DB->delete_records('customcert_pages', ['id' => $page->id]);

        \mod_customcert\event\page_deleted::create_from_page($page, $this)->trigger();

        // Now we want to decrease the page number values of
        // the pages that are greater than the page we deleted.
        $sql = "UPDATE {customcert_pages}
                   SET sequence = sequence - 1
                 WHERE templateid = :templateid
                   AND sequence > :sequence";
        $DB->execute($sql, ['templateid' => $this->id, 'sequence' => $page->sequence]);

        if ($triggertemplateupdatedevent) {
            \mod_customcert\event\template_updated::create_from_template($this)->trigger();
        }
    }

    /**
     * Handles deleting an element from the template.
     *
     * @param int $elementid the template page
     */
    public function delete_element($elementid) {
        global $DB;

        // Ensure element exists and delete it.
        $element = $DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST);

        // Deleting an official from a signed chain leaves the signatures they applied on
        // record belonging to nobody. See has_signed_certificates().
        $this->refuse_signed_chain_change($element->element === 'tte');

        // Get an instance of the element class.
        if ($e = \mod_customcert\element_factory::get_element_instance($element)) {
            $e->delete();
        } else {
            // The plugin files are missing, so just remove the entry from the DB.
            $DB->delete_records('customcert_elements', ['id' => $elementid]);
        }

        // Now we want to decrease the sequence numbers of the elements
        // that are greater than the element we deleted.
        $sql = "UPDATE {customcert_elements}
                   SET sequence = sequence - 1
                 WHERE pageid = :pageid
                   AND sequence > :sequence";
        $DB->execute($sql, ['pageid' => $element->pageid, 'sequence' => $element->sequence]);

        \mod_customcert\event\template_updated::create_from_template($this)->trigger();
    }

    /**
     * Generate the PDF for the template.
     *
     * @param bool $preview true if it is a preview, false otherwise
     * @param int|null $userid the id of the user whose certificate we want to view
     * @param bool $return Do we want to return the contents of the PDF?
     * @param bool $forsigning true to return the raw rendered document for the signing
     *        service, skipping both the stored signed file and the PREVIEW watermark.
     *        Only \customcertelement_tte\signing_session may pass this: it is the one
     *        path that is allowed to see an unfinished certificate unmarked, because
     *        what it renders is about to become the legally signed document and a
     *        watermark stamped on it now would be signed into it forever. $preview stays
     *        false so the TTE elements render for real instead of their placeholder.
     *        Refused unless $return is true: these bytes may never be streamed out.
     * @param int|null $issueid the issue being rendered, when the caller already knows
     *        which one it is. Left out, the learner's newest issue is the one answered for,
     *        which is what the learner's own download has always done.
     * @return string|void Can return the PDF in string format if specified.
     */
    public function generate_pdf(bool $preview = false, ?int $userid = null, bool $return = false,
            bool $forsigning = false, ?int $issueid = null) {
        global $CFG, $DB, $USER;

        // $forsigning is a bypass of the watermark guard, so it may only ever feed a
        // caller that takes the bytes in hand. Streaming them would put the unwatermarked,
        // unsigned document straight in front of a browser, which is the one thing the
        // watermark exists to prevent.
        if ($forsigning && !$return) {
            throw new \coding_exception('generate_pdf() may only render for signing when the content is returned');
        }

        if (empty($userid)) {
            $user = $USER;
        } else {
            $user = \core_user::get_user($userid);
        }

        require_once($CFG->libdir . '/pdflib.php');
        require_once($CFG->dirroot . '/mod/customcert/lib.php');

        // Get the pages for the template, there should always be at least one page for each template.
        if ($pages = $DB->get_records('customcert_pages', ['templateid' => $this->id], 'sequence ASC')) {
            // Create the pdf object.
            $pdf = new \pdf();

            $customcert = $DB->get_record('customcert', ['templateid' => $this->id]);

            // I want to have my digital diplomas without having to change my preferred language.
            $userlang = $USER->lang ?? current_language();

            // Check the $customcert exists as it is false when previewing from mod/customcert/manage_templates.php.
            if ($customcert) {
                $forcelang = mod_customcert_force_current_language($customcert->language);
                if (!empty($forcelang)) {
                    // This is a failsafe -- if an exception triggers during the template rendering, this should still execute.
                    // Preventing a user from getting trapped with the wrong language.
                    \core_shutdown_manager::register_function('force_current_language', [$userlang]);
                }
            }

            // If the template belongs to a certificate then we need to check what permissions we set for it.
            // A certificate that is going to be signed is the exception: SetProtection encrypts the
            // document, and an encrypted page cannot be drawn on, so the signing service fails with an
            // internal error the moment it tries to stamp a visible signature onto it. The signature is
            // a stronger guarantee than the protection flags anyway - it detects any change to the file,
            // rather than politely asking readers not to make one.
            if (!empty($customcert->protection) && !$this->has_tte_element()) {
                $protection = explode(', ', $customcert->protection);
                $pdf->SetProtection($protection);
            }

            if (empty($customcert->deliveryoption)) {
                $deliveryoption = certificate::DELIVERY_OPTION_INLINE;
            } else {
                $deliveryoption = $customcert->deliveryoption;
            }

            // Remove full-stop at the end, if it exists, to avoid "..pdf" being created and being filtered by clean_filename.
            $filename = rtrim(format_string($this->name, true, ['context' => $this->get_context()]), '.');

            $pdf->setPrintHeader(false);
            $pdf->setPrintFooter(false);
            $pdf->SetTitle($filename);
            $pdf->SetAutoPageBreak(true, 0);

            // This is the logic the TCPDF library uses when processing the name. This makes names
            // such as 'الشهادة' become empty, so set a default name in these cases.
            $filename = preg_replace('/[\s]+/', '_', $filename);
            $filename = preg_replace('/[^a-zA-Z0-9_\.-]/', '', $filename);

            if (empty($filename)) {
                $filename = get_string('certificate', 'customcert');
            }

            $filename = clean_filename($filename . '.pdf');

            // A certificate that is already signed in full is handed over as it stands,
            // before a single element is rendered. Rendering it first and then throwing
            // the drawing away - which is what the block at the end of this method used
            // to do on its own - costs more than wasted work: an element may hand out
            // something it cannot take back. The number element allocates the next number
            // in its series the moment it is rendered, so every download of an already
            // signed certificate burnt another number, and the series ran away from the
            // certificates that were actually issued.
            if (!$preview && !$forsigning && $this->has_tte_element()) {
                $issue = $this->find_issue($user, $customcert, $issueid);
                $stored = $issue
                    ? \customcertelement_tte\signing_progress::completed_document(
                        $this->get_context(), (int) $this->id, (int) $issue->id)
                    : null;

                if ($stored) {
                    // The language was forced for the rendering that is not going to
                    // happen, so put it back before leaving by this door too.
                    if ($customcert && $userlang != $customcert->language) {
                        mod_customcert_force_current_language($userlang);
                    }

                    $content = $stored->get_content();

                    if ($return) {
                        return $content;
                    }

                    certificate::send_pdf_content($content, $filename, $deliveryoption);
                    return;
                }
            }

            // The issue this render is for, for the elements that print something naming
            // the certificate. See current_issue().
            if ($issueid !== null) {
                self::$renderissue = $this->find_issue($user, $customcert, $issueid) ?: null;
            }

            try {
                // Loop through the pages and display their content.
                // If a TTE (electronic signature) element is found, remember it so the
                // complete document can be sent for signing once all pages are rendered.
                $ttesigners = [];
                foreach ($pages as $page) {
                    // Add the page to the PDF.
                    if ($page->width > $page->height) {
                        $orientation = 'L';
                    } else {
                        $orientation = 'P';
                    }
                    $pdf->AddPage($orientation, [$page->width, $page->height]);
                    $pdf->SetMargins($page->leftmargin, 0, $page->rightmargin);
                    // Get the elements for the page.
                    if ($elements = $DB->get_records('customcert_elements', ['pageid' => $page->id], 'sequence ASC')) {
                        // Loop through and display.
                        foreach ($elements as $element) {
                            // Get an instance of the element class.
                            if ($e = \mod_customcert\element_factory::get_element_instance($element)) {
                                $e->render($pdf, $preview, $user);
                                if ($e instanceof \customcertelement_tte\element) {
                                    // Every one of them, in the order the designer arranged
                                    // them. Keeping only the last would silently drop the
                                    // other officials the certificate was meant to carry.
                                    $ttesigners[] = $e;
                                }
                            }
                        }
                    }
                }

                // Check the $customcert exists as it is false when previewing from mod/customcert/manage_templates.php.
                if ($customcert) {
                    // We restore original language.
                    if ($userlang != $customcert->language) {
                        mod_customcert_force_current_language($userlang);
                    }
                }

                // A TTE element makes the certificate legally signed, and only the official's
                // signing session can do that. Everyone else gets the stored signed file or a
                // watermarked preview. Skip this while previewing the template: the TTE element
                // already draws a placeholder for that case, and skip it for the signing
                // session, which needs the document as rendered so the service can sign it.
                if ($ttesigners && !$preview && !$forsigning) {
                    $content = $this->get_certificate_document($pdf, $user, $customcert, $issueid);

                    if ($return) {
                        return $content;
                    }

                    certificate::send_pdf_content($content, $filename, $deliveryoption);
                    return;
                }

                if ($return) {
                    return $pdf->Output('', 'S');
                }

                $pdf->Output($filename, $deliveryoption);
            } finally {
                // However this render leaves - returned bytes, streamed file, or an
                // exception from an element - the issue it was for is not left behind for
                // the next one to read. See current_issue().
                self::$renderissue = null;
            }
        }
    }

    /**
     * Handles copying this template into another.
     *
     * @param object $copytotemplate The template instance to copy to
     */
    public function copy_to_template($copytotemplate) {
        global $DB;

        $copytotemplateid = $copytotemplate->get_id();

        // Loading a template adds every page and element it has to the destination, which
        // on a template with signed certificates means adding officials to a chain that
        // has closed. Refused whole, because there is no part of it that does not.
        // See has_signed_certificates().
        if ($copytotemplate->has_signed_certificates()) {
            throw new \moodle_exception('cannotloadoversignedchain', 'customcert', '',
                null, 'templateid ' . $copytotemplateid);
        }

        // Get the pages for the template, there should always be at least one page for each template.
        if ($templatepages = $DB->get_records('customcert_pages', ['templateid' => $this->id])) {
            // Loop through the pages.
            foreach ($templatepages as $templatepage) {
                $page = clone($templatepage);
                $page->templateid = $copytotemplateid;
                $page->timecreated = time();
                $page->timemodified = $page->timecreated;
                // Insert into the database.
                $page->id = $DB->insert_record('customcert_pages', $page);
                \mod_customcert\event\page_created::create_from_page($page, $copytotemplate)->trigger();
                // Now go through the elements we want to load.
                if ($templateelements = $DB->get_records('customcert_elements', ['pageid' => $templatepage->id])) {
                    foreach ($templateelements as $templateelement) {
                        $element = clone($templateelement);
                        $element->pageid = $page->id;
                        $element->timecreated = time();
                        $element->timemodified = $element->timecreated;
                        // Ok, now we want to insert this into the database.
                        $element->id = $DB->insert_record('customcert_elements', $element);
                        // Load any other information the element may need to for the template.
                        if ($e = \mod_customcert\element_factory::get_element_instance($element)) {
                            if (!$e->copy_element($templateelement)) {
                                // Failed to copy - delete the element.
                                $e->delete();
                            } else {
                                \mod_customcert\event\element_created::create_from_element($e)->trigger();
                            }
                        }
                    }
                }
            }

            // Trigger event if loading a template in a course module instance.
            // (No event triggered if copying a system-wide template as
            // create() triggers this).
            if ($copytotemplate->get_context() != \context_system::instance()) {
                \mod_customcert\event\template_updated::create_from_template($copytotemplate)->trigger();
            }
        }
    }

    /**
     * Returns the issue the render under way is for, when a caller named one.
     *
     * Read by the elements that print something identifying the certificate - the code and
     * the QR code - so they name the issue being rendered rather than whichever of the
     * learner's issues their own query answers with. Null outside a render, and null when
     * the caller did not name an issue, in which case those elements fall back to the
     * lookup they have always done.
     *
     * @return \stdClass|null the issue row
     */
    public static function current_issue(): ?\stdClass {
        return self::$renderissue;
    }

    /**
     * Whether any certificate this template has issued carries a signature.
     *
     * ---------------------------------------------------------------------------------
     * TTE RULE - a signed chain is not rearranged
     * ---------------------------------------------------------------------------------
     * The officials who signed a certificate signed it in an order the document itself
     * records, one signature wrapped around the last. A template whose certificates are
     * signed therefore cannot have its signing chain rearranged: the documents already
     * delivered cannot be made to agree with a different chain, and the next certificate
     * issued would close a chain that does not match the ones before it.
     *
     * Worse, before this guard existed the editing operations did real damage. Moving a
     * TTE element to the front made it order 1 for every certificate the template had
     * ever issued, adding one reopened a chain that had closed, and deleting one left
     * signatures on record belonging to nobody. The answer to wanting a different chain
     * is a new template, which leaves what was signed alone.
     *
     * The bulk paths are untouched on purpose, as everywhere else in this plugin:
     * deleting the activity, resetting the course and erasing a learner's data are
     * deliberate administrative acts with their own confirmation. This guard is only
     * about editing a live template under signed certificates.
     *
     * class_exists() because mod_customcert ships without this subplugin.
     *
     * See DEPLOY-TTE.md in the plugin root before upgrading.
     * ---------------------------------------------------------------------------------
     *
     * @return bool false on a site without the subplugin
     */
    public function has_signed_certificates(): bool {
        if (!class_exists('\customcertelement_tte\signing_progress')) {
            return false;
        }

        return \customcertelement_tte\signing_progress::template_has_signatures($this->id);
    }

    /**
     * Refuses an edit that would rearrange a signing chain that has already been signed.
     *
     * Asked of the operation itself rather than of the page that offers it, so a request
     * posted straight at edit.php is refused the same way the button being absent would
     * refuse it. See has_signed_certificates() for why.
     *
     * @param bool $touchesthechain whether this edit would change which officials sign, or in what order
     * @throws \moodle_exception when the chain has been signed
     */
    protected function refuse_signed_chain_change(bool $touchesthechain): void {
        if ($touchesthechain && $this->has_signed_certificates()) {
            throw new \moodle_exception('cannoteditsignedchain', 'customcert', '',
                null, 'templateid ' . $this->id);
        }
    }

    /**
     * Whether a page of this template carries a TTE signing element.
     *
     * @param int $pageid the customcert_pages id
     * @return bool
     */
    protected function page_carries_a_signature(int $pageid): bool {
        global $DB;

        return $DB->record_exists('customcert_elements', ['pageid' => $pageid, 'element' => 'tte']);
    }

    /**
     * Whether any page of this template carries a TTE signing element.
     *
     * Asked before the pages are rendered, because whether the document may be
     * encrypted has to be settled before anything is written into it.
     *
     * @return bool
     */
    public function has_tte_element(): bool {
        global $DB;

        $sql = "SELECT 1
                  FROM {customcert_elements} ce
                  JOIN {customcert_pages} cp
                    ON ce.pageid = cp.id
                 WHERE cp.templateid = :templateid
                   AND ce.element = :element";

        return $DB->record_exists_sql($sql, ['templateid' => $this->id, 'element' => 'tte']);
    }

    /**
     * Finds the issue a render is for, when there is one.
     *
     * The one reader of this is whether a signed document exists, and both doors that ask
     * - the early handover before the pages are drawn and the fallback after - have to
     * resolve the same issue or they will disagree about the same certificate.
     *
     * @param \stdClass $user the user the certificate is for
     * @param \stdClass|false $customcert the activity, or false when previewing a template
     * @param int|null $issueid the issue the caller named, when it named one
     * @return \stdClass|false the issue row, or false when this render has no issue behind it
     */
    protected function find_issue(\stdClass $user, $customcert, ?int $issueid = null) {
        global $DB;

        if (!$customcert) {
            return false;
        }

        if ($issueid !== null) {
            // Matched on the learner and the activity as well as the id, so a caller that
            // names an issue belonging to someone else gets the watermark rather than
            // another learner's signed certificate.
            return $DB->get_record('customcert_issues',
                ['id' => $issueid, 'customcertid' => $customcert->id, 'userid' => $user->id]);
        }

        $issues = $DB->get_records('customcert_issues',
            ['customcertid' => $customcert->id, 'userid' => $user->id], 'id DESC', '*', 0, 1);

        return $issues ? reset($issues) : false;
    }

    /**
     * Returns the bytes a learner is handed for a certificate carrying a TTE element.
     *
     * A learner's download never signs. Signing needs the official's own passphrase, which
     * only the signing session has, so the only signed document that can exist here is one
     * already stored. Everything short of a fully signed document gets the PREVIEW marks
     * instead, so nobody mistakes an unsigned page for the legal one.
     *
     * A caller that already knows which issue it is rendering says so, and then that issue
     * is the one answered for. Without it the learner's newest issue is used, which is all
     * the learner's own download has to go on. The difference is not academic:
     * customcert_issues has no unique index on (userid, customcertid) and the issuing task
     * calls duplicates a race condition, so a learner can hold a finished issue and a newer
     * unsigned one at the same time. A caller that validated one issue and then rendered
     * the other would attach the PREVIEW copy to a certificate it had just declared valid.
     *
     * @param \pdf $pdf the rendered, unsigned certificate
     * @param \stdClass $user the user the certificate belongs to
     * @param \stdClass|false $customcert the certificate activity, false when there is none
     * @param int|null $issueid the issue being rendered, when the caller knows which it is
     * @return string the PDF bytes
     */
    protected function get_certificate_document(\pdf $pdf, \stdClass $user, $customcert,
            ?int $issueid = null): string {

        $context = $this->get_context();
        $issue = $this->find_issue($user, $customcert, $issueid);

        if ($issue) {
            // The one rule, read from the one place that holds it, so this reader and the
            // email task cannot disagree about whether a document is valid.
            $stored = \customcertelement_tte\signing_progress::completed_document(
                $context, (int) $this->id, (int) $issue->id);

            if ($stored) {
                return $stored->get_content();
            }
        }

        \customcertelement_tte\watermark::apply($pdf);

        return $pdf->Output('', 'S');
    }

    /**
     * Handles moving an item on a template.
     *
     * @param string $itemname the item we are moving
     * @param int $itemid the id of the item
     * @param string $direction the direction
     */
    public function move_item($itemname, $itemid, $direction) {
        global $DB;

        $table = 'customcert_';
        if ($itemname == 'page') {
            $table .= 'pages';
        } else { // Must be an element.
            $table .= 'elements';
        }

        if ($moveitem = $DB->get_record($table, ['id' => $itemid])) {
            // Check which direction we are going.
            if ($direction == 'up') {
                $sequence = $moveitem->sequence - 1;
            } else { // Must be down.
                $sequence = $moveitem->sequence + 1;
            }

            // Get the item we will be swapping with. Make sure it is related to the same template (if it's
            // a page) or the same page (if it's an element).
            if ($itemname == 'page') {
                $params = ['templateid' => $moveitem->templateid];
            } else { // Must be an element.
                $params = ['pageid' => $moveitem->pageid];
            }
            $swapitem = $DB->get_record($table, $params + ['sequence' => $sequence]);
        }

        // Check that there is an item to move, and an item to swap it with.
        if ($moveitem && !empty($swapitem)) {
            // Only a move that reorders the chain itself: swapping two decorations on a
            // signed template changes nothing about who signs, and the signed documents
            // are never rendered again. Pages are checked because the chain reads pages
            // first and elements second, so moving a page moves every official on it.
            $this->refuse_signed_chain_change($itemname == 'page'
                ? $this->page_carries_a_signature((int) $moveitem->id)
                    || $this->page_carries_a_signature((int) $swapitem->id)
                : $moveitem->element === 'tte' || $swapitem->element === 'tte');

            $DB->set_field($table, 'sequence', $swapitem->sequence, ['id' => $moveitem->id]);
            $DB->set_field($table, 'sequence', $moveitem->sequence, ['id' => $swapitem->id]);

            \mod_customcert\event\template_updated::create_from_template($this)->trigger();
        }
    }

    /**
     * Returns the id of the template.
     *
     * @return int the id of the template
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * Returns the name of the template.
     *
     * @return string the name of the template
     */
    public function get_name() {
        return $this->name;
    }

    /**
     * Returns the context id.
     *
     * @return int the context id
     */
    public function get_contextid() {
        return $this->contextid;
    }

    /**
     * Returns the context id.
     *
     * @return \context the context
     */
    public function get_context() {
        return \context::instance_by_id($this->contextid);
    }

    /**
     * Returns the context id.
     *
     * @return \context_module|null the context module, null if there is none
     */
    public function get_cm() {
        $context = $this->get_context();
        if ($context->contextlevel === CONTEXT_MODULE) {
            return get_coursemodule_from_id('customcert', $context->instanceid, 0, false, MUST_EXIST);
        }

        return null;
    }

    /**
     * Ensures the user has the proper capabilities to manage this template.
     *
     * @throws \required_capability_exception if the user does not have the necessary capabilities (ie. Fred)
     */
    public function require_manage() {
        require_capability('mod/customcert:manage', $this->get_context());
    }

    /**
     * Creates a template.
     *
     * @param string $templatename the name of the template
     * @param int $contextid the context id
     * @return \mod_customcert\template the template object
     */
    public static function create($templatename, $contextid) {
        global $DB;

        $template = new \stdClass();
        $template->name = $templatename;
        $template->contextid = $contextid;
        $template->timecreated = time();
        $template->timemodified = $template->timecreated;
        $template->id = $DB->insert_record('customcert_templates', $template);

        $template = new \mod_customcert\template($template);

        \mod_customcert\event\template_created::create_from_template($template)->trigger();

        return $template;
    }

    /**
     * Checks if a page has been updated given form information
     *
     * @param \stdClass $page
     * @param \stdClass $formdata
     * @return bool
     */
    private function has_page_been_updated($page, $formdata): bool {
        $width = 'pagewidth_' . $page->id;
        $height = 'pageheight_' . $page->id;
        $leftmargin = 'pageleftmargin_' . $page->id;
        $rightmargin = 'pagerightmargin_' . $page->id;

        if ($page->width != $formdata->$width) {
            return true;
        }

        if ($page->height != $formdata->$height) {
            return true;
        }

        if ($page->leftmargin != $formdata->$leftmargin) {
            return true;
        }

        if ($page->rightmargin != $formdata->$rightmargin) {
            return true;
        }

        return false;
    }
}
