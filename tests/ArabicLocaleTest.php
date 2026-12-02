<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ArabicLocaleTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private static function entries(): array
    {
        $po = (string) file_get_contents(dirname(__DIR__) . '/docs/locale/ar_SA.po');
        preg_match_all('/^msgid "(.*)"\nmsgstr "(.*)"$/m', str_replace("\r\n", "\n", $po), $matches, PREG_SET_ORDER);
        $entries = [];
        foreach ($matches as [, $id, $str]) {
            if ($id !== '') {
                $entries[stripcslashes($id)] = stripcslashes($str);
            }
        }

        return $entries;
    }

    public function testEveryPremiumMessageHasAnArabicEntry(): void
    {
        $adapter = (string) file_get_contents(dirname(__DIR__) . '/src/library/Registrar/Adapter/Enom.php');
        preg_match_all("/Registrar_Exception\\('((?:Premium domain|The premium status)[^']*)'/", $adapter, $matches);
        $msgids = array_values(array_unique($matches[1]));
        self::assertCount(3, $msgids);

        $entries = self::entries();
        foreach ($msgids as $msgid) {
            self::assertArrayHasKey($msgid, $entries, $msgid);
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $entries[$msgid], $msgid);
            self::assertSame(substr_count($msgid, ':url'), substr_count($entries[$msgid], ':url'), $msgid);
        }
    }

    public function testThePoFileIsUtf8WithoutDuplicates(): void
    {
        $po = (string) file_get_contents(dirname(__DIR__) . '/docs/locale/ar_SA.po');
        self::assertTrue(mb_check_encoding($po, 'UTF-8'));
        self::assertStringContainsString('charset=UTF-8', $po);
        preg_match_all('/^msgid "(.+)"$/m', $po, $ids);
        self::assertSame(count($ids[1]), count(array_unique($ids[1])));
    }
}
