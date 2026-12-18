<?php

namespace App\Services;

use League\CommonMark\GithubFlavoredMarkdownConverter;

class MarkdownService
{
    private static ?GithubFlavoredMarkdownConverter $converter = null;

    /**
     * Inline LaTeX such as `$H_2O$` or `$\text{C}_6\text{H}_{12}\text{O}_6$`. Only spans that
     * contain `_`, `^` or a backslash count as maths, so prices like "$5 or $6" are left alone.
     */
    private const INLINE_MATH = '/(?<![\\\\$\w])\$(?!\s)([^$\n]{1,160}?)(?<!\s)\$(?![\w$])/';

    private const MATH_MARKERS = '/[_^\\\\]/';

    public static function toHtml(string $markdown, bool $rtl = false): string
    {
        if (self::$converter === null) {
            self::$converter = new GithubFlavoredMarkdownConverter([
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]);
        }

        // ```diagram blocks become safe table markup (DiagramRenderer); an invalid block disappears, raw JSON is never shown.
        $diagrams = [];
        $markdown = preg_replace_callback('/^```diagram[ \t]*\n(.*?)\n```[ \t]*$/ms', function (array $m) use (&$diagrams, $rtl) {
            $token = 'TALIMIDIAGRAM'.count($diagrams).'X';
            $diagrams[$token] = DiagramRenderer::render($m[1], $rtl) ?? '';

            return "\n".$token."\n";
        }, $markdown) ?? $markdown;

        // Markdown reads `_6\text{H}_` as emphasis and eats the underscores, which turned
        // chemical formulas into garbage. Park each maths span behind an inert token, convert,
        // then put the span back untouched for the display layer to typeset.
        $parked = [];
        $protected = preg_replace_callback(self::INLINE_MATH, function (array $m) use (&$parked) {
            if (! preg_match(self::MATH_MARKERS, $m[1])) {
                return $m[0];
            }
            $token = 'TALIMIMATH'.count($parked).'X';
            $parked[$token] = $m[0];

            return $token;
        }, $markdown) ?? $markdown;

        $html = self::$converter->convert($protected)->getContent();

        if ($parked !== []) {
            $html = strtr($html, array_map(
                fn (string $span) => htmlspecialchars($span, ENT_NOQUOTES, 'UTF-8'),
                $parked,
            ));
        }

        foreach ($diagrams as $token => $rendered) {
            $html = str_replace('<p>'.$token.'</p>', $rendered, $html);
        }

        // Trim wrapping <p> tags around a single heading so the editor treats it as a block.
        return trim($html);
    }
}
