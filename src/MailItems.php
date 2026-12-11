<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Html;

/**
 * What the Mailbox (MailPages) says and shows for an item in a letter: its name from the trade table
 * (Economy: "Cherry", "Cherries"), else the encyclopedia the game builds (HomeLayout::itemNames), else
 * its class made readable; its pack icon from the built game (assets/sprites/icons/<class>.webp and the
 * sharper @3x beside it, the art the encyclopedia and the game's pack show), else a plain round
 * placeholder; and its encyclopedia page when the build has one. Only files under the static root are
 * named, and only for a class that is a class id.
 */
final class MailItems
{
    /** @var array<string, string>|null */
    private ?array $names = null;

    public function __construct(private readonly string $root)
    {
    }

    /** "Cherry" / "Cherries". */
    public function name(string $class, int $n): string
    {
        $economy = Economy::shared();
        if ($economy->tradeable($class)) {
            return $economy->name($class, $n);
        }
        $this->names ??= HomeLayout::itemNames($this->root);
        return $this->names[$class] ?? self::plainName($class);
    }

    /** "3 Cherries", "1 Pick". */
    public function label(string $class, int $n): string
    {
        return number_format($n) . ' ' . $this->name($class, $n);
    }

    /** The pack icon as an img (with its @3x twin), or a placeholder when the build has none. */
    public function icon(string $class, int $size, string $cls): string
    {
        $file = self::isClass($class) ? '/assets/sprites/icons/' . $class . '.webp' : null;
        if ($file === null || !is_file($this->root . $file)) {
            return '<span class="' . Html::attr($cls) . ' cmail-noicon" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true"></span>';
        }
        $sharp = '/assets/sprites/icons/' . $class . '@3x.webp';
        return '<img class="' . Html::attr($cls) . '" src="' . Html::attr($file) . '"'
            . (is_file($this->root . $sharp) ? ' srcset="' . Html::attr($sharp) . ' 3x"' : '')
            . ' alt="" width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" />';
    }

    /** The item's encyclopedia page, when the build has one. */
    public function page(string $class): ?string
    {
        return self::isClass($class) && is_file($this->root . '/encyclopedia/items/' . $class . '/index.html') ? '/encyclopedia/items/' . $class . '/' : null;
    }

    /** PURE: a class id made readable ("rook_head" -> "Rook head"). */
    public static function plainName(string $class): string
    {
        $words = trim(str_replace('_', ' ', $class));
        return $words === '' ? 'Something' : ucfirst($words);
    }

    private static function isClass(string $class): bool
    {
        return preg_match('/^[a-z0-9_]{1,64}$/', $class) === 1;
    }
}
