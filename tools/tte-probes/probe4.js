// Probe for Finding 4: the loop must prove the passphrase per element, not against
// whichever element happens to be first in the queue.
const H = require('./jsharness.js');

let fails = 0;
function check(label, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (!ok) { fails++; }
    console.log((label + ' ').padEnd(63) + (ok ? 'PASS' : 'FAIL') +
        ' (got ' + JSON.stringify(got) + ', want ' + JSON.stringify(want) + ')');
}

async function main() {
    for (const [which, path] of [['src', H.SRC], ['build', H.BUILD]]) {
        const mod = H.loadModule(path);

        // An official holding two elements under two NIKs. The service accepts the
        // passphrase for element 1 and refuses it for element 2.
        const items = [
            {issueid: 1, elementid: 11, learnername: 'Ani'},
            {issueid: 2, elementid: 11, learnername: 'Budi'},
            {issueid: 3, elementid: 22, learnername: 'Citra'},
            {issueid: 4, elementid: 22, learnername: 'Dewi'},
            {issueid: 5, elementid: 22, learnername: 'Eka'}
        ];
        const calls = H.makeFetch((f) => {
            if (f.action === 'verify') {
                return f.elementid === '11'
                    ? {verified: true}
                    : {verified: false, reason: 'passphraserejected', message: 'WRONG FOR 22'};
            }
            return {signed: true, complete: false, reason: null};
        });

        const nodes = await H.drive(mod, H.baseConfig(items), 'the-passphrase');

        const verifies = calls.filter((c) => c.action === 'verify').map((c) => c.elementid);
        const signs = calls.filter((c) => c.action === 'sign').map((c) => c.elementid + '/' + c.issueid);
        const lines = nodes['tte-signing-results'].children.map((c) => c.textContent);

        check(which + ': every element is proved, each one once', verifies, ['11', '22']);
        check(which + ': only the accepted element is signed', signs, ['11/1', '11/2']);
        check(which + ': the refused element is reported once, not per learner',
            lines, ['Citra: WRONG FOR 22', 'Dewi: WRONG FOR 22', 'Eka: WRONG FOR 22']);
        check(which + ': and nothing says the queue was fine',
            nodes['tte-signing-progress'].textContent, '5 of 5');

        // The order of the queue must not decide which element works: the same two
        // elements the other way round sign the other two certificates.
        const items2 = [
            {issueid: 3, elementid: 22, learnername: 'Citra'},
            {issueid: 1, elementid: 11, learnername: 'Ani'}
        ];
        const calls2 = H.makeFetch((f) => {
            if (f.action === 'verify') {
                return f.elementid === '11'
                    ? {verified: true}
                    : {verified: false, reason: 'passphraserejected', message: 'WRONG FOR 22'};
            }
            return {signed: true, complete: false, reason: null};
        });
        const nodes2 = await H.drive(mod, H.baseConfig(items2), 'the-passphrase');
        check(which + ': element 11 still signs when it is not first',
            calls2.filter((c) => c.action === 'sign').map((c) => c.elementid), ['11']);
        check(which + ': and the official is not told to filter the page',
            nodes2['tte-signing-results'].children.length, 1);

        // A passphrase no element accepts must still come back to the official rather
        // than starting a loop that cannot sign anything.
        const calls3 = H.makeFetch((f) => {
            if (f.action === 'verify') {
                return {verified: false, reason: 'passphraserejected', message: 'NO GOOD'};
            }
            return {signed: true, complete: false, reason: null};
        });
        const nodes3 = await H.drive(mod, H.baseConfig(items), 'typo');
        check(which + ': a wholly wrong passphrase signs nothing',
            calls3.filter((c) => c.action === 'sign').length, 0);
        check(which + ': every element was asked, once each',
            calls3.map((c) => c.elementid), ['11', '22']);
        check(which + ': the form stays up for a correction',
            nodes3.form.style.display, undefined);
        check(which + ': and the official is told what the service said',
            nodes3['tte-signing-status'].textContent, 'NO GOOD');
        check(which + ': the field was emptied anyway', nodes3.input.value, '');
    }

    console.log(fails ? '\nRED: ' + fails + ' check(s) failed' : '\nGREEN: all checks passed');
    process.exit(fails ? 1 : 0);
}

main();
