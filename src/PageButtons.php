<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Html;

/**
 * The page buttons of a numbered list (I949, report #2061): First, Previous, "2 of 8", Next and Last
 * together in the middle, drawn above the list and again below it. All five are always there, so
 * nothing moves under the pointer from one page to the next; the ones with nowhere to go are greyed
 * out and are not links. On a phone First and Last are arrows (style.css .page-buttons), with the
 * same names for a screen reader.
 *
 * The Players page, its leaderboards and a player's page of buddies draw it (PlayerPages);
 * players/players.js swaps the list in place on .page-buttons a and keeps the focus on the same button.
 */
final class PageButtons
{
    /** @param \Closure(int): string $link a page's address @param string $where 'top' or 'bottom' */
    public static function html(int $page, int $pages, \Closure $link, string $where): string
    {
        if ($pages < 2) {
            return '';
        }
        $out = '    <nav class="page-buttons" data-where="' . Html::attr($where) . '" aria-label="' . ($where === 'top' ? 'Pages' : 'Pages, below the list') . '" tabindex="-1">'
            . self::button('first', '<span class="pb-word">First</span><span class="pb-arrow" aria-hidden="true">&laquo;</span>', $page > 1 ? $link(1) : null, 'First page')
            . self::button('prev', 'Previous', $page > 1 ? $link($page - 1) : null, 'Previous page')
            . '<span class="pb-at"><span class="players-sr">Page </span>' . number_format($page) . ' of ' . number_format($pages) . '</span>'
            . self::button('next', 'Next', $page < $pages ? $link($page + 1) : null, 'Next page')
            . self::button('last', '<span class="pb-word">Last</span><span class="pb-arrow" aria-hidden="true">&raquo;</span>', $page < $pages ? $link($pages) : null, 'Last page');
        return $out . "</nav>\n";
    }

    /** One button: a link, or a greyed out one that goes nowhere. */
    private static function button(string $which, string $label, ?string $href, string $name): string
    {
        $common = ' class="pb" data-pb="' . $which . '" aria-label="' . $name . '"';
        if ($href === null) {
            return '<a' . $common . ' role="link" aria-disabled="true">' . $label . '</a>';
        }
        return '<a' . $common . ' href="' . Html::attr($href) . '"' . (in_array($which, ['prev', 'next'], true) ? ' rel="' . $which . '"' : '') . '>' . $label . '</a>';
    }
}
