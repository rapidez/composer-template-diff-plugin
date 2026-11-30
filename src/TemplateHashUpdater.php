<?php

declare(strict_types=1);

namespace Rapidez\ComposerTemplateDiffPlugin;

use Composer\Composer;
use Composer\IO\IOInterface;
use Rapidez\ComposerTemplateDiffPlugin\HashComment\BladeHashComment;
use Rapidez\ComposerTemplateDiffPlugin\HashComment\HashCommentInterface;
use Rapidez\ComposerTemplateDiffPlugin\HashComment\PhpHashComment;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class TemplateHashUpdater
{
    public function updateVendorHashes(Composer $composer, IOInterface $io): void
    {
        $vendorDir = $composer->getConfig()->get('vendor-dir');

        if ($vendorDir === '') {
            throw new \RuntimeException('Unable to determine Composer vendor directory.');
        }

        $projectRoot = dirname($vendorDir);
        $publishPaths = $this->resolvePublishPaths($projectRoot);

        $blade = new BladeHashComment();
        $php = new PhpHashComment();

        if ($publishPaths['views'] === []) {
            $io->write('<comment>[rapidez-template-diff] No publishable view paths found.</comment>');
        } else {
            $files = $this->collectViewFiles($projectRoot, $publishPaths['views'], $blade);
            $this->report($io, 'view', $this->applyHashes($files, $blade));
        }

        if ($publishPaths['config'] === []) {
            $io->write('<comment>[rapidez-template-diff] No publishable config paths found.</comment>');
        } else {
            $files = $this->collectConfigFiles($publishPaths['config'], $php);
            $this->report($io, 'config', $this->applyHashes($files, $php));
        }
    }

    /**
     * @param array{updated: int, missingSource: int, unsupported: int} $result
     */
    private function report(IOInterface $io, string $type, array $result): void
    {
        $io->write(sprintf('<info>[rapidez-template-diff] Updated %d %s override hash(es).</info>', $result['updated'], $type));

        if ($result['missingSource'] > 0) {
            $io->write(sprintf('<comment>[rapidez-template-diff] Skipped %d %s file(s) without matching source.</comment>', $result['missingSource'], $type));
        }

        if ($result['unsupported'] > 0) {
            $io->write(sprintf('<comment>[rapidez-template-diff] Skipped %d %s file(s) that do not support a hash comment.</comment>', $result['unsupported'], $type));
        }
    }

    /**
     * @return array{views: array<string, string>, config: array<string, string>}
     */
    private function resolvePublishPaths(string $projectRoot): array
    {
        $empty = ['views' => [], 'config' => []];
        $artisan = $projectRoot.'/artisan';

        if (!is_file($artisan)) {
            return $empty;
        }

        $command = sprintf(
            '%s artisan tinker --execute=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(
                "echo json_encode(["
                ."'views' => \\Illuminate\\Support\\ServiceProvider::pathsToPublish(null, 'views'), "
                ."'all' => \\Illuminate\\Support\\ServiceProvider::pathsToPublish(), "
                ."'config_path' => config_path()"
                ."]);"
            ),
        );

        $output = $this->runInProjectRoot($command, $projectRoot);
        $json = $this->extractJsonObject($output);

        if ($json === null) {
            return $empty;
        }

        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            return $empty;
        }

        $configPath = is_string($decoded['config_path'] ?? null) ? $decoded['config_path'] : null;

        return [
            'views' => $this->stringPairs($decoded['views'] ?? []),
            'config' => $configPath === null
                ? []
                : $this->filterPathsWithinRoot($this->stringPairs($decoded['all'] ?? []), $configPath),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function stringPairs(mixed $paths): array
    {
        if (!is_array($paths)) {
            return [];
        }

        $pairs = [];

        foreach ($paths as $source => $target) {
            if (is_string($source) && is_string($target)) {
                $pairs[$source] = $target;
            }
        }

        return $pairs;
    }

    /**
     * Keep only the publish paths whose target is inside the given root.
     * Publish tags for config files are not consistent between packages,
     * so the target location is used to find config files.
     *
     * @param array<string, string> $publishPaths
     * @return array<string, string>
     */
    private function filterPathsWithinRoot(array $publishPaths, string $root): array
    {
        $resolvedRoot = realpath($root) ?: $root;
        $filtered = [];

        foreach ($publishPaths as $source => $target) {
            $resolvedTarget = realpath($target) ?: $target;

            if ($this->isWithinRoot($resolvedRoot, $resolvedTarget) || $this->isWithinRoot($root, $target)) {
                $filtered[$source] = $target;
            }
        }

        return $filtered;
    }

    private function runInProjectRoot(string $command, string $projectRoot): string
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, $projectRoot);

        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to execute command to resolve publish paths.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        proc_close($process);

        return (string) $stdout.(string) $stderr;
    }

    private function extractJsonObject(string $output): ?string
    {
        $trimmed = trim($output);

        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}')) {
            return $trimmed;
        }

        if (preg_match('/\{.*\}/s', $trimmed, $match) === 1) {
            return $match[0];
        }

        return null;
    }

    /**
     * @param array<string, string> $publishPaths
     * @return array<string, string|null> Override path => source path, null when no source exists.
     */
    private function collectViewFiles(string $projectRoot, array $publishPaths, HashCommentInterface $hashComment): array
    {
        $themeRoots = [];
        $themePaths = glob($projectRoot.'/resources/themes/*', GLOB_ONLYDIR) ?: [];

        foreach ($themePaths as $themePath) {
            $themeRoots[] = realpath($themePath) ?: $themePath;
        }

        $files = [];

        foreach ($publishPaths as $sourceRoot => $targetRoot) {
            $resolvedSourceRoot = realpath($sourceRoot) ?: $sourceRoot;
            $resolvedTargetRoot = realpath($targetRoot) ?: $targetRoot;

            $overrideRoots = [$resolvedTargetRoot];
            $targetWithinResources = $this->targetWithinResourcesViews($resolvedTargetRoot);

            if ($targetWithinResources !== null) {
                foreach ($themeRoots as $themeRoot) {
                    $overrideRoots[] = $themeRoot.'/'.$targetWithinResources;
                }
            }

            foreach ($overrideRoots as $overrideRoot) {
                foreach ($this->filesInDirectory($overrideRoot, $hashComment->fileSuffix()) as $overridePath) {
                    $this->addFile($files, $overridePath, $this->resolveSourceFile($overrideRoot, $overridePath, $resolvedSourceRoot));
                }
            }
        }

        return $files;
    }

    /**
     * Config publish paths can map a single file to a file,
     * or a directory to a directory.
     *
     * @param array<string, string> $publishPaths
     * @return array<string, string|null> Override path => source path, null when no source exists.
     */
    private function collectConfigFiles(array $publishPaths, HashCommentInterface $hashComment): array
    {
        $files = [];

        foreach ($publishPaths as $source => $target) {
            $resolvedSource = realpath($source) ?: $source;
            $resolvedTarget = realpath($target) ?: $target;

            if (is_file($resolvedTarget)) {
                if (str_ends_with($resolvedTarget, $hashComment->fileSuffix())) {
                    $this->addFile($files, $resolvedTarget, is_file($resolvedSource) ? $resolvedSource : null);
                }

                continue;
            }

            foreach ($this->filesInDirectory($resolvedTarget, $hashComment->fileSuffix()) as $overridePath) {
                $this->addFile($files, $overridePath, $this->resolveSourceFile($resolvedTarget, $overridePath, $resolvedSource));
            }
        }

        return $files;
    }

    /**
     * Adds the file once. A later match with a source replaces an earlier match without a source.
     *
     * @param array<string, string|null> $files
     */
    private function addFile(array &$files, string $overridePath, ?string $sourceFile): void
    {
        $key = realpath($overridePath) ?: $overridePath;

        if (($files[$key] ?? null) === null) {
            $files[$key] = $sourceFile;
        }
    }

    /**
     * @param array<string, string|null> $files Override path => source path.
     * @return array{updated: int, missingSource: int, unsupported: int}
     */
    private function applyHashes(array $files, HashCommentInterface $hashComment): array
    {
        $result = ['updated' => 0, 'missingSource' => 0, 'unsupported' => 0];

        foreach ($files as $overridePath => $sourceFile) {
            if ($sourceFile === null) {
                $result['missingSource']++;
                continue;
            }

            $content = (string) file_get_contents($overridePath);
            $updatedContent = $hashComment->apply($content, (string) md5_file($sourceFile));

            if ($updatedContent === null) {
                $result['unsupported']++;
                continue;
            }

            if ($updatedContent !== $content) {
                file_put_contents($overridePath, $updatedContent);
                $result['updated']++;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function filesInDirectory(string $directory, string $suffix): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $files = [];

        foreach ($iterator as $fileInfo) {
            if ($fileInfo instanceof \SplFileInfo && $fileInfo->isFile() && str_ends_with($fileInfo->getPathname(), $suffix)) {
                $files[] = $fileInfo->getPathname();
            }
        }

        return $files;
    }

    private function targetWithinResourcesViews(string $targetRoot): ?string
    {
        $normalized = str_replace('\\', '/', $targetRoot);
        $needle = '/resources/views/';

        if (!str_contains($normalized, $needle)) {
            return null;
        }

        return explode($needle, $normalized, 2)[1] ?: null;
    }

    private function relativePath(string $root, string $path): string
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
        $normalizedPath = str_replace('\\', '/', $path);

        return ltrim(substr($normalizedPath, strlen($normalizedRoot)), '/');
    }

    private function resolveSourceFile(string $overrideRoot, string $overridePath, string $sourceRoot): ?string
    {
        if (!$this->isWithinRoot($overrideRoot, $overridePath)) {
            return null;
        }

        $relativePath = $this->relativePath($overrideRoot, $overridePath);

        if ($relativePath === '') {
            return null;
        }

        $sourceFile = rtrim($sourceRoot, '/').'/'.$relativePath;

        if (!is_file($sourceFile)) {
            return null;
        }

        return $sourceFile;
    }

    private function isWithinRoot(string $root, string $path): bool
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
        $normalizedPath = str_replace('\\', '/', $path);

        return $normalizedPath === $normalizedRoot
            || str_starts_with($normalizedPath, $normalizedRoot.'/');
    }
}
