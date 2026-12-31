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
 * Signs one certificate for one official, then forgets the passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Signs one certificate for one official, then forgets the passphrase.
 *
 * BSrE forbids any mechanism for keeping the passphrase in the application, the
 * database or the session, so it may only live inside the one request the official
 * typed it into. That is the whole reason this class signs a single certificate per
 * call: the browser holds the passphrase in memory and asks again for the next one.
 * Here the passphrase is a parameter, a local and a call argument, and nothing else -
 * it is never written to a store, a cache, a log, an event or a return value.
 *
 * Signatures stack, so where the bytes come from is not a detail: the first official
 * signs a freshly rendered document and everyone after them signs the document the
 * previous official produced, read back out of signed_store. Re-rendering for a later
 * official would quietly throw away the signatures already on the certificate.
 *
 * Because the signatures stack, two requests signing one element at once would be worse
 * than a wasted operation: the second would sign the base document it read before the
 * first stored its result, and the first signature would vanish from the stored file
 * with both log rows still saying signed. A core lock per (issue, element) covers
 * reading the base, calling the service and both writes, so that cannot happen.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_session {

    /** @var string this account is not the official bound to this element. */
    const REASON_NOT_BOUND = 'signernotbound';

    /** @var string this official has already signed this certificate. */
    const REASON_ALREADY_SIGNED = 'alreadysigned';

    /** @var string someone earlier in the chain has not signed yet. */
    const REASON_PREDECESSOR_UNSIGNED = 'predecessorunsigned';

    /** @var string this official has never had a passphrase accepted by the service. */
    const REASON_NOT_VERIFIED = 'signernotverified';

    /** @var string the document the previous official produced is not there to sign. */
    const REASON_NO_PARTIAL = 'nopartialdocument';

    /** @var string the certificate cannot be signed through this element at all. */
    const REASON_NOT_SIGNABLE = 'issuenotsignable';

    /** @var string another request is signing this element of this issue right now. */
    const REASON_SIGNING_IN_PROGRESS = 'signinginprogress';

    /** @var string too much signing has failed on this element this hour; wait for the hour to roll. */
    const REASON_TOO_MANY_FAILURES = 'toomanyfailures';

    /**
     * @var string the service signed it and the document has not reached this site yet.
     *
     * Not a failure and not a signature, and the only answer of the set that means the
     * work is already done somewhere else. The official is told to leave it alone: trying
     * again asks for the document, never for another signature.
     */
    const REASON_AWAITING_DOWNLOAD = 'awaitingdownload';

    /**
     * @var string[] the error codes a signing attempt that reached the service can fail with.
     *
     * The REASON_ codes above are refusals this plugin decided on its own, before anything
     * was sent. These are the other half: the errorcode of the exception the attempt threw,
     * passed through by attempt_failed() untouched. Both halves reach the browser the same
     * way and both need a sentence, which is what this list is for - signing_loop::config()
     * reads it so that a code cannot be returned without a message existing for it. An
     * official was shown the bare word "signrefusedunknown" because this list did not
     * exist and the messages were built only from the constants above.
     */
    const FAILURE_REASONS = [
        'awaitingdownload',
        'signservicefailed',
        'signrefusedunknown',
        'signrequestrefused',
        'signtransportfailed',
        'signauthfailed',
        'signfailed',
        'passphraserejected',
    ];

    /**
     * @var string[] the failures worth trying again without asking the official.
     *
     * The service fails for a moment and succeeds on a repeat often enough to matter - it
     * was about one request in twenty under test - and an official who has to find the
     * five failures in a run of three hundred and start again by hand is being asked to do
     * the loop's job. These three are the ones where trying again is both sensible and
     * safe: not one of them says anything about the passphrase, so repeating one cannot
     * turn into guessing at it.
     *
     * Deliberately not here: passphraserejected and signauthfailed, which say the
     * credentials are wrong and will say so again, and toomanyfailures, which is this
     * plugin's own ceiling and would be walked straight back into.
     */
    const RETRYABLE_REASONS = [
        // Free to repeat and the only way the document ever arrives: it asks the service
        // for a file it is already holding, never for a signature.
        'awaitingdownload',
        'signservicefailed',
        'signrefusedunknown',
        'signtransportfailed',
    ];

    /** @var string the lock factory that serialises signing one element of one issue. */
    const LOCK_TYPE = 'customcertelement_tte_sign';

    /** @var int seconds to wait for the lock before telling the official it is being signed. */
    const LOCK_TIMEOUT = 5;

    /**
     * Signs one issued certificate as one official.
     *
     * @param int $userid the account asking to sign
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id of the TTE element to sign as
     * @param string $passphrase the passphrase the official just typed
     * @return \stdClass signed (bool), complete (bool) and reason (an error code, or null)
     */
    public static function sign_one(int $userid, int $issueid, int $elementid, string $passphrase): \stdClass {
        // The hourly ceiling, read before anything is rendered or sent. signing_request
        // meters the verify channel by charging a refused passphrase to the official's
        // attempts budget; nothing metered this one, so a wrong passphrase posted with
        // action=sign was never counted anywhere and every repeat of it spent another
        // real signing operation against the national service.
        //
        // It is metered by channel and not by cause on purpose. The codes the service
        // hands back cannot separate a wrong passphrase from a service that is down, so
        // charging a failure to the official's permanent attempts would lock honest
        // officials out of their own queue for the length of an outage. This ceiling
        // charges the element instead, for one hour, and clears itself.
        if (rate_limiter::sign_failures_exhausted($elementid)) {
            return self::refused(self::REASON_TOO_MANY_FAILURES);
        }

        // Nothing is charged here. The first version of this charged every outcome that
        // was not a signature, and that was a denial of service: this endpoint asks only
        // for a login, a sesskey, a POST and HTTPS, and every authorisation question is
        // asked inside attempt_sign(). Any logged in account could therefore post
        // action=sign with somebody else's elementid - they are small integers - collect
        // ten "not yours to sign" refusals for nothing, and leave the real official's
        // next genuine request being told to wait an hour for something they did not do.
        // Refusals that cost nothing did the same by accident: a stale tab resubmitted
        // after a finished run returns alreadysigned, and lock contention returns
        // signinginprogress up to four times per certificate because the browser retries.
        //
        // So the meter is charged at the attempt instead, by attempt_failed(), and the
        // gates return through refused() and charge nothing. This reads no reason code:
        // a gate refusal is one our own code produced before a byte was sent, which is
        // knowable without asking BSrE anything. What is still counted is every failure
        // of the attempt itself - transport, service auth, a rejected passphrase, any of
        // them - with no inspection of which, because that is the part that costs a real
        // signing operation and the part whose cause cannot be read safely.
        //
        // static::, for the same reason the lock and the service call are reached that
        // way: self:: does not late-static-bind, so a subclass standing in for the
        // signing work would never be reached and a test built on one would be
        // exercising the real thing while believing otherwise.
        return static::attempt_sign($userid, $issueid, $elementid, $passphrase);
    }

    /**
     * Does the signing itself, once the hourly ceiling has let the request through.
     *
     * Split out from sign_one() so the ceiling has one place to read before any work is
     * done. Every return in here is a signature or a refusal, and which of the two kinds
     * of refusal it is decides whether the hourly ceiling is charged: refused() for the
     * gates, which cost nothing and must cost nothing, and attempt_failed() for a failure
     * of the attempt, which is what the ceiling exists to count. There is exactly one of
     * the latter, in the catch below - if a later edit adds a refusal after the service
     * has been called, it belongs there too.
     *
     * @param int $userid the account asking to sign
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id of the TTE element to sign as
     * @param string $passphrase the passphrase the official just typed
     * @return \stdClass signed (bool), complete (bool) and reason (an error code, or null)
     */
    protected static function attempt_sign(int $userid, int $issueid, int $elementid,
            string $passphrase): \stdClass {
        global $DB;

        // The gate first, before a single byte is rendered or read: this is the only
        // server-side authority on whether this request may spend a signing operation,
        // and nothing the browser sent is believed.
        if (!signing_queue::may_sign($userid, $issueid, $elementid)) {
            return self::refused(self::refusal_reason($userid, $issueid, $elementid));
        }

        // Task 4 left get_signer_info() trusting its caller completely: it reads no
        // store and checks nothing about the official's state. Without this the
        // service would be handed a passphrase it has never accepted from an official
        // who never proved one, and the operation would be spent finding that out.
        //
        // The spent budget is read here too, and means the same thing: five passphrases
        // have been refused since the last one was accepted, so the stored "verified" is
        // stale and whatever is in this request is demonstrably not what the service
        // agreed to. may_sign() does not cover this - it asks about the binding, the
        // order and the learner, and nothing about the budget - and signing is the other
        // way a passphrase can be offered to BSrE, so leaving it out would have left the
        // guessing path open one door further along. The expiry is deliberately not read
        // here: a verified official signs for months, and their emailed link does not.
        $signer = signer_store::get_by_element($elementid);
        if (!$signer || $signer->status !== signer_store::STATUS_VERIFIED
                || signer_store::attempts_exhausted($signer)) {
            return self::refused(self::REASON_NOT_VERIFIED);
        }

        $issue = $DB->get_record('customcert_issues', ['id' => $issueid], '*', MUST_EXIST);
        $customcert = $DB->get_record('customcert', ['id' => $issue->customcertid], '*', MUST_EXIST);
        $templaterecord = $DB->get_record('customcert_templates', ['id' => $customcert->templateid], '*', MUST_EXIST);
        $template = new \mod_customcert\template($templaterecord);
        $context = $template->get_context();

        $order = signing_progress::order_of((int) $templaterecord->id, $elementid);
        if ($order === null) {
            return self::refused(self::REASON_NOT_SIGNABLE);
        }

        $element = \mod_customcert\element_factory::get_element_instance(
            $DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
        if (!$element instanceof element) {
            return self::refused(self::REASON_NOT_SIGNABLE);
        }

        // From here to the last write is one certificate's critical section, held per
        // (issue, element) so only the same official double-submitting ever waits. Two
        // tabs that both got past the re-check would both call BSrE, and the second
        // would stack its signature onto the document it read before the first stored
        // its result - quietly dropping a signature from a legally signed certificate,
        // with both rows saying signed and nothing in the table to show it happened.
        // The base document is read inside the lock for exactly that reason.
        //
        // static::, not self::, and the same for the two other calls in this class that
        // reach outside the plugin - the service and the task queue. self:: does not
        // late-static-bind, so a subclass override of a seam is never reached through it:
        // the suite's lockless_signing_session and counting_lock_signing_session both
        // override get_lock(), and while this line read self:: both were inert and the two
        // tests built on them were exercising the real lock while believing otherwise.
        $lock = static::get_lock($issueid, $elementid);
        if (!$lock) {
            // Its own code, and the only one of them that means try again: the request
            // holding the lock can still fail, and calling this "already signed" would
            // tell the official a certificate is done that nobody has signed.
            return self::refused(self::REASON_SIGNING_IN_PROGRESS);
        }

        try {
            // Read again under the lock, before a byte is rendered or read: the request
            // that held the lock before this one may have signed this very element, and
            // finding that out after a full render would hold the lock across work that
            // was never needed.
            if (signing_progress::is_signed($issueid, $elementid)) {
                return self::refused(self::REASON_ALREADY_SIGNED);
            }

            $stored = signed_store::get($context, $issueid);

            // The signature this official already spent, whose document never arrived. It
            // is finished at BSrE and the service is holding it; all that is left is to
            // fetch it, and asking to sign again would apply a second signature to a
            // document that already carries this one - a second operation spent to make
            // the certificate worse.
            if ($awaiting = signature_log::get_awaiting_download($issueid, $elementid)) {
                return static::collect_awaited_document($awaiting, $stored, $context, $template,
                    $templaterecord, $issue, $element, $issueid, $elementid, $order, $userid);
            }

            // What is signed is decided by what this certificate already carries, and
            // never by this element's place in the chain.
            //
            // It used to be decided by the place: $order === 1 rendered a fresh document.
            // Moving an element to the front of a template is a drag in the editor, and it
            // made that element order 1 for every certificate the template had ever
            // issued - so the next official to sign re-rendered over a document that
            // already carried somebody else's signature, and the signature already applied
            // was gone. The bytes were replaced, both rows still said signed, and nothing
            // anywhere recorded that it had happened.
            $signedalready = signing_progress::signed_elementids($issueid);

            if ($signedalready || $stored) {
                // A document this site is keeping is the only thing that carries the
                // signatures already applied to it. A fresh render carries none of them,
                // so signing one would replace the chain rather than extend it.
                if (!$stored) {
                    // Signatures on record and no document to extend. Nothing here can put
                    // that right: rendering fresh would spend an operation on a chain that
                    // is already part-signed and silently start it again, so the official
                    // is told instead. element/tte/cli/signing_state.php lists these.
                    return self::refused(self::REASON_NO_PARTIAL);
                }
                $content = $stored->get_content();
                $filename = $stored->get_filename();
            } else {
                // Rendered for signing, not for reading: the learner's copy of an unfinished
                // certificate carries the PREVIEW watermark, and sending that to the service
                // would bake "not a valid certificate" into the signed document forever.
                $content = $template->generate_pdf(false, (int) $issue->userid, true, true, $issueid);
                $filename = self::filename_for($template);
            }

            $learner = \core_user::get_user((int) $issue->userid, '*', MUST_EXIST);

            try {
                $documentid = null;

                // Whether bytes ever came back. It is what tells a signature that was
                // applied and not delivered from an answer that arrived and was no good:
                // the first can only be recovered by asking the service for the document,
                // the second cannot be recovered at all and must stay signable.
                $answered = false;

                $signed = static::send_to_service($content, $filename,
                    $element->get_signer_info($learner, $passphrase, $issueid), $documentid);
                $answered = true;

                // The answer has to be a document carrying one more signature than the one
                // that was sent. api_client already refuses bytes that are not a signed PDF
                // at all; this is the other half, and only this half can see it: a service
                // that echoes the request body back, or hands over a cached copy of the
                // round before, returns something perfectly valid that nobody signed.
                // Stored, it would quietly replace the previous official's work with a
                // document missing their signature, under a row saying signed.
                //
                // Thrown rather than returned, so it lands in the catch below with every
                // other failure of the attempt: the row is written, the event is logged and
                // the hourly ceiling is charged, because an operation was spent. What is
                // not done is the storing - the document the previous official signed stays
                // exactly as it was.
                if (!signed_pdf::gained_a_signature($content, $signed)) {
                    throw new service_failure_exception(api_error::service_failure(200, ''));
                }
            } catch (\moodle_exception $e) {
                // A signature that was applied and whose document did not arrive is not a
                // failure, and recording it as one is what made the next attempt sign the
                // certificate twice. The id is set by the client the moment the service
                // reports it, which is before the download it then failed on, so it is in
                // hand here. Written as its own status, carrying that id: the next attempt
                // fetches the document instead of asking for a new signature.
                //
                // The error code only, in either row. A message can echo back whatever the
                // service chose to say, and this row outlives the request the passphrase
                // lived in.
                // Only when nothing came back. An answer this site did read, and then
                // refused, says the service is finished with the request - asking it for
                // the document again would hand over the same useless bytes for ever,
                // and the certificate would be stuck with no way to sign it.
                $awaited = !$answered && $documentid !== null && $documentid !== '';
                if ($awaited) {
                    signature_log::record_awaiting_download($issueid, $element, $order,
                        (string) $documentid, $e, $userid);
                } else {
                    signature_log::record_failed($issueid, $element, $order, $e, $userid);
                }

                // Logged after the row, and never allowed to replace the refusal below
                // with an exception: the ceiling still has to be charged for an attempt
                // that was really made, whatever the log store did.
                $apierror = method_exists($e, 'get_api_error') ? $e->get_api_error() : null;
                event_logger::safely(function() use ($elementid, $context, $issueid, $issue,
                        $order, $e, $apierror, $userid) {
                    event\certificate_sign_failed::create_for_failure($elementid, $context->id,
                        $issueid, (int) $issue->userid, $order, $e->errorcode, $apierror,
                        $userid)->trigger();
                }, 'a failed signature');

                // The one place the hourly ceiling is charged: an attempt was made, an
                // operation may well have been spent, and it did not produce a signature.
                // The code is passed through untouched and is not read on the way - except
                // where the signature is known to exist at the service, which is a thing
                // this code knows and the service's own code does not say.
                return self::attempt_failed(
                    $awaited ? self::REASON_AWAITING_DOWNLOAD : $e->errorcode, $elementid);
            }

            // Kept whatever state it is in: partial or complete, this is what the next
            // official signs. Whether the certificate is valid is read from the signature
            // rows, never from the presence of this file.
            //
            // The order of these two is deliberate and must not be swapped: the row is what
            // lets the next official in, so writing it before the document is stored would
            // let a successor read a base that predates its predecessor's signature. No
            // transaction can cover the pair either, because one cannot span the call to
            // BSrE. The residue of that is a stored file with no row if the insert fails -
            // the certificate stays in the queue and is signed again from the stored base,
            // which is the harmless direction to fail in.
            signed_store::store($context, $issueid, $filename, $signed);
            signature_log::record_signed($issueid, $element, $order, $documentid, $userid);

            return static::finish_signature($context, $issue, $templaterecord, $issueid, $elementid,
                $order, $documentid, $userid);
        } finally {
            // Released whatever happened, including on a thrown exception, so a failed
            // signature cannot strand the element until the lock times out.
            $lock->release();
        }
    }

    /**
     * Fetches a signature that was applied at the service and never reached this site.
     *
     * Only ever reached with the lock held, from attempt_sign(). No document is sent and
     * no passphrase is involved: the signature exists, the operation that made it has
     * been spent, and the service is holding the result behind the id in the row. Asking
     * to sign again instead is what this exists to prevent - it would stack a second
     * signature by the same official onto a document that already carries theirs, and
     * spend a second operation to do it.
     *
     * A download that fails again leaves the row exactly as it is, so the next attempt
     * tries the same thing. That is the honest state: there is a signature at BSrE that
     * this site cannot fetch, and no amount of signing will produce it.
     *
     * @param \stdClass $awaiting the waiting signature row
     * @param \stored_file|null $stored the document as this site has it, when it has one
     * @param \context $context the certificate activity context
     * @param \mod_customcert\template $template the certificate's template
     * @param \stdClass $templaterecord the template row
     * @param \stdClass $issue the issue being signed
     * @param element $element the TTE element signing
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @param int $order this signature's place in the chain
     * @param int $userid the account asking
     * @return \stdClass signed (bool), complete (bool) and reason (an error code, or null)
     */
    protected static function collect_awaited_document(\stdClass $awaiting, ?\stored_file $stored,
            \context $context, \mod_customcert\template $template, \stdClass $templaterecord,
            \stdClass $issue, element $element, int $issueid, int $elementid, int $order,
            int $userid): \stdClass {
        $documentid = (string) $awaiting->documentid;
        $before = $stored ? $stored->get_content() : '';

        try {
            $signed = static::fetch_document($documentid);

            // The same question the signing path asks of its answer, with the same
            // reasoning: what comes back has to be a document, and it has to carry a
            // signature this site does not already have. Without the second half a service
            // that hands back the base document unchanged would close the chain on a
            // certificate nobody signed.
            if (!signed_pdf::is_signed($signed) || signed_pdf::signature_count($signed) <=
                    signed_pdf::signature_count($before)) {
                throw new service_failure_exception(api_error::service_failure(200, ''));
            }
        } catch (\moodle_exception $e) {
            // Nothing is written and nothing is charged. The row already says what is
            // true, and overwriting it with a failure is exactly what sent the last
            // attempt back to sign a second time; the hourly ceiling is for requests that
            // cost the service an operation, and a download costs none.
            return self::refused(self::REASON_AWAITING_DOWNLOAD);
        }

        $filename = $stored ? $stored->get_filename() : self::filename_for($template);

        signed_store::store($context, $issueid, $filename, $signed);
        signature_log::mark_downloaded((int) $awaiting->id);

        return static::finish_signature($context, $issue, $templaterecord, $issueid, $elementid,
            $order, $documentid, $userid);
    }

    /**
     * Finishes a signature whose document is stored and whose row is written.
     *
     * Shared by the two ways a signature lands - signed here and now, or fetched after the
     * fact - because everything from this point on is the same for both and a second copy
     * of it is a second place for the email, the ceiling and the completeness check to
     * drift apart.
     *
     * @param \context $context the certificate activity context
     * @param \stdClass $issue the issue that was signed
     * @param \stdClass $templaterecord the template row
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @param int $order this signature's place in the chain
     * @param string|null $documentid the id the service reported, when it reported one
     * @param int $userid the account that signed
     * @return \stdClass signed (bool), complete (bool) and reason (always null here)
     */
    protected static function finish_signature(\context $context, \stdClass $issue,
            \stdClass $templaterecord, int $issueid, int $elementid, int $order,
            ?string $documentid, int $userid): \stdClass {
        // The hourly ceiling counts consecutive failures, not failures. A signature has
        // just landed, so whatever ran out of patience before it was a passing fault
        // and the count starts again. Without this, ten failures scattered over an hour
        // stopped a queue of several hundred certificates that was otherwise signing
        // perfectly: the ceiling exists to stop a channel that answers "no" over and
        // over from being walked, and a channel that answers "yes" in between is not
        // that channel.
        rate_limiter::clear_sign_failures($elementid);

        // After both writes, and wrapped: the signature exists, the document is
        // stored, and the row is in. A log store that throws from here would unwind a
        // request whose work is already done and tell the official it failed, sending
        // them back to spend a second real signing operation on a certificate that
        // already carries their signature.
        event_logger::safely(function() use ($elementid, $context, $issueid, $issue,
                $order, $documentid, $userid) {
            event\certificate_signed::create_for_signature($elementid, $context->id,
                $issueid, (int) $issue->userid, $order, $documentid, $userid)->trigger();
        }, 'a signature');

        // Read after the row is written, never before: the row this call just inserted
        // is part of the count, and asking first would leave the last signature of a
        // chain looking partial and the learner's mail never sent.
        $complete = signing_progress::is_complete((int) $templaterecord->id, $issueid);
        if ($complete) {
            // Written down before the mail is queued, and never rewritten afterwards. A
            // certificate that was finished, delivered and relied upon does not become
            // unsigned because somebody added an official to the template next month: the
            // chain it closed is the chain it closed. Without this it reopened, re-entered
            // a queue, and asked for a signature on a document already in the learner's
            // hands. See issue_state.
            issue_state::mark_complete($issueid);

            // The certificate the learner was promised now exists, so the mail the
            // issue task held back is queued here - the only moment anything can know
            // the chain has closed.
            static::queue_certificate_email($issueid, (int) $issue->customcertid);
        }

        return (object) [
            'signed' => true,
            'complete' => $complete,
            'reason' => null,
        ];
    }

    /**
     * Fetches a document the service is holding, by its id alone.
     *
     * A seam, like send_to_service, so the suite can drive a download that fails and one
     * that succeeds without a real operation being spent. The request itself is
     * api_client's, unchanged.
     *
     * @param string $documentid the id the service reported when it signed
     * @return string the signed document
     */
    protected static function fetch_document(string $documentid): string {
        return api_client::fetch_signed_pdf($documentid);
    }

    /**
     * Queues the certificate email for an issue whose chain has just closed.
     *
     * Always an adhoc task, even where customcert/useadhoc is off and the issue task runs
     * the sender inline. Inline there means inside cron; inline here would mean inside the
     * official's own signing request, where the sender's cron_setup_user() would swap the
     * current user out from under the rest of the request, and where a slow mail server or
     * a thrown exception would stall or break a signing loop that has already spent a real
     * signing operation. Queueing is the only shape that keeps the two apart.
     *
     * Only an issue still waiting for its mail is queued. A row already emailed = 1 was
     * mailed before this branch existed - watermarked or not - and this change must not
     * send to it again: a site upgrading with a backlog of such rows would otherwise mail
     * its entire history the first time an official signed anything.
     *
     * @param int $issueid the customcert_issues id
     * @param int $customcertid the customcert activity id the issue belongs to
     */
    public static function queue_certificate_email(int $issueid, int $customcertid): void {
        global $DB;

        $emailed = $DB->get_field('customcert_issues', 'emailed', ['id' => $issueid]);
        if ($emailed === false || !empty($emailed)) {
            // Either the issue is gone, or it has already had its mail. Neither is an
            // error here and neither earns a second message.
            return;
        }

        $task = new \mod_customcert\task\email_certificate_task();
        $task->set_custom_data(['issueid' => $issueid, 'customcertid' => $customcertid]);

        // The second argument skips an identical task that is already queued. Without it
        // one certificate can be mailed twice: a template given another TTE element after
        // the chain closed but before cron drains the queue reopens the chain, and the next
        // official closes it again while emailed is still 0 - two rows in task_adhoc, two
        // messages to the learner, to every teacher and to every emailothers address.
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Whether this site may carry a signing passphrase at all.
     *
     * Every request of the browser loop puts the passphrase in its body, so plain HTTP
     * would hand it to anyone watching the network - and unlike the service connection,
     * which an administrator can at least notice in the settings, this one is between
     * the official's own browser and this site. The page and the endpoint ask this same
     * question, so the two entry points to the signing path cannot drift apart.
     *
     * The escape is for a developer on a local site, and it is keyed to the host as well
     * as to the debug level. Keying it to the debug level alone was wrong: turning on
     * developer debugging to chase an unrelated bug is ordinary administration, and on a
     * production site reached over plain http it would silently switch signing back on -
     * putting every official's passphrase on the wire in cleartext, once per certificate.
     * A loopback host cannot leave the machine, so there is no network there to watch.
     *
     * @return bool
     */
    public static function transport_is_secure(): bool {
        global $CFG;

        if (strpos($CFG->wwwroot, 'https://') === 0) {
            return true;
        }

        return !empty($CFG->debugdeveloper)
            && preg_match('#^https?://(localhost|127\.0\.0\.1|\[::1\])([:/]|$)#', $CFG->wwwroot) === 1;
    }

    /**
     * Takes the lock that lets one request at a time sign one element of one issue.
     *
     * Core's lock API rather than anything this plugin keeps: no cache, no session flag
     * and no extra table, because the passphrase rules forbid new state on this path and
     * a lock the database already manages needs none. A hung service holds the lock until
     * it times out, which is accepted: nobody but the same official on the same
     * certificate is waiting on it.
     *
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @return \core\lock\lock|false the lock, or false when someone else holds it
     */
    protected static function get_lock(int $issueid, int $elementid) {
        return \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)
            ->get_lock($issueid . '_' . $elementid, self::LOCK_TIMEOUT);
    }

    /**
     * Sends one document to the signing service.
     *
     * A seam, so the suite can see which bytes were about to be signed without spending
     * a real operation. The request itself is api_client's, unchanged.
     *
     * @param string $content the document to sign
     * @param string $filename the certificate filename
     * @param array $signerinfo the signer payload, carrying the passphrase for this one call
     * @param string|null $documentid set to the id the service reported, when it reports one
     * @return string the signed document
     */
    protected static function send_to_service(string $content, string $filename, array $signerinfo,
            ?string &$documentid = null): string {
        return api_client::sign_pdf($content, $filename, $signerinfo, $documentid);
    }

    /**
     * Works out why the gate said no, for a caller that has to tell the official something.
     *
     * Only read when the request has already been refused, so the cost falls on refusals
     * rather than on every signature.
     *
     * @param int $userid the account asking to sign
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @return string one of the REASON_ codes
     */
    protected static function refusal_reason(int $userid, int $issueid, int $elementid): string {
        global $DB;

        $signer = signer_store::get_by_element($elementid);
        if (!$signer || !signer_store::user_may_open($signer, $userid)) {
            return self::REASON_NOT_BOUND;
        }

        if (signing_progress::is_signed($issueid, $elementid)) {
            return self::REASON_ALREADY_SIGNED;
        }

        $templateid = $DB->get_field_sql(
            "SELECT ct.id
               FROM {customcert_issues} ci
               JOIN {customcert} c ON ci.customcertid = c.id
               JOIN {customcert_templates} ct ON c.templateid = ct.id
              WHERE ci.id = :issueid",
            ['issueid' => $issueid]
        );
        if (!$templateid) {
            return self::REASON_NOT_SIGNABLE;
        }

        if (!signing_progress::predecessors_signed((int) $templateid, $issueid, $elementid)) {
            // False also for an element this template does not carry, so say which it is
            // rather than blame the order for a certificate this official cannot sign.
            return signing_progress::order_of((int) $templateid, $elementid) === null
                ? self::REASON_NOT_SIGNABLE
                : self::REASON_PREDECESSOR_UNSIGNED;
        }

        // Everything this class can name is satisfied and the gate still said no - a
        // deleted learner, for one. Not signable is the honest answer.
        return self::REASON_NOT_SIGNABLE;
    }

    /**
     * Builds the refusal answer.
     *
     * @param string $reason the error code
     * @return \stdClass
     */
    protected static function refused(string $reason): \stdClass {
        return (object) ['signed' => false, 'complete' => false, 'reason' => $reason];
    }

    /**
     * Builds the refusal for an attempt that was made and did not produce a signature.
     *
     * The only thing that charges the hourly ceiling. Separate from refused() because the
     * difference it marks is the difference between a request that cost the service an
     * operation and one this plugin turned away for free - and charging the second kind
     * handed any logged in account a way to lock an official out of their own queue.
     *
     * The reason is carried through and never examined. What makes this safe to charge is
     * where it is called from, not what it is called with.
     *
     * @param string $reason the error code, as the service reported it
     * @param int $elementid the element the attempt was made on
     * @return \stdClass
     */
    protected static function attempt_failed(string $reason, int $elementid): \stdClass {
        rate_limiter::allow_sign_failure($elementid);

        return self::refused($reason);
    }

    /**
     * Returns the filename a freshly rendered certificate is signed under.
     *
     * The same cleanup mod_customcert\template::generate_pdf() applies, so the document
     * reaches the service named as the certificate the learner downloads.
     *
     * @param \mod_customcert\template $template the certificate's template
     * @return string
     */
    protected static function filename_for(\mod_customcert\template $template): string {
        $filename = rtrim(format_string($template->get_name(), true, ['context' => $template->get_context()]), '.');
        $filename = preg_replace('/[\s]+/', '_', $filename);
        $filename = preg_replace('/[^a-zA-Z0-9_\.-]/', '', $filename);

        if (empty($filename)) {
            $filename = get_string('certificate', 'customcert');
        }

        return clean_filename($filename . '.pdf');
    }
}
