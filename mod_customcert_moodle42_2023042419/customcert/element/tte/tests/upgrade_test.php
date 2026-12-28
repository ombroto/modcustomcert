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
 * Tests that the upgrade to the failure-detail columns keeps existing data.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests that the upgrade to the failure-detail columns keeps existing data.
 *
 * The one thing about this change that cannot be checked by reading it. A site running
 * this plugin has signer rows an official's live link depends on and signature rows that
 * are the only record a certificate was ever signed; an upgrade that drops either is not
 * a bug anybody notices in review, it is a bug somebody notices months later when a
 * signed certificate cannot be accounted for.
 *
 * So the columns are really dropped, real rows are really written underneath them, and
 * the real upgrade function is really run - against the same PostgreSQL the site uses,
 * through the same XMLDB manager. An upgrade test that stubs the database tests nothing.
 *
 * @package    customcertelement_tte
 * @coversNothing
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class upgrade_test extends advanced_testcase {

    /** @var array the columns this upgrade adds, by table. */
    const ADDED = [
        'customcert_tte_signer' => ['lastfailurehttp', 'lastfailurecode'],
        'customcert_tte_signature' => ['httpcode', 'apicode', 'userid'],
    ];

    /**
     * Puts the plugin back the way it was before this version.
     *
     * The recorded version as well as the columns. upgrade_plugin_savepoint() refuses to
     * write a savepoint that is not ahead of what is stored, so a test that dropped the
     * columns and left the version alone would be running the upgrade against a site
     * that, as far as Moodle is concerned, has already had it.
     */
    protected function undo_the_upgrade(): void {
        global $DB;

        set_config('version', 2026121540, 'customcertelement_tte');

        $dbman = $DB->get_manager();

        foreach (self::ADDED as $tablename => $fields) {
            $table = new \xmldb_table($tablename);
            foreach ($fields as $fieldname) {
                $field = new \xmldb_field($fieldname);
                if ($dbman->field_exists($table, $field)) {
                    $dbman->drop_field($table, $field);
                }
            }
        }
    }

    /**
     * Running the upgrade over the old schema adds the columns and keeps every row.
     */
    public function test_the_upgrade_adds_the_columns_and_keeps_existing_rows(): void {
        global $DB, $CFG;

        $this->resetAfterTest();

        // upgradelib first: the upgrade steps call upgrade_plugin_savepoint(), which
        // Moodle loads for the upgrade process and not for an ordinary request.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/customcert/element/tte/db/upgrade.php');

        $this->undo_the_upgrade();

        // Rows of exactly the shape a live site is holding: a verified signer whose link
        // an official is still using, and a signature that is the only record one
        // certificate was signed at all.
        $signerid = $DB->insert_record('customcert_tte_signer', (object) [
            'elementid' => 4242,
            'userid' => 7,
            'status' => signer_store::STATUS_VERIFIED,
            'token' => 'a-live-token-an-official-is-holding',
            'tokenexpiry' => null,
            'attempts' => 3,
            'lastfailure' => 'signfailed',
            'timeverified' => 1700000000,
            'timecreated' => 1690000000,
            'timemodified' => 1700000000,
        ]);
        $signatureid = $DB->insert_record('customcert_tte_signature', (object) [
            'issueid' => 99,
            'elementid' => 4242,
            'nik' => '3175000000000001',
            'tampilan' => 'visible',
            'signorder' => 1,
            'status' => signature_log::STATUS_SIGNED,
            'documentid' => 'DOC-OLD-1',
            'reason' => null,
            'timecreated' => 1700000000,
        ]);

        // The version this upgrade starts from, so only the new step runs.
        $this->assertTrue(xmldb_customcertelement_tte_upgrade(2026121540));

        $dbman = $DB->get_manager();
        foreach (self::ADDED as $tablename => $fields) {
            $table = new \xmldb_table($tablename);
            foreach ($fields as $fieldname) {
                $this->assertTrue($dbman->field_exists($table, new \xmldb_field($fieldname)),
                    "$tablename.$fieldname was not added");
            }
        }

        // Everything that was there is still there, unchanged.
        $signer = $DB->get_record('customcert_tte_signer', ['id' => $signerid], '*', MUST_EXIST);
        $this->assertSame('a-live-token-an-official-is-holding', $signer->token);
        $this->assertSame(signer_store::STATUS_VERIFIED, $signer->status);
        $this->assertSame(3, (int) $signer->attempts);
        $this->assertSame('signfailed', $signer->lastfailure);

        $signature = $DB->get_record('customcert_tte_signature', ['id' => $signatureid],
            '*', MUST_EXIST);
        $this->assertSame('DOC-OLD-1', $signature->documentid);
        $this->assertSame(signature_log::STATUS_SIGNED, $signature->status);
        $this->assertSame(1, (int) $signature->signorder);

        // And the new columns are null rather than filled with a guess. There was nothing
        // to backfill them from, and a value here has to have come from the service.
        $this->assertNull($signer->lastfailurehttp);
        $this->assertNull($signer->lastfailurecode);
        $this->assertNull($signature->httpcode);
        $this->assertNull($signature->apicode);
        $this->assertNull($signature->userid);
    }

    /**
     * An upgrade that died after adding the columns can be run again.
     *
     * The real re-run, not an imaginary one: the columns were added and the savepoint
     * was never written, because the browser was closed or the database went away in
     * between. Moodle then runs the same step again from the same recorded version, and
     * add_field() on a column that is already there is a fatal database error - which is
     * why every step here asks first. This is what holds that to be true.
     */
    public function test_an_upgrade_that_died_half_way_can_be_run_again(): void {
        global $CFG;

        $this->resetAfterTest();

        // upgradelib first: the upgrade steps call upgrade_plugin_savepoint(), which
        // Moodle loads for the upgrade process and not for an ordinary request.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/customcert/element/tte/db/upgrade.php');

        $this->undo_the_upgrade();
        $this->assertTrue(xmldb_customcertelement_tte_upgrade(2026121540));

        // The columns are in but the savepoint is not, so Moodle still believes the site
        // is on the old version and offers the same step again.
        set_config('version', 2026121540, 'customcertelement_tte');

        $this->assertTrue(xmldb_customcertelement_tte_upgrade(2026121540));
    }

    /**
     * A site already on this version is not touched at all.
     */
    public function test_a_current_site_is_left_alone(): void {
        global $CFG;

        $this->resetAfterTest();

        // upgradelib first: the upgrade steps call upgrade_plugin_savepoint(), which
        // Moodle loads for the upgrade process and not for an ordinary request.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/customcert/element/tte/db/upgrade.php');

        // The version this plugin ships, read from version.php rather than written here.
        // Hard-coding it made this test pass only until the next step was added, and then
        // it failed as a downgrade - which is not what it is here to catch.
        $plugin = new \stdClass();
        require(__DIR__ . '/../version.php');

        $this->assertTrue(xmldb_customcertelement_tte_upgrade((int) $plugin->version));
    }

    /**
     * install.xml and the upgrade path agree on both tables.
     *
     * The failure this catches is a column added to one and forgotten in the other: new
     * sites get it, upgraded sites do not, and the difference only shows up as a database
     * error on somebody else's server.
     */
    public function test_a_fresh_install_and_an_upgraded_site_match(): void {
        global $DB, $CFG;

        $this->resetAfterTest();

        // upgradelib first: the upgrade steps call upgrade_plugin_savepoint(), which
        // Moodle loads for the upgrade process and not for an ordinary request.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/customcert/element/tte/db/upgrade.php');

        $fresh = [];
        foreach (array_keys(self::ADDED) as $tablename) {
            $columns = array_keys($DB->get_columns($tablename));
            sort($columns);
            $fresh[$tablename] = $columns;
        }

        $this->undo_the_upgrade();
        xmldb_customcertelement_tte_upgrade(2026121540);

        // Compared as a set, not as a sequence. PostgreSQL appends an added column to the
        // end of the table whatever position the XMLDB field names, so an upgraded site's
        // column order will never match a fresh install's and asserting that it does
        // would be a test that can only be made to pass by lying to it. Which columns
        // exist is the thing that has to agree, and it is the thing that breaks a site.
        foreach (array_keys(self::ADDED) as $tablename) {
            $DB->reset_caches();
            $columns = array_keys($DB->get_columns($tablename));
            sort($columns);

            $this->assertSame($fresh[$tablename], $columns,
                "$tablename differs between a fresh install and an upgraded site");
        }
    }
    /**
     * Runs just the signing-timeout step, from the version before it.
     *
     * @param mixed $stored what the site has in the setting, or null to leave it unset
     * @return int|false what it holds afterwards
     */
    protected function run_the_timeout_step($stored) {
        global $CFG;

        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/customcert/element/tte/db/upgrade.php');

        if ($stored === null) {
            unset_config('signtimeout', 'customcertelement_tte');
        } else {
            set_config('signtimeout', $stored, 'customcertelement_tte');
        }

        set_config('version', 2026122704, 'customcertelement_tte');
        xmldb_customcertelement_tte_upgrade(2026122704);

        return get_config('customcertelement_tte', 'signtimeout');
    }

    /**
     * A site still on the old 60 second default is moved under the proxy's own timeout.
     *
     * Sixty is also the usual timeout of a proxy in front of a site, and at equal values
     * the proxy gives up first: it answers with an html error page, the browser cannot
     * read it as the json the endpoint sends, and the official is told this site could
     * not be reached - by the site, which had just answered them.
     */
    public function test_the_old_default_timeout_is_moved_below_a_proxy(): void {
        $this->resetAfterTest();

        $this->assertSame('50', $this->run_the_timeout_step(60));
    }

    /**
     * A number an administrator chose is theirs, however it compares with the new default.
     */
    public function test_a_timeout_somebody_chose_is_left_alone(): void {
        $this->resetAfterTest();

        $this->assertSame('90', $this->run_the_timeout_step(90));
        $this->assertSame('30', $this->run_the_timeout_step(30));
    }

    /**
     * A site that never had the setting is left without it, so the fallback still decides.
     */
    public function test_an_unset_timeout_stays_unset(): void {
        $this->resetAfterTest();

        $this->assertFalse($this->run_the_timeout_step(null));
    }

}
