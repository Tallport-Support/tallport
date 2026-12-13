/**
 * The conversation page: links in messages, images from other servers. And the search page's list and its row menu.
 * (The rest is the browser app's: public/js/app.)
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
});
