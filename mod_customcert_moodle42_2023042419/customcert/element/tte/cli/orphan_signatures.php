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
 * Lists, and on request removes, signing leftovers whose issue no longer exists.
 *
 * It lists and changes nothing unless --delete is passed, and even then it asks first
 * unless --yes is passed as well.
 *
 *   php element/tte/cli/orphan_signatures.php
 *   php element/tte/cli/orphan_signatures.php --delete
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
    [
        'delete' => false,
        'yes' => false,
        'help' => false,
    ],
    [
        'h' => 'help',
        'y' => 'yes',
    ]
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'core_admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help']) {
    cli_writeln("Lists signed documents and signature rows whose certificate issue no longer exists.

Options:
  --delete      Remove what is listed. Without it nothing is changed.
  -y, --yes     Do not ask for confirmation before deleting.
  -h, --help    Print this help.
");
    exit(0);
}

$documents = \customcertelement_tte\orphan_sweep::documents();
$rows = \customcertelement_tte\orphan_sweep::signature_rows();

// The list comes first, always, whether or not --delete was passed. An administrator
// about to delete signing history should be able to read what it is.
cli_heading('Signed documents with no issue');
if (!$documents) {
    cli_writeln('  none');
} else {
    foreach ($documents as $document) {
        cli_writeln(sprintf('  issue %-10d context %-10d %d file(s), %s',
            $document->issueid, $document->contextid, $document->files,
            display_size($document->bytes)));
    }
}

cli_heading('Signature rows with no issue');
if (!$rows) {
    cli_writeln('  none');
} else {
    $perissue = [];
    foreach ($rows as $row) {
        $perissue[(int) $row->issueid][] = $row;
    }
    foreach ($perissue as $issueid => $issuerows) {
        $statuses = [];
        foreach ($issuerows as $row) {
            $statuses[] = $row->signorder . ':' . $row->status;
        }
        cli_writeln(sprintf('  issue %-10d %d row(s)  %s',
            $issueid, count($issuerows), implode(' ', $statuses)));
    }
}

cli_writeln('');
cli_writeln(sprintf('Total: %d issue(s) with a leftover document, %d leftover signature row(s).',
    count($documents), count($rows)));

if (!$options['delete']) {
    cli_writeln('Nothing was changed. Pass --delete to remove what is listed above.');
    exit(0);
}

if (!$documents && !$rows) {
    exit(0);
}

if (!$options['yes']) {
    cli_writeln('');
    $answer = cli_input('Delete all of the above? This cannot be undone. (yes/no)', 'no', ['yes', 'no']);
    if ($answer !== 'yes') {
        cli_writeln('Nothing was changed.');
        exit(0);
    }
}

// The sweep looks again rather than working from the list printed above, so an issue
// restored in between is not deleted on the strength of a stale reading.
$deleted = \customcertelement_tte\orphan_sweep::delete();

cli_writeln(sprintf('Deleted %d leftover document(s) and %d leftover signature row(s).',
    $deleted['documents'], $deleted['rows']));
exit(0);
