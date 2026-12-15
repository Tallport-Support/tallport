//#region src/js/toast.js
var e = [
	"neutral",
	"success",
	"danger"
], t = (e) => typeof e?.label == "string" && e.label.trim() !== "" && typeof e.run == "function";
function n(n, { tone: r = "neutral", action: i = null } = {}) {
	if (!e.includes(r)) throw Error(`FruitUI toast tone must be one of: ${e.join(", ")}.`);
	if (i !== null && !t(i)) throw Error("FruitUI toast action must be { label, run } with a label and a function.");
	window.dispatchEvent(new CustomEvent("fruit-toast", { detail: i ? {
		message: n,
		tone: r,
		action: i
	} : {
		message: n,
		tone: r
	} }));
}
var r = ".f-page__footer, .f-dialog__footer, .f-confirm__actions, .f-history__latest";
function i(e, t, n) {
	let r = [...document.querySelectorAll(e)].map((e) => e.getBoundingClientRect()).filter((e) => e.width && e.height && e.left < t.right && e.right > t.left).sort((e, t) => t.bottom - e.bottom);
	for (let e of r) e.bottom > t.top - n && e.top < t.bottom - n + 12 && (n = t.bottom - e.top + 12);
	return n;
}
function a({ duration: n = 4e3, message: a = null, tone: o = "neutral", action: s = !1 } = {}) {
	if (!Number.isFinite(n) || n < 0) throw Error("FruitUI Toast duration must be a nonnegative number of milliseconds.");
	let c, l, u, d, f = null, p = n, m = new AbortController(), h = () => {
		clearTimeout(c), c = void 0;
	}, g = (e) => e === "danger" ? n * 2 : n;
	return {
		notice: "",
		showAction: !1,
		actionLabel: "",
		init() {
			let e = { signal: m.signal };
			this.$el.classList.contains("f-toast") && typeof this.$el.showPopover == "function" && (this.$el.popover = "manual"), this.$el.setAttribute("aria-live", "polite"), window.addEventListener("fruit-toast", (e) => this.notify(e.detail?.message ?? "", e.detail?.tone, e.detail?.action ?? !1), e);
			for (let t of ["mouseenter", "focusin"]) this.$el.addEventListener(t, () => this.pauseNotice(), e);
			for (let t of ["mouseleave", "focusout"]) this.$el.addEventListener(t, () => this.resumeNotice(), e);
			this.$el.addEventListener("click", (e) => {
				e.target.closest(".f-toast__action, a, button, input, select, textarea") || String(window.getSelection?.() ?? "") || this.dismissNotice();
			}, e), window.addEventListener("keydown", (e) => {
				e.key === "Escape" && !e.defaultPrevented && this.notice && (this.$el.contains(e.target) || !e.target.closest?.("dialog[open], :popover-open")) && (e.preventDefault(), this.dismissNotice());
			}, e), window.ResizeObserver && (d = new ResizeObserver(() => this.placeNotice()), d.observe(this.$el)), a && this.notify(a, o, s);
		},
		notify(n, r = "neutral", i = !1) {
			h(), e.includes(r) || (r = "neutral"), this.$el.setAttribute("aria-live", r === "danger" ? "assertive" : "polite"), r === "neutral" ? delete this.$el.dataset.tone : this.$el.dataset.tone = r, this.notice = String(n), this.showAction = i === !0 && !!this.notice, f = t(i) && this.notice ? i.run : null, this.actionLabel = f ? i.label : "", p = g(r), this.$el.popover && (this.$el.matches(":popover-open") && this.$el.hidePopover(), this.$el.showPopover()), cancelAnimationFrame(u), u = requestAnimationFrame(() => this.placeNotice()), this.resumeNotice();
		},
		placeNotice() {
			this.$el.style.marginBlockEnd = "";
			let e = this.$el.getBoundingClientRect();
			if (!e.width) return;
			let t = window.visualViewport, n = t ? Math.max(0, Math.round(window.innerHeight - t.offsetTop - t.height)) : 0, a = i(`.f-composer, ${r}`, e, n);
			a > n + window.innerHeight / 2 && (a = i(`.f-composer__footer, ${r}`, e, n)), a && (this.$el.style.marginBlockEnd = `${Math.min(a, Math.max(0, e.top - 16))}px`);
		},
		runAction() {
			let e = f;
			this.dismissNotice(), e?.();
		},
		dismissNotice() {
			h(), this.notice = "", this.showAction = !1, this.actionLabel = "", f = null, p = 0, this.$el.popover && this.$el.matches(":popover-open") && this.$el.hidePopover();
		},
		pauseNotice() {
			c !== void 0 && (p = Math.max(0, p - (performance.now() - l)), h());
		},
		resumeNotice() {
			this.notice && n && c === void 0 && (l = performance.now(), c = setTimeout(() => this.dismissNotice(), p));
		},
		destroy() {
			h(), cancelAnimationFrame(u), d?.disconnect(), m.abort();
		}
	};
}
//#endregion
//#region src/js/confirm.js
var o = ["default", "danger"];
function s({ title: e, message: t = "", confirm: n, cancel: r, tone: i = "default" } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI confirm needs a title.");
	if (!o.includes(i)) throw Error(`FruitUI confirm tone must be one of: ${o.join(", ")}.`);
	return new Promise((a) => {
		let o = {
			title: e,
			message: t,
			confirm: n,
			cancel: r,
			tone: i,
			resolve: a,
			handled: !1
		};
		window.dispatchEvent(new CustomEvent("fruit-confirm", { detail: o })), o.handled || a(window.confirm(t ? `${e}\n\n${t}` : e));
	});
}
function c() {
	let e = [], t = new AbortController(), n = null;
	return {
		request: {
			title: "",
			message: "",
			confirm: "",
			cancel: "",
			tone: "default"
		},
		init() {
			let r = this.$el, i = { signal: t.signal };
			window.addEventListener("fruit-confirm", (t) => {
				t.detail.handled = !0, e.push(t.detail), n || this.next();
			}, i), r.addEventListener("close", () => {
				let e = n;
				n = null, e?.resolve(r.returnValue === "confirm"), this.next();
			}, i);
		},
		next() {
			if (n = e.shift() ?? null, !n) return;
			let t = this.$el, r = t.dataset;
			this.request = {
				title: n.title,
				message: n.message,
				confirm: n.confirm || r.fruitConfirmLabel || "OK",
				cancel: n.cancel || r.fruitCancelLabel || "Cancel",
				tone: n.tone
			}, t.returnValue = "";
			for (let e of t.querySelectorAll("button")) e.removeAttribute("aria-busy"), e.removeAttribute("data-loading");
			this.$nextTick(() => {
				t.showModal(), t.querySelector(`button[value="${n.tone === "danger" ? "cancel" : "confirm"}"]`)?.focus();
			});
		},
		destroy() {
			t.abort();
			for (let t of [n, ...e]) t?.resolve(!1);
		}
	};
}
//#endregion
//#region src/js/messages.js
function l(e, t, n, r = {}) {
	return (e.getAttribute(`data-fruit-${t}`) ?? n).replace(/\{(\w+)\}/g, (e, t) => String(r[t] ?? e));
}
//#endregion
//#region src/js/copy.js
async function u(e) {
	if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(e);
	let t = document.createElement("textarea");
	t.value = e, t.setAttribute("readonly", ""), t.style.cssText = "position: fixed; inset-block-start: 0; opacity: 0", document.body.append(t), t.select();
	let n = document.execCommand("copy");
	if (t.remove(), !n) throw Error("FruitUI could not copy to the clipboard.");
}
function d() {
	let e, t = new AbortController();
	return {
		init() {
			let n = this.$el, r = n.querySelector("button[data-fruit-copy]"), i = n.querySelector("[role=\"status\"]");
			if (!r || !i) return;
			let a = (e) => {
				i.textContent = "", requestAnimationFrame(() => i.textContent = e);
			};
			r.addEventListener("click", async () => {
				clearTimeout(e);
				let t = r.dataset.fruitCopy ?? "";
				try {
					await u(t), n.dataset.copied = "", a(l(n, "copied-message", "Copied")), r.dispatchEvent(new CustomEvent("fruit-copied", {
						bubbles: !0,
						detail: { value: t }
					}));
				} catch {
					delete n.dataset.copied, a(l(n, "failed-message", "Could not copy"));
				}
				e = setTimeout(() => {
					delete n.dataset.copied, i.textContent = "";
				}, 2e3);
			}, { signal: t.signal });
		},
		destroy() {
			clearTimeout(e), t.abort();
		}
	};
}
//#endregion
//#region src/js/list-selection.js
function f() {
	let e = new AbortController(), t, n, r = null, i = !1, a = (e) => e.querySelector(":scope > .f-check input[type=\"checkbox\"], :scope > input[type=\"checkbox\"]"), o = (e) => e.querySelector(":scope > .f-item-row"), s = () => [...t.children].filter((e) => a(e) && o(e)), c = (e) => a(e).checked, l = () => s().filter(c), u = () => s().find((e) => o(e).matches("[aria-current=\"true\"], [aria-current=\"page\"]")), d = (e, t) => {
		let n = a(e);
		n && !n.disabled && n.checked !== t && n.click();
	}, f = (e, t) => {
		let n = s(), [r, i] = [n.indexOf(e), n.indexOf(t)].sort((e, t) => e - t);
		return n.slice(r, i + 1);
	}, p = (e, { inRow: n = !0 } = {}) => {
		let r = e.closest?.("li");
		return !r || r.parentElement !== t || !a(r) || !o(r) ? null : !n || o(r).contains(e) ? r : null;
	}, m = () => t.id ? [...document.querySelectorAll(`[data-fruit-select-toggle][aria-controls="${CSS.escape(t.id)}"]`)] : [], h = () => {
		t.hasAttribute("data-selecting") !== i && t.toggleAttribute("data-selecting", i);
		for (let e of s()) {
			let t = a(e);
			i && t.getAttribute("tabindex") === "-1" ? t.removeAttribute("tabindex") : !i && t.getAttribute("tabindex") !== "-1" && (t.tabIndex = -1);
		}
		for (let e of m()) e.getAttribute("aria-pressed") !== String(i) && e.setAttribute("aria-pressed", String(i));
	};
	return {
		init() {
			t = this.$el;
			let a = (t, n, r, i = !1) => t.addEventListener(n, r, {
				capture: i,
				signal: e.signal
			});
			a(t, "mousedown", (e) => {
				e.shiftKey && p(e.target) && e.preventDefault();
			}, !0), a(t, "click", (e) => {
				let t = p(e.target);
				if (t) {
					if (!(e.metaKey || e.ctrlKey || i && !e.shiftKey) && !e.shiftKey) {
						for (let e of l()) d(e, !1);
						r = t;
						return;
					}
					if (e.preventDefault(), e.stopImmediatePropagation(), e.shiftKey) {
						let e = r?.isConnected && s().includes(r) ? r : u() ?? t;
						for (let n of f(e, t)) d(n, !0);
					} else {
						let e = u();
						!l().length && e && e !== t && !i && d(e, !0), d(t, !c(t)), r = t;
					}
					o(t).focus();
				}
			}, !0), a(t, "keydown", (e) => {
				let t = p(e.target);
				if (t && e.target === o(t)) {
					if (e.shiftKey && (e.key === "ArrowDown" || e.key === "ArrowUp")) {
						e.preventDefault(), e.stopImmediatePropagation();
						let n = s(), i = n[n.indexOf(t) + (e.key === "ArrowDown" ? 1 : -1)];
						if (!i) return;
						c(t) ? c(i) ? d(t, !1) : d(i, !0) : (d(t, !0), d(i, !0)), r ??= t, o(i).focus();
					} else if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === "a") {
						e.preventDefault();
						for (let e of s()) d(e, !0);
					} else if (e.key === "Escape" && l().length) {
						e.preventDefault(), e.stopImmediatePropagation();
						for (let e of l()) d(e, !1);
					}
				}
			}, !0), a(document, "click", (e) => {
				let n = e.target.closest?.("[data-fruit-select-toggle]");
				n && t.id && n.getAttribute("aria-controls") === t.id && (i = !i, h());
			}), n = new MutationObserver(h), n.observe(document.body, {
				subtree: !0,
				attributes: !0,
				attributeFilter: ["data-selecting", "aria-pressed"]
			}), n.observe(t, {
				childList: !0,
				subtree: !0,
				attributes: !0,
				attributeFilter: ["tabindex"]
			}), h();
		},
		destroy() {
			if (e.abort(), n?.disconnect(), t) {
				t.removeAttribute("data-selecting");
				for (let e of s()) a(e).getAttribute("tabindex") === "-1" && a(e).removeAttribute("tabindex");
			}
		}
	};
}
//#endregion
//#region src/js/control-bridge.js
var p = 0, m = (e) => `${e}-${++p}`;
function h(e, t) {
	return e.id || (e.id = m(t), e._x_bindings = {
		...e._x_bindings,
		id: e.id
	}), e.id;
}
function g(e, t, { commit: n = !0 } = {}) {
	e.value !== t && (e.value = t, e.dispatchEvent(new Event("input", { bubbles: !0 })), n && e.dispatchEvent(new Event("change", { bubbles: !0 })));
}
function _(e, t, n, r, { presentation: i = n, focusRoot: a = n } = {}) {
	let o = [], s = (e, t, n) => {
		e?.addEventListener(t, n), o.push(() => e?.removeEventListener(t, n));
	}, c = () => [...t.labels || []], l = i.className, u = i.getAttribute("style"), d = n.placeholder || "", f = t.ownerDocument.activeElement === t, p = t.value;
	s(t.ownerDocument, "click", (e) => {
		c().some((t) => t.contains(e.target)) && (e.target === t || !e.target.closest("button, a, input, select, textarea")) && (e.preventDefault(), n.focus());
	});
	let m = (e = "attributes") => {
		t.hidden ||= !0;
		let a = c();
		for (let e of a) h(e, "fruit-label");
		for (let e of [
			"aria-label",
			"aria-labelledby",
			"aria-describedby",
			"aria-invalid",
			"aria-errormessage",
			"dir",
			"lang",
			"title",
			"spellcheck",
			"inputmode",
			"autocapitalize",
			"autofocus"
		]) t.hasAttribute(e) ? n.setAttribute(e, t.getAttribute(e)) : n.removeAttribute(e);
		!n.hasAttribute("aria-label") && !n.hasAttribute("aria-labelledby") && a.length && n.setAttribute("aria-labelledby", a.map((e) => e.id).join(" ")), n.setAttribute("aria-required", String(t.required)), n.tabIndex = t.matches(":disabled") ? -1 : t.tabIndex, "disabled" in n && (n.disabled = t.matches(":disabled")), "readOnly" in n && (n.readOnly = t.readOnly || !1), i.className = [...new Set(`${l} ${t.className.split(/\s+/).filter((e) => e !== "f-input" || i === n).join(" ")}`.split(/\s+/).filter(Boolean))].join(" ");
		let o = t.getAttribute("style") || u;
		o === null ? i.removeAttribute("style") : i.setAttribute("style", o), "placeholder" in n && (n.placeholder = t.getAttribute("placeholder") ?? d), r(e), p = t.value;
	}, g = () => {
		t.value !== p && (n.setCustomValidity?.(""), m("value"));
	};
	s(t, "input", g), s(t, "change", g), s(t, "invalid", (e) => {
		e.preventDefault(), n.focus(), n.setAttribute("aria-invalid", "true");
	}), s(a, "focusin", (e) => {
		a.contains(e.relatedTarget) || t.dispatchEvent(new FocusEvent("focus", { relatedTarget: e.relatedTarget }));
	}), s(a, "focusout", (e) => {
		a.contains(e.relatedTarget) || t.dispatchEvent(new FocusEvent("blur", { relatedTarget: e.relatedTarget }));
	});
	let _;
	s(t.ownerDocument, "reset", (e) => {
		e.target === t.form && (clearTimeout(_), _ = setTimeout(() => {
			e.defaultPrevented || (n.setCustomValidity?.(""), m("reset"));
		}, 0));
	});
	let v = new MutationObserver((e) => {
		let n = e.some((e) => e.type === "childList" || e.type === "characterData" || e.target !== t && t.contains(e.target));
		m(t.value === p ? n ? "options" : "attributes" : "value");
	});
	v.observe(t, {
		attributes: !0,
		childList: !0,
		characterData: !0,
		subtree: !0
	});
	for (let e = t.parentElement; e; e = e.parentElement) e.tagName === "FIELDSET" && v.observe(e, {
		attributes: !0,
		attributeFilter: ["disabled"]
	});
	return e.$nextTick(() => {
		t._x_model && o.push(e.$watch(() => t._x_model.get(), () => e.$nextTick(g))), m("initial"), (t.autofocus || f) && [t.ownerDocument.body, t].includes(t.ownerDocument.activeElement) && n.focus();
	}), m("initial"), () => {
		v.disconnect(), clearTimeout(_), o.forEach((e) => e?.());
	};
}
//#endregion
//#region src/js/remote-dialog.js
var v = ["medium", "large"], y = ["closerequest", "any"], b = (e, t) => document.querySelector("template[data-fruit-remote-dialog]")?.getAttribute(`data-fruit-${e}`) ?? t;
function x(e, t, n) {
	let r = m("fruit-dialog"), i = document.createElement("dialog");
	i.className = `f-dialog f-dialog--scroll${t === "large" ? " f-dialog--large" : ""}`, n === "any" && i.setAttribute("closedby", "any"), document.body.closest(".fruit-ui") || i.classList.add("fruit-ui"), i.setAttribute("aria-labelledby", `${r}-title`), i.innerHTML = `<header class="f-dialog__header f-dialog__header--truncate"><h2 id="${r}-title"></h2><button class="f-button f-button--ghost f-button--icon" type="button" data-fruit-dialog-close><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button></header><div class="f-dialog__body"></div>`;
	let a = i.querySelector("h2");
	return a.textContent = e, a.addEventListener("pointerenter", () => {
		a.scrollWidth > a.clientWidth ? a.title = e : a.removeAttribute("title");
	}), i.querySelector("[data-fruit-dialog-close]").setAttribute("aria-label", b("close-label", "Close")), i;
}
function S() {
	let e = document.createElement("p");
	e.className = "f-sr-only", e.setAttribute("role", "status"), e.textContent = b("loading-label", "Loading…");
	let t = document.createElement("div");
	return t.className = "f-skeleton", t.setAttribute("aria-hidden", "true"), t.innerHTML = "<div class=\"f-skeleton__line\"></div>".repeat(4), [e, t];
}
function C({ title: e, html: t, url: n, size: r = "medium", closedBy: i = "closerequest", trigger: a = null } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI dialog needs a title.");
	if (t === void 0 == (n === void 0)) throw Error("FruitUI dialog needs either html or url.");
	if (!v.includes(r)) throw Error(`FruitUI dialog size must be one of: ${v.join(", ")}.`);
	if (!y.includes(i)) throw Error(`FruitUI dialog closedBy must be one of: ${y.join(", ")}.`);
	let o = x(e, r, i), s = o.querySelector(".f-dialog__body"), c = document.activeElement, l = new AbortController(), u, d, f, p = new Promise((e, t) => (u = e, d = t)), m = new Promise((e) => f = e);
	p.catch(() => {});
	let h = (e) => {
		typeof e == "string" ? s.innerHTML = e : s.replaceChildren(e);
		let t = s.lastElementChild;
		t?.matches(".f-dialog__footer") && o.append(t), s.removeAttribute("aria-busy"), u(s), o.dispatchEvent(new CustomEvent("fruit-dialog-loaded", {
			bubbles: !0,
			detail: {
				dialog: o,
				body: s,
				url: n,
				trigger: a
			}
		}));
	}, g = async () => {
		s.setAttribute("aria-busy", "true"), s.replaceChildren(...S());
		let e = null, t = "network";
		try {
			let r = await fetch(n, {
				headers: {
					Accept: "text/html",
					"X-Requested-With": "XMLHttpRequest"
				},
				credentials: "same-origin",
				signal: l.signal
			});
			if (e = {
				url: r.url,
				status: r.status,
				redirected: r.redirected,
				contentType: r.headers.get("content-type")
			}, !r.ok) throw t = "http", Error(`FruitUI dialog could not load ${n}: ${r.status}.`);
			if (r.redirected) throw t = "redirect", Error(`FruitUI dialog redirected ${n} to ${r.url}.`);
			if (!/^text\/html(?:\s*;|$)/i.test(e.contentType ?? "")) throw t = "content-type", Error(`FruitUI dialog expected HTML from ${n}.`);
			let i = await r.text();
			if (/^\s*(?:<!doctype\s+html\b|<html(?:\s|>))/i.test(i)) throw t = "document", Error(`FruitUI dialog received a full document from ${n}.`);
			o.isConnected && h(i);
		} catch (r) {
			if (l.signal.aborted) return;
			s.removeAttribute("aria-busy");
			let i = document.createElement("p");
			i.className = "f-error", i.setAttribute("role", "alert"), i.textContent = b("error-message", "Could not load this content.");
			let a = document.createElement("button");
			a.type = "button", a.className = "f-button", a.textContent = b("retry-label", "Try Again"), a.addEventListener("click", g);
			let c = document.createElement("div");
			c.append(a), s.replaceChildren(i, c), o.dispatchEvent(new CustomEvent("fruit-dialog-error", {
				bubbles: !0,
				detail: {
					dialog: o,
					url: n,
					error: r,
					reason: t,
					response: e
				}
			}));
		}
	};
	return o.querySelector("[data-fruit-dialog-close]").addEventListener("click", () => o.close("")), o.addEventListener("close", () => {
		l.abort(), d(/* @__PURE__ */ Error("FruitUI dialog closed before its content loaded.")), o.remove(), f(o.returnValue), c?.isConnected && typeof c.focus == "function" && c.focus();
	}), document.body.append(o), o.showModal(), n === void 0 ? h(t) : g(), {
		element: o,
		body: s,
		loaded: p,
		closed: m,
		close: (e) => o.close(e ?? "")
	};
}
function w(e = document) {
	let t = (e) => {
		let t = e.target.closest?.("[data-fruit-dialog-url]");
		if (!t || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
		let n = t.dataset.fruitDialogUrl, r = (n && n !== "data-fruit-dialog-url" ? n : "") || t.getAttribute("href");
		r && (e.preventDefault(), C({
			url: r,
			title: t.dataset.fruitDialogTitle || t.textContent.trim(),
			size: t.dataset.fruitDialogSize || "medium",
			trigger: t
		}));
	};
	return e.addEventListener("click", t), () => e.removeEventListener("click", t);
}
//#endregion
//#region src/js/dialog.js
function ee(e = window) {
	let t = (e) => [...document.querySelectorAll("dialog[data-fruit-dialog]")].find((t) => t.dataset.fruitDialog === e), n = (e) => {
		let n = t(e.detail?.name);
		n && !n.open && n.showModal();
	}, r = (e) => {
		let n = t(e.detail?.name);
		n?.open && n.close(e.detail?.returnValue);
	};
	return e.addEventListener("fruit-dialog-open", n), e.addEventListener("fruit-dialog-close", r), () => {
		e.removeEventListener("fruit-dialog-open", n), e.removeEventListener("fruit-dialog-close", r);
	};
}
function te() {
	return {
		open: !1,
		init() {
			let e = this.$el, t = () => {
				this.open && !e.open ? e.showModal() : !this.open && e.open && e.close();
			};
			this.$watch("open", t), e.addEventListener("close", () => {
				this.open = !1;
			}), this.$nextTick(t);
		}
	};
}
function ne(e = document) {
	let t = (e) => {
		let t = e.target;
		if (!(t instanceof HTMLIFrameElement) || !t.closest("dialog")) return;
		let n;
		try {
			if (n = t.contentWindow, !n?.document) return;
		} catch {
			return;
		}
		n.addEventListener("keydown", (e) => {
			let n = t.closest("dialog");
			e.key === "Escape" && !e.defaultPrevented && n?.matches(":modal") && (e.preventDefault(), typeof n.requestClose == "function" ? n.requestClose() : n.close());
		});
	};
	return e.addEventListener("load", t, !0), () => e.removeEventListener("load", t, !0);
}
//#endregion
//#region src/js/busy.js
var re = ".f-button:is([aria-busy=\"true\"], [data-loading])";
function ie(e = document) {
	let t = (e) => {
		e.target.closest?.(re) && (e.preventDefault(), e.stopImmediatePropagation());
	};
	return e.addEventListener("click", t, !0), () => e.removeEventListener("click", t, !0);
}
//#endregion
//#region src/js/disabled.js
var ae = ":is(.f-button, .f-menu-item, .f-tab, summary)[aria-disabled=\"true\"]";
function oe(e = document) {
	let t = (e) => {
		e.target.closest?.(ae) && (e.preventDefault(), e.stopImmediatePropagation());
	};
	return e.addEventListener("click", t, !0), () => e.removeEventListener("click", t, !0);
}
//#endregion
//#region src/js/listen.js
var T = !1;
function se() {
	T || typeof window > "u" || (T = !0, ee(window), w(document), ne(document), ie(document), oe(document));
}
//#endregion
//#region src/js/popup.js
var E = (e) => getComputedStyle(e).direction === "rtl";
function D(e, t, { stretch: n = !1, above: r = !1, point: i = null, start: a = !1 } = {}) {
	let o = typeof e.showPopover == "function", s = e.getAttribute("style"), c = !1;
	o && (e.popover = "manual");
	let l = () => {
		if (!c || !o) return;
		let s = t.getBoundingClientRect(), l = window.visualViewport, u = l?.offsetLeft || 0, d = l?.offsetTop || 0, f = l?.width || window.innerWidth, p = l?.height || window.innerHeight;
		e.style.position = "fixed", e.style.inset = "auto", e.style.margin = "0", e.style.transform = "none", e.style.maxWidth = `${Math.max(0, f - 16)}px`, e.style.maxHeight = `${Math.max(40, p - 16)}px`, e.style.overflowY = "auto", n && (e.style.width = `${Math.min(s.width, f - 16)}px`);
		let m = e.getBoundingClientRect(), h = i ? E(i) ? s.left - m.width : s.left : n || E(t) !== a ? s.left : s.right - m.width, g = (e) => e >= u + 8 && e + m.width <= u + f - 8, _ = i || n || g(h) ? h : [s.left, s.right - m.width].find(g) ?? h, v = d + p - s.bottom - 8, y = s.top - d - 8, b = r && y >= m.height || v < m.height && y > v, x = b ? y : v;
		e.style.maxHeight = `${Math.max(40, x)}px`;
		let S = e.getBoundingClientRect().height;
		e.style.left = `${Math.max(u + 8, Math.min(_, u + f - m.width - 8))}px`, e.style.top = `${Math.max(d + 8, Math.min(b ? s.top - S - 4 : s.bottom + 4, d + p - S - 8))}px`;
	}, u = typeof ResizeObserver == "function" ? new ResizeObserver(() => l()) : null, d = () => {
		c = !0, o && (e.popover = "manual"), o && !e.matches(":popover-open") && e.showPopover(), l(), u?.observe(e);
	}, f = () => {
		c = !1, u?.disconnect(), o && e.matches(":popover-open") && e.hidePopover();
	};
	return window.addEventListener("resize", l), document.addEventListener("scroll", l, !0), window.visualViewport?.addEventListener("resize", l), window.visualViewport?.addEventListener("scroll", l), {
		show: d,
		hide: f,
		destroy() {
			f(), window.removeEventListener("resize", l), document.removeEventListener("scroll", l, !0), window.visualViewport?.removeEventListener("resize", l), window.visualViewport?.removeEventListener("scroll", l), o && e.removeAttribute("popover"), s === null ? e.removeAttribute("style") : e.setAttribute("style", s);
		}
	};
}
function O(e, t, { above: n = !1, owns: r = (t) => t?.closest("details") === e, onToggle: i } = {}) {
	let a = e.querySelector("summary"), o = D(t, a, { above: n }), s = new AbortController(), c = { signal: s.signal }, l = (t) => {
		e.open = !1, o.hide(), t && a.focus();
	};
	return e.addEventListener("toggle", (t) => {
		t.target === e && (e.open ? o.show() : o.hide(), i?.(e.open));
	}, c), document.addEventListener("pointerdown", (t) => {
		e.open && !e.contains(t.target) && l(!1);
	}, c), e.addEventListener("keydown", (t) => {
		t.key === "Escape" && e.open && r(t.target) && (t.preventDefault(), t.stopPropagation(), l(!0));
	}, c), e.open && o.show(), {
		trigger: a,
		show: () => o.show(),
		close: l,
		destroy() {
			s.abort(), o.destroy();
		}
	};
}
//#endregion
//#region src/js/splitter.js
function ce({ pane: e, variable: t, min: n = 160, max: r = 420, reserve: i = 280, flexible: a, edge: o = "end" }) {
	if (!e || !a || e === a || !/^--f-[\w-]+$/.test(t) || !["start", "end"].includes(o) || ![
		n,
		r,
		i
	].every(Number.isFinite) || n <= 0 || r < n || i <= 0) throw Error("FruitUI splitter requires pane/flexible IDs, a --f- variable, positive bounds and start/end edge.");
	let s, c, u, d, f, p, m, h, g, _, v = (e) => !!e?.getClientRects().length && getComputedStyle(e).display !== "none";
	return {
		init() {
			if (s = this.$el, c = s.closest(".f-workspace"), u = c?.querySelector(`[id="${CSS.escape(e)}"]`), d = c?.querySelector(`[id="${CSS.escape(a)}"]`), !u || !d) throw Error("FruitUI splitter panes must belong to its workspace.");
			s.setAttribute("data-ready", ""), s.setAttribute("data-edge", o), s.setAttribute("aria-controls", e), g = Object.fromEntries(Object.entries({
				pointerdown: this.start,
				pointermove: this.move,
				pointerup: this.end,
				pointercancel: this.cancel,
				lostpointercapture: this.end,
				keydown: this.key,
				dblclick: this.reset,
				blur: this.forget
			}).map(([e, t]) => [e, t.bind(this)]));
			for (let [e, t] of Object.entries(g)) s.addEventListener(e, t);
			f = new ResizeObserver(() => {
				this.describe(), this.schedule();
			}), f.observe(c), f.observe(u), f.observe(d), p = new MutationObserver(() => this.schedule()), p.observe(c, { attributes: !0 }), this.describe(), this.schedule();
		},
		bounds() {
			let e = u.getBoundingClientRect().width, t = e + d.getBoundingClientRect().width - i;
			return {
				width: e,
				upper: Math.max(n, Math.floor(Math.min(r, t)))
			};
		},
		schedule() {
			cancelAnimationFrame(m), m = requestAnimationFrame(() => this.update());
		},
		update() {
			if (!v(s) || !v(u) || !v(d)) {
				h && this.cancel();
				return;
			}
			let { width: e, upper: t } = this.bounds();
			(e > t + 1 || e < n - 1) && this.set(e), this.describe();
		},
		describe() {
			if (!v(u) || !v(d)) return;
			let { width: e, upper: t } = this.bounds();
			s.setAttribute("aria-valuemin", Math.round(n)), s.setAttribute("aria-valuemax", Math.floor(t)), s.setAttribute("aria-valuenow", Math.round(e)), s.setAttribute("aria-valuetext", l(s, "value-text", "{count} pixels", { count: Math.round(e) }));
		},
		set(e) {
			let { upper: r } = this.bounds(), i = `${Math.round(Math.max(n, Math.min(r, e)))}px`;
			c.style.getPropertyValue(t) !== i && (c.style.setProperty(t, i), this.schedule());
		},
		start(e) {
			e.button === 0 && v(u) && v(d) && (e.preventDefault(), s.setAttribute("data-pointer", ""), s.focus({ preventScroll: !0 }), h = {
				id: e.pointerId,
				x: e.clientX,
				width: u.getBoundingClientRect().width,
				previous: c.style.getPropertyValue(t)
			}, s.setPointerCapture(e.pointerId), s.setAttribute("data-resizing", ""), c.setAttribute("data-resizing", ""));
		},
		move(e) {
			if (!h || e.pointerId !== h.id) return;
			let t = (E(c) ? -1 : 1) * (o === "start" ? -1 : 1);
			this.set(h.width + (e.clientX - h.x) * t);
		},
		end(e = !0) {
			if (!h) return;
			let { id: t, width: n } = h;
			h = void 0, s.removeAttribute("data-resizing"), c.removeAttribute("data-resizing"), s.hasPointerCapture(t) && s.releasePointerCapture(t), e && Math.abs(u.getBoundingClientRect().width - n) >= 1 && this.commit();
		},
		cancel() {
			h && (h.previous ? c.style.setProperty(t, h.previous) : c.style.removeProperty(t), this.end(!1), this.schedule());
		},
		commit(n = 0) {
			clearTimeout(_), _ = setTimeout(() => {
				v(u) && s.dispatchEvent(new CustomEvent("fruit-resize", {
					bubbles: !0,
					detail: {
						pane: e,
						variable: t,
						value: Math.round(u.getBoundingClientRect().width)
					}
				}));
			}, n);
		},
		key(e) {
			if (e.key !== "Escape" && this.forget(), e.key === "Escape" && h) {
				e.preventDefault(), e.stopPropagation(), this.cancel();
				return;
			}
			let { width: t, upper: r } = this.bounds(), i = (E(c) ? -1 : 1) * (o === "start" ? -1 : 1), a = e.shiftKey ? 32 : 8, s = {
				ArrowLeft: t - a * i,
				ArrowRight: t + a * i,
				Home: n,
				End: r
			};
			e.key in s && (e.preventDefault(), e.stopPropagation(), this.set(s[e.key]), this.commit(400));
		},
		forget() {
			s.removeAttribute("data-pointer");
		},
		reset() {
			c.style.removeProperty(t), this.schedule(), requestAnimationFrame(() => this.commit());
		},
		destroy() {
			clearTimeout(_), this.end(!1), f?.disconnect(), p?.disconnect(), cancelAnimationFrame(m);
			for (let [e, t] of Object.entries(g)) s.removeEventListener(e, t);
		}
	};
}
//#endregion
//#region src/js/history.js
function le({ threshold: e = 160 } = {}) {
	let t, n, r, i, a, o, s, c = !0, l = 0, u = !1, d = () => t.scrollHeight - t.scrollTop - t.clientHeight;
	return {
		awayFromLatest: !1,
		init() {
			t = this.$el, s = ({ mutated: e = !1 } = {}) => {
				u || (t.scrollTop !== l && !e && (c = d() < 24), c && (t.scrollTop = t.scrollHeight), l = t.scrollTop);
			}, a = () => {
				t.scrollTop !== l && (c = d() < 24, this.awayFromLatest = d() > e, l = t.scrollTop);
			}, o = () => this.jumpToLatest({ smooth: !1 }), r = new ResizeObserver(() => s()), r.observe(t);
			for (let e of t.children) r.observe(e);
			i = new MutationObserver((e) => {
				for (let n of e) if (n.target === t) for (let e of n.addedNodes) e.nodeType === 1 && r.observe(e);
				s({ mutated: !0 });
			}), i.observe(t, {
				childList: !0,
				subtree: !0
			}), t.addEventListener("scroll", a, { passive: !0 }), n = t.parentElement?.closest(".f-pane") ?? t.parentElement, n?.addEventListener("submit", o), s();
		},
		async preservePosition(n) {
			let r = t.getBoundingClientRect(), i = [...t.querySelectorAll("[data-fruit-history-anchor]")].find((e) => e.getBoundingClientRect().bottom > r.top), a = i?.getAttribute("data-fruit-history-anchor"), o = i?.getBoundingClientRect().top - r.top;
			c = !1, u = !0;
			try {
				return await n();
			} finally {
				if (await new Promise((e) => requestAnimationFrame(e)), a != null) {
					let e = [...t.querySelectorAll("[data-fruit-history-anchor]")].find((e) => e.getAttribute("data-fruit-history-anchor") === a);
					e && (t.scrollTop += e.getBoundingClientRect().top - r.top - o);
				}
				u = !1, l = t.scrollTop, this.awayFromLatest = d() > e;
			}
		},
		requestLatest() {
			t.dispatchEvent(new CustomEvent("fruit-history-latest", {
				bubbles: !0,
				cancelable: !0
			})) && this.jumpToLatest({ focus: !0 });
		},
		jumpToLatest({ focus: e = !1, smooth: n = !0 } = {}) {
			c = !0, this.awayFromLatest = !1;
			let r = n && !matchMedia("(prefers-reduced-motion: reduce)").matches;
			t.scrollTo({
				top: t.scrollHeight,
				behavior: r ? "smooth" : "instant"
			}), l = t.scrollTop, e && ([...t.querySelectorAll("[tabindex=\"-1\"]")].at(-1) ?? t).focus({ preventScroll: !0 });
		},
		destroy() {
			r?.disconnect(), i?.disconnect(), t?.removeEventListener("scroll", a), n?.removeEventListener("submit", o);
		}
	};
}
//#endregion
//#region src/js/more.js
function ue(e) {
	let t = e.getBoundingClientRect().top - e.scrollTop, n = e.ownerDocument.createTreeWalker(e, NodeFilter.SHOW_TEXT), r = e.ownerDocument.createRange(), i = [];
	for (; n.nextNode();) {
		let a = n.currentNode.parentElement.closest("h1, h2, h3, h4, h5, h6");
		if (!(a && e.contains(a))) {
			r.selectNodeContents(n.currentNode);
			for (let e of r.getClientRects()) e.width && e.height && i.push({
				top: e.top - t,
				bottom: e.bottom - t
			});
		}
	}
	i.sort((e, t) => e.top - t.top);
	let a = [];
	for (let e of i) {
		let t = a.at(-1);
		t && e.top < t.bottom - 1 ? t.bottom = Math.max(t.bottom, e.bottom) : a.push(e);
	}
	return a;
}
function de() {
	let e, t, n;
	return {
		overflowing: !1,
		showingAll: !1,
		height: 0,
		init() {
			let r = this.$el, i = r.querySelector(":scope > .f-more__content");
			if (!i) return;
			let a = () => {
				let e = getComputedStyle(i), t = parseFloat(e.lineHeight) || parseFloat(e.fontSize) * 1.2, n = parseFloat(getComputedStyle(r).getPropertyValue("--f-more-shown")) || 4, a = ue(i);
				this.height = Math.ceil(a[n - 1]?.bottom ?? n * t), this.overflowing = a.length > n + 2 || i.scrollHeight - this.height > 4 * t;
			}, o = () => {
				cancelAnimationFrame(n), n = requestAnimationFrame(a);
			};
			e = new ResizeObserver(o), e.observe(i), t = new MutationObserver(o), t.observe(i, {
				childList: !0,
				subtree: !0,
				characterData: !0
			}), i.addEventListener("focusin", (e) => {
				this.overflowing && !this.showingAll && e.target.getBoundingClientRect().bottom + i.scrollTop > i.getBoundingClientRect().bottom && (this.showingAll = !0, i.scrollTop = 0);
			}), a();
		},
		toggle() {
			this.showingAll = !this.showingAll, this.showingAll || this.$nextTick(() => this.$el.querySelector(":scope > .f-more__toggle")?.scrollIntoView({ block: "nearest" }));
		},
		destroy() {
			cancelAnimationFrame(n), e?.disconnect(), t?.disconnect();
		}
	};
}
//#endregion
//#region src/js/drilldown.js
var k = (e) => !!(e?.isConnected && e.getClientRects().length), A = "a:is(.f-form-row--link, .f-sidebar__item, .f-item-row)", j = `${A}[aria-current]:not([aria-current="false"])`, M = (e) => [...e.querySelectorAll(j)].map((e) => e.getAttribute("href")), N = (e) => [...e.querySelectorAll(".f-drilldown__column")].map((e) => `${e.getAttribute("aria-labelledby")} ${e.classList.contains("f-drilldown__column--optional")}`), P = (e) => {
	for (let t of e.querySelectorAll(".f-drilldown__column")) {
		let e = t.querySelector(j), n = e?.closest(".f-pane__scroll, .f-pane--scroll");
		if (!n || !t.contains(n) || !k(e)) continue;
		let r = n.getBoundingClientRect(), i = e.getBoundingClientRect();
		i.top >= r.top && i.bottom <= r.bottom || (n.scrollTop += i.top + i.height / 2 - (r.top + r.height / 2));
	}
};
function fe() {
	let e, t;
	return {
		init() {
			let n = this.$el, r = M(n), i = JSON.stringify([r, N(n)]), a = n.getAttribute("aria-busy") === "true", o = () => {
				t = null;
				let e = a;
				a &&= n.getAttribute("aria-busy") === "true";
				let o = r;
				r = M(n);
				let s = JSON.stringify([r, N(n)]);
				if (s === i || (i = s, P(n), e)) return;
				let c = document.activeElement;
				if (c && c !== document.body && (!n.contains(c) || k(c))) return;
				let l = r.length < o.length && r.every((e, t) => e === o[t]), u = [...n.querySelectorAll(`.f-drilldown__column ${A}[href]`)].filter((e) => k(e) && !e.closest(".f-drilldown__header")).filter((e) => o.includes(e.getAttribute("href"))).at(-1), d = [...n.querySelectorAll(".f-drilldown__title")].filter(k).at(-1);
				(l ? u ?? d : d ?? u)?.focus({ preventScroll: !0 });
			};
			requestAnimationFrame(() => P(n)), e = new MutationObserver(() => {
				t ??= requestAnimationFrame(o);
			}), e.observe(n, {
				subtree: !0,
				childList: !0,
				attributes: !0,
				attributeFilter: ["aria-current", "class"]
			});
		},
		destroy() {
			e?.disconnect(), cancelAnimationFrame(t);
		}
	};
}
//#endregion
//#region src/js/suggestions.js
function F(e, t, { query: n, pick: r, filter: i = !0, exclude: a = () => !1, anchor: o = t, messages: s = {
	label: "label",
	count: "count-message"
} }) {
	let c = new AbortController(), u = (e, t, n, r = {}) => e.addEventListener(t, n, {
		...r,
		signal: c.signal
	}), d = document.createElement("ul");
	d.id = m("fruit-suggestions"), d.className = "f-autocomplete__options", d.setAttribute("role", "listbox"), d.setAttribute("aria-label", l(e, s.label, "Suggestions")), d.hidden = !0;
	let f = document.createElement("span");
	f.className = "f-sr-only", f.setAttribute("role", "status"), (e.querySelector("[data-fruit-ui]") ?? e).append(d, f);
	let p = D(d, o, { stretch: o.tagName !== "TEXTAREA" }), h = -1, g = [], _ = () => [...e.querySelector("datalist")?.options ?? []].filter((e) => !e.disabled && !a(e)), v = (e) => e.label || e.value, y = () => {
		h = -1, g = [], d.hidden = !0, p.hide(), t.removeAttribute("aria-activedescendant");
	}, b = (e) => {
		h = e, [...d.children].forEach((e, t) => e.setAttribute("aria-selected", String(t === h)));
		let n = d.children[h];
		n ? (t.setAttribute("aria-activedescendant", n.id), n.scrollIntoView({ block: "nearest" })) : t.removeAttribute("aria-activedescendant");
	}, x = (e) => {
		let t = g[e];
		y(), t && r(t);
	}, S = () => {
		let r = n();
		if (r === null || t.disabled || t.readOnly) return y();
		let a = r.toLocaleLowerCase(), o = (e) => `${v(e)} ${e.value}`.toLocaleLowerCase().split(/[\s@:/#._-]+/);
		if (g = i ? _().filter((e) => e.value.toLocaleLowerCase().startsWith(a) || o(e).some((e) => e.startsWith(a))).sort((e, t) => Number(!v(e).toLocaleLowerCase().startsWith(a)) - Number(!v(t).toLocaleLowerCase().startsWith(a))).slice(0, 8) : _(), !g.length) return f.textContent = l(e, "no-suggestions", "No suggestions"), y();
		d.replaceChildren(...g.map((e, t) => {
			let n = document.createElement("li");
			if (n.id = `${d.id}-${t}`, n.className = "f-autocomplete__option", n.setAttribute("role", "option"), n.textContent = v(e), e.label && e.label !== e.value) {
				let t = document.createElement("span");
				t.className = "f-autocomplete__detail", t.textContent = e.value, n.append(t);
			}
			return n.addEventListener("pointerdown", (e) => e.preventDefault()), n.addEventListener("click", () => x(t)), n;
		})), d.hidden = !1, p.show(), f.textContent = l(e, s.count, "{count} suggestions", { count: g.length }), b(0);
	}, C = () => {
		t.setAttribute("aria-autocomplete", "list"), t.setAttribute("aria-haspopup", "listbox"), t.setAttribute("aria-controls", d.id);
	};
	C();
	let w = new MutationObserver((e) => {
		(t.getAttribute("aria-controls") !== d.id || !t.hasAttribute("aria-haspopup")) && C(), e.some((e) => (e.target.nodeType === Node.ELEMENT_NODE ? e.target : e.target.parentElement)?.closest("datalist") || [...e.addedNodes, ...e.removedNodes].some((e) => e.nodeName === "DATALIST")) && document.activeElement === t && S();
	});
	return w.observe(t, {
		attributes: !0,
		attributeFilter: [
			"aria-autocomplete",
			"aria-haspopup",
			"aria-controls"
		]
	}), w.observe(e, {
		childList: !0,
		subtree: !0,
		characterData: !0,
		attributes: !0
	}), u(t, "input", (e) => {
		e.isComposing || S();
	}), u(t, "keydown", (e) => {
		e.isComposing || d.hidden || (e.key === "ArrowDown" || e.key === "ArrowUp" ? (e.preventDefault(), b((h + (e.key === "ArrowDown" ? 1 : -1) + g.length) % g.length)) : e.key === "Enter" || e.key === "Tab" ? (e.preventDefault(), e.stopImmediatePropagation(), x(h)) : e.key === "Escape" && (e.preventDefault(), e.stopImmediatePropagation(), y()));
	}, { capture: !0 }), u(t, "blur", y), u(t, "click", () => {
		d.hidden || S();
	}), {
		hide: y,
		destroy() {
			w.disconnect(), c.abort(), p.destroy(), d.remove(), f.remove();
			for (let e of [
				"aria-autocomplete",
				"aria-haspopup",
				"aria-controls",
				"aria-activedescendant"
			]) t.removeAttribute(e);
		}
	};
}
//#endregion
//#region src/js/autocomplete.js
function pe() {
	let e, t, n, r = () => e.dataset.fruitTrigger || "", i = () => {
		let e = t.selectionStart ?? t.value.length, n = t.value.slice(0, e), i = n.search(/[^\s,]*$/), a = n.slice(i), o = r();
		return o ? a.startsWith(o) ? {
			start: i,
			end: e,
			query: a.slice(o.length)
		} : null : a ? {
			start: i,
			end: e,
			query: a
		} : null;
	};
	return {
		init() {
			if (e = this.$el, t = e.querySelector("input:not([type=\"hidden\"]), textarea"), !t) return;
			let a = null;
			n = F(e, t, {
				query() {
					return a = i(), a && a.query;
				},
				pick(e) {
					let { start: i, end: o } = a, s = t.value, c = `${e.value}${r() ? " " : ""}`;
					g(t, s.slice(0, i) + c + s.slice(o));
					let l = i + c.length;
					t.setSelectionRange?.(l, l), t.focus(), n.hide();
				}
			});
		},
		destroy() {
			n?.destroy();
		}
	};
}
//#endregion
//#region src/js/command-palette.js
function me() {
	let e, t, n, r, i, a, o = -1, s = () => [...n.querySelectorAll("[role=\"option\"]")].filter((e) => !e.hidden && !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true"), c = (e) => {
		let r = s();
		o = r.length ? (e + r.length) % r.length : -1;
		for (let e of n.querySelectorAll("[role=\"option\"]")) e.setAttribute("aria-selected", "false");
		let i = r[o];
		if (!i) return t.removeAttribute("aria-activedescendant");
		h(i, "fruit-command"), i.setAttribute("aria-selected", "true"), t.setAttribute("aria-activedescendant", i.id), i.scrollIntoView({ block: "nearest" });
	}, l = () => {
		let e = t.value.trim().toLocaleLowerCase();
		for (let t of n.querySelectorAll("[role=\"option\"]")) t.hidden = !!e && !t.textContent.toLocaleLowerCase().includes(e);
		for (let e of n.querySelectorAll("[role=\"group\"]")) e.hidden = !e.querySelector("[role=\"option\"]:not([hidden])");
		r.hidden = s().length > 0, c(0);
	}, u = (t) => {
		t && (e.close(), t.click());
	};
	return {
		init() {
			if (e = this.$el, t = e.querySelector("[role=\"combobox\"]"), n = e.querySelector("[role=\"listbox\"]"), r = e.querySelector(".f-command-palette__empty"), !t || !n || !r) return;
			i = new AbortController();
			let d = (e, t, n) => e.addEventListener(t, n, { signal: i.signal });
			d(t, "input", l), d(t, "keydown", (e) => {
				e.isComposing || (e.key === "ArrowDown" || e.key === "ArrowUp" ? (e.preventDefault(), c(o + (e.key === "ArrowDown" ? 1 : -1))) : e.key === "Enter" && (e.preventDefault(), u(s()[o])));
			}), d(n, "pointermove", (e) => {
				let t = e.target.closest("[role=\"option\"]");
				t && !t.hidden && c(s().indexOf(t));
			}), d(e, "mousedown", (e) => {
				e.target !== t && e.preventDefault();
			}), d(n, "click", (t) => {
				t.target.closest("[role=\"option\"]") && e.open && e.close();
			}), a = new MutationObserver(() => {
				e.open && (t.value = "", l(), t.focus());
			}), a.observe(e, {
				attributes: !0,
				attributeFilter: ["open"]
			});
			let f = e.dataset.fruitShortcut?.toLocaleLowerCase();
			f && d(document, "keydown", (t) => {
				(t.metaKey || t.ctrlKey) && !t.altKey && t.key.toLocaleLowerCase() === f && (t.preventDefault(), e.open ? e.close() : e.showModal());
			}), l();
		},
		destroy() {
			a?.disconnect(), i?.abort();
		}
	};
}
//#endregion
//#region src/js/dropzone.js
var he = (e, t) => {
	let n = (e.accept || "").split(",").map((e) => e.trim().toLowerCase()).filter(Boolean);
	if (!n.length) return !0;
	let r = t.name.toLowerCase(), i = (t.type || "").toLowerCase();
	return n.some((e) => e.startsWith(".") ? r.endsWith(e) : e.endsWith("/*") ? i.startsWith(e.slice(0, -1)) : i === e);
};
function ge() {
	let e;
	return {
		init() {
			let t = this.$el, n = t.querySelector("input[type=\"file\"]");
			if (!n) return;
			e = new AbortController();
			let r = (n, r) => t.addEventListener(n, r, { signal: e.signal }), i = 0, a = (e) => [...e.dataTransfer?.types ?? []].includes("Files");
			r("dragenter", (e) => {
				a(e) && !n.disabled && (e.preventDefault(), i += 1, t.setAttribute("data-dragging", ""));
			}), r("dragover", (e) => {
				a(e) && !n.disabled && (e.preventDefault(), e.dataTransfer.dropEffect = "copy");
			}), r("dragleave", () => {
				i = Math.max(0, i - 1), i || t.removeAttribute("data-dragging");
			}), r("drop", (e) => {
				if (!a(e) || n.disabled) return;
				e.preventDefault(), i = 0, t.removeAttribute("data-dragging");
				let r = [...e.dataTransfer.files].filter((e) => he(n, e));
				if (!r.length) return;
				let o = new DataTransfer();
				for (let e of n.multiple ? r : r.slice(0, 1)) o.items.add(e);
				n.files = o.files, n.dispatchEvent(new Event("input", { bubbles: !0 })), n.dispatchEvent(new Event("change", { bubbles: !0 }));
			});
		},
		destroy() {
			e?.abort();
		}
	};
}
//#endregion
//#region src/js/pickers.js
var I = (e) => String(e).padStart(2, "0"), L = (e) => `${String(e.getFullYear()).padStart(4, "0")}-${I(e.getMonth() + 1)}-${I(e.getDate())}`, R = (e) => {
	let t = /^(\d{4,})-(\d{2})-(\d{2})/.exec(e || "");
	return t ? new Date(Number(t[1]), Number(t[2]) - 1, Number(t[3])) : null;
}, z = (e, t) => new Date(e.getFullYear(), e.getMonth(), e.getDate() + t), B = (e, t) => {
	let n = new Date(e.getFullYear(), e.getMonth() + t, 1), r = new Date(n.getFullYear(), n.getMonth() + 1, 0).getDate();
	return n.setDate(Math.min(e.getDate(), r)), n;
}, V = (e, t) => !!(e && t) && L(e) === L(t), H = (e) => e.closest("[lang]")?.lang || navigator.language || "en";
function U(e) {
	try {
		let t = new Intl.Locale(e), n = t.getWeekInfo?.() ?? t.weekInfo;
		if (n?.firstDay) return n.firstDay % 7;
	} catch {}
	return +!/^en(-US|-CA)?$/i.test(e);
}
function W(e, t, n, { onOpen: r, onFocus: i }) {
	let a = D(n, t, { start: !0 }), o = new AbortController(), s = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), c = () => !n.hidden, l = () => {
		t.setAttribute("aria-haspopup", "dialog"), t.setAttribute("aria-controls", n.id);
	}, u = (e) => {
		c() && (a.hide(), n.hidden = !0, l(), e && t.focus());
	}, d = (e) => {
		t.disabled || t.readOnly || (n.hidden = !1, r(), a.show(), l(), e && i());
	};
	l();
	let f = new MutationObserver(() => {
		(t.getAttribute("aria-controls") !== n.id || !t.hasAttribute("aria-haspopup")) && l();
	});
	return f.observe(t, {
		attributes: !0,
		attributeFilter: ["aria-haspopup", "aria-controls"]
	}), s(document, "pointerdown", (t) => {
		c() && !e.contains(t.target) && !n.contains(t.target) && u(!1);
	}), s(e, "focusout", (t) => {
		c() && t.relatedTarget && !e.contains(t.relatedTarget) && !n.contains(t.relatedTarget) && u(!1);
	}), s(n, "keydown", (e) => {
		e.key === "Escape" && (e.preventDefault(), e.stopPropagation(), u(!0));
	}), {
		listen: s,
		open: d,
		close: u,
		isOpen: c,
		destroy() {
			f.disconnect(), o.abort(), a.destroy();
		}
	};
}
function _e() {
	let e, t, n, r, i, a, o = /* @__PURE__ */ new Date(), s = /* @__PURE__ */ new Date(), c = () => R(t.value), u = () => [R(t.min), R(t.max)], d = (e) => {
		let [t, n] = u();
		return !!(t && e < t || n && e > n);
	}, f = (e) => {
		let [t, n] = u();
		return t && e < t ? t : n && e > n ? n : e;
	}, p = () => {
		let e = H(t);
		r.textContent = new Intl.DateTimeFormat(e, {
			month: "long",
			year: "numeric"
		}).format(o);
		let n = z(o, -((o.getDay() - U(e) + 7) % 7)), a = new Intl.DateTimeFormat(e, { weekday: "narrow" }), l = new Intl.DateTimeFormat(e, { weekday: "long" }), u = new Intl.DateTimeFormat(e, { dateStyle: "full" }), f = document.createElement("tr");
		for (let e = 0; e < 7; e++) {
			let t = z(n, e), r = document.createElement("th");
			r.scope = "col", r.abbr = l.format(t), r.textContent = a.format(t), f.append(r);
		}
		let p = [];
		for (let e = 0; e < 6; e++) {
			let t = document.createElement("tr");
			for (let r = 0; r < 7; r++) {
				let i = z(n, e * 7 + r), a = document.createElement("td");
				a.setAttribute("aria-selected", String(V(i, c())));
				let l = document.createElement("button");
				l.type = "button", l.className = "f-calendar__day", l.tabIndex = V(i, s) ? 0 : -1, l.textContent = String(i.getDate()), l.dataset.date = L(i), l.setAttribute("aria-label", u.format(i)), i.getMonth() !== o.getMonth() && (l.dataset.outside = ""), V(i, /* @__PURE__ */ new Date()) && l.setAttribute("aria-current", "date"), d(i) && l.setAttribute("aria-disabled", "true"), a.append(l), t.append(a);
			}
			p.push(t);
		}
		i.tHead.replaceChildren(f), i.tBodies[0].replaceChildren(...p);
	}, h = (e, t = !0) => {
		s = e, o = new Date(e.getFullYear(), e.getMonth(), 1), p(), t && i.querySelector(`[data-date="${L(e)}"]`)?.focus();
	}, _ = (e) => {
		if (d(e)) return;
		let n = L(e);
		if (t.type === "datetime-local") {
			let e = /* @__PURE__ */ new Date();
			n += `T${t.value.split("T")[1] || `${I(e.getHours())}:${I(e.getMinutes())}`}`;
		}
		g(t, n), a.close(!0);
	}, v = (e, n) => {
		let r = E(t) ? -1 : 1;
		return {
			ArrowLeft: () => z(n, -r),
			ArrowRight: () => z(n, r),
			ArrowUp: () => z(n, -7),
			ArrowDown: () => z(n, 7),
			Home: () => z(n, -((n.getDay() - U(H(t)) + 7) % 7)),
			End: () => z(n, 6 - (n.getDay() - U(H(t)) + 7) % 7),
			PageUp: () => B(n, e.shiftKey ? -12 : -1),
			PageDown: () => B(n, e.shiftKey ? 12 : 1)
		}[e.key]?.();
	};
	return {
		init() {
			if (e = this.$el, t = e.querySelector("input[type=\"date\"], input[type=\"datetime-local\"]"), !t) return;
			n = document.createElement("div"), n.id = m("fruit-calendar"), n.className = "f-calendar", n.setAttribute("role", "dialog"), n.setAttribute("aria-label", l(e, "label", "Choose Date")), n.hidden = !0;
			let u = document.createElement("div");
			u.className = "f-calendar__header", r = document.createElement("div"), r.className = "f-calendar__title", r.id = `${n.id}-title`, r.setAttribute("aria-live", "polite");
			let d = (t, n, r) => {
				let i = document.createElement("button");
				return i.type = "button", i.className = "f-calendar__nav", i.dataset.direction = t, i.setAttribute("aria-label", l(e, n, r)), i.addEventListener("click", () => {
					s = f(B(s, t === "next" ? 1 : -1)), o = new Date(s.getFullYear(), s.getMonth(), 1), p();
				}), i;
			};
			u.append(r, d("previous", "previous-label", "Previous Month"), d("next", "next-label", "Next Month")), i = document.createElement("table"), i.className = "f-calendar__grid", i.setAttribute("role", "grid"), i.setAttribute("aria-labelledby", r.id), i.append(document.createElement("thead"), document.createElement("tbody")), n.append(u, i), (e.querySelector("[data-fruit-ui]") ?? e).append(n), a = W(e, t, n, {
				onOpen: () => h(f(c() ?? /* @__PURE__ */ new Date()), !1),
				onFocus: () => i.querySelector(".f-calendar__day[tabindex=\"0\"]")?.focus()
			}), e.setAttribute("data-ready", ""), a.listen(t, "click", (e) => {
				e.preventDefault(), a.isOpen() || a.open(!1);
			}), a.listen(t, "keydown", (e) => {
				e.altKey && ["ArrowDown", "ArrowUp"].includes(e.key) ? (e.preventDefault(), e.key === "ArrowUp" ? a.close(!0) : a.isOpen() ? i.querySelector(".f-calendar__day[tabindex=\"0\"]")?.focus() : a.open(!0)) : e.key === "Escape" && a.isOpen() && (e.preventDefault(), e.stopPropagation(), a.close(!1));
			}), a.listen(t, "input", () => {
				let e = c();
				a.isOpen() && e && h(e, !1);
			}), a.listen(i, "click", (e) => {
				let t = e.target.closest(".f-calendar__day");
				t && _(R(t.dataset.date));
			}), a.listen(i, "keydown", (e) => {
				let t = e.target.closest(".f-calendar__day");
				if (!t) return;
				let n = v(e, R(t.dataset.date));
				n && (e.preventDefault(), h(n));
			});
		},
		destroy() {
			a?.destroy(), n?.remove(), e?.removeAttribute("data-ready");
		}
	};
}
var ve = [
	["Red", "#ff3b30"],
	["Orange", "#ff9500"],
	["Yellow", "#ffcc00"],
	["Green", "#34c759"],
	["Mint", "#00c7be"],
	["Teal", "#30b0c7"],
	["Cyan", "#32ade6"],
	["Blue", "#007aff"],
	["Indigo", "#5856d6"],
	["Purple", "#af52de"],
	["Pink", "#ff2d55"],
	["Brown", "#a2845e"],
	["Gray", "#8e8e93"]
], G = 7, ye = (e) => [
	1,
	3,
	5
].map((t) => parseInt(e.slice(t, t + 2), 16) / 255);
function be(e) {
	let [t, n, r] = ye(e), i = Math.max(t, n, r), a = i - Math.min(t, n, r), o = 0;
	return a && (o = i === t ? (n - r) / a % 6 : i === n ? (r - t) / a + 2 : (t - n) / a + 4), [
		(o * 60 + 360) % 360,
		i ? a / i : 0,
		i
	];
}
function K(e, t, n) {
	let r = (r) => {
		let i = (r + e / 60) % 6;
		return n - n * t * Math.max(0, Math.min(i, 4 - i, 1));
	};
	return `#${[
		r(5),
		r(3),
		r(1)
	].map((e) => Math.round(e * 255).toString(16).padStart(2, "0")).join("")}`;
}
function xe() {
	let e, t, n, r, i, a, o, s, c, u, d, f = [
		0,
		0,
		0
	], p = () => {
		let e = [...t.list?.options ?? []].filter((e) => /^#[0-9a-f]{6}$/i.test(e.value)).map((e) => [e.label || e.value, e.value.toLowerCase()]);
		return e.length ? e : ve;
	}, h = () => [...r.querySelectorAll("[role=\"option\"]")], _ = () => {
		let e = t.value.toLowerCase();
		r.replaceChildren(...p().map(([t, n]) => {
			let r = document.createElement("div");
			r.className = "f-swatch", r.setAttribute("role", "option"), r.tabIndex = -1, r.title = t, r.dataset.value = n, r.style.setProperty("--f-swatch-color", n), r.setAttribute("aria-selected", String(n === e));
			let i = document.createElement("span");
			return i.className = "f-sr-only", i.textContent = t, r.append(i), r;
		}));
	}, v = () => {
		let [n, r, i] = f;
		a.style.setProperty("--f-picker-hue", K(n, 1, 1)), s.style.left = `${r * 100}%`, s.style.top = `${(1 - i) * 100}%`;
		let d = (e) => Math.round(e * 100);
		o.setAttribute("aria-valuenow", String(d(r))), o.setAttribute("aria-valuetext", l(e, "area-text", "Saturation {saturation}%, brightness {brightness}%", {
			saturation: d(r),
			brightness: d(i)
		})), c.value = String(Math.round(n)), document.activeElement !== u && (u.value = t.value);
	}, y = () => {
		let [e, n, r] = be(t.value);
		f = [
			n && r ? e : f[0],
			n,
			r
		], v();
	}, b = (e, n) => {
		f = e, g(t, K(...f), { commit: n }), v();
	}, x = (e) => {
		g(t, e.dataset.value), d.close(!0);
	}, S = (e, t, n = {}) => {
		let r = document.createElement(e);
		r.className = t;
		for (let [e, t] of Object.entries(n)) r.setAttribute(e, t);
		return r;
	};
	return {
		init() {
			if (e = this.$el, t = e.querySelector("input[type=\"color\"]"), !t) return;
			n = S("div", "f-color-palette", {
				id: m("fruit-colors"),
				role: "dialog",
				"aria-label": l(e, "label", "Choose Color")
			}), n.hidden = !0, r = S("div", "f-color-palette__swatches", {
				role: "listbox",
				"aria-label": l(e, "colors-label", "Colors")
			}), r.style.setProperty("--f-swatch-columns", String(G)), i = S("button", "f-button f-button--ghost f-button--small f-color-palette__other", {
				type: "button",
				"aria-expanded": "false"
			}), i.textContent = l(e, "other-label", "Other…"), a = S("div", "f-color-editor"), a.hidden = !0, a.style.setProperty("--f-picker-black", "#000"), a.style.setProperty("--f-picker-white", "#fff"), a.style.setProperty("--f-picker-spectrum", "linear-gradient(90deg, #f00, #ff0, #0f0, #0ff, #00f, #f0f, #f00)"), o = S("div", "f-color-editor__area", {
				role: "slider",
				tabindex: "0",
				"aria-label": l(e, "area-label", "Saturation and brightness"),
				"aria-valuemin": "0",
				"aria-valuemax": "100"
			}), s = S("span", "f-color-editor__thumb", { "aria-hidden": "true" }), o.append(s), c = S("input", "f-range f-color-editor__hue", {
				type: "range",
				min: "0",
				max: "359",
				"aria-label": l(e, "hue-label", "Hue")
			});
			let p = S("label", "f-color-editor__hex"), v = S("span", "f-label");
			v.textContent = l(e, "hex-label", "Hex"), u = S("input", "f-input", {
				type: "text",
				maxlength: "7",
				spellcheck: "false",
				autocomplete: "off"
			}), p.append(v, u), a.append(o, c, p), i.setAttribute("aria-controls", a.id = `${n.id}-editor`), n.append(r, i, a), _(), (e.querySelector("[data-fruit-ui]") ?? e).append(n), d = W(e, t, n, {
				onOpen: () => {
					_(), a.hidden = !0, i.hidden = !1, i.setAttribute("aria-expanded", "false");
				},
				onFocus: () => {
					let e = h();
					(e.find((e) => e.getAttribute("aria-selected") === "true") ?? e[0])?.focus();
				}
			}), e.setAttribute("data-ready", ""), d.listen(t, "click", (e) => {
				e.preventDefault(), d.isOpen() ? d.close(!1) : d.open(!0);
			}), d.listen(t, "input", () => {
				a.hidden || y();
			}), d.listen(r, "click", (e) => {
				let t = e.target.closest("[role=\"option\"]");
				t && x(t);
			}), d.listen(r, "keydown", (e) => {
				let n = h(), r = n.indexOf(document.activeElement);
				if (r < 0) return;
				let i = E(t) ? -1 : 1, a = {
					ArrowRight: r + i,
					ArrowLeft: r - i,
					ArrowDown: r + G,
					ArrowUp: r - G,
					Home: 0,
					End: n.length - 1
				};
				e.key in a ? (e.preventDefault(), n[Math.max(0, Math.min(n.length - 1, a[e.key]))].focus()) : (e.key === "Enter" || e.key === " ") && (e.preventDefault(), x(n[r]));
			}), d.listen(i, "click", () => {
				a.hidden = !1, i.hidden = !0, i.setAttribute("aria-expanded", "true"), y(), o.focus();
			});
			let C = (e, t) => {
				let n = o.getBoundingClientRect(), r = (e) => Math.max(0, Math.min(1, e));
				b([
					f[0],
					r((e.clientX - n.left) / n.width),
					1 - r((e.clientY - n.top) / n.height)
				], t);
			}, w = !1;
			d.listen(o, "pointerdown", (e) => {
				e.button === 0 && (e.preventDefault(), o.focus(), o.setPointerCapture(e.pointerId), w = !0, C(e, !1));
			}), d.listen(o, "pointermove", (e) => {
				w && C(e, !1);
			}), d.listen(o, "pointerup", (e) => {
				w && (w = !1, C(e, !0));
			}), d.listen(o, "keydown", (e) => {
				let t = e.shiftKey ? .1 : .01, n = {
					ArrowLeft: [-t, 0],
					ArrowRight: [t, 0],
					ArrowDown: [0, -t],
					ArrowUp: [0, t]
				}[e.key];
				if (!n) return;
				e.preventDefault();
				let r = (e) => Math.max(0, Math.min(1, e));
				b([
					f[0],
					r(f[1] + n[0]),
					r(f[2] + n[1])
				], !0);
			}), d.listen(c, "input", () => b([
				Number(c.value),
				f[1],
				f[2]
			], !1)), d.listen(c, "change", () => b([
				Number(c.value),
				f[1],
				f[2]
			], !0)), d.listen(u, "input", () => {
				let e = u.value.trim().toLowerCase(), n = /^#?[0-9a-f]{6}$/.test(e) ? `#${e.replace("#", "")}` : null;
				n && (g(t, n), y());
			}), d.listen(u, "blur", () => u.value = t.value), d.listen(u, "keydown", (e) => {
				e.key === "Enter" && (e.preventDefault(), d.close(!0));
			});
		},
		destroy() {
			d?.destroy(), n?.remove(), e?.removeAttribute("data-ready");
		}
	};
}
//#endregion
//#region src/js/editor-content.js
var Se = Symbol.for("fruitui.editor");
function Ce(e, t, { insert: n, set: r, toMarkdown: i, commit: a }) {
	let o = new AbortController(), s = (o) => {
		let { html: s, markdown: c, mode: l, target: u } = o.detail ?? {};
		if ((o.currentTarget !== window || u === t.id || u === t.name) && !(t.matches(":disabled") || t.readOnly)) {
			if (o.type === "fruit-editor-mode") {
				if (l !== "markdown" || e.dataset.fruitMode === "markdown") return;
				e.dataset.fruitMode = "markdown", i();
			} else {
				let e = (e) => e == null ? void 0 : String(e);
				(o.type === "fruit-editor-set" ? r : n)({
					html: e(s),
					markdown: e(c)
				});
			}
			a();
		}
	};
	for (let t of [
		"fruit-editor-insert",
		"fruit-editor-set",
		"fruit-editor-mode"
	]) e.addEventListener(t, s, { signal: o.signal }), window.addEventListener(t, s, { signal: o.signal });
	return () => o.abort();
}
function q(e) {
	let t = new DOMParser().parseFromString(`<body>${e}</body>`, "text/html").body;
	for (let e of t.querySelectorAll("br")) e.replaceWith("\n");
	for (let e of t.querySelectorAll("p, div, li, h1, h2, h3, h4, h5, h6, blockquote, pre")) e.append("\n\n");
	return t.textContent.replace(/\n{3,}/g, "\n\n").trim();
}
function we() {
	let e, t, n;
	return {
		init() {
			if (n = this.$el.querySelector("textarea[data-fruit-control]"), !n) return;
			t = (e) => {
				e.key !== "Enter" || e.shiftKey || e.isComposing || e.defaultPrevented || this.$el.dataset.fruitEnter === "submit" && n.form && (e.preventDefault(), n.form.requestSubmit());
			}, n.addEventListener("keydown", t);
			let r = ({ html: e, markdown: t }) => this.$el.dataset.fruitMode === "markdown" ? t ?? (e ? q(e) : "") : e ?? t ?? "";
			e = Ce(this.$el, n, {
				toMarkdown: () => g(n, n.value ? q(n.value) : "", { commit: !1 }),
				insert: (e) => {
					let t = r(e), i = n.selectionStart ?? n.value.length, a = n.selectionEnd ?? i;
					g(n, n.value.slice(0, i) + t + n.value.slice(a), { commit: !1 }), n.setSelectionRange?.(i + t.length, i + t.length);
				},
				set: (e) => g(n, r(e), { commit: !1 }),
				commit: () => n.dispatchEvent(new Event("change", { bubbles: !0 }))
			});
		},
		destroy() {
			e?.(), n?.removeEventListener("keydown", t);
		}
	};
}
//#endregion
//#region src/js/selection.js
function Te() {
	let e, t, n, r, i, a, o, s, c, u = [], d = -1, f = !1, p = () => t.selectedOptions[0]?.label || "", h = () => {
		f = !1, c.hide(), r.hidden = !0, n.setAttribute("aria-expanded", "false"), n.removeAttribute("aria-activedescendant");
	}, v = (e) => {
		d = e, [...r.children].forEach((e, t) => e.setAttribute("aria-selected", String(t === d))), r.children[d] ? (n.setAttribute("aria-activedescendant", r.children[d].id), r.children[d].scrollIntoView({ block: "nearest" })) : n.removeAttribute("aria-activedescendant");
	}, y = (i = "") => {
		if (n.disabled) return;
		let a = e.dataset.fruitSearch === "server";
		if (u = [...t.options].filter((e) => !e.matches(":disabled") && !e.hidden && (a || e.label.toLocaleLowerCase().includes(i.toLocaleLowerCase()))), r.replaceChildren(), u.forEach((e, t) => {
			let n = document.createElement("li");
			n.className = "f-combobox__option", n.id = `${r.id}-${t}`, n.setAttribute("role", "option"), n.textContent = e.label, n.addEventListener("pointerdown", (e) => e.preventDefault()), n.addEventListener("click", () => b(t)), r.append(n);
		}), !u.length) {
			let t = document.createElement("li");
			t.className = "f-combobox__empty", t.setAttribute("role", "presentation"), t.textContent = l(e, "no-matches", "No matches"), r.append(t);
		}
		f = !0, r.hidden = !1, n.setAttribute("aria-expanded", "true"), c.show();
		let o = u.findIndex((e) => e.selected);
		v(u.length ? Math.max(0, o) : -1);
	}, b = (e) => {
		u[e] && (g(t, u[e].value), n.value = p(), n.removeAttribute("aria-invalid"), h(), n.focus());
	};
	return {
		init() {
			e = this.$el, t = e.querySelector("select[data-fruit-control]"), !(!t || t.multiple || t.size > 1) && (n = document.createElement("input"), n.type = "text", n.className = "f-input", n.autocomplete = "off", n.setAttribute("role", "combobox"), n.setAttribute("aria-autocomplete", "list"), n.setAttribute("aria-expanded", "false"), r = document.createElement("ul"), r.id = m("fruit-options"), r.className = "f-combobox__options", r.setAttribute("role", "listbox"), r.hidden = !0, i = this.$el.querySelector("[data-fruit-ui]"), a = !i, i || (i = document.createElement("div"), i.setAttribute("data-fruit-ui", ""), this.$el.append(i)), n.setAttribute("aria-controls", r.id), i.append(n, r), t.hidden = !0, c = D(r, n, { stretch: !0 }), n.value = p(), n.addEventListener("input", (e) => {
				e.isComposing || t.dispatchEvent(new CustomEvent("fruit-suggest", {
					bubbles: !0,
					detail: { query: n.value.trim() }
				})), y(n.value);
			}), n.addEventListener("click", () => y()), n.addEventListener("blur", () => {
				h(), n.value = p();
			}), n.addEventListener("keydown", (e) => {
				e.isComposing || (["ArrowDown", "ArrowUp"].includes(e.key) ? (e.preventDefault(), f ? u.length && v((d + (e.key === "ArrowDown" ? 1 : -1) + u.length) % u.length) : (y(), v(e.key === "ArrowUp" ? u.length - 1 : 0))) : e.key === "Enter" && f && d >= 0 ? (e.preventDefault(), b(d)) : e.key === "Escape" && f ? (e.preventDefault(), e.stopPropagation(), h(), n.value = p()) : e.key === "Tab" && h());
			}), s = (e) => {
				this.$el.contains(e.target) || h();
			}, document.addEventListener("pointerdown", s), o = _(this, t, n, (e) => {
				f && ["value", "reset"].includes(e) && h(), ([
					"initial",
					"value",
					"reset"
				].includes(e) || !f) && (n.value = p()), f && e === "options" && y(n.value);
				for (let e of ["aria-label", "aria-labelledby"]) n.hasAttribute(e) ? r.setAttribute(e, n.getAttribute(e)) : r.removeAttribute(e);
				n.disabled && h();
			}));
		},
		destroy() {
			o?.(), c?.destroy(), document.removeEventListener("pointerdown", s), n?.remove(), r?.remove(), a && i?.remove(), t && (t.hidden = !1);
		}
	};
}
function J() {
	let e, t, n, r, i, a, o, s, c, u, d, f, p, m = [], h = () => {
		f && (t.hasAttribute("name") && (d = t.name.replace(/\[\]$/, ""), t.removeAttribute("name")), f.replaceChildren(...m.map((e) => {
			let n = document.createElement("input");
			return n.type = "hidden", n.name = `${d}[]`, n.value = e, n.disabled = t.matches(":disabled"), t.hasAttribute("form") && n.setAttribute("form", t.getAttribute("form")), n;
		})));
	}, v = () => t.value.split(/\r?\n/).map((e) => e.trim()).filter(Boolean), y = (e) => {
		i.textContent = e;
	}, b = (e) => {
		if (!e) return r.focus();
		(e.querySelector("button") || e).focus(), e.contains(document.activeElement) && document.getSelection()?.selectAllChildren(e.firstChild);
	}, x = (n) => {
		let i = m[n];
		g(t, m.filter((e, t) => t !== n).join("\n")), y(l(e, "removed-message", "Removed {value}", { value: i })), r.focus();
	}, S = () => {
		let t = !r.disabled && !r.readOnly, i = JSON.stringify([
			v(),
			t,
			r.disabled
		]);
		if (i === p) return h();
		p = i, m = v();
		let a = n.querySelector(".f-chip:focus-within")?.firstChild.textContent;
		n.querySelectorAll(".f-chip").forEach((e) => e.remove());
		for (let [i, a] of m.entries()) {
			let o = document.createElement("span");
			o.className = "f-chip";
			let s = document.createElement("span");
			if (s.textContent = a, o.append(s), t) {
				let t = document.createElement("button");
				t.type = "button", t.className = "f-chip__remove", t.innerHTML = "<svg class=\"f-icon\" viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path d=\"M18 6 6 18\"/><path d=\"m6 6 12 12\"/></svg>", t.setAttribute("aria-label", l(e, "remove-label", "Remove {value}", { value: a })), t.addEventListener("click", () => x(i)), o.append(t);
			} else r.disabled || (o.tabIndex = -1);
			o.addEventListener("pointerdown", (e) => e.preventDefault()), o.addEventListener("click", (e) => {
				e.target.closest("button") || b(o);
			}), o.addEventListener("keydown", (e) => {
				let a = [...n.querySelectorAll(".f-chip")];
				e.key === "ArrowLeft" || e.key === "ArrowRight" ? (e.preventDefault(), b(a[i + (e.key === "ArrowLeft" === E(n) ? 1 : -1)])) : e.key === "Escape" ? (e.preventDefault(), r.focus()) : (e.key === "Backspace" || e.key === "Delete") && t ? (e.preventDefault(), x(i)) : (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "c" ? document.getSelection()?.isCollapsed && b(o) : (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "x" && t ? (e.preventDefault(), b(o), document.execCommand("copy") && x(i)) : e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && t && r.focus();
			}), o.addEventListener("copy", (e) => {
				e.clipboardData && (e.preventDefault(), e.clipboardData.setData("text/plain", a));
			}), o.addEventListener("focusout", (e) => {
				let t = document.getSelection();
				!o.contains(e.relatedTarget) && t?.anchorNode && o.contains(t.anchorNode) && t.removeAllRanges();
			}), n.insertBefore(o, r);
		}
		a !== void 0 && b([...n.querySelectorAll(".f-chip")].find((e) => e.firstChild.textContent === a)), h();
	}, C = (n) => {
		if (r.disabled || r.readOnly) return !1;
		let i = [...m];
		for (let a of n.split(/[,\n]/).map((e) => e.trim()).filter(Boolean)) {
			let n = {
				value: a,
				error: l(e, "invalid-message", "Check this value before adding it.")
			};
			if (!t.dispatchEvent(new CustomEvent("fruit-token-add", {
				bubbles: !0,
				cancelable: !0,
				detail: n
			}))) return r.setCustomValidity(n.error), r.setAttribute("aria-invalid", "true"), y(n.error), !1;
			let o = String(n.value).trim();
			o && !i.includes(o) && i.push(o);
		}
		if (t.maxLength >= 0 && i.join("\n").length > t.maxLength) {
			let n = l(e, "length-message", "Use at most {count} characters.", { count: t.maxLength });
			return r.setCustomValidity(n), r.setAttribute("aria-invalid", "true"), y(n), !1;
		}
		return g(t, i.join("\n")), r.value = "", r.setCustomValidity(""), r.removeAttribute("aria-invalid"), y(l(e, "count-message", "{count} items", { count: i.length })), !0;
	};
	return {
		init() {
			e = this.$el, t = e.querySelector("textarea[data-fruit-control]"), t && (n = document.createElement("div"), n.className = "f-token-field__entry", r = document.createElement("input"), r.type = "text", r.autocomplete = "off", r.placeholder = l(e, "placeholder", "Add an item"), i = document.createElement("span"), i.className = "f-sr-only", i.setAttribute("role", "status"), a = this.$el.querySelector("[data-fruit-ui]"), o = !a, a || (a = document.createElement("div"), a.setAttribute("data-fruit-ui", ""), this.$el.append(a)), n.append(r), a.append(n, i), t.hidden = !0, e.dataset.fruitSubmit === "list" && t.name && (d = t.name.replace(/\[\]$/, ""), t.removeAttribute("name"), f = document.createElement("div"), f.hidden = !0, a.append(f)), e.querySelector("datalist") && (u = F(e, r, {
				query: () => r.value.trim() || null,
				pick: (e) => {
					C(e.value), r.focus();
				},
				filter: e.dataset.fruitSearch !== "server",
				exclude: (e) => m.includes(e.value),
				anchor: n,
				messages: {
					label: "suggestions-label",
					count: "suggestions-count-message"
				}
			})), c = () => {
				r.value = "", r.setCustomValidity(""), r.removeAttribute("aria-invalid"), i.textContent = "", S();
			}, t.addEventListener("fruit-token-reset", c), r.addEventListener("keydown", (e) => {
				e.isComposing || (e.key === "Enter" || e.key === "," ? (e.preventDefault(), C(r.value)) : (e.key === "Backspace" || e.key === "ArrowLeft") && !r.value ? b([...n.querySelectorAll(".f-chip")].at(-1)) : e.key === "Escape" ? (r.value = "", r.setCustomValidity(""), r.removeAttribute("aria-invalid")) : e.key === "Tab" && r.value.trim() && C(r.value));
			}), r.addEventListener("input", (e) => {
				r.setCustomValidity(""), r.removeAttribute("aria-invalid"), e.isComposing || t.dispatchEvent(new CustomEvent("fruit-suggest", {
					bubbles: !0,
					detail: { query: r.value.trim() }
				}));
			}), r.addEventListener("change", () => {
				r.value.trim() && C(r.value);
			}), r.addEventListener("paste", (e) => {
				let t = e.clipboardData?.getData("text");
				t && /[,\n]/.test(t) && (e.preventDefault(), C(t));
			}), s = _(this, t, r, (e) => {
				r.readOnly && (r.placeholder = ""), S(), ["value", "reset"].includes(e) && (r.value = "", i.textContent = "");
			}, {
				presentation: n,
				focusRoot: n
			}));
		},
		destroy() {
			s?.(), u?.destroy(), f && (f.remove(), t.name = d), t?.removeEventListener("fruit-token-reset", c), n?.remove(), i?.remove(), o && a?.remove(), t && (t.hidden = !1);
		}
	};
}
function Ee() {
	let e, t, n = () => {
		let t = Math.max(0, Number.parseInt(e.dataset.count ?? "0", 10) || 0), n = (e.dataset.fruitTemplate || ":count selected").split("|"), r = e.closest("[lang]")?.lang || navigator.language || "en", i = n.length > 1 && new Intl.PluralRules(r).select(t) !== "one" ? n[1] : n[0], a = e.querySelector(".f-selection-bar__count");
		a && (a.textContent = i.trim().replace(":count", String(t))), e.hidden = t === 0;
	};
	return {
		init() {
			e = this.$el, t = new MutationObserver(n), t.observe(e, {
				attributes: !0,
				attributeFilter: ["data-count"]
			}), n();
		},
		destroy() {
			t?.disconnect();
		}
	};
}
//#endregion
//#region src/js/navigation.js
var Y = "[role=\"menuitem\"], [role=\"menuitemcheckbox\"], [role=\"menuitemradio\"]", X = (e, t) => [...e.querySelectorAll(Y)].filter((e) => t(e) && !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true" && e.getClientRects().length), Z = (e, t) => {
	e.length && e[(t + e.length) % e.length].focus();
}, De = (e) => [...e.childNodes].filter((e) => !e.classList?.contains("f-menu-item__shortcut")).map((e) => e.textContent).join("").trim().toLocaleLowerCase();
function Q(e, t, n) {
	let r = t.indexOf(document.activeElement);
	return [
		"ArrowDown",
		"ArrowUp",
		"Home",
		"End"
	].includes(e.key) ? (e.preventDefault(), Z(t, e.key === "Home" ? 0 : e.key === "End" ? t.length - 1 : r + (e.key === "ArrowDown" ? 1 : -1)), !0) : e.key.length === 1 && e.key !== " " && !e.ctrlKey && !e.metaKey && !e.altKey && (e.preventDefault(), clearTimeout(n.timer), n.search += e.key.toLocaleLowerCase(), [...t.slice(r + 1), ...t.slice(0, r + 1)].find((e) => De(e).startsWith(n.search))?.focus(), n.timer = setTimeout(() => {
		n.search = "";
	}, 600), !0);
}
function Oe() {
	let e, t, n, r, i, a, o, s = {
		search: "",
		timer: null
	}, c = (t) => t?.closest("[data-fruit-menu], [x-data^=\"fruitMenu\"]") === e, l = () => X(n, c), u = (e) => Z(l(), e);
	return {
		init() {
			e = this.$el, e.setAttribute("data-fruit-menu", ""), t = e.querySelector("summary"), n = e.querySelector("[role=\"menu\"]"), t && n && (r = O(e, n, {
				above: e.classList.contains("f-menu--above"),
				owns: c,
				onToggle: (e) => {
					t.setAttribute("aria-expanded", String(e)), e && document.activeElement === t && u(0);
				}
			}), h(n, "fruit-menu"), t.setAttribute("aria-haspopup", "menu"), t.setAttribute("aria-controls", n.id), t.setAttribute("aria-expanded", String(e.open)), n.querySelectorAll(Y).forEach((e) => {
				c(e) && (e.tabIndex = -1);
			}), i = (n) => {
				if (!c(n.target)) return;
				let i = l();
				if (n.target === t && ["ArrowDown", "ArrowUp"].includes(n.key)) {
					if (t.getAttribute("aria-disabled") === "true") return;
					n.preventDefault(), e.open = !0, r.show(), u(n.key === "ArrowDown" ? 0 : i.length - 1);
				} else e.open && n.key === "Tab" ? o = setTimeout(() => r.close(!1), 0) : e.open && Q(n, i, s);
			}, a = (e) => {
				let t = e.target.closest(Y);
				c(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && r.close(!0);
			}, e.addEventListener("keydown", i), n.addEventListener("click", a));
		},
		destroy() {
			clearTimeout(o), clearTimeout(s.timer), r?.destroy(), e?.removeEventListener("keydown", i), n?.removeEventListener("click", a);
		}
	};
}
function ke() {
	let e, t, n, r, i, a, o, s, c, l = {
		x: 0,
		y: 0
	}, u = {
		search: "",
		timer: null
	}, d = (t) => t?.closest("[data-fruit-menu]") === e, f = () => !e.hidden, p = (r) => {
		if (!n) return t;
		let i = r?.closest?.(n);
		return i && t.contains(i) && !e.contains(i) ? i : null;
	}, m = (t) => {
		i = null, f() && (a.hide(), e.hidden = !0, r?.removeAttribute("data-fruit-context-open"), t && s?.isConnected && s.focus());
	};
	return {
		target: null,
		init() {
			if (e = this.$el, t = e.parentElement, !t) return;
			n = e.dataset.fruitTargets, this.target = n ? null : t, e.setAttribute("data-fruit-menu", ""), h(e, "fruit-context-menu"), e.hidden = !0, a = D(e, { getBoundingClientRect: () => new DOMRect(l.x, l.y, 0, 0) }, { point: t });
			let f = (t, n, o, c) => {
				m(!1), i = t, s = c, l = {
					x: n,
					y: o
				}, this.target = null, this.target = t, this.$nextTick(() => {
					i === t && t.isConnected && (i = null, r = t, e.querySelectorAll(Y).forEach((e) => {
						d(e) && (e.tabIndex = -1);
					}), e.hidden = !1, t.setAttribute("data-fruit-context-open", ""), a.show(), Z(X(e, d), 0));
				});
			};
			o = new AbortController();
			let g = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), _ = !1;
			g(t, "contextmenu", (t) => {
				let n = p(t.target);
				!e.contains(t.target) && n && (t.preventDefault(), !_ && f(n, t.clientX, t.clientY, document.activeElement));
			}), g(t, "keydown", (n) => {
				let r = p(n.target);
				if (e.contains(n.target) || !r || !(n.key === "F10" && n.shiftKey || n.key === "ContextMenu")) return;
				n.preventDefault(), _ = !0, c = setTimeout(() => _ = !1, 0);
				let i = n.target.getBoundingClientRect();
				f(r, E(t) ? i.right : i.left, i.bottom, n.target);
			}), g(e, "keydown", (t) => {
				d(t.target) && (t.key === "Escape" ? (t.preventDefault(), t.stopPropagation(), m(!0)) : t.key === "Tab" ? (t.preventDefault(), m(!0)) : Q(t, X(e, d), u));
			}), g(e, "click", (e) => {
				let t = e.target.closest(Y);
				d(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && m(!0);
			}), g(document, "pointerdown", (t) => {
				e.contains(t.target) || m(!1);
			}), g(window, "blur", () => m(!1));
		},
		destroy() {
			clearTimeout(c), clearTimeout(u.timer), o?.abort(), a?.destroy(), r?.removeAttribute("data-fruit-context-open");
		}
	};
}
function Ae() {
	let e, t, n, r, i, a, o;
	return {
		init() {
			e = this.$el;
			let s = e.querySelector("[role=\"tooltip\"]");
			s && (a = D(s, e.firstElementChild));
			let c = () => {
				e.hasAttribute("data-dismissed") || a?.show();
			};
			r = () => {
				clearTimeout(o), o = setTimeout(c, 600);
			}, i = () => {
				clearTimeout(o), c();
			}, t = (t) => {
				t.key === "Escape" && (e.matches(":hover") || e.contains(document.activeElement)) && (e.setAttribute("data-dismissed", ""), a?.hide(), t.stopPropagation());
			}, n = (t) => {
				e.contains(t.relatedTarget) || (clearTimeout(o), e.removeAttribute("data-dismissed"), !e.matches(":hover") && !e.contains(document.activeElement) && a?.hide());
			}, document.addEventListener("keydown", t), e.addEventListener("mouseleave", n), e.addEventListener("focusout", n), e.addEventListener("mouseenter", r), e.addEventListener("focusin", i);
		},
		destroy() {
			clearTimeout(o), a?.destroy(), document.removeEventListener("keydown", t), e.removeEventListener("mouseleave", n), e.removeEventListener("focusout", n), e.removeEventListener("mouseenter", r), e.removeEventListener("focusin", i);
		}
	};
}
function je() {
	let e, t, n, r, i = (t) => t?.closest("[data-fruit-tabs], [x-data^=\"fruitTabs\"]") === e, a = () => [...e.querySelectorAll("[role=\"tab\"]")].filter(i), o = () => a().filter((e) => !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true"), s = (t) => {
		for (let n of a()) {
			let r = n === t;
			n.setAttribute("aria-selected", String(r)), n.tabIndex = r ? 0 : -1;
			let a = [...e.querySelectorAll("[role=\"tabpanel\"]")].find((e) => i(e) && e.id === n.getAttribute("aria-controls"));
			a && (a.hidden = !r);
		}
	}, c = () => s(o().find((e) => e.getAttribute("aria-selected") === "true") || o()[0]);
	return {
		init() {
			e = this.$el, e.setAttribute("data-fruit-tabs", ""), c(), n = (e) => {
				let t = e.target.closest("[role=\"tab\"]");
				o().includes(t) && s(t);
			}, t = (t) => {
				let n = o(), r = n.indexOf(t.target);
				if (r < 0 || ![
					"ArrowLeft",
					"ArrowRight",
					"Home",
					"End"
				].includes(t.key)) return;
				t.preventDefault(), t.stopPropagation();
				let i = E(e), a = t.key === "Home" ? 0 : t.key === "End" ? n.length - 1 : (r + (t.key === "ArrowRight" === i ? -1 : 1) + n.length) % n.length;
				s(n[a]), n[a].focus();
			}, e.addEventListener("click", n), e.addEventListener("keydown", t), r = new MutationObserver(c), r.observe(e, {
				childList: !0,
				subtree: !0,
				attributes: !0,
				attributeFilter: ["disabled", "aria-disabled"]
			});
		},
		destroy() {
			r.disconnect(), e.removeEventListener("click", n), e.removeEventListener("keydown", t);
		}
	};
}
function Me() {
	let e;
	return {
		init() {
			let t = this.$el, n = t.querySelector(".f-floating-disclosure__content");
			t.querySelector("summary") && n && (e = O(t, n, {
				above: t.classList.contains("f-floating-disclosure--above"),
				owns: (e) => e?.closest(".f-floating-disclosure") === t
			}));
		},
		close(t = !1) {
			e?.close(t);
		},
		destroy() {
			e?.destroy();
		}
	};
}
//#endregion
//#region src/js/alpine.js
function $(e) {
	e[Se] || e.data("fruitEditor", we), e.data("fruitToast", a), e.magic("toast", () => n), e.data("fruitConfirmer", c), e.magic("confirm", () => s), e.data("fruitCopy", d), e.data("fruitListSelection", f), e.magic("dialog", () => C), e.data("fruitCombobox", Te), e.data("fruitTokenField", J), e.data("fruitSelectionBar", Ee), e.data("fruitAutocomplete", pe), e.data("fruitCommandPalette", me), e.data("fruitDropzone", ge), e.data("fruitMenu", Oe), e.data("fruitDatePicker", _e), e.data("fruitColorPicker", xe), e.data("fruitContextMenu", ke), e.data("fruitTooltip", Ae), e.data("fruitTabs", je), e.data("fruitSplitter", ce), e.data("fruitHistory", le), e.data("fruitMore", de), e.data("fruitDrilldown", fe), e.data("fruitFloatingDisclosure", Me), e.data("fruitDialogModel", te), se();
}
//#endregion
//#region src/js/livewire.js
window.Alpine ? $(window.Alpine) : document.addEventListener("alpine:init", () => $(window.Alpine), { once: !0 });
//#endregion
export { s as confirm, C as dialog, n as toast };
