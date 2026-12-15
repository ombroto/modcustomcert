<?php
// Probe for Finding 5: the REAL signing_loop::config() must hand the browser the scope
// the page narrowed its queue to, or the loop cannot ask the server about it.
$tte = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte';
require_once(__DIR__ . '/stub_loop_env.php');
require_once($tte . '/classes/signing_session.php');
require_once($tte . '/classes/signing_loop.php');

$fails = 0;
function check($label, $got, $want) {
    global $fails;
    $ok = ($got === $want);
    if (!$ok) { $fails++; }
    printf("%-62s %s (got %s, want %s)\n", $label, $ok ? 'PASS' : 'FAIL',
        var_export($got, true), var_export($want, true));
}

$items = [(object) ['issueid' => 1, 'elementid' => 11, 'learnername' => 'Ani']];

$all = \customcertelement_tte\signing_loop::config($items);
check('an unnarrowed page carries no activity scope', $all['scopecustomcertid'], 0);
check('and no element scope', $all['scopeelementid'], 0);

$filtered = \customcertelement_tte\signing_loop::config($items, 5);
check('a filtered page carries its activity', $filtered['scopecustomcertid'], 5);
check('and still no element scope', $filtered['scopeelementid'], 0);

$token = \customcertelement_tte\signing_loop::config($items, null, 11);
check('a token link carries its element', $token['scopeelementid'], 11);
check('and no activity scope', $token['scopecustomcertid'], 0);

check('the reload prompt reaches the browser as a template',
    $all['strings']['morequeued'], 'signingmorequeued(count={count})');
check('the new refusal code has a message',
    isset($all['reasons']['toomanyfailures']), true);
check('nothing in the config is a passphrase',
    strpos(json_encode($all), 'passphrase'), false);

echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
exit($fails ? 1 : 0);
