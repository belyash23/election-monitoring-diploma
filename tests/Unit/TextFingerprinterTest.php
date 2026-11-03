<?php

declare(strict_types=1);
namespace App\Tests\Unit;

use App\Publications\Service\TextFingerprinter;
use App\Publications\Service\TextNormalizer;
use App\Publications\Value\TextFingerprint;
use PHPUnit\Framework\TestCase;

final class TextFingerprinterTest extends TestCase
{
    public function testUnicodeWhitespacePunctuationAndCaseAreDeterministic(): void
    {
        $normalizer = new TextNormalizer();
        self::assertSame('народная программа школа', $normalizer->normalize("  НАРОДНАЯ\u{A0}программа — «Школа»!\r\n"));
        self::assertSame('ёлка abc', $normalizer->normalize("е\u{0308}лка ＡＢＣ"));
        self::assertSame('единая россия', $normalizer->normalize("Единая\u{200B}Россия"));
        $text = $normalizer->normalize('Тест, несколько слов.'); self::assertSame($text, $normalizer->normalize($text));
    }
    public function testFingerprintContainsOnlyTechnicalValuesAndExactNormalizedSha(): void
    {
        $service = new TextFingerprinter(new TextNormalizer());
        $a = $service->fingerprint('ПРИВЕТ, мир!'); $b = $service->fingerprint('привет мир');
        self::assertEquals($a, $b); self::assertSame(hash('sha256', 'привет мир'), $a->sha256);
        self::assertSame(2, $a->tokenCount); self::assertSame(10, $a->charCount); self::assertCount(8, $a->bands());
        self::assertSame('nfkc1_sim64w1', TextFingerprint::VERSION); self::assertStringNotContainsString('привет', serialize($a));
    }
    public function testSingleFeatureAndEmptyTextHaveKnownSimHashes(): void
    {
        $service = new TextFingerprinter(new TextNormalizer());
        self::assertSame(substr(hash('sha256', 'w:hello'), 0, 16), $service->fingerprint('HELLO')->simHash);
        self::assertSame('0000000000000000', $service->fingerprint('')->simHash);
        self::assertSame(0, $service->fingerprint('...')->charCount);
    }
    public function testHammingDistanceIncludesHighBitsWithoutSignedIntegerOverflow(): void
    {
        $service = new TextFingerprinter(new TextNormalizer());
        self::assertSame(64, $service->distance('ffffffffffffffff', '0000000000000000'));
        self::assertSame(1, $service->distance('8000000000000000', '0000000000000000'));
        self::assertSame(0, $service->distance('0123456789abcdef', '0123456789abcdef'));
        $this->expectException(\InvalidArgumentException::class); $service->distance('wrong', '0000000000000000');
    }
    public function testSmallEditOfLongTextHasSmallDistance(): void
    {
        $service = new TextFingerprinter(new TextNormalizer());
        $words = array_map(fn ($i) => 'слово'.$i, range(0, 99)); $a = $service->fingerprint(implode(' ', $words));
        $words[50] = 'изменение'; $b = $service->fingerprint(implode(' ', $words));
        self::assertNotSame($a->sha256, $b->sha256); self::assertLessThanOrEqual(7, $service->distance($a->simHash, $b->simHash));
    }
    public function testInvalidUtf8IsRejectedWithoutEchoingInput(): void
    {
        $this->expectException(\InvalidArgumentException::class); $this->expectExceptionMessage('Invalid text encoding.');
        (new TextNormalizer())->normalize("secret\xff");
    }
}
