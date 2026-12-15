MUTANTS = [
 ('A: the guard is removed again', 'classes/external.php',
  "        if (class_exists('\\customcertelement_tte\\signing_progress')) {\n            \\customcertelement_tte\\signed_store::delete($context, (int) $issue->id);\n            \\customcertelement_tte\\signature_log::delete_for_issue((int) $issue->id);\n        }",
  "        \\customcertelement_tte\\signed_store::delete($context, (int) $issue->id);\n        \\customcertelement_tte\\signature_log::delete_for_issue((int) $issue->id);"),
 ('B: only one call is guarded', 'classes/external.php',
  "        if (class_exists('\\customcertelement_tte\\signing_progress')) {\n            \\customcertelement_tte\\signed_store::delete($context, (int) $issue->id);\n            \\customcertelement_tte\\signature_log::delete_for_issue((int) $issue->id);\n        }",
  "        if (class_exists('\\customcertelement_tte\\signing_progress')) {\n            \\customcertelement_tte\\signed_store::delete($context, (int) $issue->id);\n        }\n        \\customcertelement_tte\\signature_log::delete_for_issue((int) $issue->id);"),
 ('C: the cleanup is turned off everywhere', 'classes/external.php',
  "        if (class_exists('\\customcertelement_tte\\signing_progress')) {",
  "        if (false) {"),
]
