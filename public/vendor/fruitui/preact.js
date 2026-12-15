import { useEffect as e, useLayoutEffect as t, useMemo as n, useRef as r, useState as i } from "preact/hooks";
import { html as a } from "htm/preact";
//#region src/js/attach.js
function o(e, t, { onChange: n, nextTick: r = (e) => setTimeout(e, 0) } = {}) {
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
function s() {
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
var c = 0, l = (e) => `${e}-${++c}`;
function u(e, t) {
	return e.id || (e.id = l(t), e._x_bindings = {
		...e._x_bindings,
		id: e.id
	}), e.id;
}
function d(e, t, { commit: n = !0 } = {}) {
	e.value !== t && (e.value = t, e.dispatchEvent(new Event("input", { bubbles: !0 })), n && e.dispatchEvent(new Event("change", { bubbles: !0 })));
}
function f(e, t, n, r, { presentation: i = n, focusRoot: a = n } = {}) {
	let o = [], s = (e, t, n) => {
		e?.addEventListener(t, n), o.push(() => e?.removeEventListener(t, n));
	}, c = () => [...t.labels || []], l = i.className, d = i.getAttribute("style"), f = n.placeholder || "", p = t.ownerDocument.activeElement === t, m = t.value;
	s(t.ownerDocument, "click", (e) => {
		c().some((t) => t.contains(e.target)) && (e.target === t || !e.target.closest("button, a, input, select, textarea")) && (e.preventDefault(), n.focus());
	});
	let h = (e = "attributes") => {
		t.hidden ||= !0;
		let a = c();
		for (let e of a) u(e, "fruit-label");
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
		let o = t.getAttribute("style") || d;
		o === null ? i.removeAttribute("style") : i.setAttribute("style", o), "placeholder" in n && (n.placeholder = t.getAttribute("placeholder") ?? f), r(e), m = t.value;
	}, g = () => {
		t.value !== m && (n.setCustomValidity?.(""), h("value"));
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
			e.defaultPrevented || (n.setCustomValidity?.(""), h("reset"));
		}, 0));
	});
	let v = new MutationObserver((e) => {
		let n = e.some((e) => e.type === "childList" || e.type === "characterData" || e.target !== t && t.contains(e.target));
		h(t.value === m ? n ? "options" : "attributes" : "value");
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
		t._x_model && o.push(e.$watch(() => t._x_model.get(), () => e.$nextTick(g))), h("initial"), (t.autofocus || p) && [t.ownerDocument.body, t].includes(t.ownerDocument.activeElement) && n.focus();
	}), h("initial"), () => {
		v.disconnect(), clearTimeout(_), o.forEach((e) => e?.());
	};
}
//#endregion
//#region src/js/popup.js
var p = (e) => getComputedStyle(e).direction === "rtl";
function m(e, t, { stretch: n = !1, above: r = !1, point: i = null, start: a = !1 } = {}) {
	let o = typeof e.showPopover == "function", s = e.getAttribute("style"), c = !1;
	o && (e.popover = "manual");
	let l = () => {
		if (!c || !o) return;
		let s = t.getBoundingClientRect(), l = window.visualViewport, u = l?.offsetLeft || 0, d = l?.offsetTop || 0, f = l?.width || window.innerWidth, m = l?.height || window.innerHeight;
		e.style.position = "fixed", e.style.inset = "auto", e.style.margin = "0", e.style.transform = "none", e.style.maxWidth = `${Math.max(0, f - 16)}px`, e.style.maxHeight = `${Math.max(40, m - 16)}px`, e.style.overflowY = "auto", n && (e.style.width = `${Math.min(s.width, f - 16)}px`);
		let h = e.getBoundingClientRect(), g = i ? p(i) ? s.left - h.width : s.left : n || p(t) !== a ? s.left : s.right - h.width, _ = (e) => e >= u + 8 && e + h.width <= u + f - 8, v = i || n || _(g) ? g : [s.left, s.right - h.width].find(_) ?? g, y = d + m - s.bottom - 8, b = s.top - d - 8, x = r && b >= h.height || y < h.height && b > y, S = x ? b : y;
		e.style.maxHeight = `${Math.max(40, S)}px`;
		let C = e.getBoundingClientRect().height;
		e.style.left = `${Math.max(u + 8, Math.min(v, u + f - h.width - 8))}px`, e.style.top = `${Math.max(d + 8, Math.min(x ? s.top - C - 4 : s.bottom + 4, d + m - C - 8))}px`;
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
function h(e, t, { above: n = !1, owns: r = (t) => t?.closest("details") === e, onToggle: i } = {}) {
	let a = e.querySelector("summary"), o = m(t, a, { above: n }), s = new AbortController(), c = { signal: s.signal }, l = (t) => {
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
var g = "[role=\"menuitem\"], [role=\"menuitemcheckbox\"], [role=\"menuitemradio\"]", _ = (e, t) => [...e.querySelectorAll(g)].filter((e) => t(e) && !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true" && e.getClientRects().length), v = (e, t) => {
	e.length && e[(t + e.length) % e.length].focus();
}, y = (e) => [...e.childNodes].filter((e) => !e.classList?.contains("f-menu-item__shortcut")).map((e) => e.textContent).join("").trim().toLocaleLowerCase();
function b(e, t, n) {
	let r = t.indexOf(document.activeElement);
	return [
		"ArrowDown",
		"ArrowUp",
		"Home",
		"End"
	].includes(e.key) ? (e.preventDefault(), v(t, e.key === "Home" ? 0 : e.key === "End" ? t.length - 1 : r + (e.key === "ArrowDown" ? 1 : -1)), !0) : e.key.length === 1 && e.key !== " " && !e.ctrlKey && !e.metaKey && !e.altKey && (e.preventDefault(), clearTimeout(n.timer), n.search += e.key.toLocaleLowerCase(), [...t.slice(r + 1), ...t.slice(0, r + 1)].find((e) => y(e).startsWith(n.search))?.focus(), n.timer = setTimeout(() => {
		n.search = "";
	}, 600), !0);
}
function x() {
	let e, t, n, r, i, a, o, s = {
		search: "",
		timer: null
	}, c = (t) => t?.closest("[data-fruit-menu], [x-data^=\"fruitMenu\"]") === e, l = () => _(n, c), d = (e) => v(l(), e);
	return {
		init() {
			e = this.$el, e.setAttribute("data-fruit-menu", ""), t = e.querySelector("summary"), n = e.querySelector("[role=\"menu\"]"), t && n && (r = h(e, n, {
				above: e.classList.contains("f-menu--above"),
				owns: c,
				onToggle: (e) => {
					t.setAttribute("aria-expanded", String(e)), e && document.activeElement === t && d(0);
				}
			}), u(n, "fruit-menu"), t.setAttribute("aria-haspopup", "menu"), t.setAttribute("aria-controls", n.id), t.setAttribute("aria-expanded", String(e.open)), n.querySelectorAll(g).forEach((e) => {
				c(e) && (e.tabIndex = -1);
			}), i = (n) => {
				if (!c(n.target)) return;
				let i = l();
				if (n.target === t && ["ArrowDown", "ArrowUp"].includes(n.key)) {
					if (t.getAttribute("aria-disabled") === "true") return;
					n.preventDefault(), e.open = !0, r.show(), d(n.key === "ArrowDown" ? 0 : i.length - 1);
				} else e.open && n.key === "Tab" ? o = setTimeout(() => r.close(!1), 0) : e.open && b(n, i, s);
			}, a = (e) => {
				let t = e.target.closest(g);
				c(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && r.close(!0);
			}, e.addEventListener("keydown", i), n.addEventListener("click", a));
		},
		destroy() {
			clearTimeout(o), clearTimeout(s.timer), r?.destroy(), e?.removeEventListener("keydown", i), n?.removeEventListener("click", a);
		}
	};
}
function S() {
	let e, t, n, r, i, a, o, s, c, l = {
		x: 0,
		y: 0
	}, d = {
		search: "",
		timer: null
	}, f = (t) => t?.closest("[data-fruit-menu]") === e, h = () => !e.hidden, y = (r) => {
		if (!n) return t;
		let i = r?.closest?.(n);
		return i && t.contains(i) && !e.contains(i) ? i : null;
	}, x = (t) => {
		i = null, h() && (a.hide(), e.hidden = !0, r?.removeAttribute("data-fruit-context-open"), t && s?.isConnected && s.focus());
	};
	return {
		target: null,
		init() {
			if (e = this.$el, t = e.parentElement, !t) return;
			n = e.dataset.fruitTargets, this.target = n ? null : t, e.setAttribute("data-fruit-menu", ""), u(e, "fruit-context-menu"), e.hidden = !0, a = m(e, { getBoundingClientRect: () => new DOMRect(l.x, l.y, 0, 0) }, { point: t });
			let h = (t, n, o, c) => {
				x(!1), i = t, s = c, l = {
					x: n,
					y: o
				}, this.target = null, this.target = t, this.$nextTick(() => {
					i === t && t.isConnected && (i = null, r = t, e.querySelectorAll(g).forEach((e) => {
						f(e) && (e.tabIndex = -1);
					}), e.hidden = !1, t.setAttribute("data-fruit-context-open", ""), a.show(), v(_(e, f), 0));
				});
			};
			o = new AbortController();
			let S = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), C = !1;
			S(t, "contextmenu", (t) => {
				let n = y(t.target);
				!e.contains(t.target) && n && (t.preventDefault(), !C && h(n, t.clientX, t.clientY, document.activeElement));
			}), S(t, "keydown", (n) => {
				let r = y(n.target);
				if (e.contains(n.target) || !r || !(n.key === "F10" && n.shiftKey || n.key === "ContextMenu")) return;
				n.preventDefault(), C = !0, c = setTimeout(() => C = !1, 0);
				let i = n.target.getBoundingClientRect();
				h(r, p(t) ? i.right : i.left, i.bottom, n.target);
			}), S(e, "keydown", (t) => {
				f(t.target) && (t.key === "Escape" ? (t.preventDefault(), t.stopPropagation(), x(!0)) : t.key === "Tab" ? (t.preventDefault(), x(!0)) : b(t, _(e, f), d));
			}), S(e, "click", (e) => {
				let t = e.target.closest(g);
				f(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && x(!0);
			}), S(document, "pointerdown", (t) => {
				e.contains(t.target) || x(!1);
			}), S(window, "blur", () => x(!1));
		},
		destroy() {
			clearTimeout(c), clearTimeout(d.timer), o?.abort(), a?.destroy(), r?.removeAttribute("data-fruit-context-open");
		}
	};
}
function C() {
	let e, t, n, r, i, a, o;
	return {
		init() {
			e = this.$el;
			let s = e.querySelector("[role=\"tooltip\"]");
			s && (a = m(s, e.firstElementChild));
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
function w() {
	let e;
	return {
		init() {
			let t = this.$el, n = t.querySelector(".f-floating-disclosure__content");
			t.querySelector("summary") && n && (e = h(t, n, {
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
//#region src/js/messages.js
function T(e, t, n, r = {}) {
	return (e.getAttribute(`data-fruit-${t}`) ?? n).replace(/\{(\w+)\}/g, (e, t) => String(r[t] ?? e));
}
//#endregion
//#region src/js/suggestions.js
function E(e, t, { query: n, pick: r, filter: i = !0, exclude: a = () => !1, anchor: o = t, messages: s = {
	label: "label",
	count: "count-message"
} }) {
	let c = new AbortController(), u = (e, t, n, r = {}) => e.addEventListener(t, n, {
		...r,
		signal: c.signal
	}), d = document.createElement("ul");
	d.id = l("fruit-suggestions"), d.className = "f-autocomplete__options", d.setAttribute("role", "listbox"), d.setAttribute("aria-label", T(e, s.label, "Suggestions")), d.hidden = !0;
	let f = document.createElement("span");
	f.className = "f-sr-only", f.setAttribute("role", "status"), (e.querySelector("[data-fruit-ui]") ?? e).append(d, f);
	let p = m(d, o, { stretch: o.tagName !== "TEXTAREA" }), h = -1, g = [], _ = () => [...e.querySelector("datalist")?.options ?? []].filter((e) => !e.disabled && !a(e)), v = (e) => e.label || e.value, y = () => {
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
		if (g = i ? _().filter((e) => e.value.toLocaleLowerCase().startsWith(a) || o(e).some((e) => e.startsWith(a))).sort((e, t) => Number(!v(e).toLocaleLowerCase().startsWith(a)) - Number(!v(t).toLocaleLowerCase().startsWith(a))).slice(0, 8) : _(), !g.length) return f.textContent = T(e, "no-suggestions", "No suggestions"), y();
		d.replaceChildren(...g.map((e, t) => {
			let n = document.createElement("li");
			if (n.id = `${d.id}-${t}`, n.className = "f-autocomplete__option", n.setAttribute("role", "option"), n.textContent = v(e), e.label && e.label !== e.value) {
				let t = document.createElement("span");
				t.className = "f-autocomplete__detail", t.textContent = e.value, n.append(t);
			}
			return n.addEventListener("pointerdown", (e) => e.preventDefault()), n.addEventListener("click", () => x(t)), n;
		})), d.hidden = !1, p.show(), f.textContent = T(e, s.count, "{count} suggestions", { count: g.length }), b(0);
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
//#region src/js/selection.js
function D() {
	let e, t, n, r, i, a, o, s, c, u = [], p = -1, h = !1, g = () => t.selectedOptions[0]?.label || "", _ = () => {
		h = !1, c.hide(), r.hidden = !0, n.setAttribute("aria-expanded", "false"), n.removeAttribute("aria-activedescendant");
	}, v = (e) => {
		p = e, [...r.children].forEach((e, t) => e.setAttribute("aria-selected", String(t === p))), r.children[p] ? (n.setAttribute("aria-activedescendant", r.children[p].id), r.children[p].scrollIntoView({ block: "nearest" })) : n.removeAttribute("aria-activedescendant");
	}, y = (i = "") => {
		if (n.disabled) return;
		let a = e.dataset.fruitSearch === "server";
		if (u = [...t.options].filter((e) => !e.matches(":disabled") && !e.hidden && (a || e.label.toLocaleLowerCase().includes(i.toLocaleLowerCase()))), r.replaceChildren(), u.forEach((e, t) => {
			let n = document.createElement("li");
			n.className = "f-combobox__option", n.id = `${r.id}-${t}`, n.setAttribute("role", "option"), n.textContent = e.label, n.addEventListener("pointerdown", (e) => e.preventDefault()), n.addEventListener("click", () => b(t)), r.append(n);
		}), !u.length) {
			let t = document.createElement("li");
			t.className = "f-combobox__empty", t.setAttribute("role", "presentation"), t.textContent = T(e, "no-matches", "No matches"), r.append(t);
		}
		h = !0, r.hidden = !1, n.setAttribute("aria-expanded", "true"), c.show();
		let o = u.findIndex((e) => e.selected);
		v(u.length ? Math.max(0, o) : -1);
	}, b = (e) => {
		u[e] && (d(t, u[e].value), n.value = g(), n.removeAttribute("aria-invalid"), _(), n.focus());
	};
	return {
		init() {
			e = this.$el, t = e.querySelector("select[data-fruit-control]"), !(!t || t.multiple || t.size > 1) && (n = document.createElement("input"), n.type = "text", n.className = "f-input", n.autocomplete = "off", n.setAttribute("role", "combobox"), n.setAttribute("aria-autocomplete", "list"), n.setAttribute("aria-expanded", "false"), r = document.createElement("ul"), r.id = l("fruit-options"), r.className = "f-combobox__options", r.setAttribute("role", "listbox"), r.hidden = !0, i = this.$el.querySelector("[data-fruit-ui]"), a = !i, i || (i = document.createElement("div"), i.setAttribute("data-fruit-ui", ""), this.$el.append(i)), n.setAttribute("aria-controls", r.id), i.append(n, r), t.hidden = !0, c = m(r, n, { stretch: !0 }), n.value = g(), n.addEventListener("input", (e) => {
				e.isComposing || t.dispatchEvent(new CustomEvent("fruit-suggest", {
					bubbles: !0,
					detail: { query: n.value.trim() }
				})), y(n.value);
			}), n.addEventListener("click", () => y()), n.addEventListener("blur", () => {
				_(), n.value = g();
			}), n.addEventListener("keydown", (e) => {
				e.isComposing || (["ArrowDown", "ArrowUp"].includes(e.key) ? (e.preventDefault(), h ? u.length && v((p + (e.key === "ArrowDown" ? 1 : -1) + u.length) % u.length) : (y(), v(e.key === "ArrowUp" ? u.length - 1 : 0))) : e.key === "Enter" && h && p >= 0 ? (e.preventDefault(), b(p)) : e.key === "Escape" && h ? (e.preventDefault(), e.stopPropagation(), _(), n.value = g()) : e.key === "Tab" && _());
			}), s = (e) => {
				this.$el.contains(e.target) || _();
			}, document.addEventListener("pointerdown", s), o = f(this, t, n, (e) => {
				h && ["value", "reset"].includes(e) && _(), ([
					"initial",
					"value",
					"reset"
				].includes(e) || !h) && (n.value = g()), h && e === "options" && y(n.value);
				for (let e of ["aria-label", "aria-labelledby"]) n.hasAttribute(e) ? r.setAttribute(e, n.getAttribute(e)) : r.removeAttribute(e);
				n.disabled && _();
			}));
		},
		destroy() {
			o?.(), c?.destroy(), document.removeEventListener("pointerdown", s), n?.remove(), r?.remove(), a && i?.remove(), t && (t.hidden = !1);
		}
	};
}
function ee() {
	let e, t, n, r, i, a, o, s, c, l, u, m, h, g = [], _ = () => {
		m && (t.hasAttribute("name") && (u = t.name.replace(/\[\]$/, ""), t.removeAttribute("name")), m.replaceChildren(...g.map((e) => {
			let n = document.createElement("input");
			return n.type = "hidden", n.name = `${u}[]`, n.value = e, n.disabled = t.matches(":disabled"), t.hasAttribute("form") && n.setAttribute("form", t.getAttribute("form")), n;
		})));
	}, v = () => t.value.split(/\r?\n/).map((e) => e.trim()).filter(Boolean), y = (e) => {
		i.textContent = e;
	}, b = (e) => {
		if (!e) return r.focus();
		(e.querySelector("button") || e).focus(), e.contains(document.activeElement) && document.getSelection()?.selectAllChildren(e.firstChild);
	}, x = (n) => {
		let i = g[n];
		d(t, g.filter((e, t) => t !== n).join("\n")), y(T(e, "removed-message", "Removed {value}", { value: i })), r.focus();
	}, S = () => {
		let t = !r.disabled && !r.readOnly, i = JSON.stringify([
			v(),
			t,
			r.disabled
		]);
		if (i === h) return _();
		h = i, g = v();
		let a = n.querySelector(".f-chip:focus-within")?.firstChild.textContent;
		n.querySelectorAll(".f-chip").forEach((e) => e.remove());
		for (let [i, a] of g.entries()) {
			let o = document.createElement("span");
			o.className = "f-chip";
			let s = document.createElement("span");
			if (s.textContent = a, o.append(s), t) {
				let t = document.createElement("button");
				t.type = "button", t.className = "f-chip__remove", t.innerHTML = "<svg class=\"f-icon\" viewBox=\"0 0 24 24\" aria-hidden=\"true\"><path d=\"M18 6 6 18\"/><path d=\"m6 6 12 12\"/></svg>", t.setAttribute("aria-label", T(e, "remove-label", "Remove {value}", { value: a })), t.addEventListener("click", () => x(i)), o.append(t);
			} else r.disabled || (o.tabIndex = -1);
			o.addEventListener("pointerdown", (e) => e.preventDefault()), o.addEventListener("click", (e) => {
				e.target.closest("button") || b(o);
			}), o.addEventListener("keydown", (e) => {
				let a = [...n.querySelectorAll(".f-chip")];
				e.key === "ArrowLeft" || e.key === "ArrowRight" ? (e.preventDefault(), b(a[i + (e.key === "ArrowLeft" === p(n) ? 1 : -1)])) : e.key === "Escape" ? (e.preventDefault(), r.focus()) : (e.key === "Backspace" || e.key === "Delete") && t ? (e.preventDefault(), x(i)) : (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "c" ? document.getSelection()?.isCollapsed && b(o) : (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "x" && t ? (e.preventDefault(), b(o), document.execCommand("copy") && x(i)) : e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && t && r.focus();
			}), o.addEventListener("copy", (e) => {
				e.clipboardData && (e.preventDefault(), e.clipboardData.setData("text/plain", a));
			}), o.addEventListener("focusout", (e) => {
				let t = document.getSelection();
				!o.contains(e.relatedTarget) && t?.anchorNode && o.contains(t.anchorNode) && t.removeAllRanges();
			}), n.insertBefore(o, r);
		}
		a !== void 0 && b([...n.querySelectorAll(".f-chip")].find((e) => e.firstChild.textContent === a)), _();
	}, C = (n) => {
		if (r.disabled || r.readOnly) return !1;
		let i = [...g];
		for (let a of n.split(/[,\n]/).map((e) => e.trim()).filter(Boolean)) {
			let n = {
				value: a,
				error: T(e, "invalid-message", "Check this value before adding it.")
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
			let n = T(e, "length-message", "Use at most {count} characters.", { count: t.maxLength });
			return r.setCustomValidity(n), r.setAttribute("aria-invalid", "true"), y(n), !1;
		}
		return d(t, i.join("\n")), r.value = "", r.setCustomValidity(""), r.removeAttribute("aria-invalid"), y(T(e, "count-message", "{count} items", { count: i.length })), !0;
	};
	return {
		init() {
			e = this.$el, t = e.querySelector("textarea[data-fruit-control]"), t && (n = document.createElement("div"), n.className = "f-token-field__entry", r = document.createElement("input"), r.type = "text", r.autocomplete = "off", r.placeholder = T(e, "placeholder", "Add an item"), i = document.createElement("span"), i.className = "f-sr-only", i.setAttribute("role", "status"), a = this.$el.querySelector("[data-fruit-ui]"), o = !a, a || (a = document.createElement("div"), a.setAttribute("data-fruit-ui", ""), this.$el.append(a)), n.append(r), a.append(n, i), t.hidden = !0, e.dataset.fruitSubmit === "list" && t.name && (u = t.name.replace(/\[\]$/, ""), t.removeAttribute("name"), m = document.createElement("div"), m.hidden = !0, a.append(m)), e.querySelector("datalist") && (l = E(e, r, {
				query: () => r.value.trim() || null,
				pick: (e) => {
					C(e.value), r.focus();
				},
				filter: e.dataset.fruitSearch !== "server",
				exclude: (e) => g.includes(e.value),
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
			}), s = f(this, t, r, (e) => {
				r.readOnly && (r.placeholder = ""), S(), ["value", "reset"].includes(e) && (r.value = "", i.textContent = "");
			}, {
				presentation: n,
				focusRoot: n
			}));
		},
		destroy() {
			s?.(), l?.destroy(), m && (m.remove(), t.name = u), t?.removeEventListener("fruit-token-reset", c), n?.remove(), i?.remove(), o && a?.remove(), t && (t.hidden = !1);
		}
	};
}
//#endregion
//#region src/js/pickers.js
var O = (e) => String(e).padStart(2, "0"), k = (e) => `${String(e.getFullYear()).padStart(4, "0")}-${O(e.getMonth() + 1)}-${O(e.getDate())}`, A = (e) => {
	let t = /^(\d{4,})-(\d{2})-(\d{2})/.exec(e || "");
	return t ? new Date(Number(t[1]), Number(t[2]) - 1, Number(t[3])) : null;
}, j = (e, t) => new Date(e.getFullYear(), e.getMonth(), e.getDate() + t), M = (e, t) => {
	let n = new Date(e.getFullYear(), e.getMonth() + t, 1), r = new Date(n.getFullYear(), n.getMonth() + 1, 0).getDate();
	return n.setDate(Math.min(e.getDate(), r)), n;
}, N = (e, t) => !!(e && t) && k(e) === k(t), P = (e) => e.closest("[lang]")?.lang || navigator.language || "en";
function F(e) {
	try {
		let t = new Intl.Locale(e), n = t.getWeekInfo?.() ?? t.weekInfo;
		if (n?.firstDay) return n.firstDay % 7;
	} catch {}
	return +!/^en(-US|-CA)?$/i.test(e);
}
function te(e, t, n, { onOpen: r, onFocus: i }) {
	let a = m(n, t, { start: !0 }), o = new AbortController(), s = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), c = () => !n.hidden, l = () => {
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
function ne() {
	let e, t, n, r, i, a, o = /* @__PURE__ */ new Date(), s = /* @__PURE__ */ new Date(), c = () => A(t.value), u = () => [A(t.min), A(t.max)], f = (e) => {
		let [t, n] = u();
		return !!(t && e < t || n && e > n);
	}, m = (e) => {
		let [t, n] = u();
		return t && e < t ? t : n && e > n ? n : e;
	}, h = () => {
		let e = P(t);
		r.textContent = new Intl.DateTimeFormat(e, {
			month: "long",
			year: "numeric"
		}).format(o);
		let n = j(o, -((o.getDay() - F(e) + 7) % 7)), a = new Intl.DateTimeFormat(e, { weekday: "narrow" }), l = new Intl.DateTimeFormat(e, { weekday: "long" }), u = new Intl.DateTimeFormat(e, { dateStyle: "full" }), d = document.createElement("tr");
		for (let e = 0; e < 7; e++) {
			let t = j(n, e), r = document.createElement("th");
			r.scope = "col", r.abbr = l.format(t), r.textContent = a.format(t), d.append(r);
		}
		let p = [];
		for (let e = 0; e < 6; e++) {
			let t = document.createElement("tr");
			for (let r = 0; r < 7; r++) {
				let i = j(n, e * 7 + r), a = document.createElement("td");
				a.setAttribute("aria-selected", String(N(i, c())));
				let l = document.createElement("button");
				l.type = "button", l.className = "f-calendar__day", l.tabIndex = N(i, s) ? 0 : -1, l.textContent = String(i.getDate()), l.dataset.date = k(i), l.setAttribute("aria-label", u.format(i)), i.getMonth() !== o.getMonth() && (l.dataset.outside = ""), N(i, /* @__PURE__ */ new Date()) && l.setAttribute("aria-current", "date"), f(i) && l.setAttribute("aria-disabled", "true"), a.append(l), t.append(a);
			}
			p.push(t);
		}
		i.tHead.replaceChildren(d), i.tBodies[0].replaceChildren(...p);
	}, g = (e, t = !0) => {
		s = e, o = new Date(e.getFullYear(), e.getMonth(), 1), h(), t && i.querySelector(`[data-date="${k(e)}"]`)?.focus();
	}, _ = (e) => {
		if (f(e)) return;
		let n = k(e);
		if (t.type === "datetime-local") {
			let e = /* @__PURE__ */ new Date();
			n += `T${t.value.split("T")[1] || `${O(e.getHours())}:${O(e.getMinutes())}`}`;
		}
		d(t, n), a.close(!0);
	}, v = (e, n) => {
		let r = p(t) ? -1 : 1;
		return {
			ArrowLeft: () => j(n, -r),
			ArrowRight: () => j(n, r),
			ArrowUp: () => j(n, -7),
			ArrowDown: () => j(n, 7),
			Home: () => j(n, -((n.getDay() - F(P(t)) + 7) % 7)),
			End: () => j(n, 6 - (n.getDay() - F(P(t)) + 7) % 7),
			PageUp: () => M(n, e.shiftKey ? -12 : -1),
			PageDown: () => M(n, e.shiftKey ? 12 : 1)
		}[e.key]?.();
	};
	return {
		init() {
			if (e = this.$el, t = e.querySelector("input[type=\"date\"], input[type=\"datetime-local\"]"), !t) return;
			n = document.createElement("div"), n.id = l("fruit-calendar"), n.className = "f-calendar", n.setAttribute("role", "dialog"), n.setAttribute("aria-label", T(e, "label", "Choose Date")), n.hidden = !0;
			let u = document.createElement("div");
			u.className = "f-calendar__header", r = document.createElement("div"), r.className = "f-calendar__title", r.id = `${n.id}-title`, r.setAttribute("aria-live", "polite");
			let d = (t, n, r) => {
				let i = document.createElement("button");
				return i.type = "button", i.className = "f-calendar__nav", i.dataset.direction = t, i.setAttribute("aria-label", T(e, n, r)), i.addEventListener("click", () => {
					s = m(M(s, t === "next" ? 1 : -1)), o = new Date(s.getFullYear(), s.getMonth(), 1), h();
				}), i;
			};
			u.append(r, d("previous", "previous-label", "Previous Month"), d("next", "next-label", "Next Month")), i = document.createElement("table"), i.className = "f-calendar__grid", i.setAttribute("role", "grid"), i.setAttribute("aria-labelledby", r.id), i.append(document.createElement("thead"), document.createElement("tbody")), n.append(u, i), (e.querySelector("[data-fruit-ui]") ?? e).append(n), a = te(e, t, n, {
				onOpen: () => g(m(c() ?? /* @__PURE__ */ new Date()), !1),
				onFocus: () => i.querySelector(".f-calendar__day[tabindex=\"0\"]")?.focus()
			}), e.setAttribute("data-ready", ""), a.listen(t, "click", (e) => {
				e.preventDefault(), a.isOpen() || a.open(!1);
			}), a.listen(t, "keydown", (e) => {
				e.altKey && ["ArrowDown", "ArrowUp"].includes(e.key) ? (e.preventDefault(), e.key === "ArrowUp" ? a.close(!0) : a.isOpen() ? i.querySelector(".f-calendar__day[tabindex=\"0\"]")?.focus() : a.open(!0)) : e.key === "Escape" && a.isOpen() && (e.preventDefault(), e.stopPropagation(), a.close(!1));
			}), a.listen(t, "input", () => {
				let e = c();
				a.isOpen() && e && g(e, !1);
			}), a.listen(i, "click", (e) => {
				let t = e.target.closest(".f-calendar__day");
				t && _(A(t.dataset.date));
			}), a.listen(i, "keydown", (e) => {
				let t = e.target.closest(".f-calendar__day");
				if (!t) return;
				let n = v(e, A(t.dataset.date));
				n && (e.preventDefault(), g(n));
			});
		},
		destroy() {
			a?.destroy(), n?.remove(), e?.removeAttribute("data-ready");
		}
	};
}
//#endregion
//#region src/js/history.js
function re({ threshold: e = 160 } = {}) {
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
function ie(e) {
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
function ae() {
	let e, t, n;
	return {
		overflowing: !1,
		showingAll: !1,
		height: 0,
		init() {
			let r = this.$el, i = r.querySelector(":scope > .f-more__content");
			if (!i) return;
			let a = () => {
				let e = getComputedStyle(i), t = parseFloat(e.lineHeight) || parseFloat(e.fontSize) * 1.2, n = parseFloat(getComputedStyle(r).getPropertyValue("--f-more-shown")) || 4, a = ie(i);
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
//#region src/js/autocomplete.js
function oe() {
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
			n = E(e, t, {
				query() {
					return a = i(), a && a.query;
				},
				pick(e) {
					let { start: i, end: o } = a, s = t.value, c = `${e.value}${r() ? " " : ""}`;
					d(t, s.slice(0, i) + c + s.slice(o));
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
//#region src/js/copy.js
async function se(e) {
	if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(e);
	let t = document.createElement("textarea");
	t.value = e, t.setAttribute("readonly", ""), t.style.cssText = "position: fixed; inset-block-start: 0; opacity: 0", document.body.append(t), t.select();
	let n = document.execCommand("copy");
	if (t.remove(), !n) throw Error("FruitUI could not copy to the clipboard.");
}
function ce() {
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
					await se(t), n.dataset.copied = "", a(T(n, "copied-message", "Copied")), r.dispatchEvent(new CustomEvent("fruit-copied", {
						bubbles: !0,
						detail: { value: t }
					}));
				} catch {
					delete n.dataset.copied, a(T(n, "failed-message", "Could not copy"));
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
//#region src/js/splitter.js
function I({ pane: e, variable: t, min: n = 160, max: r = 420, reserve: i = 280, flexible: a, edge: o = "end" }) {
	if (!e || !a || e === a || !/^--f-[\w-]+$/.test(t) || !["start", "end"].includes(o) || ![
		n,
		r,
		i
	].every(Number.isFinite) || n <= 0 || r < n || i <= 0) throw Error("FruitUI splitter requires pane/flexible IDs, a --f- variable, positive bounds and start/end edge.");
	let s, c, l, u, d, f, m, h, g, _, v = (e) => !!e?.getClientRects().length && getComputedStyle(e).display !== "none";
	return {
		init() {
			if (s = this.$el, c = s.closest(".f-workspace"), l = c?.querySelector(`[id="${CSS.escape(e)}"]`), u = c?.querySelector(`[id="${CSS.escape(a)}"]`), !l || !u) throw Error("FruitUI splitter panes must belong to its workspace.");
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
			d = new ResizeObserver(() => {
				this.describe(), this.schedule();
			}), d.observe(c), d.observe(l), d.observe(u), f = new MutationObserver(() => this.schedule()), f.observe(c, { attributes: !0 }), this.describe(), this.schedule();
		},
		bounds() {
			let e = l.getBoundingClientRect().width, t = e + u.getBoundingClientRect().width - i;
			return {
				width: e,
				upper: Math.max(n, Math.floor(Math.min(r, t)))
			};
		},
		schedule() {
			cancelAnimationFrame(m), m = requestAnimationFrame(() => this.update());
		},
		update() {
			if (!v(s) || !v(l) || !v(u)) {
				h && this.cancel();
				return;
			}
			let { width: e, upper: t } = this.bounds();
			(e > t + 1 || e < n - 1) && this.set(e), this.describe();
		},
		describe() {
			if (!v(l) || !v(u)) return;
			let { width: e, upper: t } = this.bounds();
			s.setAttribute("aria-valuemin", Math.round(n)), s.setAttribute("aria-valuemax", Math.floor(t)), s.setAttribute("aria-valuenow", Math.round(e)), s.setAttribute("aria-valuetext", T(s, "value-text", "{count} pixels", { count: Math.round(e) }));
		},
		set(e) {
			let { upper: r } = this.bounds(), i = `${Math.round(Math.max(n, Math.min(r, e)))}px`;
			c.style.getPropertyValue(t) !== i && (c.style.setProperty(t, i), this.schedule());
		},
		start(e) {
			e.button === 0 && v(l) && v(u) && (e.preventDefault(), s.setAttribute("data-pointer", ""), s.focus({ preventScroll: !0 }), h = {
				id: e.pointerId,
				x: e.clientX,
				width: l.getBoundingClientRect().width,
				previous: c.style.getPropertyValue(t)
			}, s.setPointerCapture(e.pointerId), s.setAttribute("data-resizing", ""), c.setAttribute("data-resizing", ""));
		},
		move(e) {
			if (!h || e.pointerId !== h.id) return;
			let t = (p(c) ? -1 : 1) * (o === "start" ? -1 : 1);
			this.set(h.width + (e.clientX - h.x) * t);
		},
		end(e = !0) {
			if (!h) return;
			let { id: t, width: n } = h;
			h = void 0, s.removeAttribute("data-resizing"), c.removeAttribute("data-resizing"), s.hasPointerCapture(t) && s.releasePointerCapture(t), e && Math.abs(l.getBoundingClientRect().width - n) >= 1 && this.commit();
		},
		cancel() {
			h && (h.previous ? c.style.setProperty(t, h.previous) : c.style.removeProperty(t), this.end(!1), this.schedule());
		},
		commit(n = 0) {
			clearTimeout(_), _ = setTimeout(() => {
				v(l) && s.dispatchEvent(new CustomEvent("fruit-resize", {
					bubbles: !0,
					detail: {
						pane: e,
						variable: t,
						value: Math.round(l.getBoundingClientRect().width)
					}
				}));
			}, n);
		},
		key(e) {
			if (e.key !== "Escape" && this.forget(), e.key === "Escape" && h) {
				e.preventDefault(), e.stopPropagation(), this.cancel();
				return;
			}
			let { width: t, upper: r } = this.bounds(), i = (p(c) ? -1 : 1) * (o === "start" ? -1 : 1), a = e.shiftKey ? 32 : 8, s = {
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
			clearTimeout(_), this.end(!1), d?.disconnect(), f?.disconnect(), cancelAnimationFrame(m);
			for (let [e, t] of Object.entries(g)) s.removeEventListener(e, t);
		}
	};
}
//#endregion
//#region src/js/drilldown.js
var L = (e) => !!(e?.isConnected && e.getClientRects().length), R = "a:is(.f-form-row--link, .f-sidebar__item, .f-item-row)", z = `${R}[aria-current]:not([aria-current="false"])`, B = (e) => [...e.querySelectorAll(z)].map((e) => e.getAttribute("href")), V = (e) => [...e.querySelectorAll(".f-drilldown__column")].map((e) => `${e.getAttribute("aria-labelledby")} ${e.classList.contains("f-drilldown__column--optional")}`), H = (e) => {
	for (let t of e.querySelectorAll(".f-drilldown__column")) {
		let e = t.querySelector(z), n = e?.closest(".f-pane__scroll, .f-pane--scroll");
		if (!n || !t.contains(n) || !L(e)) continue;
		let r = n.getBoundingClientRect(), i = e.getBoundingClientRect();
		i.top >= r.top && i.bottom <= r.bottom || (n.scrollTop += i.top + i.height / 2 - (r.top + r.height / 2));
	}
};
function le() {
	let e, t;
	return {
		init() {
			let n = this.$el, r = B(n), i = JSON.stringify([r, V(n)]), a = n.getAttribute("aria-busy") === "true", o = () => {
				t = null;
				let e = a;
				a &&= n.getAttribute("aria-busy") === "true";
				let o = r;
				r = B(n);
				let s = JSON.stringify([r, V(n)]);
				if (s === i || (i = s, H(n), e)) return;
				let c = document.activeElement;
				if (c && c !== document.body && (!n.contains(c) || L(c))) return;
				let l = r.length < o.length && r.every((e, t) => e === o[t]), u = [...n.querySelectorAll(`.f-drilldown__column ${R}[href]`)].filter((e) => L(e) && !e.closest(".f-drilldown__header")).filter((e) => o.includes(e.getAttribute("href"))).at(-1), d = [...n.querySelectorAll(".f-drilldown__title")].filter(L).at(-1);
				(l ? u ?? d : d ?? u)?.focus({ preventScroll: !0 });
			};
			requestAnimationFrame(() => H(n)), e = new MutationObserver(() => {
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
//#region src/js/toast.js
var U = [
	"neutral",
	"success",
	"danger"
], W = (e) => typeof e?.label == "string" && e.label.trim() !== "" && typeof e.run == "function";
function ue(e, { tone: t = "neutral", action: n = null } = {}) {
	if (!U.includes(t)) throw Error(`FruitUI toast tone must be one of: ${U.join(", ")}.`);
	if (n !== null && !W(n)) throw Error("FruitUI toast action must be { label, run } with a label and a function.");
	window.dispatchEvent(new CustomEvent("fruit-toast", { detail: n ? {
		message: e,
		tone: t,
		action: n
	} : {
		message: e,
		tone: t
	} }));
}
function de({ duration: e = 4e3, message: t = null, tone: n = "neutral", action: r = !1 } = {}) {
	if (!Number.isFinite(e) || e < 0) throw Error("FruitUI Toast duration must be a nonnegative number of milliseconds.");
	let i, a, o = null, s = e, c = new AbortController(), l = () => {
		clearTimeout(i), i = void 0;
	}, u = (t) => t === "danger" ? e * 2 : e;
	return {
		notice: "",
		showAction: !1,
		actionLabel: "",
		init() {
			let e = { signal: c.signal };
			this.$el.classList.contains("f-toast") && typeof this.$el.showPopover == "function" && (this.$el.popover = "manual"), this.$el.setAttribute("aria-live", "polite"), window.addEventListener("fruit-toast", (e) => this.notify(e.detail?.message ?? "", e.detail?.tone, e.detail?.action ?? !1), e);
			for (let t of ["mouseenter", "focusin"]) this.$el.addEventListener(t, () => this.pauseNotice(), e);
			for (let t of ["mouseleave", "focusout"]) this.$el.addEventListener(t, () => this.resumeNotice(), e);
			this.$el.addEventListener("click", (e) => {
				e.target.closest(".f-toast__action, a, button, input, select, textarea") || String(window.getSelection?.() ?? "") || this.dismissNotice();
			}, e), window.addEventListener("keydown", (e) => {
				e.key === "Escape" && !e.defaultPrevented && this.notice && (this.$el.contains(e.target) || !e.target.closest?.("dialog[open], :popover-open")) && (e.preventDefault(), this.dismissNotice());
			}, e), t && this.notify(t, n, r);
		},
		notify(e, t = "neutral", n = !1) {
			l(), U.includes(t) || (t = "neutral"), this.$el.setAttribute("aria-live", t === "danger" ? "assertive" : "polite"), t === "neutral" ? delete this.$el.dataset.tone : this.$el.dataset.tone = t, this.notice = String(e), this.showAction = n === !0 && !!this.notice, o = W(n) && this.notice ? n.run : null, this.actionLabel = o ? n.label : "", s = u(t), this.$el.popover && (this.$el.matches(":popover-open") && this.$el.hidePopover(), this.$el.showPopover()), this.resumeNotice();
		},
		runAction() {
			let e = o;
			this.dismissNotice(), e?.();
		},
		dismissNotice() {
			l(), this.notice = "", this.showAction = !1, this.actionLabel = "", o = null, s = 0, this.$el.popover && this.$el.matches(":popover-open") && this.$el.hidePopover();
		},
		pauseNotice() {
			i !== void 0 && (s = Math.max(0, s - (performance.now() - a)), l());
		},
		resumeNotice() {
			this.notice && e && i === void 0 && (a = performance.now(), i = setTimeout(() => this.dismissNotice(), s));
		},
		destroy() {
			l(), c.abort();
		}
	};
}
//#endregion
//#region src/js/confirm.js
var G = ["default", "danger"];
function fe({ title: e, message: t = "", confirm: n, cancel: r, tone: i = "default" } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI confirm needs a title.");
	if (!G.includes(i)) throw Error(`FruitUI confirm tone must be one of: ${G.join(", ")}.`);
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
function pe() {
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
//#region src/js/remote-dialog.js
var me = ["medium", "large"], he = ["closerequest", "any"], K = (e, t) => document.querySelector("template[data-fruit-remote-dialog]")?.getAttribute(`data-fruit-${e}`) ?? t;
function ge(e, t, n) {
	let r = l("fruit-dialog"), i = document.createElement("dialog");
	i.className = `f-dialog f-dialog--scroll${t === "large" ? " f-dialog--large" : ""}`, n === "any" && i.setAttribute("closedby", "any"), document.body.closest(".fruit-ui") || i.classList.add("fruit-ui"), i.setAttribute("aria-labelledby", `${r}-title`), i.innerHTML = `<header class="f-dialog__header f-dialog__header--truncate"><h2 id="${r}-title"></h2><button class="f-button f-button--ghost f-button--icon" type="button" data-fruit-dialog-close><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button></header><div class="f-dialog__body"></div>`;
	let a = i.querySelector("h2");
	return a.textContent = e, a.addEventListener("pointerenter", () => {
		a.scrollWidth > a.clientWidth ? a.title = e : a.removeAttribute("title");
	}), i.querySelector("[data-fruit-dialog-close]").setAttribute("aria-label", K("close-label", "Close")), i;
}
function _e() {
	let e = document.createElement("p");
	e.className = "f-sr-only", e.setAttribute("role", "status"), e.textContent = K("loading-label", "Loading…");
	let t = document.createElement("div");
	return t.className = "f-skeleton", t.setAttribute("aria-hidden", "true"), t.innerHTML = "<div class=\"f-skeleton__line\"></div>".repeat(4), [e, t];
}
function ve({ title: e, html: t, url: n, size: r = "medium", closedBy: i = "closerequest", trigger: a = null } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI dialog needs a title.");
	if (t === void 0 == (n === void 0)) throw Error("FruitUI dialog needs either html or url.");
	if (!me.includes(r)) throw Error(`FruitUI dialog size must be one of: ${me.join(", ")}.`);
	if (!he.includes(i)) throw Error(`FruitUI dialog closedBy must be one of: ${he.join(", ")}.`);
	let o = ge(e, r, i), s = o.querySelector(".f-dialog__body"), c = document.activeElement, l = new AbortController(), u, d, f, p = new Promise((e, t) => (u = e, d = t)), m = new Promise((e) => f = e);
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
		s.setAttribute("aria-busy", "true"), s.replaceChildren(..._e());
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
			i.className = "f-error", i.setAttribute("role", "alert"), i.textContent = K("error-message", "Could not load this content.");
			let a = document.createElement("button");
			a.type = "button", a.className = "f-button", a.textContent = K("retry-label", "Try Again"), a.addEventListener("click", g);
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
function ye(e = document) {
	let t = (e) => {
		let t = e.target.closest?.("[data-fruit-dialog-url]");
		if (!t || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
		let n = t.dataset.fruitDialogUrl, r = (n && n !== "data-fruit-dialog-url" ? n : "") || t.getAttribute("href");
		r && (e.preventDefault(), ve({
			url: r,
			title: t.dataset.fruitDialogTitle || t.textContent.trim(),
			size: t.dataset.fruitDialogSize || "medium",
			trigger: t
		}));
	};
	return e.addEventListener("click", t), () => e.removeEventListener("click", t);
}
//#endregion
//#region src/js/busy.js
var be = ".f-button:is([aria-busy=\"true\"], [data-loading])";
function xe(e = document) {
	let t = (e) => {
		e.target.closest?.(be) && (e.preventDefault(), e.stopImmediatePropagation());
	};
	return e.addEventListener("click", t, !0), () => e.removeEventListener("click", t, !0);
}
//#endregion
//#region src/js/dialog.js
function Se(e = window) {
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
function Ce(e = document) {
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
//#region src/js/disabled.js
var we = ":is(.f-button, .f-menu-item, .f-tab, summary)[aria-disabled=\"true\"]";
function Te(e = document) {
	let t = (e) => {
		e.target.closest?.(we) && (e.preventDefault(), e.stopImmediatePropagation());
	};
	return e.addEventListener("click", t, !0), () => e.removeEventListener("click", t, !0);
}
//#endregion
//#region src/js/listen.js
var Ee = !1;
function De() {
	Ee || typeof window > "u" || (Ee = !0, Se(window), ye(document), Ce(document), xe(document), Te(document));
}
//#endregion
//#region src/preact/index.js
var q = [
	"blue",
	"purple",
	"pink",
	"red",
	"orange",
	"yellow",
	"green",
	"graphite"
], J = (...e) => e.filter(Boolean).join(" ") || void 0;
function Y(e, t, n, r) {
	if (!r.includes(n)) throw Error(`FruitUI ${e} ${t} must be one of: ${r.join(", ")}.`);
}
function X(e) {
	return e == null ? null : a`<kbd class="f-menu-item__shortcut" aria-hidden="true">${e}</kbd>`;
}
function Z(t, n, i) {
	let a = r(i);
	a.current = i, e(() => o(t.current, n, { onChange: (e, t) => a.current?.(e, t) }).destroy, [n]);
}
function Q(t, n, a, s = e) {
	let [c, l] = i(a), u = r(null);
	return s(() => {
		let e = o(t.current, n, { onChange: (e, t) => l((n) => e in n && n[e] !== t ? {
			...n,
			[e]: t
		} : n) });
		return u.current = e.state, () => {
			u.current = null, e.destroy();
		};
	}, [n]), [c, u];
}
function Oe({ variant: e = "default", size: t = "regular", type: n = "button", class: r, children: i, ...o }) {
	return Y("Button", "variant", e, [
		"default",
		"primary",
		"danger",
		"ghost"
	]), Y("Button", "size", t, [
		"small",
		"regular",
		"large"
	]), Y("Button", "type", n, [
		"button",
		"submit",
		"reset"
	]), a`<button
    type=${n}
    class=${J("f-button", e !== "default" && `f-button--${e}`, t !== "regular" && `f-button--${t}`, r)}
    ...${o}
  >
    ${i}
  </button>`;
}
function ke({ tone: e = "neutral", variant: t = "filled", dot: n = !1, class: r, children: i, ...o }) {
	Y("Badge", "tone", e, [
		"neutral",
		"accent",
		"success",
		"warning",
		"danger"
	]), Y("Badge", "variant", t, [
		"filled",
		"outline",
		"dot"
	]);
	let s = e !== "neutral" && `f-badge--${e}`;
	if (t === "dot") {
		let e = String(i ?? "").trim();
		return a`<span
      role="img"
      aria-label=${e}
      title=${e}
      class=${J("f-badge", s, "f-badge--dot", r)}
      ...${o}
    ></span>`;
	}
	return a`<span
    class=${J("f-badge", s, t === "outline" && "f-badge--outline", r)}
    ...${o}
    >${n && a`<span class="f-badge__dot" aria-hidden="true"></span>`}${i}</span
  >`;
}
function Ae({ remove: e = null, slots: t = {}, class: n, children: r, ...i }) {
	let { class: o, ...s } = t.remove ?? {};
	return a`<span class=${J("f-chip", n)} ...${i}
    ><span>${r}</span>${e != null && a`<button type="button" class=${J("f-chip__remove", o)} aria-label=${e} ...${s}>
        <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
          <path d="M18 6 6 18" />
          <path d="m6 6 12 12" />
        </svg>
      </button>`}</span
  >`;
}
function je({ children: e, ...t }) {
	return a`<label class="f-check"
    ><input type="checkbox" role="checkbox" ...${t} /><span>${e}</span></label
  >`;
}
function Me({ selection: t = "none", class: n, children: i, ...c }) {
	Y("ItemList", "selection", t, ["none", "multiple"]);
	let l = r(), u = t === "multiple";
	return e(() => u ? o(l.current, s).destroy : void 0, [u]), a`<ul
    role="list"
    ref=${l}
    class=${J("f-item-list", n)}
    data-fruit-selection=${u ? "multiple" : void 0}
    ...${c}
  >
    ${i}
  </ul>`;
}
function Ne({ variant: e = "quiet", current: t = !1, mark: n = null, markLabel: r = null, unread: i = !1, unreadLabel: o = "Unread", title: s, leading: c, trailing: l, subtitle: u, preview: d, meta: f, slots: p = {}, class: m, children: h, ...g }) {
	if (Y("ItemLink", "variant", e, ["quiet", "filled"]), typeof g.href != "string") throw Error("FruitUI ItemLink needs an href.");
	if (n !== null && (Y("ItemLink", "mark", n, q), typeof r != "string" || !r.trim())) throw Error("FruitUI mark needs a markLabel naming it, such as the mailbox, so color is never the only cue.");
	if (typeof i != "boolean") throw Error("FruitUI unread must be a boolean.");
	let _ = (e, t, n) => n == null || n === !1 ? null : a`<span ...${p[e]} class=${J(t, p[e]?.class)}>${n}</span>`;
	return a`<a
    aria-current=${t ? "page" : void 0}
    data-fruit-mark=${n ?? void 0}
    data-unread=${i ? "" : void 0}
    class=${J("f-item-row", e === "filled" && "f-item-row--filled", m)}
    ...${g}
    >${_("leading", "f-item-row__leading", c)}<span class="f-item-row__top"
      ><span class="f-item-row__title">${s ?? h}</span>${_("trailing", "f-item-row__time", l)}${i && a`<span class="f-item-row__unread" aria-hidden="true"></span><span class="f-sr-only">${o}</span>`}</span
    >${_("subtitle", "f-item-row__subtitle", u)}${_("preview", "f-item-row__preview", d)}${_("meta", "f-item-row__meta", f)}${n !== null && a`<span class="f-sr-only">${r}</span>`}</a
  >`;
}
function Pe({ leading: e, selection: t, class: n, children: r, ...i }) {
	return a`<div class=${J("f-list-header", n)} ...${i}>
    ${e != null && a`<div class="f-list-header__leading">${e}</div>`}
    <div class="f-list-header__tools">${r}</div>
    ${t}
  </div>`;
}
function Fe({ count: e = 0, template: t = ":count selected", label: n = "Selection", class: r, children: i, ...o }) {
	let s = t.split("|"), c = document.documentElement.lang || navigator.language || "en", l = s.length > 1 && new Intl.PluralRules(c).select(e) !== "one" ? s[1] : s[0];
	return a`<div
    role="region"
    aria-label=${n}
    class=${J("f-selection-bar", r)}
    data-count=${e}
    hidden=${e === 0}
    ...${o}
  >
    <span class="f-selection-bar__count" role="status">${l.trim().replace(":count", String(e))}</span>
    ${i}
  </div>`;
}
function Ie({ title: e = "Actions", placement: t = "below", trigger: n, triggerProps: i = {}, class: o, children: s, ...c }) {
	Y("Menu", "placement", t, ["below", "above"]);
	let l = r();
	Z(l, x);
	let { class: u, ...d } = i;
	return a`<details
    ref=${l}
    class=${J("f-menu", t === "above" && "f-menu--above", o)}
    ...${c}
  >
    <summary role="button" aria-haspopup="menu" class=${J("f-button", u)} ...${d}>
      ${n ?? a`${e}<span class="f-menu__chevron" aria-hidden="true"></span>`}
    </summary>
    <div class="f-menu__items" role="menu" aria-label=${e}>${s}</div>
  </details>`;
}
function Le({ variant: e = "default", shortcut: t = null, class: n, children: r, ...i }) {
	return Y("MenuItem", "variant", e, ["default", "danger"]), a`<button
    type="button"
    role="menuitem"
    tabindex="-1"
    class=${J("f-menu-item", e === "danger" && "f-menu-item--danger", n)}
    ...${i}
  >
    ${r}${X(t)}
  </button>`;
}
function Re({ shortcut: e = null, class: t, children: n, ...r }) {
	if (typeof r.href != "string") throw Error("FruitUI MenuLink needs an href.");
	return a`<a role="menuitem" tabindex="-1" class=${J("f-menu-item", t)} ...${r}
    >${n}${X(e)}</a
  >`;
}
function ze(e, { checked: t = !1, shortcut: n = null, class: r, children: i, ...o }) {
	if (typeof t != "boolean") throw Error("FruitUI menu choices are checked or not: a boolean.");
	return a`<button
    type="button"
    role=${e}
    aria-checked=${t ? "true" : "false"}
    tabindex="-1"
    class=${J("f-menu-item", r)}
    ...${o}
  >
    ${i}${X(n)}
  </button>`;
}
var Be = (e) => ze("menuitemradio", e), Ve = (e) => ze("menuitemcheckbox", e);
function He({ label: e, class: t, children: n, ...r }) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI MenuGroup needs a label.");
	return a`<div role="group" aria-label=${e} class=${J("f-menu__group", t)} ...${r}>
    <div class="f-menu__group-label" aria-hidden="true">${e}</div>
    ${n}
  </div>`;
}
function Ue({ class: e, ...t }) {
	return a`<div role="separator" class=${J("f-menu__separator", e)} ...${t}></div>`;
}
function We({ title: e = "Actions", targets: t = null, onTarget: n, class: i, children: o, ...s }) {
	let c = r();
	return Z(c, S, (e, t) => {
		e === "target" && n?.(t);
	}), a`<div
    ref=${c}
    role="menu"
    aria-label=${e}
    class=${J("f-menu__items", "f-context-menu", i)}
    data-fruit-targets=${t ?? void 0}
    hidden
    ...${s}
  >
    ${o}
  </div>`;
}
function Ge({ icon: e, title: t, actions: n, class: r, children: i, ...o }) {
	return a`<div class=${J("f-empty-state", r)} ...${o}>
    ${e != null && a`<span class="f-empty-state__icon">${e}</span>`}
    ${t != null && a`<div class="f-empty-state__title">${t}</div>`}
    <div class="f-empty-state__description">${i}</div>
    ${n != null && a`<div class="f-empty-state__actions">${n}</div>`}
  </div>`;
}
function Ke({ src: e = null, label: t = null, class: n, children: r, ...i }) {
	let o = typeof t == "string" && t.trim() !== "";
	return e == null ? a`<span
    class=${J("f-avatar", n)}
    role=${o ? "img" : void 0}
    aria-label=${o ? t : void 0}
    aria-hidden=${o ? void 0 : "true"}
    ...${i}
    >${r}</span
  >` : a`<span class=${J("f-avatar", n)} aria-hidden=${o ? void 0 : "true"} ...${i}
      ><img src=${e} alt=${o ? t : ""}
    /></span>`;
}
function qe({ heading: e, class: t, children: n, ...r }) {
	return a`<h3 class="f-notifications__heading">${e}</h3>
    <ol class=${J("f-notifications", t)} aria-label=${e} ...${r}>
      ${n}
    </ol>`;
}
function Je({ avatar: e, meta: t, badge: n, slots: r = {}, children: i, ...o }) {
	if (typeof o.href != "string") throw Error("FruitUI Notification needs an href.");
	return a`<li class="f-notifications__item">
    ${e}<a ...${o}>${i}${t != null && t !== !1 && a`<small>${t}</small>`}</a>${n != null && n !== !1 && a`<span ...${r.badge} class=${J("f-badge", r.badge?.class)}>${n}</span>`}
  </li>`;
}
function Ye({ tone: e = "info", icon: t, actions: n, class: r, children: i, ...o }) {
	return Y("Alert", "tone", e, [
		"info",
		"success",
		"warning",
		"danger"
	]), a`<div class=${J("f-alert", `f-alert--${e}`, r)} ...${o}>
    ${t != null && a`<span class="f-alert__icon" aria-hidden="true">${t}</span>`}
    <div class="f-alert__body">${i}</div>
    ${n != null && a`<div class="f-alert__actions">${n}</div>`}
  </div>`;
}
function Xe({ tone: e = "neutral", align: t = "center", class: n, children: r, ...i }) {
	Y("Divider", "tone", e, ["neutral", "accent"]), Y("Divider", "align", t, ["center", "start"]);
	let o = typeof r == "string" ? r.trim() : "", s = r != null && r !== !1 && o !== "" ? r : null;
	if (s == null && r != null && typeof r != "string") throw Error("FruitUI Divider text is a string, so it names the separator.");
	return a`<div
    role="separator"
    aria-label=${i["aria-label"] ?? (o || void 0)}
    class=${J("f-divider", e === "accent" && "f-divider--accent", t === "start" && "f-divider--start", n)}
    ...${i}
  >
    ${s != null && a`<span aria-hidden="true">${s}</span>`}
  </div>`;
}
function Ze({ class: e, ...t }) {
	return a`<span class=${J("f-spinner", e)} aria-hidden="true" ...${t}></span>`;
}
function Qe({ title: e, variant: t = "box", class: n, children: r, ...i }) {
	return Y("Disclosure", "variant", t, ["box", "quiet"]), a`<details class=${J("f-disclosure", t === "quiet" && "f-disclosure--quiet", n)} ...${i}>
    <summary>${e}</summary>
    <div>${r}</div>
  </details>`;
}
function $e({ showLabel: e = "Show More", hideLabel: t = "Show Less", class: n, children: i, ...o }) {
	let s = r(), [c, l] = Q(s, ae, {
		overflowing: !1,
		showingAll: !1,
		height: 0
	});
	return a`<div
    ref=${s}
    class=${J("f-more", n)}
    data-overflowing=${c.overflowing ? "" : void 0}
    style=${{ "--f-more-height": `${c.height}px` }}
    ...${o}
  >
    <div class="f-more__content">${i}</div>
    <button
      type="button"
      class="f-more__toggle"
      aria-expanded=${c.showingAll ? "true" : "false"}
      onClick=${() => l.current?.toggle()}
    >
      <span class="f-more__show">${e}</span><span class="f-more__hide">${t}</span
      ><svg class="f-icon f-more__chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6" /></svg>
    </button>
  </div>`;
}
function et({ open: t = !1, onClose: n, size: i = "medium", class: o, children: s, ...c }) {
	Y("Dialog", "size", i, ["medium", "large"]);
	let l = r(), u = r(n);
	return u.current = n, e(() => {
		let e = l.current, t = () => u.current?.(e.returnValue);
		return e.addEventListener("close", t), () => {
			e.removeEventListener("close", t), e.open && e.close();
		};
	}, []), e(() => {
		let e = l.current;
		t && !e.open ? (e.returnValue = "", e.showModal()) : !t && e.open && e.close();
	}, [t]), a`<dialog ref=${l} class=${J("f-dialog", i === "large" && "f-dialog--large", o)} ...${c}>
    ${s}
  </dialog>`;
}
function tt({ duration: e = 4e3, message: i = null, tone: o = null, class: s, ...c }) {
	let l = r(), [{ notice: u, actionLabel: d }, f] = Q(l, n(() => () => de({
		duration: e,
		message: i,
		tone: o ?? "neutral"
	}), []), {
		notice: "",
		actionLabel: ""
	}, t), p = (e) => e ? void 0 : "display: none";
	return a`<div
    ref=${l}
    role="status"
    aria-live="polite"
    class=${J("f-toast", s)}
    style=${p(u)}
    ...${c}
  >
    <span>${u}</span>
    <div class="f-toast__action" style=${p(d)}>
      <button
        type="button"
        class="f-button f-button--ghost f-button--small"
        onClick=${() => f.current.runAction()}
      >
        ${d}
      </button>
    </div>
  </div>`;
}
function nt({ id: e = "fruit-confirm", confirmLabel: n = "OK", cancelLabel: i = "Cancel", class: o, ...s }) {
	let c = r(), [{ request: l }] = Q(c, pe, { request: {
		title: "",
		message: "",
		confirm: "",
		cancel: "",
		tone: "default"
	} }, t);
	return a`<dialog
    ref=${c}
    role="alertdialog"
    id=${e}
    aria-labelledby=${`${e}-title`}
    aria-describedby=${`${e}-message`}
    data-fruit-confirm-label=${n}
    data-fruit-cancel-label=${i}
    class=${J("f-dialog", "f-confirm", o)}
    ...${s}
  >
    <form method="dialog">
      <div class="f-confirm__body">
        <h2 class="f-confirm__title" id=${`${e}-title`}>${l.title}</h2>
        <p class="f-confirm__message" id=${`${e}-message`} hidden=${!l.message}>${l.message}</p>
      </div>
      <div class="f-confirm__actions">
        <button class="f-button" type="submit" value="cancel">${l.cancel}</button>
        <button
          class=${`f-button f-button--${l.tone === "danger" ? "danger" : "primary"}`}
          type="submit"
          value="confirm"
        >
          ${l.confirm}
        </button>
      </div>
    </form>
  </dialog>`;
}
function rt({ closeLabel: e = "Close", loadingLabel: t = "Loading…", errorMessage: n = "Could not load this content.", retryLabel: r = "Try Again" }) {
	return a`<template
    data-fruit-remote-dialog
    data-fruit-close-label=${e}
    data-fruit-loading-label=${t}
    data-fruit-error-message=${n}
    data-fruit-retry-label=${r}
  ></template>`;
}
var it = {
	copy: "Copy",
	copied: "Copied",
	failed: "Could not copy"
};
function at({ value: e = "", variant: t = "default", size: n = "regular", messages: i = {}, class: o, children: s, ...c }) {
	Y("CopyButton", "variant", t, [
		"default",
		"primary",
		"ghost"
	]), Y("CopyButton", "size", n, [
		"small",
		"regular",
		"large"
	]);
	let l = r();
	Z(l, ce);
	let u = {
		...it,
		...i
	}, d = s == null || s === !1 || s === "";
	return a`<span
    ref=${l}
    class="f-copy"
    data-fruit-copied-message=${u.copied}
    data-fruit-failed-message=${u.failed}
  >
    <button
      type="button"
      data-fruit-copy=${e}
      aria-label=${d ? u.copy : void 0}
      class=${J("f-button", t !== "default" && `f-button--${t}`, n !== "regular" && `f-button--${n}`, d && "f-button--icon", o)}
      ...${c}
    >
      <svg class="f-icon f-copy__icon" viewBox="0 0 24 24" aria-hidden="true">
        <rect width="14" height="14" x="8" y="8" rx="2" ry="2" />
        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" />
      </svg>
      <svg class="f-icon f-copy__done-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
      ${!d && a`<span class="f-copy__label">${s}</span><span class="f-copy__done">${u.copied}</span>`}
    </button>
    <span class="f-sr-only" role="status"></span>
  </span>`;
}
function ot({ class: e, children: t, ...n }) {
	return a`<section class=${J("f-card", e)} ...${n}>${t}</section>`;
}
function st({ text: e, textId: t, class: n, children: i, ...o }) {
	if (e == null || String(e).trim() === "" || typeof t != "string" || t === "" || /\s/.test(t)) throw Error("FruitUI Tooltip requires text and a textId that its trigger references with aria-describedby.");
	let s = r();
	return Z(s, C), a`<span ref=${s} class=${J("f-tooltip", n)} ...${o}
    >${i}<span class="f-tooltip__text" role="tooltip" id=${t}>${e}</span></span
  >`;
}
function ct({ legend: e, legendHidden: t = !1, class: n, children: r, ...i }) {
	if (e == null || String(e).trim() === "") throw Error("FruitUI Segmented requires a legend.");
	return Y("Segmented", "legendHidden", t, [!0, !1]), a`<fieldset class=${J("f-fieldset", n)} ...${i}>
    <legend class=${t ? "f-sr-only" : void 0}>${e}</legend>
    <div class="f-segmented">${r}</div>
  </fieldset>`;
}
function lt({ children: e, ...t }) {
	return a`<label><input type="radio" ...${t} /><span>${e}</span></label>`;
}
function ut({ class: e, children: t, ...n }) {
	return a`<table class=${J("f-table", e)} ...${n}>
    ${t}
  </table>`;
}
function dt({ class: e, children: t, ...n }) {
	return a`<dl class=${J("f-description-list", e)} ...${n}>${t}</dl>`;
}
var ft = {
	label: "Pagination",
	range: ":first–:last of :total",
	previous: "Previous",
	next: "Next",
	page: "Page :page"
}, pt = (e, t) => Object.entries(t).reduce((e, [t, n]) => e.split(`:${t}`).join(String(n)), e);
function mt(e, t, n = 3) {
	let r = (e, t) => Array.from({ length: t - e + 1 }, (t, n) => e + n);
	if (t < n * 2 + 8) return r(1, t);
	let i = n + 4;
	return e <= i ? [
		...r(1, i + n),
		null,
		t - 1,
		t
	] : e > t - i ? [
		1,
		2,
		null,
		...r(t - (i + n - 1), t)
	] : [
		1,
		2,
		null,
		...r(e - n, e + n),
		null,
		t - 1,
		t
	];
}
function ht({ page: e = 1, total: t, perPage: n, href: r, onPage: i, messages: o = {}, class: s, ...c }) {
	let l = Math.max(1, Math.ceil(t / n));
	if (l <= 1 && e <= 1) return null;
	let u = {
		...ft,
		...o
	}, d = (e) => (t) => {
		!i || t.button > 0 || t.metaKey || t.ctrlKey || t.shiftKey || t.altKey || (t.preventDefault(), i(e));
	}, f = (e, t, n = {}) => r ? a`<a class="f-button" href=${r(e)} onClick=${d(e)} ...${n}>${t}</a>` : a`<button class="f-button" type="button" onClick=${d(e)} ...${n}>${t}</button>`, p = Math.min(t, (e - 1) * n + 1), m = Math.min(t, e * n);
	return a`<nav class=${J("f-pagination", s)} aria-label=${u.label} ...${c}>
    <span>${pt(u.range, {
		first: p,
		last: m,
		total: t
	})}</span>
    <div class="f-pagination__controls">
      ${e <= 1 ? a`<button class="f-button" type="button" disabled>${u.previous}</button>` : f(e - 1, u.previous, { rel: r ? "prev" : void 0 })}
      ${mt(e, l).map((t, n) => t === null ? a`<span key=${`gap-${n}`} aria-hidden="true">...</span>` : f(t, String(t), {
		key: t,
		"aria-label": pt(u.page, { page: t }),
		"aria-current": t === e ? "page" : void 0
	}))}
      ${e >= l ? a`<button class="f-button" type="button" disabled>${u.next}</button>` : f(e + 1, u.next, { rel: r ? "next" : void 0 })}
    </div>
  </nav>`;
}
function gt({ lines: e = 3, class: t, ...n }) {
	if (!Number.isInteger(e) || e < 1 || e > 20) throw Error("FruitUI Skeleton lines must be a whole number from 1 to 20.");
	return a`<div class=${J("f-skeleton", t)} aria-hidden="true" ...${n}>
    ${Array.from({ length: e }, (e, t) => a`<div key=${t} class="f-skeleton__line"></div>`)}
  </div>`;
}
function _t({ density: e = "comfortable", class: t, children: n, ...r }) {
	return Y("Thread", "density", e, ["comfortable", "compact"]), a`<ol
    role="list"
    class=${J("f-thread", e === "compact" && "f-thread--compact", t)}
    ...${r}
  >
    ${n}
  </ol>`;
}
function vt({ label: t = "Message History", latestLabel: n = "Jump to Latest", handle: i = null, class: o, children: s, ...c }) {
	let l = r(), [u, d] = Q(l, re, { awayFromLatest: !1 });
	return e(() => {
		if (i) return i.current = d.current, () => {
			i.current = null;
		};
	}, [i]), a`<div
    ref=${l}
    role="region"
    tabindex="0"
    aria-label=${t}
    class=${J("f-pane__scroll", "f-history", o)}
    ...${c}
  >
    ${s}
    <button
      type="button"
      class="f-button f-history__latest"
      style=${u.awayFromLatest ? void 0 : { display: "none" }}
      onClick=${() => d.current?.requestLatest()}
    >
      <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
        <path d="M12 5v14" />
        <path d="m19 12-7 7-7-7" /></svg
      >${n}
    </button>
  </div>`;
}
var yt = {
	danger: a`<circle cx="12" cy="12" r="10" /><line x1="12" x2="12" y1="8" y2="12" /><line
      x1="12"
      x2="12.01"
      y1="16"
      y2="16"
    />`,
	warning: a`<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" /><path
      d="M12 9v4"
    /><path d="M12 17h.01" />`,
	neutral: a`<circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" />`
};
function bt({ layout: e = "inline", variant: t = "default", direction: n = "incoming", mine: r = !1, continued: i = !1, datetime: o = null, avatar: s, author: c, meta: l, headers: u, time: d, status: f, original: p, attachments: m, footer: h, actions: g, actionsLabel: _ = "Message actions", slots: v = {}, class: y, children: b, ...x }) {
	if (Y("Message", "layout", e, ["inline", "stacked"]), Y("Message", "variant", t, [
		"default",
		"note",
		"generated"
	]), Y("Message", "direction", n, ["incoming", "outgoing"]), typeof r != "boolean") throw Error("FruitUI message mine must be a boolean.");
	if (typeof i != "boolean") throw Error("FruitUI message continued must be a boolean.");
	if (i && t !== "default") throw Error("FruitUI message continued joins a message to the one before it from the same person; notes and generated text keep their own header.");
	if (r && n !== "outgoing") throw Error("FruitUI message mine marks a sent message; use it with direction=\"outgoing\".");
	let S = (e) => e != null && e !== !1, { tone: C = "neutral", class: w, ...T } = v.status ?? {};
	S(f) && Y("Message status", "tone", C, [
		"neutral",
		"warning",
		"danger"
	]);
	let { label: E, lang: D, class: ee, ...O } = v.original ?? {};
	if (S(p) && (typeof E != "string" || !E.trim())) throw Error("FruitUI message original needs a label naming it, such as label=\"Translated from Danish\" or label=\"Sent in Danish\".");
	let k = (e, t, n, r = "span") => S(n) ? a`<${r} ...${v[e]} class=${J(t, v[e]?.class)}>${n}</${r}>` : null;
	return a`<article
    class=${J("f-message", e === "stacked" && "f-message--stacked", t === "note" && "f-message--note", n === "outgoing" && "f-message--outgoing", t === "generated" && "f-message--generated", r && "f-message--mine", i && "f-message--continued", y)}
    ...${x}
  >
    ${k("avatar", "f-message__avatar", s)}
    <header class="f-message__header">
      <span class="f-message__identity"
        >${S(c) && a`<strong class="f-message__author">${c}</strong>`}${S(l) && a` <small class="f-message__meta">${l}</small>`}${S(u) && a` <span ...${v.headers} class=${J("f-message__headers", v.headers?.class)}
            >${u}</span
          >`}</span
      >
      ${S(d) && a`<time class="f-message__time" datetime=${o ?? void 0}>${d}</time>`}
    </header>
    ${S(f) && a`<div class=${J("f-message__status", w)} data-tone=${C} ...${T}>
        <svg class="f-icon f-message__status-icon" viewBox="0 0 24 24" aria-hidden="true">${yt[C]}</svg
        ><span class="f-message__status-text">${f}</span>
      </div>`}
    <div class="f-message__body">${b}</div>
    ${S(p) && a`<details
        class=${J("f-disclosure", "f-disclosure--quiet", "f-message__original", ee)}
        ...${O}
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
    ${k("attachments", "f-message__attachments", m, "div")}
    ${k("footer", "f-message__footer", h, "footer")}
    ${S(g) && a`<div
        ...${v.actions}
        role="group"
        aria-label=${_}
        class=${J("f-message__actions", v.actions?.class)}
      >
        ${g}
      </div>`}
  </article>`;
}
function xt({ datetime: e = null, icon: t, time: n, actions: r, actionsLabel: i = "Event actions", class: o, children: s, ...c }) {
	return a`<div class=${J("f-message-event", o)} ...${c}>
    ${t != null && a`<span class="f-message-event__icon" aria-hidden="true">${t}</span>`}<span
      class="f-message-event__text"
      >${s}</span
    >${n != null && a`<time class="f-message-event__time" datetime=${e ?? void 0}>${n}</time>`}
    ${r != null && a`<div class="f-message-event__actions" role="group" aria-label=${i}>${r}</div>`}
  </div>`;
}
function St({ thumbnail: e, leading: t, trailing: n, detail: r, actions: i, actionsLabel: o = "Attachment actions", download: s, slots: c = {}, class: l, children: u, ...d }) {
	if (e != null && (t != null || n != null)) throw Error("FruitUI attachment thumbnail replaces the leading and trailing slots; put commands in the actions slot.");
	let f = (e, t, n) => n == null ? null : a`<span ...${c[e]} class=${J(t, c[e]?.class)}>${n}</span>`, p = a`<a
    class=${J("f-attachment", e != null && "f-attachment--thumbnail", l)}
    download=${s === !0 ? "" : s}
    ...${d}
  >
    ${f("thumbnail", "f-attachment__thumbnail", e)}${f("leading", "f-attachment__leading", t)}
    <span class="f-attachment__body"
      >${u}${r != null && a`<small class="f-attachment__detail">${r}</small>`}</span
    >
    ${f("trailing", "f-attachment__trailing", n)}
  </a>`;
	return i == null ? p : a`<span class="f-attachment__frame"
    >${p}<span class="f-attachment__actions" role="group" aria-label=${o}>${i}</span></span
  >`;
}
function Ct({ class: e, children: t, ...n }) {
	let r = t != null && t !== !1 && t !== "";
	return a`<p role="status" class=${J("f-typing", e)} ...${n}>
    ${r && a`<span class="f-typing__dots" aria-hidden="true"><span></span><span></span><span></span></span>${t}`}
  </p>`;
}
function wt({ placement: e = "bottom", class: t, children: n, ...r }) {
	return Y("Composer", "placement", e, ["bottom", "top"]), a`<form class=${J("f-composer", e === "top" && "f-composer--top", t)} ...${r}>
    ${n}
  </form>`;
}
function Tt({ label: e, for: t, layout: n = "stacked", description: r = null, error: i = null, class: o, children: s, ...c }) {
	return Y("Field", "layout", n, [
		"stacked",
		"row",
		"inline"
	]), a`<div
    class=${J("f-field", n === "row" && "f-field--row", n === "inline" && "f-field--inline", o)}
    ...${c}
  >
    <label class="f-label" for=${t}>${e}</label>
    ${s}
    ${r != null && r !== "" && a`<p class="f-help" id=${t ? `${t}-description` : void 0}>${r}</p>`}
    ${i != null && i !== "" && a`<p class="f-error" id=${t ? `${t}-error` : void 0}>${i}</p>`}
  </div>`;
}
function Et({ controlSize: e = "regular", class: t, children: n, ...r }) {
	return Y("Select", "controlSize", e, ["regular", "small"]), a`<select class=${J("f-input", e === "small" && "f-input--small", t)} ...${r}>
    ${n}
  </select>`;
}
function Dt({ search: e = "local", noMatches: t = "No matches", wrapper: n = {}, class: i, children: o, ...s }) {
	Y("Combobox", "search", e, ["local", "server"]);
	let c = r();
	Z(c, D);
	let { class: l, ...u } = n;
	return a`<div
    ref=${c}
    class=${J("f-combobox", l)}
    data-fruit-no-matches=${t}
    data-fruit-search=${e === "server" ? "server" : void 0}
    ...${u}
  >
    <select data-fruit-control class=${J("f-input", i)} ...${s}>
      ${o}
    </select>
    <div data-fruit-ui></div>
  </div>`;
}
var Ot = {
	choose: "Choose Date",
	previous: "Previous Month",
	next: "Next Month"
};
function kt({ type: e = "date", labels: t = {}, wrapper: n = {}, class: i, ...o }) {
	Y("DateField", "type", e, ["date", "datetime-local"]);
	let s = r();
	Z(s, ne);
	let c = {
		...Ot,
		...t
	}, { class: l, ...u } = n;
	return a`<div
    ref=${s}
    class=${J("f-date-picker", l)}
    data-fruit-label=${c.choose}
    data-fruit-previous-label=${c.previous}
    data-fruit-next-label=${c.next}
    ...${u}
  >
    <input type=${e} aria-haspopup="dialog" class=${J("f-input", i)} ...${o} />
    <div data-fruit-ui></div>
  </div>`;
}
var At = (e) => String(e).toLowerCase().normalize("NFKD").replace(/[^\p{L}\p{N}]+/gu, "-").replace(/^-+|-+$/g, "");
function jt({ title: e = null, level: t = 2, footer: n = null, id: r, class: i, children: o, ...s }) {
	Y("FormSection", "level", t, [
		2,
		3,
		4
	]);
	let c = e != null && e !== "" ? `${r ?? `f-section-${At(e)}`}-title` : void 0, l = `h${t}`;
	return a`<section id=${r} class=${J("f-form-section", i)} aria-labelledby=${c} ...${s}>
    ${c && a`<${l} class="f-form-section__title" id=${c}>${e}<//>`}
    <div class="f-form-section__rows">${o}</div>
    ${n != null && n !== "" && a`<p class="f-form-section__footer">${n}</p>`}
  </section>`;
}
function Mt({ description: e = null, id: t, children: n, ...r }) {
	let i = e != null && e !== "" ? `${t ?? "f-choice"}-choice-description` : void 0, o = a`<label class="f-switch">
    <input type="checkbox" role="switch" id=${t} aria-describedby=${i} ...${r} />
    <span>${n}</span>
  </label>`;
	return i ? a`<div class="f-choice">
        ${o}
        <p class="f-help f-choice__description" id=${i}>${e}</p>
      </div>` : o;
}
var Nt = {
	label: "Accent Color",
	blue: "Blue",
	purple: "Purple",
	pink: "Pink",
	red: "Red",
	orange: "Orange",
	yellow: "Yellow",
	green: "Green",
	graphite: "Graphite"
};
function Pt({ name: e = "accent", value: t = "blue", onChange: n, disabled: r = !1, messages: i = {}, class: o, ...s }) {
	Y("AccentPicker", "value", t, q);
	let c = {
		...Nt,
		...i
	};
	return a`<div role="radiogroup" class=${J("f-accent-picker", o)} aria-label=${c.label} ...${s}>
    ${q.map((i) => a`<label key=${i} class="f-accent-picker__option" data-fruit-accent=${i} title=${c[i]}>
          <input
            type="radio"
            name=${e}
            value=${i}
            checked=${t === i}
            disabled=${r}
            onChange=${() => n && n(i)}
          />
          <span class="f-sr-only">${c[i]}</span>
        </label>`)}
  </div>`;
}
var Ft = {
	placeholder: "Add an item",
	removeLabel: "Remove {value}",
	removedMessage: "Removed {value}",
	countMessage: "{count} items",
	invalidMessage: "Check this value before adding it.",
	lengthMessage: "Use at most {count} characters.",
	suggestionsLabel: "Suggestions",
	suggestionsCountMessage: "{count} suggestions",
	noSuggestions: "No suggestions"
}, $ = (e) => `data-fruit-${e.replace(/[A-Z]/g, (e) => `-${e.toLowerCase()}`)}`, It = {
	label: "Suggestions",
	countMessage: "{count} suggestions",
	noSuggestions: "No suggestions"
};
function Lt({ trigger: e = null, options: t = null, messages: n = {}, class: i, children: o, ...s }) {
	if (e != null && !/^[^\s\w]{1,2}$/u.test(e)) throw Error("FruitUI Autocomplete trigger must be one or two punctuation characters, such as @ or :.");
	let c = r();
	Z(c, oe);
	let l = {
		...It,
		...n
	}, u = {};
	for (let e of Object.keys(It)) u[$(e)] = l[e];
	return a`<div
    ref=${c}
    class=${J("f-autocomplete", i)}
    data-fruit-trigger=${e ?? void 0}
    ...${u}
    ...${s}
  >
    ${o} ${t != null && a`<datalist>${t}</datalist>`}
    <div data-fruit-ui></div>
  </div>`;
}
function Rt({ value: t = "", options: n = null, search: i = "local", submit: s = "text", messages: c = {}, wrapper: l = {}, class: u, ...d }) {
	Y("TokenField", "search", i, ["local", "server"]), Y("TokenField", "submit", s, ["text", "list"]);
	let f = r(), p = r();
	e(() => (p.current.value = t, o(f.current, ee).destroy), []);
	let m = {
		...Ft,
		...c
	}, h = {};
	for (let e of [
		"placeholder",
		"removeLabel",
		"removedMessage",
		"countMessage",
		"invalidMessage",
		"lengthMessage"
	]) h[$(e)] = m[e];
	if (n != null) for (let e of [
		"suggestionsLabel",
		"suggestionsCountMessage",
		"noSuggestions"
	]) h[$(e)] = m[e];
	let { class: g, ..._ } = l;
	return a`<div
    ref=${f}
    class=${J("f-token-field", g)}
    data-fruit-submit=${s === "list" ? "list" : void 0}
    data-fruit-search=${n == null ? void 0 : i}
    ...${h}
    ...${_}
  >
    <textarea data-fruit-control ref=${p} class=${J("f-input", u)} ...${d}></textarea>
    ${n != null && a`<datalist>${n}</datalist>`}
    <div data-fruit-ui></div>
  </div>`;
}
function zt({ trigger: e, triggerProps: t = {}, placement: n = "below", class: i, children: o, ...s }) {
	Y("FloatingDisclosure", "placement", n, ["below", "above"]);
	let c = r();
	return Z(c, w), a`<details
    ref=${c}
    class=${J("f-floating-disclosure", n === "above" && "f-floating-disclosure--above", i)}
    ...${s}
  >
    <summary ...${t}>${e}</summary>
    <div class="f-floating-disclosure__content">${o}</div>
  </details>`;
}
function Bt({ label: e = null, wrapper: t = {}, class: n, ...r }) {
	let { class: i, ...o } = t;
	return a`<div class=${J("f-search", i)} ...${o}>
    <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
      <path d="m21 21-4.34-4.34" />
      <circle cx="11" cy="11" r="8" />
    </svg>
    <input type="search" aria-label=${e ?? void 0} class=${J("f-input", n)} ...${r} />
  </div>`;
}
var Vt = [
	"neutral",
	"working",
	"warning",
	"danger"
];
function Ht({ title: e, meta: t = null, dismiss: n = null, status: r = null, statusTone: i = "neutral", translation: o = null, translationLang: s = void 0, translationLabel: c = "Translation", actions: l = null, actionsLabel: u = "Actions", details: d = null, slots: f = {}, showLabel: p = "Show More", hideLabel: m = "Show Less", class: h, children: g, ..._ }) {
	Y("Suggestion", "statusTone", i, Vt);
	let v = (e) => e != null && e !== !1 && e !== "", y = (e, t, n = {}) => {
		let { class: r, ...i } = f[e] ?? {};
		return {
			class: J(t, r),
			...n,
			...i
		};
	};
	return a`<section aria-label=${e} class=${J("f-suggestion", h)} ...${_}>
    <header class="f-suggestion__header">
      <svg class="f-icon f-suggestion__icon" viewBox="0 0 24 24" aria-hidden="true">
        <path
          d="M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z"
        />
        <path d="M20 2v4" />
        <path d="M22 4h-4" />
        <circle cx="4" cy="20" r="2" />
      </svg>
      <strong class="f-suggestion__title">${e}</strong>
      ${v(t) && a`<span ...${y("meta", "f-suggestion__meta")}>${t}</span>`}
      ${v(n) && a`<span ...${y("dismiss", "f-suggestion__dismiss")}>${n}</span>`}
    </header>
    ${v(r) && a`<div ...${y("status", "f-suggestion__status", { "data-tone": i })}>
        <span class="f-spinner f-suggestion__status-spinner" aria-hidden="true"></span>
        <svg
          class="f-icon f-suggestion__status-icon f-suggestion__status-icon--neutral"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <circle cx="12" cy="12" r="10" />
          <path d="M12 16v-4" />
          <path d="M12 8h.01" />
        </svg>
        <svg
          class="f-icon f-suggestion__status-icon f-suggestion__status-icon--warning"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" />
          <path d="M12 9v4" />
          <path d="M12 17h.01" />
        </svg>
        <svg
          class="f-icon f-suggestion__status-icon f-suggestion__status-icon--danger"
          viewBox="0 0 24 24"
          aria-hidden="true"
        >
          <circle cx="12" cy="12" r="10" />
          <line x1="12" x2="12" y1="8" y2="12" />
          <line x1="12" x2="12.01" y1="16" y2="16" />
        </svg>
        <span class="f-suggestion__status-text">${r}</span>
      </div>`}
    ${v(g) && a`<div class="f-skeleton f-suggestion__placeholder" aria-hidden="true">
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
        </div>
        <div class="f-suggestion__body f-prose">${g}</div>`}
    ${v(o) && a`<div ...${y("translation", "f-suggestion__translation", { lang: s })}>
        <svg class="f-icon f-suggestion__translation-icon" viewBox="0 0 24 24" aria-hidden="true">
          <path d="m5 8 6 6" />
          <path d="m4 14 6-6 2-3" />
          <path d="M2 5h12" />
          <path d="M7 2h1" />
          <path d="m22 22-5-10-5 10" />
          <path d="M14 18h6" />
        </svg>
        <span class="f-sr-only">${c}</span>
        <div class="f-suggestion__translation-text f-prose">${o}</div>
      </div>`}
    ${v(l) && a`<div role="group" aria-label=${u} ...${y("actions", "f-suggestion__actions")}>${l}</div>`}
    ${v(d) && a`<div ...${y("details", "f-suggestion__details")}>
        <${$e} showLabel=${p} hideLabel=${m}>${d}<//>
      </div>`}
  </section>`;
}
function Ut({ frame: e = "card", class: t, children: n, ...r }) {
	return Y("Workspace", "frame", e, ["card", "fill"]), a`<section class=${J("f-workspace", e === "fill" && "f-workspace--fill", t)} ...${r}>
    ${n}
  </section>`;
}
function Wt({ pane: e, flexible: t, variable: i, min: o = 160, max: s = 420, reserve: c = 280, edge: l = "end", valueText: u = "{count} pixels", class: d, ...f }) {
	if (!f["aria-label"] && !f["aria-labelledby"]) throw Error("FruitUI Splitter needs aria-label or aria-labelledby.");
	let p = r();
	return Z(p, n(() => {
		let n = {
			pane: e,
			flexible: t,
			variable: i,
			min: o,
			max: s,
			reserve: c,
			edge: l
		};
		return I(n), () => I(n);
	}, [
		e,
		t,
		i,
		o,
		s,
		c,
		l
	])), a`<div
    ref=${p}
    class=${J("f-splitter", d)}
    data-fruit-value-text=${u}
    ...${f}
    role="separator"
    tabindex="0"
    aria-orientation="vertical"
    aria-controls=${e}
    data-edge=${l}
  ></div>`;
}
function Gt({ class: e, children: t, ...n }) {
	let i = r();
	return Z(i, le), a`<div ref=${i} class=${J("f-drilldown", e)} ...${n}>${t}</div>`;
}
function Kt({ title: e, optional: t = !1, back: n = null, actions: r = null, id: i, class: o, children: s, ...c }) {
	Y("DrilldownColumn", "optional", t, [!0, !1]);
	let l = typeof e == "string" ? e.trim() : "";
	if (l === "") throw Error("FruitUI DrilldownColumn requires a title that names its level.");
	let u = (i ?? "f-level-" + l.normalize("NFKD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "")) + "-title";
	return a`<section
    id=${i}
    class=${J("f-drilldown__column", t && "f-drilldown__column--optional", o)}
    ...${c}
    aria-labelledby=${u}
  >
    <header class="f-drilldown__header">
      ${n}
      <h2 class="f-drilldown__title" id=${u} tabindex="-1">${e}</h2>
      ${r != null && a`<div class="f-drilldown__actions">${r}</div>`}
    </header>
    <div class="f-pane__scroll">${s}</div>
  </section>`;
}
function qt({ href: e, class: t, children: n, ...r }) {
	if (typeof e != "string" || e === "") throw Error("FruitUI BackLink needs an href.");
	return a`<a href=${e} class=${J("f-button", "f-button--ghost", "f-back", t)} ...${r}
    ><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6" /></svg
    ><span>${n}</span></a
  >`;
}
//#endregion
export { Pt as AccentPicker, Ye as Alert, St as Attachment, Lt as Autocomplete, Ke as Avatar, qt as BackLink, ke as Badge, Oe as Button, ot as Card, je as Checkbox, Ae as Chip, Dt as Combobox, wt as Composer, nt as Confirmer, We as ContextMenu, at as CopyButton, kt as DateField, dt as DescriptionList, et as Dialog, Qe as Disclosure, Xe as Divider, Gt as Drilldown, Kt as DrilldownColumn, Ge as EmptyState, Tt as Field, zt as FloatingDisclosure, jt as FormSection, vt as History, Ne as ItemLink, Me as ItemList, Pe as ListHeader, Ie as Menu, Ve as MenuCheckbox, He as MenuGroup, Le as MenuItem, Re as MenuLink, Be as MenuRadio, Ue as MenuSeparator, bt as Message, xt as MessageEvent, $e as More, Je as Notification, qe as NotificationGroup, ht as Pagination, rt as RemoteDialog, Bt as Search, lt as Segment, ct as Segmented, Et as Select, Fe as SelectionBar, gt as Skeleton, Ze as Spinner, Wt as Splitter, Ht as Suggestion, Mt as Switch, ut as Table, _t as Thread, tt as Toaster, Rt as TokenField, st as Tooltip, Ct as Typing, Ut as Workspace, o as attach, fe as confirm, ve as dialog, De as listen, ue as toast, Z as useBehaviour };
