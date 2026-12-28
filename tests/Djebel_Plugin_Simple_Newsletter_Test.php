<?php

use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Simple_Newsletter_Test extends TestCase
{
    private $list_file = '';
    private $mailer_state = '';
    private $mail_params = [];

    /**
     * Pins that the same form comes out identical on every visit, so a browser can reuse its copy of
     * the page, and that two forms with other texts still have their own ids.
     */
    public function testRenderNewsletterFormIsTheSameOnEveryVisit()
    {
        $params = [ 'title' => 'Новини', 'cta_text' => 'Запишете се', ];
        $first_html = $this->renderForm($params);
        $second_html = $this->renderForm($params);

        $this->assertStringContainsString('Новини', $first_html);
        $this->assertSame($first_html, $second_html);

        $bare_html = $this->renderForm();
        $bare_html_again = $this->renderForm();

        $this->assertSame($bare_html, $bare_html_again);

        $first_id = $this->getFormId($first_html);
        $bare_id = $this->getFormId($bare_html);

        $this->assertNotSame($first_id, $bare_id);
        $this->assertStringContainsString("var wrapperId = '{$first_id}'", $first_html);
    }

    /**
     * A site behind a proxy says who the visitor is through this filter.
     */
    public function filterUserIp($user_ip)
    {
        $user_ip = '203.0.113.7';

        return $user_ip;
    }

    /**
     * Pins that a subscription is stored with the visitor's address as the site knows it, not with
     * that of a proxy in front of it.
     */
    public function testSaveUnconfirmedStoresTheVisitorsAddress()
    {
        $file_params = [ 'prefix' => 'djebel_newsletter_test', 'ext' => 'csv', ];
        $this->list_file = Dj_App_File_Util::generateTempFile($file_params);
        $newsletter_obj = Djebel_Plugin_Simple_Newsletter::getInstance();

        Dj_App_Hooks::addFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterListFile']);
        Dj_App_Hooks::addFilter('app.core.request.user_ip', [$this, 'filterUserIp']);

        try {
            $save_params = [ 'email' => 'ana@example.com', ];
            $save_res_obj = $newsletter_obj->saveUnconfirmed($save_params);
            $read_res_obj = Dj_App_File_Util::read($this->list_file);
        } finally {
            $is_file_removed = Dj_App_Hooks::removeFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterListFile']);
            $is_ip_removed = Dj_App_Hooks::removeFilter('app.core.request.user_ip', [$this, 'filterUserIp']);
            $delete_res_obj = Dj_App_File_Util::delete($this->list_file);
        }

        $this->assertTrue($is_file_removed, 'the file listener came off');
        $this->assertTrue($is_ip_removed, 'the address listener came off');
        $this->assertTrue($delete_res_obj->isSuccess(), 'the test file is removed');
        $this->assertTrue($save_res_obj->isSuccess(), 'the subscription is stored');
        $this->assertStringContainsString('ana@example.com', $read_res_obj->output);
        $this->assertStringContainsString('203.0.113.7', $read_res_obj->output);
    }

    /**
     * Where a test's subscriber rows go, confirmed or not, so no test writes a site's own list.
     */
    public function filterListFile($file)
    {
        $file = $this->list_file;

        return $file;
    }

    /**
     * Pins that a visitor whose code was not emailed is told so, with a ref that leads to the reason
     * in the log, and never reads the reason itself.
     */
    public function testJoinSaysWhenTheEmailFailed()
    {
        $this->mailer_state = 'failed';
        $answer = $this->postForm();

        $this->assertJoinFailed($answer, '550 the test server refused it');
    }

    /**
     * Pins that a site with no mailer does not send its visitors to an inbox nothing went to.
     */
    public function testJoinSaysWhenThereIsNoMailer()
    {
        $this->mailer_state = 'none';
        $answer = $this->postForm();

        $this->assertJoinFailed($answer, 'No mailer answered');
    }

    /**
     * Pins that a mailer that breaks still leaves the page a JSON answer it can show.
     */
    public function testJoinAnswersWhenTheMailerBreaks()
    {
        $this->mailer_state = 'broken';
        $answer = $this->postForm();

        $this->assertJoinFailed($answer, 'the test mailer broke');
    }

    /**
     * Pins that the visitor is asked for the code once it was emailed.
     */
    public function testJoinAsksForTheCodeOnceItWasSent()
    {
        $this->mailer_state = 'sent';
        $answer = $this->postForm();

        $this->assertTrue($answer['json']['status']);
        $this->assertSame('Check your email and enter the verification code below.', $answer['json']['msg']);
        $this->assertSame('ana@example.com', $this->mail_params['to']);
        $this->assertStringContainsString('Your verification code is: ', $this->mail_params['body']);
    }

    /**
     * Pins the 8 digit code the email carries, in two groups of 4 that the code field takes as they
     * are; a 4 digit one could be guessed in a few thousand tries.
     */
    public function testJoinMailsAnEightDigitCode()
    {
        $this->mailer_state = 'sent';
        $answer = $this->postForm();

        $this->assertTrue($answer['json']['status'], $answer['json']['msg']);

        // The code line of the email, e.g. "Your verification code is: 1234 5678"
        $is_matched = preg_match('/^Your verification code is: (\d{4} \d{4})$/m', $this->mail_params['body'], $matches);

        $this->assertSame(1, $is_matched, $this->mail_params['body']);

        $html = $this->renderForm();

        $this->assertStringContainsString('maxlength="20"', $html, 'the code field takes the code with its space');
    }

    /**
     * Pins that guessing stops: after 5 wrong codes for an address the next post is refused, the
     * right code too and whatever the case of the address, with a message that says why and what to
     * do, while another address is checked as usual.
     */
    public function testVerifyRefusesAnAddressAfterFiveWrongCodes()
    {
        // The counts live in the cache, so a run starts and ends without any
        $cache_params = [ 'plugin' => 'djebel-simple-newsletter', ];
        $is_cache_cleared = Dj_App_Cache::removeAll($cache_params);

        $this->assertTrue($is_cache_cleared, 'the code tries of an earlier run are gone');

        $this->mailer_state = 'sent';
        $lena_join = $this->postForm([ 'djebel_plugin_simple_newsletter_email' => 'lena@example.com', ]);
        $lena_code = $this->getMailedCode();

        $mira_join = $this->postForm([ 'djebel_plugin_simple_newsletter_email' => 'mira@example.com', ]);
        $mira_code = $this->getMailedCode();

        $this->assertTrue($lena_join['json']['status'], $lena_join['json']['msg']);
        $this->assertTrue($mira_join['json']['status'], $mira_join['json']['msg']);

        // The right code with its last digit changed is a wrong one for sure
        $last_digit = (int) substr($lena_code, -1);
        $wrong_digit = ($last_digit + 1) % 10;
        $wrong_code = substr($lena_code, 0, -1) . $wrong_digit;

        $wrong_fields = [
            'djebel_plugin_simple_newsletter_action' => 'verify',
            'djebel_plugin_simple_newsletter_email' => 'lena@example.com',
            'djebel_plugin_simple_newsletter_code' => $wrong_code,
        ];

        $max_tries = Djebel_Plugin_Simple_Newsletter::VERIFY_MAX_TRIES;

        for ($try_num = 1; $try_num <= $max_tries; $try_num++) {
            $wrong_answer = $this->postForm($wrong_fields);

            $this->assertFalse($wrong_answer['json']['status'], "try $try_num");
            $this->assertSame('Invalid or expired code. Please try again.', $wrong_answer['json']['msg'], "try $try_num");
        }

        $right_fields = $wrong_fields;
        $right_fields['djebel_plugin_simple_newsletter_code'] = $lena_code;
        $locked_answer = $this->postForm($right_fields);

        $right_fields['djebel_plugin_simple_newsletter_email'] = 'LENA@Example.com';
        $locked_case_answer = $this->postForm($right_fields);

        $mira_fields = [
            'djebel_plugin_simple_newsletter_action' => 'verify',
            'djebel_plugin_simple_newsletter_email' => 'mira@example.com',
            'djebel_plugin_simple_newsletter_code' => $mira_code,
        ];

        $mira_answer = $this->postForm($mira_fields);

        $is_cache_cleared_after = Dj_App_Cache::removeAll($cache_params);

        $this->assertTrue($is_cache_cleared_after, 'the code tries of this run are gone');

        foreach ([ $locked_answer, $locked_case_answer, ] as $answer) {
            $this->assertFalse($answer['json']['status'], 'the right code is refused once the address is locked');
            $this->assertStringContainsString('Too many wrong codes were entered for this email address', $answer['json']['msg']);
            $this->assertStringContainsString('Please wait 60 minutes', $answer['json']['msg']);
            $this->assertStringContainsString("(ref: {$answer['req_id']})", $answer['json']['msg']);
            $this->assertStringContainsString('Too many code tries', $answer['log'], 'the ref leads to a log line');
            $this->assertStringNotContainsString('lena@example.com', $answer['unconfirmed'], 'nothing is written for the locked address');
        }

        $this->assertTrue($mira_answer['json']['status'], $mira_answer['json']['msg']);
        $this->assertSame('Done', $mira_answer['json']['msg']);
        $this->assertStringContainsString('mira@example.com', $mira_answer['unconfirmed'], 'the other address is subscribed');
    }

    /**
     * Pins that a bot reads success and costs no email, even while mail is down.
     */
    public function testJoinGivesABotItsFakeSuccess()
    {
        $this->mailer_state = 'failed';
        $answer = $this->postForm([ 'djebel_plugin_simple_newsletter_phone' => '555', ]);

        $this->assertTrue($answer['json']['status']);
        $this->assertSame('Done', $answer['json']['msg']);
        $this->assertEmpty($this->mail_params, 'the mailer was not asked');
        $this->assertStringNotContainsString('ana@example.com', $answer['unconfirmed']);
    }

    /**
     * Pins that a list that can't be written costs the visitor nothing, and that the log says so.
     */
    public function testJoinGoesOnWhenTheUnconfirmedListCantBeWritten()
    {
        $this->mailer_state = 'sent';

        // A folder can't be made under a file
        $answer = $this->postForm([], __FILE__ . '/unconfirmed.csv');

        $this->assertTrue($answer['json']['status']);
        $this->assertStringContainsString('Failed to create directory', $answer['log']);
    }

    /**
     * The mailer of a test, in the state the test names. It listens after a real one.
     */
    public function filterSendEmail($result, $params = [])
    {
        $this->mail_params = $params;

        if ($this->mailer_state == 'none') {
            return '';
        }

        if ($this->mailer_state == 'broken') {
            throw new Error('the test mailer broke');
        }

        $is_sent = $this->mailer_state == 'sent';

        $res_obj = new Dj_App_Result();
        $res_obj->status($is_sent);
        $res_obj->msg = $is_sent ? '' : '550 the test server refused it';

        return $res_obj;
    }

    /**
     * An answer ends the request, which would end the test run with it.
     */
    public function interceptAppExit($ctx = [])
    {
        throw new Dj_App_Exception('app_exit_intercepted');
    }

    /**
     * Posts the form the way its page does: a join of ana@example.com, unless $extra_fields names
     * another address or the verify action and its code.
     * @param array $extra_fields
     * @param string $list_file where subscriber rows go, confirmed or not; a temp file when left out
     * @return array json, req_id, log (this request's lines), unconfirmed (what the list holds)
     */
    private function postForm($extra_fields = [], $list_file = '')
    {
        $temp_file = '';

        if (empty($list_file)) {
            $file_params = [ 'prefix' => 'djebel_newsletter_test', 'ext' => 'csv', ];
            $temp_file = Dj_App_File_Util::generateTempFile($file_params);
            $list_file = $temp_file;
        }

        $this->list_file = $list_file;

        $fields = [
            'djebel_plugin_simple_newsletter_action' => 'join',
            'djebel_plugin_simple_newsletter_email' => 'ana@example.com',
        ];

        $fields = array_replace($fields, $extra_fields);

        $old_post = $_POST;
        $old_server = $_SERVER;
        $_POST = $fields;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $req_obj = Dj_App_Request::getInstance();

        foreach ($fields as $field => $val) {
            $req_obj->set($field, $val);
        }

        // An id of its own, so only this request's log lines are looked at
        $old_req_id = Dj_App_Util::reqId();
        $req_id = Dj_App_Util::generateHash(__METHOD__ . microtime(true));
        $req_id = Dj_App_Util::reqId($req_id);

        $request_res_obj = $req_obj->getResult();
        $old_request_status = $request_res_obj->isSuccess();

        Dj_App_Hooks::addFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterListFile']);
        Dj_App_Hooks::addFilter('app.plugin.simple_newsletter.file', [$this, 'filterListFile']);
        Dj_App_Hooks::addFilter('app.plugins.mailer.send_email', [$this, 'filterSendEmail'], 1000);
        Dj_App_Hooks::addAction('app.exit', [$this, 'interceptAppExit']);

        $exit_msg = '';
        ob_start();

        try {
            $newsletter_obj = Djebel_Plugin_Simple_Newsletter::getInstance();
            $newsletter_obj->handleAjax();
        } catch (Dj_App_Exception $e) {
            $exit_msg = $e->getMessage();
        } finally {
            $buff = ob_get_clean();
            $is_file_removed = Dj_App_Hooks::removeFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterListFile']);
            $is_confirmed_file_removed = Dj_App_Hooks::removeFilter('app.plugin.simple_newsletter.file', [$this, 'filterListFile']);
            $is_mailer_removed = Dj_App_Hooks::removeFilter('app.plugins.mailer.send_email', [$this, 'filterSendEmail'], 1000);
            $is_exit_removed = Dj_App_Hooks::removeAction('app.exit', [$this, 'interceptAppExit']);

            $_POST = $old_post;
            $_SERVER = $old_server;

            foreach ($fields as $field => $val) {
                $req_obj->set($field, null);
            }

            $request_res_obj->status($old_request_status);
            Dj_App_Util::reqId($old_req_id);
        }

        $unconfirmed = '';

        if (!empty($temp_file)) {
            $read_res_obj = Dj_App_File_Util::read($temp_file);
            $unconfirmed = (string) $read_res_obj->output;
            $delete_res_obj = Dj_App_File_Util::delete($temp_file);
            $this->assertTrue($delete_res_obj->isSuccess(), 'the test file is removed');
        }

        $this->assertTrue($is_file_removed, 'the file listener came off');
        $this->assertTrue($is_confirmed_file_removed, 'the confirmed file listener came off');
        $this->assertTrue($is_mailer_removed, 'the test mailer came off');
        $this->assertTrue($is_exit_removed, 'the exit listener came off');
        $this->assertSame('app_exit_intercepted', $exit_msg, 'the form answered');

        $json = json_decode($buff, true);
        $this->assertIsArray($json, "not JSON: {$buff}");

        $log = '';
        $log_file = Dj_App_Log::file();

        if (file_exists($log_file)) {
            $log_lines = file($log_file);
            $ref_lines = preg_grep("#{$req_id}#", $log_lines);
            $log = implode('', $ref_lines);
        }

        $answer = [
            'json' => $json,
            'req_id' => $req_id,
            'log' => $log,
            'unconfirmed' => $unconfirmed,
        ];

        return $answer;
    }

    /**
     * The code the last join emailed, digits only, as a visitor would type it.
     * @return string
     */
    private function getMailedCode()
    {
        $mail_body = empty($this->mail_params['body']) ? '' : $this->mail_params['body'];

        // The code line of the email, e.g. "Your verification code is: 1234 5678"
        $is_matched = preg_match('/^Your verification code is: ([\d ]+)$/m', $mail_body, $matches);
        $this->assertSame(1, $is_matched, "no code in the email: $mail_body");

        $clean_params = [ 'code' => $matches[1], ];
        $code = Dj_App_String_Util::cleanAuthCode($clean_params);

        return $code;
    }

    private function assertJoinFailed($answer, $reason)
    {
        $msg = $answer['json']['msg'];

        $this->assertFalse($answer['json']['status']);
        $this->assertStringContainsString('could not be sent', $msg);
        $this->assertStringContainsString("(ref: {$answer['req_id']})", $msg);
        $this->assertStringNotContainsString($reason, $msg);
        $this->assertStringContainsString($reason, $answer['log']);
    }

    private function renderForm($params = [])
    {
        $newsletter_obj = Djebel_Plugin_Simple_Newsletter::getInstance();

        ob_start();
        $newsletter_obj->renderNewsletterForm($params);
        $html = ob_get_clean();

        return $html;
    }

    private function getFormId($html)
    {
        // The id of the form's wrapper, e.g. id="djebel-plugin-simple-newsletter-0a1b2c3d4e5f"
        $matched = preg_match('/id="(djebel-plugin-simple-newsletter-\w+)"/', $html, $matches);
        $this->assertSame(1, $matched);

        return $matches[1];
    }
}
