<?php

namespace App\Security;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Sanitizes untrusted email HTML for display in the dashboard's sandboxed iframe.
 * Scripts, forms, event handlers and embedded objects are always stripped; remote
 * images are dropped unless explicitly requested, to prevent tracking pixels.
 */
class EmailHtmlSanitizer
{
    public function sanitize(string $html, bool $allowRemoteImages = false): string
    {
        $config = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowElement('img', ['src', 'alt', 'width', 'height', 'title'])
            ->allowElement('table', ['width', 'border', 'cellpadding', 'cellspacing', 'align', 'bgcolor'])
            ->allowElement('td', ['width', 'colspan', 'rowspan', 'align', 'valign', 'bgcolor'])
            ->allowElement('th', ['width', 'colspan', 'rowspan', 'align', 'valign', 'bgcolor'])
            ->allowElement('font', ['color', 'face', 'size'])
            ->allowElement('center')
            ->allowAttribute('style', '*')
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->forceAttribute('a', 'target', '_blank')
            ->allowMediaSchemes($allowRemoteImages ? ['https', 'data'] : ['data'])
            ->allowRelativeMedias(false)
            ->allowRelativeLinks(false)
            ->withMaxInputLength(2_000_000);

        $clean = (new HtmlSanitizer($config))->sanitize($html);

        // Strip CSS constructs that can fetch remote resources or execute legacy expressions.
        // CSS escapes (\75rl) and image-set() are removed first so they cannot spell a fetch.
        $clean = preg_replace_callback('/\sstyle="([^"]*)"/i', fn ($m) => ' style="'.preg_replace(['/\\\\/', '/image-set\s*\(/i'], ['', 'blocked('], $m[1]).'"', $clean) ?? '';

        return preg_replace(['/url\s*\(/i', '/expression\s*\(/i', '/@import/i', '/behavior\s*:/i'], ['blocked(', 'blocked(', '', 'blocked:'], $clean) ?? '';
    }

    public function hasRemoteImages(string $html): bool
    {
        return (bool) preg_match('/<img[^>]+src\s*=\s*["\']?\s*https?:/i', $html);
    }
}
