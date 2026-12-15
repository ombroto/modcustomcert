<?php
// Probe for Finding 1. Loads the REAL rate_limiter and the REAL signing_session and
// calls them; nothing here restates their logic.

$tte = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte';

class cache_stub {
    public $data = [];
    public function get($k) { return array_key_exists($k, $this->data) ? $this->data[$k] : false; }
    public function set($k, $v) { $this->data[$k] = $v; return true; }
}
class cache {
    public static $stores = [];
    public static function make($component, $area) {
        $key = $component . '/' . $area;
        if (!isset(self::$stores[$key])) {
            self::$stores[$key] = new cache_stub();
        }
        return self::$stores[$key];
    }
}

require_once($tte . '/classes/rate_limiter.php');
require_once($tte . '/classes/signing_session.php');

use customcertelement_tte\rate_limiter;

// A subclass that stands in for the signing work itself, so the probe can see whether
// sign_one() meters the channel without needing a database or the service.
class probe_session extends \customcertelement_tte\signing_session {
    public static $calls = 0;
    public static $answer;
    protected static function attempt_sign(int $userid, int $issueid, int $elementid,
            string $passphrase): \stdClass {
        self::$calls++;
        return self::$answer;
    }
}

$fails = 0;
function check($label, $got, $want) {
    global $fails;
    $ok = ($got === $want);
    if (!$ok) { $fails++; }
    printf("%-62s %s (got %s, want %s)\n", $label, $ok ? 'PASS' : 'FAIL',
        var_export($got, true), var_export($want, true));
}

// 1. The ceiling itself.
check('fresh element is not exhausted', rate_limiter::sign_failures_exhausted(7), false);
$allowed = 0;
for ($i = 0; $i < 25; $i++) {
    if (rate_limiter::allow_sign_failure(7)) { $allowed++; }
}
check('failures counted before the ceiling bites', $allowed, rate_limiter::SIGN_FAILURES_PER_HOUR);
check('element is exhausted afterwards', rate_limiter::sign_failures_exhausted(7), true);
check('a different element is untouched', rate_limiter::sign_failures_exhausted(8), false);
check('reading does not count', rate_limiter::sign_failures_exhausted(8), false);
$store = cache::make('customcertelement_tte', 'signfailurerate');
check('nothing was recorded for the element only read', isset($store->data['8']), false);

// 2. sign_one() counts a failed outcome and then refuses.
probe_session::$answer = (object) ['signed' => false, 'complete' => false, 'reason' => 'signfailed'];
$refusedat = null;
for ($i = 1; $i <= 30; $i++) {
    $r = probe_session::sign_one(1, 100, 42, 'wrong-passphrase');
    if ($r->reason === \customcertelement_tte\signing_session::REASON_TOO_MANY_FAILURES) {
        $refusedat = $i;
        break;
    }
}
check('sign_one stops asking after the ceiling',
    $refusedat, rate_limiter::SIGN_FAILURES_PER_HOUR + 1);
check('the work was not attempted after the ceiling',
    probe_session::$calls, rate_limiter::SIGN_FAILURES_PER_HOUR);
check('the refusal names the throttle, not the passphrase',
    probe_session::sign_one(1, 100, 42, 'wrong-passphrase')->reason, 'toomanyfailures');
check('and still no further work was attempted',
    probe_session::$calls, rate_limiter::SIGN_FAILURES_PER_HOUR);

// 3. A success is not counted against the ceiling.
probe_session::$answer = (object) ['signed' => true, 'complete' => false, 'reason' => null];
$before = cache::make('customcertelement_tte', 'signfailurerate')->get('99');
for ($i = 0; $i < 20; $i++) {
    probe_session::sign_one(1, 100, 99, 'right-passphrase');
}
check('twenty signatures spend none of the failure allowance',
    (int) cache::make('customcertelement_tte', 'signfailurerate')->get('99'), 0);

echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
exit($fails ? 1 : 0);
