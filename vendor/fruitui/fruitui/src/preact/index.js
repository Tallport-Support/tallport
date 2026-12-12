import { useEffect, useRef } from 'preact/hooks';
import { html } from 'htm/preact';
import { attach } from '../js/attach.js';
import { fruitListSelection } from '../js/list-selection.js';
import { fruitContextMenu, fruitMenu } from '../js/navigation.js';

/*
 * FruitUI's components for Preact: the markup, classes and behaviours of the Blade components, for
 * screens a script draws. Props follow the Blade props; a Blade slot is a prop holding nodes, and its
 * attributes, where Blade takes them, a `slots` entry ({ trailing: { title } }). Behaviours run
 * through attach(), on the element the component draws, for as long as it is drawn. Every other
 * prop goes to the component's element, as Blade's attributes do. Text the components show is the
 * host's, in its language: labels such as unreadLabel are props, in English by default.
 */

export { attach } from '../js/attach.js';
export { toast } from '../js/toast.js';
export { confirm } from '../js/confirm.js';
export { dialog } from '../js/remote-dialog.js';

const ACCENTS = ['blue', 'purple', 'pink', 'red', 'orange', 'yellow', 'green', 'graphite'];

const classes = (...names) => names.filter(Boolean).join(' ') || undefined;

function check(component, name, value, allowed) {
  if (!allowed.includes(value)) throw new Error(`FruitUI ${component} ${name} must be one of: ${allowed.join(', ')}.`);
}

function shortcutKey(shortcut) {
  return shortcut == null ? null : html`<kbd class="f-menu-item__shortcut" aria-hidden="true">${shortcut}</kbd>`;
}

/**
 * Runs a behaviour (fruitMenu, fruitContextMenu…) on the element `ref` names while the component is
 * drawn. `onChange(name, value)` hears the state it sets, such as a context menu's target.
 */
export function useBehaviour(ref, behaviour, onChange) {
  const latest = useRef(onChange);
  latest.current = onChange;
  useEffect(
    () => attach(ref.current, behaviour, { onChange: (name, value) => latest.current?.(name, value) }).destroy,
    [behaviour],
  );
}

export function Button({ variant = 'default', size = 'regular', type = 'button', class: extra, children, ...rest }) {
  check('Button', 'variant', variant, ['default', 'primary', 'danger', 'ghost']);
  check('Button', 'size', size, ['small', 'regular', 'large']);
  check('Button', 'type', type, ['button', 'submit', 'reset']);
  return html`<button
    type=${type}
    class=${classes('f-button', variant !== 'default' && `f-button--${variant}`, size !== 'regular' && `f-button--${size}`, extra)}
    ...${rest}
  >
    ${children}
  </button>`;
}

/** A badge; `variant="dot"` is a dot alone, named by its text (also its tooltip). */
export function Badge({ tone = 'neutral', variant = 'filled', dot = false, class: extra, children, ...rest }) {
  check('Badge', 'tone', tone, ['neutral', 'accent', 'success', 'warning', 'danger']);
  check('Badge', 'variant', variant, ['filled', 'outline', 'dot']);
  const toneClass = tone !== 'neutral' && `f-badge--${tone}`;
  if (variant === 'dot') {
    const name = String(children ?? '').trim();
    return html`<span
      role="img"
      aria-label=${name}
      title=${name}
      class=${classes('f-badge', toneClass, 'f-badge--dot', extra)}
      ...${rest}
    ></span>`;
  }
  return html`<span
    class=${classes('f-badge', toneClass, variant === 'outline' && 'f-badge--outline', extra)}
    ...${rest}
    >${dot && html`<span class="f-badge__dot" aria-hidden="true"></span>`}${children}</span
  >`;
}

/** A checkbox and its label; its props (value, checked, onChange, class…) go to the input, as in Blade. */
export function Checkbox({ children, ...rest }) {
  return html`<label class="f-check"
    ><input type="checkbox" role="checkbox" ...${rest} /><span>${children}</span></label
  >`;
}

/**
 * An item list. `selection="multiple"`: the items' checkboxes stay hidden, and Cmd/Ctrl+click,
 * Shift+click and Shift+arrows check them (fruitListSelection); keep each item's checkbox state in
 * the host's state, through its onChange.
 */
export function ItemList({ selection = 'none', class: extra, children, ...rest }) {
  check('ItemList', 'selection', selection, ['none', 'multiple']);
  const ref = useRef();
  const multiple = selection === 'multiple';
  useEffect(() => (multiple ? attach(ref.current, fruitListSelection).destroy : undefined), [multiple]);
  return html`<ul
    role="list"
    ref=${ref}
    class=${classes('f-item-list', extra)}
    data-fruit-selection=${multiple ? 'multiple' : undefined}
    ...${rest}
  >
    ${children}
  </ul>`;
}

/**
 * A row that is a destination: a real link. Slots: title (else children), leading, trailing (its
 * time), subtitle, preview and meta, with their attributes in `slots`. `mark` (an accent) needs a
 * markLabel naming it, so color is never the only cue; `unread` shows a dot and says unreadLabel.
 */
export function ItemLink({
  variant = 'quiet',
  current = false,
  mark = null,
  markLabel = null,
  unread = false,
  unreadLabel = 'Unread',
  title,
  leading,
  trailing,
  subtitle,
  preview,
  meta,
  slots = {},
  class: extra,
  children,
  ...rest
}) {
  check('ItemLink', 'variant', variant, ['quiet', 'filled']);
  if (typeof rest.href !== 'string') throw new Error('FruitUI ItemLink needs an href.');
  if (mark !== null) {
    check('ItemLink', 'mark', mark, ACCENTS);
    if (typeof markLabel !== 'string' || !markLabel.trim())
      throw new Error('FruitUI mark needs a markLabel naming it, such as the mailbox, so color is never the only cue.');
  }
  if (typeof unread !== 'boolean') throw new Error('FruitUI unread must be a boolean.');
  const slot = (name, className, content) =>
    content == null || content === false
      ? null
      : html`<span ...${slots[name]} class=${classes(className, slots[name]?.class)}>${content}</span>`;
  return html`<a
    aria-current=${current ? 'page' : undefined}
    data-fruit-mark=${mark ?? undefined}
    data-unread=${unread ? '' : undefined}
    class=${classes('f-item-row', variant === 'filled' && 'f-item-row--filled', extra)}
    ...${rest}
    >${slot('leading', 'f-item-row__leading', leading)}<span class="f-item-row__top"
      ><span class="f-item-row__title">${title ?? children}</span>${slot('trailing', 'f-item-row__time', trailing)}${
        unread &&
        html`<span class="f-item-row__unread" aria-hidden="true"></span><span class="f-sr-only">${unreadLabel}</span>`
      }</span
    >${slot('subtitle', 'f-item-row__subtitle', subtitle)}${slot('preview', 'f-item-row__preview', preview)}${slot(
      'meta',
      'f-item-row__meta',
      meta,
    )}${mark !== null && html`<span class="f-sr-only">${markLabel}</span>`}</a
  >`;
}

/** The row above a list: a leading control, the list's view tools (children) and the selection bar. */
export function ListHeader({ leading, selection, class: extra, children, ...rest }) {
  return html`<div class=${classes('f-list-header', extra)} ...${rest}>
    ${leading != null && html`<div class="f-list-header__leading">${leading}</div>`}
    <div class="f-list-header__tools">${children}</div>
    ${selection}
  </div>`;
}

/**
 * What to do with the selected items, hidden while none are. `template` says how many, with
 * :count and plural forms (":count selected|:count selected"), in the page's language.
 */
export function SelectionBar({
  count = 0,
  template = ':count selected',
  label = 'Selection',
  class: extra,
  children,
  ...rest
}) {
  const forms = template.split('|');
  const language = document.documentElement.lang || navigator.language || 'en';
  const form = forms.length > 1 && new Intl.PluralRules(language).select(count) !== 'one' ? forms[1] : forms[0];
  return html`<div
    role="region"
    aria-label=${label}
    class=${classes('f-selection-bar', extra)}
    data-count=${count}
    hidden=${count === 0}
    ...${rest}
  >
    <span class="f-selection-bar__count" role="status">${form.trim().replace(':count', String(count))}</span>
    ${children}
  </div>`;
}

/**
 * A menu button: its trigger (else the title and a chevron, with its attributes in triggerProps) and
 * its items, with fruitMenu's keyboard and placement.
 */
export function Menu({
  title = 'Actions',
  placement = 'below',
  trigger,
  triggerProps = {},
  class: extra,
  children,
  ...rest
}) {
  check('Menu', 'placement', placement, ['below', 'above']);
  const ref = useRef();
  useBehaviour(ref, fruitMenu);
  const { class: triggerClass, ...triggerRest } = triggerProps;
  return html`<details
    ref=${ref}
    class=${classes('f-menu', placement === 'above' && 'f-menu--above', extra)}
    ...${rest}
  >
    <summary role="button" aria-haspopup="menu" class=${classes('f-button', triggerClass)} ...${triggerRest}>
      ${trigger ?? html`${title}<span class="f-menu__chevron" aria-hidden="true"></span>`}
    </summary>
    <div class="f-menu__items" role="menu" aria-label=${title}>${children}</div>
  </details>`;
}

export function MenuItem({ variant = 'default', shortcut = null, class: extra, children, ...rest }) {
  check('MenuItem', 'variant', variant, ['default', 'danger']);
  return html`<button
    type="button"
    role="menuitem"
    tabindex="-1"
    class=${classes('f-menu-item', variant === 'danger' && 'f-menu-item--danger', extra)}
    ...${rest}
  >
    ${children}${shortcutKey(shortcut)}
  </button>`;
}

export function MenuLink({ shortcut = null, class: extra, children, ...rest }) {
  if (typeof rest.href !== 'string') throw new Error('FruitUI MenuLink needs an href.');
  return html`<a role="menuitem" tabindex="-1" class=${classes('f-menu-item', extra)} ...${rest}
    >${children}${shortcutKey(shortcut)}</a
  >`;
}

function MenuChoice(role, { checked = false, shortcut = null, class: extra, children, ...rest }) {
  if (typeof checked !== 'boolean') throw new Error('FruitUI menu choices are checked or not: a boolean.');
  return html`<button
    type="button"
    role=${role}
    aria-checked=${checked ? 'true' : 'false'}
    tabindex="-1"
    class=${classes('f-menu-item', extra)}
    ...${rest}
  >
    ${children}${shortcutKey(shortcut)}
  </button>`;
}

export const MenuRadio = props => MenuChoice('menuitemradio', props);
export const MenuCheckbox = props => MenuChoice('menuitemcheckbox', props);

export function MenuGroup({ label, class: extra, children, ...rest }) {
  if (typeof label !== 'string' || !label.trim()) throw new Error('FruitUI MenuGroup needs a label.');
  return html`<div role="group" aria-label=${label} class=${classes('f-menu__group', extra)} ...${rest}>
    <div class="f-menu__group-label" aria-hidden="true">${label}</div>
    ${children}
  </div>`;
}

export function MenuSeparator({ class: extra, ...rest }) {
  return html`<div role="separator" class=${classes('f-menu__separator', extra)} ...${rest}></div>`;
}

/**
 * A menu for its parent element, opened by a secondary click, Shift+F10 or the context-menu key
 * (fruitContextMenu). With `targets` (a selector), one menu serves every matching element within
 * its parent, such as a list's rows: `onTarget(element)` says which it opens for, before it shows,
 * so its items can follow.
 */
export function ContextMenu({ title = 'Actions', targets = null, onTarget, class: extra, children, ...rest }) {
  const ref = useRef();
  useBehaviour(ref, fruitContextMenu, (name, value) => {
    if (name === 'target') onTarget?.(value);
  });
  return html`<div
    ref=${ref}
    role="menu"
    aria-label=${title}
    class=${classes('f-menu__items', 'f-context-menu', extra)}
    data-fruit-targets=${targets ?? undefined}
    hidden
    ...${rest}
  >
    ${children}
  </div>`;
}

export function EmptyState({ icon, title, actions, class: extra, children, ...rest }) {
  return html`<div class=${classes('f-empty-state', extra)} ...${rest}>
    ${icon != null && html`<span class="f-empty-state__icon">${icon}</span>`}
    ${title != null && html`<div class="f-empty-state__title">${title}</div>`}
    <div class="f-empty-state__description">${children}</div>
    ${actions != null && html`<div class="f-empty-state__actions">${actions}</div>`}
  </div>`;
}
