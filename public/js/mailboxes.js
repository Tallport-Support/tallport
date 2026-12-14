/**
 * Mailbox settings: the focus in the list of its settings pages.
 */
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
