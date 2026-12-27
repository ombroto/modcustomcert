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
 * Tests for who may open a TTE passphrase link.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

require_once(__DIR__ . '/fixtures/answering_signing_request.php');

/**
 * Tests for who may open a TTE passphrase link.
 *
 * passphrase.php and preview.php are both scripts rather than classes, so what is
 * exercised here is the decision both of them ask for - signer_store::user_may_open()
 * - plus a structural check that neither script can be reached without a login.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_access_test extends advanced_testcase {

    /**
     * The official the link was issued to may open it.
     */
    public function test_the_named_signer_may_open_the_link(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        signer_store::ensure_row(42);
        signer_store::set_signer_user(42, (int) $user->id);

        $record = signer_store::get_by_element(42);

        $this->assertTrue(signer_store::user_may_open($record, (int) $user->id));
    }

    /**
     * Anyone else is turned away, however valid the token in their hands is.
     */
    public function test_another_account_may_not_open_the_link(): void {
        $this->resetAfterTest();

        $signer = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        signer_store::ensure_row(42);
        signer_store::set_signer_user(42, (int) $signer->id);

        $record = signer_store::get_by_element(42);

        $this->assertTrue(signer_store::token_is_live($record), 'the token is still good');
        $this->assertFalse(signer_store::user_may_open($record, (int) $other->id));
    }

    /**
     * A row from before accounts were required opens for nobody: no account is not any account.
     */
    public function test_a_row_with_no_account_opens_for_nobody(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        signer_store::ensure_row(42);

        $record = signer_store::get_by_element(42);

        $this->assertFalse(signer_store::has_signer_user($record));
        $this->assertFalse(signer_store::user_may_open($record, (int) $user->id));
    }

    /**
     * A row verified before accounts were required stays verified.
     *
     * This is the grandfathering rule: elements already relying on such a row must not
     * stop being signable, and nothing here asks for the account that row never had.
     */
    public function test_a_legacy_verified_row_still_signs(): void {
        global $DB;

        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::mark_verified($record->id);
        $DB->set_field(signer_store::TABLE, 'userid', null, ['id' => $record->id]);

        $after = signer_store::get_by_element(42);

        $this->assertFalse(signer_store::has_signer_user($after));
        $this->assertEquals(signer_store::STATUS_VERIFIED, $after->status);
    }

    /**
     * Being turned away costs the official nothing.
     *
     * The five tries exist for passphrases the signing service refused. If a wrong
     * account spent them, anyone holding a forwarded link could lock the official out
     * of their own link without ever knowing a passphrase.
     */
    public function test_a_refused_account_does_not_spend_an_attempt(): void {
        $this->resetAfterTest();

        $signer = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $row = signer_store::ensure_row(42);
        signer_store::set_signer_user(42, (int) $signer->id);

        $before = signer_store::attempts_left($row->id);
        $record = signer_store::get_by_element(42);
        signer_store::user_may_open($record, (int) $other->id);

        $this->assertEquals($before, signer_store::attempts_left($row->id));
        $this->assertEquals(signer_store::MAX_ATTEMPTS, signer_store::attempts_left($row->id));
        $this->assertTrue(signer_store::token_is_live(signer_store::get_by_element(42)));
    }

    /**
     * Binding an account reports what was there before, so a change can be logged.
     */
    public function test_setting_the_account_reports_the_previous_one(): void {
        $this->resetAfterTest();

        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();

        $this->assertNull(signer_store::set_signer_user(42, (int) $first->id));
        $this->assertEquals((int) $first->id, signer_store::set_signer_user(42, (int) $second->id));
        $this->assertEquals((int) $second->id, signer_store::get_signer_userid(42));
    }

    /**
     * Builds the one element a token link names, bound to an official.
     *
     * Enough of a world for the verification to run against: the element row verify()
     * reads the NIK out of, the signer row, and the account bound to it.
     *
     * @param string $nik the NIK on the element
     * @return \stdClass elementid, official and the signer row
     */
    protected function build_bound_element(string $nik = '3175000000000001'): \stdClass {
        global $DB;

        $official = $this->getDataGenerator()->create_user();

        // A real template and page under the element, not the bare pageid => 1 this used
        // to carry. Production has no element without a page, and verify() now walks
        // element -> page -> template to find the context its log line belongs in: a
        // fixture with a dangling pageid tested a shape the site cannot be in.
        $templateid = (int) $DB->insert_record('customcert_templates', (object) [
            'name' => 'Template',
            'contextid' => \context_system::instance()->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $pageid = (int) $DB->insert_record('customcert_pages', (object) [
            'templateid' => $templateid,
            'width' => 297,
            'height' => 210,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $elementid = (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => 'TTE',
            'element' => 'tte',
            'data' => json_encode(['nik' => $nik, 'tampilan' => 'visible', 'height' => 30]),
            'posx' => 0,
            'posy' => 0,
            'width' => 30,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        signer_store::ensure_row($elementid);
        signer_store::set_signer_user($elementid, (int) $official->id);
        answering_signing_request::reset();

        return (object) [
            'elementid' => $elementid,
            'official' => (int) $official->id,
            'signer' => signer_store::get_by_element($elementid),
        ];
    }

    /**
     * A passphrase the service accepted is written nowhere on the signer row.
     *
     * The verification is the real one - the binding check, the rows it marks and what
     * it records are all signing_request's own; only the call to the service is answered
     * locally. So the passphrase really does pass through the code this asserts about,
     * which is what stops the assertion passing because nothing was ever typed.
     */
    public function test_a_verified_passphrase_is_not_written_anywhere(): void {
        global $DB;

        $this->resetAfterTest();

        $fixture = $this->build_bound_element();
        $secret = 'RAHASIA123';

        $answer = answering_signing_request::verify($fixture->official, $fixture->elementid, $secret);

        // The passphrase reached the thing that checks it, so the sweep below is
        // looking for something that was genuinely in this process's hands.
        $this->assertTrue($answer['verified']);
        $this->assertEquals($secret, answering_signing_request::$calls[0]['passphrase']);

        $reloaded = $DB->get_record(signer_store::TABLE, ['id' => $fixture->signer->id], '*', MUST_EXIST);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $reloaded->status);
        foreach ((array) $reloaded as $field => $value) {
            $this->assertStringNotContainsString($secret, (string) $value, $field);
        }
    }

    /**
     * The link still works after the passphrase has been accepted.
     *
     * It is now how the official reaches their signing queue, so killing it the moment
     * they first proved who they were would lock them out of the thing verifying was
     * for - and they must be able to come back tomorrow and type it again.
     */
    public function test_the_token_survives_verification(): void {
        $this->resetAfterTest();

        $fixture = $this->build_bound_element();
        $token = $fixture->signer->token;

        $this->assertTrue(answering_signing_request::verify($fixture->official,
            $fixture->elementid, 'RAHASIA123')['verified']);

        $reloaded = signer_store::get_by_element($fixture->elementid);
        $this->assertEquals($token, $reloaded->token);
        $this->assertTrue(signer_store::token_is_live($reloaded));
        $this->assertNotNull(signer_store::get_by_token($token));
    }

    /**
     * A spent budget stops the service being asked again, and costs nothing more.
     *
     * The cap exists to stop passphrase guessing, and until this guard it was enforced
     * on no path that spent it: attempts climbed past five and the service was asked
     * anyway, so the only person it stopped was the official who mistyped - their link
     * and their preview died while a session guessing passphrases ran unmetered.
     */
    public function test_a_spent_budget_refuses_before_the_service_is_asked(): void {
        global $DB;

        $this->resetAfterTest();

        $fixture = $this->build_bound_element();
        $DB->set_field(signer_store::TABLE, 'attempts', signer_store::MAX_ATTEMPTS,
            ['id' => $fixture->signer->id]);

        $answer = answering_signing_request::verify($fixture->official, $fixture->elementid, 'RAHASIA123');

        $this->assertFalse($answer['verified']);
        $this->assertEmpty(answering_signing_request::$calls, 'the service was not asked');

        // The same words a dead token gets on the page: between them the two entry
        // points must not say which kind of dead this link is.
        $this->assertEquals(get_string('passphraselinkinvalid', 'customcertelement_tte'),
            $answer['message']);

        // Nothing left to spend, so nothing more is spent.
        $this->assertEquals(signer_store::MAX_ATTEMPTS,
            (int) $DB->get_field(signer_store::TABLE, 'attempts', ['id' => $fixture->signer->id]));
    }

    /**
     * One try short of the cap still works.
     *
     * Without this the guard could be off by one in the direction nobody notices: a
     * budget that refuses the try it was meant to allow looks exactly like a budget
     * that works, until the official with four mistypes behind them cannot sign.
     */
    public function test_the_last_try_in_the_budget_is_allowed(): void {
        global $DB;

        $this->resetAfterTest();

        $fixture = $this->build_bound_element();
        $DB->set_field(signer_store::TABLE, 'attempts', signer_store::MAX_ATTEMPTS - 1,
            ['id' => $fixture->signer->id]);

        $answer = answering_signing_request::verify($fixture->official, $fixture->elementid, 'RAHASIA123');

        $this->assertTrue($answer['verified']);
        $this->assertCount(1, answering_signing_request::$calls);
    }

    /**
     * The page the token link leads to is the signing session, and it collects nothing.
     *
     * A structural check, because the page is a script: what it guards is that the
     * rework is not quietly undone by a later edit that puts a server-side verify branch
     * back. A page that read a posted passphrase would be a page whose response could
     * contain one.
     */
    public function test_the_token_page_never_handles_a_passphrase_itself(): void {
        $source = file_get_contents(__DIR__ . '/../passphrase.php');

        $this->assertStringContainsString('signing_loop::config', $source,
            'the token link must start the same browser loop sign.php does');
        $this->assertStringContainsString('transport_is_secure', $source,
            'and refuse to collect anything over plain http');
        $this->assertStringNotContainsString('verify_passphrase', $source,
            'the passphrase must not be checked by this page');
        $this->assertStringNotContainsString('$data->passphrase', $source,
            'nor read off a post');
        $this->assertStringNotContainsString('passphrase_form', $source,
            'the form that posted one to the server is gone');
    }

    /**
     * Neither page can be reached without logging in first.
     *
     * A structural check: both endpoints are plain scripts, so there is no object to
     * ask. What it guards against is the require_login() call being dropped during a
     * later edit, which would silently reopen both pages to anyone holding a link.
     */
    public function test_both_endpoints_require_a_login(): void {
        foreach (['passphrase.php', 'preview.php'] as $script) {
            $source = file_get_contents(__DIR__ . '/../' . $script);

            $this->assertStringContainsString('require_login()', $source,
                $script . ' must require a login');
            $this->assertStringContainsString('user_may_open', $source,
                $script . ' must check the signing account');
            $this->assertStringNotContainsString('@codingStandardsIgnoreLine', $source,
                $script . ' no longer has a reason to skip the login check');
        }
    }
}
