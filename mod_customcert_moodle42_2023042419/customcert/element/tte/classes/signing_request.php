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

        $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data',
            ['id' => $elementid], MUST_EXIST));
        $nik = (string) ($elementdata->nik ?? '');

        // Every row an acceptance would mark verified, worked out before the service is
        // asked, because a refusal has to be charged to exactly the same set. The row
        // the browser named is in it whether or not the queue lists its element, so a
        // refusal always costs at least the attempt it used to cost.
        $rowids = array_values(array_unique(array_merge([(int) $signer->id],
            self::rows_for_nik($userid, $nik))));

        try {
            static::check_with_service($nik, $passphrase);
        } catch (transport_exception $e) {
            // The service was unreachable - not the official's fault, so it costs them
            // nothing.
            return self::refused($e->errorcode, $e->getMessage());
        } catch (service_auth_exception $e) {
            // This site's own API account was refused, so the service never looked at the
            // passphrase. Burning an attempt here would lock the official out over a
            // setting only an administrator can fix.
            return self::refused($e->errorcode, $e->getMessage());
        } catch (passphrase_rejected_exception $e) {
            $left = self::spend_attempt($rowids, $e->get_underlying_code());

            return self::refused($e->errorcode, $e->getMessage() . ' ' .
                get_string('passphraseattemptsleft', 'customcertelement_tte', $left), $left);
        } catch (\moodle_exception $e) {
            return self::refused($e->errorcode, $e->getMessage(), self::spend_attempt($rowids));
        }

        // All this records is that a passphrase was accepted - the passphrase itself is
        // not an argument to it. Every element of this official's that signs for the same
        // NIK is the same registered certificate, so the service's answer is about all of
        // them; leaving the others pending would refuse them one by one in the loop for
        // something that has just been proved.
        foreach ($rowids as $rowid) {
            signer_store::mark_verified($rowid);
        }

        return [
            'verified' => true,
            'reason' => null,
            'attemptsleft' => null,
            'message' => get_string('signingverified', 'customcertelement_tte'),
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
     * Builds the answer for a passphrase the service did not accept.
     *
     * @param string $reason the error code, never the service's own words
     * @param string $message what to show the official
     * @param int|null $attemptsleft how many tries are left, when an attempt was spent
     * @return array
     */
    protected static function refused(string $reason, string $message, ?int $attemptsleft = null): array {
        return [
            'verified' => false,
            'reason' => $reason,
            'attemptsleft' => $attemptsleft,
            'message' => $message,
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
     * @param string $reason the error code, never the service's own words
     * @return int the smallest budget left among them, which is the one that runs out first
     */
    protected static function spend_attempt(array $rowids, string $reason = ''): int {
        $left = signer_store::MAX_ATTEMPTS;

        foreach ($rowids as $rowid) {
            signer_store::record_failed_attempt((int) $rowid, $reason);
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
        global $DB;

        if ($nik === '') {
            return [];
        }

        $rowids = [];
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
                $rowids[] = (int) $signer->id;
            }
        }

        return $rowids;
    }
}
