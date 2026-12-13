/**
 * Users: the notifications table, and passkeys (adding one on the security
 * page, signing in with one on the login page). The profile is js/app/accounts.js.
 */
document.addEventListener('alpine:init', function () {
	/**
	 * The notifications table (users/subscriptions_table): a column's "all"
	 * checkbox, and on the user's own profile, the browser's permission for
	 * push notifications.
	 */
	window.Alpine.data('tallportSubscriptions', function () {
		return {
			init: function () {
				var self = this;
				this.$el.addEventListener('click', function (e) {
					var checkbox = e.target;
					if (checkbox.tagName != 'INPUT' || checkbox.type != 'checkbox') {
						return;
					}
					if (checkbox.classList.contains('sel-all')) {
						self.selectAll(checkbox);
					}
					if (document.body.dataset.own_profile && (checkbox.matches('.sel-all[value="browser"]') || checkbox.closest('.subscriptions-browser'))) {
						self.browserPermission(checkbox);
					}
				});
			},
			selectAll: function (checkbox) {
				if (checkbox.checked && checkbox.value == 'browser' && !Push.Permission.has()) {
					return;
				}
				this.$el.querySelectorAll('.subscriptions-' + checkbox.value + ' input').forEach(function (input) {
					input.checked = checkbox.checked;
				});
			},
			browserPermission: function (checkbox) {
				if (!checkbox.checked) {
					return;
				}
				if (location.protocol != 'https:') {
					Tallport.toast(Lang.get('messages.push_protocol_alert'), 'danger');
					checkbox.checked = false;
					return;
				}
				if (!Push.Permission.has()) {
					var self = this;
					Push.Permission.request(function () {}, function () {
						self.$dispatch('fruit-dialog-open', {name: 'enable-push'});
						checkbox.checked = false;
						// Saved as it changes (Tallport.autoSave()): not subscribed after all.
						checkbox.dispatchEvent(new Event('change', {bubbles: true}));
					});
				}
			}
		};
	});

	/**
	 * Passkeys (WebAuthn). The server (laravel/passkeys) sends and expects the
	 * standard WebAuthn JSON, binary values in base64url.
	 */
	window.Alpine.data('tallportPasskeyAdd', function (options_url, store_url) {
		return {
			add: function (form) {
				if (!passkeys.supported()) {
					Tallport.toast(Lang.get('messages.passkeys_unsupported'), 'danger');
					return;
				}
				var button = form.querySelector('button');
				var name = form.querySelector('#passkey-name').value;
				Tallport.busy(button, true);

				passkeys.request('GET', options_url).then(function (response) {
					var options = PublicKeyCredential.parseCreationOptionsFromJSON
						? PublicKeyCredential.parseCreationOptionsFromJSON(response.options)
						: passkeys.decodeOptions(response.options);
					return navigator.credentials.create({publicKey: options}).then(function (credential) {
						return passkeys.request('POST', store_url, {name: name, credential: passkeys.encodeCredential(credential)}).then(function () {
							window.location.reload();
						});
					}, function () {
						// Cancelled in the browser.
						Tallport.busy(button, false);
					});
				}).catch(function () {
					passkeys.error();
					Tallport.busy(button, false);
				});
			}
		};
	});

	window.Alpine.data('tallportPasskeyLogin', function (options_url, login_url) {
		return {
			supported: passkeys.supported(),
			login: function (button) {
				var remember = button.closest('form').querySelector('input[name="remember"]');
				Tallport.busy(button, true);

				passkeys.request('GET', options_url).then(function (response) {
					var options = PublicKeyCredential.parseRequestOptionsFromJSON
						? PublicKeyCredential.parseRequestOptionsFromJSON(response.options)
						: passkeys.decodeOptions(response.options);
					return navigator.credentials.get({publicKey: options}).then(function (credential) {
						return passkeys.request('POST', login_url, {
							credential: passkeys.encodeCredential(credential),
							remember: !!(remember && remember.checked)
						}).then(function (result) {
							window.location.href = result.redirect;
						});
					}, function () {
						Tallport.busy(button, false);
					});
				}).catch(function () {
					passkeys.error();
					Tallport.busy(button, false);
				});
			}
		};
	});

	var passkeys = {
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
			options.challenge = passkeys.b64ToBuffer(options.challenge);
			if (options.user && options.user.id) {
				options.user.id = passkeys.b64ToBuffer(options.user.id);
			}
			['excludeCredentials', 'allowCredentials'].forEach(function (key) {
				(options[key] || []).forEach(function (credential) {
					credential.id = passkeys.b64ToBuffer(credential.id);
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
					response[key] = passkeys.bufferToB64(credential.response[key]);
				}
			});
			if (typeof credential.response.getTransports == 'function') {
				response.transports = credential.response.getTransports();
			}
			return {
				id: credential.id,
				rawId: passkeys.bufferToB64(credential.rawId),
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
});
