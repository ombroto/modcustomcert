// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Walks a signing official's queue, one certificate per request.
 *
 * The passphrase is read from the field the official typed it into and lives in one
 * closure variable here. It never comes from the server and never goes back into the
 * page: it is sent in the body of each request and nowhere else. This module writes it
 * to no storage, no cookie, no URL and no element, and it clears the two places the
 * browser itself keeps it - the field's own value, and the copy core's passwordunmask
 * widget renders beside it, which holds the plaintext once the official has clicked
 * reveal. BSrE forbids any mechanism at all for keeping it, and a
 * loop that signs three hundred certificates needs it three hundred times, so it is
 * re-sent rather than stashed once. Closing the tab ends the session; what has been
 * signed by then is signed, the rest stay queued, and the official types it again.
 *
 * @module     customcertelement_tte/signing_session
 * @copyright  2026 LIMAS Diklat
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {

    /** @var {Number} How many times one certificate is re-asked for while another request holds it. */
    var MAX_RETRIES = 3;

    /** @var {Number} Milliseconds to wait before asking again for a certificate being signed. */
    var RETRY_DELAY = 2000;

    /**
     * @var {Number[]} Statuses a gateway sends when the service behind it did not answer.
     *
     * A proxy in front of this site gives up on a slow signing service before the site
     * does and answers for it, with an html error page rather than the json this endpoint
     * sends. The site was plainly reachable - it is the thing that answered - so saying
     * the site could not be reached sends the official looking for a network fault that
     * is not there.
     */
    var GATEWAY_STATUSES = [502, 503, 504];

    /** @var {Number} How many extra passes the loop makes over certificates the service failed on. */
    var MAX_SIGN_RETRIES = 2;

    /** @var {Number} Milliseconds to let a faltering service recover before the next pass. */
    var SIGN_RETRY_DELAY = 5000;

    return {

        /**
         * Takes the form over and waits for the official to supply their passphrase.
         *
         * @param {Object} config endpoint, sesskey, items, form ids, reasons and strings
         */
        init: function(config) {
            var form = document.getElementById(config.formid);
            var input = document.getElementById(config.inputid);
            var submit = document.getElementById(config.submitid);
            var progress = document.getElementById('tte-signing-progress');
            var status = document.getElementById('tte-signing-status');
            var panel = document.getElementById('tte-signing-panel');
            var keepopen = document.getElementById('tte-signing-keepopen');
            var waiting = document.getElementById('tte-signing-remaining');
            var results = document.getElementById('tte-signing-results');
            var running = false;

            if (!form || !input || !config.items.length) {
                return;
            }

            /**
             * Fills {token} placeholders in a server-side string.
             *
             * @param {String} template the string, with its placeholders left as tokens
             * @param {Object} values what to put in them
             * @return {String}
             */
            var fill = function(template, values) {
                var text = template;
                Object.keys(values).forEach(function(key) {
                    text = text.split('{' + key + '}').join(values[key]);
                });
                return text;
            };

            /**
             * Says, in words, what the session is doing right now.
             *
             * @param {String} text
             */
            var say = function(text) {
                if (status) {
                    status.textContent = text;
                }
            };

            /**
             * Reads what a refusal code means, or shows the code when there is no string.
             *
             * @param {String} code
             * @return {String}
             */
            var explain = function(code) {
                if (!code) {
                    // An answer with neither a signature nor a reason is not one this
                    // endpoint sends; whatever it was, it is not something to render as
                    // the word "null" at an official.
                    return config.strings.networkfailed;
                }
                // Never the code itself. Every code this endpoint returns has a sentence
                // in config.reasons, so falling through to one means this browser is
                // running against a newer server - and "signrefusedunknown", printed raw
                // in English on an Indonesian page, is worse than saying plainly that the
                // reason is not recognised.
                return config.reasons[code] || config.strings.reasonunknown;
            };

            /**
             * Empties every place the browser is holding what was typed.
             *
             * The field's value is only one of them: core's passwordunmask widget keeps a
             * second copy in the element beside it, as x's normally but as plaintext from
             * the moment the official clicks reveal - and hiding the form would leave that
             * copy sitting in the DOM for the whole signing run, readable by innerHTML and
             * by anything with access to the page. Clearing it also stops the collapsed
             * display showing a row of x's for a value that is no longer there.
             */
            var clearField = function() {
                input.value = '';

                var wrapper = document.querySelector('[data-passwordunmaskid="' + config.inputid + '"]');
                if (!wrapper) {
                    return;
                }

                var shown = wrapper.querySelector('[data-passwordunmask="displayvalue"]');
                if (shown) {
                    shown.textContent = '';
                }

                // So that a later redisplay by the widget does not reveal anything either.
                wrapper.removeAttribute('data-unmasked');
            };

            /**
             * Sends one request, with the passphrase in the body and only in the body.
             *
             * Never in the URL: a query string is written to the web server's access
             * log, and that log outlives everything this module is careful about.
             *
             * @param {Object} fields what this request is about
             * @param {String} passphrase the passphrase, for this one request
             * @return {Promise} the server's answer, parsed
             */
            var post = function(fields, passphrase) {
                var body = new FormData();
                body.append('sesskey', config.sesskey);
                body.append('scopecustomcertid', config.scopecustomcertid);
                body.append('scopeelementid', config.scopeelementid);
                body.append('passphrase', passphrase);
                Object.keys(fields).forEach(function(key) {
                    body.append(key, fields[key]);
                });

                return fetch(config.endpoint, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin'
                }).then(function(response) {
                    // Before the body, because the body of a gateway's error page is not
                    // json and response.json() rejects with a parse error that says
                    // nothing about what went wrong. The status does.
                    if (!response.ok) {
                        var failure = new Error('HTTP ' + response.status);
                        failure.status = response.status;
                        throw failure;
                    }

                    return response.json();
                });
            };

            /**
             * Says what a request that never came back means, in words for an official.
             *
             * @param {Error} failure whatever the request rejected with
             * @param {Boolean} signing true when the request was signing a certificate
             * @return {String}
             */
            var describeFailure = function(failure, signing) {
                var gateway = failure && GATEWAY_STATUSES.indexOf(failure.status) !== -1;

                if (!signing) {
                    // Nothing was being signed, so nothing may have happened: say what
                    // went wrong and leave it there.
                    return gateway ? config.strings.gatewaytimeout : config.strings.networkfailed;
                }

                // A signing request that did not come back may still have been carried
                // out: the service signs, and only then does the answer have to travel
                // back through whatever dropped it. Telling the official the certificate
                // is unsigned would be a guess, and the guess that makes them sign it
                // again. What they can do is ask the server, which knows.
                return gateway ? config.strings.signinterruptedslow : config.strings.signinterrupted;
            };

            /**
             * Writes one answer's verdict against every element it speaks for.
             *
             * The server answers about a registered certificate, which is named by a NIK,
             * and an official can hold several elements registered to the same one. It
             * reports which elements its answer covers - element ids only, never the NIK -
             * so one request settles all of them. Asking element by element instead spent
             * one charged attempt and one of the hour's checks per element: five elements
             * meant a single typo cost five of each, and past fifteen the hourly ceiling
             * shut the official out of a queue they had not begun.
             *
             * @param {Object} verdicts what the service has said so far, by element id
             * @param {Number} elementid the element that was asked about
             * @param {Object} answer the server's answer, which may name other elements
             * @param {Boolean|String} verdict true, or the message to show
             */
            var recordVerdict = function(verdicts, elementid, answer, verdict) {
                verdicts[elementid] = verdict;

                if (answer && answer.covered && answer.covered.length) {
                    answer.covered.forEach(function(covered) {
                        verdicts[covered] = verdict;
                    });
                }
            };

            /**
             * Walks the queue, one certificate per request, and then forgets everything.
             *
             * @param {String} accepted the passphrase the service has just accepted
             * @param {Object} proved what the service has said about each element so far:
             *                 true where it accepted the passphrase, otherwise the message
             *                 to show for every certificate of that element
             */
            var runQueue = function(accepted, proved) {
                // The one copy of it from here on; the caller drops its own.
                var passphrase = accepted;
                var verdicts = proved;
                var queue = config.items.slice();
                var total = queue.length;
                var attempts = {};
                var signed = 0;
                var failed = 0;
                var deferred = 0;

                // Requests that never came back. The signature may well have landed - the
                // service signs, and only then does the answer have to travel back through
                // whatever dropped it - so these are counted apart from the failures. Put
                // in with them, they made the summary say nothing had been signed directly
                // above a line saying a certificate may well have been.
                var uncertain = 0;

                // Certificates the service failed on in a way worth another go, held back
                // until the queue empties. They are not noted as failures while they are in
                // here: a line naming a learner is the official's cue to do something by
                // hand, and writing one for a certificate the loop is about to sign anyway
                // is how a run of three hundred ends with five names that needed nothing.
                var retrying = [];
                var retries = 0;

                // What the server last said was still waiting in this page's scope. The
                // list this loop was handed is a snapshot of the queue as the page loaded,
                // and signing from it changes the queue: an official holding two
                // consecutive positions in one chain makes their own second position
                // eligible by finishing the first, and those certificates were never in
                // the list. Null until the server has answered once.
                var remaining = null;

                /**
                 * Shows how far the loop has got.
                 */
                var render = function() {
                    if (progress) {
                        progress.textContent = fill(config.strings.progress, {
                            done: signed + failed + deferred + uncertain,
                            total: total
                        });
                    }
                };

                /**
                 * Rewrites the "waiting for your signature" count at the top of the page.
                 *
                 * Printed by the page from the queue it was handed, which stops being true
                 * with the first signature. The server answers every signature with what is
                 * still waiting in this page's own scope, and that is the only number here
                 * worth showing: it counts what this official's first signature has just
                 * made eligible as well, which the list this loop was handed never knew
                 * about.
                 */
                var showRemaining = function() {
                    if (waiting && remaining !== null) {
                        waiting.textContent = fill(config.strings.total, {count: remaining});
                    }
                };

                /**
                 * Adds one line about a certificate that was not signed.
                 *
                 * @param {Object} item the queued certificate
                 * @param {String} reason the message for the official
                 */
                var note = function(item, reason) {
                    if (!results) {
                        return;
                    }
                    var line = document.createElement('li');
                    line.textContent = fill(config.strings.itemfailed, {
                        learnername: item.learnername,
                        reason: reason
                    });
                    results.appendChild(line);
                };

                /**
                 * Whether a refusal is one the loop may simply try again.
                 *
                 * The list comes from the server, which owns what the codes mean; this only
                 * asks whether the code it was handed is in it.
                 *
                 * @param {String} code the reason the server gave
                 * @return {Boolean}
                 */
                var worthRetrying = function(code) {
                    var retryable = config.retryablereasons || [];

                    return !!code && retryable.indexOf(code) !== -1;
                };

                /**
                 * Gives up on the certificates that were held back for another try.
                 */
                var abandonRetries = function() {
                    retrying.forEach(function(held) {
                        failed++;
                        note(held.item, explain(held.reason));
                    });
                    retrying = [];
                };

                /**
                 * Everything is done: the passphrase goes, and the tally is shown.
                 */
                var finish = function() {
                    passphrase = null;

                    // Anything left over that this session cannot account for is work that
                    // became eligible while it ran. The ones it failed on and the ones it
                    // deferred are still in the server's count and are not news, so they
                    // come off first - without that the official would be told to reload
                    // for certificates they have just been told about by name.
                    var extra = (remaining === null) ? 0 : remaining - failed - deferred - uncertain;

                    // The verdict first, and in colour. The panel used to stay the same
                    // neutral blue whether every certificate had been signed or none had,
                    // and the only thing said at the end was a tally - so an official who
                    // had just signed five certificates was left reading numbers to work
                    // out whether it had worked. Nothing on the page ever said it had.
                    var verdict = config.strings.outcomeallsigned;
                    var tone = 'alert-success';
                    if (failed > 0 || deferred > 0 || uncertain > 0) {
                        // An uncertain certificate counts as something having happened. The
                        // run that produced one cannot be called "nothing was signed": the
                        // next line of the same summary tells the official it may have
                        // been, and the two together are a page contradicting itself at the
                        // moment it is being read for an answer.
                        verdict = (signed > 0 || uncertain > 0)
                            ? config.strings.outcomepartial
                            : config.strings.outcomenonesigned;
                        tone = (signed > 0 || uncertain > 0) ? 'alert-warning' : 'alert-danger';
                    }

                    var text = verdict + ' ' + fill(config.strings.summary, {
                        signed: signed,
                        failed: failed,
                        pending: deferred
                    });
                    if (uncertain > 0) {
                        text += ' ' + fill(config.strings.summaryuncertain, {count: uncertain});
                    }
                    if (extra > 0) {
                        text += ' ' + fill(config.strings.morequeued, {count: extra});
                    }

                    render();
                    say(text);
                    showRemaining();

                    if (panel) {
                        panel.className = 'alert ' + tone;
                    }

                    // The instruction to keep the tab open has just stopped being true.
                    if (keepopen && keepopen.parentNode) {
                        keepopen.parentNode.removeChild(keepopen);
                    }
                };

                /**
                 * Takes the next certificate off the queue, or finishes.
                 */
                var next = function() {
                    if (!queue.length) {
                        // The queue is empty, but some of it may be waiting for another go.
                        // The service fails for a moment and succeeds on a repeat often
                        // enough that leaving those to the official means handing them a
                        // list of names to work through by hand.
                        //
                        // Signing twice is not the risk it looks like: the server takes a
                        // lock per certificate and answers alreadysigned to anything that
                        // arrives after a signature has landed, so the worst a repeat of a
                        // request that did get through can do is come back refused.
                        if (retrying.length && retries < MAX_SIGN_RETRIES && passphrase) {
                            retries++;
                            say(fill(config.strings.retrying, {count: retrying.length}));
                            queue = retrying.map(function(held) {
                                return held.item;
                            });
                            retrying = [];
                            window.setTimeout(next, SIGN_RETRY_DELAY);
                            return;
                        }

                        // Out of goes, or no passphrase left to use. Now they are failures,
                        // and now the official is told about them by name.
                        abandonRetries();
                        finish();
                        return;
                    }

                    var item = queue[0];

                    // Proved per element, not once for the whole run. An official can hold
                    // elements under two different NIKs - a typo in one of them is enough -
                    // and the queue then mixes elements the service has accepted this
                    // passphrase for with elements it has not. Verifying only the first
                    // item's element meant every certificate of every other element came
                    // back refused, one line per learner, with no way out but filtering the
                    // page until the other element happened to be first.
                    if (verdicts[item.elementid] === undefined) {
                        say(config.strings.verifying);
                        post({elementid: item.elementid, action: 'verify'}, passphrase)
                            .then(function(answer) {
                                // Remembered either way, so one element is asked about once
                                // however many certificates of it are in the queue - each
                                // refused answer spends one of that element's attempts.
                                recordVerdict(verdicts, item.elementid, answer,
                                    (answer && answer.verified)
                                        ? true
                                        : (answer && answer.message
                                            ? answer.message
                                            : config.strings.networkfailed));
                                next();
                            }).catch(function(failure) {
                                verdicts[item.elementid] = describeFailure(failure, false);
                                next();
                            });
                        return;
                    }

                    if (verdicts[item.elementid] !== true) {
                        // The service will not accept this passphrase for this element, so
                        // its certificates are not tried one by one: that is the behaviour
                        // this replaces, and every try would have spent an attempt.
                        queue.shift();
                        failed++;
                        note(item, verdicts[item.elementid]);
                        render();
                        next();
                        return;
                    }

                    post({issueid: item.issueid, elementid: item.elementid, action: 'sign'}, passphrase)
                        .then(function(result) {
                            // Read before the outcome is acted on, so it is up to date
                            // whether this certificate was signed or refused.
                            if (result && typeof result.remaining === 'number') {
                                remaining = result.remaining;
                                showRemaining();
                            }

                            if (result && result.signed) {
                                queue.shift();
                                signed++;
                                render();
                                next();
                                return;
                            }

                            var reason = result ? result.reason : null;

                            // The one answer of the set that means try again rather than
                            // stop: another request is signing this very certificate, so
                            // it is still this official's and must not be struck off.
                            if (reason === config.retryreason) {
                                var key = item.issueid + '_' + item.elementid;
                                attempts[key] = (attempts[key] || 0) + 1;
                                say(config.strings.waiting);

                                if (attempts[key] <= MAX_RETRIES) {
                                    window.setTimeout(next, RETRY_DELAY);
                                    return;
                                }

                                // Still held after several tries. It stays signable, so it
                                // is not counted as a failure - it is left in the queue for
                                // the next session, and the loop moves on to the rest.
                                queue.shift();
                                deferred++;
                                note(item, explain(reason));
                                render();
                                next();
                                return;
                            }

                            // A fault at the service rather than an answer about this
                            // certificate. It comes off the queue so the rest of the run is
                            // not held up behind it, and goes into the pile the loop walks
                            // again once the queue is empty. Not counted and not named yet:
                            // it is only a failure if every pass fails.
                            if (worthRetrying(reason)) {
                                queue.shift();
                                retrying.push({item: item, reason: reason});
                                render();
                                next();
                                return;
                            }

                            // Every other code means stop asking about this one in this pass.
                            queue.shift();
                            failed++;
                            note(item, explain(reason));
                            render();
                            next();
                        }).catch(function(failure) {
                            // The site could not be reached, or a gateway answered for it
                            // with something that is not the JSON this endpoint sends.
                            // Nothing is known about whether it signed, so the certificate
                            // is left alone: the server decides that when it is asked
                            // again, and the message says to go and ask it.
                            queue.shift();
                            uncertain++;
                            note(item, describeFailure(failure, true));
                            render();
                            next();
                        });
                };

                render();
                next();
            };

            /**
             * Reads the field, has the service check what is in it, and starts the loop.
             */
            var start = function() {
                if (running) {
                    return;
                }

                var passphrase = input.value;

                // Out of the field, and out of the widget's display copy, the moment it
                // has been read. From here it exists only as an argument on its way into
                // a request body.
                clearField();

                if (!passphrase) {
                    return;
                }

                running = true;
                say(config.strings.verifying);

                // Back to neutral: the last attempt's refusal left this red, and the panel
                // now describes an attempt that is under way rather than the one that failed.
                if (panel) {
                    panel.className = 'alert alert-info';
                }

                // Checked before the loop: a passphrase the service will turn down must
                // not be tried against three hundred certificates, because each try spends
                // one of the attempts this official's link has left.
                //
                // Asked of the queue's elements in turn rather than of whichever element
                // happens to be first in it. An official can hold elements under two
                // different NIKs - one typo is enough - and the service answers about a
                // NIK, so a single answer is not an answer about the queue. Keyed to the
                // first item, a passphrase correct for the second element stopped the
                // session dead, and the only way out was to filter the page until that
                // element became item 0, which nothing told the official to do.
                //
                // It stops at the first element the service accepts: the rest are proved by
                // the loop as it reaches them, so an element the official never gets to
                // does not spend one of its attempts here.
                var elements = [];
                config.items.forEach(function(item) {
                    if (elements.indexOf(item.elementid) === -1) {
                        elements.push(item.elementid);
                    }
                });

                // What the service has said so far, element by element. Verdicts only -
                // never the passphrase, which stays in the closure variable above.
                var proved = {};

                /**
                 * Asks about one element, and about the next one if this one is refused.
                 *
                 * @param {Number} index which element of the queue to ask about
                 */
                var prove = function(index) {
                    // Past anything a previous answer already settled. A refusal about one
                    // element is a refusal for every element of the same registered
                    // certificate, and asking about those again is the cost this avoids.
                    while (index < elements.length && proved[elements[index]] !== undefined) {
                        index++;
                    }

                    if (index >= elements.length) {
                        // Not one element of this queue accepted it, so it is still the
                        // official's to correct: the field comes back and this copy goes.
                        var last = proved[elements[elements.length - 1]];
                        passphrase = null;
                        running = false;
                        say(typeof last === 'string' ? last : config.strings.networkfailed);

                        // Red, because nothing is going to happen now. The panel stayed the
                        // same neutral blue it carries while the session is working, so a
                        // refused passphrase looked like a session still in progress and
                        // the official sat waiting for a loop that had already stopped.
                        if (panel) {
                            panel.className = 'alert alert-danger';
                        }
                        return;
                    }

                    var elementid = elements[index];
                    post({elementid: elementid, action: 'verify'}, passphrase)
                        .then(function(answer) {
                            if (answer && answer.verified) {
                                recordVerdict(proved, elementid, answer, true);

                                // No second submit for a session that is already running.
                                form.style.display = 'none';
                                say(config.strings.verified);
                                runQueue(passphrase, proved);
                                passphrase = null;
                                return;
                            }

                            recordVerdict(proved, elementid, answer,
                                (answer && answer.message)
                                    ? answer.message
                                    : config.strings.networkfailed);
                            prove(index + 1);
                        }).catch(function(failure) {
                            proved[elementid] = describeFailure(failure, false);
                            prove(index + 1);
                        });
                };

                prove(0);
            };

            form.addEventListener('submit', function(event) {
                // The value stays in the browser: the post that would carry it to a page
                // the server then renders never happens.
                event.preventDefault();
                start();
            });

            // Only now, with the handler attached, does the form become usable. It is
            // rendered disabled, so a browser that never ran this module cannot post the
            // passphrase to a page that has no use for it - and the order matters: the
            // button must not come alive before the thing that intercepts it exists.
            if (submit) {
                submit.disabled = false;
            }
        }
    };
});
