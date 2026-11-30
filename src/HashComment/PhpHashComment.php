<?php

declare(strict_types=1);

namespace Rapidez\ComposerTemplateDiffPlugin\HashComment;

/**
 * Adds a `// vendor-hash:HASH` line directly after the opening `<?php` tag.
 * Files that do not start with `<?php` on its own line are not supported.
 */
class PhpHashComment implements HashCommentInterface
{
    private const OPEN_TAG_PATTERN = '/^<\?php[ \t]*(\r?\n)/';

    private const HASH_PATTERN = '/^(<\?php[ \t]*\r?\n)\/\/[ \t]*vendor-hash:[^\r\n]*(\r?\n)?/';

    public function fileSuffix(): string
    {
        return '.php';
    }

    public function apply(string $content, string $hash): ?string
    {
        if (preg_match(self::OPEN_TAG_PATTERN, $content, $openTagMatch) !== 1) {
            return null;
        }

        $newLine = $openTagMatch[1];
        $hashLine = '// vendor-hash:'.$hash;

        if (preg_match(self::HASH_PATTERN, $content) !== 1) {
            return (string) preg_replace_callback(
                self::OPEN_TAG_PATTERN,
                fn (array $match) => $match[0].$hashLine.$newLine,
                $content,
                1,
            );
        }

        return (string) preg_replace_callback(
            self::HASH_PATTERN,
            fn (array $match) => $match[1].$hashLine.(($match[2] ?? '') !== '' ? $match[2] : $newLine),
            $content,
            1,
        );
    }
}
