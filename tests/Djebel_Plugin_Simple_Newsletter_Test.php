<?php

use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Simple_Newsletter_Test extends TestCase
{
    private $unconfirmed_file = '';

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
