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
 * Checks one official's passphrase, once, before their signing session starts.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Checks one official's passphrase, once, before their signing session starts.
 *
 * A class rather than a function inside the endpoint, so the suite can call the thing
 * that spends an official's attempts instead of a stand-in for it: a test that counts
 * the attempt itself and then asserts the store recorded one proves only that the store
 * works. The endpoint keeps the transport - login, POST, sesskey, HTTPS - and this keeps
 * every decision.
 *
 * The passphrase is a parameter and a call argument here and nothing else. It is not
 * stored, logged, echoed, or put in the answer this builds.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_request {

    /**
     * Has the service check one official's passphrase, once.
     *
     * @param int $userid the account asking
     * @param int $elementid the element whose NIK the passphrase belongs to
     * @param string $passphrase the passphrase the official just typed
     * @return array verified, reason, attemptsleft and a message for the official
     */
    public static function verify(int $userid, int $elementid, string $passphrase): array {
        global $DB;

        $signer = signer_store::get_by_element($elementid);

        // The element id came from the browser, so it is worth exactly nothing until the
        // store says this account is the official bound to it. Without this, a logged in
        // stranger could spend another official's attempts five at a time and lock them
        // out of their own queue.
        if (!$signer || !signer_store::user_may_open($signer, $userid)) {
            return [
                'verified' => false,
                'reason' => signing_session::REASON_NOT_BOUND,
                'attemptsleft' => null,
                'message' => get_string('reason_' . signing_session::REASON_NOT_BOUND,
                    'customcertelement_tte'),
            ];
        }

        // The budget, enforced where it is spent. Without this, MAX_ATTEMPTS was a number
        // nothing read: attempts climbed past five and the service was asked again, so
        // the one person the cap stopped was the official who mistyped it - their link
        // and their preview died while a session guessing passphrases ran unmetered.
        // Refused before the service is asked and without spending anything, because
        // there is nothing left to spend; the official needs a new link, which resets
        // the budget, or a passphrase the service accepts, which resets it too.
        //
        // Deliberately not token_is_live(): that also fails an expired link, and this is
        // the only check the central signing page passes through, where there is no token
        // and officials sign long after their emailed link has aged out.
        if (signer_store::attempts_exhausted($signer)) {
            return self::refused(signing_session::REASON_NOT_VERIFIED,
                get_string('passphraselinkinvalid', 'customcertelement_tte'));
        }

        // The hourly ceiling, read and spent before the service is asked. It exists
        // because the five attempts below are only charged for a refusal the service
        // blamed on the passphrase: every other kind is free, and free is not a thing a
        // request that costs the service a real signing operation may be. Counted here
        // rather than in the catch blocks so that no outcome - not even an acceptance -
        // is a way to keep asking without being counted.
        if (!rate_limiter::allow_verify($userid)) {
            return self::refused(signing_session::REASON_NOT_VERIFIED,
                get_string('passphrasetoomanychecks', 'customcertelement_tte'));
        }

        $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data',
            ['id' => $elementid], MUST_EXIST));
        $nik = (string) ($elementdata->nik ?? '');

        // Every row an acceptance would mark verified, worked out before the service is
        // asked, because a refusal has to be charged to exactly the same set. The row
        // the browser named is in it whether or not the queue lists its element, so a
        // refusal always costs at least the attempt it used to cost.
        $samenik = self::elements_for_nik($userid, $nik);
        $rowids = array_values(array_unique(array_merge([(int) $signer->id],
            array_values($samenik))));

        // Which elements this one answer speaks for, so the browser can mark them all and
        // ask about none of them again. Element ids only - the NIK they share is never
        // sent anywhere near a browser - and the element the browser named is always in
        // the list, whether or not its certificates are in the queue right now.
        $covered = array_values(array_unique(array_merge([$elementid], array_keys($samenik))));

        try {
            static::check_with_service($nik, $passphrase);
        } catch (transport_exception $e) {
            // The service was unreachable - not the official's fault, so it costs them
            // nothing. Nothing was heard back either, so there are no codes to record.
            static::log_check_failed($elementid, $e->errorcode, null, $userid);

            return self::refused($e->errorcode, $e->getMessage(), null, $covered);
        } catch (service_auth_exception | service_failure_exception | request_refused_exception
                | passphrase_rejected_exception $e) {
            // One branch for every failure the service itself produced, because the
            // decision is not which exception arrived - it is what the service said, and
            // api_error is where that is read. A 401, a 500 and an unregistered signer
            // all leave the official's five attempts alone; a refusal the service blamed
            // on the passphrase, and a refusal nobody here can read, do not.
            $error = $e->get_api_error();

            if ($error === null || !$error->costs_an_attempt()) {
                static::log_check_failed($elementid, $e->errorcode, $error, $userid);

                return self::refused($e->errorcode, $e->getMessage(), null, $covered);
            }

            // The category, not the packed string: the two codes have columns of their
            // own now, and a row that repeats them inside lastfailure is a row somebody
            // has to take apart again to query.
            $left = self::spend_attempt($rowids, $error->get_category(), $error);
            static::log_rejected($elementid, $error, $left, $userid);

            return self::refused($e->errorcode, $e->getMessage() . ' ' .
                get_string('passphraseattemptsleft', 'customcertelement_tte', $left), $left,
                $covered);
        } catch (\moodle_exception $e) {
            // Something that is not a service answer at all - a misconfigured endpoint,
            // a bug. It is charged, because it cannot be shown to be harmless, and a
            // budget that unexplained failures walked past would not be a budget.
            $left = self::spend_attempt($rowids, $e->errorcode);
            static::log_rejected($elementid, null, $left, $userid);

            return self::refused($e->errorcode, $e->getMessage(), $left, $covered);
        }

        // All this records is that a passphrase was accepted - the passphrase itself is
        // not an argument to it. Every element of this official's that signs for the same
        // NIK is the same registered certificate, so the service's answer is about all of
        // them; leaving the others pending would refuse them one by one in the loop for
        // something that has just been proved.
        foreach ($rowids as $rowid) {
            signer_store::mark_verified($rowid);
        }

        // One line for one check, however many rows it just verified. The count goes in
        // the event so the log still says how far the answer reached.
        static::log_verified($elementid, count($rowids), $userid);

        return [
            'verified' => true,
            'reason' => null,
            'attemptsleft' => null,
            'message' => get_string('signingverified', 'customcertelement_tte'),
            'covered' => $covered,
        ];
    }

    /**
     * Asks the service whether this passphrase belongs to this NIK.
     *
     * A seam, so the suite can drive an acceptance and a refusal without spending a real
     * operation. The request itself is api_client's, unchanged.
     *
     * @param string $nik the signer's NIK
     * @param string $passphrase the passphrase the official just typed
     */
    protected static function check_with_service(string $nik, string $passphrase): void {
        api_client::verify_passphrase($nik, $passphrase);
    }

    /**
     * Logs that the service accepted a passphrase.
     *
     * @param int $elementid the element the check was asked for
     * @param int $rowcount how many signer rows the one answer verified
     * @param int $userid the account whose passphrase was accepted
     */
    protected static function log_verified(int $elementid, int $rowcount, int $userid): void {
        self::safely_trigger(function() use ($elementid, $rowcount, $userid) {
            event\passphrase_verified::create_for_element($elementid,
                self::context_for_element($elementid), $rowcount, $userid)->trigger();
        });
    }

    /**
     * Logs that a check was charged against the official's attempts.
     *
     * @param int $elementid the element the check was asked for
     * @param api_error|null $error what the service answered, when it answered
     * @param int|null $attemptsleft how many tries remain
     * @param int $userid the account whose passphrase was refused
     */
    protected static function log_rejected(int $elementid, ?api_error $error,
            ?int $attemptsleft, int $userid): void {
        self::safely_trigger(function() use ($elementid, $error, $attemptsleft, $userid) {
            event\passphrase_rejected::create_for_element($elementid,
                self::context_for_element($elementid), $error, $attemptsleft,
                $userid)->trigger();
        });
    }

    /**
     * Logs a check that failed without costing the official anything.
     *
     * @param int $elementid the element the check was asked for
     * @param string $reason the exception's error code, never the service's own words
     * @param api_error|null $error what the service answered, when it answered
     * @param int $userid the account whose check this was
     */
    protected static function log_check_failed(int $elementid, string $reason,
            ?api_error $error, int $userid): void {
        self::safely_trigger(function() use ($elementid, $reason, $error, $userid) {
            event\passphrase_check_failed::create_for_element($elementid,
                self::context_for_element($elementid), $reason, $error, $userid)->trigger();
        });
    }

    /**
     * Triggers an event, and never lets the logging be the thing that fails.
     *
     * An attempt that has been spent has been spent, and a passphrase that has been
     * accepted has been accepted - both are already written to rows by the time anything
     * here runs. See event_logger, which is where the reasoning lives and which the
     * signing path uses for the same reason.
     *
     * @param callable $trigger builds and triggers the event
     */
    protected static function safely_trigger(callable $trigger): void {
        event_logger::safely($trigger, 'a passphrase check');
    }

    /**
     * Returns the context of the template holding an element.
     *
     * @param int $elementid the customcert_elements id
     * @return int the context id
     */
    protected static function context_for_element(int $elementid): int {
        global $DB;

        $pageid = $DB->get_field('customcert_elements', 'pageid', ['id' => $elementid], MUST_EXIST);
        $templateid = $DB->get_field('customcert_pages', 'templateid', ['id' => $pageid], MUST_EXIST);

        return (int) $DB->get_field('customcert_templates', 'contextid',
            ['id' => $templateid], MUST_EXIST);
    }

    /**
     * Builds the answer for a passphrase the service did not accept.
     *
     * @param string $reason the error code, never the service's own words
     * @param string $message what to show the official
     * @param int|null $attemptsleft how many tries are left, when an attempt was spent
     * @return array
     */
    protected static function refused(string $reason, string $message, ?int $attemptsleft = null,
            array $covered = []): array {
        return [
            'verified' => false,
            'reason' => $reason,
            'attemptsleft' => $attemptsleft,
            'message' => $message,
            // The elements this answer speaks for. A refusal about a NIK is a refusal for
            // every element registered to it, and asking again element by element is what
            // spent one official's whole budget on one typo.
            'covered' => array_values($covered),
        ];
    }

    /**
     * Charges one refused passphrase to every row it was a passphrase for.
     *
     * The budget defends one registered certificate against guessing, and a NIK is what
     * names that certificate - not an element. Spending the attempt on the one row the
     * browser happened to name left an official holding several elements with several
     * budgets and only ever one of them spent: five guesses per element, and a fresh
     * five by naming the next element. It also made the two halves disagree, because an
     * acceptance has always been recorded against every row sharing the NIK. The same
     * set, either way.
     *
     * @param int[] $rowids the signer rows this passphrase was for
     * @param string $reason the error code or failure category, never the service's words
     * @param api_error|null $error what the service answered, when it answered
     * @return int the smallest budget left among them, which is the one that runs out first
     */
    protected static function spend_attempt(array $rowids, string $reason = '',
            ?api_error $error = null): int {
        $left = signer_store::MAX_ATTEMPTS;

        foreach ($rowids as $rowid) {
            signer_store::record_failed_attempt((int) $rowid, $reason,
                $error ? $error->get_httpcode() : null,
                $error ? $error->get_apicode() : null);
            $left = min($left, signer_store::attempts_left((int) $rowid));
        }

        return $left;
    }

    /**
     * Finds the signer rows this official holds for one NIK, among their queued work.
     *
     * @param int $userid the signing official
     * @param string $nik the NIK whose passphrase the service has just accepted
     * @return int[] signer row ids
     */
    protected static function rows_for_nik(int $userid, string $nik): array {
        return array_values(self::elements_for_nik($userid, $nik));
    }

    /**
     * Finds this official's queued elements that sign for one NIK, with their signer rows.
     *
     * Keyed by element because the browser is told which elements an answer speaks for and
     * must never be told the NIK itself. One answer about one registered certificate
     * settles every element of it, and the loop then asks about none of them again: five
     * elements under one NIK used to mean five requests, five charged attempts and five
     * of the hour's checks for a single typo, and past fifteen elements the hourly ceiling
     * locked the official out of a queue they had not started.
     *
     * @param int $userid the official's account
     * @param string $nik the signer's NIK
     * @return array elementid => signer row id
     */
    protected static function elements_for_nik(int $userid, string $nik): array {
        global $DB;

        if ($nik === '') {
            return [];
        }

        $rows = [];
        $elementids = array_unique(array_map(fn($item) => (int) $item->elementid,
            signing_queue::items_for_user($userid)));

        foreach ($elementids as $elementid) {
            $signer = signer_store::get_by_element($elementid);
            if (!$signer || !signer_store::user_may_open($signer, $userid)) {
                continue;
            }

            $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data',
                ['id' => $elementid]));
            if ((string) ($elementdata->nik ?? '') === $nik) {
                $rows[(int) $elementid] = (int) $signer->id;
            }
        }

        return $rows;
    }
}
