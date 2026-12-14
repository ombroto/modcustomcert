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
 * Storage for TTE signing passphrases.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Storage for TTE signing passphrases.
 *
 * The passphrase belongs to the signing official, not to the person designing
 * the certificate, so it is kept out of customcert_elements.data - that column
 * is copied verbatim by load_template.php and would leak the passphrase into
 * every template that loads this one.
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

    /** @var string a passphrase was accepted once but has outlived its validity. */
    const STATUS_EXPIRED = 'expired';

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
        $record->passphrase = null;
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
     * Any already verified passphrase is left in place so certificates keep
     * working until the signer actually supplies a replacement.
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
     * A row made before signer login was required names nobody. Such a row is still
     * honoured everywhere a passphrase that was already verified is read, so the
     * certificates relying on it keep working - but nobody can open its link until an
     * operator says whose it is, because "no account" must never mean "any account".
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
            && $record->attempts < self::MAX_ATTEMPTS;
    }

    /**
     * Counts a rejected passphrase against the token's attempt budget.
     *
     * @param int $rowid the id of the row in this table
     */
    public static function record_failed_attempt(int $rowid, string $reason = ''): void {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['id' => $rowid], '*', MUST_EXIST);
        $record->attempts = $record->attempts + 1;
        // The error code, never the service's own words: this is read back on an admin
        // screen long after the request, and a reply can quote the passphrase.
        $record->lastfailure = $reason !== '' ? $reason : null;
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
     * Stores a passphrase the TTE service has accepted, and kills the token.
     *
     * @param int $rowid the id of the row in this table
     * @param string $passphrase the plain passphrase, encrypted before storing
     */
    public static function store_verified_passphrase(int $rowid, string $passphrase): void {
        global $DB;

        $now = time();
        $record = $DB->get_record(self::TABLE, ['id' => $rowid], '*', MUST_EXIST);
        $record->passphrase = \core\encryption::encrypt($passphrase);
        $record->status = self::STATUS_VERIFIED;
        $record->token = null;
        $record->tokenexpiry = null;
        $record->attempts = 0;
        $record->lastfailure = null;
        $record->timeverified = $now;
        $record->timemodified = $now;
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Returns the decrypted passphrase for an element.
     *
     * @param int $elementid the customcert_elements id
     * @return string
     * @throws \moodle_exception if no verified passphrase exists or it cannot be decrypted
     */
    public static function get_passphrase(int $elementid): string {
        $record = self::get_by_element($elementid);

        if (!$record || $record->status !== self::STATUS_VERIFIED || empty($record->passphrase)) {
            throw new \moodle_exception('passphrasenotverified', 'customcertelement_tte');
        }

        // Checked here rather than on a schedule, so a passphrase that has outlived its
        // validity can never reach the signing service however the certificate is issued.
        if (self::has_expired($record)) {
            self::expire($elementid);
            throw new \moodle_exception('passphraseexpired', 'customcertelement_tte');
        }

        try {
            return \core\encryption::decrypt($record->passphrase);
        } catch (\moodle_exception $e) {
            throw new \moodle_exception('passphraseunreadable', 'customcertelement_tte');
        }
    }


    /**
     * Returns the moment a verified passphrase stops being usable.
     *
     * @param \stdClass $record the signer row
     * @return int|null the expiry timestamp, or null when it never expires
     */
    public static function passphrase_expiry(\stdClass $record): ?int {
        $lifetime = self::get_passphrase_lifetime();

        if ($lifetime <= 0 || empty($record->timeverified)) {
            return null;
        }

        return (int) $record->timeverified + $lifetime;
    }

    /**
     * Whether a verified passphrase has outlived its validity.
     *
     * @param \stdClass $record the signer row
     * @return bool
     */
    public static function has_expired(\stdClass $record): bool {
        $expiry = self::passphrase_expiry($record);

        return $expiry !== null && $expiry <= time();
    }

    /**
     * Throws away the stored passphrase and marks the row expired.
     *
     * No fresh token is issued here. Expiry is not the same event as deciding to ask
     * the official for a new passphrase, and a link nobody asked for is a link that
     * sits unused until it expires too.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function expire(int $elementid): void {
        global $DB;

        $record = self::get_by_element($elementid);

        if (!$record || $record->status === self::STATUS_EXPIRED) {
            return;
        }

        $record->passphrase = null;
        $record->status = self::STATUS_EXPIRED;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * How long a verified passphrase stays usable, in seconds.
     *
     * @return int the lifetime in seconds, or 0 when passphrases never expire
     */
    protected static function get_passphrase_lifetime(): int {
        $days = (int) get_config('customcertelement_tte', 'passphrasevaliditydays');

        return $days > 0 ? $days * DAYSECS : 0;
    }

    /**
     * Drops the stored passphrase and starts over with a fresh token.
     *
     * Used when the NIK changes: the stored passphrase belongs to the old NIK.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function invalidate(int $elementid): void {
        global $DB;

        $record = self::ensure_row($elementid);
        $record->passphrase = null;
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
