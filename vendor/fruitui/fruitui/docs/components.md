# Public components and patterns

The [component gallery](../components.html) is the visual catalog of the CSS shipped by `fruitui/css` and the opt-in `fruitui/mail.css`. Every entry has a live specimen and HTML/Blade usage. [component-catalog.json](component-catalog.json) maps public CSS families to gallery anchors, Blade adapters, Preact components and actual consumers. The [component policy](component-policy.md#blade-contracts) defines the native contracts for every Blade adapter. Gallery specimens are rendered from the Blade sources in `gallery/specimens/` (`composer gallery`), so the live specimen and the Blade usage shown beside it are the same code.

## Writing interface text

FruitUI follows Apple's capitalization. Use **Title Case** for short interface text: page, window and tab titles, section headings, buttons, menu titles and items, field and row labels, column headings, sort options and status badges ("Send Reply", "Mark as Unread", "Danger Zone", "Customers per Page"). Capitalize every word except articles, coordinating conjunctions and prepositions of three letters or fewer, unless they come first or last ("Assigned To", "New Conversation From Here"). Use **sentence case** for anything that reads as a sentence: descriptions, help and footer text, alert messages (their titles are Title Case), toasts and status lines, placeholders, tooltips, and checkbox, radio or switch options written as a phrase ("Keep me signed in", "Automatically send a reply"). Apply it consistently across an application, including its translations' English source strings.

## CSS compositions and utilities

These use native markup and existing controls. A CSS composition does not require a separate Blade wrapper to be reusable.

| Family | Purpose and native markup | State and keyboard | Customization and composition |
| --- | --- | --- | --- |
| Field | Arrange an input, its label, and supporting text with `f-field`, `f-label`, `f-help`, and `f-error`. | The input owns validation; use `aria-invalid` and `aria-describedby`. Native editing and focus. | Compose Input, Select, or Textarea with labels and messages. |
| Search | Arrange a decorative SVG and `input type=search` in `f-search`. | Native text value/editing; application owns results. | Optional `f-icon`, accessible label, existing Input attributes. |
| Segmented choices | Present related native radios in `f-segmented` labels. | Native checked value; Tab enters, arrows select, Space checks. | Same radio name; each input is followed by its label span. Use fieldset/legend. No tablist or behavior modes. |
| Avatar | Present initials in a native span with `f-avatar`; Blade `x-fruit::avatar`. | No interaction or keyboard behavior. | Decorative when a name is adjacent; otherwise supply an accessible identity (`label` in Blade). Scoped `--f-avatar-size`, `--f-avatar-radius`, `--f-avatar-border`, `--f-avatar-background`, `--f-avatar-color`, `--f-avatar-font-size`, and `--f-avatar-font-weight` customize presentation. |
| Sidebar | Arrange navigation links/buttons and optional native disclosure groups with `f-sidebar`; Blade `x-fruit::sidebar`, `sidebar-group` and `sidebar-item` (links). | `details` owns open; links/buttons own actions and `aria-current=page`. Native Tab, Enter/Space. | Header (workspace) and footer (account) identity lockups, heading, item, nested item (automatic inside a group), identity text, count badge or a dot badge in its place (`f-badge--dot`: a folder with no unread conversations that still holds conversations for you, all read; name the item for both, as in the Support example), decorative chevron. `mark` (`data-fruit-mark`, a named accent) colors an item's or group's icon as the legend for marked Item Rows. Tokens: `--f-sidebar-identity-gap`, `--f-sidebar-header-padding`, `--f-sidebar-footer-padding`, `--f-sidebar-item-indent`, `--f-sidebar-hover` (half the usual hover tint, so an item under the pointer never looks current). No navigation data model. |
| Toolbar | Arrange actions in a div/header with `f-toolbar`. | No added state or keyboard behavior. | Group independent controls with `f-toolbar__group`; flexible space with `f-toolbar__spacer`. |
| Badge | Present a count or short label in `span.f-badge`; Blade `x-fruit::badge`. | No value, interaction, or added keyboard behavior. | Text content; scoped semantic tokens for appearance. `variant="dot"` (`f-badge--dot`) shows a dot alone in a count's place, gray when neutral: an image (`role="img"`) with no text, named by its `aria-label` and given the same `title` (Blade takes both from its slot), for something waiting that a count would overstate. |
| Toast | Announce a short result on one `div.f-toast` outlet: `x-fruit::toaster` in Blade, or `x-data="fruitToast"` with `x-show`/`x-text="notice"` in HTML. | The outlet owns one message and its timing; hover and focus pause it, and a click or Escape closes it. Announced through `role=status`; no focus transfer. An optional initial action keeps its native control behavior. | Send messages with `Fruit::toast()` on the server, `$toast()` in Alpine, or `toast()` from `fruitui/alpine`, with an optional `tone` (success, danger). A message sent in the browser may carry an action (`{ label, run }`), such as Undo; the Blade `action` slot appears only with the initial message. See [server feedback](#server-feedback-dialogs-toasts-and-confirmations). |
| Confirmation | Ask before an action from script on one `dialog.f-confirm` outlet: `x-fruit::confirmer` in Blade, or `x-data="fruitConfirmer"` in HTML. | The outlet owns the question and its open state; requests wait their turn. `role=alertdialog`; a danger question focuses Cancel, others the action; Escape cancels. | Ask with `$confirm({ title, message, confirm, tone })` or `confirm()` from `fruitui/alpine`; it resolves true or false. See [asking before an action](#asking-before-an-action). |
| Row / Stack | Arrange independent children with `f-row` or `f-stack`. | No owned state or keyboard behavior. | Content and controls; shared spacing tokens. |
| Muted text | Apply secondary text color with `f-muted`. | Native content semantics; no state or keyboard behavior. | Shared secondary token, automatically light/dark. |
| Screen-reader text | Preserve accessible content while visually hiding it with `f-sr-only`. | Native label/text semantics. | Use on labels and descriptions; not on focusable controls. |
| Icon | Size and stroke caller-owned SVG artwork with `f-icon`. | No added state or keyboard behavior. | Decorative artwork uses `aria-hidden=true`; the enclosing control supplies its label. No icon artwork is distributed. |
| Mail shell | Opt-in: import `fruitui/mail.css` (or `mail.compat.css`) after the main stylesheet. Arrange toolbars, navigation, list, and reader using `f-mail-container` and `f-mail f-workspace`, with shared `f-pane` classes on its pane elements. | Application owns `data-view=list/message/mailboxes` and navigation. | Named container queries choose desktop, medium, and phone layouts; `--f-sidebar-width`, `--f-list-width`, and `--f-mail-mobile-height` adjust geometry. |

## Native forms and indicators

Shared `forms.css` covers checkbox/radio marks (including indeterminate checkboxes), fieldset/legend, readonly and autofilled inputs, search cancellation, and the additional native controls below. Admin table selection uses the same `f-check` styling as labeled choices. Admin and Support use the same `f-fieldset` reset and legend presentation. Scope `--f-check-size` to adjust a checkbox/radio's dimensions without changing its meaning.

| Purpose | HTML classes and element | Blade adapter |
| --- | --- | --- |
| Group fields | `fieldset.f-fieldset` with a native legend | `x-fruit::fieldset` |
| Choose files | `input.f-input.f-file type=file` | `x-fruit::file` |
| Numeric quantity | `input.f-input type=number` | `x-fruit::number` |
| Calendar value | `input.f-input type=date/datetime-local/month/week`; date and date-time in `div.f-date-picker` | `x-fruit::date` with the corresponding type |
| Time of day | `input.f-input type=time` | `x-fruit::time` |
| Color value | `input.f-input.f-color type=color` in `div.f-color-picker` | `x-fruit::color` |
| Bounded quantity | `input.f-range type=range` | `x-fruit::range` |
| Task completion/activity | `progress.f-progress` | `x-fruit::progress` |
| Bounded measurement | `meter.f-meter` | `x-fruit::meter` |

These adapters emit the native element directly. Put names, labels, validation attributes, `x-model`, and `wire:model` on the real input. Date's small subtype enum covers calendar values; it cannot become a time, file, or text control. Number, time, color, range, and file have fixed types. Keep Input for text-like entry. File uses its native `files` list: read `$event.target.files` in an Alpine `@change` action or use Livewire `wire:model` uploads; do not bind a filename with `x-model` or set a file input value. Application code owns uploads, data persistence, and announcements.

```blade
<x-fruit::fieldset>
    <legend>Import settings</legend>
    <label class="f-field">
        <span class="f-label">Attachment</span>
        <x-fruit::file name="attachment" accept=".csv" wire:model="attachment" />
    </label>
    <label class="f-field">
        <span class="f-label">Seats</span>
        <x-fruit::number name="seats" min="1" max="50" step="1" wire:model="seats" />
    </label>
</x-fruit::fieldset>
```

A readonly field has a secondary surface and text but remains focusable, selectable, and submitted. Disabled fields retain native exclusion from submission. Autofill follows the same palette through an inset surface and text styling where supported; browsers can reserve autofill properties for their own rendering. The native search clear affordance is styled in Blink/WebKit and keeps its input event. Other engines keep their own search rendering.

Browsers draw their own date, time and color popups, which CSS cannot style, so FruitUI replaces them while the native input keeps the value, typing, validation and `wire:model`:

- **Date and date-time** open a FruitUI calendar on a click or Alt+Down, following the [WAI date picker pattern](https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/examples/datepicker-dialog/): arrows move by day and week, PageUp/PageDown by month (Shift for a year), Enter chooses, Escape closes. Typing in the field's segments still works and moves the open calendar. Days outside `min`/`max` cannot be chosen; choosing a day keeps a date-time's time. Month and week keep the browser's control.
- **Time** stays typed and stepped with the arrow keys; Chromium's clock button is hidden. Firefox's cannot be hidden by CSS and still opens Firefox's picker.
- **Color** opens a swatch palette from the input's `list` datalist, or a default palette of system colors when Blade renders it without one. **Other…** expands a custom editor in the same popover: a saturation/brightness area (drag it, or use the arrow keys), a hue slider and a hex field. Values update the native input as they change and commit on release.

Without JavaScript the browser's pickers remain. For raw HTML, wrap the input in `div.f-date-picker[x-data="fruitDatePicker"]` or `div.f-color-picker[x-data="fruitColorPicker"]` with an empty `<div data-fruit-ui wire:ignore></div>`; Blade emits that markup. File dialogs stay the operating system's. MDN describes these [native styling limits](https://developer.mozilla.org/en-US/docs/Learn_web_development/Extensions/Forms/Advanced_form_styling). Numeric steppers stay available. Range keeps native stepping; Firefox exposes a filled track segment, while Blink/WebKit use the shared neutral track. No script is needed for any of these controls.

Progress represents a task: supply `value` and `max` for completion, omit `value` for indeterminate activity. Reduced motion holds the indeterminate cue still. Meter represents a measurement: native `min`, `max`, `low`, `high`, and `optimum` decide whether the fill uses success, warning, or danger. Include a visible numeric description so meaning does not depend on color. Both require a label or accessible name; progress fallback text alone is [not an accessible label](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Elements/progress#labelling). `--f-indicator-height` adjusts indicator thickness; `--f-color-width` adjusts the color field. Forced colors preserve visible controls and indicator boundaries.

## Native rich text

Within `.fruit-ui`, `blockquote`, inline `code`, `kbd`, `hr`, and `pre` use shared typography and semantic appearance tokens. Code blocks scroll within their available width, nested code avoids a second backplate, and quoted content has a subtle leading rule. These are native HTML elements and work identically in Blade without extra wrappers. For code blocks that can scroll, use `tabindex="0"`, `role="region"`, and an accessible name on the `pre` so keyboard users can scroll it; focus receives the shared accent outline. Applications choose content hierarchy and keyboard shortcut wording.

## Select

Select always uses the real native control. Shared styles in `src/css/select.css` cover its options, groups, selected/hover/focus states, and disabled options using the existing appearance tokens. In desktop browsers supporting `appearance: base-select` and `::picker(select)`, the picker has rounded rows and selection checkmarks in the browser's top layer, so scrolling panes cannot clip it. Native keyboard navigation, validation, form submission/reset, and value/action bindings remain browser-owned.

Touch devices keep their operating system's picker. Unsupported browsers retain a native select with theme-aware option colors where the platform permits them. This is progressive CSS enhancement; native popup borders, spacing, and highlights are platform-controlled in the fallback. Multiple/size listboxes keep native rendering, keyboard range selection, and row sizing; shared option styling applies where supported. They deliberately retain `appearance: auto`: accepting `base-select` does not guarantee complete listbox keyboard support. See MDN's [customizable selects](https://developer.mozilla.org/en-US/docs/Learn_web_development/Extensions/Forms/Customizable_select).

```html
<label class="f-field">
  <span class="f-label">Mailbox</span>
  <select class="f-input" name="mailbox" required>
    <option value="all">All Inboxes</option>
    <optgroup label="Accounts">
      <option value="work">Work</option>
      <option value="personal">Personal</option>
      <option value="offline" disabled>Offline Account</option>
    </optgroup>
  </select>
</label>
```

```blade
<label class="f-field">
    <span class="f-label">Included Folders</span>
    <x-fruit::select name="folders[]" multiple size="3" wire:model="folders">
        <option value="inbox">Inbox</option>
        <option value="sent">Sent</option>
        <option value="archive">Archive</option>
    </x-fruit::select>
</label>
```

A detail that is changed now and then, such as a customer's language among their details, can show as its value instead of a box: `variant="quiet"` (`f-input--quiet`) draws the chosen option in the link color, without a frame, sized to its text, and opens the same native picker on a click or from the keyboard. It stays on one line: a long value, such as a language with its own name beside it, ends in an ellipsis within its container, the chevron in view. In the customizable select that takes a button showing the chosen option, `<button type="button"><selectedcontent></selectedcontent></button>` before the options, which the Blade adapter adds (with `wire:ignore`, since the browser fills it); in HTML, add it yourself. It needs a label like any select. `control-size="small"` keeps the frame at a small button's height instead.

```blade
<dt><label for="customer-language">Language</label></dt>
<dd><x-fruit::select id="customer-language" wire:model.live="language" variant="quiet">…</x-fruit::select></dd>
```

Use ordinary `option`/`optgroup` children and native attributes. Option content stays plain text for fallback compatibility; do not add a parallel hidden input, a synthetic listbox, or another Alpine instance. Light/dark, scoped theme overrides, and forced-colors selection states work through CSS.

## Item lists and rows

Mail messages and Support tickets use the same native list and item-opening button. The list owns arrangement, the button owns activation, and the application owns which item is open. The `quiet` and `filled` variants change appearance while keeping the same button contract. The list is not a listbox and adds no required arrow-key behavior. The examples supply their own arrow-key navigation and responsive screen transitions.

```html
<ul class="f-item-list" role="list" aria-label="Conversations">
  <li>
    <button class="f-item-row f-item-row--filled"
            type="button" aria-current="true">
      <span class="f-avatar f-item-row__leading" aria-hidden="true">SC</span>
      <span class="f-item-row__top">
        <span class="f-item-row__title">Sophie Chen</span>
        <span class="f-item-row__time">10:42</span>
      </span>
      <span class="f-item-row__subtitle">A fresh start</span>
      <span class="f-item-row__preview">A few thoughts on our next release.</span>
      <span class="f-item-row__meta">Work Mailbox</span>
    </button>
  </li>
</ul>
```

```blade
<x-fruit::list-header>
    <span>Newest First</span>
    <span class="f-toolbar__spacer"></span>
    <x-fruit::button variant="ghost" size="small" data-fruit-select-toggle aria-controls="conversations" aria-pressed="false">Select</x-fruit::button>
    <x-slot:selection>
        <x-fruit::selection-bar :count="count($selected)" aria-label="Selected conversations">
            <x-fruit::button variant="ghost" class="f-button--icon" wire:click="archiveSelected" aria-label="Archive selected" title="Archive selected">…</x-fruit::button>
            <x-fruit::menu title="More actions for selected conversations">
                <x-slot:trigger class="f-button--ghost f-button--icon" aria-label="More" title="More">…</x-slot:trigger>
                <x-fruit::menu-item wire:click="markUnread">Mark as Unread</x-fruit::menu-item>
            </x-fruit::menu>
            <x-fruit::button variant="ghost" class="f-button--icon" wire:click="$set('selected', [])" aria-label="Clear Selection" title="Clear Selection">…</x-fruit::button>
        </x-fruit::selection-bar>
    </x-slot:selection>
</x-fruit::list-header>
<x-fruit::item-list id="conversations" selection="multiple" aria-label="Conversations">
    @foreach ($conversations as $conversation)
        <li>
            <x-fruit::item-row variant="filled"
                :aria-current="$openId === $conversation->id ? 'true' : null"
                wire:click="open({{ $conversation->id }})">
                {{ $conversation->sender }}
                <x-slot:leading><span class="f-avatar" aria-hidden="true">{{ $conversation->initials }}</span></x-slot:leading>
                <x-slot:trailing>{{ $conversation->time }}</x-slot:trailing>
                <x-slot:subtitle>{{ $conversation->subject }}</x-slot:subtitle>
                <x-slot:preview>{{ $conversation->preview }}</x-slot:preview>
                <x-slot:meta>{{ $conversation->mailbox_name }}</x-slot:meta>
            </x-fruit::item-row>
        </li>
    @endforeach
</x-fruit::item-list>
```

The default slot supplies the title; an explicit `title` slot can replace it. Titles are medium weight; an unread row's is bold, whatever else its state, so what's new stands out by weight as well as its dot. `unread` adds the dot, "Unread" for screen readers and `data-unread` on the row, which sets the weight; in HTML, put `data-unread` on the row yourself. `leading` is an optional decorative identity cue; `trailing` is time or similar short text; `subtitle`, `preview`, and `meta` are optional supporting content. Slot attributes reach their corresponding spans. All content inside the button must be noninteractive. For an unread cue, Blade's `unread` adds the accent dot after the time and the translated "Unread" for screen readers (`unread-label` names it otherwise); in HTML, compose `span.f-item-row__unread` with `aria-hidden=true` and separate `f-sr-only` text.

In a view across several mailboxes (or projects, or teams), `mark` says which one a row belongs to without a tag on every row: one of FruitUI's named accents (`Fruit::ACCENTS`, the same eight as the Accent Picker), drawn as a short, thin line on the row's leading edge beside its title, so a list of marked rows doesn't become stripes. A mark needs `mark-label`, the owner's name, which the row includes as screen reader text, so color is never the only cue; keep the name visible where the item opens too. Give the same accent to the owner's Sidebar Item or Sidebar Group (`mark`), whose icon takes the color and serves as the legend. Leave the mark off in a view of one mailbox, where every row would carry the same color. In HTML, set `data-fruit-mark="green"` on the row and add the `f-sr-only` name yourself. Each mark keeps 3:1 against the row in both appearances, and on a filled current row it turns the fill's text color, as the unread dot does.

```blade
<x-fruit::item-row :mark="$conversation->mailbox->accent" :mark-label="$conversation->mailbox->name.' mailbox'" wire:click="open({{ $conversation->id }})">
    {{ $conversation->customer }}
</x-fruit::item-row>

<x-fruit::sidebar-group :title="$mailbox->name" :mark="$mailbox->accent">…</x-fruit::sidebar-group>
```

Bulk selection is a separate control beside the opening button:

```blade
<li class="f-row">
    <x-fruit::checkbox name="selected[]" value="42" wire:model="selected">
        Select conversation
    </x-fruit::checkbox>
    <x-fruit::item-row wire:click="open(42)">Sophie Chen</x-fruit::item-row>
</li>
```

Apply layout overrides for the available row width when composing side-by-side controls. Set presentation properties on the list/row through CSS; they do not change the control's native purpose:

| Property | Default / purpose |
| --- | --- |
| `--f-item-list-padding` | `0 8px 8px`; scroll-area padding. |
| `--f-item-row-padding` | `14px 12px`; row padding. |
| `--f-item-row-leading-inset` | `62px` when a leading cue exists, otherwise `12px`; content and separator start inset. |
| `--f-item-row-radius` | `9px`; row corner radius. |
| `--f-item-row-subtitle-lines` | `1`; lines the subtitle (a subject) may take before it ends with an ellipsis. Support uses 2. |
| `--f-item-separator-end` | `12px`; trailing separator inset. |
| `--f-item-current-background`, `--f-item-current-hover` | Current-row surface and hover appearance. |
| `--f-item-current-color`, `--f-item-current-secondary`, `--f-item-current-unread`, `--f-item-current-mark`, `--f-item-current-border` | Current-row text, supporting text, unread cue, mark, and separator appearance. |

Current-state appearance defaults are defined on the row; override them on the row rather than an ancestor. Use semantic `--f-` color tokens so overrides retain both appearances. Responsive Mail/Support aliases now specify only spacing, typography, identity placement, and presentation overrides; shared hover, current state, separators, truncation, and preview clamping live in `src/css/patterns.css`.

## Attachments and empty states

Mail and Chat use a native `a.f-attachment`. The caller supplies the file URL and optional `download` attribute. Blade requires `href`, `:href`, or `x-bind:href` on the native link. File text remains escaped; decorated slots are normal Blade content.

```blade
<x-fruit::attachment :href="$attachment->url" download>
    {{ $attachment->name }}
    <x-slot:detail>{{ $attachment->description }}</x-slot:detail>
    <x-slot:leading><!-- Decorative file SVG --></x-slot:leading>
    <x-slot:trailing><!-- Decorative download SVG --></x-slot:trailing>
</x-fruit::attachment>
```

An image shows as itself: put an `img` in the `thumbnail` slot instead of a leading icon. The card stacks the picture (160px tall, `--f-attachment-thumbnail-height`, up to 18rem wide) above its name and size, both truncated to the picture's width, and an `actions` slot floats over the picture's top corner. Give the image `alt=""`: the name already names the link, so a description would be read twice. Give it `width` and `height` (and `loading="lazy"`) so cards keep their size while images load. In HTML, add `f-attachment--thumbnail` to the link and wrap the image in `span.f-attachment__thumbnail`.

```blade
<x-fruit::attachment :href="$attachment->url" download>
    {{ $attachment->name }}
    <x-slot:detail>{{ $attachment->size }}</x-slot:detail>
    <x-slot:thumbnail><img src="{{ $attachment->thumbnailUrl }}" alt="" width="256" height="160" loading="lazy"></x-slot:thumbnail>
    <x-slot:actions><x-fruit::button variant="ghost" class="f-button--icon" aria-label="Remove {{ $attachment->name }}">…</x-fruit::button></x-slot:actions>
</x-fruit::attachment>
```

HTML uses `f-attachment__body`, `f-attachment__detail`, and optional `f-attachment__leading` / `f-attachment__trailing` children. `--f-attachment-gap` and `--f-attachment-padding` adjust spacing. File actions remain native link actions.

All four examples use `f-empty-state` for empty results. It owns no filter state and does not automatically announce itself or move focus. Add appropriate native heading structure and independent recovery actions:

```blade
<x-fruit::empty-state>
    <x-slot:title><h2>No Conversations</h2></x-slot:title>
    Try another search.
    <x-slot:actions>
        <x-fruit::button wire:click="clearFilters">Clear Filters</x-fruit::button>
    </x-slot:actions>
</x-fruit::empty-state>
```

An optional `icon` slot contains decorative artwork. HTML uses `f-empty-state__icon`, `f-empty-state__title`, `f-empty-state__description`, and `f-empty-state__actions`. `--f-empty-gap`, `--f-empty-padding`, `--f-empty-min-height`, `--f-empty-title-size`, and `--f-empty-description-size` adjust presentation.

## Example boundaries

Charts, customer tabs, full Support inspectors, and Chat reactions remain example compositions; messages, dividers, breadcrumbs and timelines are shared. Their frames, panes, composers, facts, floating disclosures, and table presentation now use the public components below. They are identified as such in the gallery. Application records, searches, queues, assignment, billing, and routing belong to the host application. New examples must compare existing arrangements and extract common presentation once a second actual use demonstrates the need.

## Workspace frames, panes, and resizing

Mail, Support, Chat, and Admin share `.f-workspace` and `.f-pane`. A workspace supplies the grid frame; a pane supplies its surface/minimum sizing. `f-pane--column` arranges content vertically, `f-pane--scroll` scrolls the pane, and `f-pane--border-start/end` adds a divider. Inside a column pane, `f-pane__scroll` fills remaining space and scrolls independently. Name focusable scroll regions and use `tabindex="0"` for keyboard scrolling.

```html
<section class="f-workspace" aria-label="Inbox"
  style="--f-workspace-columns: var(--f-navigation-width, 220px) minmax(0, 1fr); --f-workspace-height: 600px">
  <nav id="navigation" class="f-pane f-pane--column f-pane--scroll f-pane--border-end f-sidebar" aria-label="Mailboxes">…</nav>
  <section id="content" class="f-pane f-pane--column" aria-label="Conversation">
    <header class="f-toolbar">Conversation actions</header>
    <div class="f-pane__scroll" tabindex="0" role="region" aria-label="Conversation history">…</div>
  </section>
  <div class="f-splitter" style="--f-splitter-column: 1" role="separator" tabindex="0"
    aria-orientation="vertical" aria-label="Mailboxes" aria-controls="navigation"
    x-data="fruitSplitter({pane: 'navigation', flexible: 'content', variable: '--f-navigation-width', min: 160, max: 300, reserve: 280})"></div>
</section>
```

```blade
<x-fruit::workspace aria-label="Inbox" style="--f-workspace-columns: var(--f-navigation-width, 220px) minmax(0, 1fr); --f-workspace-height: 600px">
    <nav id="navigation" class="f-pane f-pane--scroll f-sidebar" aria-label="Mailboxes">…</nav>
    <x-fruit::pane id="content" class="f-pane--column">…</x-fruit::pane>
    <x-fruit::splitter pane="navigation" flexible="content" variable="--f-navigation-width"
        :min="160" :max="300" :reserve="280" aria-label="Mailboxes" style="--f-splitter-column: 1" />
</x-fruit::workspace>
```

Workspace tokens: `--f-workspace-columns`, `--f-workspace-rows`, `--f-workspace-height`, `--f-workspace-min-height`, `--f-workspace-radius`, and `--f-workspace-background`. Pane tokens: `--f-pane-background` on the pane and `--f-pane-scroll-padding` on the scroll area. Surface overrides use semantic tokens. Native navigation/article/section elements may use the CSS classes directly; the Blade Workspace wrapper emits a section, and Pane emits a div.

Resize is optional. Register `fruitUI` on the existing Alpine/Livewire Alpine instance; each Splitter enhances only its own divider. It updates the declared `--f-` width variable on the nearest workspace. IDs must be unique and refer to distinct panes inside that frame; the flexible pane reserves `reserve` pixels while other visible tracks retain their widths. `min`/`max` are positive pixel limits. Bounds and accessible values update when the frame or other pane widths change. `--f-splitter-column` selects the pane’s grid track (default 1), and `--f-splitter-rows` the rows its handle spans (default `1 / -1`): start it below a toolbar that spans the divider, as Mail's does, so the toolbar's buttons stay clickable. Each splitter overlays its existing grid edge; it adds no extra track. Its handle lies on the far side of the edge from the pane it resizes, never over that pane's scrollbar. `edge="start"` places it at a trailing inspector's leading edge and reverses its width adjustment.

**Remembering widths.** FruitUI keeps no state, but tells you when a width is committed: a bubbling `fruit-resize` event with `{ pane, variable, value }` (pixels) after a drag ends, after keyboard steps pause, and after a double-click resets to the stylesheet's width. Store it (a cookie, the user's profile) and render it on the workspace, so the first paint is already right; the splitter starts from the rendered width.

```blade
<x-fruit::workspace style="--f-list-width: {{ (int) request()->cookie('list-width', 320) }}px"
    x-on:fruit-resize="document.cookie = `list-width=${$event.detail.value}; path=/; max-age=31536000; samesite=lax`">
    …
</x-fruit::workspace>
```

Left/Right move the divider by 8px; Shift uses 32px. Home/End select the bounds. Escape or pointer cancellation restores the width from before a drag; double-click returns to the stylesheet's width. RTL reverses physical movement correctly. Pane collapse stays with application navigation; resizing does not close a pane. No widths are persisted automatically.

Without Alpine, handles stay hidden and the CSS layout remains usable. **Applications must hide handles in compact container queries when panes stack, disappear, or are replaced by another screen.** Keep enough width for the declared minimums before enabling resizing. The four examples demonstrate this with their existing navigation attributes and breakpoints; narrowing the workspace removes inspectors first, then switches to one visible phone pane.

### The whole application window

`x-fruit::workspace frame="fill"` (`f-workspace--fill`) makes the workspace the application window: the viewport's full height (`100dvh`, or `--f-workspace-height`) without the framed border, radius and shadow. Each pane scrolls on its own through `f-pane--scroll` or an `f-pane__scroll` region, so the page itself never scrolls.

```blade
<body class="fruit-ui">
    <x-fruit::workspace frame="fill" aria-label="Help desk"
        style="--f-workspace-columns: 220px 320px minmax(0, 1fr) 260px; --f-workspace-rows: minmax(0, 1fr)">
        <x-fruit::sidebar class="f-pane f-pane--column f-pane--scroll f-pane--border-end">…</x-fruit::sidebar>
        <x-fruit::pane class="f-pane--column f-pane--border-end" role="region" aria-label="Conversations">…</x-fruit::pane>
        <x-fruit::pane class="f-pane--column app-conversation" role="region" aria-label="Conversation">
            <header class="f-toolbar">…<button class="f-button f-button--ghost app-inspector-toggle" type="button" aria-controls="inspector">Customer</button></header>
            <div class="f-pane__scroll">…</div>
        </x-fruit::pane>
        <aside id="inspector" class="f-pane f-pane--scroll f-pane--border-start app-inspector" aria-label="Customer">…</aside>
    </x-fruit::workspace>
</body>
```

**An inspector at compact widths** (the Support example's recipe). Panes adapt to the workspace's width, not the viewport's, so the same layout works in a preview frame or a split screen. Give the workspace's parent a container, drop the inspector column below a width, and show a toolbar toggle that switches the content column between the conversation and the inspector through a `data-view` attribute (Alpine, Livewire or plain script can set it). The toggle reports its state with `aria-expanded`, and the inspector gets a way back.

```css
.app-shell { container: app / inline-size; }
.app-inspector-toggle { display: none; }
@container app (max-width: 1100px) {
  .app-workspace { --f-workspace-columns: 220px 320px minmax(0, 1fr); }
  .app-inspector { display: none; }
  .app-inspector-toggle { display: inline-flex; }
  .app-workspace[data-view='inspector'] .app-conversation { display: none; }
  .app-workspace[data-view='inspector'] .app-inspector { display: block; grid-column: 3; }
}
```

The Support example (`support.html`, `examples/support/support.css`) goes further at narrower widths, showing one pane at a time with back buttons, as phones do.

## Page column

Pages that are read or filled in (settings, account and profile pages, a customer's details, reports) keep their content in one column centered in the pane, instead of stretching across a wide window where labels drift away from their fields. `x-fruit::page` gives the header, the content and the save bar the same width, so the title and Save line up with what they belong to. `width="narrow"` (640px) suits forms and settings, `medium` (880px, the default) reading and detail pages, `wide` (1200px) tables and dashboards. Settings start at their pane's edge, with a phone's margins, instead of floating in the middle of a wide window: a page in a Drill-Down level does so by itself, and `align="start"` (`f-page--start`) does it for a settings page elsewhere, such as beside the list of its pages. The `footer` slot is a save bar that stays at the bottom of the scrolling pane or window; set `--f-page-background` to the background behind the page so it covers content scrolling under it. Tabs between sibling pages (Section Navigation: a customer's Profile, Conversations, Notes) go in the `nav` slot, under the header; the page spaces them from the content, however the content is wrapped, so neither needs its own margins.

```blade
<form wire:submit="save">
    <x-fruit::page width="narrow" title="Support Mailbox" description="How this mailbox sends and receives.">
        <x-slot:nav>
            <x-fruit::section-nav aria-label="Mailbox Settings">
                <a href="/mailboxes/1/settings" aria-current="page">General</a>
                <a href="/mailboxes/1/permissions">Permissions</a>
            </x-fruit::section-nav>
        </x-slot:nav>
        <x-fruit::form-section title="Mailbox">…</x-fruit::form-section>
        <x-slot:footer>
            <p class="f-help" role="status"><span wire:dirty>You have unsaved changes.</span></p>
            <x-fruit::button wire:click="revert">Revert</x-fruit::button>
            <x-fruit::button type="submit" variant="primary">Save</x-fruit::button>
        </x-slot:footer>
    </x-fruit::page>
</form>
```

Settings work best inside the app rather than as a separate full-width page: keep the app's frame, show the settings categories in the sidebar with a way back to the app, as the first level of a [Drill-Down](#drill-down), and put each settings page in a narrow column on its level. Settings for one thing (a mailbox, a view) open in place, in a dialog or an inspector.

## Drill-Down

Settings, and other places you go down level by level (Users › a person › Permissions), show each level beside the one it was opened from. A row of one level opens the next; choosing another row replaces the levels after it. Earlier levels are a large phone's width (27.5rem, 440px), so a level never feels more cramped than the same screen on a phone, and the deepest takes the rest of the window, at least as much. A Sidebar level counts at its own width (230px). Where they don't all fit, the deepest levels show and the first of them has a Back Link to the hidden level before it; a phone shows one level at a time, each with its Back Link, as a phone's settings do. CSS alone decides what shows, from the Drill-Down's own width, so it works at any depth (up to six levels share even the widest window), without script, and through Livewire morphs.

- **Order within a level**: an item's level leads with its identity and the rows to its further pages, then its own settings, so those rows stay in view beside the level they open and a phone reaches them without scrolling past every field.
- **Levels**: the application renders the open path's levels in order, each an `x-fruit::drilldown-column` with a `title` (an `h2` that names the level's region). The first level can be a Sidebar with the `f-drilldown__column` class: the settings categories. Each level's content scrolls on its own; put a narrow Page of Form Sections in it, with section titles at level 3.
- **Current rows**: the row that opened each next level has `aria-current`: `page` for the deepest level's row, `true` for the rows above it (a Sidebar Item included). It is selected, in the accent while its level has focus.
- **Back**: give every level but the first a Back Link to the level before (`back` slot). It shows only while that level is hidden, so it's there on a phone and in narrow windows and out of the way when the levels fit. Going back opens the level before as the deepest.
- **Actions**: buttons and links for the level (New Mailbox, New User) go in the `actions` slot, beside the title.
- **An optional level**: at the root of settings nothing is chosen yet. A wide window would otherwise show the categories beside empty space, so render the first page anyway, marked `optional`: it shows beside the categories where there's room, and a phone shows the categories instead.
- **Focus**: `x-data="fruitDrilldown"` on the Drill-Down keeps focus in view as levels change, however they change (Alpine, a Livewire morph). The row that opened a level keeps focus while it's still shown; where it went out of view, focus moves to the new level's title, and going back to the row that leads where you were. Updates that don't change the levels leave focus alone, and so do the first levels of a Drill-Down that starts with `aria-busy="true"`, drawn before its levels are known: a page that loads takes no focus. It also scrolls each level to its current row when that starts out of view, as in a long list after a page load, scrolling only the level.
- **URLs**: every level is a URL (a route, or a Livewire `#[Url]` property), so each opens in a new tab, reloads where it was and works with the browser's Back. Rows are real links; with Livewire, `wire:click.prevent="$set(…)"` or `wire:navigate` opens a level without a full page load.
- **Frame**: inside a Workspace the Drill-Down fills the frame, so `frame="fill"` makes it the whole window; dialogs and toasts go beside it in the Workspace.
- **Surfaces and alignment**: levels sit on the grouped background, under their groups, and a Page in a level starts at the level's edge with a phone's margins, so the deepest level's form lines up with the levels beside it instead of floating in the middle of a wide window.
- **Filtering**: a search above a level's rows filters them with `hidden` (Alpine's `x-bind:hidden`, not `x-show`), so the group's hairlines and rounded corners follow the rows still shown.
- **Selectors**: the layout uses Selectors Level 4 (`:nth-last-child(n of S)`). A CSS minifier that rewrites it (some PHP minifiers turn `1 of .x` into `1of .x`) drops the layout; publish FruitUI's built CSS as it is.

```blade
<x-fruit::workspace frame="fill" aria-label="Settings">
    <x-fruit::drilldown x-data="fruitDrilldown">
        <x-fruit::sidebar class="f-drilldown__column" aria-label="Settings">
            <x-fruit::sidebar-item href="/settings/users" aria-current="true">Users</x-fruit::sidebar-item>
        </x-fruit::sidebar>
        <x-fruit::drilldown-column title="Users" id="users">
            <x-slot:back><x-fruit::back-link href="/settings" wire:navigate>Settings</x-fruit::back-link></x-slot:back>
            <x-slot:actions><a class="f-button f-button--small" href="/settings/users/new" wire:navigate>New User</a></x-slot:actions>
            <x-fruit::page width="narrow">
                <x-fruit::form-section>
                    <a class="f-form-row f-form-row--link" href="/settings/users/2" wire:navigate aria-current="page"><span>Mia Patel</span></a>
                </x-fruit::form-section>
            </x-fruit::page>
        </x-fruit::drilldown-column>
        <x-fruit::drilldown-column title="Mia Patel" id="person">
            <x-slot:back><x-fruit::back-link href="/settings/users" wire:navigate>Users</x-fruit::back-link></x-slot:back>
            <x-fruit::page width="narrow">…</x-fruit::page>
        </x-fruit::drilldown-column>
    </x-fruit::drilldown>
</x-fruit::workspace>
```

## Chat histories

A chat conversation reads from the bottom up: oldest at the top, the newest message just above a composer docked at the bottom. `x-fruit::history` is the scrolling part. It opens at the newest message and stays there as messages arrive, images load or a Livewire morph changes the thread, unless the reader has scrolled back: then new messages leave them where they are, and Jump to Latest appears. Sending from the composer in the same pane returns to the newest message. When replacing a bounded window of messages, give each retained row a stable `data-fruit-history-anchor` value and call `preservePosition(() => $wire.loadOlder())` on its load button; the first visible retained row stays in place. The Jump to Latest button emits a cancelable `fruit-history-latest` event before scrolling; a host showing an older window can cancel it, load the newest window, then call `jumpToLatest({ focus: true })`. Separate days with a labelled `x-fruit::divider`, one thread per day. A compact thread (`density="compact"`) with inline messages gives it the look of a chat: rows close together without lines between them, the name and time on one line. When one person sends several messages in a row, mark each after the first `continued`: the name and avatar then show once per run, as chat apps do. A message marked in its header, such as a pinned one, starts a new run so the mark sits beside its time. A chat message shows only the name and the time: leave out the Customer and Reply labels and header lines such as the customer's device (put those in the conversation's heading); notes keep their Internal note label. The default, comfortable thread is the email presentation.

A chat should look like one the moment it opens, without looking for the composer. The history sits on the grouped background (`--f-grouped-background`), and so do a typing line and composer docked below it, while an email thread stays on the plain surface, like a letter. `--f-history-background` sets another surface for a history and what follows it. Give the conversation's heading the same distinction: a chat leads with the person (their avatar and name, then the channel, such as Website Chat), an email with its subject. Text in the accent inside a history, such as mentions, uses `--f-accent-text`, which keeps 4.5:1 on the grouped background.

```blade
<section class="f-pane f-pane--column" aria-label="Conversation">
    <x-fruit::history aria-label="Conversation with Sophie Chen">
        <x-fruit::divider>Today</x-fruit::divider>
        <x-fruit::thread density="compact">
            @foreach ($messages as $message)
                <li wire:key="message-{{ $message->id }}">…</li>
            @endforeach
        </x-fruit::thread>
    </x-fruit::history>
    <x-fruit::typing>{{ $typing }}</x-fruit::typing>
    <x-fruit::composer wire:submit="send">…</x-fruit::composer>
</section>
```

The pane is a flex column, so the history takes the remaining height and scrolls while the composer stays in view. A chat's composer is a single-line message field: put the textarea (`rows="1"`) and its icon buttons in a `div.f-composer__field`. It grows as Shift+Enter adds lines, Enter sends, and the Send button (`f-composer__send`) appears only on touch screens, whose keyboards have no Shift+Enter. Say "Enter to send, Shift+Enter for a new line" in a visually hidden description of the textarea.

```blade
<x-fruit::composer wire:submit="send">
    <label class="f-sr-only" for="chat-message">Message Sophie Chen</label>
    <div class="f-composer__field">
        <x-fruit::textarea id="chat-message" class="f-composer__input" rows="1" wire:model="body" aria-describedby="chat-help"
            x-on:keydown.enter="if (!$event.shiftKey && !$event.isComposing && !$event.defaultPrevented) { $event.preventDefault(); $el.form.requestSubmit() }" />
        <x-fruit::button variant="ghost" class="f-button--icon" aria-label="Attach Files">…</x-fruit::button>
        <x-fruit::button type="submit" variant="primary" class="f-button--icon f-composer__send" aria-label="Send">…</x-fruit::button>
    </div>
    <p class="f-sr-only" id="chat-help">Enter to send, Shift+Enter for a new line.</p>
</x-fruit::composer>
```

When a chat channel supports formatting, use the editor as the field instead of a textarea: `layout="inline"` makes it the same single line, with a Formatting button (Aa) that shows the channel's formatting bar above the text, and `enter="submit"` sends on Enter.

```blade
<x-fruit::composer wire:submit="send">
    <label class="f-sr-only" for="chat-body">Message Lena Wilson</label>
    <x-fruit::editor id="chat-body" name="body" wire:model="body" layout="inline" enter="submit"
        :formats="$channel->formats()" placeholder="Message Lena Wilson" aria-describedby="chat-help">
        <x-slot:extras>
            <x-fruit::button variant="ghost" class="f-button--icon" aria-label="Attach Files">…</x-fruit::button>
            <x-fruit::button type="submit" variant="primary" class="f-button--icon f-composer__send" aria-label="Send">…</x-fruit::button>
        </x-slot:extras>
    </x-fruit::editor>
    <p class="f-sr-only" id="chat-help">Enter to send, Shift+Enter for a new line.</p>
</x-fruit::composer>
```

On touch screens a chat message shows its actions when tapped (it needs `tabindex="-1"` to take focus), rather than under every message. An application that swaps the whole conversation without re-rendering the history (Alpine state, say) calls `jumpToLatest({ smooth: false })` inside it; with Livewire, a new conversation renders a new history that opens at its newest message. When the history is a Livewire component's own view, give the view one root element around it: Livewire takes the first element of the output as the component's root, so a view that starts with `@if` or with the history's day threads can make the first thread the root, and later updates then morph only that thread.

## Message composers

A reply composer with recipients and options keeps them in the form's header and footer: token fields for To, Cc and Bcc and a From select in `f-composer__header`, and Status and Assignee selects with a split Send button (`f-button-group` with a Menu of "Send & Close" variants) in `f-composer__footer`. Every control keeps its own label and value.

Support replies/notes and Chat conversations/threads use the same `.f-composer` native form arrangement. Compose labels and `.f-input.f-composer__input` textareas, `.f-help`/`.f-error`, optional `f-composer__header`, and `f-composer__footer`. The Blade adapter has a default content slot and forwards native form and submit attributes to the form. Labels, `x-model`, `wire:model`, validation and keyboard shortcuts remain on their real controls. It never owns drafts, reply/note modes or sending behavior.

```blade
<x-fruit::composer wire:submit="send">
    <label class="f-label" for="reply">Reply</label>
    <x-fruit::textarea id="reply" name="reply" class="f-composer__input" wire:model="draft" required aria-describedby="reply-error" />
    @error('draft') <p class="f-error" id="reply-error">{{ $message }}</p> @enderror
    <footer class="f-composer__footer"><x-fruit::button type="submit" variant="primary">Send</x-fruit::button></footer>
</x-fruit::composer>
```

**Recipient rows.** For From, To, Cc, Bcc and Subject, use `x-fruit::field layout="inline"`: a short label starts a full-width row, the control fills the rest without a box of its own, and hairlines separate the rows, as in mail apps. Stack the rows in a plain `div` so they sit without gaps. Token Field suggestions keep the row's width. Every recipient row, To included, uses a Token Field so addresses look and behave alike; a reply's fixed recipient is a `readonly` Token Field, whose tokens select and copy but have no remove button. Show Cc and Bcc on demand: a small ghost "Cc/Bcc" button after the To control, with `aria-controls` naming the rows, reveals them, moves focus to Cc and disappears; show them from the start when they already hold addresses or errors.

```blade
<div x-data="{ copies: @js($cc !== '' || $bcc !== '') }">
    <x-fruit::field label="To" layout="inline">
        <x-fruit::token-field name="to" wire:model="to" placeholder="Add a recipient">{{ $to }}</x-fruit::token-field>
        <x-fruit::button variant="ghost" size="small" x-show="!copies" aria-controls="cc-row bcc-row" aria-expanded="false"
            x-on:click="copies = true; $nextTick(() => $root.querySelector('#cc-row input')?.focus())">Cc/Bcc</x-fruit::button>
    </x-fruit::field>
    <x-fruit::field label="Cc" layout="inline" id="cc-row" x-show="copies">
        <x-fruit::token-field name="cc" wire:model="cc" placeholder="Add a recipient">{{ $cc }}</x-fruit::token-field>
    </x-fruit::field>
    <x-fruit::field label="Bcc" layout="inline" id="bcc-row" x-show="copies">
        <x-fruit::token-field name="bcc" wire:model="bcc" placeholder="Add a recipient">{{ $bcc }}</x-fruit::token-field>
    </x-fruit::field>
</div>
```

The Mail example's compose dialog and the Livewire support desk's composer use these rows.

Help desks that list a conversation newest first put the composer above the thread: `placement="top"` (`f-composer--top`) moves its dividing line below it, and Menus inside it open downward. The Support examples work this way. Chat keeps the composer at the bottom, below the newest message.

Use `--f-composer-padding`, `--f-composer-background`, `--f-composer-action-gap`, `--f-composer-footer-margin`, `--f-composer-input-min-height`, `--f-composer-input-max-height`, and `--f-composer-input-size`. Native Enter inserts a line break; Chat's send shortcut is example behavior, including Shift+Enter and composition input handling.

## Description lists

Support customer facts and Admin customer/subscription details share `.f-description-list` on a native `dl`. Supply native div groups containing `dt`/`dd`; the Blade adapter emits the same dl and accepts those groups in its default slot.

```blade
<x-fruit::description-list>
    <div><dt>Email</dt><dd>{{ $customer->email }}</dd></div>
    <div><dt>Plan</dt><dd>{{ $customer->plan }}</dd></div>
</x-fruit::description-list>
```

Tokens: `--f-description-columns` (grid tracks), `--f-description-gap`, `--f-description-margin`, `--f-description-term-size`, `--f-description-value-size`, `--f-description-value-margin`, and `--f-description-value-line-height`. Use a container query to reduce columns when facts no longer fit. Data and independent controls remain caller-owned.

## Floating disclosures

Mail's phone options and Chat's reaction picker share native `.f-floating-disclosure` details/summary, with `.f-floating-disclosure__content` holding independent actions. Default placement is below; `f-floating-disclosure--above` changes only positioning. Tokens: `--f-floating-gap`, `--f-floating-width`, `--f-floating-padding`, `--f-floating-radius`, `--f-floating-background`, `--f-floating-shadow`, and `--f-floating-backdrop`. Reduced transparency uses an opaque surface and removes blur.

```blade
<x-fruit::floating-disclosure placement="above" x-data="fruitFloatingDisclosure">
    <x-slot:trigger class="f-button">Options</x-slot:trigger>
    <x-slot:content class="f-stack">
        <x-fruit::button wire:click="markAllRead" x-on:click="close(true)">Mark All Read</x-fruit::button>
    </x-slot:content>
</x-fruit::floating-disclosure>
```

`title` is a fallback for the trigger slot. Trigger attributes go to the summary; content attributes go to the panel; default content can replace the content slot. Keep the trigger noninteractive content inside its native summary. Native Enter/Space and open state work without JavaScript. Optional `fruitFloatingDisclosure` closes on an outside pointer without changing focus, or Escape with focus return. An action can call `close(true)` after it completes. There is no menu role, focus trap or arrow-key menu model. Keep enough room for the chosen panel placement within scroll/clipping boundaries.

## Native tables

Admin customers and subscriptions share `.f-table` presentation. The primitive owns native table structure only; callers supply caption, colgroup, thead, tbody, tfoot and scoped row/column headers. A table doesn't make people scroll sideways, where a long list would put the scrollbar at its far end: in a surrounding `.f-table__scroll` narrower than 40rem (a phone, a Drill-Down level), each row is a record. Its leading cell (the row header, else the first cell) shares the first line with unlabelled cells, such as a selection checkbox and the row's actions, and each value follows beneath, named by its cell's `data-label` (`<td data-label="Status">`); empty cells drop out. The column headings stay for screen readers, and headings with controls (sort buttons, select all) stay in view as a bar. Keep `--f-table-min-width` within 40rem, so the columns fit wherever they aren't stacked. A long list in a Drill-Down level reads even better as rows that open each record as the next level. Sorting uses independent native buttons and caller-owned `aria-sort` on headers. Selection uses independent checkboxes and optional `data-selected="true"` row presentation.

```blade
<div class="f-table__scroll" tabindex="0" role="region" aria-label="Customers">
    <x-fruit::table>
        <caption>Customers</caption>
        <thead><tr><th scope="col">Name</th><th scope="col">Plan</th></tr></thead>
        <tbody>@foreach ($customers as $customer)
            <tr><th scope="row">{{ $customer->name }}</th><td data-label="Plan">{{ $customer->plan }}</td></tr>
        @endforeach</tbody>
    </x-fruit::table>
</div>
```

Tokens: `--f-table-min-width`, `--f-table-font-size`, `--f-table-heading-size`, `--f-table-cell-padding`, and `--f-table-heading-padding`. Text wraps by default; examples may scope nowrap on suitable columns. There is no record fetching, sorting, pagination or CRUD dispatcher in the primitive. Native reading semantics are unchanged in HTML, Blade and Livewire.

## Menus, searchable choices, tokens and rich text

Menus, Combobox, Token Field, Editor, Alert, Tabs, Section Nav, Pagination, Upload rows and related compositions. Every family has a gallery specimen with HTML and Blade usage; the [policy](component-policy.md#blade-contracts) lists the semantic contracts.

### Choosing a control

| Need | Use | Value and responsibility |
| --- | --- | --- |
| A persistent message | `f-alert` / `x-fruit::alert` | Application chooses message, tone, actions, and any live announcement role. |
| Action commands | `f-menu` + `f-menu-item` | `fruitMenu` owns command focus and dismissal; application owns commands. |
| Commands for one item, on right-click | `f-context-menu` / `x-fruit::context-menu` | `fruitContextMenu` owns opening, focus and dismissal; one menu with `targets` serves every row of a list. The same commands must also be reachable elsewhere. |
| Independent popup controls | Floating Disclosure | Ordinary controls retain their own keyboard contracts. |
| One searchable existing option | `f-combobox` / `x-fruit::combobox` | The native single select owns its scalar value. |
| Recipients or tags | `f-token-field` / `x-fruit::token-field` | The native textarea owns a newline-delimited string; `submit="list"` posts `name[]` values, and an `options` slot suggests entries (`search="server"` for server search). |
| Rich formatted text | `f-editor` / `x-fruit::editor` | The native textarea owns HTML; an optional Tiptap module supplies editing. |
| Related panels in one page | `f-tabs`, `f-tab` | Linked tabs/panels; optional `fruitTabs`, or existing route-aware callbacks. |
| Related pages | `f-section-nav` | Ordinary links and `aria-current="page"`. |
| Page controls | `f-pagination` | Application pagination; independent links or native buttons. |

Menus follow the [WAI menu button keyboard pattern](https://www.w3.org/WAI/ARIA/apg/patterns/menu-button/); searchable selection follows the [combobox pattern](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/). Popups use the [browser top layer](https://developer.mozilla.org/en-US/docs/Web/API/Popover_API/Using) where available so scrollable panes do not clip them; unsupported browsers retain positioned panels. Register the existing plugin before Alpine starts, including Livewire's Alpine instance. Helpers do not start another instance.

```js
import fruitUI from 'fruitui/alpine';
fruitUI(Alpine);
```

### Filters

A list's filters go in one Filter menu rather than a button each, so more can join it later. Its trigger is a pull-down button with a funnel icon, reading "Filter" until a filter is in effect, then naming them ("Unread, Mia Patel"; its `aria-label` adds "Filter:" before the names). Inside, an `x-fruit::menu-group` per kind of filter: Menu Checkboxes for filters that combine (Unread, High Priority), Menu Radios for a choice within one kind (Status, Assigned To) with an "Any" item first. A group appears only in views where it narrows anything, and a Clear Filters item follows a separator while any filter is in effect. Each choice closes the menu, as in mail apps. The Support example's list does this.

### Pull-down chevrons

A Menu whose trigger is text, a pull-down button, shows a chevron after it: Blade adds it to the default `title` trigger. A custom `trigger` slot chooses: add `<span class="f-menu__chevron" aria-hidden="true"></span>` after its text, use the chevron alone in an `f-button--icon` trigger with an `aria-label` (the menu half of a split button), or leave it out for an icon-only "more" button.

```blade
<x-fruit::menu title="Sort">…</x-fruit::menu>

<div class="f-button-group">
    <x-fruit::button type="submit">Send Reply</x-fruit::button>
    <x-fruit::menu title="Send options">
        <x-slot:trigger class="f-button--icon" aria-label="Send options"><span class="f-menu__chevron" aria-hidden="true"></span></x-slot:trigger>
        …
    </x-fruit::menu>
</div>
```

### Context menus

A context menu holds commands for the element it sits in: put it inside a message or card, after the content (for the rows of a list, see `targets` below). A secondary click opens it at the pointer; Shift+F10 or the context-menu key opens it below the focused control. It uses the same Menu Items, Checkboxes, Radios, Links, Separators and Groups as Menu, with the same arrows, Home/End and typeahead. Escape or Tab closes it and returns focus; activating a command closes it too. While it is open, its target carries `data-fruit-context-open` and an accent outline.

Context menus are hidden by nature, so offer every command somewhere visible as well: a toolbar, a Menu, or the selection bar. Without JavaScript the browser's own context menu remains.

In a list, put one menu beside the list instead of one in every row: `targets` (`data-fruit-targets` in HTML) is a selector for the rows it serves within its parent, and it opens for the one under the pointer or focus. `target` in the menu's Alpine scope is the element it opened for (its parent, without `targets`), set before it shows, so commands read the row's data with `x-text`, `x-show`, `@click` or `wire:click`; Livewire passes Alpine names in `wire:click` through, so `wire:click="close(target.dataset.id)"` calls `close` with that row's id. With `targets`, `target` is `null` until the menu first opens, so bindings that run before then use `target?.`. Afterwards it stays the element it last opened for, which a Livewire morph may since have removed while its bindings run again; a helper that walks the DOM from it checks `target.isConnected` (or its `parentElement`) first. Elsewhere in the parent, the browser's own menu remains. A long server-rendered list stays small this way, since its rows no longer each carry the menu.

```blade
<x-fruit::item-list aria-label="Conversations">
    @foreach ($tickets as $ticket)
        <li wire:key="ticket-{{ $ticket->id }}" data-id="{{ $ticket->id }}" data-status="{{ $ticket->status }}">
            <x-fruit::item-row wire:click="open({{ $ticket->id }})">{{ $ticket->subject }}</x-fruit::item-row>
        </li>
    @endforeach
</x-fruit::item-list>
<x-fruit::context-menu targets="li[data-id]" title="Conversation actions">
    <x-fruit::menu-item wire:click="open(target.dataset.id)">Open Conversation</x-fruit::menu-item>
    <x-fruit::menu-item wire:click="close(target.dataset.id)" x-show="target?.dataset.status === 'open'">Close Conversation</x-fruit::menu-item>
</x-fruit::context-menu>
```

In a list with multiple selection, a context menu on a selected item acts on the whole selection, as mail apps do; say so in its label ("Actions for 3 conversations"). On any other item it acts on that item alone and leaves the selection as it is. A command that toggles (Mark as Read or Unread, Close or Reopen) names what it will do to the one item, or the selection bar's own wording for several. The Support example's conversation rows show it.

```blade
<li wire:key="ticket-{{ $ticket->id }}">
    <x-fruit::item-row wire:click="open({{ $ticket->id }})">{{ $ticket->subject }}</x-fruit::item-row>
    <x-fruit::context-menu title="Conversation actions">
        <x-fruit::menu-item wire:click="open({{ $ticket->id }})">Open Conversation</x-fruit::menu-item>
        <x-fruit::menu-item wire:click="close({{ $ticket->id }})">Close Conversation</x-fruit::menu-item>
    </x-fruit::context-menu>
</li>
```

For raw HTML, put `x-data="fruitCombobox"` on a `div.f-combobox` containing `select.f-input[data-fruit-control]`. Token Field uses `div.f-token-field[x-data="fruitTokenField"]` with `textarea.f-input[data-fruit-control]`. Blade emits that markup. Give the native control a label, name, initial value, and validation/model attributes. The helper creates an unnamed query, copies accessible labels/descriptions, and publishes native events when values change. Editor publishes input while typing and committed change on widget blur. See [adoption contracts](adoption.md) for wrapper attributes, localization and Field associations. Without JavaScript, the select or textarea remains editable and submits the same value format.

Blade includes stable `wire:ignore` containers for generated UI. The named native control remains outside them, so Livewire can update its model, options, labels, validation, disabled, and readonly attributes. For handwritten Livewire markup, include an empty `<div data-fruit-ui wire:ignore></div>` beside the native select/textarea. Rich Editor's toolbar and surface each use `wire:ignore`; its textarea remains outside those boundaries. Keep a widget's DOM identity stable, or key an outer container when replacing it.

```blade
<label for="assignee">Assigned To</label>
<x-fruit::combobox id="assignee" name="assignee" wire:model.live="assignee">
    <option value="">Unassigned</option>
    <option value="alex">Alex Morgan</option>
</x-fruit::combobox>

<label for="cc">Cc</label>
<x-fruit::token-field id="cc" name="cc" wire:model="cc"
    placeholder="Add a recipient">{{ $cc }}</x-fruit::token-field>
```

Token entry adds on Enter, comma, or a multiline/comma paste. Values are trimmed and exact duplicates are ignored. A token is selected while it has focus, shown in the accent: a click selects it, as do Backspace or Left in the empty entry for the last token. Left/Right move between tokens; Delete or Backspace removes the selected token, Ctrl/Cmd+C copies its value and Ctrl/Cmd+X cuts it; Escape or typing returns to entry. Its remove button stays a native button for pointers and Enter. A `readonly` field shows its tokens without remove buttons or a placeholder; they still select and copy. The textarea's `autofocus` passes to the entry, so a dialog that opens focuses it. Adding is atomic for a paste: if application validation rejects any value, the native value is unchanged. Applications can cancel the bubbling `fruit-token-add` event and set `event.detail.error`, or normalize `event.detail.value`. Existing server-provided values are not validated by this event; validate the entire submitted string on the server.

On the server, `FruitUI\Fruit::tokens()` splits the value the way the field shows it: trimmed, without blank lines or exact duplicates. It also accepts the array that `submit="list"` posts. The `FruitUI\Rules\Tokens` rule applies ordinary Laravel rules to every token and reports a failure under the field's own key, so `x-fruit::field` shows it. Bind an existing array back with `implode("\n", $tags)`.

```php
use FruitUI\Fruit;
use FruitUI\Rules\Tokens;

public string $cc = '';

public function send(): void
{
    $this->validate(['cc' => ['nullable', new Tokens('email')]]);

    $recipients = Fruit::tokens($this->cc); // ['ann@example.com', 'bob@example.com']
}
```

**Posting a list.** Controllers that expect an array take `submit="list"` (`data-fruit-submit="list"` on the wrapper in HTML). Once enhanced, the textarea's name moves to one hidden `name[]` input per token, kept in sync, so a form posts `cc[]=ann@example.com&cc[]=bob@example.com`. Without JavaScript the textarea still posts the text, so read it with `Fruit::tokens($request->input('cc'))` or validate with `new Tokens('email')`, which accept either form. With no tokens nothing posts under the name, as with unchecked checkboxes. `wire:model` and `x-model` keep binding the newline-delimited text.

**Suggestions.** An `options` slot (a `<datalist>` inside the wrapper in HTML) offers entries while typing, label first and value after; tokens already added are left out. Up/Down choose, Enter or Tab adds the highlighted suggestion, a comma adds the text as typed, and Escape closes the list. Every keystroke sends a bubbling `fruit-suggest` event with `detail.query`. For server search, set `search="server"` (`data-fruit-search="server"`) and answer the event with new options; the list shows them as supplied, without matching them again, and refreshes while the field has focus:

```blade
<x-fruit::token-field name="cc" wire:model="cc" search="server"
    x-on:fruit-suggest.debounce.200ms="$wire.set('contactSearch', $event.detail.query)">
    {{ $cc }}
    <x-slot:options>
        @foreach ($this->contactMatches as $email => $name)
            <option value="{{ $email }}">{{ $name }}</option>
        @endforeach
    </x-slot:options>
</x-fruit::token-field>
```

The Livewire support desk's Cc field works this way. Without Livewire, replace the datalist's options from the event handler (for example after a `fetch`).

Dispatch `fruit-token-reset` on the native textarea to discard pending entry and validation feedback without changing committed tokens. Mail uses it when starting another draft, including when the serialized model was already empty. Ordinary form resets also clear pending entry.

```html
<textarea data-fruit-control name="cc"
  @fruit-token-add="if (!isRecipient($event.detail.value)) {
    $event.detail.error = 'Enter an email address.';
    $event.preventDefault();
  }"></textarea>
```

**Searching on the server.** For long lists such as customers, set `search="server"` on Combobox (`data-fruit-search="server"` on the wrapper in HTML). Typing sends a bubbling `fruit-suggest` event with `detail.query`; answer it by replacing the select's options. The open list follows the new options as supplied, without matching them again. Keep the current choice among the options (marked `selected`) so the native value survives each search, and use an empty hidden option with a `placeholder` for no choice:

```blade
<x-fruit::combobox name="customer" wire:model="customer" search="server" placeholder="Search customers"
    x-on:fruit-suggest.debounce.200ms="$wire.set('customerSearch', $event.detail.query)">
    <option value="" hidden></option>
    @foreach ($this->customerMatches as $id => $name) {{-- includes the current choice --}}
        <option value="{{ $id }}" @selected((string) $id === $customer)>{{ $name }}</option>
    @endforeach
</x-fruit::combobox>
```

The Livewire support desk's Merge into field works this way. Without Livewire, replace the options from the event handler after a `fetch`.

Choice queries keep focus while `aria-activedescendant` identifies the highlighted option. Up/Down navigate, Enter commits, Escape restores the selected label, and Tab leaves without changing the selection. Disabled options/optgroups are skipped. The enhanced controls preserve form resets, native required/disabled/readonly behavior, label focus, external Alpine model updates, and helper cleanup. Combobox does not support multiple/size modes; use Select for native multiple selection or Token Field for free text tokens.

### Text completions

`x-fruit::autocomplete` suggests completions while typing in one Input or Textarea: mentions after `@`, emoji after `:`, saved replies after `/`, or, without a `trigger`, the current word (for recipient fields). Options are `<option>` elements in its `options` slot; the value is inserted and the label shown. The native control keeps its value, name, models and Field association; inserting a suggestion sends `input` and `change`, so `wire:model` and `x-model` update. For server search, re-render the options from Livewire as the text changes.

```blade
<x-fruit::autocomplete trigger="@">
    <x-fruit::textarea name="reply" wire:model="reply" />
    <x-slot:options>
        @foreach ($agents as $agent)
            <option value="{{ '@'.$agent->handle }}">{{ $agent->name }}</option>
        @endforeach
    </x-slot:options>
</x-fruit::autocomplete>
```

Up/Down choose, Enter or Tab inserts, Escape closes. The control gets `aria-autocomplete="list"` and `aria-activedescendant`; a polite status announces the number of suggestions.

### Command palette

`x-fruit::command-palette` is a modal search over destinations and actions, opened by Cmd/Ctrl with its `shortcut`, or by name like a named Dialog (`Fruit::openDialog('commands')`, `$dispatch('fruit-dialog-open', { name: 'commands' })`). `x-fruit::command-link` items navigate (including `wire:navigate`); `x-fruit::command` items run an action (`wire:click`, `@click`); `x-fruit::command-group` labels related items. Typing filters by label, Up/Down move the highlight, Enter activates it and closes the palette, Escape closes it.

```blade
<x-fruit::command-palette name="commands" shortcut="k" label="Go To">
    <x-fruit::command-group label="Mailboxes">
        <x-fruit::command-link href="{{ route('mailbox', 'inbox') }}" wire:navigate>Inbox</x-fruit::command-link>
    </x-fruit::command-group>
    <x-fruit::command wire:click="compose" shortcut="⌘N">New Message</x-fruit::command>
</x-fruit::command-palette>
```

### Optional rich editing

The core Alpine module does not import Tiptap. Import the separate integration on pages that need editing. Its optional peers (installed only by source-editor consumers) are `@tiptap/core`, `@tiptap/pm`, `@tiptap/starter-kit` and `@lezer/markdown`, which reads Markdown mode; [Tiptap's vanilla installation](https://tiptap.dev/docs/editor/getting-started/install/vanilla-javascript) describes the underlying editor.

```js
import fruitEditor from 'fruitui/editor';
fruitEditor(Alpine); // before this same Alpine instance starts
```

Without a bundler, link the prebuilt `editor.global.js` (published with the other assets); it registers itself on the page's Alpine, including the one Livewire injects, whether it loads before or after `livewire.global.js`.

**Links, images and formatting.** The default toolbar is compact icon buttons in groups (bold and italic; lists and quote; link, image and remove formatting; undo and redo), each named by its accessible label and tooltip. It adds Link, Image and Remove formatting (`data-fruit-command` `link`, `image` and `clear` in a custom toolbar). Link opens a small popover for the address: it links the selected text, edits the link the cursor is in, or removes it. Image inserts a picture by address. Images are accepted only by address; pasted `data:` images are refused, so files go through the upload hook below.

**Formats.** Where the message goes decides the markup it can carry: email takes everything, a chat channel such as Telegram bold, italic and links, another only plain text. Pass the channel's formats as `formats` (a list of `bold`, `italic`, `bulletList`, `orderedList`, `blockquote`, `link`, `image`; `[]` for plain text): the toolbar shows only those commands, plus Remove Formatting, Undo and Redo, and the editor itself produces only that markup, so keyboard shortcuts, Markdown-style typing and pasted content cannot add more. Without `formats` everything is allowed. The formats are read when the editor starts; render a new editor (a new `wire:key`) when the channel changes.

```blade
<x-fruit::editor name="body" wire:model="body" :formats="$conversation->channel->formats()" />
```

**Pasting, links and locking.** `paste="plain"` (the `data-fruit-paste` attribute on the editor element) pastes text without formatting; the editor reads it on every paste, so changing the attribute switches modes at runtime, for example from a user's "paste without formatting" setting. Typed and pasted addresses become links. Setting or removing `readonly` or `disabled` on the textarea, at any time, locks or unlocks the rich surface, for example while a message sends. A disabled field takes no content, so its toolbar, application buttons included, is inert while it's disabled; in the inline layout, disable the buttons at the end of the line yourself.

**Application buttons.** The `extras` slot adds buttons or Menus after the default toolbar, behind a separator, without replacing it: Insert variable, Attach file, Saved replies. They act through `$dispatch('fruit-editor-insert', { html })`; a Menu's popup opens in the top layer.

```blade
<x-fruit::editor wire:model="body">
    <x-slot:extras>
        <x-fruit::menu title="Insert Variable">
            <x-slot:trigger class="f-button--ghost">Insert Variable<span class="f-menu__chevron" aria-hidden="true"></span></x-slot:trigger>
            <x-fruit::menu-item x-on:click="$dispatch('fruit-editor-insert', { html: '{%customer.firstName%}' })">Customer First Name</x-fruit::menu-item>
        </x-fruit::menu>
    </x-slot:extras>
</x-fruit::editor>
```

**Markdown.** `mode="markdown"` lets people write Markdown instead, and the value is the Markdown as written, so that is what `wire:model` and a form post receive. The syntax stays in view, dimmed, and shows its effect as people type: `**bold**` is bold, a link's text takes the link color and its address is dimmed, a `#` heading is larger, a `>` quote sits on a bar and code is monospaced. Syntax that isn't finished, such as `**bold` without its closing stars, stays plain. The editor reads it as CommonMark with GitHub's extensions (tables, task lists, `~~strikethrough~~`, bare addresses), as Laravel's `Str::markdown()` renders it. Store it as Markdown and render it to HTML on the server where it's shown or sent, with a renderer that allows only the field's `formats`, treats a single line break as a line break (league/commonmark: `renderer.soft_break` `"<br />\n"`) and strips raw HTML (`html_input` `strip`, `allow_unsafe_links` false). The same toolbar writes the syntax around the selection (`**bold**`, `*italic*`, `- ` and `1. ` lists, `> ` quotes, `[text](address)`, `![](address)`) and again takes it off, and its buttons are pressed for the formatting the selection has; Remove Formatting strips the formatting the selection touches. Enter continues a list, task or quote and ends it on an empty item, and Shift+Enter breaks the line without continuing it; with `enter="submit"` Enter sends outside a list. Pasted formatting arrives as Markdown, read through the field's `formats` first; Markdown copied from a code editor or a Markdown field arrives as written, and `paste="plain"` takes the text as it is. Each toolbar change is its own undo step. Nothing is converted when the editor opens or the form is sent, so give it Markdown. Without the editor plugin, people write in the textarea itself. A mailbox's settings in the Support example write its signature and automatic reply in Markdown, each with a preview as customers will see it.

```blade
<x-fruit::editor name="body" mode="markdown" wire:model="body" :formats="['bold', 'italic', 'link', 'bulletList']">
    <x-slot:extras>
        <x-fruit::menu title="Insert Variable">
            <x-slot:trigger class="f-button--ghost">Insert Variable<span class="f-menu__chevron" aria-hidden="true"></span></x-slot:trigger>
            <x-fruit::menu-item x-on:click="$dispatch('fruit-editor-insert', { markdown: '{%customer.firstName%}', html: '{%customer.firstName%}' })">Customer First Name</x-fruit::menu-item>
        </x-fruit::menu>
    </x-slot:extras>
</x-fruit::editor>
```

**Switching to Markdown.** A field written before it took Markdown can switch to it in place: dispatch `fruit-editor-mode` with `{ mode: 'markdown' }` on or inside the editor, or on `window` with `target`, as for the content requests below. The rich content becomes Markdown, converted as pasted formatting is, so from what the person sees within the field's `formats`, and the editor continues in Markdown mode (`data-fruit-mode="markdown"`). The textarea's value is now the Markdown, published with `input` and `change`, so the person reviews it and the form or `wire:model` saves it as usual; until then nothing is stored. The switch is done when the dispatch returns. It goes one way only: an editor already in Markdown mode, or a disabled or read-only one, ignores the request. The control that asks for it belongs to the application, typically a button below the field with a note that nothing changes until saved. The switch doesn't move focus; if the control goes away, focus the editor's text (`[role=textbox]`). FruitUI leaves the textarea's `name` and other native attributes alone, so a server that tells Markdown apart by name has the application rename the textarea after the switch; with Livewire, keep the mode in the component and render `mode="markdown"` from then on, so an update keeps it. Without the editor plugin, the textarea's HTML becomes its text.

```blade
<x-fruit::editor id="reply" name="reply">{{ $savedReply->html }}</x-fruit::editor>
<x-fruit::button x-on:click="
    $dispatch('fruit-editor-mode', { target: 'reply', mode: 'markdown' });
    const reply = document.getElementById('reply');
    if (reply.closest('.f-editor').dataset.fruitMode === 'markdown') reply.name = 'reply_markdown';
">Switch to Markdown</x-fruit::button>
```

**Pasted and dropped images.** Pictures in the editor are at most 200px tall while the reply is written (`--f-editor-image-height`); they're sent at their own size. When someone pastes or drops image files, the textarea dispatches a bubbling `fruit-editor-upload` event whose `detail` holds the `files` and an `insert(url, alt)` function. Upload the files, then call `insert` with each address; the image goes where it was pasted or dropped. A field whose `formats` leave out image, such as a chat's, sends the event with `insert: null`: the application attaches the files instead. Pasted together with text, as a word processor's copy is, the text is pasted and no event is sent.

```blade
<x-fruit::editor wire:model="body"
    x-on:fruit-editor-upload="
        const body = new FormData();
        body.append('file', $event.detail.files[0]);
        fetch('{{ route('uploads.store') }}', { method: 'POST', body, headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } })
            .then(response => response.json())
            .then(({ url }) => $event.detail.insert(url))
    " />
```

With Livewire, `$wire.upload('image', file, () => $wire.storeImage().then(url => insert(url)))` uploads through the component instead.

**Inserting and replacing content.** Saved replies, drafts and signatures go through two events. `fruit-editor-insert` puts its content at the cursor and `fruit-editor-set` replaces the content with it. A request carries `{ html }`, `{ markdown }` or both, and each editor takes the one it writes: a rich editor the HTML (Markdown alone as its text), one in Markdown mode the Markdown, inserted as it is, so placeholders such as `{%customer.first_name%}` land literally (HTML alone is read as Markdown). Replacing the content doesn't move focus. Dispatch them from a button inside the editor (`$dispatch('fruit-editor-insert', { html })` in an app toolbar button), on the `.f-editor` element, or on `window` with `target` naming the editor's textarea `id` or `name`, as Livewire's `$this->dispatch('fruit-editor-set', target: 'reply', html: $draft)` does. Each request updates the native textarea with `input` and `change`, so `wire:model`, autosave listeners and form posts see it. Without the editor plugin the plain textarea answers the same requests.

```blade
<label for="signature">Reply Signature</label>
<x-fruit::editor id="signature" name="signature" wire:model="signature">
    {{ $signature }}
</x-fruit::editor>
```

The toolbar offers bold, italic, lists, quotes, undo, and redo. Tiptap handles document editing and shortcuts. The adapter escapes the initial HTML into a textarea; with JavaScript disabled it is an editable HTML source field. The editor mirrors an HTML string back to the same named textarea. Empty documents serialize as an empty string for native required validation. Readonly and disabled controls block editing; form resets and external model changes update the document. Sanitize and validate submitted HTML in the application before storing or rendering it. The editor schema is not a server sanitizer.

Use `f-prose` around sanitized message content to scope paragraph, list, quote, image, and table presentation. Wrap wide tables in `f-prose__scroll` with `role="region"`, `tabindex="0"`, and an accessible name; this keeps keyboard scrolling within the message. Do not add `f-prose` to the entire application.

### Composing the remaining pieces

`f-button-group` joins independent Buttons and Menus for split actions. `f-input-group` joins native inputs, `f-input-group__addon` units, and action buttons; use `aria-describedby` for a meaningful unit. `f-chip` holds a value and an independent `f-chip__remove` button. None owns the surrounding form's value.

**Copy button** (`x-fruit::copy-button value="…"`) copies its value to the clipboard: API keys, webhook secrets, forwarding addresses, invite links. For a moment its icon becomes a check and its label reads Copied; a polite status announces Copied, or Could not copy when the browser refuses. Without a label it is an icon button named Copy, so give it a specific `aria-label` ("Copy webhook secret"). It takes Button's `variant` (default, primary, ghost) and `size`, joins an `f-input-group` beside a read-only input, and sends a bubbling `fruit-copied` event with `detail.value`. In HTML, bind `data-fruit-copy` on the button inside `span.f-copy[x-data="fruitCopy"]` (see the gallery); pages without HTTPS fall back to the selection copy command.

```blade
<x-fruit::field label="Webhook Secret">
    <div class="f-input-group">
        <x-fruit::input id="webhook-secret" value="{{ $secret }}" readonly />
        <x-fruit::copy-button value="{{ $secret }}" aria-label="Copy webhook secret" />
    </div>
</x-fruit::field>
```

`f-upload` rows combine File, Progress, text/links, and independent cancel/retry/remove buttons. The application owns FileList handling and transport. The Mail and Support examples simulate upload progress locally and provide downloadable browser blobs; they send no files to a server. `f-spinner` is decorative activity. Reduced motion slows it rather than stopping it.

A button with work in progress sets `aria-busy="true"`; Livewire 4 sets `data-loading` on the button that sent the request, which looks the same. After `--f-busy-delay` (150ms, so quick responses never flash) a spinner covers the label. The label stays in place, so the button keeps its width and its accessible name, and it keeps focus. With the Alpine plugin, a busy button ignores further clicks and Enter/Space, including `wire:click` and form submission; without JavaScript it only shows progress, so add native `disabled` where a repeat must be impossible. To show progress text instead, such as Saving Changes…, put an `f-spinner` before the label; the button then shows both and no overlay.

A link styled as a button or menu item (`a.f-button`, `x-fruit::menu-link`) or a menu's trigger (a `summary`, given through `<x-slot:trigger aria-disabled="true">`) can't take `disabled`. Set `aria-disabled="true"` instead: it looks like a disabled button (faded, a not-allowed cursor, no hover), stays focusable so it can be found and explained, and with the Alpine plugin ignores clicks and Enter/Space, so a link isn't followed, a menu doesn't open and `wire:click` doesn't run. Tabs and options take it too. Without JavaScript only the look applies, so leave out a link's `href` where following it must be impossible.

`f-avatar` also accepts an `img` with meaningful alt text, or empty alt when an adjacent name supplies identity. `<x-fruit::avatar>` is decorative by default; `label` gives it an accessible identity and `src` renders a photo. `f-avatar-group` overlaps independent avatars; `f-presence` must have adjacent readable status or equivalent accessible text. `f-notifications` arranges grouped native lists of destination links, badges, and independent actions; unread counts and read state stay in the application.

Tooltips use `f-tooltip` with `x-data="fruitTooltip"`, a focusable control referencing a noninteractive `f-tooltip__text[role="tooltip"]` through `aria-describedby`. CSS reveals help on hover/focus; the helper dismisses on Escape, including hover-only disclosure. Keep essential labels and instructions visible. In Blade, `text-id` names the tooltip text and the trigger references it, so the association is rendered by the server and survives Livewire morphs:

```blade
<x-fruit::tooltip text="Move this conversation to the archive." text-id="archive-help">
    <x-fruit::button aria-describedby="archive-help" wire:click="archive">Archive</x-fruit::button>
</x-fruit::tooltip>
``` Alerts do not automatically acquire a live role based on tone; add `role="status"` or `role="alert"` when new feedback should be announced.

All new CSS uses existing semantic appearance tokens, follows system light/dark changes, and supports explicit theme overrides. The examples keep routing, recipient rules, upload state, and record data outside the framework.

## Conversations, selection, loading and files

These cover the core screens of helpdesks, mail and chat. Contracts are in the [policy](component-policy.md#blade-contracts); every one has a gallery specimen.

- **Message** (`x-fruit::message`): one message's avatar, author, meta, time, body, attachments and footer. `layout="inline"` suits chat (Chat's channel); `layout="stacked"` suits email and helpdesk threads (Support, Chat threads); `variant="note"` marks internal notes. Each kind is identifiable at a glance. Sent messages carry a bar on the leading edge: `direction="outgoing"` gives a teammate's a neutral bar, and `mine` gives the viewer's own the accent, as messaging apps color your own messages. Incoming messages (customers) stay plain. What is not sent is a card: `variant="note"` is yellow for internal notes, and `variant="generated"` is indigo for generated text shown as a message, with an author and time. A summary of the conversation is compact instead: `<x-fruit::generated label="Summary">…</x-fruit::generated>` shows a sparkles icon and the text on the same indigo tint, without avatar or header, and names it for screen readers; as a Thread entry it sits without hairlines. A summary can open to its background: put that in the `details` slot (`<x-slot:details><ul>…</ul></x-slot:details>`), and the summary text itself becomes the toggle, ending in a chevron, with the background below on a bar. That look is the quiet Disclosure, `x-fruit::disclosure variant="quiet"` (`f-disclosure--quiet`): no box, the summary a line in its context's text that ends in a chevron, right while closed (left in right-to-left text) and down when open, joined to the last word so it never wraps alone, and the content below on a bar in the secondary color. Message's `original` uses it too. A thread reads in the reader's language: when a message has a machine translation, the translation is the message, and the original goes in the `original` slot, collapsed under its `label` (`<x-slot:original lang="da" label="Translated from Danish">…</x-slot:original>`, with the reader's `lang` on the message). The label shows on a quiet line with a translate icon and a chevron; opening it (a native `details`, so find in page opens it too) shows the original below, on a bar, in its own `lang`. A reply written in the reader's language and sent translated works the other way round: what they wrote is the message, and the version sent is the `original` (`label="Sent in Danish"`). Without a translation, the message is the original as usual. When one was expected and there is none, say so on the same quiet line, below the message where a translation's line would be: `<x-slot:original label="Not translated">` with the reason inside (no text to translate, already in the reader's language, the day's AI budget used, an error), collapsed like the rest, so every message's language line looks alike. A translation still on its way can use `status`. A picture in a message, received or sent, shows as a thumbnail where it sits (120px tall at most, `--f-message-image-height`), so the text around it keeps its place; smaller pictures such as logos keep their size. Link each to the full image with `<a class="f-message__image" href="…" target="_blank">` around the `img`, named by the image's `alt`. The email itself still carries the picture inline. What is not sent names its kind in `meta` ("Internal Note", "Summary · Generated, not sent"), so color is never the only cue; customers' messages and replies need no meta line, since the name and the sent bar (a shape, not only a color) tell them apart, and an accessible name such as "Customer Message" says it to screen readers. Email lays itself out with tables (a signature, a newsletter's columns), so tables in a message keep their own attributes, without the grid that prose gives data tables. Fold a signature away at the end of the body in a quiet Disclosure (`<x-fruit::disclosure variant="quiet" title="Signature">`): in a message, its label is small and secondary, like the original's. Tidy the email's blank space before rendering it, since CSS can't tell an empty paragraph from a short one: drop blank lines at the start and end, and collapse a run of blank lines to one. Reactions and reply counts are independent controls in the footer. The `actions` slot holds quick actions (react, reply in thread, quote) in a labelled group that appears at the message's top corner on hover or whenever focus is inside it, and stays visible on touch screens; stacked messages give it a column beside the header so the time stays readable. Offer the same commands elsewhere when they matter, since hover is not discoverable.
- **Long histories**: render a bounded window of messages and load earlier or newer pages on request, rather than the whole history. Wrap each page action in History's `preservePosition()` and identify retained rows with `data-fruit-history-anchor` so replacing a window does not move the reader. The host can intercept History's `fruit-history-latest` event when it must first fetch the actual newest page. Chat apps usually add a "Jump to Latest" button once the reader scrolls back; the Chat example shows one.
- **Header lines and state**: Message's `headers` slot holds further lines under the identity (From, To, Cc, or "Assigned to Mia · Pending"); short labels such as Draft or Forwarded go in `meta`. A "…" Menu in the `actions` slot keeps the actions visible while it is open.
- **Delivery and failures**: say it once, in the `status` slot: one quiet line under the header with an icon, a short text and small actions, in `tone="danger"` for a failure or `tone="warning"` for a delay. Don't add a "Not sent" badge or an Alert inside the message as well; a box within the message and a second colored bar outweigh the message itself.

```blade
<x-slot:status tone="danger">
    Not sent: {{ $message->sendError }}
    <x-fruit::button variant="ghost" wire:click="retry({{ $message->id }})">Retry</x-fruit::button>
    <x-fruit::button variant="ghost" data-fruit-dialog-url="{{ route('messages.log', $message) }}" data-fruit-dialog-title="Delivery log">View Log</x-fruit::button>
</x-slot:status>
```

- **Attachments in a message** are compact cards side by side. Put per-file controls such as Remove in the Attachment's `actions` slot, not beside the card: the card and its actions are drawn as one, and the actions show on hover or focus.
- **Links in the header**: a link in the author (a profile) or the time (the message's own anchor, titled with the full date) keeps the header's text color and shows an underline only on hover or focus; the same holds for a thread event's time.
- **Thread** (`x-fruit::thread`, `ol.f-thread`): the list that holds a conversation's history, one `li` per message or event, in either order (the Support examples list newest first, below a top composer). Messages are divided by a hairline with `--f-thread-gap` (20px) on each side, more than the space between their own paragraphs, so each reads as one unit. Events sit closer (`--f-thread-event-gap`) without lines, and note and generated cards keep their box instead of a line. Chat channels keep inline messages without lines.
- **Thread events** (`x-fruit::message-event`): one quiet line between messages for assignments and status changes, with an optional icon, a `time`, and an `actions` slot (a "…" Menu after the time, shown on hover, focus or while open).
- **Divider** (`x-fruit::divider`): days, "New Messages" (`tone="accent"`) or reply counts (`align="start"`).
- **Timeline** (`x-fruit::timeline`, `timeline-item`): conversation history and audit logs, with a native `time`.
- **Rows as links**: `x-fruit::item-link href="…"` is the same row as a real link, for rows that are destinations: they open in a new tab, follow `target` and work without JavaScript. `current` marks the open row (`aria-current="page"`). Use Item Row (a button) for rows that act in place.
- **Leading and trailing controls**: a list item can hold a Checkbox before its row and controls after it, such as a star or follow toggle (`x-fruit::button variant="ghost" size="small" class="f-button--icon"` with `aria-pressed`). The list item then draws the row's rounded hover and current backgrounds across all of them; trailing controls sit on the title line and never wrap (`--f-item-accessory-offset` adjusts for other control heights).
- **Selecting without checkboxes**: `x-fruit::item-list selection="multiple"` keeps each item's Checkbox (the value, `wire:model` and `x-model` stay there) but hides it. Cmd/Ctrl+click toggles an item (the open item joins the first time), Shift+click selects a range, and on a focused row Shift+Up/Down extends, Cmd/Ctrl+A selects all and Escape clears; a plain click clears the selection and the row acts as usual. Checked items take the current highlight. The checkboxes stay out of sight and out of the Tab order, so the list stays uncluttered and Tab moves row to row; screen readers still reach them. An optional Select toggle (`data-fruit-select-toggle` with `aria-controls` naming the list) shows them for touch screens, which have no modifier keys; a plain click then toggles, and Tab reaches them. The Support examples leave it out. Opening a row in a new tab stays available from middle click and the context menu.
- **List header**: `x-fruit::list-header` is the row above a list: its view tools (sort, filters, Select) in the default slot, an optional `leading` control, and the Selection Bar in its `selection` slot. While items are selected the bar takes the tools' place in the same row, as mail apps do, instead of adding a band. It stays one line: the count shortens and the actions keep their size, so keep two to four icon actions with labels and tooltips and put the rest (including actions added by modules) in a "…" Menu. Place it between the search field and the list's scroll area.
- **Bulk selection**: `x-fruit::selection-bar :count="count($selected)"` shows the count and independent actions, and is hidden at zero. Client-side selection updates its `data-count` attribute instead: `x-bind:data-count="selected.length"` with Alpine, or `bar.dataset.count = n` from any script; the bar updates its translated text and hides at zero.
- **Loading**: `x-fruit::skeleton :lines="3"` inside a container with `aria-busy="true"`, for example a Livewire lazy component's `placeholder()`. Busy buttons (Livewire `data-loading`, or `aria-busy`) show a progress cursor; compose `x-fruit::spinner` beside a readable label.
- **Files**: `x-fruit::dropzone` wraps a native file input. Dropped files are filtered by `accept` and `multiple`, then assigned to the input with `input` and `change`, so `wire:model` uploads and change handlers work unchanged. Use Livewire's `temporaryUrl()` with Avatar or Attachment for previews.
- **Uploads**: `x-fruit::upload-list` with `upload-row` (`name`, `state`: uploading, complete, error, cancelled, and `progress`). With Livewire uploads, read progress from the input's `livewire-upload-progress` event, as below.
- **Notifications**: `x-fruit::notification-group heading="Today"` with `x-fruit::notification` links (`avatar`, `meta` and `badge` slots).
- **Typing**: `x-fruit::typing` renders a persistent status region; give it text such as "Mia is typing…" while someone types, and leave it empty otherwise. In a shared inbox, put one right above a conversation's composer for a teammate writing a reply there ("Noah Williams is writing a reply"), so two people don't answer at once; the Support example shows it. Say "replying" only while they type in its composer (or have text there not sent yet), not for an open composer, which a chat always has; someone who only has the conversation open is viewing, said quietly in its row and heading, never in a warning colour.
- **Back**: `x-fruit::back-link` returns to the parent screen in compact layouts, with its title truncated. Buttons that switch views in place use the `f-back` class.
- **Badges** take `tone` (accent, success, warning, danger), `variant="outline"` and a `dot` slot for status labels.
- **Menus** add Menu Checkbox, Menu Radio, Menu Link, Menu Separator, Menu Group and `shortcut` hints; checked state is the caller's (`checked` or `x-bind:aria-checked`).
- **Breadcrumbs** (`x-fruit::breadcrumbs`, `crumb`): ancestors link, the current page uses `current`.

```blade
<x-fruit::list-header>
    <span>Newest First</span>
    <span class="f-toolbar__spacer"></span>
    <x-fruit::button variant="ghost" size="small" data-fruit-select-toggle aria-controls="conversations" aria-pressed="false">Select</x-fruit::button>
    <x-slot:selection>
        <x-fruit::selection-bar :count="count($selected)" aria-label="Selected conversations">
            <x-fruit::button variant="ghost" class="f-button--icon" wire:click="archiveSelected" aria-label="Archive selected" title="Archive selected">…</x-fruit::button>
            <x-fruit::menu title="More actions for selected conversations">
                <x-slot:trigger class="f-button--ghost f-button--icon" aria-label="More" title="More">…</x-slot:trigger>
                <x-fruit::menu-item wire:click="markUnread">Mark as Unread</x-fruit::menu-item>
            </x-fruit::menu>
            <x-fruit::button variant="ghost" class="f-button--icon" wire:click="$set('selected', [])" aria-label="Clear Selection" title="Clear Selection">…</x-fruit::button>
        </x-fruit::selection-bar>
    </x-slot:selection>
</x-fruit::list-header>
<x-fruit::item-list id="conversations" selection="multiple" aria-label="Conversations">
    @foreach ($conversations as $conversation)
        <li wire:key="conversation-{{ $conversation->id }}">
            <x-fruit::checkbox wire:model.live="selected" value="{{ $conversation->id }}">
                <span class="f-sr-only">Select {{ $conversation->customer }}</span>
            </x-fruit::checkbox>
            <x-fruit::item-row wire:click="open({{ $conversation->id }})">{{ $conversation->customer }}</x-fruit::item-row>
        </li>
    @endforeach
</x-fruit::item-list>
```

```blade
<div x-data="{ progress: null }">
    <x-fruit::dropzone wire:model="attachments" multiple
        x-on:livewire-upload-start="progress = 0"
        x-on:livewire-upload-progress="progress = $event.detail.progress"
        x-on:livewire-upload-finish="progress = null" />
    <x-fruit::upload-list x-show="progress !== null">
        <li class="f-upload__row" data-state="uploading"><div class="f-upload__body">
            <strong>Uploading</strong><progress class="f-progress" max="100" :value="progress" aria-label="Upload progress"></progress>
        </div></li>
    </x-fruit::upload-list>
    <x-fruit::upload-list aria-label="Attached files">
        @foreach ($attachments as $index => $file)
            <x-fruit::upload-row :name="$file->getClientOriginalName()">
                <x-slot:actions><x-fruit::button size="small" wire:click="removeAttachment({{ $index }})">Remove</x-fruit::button></x-slot:actions>
            </x-fruit::upload-row>
        @endforeach
    </x-fruit::upload-list>
</div>
```

## App shells, icons and infinite scroll

**Persistent shells.** Put the sidebar in the layout inside `@persist('sidebar')` and give its links `wire:navigate`. The sidebar keeps its element (and scroll position) across navigations; Livewire marks the link for the current URL with `data-current`, which Sidebar Items and Section Nav style like `aria-current="page"`.

```blade
@persist('sidebar')
    <x-fruit::sidebar class="f-pane f-pane--column" aria-label="App">
        <x-fruit::sidebar-item :href="route('inbox')" :current="request()->routeIs('inbox')" wire:navigate>Inbox</x-fruit::sidebar-item>
    </x-fruit::sidebar>
@endpersist
```

**Icons.** FruitUI's own icons (chevrons, checkmarks, the editor toolbar, copy, translate and sparkles) are [Lucide](https://lucide.dev) icons, and applications should use Lucide for theirs so the two match. FruitUI ships no icon set beyond the few it draws. `.f-icon` sizes an icon (20px, or `--f-icon-size`), draws strokes in `currentColor` at a 1.75 stroke and leaves fills off, which suits Lucide's 24px outline icons. With blade-icons, use the Lucide set: `<x-lucide-archive class="f-icon" aria-hidden="true" />`; with plain SVG, copy the icon's elements into `<svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">…</svg>`. Put icons in the `icon`, `leading` or `avatar` slots, or inside buttons beside a text or `aria-label` name.

**Infinite scroll.** End the list with a sentinel that loads more when it scrolls into view, and show placeholders while it loads:

```blade
@if ($conversations->hasMorePages())
    <div wire:intersect="loadMore" aria-busy="true"><x-fruit::skeleton :lines="2" /></div>
@endif
```

**Islands and lazy placeholders.** A Livewire island renders part of a component on its own, so slow or secondary content (customer history, stats, related records) neither delays the first paint nor re-renders on every update. Give a lazy island a placeholder in the same shape: a busy container with a Skeleton. Livewire loads the island when its placeholder scrolls into view. Ordinary updates skip it; an action marked `wire:island="history"`, or `$this->renderIsland('history')` in PHP, re-renders it. The Support desk example renders the open customer's earlier conversations this way and re-renders the island from `open()`.

```blade
@island(name: 'history', lazy: true)
    @placeholder
        <section aria-label="Earlier Conversations" aria-busy="true"><x-fruit::skeleton :lines="2" /></section>
    @endplaceholder
    <section aria-labelledby="history-title">
        <h2 id="history-title">Earlier Conversations</h2>
        <x-fruit::timeline aria-labelledby="history-title">…</x-fruit::timeline>
    </section>
@endisland
```

Keep islands outside elements whose `wire:key` changes, such as a pane keyed per record: replacing the keyed element detaches the island and its next render is lost. Key an inner wrapper instead. A lazy component works the same way: return the busy Skeleton container from its `placeholder()` method.

## Field associations and validation errors

`x-fruit::field` composes one native control with its `label`, an optional `description` and its error. Child form adapters, including Checkbox, Radio and Switch, inherit the id and merged ARIA descriptions. The id is `control-id` when given, otherwise the child's own `id`, otherwise one derived from its `wire:model` or `name` (`form.email` becomes `field-form-email`). Plain HTML children need `control-id` and their own associations. Field associates exactly one control and owns no value, rule or model; use Fieldset for choice groups. When the label needs markup, give a `label` slot instead of the prop: `<x-slot:label>Type <strong>DELETE</strong> to confirm</x-slot:label>`. It still names the control, so keep it short and readable as plain text.

**Choice groups and descriptions.** Put checkboxes, radios and switches directly inside a Fieldset and they stack one per row. A choice's `description` adds help text under its label, linked with `aria-describedby` and kept out of the label so the control's name stays short; use the named slot for rich text such as a link. Application row layouts, such as a switch at the end of a settings row, still apply because the stacking rule has zero specificity.

```blade
<x-fruit::fieldset>
    <legend>Customers</legend>
    <x-fruit::switch wire:model="settings.photos" description="From Gravatar, for customers without a photo.">Customer Photos</x-fruit::switch>
    <x-fruit::checkbox wire:model="settings.manageTags">Users can manage tags</x-fruit::checkbox>
    <x-fruit::checkbox wire:model="settings.manageFolders">Users can manage custom folders</x-fruit::checkbox>
</x-fruit::fieldset>
```

The error comes from Laravel's shared `$errors` bag, the same one `@error` reads: Field shows the first message for its control's `wire:model` key, or its `name` (`items[0][title]` becomes `items.0.title`; a trailing `[]` is dropped). That covers controller validation after a redirect and Livewire `validate()` alike. `bag` reads a named bag, as with `validateWithBag()`. An explicit `error` string takes precedence, and `error=""` shows no error.

```blade
<x-fruit::field label="Email" description="Use your work address">
    <x-fruit::input type="email" wire:model.live.blur="form.email" />
</x-fruit::field>

<x-fruit::field label="Terms">
    <x-fruit::checkbox wire:model="terms">I accept the terms</x-fruit::checkbox>
</x-fruit::field>
```

Input's type is fixed at render time, with one exception: a password input may bind `x-bind:type` (or `::type`) so a toggle can reveal what was typed. Keep the toggle a separate, labelled button that reports its state with `aria-pressed`; the input keeps its name, `autocomplete` and `wire:model`.

```blade
<x-fruit::field label="Password" x-data="{ shown: false }">
    <div class="f-input-group">
        <x-fruit::input type="password" wire:model="password" autocomplete="current-password"
            x-bind:type="shown ? 'text' : 'password'" />
        <x-fruit::button type="button" x-on:click="shown = !shown" x-bind:aria-pressed="shown">Show</x-fruit::button>
    </div>
</x-fruit::field>
```

## Server feedback: dialogs, toasts and confirmations

Put one `<x-fruit::toaster />` in the layout (in HTML, one element with `x-data="fruitToast"`). It announces `fruit-toast` window events, sent by `Fruit::toast()`, the `$toast()` Alpine magic or `toast()` from `fruitui/alpine`, and, on page load, a `fruit-toast` value flashed to the session. `duration` (default 4000 ms, 0 keeps it) controls dismissal; hover and focus pause it. A click on the toast closes it, outside its action and unless it selected text to copy, and so does Escape that no menu, picker or dialog took, so it never keeps covering a control, for the pointer or for keyboard focus. It uses the top layer where supported, so an open modal dialog does not cover it; a modal makes the rest of the page inert, though, so report results of a dialog's task after it closes, or inside the dialog. It shows one message at a time and does not queue or route notifications. It sits at the window's bottom center, near the work and its Undo, and above what people act on there: a composer (or the buttons of one that fills the window), a Page's save bar, a dialog's buttons, Jump to Latest, or an on-screen keyboard, each measured as the toast shows. `--f-toast-bottom` (default `24px`) is its distance from the bottom of the window; set it on the toaster or the page to clear a bar of the application's own.

A toast has a `tone`: neutral (default), `success` or `danger`. Success and danger lead with an icon, so the tone never depends on color alone; a danger toast is announced assertively and stays twice as long. Pass it as `Fruit::toast($message, tone: 'danger')`, `$toast('Could not connect.', { tone: 'danger' })` or the event's `tone`. For an error the reader must act on, use an Alert in place or a Dialog instead.

A toast may offer one action, such as Undo. A message sent in the browser carries it as `{ label, run }`: `toast('Conversation closed.', { action: { label: 'Undo', run: reopen } })` or `$toast(…)` show a button with that label, and pressing it closes the toast and calls `run`. A toast `run` sends itself stays. Messages from the server (`Fruit::toast()`) are text only.

An initial server-rendered toast may include one independent native action instead. Put its button or link in the `action` slot and set a duration that fits the action's lifetime. Later `fruit-toast` events replace the message and hide the initial action.

```blade
<x-fruit::toaster message="Reply queued." :duration="15000" tone="success">
    <x-slot:action>
        <form method="POST" action="/replies/42/undo">
            @csrf
            <x-fruit::button type="submit" variant="ghost" size="small">Undo</x-fruit::button>
        </form>
    </x-slot:action>
</x-fruit::toaster>
```

For plain HTML, put the message in a child `<span x-text="notice">` and the control in `<div class="f-toast__action" x-show="showAction">`; initialize `fruitToast({ message: 'Reply queued.', duration: 15000, action: true })`. The same native form handles submission. For actions sent with a message, add `<div class="f-toast__action" x-show="actionLabel"><button type="button" class="f-button f-button--ghost f-button--small" x-text="actionLabel" x-on:click="runAction()"></button></div>`.

### Asking before an action

Put one `<x-fruit::confirmer />` in the layout too (in HTML, one `dialog.f-dialog.f-confirm` with `x-data="fruitConfirmer"`; see the gallery). Then ask from script; the answer is a promise of true or false:

```blade
<x-fruit::button variant="danger" x-on:click="$confirm({
    title: 'Delete this conversation?',
    message: 'It moves to Trash, where it stays for 30 days.',
    confirm: 'Delete',
    tone: 'danger',
}).then(confirmed => confirmed && $wire.delete({{ $id }}))">Delete…</x-fruit::button>
```

Put PHP values into the expression with `{{ Js::from($value) }}`, not `@js()`, which Blade does not compile inside a component tag. The outlet answers through its own `form method="dialog"`, which closes it without leaving the page: a script that marks a submitting form's button busy until the next page should skip such forms (`form.method === 'dialog'`). The outlet starts each question with its buttons ready either way. `title` is required; `message` is optional. Name the action on the confirm button ("Delete", "Empty Trash") rather than leaving the translated default OK. `tone: 'danger'` styles that button as destructive and focuses Cancel first, so Enter never destroys by accident; other questions focus the action. Escape and Cancel answer false. Requests made while one is open wait their turn. `confirm()` from `fruitui/alpine` (and `FruitUI.confirm` in the global build) works outside Alpine expressions; without a confirmer on the page, it falls back to the browser's `confirm()`. Livewire's own `wire:confirm` still uses the browser dialog; use `$confirm(…).then(…)` as above for the styled one.

`FruitUI\Fruit` sends feedback from Livewire components, form objects, actions and controllers:

```php
use FruitUI\Fruit;

Fruit::toast('Conversation closed.');   // now; outside a Livewire request, on the next page
Fruit::toast('Could not connect to the IMAP server.', tone: 'danger');
Fruit::flashToast('Closed.');           // on the next page, e.g. before $this->redirect(...)
Fruit::openDialog('close-ticket');      // Livewire requests only
Fruit::closeDialog('close-ticket');
```

A dialog opens in one of two ways. Bind its open state when the server owns it; Escape and `<form method="dialog">` buttons close it and update the property:

```blade
<x-fruit::dialog wire:model="closing" aria-labelledby="close-title">
    …
    <form method="dialog"><x-fruit::button type="submit">Cancel</x-fruit::button></form>
</x-fruit::dialog>
```

Or give it a `name` and open or close it with events, from the server (`Fruit::openDialog`) or the browser (`$dispatch('fruit-dialog-open', { name: 'close-ticket' })`). Either way, Livewire morphs leave the dialog's own attributes alone, so an open dialog stays open while its content re-renders.

In tests, `Livewire::test()` gains matching assertions. `assertToasted()` accepts a toast dispatched in the request or flashed for the next page, optionally with its exact message and tone (`assertToasted('Could not connect.', 'danger')`, or `assertToasted(tone: 'danger')`):

```php
Livewire::test(Inbox::class)
    ->call('archive')
    ->assertToasted('Conversation archived.')
    ->assertDialogClosed('confirm-archive');

Livewire::test(Inbox::class)->call('confirm')->assertDialogOpened('confirm-archive')->assertNotToasted();
```

### Suggestions

An AI reply draft, or any generated suggestion the reader reviews and uses, is `x-fruit::suggestion`: an indigo card with a sparkles icon, a `title` and `meta` (language, confidence), the suggestion as readable prose rather than a boxed field, and its actions. While it is being made, set `aria-busy="true"` (bind it with Alpine or Livewire) and a skeleton stands in for the draft; the `status` slot says what is happening with `tone="working"` (a spinner), `warning` for a slow request or `danger` for a failure. A `translation` slot shows the draft in the agent's language, and `details` holds quieter sections such as notes and the sources used (`ul.f-suggestion__sources`: the linked title, then a muted site).

```blade
<x-fruit::suggestion title="AI draft" meta="English · High confidence" x-bind:aria-busy="drafting">
    <x-slot:dismiss><x-fruit::button variant="ghost" class="f-button--icon" aria-label="Dismiss draft">…</x-fruit::button></x-slot:dismiss>
    <x-slot:status tone="working" x-show="drafting" role="status">Drafting…</x-slot:status>
    {!! $draftHtml !!}
    <x-slot:translation lang="nl">{!! $translatedHtml !!}</x-slot:translation>
    <x-slot:actions>
        <x-fruit::button variant="primary" wire:click="insertDraft">Insert into Reply</x-fruit::button>
        <x-fruit::button wire:click="draftAgain">Draft Again</x-fruit::button>
    </x-slot:actions>
    <x-slot:details>
        <section><h4>Notes</h4><ul><li>Guest invites expire after seven days.</li></ul></section>
        <section><h4>Documentation Used</h4>
            <ul class="f-suggestion__sources"><li><a href="{{ $url }}">Inviting guests</a><small>forma.example/help</small></li></ul>
        </section>
    </x-slot:details>
</x-fruit::suggestion>
```

When the suggestion is already where it's used, such as a reply draft that goes straight into a chat's field, leave the default slot empty: the card is then its title and meta, the dismiss button, the status while it is made, and the details, with no skeleton and no separator above the details. Livewire's `<!--[if BLOCK]>` comments alone count as empty. Leave out the translation and actions too; the field is where the draft is edited and sent. In a chat, put the card in the composer, above its field and as wide, remove it when the draft is sent or dismissed, and hide it while the field holds an internal note, as in the Support example's chat with Lena.

```blade
<x-fruit::suggestion title="AI draft" meta="English · Medium confidence">
    <x-slot:dismiss><x-fruit::button variant="ghost" class="f-button--icon" aria-label="Dismiss draft details">…</x-fruit::button></x-slot:dismiss>
    <x-slot:details>…</x-slot:details>
</x-fruit::suggestion>
```

The details sit in a Show More (below), so notes and sources longer than a few lines never push the conversation out of view.

### Long content

Content that can run long beside something the reader needs to keep in view, such as a reply's translation shown before it's sent or a suggestion's notes, goes in `x-fruit::more`. Collapsed, it shows the first four lines of text (two on a phone: a window 600px wide or 500px tall or less), the last faded, with a Show More button (the gap between two paragraphs isn't a line, so the button never sits under a blank one, and a heading isn't one either: a section's heading shows with the lines under it). Show Less collapses it again. Content only a line or two longer shows in full, without the button, and so does all content until fruitMore has measured it. It is measured again as its width or content changes, including a Livewire morph or a list rendered from script, and Tabbing to a link the clamp hides shows the rest. Set `--f-more-lines` for another number of lines, phones included. Screen readers read all of it either way.

```blade
<x-fruit::more>
    <div class="f-prose" lang="zh-Hans">{!! $translationHtml !!}</div>
</x-fruit::more>
```

### Dialogs with loaded content

For content the server renders on demand (outgoing emails, the original message, a merge or move form), put one `<x-fruit::remote-dialog />` in the layout for translated labels, then open dialogs from links or script. A link or button with `data-fruit-dialog-url` loads that URL (empty on a link: its `href`) with the title from `data-fruit-dialog-title` (default: its text) and `data-fruit-dialog-size` (medium or large); Cmd/Ctrl/Shift-clicks keep the link's own behavior, so it can still open in a new tab.

```blade
<a href="{{ route('conversations.merge', $conversation) }}" data-fruit-dialog-url data-fruit-dialog-title="Merge Conversation">Merge…</a>
```

From script, `FruitUI.dialog({ title, url | html, size, closedBy })` (`$dialog(…)` in Alpine, `dialog` from `fruitui/alpine`) returns `{ element, body, loaded, closed, close(value) }`. The request asks for HTML with `X-Requested-With: XMLHttpRequest`, so a Laravel route can return a partial view. A skeleton and a polite Loading status show meanwhile; a failed request shows an alert with Try again. URL loads accept only successful, unredirected `text/html` fragments; JSON and full HTML documents show the error state instead of being inserted. The bubbling `fruit-dialog-error` event gives the host `{ dialog, url, error, reason, response }`, where `reason` is `network`, `http`, `redirect`, `content-type`, or `document`, and `response` is `null` if no response was received or `{ url, status, redirected, contentType }` for HTTP responses. A host can use the final response URL to handle an expired session. Alpine starts on the inserted content by itself, and a trailing `.f-dialog__footer` becomes the dialog's footer, kept in view while the body scrolls. `<form method="dialog">` buttons close it with their value, and the dialog is removed on close, with focus back on the opener. Scripts in loaded HTML do not run: wire up the content from `loaded`, or from the bubbling `fruit-dialog-loaded` event (`detail.body`, `url`, `trigger`) for links.

```js
const { loaded, closed } = FruitUI.dialog({ title: 'Outgoing Emails', url: `/conversations/${id}/emails`, size: 'large' });
loaded.then(body => initEmailList(body));
closed.then(value => value === 'resent' && FruitUI.toast('Email sent again.', { tone: 'success' }));
```

Escape and the close button close a dialog. For a viewer (an attachment, a picture, an email's source) or other read-only content, `closedBy: 'any'` also closes it on a click outside, as the native `closedby="any"` does for any `dialog`. Leave it out where there is input to lose, such as a form: a stray click shouldn't discard it. Escape also works while focus is in a same-origin frame inside a modal dialog, such as a text preview; the browser's PDF viewer and cross-origin frames keep their keys, so a viewer showing them should close on a click outside as well. The title of a script-opened dialog stays on one line, cut with an ellipsis, and shows in full as a tooltip when it is cut (its accessible name is always whole), so a long file name never widens the dialog past the window.

```js
FruitUI.dialog({ title: file.name, html: preview, size: 'large', closedBy: 'any' });
```

`x-fruit::dialog` takes the same `size` (medium or large), and `f-dialog--scroll` keeps any dialog's header and footer in view while a long body scrolls. A header title wraps, even within a long word, rather than widening the dialog; add `f-dialog__header--truncate` to the header to keep it on one line with an ellipsis instead.

## Pagination

`fruit::pagination.default` renders a Laravel paginator with `x-fruit::pagination`: a range summary, Previous/Next and page links. Use it with `$items->links('fruit::pagination.default')`, or make it the default with `Paginator::defaultView()` in a service provider.

In Livewire components, set `'pagination_theme' => 'fruit'` in `config/livewire.php`. Paginators then call Livewire's page actions instead of links, without a per-component `paginationView()`. Labels use Laravel translations: `Previous`, `Next`, `Page :page` and `:first–:last of :total`.

## Livewire request states

Livewire 4 marks the element that started a request with `data-loading`. Busy buttons show a progress cursor. During `wire:submit`, Livewire disables or locks every control in the form; FruitUI keeps their appearance instead of dimming the whole form. (A control that was already disabled looks enabled until the request ends.) Livewire also marks `wire:navigate` links for the current page with `data-current`; Sidebar items and Section Nav links style it like `aria-current="page"`, so a persisted sidebar stays correct after navigation.

## Text size

Text uses a web reading scale of `--f-text-*` tokens in rem. The base is 1rem, the size the reader chose in their system and browser (16px by default): body text, controls, labels, list titles and message bodies all use it (`--f-text-base`, the same as `--f-text-md`). Smaller steps are only for what the reader scans rather than reads: secondary text such as previews and help (`--f-text-sm`, 14px), metadata such as times, counts and meta labels (`--f-text-xs`, 13px), and captions or badges (`--f-text-2xs`, 12px). Keep reading text at the base rather than shrinking it for density; the reader already chose their size. Headings use `--f-text-lg` to `--f-text-5xl` (17px to 40px). Sizes follow the reader's browser text setting. Buttons and fields are 36px tall (44px on touch screens). An html scope sizes its body rather than html, which would redefine rem. A host that fixes a pixel font size on html (Bootstrap 3 uses 10px) pins the scale with `--f-text-root: 16px` on its `.fruit-ui` scope. Spacing and control heights remain in pixels.

## Headings and text styles

Headings inside a `.fruit-ui` scope take the scope's text color and a title size: `h1` is Title 1, `h2` Title 2, `h3` Title 3 and `h4`–`h6` Headline. In the compat build these rules have class specificity, so a host stylesheet's bare `h1 { color }` cannot make them unreadable in dark mode; an application's own heading classes, loaded after FruitUI, still win. In the layered build they sit in the lowest layer.

For other text, use the text styles on the reading scale: `f-large-title`, `f-title-1`, `f-title-2`, `f-title-3`, `f-headline`, `f-subheadline`, `f-footnote` and `f-caption`. They set size, weight and line height and inherit the color; add `f-muted` for secondary text. Choose the element for meaning and the class for appearance:

```blade
<h1 class="f-large-title">Settings</h1>
<h2>Customers</h2>
<p class="f-footnote f-muted">Last changed by {{ $user->name }}</p>
```

## Grouped settings

Settings screens are a [Drill-Down](#drill-down): a sidebar of categories, then each chosen page beside it as the next level, on a light grey background (`--f-grouped-background`, not white), with settings in rounded groups a step lighter (`--f-grouped-surface`). The Settings example (`settings.html`, and `examples/laravel/settings.blade.php` for Livewire) shows every piece, and the Support example a mailbox's own settings, in the mailbox; Admin's workspace settings use the same groups.

- **Groups**: `x-fruit::form-section` takes a `title` (a named region, `level` 2–4), rows as its slot, and an optional `footer` of explanatory text. Each child of the group is a row with a hairline between.
- **Rows**: `x-fruit::field layout="row"` puts the label and description on the leading side and the control on the trailing side, keeping Field's label, description and error associations. Textareas, editors and token fields take the full row. In narrow groups, text rows stack, while switches and checkboxes stay at the trailing edge.
- **Choices**: a Fieldset of checkboxes or radios is a row; its legend reads like a row label, and choices stack with their own descriptions.
- **Every row spans the group**: a checkbox, radio or switch placed directly as a row (with or without a description) takes the full width, so its separator does too.
- **Disclosures**: an `x-fruit::disclosure` placed as a row has no box of its own; its title is the row and its content continues beneath.
- **Forms in a group**: where settings save as they change, an action that adds something (a page to index, a token) is a small `form` among the rows: its fields are the group's rows, padded and divided like the others, and its submit button sits in the last field's row (an Input Group) or a row of its own.
- **Actions and values**: `div.f-form-row` holds a title and help text beside a button, such as a destructive "Remove…" for a person in its own group at the end, which then asks for confirmation.
- **Drilling down**: when something has settings of its own across several pages (a person under Users: their account, then Permissions), keep them in one place. Its page holds the everyday settings, then a group of rows, one per further page: `a.f-form-row.f-form-row--link` with the label, the current value in `span.f-form-row__value` ("SMTP · smtp.forma.example", "3 mailboxes", "Off") and a chevron. A list of such items (Users) is a group of the same rows. Each row opens its page as the next level of the Drill-Down, beside the page it came from, and stays current (`aria-current`) while it's open. Tabs, pickers that switch the item ("Jamie Park ⌄") and cards that stand for further pages all become rows of the level before. The sidebar keeps its category (Users) current at every level; don't add the open item to it. Rows scale to any number of pages and show each one's state at a glance, where tabs would wrap.
- **An item's own settings, in the item**: settings that belong to one thing people manage on its own (a mailbox: its address, connection, people, channels, and pages that modules add) live with that thing, not in the team's Settings, so whoever may manage it reaches them without access to the rest. Its menu in the sidebar opens them ("Mailbox Settings"): its pages fill the list column as the same link rows with their values, and the open page shows beside them (`x-fruit::page align="start"`, from the pane's edge), as a folder's conversations and the open one do. The sidebar stays, with nothing in it current; on a phone the pages come first, then the page with a Back button. The selected row is in the accent while the list column has focus. The team's Settings keeps the list of such items, to create and delete them: creating asks only what's needed (a name), then opens the new item's settings; each row's name leads to its settings, and a menu at its end holds Delete. The Support example shows a mailbox's settings this way, the Settings example its list.
- **Messages on every channel**: a message an item sends by itself on each of its channels (a greeting before the customer writes, an auto reply after their first message) is written once, on its own page under the item's settings ("Automatic Messages": Greeting, Auto Reply), not on each channel's page. The page holds the item's message first, then a group per channel the item has (titled with the channel's name) whose first row chooses what that channel sends: the item's (the default), its own, or none; its own versions open right beneath that row. A channel that can't send that kind of message isn't listed, and the page says which can. Each channel's page links back with a row per message and its choice. Language versions are rows, not tabs: a Disclosure per language whose summary shows its text on one line, so which versions are up to date shows at a glance, then an "Add Language" menu button (one that lists the missing languages, so a select's arrow keys can't add any by accident). A version that isn't wanted is removed (Default covers that language), after asking. Where an AI can translate, "Translate from Default" replaces the other versions' text after asking, for a person to check.
- **Your own settings and managing people**: what a person sets for themselves (their profile, password and two-factor, preferences, notifications) is under their own pages at the top of the sidebar, with no person in the URL, the same for everyone. What an administrator decides about an account (role, whether it can sign in, mailbox access and permissions, limits, and actions such as resetting a password or removing the person) is under Users › the person, the same for every person, the administrator included. Selecting yourself there shows your account as an administrator sees it: what would lock you out (your role, your sign-in, removing yourself) is disabled and says why, and a row leads to your Profile. Administrators don't set other people's own settings, such as their notifications.
- **Saving**: settings save each change as it's made, with no save bar. Choices (switches, checkboxes, radios, selects) save at once and text when you leave the field: Livewire's `wire:model.live` and `wire:model.live.blur`. Validate the one changed field on the server (`validateOnly()` in `updated()`) and keep it only if it passes; otherwise its Field shows why, on its row, and the saved value stays. A page may be left half-finished; each field that passed is kept. No toast confirms an ordinary change. Forms that create or send something (a new mailbox, an invitation) still submit with a button.

```blade
<x-fruit::form-section title="Automatic Reply" :level="3" footer="Sent once per conversation.">
    <x-fruit::field label="Send an automatic reply" layout="row" description="To the first message of every new conversation.">
        <x-fruit::switch wire:model.live="settings.autoReply" />
    </x-fruit::field>
    <x-fruit::field label="Subject" layout="row">
        <x-fruit::input wire:model.live.blur="settings.autoSubject" />
    </x-fruit::field>
    <x-fruit::field label="Message" layout="row">
        <x-fruit::textarea wire:model.live.blur="settings.autoBody" rows="4" />
    </x-fruit::field>
</x-fruit::form-section>
```

```php
public function updated(string $property): void
{
    $this->validateOnly($property); // An error shows on the field's row; nothing is kept.
    $this->mailbox->update([Str::after($property, 'settings.') => data_get($this, $property)]);
}
```
