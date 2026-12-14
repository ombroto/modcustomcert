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
 * Finds the Moodle account a TTE element's passphrase link belongs to.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Finds the Moodle account a TTE element's passphrase link belongs to.
 *
 * The operator designing the certificate types an email address or a username and
 * this turns it into a user id. Core's own user selector is not used on purpose:
 * it goes through core_user_search_identity, which demands
 * moodle/user:viewalldetails in the system context. That capability belongs to
 * managers, while mod/customcert:manage is also held by editing teachers, so the
 * selector would simply be empty for half the people who have to use this form.
 *
 * Typing a whole address and being told yes or no is a narrower window into the
 * user table than a search box that completes as you type, and it is the reason
 * every answer here goes through the rate limiter.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_lookup {

    /** @var string nothing on this site matches what was typed. */
    const REASON_UNKNOWN = 'signeruserunknown';

    /** @var string the account exists but has been suspended. */
    const REASON_SUSPENDED = 'signerusersuspended';

    /** @var string the account has been deleted. */
    const REASON_DELETED = 'signeruserdeleted';

    /** @var string the guest account, which nobody signs as. */
    const REASON_GUEST = 'signeruserguest';

    /** @var string the account has never been confirmed, so it cannot log in. */
    const REASON_UNCONFIRMED = 'signeruserunconfirmed';

    /** @var string the account's authentication method does not allow logging in. */
    const REASON_CANNOTLOGIN = 'signerusercannotlogin';

    /** @var string two different accounts answer to what was typed. */
    const REASON_AMBIGUOUS = 'signeruserambiguous';

    /** @var string this operator has looked up too many addresses for now. */
    const REASON_RATELIMITED = 'signeruserlookupratelimited';

    /** @var array<string, \stdClass> answers already given during this request. */
    protected static $answers = [];

    /**
     * Resolves typed text to the account that may open a passphrase link.
     *
     * One save asks this twice - once from validation and once from the code that
     * stores the binding - and it asks from two different element objects, because
     * edit_element.php builds a fresh instance between the two. The memo therefore
     * lives here rather than on the element: without it the second question could be
     * the one that runs out of allowance, and a save whose validation had just passed
     * would store nothing at all.
     *
     * @param string $query an email address or a username
     * @return \stdClass ->user (\stdClass|null) and ->reason (string|null); exactly one is set
     */
    public static function resolve(string $query): \stdClass {
        global $CFG, $DB, $USER;

        $query = \core_text::strtolower(trim($query));

        if ($query === '') {
            return self::failure(self::REASON_UNKNOWN);
        }

        // Keyed by operator as well as text, because the allowance is theirs.
        $memokey = (int) $USER->id . '|' . $query;

        if (array_key_exists($memokey, self::$answers)) {
            return self::$answers[$memokey];
        }

        // Counted here rather than at the call sites so both ways into this - the
        // check button and the validation that runs whether or not it was pressed -
        // are covered by the one rule and neither can be forgotten.
        if (!rate_limiter::allow_user_lookup((int) $USER->id)) {
            // Deliberately not memoised: a refusal is about the clock, not about the
            // text, and remembering it would keep answering with it after the hour
            // turned over in a long-running process.
            return self::failure(self::REASON_RATELIMITED);
        }

        self::$answers[$memokey] = self::look_up($query);

        return self::$answers[$memokey];
    }

    /**
     * Asks the database who answers to this text, and whether they may sign.
     *
     * @param string $query an email address or a username, already lowercased and trimmed
     * @return \stdClass ->user and ->reason
     */
    protected static function look_up(string $query): \stdClass {
        global $CFG, $DB;

        // Deleted accounts are fetched too. Core mangles a deleted user's username and
        // email on the way out, so this will usually miss them, but when it does find
        // one the operator is told the account is gone instead of that it never was -
        // and no new link is ever bound to it.
        // Plain LOWER() rather than $DB->sql_equal(): the comparison is already being
        // made against a lowercased needle, and sql_equal's case-insensitive mode
        // lowercases the column itself on some drivers, which would nest the calls.
        $select = 'mnethostid = :mnethostid AND (LOWER(email) = :email OR LOWER(username) = :username)';
        $matches = $DB->get_records_select('user', $select, [
            'mnethostid' => $CFG->mnet_localhost_id,
            'email' => $query,
            'username' => $query,
        ], 'deleted ASC, id ASC');

        if (!$matches) {
            return self::failure(self::REASON_UNKNOWN);
        }

        $live = array_filter($matches, function($user) {
            return empty($user->deleted);
        });

        if (!$live) {
            return self::failure(self::REASON_DELETED);
        }

        // One person's username being another person's email address is rare and almost
        // always an accident, but picking one of the two silently would bind the link to
        // whichever row sorted first. The operator is asked to be more specific instead.
        if (count($live) > 1) {
            return self::failure(self::REASON_AMBIGUOUS);
        }

        $user = reset($live);

        if (isguestuser($user)) {
            return self::failure(self::REASON_GUEST);
        }

        if (!empty($user->suspended)) {
            return self::failure(self::REASON_SUSPENDED);
        }

        // An unconfirmed account cannot log in, so binding a link to it would produce a
        // link nobody can open and no error anyone could act on.
        if (empty($user->confirmed)) {
            return self::failure(self::REASON_UNCONFIRMED);
        }

        // The same failure wearing a different hat. 'nologin' is what core leaves on a
        // retired account, and what imports use for staff who must never sign in, so an
        // address that looks perfectly ordinary can belong to an account that cannot.
        if (($user->auth ?? '') === 'nologin') {
            return self::failure(self::REASON_CANNOTLOGIN);
        }

        $result = new \stdClass();
        $result->user = $user;
        $result->reason = null;

        return $result;
    }

    /**
     * Forgets every answer given so far.
     *
     * A web request is one question and then its answer, so nothing in normal use needs
     * this. Tests do: they run many requests' worth of work in one process, and an
     * answer remembered from an earlier test would be returned for a user created
     * afresh in the next one.
     */
    public static function clear_memo(): void {
        self::$answers = [];
    }

    /**
     * Returns the account bound to a signer row, when it still exists and can still sign.
     *
     * @param int|null $userid the stored user id
     * @return \stdClass|null the user record, or null when there is none to show
     */
    public static function get_bound_user(?int $userid): ?\stdClass {
        global $DB;

        if (empty($userid)) {
            return null;
        }

        $user = $DB->get_record('user', ['id' => $userid]);

        return $user ?: null;
    }

    /**
     * Wraps a refusal in the shape resolve() promises.
     *
     * @param string $reason one of this class's REASON_ constants
     * @return \stdClass
     */
    protected static function failure(string $reason): \stdClass {
        $result = new \stdClass();
        $result->user = null;
        $result->reason = $reason;

        return $result;
    }
}
