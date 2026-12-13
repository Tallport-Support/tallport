/**
 * Manage screens: settings (test email).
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
});
