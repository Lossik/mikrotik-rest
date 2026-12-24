<?php

declare(strict_types=1);

namespace Lossik\Mikrotik\Rest\Tests\Live;

use Lossik\DeviceCommunication\Client;
use Lossik\DeviceCommunication\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

/**
 * `print` returns the same rows over REST as over the API.
 */
#[Group('live')]
#[Large]
final class ReadLiveTest extends LiveTestCase
{
    /** Properties that change between two prints. */
    private const VOLATILE = [
        'expires-after',
        'rx-byte',
        'tx-byte',
        'rx-packet',
        'tx-packet',
        'fp-rx-byte',
        'fp-tx-byte',
        'fp-rx-packet',
        'fp-tx-packet',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function menus(): iterable
    {
        yield 'counters' => ['/interface'];
        yield 'lists in values' => ['/user/group'];
        yield 'many rows' => ['/queue/type'];
        yield 'default items' => ['/ppp/profile'];
        yield 'certificates' => ['/certificate'];
        yield 'a menu without items' => ['/system/identity'];
    }

    #[DataProvider('menus')]
    public function testMenuHasTheSameRowsAsOverTheApi(string $menu): void
    {
        $expected = self::stable($this->api()->menu($menu)->print());

        self::assertNotSame([], $expected);
        self::assertSame($expected, self::stable((new Client($this->rest()))->menu($menu)->print()));
    }

    /**
     * No query selects all of the four items: that is what a query lost on the way would do.
     *
     * @return iterable<string, array{Query, list<string>}>
     */
    public static function queries(): iterable
    {
        $first = Query::where('address', '192.0.2.1');
        yield 'where, the value with =' => [Query::where('comment', 'b=c'), ['192.0.2.2']];
        yield 'where, an empty value' => [Query::where('comment', ''), []];
        yield 'has' => [Query::and($first, Query::has('comment')), ['192.0.2.1']];
        yield 'has, not present' => [Query::has('nosuch'), []];
        yield 'hasNot' => [Query::and($first, Query::hasNot('timeout')), ['192.0.2.1']];
        yield 'less' => [Query::less('address', '192.0.2.2'), ['192.0.2.1']];
        yield 'greater' => [Query::greater('address', '192.0.2.2'), ['192.0.2.9', '192.0.2.200']];
        yield 'not' => [Query::not(Query::where('comment', 'a')), ['192.0.2.2', '192.0.2.9', '192.0.2.200']];
        yield 'or of three' => [
            Query::or($first, Query::where('comment', 'b=c'), Query::where('comment', "two\nlines")),
            ['192.0.2.1', '192.0.2.2', '192.0.2.9'],
        ];
        yield 'nested' => [
            Query::and(
                Query::where('list', self::TAG),
                Query::not(Query::or(Query::where('comment', 'a'), Query::has('nosuch'))),
            ),
            ['192.0.2.2', '192.0.2.9', '192.0.2.200'],
        ];
    }

    /**
     * @param list<string> $addresses
     */
    #[DataProvider('queries')]
    public function testQuerySelectsTheSameRowsAsOverTheApi(Query $query, array $addresses): void
    {
        $this->cleanUpAfter(self::ADDRESS_LIST, Query::where('list', self::TAG));
        $items = $this->api()->menu(self::ADDRESS_LIST);
        $comments = ['192.0.2.1' => 'a', '192.0.2.2' => 'b=c', '192.0.2.9' => "two\nlines", '192.0.2.200' => 'd'];
        foreach ($comments as $address => $comment) {
            $items->add(['list' => self::TAG, 'address' => $address, 'comment' => $comment]);
        }

        $rows = (new Client($this->rest()))->menu(self::ADDRESS_LIST)->print($query);

        self::assertSame($addresses, array_column($rows, 'address'));
        self::assertSame(self::stable($items->print($query)), self::stable($rows));
    }

    /**
     * The rows without the volatile properties; the order of the properties differs between REST and the API.
     *
     * @param list<array<string, string>> $rows
     * @return list<array<string, string>>
     */
    private static function stable(array $rows): array
    {
        return array_map(static function (array $row): array {
            $row = array_diff_key($row, array_flip(self::VOLATILE));
            ksort($row);

            return $row;
        }, $rows);
    }
}
