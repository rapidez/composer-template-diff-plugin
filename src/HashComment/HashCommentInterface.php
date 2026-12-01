<?php

declare(strict_types=1);

namespace Rapidez\ComposerTemplateDiffPlugin\HashComment;

interface HashCommentInterface
{
    /**
     * The file suffix this hash comment applies to, for example `.blade.php`.
     */
    public function fileSuffix(): string;

    /**
     * Add the hash comment to the content, or replace the existing hash comment.
     *
     * @return string|null Null when the content does not support a hash comment.
     */
    public function apply(string $content, string $hash): ?string;
}
