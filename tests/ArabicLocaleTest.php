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

    public function testEveryPaidOrderMessageHasAnArabicEntry(): void
    {
        $constants = (new ReflectionClass(Registrar_Adapter_Enom::class))->getConstants();
        $messages = array_filter($constants, static fn ($value, $name): bool => str_starts_with((string) $name, 'MSG_'), ARRAY_FILTER_USE_BOTH);
        self::assertCount(6, $messages);

        $entries = self::entries();
        foreach ($messages as $name => $msgid) {
            self::assertArrayHasKey($msgid, $entries, $name);
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $entries[$msgid], $name);
            foreach ([':command', ':domain'] as $placeholder) {
                self::assertSame(substr_count($msgid, $placeholder), substr_count($entries[$msgid], $placeholder), $name . ' ' . $placeholder);
            }
        }
    }

    public function testEveryEntryKeepsItsPlaceholdersAndIsArabic(): void
    {
        $entries = self::entries();
        self::assertNotSame([], $entries);
        foreach ($entries as $msgid => $msgstr) {
            preg_match_all('/:[a-z_]+\b/', $msgid, $ids);
            preg_match_all('/:[a-z_]+\b/', $msgstr, $strs);
            $want = $ids[0];
            $got = $strs[0];
            sort($want);
            sort($got);
            self::assertSame($want, $got, $msgid);
            self::assertMatchesRegularExpression('/\p{Arabic}/u', $msgstr, $msgid);
        }
    }

    public function testThePackageShipsThePoFile(): void
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/package.php') . ' 2>&1', $out, $exit);
        self::assertSame(0, $exit, implode("\n", $out));
        self::assertContains('docs/locale/ar_SA.po', $out);
        $zip = (string) file_get_contents(trim($out[0]));
        $po = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/docs/locale/ar_SA.po'));
        self::assertStringContainsString('docs/locale/ar_SA.po', $zip);
        self::assertStringContainsString($po, $zip, 'the packaged PO is the repository file, stored as is');
    }

    public function testThePoFileIsUtf8WithoutDuplicates(): void
    {
        $po = (string) file_get_contents(dirname(__DIR__) . '/docs/locale/ar_SA.po');
        self::assertTrue(mb_check_encoding($po, 'UTF-8'));
        self::assertStringContainsString('charset=UTF-8', $po);
        preg_match_all('/^msgid "(.+)"$/m', str_replace("\r\n", "\n", $po), $ids);
        self::assertSame(count($ids[1]), count(array_unique($ids[1])));
    }
}
