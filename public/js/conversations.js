/**
 * The conversation page: links in messages, images from other servers, the new conversation's composer, the Merge,
 * Move and Change Customer dialogs (FruitUI remote dialogs). And the search page's list and filters. (The rest is the
 * browser app's: public/js/app.)
 */

// Links in messages open in a new tab.
document.addEventListener('click', function (e) {
	var link = e.target.closest && e.target.closest('.thread-content a[href]');
	if (link) {
		link.target = '_blank';
	}
});

// Images from other servers (App\Misc\ExternalImages): shown in this message, always for
// the customer (reloads), or hidden again for the customer (its sidebar menu).
document.addEventListener('click', function (e) {
	var button = e.target.closest && e.target.closest('.external-images-show, .external-images-block');
	if (!button) {
		return;
	}
	e.preventDefault();
	var notice = button.closest('.external-images-notice');
	Tallport.busy(button, true);
	Tallport.post(laroute.route('conversations.external_images'), {
		action: button.classList.contains('external-images-block') ? 'block_customer' : button.getAttribute('data-action'),
		thread_id: notice ? notice.getAttribute('data-thread-id') : '',
		customer_id: button.getAttribute('data-customer-id') || ''
	}).then(function (response) {
		Tallport.busy(button, false);
		if (!Tallport.isSuccess(response)) {
			Tallport.result(response);
		} else if (response.reload) {
			window.location.reload();
		} else {
			var content = notice.parentElement.querySelector('.thread-content');
			if (content) {
				content.innerHTML = response.html;
			}
			notice.remove();
		}
	});
});

/**
 * A Livewire list's change shown at once (search results: tallportRowMenu.rowNow(), the selection's
 * Delete): kept when saved, undone with a message if not (or when the connection drops).
 */
var rowPending = [];
var rowPendingTimer = null;
var offline = function () {
	return navigator.onLine === false;
};
var rowUndo = function () {
	clearTimeout(rowPendingTimer);
	if (!rowPending.length) {
		return;
	}
	rowPending.forEach(function (was) {
		was.li.innerHTML = was.html;
		was.li.hidden = was.hidden;
		if (was.unread) {
			was.li.dataset.unread = '';
		} else {
			delete was.li.dataset.unread;
		}
	});
	rowPending = [];
	var notice = document.querySelector('.app-offline');
	Tallport.toast(offline() && notice ? notice.getAttribute('data-undone') : Lang.get('messages.error_occurred'), 'danger');
};
/** The selected rows of a Livewire list out of it at once (its selection's Delete). */
window.tallportLeaveNow = function () {
	var rows = Array.prototype.filter.call(document.querySelectorAll('.conv-list-host li.conv-row'), function (li) {
		var box = li.querySelector('input.conv-checkbox');
		return box && box.checked;
	});
	rows.forEach(function (li) {
		rowPending.push({li: li, html: li.innerHTML, hidden: li.hidden, unread: 'unread' in li.dataset});
		li.hidden = true;
	});
	if (rows.length) {
		clearTimeout(rowPendingTimer);
		rowPendingTimer = setTimeout(rowUndo, offline() ? 0 : 10000);
	}
};
window.addEventListener('offline', rowUndo);
document.addEventListener('livewire:init', function () {
	// Undone with a message (rowUndo()), not Livewire's error page (an expired session still asks to reload).
	Livewire.hook('request', function (hook) {
		hook.fail(function (failure) {
			if (rowPending.length && failure.status != 419 && failure.preventDefault) {
				failure.preventDefault();
			}
		});
	});
	Livewire.hook('commit', function (hook) {
		if (hook.component.name == 'conversation-list') {
			hook.succeed(function () {
				rowPending = [];
				clearTimeout(rowPendingTimer);
			});
			hook.fail(rowUndo);
		}
	});
});
document.addEventListener('alpine:init', function () {
	/**
	 * A new conversation's composer (App\Livewire\NewConversation): gives the component
	 * the editor's text, saves drafts while the user writes, uploads files and asks about
	 * a forgotten attachment. (An open conversation's is the app's: public/js/app/composer.js.)
	 */
	window.Alpine.data('tallportComposer', function (conversation_id, mode, chat) {
		var editor = function () {
			return document.getElementById('body');
		};
		var notes = function () {
			return loadNotesFromStorage(conversation_id) || {};
		};

		return {
			dirty: false,
			saved: false,
			uploading: [],
			timer: null,
			note_timer: null,
			listeners: [],

			init: function () {
				var self = this;
				// A note the user was writing.
				var note = notes()[conversation_id];
				if (!this.$wire.mode && note && note.note && stripTags(note.note).trim()) {
					// Notes kept before Markdown are rich text.
					this.$wire.openNote(note.note, !!note.markdown);
				}
				this.timer = setInterval(function () {
					if (self.dirty) {
						self.save(false);
					}
				}, fs_draft_autosave_period * 1000);
				this.listeners.push(Livewire.on('composer-draft-saved', function () {
					self.dirty = false;
					self.saved = true;
					setTimeout(function () {
						self.saved = false;
					}, 4000);
				}));
				this.listeners.push(Livewire.on('composer-note-forget', function () {
					self.forgetNote();
				}));
				// A reply turned into a note: kept in the browser at once, as its draft is gone.
				this.listeners.push(Livewire.on('composer-note-remember', function () {
					setTimeout(function () {
						self.rememberNote();
					});
				}));
				// The editor stays when the mode changes (Reply, Note, Forward): its placeholder follows.
				this.$wire.$watch('mode', function (mode) {
					var body = self.$root.querySelector('.conv-reply-body[data-placeholders]');
					var text = body && (JSON.parse(body.getAttribute('data-placeholders'))[mode || 'reply'] || '');
					if (text) {
						body.querySelectorAll('textarea, .tiptap').forEach(function (field) {
							field.setAttribute(field.tagName == 'TEXTAREA' ? 'placeholder' : 'data-placeholder', text);
							if (field.tagName != 'TEXTAREA') {
								field.setAttribute('aria-placeholder', text);
							}
						});
					}
				});
			},

			destroy: function () {
				clearInterval(this.timer);
				this.listeners.forEach(function (stop) {
					stop();
				});
			},

			// The editor's text, for the component's next request.
			sync: function () {
				if (editor()) {
					this.$wire.$set('body', editor().value, false);
				}
			},

			changed: function (event) {
				if (event.target !== editor()) {
					return;
				}
				this.sync();
				this.dirty = true;
				if (this.$wire.mode == 'note') {
					var self = this;
					clearTimeout(this.note_timer);
					this.note_timer = setTimeout(function () {
						self.rememberNote();
					}, 500);
				}
			},

			// The editor lost focus: save now.
			blurred: function (event) {
				if (event.target === editor() && this.dirty) {
					this.save(false);
				}
			},

			save: function (force) {
				if (this.$wire.mode == 'note') {
					this.rememberNote();
					return;
				}
				// The reply template or the AI agent's draft as it was put in (data-template-text), or
				// while it goes in: not the user's draft until they change it.
				var message = this.$root.querySelector('.conv-reply-body[data-template-text], .conv-reply-body[data-template-pending]');
				if (!force && message && (message.hasAttribute('data-template-pending') || stripTags(getReplyBody()).trim() === message.getAttribute('data-template-text'))) {
					this.dirty = false;
					return;
				}
				this.sync();
				this.$wire.saveDraft(force);
			},

			rememberNote: function () {
				var all = notes();
				var note = editor() ? editor().value : '';
				var expired = (new Date()).getTime() - fs_keep_conversation_notes*24*60*60*1000;
				Object.keys(all).forEach(function (key) {
					if (all[key].time && all[key].time < expired) {
						delete all[key];
					}
				});
				if (note && stripTags(note).trim()) {
					all[conversation_id] = {note: note, markdown: !!this.$wire.markdown, time: (new Date()).getTime()};
				} else {
					delete all[conversation_id];
				}
				saveNoteToStorage(all);
			},

			forgetNote: function () {
				var all = notes();
				delete all[conversation_id];
				saveNoteToStorage(all);
			},

			// Send (with a status from the send menu), after the uploads and the attachment reminder.
			// The message shows at once (sending takes a moment, delivery longer); the chat view's
			// field is ready for the next one right away. If it can't be saved, it's back in the editor.
			submit: function (status) {
				var self = this;
				// Send as Written is for this send only, also when it stops here.
				var as_written = this.as_written;
				this.as_written = false;
				if (this.uploading.length) {
					return;
				}
				this.sync();
				this.attachmentReminder().then(function (ok) {
					if (!ok) {
						return;
					}
					var html = editor() ? editor().value : '';
					// A translated conversation (App\Ai\ChatTranslation): the translation first, for a
					// look; sent later with the status chosen now.
					if (self.$root.hasAttribute('data-translating') && !as_written) {
						self.send_status = status;
						self.translate(html);
						return;
					}
					self.dirty = false;
					var shown = self.showSending(html);
					if (chat) {
						window.dispatchEvent(new CustomEvent('fruit-editor-set', {detail: {target: 'body', html: ''}}));
						editorFocus('body');
					} else {
						self.$root.classList.add('conv-action-wrapper--sent');
					}
					self.$wire.send(status === undefined ? null : status, html, as_written).then(function (sent) {
						// Translated after all (the customer's language known since the page showed):
						// back in the editor, its translation shown first.
						if (sent === 'translate') {
							if (shown) {
								shown.remove();
							}
							self.$root.classList.remove('conv-action-wrapper--sent');
							if (chat) {
								window.dispatchEvent(new CustomEvent('fruit-editor-set', {detail: {target: 'body', html: html, markdown: html}}));
							}
							self.$root.setAttribute('data-translating', '');
							self.send_status = status;
							self.translate(html);
							return;
						}
						if (sent) {
							// The history's render may have taken the focus: the next message.
							if (chat && (!document.activeElement || !document.activeElement.closest('.conv-action-wrapper'))) {
								editorFocus('body');
							}
							return;
						}
						if (shown) {
							shown.remove();
						}
						self.$root.classList.remove('conv-action-wrapper--sent');
						if (chat) {
							window.dispatchEvent(new CustomEvent('fruit-editor-set', {detail: {target: 'body', html: html, markdown: html}}));
						}
					});
				});
			},

			// A translated conversation's reply: its translation is shown (livewire/conversation-composer); sent
			// when the same text is sent again (Enter), or as written if it's in that language already.
			translate: function (html) {
				var self = this;
				var translation = this.$wire.translation;
				if (!stripTags(html).trim() || this.translating_now) {
					return;
				}
				if (translation && translation.html && translation.source === html) {
					this.sendPreview();
					return;
				}
				this.translating_now = true;
				this.$wire.previewTranslation(html).then(function (result) {
					self.translating_now = false;
					// In the customer's language already, or no longer translated (their language
					// changed since the page showed): sent as it is.
					if (result == 'off') {
						self.$root.removeAttribute('data-translating');
					}
					if (result == 'same' || result == 'off') {
						self.sendAsWritten();
					}
				}, function () {
					// The request failed (a toast says so): it can be tried again.
					self.translating_now = false;
				});
			},

			retryTranslation: function () {
				this.translate(editor() ? editor().value : '');
			},

			sendPreview: function () {
				var self = this;
				var html = editor() ? editor().value : '';
				var translation = this.$wire.translation;
				var shown = this.showSending(translation ? translation.html : html);
				this.dirty = false;
				if (chat) {
					window.dispatchEvent(new CustomEvent('fruit-editor-set', {detail: {target: 'body', html: ''}}));
					editorFocus('body');
				} else {
					this.$root.classList.add('conv-action-wrapper--sent');
				}
				this.$wire.sendTranslation(html, this.send_status === undefined ? null : this.send_status).then(function (result) {
					if (result == 'sent') {
						return;
					}
					if (shown) {
						shown.remove();
					}
					self.$root.classList.remove('conv-action-wrapper--sent');
					if (chat) {
						window.dispatchEvent(new CustomEvent('fruit-editor-set', {detail: {target: 'body', html: html, markdown: html}}));
					}
					// Changed since it was translated: translated again.
					if (result == 'changed') {
						self.translate(html);
					}
				});
			},

			sendAsWritten: function () {
				this.as_written = true;
				this.submit(this.send_status);
			},

			editTranslation: function () {
				this.$wire.discardTranslation();
				editorFocus('body');
			},

			// The message, shown while it's sent: at the end of the chat's history, or above the
			// email view's messages, in the list the history keeps for it (public/js/app/pane.js),
			// which empties it when the history next changes.
			showSending: function (html) {
				var list = document.querySelector('[data-sending-host]');
				if (!list || !stripTags(html).trim()) {
					return null;
				}
				var item = document.createElement('li');
				item.className = 'conv-sending';
				var message = document.createElement('article');
				message.className = 'f-message f-message--outgoing f-message--mine'+(chat ? '' : ' f-message--stacked')+(this.$wire.mode == 'note' ? ' f-message--note' : '');
				message.setAttribute('aria-busy', 'true');
				var header = document.createElement('header');
				header.className = 'f-message__header';
				var identity = document.createElement('span');
				identity.className = 'f-message__identity';
				var author = document.createElement('strong');
				author.className = 'f-message__author';
				author.textContent = this.$root.getAttribute('data-author') || '';
				identity.appendChild(author);
				var time = document.createElement('span');
				time.className = 'f-message__time';
				time.textContent = this.$root.getAttribute('data-sending') || '';
				header.appendChild(identity);
				header.appendChild(time);
				var body = document.createElement('div');
				body.className = 'f-message__body';
				if (this.$wire.markdown) {
					// Markdown as written, until the history shows the message.
					body.classList.add('conv-sending__markdown');
					body.textContent = html;
				} else {
					// The user's own editor text, without scripts or handlers.
					var parsed = new DOMParser().parseFromString(html, 'text/html');
					parsed.querySelectorAll('script, style, iframe, object').forEach(function (element) {
						element.remove();
					});
					parsed.querySelectorAll('*').forEach(function (element) {
						Array.prototype.slice.call(element.attributes).forEach(function (attribute) {
							if (/^on/i.test(attribute.name)) {
								element.removeAttribute(attribute.name);
							}
						});
					});
					body.innerHTML = parsed.body.innerHTML;
				}
				message.appendChild(header);
				message.appendChild(body);
				item.appendChild(message);
				list.appendChild(item);
				return item;
			},

			// Text mentioning an attachment, with none attached.
			attachmentReminder: function () {
				var info = document.getElementById('attachment-reminder');
				var text = stripTags(editor() ? editor().value : '').toLowerCase();
				var attached = this.$wire.attachments.some(function (attachment) {
					return !attachment.embed;
				});
				if (!info || attached || this.$wire.mode == 'note') {
					return Promise.resolve(true);
				}
				var phrases = JSON.parse(info.getAttribute('data-phrases') || '[]');
				for (var i = 0; i < phrases.length; i++) {
					if (phrases[i] && text.indexOf(phrases[i].toLowerCase()) != -1) {
						return Tallport.confirm({message: info.getAttribute('data-message').replace(':phrase', '“'+phrases[i]+'”'), confirm: info.getAttribute('data-send')});
					}
				}
				return Promise.resolve(true);
			},

			discard: function () {
				var self = this;
				Tallport.confirm({message: Lang.get('messages.confirm_discard_draft'), confirm: Lang.get('messages.discard'), tone: 'danger'}).then(function (ok) {
					if (ok) {
						self.dirty = false;
						self.$wire.discard();
					}
				});
			},

			// Files from the paperclip: attachments.
			upload: function (files) {
				for (var i = 0; i < files.length; i++) {
					this.sendFile(files[i], true);
				}
			},

			// Images pasted or dropped into the text (FruitUI's upload hook): embedded.
			embed: function (event) {
				for (var i = 0; i < event.detail.files.length; i++) {
					this.sendFile(event.detail.files[i], false, event.detail.insert);
				}
			},

			sendFile: function (file, attach, insert) {
				var self = this;
				// Only images are embedded.
				if (!attach && (file.type || '').indexOf('image/') !== 0) {
					attach = true;
				}
				var data = new FormData();
				data.append('file', file);
				data.append('attach', attach ? 1 : 0);
				this.uploading.push(file.name);
				Tallport.post(laroute.route('conversations.upload'), data).then(function (response) {
					self.uploading.splice(self.uploading.indexOf(file.name), 1);
					if (!Tallport.isSuccess(response) || !response.url) {
						Tallport.result(response);
						return;
					}
					if (!attach) {
						if (insert) {
							insert(response.url, file.name);
						} else {
							editorInsert('body', '<img src="'+response.url+'" alt="'+htmlEscape(file.name)+'">');
						}
					}
					if (response.attachment_id) {
						self.$wire.attach([{id: response.attachment_id, name: file.name, size: file.size, url: response.url, embed: !attach}]);
					}
					self.dirty = true;
				});
			},

			// The send keys (App\Misc\KeyboardShortcuts): Cmd/Ctrl+Enter, caught on the way down,
			// before the editor takes it for a line break. In the chat view the editor sends (Enter).
			enter: function (event) {
				if (chat || !event.target.closest || !event.target.closest('.f-editor')) {
					return;
				}
				if (tallportSendKey(event, 'message')) {
					event.preventDefault();
					event.stopPropagation();
					this.submit();
				}
			}
		};
	});

	// After a dialog's action: where the server says, or this conversation again.
	var reloadAfter = function (response) {
		if (Tallport.isSuccess(response)) {
			window.location.href = response.redirect_url || window.location.href;
			return true;
		}
		Tallport.result(response);
		return false;
	};

	// Merge: conversations found by number, or previous ones, into this one. The selection is
	// in a store: the Merge button is in the dialog's footer, outside the component.
	window.Alpine.store('merge', {
		conversation_id: null,
		selected: [],
		merge: function (button) {
			Tallport.busy(button, true);
			Tallport.post(laroute.route('conversations.ajax'), {action: 'conversation_merge', merge_conversation_id: this.selected, conversation_id: this.conversation_id}).then(function (response) {
				if (!reloadAfter(response)) {
					Tallport.busy(button, false);
				}
			});
		}
	});
	// Each conversation shows once: the one just found on top (out of Previous Conversations
	// meanwhile), others found before on top too unless they're among the previous ones.
	window.Alpine.data('tallportMerge', function (conversation_id, previous_ids, texts) {
		var store = window.Alpine.store('merge');
		store.conversation_id = conversation_id;
		store.selected = [];
		previous_ids = (previous_ids || []).map(String);
		return {
			number: '',
			found: [],
			current: null,
			status: '',
			init: function () {
				var self = this;
				this.$watch('number', function (number) {
					if (String(number).trim() === '') {
						self.current = null;
					}
				});
			},
			get shown() {
				var self = this;
				return this.found.filter(function (item) {
					return item.id === self.current || previous_ids.indexOf(item.id) == -1;
				}).sort(function (a, b) {
					return (b.id === self.current) - (a.id === self.current);
				});
			},
			get selected() {
				return store.selected;
			},
			set selected(value) {
				store.selected = value;
			},
			search: function (button) {
				var self = this;
				Tallport.busy(button, true);
				var number = String(this.number).replace(/^#/, '').trim();
				self.status = '';
				Tallport.post(laroute.route('conversations.ajax'), {action: 'merge_search', number: number, cur_conv_id: conversation_id}).then(function (response) {
					Tallport.busy(button, false);
					if (!Tallport.isSuccess(response) || !response.conversation) {
						self.current = null;
						self.status = texts.none.replace(':number', number);
						Tallport.result(response);
						return;
					}
					var item = response.conversation;
					item.id = String(item.id);
					self.current = item.id;
					self.status = texts.found.replace(':number', item.number);
					if (!self.found.some(function (found) { return found.id == item.id; })) {
						self.found.push(item);
					}
					if (self.selected.indexOf(item.id) == -1) {
						self.selected.push(item.id);
					}
				});
			}
		};
	});

	// Move: to one of the user's mailboxes, or one given by its address.
	window.Alpine.data('tallportMove', function (conversation_id) {
		return {
			mailbox_id: '',
			email: '',
			init: function () {
				var select = this.$root.querySelector('select');
				this.mailbox_id = select ? select.value : '';
			},
			move: function (button) {
				Tallport.busy(button, true);
				Tallport.post(laroute.route('conversations.ajax'), {
					action: 'conversation_move',
					mailbox_id: this.email ? '' : this.mailbox_id,
					mailbox_email: this.email,
					conversation_id: conversation_id,
					folder_id: new URLSearchParams(window.location.search).get('folder_id') || ''
				}).then(function (response) {
					if (!reloadAfter(response)) {
						Tallport.busy(button, false);
					}
				});
			}
		};
	});

	// Change Customer: a customer found by name or email, or a new one.
	window.Alpine.data('tallportChangeCustomer', function (conversation_id, customer_email) {
		return {
			query: '',
			results: [],
			searched: false,
			creating: false,
			search: function () {
				var self = this;
				if (this.query.trim().length < 2) {
					this.results = [];
					this.searched = false;
					return;
				}
				var url = new URL(laroute.route('customers.ajax_search'), window.location.href);
				url.searchParams.set('q', this.query.trim());
				url.searchParams.set('exclude_email', customer_email || '');
				url.searchParams.set('search_by', 'all');
				fetch(url, {credentials: 'same-origin', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
					.then(function (response) { return response.json(); })
					.then(function (data) {
						self.results = data.results || [];
						self.searched = true;
					});
			},
			choose: function (email) {
				Tallport.confirm({message: Lang.get('messages.confirm_change_customer', {customer_email: email})}).then(function (ok) {
					if (ok) {
						Tallport.post(laroute.route('conversations.ajax'), {action: 'conversation_change_customer', customer_email: email, conversation_id: conversation_id}).then(reloadAfter);
					}
				});
			},
			create: function (button) {
				var data = new FormData(button.form);
				data.append('action', 'create');
				Tallport.busy(button, true);
				Tallport.post(laroute.route('customers.ajax'), data).then(function (response) {
					Tallport.busy(button, false);
					if (Tallport.result(response) && response.email) {
						Tallport.post(laroute.route('conversations.ajax'), {action: 'conversation_change_customer', customer_email: response.email, conversation_id: conversation_id}).then(reloadAfter);
					}
				});
			}
		};
	});

	/**
	 * The list's one row menu (conversations_table): what it acts on and its labels,
	 * read from the rows' data attributes when it opens. A selected row's menu acts
	 * on the selection, else on the row alone (ConversationList::rowTargets).
	 */
	window.Alpine.data('tallportRowMenu', function () {
		var rows = function (row) {
			// Not a row any more: the list changed since the menu last opened.
			if (!row || !row.parentElement) {
				return [];
			}
			var checked = Array.prototype.filter.call(row.parentElement.querySelectorAll(':scope > li.conv-row'), function (li) {
				var box = li.querySelector('input.conv-checkbox');
				return box && box.checked;
			});
			return checked.indexOf(row) >= 0 ? checked : [row];
		};
		return {
			menuAny: function (row, key) {
				return rows(row).some(function (li) { return key in li.dataset; });
			},
			menuAll: function (row, key) {
				var all = rows(row);
				return all.length > 0 && all.every(function (li) { return key in li.dataset; });
			},
			/**
			 * A change shown at once, before the server's list: read or unread, or out of this
			 * folder. After the click (wire:click reads the rows as they were).
			 */
			rowNow: function (row, change) {
				var targets = rows(row);
				setTimeout(function () {
					// As they were, should the server refuse it (rowUndo()).
					targets.forEach(function (li) {
						rowPending.push({li: li, html: li.innerHTML, hidden: li.hidden, unread: 'unread' in li.dataset});
					});
					// No answer (a dropped connection): undone after a while.
					clearTimeout(rowPendingTimer);
					rowPendingTimer = setTimeout(rowUndo, navigator.onLine === false ? 0 : 10000);
					var focused = document.activeElement;
					var lost = !focused || focused === document.body || targets.some(function (li) { return li.contains(focused); }) || focused.closest('.f-context-menu');
					targets.forEach(function (li) {
						var link = li.querySelector('a.conv-row__link');
						if (change == 'leave') {
							li.hidden = true;
						} else if (change == 'read' && link) {
							delete li.dataset.unread;
							link.removeAttribute('data-unread');
							link.querySelectorAll('.f-item-row__unread, .f-item-row__unread + .f-sr-only').forEach(function (node) {
								node.remove();
							});
						} else if (change == 'unread' && link && !('unread' in li.dataset)) {
							li.dataset.unread = '';
							link.setAttribute('data-unread', '');
							var top = link.querySelector('.f-item-row__top');
							var list = li.closest('[data-unread-label]');
							if (top && !top.querySelector('.f-item-row__unread')) {
								var dot = document.createElement('span');
								dot.className = 'f-item-row__unread';
								dot.setAttribute('aria-hidden', 'true');
								var label = document.createElement('span');
								label.className = 'f-sr-only';
								label.textContent = list ? list.dataset.unreadLabel : '';
								top.append(dot, label);
							}
						}
					});
					// The keyboard stays in the list: on the next row (or the one before).
					if (change == 'leave' && lost) {
						var all = Array.prototype.slice.call(targets[0].parentElement.querySelectorAll(':scope > li.conv-row'));
						var last = all.indexOf(targets[targets.length - 1]);
						var first = all.indexOf(targets[0]);
						var next = all.slice(last + 1).concat(all.slice(0, first).reverse()).find(function (li) { return !li.hidden; });
						// Also once the menu has closed (it gives the focus back to its row, gone now).
						var focus = function () {
							var link = next && next.querySelector('a.conv-row__link');
							var active = document.activeElement;
							if (link && (!active || active === document.body || active.closest('.f-context-menu') || targets.some(function (li) { return li.contains(active); }))) {
								link.focus();
							}
						};
						[0, 50, 200].forEach(function (delay) {
							setTimeout(focus, delay);
						});
					}
				}, 0);
			},
			// The selection's title comes from the server (its plural rules).
			menuTitle: function (row, title) {
				var list = row && row.closest('[data-selection-title]');
				return (rows(row).length > 1 && list && list.dataset.selectionTitle) || title;
			},
		};
	});

	/**
	 * Search: filters shown from the Filters menu, hidden ones disabled (not sent).
	 * Any [data-filter] in #search-filters, modules' too (an .active .form-group).
	 */
	window.Alpine.data('tallportSearchFilters', function () {
		return {
			active: {},
			form: null,
			init: function () {
				var self = this;
				// The form: $root is a menu's in the Filters menu.
				this.form = this.$root;
				this.form.querySelectorAll('#search-filters [data-filter]').forEach(function (filter) {
					self.set(filter, !filter.hidden && (!filter.classList.contains('form-group') || filter.classList.contains('active')));
				});
			},
			set: function (filter, on) {
				filter.hidden = !on;
				filter.classList.toggle('active', on);
				filter.querySelectorAll('input, select, textarea').forEach(function (control) {
					control.disabled = !on;
				});
				this.active[filter.getAttribute('data-filter')] = on;
			},
			toggle: function (name) {
				var filter = this.form.querySelector('#search-filters [data-filter="'+name+'"]');
				if (!filter) {
					return;
				}
				this.set(filter, !this.active[name]);
				if (this.active[name]) {
					var control = filter.querySelector('input:not([type=hidden]), select');
					if (control) {
						control.focus();
					}
				}
			}
		};
	});
});
