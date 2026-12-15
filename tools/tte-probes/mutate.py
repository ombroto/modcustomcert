import io, subprocess, sys, os
S = 'C:/Users/yhadi/AppData/Local/Temp/claude/703049112248/scratchpad'
sys.path.insert(0, S)
from edit import read, write

PROBE = sys.argv[1]
TTE = __import__('os').environ.get('MUT_ROOT', 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/')

def run():
    out = subprocess.run(['php', S + '/' + PROBE], capture_output=True, text=True)
    lines = [l for l in (out.stdout + out.stderr).splitlines() if l.strip() and 'PHP Startup' not in l]
    return lines[-1] if lines else '(no output)'

def mutate(label, path, old, new):
    full = TTE + path
    text, crlf = read(full)
    assert text.count(old) == 1, 'pattern %r found %d times in %s' % (old[:60], text.count(old), path)
    write(full, text.replace(old, new), crlf)
    verdict = run()
    write(full, text, crlf)
    print('%-58s %s' % (label, verdict))

print('%-58s %s' % ('baseline (unmutated)', run()))
MUTANTS = __import__(sys.argv[2]).MUTANTS
for m in MUTANTS:
    mutate(*m)
print('%-58s %s' % ('restored', run()))
