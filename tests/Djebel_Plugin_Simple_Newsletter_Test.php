<?php

use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Simple_Newsletter_Test extends TestCase
{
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
