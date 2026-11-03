<?php

declare(strict_types=1);
namespace App\Publications\Service;

use App\Publications\Value\TextFingerprint;

final class TextFingerprinter
{
    public function __construct(private TextNormalizer $normalizer) {}
    public function fingerprint(#[\SensitiveParameter] string $text): TextFingerprint
    {
        $normalized = $this->normalizer->normalize($text);
        preg_match_all('/[\p{L}\p{N}]+/u', $normalized, $matches);
        $tokens = $matches[0]; $features = [];
        foreach (array_count_values($tokens) as $token => $count) { $features['w:'.$token] = min(3, $count); }
        for ($i = 0, $n = count($tokens) - 2; $i < $n; ++$i) {
            $feature = 's:'.$tokens[$i].' '.$tokens[$i + 1].' '.$tokens[$i + 2];
            $features[$feature] = min(4, ($features[$feature] ?? 0) + 2);
        }
        $vector = array_fill(0, 64, 0);
        foreach ($features as $feature => $weight) {
            $bytes = substr(hash('sha256', $feature, true), 0, 8);
            for ($bit = 0; $bit < 64; ++$bit) { $vector[$bit] += (ord($bytes[intdiv($bit, 8)]) & (1 << (7 - ($bit % 8)))) ? $weight : -$weight; }
        }
        $hash = '';
        for ($byte = 0; $byte < 8; ++$byte) {
            $value = 0;
            for ($bit = 0; $bit < 8; ++$bit) { if ($vector[$byte * 8 + $bit] > 0) { $value |= 1 << (7 - $bit); } }
            $hash .= sprintf('%02x', $value);
        }
        return new TextFingerprint(hash('sha256', $normalized), $hash, mb_strlen($normalized, 'UTF-8'), count(array_unique($tokens)));
    }

    public function distance(string $a, string $b): int
    {
        if (!preg_match('/^[0-9a-f]{16}$/D', $a) || !preg_match('/^[0-9a-f]{16}$/D', $b)) { throw new \InvalidArgumentException('Expected 64-bit hexadecimal fingerprints.'); }
        $popcount = [0,1,1,2,1,2,2,3,1,2,2,3,2,3,3,4]; $distance = 0;
        for ($i = 0; $i < 16; ++$i) { $distance += $popcount[hexdec($a[$i]) ^ hexdec($b[$i])]; }
        return $distance;
    }
}
