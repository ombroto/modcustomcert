<?php
// Probe for Finding 3. Calls the REAL signing_queue::unbound_backlog() and runs the SQL
// it builds against a real MySQL database holding real rows. The probe never restates
// the query: it only supplies $DB, builds the fixture and checks the counts.

$tte = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte';

$pdo = new PDO('mysql:host=127.0.0.1', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS tte_probe3');
$pdo->exec('CREATE DATABASE tte_probe3');
$pdo->exec('USE tte_probe3');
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

/**
 * The smallest thing that can carry Moodle's SQL dialect to a real server.
 */
class probe_db {
    public $pdo;
    public $lastsql;
    public function __construct(PDO $pdo) { $this->pdo = $pdo; }
    public function get_record_sql($sql, array $params = []) {
        $this->lastsql = $sql;
        $sql = preg_replace('/\{(\w+)\}/', '$1', $sql);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_OBJ);
        return $row === false ? false : $row;
    }
}

require_once($tte . '/classes/signer_store.php');
require_once($tte . '/classes/signature_log.php');
require_once($tte . '/classes/signing_queue.php');

global $DB;
$DB = new probe_db($pdo);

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

// One template, three TTE elements: 1 bound to an account, 2 bound to nobody (null
// userid), 3 with no signer row at all. Four learners hold an issue on it.
rows($pdo, 'customcert_templates', [['id' => 1]]);
rows($pdo, 'customcert', [['id' => 1, 'templateid' => 1]]);
rows($pdo, 'customcert_pages', [['id' => 1, 'templateid' => 1]]);
rows($pdo, 'customcert_elements', [
    ['id' => 1, 'pageid' => 1, 'element' => 'tte'],
    ['id' => 2, 'pageid' => 1, 'element' => 'tte'],
    ['id' => 3, 'pageid' => 1, 'element' => 'tte'],
    ['id' => 4, 'pageid' => 1, 'element' => 'text'],
]);
rows($pdo, 'user', [
    ['id' => 10, 'deleted' => 0, 'suspended' => 0],
    ['id' => 11, 'deleted' => 0, 'suspended' => 0],
    ['id' => 12, 'deleted' => 0, 'suspended' => 0],
    ['id' => 13, 'deleted' => 1, 'suspended' => 0],
    ['id' => 99, 'deleted' => 0, 'suspended' => 0],
]);
rows($pdo, 'customcert_issues', [
    ['id' => 100, 'customcertid' => 1, 'userid' => 10],
    ['id' => 101, 'customcertid' => 1, 'userid' => 11],
    ['id' => 102, 'customcertid' => 1, 'userid' => 12],
    ['id' => 103, 'customcertid' => 1, 'userid' => 13],
]);
rows($pdo, 'customcert_tte_signer', [
    ['id' => 1, 'elementid' => 1, 'userid' => 99],
    ['id' => 2, 'elementid' => 2, 'userid' => null],
]);
rows($pdo, 'customcert_tte_signature', []);

$backlog = \customcertelement_tte\signing_queue::unbound_backlog();
// Elements 2 and 3 are unbound; three live learners each wait behind both of them.
check('both kinds of unbound element are counted', (int) $backlog->elements, 2);
check('every live learner behind them is counted', (int) $backlog->certificates, 6);

// A signature already on one of them takes that pair out of the backlog.
rows($pdo, 'customcert_tte_signature', [
    ['id' => 1, 'issueid' => 100, 'elementid' => 2, 'status' => 'signed'],
    ['id' => 2, 'issueid' => 101, 'elementid' => 2, 'status' => 'failed'],
]);
$backlog = \customcertelement_tte\signing_queue::unbound_backlog();
check('a signed row removes that certificate', (int) $backlog->certificates, 5);
check('a failed row does not', (int) $backlog->elements, 2);

// Bind every element and the backlog goes to nothing.
rows($pdo, 'customcert_tte_signer', [
    ['id' => 1, 'elementid' => 1, 'userid' => 99],
    ['id' => 2, 'elementid' => 2, 'userid' => 99],
    ['id' => 3, 'elementid' => 3, 'userid' => 99],
]);
$backlog = \customcertelement_tte\signing_queue::unbound_backlog();
check('a fully bound template reports nothing', (int) $backlog->certificates, 0);
check('and no elements', (int) $backlog->elements, 0);

// A non-TTE element is never anybody's backlog.
rows($pdo, 'customcert_tte_signer', []);
rows($pdo, 'customcert_elements', [['id' => 4, 'pageid' => 1, 'element' => 'text']]);
$backlog = \customcertelement_tte\signing_queue::unbound_backlog();
check('a template with no TTE element reports nothing', (int) $backlog->elements, 0);

$pdo->exec('DROP DATABASE tte_probe3');
echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
exit($fails ? 1 : 0);
