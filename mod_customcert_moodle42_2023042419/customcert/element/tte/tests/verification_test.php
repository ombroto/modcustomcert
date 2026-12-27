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
 * Tests that the verification page tells the truth about an unsigned certificate.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

/**
 * Tests that the verification page tells the truth about an unsigned certificate.
 *
 * Stock treats a code found in customcert_issues as proof and says "Verified". The row
 * exists from the day the certificate is issued, which on a TTE template is days or weeks
 * before anybody signs it, so the one endpoint whose whole purpose is attesting that a
 * document is genuine was vouching for documents that were not. Partly signed is the same
 * lie wearing better clothes: two officials into a chain of three, the stored PDF is
 * unmarked, perfectly real, and not valid.
 *
 * What these tests pin is the three-way answer. A certificate with no TTE element must
 * keep saying "Verified" exactly as before - most certificates on a site have none, and a
 * blanket warning would make the page useless.
 *
 * @package    customcertelement_tte
 * @covers     \mod_customcert\certificate::describe_tte_signature
 * @covers     \mod_customcert\output\verify_certificate_results
 * @covers     \mod_customcert\output\verify_certificate_result
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verification_test extends advanced_testcase {

    /**
     * Builds an issued certificate and signs as much of it as asked.
     *
     * @param int $signers how many TTE elements the template carries; zero builds an
     *                     ordinary certificate with no TTE element at all
     * @param int $signed how many of those officials have signed
     * @param bool $storedocument whether a signed PDF is in the file area. Normally this
     *                     follows $signed, but the two are deliberately separable: the rule
     *                     under test is that the signature rows decide and a stored file on
     *                     its own proves nothing.
     * @return stdClass the fields verify_certificate.php reads, plus the context
     */
    protected function build_issue(int $signers, int $signed, bool $storedocument = true): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($customcert->cmid);
        $template = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $template->id,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        // Every template carries one ordinary element, so that a template with no TTE
        // element is still a real certificate rather than an empty one.
        $this->add_element($pageid, 'text', 0, json_encode(['text' => 'Sertifikat']));

        $elements = [];
        for ($sequence = 1; $sequence <= $signers; $sequence++) {
            $elements[] = $this->add_element($pageid, 'tte', $sequence,
                json_encode(['nik' => '317500000000000' . $sequence, 'tampilan' => 'visible', 'height' => 30]));
        }

        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $code = \mod_customcert\certificate::generate_code();
        $issueid = (int) $DB->insert_record('customcert_issues', (object) [
            'userid' => $learner->id,
            'customcertid' => $customcert->id,
            'code' => $code,
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        for ($i = 0; $i < $signed; $i++) {
            signature_log::record_signed($issueid, $elements[$i], $i + 1, 'DOC-' . ($i + 1), (int) $learner->id);
        }

        if ($storedocument && ($signed > 0 || $signers === 0)) {
            signed_store::store($context, $issueid, 'certificate.pdf', 'signed-pdf');
        }

        // The page's own SQL selects every name field fullname() wants; anything less makes
        // fullname() complain, and a fixture that produces a shape production never
        // produces is testing the wrong thing.
        $names = [];
        foreach (\core_user\fields::get_name_fields() as $field) {
            $names[$field] = $learner->$field ?? '';
        }

        return (object) array_merge($names, [
            'context' => $context,
            'courseid' => (int) $course->id,
            'coursefullname' => $course->fullname,
            'certificateid' => (int) $customcert->id,
            'certificatename' => $customcert->name,
            'templateid' => (int) $template->id,
            'templatecontextid' => (int) $context->id,
            'id' => $issueid,
            'code' => $code,
            'userid' => (int) $learner->id,
        ]);
    }

    /**
     * Adds one element to a page.
     *
     * @param int $pageid the page it goes on
     * @param string $type the element plugin name
     * @param int $sequence its place on the page
     * @param string $data the element's stored data
     * @return element the element, read back from the table
     */
    protected function add_element(int $pageid, string $type, int $sequence, string $data): element {
        global $DB;

        $id = $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => strtoupper($type),
            'element' => $type,
            'data' => $data,
            'width' => 30,
            'refpoint' => 0,
            'posx' => 0,
            'posy' => 0,
            'alignment' => 'L',
            'sequence' => $sequence,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        // Read back rather than reused: the table fills in font, fontsize and colour, and
        // \mod_customcert\element::__construct() reads all three off the object it is given.
        return new element($DB->get_record('customcert_elements', ['id' => $id], '*', MUST_EXIST));
    }

    /**
     * Runs the issue through what verify_certificate.php does with it.
     *
     * The page cannot be called from a test, so this is its two steps: ask what TTE makes
     * of the issue, then hand the answer to the renderable the page renders.
     *
     * @param stdClass $issue what build_issue() returned
     * @return stdClass the data the mustache template is given
     */
    protected function verify(stdClass $issue): stdClass {
        global $PAGE;

        $issue->tte = \mod_customcert\certificate::describe_tte_signature((int) $issue->templateid,
            (int) $issue->templatecontextid, (int) $issue->id, $issue->code);

        $result = new \mod_customcert\output\verify_certificate_results(
            (object) ['success' => true, 'issues' => [$issue->id => $issue]]);

        return $result->export_for_template($PAGE->get_renderer('mod_customcert'));
    }

    /**
     * A certificate with no TTE element verifies exactly as it always did.
     */
    public function test_a_certificate_without_tte_is_unchanged(): void {
        $issue = $this->build_issue(0, 0);

        $this->assertNull(\mod_customcert\certificate::describe_tte_signature((int) $issue->templateid,
            (int) $issue->templatecontextid, (int) $issue->id, $issue->code));

        $data = $this->verify($issue);

        $this->assertTrue($data->success);
        $this->assertFalse($data->pending);
        $this->assertSame(get_string('verified', 'customcert'), $data->message);
        $this->assertObjectNotHasAttribute('signedurl', $data->issues[0]);
    }

    /**
     * A TTE certificate nobody has signed is registered, not verified.
     */
    public function test_an_unsigned_certificate_is_not_verified(): void {
        $issue = $this->build_issue(2, 0);

        $data = $this->verify($issue);

        // The code is real and the certificate was issued, so the details are still shown.
        $this->assertTrue($data->success);
        $this->assertCount(1, $data->issues);

        $this->assertTrue($data->pending);
        $this->assertSame(get_string('verifynotsigned', 'customcertelement_tte'), $data->message);
        $this->assertNotSame(get_string('verified', 'customcert'), $data->message);
        $this->assertObjectNotHasAttribute('signedurl', $data->issues[0]);
    }

    /**
     * A chain that has started but not finished is not verified either.
     */
    public function test_a_partly_signed_certificate_is_not_verified(): void {
        $issue = $this->build_issue(3, 2);

        // The stored document is real and unmarked - two of three officials have signed it.
        // That is exactly the document this page must not vouch for.
        $this->assertNotNull(signed_store::get($issue->context, (int) $issue->id));

        $data = $this->verify($issue);

        $this->assertTrue($data->pending);
        $this->assertSame(get_string('verifynotsigned', 'customcertelement_tte'), $data->message);
        $this->assertObjectNotHasAttribute('signedurl', $data->issues[0]);
    }

    /**
     * A fully signed certificate is verified, and links to the document.
     */
    public function test_a_fully_signed_certificate_is_verified_and_linked(): void {
        $issue = $this->build_issue(2, 2);

        $data = $this->verify($issue);

        $this->assertTrue($data->success);
        $this->assertFalse($data->pending);
        $this->assertSame(get_string('verified', 'customcert'), $data->message);

        $this->assertStringContainsString('/mod/customcert/element/tte/signed.php', $data->issues[0]->signedurl);
        $this->assertStringContainsString('code=' . $issue->code, $data->issues[0]->signedurl);
        $this->assertSame(get_string('verifysigneddocument', 'customcertelement_tte'),
            $data->issues[0]->signedlabel);
    }

    /**
     * Every signature logged, but no document kept, is still not verified.
     *
     * The two halves have to agree. A chain logged as complete with nothing in the file
     * area is a certificate whose document was lost, and there is nothing to link to.
     */
    public function test_a_complete_chain_with_no_document_is_not_verified(): void {
        $issue = $this->build_issue(2, 2, false);

        $this->assertNull(signed_store::get($issue->context, (int) $issue->id));

        $data = $this->verify($issue);

        $this->assertTrue($data->pending);
        $this->assertSame(get_string('verifynotsigned', 'customcertelement_tte'), $data->message);
    }

    /**
     * The warning does not depend on being logged in, because the page does not.
     *
     * verify_certificate.php serves guests whenever the activity allows anyone to verify,
     * and that is the reader this matters most for: somebody holding a printout who has no
     * account here at all.
     */
    public function test_a_guest_reader_is_told_the_same_thing(): void {
        $issue = $this->build_issue(2, 0);

        $this->setGuestUser();

        $data = $this->verify($issue);

        $this->assertTrue($data->pending);
        $this->assertSame(get_string('verifynotsigned', 'customcertelement_tte'), $data->message);
    }

    /**
     * An unknown code is answered, not redirected to a page that will refuse it.
     *
     * signed.php used to redirect an unmatched code to verify_certificate.php with no
     * contextid. That page then defaults to the system context, where it demands either the
     * site setting or the capability to verify any certificate - so somebody holding a
     * printout with a mistyped or revoked code was told "you do not have permission",
     * which is not what happened and says nothing about the document in their hand.
     *
     * Asserted on the source, because signed.php is a page and not a function. What is
     * checked is the block itself: that it answers, and that it does not hand the reader on.
     *
     * @covers ::signed.php
     */
    public function test_an_unknown_code_is_answered_rather_than_redirected(): void {
        $source = file_get_contents(__DIR__ . '/../signed.php');

        $start = strpos($source, 'if (!$issue) {');
        $this->assertNotFalse($start, 'signed.php must still handle a code it cannot find');

        $end = strpos($source, "\n}", $start);
        $block = substr($source, $start, $end - $start);

        $this->assertStringContainsString('signednotfound', $block,
            'the reader has to be told the certificate was not found');
        $this->assertStringNotContainsString('redirect(', $block,
            'and must not be sent to a page that will answer with a permission error');

        // The string itself has to exist in both languages, or the page renders a
        // bracketed placeholder at a member of the public.
        $this->assertStringNotContainsString('[[', get_string('signednotfound', 'customcertelement_tte'));
        foreach (['en', 'id'] as $language) {
            $string = [];
            include(__DIR__ . '/../lang/' . $language . '/customcertelement_tte.php');
            $this->assertArrayHasKey('signednotfound', $string, $language . ' is missing the string');
        }
    }

    /**
     * The rendered page says it, not just the data behind it.
     *
     * export_for_template() returning the right array proves nothing on its own: the
     * mustache has to read it. This renders both outcomes through the real renderer, which
     * is also the only thing here that would notice a broken template.
     */
    public function test_the_rendered_page_shows_the_warning_and_the_link(): void {
        global $PAGE;

        $renderer = $PAGE->get_renderer('mod_customcert');

        $unsigned = $this->build_issue(2, 0);
        $unsigned->tte = \mod_customcert\certificate::describe_tte_signature((int) $unsigned->templateid,
            (int) $unsigned->templatecontextid, (int) $unsigned->id, $unsigned->code);
        $html = $renderer->render(new \mod_customcert\output\verify_certificate_results(
            (object) ['success' => true, 'issues' => [$unsigned->id => $unsigned]]));

        $this->assertStringContainsString(get_string('verifynotsigned', 'customcertelement_tte'), $html);
        $this->assertStringNotContainsString(get_string('verified', 'customcert'), $html);
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringNotContainsString('/element/tte/signed.php', $html);

        $signed = $this->build_issue(2, 2);
        $signed->tte = \mod_customcert\certificate::describe_tte_signature((int) $signed->templateid,
            (int) $signed->templatecontextid, (int) $signed->id, $signed->code);
        $html = $renderer->render(new \mod_customcert\output\verify_certificate_results(
            (object) ['success' => true, 'issues' => [$signed->id => $signed]]));

        $this->assertStringContainsString(get_string('verified', 'customcert'), $html);
        $this->assertStringContainsString('alert-success', $html);
        $this->assertStringContainsString('/element/tte/signed.php', $html);
        $this->assertStringContainsString(get_string('verifysigneddocument', 'customcertelement_tte'), $html);
    }

    /**
     * One unfinished certificate among the matches withholds "Verified" from all of them.
     *
     * The code column is unique, so this is a corner the site is not expected to reach -
     * but the page answers for the whole list in one sentence, and the sentence has to be
     * true of every row in it.
     */
    public function test_one_unfinished_match_speaks_for_the_whole_answer(): void {
        $finished = $this->build_issue(1, 1);
        $unfinished = $this->build_issue(1, 0);

        global $PAGE;

        foreach ([$finished, $unfinished] as $issue) {
            $issue->tte = \mod_customcert\certificate::describe_tte_signature((int) $issue->templateid,
                (int) $issue->templatecontextid, (int) $issue->id, $issue->code);
        }

        $result = new \mod_customcert\output\verify_certificate_results((object) [
            'success' => true,
            'issues' => [$finished->id => $finished, $unfinished->id => $unfinished],
        ]);
        $data = $result->export_for_template($PAGE->get_renderer('mod_customcert'));

        $this->assertTrue($data->pending);
        $this->assertSame(get_string('verifynotsigned', 'customcertelement_tte'), $data->message);
    }
}
