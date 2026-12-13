<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/** Markdown to HTML with raw HTML escaped and unsafe links dropped. */
class SafeMarkdown
{
    public static function toHtml(string $markdown): string
    {
        return Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }
}
