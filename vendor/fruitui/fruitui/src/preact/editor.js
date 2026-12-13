import { useEffect, useRef } from 'preact/hooks';
import { html } from 'htm/preact';
import { attach } from '../js/attach.js';
import { fruitEditorBehaviour } from '../js/editor.js';

/*
 * FruitUI's rich editor for Preact: the Blade editor's markup, run by the same behaviour through
 * attach(). A module of its own (fruitui/preact-editor, the ES module build/preact-editor.js), as the
 * editor brings TipTap: a page loads it when it shows an editor.
 */

const classes = (...names) => names.filter(Boolean).join(' ') || undefined;

function check(name, value, allowed) {
  if (!allowed.includes(value)) throw new Error(`FruitUI Editor ${name} must be one of: ${allowed.join(', ')}.`);
}

/** The formatting commands, in groups: [command, message key, Lucide icon paths]. */
const COMMANDS = [
  [
    ['bold', 'bold', ['M6 12h9a4 4 0 0 1 0 8H7a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h7a4 4 0 0 1 0 8']],
    [
      'italic',
      'italic',
      [
        ['line', 19, 10, 4, 4],
        ['line', 14, 5, 20, 20],
        ['line', 15, 9, 4, 20],
      ],
    ],
  ],
  [
    ['bulletList', 'bulletList', ['M3 5h.01', 'M3 12h.01', 'M3 19h.01', 'M8 5h13', 'M8 12h13', 'M8 19h13']],
    [
      'orderedList',
      'orderedList',
      [
        'M11 5h10',
        'M11 12h10',
        'M11 19h10',
        'M4 4h1v5',
        'M4 9h2',
        'M6.5 20H3.4c0-1 2.6-1.925 2.6-3.5a1.5 1.5 0 0 0-2.6-1.02',
      ],
    ],
    ['blockquote', 'blockquote', ['M17 5H3', 'M21 12H8', 'M21 19H8', 'M3 12v7']],
  ],
  [
    [
      'link',
      'linkCommand',
      [
        'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71',
        'M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71',
      ],
    ],
    ['image', 'imageCommand', [['rect'], ['circle'], 'm21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21']],
    ['clear', 'clear', ['M4 7V4h16v3', 'M5 20h6', 'M13 4 8 20', 'm15 15 5 5', 'm20 15-5 5']],
  ],
  [
    ['undo', 'undo', ['M9 14 4 9l5-5', 'M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5a5.5 5.5 0 0 1-5.5 5.5H11']],
    ['redo', 'redo', ['m15 14 5-5-5-5', 'M20 9H9.5A5.5 5.5 0 0 0 4 14.5A5.5 5.5 0 0 0 9.5 20H13']],
  ],
];

/** The words the editor shows, in English unless the host gives its own. */
const MESSAGES = {
  formatting: 'Text formatting',
  formattingButton: 'Formatting',
  bold: 'Bold',
  italic: 'Italic',
  bulletList: 'Bullets',
  orderedList: 'Numbered List',
  blockquote: 'Quote',
  linkCommand: 'Link',
  imageCommand: 'Image',
  clear: 'Remove Formatting',
  undo: 'Undo',
  redo: 'Redo',
  linkLabel: 'Link Address',
  imageLabel: 'Image Address',
  applyLabel: 'Apply',
  insertLabel: 'Insert',
  removeLinkLabel: 'Remove Link',
};

function icon(paths) {
  return html`<svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
    ${paths.map(path => {
      if (typeof path === 'string') return html`<path d=${path} />`;
      if (path[0] === 'line') return html`<line x1=${path[1]} x2=${path[2]} y1=${path[3]} y2=${path[4]} />`;
      if (path[0] === 'rect') return html`<rect width="18" height="18" x="3" y="3" rx="2" ry="2" />`;
      return html`<circle cx="9" cy="9" r="2" />`;
    })}
  </svg>`;
}

/**
 * A rich-text field (fruitEditorBehaviour). The textarea is the control: `id`, `name`, `placeholder`
 * and the other props go to it, as Blade's attributes do; `value` is its first content, and the
 * editor changes it after that (input as the user writes, change on leaving), answering the
 * fruit-editor-set and fruit-editor-insert events. `formats` (null: all) are the formatting allowed,
 * `mode="markdown"` writes Markdown, `layout="inline"` is a chat's message field (`enter="submit"`
 * sends its form), `paste="plain"` drops pasted formatting. `extras` are the application's buttons
 * after the formatting (a chat's at the field's end); `messages` the editor's words. Formats, mode
 * and layout are read when it starts: give the component another key to change them.
 */
export function Editor({
  value = '',
  formats = null,
  mode = 'rich',
  layout = 'stacked',
  enter = 'newline',
  paste = 'rich',
  extras = null,
  messages = {},
  wrapper = {},
  class: extra,
  ...rest
}) {
  check('mode', mode, ['rich', 'markdown']);
  check('layout', layout, ['stacked', 'inline']);
  check('enter', enter, ['newline', 'submit']);
  check('paste', paste, ['rich', 'plain']);
  if (formats !== null && !Array.isArray(formats))
    throw new Error('FruitUI Editor formats is a list, or null for all.');
  const ref = useRef();
  const control = useRef();
  useEffect(() => {
    control.current.value = value;
    return attach(ref.current, fruitEditorBehaviour).destroy;
  }, []);
  const words = { ...MESSAGES, ...messages };
  const inline = layout === 'inline';
  const toolbarId = `${rest.id ?? 'fruit-editor'}-formatting`;
  const allowed = command =>
    formats === null ||
    formats.includes(command) ||
    ['undo', 'redo'].includes(command) ||
    (command === 'clear' && formats.length > 0);
  const groups = COMMANDS.map(group => group.filter(([command]) => allowed(command))).filter(group => group.length);
  const hasExtras = extras != null && extras !== false;
  const { class: wrapperClass, ...wrapperRest } = wrapper;
  return html`<div
    ref=${ref}
    class=${classes('f-editor', inline && 'f-editor--inline', wrapperClass)}
    data-fruit-link-label=${words.linkLabel}
    data-fruit-image-label=${words.imageLabel}
    data-fruit-apply-label=${words.applyLabel}
    data-fruit-insert-label=${words.insertLabel}
    data-fruit-remove-link-label=${words.removeLinkLabel}
    data-fruit-paste=${paste}
    data-fruit-enter=${enter}
    data-fruit-formats=${formats === null ? undefined : formats.join(' ')}
    data-fruit-mode=${mode === 'markdown' ? 'markdown' : undefined}
    ...${wrapperRest}
  >
    <div class="f-editor__toolbar" id=${toolbarId} hidden aria-label=${words.formatting}>
      ${groups.map(
        (group, index) =>
          html`${index > 0 && html`<span class="f-editor__separator" role="separator" aria-orientation="vertical"></span>`}${group.map(
            ([command, key, paths]) =>
              html`<button
                class="f-button f-button--ghost f-button--icon"
                type="button"
                data-fruit-command=${command}
                aria-label=${words[key]}
                title=${words[key]}
              >
                ${icon(paths)}
              </button>`,
          )}`,
      )}
      ${
        hasExtras &&
        !inline &&
        html`<span class="f-editor__separator" role="separator" aria-orientation="vertical"></span>${extras}`
      }
    </div>
    <textarea
      data-fruit-control
      ref=${control}
      class=${classes('f-input', extra)}
      rows=${inline ? 1 : undefined}
      ...${rest}
    ></textarea>
    <div class="f-editor__surface" hidden></div>
    ${
      inline &&
      html`<div class="f-editor__actions">
        ${
          (formats === null || formats.length > 0) &&
          html`<button
            class="f-button f-button--ghost f-button--icon"
            type="button"
            data-fruit-formatting
            aria-expanded="false"
            aria-controls=${toolbarId}
            aria-label=${words.formattingButton}
            title=${words.formattingButton}
            hidden
          >
            <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
              <path d="m15 16 2.536-7.328a1.02 1.02 1 0 1 1.928 0L22 16" />
              <path d="M15.697 14h5.606" />
              <path d="m2 16 4.039-9.69a.5.5 0 0 1 .923 0L11 16" />
              <path d="M3.304 13h6.392" />
            </svg>
          </button>`
        }
        ${extras}
      </div>`
    }
  </div>`;
}
