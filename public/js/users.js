/**
 * Users: the default notifications table (Settings › Alerts), and passkeys
 * (signing in with one on the login page; adding one is js/app/security.js).
 * The profile is js/app/accounts.js, one's own notifications js/app/preferences.js.
 */
document.addEventListener('alpine:init', function () {
	/**
	 * The notifications table (users/subscriptions_table): a column's "all"
	 * checkbox.
	 */
	window.Alpine.data('tallportSubscriptions', function () {
		return {
			init: function () {
				var self = this;
				this.$el.addEventListener('click', function (e) {
					var checkbox = e.target;
					if (checkbox.tagName == 'INPUT' && checkbox.type == 'checkbox' && checkbox.classList.contains('sel-all')) {
						self.selectAll(checkbox);
					}
				});
			},
			selectAll: function (checkbox) {
				this.$el.querySelectorAll('.subscriptions-' + checkbox.value + ' input').forEach(function (input) {
					input.checked = checkbox.checked;
				});
			}
		};
	});

	window.Alpine.data('tallportPasskeyLogin', function (options_url, login_url) {
		return {
			supported: Tallport.passkeys.supported(),
			login: function (button) {
				var remember = button.closest('form').querySelector('input[name="remember"]');
				Tallport.busy(button, true);

				Tallport.passkeys.request('GET', options_url).then(function (response) {
					var options = PublicKeyCredential.parseRequestOptionsFromJSON
						? PublicKeyCredential.parseRequestOptionsFromJSON(response.options)
						: Tallport.passkeys.decodeOptions(response.options);
					return navigator.credentials.get({publicKey: options}).then(function (credential) {
						return Tallport.passkeys.request('POST', login_url, {
							credential: Tallport.passkeys.encodeCredential(credential),
							remember: !!(remember && remember.checked)
						}).then(function (result) {
							window.location.href = result.redirect;
						});
					}, function () {
						Tallport.busy(button, false);
					});
				}).catch(function () {
					Tallport.passkeys.error();
					Tallport.busy(button, false);
				});
			}
		};
	});
});

/**
 * Passkeys (WebAuthn): the server (laravel/passkeys) sends and expects the standard WebAuthn
 * JSON, binary values in base64url. Used here to sign in, and by js/app/security.js to add one.
 */
window.Tallport.passkeys = {
	supported: function () {
		return !!(window.PublicKeyCredential && navigator.credentials);
	},
	b64ToBuffer: function (value) {
		var base64 = value.replace(/-/g, '+').replace(/_/g, '/');
		while (base64.length % 4) {
			base64 += '=';
		}
		var binary = atob(base64);
		var bytes = new Uint8Array(binary.length);
		for (var i = 0; i < binary.length; i++) {
			bytes[i] = binary.charCodeAt(i);
		}
		return bytes.buffer;
	},
	bufferToB64: function (buffer) {
		var bytes = new Uint8Array(buffer);
		var binary = '';
		for (var i = 0; i < bytes.length; i++) {
			binary += String.fromCharCode(bytes[i]);
		}
		return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
	},
	// Browsers without PublicKeyCredential.parse*OptionsFromJSON().
	decodeOptions: function (options) {
		options = JSON.parse(JSON.stringify(options));
		options.challenge = Tallport.passkeys.b64ToBuffer(options.challenge);
		if (options.user && options.user.id) {
			options.user.id = Tallport.passkeys.b64ToBuffer(options.user.id);
		}
		['excludeCredentials', 'allowCredentials'].forEach(function (key) {
			(options[key] || []).forEach(function (credential) {
				credential.id = Tallport.passkeys.b64ToBuffer(credential.id);
			});
		});
		return options;
	},
	// Browsers without credential.toJSON().
	encodeCredential: function (credential) {
		if (typeof credential.toJSON == 'function') {
			return credential.toJSON();
		}
		var response = {};
		['clientDataJSON', 'attestationObject', 'authenticatorData', 'signature', 'userHandle'].forEach(function (key) {
			if (credential.response[key]) {
				response[key] = Tallport.passkeys.bufferToB64(credential.response[key]);
			}
		});
		if (typeof credential.response.getTransports == 'function') {
			response.transports = credential.response.getTransports();
		}
		return {
			id: credential.id,
			rawId: Tallport.passkeys.bufferToB64(credential.rawId),
			type: credential.type,
			response: response,
			authenticatorAttachment: credential.authenticatorAttachment || null,
			clientExtensionResults: credential.getClientExtensionResults ? credential.getClientExtensionResults() : {}
		};
	},
	// JSON in and out; rejects when the server refuses.
	request: function (method, url, data) {
		return fetch(url, {
			method: method,
			body: data ? JSON.stringify(data) : null,
			credentials: 'same-origin',
			headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': Tallport.csrf(), 'Accept': 'application/json'}
		}).then(function (response) {
			if (!response.ok) {
				throw new Error(response.status);
			}
			return response.json();
		});
	},
	error: function () {
		Tallport.toast(Lang.get('messages.passkey_failed'), 'danger');
	}
};
