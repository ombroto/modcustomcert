// Probe for Finding 5: the loop must not report "done" when the server says work it
// never had in its list is still queued.
const H = require('./jsharness.js');

let fails = 0;
function check(label, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (!ok) { fails++; }
    console.log((label + ' ').padEnd(63) + (ok ? 'PASS' : 'FAIL') +
        ' (got ' + JSON.stringify(got) + ', want ' + JSON.stringify(want) + ')');
}

// The server's side of the story: `left` is what it reports as still waiting after each
// signature, which is how a chain's next position shows up.
function server(outcomes, left) {
    let n = 0;
    return (f) => {
        if (f.action === 'verify') { return {verified: true}; }
        const outcome = outcomes[n];
        const remaining = left[n];
        n++;
        return Object.assign({complete: false}, outcome, {remaining: remaining});
    };
}

async function main() {
    for (const [which, path] of [['src', H.SRC], ['build', H.BUILD]]) {
        const mod = H.loadModule(path);
        const items = [
            {issueid: 1, elementid: 11, learnername: 'Ani'},
            {issueid: 2, elementid: 11, learnername: 'Budi'}
        ];

        // Two certificates signed; the official's own first signature made two more
        // eligible, so the server still reports two waiting.
        let calls = H.makeFetch(server(
            [{signed: true, reason: null}, {signed: true, reason: null}], [3, 2]));
        let nodes = await H.drive(mod, H.baseConfig(items), 'pass');
        check(which + ': the scope travels with every request',
            calls.filter((c) => c.action === 'sign').every((c) => c.scopecustomcertid === '0'), true);
        check(which + ': the official is told there is more and to reload',
            nodes['tte-signing-status'].textContent,
            'signed 2 failed 0 pending 0 DONE MORE 2');

        // Nothing new: the server says the queue is empty, so "done" stands alone.
        calls = H.makeFetch(server(
            [{signed: true, reason: null}, {signed: true, reason: null}], [1, 0]));
        nodes = await H.drive(mod, H.baseConfig(items), 'pass');
        check(which + ': a finished queue is not told to reload',
            nodes['tte-signing-status'].textContent, 'signed 2 failed 0 pending 0 DONE');

        // A failure of its own is already reported by name, so it must not be counted
        // again as news.
        calls = H.makeFetch(server(
            [{signed: true, reason: null}, {signed: false, reason: 'toomanyfailures'}], [1, 1]));
        nodes = await H.drive(mod, H.baseConfig(items), 'pass');
        check(which + ': a failure of its own is not reported as new work',
            nodes['tte-signing-status'].textContent, 'signed 1 failed 1 pending 0 DONE');
        check(which + ': and it is still named on its own line',
            nodes['tte-signing-results'].children.map((c) => c.textContent), ['Budi: TOO MANY']);

        // A failure of its own AND new work: only the new work is announced.
        calls = H.makeFetch(server(
            [{signed: true, reason: null}, {signed: false, reason: 'toomanyfailures'}], [1, 4]));
        nodes = await H.drive(mod, H.baseConfig(items), 'pass');
        check(which + ': new work is counted net of this session\'s leftovers',
            nodes['tte-signing-status'].textContent, 'signed 1 failed 1 pending 0 DONE MORE 3');

        // A server that says nothing about what is left must not invent a prompt.
        calls = H.makeFetch((f) => (f.action === 'verify'
            ? {verified: true}
            : {signed: true, complete: false, reason: null}));
        nodes = await H.drive(mod, H.baseConfig(items), 'pass');
        check(which + ': silence from the server prompts nothing',
            nodes['tte-signing-status'].textContent, 'signed 2 failed 0 pending 0 DONE');
    }

    console.log(fails ? '\nRED: ' + fails + ' check(s) failed' : '\nGREEN: all checks passed');
    process.exit(fails ? 1 : 0);
}

main();
