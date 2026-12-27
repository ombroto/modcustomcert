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
 * Record of who signs each TTE element, and of their link into the signing queue.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Record of who signs each TTE element, and of their link into the signing queue.
 *
 * The passphrase itself is never here, and never anywhere else: BSrE forbids any
 * mechanism for storing it in the application, the database or the session. This
 * table only remembers which account may sign, whether that account has ever had a
 * passphrase accepted, and the token that lets them reach their signing queue.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_store {

    /** @var string the table holding one row per TTE element. */
    const TABLE = 'customcert_tte_signer';

    /** @var string no passphrase has been verified yet. */
    const STATUS_PENDING = 'pending';

    /** @var string a passphrase has been accepted by the TTE service. */
    const STATUS_VERIFIED = 'verified';

    /** @var int failed passphrase attempts allowed before the token dies. */
    const MAX_ATTEMPTS = 5;

    /**
     * Returns the row for an element, or null if there is none yet.
     *
     * @param int $elementid the customcert_elements id
     * @return \stdClass|null
     */
    public static function get_by_element(int $elementid): ?\stdClass {
        global $DB;

        if (empty($elementid)) {
            return null;
        }

        $record = $DB->get_record(self::TABLE, ['elementid' => $elementid]);

        return $record ?: null;
    }

    /**
     * Returns the row carrying a token, or null if no row has it.
     *
     * @param string $token the token from the signer's link
     * @return \stdClass|null
     */
    public static function get_by_token(string $token): ?\stdClass {
        global $DB;

        if ($token === '') {
            return null;
        }

        $record = $DB->get_record(self::TABLE, ['token' => $token]);

        return $record ?: null;
    }

    /**
     * Returns the row for an element, creating a pending one with a fresh token if needed.
     *
     * @param int $elementid the customcert_elements id
     * @return \stdClass
     */
    public static function ensure_row(int $elementid): \stdClass {
        global $DB;

        if ($existing = self::get_by_element($elementid)) {
            return $existing;
        }

        $now = time();
        $record = new \stdClass();
        $record->elementid = $elementid;
        $record->userid = null;
        $record->status = self::STATUS_PENDING;
        $record->token = self::generate_token();
        $record->tokenexpiry = $now + self::get_token_lifetime();
        $record->attempts = 0;
        $record->timeverified = null;
        $record->timecreated = $now;
        $record->timemodified = $now;
        $record->id = $DB->insert_record(self::TABLE, $record);

        return $record;
    }

    /**
     * Issues a new token for an element, killing the previous one.
     *
     * A verified status is left in place: the official has already proved their
     * passphrase once, and a new link does not undo that.
     *
     * @param int $elementid the customcert_elements id
     * @return \stdClass the updated row
     */
    public static function regenerate_token(int $elementid): \stdClass {
        global $DB;

        $record = self::ensure_row($elementid);
        $record->token = self::generate_token();
        $record->tokenexpiry = time() + self::get_token_lifetime();
        $record->attempts = 0;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);

        return $record;
    }

    /**
     * Binds the element's passphrase link to a Moodle account.
     *
     * @param int $elementid the customcert_elements id
     * @param int|null $userid the account allowed to open the link, or null to unbind
     * @return int|null the account that was bound before this call
     */
    public static function set_signer_user(int $elementid, ?int $userid): ?int {
        global $DB;

        $record = self::ensure_row($elementid);
        $previous = isset($record->userid) ? (int) $record->userid : null;

        if ($previous === $userid) {
            return $previous;
        }

        $record->userid = $userid;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);

        return $previous;
    }

    /**
     * Returns the account bound to an element's passphrase link.
     *
     * @param int $elementid the customcert_elements id
     * @return int|null null when no account has been set
     */
    public static function get_signer_userid(int $elementid): ?int {
        $record = self::get_by_element($elementid);

        return $record && !empty($record->userid) ? (int) $record->userid : null;
    }

    /**
     * Whether a signer row names the account that may open its link.
     *
     * A row made before signer login was required names nobody. Such a row still
     * counts as verified everywhere that status is read, so the elements relying on it
     * keep working - but nobody can open its link until an operator says whose it is,
     * because "no account" must never mean "any account".
     *
     * @param \stdClass $record a row from this table
     * @return bool
     */
    public static function has_signer_user(\stdClass $record): bool {
        return !empty($record->userid);
    }

    /**
     * Whether this logged in user is the official the link was issued to.
     *
     * @param \stdClass $record a row from this table
     * @param int $userid the logged in user
     * @return bool
     */
    public static function user_may_open(\stdClass $record, int $userid): bool {
        return self::has_signer_user($record) && (int) $record->userid === $userid;
    }

    /**
     * Whether a row's token can still be used to submit a passphrase.
     *
     * @param \stdClass $record a row from this table
     * @return bool
     */
    public static function token_is_live(\stdClass $record): bool {
        return !empty($record->token)
            && !empty($record->tokenexpiry)
            && $record->tokenexpiry > time()
            && !self::attempts_exhausted($record);
    }

    /**
     * Whether this official has spent every try the budget allows.
     *
     * Asked separately from token_is_live() because the two halves of that answer are
     * enforced in different places. The expiry belongs to the link, and is read where a
     * link is consumed. The budget belongs to the registered certificate behind the NIK,
     * and has to be read wherever a passphrase is offered to the service - including the
     * central signing page, which has no token in it at all. Keeping this inside
     * token_is_live() rather than beside it would let the two drift, and a budget that
     * one caller reads and another does not is how MAX_ATTEMPTS came to mean nothing.
     *
     * @param \stdClass $record a row from this table
     * @return bool
     */
    public static function attempts_exhausted(\stdClass $record): bool {
        return (int) $record->attempts >= self::MAX_ATTEMPTS;
    }

    /**
     * Counts a rejected passphrase against the token's attempt budget.
     *
     * @param int $rowid the id of the row in this table
     * @param string $reason the error code or failure category, never the service's words
     * @param int|null $httpcode the HTTP status the service answered with, if it answered
     * @param string|null $apicode the service's own numeric code, already validated as digits
     */
    public static function record_failed_attempt(int $rowid, string $reason = '',
            ?int $httpcode = null, ?string $apicode = null): void {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['id' => $rowid], '*', MUST_EXIST);
        $record->attempts = $record->attempts + 1;
        // The error code, never the service's own words: this is read back on an admin
        // screen long after the request, and a reply can quote the passphrase.
        $record->lastfailure = $reason !== '' ? $reason : null;
        // The two codes beside it rather than inside it. Together they are the difference
        // between "this official keeps mistyping" and "the service was down all morning",
        // which is the question an administrator opens this row to answer. Both are
        // safe to keep: a status is a number and the service code has been checked
        // against a digits-only pattern before it ever gets here.
        $record->lastfailurehttp = $httpcode;
        $record->lastfailurecode = $apicode;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Returns how many tries an official has left before the link dies.
     *
     * @param int $rowid the signer row id
     * @return int never below zero
     */
    public static function attempts_left(int $rowid): int {
        global $DB;

        $attempts = (int) $DB->get_field(self::TABLE, 'attempts', ['id' => $rowid]);

        return max(0, self::MAX_ATTEMPTS - $attempts);
    }

    /**
     * Records that the TTE service has accepted this official's passphrase.
     *
     * The passphrase itself is not an argument and is not written anywhere: all that
     * is kept is the fact that one was accepted. The token deliberately survives,
     * because the link is now how the official reaches their signing queue - killing
     * it here would lock them out the moment they first proved who they were.
     *
     * @param int $rowid the id of the row in this table
     */
    public static function mark_verified(int $rowid): void {
        global $DB;

        $now = time();
        $record = $DB->get_record(self::TABLE, ['id' => $rowid], '*', MUST_EXIST);
        $record->status = self::STATUS_VERIFIED;
        $record->attempts = 0;
        $record->lastfailure = null;
        $record->lastfailurehttp = null;
        $record->lastfailurecode = null;
        $record->timeverified = $now;
        $record->timemodified = $now;
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Forgets that a passphrase was ever verified and starts over with a fresh token.
     *
     * Used when the NIK changes: the official who verified belongs to the old NIK, so
     * whoever signs for the new one has to prove their own passphrase.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function invalidate(int $elementid): void {
        global $DB;

        $record = self::ensure_row($elementid);
        $record->status = self::STATUS_PENDING;
        $record->token = self::generate_token();
        $record->tokenexpiry = time() + self::get_token_lifetime();
        $record->attempts = 0;
        $record->timeverified = null;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Removes the row belonging to an element.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function delete_for_element(int $elementid): void {
        global $DB;

        if (empty($elementid)) {
            return;
        }

        $DB->delete_records(self::TABLE, ['elementid' => $elementid]);
    }

    /**
     * Returns the no-login URL the signer uses to supply their passphrase.
     *
     * @param \stdClass $record a row from this table
     * @return \moodle_url
     */
    public static function get_link(\stdClass $record): \moodle_url {
        return new \moodle_url('/mod/customcert/element/tte/passphrase.php', ['token' => $record->token]);
    }

    /**
     * Returns how long a new token stays valid, in seconds.
     *
     * @return int
     */
    protected static function get_token_lifetime(): int {
        $days = (int) get_config('customcertelement_tte', 'tokenexpirydays');

        if ($days <= 0) {
            $days = 7;
        }

        return $days * DAYSECS;
    }

    /**
     * Returns a fresh, unguessable token.
     *
     * @return string 64 hexadecimal characters
     */
    protected static function generate_token(): string {
        return bin2hex(random_bytes(32));
    }
}
