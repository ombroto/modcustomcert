MUTANTS = [
 ('A: write_close removed', 'sign_ajax.php',
  '\\core\\session\\manager::write_close();\n', ''),
 ('B: write_close moved after the signing call', 'sign_ajax.php',
  'require_sesskey();\n\\core\\session\\manager::write_close();',
  'require_sesskey();'),
 ('C: a class on the path stashes in the session', 'classes/signing_loop.php',
  "    public static function config(array $items): array {",
  "    public static function config(array $items): array {\n        global $SESSION;\n        $SESSION->ttelast = count($items);"),
]
