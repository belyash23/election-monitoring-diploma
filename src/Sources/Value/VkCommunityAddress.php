<?php

declare(strict_types=1);

namespace App\Sources\Value;

final readonly class VkCommunityAddress
{
    private function __construct(public string $key, public string $url, public ?int $vkId, public string $screenName) {}

    public static function parse(string $input): self
    {
        $input = trim($input);
        if (!preg_match('~^https?://~i', $input)) {
            $input = 'https://'.$input;
        }
        $parts = parse_url($input);
        $host = strtolower($parts['host'] ?? '');
        $slug = strtolower(trim($parts['path'] ?? '', '/'));
        if ($parts === false || strlen($input) > 2048 || !in_array($host, ['vk.com', 'www.vk.com', 'm.vk.com', 'vk.ru', 'www.vk.ru', 'm.vk.ru'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || !preg_match('/^[a-z0-9_][a-z0-9_.]{1,99}$/D', $slug)) {
            throw new \InvalidArgumentException('Укажите URL сообщества, например https://vk.com/club123.');
        }
        if (preg_match('/^(?:club|public|event)([0-9]+)$/D', $slug, $matches)) {
            $digits = ltrim($matches[1], '0');
            if ($digits === '' || strlen($digits) > 10 || (int) $digits > 2147483647) {
                throw new \InvalidArgumentException('Некорректный идентификатор сообщества.');
            }
            $id = (int) $digits;
            return new self('group:'.$id, 'https://vk.com/club'.$id, $id, 'club'.$id);
        }
        if (preg_match('/^(?:id|wall|photo|video|album|topic|app|page|market|story|clip)[-0-9_]/', $slug)
            || in_array($slug, ['feed', 'im', 'friends', 'groups', 'login', 'join', 'search', 'away.php', 'settings', 'docs', 'video', 'photo', 'wall', 'albums', 'pages', 'audio', 'clips', 'stories', 'id', 'club', 'public', 'event'], true)) {
            throw new \InvalidArgumentException('Нужна ссылка на сообщество. Личные профили и ссылки на материалы не поддерживаются.');
        }
        return new self('domain:'.$slug, 'https://vk.com/'.$slug, null, $slug);
    }
}
