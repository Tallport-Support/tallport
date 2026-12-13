/**
 * Mailbox settings: translating its greeting and auto reply, muting a mailbox from the sidebar, emptying its Deleted or Spam folder,
 * and the focus in the list of its settings pages.
 */
document.addEventListener('alpine:init', function () {
	// Empty Trash / Delete All in the Deleted and Spam folders.
	window.Alpine.data('tallportEmptyFolder', function (folder_id, mailbox_id, message, confirm) {
		return {
			empty: function (button) {
				Tallport.confirm({message: message, confirm: confirm, tone: 'danger'}).then(function (ok) {
					if (!ok) {
						return;
					}
					Tallport.busy(button, true);
					Tallport.post(laroute.route('conversations.ajax'), {action: 'empty_folder', folder_id: folder_id, mailbox_id: mailbox_id}).then(function (response) {
						if (Tallport.isSuccess(response)) {
							window.location.reload();
						} else {
							Tallport.busy(button, false);
							Tallport.result(response);
						}
					});
				});
			}
		};
	});

	// A mailbox's Greeting and Auto Reply (mailboxes/partials/message_texts). state: whether the
	// mailbox's auto reply is on (enabled), or its greeting (greeting). Add Language saves what was
	// typed and comes back with the new version open; a channel set to Its Own without a text of its
	// own starts from the mailbox's Default; Translate from Default fills a group's other versions
	// with Default translated, one request per language, after asking. Nothing is kept until the
	// page is saved. Opened from a channel's page (#auto-reply-telegram), that channel's choice has
	// the focus.
	window.Alpine.data('tallportAutomaticMessages', function (translate_url, texts, state) {
		return Object.assign({
			init: function () {
				// The form: called from a channel's section, $root is that section.
				this.page = this.$el;
				var section = window.location.hash ? document.getElementById(window.location.hash.slice(1)) : null;
				var select = section && this.page.contains(section) ? section.querySelector('select') : null;
				if (select) {
					// Once the page shows (Alpine has started all of it).
					setTimeout(function () {
						select.focus();
					});
				}
			},
			version: function (group, language) {
				return this.page.querySelector('details.settings-version[data-group="' + CSS.escape(group) + '"][data-language="' + CSS.escape(language) + '"]');
			},
			// A version's text, and whether it's in the editor (Markdown or HTML) or plain.
			text: function (version) {
				var message = version ? version.querySelector('[data-message]') : null;
				var editor = message ? message.closest('.f-editor') : null;
				return {
					message: message,
					subject: version ? version.querySelector('[data-subject]') : null,
					format: editor ? (editor.getAttribute('data-fruit-mode') == 'markdown' ? 'markdown' : 'html') : 'text'
				};
			},
			fill: function (version, format, message, subject) {
				var target = this.text(version);
				if (target.subject && subject !== undefined && subject !== null) {
					target.subject.value = subject;
					target.subject.dispatchEvent(new Event('input', {bubbles: true}));
				}
				if (target.format != 'text') {
					var detail = {target: target.message.id};
					detail[format == 'markdown' ? 'markdown' : 'html'] = message;
					window.dispatchEvent(new CustomEvent('fruit-editor-set', {detail: detail}));
				} else {
					if (format == 'html') {
						message = (new DOMParser()).parseFromString(message.replace(/<br\s*\/?>|<\/p>/gi, '\n'), 'text/html').body.textContent.trim();
					}
					target.message.value = message;
					target.message.dispatchEvent(new Event('input', {bubbles: true}));
				}
				var preview = version.querySelector('summary .f-form-row__value');
				var lines = (new DOMParser()).parseFromString(message.replace(/<br\s*\/?>|<\/p>/gi, '\n'), 'text/html').body.textContent.trim().split('\n');
				if (preview) {
					preview.textContent = lines[0] || '';
				}
			},
			addLanguage: function (item, value) {
				var form = item.closest('form');
				var input = document.createElement('input');
				input.type = 'hidden';
				input.name = 'add_language';
				input.value = value;
				form.appendChild(input);
				form.requestSubmit();
			},
			chooseMode: function (select, group) {
				var own = this.text(this.version(group, 'default'));
				var mailbox = this.text(this.version('mailbox', 'default'));
				if (select.value != 'own' || !own.message || own.message.value.trim() || !mailbox.message || !mailbox.message.value.trim()) {
					return;
				}
				this.fill(this.version(group, 'default'), mailbox.format, mailbox.message.value, mailbox.subject ? mailbox.subject.value : null);
			},
			translate: function (button, group) {
				var self = this;
				var source = self.text(self.version(group, 'default'));
				var targets = Array.prototype.filter.call(self.page.querySelectorAll('details.settings-version[data-group="' + CSS.escape(group) + '"]'), function (version) {
					return version.getAttribute('data-language') != 'default';
				});
				if (!source.message || !source.message.value.trim()) {
					Tallport.toast(texts.empty, 'danger');
					return;
				}
				var names = new Intl.ListFormat(document.documentElement.lang || undefined, {type: 'conjunction'}).format(targets.map(function (version) {
					return version.querySelector('summary > span').textContent.trim();
				}));
				Tallport.confirm({message: texts.translate.replace(':languages', names), detail: texts.replaced, confirm: texts.confirm}).then(function (ok) {
					if (!ok) {
						return;
					}
					var failed = null;
					Tallport.busy(button, true);
					Promise.all(targets.map(function (version) {
						var language = version.getAttribute('data-language');
						return Tallport.post(translate_url, {
							message: source.message.value,
							subject: source.subject ? source.subject.value : null,
							format: source.format,
							languages: [language]
						}).then(function (response) {
							var translation = Tallport.isSuccess(response) ? response.translations[language] : null;
							if (translation) {
								self.fill(version, source.format, translation.message, translation.subject);
							} else {
								failed = failed || response;
							}
						});
					})).then(function () {
						Tallport.busy(button, false);
						if (failed) {
							Tallport.result(failed);
						} else {
							Tallport.toast(texts.translated.replace(':languages', names));
						}
					});
				});
			}
		}, state);
	});

	// Mute or unmute the user's notifications for a mailbox (mailboxes/partials/mailbox_menu: the list's
	// toolbar, its row's context menu): a menu checkbox. Done, it says so (tallport-mute), and every
	// one of its checkboxes, bells and rows follows.
	window.Alpine.data('tallportMuteMailbox', function (mailbox_id, muted) {
		return {
			muted: muted,
			busy: false,
			init: function () {
				var self = this;
				var follow = function (event) {
					if (event.detail.mailbox_id == mailbox_id) {
						self.muted = event.detail.muted;
					}
				};
				window.addEventListener('tallport-mute', follow);
				this.unfollow = function () { window.removeEventListener('tallport-mute', follow); };
			},
			destroy: function () {
				this.unfollow && this.unfollow();
			},
			toggle: function () {
				var self = this;
				if (self.busy) {
					return;
				}
				self.busy = true;
				Tallport.busy(self.$el, true);
				Tallport.post(laroute.route('mailboxes.ajax'), {
					action: 'mute',
					mailbox_id: mailbox_id,
					mute: self.muted ? 0 : 1
				}).then(function (response) {
					if (Tallport.isSuccess(response)) {
						window.dispatchEvent(new CustomEvent('tallport-mute', {detail: {mailbox_id: mailbox_id, muted: !self.muted}}));
					} else {
						Tallport.result(response);
					}
					self.busy = false;
					Tallport.busy(self.$el, false);
				});
			}
		};
	});
});

// A mailbox's notifications muted or not (tallportMuteMailbox): its bells show or hide, and its sidebar row
// says so to screen readers.
window.addEventListener('tallport-mute', function (event) {
	var id = CSS.escape(String(event.detail.mailbox_id));
	document.querySelectorAll('[data-muted-mailbox="' + id + '"]').forEach(function (icon) {
		// An SVG: the attribute, not a property.
		icon.toggleAttribute('hidden', !event.detail.muted);
	});
	document.querySelectorAll('.app-sidebar__mailbox[data-mailbox_id="' + id + '"] > summary').forEach(function (row) {
		row.setAttribute('data-muted', event.detail.muted ? 1 : 0);
		window.tallportRowLabel(row);
	});
});

// A mailbox's settings pages (mailboxes/settings_menu): opened from the list, the focus stays there,
// on the page's row (current now); in a narrow window, where the page takes the list's place, on
// the page's title. Opened from a page's tabs (Email's, mailboxes/email_menu): on the tab.
var settingsFocusFrom = null;
var settingsFocusSource = function (target) {
	if (!target.closest) {
		return null;
	}
	return target.closest('.mailbox-settings a.f-form-row--link') ? 'row' : (target.closest('#connection-settings a') ? 'tab' : null);
};
document.addEventListener('click', function (e) {
	settingsFocusFrom = settingsFocusSource(e.target);
});
// Enter on a row or tab: wire:navigate takes it at keydown (no click follows).
document.addEventListener('keydown', function (e) {
	if (e.key === 'Enter' && settingsFocusSource(e.target)) {
		settingsFocusFrom = settingsFocusSource(e.target);
	}
});
document.addEventListener('livewire:navigated', function () {
	var from = settingsFocusFrom;
	settingsFocusFrom = null;
	if (!from) {
		return;
	}
	// Once the page's parts have drawn the rows and tabs: main.js mounts them on this event, after this.
	setTimeout(function () {
		var target = from == 'tab'
			? document.querySelector('#connection-settings a[aria-current="page"]')
			: (window.matchMedia('(max-width: 900px)').matches
				? document.querySelector('.mailbox-settings-nav h1')
				: document.querySelector('.mailbox-settings a[aria-current="page"]'));
		if (target) {
			if (target.tagName == 'H1') {
				target.setAttribute('tabindex', '-1');
			}
			target.focus({preventScroll: true});
		}
	});
});
