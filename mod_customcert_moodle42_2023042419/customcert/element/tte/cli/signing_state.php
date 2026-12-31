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
 * Reports the signing states nobody can decide automatically.
 *
 * Reads and prints. It changes nothing at all, and takes no option that would: every
 * state it lists is one where the right answer depends on what the TTE service actually
 * did, which this site cannot know and must not guess. Guessing either throws away a
 * document somebody paid for or signs one that is already in a learner's hands.
 *
 *   php element/tte/cli/signing_state.php
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// Normally this is just require(__DIR__ . '/../../../../../config.php'). It is written as
// a search because on a development tree the plugin is often a symlink or a junction into
// a checkout, which puts __DIR__ outside the Moodle root entirely and makes the relative
// path point at nothing. Walking up from the current directory as well finds the root when
// the script is run from it, which is how Moodle CLI scripts are run anyway.
$configfile = null;
foreach ([__DIR__ . '/../../../../..', getcwd()] as $start) {
    for ($directory = realpath($start); $directory; $directory = dirname($directory)) {
        if (is_readable($directory . '/config.php') && is_dir($directory . '/admin/cli')) {
            $configfile = $directory . '/config.php';
            break 2;
        }
        if (dirname($directory) === $directory) {
            break;
        }
    }
}

if (!$configfile) {
    fwrite(STDERR, "Cannot find the Moodle config.php. Run this from the Moodle root directory.\n");
    exit(1);
}

require($configfile);
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognised) = cli_get_params(
    ['help' => false],
    ['h' => 'help']
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'core_admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help']) {
    cli_writeln("Lists the signing states that need a person to decide what happened.

This script only reads. It has no option that changes anything.

  --help, -h    Print this help.
");
    exit(0);
}

/**
 * Prints a heading and the rows under it.
 *
 * @param string $heading what the rows are
 * @param string $meaning what somebody should do about them
 * @param array $rows the lines to print under it
 */
function tte_state_section(string $heading, string $meaning, array $rows): void {
    cli_writeln('');
    cli_writeln($heading . ': ' . count($rows));
    cli_writeln('  ' . $meaning);
    foreach ($rows as $row) {
        cli_writeln('  - ' . $row);
    }
}

use customcertelement_tte\signing_state_report;

cli_writeln('TTE signing states, ' . userdate(time()));
cli_writeln(str_repeat('=', 70));

$rows = [];
foreach (signing_state_report::undecided_documents() as $record) {
    $rows[] = "issue {$record->id}, learner {$record->userid}, activity {$record->customcertid}, "
        . 'document kept ' . userdate((int) $record->filetime);
}
tte_state_section('Documents with no signature row and no completion marker',
    'Decide per certificate: if the document is signed, mark it finished; if it is a '
    . 'preview, delete it and let the chain run.', $rows);

$rows = [];
foreach (signing_state_report::documents_with_only_failures() as $record) {
    $rows[] = "issue {$record->id}, learner {$record->userid}, activity {$record->customcertid}, "
        . "{$record->failures} failed attempt(s) and a kept document";
}
tte_state_section('Documents whose only signature rows are failures',
    'The service was asked and the answer was lost. Check at the service whether the '
    . 'document was signed before deciding anything.', $rows);

$rows = [];
foreach (signing_state_report::awaiting_download() as $record) {
    $rows[] = "issue {$record->issueid}, element {$record->elementid}, "
        . "document {$record->documentid}, since " . userdate((int) $record->timecreated);
}
tte_state_section('Signatures applied whose document has not been collected',
    'The official opening the certificate again collects it without signing twice. One '
    . 'older than a day means the document id can no longer be fetched - ask the service.',
    $rows);

$rows = [];
foreach (signing_state_report::signatures_without_a_document() as $record) {
    $rows[] = "issue {$record->issueid}, {$record->signatures} signature row(s), no document";
}
tte_state_section('Signatures on record whose document is missing',
    'Restore the document from a backup. Signing again would start a fresh chain and '
    . 'spend operations on a certificate that already has them.', $rows);

cli_writeln('');
cli_writeln('Nothing above was changed. Orphans whose issue is gone: element/tte/cli/orphan_signatures.php');

exit(0);
