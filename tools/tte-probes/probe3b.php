<?php
// Probe for Finding 3, second half: runs the REAL notify_signers::execute() over a real
// database and reads the lines it actually traced. Only notify() itself is stood in for,
// because messaging needs the whole of Moodle; the counting, the ordering and the
// decision to trace at all are the real code's.

$tte = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte';

$pdo = new PDO('mysql:host=127.0.0.1', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS tte_probe3b');
$pdo->exec('CREATE DATABASE tte_probe3b');
$pdo->exec('USE tte_probe3b');
foreach ([
    'CREATE TABLE customcert_issues (id INT PRIMARY KEY, customcertid INT, userid INT)',
    'CREATE TABLE customcert (id INT PRIMARY KEY, templateid INT)',
    'CREATE TABLE customcert_templates (id INT PRIMARY KEY)',
    'CREATE TABLE customcert_pages (id INT PRIMARY KEY, templateid INT)',
    'CREATE TABLE customcert_elements (id INT PRIMARY KEY, pageid INT, element VARCHAR(40))',
    'CREATE TABLE user (id INT PRIMARY KEY, deleted INT, suspended INT)',
    'CREATE TABLE customcert_tte_signer (id INT PRIMARY KEY, elementid INT, userid INT NULL)',
    'CREATE TABLE customcert_tte_signature (id INT PRIMARY KEY, issueid INT, elementid INT, status VARCHAR(20))',
] as $ddl) {
    $pdo->exec($ddl);
}

class probe_db {
    public $pdo;
    public function __construct(PDO $pdo) { $this->pdo = $pdo; }
    protected function run($sql, array $params) {
        $sql = preg_replace('/\{(\w+)\}/', '$1', $sql);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }
    public function get_record_sql($sql, array $params = []) {
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_OBJ);
        return $row === false ? false : $row;
    }
    public function get_fieldset_sql($sql, array $params = []) {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN, 0);
    }
}

$GLOBALS['TRACE'] = [];
function mtrace($line) { $GLOBALS['TRACE'][] = $line; }
function get_config($plugin, $name = null) { return 7; }
function get_string($key, $component = '', $a = null) {
    // Rendered the way Moodle renders it, so a missing placeholder shows up here too.
    $text = '[' . $key . '] certificates={$a->certificates} elements={$a->elements}';
    if (is_object($a)) {
        foreach ((array) $a as $k => $v) {
            $text = str_replace('{$a->' . $k . '}', (string) $v, $text);
        }
    }
    return $text;
}

require_once(__DIR__ . '/stub_task.php');

    require_once($tte . '/classes/notice_policy.php');
    require_once($tte . '/classes/signer_store.php');
    require_once($tte . '/classes/signature_log.php');
    require_once($tte . '/classes/signing_queue.php');
    require_once($tte . '/classes/task/notify_signers.php');

    global $DB;
    $DB = new probe_db($pdo);

    class probe_task extends \customcertelement_tte\task\notify_signers {
        public static $notified = [];
        public function get_name(): string { return 'probe'; }
        protected function notify(int $userid, int $now, int $remindafter): bool {
            self::$notified[] = $userid;
            return true;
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
    function rows(PDO $pdo, string $table, array $rows) {
        $pdo->exec('DELETE FROM ' . $table);
        foreach ($rows as $r) {
            $cols = implode(',', array_keys($r));
            $vals = implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r));
            $pdo->exec("INSERT INTO $table ($cols) VALUES ($vals)");
        }
    }

    rows($pdo, 'customcert_templates', [['id' => 1]]);
    rows($pdo, 'customcert', [['id' => 1, 'templateid' => 1]]);
    rows($pdo, 'customcert_pages', [['id' => 1, 'templateid' => 1]]);
    rows($pdo, 'customcert_elements', [['id' => 1, 'pageid' => 1, 'element' => 'tte']]);
    rows($pdo, 'user', [['id' => 10, 'deleted' => 0, 'suspended' => 0]]);
    rows($pdo, 'customcert_issues', [
        ['id' => 100, 'customcertid' => 1, 'userid' => 10],
        ['id' => 101, 'customcertid' => 1, 'userid' => 10],
    ]);
    rows($pdo, 'customcert_tte_signature', []);

    // 1. The element has no signer row at all: no official, no queue, no message.
    rows($pdo, 'customcert_tte_signer', []);
    $GLOBALS['TRACE'] = [];
    probe_task::$notified = [];
    (new probe_task())->execute();
    check('no official was found, as before', probe_task::$notified, []);
    check('two lines were traced, not one', count($GLOBALS['TRACE']), 2);
    check('the summary line still comes first',
        strpos($GLOBALS['TRACE'][0], '0 signing official(s) considered') !== false, true);
    check('the backlog line names the stranded certificates',
        $GLOBALS['TRACE'][1], 'customcertelement_tte: [taskunboundbacklog] certificates=2 elements=1');

    // 2. Bound to a live account: nothing stranded, so nothing extra is traced.
    rows($pdo, 'customcert_tte_signer', [['id' => 1, 'elementid' => 1, 'userid' => 10]]);
    $GLOBALS['TRACE'] = [];
    probe_task::$notified = [];
    (new probe_task())->execute();
    check('the official is considered', probe_task::$notified, [10]);
    check('and nothing extra is traced', count($GLOBALS['TRACE']), 1);

    // 3. Bound to nobody: an official exists for nothing, and the backlog is named.
    rows($pdo, 'customcert_tte_signer', [['id' => 1, 'elementid' => 1, 'userid' => null]]);
    $GLOBALS['TRACE'] = [];
    probe_task::$notified = [];
    (new probe_task())->execute();
    check('a null binding yields no official', probe_task::$notified, []);
    check('and the backlog is traced', count($GLOBALS['TRACE']), 2);

    $pdo->exec('DROP DATABASE tte_probe3b');
    echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
    exit($fails ? 1 : 0);
