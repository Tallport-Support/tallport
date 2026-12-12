import { useEffect, useRef, useState } from 'preact/hooks';
import { html } from 'htm/preact';
import { attach } from '../js/attach.js';
import { fruitListSelection } from '../js/list-selection.js';
import { fruitContextMenu, fruitMenu } from '../js/navigation.js';
import { fruitHistory } from '../js/history.js';
import { fruitMore } from '../js/more.js';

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

/**
 * Runs a behaviour as useBehaviour does and keeps the state it sets (Show More's `overflowing`, a
 * history's `awayFromLatest`) in the component's state, for the markup that follows it. Returns
 * that state and a ref to the behaviour, whose methods the component calls.
 */
function useBehaviourState(ref, behaviour, initial) {
  const [state, setState] = useState(initial);
  const attached = useRef(null);
  useEffect(() => {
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
 */
export function History({
  label = 'Message History',
  latestLabel = 'Jump to Latest',
  class: extra,
  children,
  ...rest
}) {
  const ref = useRef();
  const [state, history] = useBehaviourState(ref, fruitHistory, { awayFromLatest: false });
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
