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
 * Opens the certificates of named TTE activities to whoever scans their QR code.
 *
 * Lists and changes nothing unless it is told to, twice over: --apply has to be passed, and
 * with it --activities naming exactly which ones. Nothing is derived on the operator's
 * behalf, because the field being set is also what the ordinary verification page reads, so
 * opening an activity shows its certificates' holder names and issue dates to anyone with a
 * code - a decision per activity, not a blanket repair.
 *
 *   php element/tte/cli/public_verification.php
 *   php element/tte/cli/public_verification.php --apply --activities=271,286,288,290,292
 *   php element/tte/cli/public_verification.php --set=0 --apply --activities=271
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

use customcertelement_tte\public_verification;

list($options, $unrecognised) = cli_get_params(
    [
        'activities' => '',
        'apply' => false,
        'set' => '1',
        'yes' => false,
        'help' => false,
    ],
    [
        'a' => 'activities',
        'h' => 'help',
        'y' => 'yes',
    ]
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'core_admin', implode(PHP_EOL . '  ', $unrecognised)));
}

if ($options['help']) {
    cli_writeln("Lists, and on request opens, the TTE activities whose QR codes cannot be read without a login.

With no options it only lists. Changing anything needs --apply and --activities together.

Options:
  -a, --activities=IDS  Comma separated customcert ids to change. 'all' means every id listed.
      --apply           Write the change. Without it nothing is changed.
      --set=1|0         1 opens the certificates to anyone (the default), 0 closes them again.
  -y, --yes             Do not ask for confirmation.
  -h, --help            Print this help.

Examples:
  php element/tte/cli/public_verification.php
  php element/tte/cli/public_verification.php --apply --activities=271,286,288,290,292
  php element/tte/cli/public_verification.php --set=0 --apply --activities=271
");
    exit(0);
}

if ((string) $options['set'] !== '0' && (string) $options['set'] !== '1') {
    cli_error('--set takes 1 (open to anyone) or 0 (login required), nothing else.');
}
$target = (int) $options['set'];

// The activities worth listing are the ones that do not already hold the target value.
$activities = public_verification::activities($target === 1 ? 0 : 1);

if ($target === 1) {
    cli_heading('TTE activities whose QR code leads to a login form (verifyany = 0)');
} else {
    cli_heading('TTE activities whose certificates anyone can verify (verifyany = 1)');
}

if (!$activities) {
    cli_writeln('  none');
} else {
    // The course column is wide because these names run long and differ at the end - a
    // narrower one truncates "... KELAS A" and "... KELAS B" to the same string, which is
    // exactly the distinction an operator picking ids out of this list needs to see.
    cli_writeln(sprintf('  %-6s %-6s %-5s %-62s %-30s %6s %6s',
        'cert', 'cmid', 'tmpl', 'course', 'activity', 'issued', 'signed'));
    foreach ($activities as $activity) {
        cli_writeln(sprintf('  %-6d %-6s %-5d %-62s %-30s %6d %6d',
            $activity->id,
            $activity->cmid ?: '-',
            $activity->templateid,
            core_text::substr($activity->coursefullname, 0, 62),
            core_text::substr($activity->name, 0, 30),
            $activity->issues,
            $activity->completed));
    }
    cli_writeln('');
    cli_writeln(sprintf('  %d activit%s, %d certificate(s) issued, %d of them finished.',
        count($activities),
        count($activities) === 1 ? 'y' : 'ies',
        array_sum(array_map(fn($a) => (int) $a->issues, $activities)),
        array_sum(array_map(fn($a) => (int) $a->completed, $activities))));
}

cli_writeln('');
cli_writeln('Note: verifyany is also what verify_certificate.php reads. Setting it to 1 lets anyone');
cli_writeln('holding a certificate code see the holder\'s name and issue date without logging in.');

if (!$options['apply']) {
    cli_writeln('');
    cli_writeln('Nothing was changed. To change these, pass --apply together with --activities=<ids>.');
    exit(0);
}

if ($options['activities'] === '') {
    cli_error('--apply needs --activities=<ids> saying which activities to change. '
        . "Pass --activities=all only if every activity listed above is meant to change.");
}

if (trim((string) $options['activities']) === 'all') {
    $wanted = array_keys($activities);
} else {
    $wanted = [];
    foreach (explode(',', (string) $options['activities']) as $piece) {
        $piece = trim($piece);
        if ($piece === '') {
            continue;
        }
        if (!ctype_digit($piece)) {
            cli_error("--activities takes customcert ids, and '$piece' is not one.");
        }
        $wanted[] = (int) $piece;
    }
}

if (!$wanted) {
    cli_writeln('No activities named, so nothing was changed.');
    exit(0);
}

// Said before the confirmation rather than after the write, so an operator who mistyped an
// id finds out while they can still answer no.
$unknown = array_values(array_diff($wanted, array_keys($activities)));
if ($unknown) {
    cli_writeln('');
    cli_writeln('Not in the list above, and will be skipped: ' . implode(', ', $unknown));
}

$toapply = array_values(array_intersect($wanted, array_keys($activities)));
if (!$toapply) {
    cli_writeln('None of the named activities is in the list above. Nothing was changed.');
    exit(0);
}

cli_writeln('');
cli_writeln(sprintf('About to set verifyany = %d on %d activit%s: %s',
    $target, count($toapply), count($toapply) === 1 ? 'y' : 'ies', implode(', ', $toapply)));

if (!$options['yes']) {
    $answer = cli_input('Proceed? (yes/no)', 'no', ['yes', 'no']);
    if ($answer !== 'yes') {
        cli_writeln('Nothing was changed.');
        exit(0);
    }
}

// set() looks the activities up again instead of trusting the list printed above, so one
// changed or deleted in between is skipped rather than written to on a stale reading.
$result = public_verification::set($toapply, $target);

cli_writeln('');
cli_writeln(sprintf('Set verifyany = %d on %d activit%s%s.',
    $target,
    count($result['changed']),
    count($result['changed']) === 1 ? 'y' : 'ies',
    $result['changed'] ? ': ' . implode(', ', $result['changed']) : ''));

if ($result['skipped']) {
    cli_writeln('Skipped, because they no longer carry the other value: '
        . implode(', ', $result['skipped']));
}

if ($result['changed']) {
    cli_writeln('');
    cli_writeln('To undo exactly this change:');
    cli_writeln(sprintf('  php element/tte/cli/public_verification.php --set=%d --apply --activities=%s',
        $target === 1 ? 0 : 1, implode(',', $result['changed'])));
}

exit(0);
