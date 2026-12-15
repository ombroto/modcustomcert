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
 * The passphrase lives in one closure variable here and nowhere else. It is never
 * written to sessionStorage, localStorage, a cookie, a URL, the DOM or any variable
 * that outlives this page: BSrE forbids any mechanism at all for keeping it, and a
 * loop that signs three hundred certificates needs it three hundred times, so it is
 * re-sent in the body of each request instead of being stashed once. Closing the tab
 * ends it; what has been signed by then is signed and the rest stay queued.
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

    return {

        /**
         * Starts the loop over this official's queue.
         *
         * @param {Object} config endpoint, sesskey, passphrase, items, reasons and strings
         */
        init: function(config) {
            // Lifted straight out of the configuration object and into this closure, so
            // nothing that the rest of the page can reach still holds it.
            var passphrase = config.passphrase;
            config.passphrase = null;

            var queue = config.items.slice();
            var total = queue.length;
            var attempts = {};
            var signed = 0;
            var failed = 0;
            var deferred = 0;

            var progress = document.getElementById('tte-signing-progress');
            var status = document.getElementById('tte-signing-status');
            var results = document.getElementById('tte-signing-results');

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
             * Shows how far the loop has got.
             */
            var render = function() {
                if (progress) {
                    progress.textContent = fill(config.strings.progress, {
                        done: signed + failed + deferred,
                        total: total
                    });
                }
            };

            /**
             * Says, in words, what the loop is doing right now.
             *
             * @param {String} text
             */
            var say = function(text) {
                if (status) {
                    status.textContent = text;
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
             * Reads what a refusal code means, or shows the code when there is no string.
             *
             * @param {String} code
             * @return {String}
             */
            var explain = function(code) {
                return config.reasons[code] || code;
            };

            /**
             * Asks the server to sign one certificate.
             *
             * The passphrase goes in the body and only in the body: never in the URL,
             * which a web server writes to its access log.
             *
             * @param {Object} item the queued certificate
             * @return {Promise} the server's answer
             */
            var sign = function(item) {
                var body = new FormData();
                body.append('sesskey', config.sesskey);
                body.append('issueid', item.issueid);
                body.append('elementid', item.elementid);
                body.append('passphrase', passphrase);

                return fetch(config.endpoint, {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin'
                }).then(function(response) {
                    return response.json();
                });
            };

            /**
             * Everything is done: the passphrase goes, and the tally is shown.
             */
            var finish = function() {
                // The one copy of it, gone the moment it is no longer needed. Nothing
                // else on this page ever held it.
                passphrase = null;

                render();
                say(fill(config.strings.summary, {
                    signed: signed,
                    failed: failed,
                    pending: deferred
                }) + ' ' + config.strings.done);
            };

            /**
             * Takes the next certificate off the queue, or finishes.
             */
            var next = function() {
                if (!queue.length) {
                    finish();
                    return;
                }

                var item = queue[0];
                sign(item).then(function(result) {
                    if (result && result.signed) {
                        queue.shift();
                        signed++;
                        render();
                        next();
                        return;
                    }

                    var reason = result ? result.reason : null;

                    // The one answer of the set that means try again rather than stop:
                    // another request is signing this very certificate, so it is still
                    // this official's to sign and must not be struck off the queue.
                    if (reason === config.retryreason) {
                        var key = item.issueid + '_' + item.elementid;
                        attempts[key] = (attempts[key] || 0) + 1;
                        say(config.strings.waiting);

                        if (attempts[key] <= MAX_RETRIES) {
                            window.setTimeout(next, RETRY_DELAY);
                            return;
                        }

                        // Still held after several tries. It stays signable, so it is not
                        // counted as a failure - it is simply left in the queue for the
                        // next session, and the loop moves on to the rest.
                        queue.shift();
                        deferred++;
                        note(item, explain(reason));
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
                }).catch(function() {
                    // The site could not be reached, or answered something that is not
                    // the JSON this endpoint sends. Nothing is known about whether it
                    // signed, so the certificate is left alone: the server decides that
                    // when it is asked again.
                    queue.shift();
                    failed++;
                    note(item, config.strings.networkfailed);
                    render();
                    next();
                });
            };

            render();
            next();
        }
    };
});
