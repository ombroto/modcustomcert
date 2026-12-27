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
 * Asks a numbering series for fifty numbers at once, from fifty processes.
 *
 * This is the failure the series lock was added for, and it cannot be reproduced from
 * PHPUnit: one test process holds one database connection, where the lock is re-entrant
 * and every acquire succeeds. Only real concurrent processes contend for it.
 *
 * It numbers a scratch series of its own - elementid and customcertid both 0, which no
 * real element or activity has - so it never touches numbers that have been printed. The
 * scratch rows are removed before it starts and again when it finishes.
 *
 *   php element/number/cli/number_load_test.php
 *   php element/number/cli/number_load_test.php --processes=50
 *
 * @package    customcertelement_number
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
        'processes' => 50,
        'startfrom' => 1,
        'warmup' => 5,
        'worker' => false,
        'issue' => 0,
        'startat' => 0,
        'help' => false,
    ],
    [
        'h' => 'help',
        'p' => 'processes',
    ]
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'core_admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help']) {
    cli_writeln("Asks one numbering series for a number from many processes at once.

Options:
  -p, --processes=N   How many processes ask at the same moment. Default 50.
      --startfrom=N   The number the scratch series opens with. Default 1.
      --warmup=N      Seconds given to the workers to boot before they all ask at once.
                      Default 5. Raise it if the run reports workers that arrived late.
  -h, --help          Print this help.

The scratch series is elementid 0 of customcertid 0, which no real element or activity
has, and its rows are removed before and after the run.
");
    exit(0);
}

/** @var int the element id of the scratch series. No real element has it. */
const LOAD_TEST_ELEMENTID = 0;

/** @var int the activity id of the scratch series. No real activity has it. */
const LOAD_TEST_CUSTOMCERTID = 0;

// A worker: one process, one certificate, one number, printed for the parent to read.
if ($options['worker']) {
    $issueid = (int) $options['issue'];

    // All fifty wait for the same moment and then ask together. Without this they ask as
    // they finish booting Moodle, which takes about a second each and spreads the arrivals
    // out far enough that the series is never really contended - the run then passes with
    // or without the lock and proves nothing.
    $startat = (float) $options['startat'];
    if ($startat > 0) {
        $wait = $startat - microtime(true);
        if ($wait > 0) {
            usleep((int) round($wait * 1000000));
        } else {
            cli_writeln($issueid . ' FAILED arrived ' . round(-$wait, 2) . 's after the start moment');
            exit(1);
        }
    }

    try {
        $number = \customcertelement_number\number_store::get_number(LOAD_TEST_ELEMENTID,
            LOAD_TEST_CUSTOMCERTID, $issueid, (int) $options['startfrom'], true);
        cli_writeln($issueid . ' ' . $number);
        exit(0);
    } catch (\Throwable $e) {
        cli_writeln($issueid . ' FAILED ' . get_class($e) . ': ' . $e->getMessage());
        exit(1);
    }
}

$processes = max(2, (int) $options['processes']);
$startfrom = (int) $options['startfrom'];

$DB->delete_records(\customcertelement_number\number_store::TABLE, [
    'elementid' => LOAD_TEST_ELEMENTID,
    'customcertid' => LOAD_TEST_CUSTOMCERTID,
]);

cli_heading('Numbering ' . $processes . ' certificates at once');

// Issue ids nothing else uses: the scratch series is keyed by element 0, so these never
// collide with a real certificate's row.
$issueids = range(1, $processes);

// Every worker is started before any of them is read, which is the whole point: reading
// one at a time would run them in turn and the series would never be contended.
$startat = microtime(true) + max(1.0, (float) $options['warmup']);
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
    . ' --worker --startfrom=' . $startfrom . ' --startat=' . number_format($startat, 4, '.', '')
    . ' --issue=';
$handles = [];

// Started in the Moodle root, because Moodle's own CLI bootstrap has by now moved this
// process into the script's directory - which, where the plugin is a junction into a
// checkout, is not inside the Moodle root at all, and a worker inheriting it cannot find
// config.php. That is also why proc_open is used here rather than popen: it is the one
// that can say where the child starts.
foreach ($issueids as $issueid) {
    $pipes = [];
    $process = proc_open($command . $issueid, [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $CFG->dirroot);

    if (!is_resource($process)) {
        cli_error('Could not start a worker process. Giving up with ' . count($handles) . ' started.');
    }

    $handles[$issueid] = [$process, $pipes];
}

$numbers = [];
$failures = [];

foreach ($handles as $issueid => [$process, $pipes]) {
    $output = trim((string) stream_get_contents($pipes[1]));
    $errors = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    if ($output === '' && $errors !== '') {
        $output = 'FAILED ' . $errors;
    }

    if ($output === '' || strpos($output, 'FAILED') !== false) {
        $failures[$issueid] = $output === '' ? 'no output' : $output;
        continue;
    }

    $parts = preg_split('/\s+/', $output);
    $numbers[$issueid] = (int) end($parts);
}

unset($handles);

$elapsed = microtime(true) - $startat;

// What the run is actually asked to prove.
$duplicates = array_filter(array_count_values($numbers), function($count) {
    return $count > 1;
});
$expected = range($startfrom, $startfrom + $processes - 1);
$missing = array_diff($expected, array_values($numbers));

cli_writeln('');
cli_writeln('Processes:  ' . $processes);
cli_writeln('Numbered:   ' . count($numbers));
cli_writeln('Failed:     ' . count($failures));
cli_writeln('Duplicates: ' . count($duplicates));
cli_writeln('Gaps:       ' . count($missing));
cli_writeln('Elapsed:    ' . round($elapsed, 2) . 's after the start moment');

foreach ($failures as $issueid => $message) {
    cli_writeln('  issue ' . $issueid . ': ' . $message);
}

foreach (array_keys($duplicates) as $number) {
    cli_writeln('  number ' . $number . ' was handed out more than once');
}

$rows = $DB->count_records(\customcertelement_number\number_store::TABLE, [
    'elementid' => LOAD_TEST_ELEMENTID,
    'customcertid' => LOAD_TEST_CUSTOMCERTID,
]);

$DB->delete_records(\customcertelement_number\number_store::TABLE, [
    'elementid' => LOAD_TEST_ELEMENTID,
    'customcertid' => LOAD_TEST_CUSTOMCERTID,
]);

cli_writeln('');

if ($failures || $duplicates || $missing || $rows !== count($numbers)) {
    cli_writeln('FAILED: the series did not hand out ' . $processes
        . ' consecutive numbers, one per certificate.');
    exit(1);
}

cli_writeln('OK: ' . $processes . ' certificates, ' . $processes
    . ' consecutive numbers, none repeated and none refused.');
exit(0);
