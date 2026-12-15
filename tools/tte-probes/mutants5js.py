MUTANTS = [
 ('A: the loop stops reading what is left',
  '                            if (result && typeof result.remaining === \'number\') {\n                                remaining = result.remaining;\n                            }',
  '                            if (false) {\n                                remaining = result.remaining;\n                            }'),
 ('B: finish() never prompts a reload',
  '                    if (extra > 0) {', '                    if (false) {'),
 ('C: leftovers counted as new work',
  'var extra = (remaining === null) ? 0 : remaining - failed - deferred;',
  'var extra = (remaining === null) ? 0 : remaining;'),
 ('D: the scope is not sent with the request',
  "                body.append('scopecustomcertid', config.scopecustomcertid);",
  "                body.append('scopecustomcertid', 999);"),
]
