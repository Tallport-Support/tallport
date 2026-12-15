const visible = element => Boolean(element?.isConnected && element.getClientRects().length);

/**
 * The rows that lead to a level: link rows of a Form Section, Sidebar Items and Item Links. Other
 * current links, such as a Pagination's page or a Section Nav's tab, aren't the way down.
 */
const leading = 'a:is(.f-form-row--link, .f-sidebar__item, .f-item-row)';
const currentRow = `${leading}[aria-current]:not([aria-current="false"])`;

/** The rows leading to the open levels, and the levels themselves: what navigating changes. */
const openPath = root => [...root.querySelectorAll(currentRow)].map(row => row.getAttribute('href'));
const levels = root =>
  [...root.querySelectorAll('.f-drilldown__column')].map(
    level => `${level.getAttribute('aria-labelledby')} ${level.classList.contains('f-drilldown__column--optional')}`,
  );

/**
 * Each level shows the row that leads to the next one: a current row scrolled out of its level's view
 * (a long list after a page load) comes to the middle of the level. Only the level scrolls, not the page.
 */
const revealCurrentRows = root => {
  for (const level of root.querySelectorAll('.f-drilldown__column')) {
    const row = level.querySelector(currentRow);
    const scroller = row?.closest('.f-pane__scroll, .f-pane--scroll');
    if (!scroller || !level.contains(scroller) || !visible(row)) continue;
    const view = scroller.getBoundingClientRect();
    const box = row.getBoundingClientRect();
    if (box.top >= view.top && box.bottom <= view.bottom) continue;
    scroller.scrollTop += box.top + box.height / 2 - (view.top + view.height / 2);
  }
};

/**
 * Keeps each level's current row in view, also after a page load, and focus in view as a
 * Drill-Down's levels change, whoever changes them (Alpine, a Livewire morph). The row that opened a
 * level keeps focus while it's still shown. Where focus went out of view, it moves to the deepest
 * level's title; going back, to the row that leads where you were. Other updates, such as a morph
 * after a field's change, leave focus alone, and so do the first levels of one that starts busy
 * (aria-busy="true": drawn before what it shows is known), as a page that loads takes no focus.
 */
export function fruitDrilldown() {
  let observer, frame;
  return {
    init() {
      const root = this.$el;
      let path = openPath(root);
      let state = JSON.stringify([path, levels(root)]);
      let starting = root.getAttribute('aria-busy') === 'true';
      const settle = () => {
        frame = null;
        const first = starting;
        starting &&= root.getAttribute('aria-busy') === 'true';
        const from = path;
        path = openPath(root);
        const next = JSON.stringify([path, levels(root)]);
        if (next === state) return;
        state = next;
        revealCurrentRows(root);
        if (first) return;
        const active = document.activeElement;
        if (active && active !== document.body && (!root.contains(active) || visible(active))) return;
        // Back: the open path got shorter along the same way.
        const back = path.length < from.length && path.every((href, index) => href === from[index]);
        const row = [...root.querySelectorAll(`.f-drilldown__column ${leading}[href]`)]
          .filter(link => visible(link) && !link.closest('.f-drilldown__header'))
          .filter(link => from.includes(link.getAttribute('href')))
          .at(-1);
        const title = [...root.querySelectorAll('.f-drilldown__title')].filter(visible).at(-1);
        (back ? (row ?? title) : (title ?? row))?.focus({ preventScroll: true });
      };
      requestAnimationFrame(() => revealCurrentRows(root));
      observer = new MutationObserver(() => {
        frame ??= requestAnimationFrame(settle);
      });
      observer.observe(root, {
        subtree: true,
        childList: true,
        attributes: true,
        attributeFilter: ['aria-current', 'class'],
      });
    },
    destroy() {
      observer?.disconnect();
      cancelAnimationFrame(frame);
    },
  };
}
