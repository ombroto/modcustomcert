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
 * Hands out and remembers the number printed on each certificate.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

/**
 * Hands out and remembers the number printed on each certificate.
 *
 * A number that has been printed cannot be taken back, so each one is written down
 * against the certificate it was given to and read back from there ever after. The
 * next number comes from the highest (or lowest) already handed out rather than from
 * how many rows there are, because counting rows would hand a deleted certificate's
 * number to the next learner in line.
 *
 * Working the next number out is a read followed by a write, and two requests that read
 * before either writes both arrive at the same number. One of them loses on the unique
 * index. That is the last line of defence and it is still here, but it cannot be the
 * first: a class of fifty finishing together produced a burst of requests in which
 * retrying five times was not enough and seventeen learners were told their certificate
 * could not be numbered. So the read and the write happen inside a lock held per series,
 * where the read is never stale and the retry loop has nothing left to catch.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class number_store {

    /** @var string the table holding one row per numbered certificate. */
    const TABLE = 'customcert_number_issued';

    /** @var int how many times to retry when another certificate takes the number first. */
    const MAX_ATTEMPTS = 5;

    /** @var string the lock type the series lock is taken from. */
    const LOCK_TYPE = 'customcertelement_number';

    /** @var int seconds to wait for the series lock before giving up on it. */
    const LOCK_TIMEOUT = 10;

    /**
     * Returns the number printed on a certificate, allocating one the first time.
     *
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @param int $issueid the customcert_issues id being numbered
     * @param int $startfrom the number the series opens with
     * @param bool $increment true to count up, false to count down
     * @return int the number, before any padding
     * @throws \moodle_exception if a number could not be settled on
     */
    public static function get_number(int $elementid, int $customcertid, int $issueid, int $startfrom,
            bool $increment): int {
        // The common case by a long way: the certificate has been numbered before and is
        // only being rendered again. Reading it here keeps every download after the first
        // off the lock entirely.
        $number = self::recorded_number($elementid, $issueid);
        if ($number !== null) {
            return $number;
        }

        $lock = static::get_lock($elementid, $customcertid);

        if (!$lock) {
            // Waited and never got it. Allocating anyway is better than refusing the
            // certificate: the unique index below still makes two identical numbers
            // impossible, it is only the retrying that becomes necessary again.
            return static::allocate($elementid, $customcertid, $issueid, $startfrom, $increment);
        }

        try {
            return static::allocate($elementid, $customcertid, $issueid, $startfrom, $increment);
        } finally {
            // In a finally, so a failed allocation releases the series for everyone else
            // instead of leaving the rest of the class waiting out the timeout.
            $lock->release();
        }
    }

    /**
     * Takes the lock that lets one request at a time number one series.
     *
     * Core's lock API, keyed by the element and the activity together, which is exactly
     * the scope the series runs in: two activities, or two number elements on one
     * certificate, keep their own series and never wait on each other.
     *
     * A seam, so the suite can drive what happens when the lock cannot be had. A real
     * second holder cannot be staged inside one PHPUnit process: the lock is taken on the
     * test's own database connection, where it is re-entrant and is granted twice.
     *
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @return \core\lock\lock|false the lock, or false when the wait ran out
     */
    protected static function get_lock(int $elementid, int $customcertid) {
        return \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)
            ->get_lock($elementid . '_' . $customcertid, self::LOCK_TIMEOUT);
    }

    /**
     * Works out and writes down this certificate's number.
     *
     * Called with the series lock held, and written so that it is still correct without
     * it. The first thing it does is look again: between asking for the lock and getting
     * it, the request that held it may have been numbering this very certificate.
     *
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @param int $issueid the customcert_issues id being numbered
     * @param int $startfrom the number the series opens with
     * @param bool $increment true to count up, false to count down
     * @return int the number, before any padding
     * @throws \moodle_exception if a number could not be settled on
     */
    protected static function allocate(int $elementid, int $customcertid, int $issueid, int $startfrom,
            bool $increment): int {
        global $DB;

        $number = self::recorded_number($elementid, $issueid);
        if ($number !== null) {
            return $number;
        }

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $number = self::next_number($elementid, $customcertid, $startfrom, $increment);

            try {
                $DB->insert_record(self::TABLE, (object) [
                    'elementid' => $elementid,
                    'customcertid' => $customcertid,
                    'issueid' => $issueid,
                    'number' => $number,
                    'timevoided' => 0,
                    'timecreated' => time(),
                ]);

                return $number;
            } catch (\dml_write_exception $e) {
                // Another certificate was numbered between working this number out and
                // writing it down. The unique index is what caught it. Whichever row
                // landed first stands, so look again rather than overwrite anything.
                $recorded = self::recorded_number($elementid, $issueid);
                if ($recorded !== null) {
                    return $recorded;
                }
            }
        }

        throw new \moodle_exception('couldnotallocatenumber', 'customcertelement_number');
    }

    /**
     * Returns the number already written down for a certificate, if there is one.
     *
     * A voided row answers here as readily as a live one, and is brought back to life in
     * answering. Voiding burns a number so that no *other* certificate is given it; the
     * certificate it was printed for keeps it. An issue id that comes back - which is how
     * a restored site reuses them - is therefore served the number it already carries
     * rather than a second one, and the series neither repeats nor skips.
     *
     * @param int $elementid the customcert_elements id
     * @param int $issueid the customcert_issues id
     * @return int|null the number, or null when this certificate has never been numbered
     */
    protected static function recorded_number(int $elementid, int $issueid): ?int {
        global $DB;

        if (!$existing = $DB->get_record(self::TABLE, ['elementid' => $elementid, 'issueid' => $issueid])) {
            return null;
        }

        if ($existing->timevoided) {
            $DB->set_field(self::TABLE, 'timevoided', 0, ['id' => $existing->id]);
        }

        return (int) $existing->number;
    }

    /**
     * Works out which number this series should hand out next.
     *
     * Voided rows count. They are the whole reason the row outlives the issue: the
     * numbers on them have been printed, and a series that stepped back over them would
     * print one of them a second time.
     *
     * @param int $elementid the customcert_elements id
     * @param int $customcertid the activity the series belongs to
     * @param int $startfrom the number the series opens with
     * @param bool $increment true to count up, false to count down
     * @return int
     */
    protected static function next_number(int $elementid, int $customcertid, int $startfrom, bool $increment): int {
        global $DB;

        $aggregate = $increment ? 'MAX(number)' : 'MIN(number)';
        $sql = "SELECT $aggregate
                  FROM {" . self::TABLE . "}
                 WHERE elementid = :elementid
                   AND customcertid = :customcertid";

        $edge = $DB->get_field_sql($sql, ['elementid' => $elementid, 'customcertid' => $customcertid]);

        // Nothing has been numbered yet, so this certificate opens the series.
        if ($edge === null || $edge === false) {
            return $startfrom;
        }

        return $increment ? (int) $edge + 1 : (int) $edge - 1;
    }

    /**
     * Burns the numbers belonging to certificates that are being deleted.
     *
     * ---------------------------------------------------------------------------------
     * The rule: a number this series has handed out is never handed to another
     * certificate, not even after the certificate it was printed on is deleted.
     * ---------------------------------------------------------------------------------
     * The next number is the highest (or lowest) one on record, so the record has to
     * outlive the issue. Deleting the row along with the issue would drop the series back
     * onto a number that is already printed on a certificate somebody is holding, and the
     * two would then be impossible to tell apart. So the row stays exactly where it is and
     * only gets a date on it, saying the certificate it was issued to is gone. Nothing
     * reads that date to make a decision; it is there so that anyone looking at the table
     * can see why a number has no certificate behind it.
     *
     * Deleting rows here is only ever right when the element itself goes, which is what
     * delete_for_element() is for: the series goes with it and there is no next number.
     *
     * @param array $issueids the customcert_issues ids whose numbers are being burnt
     */
    public static function void_for_issues(array $issueids): void {
        global $DB;

        $issueids = array_values(array_unique(array_map('intval', $issueids)));
        if (!$issueids) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($issueids, SQL_PARAMS_NAMED, 'issue');
        $params['now'] = time();

        $DB->execute("UPDATE {" . self::TABLE . "}
                         SET timevoided = :now
                       WHERE timevoided = 0
                         AND issueid $insql", $params);
    }

    /**
     * Forgets every number an element handed out.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function delete_for_element(int $elementid): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['elementid' => $elementid]);
    }
}
