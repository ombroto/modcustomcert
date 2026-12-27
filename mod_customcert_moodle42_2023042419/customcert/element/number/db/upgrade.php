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
 * Upgrade code for the number customcert element.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade the number element.
 *
 * @param int $oldversion the version we are upgrading from
 * @return bool
 */
function xmldb_customcertelement_number_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026122700) {

        // Says when the certificate a number was printed for was deleted. The row itself
        // is never deleted with the issue, because the next number in the series is read
        // from the highest one on record and a series that stepped back over a printed
        // number would print it twice. Every number already on record belongs to a
        // certificate that still exists, so they all start at 0.
        $table = new xmldb_table('customcert_number_issued');
        $field = new xmldb_field('timevoided', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'number');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026122700, 'customcertelement', 'number');
    }

    return true;
}
