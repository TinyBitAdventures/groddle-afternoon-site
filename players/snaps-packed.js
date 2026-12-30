/**
 * The snaps grids packed (Austin 2026-12-30): a day's snaps on /snaps/, and a player's own, have pictures of every shape, and
 * in plain rows a tall one left a hole under each short one beside it. Each card goes under the shortest column instead, in
 * the page's order, so the newest stay on top and Tab still goes through them in order.
 *
 * The columns are the stylesheet's (.profile-snaps' auto-fill); this only sets where each card stands in them. The pictures
 * say their size in the page, so nothing moves as they load. One column, or no script: the plain grid.
 */
(() => {
  /** PURE: each card's column and top, and how tall the whole is. `heights` in order. */
  const pack = (heights, columns, gap) => {
    const ends = new Array(columns).fill(0);
    const at = heights.map((h) => {
      // The first of the shortest, with a pixel of doubt: cards of one shape stay side by side.
      const low = Math.min(...ends);
      const column = ends.findIndex((e) => e - low < 1);
      const top = ends[column];
      ends[column] = top + h + gap;
      return { column, top };
    });
    return { at, height: heights.length ? Math.max(...ends) - gap : 0 };
  };

  function lay(list) {
    const cards = [...list.children];
    const style = getComputedStyle(list);
    const widths = style.gridTemplateColumns.split(' ').map(parseFloat);
    const gap = parseFloat(style.columnGap) || 0;
    const packed = widths.length > 1 && cards.length > 1 && widths.every((w) => w > 0);
    list.classList.toggle('is-packed', packed);
    for (const card of cards) {
      card.style.width = packed ? `${widths[0]}px` : '';
      if (!packed) card.style.left = card.style.top = '';
    }
    if (!packed) {
      list.style.height = '';
      return;
    }
    const { at, height } = pack(cards.map((card) => card.getBoundingClientRect().height), widths.length, gap);
    cards.forEach((card, i) => {
      card.style.left = `${at[i].column * (widths[0] + gap)}px`;
      card.style.top = `${at[i].top}px`;
    });
    list.style.height = `${height}px`;
  }

  if (typeof module === 'object') module.exports = { pack };
  if (typeof document === 'undefined') return;
  for (const list of document.querySelectorAll('.profile-snaps')) {
    let width = -1;
    const again = () => {
      width = list.clientWidth;
      lay(list);
    };
    again();
    // The window's width, and a caption that takes another line once the page's font is in.
    if (typeof ResizeObserver === 'function') new ResizeObserver(() => list.clientWidth !== width && again()).observe(list);
    document.fonts?.ready?.then(again);
  }
})();
