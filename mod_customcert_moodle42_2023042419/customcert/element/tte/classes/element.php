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
 * This file contains the customcert element TTE's core interaction API.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * The customcert element TTE's core interaction API.
 *
 * Unlike most elements, this one does not draw anything permanent onto the
 * final PDF itself. It only stores who must sign the certificate (NIK and
 * passphrase) and how (visible/invisible). The actual signing happens once
 * for the whole document in \mod_customcert\template::generate_pdf(), after
 * all pages and elements have been rendered, because the signing API needs
 * the complete PDF rather than a single page.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element extends \mod_customcert\element {

    /**
     * This function renders the form elements when adding a customcert element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function render_form_elements($mform) {
        $mform->addElement('text', 'nik', get_string('nik', 'customcertelement_tte'));
        $mform->setType('nik', PARAM_TEXT);
        $mform->addRule('nik', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('nik', 'nik', 'customcertelement_tte');

        $ttedata = json_decode((string) $this->get_data());
        $nik = (string) ($ttedata->nik ?? '');

        if ($this->nik_is_locked($nik)) {
            // hardFreeze alone would drop the field from the submitted data, so the
            // value has to be pinned as a constant for save_unique_data to still see it.
            $mform->hardFreeze('nik');
            $mform->setConstant('nik', $nik);
            $mform->addElement('static', 'niklockednotice', '',
                \html_writer::div(get_string('niklocked', 'customcertelement_tte'), 'text-muted'));
        }

        // Who may open the passphrase link. The token says which element is being
        // signed; this says who is allowed to sign it. An email address or a username
        // is typed rather than picked from a list, because core's user selector runs
        // through core_user_search_identity and needs moodle/user:viewalldetails in the
        // system context - a manager-only capability - while this form is also used by
        // editing teachers, for whom the selector would simply never find anyone.
        $mform->addElement('text', 'signeruser', get_string('signeruser', 'customcertelement_tte'),
            ['size' => 50]);
        $mform->setType('signeruser', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('signeruser', 'signeruser', 'customcertelement_tte');

        $signerlocked = $this->signer_user_is_locked();

        if (!$signerlocked) {
            // Not added when the field is frozen. A rule on a field nobody can type in
            // would make an element whose bound account has since been deleted
            // impossible to save at all, and so impossible to repair.
            $mform->addRule('signeruser', get_string('required'), 'required', null, 'client');

            // A no-submit button, so pressing it redraws the form with the answer and
            // keeps everything else the operator has typed. It is a convenience, not the
            // gate: validate_form_elements() is what nothing gets past, and it runs
            // whether or not this was ever pressed.
            $mform->registerNoSubmitButton('signerusercheck');
            $mform->addElement('submit', 'signerusercheck',
                get_string('signerusercheck', 'customcertelement_tte'));
        } else {
            // Same pairing as the NIK above: hardFreeze on its own would drop the field
            // from the submitted data, so the value is pinned as a constant too.
            $mform->hardFreeze('signeruser');
            $mform->setConstant('signeruser', $this->bound_signer_identity());
        }

        $mform->addElement('static', 'signeruserstatus', '', '');

        $tampilanoptions = [
            'visible' => get_string('tampilanvisible', 'customcertelement_tte'),
            'invisible' => get_string('tampilaninvisible', 'customcertelement_tte'),
        ];
        $mform->addElement('select', 'tampilan', get_string('tampilan', 'customcertelement_tte'), $tampilanoptions);
        $mform->setDefault('tampilan', 'invisible');

        $mform->addElement('textarea', 'redaksi', get_string('redaksi', 'customcertelement_tte'),
            ['rows' => 4, 'cols' => 60]);
        $mform->setType('redaksi', PARAM_TEXT);
        $mform->addHelpButton('redaksi', 'redaksi', 'customcertelement_tte');

        $mform->addElement('text', 'signtext', get_string('signtext', 'customcertelement_tte'),
            ['size' => 60]);
        $mform->setType('signtext', PARAM_TEXT);
        $mform->addHelpButton('signtext', 'signtext', 'customcertelement_tte');
        $mform->hideIf('signtext', 'tampilan', 'eq', 'invisible');

        $mform->addElement('static', 'ttestatus',
            get_string('passphrasestatus', 'customcertelement_tte'), $this->render_status_panel());
        $mform->addHelpButton('ttestatus', 'passphrasestatus', 'customcertelement_tte');

        parent::render_form_elements($mform);

        // Nothing on the finished certificate is drawn by this element: the text is
        // never written and the QR is stamped by the signing service, which takes no
        // colour. Controls that cannot reach the output do not belong on the form.
        $mform->removeElement('font');
        $mform->removeElement('fontsize');
        $mform->removeElement('colour');

        // The parent form already provides the width, so only the height is missing.
        // It is added at the end and then moved up so both box dimensions sit together.
        \mod_customcert\element_helper::render_form_element_height($mform);
        $height = $mform->removeElement('height', false);
        $mform->insertElementBefore($height, 'refpoint');

        // Set after the parent, because the width element does not exist until then.
        $mform->setDefault('width', 30);
        $mform->setDefault('height', 30);
    }

    /**
     * Whether the signer NIK may no longer be changed on this element.
     *
     * Once a passphrase link has gone out, the NIK it was issued against is what the
     * official is being asked to vouch for, so it stops being editable. The one way
     * back is the service itself disowning the NIK - then no link could ever have
     * worked and the field has to stay open. A service that cannot be reached says
     * nothing either way, and leaves the field locked: a passing outage must not
     * become a way to swap the signing official.
     *
     * @param string $nik the NIK currently stored on the element
     * @return bool
     */
    protected function nik_is_locked(string $nik): bool {
        $record = signer_store::get_by_element((int) $this->get_id());

        if (!$record || empty($record->token)) {
            return false;
        }

        return api_client::user_is_registered($nik) !== false;
    }

    /**
     * Whether the signing account may no longer be changed on this element.
     *
     * It is locked from the moment a passphrase has been accepted. Without the lock an
     * editing teacher could point the element at a different account after the official
     * had already approved it, and the certificate's record of who signed would name
     * the wrong person - the misattribution this whole requirement exists to prevent.
     *
     * A row left over from before accounts were required is verified but names nobody,
     * and locking that would leave an element no one could ever repair.
     *
     * @return bool
     */
    protected function signer_user_is_locked(): bool {
        $record = signer_store::get_by_element((int) $this->get_id());

        return $record
            && $record->status === signer_store::STATUS_VERIFIED
            && signer_store::has_signer_user($record);
    }

    /**
     * Returns the text that identifies the account currently bound to this element.
     *
     * The username rather than the email address: it is what the operator can type back
     * in, and it does not change under them when the official updates their profile.
     *
     * @return string empty when no account is bound or the account has gone
     */
    protected function bound_signer_identity(): string {
        $user = signer_lookup::get_bound_user(signer_store::get_signer_userid((int) $this->get_id()));

        return $user ? (string) $user->username : '';
    }

    /**
     * Resolves typed text to an account.
     *
     * No caching here on purpose. edit_element.php validates on one element object and
     * then builds a second one to save with, so anything remembered on $this would be
     * thrown away between the two questions. signer_lookup holds the memo instead.
     *
     * @param string $query an email address or a username
     * @return \stdClass ->user and ->reason, as signer_lookup::resolve returns them
     */
    protected function resolve_signer(string $query): \stdClass {
        return signer_lookup::resolve($query);
    }

    /**
     * Returns the context of the template this element belongs to.
     *
     * @return int the context id
     */
    protected function get_template_contextid(): int {
        global $DB;

        return (int) $DB->get_field('customcert_templates', 'contextid',
            ['id' => $this->get_templateid()], MUST_EXIST);
    }

    /**
     * Returns the template this element belongs to, through its page.
     *
     * @return int the customcert_templates id
     */
    protected function get_templateid(): int {
        global $DB;

        return (int) $DB->get_field('customcert_pages', 'templateid',
            ['id' => $this->get_pageid()], MUST_EXIST);
    }

    /**
     * Whether a certificate of this element's template has already been signed.
     *
     * A new official cannot be added to a chain that has closed: the certificates already
     * delivered were signed by the officials the template named then, in the order the
     * document records, and they cannot be made to agree with a longer chain. Adding one
     * used to reopen every certificate the template had issued and put them back into a
     * queue. The answer is a new template; see \mod_customcert\template.
     *
     * @return bool
     */
    protected function template_is_signed(): bool {
        return signing_progress::template_has_signatures($this->get_templateid());
    }

    /**
     * Saves the element, then binds its passphrase link to the account that was typed.
     *
     * The binding is deliberately done after the parent rather than inside
     * save_unique_data(): a new element has no id until the parent has inserted it, and
     * the signer row is keyed by that id.
     *
     * @param \stdClass $data the form data
     * @return bool|int whatever the parent reports
     */
    public function save_form_elements($data) {
        // Belt and braces behind validate_form_elements(): nothing reaches here but a
        // validated form, and a new official on a signed chain must not get through by
        // some other door either. See template_is_signed().
        if (empty($this->get_id()) && $this->template_is_signed()) {
            throw new \moodle_exception('cannotaddsignedchain', 'customcertelement_tte');
        }

        $result = parent::save_form_elements($data);

        $this->persist_signer_user($data);

        return $result;
    }

    /**
     * Stores the user id of the account that may open this element's passphrase link.
     *
     * What is stored is the id, never the text that was typed. An email address is a
     * thing a person changes; the moment they did, text kept here would stop matching
     * them and the link would quietly belong to nobody.
     *
     * @param \stdClass $data the form data
     */
    protected function persist_signer_user($data): void {
        $elementid = (int) $this->get_id();

        if (empty($elementid) || $this->signer_user_is_locked()) {
            return;
        }

        $result = $this->resolve_signer((string) ($data->signeruser ?? ''));

        if ($result->user === null) {
            // validate_form_elements() refuses the save before this is reached, so
            // getting here means the form was bypassed. Leave the binding untouched
            // rather than clearing it: no account is not the same as a wrong one.
            return;
        }

        $newuserid = (int) $result->user->id;
        $previous = signer_store::set_signer_user($elementid, $newuserid);

        if ($previous !== $newuserid) {
            event\signer_user_set::create_for_element($elementid, $this->get_template_contextid(),
                $previous, $newuserid)->trigger();
        }
    }

    /**
     * Performs validation on the element values.
     *
     * @param array $data the submitted data
     * @param array $files the submitted files
     * @return array the validation errors
     */
    public function validate_form_elements($data, $files) {
        // Not delegating to the parent: it always validates a colour, and this form no
        // longer has that field, so the check would fail on something nobody can see.
        $errors = [];

        if ($this->showposxy) {
            $errors += \mod_customcert\element_helper::validate_form_element_position($data);
        }

        // Zero is not allowed for either: a box with no size cannot hold a signature.
        $errors += \mod_customcert\element_helper::validate_form_element_width($data, false);
        $errors += \mod_customcert\element_helper::validate_form_element_height($data, false);

        // Exactly sixteen digits, checked on the server. A NIK is a fixed-length
        // national identity number and the service answers "signer not registered" to
        // anything else - which arrives as a failure the official is blamed for, long
        // after the operator typed it, with nothing to say the number was simply the
        // wrong length. The field accepts whatever a keyboard produces, so the digits are
        // not assumed: a space pasted in from a spreadsheet is the usual cause.
        $nik = trim((string) ($data['nik'] ?? ''));
        if (!$this->nik_is_locked($nik) && !preg_match('/^[0-9]{16}$/', $nik)) {
            $errors['nik'] = get_string('nikinvalid', 'customcertelement_tte');
        }

        // A new official on a template whose certificates are already signed. Reported as
        // a form error rather than thrown, because the operator is standing in front of
        // the form and the thing they need is the sentence telling them to make a new
        // template. An existing element is left editable: changing its position or its
        // display has no effect on a document that was already signed.
        if (empty($this->get_id()) && $this->template_is_signed()) {
            $errors['name'] = get_string('cannotaddsignedchain', 'customcertelement_tte');

            return $errors;
        }

        // The real gate on the signing account. The check button beside the field is a
        // convenience the operator can walk straight past, so the account is resolved
        // again here on every save, and a save that cannot name an account is refused.
        if (!$this->signer_user_is_locked()) {
            $result = $this->resolve_signer((string) ($data['signeruser'] ?? ''));

            if ($result->user === null) {
                $errors['signeruser'] = get_string($result->reason, 'customcertelement_tte');
            }
        }

        return $errors;
    }

    /**
     * Builds the passphrase status panel shown on the element form.
     *
     * The link appears whenever a usable token exists, regardless of status -
     * it is how the official reaches their signing queue, so a verified element
     * needs it just as much as a pending one.
     *
     * @return string the html for the panel
     */
    protected function render_status_panel(): string {
        global $OUTPUT;

        $elementid = (int) $this->get_id();
        if (empty($elementid)) {
            return \html_writer::div(get_string('passphrasesaveelementfirst', 'customcertelement_tte'), 'text-muted');
        }

        $record = signer_store::ensure_row($elementid);
        $out = '';

        if ($record->status === signer_store::STATUS_VERIFIED) {
            $out .= \html_writer::div(
                $OUTPUT->pix_icon('i/checked', '') . ' ' .
                get_string('passphraseverifiedon', 'customcertelement_tte', userdate($record->timeverified)),
                'text-success font-weight-bold');
        } else {
            $out .= \html_writer::div(
                get_string('passphrasenotverifiedyet', 'customcertelement_tte'), 'text-warning font-weight-bold');
        }

        // Only place the reason for a refused passphrase is visible. The official who
        // typed it is told plainly that it was not accepted, and nothing more - the
        // service's answer stays on this side of the fence.
        if (!empty($record->lastfailure)) {
            $out .= \html_writer::div(
                get_string('passphraselastfailure', 'customcertelement_tte', (object) [
                    'when' => userdate($record->timemodified),
                    'reason' => s($record->lastfailure),
                ]), 'text-danger mt-2');

            // The codes under it, when the service gave any. This is the line that makes
            // the one above worth reading: 'unknown' on its own tells an administrator
            // nothing they can act on, while 'unknown' with an HTTP status and a service
            // code is something they can take to whoever runs the signing service - and,
            // once a few have been collected, something that says which codes belong in
            // api_error::CODES. Both values are digits by construction, so this line
            // cannot be carrying anything the service wrote.
            $codes = [];
            if (!empty($record->lastfailurehttp)) {
                $codes[] = 'HTTP ' . (int) $record->lastfailurehttp;
            }
            if (!empty($record->lastfailurecode)) {
                $codes[] = get_string('passphraselastfailurecode', 'customcertelement_tte',
                    s($record->lastfailurecode));
            }
            if ($codes) {
                $out .= \html_writer::div(implode(', ', $codes), 'text-muted small');
            }
        }

        // A link with no account behind it opens for nobody, so saying so here is what
        // stops an operator copying it out and waiting for a reply that cannot come.
        if (!signer_store::has_signer_user($record)) {
            $out .= \html_writer::div(
                get_string('signerusernotsetlink', 'customcertelement_tte'), 'text-warning mt-2');
        }

        if (signer_store::token_is_live($record)) {
            $link = signer_store::get_link($record)->out(false);
            $out .= \html_writer::div(
                get_string('passphraselinkvalidupto', 'customcertelement_tte', userdate($record->tokenexpiry)),
                'mt-2');
            $out .= \html_writer::empty_tag('input', [
                'type' => 'text',
                'class' => 'form-control',
                'readonly' => 'readonly',
                'onclick' => 'this.select();',
                'value' => $link,
            ]);
        }

        // No link to sign.php from here, and none from the official's own passphrase page
        // either. That page still exists and still works for anyone who reaches it, but it
        // is not advertised: the only way an official is meant to arrive at their queue is
        // the token link above, handed to them by the operator once the certificates are
        // ready to be signed. A link sitting in the interface invites somebody to wander in
        // and start signing while learners are still checking their PREVIEW copies.
        $buttons = \html_writer::link(
            new \moodle_url('/mod/customcert/element/tte/regenerate.php',
                ['elementid' => $elementid, 'sesskey' => sesskey()]),
            get_string('passphraseregenerate', 'customcertelement_tte'),
            ['class' => 'btn btn-secondary btn-sm']);

        // The one way out of the account lock, and the only one there is: a verified
        // row freezes the bound-account field, and since a verified passphrase is
        // verified for every element of this official's that carries the same NIK, an
        // element can be frozen by a sibling it shares a NIK with rather than by
        // anything done to it. Without this the operator's only escape would be the NIK
        // field, which is frozen too the moment the service knows the NIK. It stores
        // nothing and reveals nothing: it forgets that a passphrase was accepted for
        // this element and issues a fresh link, so whoever signs next proves their own.
        if ($this->signer_user_is_locked()) {
            $buttons .= ' ' . \html_writer::link(
                new \moodle_url('/mod/customcert/element/tte/release.php',
                    ['elementid' => $elementid, 'sesskey' => sesskey()]),
                get_string('signeruserrelease', 'customcertelement_tte'),
                ['class' => 'btn btn-secondary btn-sm']);
        }

        $out .= \html_writer::div($buttons, 'mt-2');

        return \html_writer::div($out, 'border rounded p-3');
    }

    /**
     * This will handle how form data will be saved into the data column in the
     * customcert_elements table.
     *
     * @param \stdClass $data the form data
     * @return string the json encoded array
     */
    public function save_unique_data($data) {
        // The passphrase deliberately does not appear here, and is not stored anywhere
        // else either. This column is copied verbatim by load_template.php, so a secret
        // put here would spread to every template that loads this one.
        $existing = signer_store::get_by_element((int) $this->get_id());
        $olddata = json_decode((string) $this->get_data());
        $oldnik = $olddata->nik ?? null;

        if ($existing && $oldnik !== null && $oldnik !== $data->nik) {
            // The verified status belongs to the official behind the NIK that was there
            // before, so whoever signs for the new one has to prove their own passphrase.
            signer_store::invalidate((int) $this->get_id());
        }

        return json_encode([
            // Trimmed, because the field is validated trimmed: whitespace pasted in from a
            // spreadsheet is accepted and cleaned here, rather than stored and then
            // refused by the service as an unregistered signer.
            'nik' => trim((string) $data->nik),
            'tampilan' => $data->tampilan,
            'height' => !empty($data->height) ? (int) $data->height : 0,
            'redaksi' => $data->redaksi ?? '',
            'signtext' => $data->signtext ?? '',
        ]);
    }

    /**
     * Sets the data on the form when editing an element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function definition_after_data($mform) {
        $this->populate_signer_fields($mform);

        if (!empty($this->get_data())) {
            $ttedata = json_decode($this->get_data());

            $element = $mform->getElement('nik');
            $element->setValue($ttedata->nik);

            $element = $mform->getElement('tampilan');
            $element->setValue($ttedata->tampilan);

            $element = $mform->getElement('redaksi');
            $element->setValue($ttedata->redaksi ?? '');

            $element = $mform->getElement('signtext');
            $element->setValue($ttedata->signtext ?? '');

            if (!empty($ttedata->height)) {
                $element = $mform->getElement('height');
                $element->setValue($ttedata->height);
            }
        }

        parent::definition_after_data($mform);
    }

    /**
     * Fills in the signing account field and the notice that sits under it.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    protected function populate_signer_fields($mform): void {
        if (!$mform->elementExists('signeruser') || !$mform->elementExists('signeruserstatus')) {
            return;
        }

        $typed = trim((string) $mform->getSubmitValue('signeruser'));
        $pressedcheck = (string) $mform->getSubmitValue('signerusercheck') !== '';
        $bound = signer_lookup::get_bound_user(signer_store::get_signer_userid((int) $this->get_id()));

        // Only when nothing was typed: a redraw must show the operator what they wrote,
        // not quietly replace it with what is already stored.
        if ($typed === '' && $bound) {
            $mform->getElement('signeruser')->setValue($bound->username);
        }

        $mform->getElement('signeruserstatus')->setValue(
            $this->render_signer_notice($typed, $pressedcheck, $bound));
    }

    /**
     * Builds the notice shown under the signing account field.
     *
     * The full name is shown whenever an account is known, so the operator can see they
     * have reached the person they meant rather than someone with a similar address.
     *
     * @param string $typed what the operator has in the field
     * @param bool $pressedcheck whether they asked for the account to be checked
     * @param \stdClass|null $bound the account currently bound to this element
     * @return string html
     */
    protected function render_signer_notice(string $typed, bool $pressedcheck, ?\stdClass $bound): string {
        if ($this->signer_user_is_locked()) {
            $name = $bound ? fullname($bound) : '';

            return \html_writer::div(
                get_string('signeruserlocked', 'customcertelement_tte', $name), 'text-muted');
        }

        if ($pressedcheck && $typed !== '') {
            $result = $this->resolve_signer($typed);

            if ($result->user === null) {
                return \html_writer::div(
                    get_string($result->reason, 'customcertelement_tte'), 'text-danger');
            }

            return \html_writer::div(
                get_string('signeruserfound', 'customcertelement_tte', fullname($result->user)),
                'text-success font-weight-bold');
        }

        if ($bound) {
            return \html_writer::div(
                get_string('signeruserbound', 'customcertelement_tte', fullname($bound)), 'text-muted');
        }

        return \html_writer::div(
            get_string('signerusernotset', 'customcertelement_tte'), 'text-warning');
    }

    /**
     * Handles rendering the element on the pdf.
     *
     * Only draws a placeholder when previewing the template - the actual
     * signing is done once for the whole document, not per element.
     *
     * @param \pdf $pdf the pdf object
     * @param bool $preview true if it is a preview, false otherwise
     * @param \stdClass $user the user we are rendering this for
     */
    public function render($pdf, $preview, $user) {
        if (!$preview) {
            // Nothing is drawn on a real certificate - the TTE service places the
            // signature itself when the finished document is sent for signing.
            return;
        }

        list($width, $height) = $this->get_box_size();
        $x = $this->get_posx();
        $y = $this->get_posy();

        $pdf->SetLineStyle(['width' => 0.3, 'dash' => 2, 'color' => [128, 128, 128]]);
        $pdf->Rect($x, $y, $width, $height);

        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(128, 128, 128);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->writeHTMLCell($width, 0, $x, $y + ($height / 2) - 2,
            get_string('previewplaceholder', 'customcertelement_tte'), 0, 0, false, true, 'C');
    }

    /**
     * Returns the QR placeholder box size in mm, falling back to a square default.
     *
     * @return array [width, height]
     */
    protected function get_box_size(): array {
        $ttedata = json_decode((string) $this->get_data());

        $width = (int) $this->get_width();
        $height = (int) ($ttedata->height ?? 0);

        return [$width > 0 ? $width : 30, $height > 0 ? $height : 30];
    }

    /**
     * Render the element in html.
     *
     * This function is used to render the element when we are using the
     * drag and drop interface to position it.
     *
     * @return string the html
     */
    public function render_html() {
        list($width, $height) = $this->get_box_size();

        // Not going through element_helper::render_html_content() - that forces the
        // element's font styling and only sets a width, while this box needs a
        // height and a border too.
        $style = 'width: ' . $width . 'mm; height: ' . $height . 'mm;'
            . ' border: 1px dashed #888; display: flex; align-items: center;'
            . ' justify-content: center; font-size: 8pt; color: #888;';

        return \html_writer::div(get_string('previewplaceholder', 'customcertelement_tte'), '', ['style' => $style]);
    }

    /**
     * Removes the signer row along with the element itself.
     *
     * @return bool true if the deletion succeeded
     */
    public function delete() {
        signer_store::delete_for_element((int) $this->get_id());

        return parent::delete();
    }

    /**
     * Returns the NIK of the official who signs through this element.
     *
     * @return string
     */
    public function get_nik(): string {
        $ttedata = json_decode((string) $this->get_data());

        return (string) ($ttedata->nik ?? '');
    }

    /**
     * Returns whether this signature is drawn on the certificate or not.
     *
     * @return string 'visible' or 'invisible'
     */
    public function get_tampilan(): string {
        $ttedata = json_decode((string) $this->get_data());

        return ($ttedata->tampilan ?? 'invisible') === 'visible' ? 'visible' : 'invisible';
    }

    /**
     * Returns the request body for signing this element, to be sent to the TTE API.
     *
     * The passphrase is an argument rather than something read from a store, because
     * nothing stores it: it reaches here only from the request in which the signing
     * official typed it, and it is gone the moment that request ends.
     *
     * @param \stdClass $user the user the certificate is being generated for
     * @param string $passphrase the passphrase the signing official supplied this request
     * @return array
     */
    public function get_signer_info(\stdClass $user, string $passphrase, ?int $issueid = null): array {
        $ttedata = json_decode($this->get_data());

        $info = [
            'nik' => $ttedata->nik ?? '',
            'passphrase' => $passphrase,
            'tampilan' => $ttedata->tampilan ?? 'invisible',
        ];

        // Everything below belongs to a visible signature only. An invisible one is
        // never drawn, so it must go out as the bare request the service documents -
        // file, nik, passphrase, tampilan - with no QR target and no placement.
        if ($info['tampilan'] === 'visible') {
            // The service rejects a visible signature with "Link QR harus diisi"
            // unless it is told what the stamped QR code should point at.
            $info['linkqr'] = $this->get_verification_url($user, $issueid);
            $info['placement'] = $this->get_placement();

            // Listed among the main parameters the service documents, and the only
            // one of those this plugin never sent. Always passed for a visible
            // signature, empty or not, so the parameter is present either way.
            $info['text'] = (string) ($ttedata->signtext ?? '');
        }

        return $info;
    }

    /**
     * Returns where on the certificate the visible signature should be stamped.
     *
     * The service takes a rectangle in PDF points as two corners, not as a position
     * and a size: xAxis/yAxis are its lower-left corner and width/height its
     * upper-right one, so the stamped QR ends up (width - xAxis) by (height - yAxis).
     *
     * @return array ['page' => int, 'xAxis' => int, 'yAxis' => int, 'width' => int, 'height' => int]
     */
    protected function get_placement(): array {
        global $DB;

        list($boxwidth, $boxheight) = $this->get_box_size();
        $page = $DB->get_record('customcert_pages', ['id' => $this->get_pageid()],
            'sequence, width, height', MUST_EXIST);

        // customcert stores where a reference point sits, not where the top left
        // corner does: with Center that is the middle of the element and with Top
        // right its right hand edge. Every other element resolves this before it
        // draws, and here the service is being told where to draw, so it has to be
        // resolved just the same or the stamp lands beside the designed spot.
        $left = (float) $this->get_posx();
        switch ((int) $this->get_refpoint()) {
            case \mod_customcert\element_helper::CUSTOMCERT_REF_POINT_TOPCENTER:
                $left -= $boxwidth / 2;
                break;
            case \mod_customcert\element_helper::CUSTOMCERT_REF_POINT_TOPRIGHT:
                $left -= $boxwidth;
                break;
        }

        // Hold the box inside the page. Rounding to whole points alone can carry the
        // far corner a fraction past the edge - 596 against a 595.28pt page - and a
        // rectangle that does not fit is one the service cannot stamp.
        $left = max(0, min($left, $page->width - $boxwidth));
        $top = max(0, min((float) $this->get_posy(), $page->height - $boxheight));

        $llx = self::mm_to_points($left);
        $lly = self::mm_to_points($page->height - $top - $boxheight);

        return [
            // Pages are numbered from one; a zero here would be rejected outright.
            'page' => max(1, (int) $page->sequence),
            'xAxis' => $llx,
            'yAxis' => $lly,
            // Not a size: the service reads these two as the opposite corner.
            'width' => min(self::mm_to_points($page->width), $llx + self::mm_to_points($boxwidth)),
            'height' => min(self::mm_to_points($page->height), $lly + self::mm_to_points($boxheight)),
        ];
    }

    /**
     * Converts a millimetre measurement to the PDF points the service works in.
     *
     * @param float $mm the measurement in millimetres
     * @return int the same measurement in points
     */
    protected static function mm_to_points($mm): int {
        return (int) round($mm * 72 / 25.4);
    }

    /**
     * Returns the URL the signature's QR code should lead to.
     *
     * This is the same certificate verification page the qrcode element links to,
     * which is the only address on the site that says anything about this document.
     *
     * The issue is named by the caller whenever the caller knows it, and the signing
     * session always does. Without it the query answers with whichever of the learner's
     * issues the database returns first: customcert_issues has no unique index on
     * (userid, customcertid) and the issuing task can be called twice, so a learner can
     * hold two issues of the same certificate. The QR code stamped into a signed document
     * cannot be corrected afterwards, and one pointing at the other issue's code would
     * send every reader of that certificate to a page about a different document.
     *
     * @param \stdClass $user the user the certificate is being generated for
     * @param int|null $issueid the issue being signed, when the caller knows which it is
     * @return string the verification url, or the site home if no issue exists yet
     */
    public function get_verification_url(\stdClass $user, ?int $issueid = null): string {
        global $DB;

        $params = ['userid' => $user->id, 'pageid' => $this->get_pageid()];

        // Matched on the learner and this template's page as well as the id, so an issue
        // named by a caller that does not belong to this certificate finds nothing rather
        // than being trusted.
        $named = '';
        if ($issueid !== null) {
            $named = ' AND ci.id = :issueid';
            $params['issueid'] = $issueid;
        }

        $sql = "SELECT c.id, c.verifyany, ct.contextid, ci.code
                  FROM {customcert_issues} ci
                  JOIN {customcert} c
                    ON ci.customcertid = c.id
                  JOIN {customcert_templates} ct
                    ON c.templateid = ct.id
                  JOIN {customcert_pages} cp
                    ON cp.templateid = ct.id
                 WHERE ci.userid = :userid
                   AND cp.id = :pageid" . $named . "
              ORDER BY ci.id DESC";

        $issue = $DB->get_record_sql($sql, $params, IGNORE_MULTIPLE);

        // Without an issue there is nothing to verify, but the service still demands a
        // link, and failing the whole signing over a QR target would be worse.
        if (!$issue) {
            return (new \moodle_url('/'))->out(false);
        }

        // The code alone identifies the certificate, and the page it leads to works
        // out for itself whether this activity lets anyone see the file.
        return (new \moodle_url('/mod/customcert/element/tte/signed.php',
            ['code' => $issue->code]))->out(false);
    }
}
