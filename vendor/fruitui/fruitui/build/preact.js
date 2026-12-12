import { useEffect as e, useRef as t } from "preact/hooks";
import { html as n } from "htm/preact";
//#region src/js/attach.js
function r(e, t, { onChange: n, nextTick: r = (e) => setTimeout(e, 0) } = {}) {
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
	return { destroy() {
		o && (o = !1, a.destroy?.());
	} };
}
//#endregion
//#region src/js/list-selection.js
function i() {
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
var a = 0, o = (e) => `${e}-${++a}`;
function s(e, t) {
	return e.id || (e.id = o(t), e._x_bindings = {
		...e._x_bindings,
		id: e.id
	}), e.id;
}
//#endregion
//#region src/js/popup.js
var c = (e) => getComputedStyle(e).direction === "rtl";
function l(e, t, { stretch: n = !1, above: r = !1, point: i = null, start: a = !1 } = {}) {
	let o = typeof e.showPopover == "function", s = e.getAttribute("style"), l = !1;
	o && (e.popover = "manual");
	let u = () => {
		if (!l || !o) return;
		let s = t.getBoundingClientRect(), u = window.visualViewport, d = u?.offsetLeft || 0, f = u?.offsetTop || 0, p = u?.width || window.innerWidth, m = u?.height || window.innerHeight;
		e.style.position = "fixed", e.style.inset = "auto", e.style.margin = "0", e.style.transform = "none", e.style.maxWidth = `${Math.max(0, p - 16)}px`, e.style.maxHeight = `${Math.max(40, m - 16)}px`, e.style.overflowY = "auto", n && (e.style.width = `${Math.min(s.width, p - 16)}px`);
		let h = e.getBoundingClientRect(), g = i ? c(i) ? s.left - h.width : s.left : n || c(t) !== a ? s.left : s.right - h.width, _ = (e) => e >= d + 8 && e + h.width <= d + p - 8, v = i || n || _(g) ? g : [s.left, s.right - h.width].find(_) ?? g, y = f + m - s.bottom - 8, b = s.top - f - 8, x = r && b >= h.height || y < h.height && b > y, S = x ? b : y;
		e.style.maxHeight = `${Math.max(40, S)}px`;
		let C = e.getBoundingClientRect().height;
		e.style.left = `${Math.max(d + 8, Math.min(v, d + p - h.width - 8))}px`, e.style.top = `${Math.max(f + 8, Math.min(x ? s.top - C - 4 : s.bottom + 4, f + m - C - 8))}px`;
	}, d = () => {
		l = !0, o && (e.popover = "manual"), o && !e.matches(":popover-open") && e.showPopover(), u();
	}, f = () => {
		l = !1, o && e.matches(":popover-open") && e.hidePopover();
	};
	return window.addEventListener("resize", u), document.addEventListener("scroll", u, !0), window.visualViewport?.addEventListener("resize", u), window.visualViewport?.addEventListener("scroll", u), {
		show: d,
		hide: f,
		destroy() {
			f(), window.removeEventListener("resize", u), document.removeEventListener("scroll", u, !0), window.visualViewport?.removeEventListener("resize", u), window.visualViewport?.removeEventListener("scroll", u), o && e.removeAttribute("popover"), s === null ? e.removeAttribute("style") : e.setAttribute("style", s);
		}
	};
}
function u(e, t, { above: n = !1, owns: r = (t) => t?.closest("details") === e, onToggle: i } = {}) {
	let a = e.querySelector("summary"), o = l(t, a, { above: n }), s = new AbortController(), c = { signal: s.signal }, u = (t) => {
		e.open = !1, o.hide(), t && a.focus();
	};
	return e.addEventListener("toggle", (t) => {
		t.target === e && (e.open ? o.show() : o.hide(), i?.(e.open));
	}, c), document.addEventListener("pointerdown", (t) => {
		e.open && !e.contains(t.target) && u(!1);
	}, c), e.addEventListener("keydown", (t) => {
		t.key === "Escape" && e.open && r(t.target) && (t.preventDefault(), t.stopPropagation(), u(!0));
	}, c), e.open && o.show(), {
		trigger: a,
		show: () => o.show(),
		close: u,
		destroy() {
			s.abort(), o.destroy();
		}
	};
}
//#endregion
//#region src/js/navigation.js
var d = "[role=\"menuitem\"], [role=\"menuitemcheckbox\"], [role=\"menuitemradio\"]", f = (e, t) => [...e.querySelectorAll(d)].filter((e) => t(e) && !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true" && e.getClientRects().length), p = (e, t) => {
	e.length && e[(t + e.length) % e.length].focus();
}, m = (e) => [...e.childNodes].filter((e) => !e.classList?.contains("f-menu-item__shortcut")).map((e) => e.textContent).join("").trim().toLocaleLowerCase();
function h(e, t, n) {
	let r = t.indexOf(document.activeElement);
	return [
		"ArrowDown",
		"ArrowUp",
		"Home",
		"End"
	].includes(e.key) ? (e.preventDefault(), p(t, e.key === "Home" ? 0 : e.key === "End" ? t.length - 1 : r + (e.key === "ArrowDown" ? 1 : -1)), !0) : e.key.length === 1 && e.key !== " " && !e.ctrlKey && !e.metaKey && !e.altKey && (e.preventDefault(), clearTimeout(n.timer), n.search += e.key.toLocaleLowerCase(), [...t.slice(r + 1), ...t.slice(0, r + 1)].find((e) => m(e).startsWith(n.search))?.focus(), n.timer = setTimeout(() => {
		n.search = "";
	}, 600), !0);
}
function g() {
	let e, t, n, r, i, a, o, c = {
		search: "",
		timer: null
	}, l = (t) => t?.closest("[data-fruit-menu], [x-data^=\"fruitMenu\"]") === e, m = () => f(n, l), g = (e) => p(m(), e);
	return {
		init() {
			e = this.$el, e.setAttribute("data-fruit-menu", ""), t = e.querySelector("summary"), n = e.querySelector("[role=\"menu\"]"), t && n && (r = u(e, n, {
				above: e.classList.contains("f-menu--above"),
				owns: l,
				onToggle: (e) => {
					t.setAttribute("aria-expanded", String(e)), e && document.activeElement === t && g(0);
				}
			}), s(n, "fruit-menu"), t.setAttribute("aria-haspopup", "menu"), t.setAttribute("aria-controls", n.id), t.setAttribute("aria-expanded", String(e.open)), n.querySelectorAll(d).forEach((e) => {
				l(e) && (e.tabIndex = -1);
			}), i = (n) => {
				if (!l(n.target)) return;
				let i = m();
				if (n.target === t && ["ArrowDown", "ArrowUp"].includes(n.key)) {
					if (t.getAttribute("aria-disabled") === "true") return;
					n.preventDefault(), e.open = !0, r.show(), g(n.key === "ArrowDown" ? 0 : i.length - 1);
				} else e.open && n.key === "Tab" ? o = setTimeout(() => r.close(!1), 0) : e.open && h(n, i, c);
			}, a = (e) => {
				let t = e.target.closest(d);
				l(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && r.close(!0);
			}, e.addEventListener("keydown", i), n.addEventListener("click", a));
		},
		destroy() {
			clearTimeout(o), clearTimeout(c.timer), r?.destroy(), e?.removeEventListener("keydown", i), n?.removeEventListener("click", a);
		}
	};
}
function _() {
	let e, t, n, r, i, a, o, u, m, g = {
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
		i = null, y() && (a.hide(), e.hidden = !0, r?.removeAttribute("data-fruit-context-open"), t && u?.isConnected && u.focus());
	};
	return {
		target: null,
		init() {
			if (e = this.$el, t = e.parentElement, !t) return;
			n = e.dataset.fruitTargets, this.target = n ? null : t, e.setAttribute("data-fruit-menu", ""), s(e, "fruit-context-menu"), e.hidden = !0, a = l(e, { getBoundingClientRect: () => new DOMRect(g.x, g.y, 0, 0) }, { point: t });
			let y = (t, n, o, s) => {
				x(!1), i = t, u = s, g = {
					x: n,
					y: o
				}, this.target = null, this.target = t, this.$nextTick(() => {
					i === t && t.isConnected && (i = null, r = t, e.querySelectorAll(d).forEach((e) => {
						v(e) && (e.tabIndex = -1);
					}), e.hidden = !1, t.setAttribute("data-fruit-context-open", ""), a.show(), p(f(e, v), 0));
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
				n.preventDefault(), C = !0, m = setTimeout(() => C = !1, 0);
				let i = n.target.getBoundingClientRect();
				y(r, c(t) ? i.right : i.left, i.bottom, n.target);
			}), S(e, "keydown", (t) => {
				v(t.target) && (t.key === "Escape" ? (t.preventDefault(), t.stopPropagation(), x(!0)) : t.key === "Tab" ? (t.preventDefault(), x(!0)) : h(t, f(e, v), _));
			}), S(e, "click", (e) => {
				let t = e.target.closest(d);
				v(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && x(!0);
			}), S(document, "pointerdown", (t) => {
				e.contains(t.target) || x(!1);
			}), S(window, "blur", () => x(!1));
		},
		destroy() {
			clearTimeout(m), clearTimeout(_.timer), o?.abort(), a?.destroy(), r?.removeAttribute("data-fruit-context-open");
		}
	};
}
//#endregion
//#region src/js/toast.js
var v = [
	"neutral",
	"success",
	"danger"
], y = (e) => typeof e?.label == "string" && e.label.trim() !== "" && typeof e.run == "function";
function b(e, { tone: t = "neutral", action: n = null } = {}) {
	if (!v.includes(t)) throw Error(`FruitUI toast tone must be one of: ${v.join(", ")}.`);
	if (n !== null && !y(n)) throw Error("FruitUI toast action must be { label, run } with a label and a function.");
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
var x = ["default", "danger"];
function S({ title: e, message: t = "", confirm: n, cancel: r, tone: i = "default" } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI confirm needs a title.");
	if (!x.includes(i)) throw Error(`FruitUI confirm tone must be one of: ${x.join(", ")}.`);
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
var C = ["medium", "large"], w = ["closerequest", "any"], T = (e, t) => document.querySelector("template[data-fruit-remote-dialog]")?.getAttribute(`data-fruit-${e}`) ?? t;
function E(e, t, n) {
	let r = o("fruit-dialog"), i = document.createElement("dialog");
	i.className = `f-dialog f-dialog--scroll${t === "large" ? " f-dialog--large" : ""}`, n === "any" && i.setAttribute("closedby", "any"), document.body.closest(".fruit-ui") || i.classList.add("fruit-ui"), i.setAttribute("aria-labelledby", `${r}-title`), i.innerHTML = `<header class="f-dialog__header f-dialog__header--truncate"><h2 id="${r}-title"></h2><button class="f-button f-button--ghost f-button--icon" type="button" data-fruit-dialog-close><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button></header><div class="f-dialog__body"></div>`;
	let a = i.querySelector("h2");
	return a.textContent = e, a.addEventListener("pointerenter", () => {
		a.scrollWidth > a.clientWidth ? a.title = e : a.removeAttribute("title");
	}), i.querySelector("[data-fruit-dialog-close]").setAttribute("aria-label", T("close-label", "Close")), i;
}
function D() {
	let e = document.createElement("p");
	e.className = "f-sr-only", e.setAttribute("role", "status"), e.textContent = T("loading-label", "Loading…");
	let t = document.createElement("div");
	return t.className = "f-skeleton", t.setAttribute("aria-hidden", "true"), t.innerHTML = "<div class=\"f-skeleton__line\"></div>".repeat(4), [e, t];
}
function O({ title: e, html: t, url: n, size: r = "medium", closedBy: i = "closerequest", trigger: a = null } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI dialog needs a title.");
	if (t === void 0 == (n === void 0)) throw Error("FruitUI dialog needs either html or url.");
	if (!C.includes(r)) throw Error(`FruitUI dialog size must be one of: ${C.join(", ")}.`);
	if (!w.includes(i)) throw Error(`FruitUI dialog closedBy must be one of: ${w.join(", ")}.`);
	let o = E(e, r, i), s = o.querySelector(".f-dialog__body"), c = document.activeElement, l = new AbortController(), u, d, f, p = new Promise((e, t) => (u = e, d = t)), m = new Promise((e) => f = e);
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
		s.setAttribute("aria-busy", "true"), s.replaceChildren(...D());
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
			i.className = "f-error", i.setAttribute("role", "alert"), i.textContent = T("error-message", "Could not load this content.");
			let a = document.createElement("button");
			a.type = "button", a.className = "f-button", a.textContent = T("retry-label", "Try Again"), a.addEventListener("click", g);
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
var k = [
	"blue",
	"purple",
	"pink",
	"red",
	"orange",
	"yellow",
	"green",
	"graphite"
], A = (...e) => e.filter(Boolean).join(" ") || void 0;
function j(e, t, n, r) {
	if (!r.includes(n)) throw Error(`FruitUI ${e} ${t} must be one of: ${r.join(", ")}.`);
}
function M(e) {
	return e == null ? null : n`<kbd class="f-menu-item__shortcut" aria-hidden="true">${e}</kbd>`;
}
function N(n, i, a) {
	let o = t(a);
	o.current = a, e(() => r(n.current, i, { onChange: (e, t) => o.current?.(e, t) }).destroy, [i]);
}
function P({ variant: e = "default", size: t = "regular", type: r = "button", class: i, children: a, ...o }) {
	return j("Button", "variant", e, [
		"default",
		"primary",
		"danger",
		"ghost"
	]), j("Button", "size", t, [
		"small",
		"regular",
		"large"
	]), j("Button", "type", r, [
		"button",
		"submit",
		"reset"
	]), n`<button
    type=${r}
    class=${A("f-button", e !== "default" && `f-button--${e}`, t !== "regular" && `f-button--${t}`, i)}
    ...${o}
  >
    ${a}
  </button>`;
}
function F({ tone: e = "neutral", variant: t = "filled", dot: r = !1, class: i, children: a, ...o }) {
	j("Badge", "tone", e, [
		"neutral",
		"accent",
		"success",
		"warning",
		"danger"
	]), j("Badge", "variant", t, [
		"filled",
		"outline",
		"dot"
	]);
	let s = e !== "neutral" && `f-badge--${e}`;
	if (t === "dot") {
		let e = String(a ?? "").trim();
		return n`<span
      role="img"
      aria-label=${e}
      title=${e}
      class=${A("f-badge", s, "f-badge--dot", i)}
      ...${o}
    ></span>`;
	}
	return n`<span
    class=${A("f-badge", s, t === "outline" && "f-badge--outline", i)}
    ...${o}
    >${r && n`<span class="f-badge__dot" aria-hidden="true"></span>`}${a}</span
  >`;
}
function I({ children: e, ...t }) {
	return n`<label class="f-check"
    ><input type="checkbox" role="checkbox" ...${t} /><span>${e}</span></label
  >`;
}
function L({ selection: a = "none", class: o, children: s, ...c }) {
	j("ItemList", "selection", a, ["none", "multiple"]);
	let l = t(), u = a === "multiple";
	return e(() => u ? r(l.current, i).destroy : void 0, [u]), n`<ul
    role="list"
    ref=${l}
    class=${A("f-item-list", o)}
    data-fruit-selection=${u ? "multiple" : void 0}
    ...${c}
  >
    ${s}
  </ul>`;
}
function R({ variant: e = "quiet", current: t = !1, mark: r = null, markLabel: i = null, unread: a = !1, unreadLabel: o = "Unread", title: s, leading: c, trailing: l, subtitle: u, preview: d, meta: f, slots: p = {}, class: m, children: h, ...g }) {
	if (j("ItemLink", "variant", e, ["quiet", "filled"]), typeof g.href != "string") throw Error("FruitUI ItemLink needs an href.");
	if (r !== null && (j("ItemLink", "mark", r, k), typeof i != "string" || !i.trim())) throw Error("FruitUI mark needs a markLabel naming it, such as the mailbox, so color is never the only cue.");
	if (typeof a != "boolean") throw Error("FruitUI unread must be a boolean.");
	let _ = (e, t, r) => r == null || r === !1 ? null : n`<span ...${p[e]} class=${A(t, p[e]?.class)}>${r}</span>`;
	return n`<a
    aria-current=${t ? "page" : void 0}
    data-fruit-mark=${r ?? void 0}
    data-unread=${a ? "" : void 0}
    class=${A("f-item-row", e === "filled" && "f-item-row--filled", m)}
    ...${g}
    >${_("leading", "f-item-row__leading", c)}<span class="f-item-row__top"
      ><span class="f-item-row__title">${s ?? h}</span>${_("trailing", "f-item-row__time", l)}${a && n`<span class="f-item-row__unread" aria-hidden="true"></span><span class="f-sr-only">${o}</span>`}</span
    >${_("subtitle", "f-item-row__subtitle", u)}${_("preview", "f-item-row__preview", d)}${_("meta", "f-item-row__meta", f)}${r !== null && n`<span class="f-sr-only">${i}</span>`}</a
  >`;
}
function z({ leading: e, selection: t, class: r, children: i, ...a }) {
	return n`<div class=${A("f-list-header", r)} ...${a}>
    ${e != null && n`<div class="f-list-header__leading">${e}</div>`}
    <div class="f-list-header__tools">${i}</div>
    ${t}
  </div>`;
}
function B({ count: e = 0, template: t = ":count selected", label: r = "Selection", class: i, children: a, ...o }) {
	let s = t.split("|"), c = document.documentElement.lang || navigator.language || "en", l = s.length > 1 && new Intl.PluralRules(c).select(e) !== "one" ? s[1] : s[0];
	return n`<div
    role="region"
    aria-label=${r}
    class=${A("f-selection-bar", i)}
    data-count=${e}
    hidden=${e === 0}
    ...${o}
  >
    <span class="f-selection-bar__count" role="status">${l.trim().replace(":count", String(e))}</span>
    ${a}
  </div>`;
}
function V({ title: e = "Actions", placement: r = "below", trigger: i, triggerProps: a = {}, class: o, children: s, ...c }) {
	j("Menu", "placement", r, ["below", "above"]);
	let l = t();
	N(l, g);
	let { class: u, ...d } = a;
	return n`<details
    ref=${l}
    class=${A("f-menu", r === "above" && "f-menu--above", o)}
    ...${c}
  >
    <summary role="button" aria-haspopup="menu" class=${A("f-button", u)} ...${d}>
      ${i ?? n`${e}<span class="f-menu__chevron" aria-hidden="true"></span>`}
    </summary>
    <div class="f-menu__items" role="menu" aria-label=${e}>${s}</div>
  </details>`;
}
function H({ variant: e = "default", shortcut: t = null, class: r, children: i, ...a }) {
	return j("MenuItem", "variant", e, ["default", "danger"]), n`<button
    type="button"
    role="menuitem"
    tabindex="-1"
    class=${A("f-menu-item", e === "danger" && "f-menu-item--danger", r)}
    ...${a}
  >
    ${i}${M(t)}
  </button>`;
}
function U({ shortcut: e = null, class: t, children: r, ...i }) {
	if (typeof i.href != "string") throw Error("FruitUI MenuLink needs an href.");
	return n`<a role="menuitem" tabindex="-1" class=${A("f-menu-item", t)} ...${i}
    >${r}${M(e)}</a
  >`;
}
function W(e, { checked: t = !1, shortcut: r = null, class: i, children: a, ...o }) {
	if (typeof t != "boolean") throw Error("FruitUI menu choices are checked or not: a boolean.");
	return n`<button
    type="button"
    role=${e}
    aria-checked=${t ? "true" : "false"}
    tabindex="-1"
    class=${A("f-menu-item", i)}
    ...${o}
  >
    ${a}${M(r)}
  </button>`;
}
var G = (e) => W("menuitemradio", e), K = (e) => W("menuitemcheckbox", e);
function q({ label: e, class: t, children: r, ...i }) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI MenuGroup needs a label.");
	return n`<div role="group" aria-label=${e} class=${A("f-menu__group", t)} ...${i}>
    <div class="f-menu__group-label" aria-hidden="true">${e}</div>
    ${r}
  </div>`;
}
function J({ class: e, ...t }) {
	return n`<div role="separator" class=${A("f-menu__separator", e)} ...${t}></div>`;
}
function Y({ title: e = "Actions", targets: r = null, onTarget: i, class: a, children: o, ...s }) {
	let c = t();
	return N(c, _, (e, t) => {
		e === "target" && i?.(t);
	}), n`<div
    ref=${c}
    role="menu"
    aria-label=${e}
    class=${A("f-menu__items", "f-context-menu", a)}
    data-fruit-targets=${r ?? void 0}
    hidden
    ...${s}
  >
    ${o}
  </div>`;
}
function X({ icon: e, title: t, actions: r, class: i, children: a, ...o }) {
	return n`<div class=${A("f-empty-state", i)} ...${o}>
    ${e != null && n`<span class="f-empty-state__icon">${e}</span>`}
    ${t != null && n`<div class="f-empty-state__title">${t}</div>`}
    <div class="f-empty-state__description">${a}</div>
    ${r != null && n`<div class="f-empty-state__actions">${r}</div>`}
  </div>`;
}
//#endregion
export { F as Badge, P as Button, I as Checkbox, Y as ContextMenu, X as EmptyState, R as ItemLink, L as ItemList, z as ListHeader, V as Menu, K as MenuCheckbox, q as MenuGroup, H as MenuItem, U as MenuLink, G as MenuRadio, J as MenuSeparator, B as SelectionBar, r as attach, S as confirm, O as dialog, b as toast, N as useBehaviour };
