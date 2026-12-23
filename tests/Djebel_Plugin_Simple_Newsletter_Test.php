<?php

use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Simple_Newsletter_Test extends TestCase
{
    private $unconfirmed_file = '';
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
        $this->unconfirmed_file = Dj_App_File_Util::generateTempFile($file_params);
        $newsletter_obj = Djebel_Plugin_Simple_Newsletter::getInstance();

        Dj_App_Hooks::addFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterUnconfirmedFile']);
        Dj_App_Hooks::addFilter('app.core.request.user_ip', [$this, 'filterUserIp']);

        try {
            $save_params = [ 'email' => 'ana@example.com', ];
            $save_res_obj = $newsletter_obj->saveUnconfirmed($save_params);
            $read_res_obj = Dj_App_File_Util::read($this->unconfirmed_file);
        } finally {
            $is_file_removed = Dj_App_Hooks::removeFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterUnconfirmedFile']);
            $is_ip_removed = Dj_App_Hooks::removeFilter('app.core.request.user_ip', [$this, 'filterUserIp']);
            $delete_res_obj = Dj_App_File_Util::delete($this->unconfirmed_file);
        }

        $this->assertTrue($is_file_removed, 'the file listener came off');
        $this->assertTrue($is_ip_removed, 'the address listener came off');
        $this->assertTrue($delete_res_obj->isSuccess(), 'the test file is removed');
        $this->assertTrue($save_res_obj->isSuccess(), 'the subscription is stored');
        $this->assertStringContainsString('ana@example.com', $read_res_obj->output);
        $this->assertStringContainsString('203.0.113.7', $read_res_obj->output);
    }

    public function filterUnconfirmedFile($file)
    {
        $file = $this->unconfirmed_file;

        return $file;
    }

    /**
     * Pins that a visitor whose code was not emailed is told so, with a ref that leads to the reason
     * in the log, and never reads the reason itself.
     */
    public function testJoinSaysWhenTheEmailFailed()
    {
        $this->mailer_state = 'failed';
        $answer = $this->join();

        $this->assertJoinFailed($answer, '550 the test server refused it');
    }

    /**
     * Pins that a site with no mailer does not send its visitors to an inbox nothing went to.
     */
    public function testJoinSaysWhenThereIsNoMailer()
    {
        $this->mailer_state = 'none';
        $answer = $this->join();

        $this->assertJoinFailed($answer, 'No mailer answered');
    }

    /**
     * Pins that a mailer that breaks still leaves the page a JSON answer it can show.
     */
    public function testJoinAnswersWhenTheMailerBreaks()
    {
        $this->mailer_state = 'broken';
        $answer = $this->join();

        $this->assertJoinFailed($answer, 'the test mailer broke');
    }

    /**
     * Pins that the visitor is asked for the code once it was emailed.
     */
    public function testJoinAsksForTheCodeOnceItWasSent()
    {
        $this->mailer_state = 'sent';
        $answer = $this->join();

        $this->assertTrue($answer['json']['status']);
        $this->assertSame('Check your email and enter the verification code below.', $answer['json']['msg']);
        $this->assertSame('ana@example.com', $this->mail_params['to']);
        $this->assertStringContainsString('Your verification code is: ', $this->mail_params['body']);
    }

    /**
     * Pins that a bot reads success and costs no email, even while mail is down.
     */
    public function testJoinGivesABotItsFakeSuccess()
    {
        $this->mailer_state = 'failed';
        $answer = $this->join([ 'djebel_plugin_simple_newsletter_phone' => '555', ]);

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
        $answer = $this->join([], __FILE__ . '/unconfirmed.csv');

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
     * Signs an address up the way the form does.
     * @param array $extra_fields
     * @param string $unconfirmed_file a temp file when left out
     * @return array json, req_id, log (this request's lines), unconfirmed (what the list holds)
     */
    private function join($extra_fields = [], $unconfirmed_file = '')
    {
        $temp_file = '';

        if (empty($unconfirmed_file)) {
            $file_params = [ 'prefix' => 'djebel_newsletter_test', 'ext' => 'csv', ];
            $temp_file = Dj_App_File_Util::generateTempFile($file_params);
            $unconfirmed_file = $temp_file;
        }

        $this->unconfirmed_file = $unconfirmed_file;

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

        Dj_App_Hooks::addFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterUnconfirmedFile']);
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
            $is_file_removed = Dj_App_Hooks::removeFilter('app.plugin.simple_newsletter.unconfirmed_file', [$this, 'filterUnconfirmedFile']);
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
        $this->assertTrue($is_mailer_removed, 'the test mailer came off');
        $this->assertTrue($is_exit_removed, 'the exit listener came off');
        $this->assertSame('app_exit_intercepted', $exit_msg, 'the join answered');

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
