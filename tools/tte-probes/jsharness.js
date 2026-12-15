// Loads the REAL signing_session module and drives it against a fake DOM and a fake
// endpoint. Nothing here restates the module's logic: it supplies the browser and the
// server, then reads what the module did.
const fs = require('fs');

const H_DONE = 'DONE';

const SRC = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/amd/src/signing_session.js';
const BUILD = 'C:/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/amd/build/signing_session.min.js';

function loadModule(path) {
    const source = fs.readFileSync(path, 'utf8');
    let captured = null;
    const define = function(deps, factory) { captured = factory(); };
    // eslint-disable-next-line no-new-func
    new Function('define', source)(define);
    if (!captured) { throw new Error('module did not define anything'); }
    return captured;
}

function makeDom(ids) {
    const nodes = {};
    const make = (id) => ({
        id: id,
        value: '',
        textContent: '',
        disabled: true,
        style: {},
        children: [],
        listeners: {},
        addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); },
        removeAttribute() {},
        appendChild(child) { this.children.push(child); },
        querySelector() { return null; }
    });
    ids.forEach((id) => { nodes[id] = make(id); });
    global.document = {
        nodes: nodes,
        getElementById(id) { return nodes[id] || null; },
        createElement() { return make('li'); },
        querySelector() { return null; }
    };
    global.window = {
        setTimeout(fn, ms) { return setTimeout(fn, 0); }
    };
    return nodes;
}

// A fake endpoint. `answer` is given the parsed request and returns what the server
// would have said; every request is recorded.
function makeFetch(answer) {
    const calls = [];
    global.fetch = function(url, options) {
        const fields = {};
        options.body.pairs.forEach(([k, v]) => { fields[k] = v; });
        calls.push(fields);
        const reply = answer(fields, calls.length);
        return Promise.resolve({ json: () => Promise.resolve(reply) });
    };
    global.FormData = class {
        constructor() { this.pairs = []; }
        append(k, v) { this.pairs.push([k, String(v)]); }
    };
    return calls;
}

const STRINGS = {
    progress: '{done} of {total}',
    summary: 'signed {signed} failed {failed} pending {pending}',
    itemfailed: '{learnername}: {reason}',
    done: 'DONE',
    waiting: 'WAITING',
    networkfailed: 'NETWORK',
    verifying: 'VERIFYING',
    verified: 'VERIFIED',
    morequeued: 'MORE {count}'
};

function baseConfig(items, extra) {
    return Object.assign({
        endpoint: '/sign_ajax.php',
        sesskey: 'abc',
        items: items,
        formid: 'form',
        inputid: 'input',
        submitid: 'submit',
        retryreason: 'signinginprogress',
        scopecustomcertid: 0,
        scopeelementid: 0,
        reasons: { signinginprogress: 'IN PROGRESS', toomanyfailures: 'TOO MANY' },
        strings: STRINGS
    }, extra || {});
}

// Runs the module to completion: submits the form, then waits for the promise chain and
// any retry timers to drain.
async function drive(mod, config, passphrase) {
    const nodes = makeDom(['form', 'input', 'submit', 'tte-signing-progress',
        'tte-signing-status', 'tte-signing-results']);
    mod.init(config);
    nodes.input.value = passphrase;
    nodes.form.listeners.submit.forEach((fn) => fn({ preventDefault() {} }));
    // Drained by waiting for the module to say it has finished, with a hard cap so a
    // module that never finishes fails the probe instead of hanging it.
    for (let i = 0; i < 20000; i++) {
        await new Promise((r) => setImmediate(r));
        if (nodes['tte-signing-status'].textContent.indexOf(H_DONE) !== -1) {
            // A few more turns, so anything queued behind the summary still runs.
            for (let j = 0; j < 20; j++) { await new Promise((r) => setTimeout(r, 1)); }
            break;
        }
    }
    return nodes;
}

module.exports = { loadModule, makeDom, makeFetch, baseConfig, drive, SRC, BUILD, STRINGS };
