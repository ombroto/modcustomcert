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
 * Number stores that answer for the series lock, so the tests drive what the plugin owns.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

defined('MOODLE_INTERNAL') || die();

/**
 * A store that never gets the series lock.
 *
 * The lock itself is core's and is not retested here. What the plugin owns is what it does
 * when the wait runs out, and a real second holder cannot be staged inside one PHPUnit
 * process: the lock is taken on the test's own database connection, where it is re-entrant
 * and is granted twice.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lockless_number_store extends number_store {

    /**
     * Answers as a lock the wait never produced.
     *
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @return false
     */
    protected static function get_lock(int $elementid, int $customcertid) {
        return false;
    }
}

/**
 * A store whose lock records that it was taken and given back.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class counting_lock_number_store extends number_store {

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
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @return counting_number_lock
     */
    protected static function get_lock(int $elementid, int $customcertid) {
        self::$taken++;
        self::$keys[] = $elementid . '_' . $customcertid;

        return new counting_number_lock();
    }
}

/**
 * A store that takes a lock but cannot write, so the release has to survive a failure.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class failing_number_store extends counting_lock_number_store {

    /**
     * Fails the way a series that has run out of attempts fails.
     *
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @param int $issueid the customcert_issues id being numbered
     * @param int $startfrom the number the series opens with
     * @param bool $increment true to count up, false to count down
     * @return int
     * @throws \moodle_exception always
     */
    protected static function allocate(int $elementid, int $customcertid, int $issueid, int $startfrom,
            bool $increment): int {
        throw new \moodle_exception('couldnotallocatenumber', 'customcertelement_number');
    }
}

/**
 * A lock that only counts.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class counting_number_lock {

    /**
     * Notes the release.
     *
     * @return bool
     */
    public function release() {
        counting_lock_number_store::$released++;

        return true;
    }
}
