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
