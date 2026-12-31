<?php
// This file is part of the customcert module for Moodle - http://moodle.org/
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
 * What the TTE service said when it refused, reduced to what is safe to keep.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * What the TTE service said when it refused, reduced to what is safe to keep.
 *
 * Every mapping from the service's vocabulary to this plugin's behaviour lives in this
 * class and nowhere else. The service's codes are not ours to invent, and the few that
 * are known here came from public material rather than from this site's own server, so
 * they will need correcting - having one file to correct is the point.
 *
 * Two things are carried out of a failed response and nothing else: the HTTP status, and
 * the service's own numeric code when the body has one in the documented shape. The
 * body's `error` text is deliberately dropped on the floor. It is written by another
 * system, it is echoed back from a request that carried the signing passphrase, and it
 * outlives the request the moment anything writes it to a row or a log line. A code that
 * has been checked against a strict pattern cannot carry a secret; a sentence can.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_error {

    /** @var string the passphrase the signer supplied is not the right one. */
    const CATEGORY_WRONG_PASSPHRASE = 'wrongpassphrase';

    /** @var string the service refused the request for a reason that is not the passphrase. */
    const CATEGORY_REFUSED = 'refused';

    /** @var string the service is unwell: a 5xx, or an answer that is not a document. */
    const CATEGORY_SERVICE = 'service';

    /** @var string this site's own API account was turned away. */
    const CATEGORY_ACCOUNT = 'account';

    /** @var string the service refused and said nothing this plugin recognises. */
    const CATEGORY_UNKNOWN = 'unknown';

    /**
     * @var array the service's numeric codes, as far as they are known.
     *
     * PARTLY CONFIRMED against this site's own server. The table was taken from public
     * material in December 2026 and recorded here so that production answers could be
     * compared with it: every refusal stores the code it really carried, so the table is
     * checked and corrected against the database rather than against guesswork. 2031 has
     * since been confirmed that way; 2011 has not, and is still marked as a guess below.
     *
     * BSrE's own petunjuk teknis (Esign Client Service v2.2.1, January 2024, in
     * docs/) was read through and documents no failure at all: every endpoint's
     * Response table lists HTTP 200 and nothing else, and the words "error" and
     * "status_code" do not appear in it. So there is no authoritative table to copy
     * from, and none is coming - recording what production actually answers is not a
     * shortcut here, it is the only source there is.
     *
     * Only a code that is listed here changes what the official is told. Everything else
     * is CATEGORY_UNKNOWN, which says nothing about the passphrase.
     */
    const CODES = [
        // CONFIRMED against this site's own gateway on 31 December 2026, by signing the
        // same NIK twice: POST /api/sign/pdf with a deliberately wrong passphrase was
        // answered HTTP 400 with {"error":"Passphrase anda salah","status_code":2031},
        // and the same NIK with the right passphrase was answered HTTP 200 with the
        // signed PDF. So this code means the passphrase and not the account, the
        // certificate or the document - the official is told their passphrase was wrong
        // and it costs them one of their five attempts.
        //
        // Note the HTTP status this arrived with, because it is why get_category() lets
        // the code outrank it: 400 on its own says only "bad request", which is not
        // something to spend one of an official's attempts on.
        '2031' => self::CATEGORY_WRONG_PASSPHRASE,

        // Still a guess. Recorded, and deliberately NOT presented as a passphrase
        // problem - the signer's certificate not being issued is an administrator's
        // problem, and telling the official to retype their passphrase for it would
        // burn their attempts on something they cannot fix.
        '2011' => self::CATEGORY_REFUSED,
    ];

    /** @var int the HTTP status the service answered with, or 0 when there was none. */
    protected $httpcode;

    /** @var string|null the service's own code, when the body carried one in the known shape. */
    protected $apicode;

    /** @var string|null a category the caller already knows, overriding what the codes imply. */
    protected $forcedcategory;

    /**
     * Constructor.
     *
     * @param int $httpcode the HTTP status the service answered with
     * @param string|null $apicode the service's own code, already validated
     * @param string|null $forcedcategory a CATEGORY_ constant the caller knows from context
     */
    public function __construct(int $httpcode, ?string $apicode = null, ?string $forcedcategory = null) {
        $this->httpcode = $httpcode;
        $this->apicode = $apicode;
        $this->forcedcategory = $forcedcategory;
    }

    /**
     * Reads a refusal out of a response.
     *
     * @param int $httpcode the HTTP status the service answered with
     * @param string $body the raw response body
     * @return api_error
     */
    public static function from_response(int $httpcode, string $body): api_error {
        return new self($httpcode, self::read_code($body));
    }

    /**
     * Records a failure the caller has already identified as the service's own.
     *
     * For the cases the codes cannot describe, because the request did not fail in the
     * service's terms at all: an answer that is not a document, arriving under a status
     * that says everything went fine. Any code in the body is still read and kept - a
     * code riding on a 200 is worth seeing - but it is not allowed to re-categorise the
     * failure, because the caller knows something the body does not say.
     *
     * @param int $httpcode the HTTP status the service answered with
     * @param string $body the raw response body
     * @return api_error
     */
    public static function service_failure(int $httpcode, string $body): api_error {
        return new self($httpcode, self::read_code($body), self::CATEGORY_SERVICE);
    }

    /**
     * Pulls the service's own code out of a response body, if it is there and sane.
     *
     * The documented failure shape is {"error":"<sentence>","status_code":<number>}, and
     * status_code arrives as a number from some versions and as a string of digits from
     * others. Both are accepted; anything else is treated as no code at all rather than
     * as something to store.
     *
     * @param string $body the raw response body
     * @return string|null the code as digits, or null when the body carried none
     */
    protected static function read_code(string $body): ?string {
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !array_key_exists('status_code', $decoded)) {
            return null;
        }

        $raw = $decoded['status_code'];
        if (!is_int($raw) && !is_string($raw)) {
            return null;
        }

        $raw = trim((string) $raw);

        // Short and numeric, checked rather than trusted. This value is about to be
        // written to a row an administrator reads later, and the body it came from is
        // under the service's control, not ours.
        return preg_match('/^[0-9]{1,8}$/', $raw) === 1 ? $raw : null;
    }

    /**
     * Returns the HTTP status the service answered with.
     *
     * @return int zero when the request never produced one
     */
    public function get_httpcode(): int {
        return $this->httpcode;
    }

    /**
     * Returns the service's own code, when the body carried one.
     *
     * @return string|null digits only, never the service's own words
     */
    public function get_apicode(): ?string {
        return $this->apicode;
    }

    /**
     * Works out what kind of failure this is.
     *
     * The service's own code decides whenever there is one, and it outranks the HTTP
     * status on purpose: the status is a transport-level summary that the service has
     * been observed to use loosely - 401 has meant "certificate not issued yet" as well
     * as "your account is refused" - while the code names the thing that happened.
     *
     * @return string one of the CATEGORY_ constants
     */
    public function get_category(): string {
        if ($this->forcedcategory !== null) {
            return $this->forcedcategory;
        }

        if ($this->apicode !== null) {
            return self::CODES[$this->apicode] ?? self::CATEGORY_UNKNOWN;
        }

        // No code to go on, so the status is all there is. 401 and 403 without a code
        // are the only evidence this plugin ever gets that the site's own account was
        // turned away - and the wording for it is hedged, because that same status has
        // been seen carrying other meanings.
        if ($this->httpcode === 401 || $this->httpcode === 403) {
            return self::CATEGORY_ACCOUNT;
        }

        if ($this->httpcode >= 500) {
            return self::CATEGORY_SERVICE;
        }

        return self::CATEGORY_UNKNOWN;
    }

    /**
     * Whether this failure may be charged to the signer's five attempts.
     *
     * Only two kinds are. A wrong passphrase is the thing the budget exists to limit.
     * An unknown refusal is charged because it cannot be ruled out as a wrong passphrase,
     * and a budget that unknown answers slipped past would be no budget at all.
     *
     * Everything else is somebody else's fault: a sick service, a refused site account,
     * or a refusal this plugin recognises as not being about the passphrase. Charging
     * those would lock an official out of their own queue for the length of an outage,
     * or over a registration only an administrator can fix.
     *
     * @return bool
     */
    public function costs_an_attempt(): bool {
        $category = $this->get_category();

        return $category === self::CATEGORY_WRONG_PASSPHRASE || $category === self::CATEGORY_UNKNOWN;
    }

    /**
     * Whether the official may be told, in so many words, that their passphrase is wrong.
     *
     * @return bool false whenever the service did not actually say so
     */
    public function blames_the_passphrase(): bool {
        return $this->get_category() === self::CATEGORY_WRONG_PASSPHRASE;
    }

    /**
     * The message to put in front of the person who triggered this.
     *
     * Built from the category and never from the body. Carries the codes, because an
     * official reading "something went wrong" has nothing to tell an administrator, and
     * the two numbers are exactly what an administrator needs to look it up.
     *
     * @return string
     */
    public function get_message(): string {
        $key = [
            self::CATEGORY_WRONG_PASSPHRASE => 'apifailwrongpassphrase',
            self::CATEGORY_REFUSED => 'apifailrefused',
            self::CATEGORY_SERVICE => 'apifailservice',
            self::CATEGORY_ACCOUNT => 'apifailaccount',
            self::CATEGORY_UNKNOWN => 'apifailunknown',
        ][$this->get_category()];

        return get_string($key, 'customcertelement_tte', $this->describe_codes());
    }

    /**
     * The codes, as a short string for an administrator to quote.
     *
     * @return string
     */
    public function describe_codes(): string {
        $parts = ['HTTP ' . $this->httpcode];
        if ($this->apicode !== null) {
            $parts[] = 'kode ' . $this->apicode;
        }

        return implode(', ', $parts);
    }

    /**
     * The form this failure is stored in, short enough for the columns that hold it.
     *
     * @return string
     */
    public function to_stored_reason(): string {
        return $this->get_category() . ':' . $this->describe_codes();
    }
}
