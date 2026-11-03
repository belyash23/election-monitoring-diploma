<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Sources\Value\VkCommunityAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VkCommunityAddressTest extends TestCase
{
    #[DataProvider('validAddresses')]
    public function testCanonicalization(string $url, string $key, ?int $vkId): void
    {
        $address = VkCommunityAddress::parse($url);
        self::assertSame($key, $address->key);
        self::assertSame($vkId, $address->vkId);
        self::assertStringStartsWith('https://vk.com/', $address->url);
    }
    public static function validAddresses(): iterable
    {
        yield ['https://vk.com/club123', 'group:123', 123];
        yield ['http://M.VK.COM/public00123/?from=search#wall', 'group:123', 123];
        yield ['vk.com/event123', 'group:123', 123];
        yield ['https://www.vk.ru/Example_school', 'domain:example_school', null];
    }

    #[DataProvider('invalidAddresses')]
    public function testProfilesMaterialsAndExternalAddressesAreRejected(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VkCommunityAddress::parse($url);
    }
    public static function invalidAddresses(): iterable
    {
        foreach (['https://vk.com/id123', 'https://vk.com/wall-123_45', 'https://vk.com/photo-123_45', 'https://vk.com/feed',
            'https://vk.com/club0', 'https://vk.com/club999999999999', 'https://example.org/club123',
            'https://vk.com.example.org/club123', 'https://vk.com@evil.test/club123', 'https://u:p@vk.com/club123',
            'https://vk.com:443/club123', 'https://vk.com/club123/other', 'javascript:alert(1)', ''] as $url) { yield [$url]; }
    }
}
