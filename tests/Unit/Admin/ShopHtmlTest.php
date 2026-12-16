<?php

declare(strict_types=1);

namespace Tests\Services\Shop\Unit\Admin;

use Osmium\Modules\Shop\Models\ShopHtml;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../models/ShopHtml.php';

/**
 * The server-side clean-up of description HTML: what each editor allows survives, anything that can run does not.
 */
final class ShopHtmlTest extends TestCase
{
    public function test_ordinary_product_markup_comes_through_unchanged(): void
    {
        $html = '<h3 class="a" style="color: red">Title</h3><p data-x="1" title="t">Some <strong>bold</strong> &amp; accented é text.</p>'
            . '<p itemprop="name"><a href="/guides/" target="_blank">Guide</a> <img src="/img/a.png" alt="A" width="10"></p>'
            . '<table class="table"><tbody><tr><th scope="row" colspan="2">x</th></tr></tbody></table>';

        $this->assertSame($html, ShopHtml::product($html));
    }

    public function test_script_style_and_frame_elements_are_removed_with_their_content(): void
    {
        $clean = ShopHtml::product('<p>a</p><script>alert(1)</script><style>p{}</style><iframe src="https://x.test"></iframe><svg onload="x()"><circle/></svg>');

        $this->assertSame('<p>a</p>', $clean);
    }

    public function test_event_handlers_are_removed(): void
    {
        $clean = ShopHtml::product('<p onclick="x()">t</p><img src="/a.png" onerror="x()">');

        $this->assertSame('<p>t</p><img src="/a.png">', $clean);
    }

    public function test_script_urls_are_removed_even_when_disguised(): void
    {
        foreach (['javascript:alert(1)', "java\tscript:alert(1)", ' JaVaScRiPt:alert(1)', 'data:text/html,x', 'vbscript:x', '&#106;avascript:alert(1)'] as $bad) {
            $clean = ShopHtml::product('<a href="' . $bad . '">go</a><img src="' . $bad . '">');

            $this->assertSame('<a>go</a><img>', $clean, $bad);
        }
    }

    public function test_an_embedded_image_is_kept_as_an_image_source_only(): void
    {
        $image = '<img src="data:image/png;base64,iVBORw0KGgo=">';

        $this->assertSame($image, ShopHtml::product($image));
        $this->assertSame('<a>go</a>', ShopHtml::product('<a href="data:image/png;base64,iVBORw0KGgo=">go</a>'));
        $this->assertSame('<img>', ShopHtml::product('<img src="data:image/svg+xml;base64,PHN2Zz4=">'));
    }

    public function test_a_comment_cannot_hide_markup_from_the_clean_up(): void
    {
        $clean = ShopHtml::product('<!--><img src="x" onerror="alert(1)">--><p>a</p>');

        $this->assertStringNotContainsString('onerror', $clean);
    }

    public function test_a_stray_closing_tag_loses_no_text(): void
    {
        $this->assertSame('<p>a</p><p>b</p>', ShopHtml::product('<p>a</p></div></body><p>b</p>'));
    }

    public function test_brand_descriptions_keep_structure_only(): void
    {
        $clean = ShopHtml::brand('<div style="color:red" class="c" data-x="1"><span>Made <b>here</b></span> <img src="/a.png"></div>');

        $this->assertSame('<div>Made <b>here</b> </div>', $clean);
    }

    public function test_category_descriptions_keep_classes_and_styles_but_no_tables_or_images(): void
    {
        $clean = ShopHtml::category('<h2 class="c" style="color: red" title="t">T</h2><table><tr><td>x</td></tr></table><img src="/a.png">');

        $this->assertSame('<h2 class="c" style="color: red" title="t">T</h2>x', $clean);
    }

    public function test_blank_input_gives_nothing(): void
    {
        $this->assertSame('', ShopHtml::product("  \n "));
    }
}
