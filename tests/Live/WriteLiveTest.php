<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\Menu;
use Lossik\DeviceCommunication\Query;
use Lossik\DeviceCommunication\TrapException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * Changes made only over REST; what they did to the router is read over the API.
 */
#[Group('live')]
#[Large]
final class WriteLiveTest extends LiveTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUpAfter(self::ADDRESS_LIST, Query::where('list', self::TAG));
    }

    public function testAddThenUpdateAndDeleteOfTwoItemsLeaveTheThirdOneAlone(): void
    {
        $menu = (new Client($this->rest()))->menu(self::ADDRESS_LIST);
        $two = Query::or(Query::where('address', '192.0.2.1'), Query::where('address', '192.0.2.2'));

        $first = $this->add($menu, '192.0.2.1');
        $second = $this->add($menu, '192.0.2.2');
        $third = $this->add($menu, '192.0.2.3');
        self::assertSame([$first => 'old', $second => 'old', $third => 'old'], $this->comments());

        self::assertSame(2, $menu->update($two, ['comment' => 'new']));
        self::assertSame([$first => 'new', $second => 'new', $third => 'old'], $this->comments());

        self::assertSame(2, $menu->delete($two));
        self::assertSame([$third => 'old'], $this->comments());
    }

    /**
     * RouterOS changes the items one by one and only then reports the one it does not know; the API does the same.
     */
    public function testUnknownIdIsReportedAfterTheKnownItemWasChanged(): void
    {
        $transport = $this->rest();
        $menu = (new Client($transport))->menu(self::ADDRESS_LIST);
        $known = $this->add($menu, '192.0.2.1');
        $other = $this->add($menu, '192.0.2.2');

        try {
            $menu->run('set', ['.id' => $known . ',*FFFFF', 'comment' => 'new']);
            self::fail('The unknown ID was accepted');
        } catch (TrapException $e) {
            self::assertSame('Not Found', $e->getMessage());
        }

        self::assertTrue($transport->isOpen());
        self::assertSame([$known => 'new', $other => 'old'], $this->comments());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function values(): iterable
    {
        yield 'UTF-8' => ['Příliš žluťoučký ✓ 😀'];
        yield 'windows-1250' => ["cp1250 \xF8\x9A\xEC"];
        yield 'every byte from 0x80' => [implode('', array_map(chr(...), range(0x80, 0xFF)))];
        yield 'control characters' => [implode('', array_map(chr(...), range(0x01, 0x1F))) . "\x7F"];
        yield 'mixed with JSON syntax' => ["\xC5\x99 \xF8 \\u0041 \"q\" \x01"];
    }

    #[DataProvider('values')]
    public function testValueKeepsItsBytesInBothDirections(string $value): void
    {
        $menu = (new Client($this->rest()))->menu(self::ADDRESS_LIST);

        $menu->add(['list' => self::TAG, 'address' => '192.0.2.1', 'comment' => $value]);

        $stored = $this->api()->menu(self::ADDRESS_LIST)->print(Query::where('list', self::TAG), ['comment']);
        self::assertSame([['comment' => $value]], $stored);
        self::assertSame($stored, $menu->print(Query::where('comment', $value), ['comment']));
    }

    private function add(Menu $menu, string $address): string
    {
        $id = $menu->add(['list' => self::TAG, 'address' => $address, 'comment' => 'old']);
        self::assertNotNull($id);

        return $id;
    }

    /**
     * @return array<string, string> the comments of the items on the router, by `.id`
     */
    private function comments(): array
    {
        $rows = $this->api()->menu(self::ADDRESS_LIST)->print(Query::where('list', self::TAG), ['.id', 'comment']);
        $comments = [];
        foreach ($rows as $row) {
            $comments[$row['.id']] = $row['comment'];
        }

        return $comments;
    }
}
