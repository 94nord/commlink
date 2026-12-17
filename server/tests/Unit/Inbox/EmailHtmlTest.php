<?php

namespace Tests\Unit\Inbox;

use App\Inbox\Email\EmailHtml;
use Tests\TestCase;

class EmailHtmlTest extends TestCase
{
    public function test_paragraphs_go_out_without_a_margin_so_line_spacing_is_their_own()
    {
        $html = EmailHtml::wrap('<p style="line-height: 1">Hej</p><p>Mvh</p>');

        $this->assertStringContainsString('<p style="margin:0; line-height: 1">Hej</p>', $html);
        $this->assertStringContainsString('<p style="margin:0">Mvh</p>', $html);
    }

    public function test_an_empty_paragraph_stays_a_blank_line()
    {
        $html = EmailHtml::wrap('<p style="line-height: 1">Hej</p><p style="line-height: 1"></p><p>Mvh</p>');

        $this->assertStringContainsString('<p style="margin:0; line-height: 1"><br></p>', $html);
    }
}
