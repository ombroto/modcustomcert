MUTANTS = [
 ('A: the server stops saying what is left', 'sign_ajax.php',
  "        'remaining' => \\customcertelement_tte\\signing_queue::count_for_user((int) $USER->id,",
  "        'ignored' => \\customcertelement_tte\\signing_queue::count_for_user((int) $USER->id,"),
 ('B: the scope is ignored and everything counted', 'sign_ajax.php',
  '$scopecustomcertid > 0 ? $scopecustomcertid : null,', 'null,'),
 ('C: config stops carrying the scope', 'classes/signing_loop.php',
  "            'scopecustomcertid' => (int) $customcertid,", "            'scopecustomcertid' => 0,"),
 ('D: the element filter is ignored', 'classes/signing_queue.php',
  'return count(array_filter($rows, fn($row) => (int) $row->elementid === $elementid));',
  'return count($rows);'),
]
