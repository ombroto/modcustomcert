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
 * Upgrade code for the TTE customcert element.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade the TTE element.
 *
 * @param int $oldversion the version we are upgrading from
 * @return bool
 */
function xmldb_customcertelement_tte_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026080700) {

        $table = new xmldb_table('customcert_tte_signer');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('elementid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('passphrase', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'pending');
        $table->add_field('token', XMLDB_TYPE_CHAR, '64', null, null, null, null);
        $table->add_field('tokenexpiry', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeverified', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('elementid', XMLDB_KEY_FOREIGN_UNIQUE, ['elementid'], 'customcert_elements', ['id']);
        $table->add_index('token', XMLDB_INDEX_UNIQUE, ['token']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Move any passphrase that is currently sitting in plain text inside the
        // element's data column into the new table, and strip it from the JSON.
        $elements = $DB->get_records('customcert_elements', ['element' => 'tte']);
        foreach ($elements as $element) {
            $record = \customcertelement_tte\signer_store::ensure_row($element->id);

            $data = json_decode((string) $element->data, true);
            if (!is_array($data)) {
                continue;
            }

            if (!empty($data['passphrase'])) {
                \customcertelement_tte\signer_store::store_verified_passphrase($record->id, $data['passphrase']);
            }

            unset($data['passphrase']);
            $DB->set_field('customcert_elements', 'data', json_encode($data), ['id' => $element->id]);
        }

        upgrade_plugin_savepoint(true, 2026080700, 'customcertelement', 'tte');
    }

    return true;
}
