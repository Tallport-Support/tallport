/**
 * Manage screens: settings (test email, AI customer context test), System
 * Status (updates, failed job details) and Modules.
 */
document.addEventListener('alpine:init', function () {
	// Settings » Mail Settings: the test email, and the log when it fails.
	window.Alpine.data('tallportMailSettings', function () {
		return {
			log: '',
			sendTest: function (event) {
				var self = this;
				var button = event.currentTarget;
				Tallport.busy(button, true);
				this.log = '';
				Tallport.post(laroute.route('settings.ajax'), {
					action: 'send_test',
					to: document.getElementById('send_test').value
				}).then(function (response) {
					if (Tallport.isSuccess(response)) {
						Tallport.toast(Lang.get('messages.email_sent'));
					} else {
						Tallport.result(response);
						self.log = response.log || '';
					}
					Tallport.busy(button, false);
				});
			}
		};
	});

	// Settings » AI Assistant: a mailbox's customer context, sent a test request with the settings shown.
	window.Alpine.data('tallportAiContextTest', function (mailbox_id) {
		return {
			result: null,
			test: function (event) {
				var self = this;
				var button = event.currentTarget;
				var value = function (selector) {
					return self.$root.querySelector(selector).value;
				};
				// A customer's address to ask about: said on the field (cleared as it changes, so Save isn't held up).
				var email = this.$root.querySelector('.ai-context-test-email');
				if (!email.value.trim() && email.dataset.required) {
					email.setCustomValidity(email.dataset.required);
					email.reportValidity();
					return;
				}
				var texts = this.$root.querySelector('.ai-context-test-status').dataset;
				var size = function (bytes) {
					return bytes < 1024 ? bytes + ' B' : (bytes / 1024).toFixed(1) + ' KB';
				};
				Tallport.busy(button, true);
				Tallport.post(laroute.route('ai.customer_context.test'), {
					mailbox_id: mailbox_id,
					email: value('.ai-context-test-email'),
					url: value('.ai-context-url'),
					secret_key: value('.ai-context-secret'),
					signature_header: value('.ai-context-header')
				}).then(function (response) {
					Tallport.busy(button, false);
					// A status line, then the answer (an error's collapsed).
					if (!Tallport.isSuccess(response)) {
						self.result = {ok: false, line: (response.http_status ? texts.failure.replace(':status', response.http_status) + ' ' : '') + (response.msg || Lang.get('messages.error_occurred')), body: ''};
						return;
					}
					var ok = response.http_status >= 200 && response.http_status < 300;
					self.result = {
						ok: ok,
						line: (ok ? texts.success : texts.failure).replace(':status', response.http_status).replace(':size', size(response.bytes)).replace(':time', response.ms),
						body: response.signature_header + ': ' + response.signature + '\n\n' + response.body
					};
				});
			}
		};
	});

	// Modules: activating, updating and deleting modules.
	window.Alpine.data('tallportModules', function () {
		// A modules.ajax request; the page reloads when it is done.
		var request = function (button, data, reload_on, then_url) {
			Tallport.busy(button, true);
			Tallport.post(laroute.route('modules.ajax'), data).then(function (response) {
				if (Tallport.isSuccess(response) || (reload_on && reload_on(response))) {
					window.location.href = then_url || '';
				} else {
					Tallport.result(response);
					Tallport.busy(button, false);
				}
			});
		};
		// The module's level (modules/columns/module).
		var alias = function (button) {
			return button.closest('[data-alias]').getAttribute('data-alias');
		};

		return {
			// activate, deactivate, update
			action: function (event, action) {
				request(event.currentTarget, {action: action, alias: alias(event.currentTarget)}, function (response) {
					return response.reload;
				});
			},
			remove: function (event) {
				var button = event.currentTarget;
				Tallport.confirm({message: Lang.get('messages.confirm_delete_module'), confirm: Lang.get('messages.delete'), tone: 'danger'}).then(function (ok) {
					if (ok) {
						// Gone: back to the Modules.
						request(button, {action: 'delete', alias: alias(button)}, null, button.closest('[data-modules-url]').getAttribute('data-modules-url'));
					}
				});
			},
			updateAll: function (event) {
				var aliases = Array.from(document.querySelectorAll('#new_versions_list a[data-module-alias]')).map(function (link) {
					return link.getAttribute('data-module-alias');
				});
				request(event.currentTarget, {action: 'update_all', aliases: aliases});
			},
		};
	});
});
