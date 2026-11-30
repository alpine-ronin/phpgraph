<?php

declare(strict_types=1);

namespace PhpGraph\Tests;

use PhpGraph\Mcp\Pages;
use PHPUnit\Framework\TestCase;

final class PagesTest extends TestCase
{
    public function testAnAnswerThatFitsComesUnchanged(): void
    {
        $text = "Outline of orders\n\nOrderService\n";

        self::assertSame($text, Pages::of($text)->page(1), 'most answers fit: their text must not change');
        self::assertSame(1, Pages::of($text)->count());
    }

    public function testALongAnswerIsCutAtLineEndsWithTheCallForTheNextPage(): void
    {
        $lines = array_map(static fn (int $i): string => sprintf('line %02d', $i), range(1, 10));
        $pages = Pages::of(implode("\n", $lines), 24);

        self::assertSame(4, $pages->count(), 'three lines of 8 bytes per page of 24');
        self::assertSame(
            "line 01\nline 02\nline 03\n\n+7 more lines: the same call with page: 2 (of 4).",
            $pages->page(1),
            'the agent learns how much is left and how to get it',
        );
        self::assertSame(
            "Page 2 of 4.\n\nline 04\nline 05\nline 06\n\n+4 more lines: the same call with page: 3 (of 4).",
            $pages->page(2),
        );
        self::assertSame("Page 4 of 4.\n\nline 10", $pages->page(4), 'the last page has nothing after it');
    }

    public function testEveryLineIsOnExactlyOnePage(): void
    {
        $text = implode("\n", array_map(static fn (int $i): string => str_repeat('x', $i % 7) . $i, range(1, 200)));
        $pages = Pages::of($text, 50);

        $read = [];
        for ($number = 1; $number <= $pages->count(); ++$number) {
            $page = $pages->page($number);
            $page = preg_replace(['/^Page \d+ of \d+\.\n\n/', '/\n\n\+\d+ more lines: .*$/'], '', $page);
            $read[] = $page;
        }

        self::assertSame($text, implode("\n", $read), 'nothing lost, nothing repeated between pages');
    }

    public function testALineLongerThanTheBudgetMakesAPageOfItsOwn(): void
    {
        $pages = Pages::of("short\n" . str_repeat('m', 40) . "\nend", 20);

        self::assertSame(3, $pages->count());
        self::assertStringStartsWith('Page 2 of 3.' . "\n\n" . str_repeat('m', 40), $pages->page(2), 'a line is never cut: it names a class or a chain');
    }

    public function testAPagePastTheEndSaysHowManyThereAre(): void
    {
        self::assertSame('Page 3 is past the end: this answer has 1 page.', Pages::of('short')->page(3));
    }
}
