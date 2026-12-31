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

        // Give every existing element a signer row, and strip any passphrase that is
        // currently sitting in plain text inside the element's data column.
        $elements = $DB->get_records('customcert_elements', ['element' => 'tte']);
        foreach ($elements as $element) {
            \customcertelement_tte\signer_store::ensure_row($element->id);

            $data = json_decode((string) $element->data, true);
            if (!is_array($data)) {
                continue;
            }

            // The passphrase itself is not carried over - it is never stored any more.
            // Stripping it from the JSON is still the point of this loop: data is copied
            // verbatim by load_template.php, so a plaintext secret left here would spread.
            unset($data['passphrase']);
            $DB->set_field('customcert_elements', 'data', json_encode($data), ['id' => $element->id]);
        }

        upgrade_plugin_savepoint(true, 2026080700, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026080720) {
        // One row per signature attempt. A certificate can need several officials, and
        // the learner is handed whatever was signed by the time the chain stopped, so
        // this table is the only place a missing signature is visible.
        $table = new xmldb_table('customcert_tte_signature');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, true, null);
        $table->add_field('issueid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('elementid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('nik', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, '');
        $table->add_field('tampilan', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'invisible');
        $table->add_field('signorder', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'signed');
        $table->add_field('documentid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('reason', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('issueid-signorder', XMLDB_INDEX_NOTUNIQUE, ['issueid', 'signorder']);
        $table->add_index('elementid', XMLDB_INDEX_NOTUNIQUE, ['elementid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026080720, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026080721) {
        // Why the last passphrase attempt was turned down. Held as an error code rather
        // than the service's own words, because a reply can quote the passphrase back.
        $table = new xmldb_table('customcert_tte_signer');
        $field = new xmldb_field('lastfailure', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'attempts');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026080721, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026080730) {
        // Which Moodle account may open this element's passphrase link. The signing
        // official now has to log in, and the token alone only says which element is
        // being signed - this column is what says who.
        //
        // Deliberately nullable, and deliberately left null here. Rows that exist on a
        // live site were made before any account was required, and a column filled with
        // a guess would bind a link to the wrong person. A verified row with no account
        // keeps working for the certificates that already rely on it; the next time its
        // passphrase is supplied, an account has to be set first.
        $table = new xmldb_table('customcert_tte_signer');
        $field = new xmldb_field('userid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'elementid');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026080730, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026121540) {
        // BSrE forbids storing the passphrase at all, so the column goes, and with it
        // every row's stored secret. Rows whose status was 'expired' only ever meant
        // "the stored passphrase aged out"; with nothing stored there is nothing to
        // age, so they return to 'pending'.
        $DB->set_field('customcert_tte_signer', 'status', 'pending', ['status' => 'expired']);

        $table = new xmldb_table('customcert_tte_signer');
        $field = new xmldb_field('passphrase');
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026121540, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026122700) {
        // What the signing service actually said, kept apart from the plugin's own
        // verdict on it. Until now a failure left one code behind - 'signfailed' for
        // everything that was not the network - so an administrator reading a signer row
        // could not tell a mistyped passphrase from a service outage, which is exactly
        // the question they are asked. Two columns rather than one string: an upgrade
        // that packs them together is one somebody has to unpack to query.
        //
        // Both nullable and both left null for existing rows. The codes were never
        // recorded, so there is nothing to backfill them from, and a default would be a
        // guess sitting in a column whose whole purpose is to be trustworthy. Null here
        // reads correctly as "this failure predates the record".
        $table = new xmldb_table('customcert_tte_signer');

        $field = new xmldb_field('lastfailurehttp', XMLDB_TYPE_INTEGER, '4', null, null, null,
            null, 'lastfailure');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('lastfailurecode', XMLDB_TYPE_CHAR, '8', null, null, null,
            null, 'lastfailurehttp');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // The same two on the signature history, plus the account that signed. A
        // signature row has always named the official by NIK, which is the person BSrE
        // knows; it has never named the Moodle account that pressed the button, which is
        // the person this site knows. Nullable, because the rows already in the table
        // were written without it and inventing one would put a name against a signature
        // nobody can show that account made.
        $table = new xmldb_table('customcert_tte_signature');

        $field = new xmldb_field('httpcode', XMLDB_TYPE_INTEGER, '4', null, null, null,
            null, 'reason');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('apicode', XMLDB_TYPE_CHAR, '8', null, null, null,
            null, 'httpcode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('userid', XMLDB_TYPE_INTEGER, '10', null, null, null,
            null, 'apicode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026122700, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026122800) {

        // The signing timeout used to default to 60 seconds, which is also the usual
        // timeout of a proxy or load balancer sitting in front of a site. Whichever gives
        // up first is the one the official hears from, and at equal values that was the
        // proxy: it answered with an html error page, the browser could not read it as
        // the json this plugin sends, and the official was told the site could not be
        // reached. Fifty leaves the plugin to give up first, with a reason it can explain.
        //
        // Only a value that is still exactly the old default is moved. A number an
        // administrator chose is theirs, however it compares with this one.
        if ((int) get_config('customcertelement_tte', 'signtimeout') === 60) {
            set_config('signtimeout', 50, 'customcertelement_tte');
        }

        upgrade_plugin_savepoint(true, 2026122800, 'customcertelement', 'tte');
    }

    if ($oldversion < 2026123104) {

        // One row per issued certificate whose signing chain has closed. Everything else
        // about signing is read back from the signature rows against the template as it
        // stands now; this is the one fact that cannot be, because a template can be
        // edited after a certificate has been delivered and because the oldest
        // certificates on this site have no rows at all.
        $table = new xmldb_table('customcert_tte_issue');

        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('issueid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('completed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('legacy', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('completedtime', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('issueid', XMLDB_INDEX_UNIQUE, ['issueid']);

            $dbman->create_table($table);
        }

        // The certificates that were signed before any of this was recorded. They are
        // recognised the way the code used to recognise them every time it was asked: a
        // kept document and not one signature row. That inference is fragile - a single
        // failed attempt against such a certificate destroys it, because the rows are
        // then no longer absent, and the learner's valid certificate silently becomes a
        // PREVIEW - so it is made once, here, and written down.
        //
        // Only issues that still exist. A document whose issue has been deleted is an
        // orphan; element/tte/cli/orphan_signatures.php is what deals with those, and a
        // row pointing at a missing issue would be read by whatever issue is given that
        // id next on a restored site.
        //
        // Safe to run again: it inserts nothing it has already inserted.
        $sql = "SELECT ci.id AS issueid, MIN(f.timecreated) AS signedtime
                  FROM {customcert_issues} ci
                  JOIN {files} f
                    ON f.itemid = ci.id
                   AND f.component = :component
                   AND f.filearea = :filearea
                   AND f.filename <> '.'
                 WHERE NOT EXISTS (SELECT 1
                                     FROM {customcert_tte_signature} sig
                                    WHERE sig.issueid = ci.id)
                   AND NOT EXISTS (SELECT 1
                                     FROM {customcert_tte_issue} st
                                    WHERE st.issueid = ci.id)
              GROUP BY ci.id";

        $legacy = $DB->get_recordset_sql($sql, [
            'component' => 'customcertelement_tte',
            'filearea' => 'signedcertificate',
        ]);

        $now = time();
        foreach ($legacy as $record) {
            $DB->insert_record('customcert_tte_issue', (object) [
                'issueid' => (int) $record->issueid,
                'completed' => 1,
                'legacy' => 1,
                'completedtime' => (int) $record->signedtime,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
        $legacy->close();

        upgrade_plugin_savepoint(true, 2026123104, 'customcertelement', 'tte');
    }

    return true;
}
