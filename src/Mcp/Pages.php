<?php

declare(strict_types=1);

namespace PhpGraph\Mcp;

/**
 * A text answer cut at line ends into pages under a size budget. Claude Code refuses a tool result over 25 000 tokens
 * (an outline section of 60 KB on a legacy project) and its agent then reads the files instead.
 */
final readonly class Pages
{
    /** Bytes per page: about 10 000 tokens of code names and signatures, well under the client's limit. */
    public const int BUDGET = 30_000;

    /**
     * @param list<list<string>> $pages the lines of each page
     */
    private function __construct(private array $pages)
    {
    }

    public static function of(string $text, int $budget = self::BUDGET): self
    {
        $pages = [];
        $lines = [];
        $size = 0;
        foreach (explode("\n", $text) as $line) {
            $added = \strlen($line) + 1;
            // A line over the budget still makes a page of its own: cutting it would break what it names.
            if ($lines !== [] && $size + $added > $budget) {
                $pages[] = $lines;
                $lines = [];
                $size = 0;
            }
            $lines[] = $line;
            $size += $added;
        }
        $pages[] = $lines;

        return new self($pages);
    }

    public function count(): int
    {
        return \count($this->pages);
    }

    /**
     * The page asked for, from 1, ending with the call that gives the next one; the text unchanged when it fits.
     */
    public function page(int $number): string
    {
        $count = $this->count();
        if ($number > $count) {
            return sprintf('Page %d is past the end: this answer has %d %s.', $number, $count, $count === 1 ? 'page' : 'pages');
        }

        $text = implode("\n", $this->pages[$number - 1]);
        if ($number > 1) {
            $text = sprintf("Page %d of %d.\n\n", $number, $count) . $text;
        }
        if ($number < $count) {
            $left = array_sum(array_map(count(...), \array_slice($this->pages, $number)));
            $text = rtrim($text, "\n") . sprintf("\n\n+%d more lines: the same call with page: %d (of %d).", $left, $number + 1, $count);
        }

        return $text;
    }
}
