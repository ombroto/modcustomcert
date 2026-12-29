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
 * Tests for signing one certificate and then forgetting the passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

require_once(__DIR__ . '/fixtures/capturing_signing_session.php');
require_once(__DIR__ . '/fixtures/lockless_signing_session.php');

/**
 * Tests for signing one certificate and then forgetting the passphrase.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_session
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signing_session_test extends advanced_testcase {

    /** @var string the passphrase these tests type; it must never land anywhere. */
    const PASSPHRASE = 'RAHASIA123';

    /**
     * Builds an issued certificate whose template carries one TTE element per signer.
     *
     * @param int $signers how many officials sign in the chain
     * @return stdClass template, context, issueid, learnerid, elementids and officials
     */
    protected function build_issued_certificate(int $signers = 2): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        capturing_signing_session::reset();

        $course = $this->getDataGenerator()->create_course();
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($customcert->cmid);
        $record = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $record->id,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $elementids = [];
        $officials = [];
        for ($sequence = 1; $sequence <= $signers; $sequence++) {
            $elementid = (int) $DB->insert_record('customcert_elements', (object) [
                'pageid' => $pageid,
                'name' => 'TTE ' . $sequence,
                'element' => 'tte',
                'data' => json_encode(['nik' => '317500000000000' . $sequence, 'tampilan' => 'visible', 'height' => 30]),
                'font' => null,
                'fontsize' => null,
                'colour' => null,
                'posx' => 0,
                'posy' => 0,
                'width' => 30,
                'refpoint' => 0,
                'alignment' => 'L',
                'sequence' => $sequence,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);

            $official = $this->getDataGenerator()->create_user();
            signer_store::ensure_row($elementid);
            signer_store::set_signer_user($elementid, (int) $official->id);
            signer_store::mark_verified((int) signer_store::get_by_element($elementid)->id);

            $elementids[] = $elementid;
            $officials[] = (int) $official->id;
        }

        $issueid = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $customcert->id,
            'userid' => $learner->id,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        return (object) [
            'template' => new \mod_customcert\template($record),
            'context' => $context,
            'customcertid' => (int) $customcert->id,
            'courseid' => (int) $course->id,
            'issueid' => $issueid,
            'learnerid' => (int) $learner->id,
            'elementids' => $elementids,
            'officials' => $officials,
        ];
    }

    /**
     * Notes a signature as already landed, without going near the service.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @param int $position the chain position that signed, counting from zero
     */
    protected function record_signed(stdClass $fixture, int $position): void {
        global $DB;

        $elementid = $fixture->elementids[$position];
        $element = new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
        signature_log::record_signed($fixture->issueid, $element, $position + 1, 'DOCOLD' . $elementid);
    }

    /**
     * The first official signs a freshly rendered document, not anything that was stored.
     */
    public function test_the_first_signer_signs_a_freshly_rendered_document(): void {
        $fixture = $this->build_issued_certificate();

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertCount(1, capturing_signing_session::$calls);
        $this->assertStringStartsWith('%PDF', capturing_signing_session::$calls[0]['content']);
    }

    /**
     * Counts the watermark banners stamped into a rendered document.
     *
     * The banner is the only filled rectangle sitting on a page's bottom edge, and it is
     * what watermark::apply() draws on every page; the page streams are deflated, so they
     * are inflated here before being read. Looking for the banner text instead would not
     * work: TCPDF subsets its fonts, so the words are glyph codes by the time they are in
     * the file.
     *
     * @param string $pdfbytes a rendered PDF
     * @return int how many banners it carries
     */
    protected function banner_count(string $pdfbytes): int {
        $count = 0;
        preg_match_all('/stream\r?\n(.*?)endstream/s', $pdfbytes, $matches);
        foreach ($matches[1] as $stream) {
            $plain = @gzuncompress(rtrim($stream, "\r\n"));
            $count += preg_match_all('/^0\.000000 ([\d.]+) ([\d.]+) -\1 re f\b/m',
                $plain === false ? $stream : $plain);
        }

        return $count;
    }

    /**
     * What the first official signs carries no PREVIEW watermark.
     *
     * The worst outcome available on this branch: a certificate signed with "BELUM
     * DITANDATANGANI SECARA ELEKTRONIK" stamped across it, legally valid and permanently
     * marked invalid. The learner's copy of the same unsigned certificate is the control -
     * it must carry the banner that the signing copy must not.
     */
    public function test_the_document_sent_for_signing_is_not_watermarked(): void {
        $fixture = $this->build_issued_certificate();

        capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
        $learnercopy = $fixture->template->generate_pdf(false, $fixture->learnerid, true);

        $this->assertGreaterThan(0, $this->banner_count($learnercopy));
        $this->assertSame(0, $this->banner_count(capturing_signing_session::$calls[0]['content']));
    }

    /**
     * The second official signs the document the first one produced.
     */
    public function test_the_second_signer_signs_the_stored_partial_document(): void {
        $fixture = $this->build_issued_certificate();
        $this->record_signed($fixture, 0);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'PARTIAL-FROM-SIGNER-ONE');

        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertSame('PARTIAL-FROM-SIGNER-ONE', capturing_signing_session::$calls[0]['content']);
    }

    /**
     * A later official with nothing stored to sign is refused rather than re-rendering.
     */
    public function test_a_later_signer_without_a_stored_document_is_refused(): void {
        $fixture = $this->build_issued_certificate();
        $this->record_signed($fixture, 0);

        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame('nopartialdocument', $result->reason);
        $this->assertSame([], capturing_signing_session::$calls);
    }

    /**
     * A half-signed document is kept, so the next official has something to sign.
     */
    public function test_a_partial_result_is_stored_so_the_next_signer_can_find_it(): void {
        $fixture = $this->build_issued_certificate();

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $stored = signed_store::get($fixture->context, $fixture->issueid);
        $this->assertNotNull($stored);
        $this->assertSame('SIGNED[' . capturing_signing_session::$calls[0]['content'] . ']', $stored->get_content());
        $this->assertFalse($result->complete);
        $this->assertFalse(signing_progress::is_complete($fixture->template->get_id(), $fixture->issueid));
    }

    /**
     * The last signature in the chain finishes the certificate.
     */
    public function test_completing_the_chain_reports_complete(): void {
        $fixture = $this->build_issued_certificate();
        $this->record_signed($fixture, 0);
        signed_store::store($fixture->context, $fixture->issueid, 'cert.pdf', 'PARTIAL-FROM-SIGNER-ONE');

        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertTrue($result->signed);
        $this->assertTrue($result->complete);
        $this->assertTrue(signing_progress::is_complete($fixture->template->get_id(), $fixture->issueid));
    }

    /**
     * An account the element is not bound to cannot spend a signing operation.
     */
    public function test_an_account_the_element_is_not_bound_to_cannot_sign(): void {
        $fixture = $this->build_issued_certificate();
        $stranger = $this->getDataGenerator()->create_user();

        $result = capturing_signing_session::sign_one((int) $stranger->id, $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame('signernotbound', $result->reason);
        $this->assertSame([], capturing_signing_session::$calls);
    }

    /**
     * An official out of turn is refused, because signatures stack.
     */
    public function test_an_official_whose_turn_has_not_come_is_refused(): void {
        $fixture = $this->build_issued_certificate();

        $result = capturing_signing_session::sign_one($fixture->officials[1], $fixture->issueid,
            $fixture->elementids[1], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame('predecessorunsigned', $result->reason);
        $this->assertSame([], capturing_signing_session::$calls);
    }

    /**
     * An official who never had a passphrase accepted cannot reach the service.
     *
     * get_signer_info() no longer checks anything about the signer's state, so this is
     * the only thing standing between an unverified official and a real signing
     * operation spent on a passphrase the service has never seen.
     */
    public function test_an_official_who_never_verified_a_passphrase_cannot_sign(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();
        $row = signer_store::get_by_element($fixture->elementids[0]);
        $DB->set_field(signer_store::TABLE, 'status', signer_store::STATUS_PENDING, ['id' => $row->id]);

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame('signernotverified', $result->reason);
        $this->assertSame([], capturing_signing_session::$calls);
    }

    /**
     * A service failure is recorded as a code, and the passphrase is nowhere.
     */
    public function test_a_service_failure_records_a_code_and_not_the_passphrase(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();
        capturing_signing_session::$throw = new \moodle_exception('signfailed', 'customcertelement_tte');

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame('signfailed', $result->reason);

        $rows = $DB->get_records(signature_log::TABLE, ['issueid' => $fixture->issueid]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame(signature_log::STATUS_FAILED, $row->status);
        $this->assertSame('signfailed', $row->reason);

        foreach ([signature_log::TABLE, signer_store::TABLE] as $table) {
            foreach ($DB->get_records($table) as $record) {
                foreach ((array) $record as $value) {
                    $this->assertStringNotContainsString(self::PASSPHRASE, (string) $value);
                }
            }
        }
    }

    /**
     * Signing the same element twice is refused, so two tabs cannot spend two operations.
     */
    public function test_signing_the_same_element_twice_is_refused(): void {
        $fixture = $this->build_issued_certificate();

        $first = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
        $second = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue($first->signed);
        $this->assertFalse($second->signed);
        $this->assertSame('alreadysigned', $second->reason);
        $this->assertCount(1, capturing_signing_session::$calls);
    }

    /**
     * A certificate already being signed by another request is refused, not signed again.
     *
     * Two requests that both got past the re-check would both call the service, and the
     * second would stack its signature onto the document it read before the first stored
     * its result - dropping a signature from a legally signed certificate with both rows
     * saying signed. The lock is what makes that impossible; this is what the plugin does
     * when it cannot have it.
     */
    public function test_a_certificate_already_being_signed_is_refused(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();

        $result = lockless_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertFalse($result->complete);
        // Its own code, not alreadysigned: the request holding the lock can still fail, and
        // this is the one answer of the set that means try again rather than stop.
        $this->assertSame('signinginprogress', $result->reason);
        $this->assertSame([], capturing_signing_session::$calls);
        $this->assertNull(signed_store::get($fixture->context, $fixture->issueid));
        $this->assertSame(0, $DB->count_records(signature_log::TABLE, ['issueid' => $fixture->issueid]));
    }

    /**
     * The refusal to sign without the lock has a string in every language pack.
     */
    public function test_the_in_progress_refusal_can_be_shown_to_the_official(): void {
        $this->resetAfterTest();

        $this->assertNotEmpty(get_string('reason_' . signing_session::REASON_SIGNING_IN_PROGRESS,
            'customcertelement_tte'));
    }

    /**
     * The lock is taken per certificate and element, and released however the request ends.
     */
    public function test_the_lock_is_taken_per_certificate_and_always_released(): void {
        $fixture = $this->build_issued_certificate();
        counting_lock_signing_session::reset_locks();

        counting_lock_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertSame(1, counting_lock_signing_session::$taken);
        $this->assertSame(1, counting_lock_signing_session::$released);
        $this->assertSame([$fixture->issueid . '_' . $fixture->elementids[0]],
            counting_lock_signing_session::$keys);
    }

    /**
     * A failed signature releases the lock too, so the official can try again at once.
     */
    public function test_the_lock_is_released_after_a_failure(): void {
        $fixture = $this->build_issued_certificate();
        counting_lock_signing_session::reset_locks();
        counting_lock_signing_session::$throw = new \moodle_exception('signfailed', 'customcertelement_tte');

        $result = counting_lock_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($result->signed);
        $this->assertSame(1, counting_lock_signing_session::$taken);
        $this->assertSame(1, counting_lock_signing_session::$released);
    }

    /**
     * The passphrase travels to the service and goes no further.
     */
    public function test_the_passphrase_reaches_the_service_and_no_store(): void {
        global $DB;

        $fixture = $this->build_issued_certificate();

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertSame(self::PASSPHRASE, capturing_signing_session::$calls[0]['signerinfo']['passphrase']);
        $this->assertSame([], array_filter((array) $result,
            fn($value) => is_string($value) && str_contains($value, self::PASSPHRASE)));
        $this->assertStringNotContainsString(self::PASSPHRASE,
            signed_store::get($fixture->context, $fixture->issueid)->get_content());
        $this->assertSame(0, $DB->count_records_select(signer_store::TABLE, $DB->sql_like('token', ':p'),
            ['p' => '%' . self::PASSPHRASE . '%']));
    }
    /**
     * Issues the same certificate to one more learner, so a run has more than one to sign.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @return int the new customcert_issues id
     */
    protected function issue_to_another_learner(stdClass $fixture): int {
        global $DB;

        $learner = $this->getDataGenerator()->create_and_enrol(
            get_course($fixture->courseid), 'student');

        return (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $fixture->customcertid,
            'userid' => $learner->id,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);
    }

    /**
     * A signature clears the failures counted before it, so one bad patch cannot stop a queue.
     *
     * Driven through the real sign_one(), because the reset being correct in the limiter
     * and never called from the signing path is the way this would quietly not work.
     */
    public function test_a_signature_clears_the_failures_counted_before_it(): void {
        $fixture = $this->build_issued_certificate(1);
        $second = $this->issue_to_another_learner($fixture);

        // One certificate the service fails on.
        capturing_signing_session::$throw = new \moodle_exception('signservicefailed',
            'customcertelement_tte');
        $failure = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertFalse($failure->signed);
        $this->assertSame('signservicefailed', $failure->reason);
        $this->assertSame(1, (int) \cache::make('customcertelement_tte', 'signfailurerate')
            ->get((string) $fixture->elementids[0]));

        // And the next one it signs.
        capturing_signing_session::$throw = null;
        $success = capturing_signing_session::sign_one($fixture->officials[0], $second,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue($success->signed);
        $this->assertSame(0, (int) \cache::make('customcertelement_tte', 'signfailurerate')
            ->get((string) $fixture->elementids[0]));
        $this->assertFalse(rate_limiter::sign_failures_exhausted($fixture->elementids[0]));
    }

    /**
     * A failure that reaches the service is still counted, so the ceiling has not been lost.
     */
    public function test_a_failure_is_still_counted_against_the_hourly_ceiling(): void {
        $fixture = $this->build_issued_certificate(1);

        capturing_signing_session::$throw = new \moodle_exception('signservicefailed',
            'customcertelement_tte');

        // Filled to one short of the ceiling by hand, so the test spends one real attempt
        // rather than ten: what is being checked is that the attempt still counts.
        $cache = \cache::make('customcertelement_tte', 'signfailurerate');
        $cache->set((string) $fixture->elementids[0], rate_limiter::SIGN_FAILURES_PER_HOUR - 1);

        capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);

        $this->assertTrue(rate_limiter::sign_failures_exhausted($fixture->elementids[0]));

        $refused = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], self::PASSPHRASE);
        $this->assertSame(signing_session::REASON_TOO_MANY_FAILURES, $refused->reason);
    }

    /**
     * Every code sign_one() can hand back has a sentence waiting for it in the loop's config.
     *
     * The failure this catches is the one that shipped: the config built its messages from
     * the REASON_ constants only, so a signature that failed at the service came back as a
     * code with no message, and the browser printed the code. An official was shown the
     * word "signrefusedunknown" in English, in the middle of an Indonesian page, as the
     * only account of why their certificate was not signed.
     */
    public function test_every_reason_sign_one_can_return_has_a_message(): void {
        $fixture = $this->build_issued_certificate(1);
        $items = signing_queue::items_for_user($fixture->officials[0]);
        $config = signing_loop::config($items);

        $codes = array_merge([
            signing_session::REASON_NOT_BOUND,
            signing_session::REASON_ALREADY_SIGNED,
            signing_session::REASON_PREDECESSOR_UNSIGNED,
            signing_session::REASON_NOT_VERIFIED,
            signing_session::REASON_NO_PARTIAL,
            signing_session::REASON_NOT_SIGNABLE,
            signing_session::REASON_SIGNING_IN_PROGRESS,
            signing_session::REASON_TOO_MANY_FAILURES,
        ], signing_session::FAILURE_REASONS);

        foreach ($codes as $code) {
            $this->assertArrayHasKey($code, $config['reasons'], $code . ' has no message');
            $message = $config['reasons'][$code];
            $this->assertNotEmpty($message);
            $this->assertStringNotContainsString('[[', $message, $code . ' has no string behind it');

            // Not the server-side strings: those carry a {$a} of API detail, which is for
            // an administrator reading a log. Unfilled here it would reach the official as
            // the literal characters.
            $this->assertStringNotContainsString('{$a', $message, $code . ' still carries a placeholder');
            $this->assertNotSame($code, $message, $code . ' is being shown as its own code');
        }

        // And something to say when the code is one this list has never heard of.
        $this->assertNotEmpty($config['strings']['reasonunknown']);
        $this->assertStringNotContainsString('{$a', $config['strings']['reasonunknown']);
    }

    /**
     * The loop is told which failures it may try again, and which it must not.
     *
     * Repeating a refusal that was about the passphrase would be guessing at one, which is
     * the thing the attempts budget exists to stop; repeating this plugin's own hourly
     * ceiling would be walking straight back into it.
     */
    public function test_the_loop_is_told_which_failures_may_be_tried_again(): void {
        $fixture = $this->build_issued_certificate(1);
        $items = signing_queue::items_for_user($fixture->officials[0]);
        $config = signing_loop::config($items);

        $this->assertSame(['signservicefailed', 'signrefusedunknown', 'signtransportfailed'],
            $config['retryablereasons']);

        foreach (['passphraserejected', 'signauthfailed', signing_session::REASON_TOO_MANY_FAILURES]
                as $code) {
            $this->assertNotContains($code, $config['retryablereasons'],
                $code . ' must never be retried on its own');
        }

        // Everything retryable still has to be a code the server can actually return.
        foreach ($config['retryablereasons'] as $code) {
            $this->assertContains($code, signing_session::FAILURE_REASONS);
        }
    }

}
