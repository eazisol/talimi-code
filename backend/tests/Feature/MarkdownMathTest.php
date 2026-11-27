<?php

namespace Tests\Feature;

use App\Services\MarkdownService;
use Tests\TestCase;

class MarkdownMathTest extends TestCase
{
    public function test_nested_chemical_formulas_keep_their_underscores(): void
    {
        $html = MarkdownService::toHtml('Glucose is $\text{C}_6\text{H}_{12}\text{O}_6$ and water is $\text{H}_2\text{O}$.');

        $this->assertStringContainsString('$\text{C}_6\text{H}_{12}\text{O}_6$', $html);
        $this->assertStringContainsString('$\text{H}_2\text{O}$', $html);
        $this->assertStringNotContainsString('<em>', $html);
    }

    public function test_maths_inside_table_cells_and_bold_text_survives(): void
    {
        $md = '| Input | Output |'."\n".'| --- | --- |'."\n".'| $\text{CO}_2$ | **$\text{O}_2$** |'."\n";
        $html = MarkdownService::toHtml($md);

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('$\text{CO}_2$', $html);
        $this->assertStringContainsString('$\text{O}_2$', $html);
        $this->assertStringNotContainsString('<em>', $html);
    }

    public function test_prices_and_ordinary_markdown_are_untouched(): void
    {
        $html = MarkdownService::toHtml('It costs $5 or $6 and *this* is emphasis with snake_case_word.'."\n");

        $this->assertStringContainsString('$5 or $6', $html);
        $this->assertStringContainsString('<em>this</em>', $html);
        $this->assertStringContainsString('snake_case_word', $html);
    }

    public function test_html_inside_a_maths_span_is_escaped_not_executed(): void
    {
        $html = MarkdownService::toHtml('Odd $x_1<script>alert(1)</script>$ here');

        $this->assertStringNotContainsString('<script>', $html);
    }
}
