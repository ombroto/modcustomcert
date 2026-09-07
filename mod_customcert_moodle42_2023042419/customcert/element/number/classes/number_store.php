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
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class number_store {

    /** @var string the table holding one row per numbered certificate. */
    const TABLE = 'customcert_number_issued';

    /** @var int how many times to retry when another certificate takes the number first. */
    const MAX_ATTEMPTS = 5;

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
        global $DB;

        if ($existing = $DB->get_record(self::TABLE, ['elementid' => $elementid, 'issueid' => $issueid])) {
            return (int) $existing->number;
        }

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $number = self::next_number($elementid, $customcertid, $startfrom, $increment);

            try {
                $DB->insert_record(self::TABLE, (object) [
                    'elementid' => $elementid,
                    'customcertid' => $customcertid,
                    'issueid' => $issueid,
                    'number' => $number,
                    'timecreated' => time(),
                ]);

                return $number;
            } catch (\dml_write_exception $e) {
                // Another certificate was numbered between working this number out and
                // writing it down. The unique index is what caught it. Whichever row
                // landed first stands, so look again rather than overwrite anything.
                if ($existing = $DB->get_record(self::TABLE, ['elementid' => $elementid, 'issueid' => $issueid])) {
                    return (int) $existing->number;
                }
            }
        }

        throw new \moodle_exception('couldnotallocatenumber', 'customcertelement_number');
    }

    /**
     * Works out which number this series should hand out next.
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
     * Forgets every number an element handed out.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function delete_for_element(int $elementid): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['elementid' => $elementid]);
    }
}
