import { useEffect as e, useRef as t, useState as n } from "preact/hooks";
import { html as r } from "htm/preact";
//#region src/js/attach.js
function i(e, t, { onChange: n, nextTick: r = (e) => setTimeout(e, 0) } = {}) {
	if (!(e instanceof Element)) throw Error("FruitUI attach needs an element.");
	if (typeof t != "function") throw Error("FruitUI attach needs a behaviour, such as fruitMenu.");
	let i = t(), a = new Proxy(i, {
		get(t, n, i) {
			return n === "$el" ? e : n === "$nextTick" ? (e) => r(e) : Reflect.get(t, n, i);
		},
		set(e, t, r, i) {
			let a = e[t] !== r, o = Reflect.set(e, t, r, i);
			return a && n?.(t, r), o;
		}
	});
	a.init?.();
	let o = !0;
	return {
		state: a,
		destroy() {
			o && (o = !1, a.destroy?.());
		}
	};
}
//#endregion
//#region src/js/list-selection.js
function a() {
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
var o = 0, s = (e) => `${e}-${++o}`;
function c(e, t) {
	return e.id || (e.id = s(t), e._x_bindings = {
		...e._x_bindings,
		id: e.id
	}), e.id;
}
//#endregion
//#region src/js/popup.js
var l = (e) => getComputedStyle(e).direction === "rtl";
function u(e, t, { stretch: n = !1, above: r = !1, point: i = null, start: a = !1 } = {}) {
	let o = typeof e.showPopover == "function", s = e.getAttribute("style"), c = !1;
	o && (e.popover = "manual");
	let u = () => {
		if (!c || !o) return;
		let s = t.getBoundingClientRect(), u = window.visualViewport, d = u?.offsetLeft || 0, f = u?.offsetTop || 0, p = u?.width || window.innerWidth, m = u?.height || window.innerHeight;
		e.style.position = "fixed", e.style.inset = "auto", e.style.margin = "0", e.style.transform = "none", e.style.maxWidth = `${Math.max(0, p - 16)}px`, e.style.maxHeight = `${Math.max(40, m - 16)}px`, e.style.overflowY = "auto", n && (e.style.width = `${Math.min(s.width, p - 16)}px`);
		let h = e.getBoundingClientRect(), g = i ? l(i) ? s.left - h.width : s.left : n || l(t) !== a ? s.left : s.right - h.width, _ = (e) => e >= d + 8 && e + h.width <= d + p - 8, v = i || n || _(g) ? g : [s.left, s.right - h.width].find(_) ?? g, y = f + m - s.bottom - 8, b = s.top - f - 8, x = r && b >= h.height || y < h.height && b > y, S = x ? b : y;
		e.style.maxHeight = `${Math.max(40, S)}px`;
		let C = e.getBoundingClientRect().height;
		e.style.left = `${Math.max(d + 8, Math.min(v, d + p - h.width - 8))}px`, e.style.top = `${Math.max(f + 8, Math.min(x ? s.top - C - 4 : s.bottom + 4, f + m - C - 8))}px`;
	}, d = () => {
		c = !0, o && (e.popover = "manual"), o && !e.matches(":popover-open") && e.showPopover(), u();
	}, f = () => {
		c = !1, o && e.matches(":popover-open") && e.hidePopover();
	};
	return window.addEventListener("resize", u), document.addEventListener("scroll", u, !0), window.visualViewport?.addEventListener("resize", u), window.visualViewport?.addEventListener("scroll", u), {
		show: d,
		hide: f,
		destroy() {
			f(), window.removeEventListener("resize", u), document.removeEventListener("scroll", u, !0), window.visualViewport?.removeEventListener("resize", u), window.visualViewport?.removeEventListener("scroll", u), o && e.removeAttribute("popover"), s === null ? e.removeAttribute("style") : e.setAttribute("style", s);
		}
	};
}
function d(e, t, { above: n = !1, owns: r = (t) => t?.closest("details") === e, onToggle: i } = {}) {
	let a = e.querySelector("summary"), o = u(t, a, { above: n }), s = new AbortController(), c = { signal: s.signal }, l = (t) => {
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
//#region src/js/navigation.js
var f = "[role=\"menuitem\"], [role=\"menuitemcheckbox\"], [role=\"menuitemradio\"]", p = (e, t) => [...e.querySelectorAll(f)].filter((e) => t(e) && !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true" && e.getClientRects().length), m = (e, t) => {
	e.length && e[(t + e.length) % e.length].focus();
}, h = (e) => [...e.childNodes].filter((e) => !e.classList?.contains("f-menu-item__shortcut")).map((e) => e.textContent).join("").trim().toLocaleLowerCase();
function g(e, t, n) {
	let r = t.indexOf(document.activeElement);
	return [
		"ArrowDown",
		"ArrowUp",
		"Home",
		"End"
	].includes(e.key) ? (e.preventDefault(), m(t, e.key === "Home" ? 0 : e.key === "End" ? t.length - 1 : r + (e.key === "ArrowDown" ? 1 : -1)), !0) : e.key.length === 1 && e.key !== " " && !e.ctrlKey && !e.metaKey && !e.altKey && (e.preventDefault(), clearTimeout(n.timer), n.search += e.key.toLocaleLowerCase(), [...t.slice(r + 1), ...t.slice(0, r + 1)].find((e) => h(e).startsWith(n.search))?.focus(), n.timer = setTimeout(() => {
		n.search = "";
	}, 600), !0);
}
function _() {
	let e, t, n, r, i, a, o, s = {
		search: "",
		timer: null
	}, l = (t) => t?.closest("[data-fruit-menu], [x-data^=\"fruitMenu\"]") === e, u = () => p(n, l), h = (e) => m(u(), e);
	return {
		init() {
			e = this.$el, e.setAttribute("data-fruit-menu", ""), t = e.querySelector("summary"), n = e.querySelector("[role=\"menu\"]"), t && n && (r = d(e, n, {
				above: e.classList.contains("f-menu--above"),
				owns: l,
				onToggle: (e) => {
					t.setAttribute("aria-expanded", String(e)), e && document.activeElement === t && h(0);
				}
			}), c(n, "fruit-menu"), t.setAttribute("aria-haspopup", "menu"), t.setAttribute("aria-controls", n.id), t.setAttribute("aria-expanded", String(e.open)), n.querySelectorAll(f).forEach((e) => {
				l(e) && (e.tabIndex = -1);
			}), i = (n) => {
				if (!l(n.target)) return;
				let i = u();
				if (n.target === t && ["ArrowDown", "ArrowUp"].includes(n.key)) {
					if (t.getAttribute("aria-disabled") === "true") return;
					n.preventDefault(), e.open = !0, r.show(), h(n.key === "ArrowDown" ? 0 : i.length - 1);
				} else e.open && n.key === "Tab" ? o = setTimeout(() => r.close(!1), 0) : e.open && g(n, i, s);
			}, a = (e) => {
				let t = e.target.closest(f);
				l(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && r.close(!0);
			}, e.addEventListener("keydown", i), n.addEventListener("click", a));
		},
		destroy() {
			clearTimeout(o), clearTimeout(s.timer), r?.destroy(), e?.removeEventListener("keydown", i), n?.removeEventListener("click", a);
		}
	};
}
function v() {
	let e, t, n, r, i, a, o, s, d, h = {
		x: 0,
		y: 0
	}, _ = {
		search: "",
		timer: null
	}, v = (t) => t?.closest("[data-fruit-menu]") === e, y = () => !e.hidden, b = (r) => {
		if (!n) return t;
		let i = r?.closest?.(n);
		return i && t.contains(i) && !e.contains(i) ? i : null;
	}, x = (t) => {
		i = null, y() && (a.hide(), e.hidden = !0, r?.removeAttribute("data-fruit-context-open"), t && s?.isConnected && s.focus());
	};
	return {
		target: null,
		init() {
			if (e = this.$el, t = e.parentElement, !t) return;
			n = e.dataset.fruitTargets, this.target = n ? null : t, e.setAttribute("data-fruit-menu", ""), c(e, "fruit-context-menu"), e.hidden = !0, a = u(e, { getBoundingClientRect: () => new DOMRect(h.x, h.y, 0, 0) }, { point: t });
			let y = (t, n, o, c) => {
				x(!1), i = t, s = c, h = {
					x: n,
					y: o
				}, this.target = null, this.target = t, this.$nextTick(() => {
					i === t && t.isConnected && (i = null, r = t, e.querySelectorAll(f).forEach((e) => {
						v(e) && (e.tabIndex = -1);
					}), e.hidden = !1, t.setAttribute("data-fruit-context-open", ""), a.show(), m(p(e, v), 0));
				});
			};
			o = new AbortController();
			let S = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), C = !1;
			S(t, "contextmenu", (t) => {
				let n = b(t.target);
				!e.contains(t.target) && n && (t.preventDefault(), !C && y(n, t.clientX, t.clientY, document.activeElement));
			}), S(t, "keydown", (n) => {
				let r = b(n.target);
				if (e.contains(n.target) || !r || !(n.key === "F10" && n.shiftKey || n.key === "ContextMenu")) return;
				n.preventDefault(), C = !0, d = setTimeout(() => C = !1, 0);
				let i = n.target.getBoundingClientRect();
				y(r, l(t) ? i.right : i.left, i.bottom, n.target);
			}), S(e, "keydown", (t) => {
				v(t.target) && (t.key === "Escape" ? (t.preventDefault(), t.stopPropagation(), x(!0)) : t.key === "Tab" ? (t.preventDefault(), x(!0)) : g(t, p(e, v), _));
			}), S(e, "click", (e) => {
				let t = e.target.closest(f);
				v(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && x(!0);
			}), S(document, "pointerdown", (t) => {
				e.contains(t.target) || x(!1);
			}), S(window, "blur", () => x(!1));
		},
		destroy() {
			clearTimeout(d), clearTimeout(_.timer), o?.abort(), a?.destroy(), r?.removeAttribute("data-fruit-context-open");
		}
	};
}
//#endregion
//#region src/js/history.js
function y({ threshold: e = 160 } = {}) {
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
function b(e) {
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
function x() {
	let e, t, n;
	return {
		overflowing: !1,
		showingAll: !1,
		height: 0,
		init() {
			let r = this.$el, i = r.querySelector(":scope > .f-more__content");
			if (!i) return;
			let a = () => {
				let e = getComputedStyle(i), t = parseFloat(e.lineHeight) || parseFloat(e.fontSize) * 1.2, n = parseFloat(getComputedStyle(r).getPropertyValue("--f-more-shown")) || 4, a = b(i);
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
//#region src/js/toast.js
var S = [
	"neutral",
	"success",
	"danger"
], C = (e) => typeof e?.label == "string" && e.label.trim() !== "" && typeof e.run == "function";
function w(e, { tone: t = "neutral", action: n = null } = {}) {
	if (!S.includes(t)) throw Error(`FruitUI toast tone must be one of: ${S.join(", ")}.`);
	if (n !== null && !C(n)) throw Error("FruitUI toast action must be { label, run } with a label and a function.");
	window.dispatchEvent(new CustomEvent("fruit-toast", { detail: n ? {
		message: e,
		tone: t,
		action: n
	} : {
		message: e,
		tone: t
	} }));
}
//#endregion
//#region src/js/confirm.js
var T = ["default", "danger"];
function E({ title: e, message: t = "", confirm: n, cancel: r, tone: i = "default" } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI confirm needs a title.");
	if (!T.includes(i)) throw Error(`FruitUI confirm tone must be one of: ${T.join(", ")}.`);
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
//#endregion
//#region src/js/remote-dialog.js
var D = ["medium", "large"], O = ["closerequest", "any"], k = (e, t) => document.querySelector("template[data-fruit-remote-dialog]")?.getAttribute(`data-fruit-${e}`) ?? t;
function A(e, t, n) {
	let r = s("fruit-dialog"), i = document.createElement("dialog");
	i.className = `f-dialog f-dialog--scroll${t === "large" ? " f-dialog--large" : ""}`, n === "any" && i.setAttribute("closedby", "any"), document.body.closest(".fruit-ui") || i.classList.add("fruit-ui"), i.setAttribute("aria-labelledby", `${r}-title`), i.innerHTML = `<header class="f-dialog__header f-dialog__header--truncate"><h2 id="${r}-title"></h2><button class="f-button f-button--ghost f-button--icon" type="button" data-fruit-dialog-close><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button></header><div class="f-dialog__body"></div>`;
	let a = i.querySelector("h2");
	return a.textContent = e, a.addEventListener("pointerenter", () => {
		a.scrollWidth > a.clientWidth ? a.title = e : a.removeAttribute("title");
	}), i.querySelector("[data-fruit-dialog-close]").setAttribute("aria-label", k("close-label", "Close")), i;
}
function ee() {
	let e = document.createElement("p");
	e.className = "f-sr-only", e.setAttribute("role", "status"), e.textContent = k("loading-label", "Loading…");
	let t = document.createElement("div");
	return t.className = "f-skeleton", t.setAttribute("aria-hidden", "true"), t.innerHTML = "<div class=\"f-skeleton__line\"></div>".repeat(4), [e, t];
}
function j({ title: e, html: t, url: n, size: r = "medium", closedBy: i = "closerequest", trigger: a = null } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI dialog needs a title.");
	if (t === void 0 == (n === void 0)) throw Error("FruitUI dialog needs either html or url.");
	if (!D.includes(r)) throw Error(`FruitUI dialog size must be one of: ${D.join(", ")}.`);
	if (!O.includes(i)) throw Error(`FruitUI dialog closedBy must be one of: ${O.join(", ")}.`);
	let o = A(e, r, i), s = o.querySelector(".f-dialog__body"), c = document.activeElement, l = new AbortController(), u, d, f, p = new Promise((e, t) => (u = e, d = t)), m = new Promise((e) => f = e);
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
		s.setAttribute("aria-busy", "true"), s.replaceChildren(...ee());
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
			i.className = "f-error", i.setAttribute("role", "alert"), i.textContent = k("error-message", "Could not load this content.");
			let a = document.createElement("button");
			a.type = "button", a.className = "f-button", a.textContent = k("retry-label", "Try Again"), a.addEventListener("click", g);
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
//#endregion
//#region src/preact/index.js
var M = [
	"blue",
	"purple",
	"pink",
	"red",
	"orange",
	"yellow",
	"green",
	"graphite"
], N = (...e) => e.filter(Boolean).join(" ") || void 0;
function P(e, t, n, r) {
	if (!r.includes(n)) throw Error(`FruitUI ${e} ${t} must be one of: ${r.join(", ")}.`);
}
function F(e) {
	return e == null ? null : r`<kbd class="f-menu-item__shortcut" aria-hidden="true">${e}</kbd>`;
}
function I(n, r, a) {
	let o = t(a);
	o.current = a, e(() => i(n.current, r, { onChange: (e, t) => o.current?.(e, t) }).destroy, [r]);
}
function L(r, a, o) {
	let [s, c] = n(o), l = t(null);
	return e(() => {
		let e = i(r.current, a, { onChange: (e, t) => c((n) => e in n && n[e] !== t ? {
			...n,
			[e]: t
		} : n) });
		return l.current = e.state, () => {
			l.current = null, e.destroy();
		};
	}, [a]), [s, l];
}
function R({ variant: e = "default", size: t = "regular", type: n = "button", class: i, children: a, ...o }) {
	return P("Button", "variant", e, [
		"default",
		"primary",
		"danger",
		"ghost"
	]), P("Button", "size", t, [
		"small",
		"regular",
		"large"
	]), P("Button", "type", n, [
		"button",
		"submit",
		"reset"
	]), r`<button
    type=${n}
    class=${N("f-button", e !== "default" && `f-button--${e}`, t !== "regular" && `f-button--${t}`, i)}
    ...${o}
  >
    ${a}
  </button>`;
}
function z({ tone: e = "neutral", variant: t = "filled", dot: n = !1, class: i, children: a, ...o }) {
	P("Badge", "tone", e, [
		"neutral",
		"accent",
		"success",
		"warning",
		"danger"
	]), P("Badge", "variant", t, [
		"filled",
		"outline",
		"dot"
	]);
	let s = e !== "neutral" && `f-badge--${e}`;
	if (t === "dot") {
		let e = String(a ?? "").trim();
		return r`<span
      role="img"
      aria-label=${e}
      title=${e}
      class=${N("f-badge", s, "f-badge--dot", i)}
      ...${o}
    ></span>`;
	}
	return r`<span
    class=${N("f-badge", s, t === "outline" && "f-badge--outline", i)}
    ...${o}
    >${n && r`<span class="f-badge__dot" aria-hidden="true"></span>`}${a}</span
  >`;
}
function B({ children: e, ...t }) {
	return r`<label class="f-check"
    ><input type="checkbox" role="checkbox" ...${t} /><span>${e}</span></label
  >`;
}
function V({ selection: n = "none", class: o, children: s, ...c }) {
	P("ItemList", "selection", n, ["none", "multiple"]);
	let l = t(), u = n === "multiple";
	return e(() => u ? i(l.current, a).destroy : void 0, [u]), r`<ul
    role="list"
    ref=${l}
    class=${N("f-item-list", o)}
    data-fruit-selection=${u ? "multiple" : void 0}
    ...${c}
  >
    ${s}
  </ul>`;
}
function H({ variant: e = "quiet", current: t = !1, mark: n = null, markLabel: i = null, unread: a = !1, unreadLabel: o = "Unread", title: s, leading: c, trailing: l, subtitle: u, preview: d, meta: f, slots: p = {}, class: m, children: h, ...g }) {
	if (P("ItemLink", "variant", e, ["quiet", "filled"]), typeof g.href != "string") throw Error("FruitUI ItemLink needs an href.");
	if (n !== null && (P("ItemLink", "mark", n, M), typeof i != "string" || !i.trim())) throw Error("FruitUI mark needs a markLabel naming it, such as the mailbox, so color is never the only cue.");
	if (typeof a != "boolean") throw Error("FruitUI unread must be a boolean.");
	let _ = (e, t, n) => n == null || n === !1 ? null : r`<span ...${p[e]} class=${N(t, p[e]?.class)}>${n}</span>`;
	return r`<a
    aria-current=${t ? "page" : void 0}
    data-fruit-mark=${n ?? void 0}
    data-unread=${a ? "" : void 0}
    class=${N("f-item-row", e === "filled" && "f-item-row--filled", m)}
    ...${g}
    >${_("leading", "f-item-row__leading", c)}<span class="f-item-row__top"
      ><span class="f-item-row__title">${s ?? h}</span>${_("trailing", "f-item-row__time", l)}${a && r`<span class="f-item-row__unread" aria-hidden="true"></span><span class="f-sr-only">${o}</span>`}</span
    >${_("subtitle", "f-item-row__subtitle", u)}${_("preview", "f-item-row__preview", d)}${_("meta", "f-item-row__meta", f)}${n !== null && r`<span class="f-sr-only">${i}</span>`}</a
  >`;
}
function U({ leading: e, selection: t, class: n, children: i, ...a }) {
	return r`<div class=${N("f-list-header", n)} ...${a}>
    ${e != null && r`<div class="f-list-header__leading">${e}</div>`}
    <div class="f-list-header__tools">${i}</div>
    ${t}
  </div>`;
}
function W({ count: e = 0, template: t = ":count selected", label: n = "Selection", class: i, children: a, ...o }) {
	let s = t.split("|"), c = document.documentElement.lang || navigator.language || "en", l = s.length > 1 && new Intl.PluralRules(c).select(e) !== "one" ? s[1] : s[0];
	return r`<div
    role="region"
    aria-label=${n}
    class=${N("f-selection-bar", i)}
    data-count=${e}
    hidden=${e === 0}
    ...${o}
  >
    <span class="f-selection-bar__count" role="status">${l.trim().replace(":count", String(e))}</span>
    ${a}
  </div>`;
}
function G({ title: e = "Actions", placement: n = "below", trigger: i, triggerProps: a = {}, class: o, children: s, ...c }) {
	P("Menu", "placement", n, ["below", "above"]);
	let l = t();
	I(l, _);
	let { class: u, ...d } = a;
	return r`<details
    ref=${l}
    class=${N("f-menu", n === "above" && "f-menu--above", o)}
    ...${c}
  >
    <summary role="button" aria-haspopup="menu" class=${N("f-button", u)} ...${d}>
      ${i ?? r`${e}<span class="f-menu__chevron" aria-hidden="true"></span>`}
    </summary>
    <div class="f-menu__items" role="menu" aria-label=${e}>${s}</div>
  </details>`;
}
function K({ variant: e = "default", shortcut: t = null, class: n, children: i, ...a }) {
	return P("MenuItem", "variant", e, ["default", "danger"]), r`<button
    type="button"
    role="menuitem"
    tabindex="-1"
    class=${N("f-menu-item", e === "danger" && "f-menu-item--danger", n)}
    ...${a}
  >
    ${i}${F(t)}
  </button>`;
}
function q({ shortcut: e = null, class: t, children: n, ...i }) {
	if (typeof i.href != "string") throw Error("FruitUI MenuLink needs an href.");
	return r`<a role="menuitem" tabindex="-1" class=${N("f-menu-item", t)} ...${i}
    >${n}${F(e)}</a
  >`;
}
function J(e, { checked: t = !1, shortcut: n = null, class: i, children: a, ...o }) {
	if (typeof t != "boolean") throw Error("FruitUI menu choices are checked or not: a boolean.");
	return r`<button
    type="button"
    role=${e}
    aria-checked=${t ? "true" : "false"}
    tabindex="-1"
    class=${N("f-menu-item", i)}
    ...${o}
  >
    ${a}${F(n)}
  </button>`;
}
var Y = (e) => J("menuitemradio", e), X = (e) => J("menuitemcheckbox", e);
function Z({ label: e, class: t, children: n, ...i }) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI MenuGroup needs a label.");
	return r`<div role="group" aria-label=${e} class=${N("f-menu__group", t)} ...${i}>
    <div class="f-menu__group-label" aria-hidden="true">${e}</div>
    ${n}
  </div>`;
}
function Q({ class: e, ...t }) {
	return r`<div role="separator" class=${N("f-menu__separator", e)} ...${t}></div>`;
}
function te({ title: e = "Actions", targets: n = null, onTarget: i, class: a, children: o, ...s }) {
	let c = t();
	return I(c, v, (e, t) => {
		e === "target" && i?.(t);
	}), r`<div
    ref=${c}
    role="menu"
    aria-label=${e}
    class=${N("f-menu__items", "f-context-menu", a)}
    data-fruit-targets=${n ?? void 0}
    hidden
    ...${s}
  >
    ${o}
  </div>`;
}
function ne({ icon: e, title: t, actions: n, class: i, children: a, ...o }) {
	return r`<div class=${N("f-empty-state", i)} ...${o}>
    ${e != null && r`<span class="f-empty-state__icon">${e}</span>`}
    ${t != null && r`<div class="f-empty-state__title">${t}</div>`}
    <div class="f-empty-state__description">${a}</div>
    ${n != null && r`<div class="f-empty-state__actions">${n}</div>`}
  </div>`;
}
function re({ src: e = null, label: t = null, class: n, children: i, ...a }) {
	let o = typeof t == "string" && t.trim() !== "";
	return e == null ? r`<span
    class=${N("f-avatar", n)}
    role=${o ? "img" : void 0}
    aria-label=${o ? t : void 0}
    aria-hidden=${o ? void 0 : "true"}
    ...${a}
    >${i}</span
  >` : r`<span class=${N("f-avatar", n)} aria-hidden=${o ? void 0 : "true"} ...${a}
      ><img src=${e} alt=${o ? t : ""}
    /></span>`;
}
function ie({ tone: e = "info", icon: t, actions: n, class: i, children: a, ...o }) {
	return P("Alert", "tone", e, [
		"info",
		"success",
		"warning",
		"danger"
	]), r`<div class=${N("f-alert", `f-alert--${e}`, i)} ...${o}>
    ${t != null && r`<span class="f-alert__icon" aria-hidden="true">${t}</span>`}
    <div class="f-alert__body">${a}</div>
    ${n != null && r`<div class="f-alert__actions">${n}</div>`}
  </div>`;
}
function ae({ tone: e = "neutral", align: t = "center", class: n, children: i, ...a }) {
	P("Divider", "tone", e, ["neutral", "accent"]), P("Divider", "align", t, ["center", "start"]);
	let o = typeof i == "string" ? i.trim() : "", s = i != null && i !== !1 && o !== "" ? i : null;
	if (s == null && i != null && typeof i != "string") throw Error("FruitUI Divider text is a string, so it names the separator.");
	return r`<div
    role="separator"
    aria-label=${a["aria-label"] ?? (o || void 0)}
    class=${N("f-divider", e === "accent" && "f-divider--accent", t === "start" && "f-divider--start", n)}
    ...${a}
  >
    ${s != null && r`<span aria-hidden="true">${s}</span>`}
  </div>`;
}
function oe({ class: e, ...t }) {
	return r`<span class=${N("f-spinner", e)} aria-hidden="true" ...${t}></span>`;
}
function $({ title: e, variant: t = "box", class: n, children: i, ...a }) {
	return P("Disclosure", "variant", t, ["box", "quiet"]), r`<details class=${N("f-disclosure", t === "quiet" && "f-disclosure--quiet", n)} ...${a}>
    <summary>${e}</summary>
    <div>${i}</div>
  </details>`;
}
function se({ showLabel: e = "Show More", hideLabel: n = "Show Less", class: i, children: a, ...o }) {
	let s = t(), [c, l] = L(s, x, {
		overflowing: !1,
		showingAll: !1,
		height: 0
	});
	return r`<div
    ref=${s}
    class=${N("f-more", i)}
    data-overflowing=${c.overflowing ? "" : void 0}
    style=${{ "--f-more-height": `${c.height}px` }}
    ...${o}
  >
    <div class="f-more__content">${a}</div>
    <button
      type="button"
      class="f-more__toggle"
      aria-expanded=${c.showingAll ? "true" : "false"}
      onClick=${() => l.current?.toggle()}
    >
      <span class="f-more__show">${e}</span><span class="f-more__hide">${n}</span
      ><svg class="f-icon f-more__chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6" /></svg>
    </button>
  </div>`;
}
function ce({ density: e = "comfortable", class: t, children: n, ...i }) {
	return P("Thread", "density", e, ["comfortable", "compact"]), r`<ol
    role="list"
    class=${N("f-thread", e === "compact" && "f-thread--compact", t)}
    ...${i}
  >
    ${n}
  </ol>`;
}
function le({ label: e = "Message History", latestLabel: n = "Jump to Latest", class: i, children: a, ...o }) {
	let s = t(), [c, l] = L(s, y, { awayFromLatest: !1 });
	return r`<div
    ref=${s}
    role="region"
    tabindex="0"
    aria-label=${e}
    class=${N("f-pane__scroll", "f-history", i)}
    ...${o}
  >
    ${a}
    <button
      type="button"
      class="f-button f-history__latest"
      style=${c.awayFromLatest ? void 0 : { display: "none" }}
      onClick=${() => l.current?.requestLatest()}
    >
      <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
        <path d="M12 5v14" />
        <path d="m19 12-7 7-7-7" /></svg
      >${n}
    </button>
  </div>`;
}
var ue = {
	danger: r`<circle cx="12" cy="12" r="10" /><line x1="12" x2="12" y1="8" y2="12" /><line
      x1="12"
      x2="12.01"
      y1="16"
      y2="16"
    />`,
	warning: r`<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" /><path
      d="M12 9v4"
    /><path d="M12 17h.01" />`,
	neutral: r`<circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" />`
};
function de({ layout: e = "inline", variant: t = "default", direction: n = "incoming", mine: i = !1, continued: a = !1, datetime: o = null, avatar: s, author: c, meta: l, headers: u, time: d, status: f, original: p, attachments: m, footer: h, actions: g, actionsLabel: _ = "Message actions", slots: v = {}, class: y, children: b, ...x }) {
	if (P("Message", "layout", e, ["inline", "stacked"]), P("Message", "variant", t, [
		"default",
		"note",
		"generated"
	]), P("Message", "direction", n, ["incoming", "outgoing"]), typeof i != "boolean") throw Error("FruitUI message mine must be a boolean.");
	if (typeof a != "boolean") throw Error("FruitUI message continued must be a boolean.");
	if (a && t !== "default") throw Error("FruitUI message continued joins a message to the one before it from the same person; notes and generated text keep their own header.");
	if (i && n !== "outgoing") throw Error("FruitUI message mine marks a sent message; use it with direction=\"outgoing\".");
	let S = (e) => e != null && e !== !1, { tone: C = "neutral", class: w, ...T } = v.status ?? {};
	S(f) && P("Message status", "tone", C, [
		"neutral",
		"warning",
		"danger"
	]);
	let { label: E, lang: D, class: O, ...k } = v.original ?? {};
	if (S(p) && (typeof E != "string" || !E.trim())) throw Error("FruitUI message original needs a label naming it, such as label=\"Translated from Danish\" or label=\"Sent in Danish\".");
	let A = (e, t, n, i = "span") => S(n) ? r`<${i} ...${v[e]} class=${N(t, v[e]?.class)}>${n}</${i}>` : null;
	return r`<article
    class=${N("f-message", e === "stacked" && "f-message--stacked", t === "note" && "f-message--note", n === "outgoing" && "f-message--outgoing", t === "generated" && "f-message--generated", i && "f-message--mine", a && "f-message--continued", y)}
    ...${x}
  >
    ${A("avatar", "f-message__avatar", s)}
    <header class="f-message__header">
      <span class="f-message__identity"
        >${S(c) && r`<strong class="f-message__author">${c}</strong>`}${S(l) && r` <small class="f-message__meta">${l}</small>`}${S(u) && r` <span ...${v.headers} class=${N("f-message__headers", v.headers?.class)}
            >${u}</span
          >`}</span
      >
      ${S(d) && r`<time class="f-message__time" datetime=${o ?? void 0}>${d}</time>`}
    </header>
    ${S(f) && r`<div class=${N("f-message__status", w)} data-tone=${C} ...${T}>
        <svg class="f-icon f-message__status-icon" viewBox="0 0 24 24" aria-hidden="true">${ue[C]}</svg
        ><span class="f-message__status-text">${f}</span>
      </div>`}
    <div class="f-message__body">${b}</div>
    ${S(p) && r`<details
        class=${N("f-disclosure", "f-disclosure--quiet", "f-message__original", O)}
        ...${k}
      >
        <summary>
          <svg class="f-icon f-message__original-icon" viewBox="0 0 24 24" aria-hidden="true">
            <path d="m5 8 6 6" />
            <path d="m4 14 6-6 2-3" />
            <path d="M2 5h12" />
            <path d="M7 2h1" />
            <path d="m22 22-5-10-5 10" />
            <path d="M14 18h6" /></svg
          >${E}
        </summary>
        <div class="f-message__original-text" lang=${D ?? void 0}>${p}</div>
      </details>`}
    ${A("attachments", "f-message__attachments", m, "div")}
    ${A("footer", "f-message__footer", h, "footer")}
    ${S(g) && r`<div
        ...${v.actions}
        role="group"
        aria-label=${_}
        class=${N("f-message__actions", v.actions?.class)}
      >
        ${g}
      </div>`}
  </article>`;
}
function fe({ datetime: e = null, icon: t, time: n, actions: i, actionsLabel: a = "Event actions", class: o, children: s, ...c }) {
	return r`<div class=${N("f-message-event", o)} ...${c}>
    ${t != null && r`<span class="f-message-event__icon" aria-hidden="true">${t}</span>`}<span
      class="f-message-event__text"
      >${s}</span
    >${n != null && r`<time class="f-message-event__time" datetime=${e ?? void 0}>${n}</time>`}
    ${i != null && r`<div class="f-message-event__actions" role="group" aria-label=${a}>${i}</div>`}
  </div>`;
}
function pe({ thumbnail: e, leading: t, trailing: n, detail: i, actions: a, actionsLabel: o = "Attachment actions", download: s, slots: c = {}, class: l, children: u, ...d }) {
	if (e != null && (t != null || n != null)) throw Error("FruitUI attachment thumbnail replaces the leading and trailing slots; put commands in the actions slot.");
	let f = (e, t, n) => n == null ? null : r`<span ...${c[e]} class=${N(t, c[e]?.class)}>${n}</span>`, p = r`<a
    class=${N("f-attachment", e != null && "f-attachment--thumbnail", l)}
    download=${s === !0 ? "" : s}
    ...${d}
  >
    ${f("thumbnail", "f-attachment__thumbnail", e)}${f("leading", "f-attachment__leading", t)}
    <span class="f-attachment__body"
      >${u}${i != null && r`<small class="f-attachment__detail">${i}</small>`}</span
    >
    ${f("trailing", "f-attachment__trailing", n)}
  </a>`;
	return a == null ? p : r`<span class="f-attachment__frame"
    >${p}<span class="f-attachment__actions" role="group" aria-label=${o}>${a}</span></span
  >`;
}
function me({ class: e, children: t, ...n }) {
	let i = t != null && t !== !1 && t !== "";
	return r`<p role="status" class=${N("f-typing", e)} ...${n}>
    ${i && r`<span class="f-typing__dots" aria-hidden="true"><span></span><span></span><span></span></span>${t}`}
  </p>`;
}
//#endregion
export { ie as Alert, pe as Attachment, re as Avatar, z as Badge, R as Button, B as Checkbox, te as ContextMenu, $ as Disclosure, ae as Divider, ne as EmptyState, le as History, H as ItemLink, V as ItemList, U as ListHeader, G as Menu, X as MenuCheckbox, Z as MenuGroup, K as MenuItem, q as MenuLink, Y as MenuRadio, Q as MenuSeparator, de as Message, fe as MessageEvent, se as More, W as SelectionBar, oe as Spinner, ce as Thread, me as Typing, i as attach, E as confirm, j as dialog, w as toast, I as useBehaviour };
