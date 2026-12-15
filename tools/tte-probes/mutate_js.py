import subprocess, sys
S = 'C:/Users/yhadi/AppData/Local/Temp/claude/703049112248/scratchpad'
sys.path.insert(0, S)
from edit import read, write
PROBE = sys.argv[1]
TTE = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/'
PATHS = ['amd/src/signing_session.js', 'amd/build/signing_session.min.js']

def run():
    out = subprocess.run(['node', S + '/' + PROBE], capture_output=True, text=True, cwd=S)
    lines = [l for l in (out.stdout + out.stderr).splitlines() if l.strip()]
    return lines[-1] if lines else '(no output)'

print('%-52s %s' % ('baseline (unmutated)', run()))
for label, old, new in __import__(sys.argv[2]).MUTANTS:
    saved = {}
    for p in PATHS:
        text, crlf = read(TTE + p)
        saved[p] = (text, crlf)
        assert text.count(old) == 1, '%s: pattern %d times' % (p, text.count(old))
        write(TTE + p, text.replace(old, new), crlf)
    verdict = run()
    for p, (text, crlf) in saved.items():
        write(TTE + p, text, crlf)
    print('%-52s %s' % (label, verdict))
print('%-52s %s' % ('restored', run()))
