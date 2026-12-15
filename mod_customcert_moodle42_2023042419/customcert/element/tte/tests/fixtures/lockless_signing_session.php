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
 * Signing sessions that answer for the lock, so the tests drive the refusal they own.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/capturing_signing_session.php');

/**
 * A signing session that never gets the lock.
 *
 * The lock itself is core's and is not retested here. What the plugin owns is what it
 * does when the lock is held by someone else, and a real second holder cannot be staged
 * inside one PHPUnit process: lock_config::get_lock_factory() builds a new factory for
 * every call, so the factory's own openlocks guard never fires, and both acquires then
 * run on the one database connection the test has - where the lock is re-entrant and is
 * granted twice.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lockless_signing_session extends capturing_signing_session {

    /**
     * Answers as a lock held by another request.
     *
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @return false
     */
    protected static function get_lock(int $issueid, int $elementid) {
        return false;
    }
}

/**
 * A signing session whose lock records that it was released.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class counting_lock_signing_session extends capturing_signing_session {

    /** @var int locks handed out. */
    public static $taken = 0;

    /** @var int locks released again. */
    public static $released = 0;

    /** @var string[] the resource keys asked for, in order. */
    public static $keys = [];

    /**
     * Resets the bookkeeping between tests.
     */
    public static function reset_locks(): void {
        self::$taken = 0;
        self::$released = 0;
        self::$keys = [];
    }

    /**
     * Hands out a lock that counts its own release.
     *
     * @param int $issueid the customcert_issues id
     * @param int $elementid the customcert_elements id
     * @return counting_lock
     */
    protected static function get_lock(int $issueid, int $elementid) {
        self::$taken++;
        self::$keys[] = $issueid . '_' . $elementid;

        return new counting_lock();
    }
}

/**
 * A lock that only counts.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class counting_lock {

    /**
     * Notes the release.
     *
     * @return bool
     */
    public function release() {
        counting_lock_signing_session::$released++;

        return true;
    }
}
