<?php
// Probe for Finding 2. Copies the REAL sign_ajax.php into a tree where its own
// require of config.php resolves to a stub, then runs it and watches the order of
// what it did. The file under test is the real one, re-copied on every run.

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
require($target);
$events = $GLOBALS['EVENTS'];
echo '  order: ' . implode(' -> ', $events) . "\n";

$pos = array_flip($events);
check('the session lock was released at all', in_array('session_write_close', $events, true), true);
check('released only after the sesskey was checked',
    isset($pos['session_write_close']) && isset($pos['require_sesskey'])
        && $pos['session_write_close'] > $pos['require_sesskey'], true);
check('released before the service round trip',
    isset($pos['session_write_close']) && isset($pos['sign_one'])
        && $pos['session_write_close'] < $pos['sign_one'], true);
check('released before the passphrase is even read',
    isset($pos['session_write_close']) && isset($pos['transport_check'])
        && $pos['session_write_close'] < $pos['transport_check'], true);

// The other half: nothing the request does after that point may write to the session,
// because write_close() would swallow it. Read from the real files, not from a list of
// what they are believed to contain.
$tte = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte';
$downstream = array_merge(
    [$tte . '/sign_ajax.php'],
    glob($tte . '/classes/*.php'),
    glob($tte . '/classes/*/*.php')
);
$writers = [];
foreach ($downstream as $path) {
    $code = '';
    foreach (token_get_all(file_get_contents($path)) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) { continue; }
            $code .= $token[1];
        } else {
            $code .= $token;
        }
    }
    if (preg_match('/\$SESSION\s*(->|\[)/', $code)) {
        $writers[] = basename($path);
    }
}
check('no class on the signing path touches the session', $writers, []);
check('the sweep looked at a real number of files', count($downstream) > 15, true);

echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
exit($fails ? 1 : 0);
