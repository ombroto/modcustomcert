<?php
// Probe for Finding 5, server half: runs the REAL sign_ajax.php and reads the JSON it
// prints, so the scope it passes on and the field it answers with are the real ones.
$S = 'C:/Users/yhadi/AppData/Local/Temp/claude/703049112248/scratchpad';
$real = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/sign_ajax.php';
$target = $S . '/p2/a/b/c/d/sign_ajax.php';
copy($real, $target);

$fails = 0;
function check($label, $got, $want) {
    global $fails;
    $ok = ($got === $want);
    if (!$ok) { $fails++; }
    printf("%-62s %s (got %s, want %s)\n", $label, $ok ? 'PASS' : 'FAIL',
        var_export($got, true), var_export($want, true));
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['PRESET'] = ['scopecustomcertid' => 5, 'scopeelementid' => 0];
require($S . '/p2/config.php');
$GLOBALS['PARAMS'] = ['action' => 'sign', 'elementid' => 7, 'issueid' => 99,
    'passphrase' => 'secret', 'scopecustomcertid' => 5, 'scopeelementid' => 0];
\customcertelement_tte\signing_queue::$answer = 12;
\customcertelement_tte\signing_queue::$asked = [];

ob_start();
require($target);
$json = ob_get_clean();
$answer = json_decode($json, true);

check('the endpoint answers with what is still waiting',
    array_key_exists('remaining', $answer), true);
check('and with the number the queue reported', $answer['remaining'], 12);
check('the activity scope is passed through, the element one dropped',
    \customcertelement_tte\signing_queue::$asked, [[42, 5, null]]);
check('the passphrase is nowhere in the answer', strpos($json, 'secret'), false);
check('nor is the scope mistaken for the element being signed',
    isset($answer['signed']) && $answer['signed'] === true, true);

echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
exit($fails ? 1 : 0);
