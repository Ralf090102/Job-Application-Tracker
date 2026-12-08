<?php

namespace App\Services\Eru;

use App\Exceptions\EruEmbedException;

/**
 * Expands Obsidian section embeds in Eru vault notes, so a resume template
 * like `![[02-Areas/Career/Profile#Anito-3DBenchmark]]` reads as the resume
 * it renders to. Spec: specs/v3/tickets/01-embed-resolver/prd.md.
 *
 * Supported, one per line:
 *   ![[path#Heading]]                                   whole section
 *   Label: the first N bullet(s) of ![[path#Heading]]   section cut after N top-level bullets
 * Any other `![[` outside code throws EruEmbedException rather than leaving
 * a half-resolved note behind.
 */
class EruNoteResolver
{
    private const MAX_DEPTH = 5;

    private const NUMBER_WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
        'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
    ];

    public function __construct(private string $vaultPath) {}

    /**
     * The whole note with every embed expanded.
     */
    public function resolve(string $notePath): string
    {
        $notePath = $this->normalisePath($notePath);
        $lines = $this->readLines($notePath);

        return implode("\n", $this->expand($lines, $notePath, 1, 0, [], 0, true));
    }

    /**
     * One section's body (heading line excluded), with only that section's
     * own lines scanned for embeds.
     */
    public function section(string $notePath, string $heading): string
    {
        $notePath = $this->normalisePath($notePath);
        [$level, , $body, $bodyStartLine] = $this->extractSection($notePath, $heading);

        $key = $this->key($notePath, $heading);
        $out = $this->expand($body, $notePath, $bodyStartLine, $level, [$key => true], 0, false);

        return $this->trimBlankEdges(implode("\n", $out));
    }

    /**
     * @param  list<string>  $lines
     * @param  array<string, true>  $stack  sections currently being expanded, for cycle detection
     * @return list<string>
     */
    private function expand(array $lines, string $notePath, int $firstLineNumber, int $contextLevel, array $stack, int $depth, bool $mayHaveFrontmatter): array
    {
        $out = [];
        $currentLevel = $contextLevel;
        $fence = null;
        $inFrontmatter = $mayHaveFrontmatter && ($lines[0] ?? null) === '---';
        $collapseBlank = false;

        foreach ($lines as $i => $line) {
            $lineNumber = $firstLineNumber + $i;

            if ($inFrontmatter) {
                $out[] = $line;
                if ($i > 0 && $line === '---') {
                    $inFrontmatter = false;
                }

                continue;
            }

            if ($collapseBlank && trim($line) === '') {
                continue;
            }
            $collapseBlank = false;

            if ($this->updateFence($line, $fence) || $fence !== null) {
                $out[] = $line;

                continue;
            }

            if (preg_match('/^(#{1,6})\s+\S/', $line, $m)) {
                $currentLevel = strlen($m[1]);
                $out[] = $line;

                continue;
            }

            if (! str_contains($this->stripInlineCode($line), '![[')) {
                $out[] = $line;

                continue;
            }

            [$target, $limit] = $this->parseEmbedLine($line, $notePath, $lineNumber);
            $block = $this->expandEmbed($target, $limit, $currentLevel, $stack, $depth, $notePath, $lineNumber);

            while ($out !== [] && trim(end($out)) === '') {
                array_pop($out);
            }
            if ($out !== []) {
                $out[] = '';
            }
            array_push($out, ...$block);
            $out[] = '';
            $collapseBlank = true;
        }

        return $out;
    }

    /**
     * @param  array<string, true>  $stack
     * @return list<string> the expanded block, no leading or trailing blank lines
     */
    private function expandEmbed(string $target, ?int $limit, int $currentLevel, array $stack, int $depth, string $fromNote, int $fromLine): array
    {
        [$path, $heading] = $this->splitTarget($target, $fromNote, $fromLine);

        $key = $this->key($path, $heading);
        if (isset($stack[$key])) {
            throw new EruEmbedException("Embed cycle: {$path}#{$heading} embeds itself (via {$fromNote} line {$fromLine}).");
        }
        if ($depth + 1 > self::MAX_DEPTH) {
            throw new EruEmbedException("Embeds nested deeper than ".self::MAX_DEPTH." at {$fromNote} line {$fromLine}.");
        }

        [$sourceLevel, $headingText, $body, $bodyStartLine] = $this->extractSection($path, $heading);

        if ($limit !== null) {
            $body = $this->firstBullets($body, $limit);
        }

        $newLevel = min(6, $currentLevel + 1);
        $delta = $newLevel - $sourceLevel;

        $block = [str_repeat('#', $newLevel).' '.$headingText];
        $fence = null;
        foreach ($body as $line) {
            if ($this->updateFence($line, $fence) || $fence !== null) {
                $block[] = $line;

                continue;
            }
            $block[] = preg_replace_callback(
                '/^(#{1,6})(?=\s)/',
                fn ($m) => str_repeat('#', max(1, min(6, strlen($m[1]) + $delta))),
                $line,
            );
        }

        // The heading line is synthetic; body lines map back to the source file.
        $expanded = $this->expand($block, $path, $bodyStartLine - 1, $newLevel, $stack + [$key => true], $depth + 1, false);

        return $this->trimBlankLines($expanded);
    }

    /**
     * @return array{0: string, 1: ?int} [target, bullet limit or null]
     */
    private function parseEmbedLine(string $line, string $notePath, int $lineNumber): array
    {
        $trimmed = trim($line);

        if (preg_match('/^!\[\[([^\]]+)\]\]$/', $trimmed, $m)) {
            return [$m[1], null];
        }

        if (preg_match('/^[^:]+:\s*the first (\w+) bullets? of !\[\[([^\]]+)\]\]$/i', $trimmed, $m)) {
            $word = strtolower($m[1]);
            $n = ctype_digit($word) ? (int) $word : (self::NUMBER_WORDS[$word] ?? 0);
            if ($n < 1 || $n > 20) {
                throw new EruEmbedException("Unsupported bullet count \"{$m[1]}\" in {$notePath} line {$lineNumber}: {$trimmed}");
            }

            return [$m[2], $n];
        }

        throw new EruEmbedException("Unsupported embed in {$notePath} line {$lineNumber}: {$trimmed}");
    }

    /**
     * @return array{0: string, 1: string} [note path, heading]
     */
    private function splitTarget(string $target, string $fromNote, int $fromLine): array
    {
        $target = explode('|', $target, 2)[0];

        if (! str_contains($target, '#')) {
            throw new EruEmbedException("Unsupported whole-note embed ![[{$target}]] in {$fromNote} line {$fromLine}.");
        }

        [$path, $heading] = explode('#', $target, 2);
        $heading = trim($heading);

        if ($heading === '' || str_starts_with($heading, '^')) {
            throw new EruEmbedException("Unsupported block or empty-heading embed ![[{$target}]] in {$fromNote} line {$fromLine}.");
        }

        return [$this->normalisePath(trim($path)), $heading];
    }

    /**
     * @return array{0: int, 1: string, 2: list<string>, 3: int} [level, heading text as written, body lines, body's first line number]
     */
    private function extractSection(string $notePath, string $heading): array
    {
        $lines = $this->readLines($notePath);
        $wanted = mb_strtolower(trim($heading));
        $fence = null;
        $start = null;
        $level = 0;
        $headingText = '';

        foreach ($lines as $i => $line) {
            if ($this->updateFence($line, $fence) || $fence !== null) {
                continue;
            }
            if (! preg_match('/^(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
                continue;
            }

            if ($start === null) {
                if (mb_strtolower(trim($m[2])) === $wanted) {
                    $start = $i;
                    $level = strlen($m[1]);
                    $headingText = trim($m[2]);
                }

                continue;
            }

            if (strlen($m[1]) <= $level) {
                return [$level, $headingText, $this->trimBlankLines(array_slice($lines, $start + 1, $i - $start - 1)), $start + 2];
            }
        }

        if ($start === null) {
            throw new EruEmbedException("Heading \"{$heading}\" not found in {$notePath}.");
        }

        return [$level, $headingText, $this->trimBlankLines(array_slice($lines, $start + 1)), $start + 2];
    }

    /**
     * Cuts a section body right after its Nth top-level bullet ("- " at
     * column 0) and that bullet's continuation lines (indented 2+ spaces).
     *
     * @param  list<string>  $body
     * @return list<string>
     */
    private function firstBullets(array $body, int $n): array
    {
        $count = 0;

        foreach ($body as $i => $line) {
            if (! str_starts_with($line, '- ')) {
                continue;
            }
            if (++$count < $n) {
                continue;
            }

            $end = $i;
            while (isset($body[$end + 1]) && preg_match('/^ {2,}\S/', $body[$end + 1])) {
                $end++;
            }

            return array_slice($body, 0, $end + 1);
        }

        return $body;
    }

    /**
     * Tracks fenced code blocks. Returns true when $line is itself a fence
     * marker (opening or closing).
     */
    private function updateFence(string $line, ?string &$fence): bool
    {
        if (! preg_match('/^\s*(```|~~~)/', $line, $m)) {
            return false;
        }

        if ($fence === null) {
            $fence = $m[1];

            return true;
        }

        if ($fence === $m[1]) {
            $fence = null;

            return true;
        }

        return false;
    }

    private function stripInlineCode(string $line): string
    {
        return preg_replace('/(`+)[^`]*?\1/', '', $line);
    }

    /**
     * @return list<string>
     */
    private function readLines(string $notePath): array
    {
        $full = rtrim($this->vaultPath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $notePath);

        if (! is_file($full)) {
            throw new EruEmbedException("Eru note not found: {$notePath}");
        }

        return explode("\n", str_replace(["\r\n", "\r"], "\n", file_get_contents($full)));
    }

    private function normalisePath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return str_ends_with(strtolower($path), '.md') ? $path : $path.'.md';
    }

    private function key(string $path, string $heading): string
    {
        return mb_strtolower($path.'#'.trim($heading));
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function trimBlankLines(array $lines): array
    {
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }
        while ($lines !== [] && trim(end($lines)) === '') {
            array_pop($lines);
        }

        return array_values($lines);
    }

    private function trimBlankEdges(string $text): string
    {
        return implode("\n", $this->trimBlankLines(explode("\n", $text)));
    }
}
