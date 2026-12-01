<?php

declare(strict_types=1);

namespace Rapidez\ComposerTemplateDiffPlugin\HashComment;

/**
 * Adds a `{{-- vendor-hash:HASH --}}` line to the top of the file.
 */
class BladeHashComment implements HashCommentInterface
{
    private const HASH_PATTERN = '/^\{\{--\s*vendor-hash:[^\r\n]*--\}\}(\r?\n)?/';

    public function fileSuffix(): string
    {
        return '.blade.php';
    }

    public function apply(string $content, string $hash): ?string
    {
        $hashLine = '{{-- vendor-hash:'.$hash.' --}}';
        $newLine = str_contains($content, "\r\n") ? "\r\n" : "\n";

        if (preg_match(self::HASH_PATTERN, $content) !== 1) {
            return $hashLine.$newLine.$content;
        }

        return (string) preg_replace_callback(
            self::HASH_PATTERN,
            fn (array $match) => $hashLine.(($match[1] ?? '') !== '' ? $match[1] : $newLine),
            $content,
            1,
        );
    }
}
