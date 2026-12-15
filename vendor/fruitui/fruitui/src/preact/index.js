import { toChildArray } from 'preact';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'preact/hooks';
import { html } from 'htm/preact';
import { attach } from '../js/attach.js';
import { fruitListSelection } from '../js/list-selection.js';
import { fruitContextMenu, fruitFloatingDisclosure, fruitMenu, fruitTooltip } from '../js/navigation.js';
import { fruitCombobox, fruitTokenField } from '../js/selection.js';
import { fruitDatePicker } from '../js/pickers.js';
import { fruitHistory } from '../js/history.js';
import { fruitMore } from '../js/more.js';
import { fruitAutocomplete } from '../js/autocomplete.js';
import { fruitCopy } from '../js/copy.js';
import { fruitSplitter } from '../js/splitter.js';
import { fruitDrilldown } from '../js/drilldown.js';
import { fruitToast } from '../js/toast.js';
import { fruitConfirmer } from '../js/confirm.js';

/*
 * FruitUI's components for Preact: the markup, classes and behaviours of the Blade components, for
 * screens a script draws. Props follow the Blade props; a Blade slot is a prop holding nodes, and its
 * attributes, where Blade takes them, a `slots` entry ({ trailing: { title } }). Behaviours run
 * through attach(), on the element the component draws, for as long as it is drawn. Every other
 * prop goes to the component's element, as Blade's attributes do. Text the components show is the
 * host's, in its language: labels such as unreadLabel are props, in English by default. A page without
 * the Alpine plugin calls listen() once, for busy buttons, disabled controls and dialogs.
 */

export { attach } from '../js/attach.js';
export { copyText } from '../js/copy.js';
export { toast } from '../js/toast.js';
export { confirm } from '../js/confirm.js';
export { dialog } from '../js/remote-dialog.js';
export { listen } from '../js/listen.js';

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

/**
 * Runs a behaviour as useBehaviour does and keeps the state it sets (Show More's `overflowing`, a
 * history's `awayFromLatest`) in the component's state, for the markup that follows it. Returns
 * that state and a ref to the behaviour, whose methods the component calls. `effect` says when it
 * attaches: an outlet, as soon as it's drawn (useLayoutEffect), to miss nothing said right after.
 */
function useBehaviourState(ref, behaviour, initial, effect = useEffect) {
  const [state, setState] = useState(initial);
  const attached = useRef(null);
  effect(() => {
    const handle = attach(ref.current, behaviour, {
      onChange: (name, value) =>
        setState(previous =>
          name in previous && previous[name] !== value ? { ...previous, [name]: value } : previous,
        ),
    });
    attached.current = handle.state;
    return () => {
      attached.current = null;
      handle.destroy();
    };
  }, [behaviour]);
  return [state, attached];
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

/**
 * A compact value; `remove` (the remove button's accessible label) adds the button, its other
 * attributes (onClick) in slots.remove.
 */
export function Chip({ remove = null, slots = {}, class: extra, children, ...rest }) {
  const { class: removeClass, ...removeRest } = slots.remove ?? {};
  return html`<span class=${classes('f-chip', extra)} ...${rest}
    ><span>${children}</span>${
      remove != null &&
      html`<button type="button" class=${classes('f-chip__remove', removeClass)} aria-label=${remove} ...${removeRest}>
        <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
          <path d="M18 6 6 18" />
          <path d="m6 6 12 12" />
        </svg>
      </button>`
    }</span
  >`;
}

/** A checkbox and its label; its props (value, checked, onChange, class…) go to the input, as in Blade. */
export function Checkbox({ children, ...rest }) {
  return html`<label class="f-check"
    ><input type="checkbox" role="checkbox" ...${rest} /><span>${children}</span></label
  >`;
}

/**
 * An animated list's items: those there are, and those just gone, which stay for their leave where
 * and as they were, inert: they fade while the rows below close up. Gone at once: an item out of
 * view, and every item with reduced motion.
 */
function Leaving({ list, onEmptied, children }) {
  const items = toChildArray(children);
  const keys = new Set(items.map(item => item.key));
  const drawn = useRef([]);
  const leaving = useRef(new Map());
  const filled = useRef(false);
  const [, redraw] = useState(0);
  const all = [...items];
  if (drawn.current.some(item => !keys.has(item.key)) && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
    let place = 0;
    for (const item of drawn.current) {
      if (keys.has(item.key)) place = all.findIndex(other => other.key === item.key) + 1;
      else all.splice(place++, 0, item);
    }
  }
  const left = key => {
    leaving.current.delete(key);
    drawn.current = drawn.current.filter(item => item.key !== key);
    redraw(count => count + 1);
  };
  useLayoutEffect(() => {
    drawn.current = all;
    all.forEach(({ key }, index) => {
      const leave = leaving.current.get(key);
      if (keys.has(key)) {
        if (!leave) return;
        // Back again (Undo): as it was.
        leaving.current.delete(key);
        leave.cancel();
        list.current.children[index].inert = false;
        list.current.children[index].style.overflow = '';
      } else if (!leave) {
        const item = list.current.children[index];
        const { top, bottom, height } = item.getBoundingClientRect();
        if (bottom <= 0 || top >= innerHeight) return left(key);
        item.inert = true;
        item.style.overflow = 'clip';
        const animation = item.animate(
          [
            { height: `${height}px`, opacity: 1 },
            { height: 0, opacity: 0 },
          ],
          { duration: 220, easing: 'ease', fill: 'forwards' },
        );
        animation.onfinish = () => left(key);
        leaving.current.set(key, animation);
      }
    });
    if (filled.current && !all.length) onEmptied?.();
    filled.current = all.length > 0;
  });
  return all;
}

/**
 * An item list. `selection="multiple"`: the items' checkboxes stay hidden, and Cmd/Ctrl+click,
 * Shift+click and Shift+arrows check them (fruitListSelection); keep each item's checkbox state in
 * the host's state, through its onChange. `animated`: an item that goes fades while the rows below
 * close up, instead of the list jumping; `onEmptied` is called once the last one has left. Each
 * child is then one li with a key, and the list has a key of its own for what it shows (a folder,
 * a filter), so that showing something else is no leave.
 */
export function ItemList({ selection = 'none', animated = false, onEmptied, class: extra, children, ...rest }) {
  check('ItemList', 'selection', selection, ['none', 'multiple']);
  check('ItemList', 'animated', animated, [true, false]);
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
    ${animated ? html`<${Leaving} list=${ref} onEmptied=${onEmptied}>${children}<//>` : children}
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

/** A person's picture, or their initials (children); decorative unless a label names it. */
export function Avatar({ src = null, label = null, class: extra, children, ...rest }) {
  const named = typeof label === 'string' && label.trim() !== '';
  if (src != null)
    return html`<span class=${classes('f-avatar', extra)} aria-hidden=${named ? undefined : 'true'} ...${rest}
      ><img src=${src} alt=${named ? label : ''}
    /></span>`;
  return html`<span
    class=${classes('f-avatar', extra)}
    role=${named ? 'img' : undefined}
    aria-label=${named ? label : undefined}
    aria-hidden=${named ? undefined : 'true'}
    ...${rest}
    >${children}</span
  >`;
}

/** Notifications under a heading, such as Today: the heading and the list it names. */
export function NotificationGroup({ heading, class: extra, children, ...rest }) {
  return html`<h3 class="f-notifications__heading">${heading}</h3>
    <ol class=${classes('f-notifications', extra)} aria-label=${heading} ...${rest}>
      ${children}
    </ol>`;
}

/**
 * One notification: a link to what it's about (children, its props as the link's), with an
 * `avatar`, a `meta` line and a `badge` (its attributes in `slots.badge`), such as New for one not
 * read yet: read state stays in the application.
 */
export function Notification({ avatar, meta, badge, slots = {}, children, ...rest }) {
  if (typeof rest.href !== 'string') throw new Error('FruitUI Notification needs an href.');
  return html`<li class="f-notifications__item">
    ${avatar}<a ...${rest}>${children}${meta != null && meta !== false && html`<small>${meta}</small>`}</a>${
      badge != null &&
      badge !== false &&
      html`<span ...${slots.badge} class=${classes('f-badge', slots.badge?.class)}>${badge}</span>`
    }
  </li>`;
}

export function Alert({ tone = 'info', icon, actions, class: extra, children, ...rest }) {
  check('Alert', 'tone', tone, ['info', 'success', 'warning', 'danger']);
  return html`<div class=${classes('f-alert', `f-alert--${tone}`, extra)} ...${rest}>
    ${icon != null && html`<span class="f-alert__icon" aria-hidden="true">${icon}</span>`}
    <div class="f-alert__body">${children}</div>
    ${actions != null && html`<div class="f-alert__actions">${actions}</div>`}
  </div>`;
}

/** A separator, named by its text unless aria-label says more ("New" read as "New messages"). */
export function Divider({ tone = 'neutral', align = 'center', class: extra, children, ...rest }) {
  check('Divider', 'tone', tone, ['neutral', 'accent']);
  check('Divider', 'align', align, ['center', 'start']);
  const text = typeof children === 'string' ? children.trim() : '';
  const shown = children != null && children !== false && text !== '' ? children : null;
  if (shown == null && children != null && typeof children !== 'string')
    throw new Error('FruitUI Divider text is a string, so it names the separator.');
  return html`<div
    role="separator"
    aria-label=${rest['aria-label'] ?? (text || undefined)}
    class=${classes('f-divider', tone === 'accent' && 'f-divider--accent', align === 'start' && 'f-divider--start', extra)}
    ...${rest}
  >
    ${shown != null && html`<span aria-hidden="true">${shown}</span>`}
  </div>`;
}

export function Spinner({ class: extra, ...rest }) {
  return html`<span class=${classes('f-spinner', extra)} aria-hidden="true" ...${rest}></span>`;
}

/** Content behind its title, folded until opened; `variant="quiet"` is a line of text, not a box. */
export function Disclosure({ title, variant = 'box', class: extra, children, ...rest }) {
  check('Disclosure', 'variant', variant, ['box', 'quiet']);
  return html`<details class=${classes('f-disclosure', variant === 'quiet' && 'f-disclosure--quiet', extra)} ...${rest}>
    <summary>${title}</summary>
    <div>${children}</div>
  </details>`;
}

/**
 * Long content shown as its first few lines, faded at the last, with Show More for the rest
 * (fruitMore); content only a line or two longer shows in full.
 */
export function More({ showLabel = 'Show More', hideLabel = 'Show Less', class: extra, children, ...rest }) {
  const ref = useRef();
  const [state, more] = useBehaviourState(ref, fruitMore, { overflowing: false, showingAll: false, height: 0 });
  return html`<div
    ref=${ref}
    class=${classes('f-more', extra)}
    data-overflowing=${state.overflowing ? '' : undefined}
    style=${{ '--f-more-height': `${state.height}px` }}
    ...${rest}
  >
    <div class="f-more__content">${children}</div>
    <button
      type="button"
      class="f-more__toggle"
      aria-expanded=${state.showingAll ? 'true' : 'false'}
      onClick=${() => more.current?.toggle()}
    >
      <span class="f-more__show">${showLabel}</span><span class="f-more__hide">${hideLabel}</span
      ><svg class="f-icon f-more__chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6" /></svg>
    </button>
  </div>`;
}

/**
 * A modal dialog (f-dialog), shown while `open` is true; its children are its header, body and
 * footer (f-dialog__header, __body and __footer) as in x-fruit::dialog. Closing it (Escape, a
 * `form method="dialog"` button) calls `onClose` with its return value. `size`: medium or large.
 */
export function Dialog({ open = false, onClose, size = 'medium', class: extra, children, ...rest }) {
  check('Dialog', 'size', size, ['medium', 'large']);
  const ref = useRef();
  const latest = useRef(onClose);
  latest.current = onClose;
  useEffect(() => {
    const dialog = ref.current;
    const closed = () => latest.current?.(dialog.returnValue);
    dialog.addEventListener('close', closed);
    return () => {
      dialog.removeEventListener('close', closed);
      if (dialog.open) dialog.close();
    };
  }, []);
  useEffect(() => {
    const dialog = ref.current;
    if (open && !dialog.open) {
      // Escape keeps the value it was closed with before.
      dialog.returnValue = '';
      dialog.showModal();
    } else if (!open && dialog.open) dialog.close();
  }, [open]);
  return html`<dialog ref=${ref} class=${classes('f-dialog', size === 'large' && 'f-dialog--large', extra)} ...${rest}>
    ${children}
  </dialog>`;
}

/**
 * The page's toast outlet (f-toast), one per window: shows what toast() says, one message at a time
 * (fruitToast). `message` and `tone` are for one to open with; `duration` is in milliseconds.
 */
export function Toaster({ duration = 4000, message = null, tone = null, class: extra, ...rest }) {
  const ref = useRef();
  const behaviour = useMemo(() => () => fruitToast({ duration, message, tone: tone ?? 'neutral' }), []);
  const silent = { notice: '', actionLabel: '' };
  const [{ notice, actionLabel }, toaster] = useBehaviourState(ref, behaviour, silent, useLayoutEffect);
  const shown = value => (value ? undefined : 'display: none');
  return html`<div
    ref=${ref}
    role="status"
    aria-live="polite"
    class=${classes('f-toast', extra)}
    style=${shown(notice)}
    ...${rest}
  >
    <span>${notice}</span>
    <div class="f-toast__action" style=${shown(actionLabel)}>
      <button
        type="button"
        class="f-button f-button--ghost f-button--small"
        onClick=${() => toaster.current.runAction()}
      >
        ${actionLabel}
      </button>
    </div>
  </div>`;
}

/**
 * The page's confirmation outlet (f-confirm), one per window: asks what confirm() asks, a question at
 * a time (fruitConfirmer). `confirmLabel` and `cancelLabel` are for questions without their own.
 */
export function Confirmer({
  id = 'fruit-confirm',
  confirmLabel = 'OK',
  cancelLabel = 'Cancel',
  class: extra,
  ...rest
}) {
  const ref = useRef();
  const none = { request: { title: '', message: '', confirm: '', cancel: '', tone: 'default' } };
  const [{ request }] = useBehaviourState(ref, fruitConfirmer, none, useLayoutEffect);
  return html`<dialog
    ref=${ref}
    role="alertdialog"
    id=${id}
    aria-labelledby=${`${id}-title`}
    aria-describedby=${`${id}-message`}
    data-fruit-confirm-label=${confirmLabel}
    data-fruit-cancel-label=${cancelLabel}
    class=${classes('f-dialog', 'f-confirm', extra)}
    ...${rest}
  >
    <form method="dialog">
      <div class="f-confirm__body">
        <h2 class="f-confirm__title" id=${`${id}-title`}>${request.title}</h2>
        <p class="f-confirm__message" id=${`${id}-message`} hidden=${!request.message}>${request.message}</p>
      </div>
      <div class="f-confirm__actions">
        <button class="f-button" type="submit" value="cancel">${request.cancel}</button>
        <button
          class=${`f-button f-button--${request.tone === 'danger' ? 'danger' : 'primary'}`}
          type="submit"
          value="confirm"
        >
          ${request.confirm}
        </button>
      </div>
    </form>
  </dialog>`;
}

/** The words of dialogs that dialog() opens, one per window; it shows nothing itself. */
export function RemoteDialog({
  closeLabel = 'Close',
  loadingLabel = 'Loading…',
  errorMessage = 'Could not load this content.',
  retryLabel = 'Try Again',
}) {
  return html`<template
    data-fruit-remote-dialog
    data-fruit-close-label=${closeLabel}
    data-fruit-loading-label=${loadingLabel}
    data-fruit-error-message=${errorMessage}
    data-fruit-retry-label=${retryLabel}
  ></template>`;
}

const COPY_MESSAGES = { copy: 'Copy', copied: 'Copied', failed: 'Could not copy' };

/**
 * A button that copies `value` (fruitCopy), shows Copied for a moment and announces the result;
 * without children an icon alone, named by `messages.copy`. `messages`: copy, copied, failed.
 */
export function CopyButton({
  value = '',
  variant = 'default',
  size = 'regular',
  messages = {},
  class: extra,
  children,
  ...rest
}) {
  check('CopyButton', 'variant', variant, ['default', 'primary', 'ghost']);
  check('CopyButton', 'size', size, ['small', 'regular', 'large']);
  const ref = useRef();
  useBehaviour(ref, fruitCopy);
  const words = { ...COPY_MESSAGES, ...messages };
  const iconOnly = children == null || children === false || children === '';
  return html`<span
    ref=${ref}
    class="f-copy"
    data-fruit-copied-message=${words.copied}
    data-fruit-failed-message=${words.failed}
  >
    <button
      type="button"
      data-fruit-copy=${value}
      aria-label=${iconOnly ? words.copy : undefined}
      class=${classes(
        'f-button',
        variant !== 'default' && `f-button--${variant}`,
        size !== 'regular' && `f-button--${size}`,
        iconOnly && 'f-button--icon',
        extra,
      )}
      ...${rest}
    >
      <svg class="f-icon f-copy__icon" viewBox="0 0 24 24" aria-hidden="true">
        <rect width="14" height="14" x="8" y="8" rx="2" ry="2" />
        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" />
      </svg>
      <svg class="f-icon f-copy__done-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
      ${!iconOnly && html`<span class="f-copy__label">${children}</span><span class="f-copy__done">${words.copied}</span>`}
    </button>
    <span class="f-sr-only" role="status"></span>
  </span>`;
}

/** A card (f-card): a section of related content. */
export function Card({ class: extra, children, ...rest }) {
  return html`<section class=${classes('f-card', extra)} ...${rest}>${children}</section>`;
}

/**
 * A tooltip (fruitTooltip): its trigger (children: one element that names `textId` with
 * aria-describedby) and its `text`, shown after a moment on hover and at once on focus.
 */
export function Tooltip({ text, textId, class: extra, children, ...rest }) {
  if (text == null || String(text).trim() === '' || typeof textId !== 'string' || textId === '' || /\s/.test(textId)) {
    throw new Error('FruitUI Tooltip requires text and a textId that its trigger references with aria-describedby.');
  }
  const ref = useRef();
  useBehaviour(ref, fruitTooltip);
  return html`<span ref=${ref} class=${classes('f-tooltip', extra)} ...${rest}
    >${children}<span class="f-tooltip__text" role="tooltip" id=${textId}>${text}</span></span
  >`;
}

/**
 * Mutually exclusive choices (f-segmented): Segment children in a fieldset named by `legend`;
 * `legendHidden` keeps that name for assistive technology only, as in a toolbar.
 */
export function Segmented({ legend, legendHidden = false, class: extra, children, ...rest }) {
  if (legend == null || String(legend).trim() === '') throw new Error('FruitUI Segmented requires a legend.');
  check('Segmented', 'legendHidden', legendHidden, [true, false]);
  return html`<fieldset class=${classes('f-fieldset', extra)} ...${rest}>
    <legend class=${legendHidden ? 'f-sr-only' : undefined}>${legend}</legend>
    <div class="f-segmented">${children}</div>
  </fieldset>`;
}

/** One choice of a Segmented: a radio (name, value, checked, onChange…) labelled by its children. */
export function Segment({ children, ...rest }) {
  return html`<label><input type="radio" ...${rest} /><span>${children}</span></label>`;
}

/** A table (f-table): its thead and tbody as children. */
export function Table({ class: extra, children, ...rest }) {
  return html`<table class=${classes('f-table', extra)} ...${rest}>
    ${children}
  </table>`;
}

/** Terms and their descriptions (f-description-list): its children are divs, each a dt and its dd. */
export function DescriptionList({ class: extra, children, ...rest }) {
  return html`<dl class=${classes('f-description-list', extra)} ...${rest}>${children}</dl>`;
}

const PAGINATION_MESSAGES = {
  label: 'Pagination',
  range: ':first–:last of :total',
  previous: 'Previous',
  next: 'Next',
  page: 'Page :page',
};

const fill = (text, values) =>
  Object.entries(values).reduce((out, [name, value]) => out.split(`:${name}`).join(String(value)), text);

/**
 * The page numbers Laravel's paginator shows (its UrlWindow, three on each side): all of them,
 * or the first two and last two with those around `page`; null marks a gap.
 */
function pageWindow(page, pages, onEachSide = 3) {
  const range = (from, to) => Array.from({ length: to - from + 1 }, (_, index) => from + index);
  if (pages < onEachSide * 2 + 8) return range(1, pages);
  const window = onEachSide + 4;
  if (page <= window) return [...range(1, window + onEachSide), null, pages - 1, pages];
  if (page > pages - window) return [1, 2, null, ...range(pages - (window + onEachSide - 1), pages)];
  return [1, 2, null, ...range(page - onEachSide, page + onEachSide), null, pages - 1, pages];
}

/**
 * Pages of a list, as the Blade paginator draws them (f-pagination): which items show, Previous,
 * the page numbers and Next; nothing while everything fits on one page. With `href(page)` the
 * controls are links (to open in a new tab, too), otherwise buttons; `onPage(page)` handles a
 * plain click. `messages`: label, range (:first, :last, :total), previous, next, page (:page).
 */
export function Pagination({ page = 1, total, perPage, href, onPage, messages = {}, class: extra, ...rest }) {
  const pages = Math.max(1, Math.ceil(total / perPage));
  if (pages <= 1 && page <= 1) return null;
  const words = { ...PAGINATION_MESSAGES, ...messages };
  const follow = target => event => {
    if (!onPage || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    onPage(target);
  };
  const control = (target, text, attributes = {}) =>
    href
      ? html`<a class="f-button" href=${href(target)} onClick=${follow(target)} ...${attributes}>${text}</a>`
      : html`<button class="f-button" type="button" onClick=${follow(target)} ...${attributes}>${text}</button>`;
  const first = Math.min(total, (page - 1) * perPage + 1);
  const last = Math.min(total, page * perPage);
  return html`<nav class=${classes('f-pagination', extra)} aria-label=${words.label} ...${rest}>
    <span>${fill(words.range, { first, last, total })}</span>
    <div class="f-pagination__controls">
      ${
        page <= 1
          ? html`<button class="f-button" type="button" disabled>${words.previous}</button>`
          : control(page - 1, words.previous, { rel: href ? 'prev' : undefined })
      }
      ${pageWindow(page, pages).map((target, index) =>
        target === null
          ? html`<span key=${`gap-${index}`} aria-hidden="true">...</span>`
          : control(target, String(target), {
              key: target,
              'aria-label': fill(words.page, { page: target }),
              'aria-current': target === page ? 'page' : undefined,
            }),
      )}
      ${
        page >= pages
          ? html`<button class="f-button" type="button" disabled>${words.next}</button>`
          : control(page + 1, words.next, { rel: href ? 'next' : undefined })
      }
    </div>
  </nav>`;
}

/** Lines standing in for content that is loading (f-skeleton), hidden from assistive technology. */
export function Skeleton({ lines = 3, class: extra, ...rest }) {
  if (!Number.isInteger(lines) || lines < 1 || lines > 20)
    throw new Error('FruitUI Skeleton lines must be a whole number from 1 to 20.');
  return html`<div class=${classes('f-skeleton', extra)} aria-hidden="true" ...${rest}>
    ${Array.from({ length: lines }, (_, line) => html`<div key=${line} class="f-skeleton__line"></div>`)}
  </div>`;
}

/** A list of messages and events (Message, MessageEvent), each in an li. */
export function Thread({ density = 'comfortable', class: extra, children, ...rest }) {
  check('Thread', 'density', density, ['comfortable', 'compact']);
  return html`<ol
    role="list"
    class=${classes('f-thread', density === 'compact' && 'f-thread--compact', extra)}
    ...${rest}
  >
    ${children}
  </ol>`;
}

/**
 * A message history that opens at its newest message and follows new ones (fruitHistory); Jump to
 * Latest shows after the reader scrolls back. Put it in a column pane before a docked composer.
 * `handle` (a ref) gets the behaviour, for its `preservePosition`, `jumpToLatest` and
 * `requestLatest`; `onfruit-history-latest` hears Jump to Latest and may cancel it.
 */
export function History({
  label = 'Message History',
  latestLabel = 'Jump to Latest',
  handle = null,
  class: extra,
  children,
  ...rest
}) {
  const ref = useRef();
  const [state, history] = useBehaviourState(ref, fruitHistory, { awayFromLatest: false });
  useEffect(() => {
    if (!handle) return undefined;
    handle.current = history.current;
    return () => {
      handle.current = null;
    };
  }, [handle]);
  return html`<div
    ref=${ref}
    role="region"
    tabindex="0"
    aria-label=${label}
    class=${classes('f-pane__scroll', 'f-history', extra)}
    ...${rest}
  >
    ${children}
    <button
      type="button"
      class="f-button f-history__latest"
      style=${state.awayFromLatest ? undefined : { display: 'none' }}
      onClick=${() => history.current?.requestLatest()}
    >
      <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
        <path d="M12 5v14" />
        <path d="m19 12-7 7-7-7" /></svg
      >${latestLabel}
    </button>
  </div>`;
}

const STATUS_ICONS = {
  danger: html`<circle cx="12" cy="12" r="10" /><line x1="12" x2="12" y1="8" y2="12" /><line
      x1="12"
      x2="12.01"
      y1="16"
      y2="16"
    />`,
  warning: html`<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" /><path
      d="M12 9v4"
    /><path d="M12 17h.01" />`,
  neutral: html`<circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" />`,
};

/**
 * A message. Slots, as props: avatar, author, meta, headers, time (with datetime), status (a line
 * under the header, its tone in slots.status), original (the message in its other language,
 * folded, named by slots.original.label), attachments, footer and actions; the body is children.
 */
export function Message({
  layout = 'inline',
  variant = 'default',
  direction = 'incoming',
  mine = false,
  continued = false,
  datetime = null,
  avatar,
  author,
  meta,
  headers,
  time,
  status,
  original,
  attachments,
  footer,
  actions,
  actionsLabel = 'Message actions',
  slots = {},
  class: extra,
  children,
  ...rest
}) {
  check('Message', 'layout', layout, ['inline', 'stacked']);
  check('Message', 'variant', variant, ['default', 'note', 'generated']);
  check('Message', 'direction', direction, ['incoming', 'outgoing']);
  if (typeof mine !== 'boolean') throw new Error('FruitUI message mine must be a boolean.');
  if (typeof continued !== 'boolean') throw new Error('FruitUI message continued must be a boolean.');
  if (continued && variant !== 'default')
    throw new Error(
      'FruitUI message continued joins a message to the one before it from the same person; notes and generated text keep their own header.',
    );
  if (mine && direction !== 'outgoing')
    throw new Error('FruitUI message mine marks a sent message; use it with direction="outgoing".');
  const given = value => value != null && value !== false;
  const { tone = 'neutral', class: statusClass, ...statusRest } = slots.status ?? {};
  if (given(status)) check('Message status', 'tone', tone, ['neutral', 'warning', 'danger']);
  const { label: originalLabel, lang: originalLang, class: originalClass, ...originalRest } = slots.original ?? {};
  if (given(original) && (typeof originalLabel !== 'string' || !originalLabel.trim()))
    throw new Error(
      'FruitUI message original needs a label naming it, such as label="Translated from Danish" or label="Sent in Danish".',
    );
  const part = (name, className, content, tag = 'span') =>
    given(content)
      ? html`<${tag} ...${slots[name]} class=${classes(className, slots[name]?.class)}>${content}</${tag}>`
      : null;
  return html`<article
    class=${classes(
      'f-message',
      layout === 'stacked' && 'f-message--stacked',
      variant === 'note' && 'f-message--note',
      direction === 'outgoing' && 'f-message--outgoing',
      variant === 'generated' && 'f-message--generated',
      mine && 'f-message--mine',
      continued && 'f-message--continued',
      extra,
    )}
    ...${rest}
  >
    ${part('avatar', 'f-message__avatar', avatar)}
    <header class="f-message__header">
      <span class="f-message__identity"
        >${given(author) && html`<strong class="f-message__author">${author}</strong>`}${
          given(meta) && html` <small class="f-message__meta">${meta}</small>`
        }${
          given(headers) &&
          html` <span ...${slots.headers} class=${classes('f-message__headers', slots.headers?.class)}
            >${headers}</span
          >`
        }</span
      >
      ${given(time) && html`<time class="f-message__time" datetime=${datetime ?? undefined}>${time}</time>`}
    </header>
    ${
      given(status) &&
      html`<div class=${classes('f-message__status', statusClass)} data-tone=${tone} ...${statusRest}>
        <svg class="f-icon f-message__status-icon" viewBox="0 0 24 24" aria-hidden="true">${STATUS_ICONS[tone]}</svg
        ><span class="f-message__status-text">${status}</span>
      </div>`
    }
    <div class="f-message__body">${children}</div>
    ${
      given(original) &&
      html`<details
        class=${classes('f-disclosure', 'f-disclosure--quiet', 'f-message__original', originalClass)}
        ...${originalRest}
      >
        <summary>
          <svg class="f-icon f-message__original-icon" viewBox="0 0 24 24" aria-hidden="true">
            <path d="m5 8 6 6" />
            <path d="m4 14 6-6 2-3" />
            <path d="M2 5h12" />
            <path d="M7 2h1" />
            <path d="m22 22-5-10-5 10" />
            <path d="M14 18h6" /></svg
          >${originalLabel}
        </summary>
        <div class="f-message__original-text" lang=${originalLang ?? undefined}>${original}</div>
      </details>`
    }
    ${part('attachments', 'f-message__attachments', attachments, 'div')}
    ${part('footer', 'f-message__footer', footer, 'footer')}
    ${
      given(actions) &&
      html`<div
        ...${slots.actions}
        role="group"
        aria-label=${actionsLabel}
        class=${classes('f-message__actions', slots.actions?.class)}
      >
        ${actions}
      </div>`
    }
  </article>`;
}

/** An event between messages, such as an assignment or a status change. */
export function MessageEvent({
  datetime = null,
  icon,
  time,
  actions,
  actionsLabel = 'Event actions',
  class: extra,
  children,
  ...rest
}) {
  return html`<div class=${classes('f-message-event', extra)} ...${rest}>
    ${icon != null && html`<span class="f-message-event__icon" aria-hidden="true">${icon}</span>`}<span
      class="f-message-event__text"
      >${children}</span
    >${time != null && html`<time class="f-message-event__time" datetime=${datetime ?? undefined}>${time}</time>`}
    ${
      actions != null &&
      html`<div class="f-message-event__actions" role="group" aria-label=${actionsLabel}>${actions}</div>`
    }
  </div>`;
}

/**
 * A file, as a link: an image as its thumbnail (an img with alt="", the name names the link), or
 * with leading and trailing slots; its detail (the size) under the name. With actions (remove,
 * preview), a frame draws the link and its actions as one card.
 */
export function Attachment({
  thumbnail,
  leading,
  trailing,
  detail,
  actions,
  actionsLabel = 'Attachment actions',
  download,
  slots = {},
  class: extra,
  children,
  ...rest
}) {
  if (thumbnail != null && (leading != null || trailing != null))
    throw new Error(
      'FruitUI attachment thumbnail replaces the leading and trailing slots; put commands in the actions slot.',
    );
  const part = (name, className, content) =>
    content == null
      ? null
      : html`<span ...${slots[name]} class=${classes(className, slots[name]?.class)}>${content}</span>`;
  const link = html`<a
    class=${classes('f-attachment', thumbnail != null && 'f-attachment--thumbnail', extra)}
    download=${download === true ? '' : download}
    ...${rest}
  >
    ${part('thumbnail', 'f-attachment__thumbnail', thumbnail)}${part('leading', 'f-attachment__leading', leading)}
    <span class="f-attachment__body"
      >${children}${detail != null && html`<small class="f-attachment__detail">${detail}</small>`}</span
    >
    ${part('trailing', 'f-attachment__trailing', trailing)}
  </a>`;
  if (actions == null) return link;
  return html`<span class="f-attachment__frame"
    >${link}<span class="f-attachment__actions" role="group" aria-label=${actionsLabel}>${actions}</span></span
  >`;
}

/** Who is typing (a status: the next one is read out); empty, it takes no room. */
export function Typing({ class: extra, children, ...rest }) {
  const text = children != null && children !== false && children !== '';
  return html`<p role="status" class=${classes('f-typing', extra)} ...${rest}>
    ${
      text &&
      html`<span class="f-typing__dots" aria-hidden="true"><span></span><span></span><span></span></span>${children}`
    }
  </p>`;
}

/** A message field's form: `placement="top"` for one above what it answers (an email's reply). */
export function Composer({ placement = 'bottom', class: extra, children, ...rest }) {
  check('Composer', 'placement', placement, ['bottom', 'top']);
  return html`<form class=${classes('f-composer', placement === 'top' && 'f-composer--top', extra)} ...${rest}>
    ${children}
  </form>`;
}

/**
 * A control with its label (`for` names the control's id), and its description or error;
 * `layout="inline"` puts the label before the control on one line, as a mail form's To and Cc.
 */
export function Field({
  label,
  for: control,
  layout = 'stacked',
  description = null,
  error = null,
  class: extra,
  children,
  ...rest
}) {
  check('Field', 'layout', layout, ['stacked', 'row', 'inline']);
  return html`<div
    class=${classes('f-field', layout === 'row' && 'f-field--row', layout === 'inline' && 'f-field--inline', extra)}
    ...${rest}
  >
    <label class="f-label" for=${control}>${label}</label>
    ${children}
    ${description != null && description !== '' && html`<p class="f-help" id=${control ? `${control}-description` : undefined}>${description}</p>`}
    ${error != null && error !== '' && html`<p class="f-error" id=${control ? `${control}-error` : undefined}>${error}</p>`}
  </div>`;
}

/** A native select; `controlSize="small"` for a compact one. */
export function Select({ controlSize = 'regular', class: extra, children, ...rest }) {
  check('Select', 'controlSize', controlSize, ['regular', 'small']);
  return html`<select class=${classes('f-input', controlSize === 'small' && 'f-input--small', extra)} ...${rest}>
    ${children}
  </select>`;
}

/**
 * One choice from a list to search (fruitCombobox): its options (children, option elements) in a
 * native select, which keeps the value and says when it changes. With `search="server"` the host
 * answers each fruit-suggest event (its detail's query) with new options, shown as given;
 * `noMatches` is what an empty list says.
 */
export function Combobox({
  search = 'local',
  noMatches = 'No matches',
  wrapper = {},
  class: extra,
  children,
  ...rest
}) {
  check('Combobox', 'search', search, ['local', 'server']);
  const ref = useRef();
  useBehaviour(ref, fruitCombobox);
  const { class: wrapperClass, ...wrapperRest } = wrapper;
  return html`<div
    ref=${ref}
    class=${classes('f-combobox', wrapperClass)}
    data-fruit-no-matches=${noMatches}
    data-fruit-search=${search === 'server' ? 'server' : undefined}
    ...${wrapperRest}
  >
    <select data-fruit-control class=${classes('f-input', extra)} ...${rest}>
      ${children}
    </select>
    <div data-fruit-ui></div>
  </div>`;
}

const DATE_LABELS = { choose: 'Choose Date', previous: 'Previous Month', next: 'Next Month' };

/**
 * A date (fruitDatePicker): the native input keeps the value and the typing, a calendar replaces
 * the browser's picker. `type` is date or datetime-local; `labels`: the calendar's words
 * (choose, previous, next).
 */
export function DateField({ type = 'date', labels = {}, wrapper = {}, class: extra, ...rest }) {
  check('DateField', 'type', type, ['date', 'datetime-local']);
  const ref = useRef();
  useBehaviour(ref, fruitDatePicker);
  const words = { ...DATE_LABELS, ...labels };
  const { class: wrapperClass, ...wrapperRest } = wrapper;
  return html`<div
    ref=${ref}
    class=${classes('f-date-picker', wrapperClass)}
    data-fruit-label=${words.choose}
    data-fruit-previous-label=${words.previous}
    data-fruit-next-label=${words.next}
    ...${wrapperRest}
  >
    <input type=${type} aria-haspopup="dialog" class=${classes('f-input', extra)} ...${rest} />
    <div data-fruit-ui></div>
  </div>`;
}

const slug = text =>
  String(text)
    .toLowerCase()
    .normalize('NFKD')
    .replace(/[^\p{L}\p{N}]+/gu, '-')
    .replace(/^-+|-+$/g, '');

/**
 * A group of settings (f-form-section): its `title` (a heading of `level` 2, 3 or 4, which names
 * the section), its rows (children, separated in a rounded box) and a `footer` note.
 */
export function FormSection({ title = null, level = 2, footer = null, id, class: extra, children, ...rest }) {
  check('FormSection', 'level', level, [2, 3, 4]);
  const titleId = title != null && title !== '' ? `${id ?? `f-section-${slug(title)}`}-title` : undefined;
  const Heading = `h${level}`;
  return html`<section id=${id} class=${classes('f-form-section', extra)} aria-labelledby=${titleId} ...${rest}>
    ${titleId && html`<${Heading} class="f-form-section__title" id=${titleId}>${title}<//>`}
    <div class="f-form-section__rows">${children}</div>
    ${footer != null && footer !== '' && html`<p class="f-form-section__footer">${footer}</p>`}
  </section>`;
}

/**
 * An on/off setting: a checkbox with the switch role, its label the children. A `description`
 * sits outside the label, describing the control without joining its name (give it an `id`).
 */
export function Switch({ description = null, id, children, ...rest }) {
  const descriptionId =
    description != null && description !== '' ? `${id ?? 'f-choice'}-choice-description` : undefined;
  const control = html`<label class="f-switch">
    <input type="checkbox" role="switch" id=${id} aria-describedby=${descriptionId} ...${rest} />
    <span>${children}</span>
  </label>`;
  return descriptionId
    ? html`<div class="f-choice">
        ${control}
        <p class="f-help f-choice__description" id=${descriptionId}>${description}</p>
      </div>`
    : control;
}

const ACCENT_MESSAGES = {
  label: 'Accent Color',
  blue: 'Blue',
  purple: 'Purple',
  pink: 'Pink',
  red: 'Red',
  orange: 'Orange',
  yellow: 'Yellow',
  green: 'Green',
  graphite: 'Graphite',
};

/**
 * The accent colors as native radios (f-accent-picker), as the Blade accent-picker draws them:
 * arrow keys move between them; each circle shows its accent. `onChange(accent)` gets the one
 * chosen; `disabled` turns them all off. `messages`: label and each accent's name.
 */
export function AccentPicker({
  name = 'accent',
  value = 'blue',
  onChange,
  disabled = false,
  messages = {},
  class: extra,
  ...rest
}) {
  check('AccentPicker', 'value', value, ACCENTS);
  const words = { ...ACCENT_MESSAGES, ...messages };
  return html`<div role="radiogroup" class=${classes('f-accent-picker', extra)} aria-label=${words.label} ...${rest}>
    ${ACCENTS.map(
      accent =>
        html`<label key=${accent} class="f-accent-picker__option" data-fruit-accent=${accent} title=${words[accent]}>
          <input
            type="radio"
            name=${name}
            value=${accent}
            checked=${value === accent}
            disabled=${disabled}
            onChange=${() => onChange && onChange(accent)}
          />
          <span class="f-sr-only">${words[accent]}</span>
        </label>`,
    )}
  </div>`;
}

const TOKEN_MESSAGES = {
  placeholder: 'Add an item',
  removeLabel: 'Remove {value}',
  removedMessage: 'Removed {value}',
  countMessage: '{count} items',
  invalidMessage: 'Check this value before adding it.',
  lengthMessage: 'Use at most {count} characters.',
  suggestionsLabel: 'Suggestions',
  suggestionsCountMessage: '{count} suggestions',
  noSuggestions: 'No suggestions',
};
const dataName = key => `data-fruit-${key.replace(/[A-Z]/g, letter => `-${letter.toLowerCase()}`)}`;

const AUTOCOMPLETE_MESSAGES = {
  label: 'Suggestions',
  countMessage: '{count} suggestions',
  noSuggestions: 'No suggestions',
};

/**
 * Completions for the word being typed in its control, the child (an input or textarea)
 * (fruitAutocomplete): `trigger` (such as @) starts one; `options` (option elements) are what it
 * suggests, their value inserted. The control says so with an input event. `messages`: its words.
 */
export function Autocomplete({ trigger = null, options = null, messages = {}, class: extra, children, ...rest }) {
  if (trigger != null && !/^[^\s\w]{1,2}$/u.test(trigger))
    throw new Error('FruitUI Autocomplete trigger must be one or two punctuation characters, such as @ or :.');
  const ref = useRef();
  useBehaviour(ref, fruitAutocomplete);
  const words = { ...AUTOCOMPLETE_MESSAGES, ...messages };
  const data = {};
  for (const key of Object.keys(AUTOCOMPLETE_MESSAGES)) data[dataName(key)] = words[key];
  return html`<div
    ref=${ref}
    class=${classes('f-autocomplete', extra)}
    data-fruit-trigger=${trigger ?? undefined}
    ...${data}
    ...${rest}
  >
    ${children} ${options != null && html`<datalist>${options}</datalist>`}
    <div data-fruit-ui></div>
  </div>`;
}

/**
 * Values as tokens (fruitTokenField): the textarea holds them one per line, as its form value. Its
 * `value` is the first; the field changes it after that, and says so with input and change events.
 * `options` (option elements) are suggestions; with `search="server"` the host answers each
 * fruit-suggest event (its detail's query) with new options. `messages`: the field's words.
 */
export function TokenField({
  value = '',
  options = null,
  search = 'local',
  submit = 'text',
  messages = {},
  wrapper = {},
  class: extra,
  ...rest
}) {
  check('TokenField', 'search', search, ['local', 'server']);
  check('TokenField', 'submit', submit, ['text', 'list']);
  const ref = useRef();
  const control = useRef();
  useEffect(() => {
    control.current.value = value;
    return attach(ref.current, fruitTokenField).destroy;
  }, []);
  const words = { ...TOKEN_MESSAGES, ...messages };
  const data = {};
  for (const key of ['placeholder', 'removeLabel', 'removedMessage', 'countMessage', 'invalidMessage', 'lengthMessage'])
    data[dataName(key)] = words[key];
  if (options != null)
    for (const key of ['suggestionsLabel', 'suggestionsCountMessage', 'noSuggestions'])
      data[dataName(key)] = words[key];
  const { class: wrapperClass, ...wrapperRest } = wrapper;
  return html`<div
    ref=${ref}
    class=${classes('f-token-field', wrapperClass)}
    data-fruit-submit=${submit === 'list' ? 'list' : undefined}
    data-fruit-search=${options != null ? search : undefined}
    ...${data}
    ...${wrapperRest}
  >
    <textarea data-fruit-control ref=${control} class=${classes('f-input', extra)} ...${rest}></textarea>
    ${options != null && html`<datalist>${options}</datalist>`}
    <div data-fruit-ui></div>
  </div>`;
}

/**
 * A floating panel from a native disclosure (fruitFloatingDisclosure): `trigger` is the summary's
 * content (`triggerProps` its attributes), the children the panel's; `placement="above"` opens it
 * upward. The details element keeps its own open state.
 */
export function FloatingDisclosure({
  trigger,
  triggerProps = {},
  placement = 'below',
  class: extra,
  children,
  ...rest
}) {
  check('FloatingDisclosure', 'placement', placement, ['below', 'above']);
  const ref = useRef();
  useBehaviour(ref, fruitFloatingDisclosure);
  return html`<details
    ref=${ref}
    class=${classes('f-floating-disclosure', placement === 'above' && 'f-floating-disclosure--above', extra)}
    ...${rest}
  >
    <summary ...${triggerProps}>${trigger}</summary>
    <div class="f-floating-disclosure__content">${children}</div>
  </details>`;
}

/** A search field: the input with its icon; `label` names it. */
export function Search({ label = null, wrapper = {}, class: extra, ...rest }) {
  const { class: wrapperClass, ...wrapperRest } = wrapper;
  return html`<div class=${classes('f-search', wrapperClass)} ...${wrapperRest}>
    <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
      <path d="m21 21-4.34-4.34" />
      <circle cx="11" cy="11" r="8" />
    </svg>
    <input type="search" aria-label=${label ?? undefined} class=${classes('f-input', extra)} ...${rest} />
  </div>`;
}

const SUGGESTION_TONES = ['neutral', 'working', 'warning', 'danger'];

/**
 * A generated suggestion to review and use, such as an AI reply draft: its `title`, `meta`, a
 * `dismiss` button, a `status` line (`statusTone`), the suggestion (children; while it's being made,
 * aria-busy="true" shows a placeholder), its `translation` (`translationLang`, `translationLabel`),
 * `actions` and `details` (shown as their first lines). Without children (the suggestion is already
 * where it's used, a chat's field) the card is its title, status and details.
 */
export function Suggestion({
  title,
  meta = null,
  dismiss = null,
  status = null,
  statusTone = 'neutral',
  translation = null,
  translationLang = undefined,
  translationLabel = 'Translation',
  actions = null,
  actionsLabel = 'Actions',
  details = null,
  slots = {},
  showLabel = 'Show More',
  hideLabel = 'Show Less',
  class: extra,
  children,
  ...rest
}) {
  check('Suggestion', 'statusTone', statusTone, SUGGESTION_TONES);
  const has = node => node != null && node !== false && node !== '';
  const part = (name, base, extraProps = {}) => {
    const { class: partClass, ...partRest } = slots[name] ?? {};
    return { class: classes(base, partClass), ...extraProps, ...partRest };
  };
  return html`<section aria-label=${title} class=${classes('f-suggestion', extra)} ...${rest}>
    <header class="f-suggestion__header">
      <svg class="f-icon f-suggestion__icon" viewBox="0 0 24 24" aria-hidden="true">
        <path
          d="M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z"
        />
        <path d="M20 2v4" />
        <path d="M22 4h-4" />
        <circle cx="4" cy="20" r="2" />
      </svg>
      <strong class="f-suggestion__title">${title}</strong>
      ${has(meta) && html`<span ...${part('meta', 'f-suggestion__meta')}>${meta}</span>`}
      ${has(dismiss) && html`<span ...${part('dismiss', 'f-suggestion__dismiss')}>${dismiss}</span>`}
    </header>
    ${
      has(status) &&
      html`<div ...${part('status', 'f-suggestion__status', { 'data-tone': statusTone })}>
        <span class="f-spinner f-suggestion__status-spinner" aria-hidden="true"></span>
        <svg
          class="f-icon f-suggestion__status-icon f-suggestion__status-icon--neutral"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <circle cx="12" cy="12" r="10" />
          <path d="M12 16v-4" />
          <path d="M12 8h.01" />
        </svg>
        <svg
          class="f-icon f-suggestion__status-icon f-suggestion__status-icon--warning"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" />
          <path d="M12 9v4" />
          <path d="M12 17h.01" />
        </svg>
        <svg
          class="f-icon f-suggestion__status-icon f-suggestion__status-icon--danger"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <circle cx="12" cy="12" r="10" />
          <line x1="12" x2="12" y1="8" y2="12" />
          <line x1="12" x2="12.01" y1="16" y2="16" />
        </svg>
        <span class="f-suggestion__status-text">${status}</span>
      </div>`
    }
    ${
      has(children) &&
      html`<div class="f-skeleton f-suggestion__placeholder" aria-hidden="true">
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
        </div>
        <div class="f-suggestion__body f-prose">${children}</div>`
    }
    ${
      has(translation) &&
      html`<div ...${part('translation', 'f-suggestion__translation', { lang: translationLang })}>
        <svg class="f-icon f-suggestion__translation-icon" viewBox="0 0 24 24" aria-hidden="true">
          <path d="m5 8 6 6" />
          <path d="m4 14 6-6 2-3" />
          <path d="M2 5h12" />
          <path d="M7 2h1" />
          <path d="m22 22-5-10-5 10" />
          <path d="M14 18h6" />
        </svg>
        <span class="f-sr-only">${translationLabel}</span>
        <div class="f-suggestion__translation-text f-prose">${translation}</div>
      </div>`
    }
    ${has(actions) && html`<div role="group" aria-label=${actionsLabel} ...${part('actions', 'f-suggestion__actions')}>${actions}</div>`}
    ${
      has(details) &&
      html`<div ...${part('details', 'f-suggestion__details')}>
        <${More} showLabel=${showLabel} hideLabel=${hideLabel}>${details}<//>
      </div>`
    }
  </section>`;
}

/** An app's window: panes and toolbars side by side (`frame` card: framed within a page; fill: the whole window). */
export function Workspace({ frame = 'card', class: extra, children, ...rest }) {
  check('Workspace', 'frame', frame, ['card', 'fill']);
  return html`<section class=${classes('f-workspace', frame === 'fill' && 'f-workspace--fill', extra)} ...${rest}>
    ${children}
  </section>`;
}

/**
 * A pane's width, dragged or set with the keyboard (fruitSplitter): `pane` (the pane's id) and
 * `flexible` (the id of the pane that gives way), both in its Workspace, drawn before it; `variable`
 * (the --f- width token), `min`, `max` and `reserve` in pixels; `edge` (end or start). `valueText`
 * is its value read aloud ({count}: the pixels). Named by aria-label or aria-labelledby.
 */
export function Splitter({
  pane,
  flexible,
  variable,
  min = 160,
  max = 420,
  reserve = 280,
  edge = 'end',
  valueText = '{count} pixels',
  class: extra,
  ...rest
}) {
  if (!rest['aria-label'] && !rest['aria-labelledby'])
    throw new Error('FruitUI Splitter needs aria-label or aria-labelledby.');
  const ref = useRef();
  // Refused as it's drawn, as the Blade component refuses it.
  const behaviour = useMemo(() => {
    const config = { pane, flexible, variable, min, max, reserve, edge };
    fruitSplitter(config);
    return () => fruitSplitter(config);
  }, [pane, flexible, variable, min, max, reserve, edge]);
  useBehaviour(ref, behaviour);
  return html`<div
    ref=${ref}
    class=${classes('f-splitter', extra)}
    data-fruit-value-text=${valueText}
    ...${rest}
    role="separator"
    tabindex="0"
    aria-orientation="vertical"
    aria-controls=${pane}
    data-edge=${edge}
  ></div>`;
}

/**
 * Levels side by side (DrilldownColumn children, the first may be a Sidebar with the
 * f-drilldown__column class), each opened from a row of the one before; the deepest that fit show.
 * Focus and each level's current row stay in view as they change (fruitDrilldown).
 */
export function Drilldown({ class: extra, children, ...rest }) {
  const ref = useRef();
  useBehaviour(ref, fruitDrilldown);
  return html`<div ref=${ref} class=${classes('f-drilldown', extra)} ...${rest}>${children}</div>`;
}

/**
 * One level of a Drilldown: its title row (`back`, a BackLink shown while the level before is
 * hidden; the `title`; `actions`) above its own scrolling content. The title's id is `{id}-title`,
 * else made from the title.
 */
export function DrilldownColumn({
  title,
  optional = false,
  back = null,
  actions = null,
  id,
  class: extra,
  children,
  ...rest
}) {
  check('DrilldownColumn', 'optional', optional, [true, false]);
  const text = typeof title === 'string' ? title.trim() : '';
  if (text === '') throw new Error('FruitUI DrilldownColumn requires a title that names its level.');
  const titleId =
    (id ??
      'f-level-' +
        text
          .normalize('NFKD')
          .replace(/[\u0300-\u036f]/g, '')
          .toLowerCase()
          .replace(/[^a-z0-9]+/g, '-')
          .replace(/^-|-$/g, '')) + '-title';
  return html`<section
    id=${id}
    class=${classes('f-drilldown__column', optional && 'f-drilldown__column--optional', extra)}
    ...${rest}
    aria-labelledby=${titleId}
  >
    <header class="f-drilldown__header">
      ${back}
      <h2 class="f-drilldown__title" id=${titleId} tabindex="-1">${title}</h2>
      ${actions != null && html`<div class="f-drilldown__actions">${actions}</div>`}
    </header>
    <div class="f-pane__scroll">${children}</div>
  </section>`;
}

/** The way back to the page or level before (`href`), named by its text (children). */
export function BackLink({ href, class: extra, children, ...rest }) {
  if (typeof href !== 'string' || href === '') throw new Error('FruitUI BackLink needs an href.');
  return html`<a href=${href} class=${classes('f-button', 'f-button--ghost', 'f-back', extra)} ...${rest}
    ><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6" /></svg
    ><span>${children}</span></a
  >`;
}
