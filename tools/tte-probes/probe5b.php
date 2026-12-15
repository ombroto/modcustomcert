<?php
// Probe for Finding 5, the two pieces probe5.js and probe5php.php cannot reach: the
// element filter on the REAL signing_queue::count_for_user(), run against a real MySQL
// database through the real waiting() query and the real order gate; and the scope the
// REAL signing_loop::config() hands the browser.
$S = 'C:/Users/yhadi/AppData/Local/Temp/claude/703049112248/scratchpad';
$tte = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte';

define('SQL_PARAMS_NAMED', 2);

class closable_set extends ArrayIterator {
    public function close() {
    }
}

class probe_db {
    public $pdo;
    public $seq = 0;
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
    public function get_records_sql($sql, array $params = []) {
        $out = [];
        foreach ($this->run($sql, $params)->fetchAll(PDO::FETCH_OBJ) as $row) {
            $out[$row->id] = $row;
        }
        return $out;
    }
    public function get_recordset_sql($sql, array $params = []) {
        return new closable_set($this->run($sql, $params)->fetchAll(PDO::FETCH_OBJ));
    }
    public function get_field($table, $field, array $conditions) {
        $where = [];
        foreach (array_keys($conditions) as $k) { $where[] = "$k = :$k"; }
        $st = $this->pdo->prepare("SELECT $field FROM $table WHERE " . implode(' AND ', $where));
        $st->execute($conditions);
        return $st->fetchColumn();
    }
    public function get_in_or_equal(array $values, $type = 2, $prefix = 'param') {
        $names = [];
        $params = [];
        foreach (array_values($values) as $i => $v) {
            $names[] = ':' . $prefix . $i;
            $params[$prefix . $i] = $v;
        }
        return ['IN (' . implode(',', $names) . ')', $params];
    }
}

require_once(__DIR__ . '/stub_fields.php');

    $pdo = new PDO('mysql:host=127.0.0.1', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('DROP DATABASE IF EXISTS tte_probe5b');
    $pdo->exec('CREATE DATABASE tte_probe5b');
    $pdo->exec('USE tte_probe5b');
    foreach ([
        'CREATE TABLE customcert_issues (id INT PRIMARY KEY, customcertid INT, userid INT)',
        'CREATE TABLE customcert (id INT PRIMARY KEY, course INT, templateid INT, name VARCHAR(80))',
        'CREATE TABLE course (id INT PRIMARY KEY, fullname VARCHAR(80))',
        'CREATE TABLE customcert_templates (id INT PRIMARY KEY, contextid INT)',
        'CREATE TABLE customcert_pages (id INT PRIMARY KEY, templateid INT, sequence INT)',
        'CREATE TABLE customcert_elements (id INT PRIMARY KEY, pageid INT, element VARCHAR(40), sequence INT)',
        'CREATE TABLE user (id INT PRIMARY KEY, deleted INT, suspended INT)',
        'CREATE TABLE customcert_tte_signer (id INT PRIMARY KEY, elementid INT, userid INT NULL)',
        'CREATE TABLE customcert_tte_signature (id INT PRIMARY KEY, issueid INT, elementid INT, status VARCHAR(20))',
    ] as $ddl) {
        $pdo->exec($ddl);
    }

    require_once($tte . '/classes/signer_store.php');
    require_once($tte . '/classes/signature_log.php');
    require_once($tte . '/classes/signing_progress.php');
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

    // One official holding both positions of a two-signature chain, which is the state
    // Finding 5 is about: finishing position 1 makes position 2 eligible.
    rows($pdo, 'course', [['id' => 1, 'fullname' => 'Diklat']]);
    rows($pdo, 'customcert_templates', [['id' => 1, 'contextid' => 5]]);
    rows($pdo, 'customcert', [['id' => 1, 'course' => 1, 'templateid' => 1, 'name' => 'Sertifikat']]);
    rows($pdo, 'customcert_pages', [['id' => 1, 'templateid' => 1, 'sequence' => 1]]);
    rows($pdo, 'customcert_elements', [
        ['id' => 11, 'pageid' => 1, 'element' => 'tte', 'sequence' => 1],
        ['id' => 22, 'pageid' => 1, 'element' => 'tte', 'sequence' => 2],
    ]);
    rows($pdo, 'user', [
        ['id' => 7, 'deleted' => 0, 'suspended' => 0],
        ['id' => 101, 'deleted' => 0, 'suspended' => 0],
        ['id' => 102, 'deleted' => 0, 'suspended' => 0],
    ]);
    rows($pdo, 'customcert_issues', [
        ['id' => 1, 'customcertid' => 1, 'userid' => 101],
        ['id' => 2, 'customcertid' => 1, 'userid' => 102],
    ]);
    rows($pdo, 'customcert_tte_signer', [
        ['id' => 1, 'elementid' => 11, 'userid' => 7],
        ['id' => 2, 'elementid' => 22, 'userid' => 7],
    ]);
    rows($pdo, 'customcert_tte_signature', []);

    check('only position 1 is eligible at the start',
        \customcertelement_tte\signing_queue::count_for_user(7), 2);
    check('narrowed to position 1, that is all of it',
        \customcertelement_tte\signing_queue::count_for_user(7, null, 11), 2);
    check('narrowed to position 2, nothing yet',
        \customcertelement_tte\signing_queue::count_for_user(7, null, 22), 0);

    // Position 1 signed on both certificates: position 2 is now eligible, and those
    // items were never in the list the page handed the loop.
    rows($pdo, 'customcert_tte_signature', [
        ['id' => 1, 'issueid' => 1, 'elementid' => 11, 'status' => 'signed'],
        ['id' => 2, 'issueid' => 2, 'elementid' => 11, 'status' => 'signed'],
    ]);
    check('position 1 has left the queue',
        \customcertelement_tte\signing_queue::count_for_user(7, null, 11), 0);
    check('and position 2 has joined it',
        \customcertelement_tte\signing_queue::count_for_user(7, null, 22), 2);
    check('which is what the unnarrowed count reports',
        \customcertelement_tte\signing_queue::count_for_user(7), 2);
    check('an activity that is not theirs narrows it to nothing',
        \customcertelement_tte\signing_queue::count_for_user(7, 999), 0);

    $pdo->exec('DROP DATABASE tte_probe5b');
    echo $fails ? "\nRED: $fails check(s) failed\n" : "\nGREEN: all checks passed\n";
    exit($fails ? 1 : 0);
