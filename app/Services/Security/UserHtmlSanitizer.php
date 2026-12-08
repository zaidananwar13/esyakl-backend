<?php

namespace App\Services\Security;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class UserHtmlSanitizer
{
    private const ALLOWED_ELEMENTS = [
        'p',
        'br',
        'strong',
        'b',
        'em',
        'i',
        'u',
        's',
        'ul',
        'ol',
        'li',
        'blockquote',
        'h2',
        'h3',
        'h4',
        'code',
        'pre',
    ];

    private const MAX_INPUT_LENGTH = 20_000;

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            ->defaultAction(HtmlSanitizerAction::Drop)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->withMaxInputLength(self::MAX_INPUT_LENGTH);

        foreach (self::ALLOWED_ELEMENTS as $element) {
            $config = $config->allowElement($element);
        }

        $config = $config
            ->allowElement('a', ['href'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow');

        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function sanitize(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return $this->sanitizer->sanitize($html);
    }

    public function hasVisibleContent(string $sanitizedHtml): bool
    {
        $text = strip_tags($sanitizedHtml);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Treat non-breaking spaces (from CKEditor empty paragraphs) as whitespace.
        $text = str_replace("\xC2\xA0", ' ', $text);

        return trim($text) !== '';
    }
}
