<?php
// Probe for Finding 6. Executes the REAL body of external::delete_issue() with the
// subplugin genuinely absent, which is what a stock site looks like. The guard is the
// only thing between that and a fatal error.

$cc = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert';

$fails = 0;
function check($label, $got, $want) {
    global $fails;
    $ok = ($got === $want);
    if (!$ok) { $fails++; }
    printf("%-62s %s (got %s, want %s)\n", $label, $ok ? 'PASS' : 'FAIL',
        var_export($got, true), var_export($want, true));
}

// The statements of delete_issue() between the capability check and the delete, read out
// of the real file rather than retyped. If the guard is removed from the file, it is
// removed from what runs here.
$source = file_get_contents($cc . '/classes/external.php');
$start = strpos($source, '// The signed PDF belongs to this issue');
$end = strpos($source, '// Delete the issue.');
check('the block was found in the real file', $start !== false && $end !== false && $end > $start, true);
$block = substr($source, $start, $end - $start);

$issue = (object) ['id' => 7];
$context = (object) ['id' => 3];

// No customcertelement_tte anywhere: nothing is required, nothing is autoloaded.
check('the subplugin really is absent',
    class_exists('\customcertelement_tte\signing_progress', false), false);

$fatal = null;
try {
    eval($block);
} catch (\Throwable $e) {
    $fatal = get_class($e) . ': ' . $e->getMessage();
}
check('deleting an issue on a stock site does not fatal', $fatal, null);

// And the guard must be the thing doing it, not an accident of the eval.
check('the guard names the subplugin',
    strpos($block, "class_exists('\\customcertelement_tte\\signing_progress')") !== false, true);
check('both calls are inside it',
    substr_count($block, '\customcertelement_tte\signed_store::delete') === 1
        && substr_count($block, '\customcertelement_tte\signature_log::delete_for_issue') === 1
        && strpos($block, 'class_exists') < strpos($block, '\customcertelement_tte\signed_store::delete'), true);

// With the subplugin present, the calls must still be made: a guard that turns the
// cleanup off everywhere would be no fix at all.
eval('namespace customcertelement_tte { class signing_progress {} '
    . 'class signed_store { public static $deleted = []; '
    . 'public static function delete($context, int $issueid) { self::$deleted[] = $issueid; } } '
    . 'class signature_log { public static $deleted = []; '
    . 'public static function delete_for_issue(int $issueid) { self::$deleted[] = $issueid; } } }');
eval($block);
check('with the subplugin present the document is removed',
    \customcertelement_tte\signed_store::$deleted, [7]);
check('and so are the signature rows',
    \customcertelement_tte\signature_log::$deleted, [7]);

echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
exit($fails ? 1 : 0);
