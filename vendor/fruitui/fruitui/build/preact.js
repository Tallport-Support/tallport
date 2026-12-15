import { toChildArray as e } from "preact";
import { useEffect as t, useLayoutEffect as n, useMemo as r, useRef as i, useState as a } from "preact/hooks";
import { html as o } from "htm/preact";
//#region src/js/attach.js
function s(e, t, { onChange: n, nextTick: r = (e) => setTimeout(e, 0) } = {}) {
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
function c() {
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
var l = 0, u = (e) => `${e}-${++l}`;
function d(e, t) {
	return e.id || (e.id = u(t), e._x_bindings = {
		...e._x_bindings,
		id: e.id
	}), e.id;
}
function f(e, t, { commit: n = !0 } = {}) {
	e.value !== t && (e.value = t, e.dispatchEvent(new Event("input", { bubbles: !0 })), n && e.dispatchEvent(new Event("change", { bubbles: !0 })));
}
function p(e, t, n, r, { presentation: i = n, focusRoot: a = n } = {}) {
	let o = [], s = (e, t, n) => {
		e?.addEventListener(t, n), o.push(() => e?.removeEventListener(t, n));
	}, c = () => [...t.labels || []], l = i.className, u = i.getAttribute("style"), f = n.placeholder || "", p = t.ownerDocument.activeElement === t, m = t.value;
	s(t.ownerDocument, "click", (e) => {
		c().some((t) => t.contains(e.target)) && (e.target === t || !e.target.closest("button, a, input, select, textarea")) && (e.preventDefault(), n.focus());
	});
	let h = (e = "attributes") => {
		t.hidden ||= !0;
		let a = c();
		for (let e of a) d(e, "fruit-label");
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
var m = (e) => getComputedStyle(e).direction === "rtl";
function h(e, t, { stretch: n = !1, above: r = !1, point: i = null, start: a = !1 } = {}) {
	let o = typeof e.showPopover == "function", s = e.getAttribute("style"), c = !1;
	o && (e.popover = "manual");
	let l = () => {
		if (!c || !o) return;
		let s = t.getBoundingClientRect(), l = window.visualViewport, u = l?.offsetLeft || 0, d = l?.offsetTop || 0, f = l?.width || window.innerWidth, p = l?.height || window.innerHeight;
		e.style.position = "fixed", e.style.inset = "auto", e.style.margin = "0", e.style.transform = "none", e.style.maxWidth = `${Math.max(0, f - 16)}px`, e.style.maxHeight = `${Math.max(40, p - 16)}px`, e.style.overflowY = "auto", n && (e.style.width = `${Math.min(s.width, f - 16)}px`);
		let h = e.getBoundingClientRect(), g = i ? m(i) ? s.left - h.width : s.left : n || m(t) !== a ? s.left : s.right - h.width, _ = (e) => e >= u + 8 && e + h.width <= u + f - 8, v = i || n || _(g) ? g : [s.left, s.right - h.width].find(_) ?? g, y = d + p - s.bottom - 8, b = s.top - d - 8, x = r && b >= h.height || y < h.height && b > y, S = x ? b : y;
		e.style.maxHeight = `${Math.max(40, S)}px`;
		let C = e.getBoundingClientRect().height;
		e.style.left = `${Math.max(u + 8, Math.min(v, u + f - h.width - 8))}px`, e.style.top = `${Math.max(d + 8, Math.min(x ? s.top - C - 4 : s.bottom + 4, d + p - C - 8))}px`;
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
function g(e, t, { above: n = !1, owns: r = (t) => t?.closest("details") === e, onToggle: i } = {}) {
	let a = e.querySelector("summary"), o = h(t, a, { above: n }), s = new AbortController(), c = { signal: s.signal }, l = (t) => {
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
var _ = "[role=\"menuitem\"], [role=\"menuitemcheckbox\"], [role=\"menuitemradio\"]", v = (e, t) => [...e.querySelectorAll(_)].filter((e) => t(e) && !e.matches(":disabled") && e.getAttribute("aria-disabled") !== "true" && e.getClientRects().length), y = (e, t) => {
	e.length && e[(t + e.length) % e.length].focus();
}, b = (e) => [...e.childNodes].filter((e) => !e.classList?.contains("f-menu-item__shortcut")).map((e) => e.textContent).join("").trim().toLocaleLowerCase();
function x(e, t, n) {
	let r = t.indexOf(document.activeElement);
	return [
		"ArrowDown",
		"ArrowUp",
		"Home",
		"End"
	].includes(e.key) ? (e.preventDefault(), y(t, e.key === "Home" ? 0 : e.key === "End" ? t.length - 1 : r + (e.key === "ArrowDown" ? 1 : -1)), !0) : e.key.length === 1 && e.key !== " " && !e.ctrlKey && !e.metaKey && !e.altKey && (e.preventDefault(), clearTimeout(n.timer), n.search += e.key.toLocaleLowerCase(), [...t.slice(r + 1), ...t.slice(0, r + 1)].find((e) => b(e).startsWith(n.search))?.focus(), n.timer = setTimeout(() => {
		n.search = "";
	}, 600), !0);
}
function S() {
	let e, t, n, r, i, a, o, s = {
		search: "",
		timer: null
	}, c = (t) => t?.closest("[data-fruit-menu], [x-data^=\"fruitMenu\"]") === e, l = () => v(n, c), u = (e) => y(l(), e);
	return {
		init() {
			e = this.$el, e.setAttribute("data-fruit-menu", ""), t = e.querySelector("summary"), n = e.querySelector("[role=\"menu\"]"), t && n && (r = g(e, n, {
				above: e.classList.contains("f-menu--above"),
				owns: c,
				onToggle: (e) => {
					t.setAttribute("aria-expanded", String(e)), e && document.activeElement === t && u(0);
				}
			}), d(n, "fruit-menu"), t.setAttribute("aria-haspopup", "menu"), t.setAttribute("aria-controls", n.id), t.setAttribute("aria-expanded", String(e.open)), n.querySelectorAll(_).forEach((e) => {
				c(e) && (e.tabIndex = -1);
			}), i = (n) => {
				if (!c(n.target)) return;
				let i = l();
				if (n.target === t && ["ArrowDown", "ArrowUp"].includes(n.key)) {
					if (t.getAttribute("aria-disabled") === "true") return;
					n.preventDefault(), e.open = !0, r.show(), u(n.key === "ArrowDown" ? 0 : i.length - 1);
				} else e.open && n.key === "Tab" ? o = setTimeout(() => r.close(!1), 0) : e.open && x(n, i, s);
			}, a = (e) => {
				let t = e.target.closest(_);
				c(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && r.close(!0);
			}, e.addEventListener("keydown", i), n.addEventListener("click", a));
		},
		destroy() {
			clearTimeout(o), clearTimeout(s.timer), r?.destroy(), e?.removeEventListener("keydown", i), n?.removeEventListener("click", a);
		}
	};
}
function C() {
	let e, t, n, r, i, a, o, s, c, l = {
		x: 0,
		y: 0
	}, u = {
		search: "",
		timer: null
	}, f = (t) => t?.closest("[data-fruit-menu]") === e, p = () => !e.hidden, g = (r) => {
		if (!n) return t;
		let i = r?.closest?.(n);
		return i && t.contains(i) && !e.contains(i) ? i : null;
	}, b = (t) => {
		i = null, p() && (a.hide(), e.hidden = !0, r?.removeAttribute("data-fruit-context-open"), t && s?.isConnected && s.focus());
	};
	return {
		target: null,
		init() {
			if (e = this.$el, t = e.parentElement, !t) return;
			n = e.dataset.fruitTargets, this.target = n ? null : t, e.setAttribute("data-fruit-menu", ""), d(e, "fruit-context-menu"), e.hidden = !0, a = h(e, { getBoundingClientRect: () => new DOMRect(l.x, l.y, 0, 0) }, { point: t });
			let p = (t, n, o, c) => {
				b(!1), i = t, s = c, l = {
					x: n,
					y: o
				}, this.target = null, this.target = t, this.$nextTick(() => {
					i === t && t.isConnected && (i = null, r = t, e.querySelectorAll(_).forEach((e) => {
						f(e) && (e.tabIndex = -1);
					}), e.hidden = !1, t.setAttribute("data-fruit-context-open", ""), a.show(), y(v(e, f), 0));
				});
			};
			o = new AbortController();
			let S = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), C = !1;
			S(t, "contextmenu", (t) => {
				let n = g(t.target);
				!e.contains(t.target) && n && (t.preventDefault(), !C && p(n, t.clientX, t.clientY, document.activeElement));
			}), S(t, "keydown", (n) => {
				let r = g(n.target);
				if (e.contains(n.target) || !r || !(n.key === "F10" && n.shiftKey || n.key === "ContextMenu")) return;
				n.preventDefault(), C = !0, c = setTimeout(() => C = !1, 0);
				let i = n.target.getBoundingClientRect();
				p(r, m(t) ? i.right : i.left, i.bottom, n.target);
			}), S(e, "keydown", (t) => {
				f(t.target) && (t.key === "Escape" ? (t.preventDefault(), t.stopPropagation(), b(!0)) : t.key === "Tab" ? (t.preventDefault(), b(!0)) : x(t, v(e, f), u));
			}), S(e, "click", (e) => {
				let t = e.target.closest(_);
				f(t) && !t.matches(":disabled") && t.getAttribute("aria-disabled") !== "true" && b(!0);
			}), S(document, "pointerdown", (t) => {
				e.contains(t.target) || b(!1);
			}), S(window, "blur", () => b(!1));
		},
		destroy() {
			clearTimeout(c), clearTimeout(u.timer), o?.abort(), a?.destroy(), r?.removeAttribute("data-fruit-context-open");
		}
	};
}
function w() {
	let e, t, n, r, i, a, o;
	return {
		init() {
			e = this.$el;
			let s = e.querySelector("[role=\"tooltip\"]");
			s && (a = h(s, e.firstElementChild));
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
function ee() {
	let e;
	return {
		init() {
			let t = this.$el, n = t.querySelector(".f-floating-disclosure__content");
			t.querySelector("summary") && n && (e = g(t, n, {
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
	let c = new AbortController(), l = (e, t, n, r = {}) => e.addEventListener(t, n, {
		...r,
		signal: c.signal
	}), d = document.createElement("ul");
	d.id = u("fruit-suggestions"), d.className = "f-autocomplete__options", d.setAttribute("role", "listbox"), d.setAttribute("aria-label", T(e, s.label, "Suggestions")), d.hidden = !0;
	let f = document.createElement("span");
	f.className = "f-sr-only", f.setAttribute("role", "status"), (e.querySelector("[data-fruit-ui]") ?? e).append(d, f);
	let p = h(d, o, { stretch: o.tagName !== "TEXTAREA" }), m = -1, g = [], _ = () => [...e.querySelector("datalist")?.options ?? []].filter((e) => !e.disabled && !a(e)), v = (e) => e.label || e.value, y = () => {
		m = -1, g = [], d.hidden = !0, p.hide(), t.removeAttribute("aria-activedescendant");
	}, b = (e) => {
		m = e, [...d.children].forEach((e, t) => e.setAttribute("aria-selected", String(t === m)));
		let n = d.children[m];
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
	}), l(t, "input", (e) => {
		e.isComposing || S();
	}), l(t, "keydown", (e) => {
		e.isComposing || d.hidden || (e.key === "ArrowDown" || e.key === "ArrowUp" ? (e.preventDefault(), b((m + (e.key === "ArrowDown" ? 1 : -1) + g.length) % g.length)) : e.key === "Enter" || e.key === "Tab" ? (e.preventDefault(), e.stopImmediatePropagation(), x(m)) : e.key === "Escape" && (e.preventDefault(), e.stopImmediatePropagation(), y()));
	}, { capture: !0 }), l(t, "blur", y), l(t, "click", () => {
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
function te() {
	let e, t, n, r, i, a, o, s, c, l = [], d = -1, m = !1, g = () => t.selectedOptions[0]?.label || "", _ = () => {
		m = !1, c.hide(), r.hidden = !0, n.setAttribute("aria-expanded", "false"), n.removeAttribute("aria-activedescendant");
	}, v = (e) => {
		d = e, [...r.children].forEach((e, t) => e.setAttribute("aria-selected", String(t === d))), r.children[d] ? (n.setAttribute("aria-activedescendant", r.children[d].id), r.children[d].scrollIntoView({ block: "nearest" })) : n.removeAttribute("aria-activedescendant");
	}, y = (i = "") => {
		if (n.disabled) return;
		let a = e.dataset.fruitSearch === "server";
		if (l = [...t.options].filter((e) => !e.matches(":disabled") && !e.hidden && (a || e.label.toLocaleLowerCase().includes(i.toLocaleLowerCase()))), r.replaceChildren(), l.forEach((e, t) => {
			let n = document.createElement("li");
			n.className = "f-combobox__option", n.id = `${r.id}-${t}`, n.setAttribute("role", "option"), n.textContent = e.label, n.addEventListener("pointerdown", (e) => e.preventDefault()), n.addEventListener("click", () => b(t)), r.append(n);
		}), !l.length) {
			let t = document.createElement("li");
			t.className = "f-combobox__empty", t.setAttribute("role", "presentation"), t.textContent = T(e, "no-matches", "No matches"), r.append(t);
		}
		m = !0, r.hidden = !1, n.setAttribute("aria-expanded", "true"), c.show();
		let o = l.findIndex((e) => e.selected);
		v(l.length ? Math.max(0, o) : -1);
	}, b = (e) => {
		l[e] && (f(t, l[e].value), n.value = g(), n.removeAttribute("aria-invalid"), _(), n.focus());
	};
	return {
		init() {
			e = this.$el, t = e.querySelector("select[data-fruit-control]"), !(!t || t.multiple || t.size > 1) && (n = document.createElement("input"), n.type = "text", n.className = "f-input", n.autocomplete = "off", n.setAttribute("role", "combobox"), n.setAttribute("aria-autocomplete", "list"), n.setAttribute("aria-expanded", "false"), r = document.createElement("ul"), r.id = u("fruit-options"), r.className = "f-combobox__options", r.setAttribute("role", "listbox"), r.hidden = !0, i = this.$el.querySelector("[data-fruit-ui]"), a = !i, i || (i = document.createElement("div"), i.setAttribute("data-fruit-ui", ""), this.$el.append(i)), n.setAttribute("aria-controls", r.id), i.append(n, r), t.hidden = !0, c = h(r, n, { stretch: !0 }), n.value = g(), n.addEventListener("input", (e) => {
				e.isComposing || t.dispatchEvent(new CustomEvent("fruit-suggest", {
					bubbles: !0,
					detail: { query: n.value.trim() }
				})), y(n.value);
			}), n.addEventListener("click", () => y()), n.addEventListener("blur", () => {
				_(), n.value = g();
			}), n.addEventListener("keydown", (e) => {
				e.isComposing || (["ArrowDown", "ArrowUp"].includes(e.key) ? (e.preventDefault(), m ? l.length && v((d + (e.key === "ArrowDown" ? 1 : -1) + l.length) % l.length) : (y(), v(e.key === "ArrowUp" ? l.length - 1 : 0))) : e.key === "Enter" && m && d >= 0 ? (e.preventDefault(), b(d)) : e.key === "Escape" && m ? (e.preventDefault(), e.stopPropagation(), _(), n.value = g()) : e.key === "Tab" && _());
			}), s = (e) => {
				this.$el.contains(e.target) || _();
			}, document.addEventListener("pointerdown", s), o = p(this, t, n, (e) => {
				m && ["value", "reset"].includes(e) && _(), ([
					"initial",
					"value",
					"reset"
				].includes(e) || !m) && (n.value = g()), m && e === "options" && y(n.value);
				for (let e of ["aria-label", "aria-labelledby"]) n.hasAttribute(e) ? r.setAttribute(e, n.getAttribute(e)) : r.removeAttribute(e);
				n.disabled && _();
			}));
		},
		destroy() {
			o?.(), c?.destroy(), document.removeEventListener("pointerdown", s), n?.remove(), r?.remove(), a && i?.remove(), t && (t.hidden = !1);
		}
	};
}
function ne() {
	let e, t, n, r, i, a, o, s, c, l, u, d, h, g = [], _ = () => {
		d && (t.hasAttribute("name") && (u = t.name.replace(/\[\]$/, ""), t.removeAttribute("name")), d.replaceChildren(...g.map((e) => {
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
		f(t, g.filter((e, t) => t !== n).join("\n")), y(T(e, "removed-message", "Removed {value}", { value: i })), r.focus();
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
				e.key === "ArrowLeft" || e.key === "ArrowRight" ? (e.preventDefault(), b(a[i + (e.key === "ArrowLeft" === m(n) ? 1 : -1)])) : e.key === "Escape" ? (e.preventDefault(), r.focus()) : (e.key === "Backspace" || e.key === "Delete") && t ? (e.preventDefault(), x(i)) : (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "c" ? document.getSelection()?.isCollapsed && b(o) : (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "x" && t ? (e.preventDefault(), b(o), document.execCommand("copy") && x(i)) : e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && t && r.focus();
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
		return f(t, i.join("\n")), r.value = "", r.setCustomValidity(""), r.removeAttribute("aria-invalid"), y(T(e, "count-message", "{count} items", { count: i.length })), !0;
	};
	return {
		init() {
			e = this.$el, t = e.querySelector("textarea[data-fruit-control]"), t && (n = document.createElement("div"), n.className = "f-token-field__entry", r = document.createElement("input"), r.type = "text", r.autocomplete = "off", r.placeholder = T(e, "placeholder", "Add an item"), i = document.createElement("span"), i.className = "f-sr-only", i.setAttribute("role", "status"), a = this.$el.querySelector("[data-fruit-ui]"), o = !a, a || (a = document.createElement("div"), a.setAttribute("data-fruit-ui", ""), this.$el.append(a)), n.append(r), a.append(n, i), t.hidden = !0, e.dataset.fruitSubmit === "list" && t.name && (u = t.name.replace(/\[\]$/, ""), t.removeAttribute("name"), d = document.createElement("div"), d.hidden = !0, a.append(d)), e.querySelector("datalist") && (l = E(e, r, {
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
			}), s = p(this, t, r, (e) => {
				r.readOnly && (r.placeholder = ""), S(), ["value", "reset"].includes(e) && (r.value = "", i.textContent = "");
			}, {
				presentation: n,
				focusRoot: n
			}));
		},
		destroy() {
			s?.(), l?.destroy(), d && (d.remove(), t.name = u), t?.removeEventListener("fruit-token-reset", c), n?.remove(), i?.remove(), o && a?.remove(), t && (t.hidden = !1);
		}
	};
}
//#endregion
//#region src/js/pickers.js
var D = (e) => String(e).padStart(2, "0"), O = (e) => `${String(e.getFullYear()).padStart(4, "0")}-${D(e.getMonth() + 1)}-${D(e.getDate())}`, k = (e) => {
	let t = /^(\d{4,})-(\d{2})-(\d{2})/.exec(e || "");
	return t ? new Date(Number(t[1]), Number(t[2]) - 1, Number(t[3])) : null;
}, A = (e, t) => new Date(e.getFullYear(), e.getMonth(), e.getDate() + t), j = (e, t) => {
	let n = new Date(e.getFullYear(), e.getMonth() + t, 1), r = new Date(n.getFullYear(), n.getMonth() + 1, 0).getDate();
	return n.setDate(Math.min(e.getDate(), r)), n;
}, M = (e, t) => !!(e && t) && O(e) === O(t), N = (e) => e.closest("[lang]")?.lang || navigator.language || "en";
function P(e) {
	try {
		let t = new Intl.Locale(e), n = t.getWeekInfo?.() ?? t.weekInfo;
		if (n?.firstDay) return n.firstDay % 7;
	} catch {}
	return +!/^en(-US|-CA)?$/i.test(e);
}
function re(e, t, n, { onOpen: r, onFocus: i }) {
	let a = h(n, t, { start: !0 }), o = new AbortController(), s = (e, t, n) => e.addEventListener(t, n, { signal: o.signal }), c = () => !n.hidden, l = () => {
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
function ie() {
	let e, t, n, r, i, a, o = /* @__PURE__ */ new Date(), s = /* @__PURE__ */ new Date(), c = () => k(t.value), l = () => [k(t.min), k(t.max)], d = (e) => {
		let [t, n] = l();
		return !!(t && e < t || n && e > n);
	}, p = (e) => {
		let [t, n] = l();
		return t && e < t ? t : n && e > n ? n : e;
	}, h = () => {
		let e = N(t);
		r.textContent = new Intl.DateTimeFormat(e, {
			month: "long",
			year: "numeric"
		}).format(o);
		let n = A(o, -((o.getDay() - P(e) + 7) % 7)), a = new Intl.DateTimeFormat(e, { weekday: "narrow" }), l = new Intl.DateTimeFormat(e, { weekday: "long" }), u = new Intl.DateTimeFormat(e, { dateStyle: "full" }), f = document.createElement("tr");
		for (let e = 0; e < 7; e++) {
			let t = A(n, e), r = document.createElement("th");
			r.scope = "col", r.abbr = l.format(t), r.textContent = a.format(t), f.append(r);
		}
		let p = [];
		for (let e = 0; e < 6; e++) {
			let t = document.createElement("tr");
			for (let r = 0; r < 7; r++) {
				let i = A(n, e * 7 + r), a = document.createElement("td");
				a.setAttribute("aria-selected", String(M(i, c())));
				let l = document.createElement("button");
				l.type = "button", l.className = "f-calendar__day", l.tabIndex = M(i, s) ? 0 : -1, l.textContent = String(i.getDate()), l.dataset.date = O(i), l.setAttribute("aria-label", u.format(i)), i.getMonth() !== o.getMonth() && (l.dataset.outside = ""), M(i, /* @__PURE__ */ new Date()) && l.setAttribute("aria-current", "date"), d(i) && l.setAttribute("aria-disabled", "true"), a.append(l), t.append(a);
			}
			p.push(t);
		}
		i.tHead.replaceChildren(f), i.tBodies[0].replaceChildren(...p);
	}, g = (e, t = !0) => {
		s = e, o = new Date(e.getFullYear(), e.getMonth(), 1), h(), t && i.querySelector(`[data-date="${O(e)}"]`)?.focus();
	}, _ = (e) => {
		if (d(e)) return;
		let n = O(e);
		if (t.type === "datetime-local") {
			let e = /* @__PURE__ */ new Date();
			n += `T${t.value.split("T")[1] || `${D(e.getHours())}:${D(e.getMinutes())}`}`;
		}
		f(t, n), a.close(!0);
	}, v = (e, n) => {
		let r = m(t) ? -1 : 1;
		return {
			ArrowLeft: () => A(n, -r),
			ArrowRight: () => A(n, r),
			ArrowUp: () => A(n, -7),
			ArrowDown: () => A(n, 7),
			Home: () => A(n, -((n.getDay() - P(N(t)) + 7) % 7)),
			End: () => A(n, 6 - (n.getDay() - P(N(t)) + 7) % 7),
			PageUp: () => j(n, e.shiftKey ? -12 : -1),
			PageDown: () => j(n, e.shiftKey ? 12 : 1)
		}[e.key]?.();
	};
	return {
		init() {
			if (e = this.$el, t = e.querySelector("input[type=\"date\"], input[type=\"datetime-local\"]"), !t) return;
			n = document.createElement("div"), n.id = u("fruit-calendar"), n.className = "f-calendar", n.setAttribute("role", "dialog"), n.setAttribute("aria-label", T(e, "label", "Choose Date")), n.hidden = !0;
			let l = document.createElement("div");
			l.className = "f-calendar__header", r = document.createElement("div"), r.className = "f-calendar__title", r.id = `${n.id}-title`, r.setAttribute("aria-live", "polite");
			let d = (t, n, r) => {
				let i = document.createElement("button");
				return i.type = "button", i.className = "f-calendar__nav", i.dataset.direction = t, i.setAttribute("aria-label", T(e, n, r)), i.addEventListener("click", () => {
					s = p(j(s, t === "next" ? 1 : -1)), o = new Date(s.getFullYear(), s.getMonth(), 1), h();
				}), i;
			};
			l.append(r, d("previous", "previous-label", "Previous Month"), d("next", "next-label", "Next Month")), i = document.createElement("table"), i.className = "f-calendar__grid", i.setAttribute("role", "grid"), i.setAttribute("aria-labelledby", r.id), i.append(document.createElement("thead"), document.createElement("tbody")), n.append(l, i), (e.querySelector("[data-fruit-ui]") ?? e).append(n), a = re(e, t, n, {
				onOpen: () => g(p(c() ?? /* @__PURE__ */ new Date()), !1),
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
				t && _(k(t.dataset.date));
			}), a.listen(i, "keydown", (e) => {
				let t = e.target.closest(".f-calendar__day");
				if (!t) return;
				let n = v(e, k(t.dataset.date));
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
function ae({ threshold: e = 160 } = {}) {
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
function oe(e) {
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
function se() {
	let e, t, n;
	return {
		overflowing: !1,
		showingAll: !1,
		height: 0,
		init() {
			let r = this.$el, i = r.querySelector(":scope > .f-more__content");
			if (!i) return;
			let a = () => {
				let e = getComputedStyle(i), t = parseFloat(e.lineHeight) || parseFloat(e.fontSize) * 1.2, n = parseFloat(getComputedStyle(r).getPropertyValue("--f-more-shown")) || 4, a = oe(i);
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
function ce() {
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
					f(t, s.slice(0, i) + c + s.slice(o));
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
async function F(e) {
	if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(e);
	let t = document.createElement("textarea");
	t.value = e, t.setAttribute("readonly", ""), t.style.cssText = "position: fixed; inset-block-start: 0; opacity: 0", document.body.append(t), t.select();
	let n = document.execCommand("copy");
	if (t.remove(), !n) throw Error("FruitUI could not copy to the clipboard.");
}
function le() {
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
					await F(t), n.dataset.copied = "", a(T(n, "copied-message", "Copied")), r.dispatchEvent(new CustomEvent("fruit-copied", {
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
function ue({ pane: e, variable: t, min: n = 160, max: r = 420, reserve: i = 280, flexible: a, edge: o = "end" }) {
	if (!e || !a || e === a || !/^--f-[\w-]+$/.test(t) || !["start", "end"].includes(o) || ![
		n,
		r,
		i
	].every(Number.isFinite) || n <= 0 || r < n || i <= 0) throw Error("FruitUI splitter requires pane/flexible IDs, a --f- variable, positive bounds and start/end edge.");
	let s, c, l, u, d, f, p, h, g, _, v = (e) => !!e?.getClientRects().length && getComputedStyle(e).display !== "none";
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
			cancelAnimationFrame(p), p = requestAnimationFrame(() => this.update());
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
			let t = (m(c) ? -1 : 1) * (o === "start" ? -1 : 1);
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
			let { width: t, upper: r } = this.bounds(), i = (m(c) ? -1 : 1) * (o === "start" ? -1 : 1), a = e.shiftKey ? 32 : 8, s = {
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
			clearTimeout(_), this.end(!1), d?.disconnect(), f?.disconnect(), cancelAnimationFrame(p);
			for (let [e, t] of Object.entries(g)) s.removeEventListener(e, t);
		}
	};
}
//#endregion
//#region src/js/drilldown.js
var I = (e) => !!(e?.isConnected && e.getClientRects().length), de = "a:is(.f-form-row--link, .f-sidebar__item, .f-item-row)", fe = `${de}[aria-current]:not([aria-current="false"])`, pe = (e) => [...e.querySelectorAll(fe)].map((e) => e.getAttribute("href")), me = (e) => [...e.querySelectorAll(".f-drilldown__column")].map((e) => `${e.getAttribute("aria-labelledby")} ${e.classList.contains("f-drilldown__column--optional")}`), he = (e) => {
	for (let t of e.querySelectorAll(".f-drilldown__column")) {
		let e = t.querySelector(fe), n = e?.closest(".f-pane__scroll, .f-pane--scroll");
		if (!n || !t.contains(n) || !I(e)) continue;
		let r = n.getBoundingClientRect(), i = e.getBoundingClientRect();
		i.top >= r.top && i.bottom <= r.bottom || (n.scrollTop += i.top + i.height / 2 - (r.top + r.height / 2));
	}
};
function ge() {
	let e, t;
	return {
		init() {
			let n = this.$el, r = pe(n), i = JSON.stringify([r, me(n)]), a = n.getAttribute("aria-busy") === "true", o = () => {
				t = null;
				let e = a;
				a &&= n.getAttribute("aria-busy") === "true";
				let o = r;
				r = pe(n);
				let s = JSON.stringify([r, me(n)]);
				if (s === i || (i = s, he(n), e)) return;
				let c = document.activeElement;
				if (c && c !== document.body && (!n.contains(c) || I(c))) return;
				let l = r.length < o.length && r.every((e, t) => e === o[t]), u = [...n.querySelectorAll(`.f-drilldown__column ${de}[href]`)].filter((e) => I(e) && !e.closest(".f-drilldown__header")).filter((e) => o.includes(e.getAttribute("href"))).at(-1), d = [...n.querySelectorAll(".f-drilldown__title")].filter(I).at(-1);
				(l ? u ?? d : d ?? u)?.focus({ preventScroll: !0 });
			};
			requestAnimationFrame(() => he(n)), e = new MutationObserver(() => {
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
var L = [
	"neutral",
	"success",
	"danger"
], R = (e) => typeof e?.label == "string" && e.label.trim() !== "" && typeof e.run == "function";
function _e(e, { tone: t = "neutral", action: n = null } = {}) {
	if (!L.includes(t)) throw Error(`FruitUI toast tone must be one of: ${L.join(", ")}.`);
	if (n !== null && !R(n)) throw Error("FruitUI toast action must be { label, run } with a label and a function.");
	window.dispatchEvent(new CustomEvent("fruit-toast", { detail: n ? {
		message: e,
		tone: t,
		action: n
	} : {
		message: e,
		tone: t
	} }));
}
var z = ".f-page__footer, .f-dialog__footer, .f-confirm__actions, .f-history__latest";
function B(e, t, n) {
	let r = [...document.querySelectorAll(e)].map((e) => e.getBoundingClientRect()).filter((e) => e.width && e.height && e.left < t.right && e.right > t.left).sort((e, t) => t.bottom - e.bottom);
	for (let e of r) e.bottom > t.top - n && e.top < t.bottom - n + 12 && (n = t.bottom - e.top + 12);
	return n;
}
function ve({ duration: e = 4e3, message: t = null, tone: n = "neutral", action: r = !1 } = {}) {
	if (!Number.isFinite(e) || e < 0) throw Error("FruitUI Toast duration must be a nonnegative number of milliseconds.");
	let i, a, o, s, c = null, l = e, u = new AbortController(), d = () => {
		clearTimeout(i), i = void 0;
	}, f = (t) => t === "danger" ? e * 2 : e;
	return {
		notice: "",
		showAction: !1,
		actionLabel: "",
		init() {
			let e = { signal: u.signal };
			this.$el.classList.contains("f-toast") && typeof this.$el.showPopover == "function" && (this.$el.popover = "manual"), this.$el.setAttribute("aria-live", "polite"), window.addEventListener("fruit-toast", (e) => this.notify(e.detail?.message ?? "", e.detail?.tone, e.detail?.action ?? !1), e);
			for (let t of ["mouseenter", "focusin"]) this.$el.addEventListener(t, () => this.pauseNotice(), e);
			for (let t of ["mouseleave", "focusout"]) this.$el.addEventListener(t, () => this.resumeNotice(), e);
			this.$el.addEventListener("click", (e) => {
				e.target.closest(".f-toast__action, a, button, input, select, textarea") || String(window.getSelection?.() ?? "") || this.dismissNotice();
			}, e), window.addEventListener("keydown", (e) => {
				e.key === "Escape" && !e.defaultPrevented && this.notice && (this.$el.contains(e.target) || !e.target.closest?.("dialog[open], :popover-open")) && (e.preventDefault(), this.dismissNotice());
			}, e), window.ResizeObserver && (s = new ResizeObserver(() => this.placeNotice()), s.observe(this.$el)), t && this.notify(t, n, r);
		},
		notify(e, t = "neutral", n = !1) {
			d(), L.includes(t) || (t = "neutral"), this.$el.setAttribute("aria-live", t === "danger" ? "assertive" : "polite"), t === "neutral" ? delete this.$el.dataset.tone : this.$el.dataset.tone = t, this.notice = String(e), this.showAction = n === !0 && !!this.notice, c = R(n) && this.notice ? n.run : null, this.actionLabel = c ? n.label : "", l = f(t), this.$el.popover && (this.$el.matches(":popover-open") && this.$el.hidePopover(), this.$el.showPopover()), cancelAnimationFrame(o), o = requestAnimationFrame(() => this.placeNotice()), this.resumeNotice();
		},
		placeNotice() {
			this.$el.style.marginBlockEnd = "";
			let e = this.$el.getBoundingClientRect();
			if (!e.width) return;
			let t = window.visualViewport, n = t ? Math.max(0, Math.round(window.innerHeight - t.offsetTop - t.height)) : 0, r = B(`.f-composer, ${z}`, e, n);
			r > n + window.innerHeight / 2 && (r = B(`.f-composer__footer, ${z}`, e, n)), r && (this.$el.style.marginBlockEnd = `${Math.min(r, Math.max(0, e.top - 16))}px`);
		},
		runAction() {
			let e = c;
			this.dismissNotice(), e?.();
		},
		dismissNotice() {
			d(), this.notice = "", this.showAction = !1, this.actionLabel = "", c = null, l = 0, this.$el.popover && this.$el.matches(":popover-open") && this.$el.hidePopover();
		},
		pauseNotice() {
			i !== void 0 && (l = Math.max(0, l - (performance.now() - a)), d());
		},
		resumeNotice() {
			this.notice && e && i === void 0 && (a = performance.now(), i = setTimeout(() => this.dismissNotice(), l));
		},
		destroy() {
			d(), cancelAnimationFrame(o), s?.disconnect(), u.abort();
		}
	};
}
//#endregion
//#region src/js/confirm.js
var V = ["default", "danger"];
function ye({ title: e, message: t = "", confirm: n, cancel: r, tone: i = "default" } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI confirm needs a title.");
	if (!V.includes(i)) throw Error(`FruitUI confirm tone must be one of: ${V.join(", ")}.`);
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
function be() {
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
var H = ["medium", "large"], U = ["closerequest", "any"], W = (e, t) => document.querySelector("template[data-fruit-remote-dialog]")?.getAttribute(`data-fruit-${e}`) ?? t;
function xe(e, t, n) {
	let r = u("fruit-dialog"), i = document.createElement("dialog");
	i.className = `f-dialog f-dialog--scroll${t === "large" ? " f-dialog--large" : ""}`, n === "any" && i.setAttribute("closedby", "any"), document.body.closest(".fruit-ui") || i.classList.add("fruit-ui"), i.setAttribute("aria-labelledby", `${r}-title`), i.innerHTML = `<header class="f-dialog__header f-dialog__header--truncate"><h2 id="${r}-title"></h2><button class="f-button f-button--ghost f-button--icon" type="button" data-fruit-dialog-close><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button></header><div class="f-dialog__body"></div>`;
	let a = i.querySelector("h2");
	return a.textContent = e, a.addEventListener("pointerenter", () => {
		a.scrollWidth > a.clientWidth ? a.title = e : a.removeAttribute("title");
	}), i.querySelector("[data-fruit-dialog-close]").setAttribute("aria-label", W("close-label", "Close")), i;
}
function Se() {
	let e = document.createElement("p");
	e.className = "f-sr-only", e.setAttribute("role", "status"), e.textContent = W("loading-label", "Loading…");
	let t = document.createElement("div");
	return t.className = "f-skeleton", t.setAttribute("aria-hidden", "true"), t.innerHTML = "<div class=\"f-skeleton__line\"></div>".repeat(4), [e, t];
}
function G({ title: e, html: t, url: n, size: r = "medium", closedBy: i = "closerequest", trigger: a = null } = {}) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI dialog needs a title.");
	if (t === void 0 == (n === void 0)) throw Error("FruitUI dialog needs either html or url.");
	if (!H.includes(r)) throw Error(`FruitUI dialog size must be one of: ${H.join(", ")}.`);
	if (!U.includes(i)) throw Error(`FruitUI dialog closedBy must be one of: ${U.join(", ")}.`);
	let o = xe(e, r, i), s = o.querySelector(".f-dialog__body"), c = document.activeElement, l = new AbortController(), u, d, f, p = new Promise((e, t) => (u = e, d = t)), m = new Promise((e) => f = e);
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
		s.setAttribute("aria-busy", "true"), s.replaceChildren(...Se());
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
			i.className = "f-error", i.setAttribute("role", "alert"), i.textContent = W("error-message", "Could not load this content.");
			let a = document.createElement("button");
			a.type = "button", a.className = "f-button", a.textContent = W("retry-label", "Try Again"), a.addEventListener("click", g);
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
function Ce(e = document) {
	let t = (e) => {
		let t = e.target.closest?.("[data-fruit-dialog-url]");
		if (!t || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
		let n = t.dataset.fruitDialogUrl, r = (n && n !== "data-fruit-dialog-url" ? n : "") || t.getAttribute("href");
		r && (e.preventDefault(), G({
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
var we = ".f-button:is([aria-busy=\"true\"], [data-loading])";
function Te(e = document) {
	let t = (e) => {
		e.target.closest?.(we) && (e.preventDefault(), e.stopImmediatePropagation());
	};
	return e.addEventListener("click", t, !0), () => e.removeEventListener("click", t, !0);
}
//#endregion
//#region src/js/dialog.js
function Ee(e = window) {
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
function De(e = document) {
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
var Oe = ":is(.f-button, .f-menu-item, .f-tab, summary)[aria-disabled=\"true\"]";
function ke(e = document) {
	let t = (e) => {
		e.target.closest?.(Oe) && (e.preventDefault(), e.stopImmediatePropagation());
	};
	return e.addEventListener("click", t, !0), () => e.removeEventListener("click", t, !0);
}
//#endregion
//#region src/js/listen.js
var Ae = !1;
function je() {
	Ae || typeof window > "u" || (Ae = !0, Ee(window), Ce(document), De(document), Te(document), ke(document));
}
//#endregion
//#region src/preact/index.js
var K = [
	"blue",
	"purple",
	"pink",
	"red",
	"orange",
	"yellow",
	"green",
	"graphite"
], q = (...e) => e.filter(Boolean).join(" ") || void 0;
function J(e, t, n, r) {
	if (!r.includes(n)) throw Error(`FruitUI ${e} ${t} must be one of: ${r.join(", ")}.`);
}
function Y(e) {
	return e == null ? null : o`<kbd class="f-menu-item__shortcut" aria-hidden="true">${e}</kbd>`;
}
function X(e, n, r) {
	let a = i(r);
	a.current = r, t(() => s(e.current, n, { onChange: (e, t) => a.current?.(e, t) }).destroy, [n]);
}
function Z(e, n, r, o = t) {
	let [c, l] = a(r), u = i(null);
	return o(() => {
		let t = s(e.current, n, { onChange: (e, t) => l((n) => e in n && n[e] !== t ? {
			...n,
			[e]: t
		} : n) });
		return u.current = t.state, () => {
			u.current = null, t.destroy();
		};
	}, [n]), [c, u];
}
function Me({ variant: e = "default", size: t = "regular", type: n = "button", class: r, children: i, ...a }) {
	return J("Button", "variant", e, [
		"default",
		"primary",
		"danger",
		"ghost"
	]), J("Button", "size", t, [
		"small",
		"regular",
		"large"
	]), J("Button", "type", n, [
		"button",
		"submit",
		"reset"
	]), o`<button
    type=${n}
    class=${q("f-button", e !== "default" && `f-button--${e}`, t !== "regular" && `f-button--${t}`, r)}
    ...${a}
  >
    ${i}
  </button>`;
}
function Ne({ tone: e = "neutral", variant: t = "filled", dot: n = !1, class: r, children: i, ...a }) {
	J("Badge", "tone", e, [
		"neutral",
		"accent",
		"success",
		"warning",
		"danger"
	]), J("Badge", "variant", t, [
		"filled",
		"outline",
		"dot"
	]);
	let s = e !== "neutral" && `f-badge--${e}`;
	if (t === "dot") {
		let e = String(i ?? "").trim();
		return o`<span
      role="img"
      aria-label=${e}
      title=${e}
      class=${q("f-badge", s, "f-badge--dot", r)}
      ...${a}
    ></span>`;
	}
	return o`<span
    class=${q("f-badge", s, t === "outline" && "f-badge--outline", r)}
    ...${a}
    >${n && o`<span class="f-badge__dot" aria-hidden="true"></span>`}${i}</span
  >`;
}
function Pe({ remove: e = null, slots: t = {}, class: n, children: r, ...i }) {
	let { class: a, ...s } = t.remove ?? {};
	return o`<span class=${q("f-chip", n)} ...${i}
    ><span>${r}</span>${e != null && o`<button type="button" class=${q("f-chip__remove", a)} aria-label=${e} ...${s}>
        <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
          <path d="M18 6 6 18" />
          <path d="m6 6 12 12" />
        </svg>
      </button>`}</span
  >`;
}
function Fe({ children: e, ...t }) {
	return o`<label class="f-check"
    ><input type="checkbox" role="checkbox" ...${t} /><span>${e}</span></label
  >`;
}
function Ie({ list: t, onEmptied: r, children: o }) {
	let s = e(o), c = new Set(s.map((e) => e.key)), l = i([]), u = i(/* @__PURE__ */ new Map()), d = i(!1), [, f] = a(0), p = [...s];
	if (l.current.some((e) => !c.has(e.key)) && !matchMedia("(prefers-reduced-motion: reduce)").matches) {
		let e = 0;
		for (let t of l.current) c.has(t.key) ? e = p.findIndex((e) => e.key === t.key) + 1 : p.splice(e++, 0, t);
	}
	let m = (e) => {
		u.current.delete(e), l.current = l.current.filter((t) => t.key !== e), f((e) => e + 1);
	};
	return n(() => {
		l.current = p, p.forEach(({ key: e }, n) => {
			let r = u.current.get(e);
			if (c.has(e)) {
				if (!r) return;
				u.current.delete(e), r.cancel(), t.current.children[n].inert = !1, t.current.children[n].style.overflow = "";
			} else if (!r) {
				let r = t.current.children[n], { top: i, bottom: a, height: o } = r.getBoundingClientRect();
				if (a <= 0 || i >= innerHeight) return m(e);
				r.inert = !0, r.style.overflow = "clip";
				let s = r.animate([{
					height: `${o}px`,
					opacity: 1
				}, {
					height: 0,
					opacity: 0
				}], {
					duration: 220,
					easing: "ease",
					fill: "forwards"
				});
				s.onfinish = () => m(e), u.current.set(e, s);
			}
		}), d.current && !p.length && r?.(), d.current = p.length > 0;
	}), p;
}
function Le({ selection: e = "none", animated: n = !1, onEmptied: r, class: a, children: l, ...u }) {
	J("ItemList", "selection", e, ["none", "multiple"]), J("ItemList", "animated", n, [!0, !1]);
	let d = i(), f = e === "multiple";
	return t(() => f ? s(d.current, c).destroy : void 0, [f]), o`<ul
    role="list"
    ref=${d}
    class=${q("f-item-list", a)}
    data-fruit-selection=${f ? "multiple" : void 0}
    ...${u}
  >
    ${n ? o`<${Ie} list=${d} onEmptied=${r}>${l}<//>` : l}
  </ul>`;
}
function Re({ variant: e = "quiet", current: t = !1, mark: n = null, markLabel: r = null, unread: i = !1, unreadLabel: a = "Unread", title: s, leading: c, trailing: l, subtitle: u, preview: d, meta: f, slots: p = {}, class: m, children: h, ...g }) {
	if (J("ItemLink", "variant", e, ["quiet", "filled"]), typeof g.href != "string") throw Error("FruitUI ItemLink needs an href.");
	if (n !== null && (J("ItemLink", "mark", n, K), typeof r != "string" || !r.trim())) throw Error("FruitUI mark needs a markLabel naming it, such as the mailbox, so color is never the only cue.");
	if (typeof i != "boolean") throw Error("FruitUI unread must be a boolean.");
	let _ = (e, t, n) => n == null || n === !1 ? null : o`<span ...${p[e]} class=${q(t, p[e]?.class)}>${n}</span>`;
	return o`<a
    aria-current=${t ? "page" : void 0}
    data-fruit-mark=${n ?? void 0}
    data-unread=${i ? "" : void 0}
    class=${q("f-item-row", e === "filled" && "f-item-row--filled", m)}
    ...${g}
    >${_("leading", "f-item-row__leading", c)}<span class="f-item-row__top"
      ><span class="f-item-row__title">${s ?? h}</span>${_("trailing", "f-item-row__time", l)}${i && o`<span class="f-item-row__unread" aria-hidden="true"></span><span class="f-sr-only">${a}</span>`}</span
    >${_("subtitle", "f-item-row__subtitle", u)}${_("preview", "f-item-row__preview", d)}${_("meta", "f-item-row__meta", f)}${n !== null && o`<span class="f-sr-only">${r}</span>`}</a
  >`;
}
function ze({ leading: e, selection: t, class: n, children: r, ...i }) {
	return o`<div class=${q("f-list-header", n)} ...${i}>
    ${e != null && o`<div class="f-list-header__leading">${e}</div>`}
    <div class="f-list-header__tools">${r}</div>
    ${t}
  </div>`;
}
function Be({ count: e = 0, template: t = ":count selected", label: n = "Selection", class: r, children: i, ...a }) {
	let s = t.split("|"), c = document.documentElement.lang || navigator.language || "en", l = s.length > 1 && new Intl.PluralRules(c).select(e) !== "one" ? s[1] : s[0];
	return o`<div
    role="region"
    aria-label=${n}
    class=${q("f-selection-bar", r)}
    data-count=${e}
    hidden=${e === 0}
    ...${a}
  >
    <span class="f-selection-bar__count" role="status">${l.trim().replace(":count", String(e))}</span>
    ${i}
  </div>`;
}
function Ve({ title: e = "Actions", placement: t = "below", trigger: n, triggerProps: r = {}, class: a, children: s, ...c }) {
	J("Menu", "placement", t, ["below", "above"]);
	let l = i();
	X(l, S);
	let { class: u, ...d } = r;
	return o`<details
    ref=${l}
    class=${q("f-menu", t === "above" && "f-menu--above", a)}
    ...${c}
  >
    <summary role="button" aria-haspopup="menu" class=${q("f-button", u)} ...${d}>
      ${n ?? o`${e}<span class="f-menu__chevron" aria-hidden="true"></span>`}
    </summary>
    <div class="f-menu__items" role="menu" aria-label=${e}>${s}</div>
  </details>`;
}
function He({ variant: e = "default", shortcut: t = null, class: n, children: r, ...i }) {
	return J("MenuItem", "variant", e, ["default", "danger"]), o`<button
    type="button"
    role="menuitem"
    tabindex="-1"
    class=${q("f-menu-item", e === "danger" && "f-menu-item--danger", n)}
    ...${i}
  >
    ${r}${Y(t)}
  </button>`;
}
function Ue({ shortcut: e = null, class: t, children: n, ...r }) {
	if (typeof r.href != "string") throw Error("FruitUI MenuLink needs an href.");
	return o`<a role="menuitem" tabindex="-1" class=${q("f-menu-item", t)} ...${r}
    >${n}${Y(e)}</a
  >`;
}
function We(e, { checked: t = !1, shortcut: n = null, class: r, children: i, ...a }) {
	if (typeof t != "boolean") throw Error("FruitUI menu choices are checked or not: a boolean.");
	return o`<button
    type="button"
    role=${e}
    aria-checked=${t ? "true" : "false"}
    tabindex="-1"
    class=${q("f-menu-item", r)}
    ...${a}
  >
    ${i}${Y(n)}
  </button>`;
}
var Ge = (e) => We("menuitemradio", e), Ke = (e) => We("menuitemcheckbox", e);
function qe({ label: e, class: t, children: n, ...r }) {
	if (typeof e != "string" || !e.trim()) throw Error("FruitUI MenuGroup needs a label.");
	return o`<div role="group" aria-label=${e} class=${q("f-menu__group", t)} ...${r}>
    <div class="f-menu__group-label" aria-hidden="true">${e}</div>
    ${n}
  </div>`;
}
function Je({ class: e, ...t }) {
	return o`<div role="separator" class=${q("f-menu__separator", e)} ...${t}></div>`;
}
function Ye({ title: e = "Actions", targets: t = null, onTarget: n, class: r, children: a, ...s }) {
	let c = i();
	return X(c, C, (e, t) => {
		e === "target" && n?.(t);
	}), o`<div
    ref=${c}
    role="menu"
    aria-label=${e}
    class=${q("f-menu__items", "f-context-menu", r)}
    data-fruit-targets=${t ?? void 0}
    hidden
    ...${s}
  >
    ${a}
  </div>`;
}
function Xe({ icon: e, title: t, actions: n, class: r, children: i, ...a }) {
	return o`<div class=${q("f-empty-state", r)} ...${a}>
    ${e != null && o`<span class="f-empty-state__icon">${e}</span>`}
    ${t != null && o`<div class="f-empty-state__title">${t}</div>`}
    <div class="f-empty-state__description">${i}</div>
    ${n != null && o`<div class="f-empty-state__actions">${n}</div>`}
  </div>`;
}
function Ze({ src: e = null, label: t = null, class: n, children: r, ...i }) {
	let a = typeof t == "string" && t.trim() !== "";
	return e == null ? o`<span
    class=${q("f-avatar", n)}
    role=${a ? "img" : void 0}
    aria-label=${a ? t : void 0}
    aria-hidden=${a ? void 0 : "true"}
    ...${i}
    >${r}</span
  >` : o`<span class=${q("f-avatar", n)} aria-hidden=${a ? void 0 : "true"} ...${i}
      ><img src=${e} alt=${a ? t : ""}
    /></span>`;
}
function Qe({ heading: e, class: t, children: n, ...r }) {
	return o`<h3 class="f-notifications__heading">${e}</h3>
    <ol class=${q("f-notifications", t)} aria-label=${e} ...${r}>
      ${n}
    </ol>`;
}
function $e({ avatar: e, meta: t, badge: n, slots: r = {}, children: i, ...a }) {
	if (typeof a.href != "string") throw Error("FruitUI Notification needs an href.");
	return o`<li class="f-notifications__item">
    ${e}<a ...${a}>${i}${t != null && t !== !1 && o`<small>${t}</small>`}</a>${n != null && n !== !1 && o`<span ...${r.badge} class=${q("f-badge", r.badge?.class)}>${n}</span>`}
  </li>`;
}
function et({ tone: e = "info", icon: t, actions: n, class: r, children: i, ...a }) {
	return J("Alert", "tone", e, [
		"info",
		"success",
		"warning",
		"danger"
	]), o`<div class=${q("f-alert", `f-alert--${e}`, r)} ...${a}>
    ${t != null && o`<span class="f-alert__icon" aria-hidden="true">${t}</span>`}
    <div class="f-alert__body">${i}</div>
    ${n != null && o`<div class="f-alert__actions">${n}</div>`}
  </div>`;
}
function tt({ tone: e = "neutral", align: t = "center", class: n, children: r, ...i }) {
	J("Divider", "tone", e, ["neutral", "accent"]), J("Divider", "align", t, ["center", "start"]);
	let a = typeof r == "string" ? r.trim() : "", s = r != null && r !== !1 && a !== "" ? r : null;
	if (s == null && r != null && typeof r != "string") throw Error("FruitUI Divider text is a string, so it names the separator.");
	return o`<div
    role="separator"
    aria-label=${i["aria-label"] ?? (a || void 0)}
    class=${q("f-divider", e === "accent" && "f-divider--accent", t === "start" && "f-divider--start", n)}
    ...${i}
  >
    ${s != null && o`<span aria-hidden="true">${s}</span>`}
  </div>`;
}
function nt({ class: e, ...t }) {
	return o`<span class=${q("f-spinner", e)} aria-hidden="true" ...${t}></span>`;
}
function rt({ title: e, variant: t = "box", class: n, children: r, ...i }) {
	return J("Disclosure", "variant", t, ["box", "quiet"]), o`<details class=${q("f-disclosure", t === "quiet" && "f-disclosure--quiet", n)} ...${i}>
    <summary>${e}</summary>
    <div>${r}</div>
  </details>`;
}
function Q({ showLabel: e = "Show More", hideLabel: t = "Show Less", class: n, children: r, ...a }) {
	let s = i(), [c, l] = Z(s, se, {
		overflowing: !1,
		showingAll: !1,
		height: 0
	});
	return o`<div
    ref=${s}
    class=${q("f-more", n)}
    data-overflowing=${c.overflowing ? "" : void 0}
    style=${{ "--f-more-height": `${c.height}px` }}
    ...${a}
  >
    <div class="f-more__content">${r}</div>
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
function it({ open: e = !1, onClose: n, size: r = "medium", class: a, children: s, ...c }) {
	J("Dialog", "size", r, ["medium", "large"]);
	let l = i(), u = i(n);
	return u.current = n, t(() => {
		let e = l.current, t = () => u.current?.(e.returnValue);
		return e.addEventListener("close", t), () => {
			e.removeEventListener("close", t), e.open && e.close();
		};
	}, []), t(() => {
		let t = l.current;
		e && !t.open ? (t.returnValue = "", t.showModal()) : !e && t.open && t.close();
	}, [e]), o`<dialog ref=${l} class=${q("f-dialog", r === "large" && "f-dialog--large", a)} ...${c}>
    ${s}
  </dialog>`;
}
function at({ duration: e = 4e3, message: t = null, tone: a = null, class: s, ...c }) {
	let l = i(), [{ notice: u, actionLabel: d }, f] = Z(l, r(() => () => ve({
		duration: e,
		message: t,
		tone: a ?? "neutral"
	}), []), {
		notice: "",
		actionLabel: ""
	}, n), p = (e) => e ? void 0 : "display: none";
	return o`<div
    ref=${l}
    role="status"
    aria-live="polite"
    class=${q("f-toast", s)}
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
function ot({ id: e = "fruit-confirm", confirmLabel: t = "OK", cancelLabel: r = "Cancel", class: a, ...s }) {
	let c = i(), [{ request: l }] = Z(c, be, { request: {
		title: "",
		message: "",
		confirm: "",
		cancel: "",
		tone: "default"
	} }, n);
	return o`<dialog
    ref=${c}
    role="alertdialog"
    id=${e}
    aria-labelledby=${`${e}-title`}
    aria-describedby=${`${e}-message`}
    data-fruit-confirm-label=${t}
    data-fruit-cancel-label=${r}
    class=${q("f-dialog", "f-confirm", a)}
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
function st({ closeLabel: e = "Close", loadingLabel: t = "Loading…", errorMessage: n = "Could not load this content.", retryLabel: r = "Try Again" }) {
	return o`<template
    data-fruit-remote-dialog
    data-fruit-close-label=${e}
    data-fruit-loading-label=${t}
    data-fruit-error-message=${n}
    data-fruit-retry-label=${r}
  ></template>`;
}
var ct = {
	copy: "Copy",
	copied: "Copied",
	failed: "Could not copy"
};
function lt({ value: e = "", variant: t = "default", size: n = "regular", messages: r = {}, class: a, children: s, ...c }) {
	J("CopyButton", "variant", t, [
		"default",
		"primary",
		"ghost"
	]), J("CopyButton", "size", n, [
		"small",
		"regular",
		"large"
	]);
	let l = i();
	X(l, le);
	let u = {
		...ct,
		...r
	}, d = s == null || s === !1 || s === "";
	return o`<span
    ref=${l}
    class="f-copy"
    data-fruit-copied-message=${u.copied}
    data-fruit-failed-message=${u.failed}
  >
    <button
      type="button"
      data-fruit-copy=${e}
      aria-label=${d ? u.copy : void 0}
      class=${q("f-button", t !== "default" && `f-button--${t}`, n !== "regular" && `f-button--${n}`, d && "f-button--icon", a)}
      ...${c}
    >
      <svg class="f-icon f-copy__icon" viewBox="0 0 24 24" aria-hidden="true">
        <rect width="14" height="14" x="8" y="8" rx="2" ry="2" />
        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" />
      </svg>
      <svg class="f-icon f-copy__done-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
      ${!d && o`<span class="f-copy__label">${s}</span><span class="f-copy__done">${u.copied}</span>`}
    </button>
    <span class="f-sr-only" role="status"></span>
  </span>`;
}
function ut({ class: e, children: t, ...n }) {
	return o`<section class=${q("f-card", e)} ...${n}>${t}</section>`;
}
function dt({ text: e, textId: t, class: n, children: r, ...a }) {
	if (e == null || String(e).trim() === "" || typeof t != "string" || t === "" || /\s/.test(t)) throw Error("FruitUI Tooltip requires text and a textId that its trigger references with aria-describedby.");
	let s = i();
	return X(s, w), o`<span ref=${s} class=${q("f-tooltip", n)} ...${a}
    >${r}<span class="f-tooltip__text" role="tooltip" id=${t}>${e}</span></span
  >`;
}
function ft({ legend: e, legendHidden: t = !1, class: n, children: r, ...i }) {
	if (e == null || String(e).trim() === "") throw Error("FruitUI Segmented requires a legend.");
	return J("Segmented", "legendHidden", t, [!0, !1]), o`<fieldset class=${q("f-fieldset", n)} ...${i}>
    <legend class=${t ? "f-sr-only" : void 0}>${e}</legend>
    <div class="f-segmented">${r}</div>
  </fieldset>`;
}
function pt({ children: e, ...t }) {
	return o`<label><input type="radio" ...${t} /><span>${e}</span></label>`;
}
function mt({ class: e, children: t, ...n }) {
	return o`<table class=${q("f-table", e)} ...${n}>
    ${t}
  </table>`;
}
function ht({ class: e, children: t, ...n }) {
	return o`<dl class=${q("f-description-list", e)} ...${n}>${t}</dl>`;
}
var gt = {
	label: "Pagination",
	range: ":first–:last of :total",
	previous: "Previous",
	next: "Next",
	page: "Page :page"
}, _t = (e, t) => Object.entries(t).reduce((e, [t, n]) => e.split(`:${t}`).join(String(n)), e);
function vt(e, t, n = 3) {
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
function yt({ page: e = 1, total: t, perPage: n, href: r, onPage: i, messages: a = {}, class: s, ...c }) {
	let l = Math.max(1, Math.ceil(t / n));
	if (l <= 1 && e <= 1) return null;
	let u = {
		...gt,
		...a
	}, d = (e) => (t) => {
		!i || t.button > 0 || t.metaKey || t.ctrlKey || t.shiftKey || t.altKey || (t.preventDefault(), i(e));
	}, f = (e, t, n = {}) => r ? o`<a class="f-button" href=${r(e)} onClick=${d(e)} ...${n}>${t}</a>` : o`<button class="f-button" type="button" onClick=${d(e)} ...${n}>${t}</button>`, p = Math.min(t, (e - 1) * n + 1), m = Math.min(t, e * n);
	return o`<nav class=${q("f-pagination", s)} aria-label=${u.label} ...${c}>
    <span>${_t(u.range, {
		first: p,
		last: m,
		total: t
	})}</span>
    <div class="f-pagination__controls">
      ${e <= 1 ? o`<button class="f-button" type="button" disabled>${u.previous}</button>` : f(e - 1, u.previous, { rel: r ? "prev" : void 0 })}
      ${vt(e, l).map((t, n) => t === null ? o`<span key=${`gap-${n}`} aria-hidden="true">...</span>` : f(t, String(t), {
		key: t,
		"aria-label": _t(u.page, { page: t }),
		"aria-current": t === e ? "page" : void 0
	}))}
      ${e >= l ? o`<button class="f-button" type="button" disabled>${u.next}</button>` : f(e + 1, u.next, { rel: r ? "next" : void 0 })}
    </div>
  </nav>`;
}
function bt({ lines: e = 3, class: t, ...n }) {
	if (!Number.isInteger(e) || e < 1 || e > 20) throw Error("FruitUI Skeleton lines must be a whole number from 1 to 20.");
	return o`<div class=${q("f-skeleton", t)} aria-hidden="true" ...${n}>
    ${Array.from({ length: e }, (e, t) => o`<div key=${t} class="f-skeleton__line"></div>`)}
  </div>`;
}
function xt({ density: e = "comfortable", class: t, children: n, ...r }) {
	return J("Thread", "density", e, ["comfortable", "compact"]), o`<ol
    role="list"
    class=${q("f-thread", e === "compact" && "f-thread--compact", t)}
    ...${r}
  >
    ${n}
  </ol>`;
}
function St({ label: e = "Message History", latestLabel: n = "Jump to Latest", handle: r = null, class: a, children: s, ...c }) {
	let l = i(), [u, d] = Z(l, ae, { awayFromLatest: !1 });
	return t(() => {
		if (r) return r.current = d.current, () => {
			r.current = null;
		};
	}, [r]), o`<div
    ref=${l}
    role="region"
    tabindex="0"
    aria-label=${e}
    class=${q("f-pane__scroll", "f-history", a)}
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
var Ct = {
	danger: o`<circle cx="12" cy="12" r="10" /><line x1="12" x2="12" y1="8" y2="12" /><line
      x1="12"
      x2="12.01"
      y1="16"
      y2="16"
    />`,
	warning: o`<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" /><path
      d="M12 9v4"
    /><path d="M12 17h.01" />`,
	neutral: o`<circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" />`
};
function wt({ layout: e = "inline", variant: t = "default", direction: n = "incoming", mine: r = !1, continued: i = !1, datetime: a = null, avatar: s, author: c, meta: l, headers: u, time: d, status: f, original: p, attachments: m, footer: h, actions: g, actionsLabel: _ = "Message actions", slots: v = {}, class: y, children: b, ...x }) {
	if (J("Message", "layout", e, ["inline", "stacked"]), J("Message", "variant", t, [
		"default",
		"note",
		"generated"
	]), J("Message", "direction", n, ["incoming", "outgoing"]), typeof r != "boolean") throw Error("FruitUI message mine must be a boolean.");
	if (typeof i != "boolean") throw Error("FruitUI message continued must be a boolean.");
	if (i && t !== "default") throw Error("FruitUI message continued joins a message to the one before it from the same person; notes and generated text keep their own header.");
	if (r && n !== "outgoing") throw Error("FruitUI message mine marks a sent message; use it with direction=\"outgoing\".");
	let S = (e) => e != null && e !== !1, { tone: C = "neutral", class: w, ...ee } = v.status ?? {};
	S(f) && J("Message status", "tone", C, [
		"neutral",
		"warning",
		"danger"
	]);
	let { label: T, lang: E, class: te, ...ne } = v.original ?? {};
	if (S(p) && (typeof T != "string" || !T.trim())) throw Error("FruitUI message original needs a label naming it, such as label=\"Translated from Danish\" or label=\"Sent in Danish\".");
	let D = (e, t, n, r = "span") => S(n) ? o`<${r} ...${v[e]} class=${q(t, v[e]?.class)}>${n}</${r}>` : null;
	return o`<article
    class=${q("f-message", e === "stacked" && "f-message--stacked", t === "note" && "f-message--note", n === "outgoing" && "f-message--outgoing", t === "generated" && "f-message--generated", r && "f-message--mine", i && "f-message--continued", y)}
    ...${x}
  >
    ${D("avatar", "f-message__avatar", s)}
    <header class="f-message__header">
      <span class="f-message__identity"
        >${S(c) && o`<strong class="f-message__author">${c}</strong>`}${S(l) && o` <small class="f-message__meta">${l}</small>`}${S(u) && o` <span ...${v.headers} class=${q("f-message__headers", v.headers?.class)}
            >${u}</span
          >`}</span
      >
      ${S(d) && o`<time class="f-message__time" datetime=${a ?? void 0}>${d}</time>`}
    </header>
    ${S(f) && o`<div class=${q("f-message__status", w)} data-tone=${C} ...${ee}>
        <svg class="f-icon f-message__status-icon" viewBox="0 0 24 24" aria-hidden="true">${Ct[C]}</svg
        ><span class="f-message__status-text">${f}</span>
      </div>`}
    <div class="f-message__body">${b}</div>
    ${S(p) && o`<details
        class=${q("f-disclosure", "f-disclosure--quiet", "f-message__original", te)}
        ...${ne}
      >
        <summary>
          <svg class="f-icon f-message__original-icon" viewBox="0 0 24 24" aria-hidden="true">
            <path d="m5 8 6 6" />
            <path d="m4 14 6-6 2-3" />
            <path d="M2 5h12" />
            <path d="M7 2h1" />
            <path d="m22 22-5-10-5 10" />
            <path d="M14 18h6" /></svg
          >${T}
        </summary>
        <div class="f-message__original-text" lang=${E ?? void 0}>${p}</div>
      </details>`}
    ${D("attachments", "f-message__attachments", m, "div")}
    ${D("footer", "f-message__footer", h, "footer")}
    ${S(g) && o`<div
        ...${v.actions}
        role="group"
        aria-label=${_}
        class=${q("f-message__actions", v.actions?.class)}
      >
        ${g}
      </div>`}
  </article>`;
}
function Tt({ datetime: e = null, icon: t, time: n, actions: r, actionsLabel: i = "Event actions", class: a, children: s, ...c }) {
	return o`<div class=${q("f-message-event", a)} ...${c}>
    ${t != null && o`<span class="f-message-event__icon" aria-hidden="true">${t}</span>`}<span
      class="f-message-event__text"
      >${s}</span
    >${n != null && o`<time class="f-message-event__time" datetime=${e ?? void 0}>${n}</time>`}
    ${r != null && o`<div class="f-message-event__actions" role="group" aria-label=${i}>${r}</div>`}
  </div>`;
}
function Et({ thumbnail: e, leading: t, trailing: n, detail: r, actions: i, actionsLabel: a = "Attachment actions", download: s, slots: c = {}, class: l, children: u, ...d }) {
	if (e != null && (t != null || n != null)) throw Error("FruitUI attachment thumbnail replaces the leading and trailing slots; put commands in the actions slot.");
	let f = (e, t, n) => n == null ? null : o`<span ...${c[e]} class=${q(t, c[e]?.class)}>${n}</span>`, p = o`<a
    class=${q("f-attachment", e != null && "f-attachment--thumbnail", l)}
    download=${s === !0 ? "" : s}
    ...${d}
  >
    ${f("thumbnail", "f-attachment__thumbnail", e)}${f("leading", "f-attachment__leading", t)}
    <span class="f-attachment__body"
      >${u}${r != null && o`<small class="f-attachment__detail">${r}</small>`}</span
    >
    ${f("trailing", "f-attachment__trailing", n)}
  </a>`;
	return i == null ? p : o`<span class="f-attachment__frame"
    >${p}<span class="f-attachment__actions" role="group" aria-label=${a}>${i}</span></span
  >`;
}
function Dt({ class: e, children: t, ...n }) {
	let r = t != null && t !== !1 && t !== "";
	return o`<p role="status" class=${q("f-typing", e)} ...${n}>
    ${r && o`<span class="f-typing__dots" aria-hidden="true"><span></span><span></span><span></span></span>${t}`}
  </p>`;
}
function Ot({ placement: e = "bottom", class: t, children: n, ...r }) {
	return J("Composer", "placement", e, ["bottom", "top"]), o`<form class=${q("f-composer", e === "top" && "f-composer--top", t)} ...${r}>
    ${n}
  </form>`;
}
function kt({ label: e, for: t, layout: n = "stacked", description: r = null, error: i = null, class: a, children: s, ...c }) {
	return J("Field", "layout", n, [
		"stacked",
		"row",
		"inline"
	]), o`<div
    class=${q("f-field", n === "row" && "f-field--row", n === "inline" && "f-field--inline", a)}
    ...${c}
  >
    <label class="f-label" for=${t}>${e}</label>
    ${s}
    ${r != null && r !== "" && o`<p class="f-help" id=${t ? `${t}-description` : void 0}>${r}</p>`}
    ${i != null && i !== "" && o`<p class="f-error" id=${t ? `${t}-error` : void 0}>${i}</p>`}
  </div>`;
}
function At({ controlSize: e = "regular", class: t, children: n, ...r }) {
	return J("Select", "controlSize", e, ["regular", "small"]), o`<select class=${q("f-input", e === "small" && "f-input--small", t)} ...${r}>
    ${n}
  </select>`;
}
function jt({ search: e = "local", noMatches: t = "No matches", wrapper: n = {}, class: r, children: a, ...s }) {
	J("Combobox", "search", e, ["local", "server"]);
	let c = i();
	X(c, te);
	let { class: l, ...u } = n;
	return o`<div
    ref=${c}
    class=${q("f-combobox", l)}
    data-fruit-no-matches=${t}
    data-fruit-search=${e === "server" ? "server" : void 0}
    ...${u}
  >
    <select data-fruit-control class=${q("f-input", r)} ...${s}>
      ${a}
    </select>
    <div data-fruit-ui></div>
  </div>`;
}
var Mt = {
	choose: "Choose Date",
	previous: "Previous Month",
	next: "Next Month"
};
function Nt({ type: e = "date", labels: t = {}, wrapper: n = {}, class: r, ...a }) {
	J("DateField", "type", e, ["date", "datetime-local"]);
	let s = i();
	X(s, ie);
	let c = {
		...Mt,
		...t
	}, { class: l, ...u } = n;
	return o`<div
    ref=${s}
    class=${q("f-date-picker", l)}
    data-fruit-label=${c.choose}
    data-fruit-previous-label=${c.previous}
    data-fruit-next-label=${c.next}
    ...${u}
  >
    <input type=${e} aria-haspopup="dialog" class=${q("f-input", r)} ...${a} />
    <div data-fruit-ui></div>
  </div>`;
}
var Pt = (e) => String(e).toLowerCase().normalize("NFKD").replace(/[^\p{L}\p{N}]+/gu, "-").replace(/^-+|-+$/g, "");
function Ft({ title: e = null, level: t = 2, footer: n = null, id: r, class: i, children: a, ...s }) {
	J("FormSection", "level", t, [
		2,
		3,
		4
	]);
	let c = e != null && e !== "" ? `${r ?? `f-section-${Pt(e)}`}-title` : void 0, l = `h${t}`;
	return o`<section id=${r} class=${q("f-form-section", i)} aria-labelledby=${c} ...${s}>
    ${c && o`<${l} class="f-form-section__title" id=${c}>${e}<//>`}
    <div class="f-form-section__rows">${a}</div>
    ${n != null && n !== "" && o`<p class="f-form-section__footer">${n}</p>`}
  </section>`;
}
function It({ description: e = null, id: t, children: n, ...r }) {
	let i = e != null && e !== "" ? `${t ?? "f-choice"}-choice-description` : void 0, a = o`<label class="f-switch">
    <input type="checkbox" role="switch" id=${t} aria-describedby=${i} ...${r} />
    <span>${n}</span>
  </label>`;
	return i ? o`<div class="f-choice">
        ${a}
        <p class="f-help f-choice__description" id=${i}>${e}</p>
      </div>` : a;
}
var Lt = {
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
function Rt({ name: e = "accent", value: t = "blue", onChange: n, disabled: r = !1, messages: i = {}, class: a, ...s }) {
	J("AccentPicker", "value", t, K);
	let c = {
		...Lt,
		...i
	};
	return o`<div role="radiogroup" class=${q("f-accent-picker", a)} aria-label=${c.label} ...${s}>
    ${K.map((i) => o`<label key=${i} class="f-accent-picker__option" data-fruit-accent=${i} title=${c[i]}>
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
var zt = {
	placeholder: "Add an item",
	removeLabel: "Remove {value}",
	removedMessage: "Removed {value}",
	countMessage: "{count} items",
	invalidMessage: "Check this value before adding it.",
	lengthMessage: "Use at most {count} characters.",
	suggestionsLabel: "Suggestions",
	suggestionsCountMessage: "{count} suggestions",
	noSuggestions: "No suggestions"
}, $ = (e) => `data-fruit-${e.replace(/[A-Z]/g, (e) => `-${e.toLowerCase()}`)}`, Bt = {
	label: "Suggestions",
	countMessage: "{count} suggestions",
	noSuggestions: "No suggestions"
};
function Vt({ trigger: e = null, options: t = null, messages: n = {}, class: r, children: a, ...s }) {
	if (e != null && !/^[^\s\w]{1,2}$/u.test(e)) throw Error("FruitUI Autocomplete trigger must be one or two punctuation characters, such as @ or :.");
	let c = i();
	X(c, ce);
	let l = {
		...Bt,
		...n
	}, u = {};
	for (let e of Object.keys(Bt)) u[$(e)] = l[e];
	return o`<div
    ref=${c}
    class=${q("f-autocomplete", r)}
    data-fruit-trigger=${e ?? void 0}
    ...${u}
    ...${s}
  >
    ${a} ${t != null && o`<datalist>${t}</datalist>`}
    <div data-fruit-ui></div>
  </div>`;
}
function Ht({ value: e = "", options: n = null, search: r = "local", submit: a = "text", messages: c = {}, wrapper: l = {}, class: u, ...d }) {
	J("TokenField", "search", r, ["local", "server"]), J("TokenField", "submit", a, ["text", "list"]);
	let f = i(), p = i();
	t(() => (p.current.value = e, s(f.current, ne).destroy), []);
	let m = {
		...zt,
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
	return o`<div
    ref=${f}
    class=${q("f-token-field", g)}
    data-fruit-submit=${a === "list" ? "list" : void 0}
    data-fruit-search=${n == null ? void 0 : r}
    ...${h}
    ...${_}
  >
    <textarea data-fruit-control ref=${p} class=${q("f-input", u)} ...${d}></textarea>
    ${n != null && o`<datalist>${n}</datalist>`}
    <div data-fruit-ui></div>
  </div>`;
}
function Ut({ trigger: e, triggerProps: t = {}, placement: n = "below", class: r, children: a, ...s }) {
	J("FloatingDisclosure", "placement", n, ["below", "above"]);
	let c = i();
	return X(c, ee), o`<details
    ref=${c}
    class=${q("f-floating-disclosure", n === "above" && "f-floating-disclosure--above", r)}
    ...${s}
  >
    <summary ...${t}>${e}</summary>
    <div class="f-floating-disclosure__content">${a}</div>
  </details>`;
}
function Wt({ label: e = null, wrapper: t = {}, class: n, ...r }) {
	let { class: i, ...a } = t;
	return o`<div class=${q("f-search", i)} ...${a}>
    <svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true">
      <path d="m21 21-4.34-4.34" />
      <circle cx="11" cy="11" r="8" />
    </svg>
    <input type="search" aria-label=${e ?? void 0} class=${q("f-input", n)} ...${r} />
  </div>`;
}
var Gt = [
	"neutral",
	"working",
	"warning",
	"danger"
];
function Kt({ title: e, meta: t = null, dismiss: n = null, status: r = null, statusTone: i = "neutral", translation: a = null, translationLang: s = void 0, translationLabel: c = "Translation", actions: l = null, actionsLabel: u = "Actions", details: d = null, slots: f = {}, showLabel: p = "Show More", hideLabel: m = "Show Less", class: h, children: g, ..._ }) {
	J("Suggestion", "statusTone", i, Gt);
	let v = (e) => e != null && e !== !1 && e !== "", y = (e, t, n = {}) => {
		let { class: r, ...i } = f[e] ?? {};
		return {
			class: q(t, r),
			...n,
			...i
		};
	};
	return o`<section aria-label=${e} class=${q("f-suggestion", h)} ...${_}>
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
      ${v(t) && o`<span ...${y("meta", "f-suggestion__meta")}>${t}</span>`}
      ${v(n) && o`<span ...${y("dismiss", "f-suggestion__dismiss")}>${n}</span>`}
    </header>
    ${v(r) && o`<div ...${y("status", "f-suggestion__status", { "data-tone": i })}>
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
    ${v(g) && o`<div class="f-skeleton f-suggestion__placeholder" aria-hidden="true">
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
          <div class="f-skeleton__line"></div>
        </div>
        <div class="f-suggestion__body f-prose">${g}</div>`}
    ${v(a) && o`<div ...${y("translation", "f-suggestion__translation", { lang: s })}>
        <svg class="f-icon f-suggestion__translation-icon" viewBox="0 0 24 24" aria-hidden="true">
          <path d="m5 8 6 6" />
          <path d="m4 14 6-6 2-3" />
          <path d="M2 5h12" />
          <path d="M7 2h1" />
          <path d="m22 22-5-10-5 10" />
          <path d="M14 18h6" />
        </svg>
        <span class="f-sr-only">${c}</span>
        <div class="f-suggestion__translation-text f-prose">${a}</div>
      </div>`}
    ${v(l) && o`<div role="group" aria-label=${u} ...${y("actions", "f-suggestion__actions")}>${l}</div>`}
    ${v(d) && o`<div ...${y("details", "f-suggestion__details")}>
        <${Q} showLabel=${p} hideLabel=${m}>${d}<//>
      </div>`}
  </section>`;
}
function qt({ frame: e = "card", class: t, children: n, ...r }) {
	return J("Workspace", "frame", e, ["card", "fill"]), o`<section class=${q("f-workspace", e === "fill" && "f-workspace--fill", t)} ...${r}>
    ${n}
  </section>`;
}
function Jt({ pane: e, flexible: t, variable: n, min: a = 160, max: s = 420, reserve: c = 280, edge: l = "end", valueText: u = "{count} pixels", class: d, ...f }) {
	if (!f["aria-label"] && !f["aria-labelledby"]) throw Error("FruitUI Splitter needs aria-label or aria-labelledby.");
	let p = i();
	return X(p, r(() => {
		let r = {
			pane: e,
			flexible: t,
			variable: n,
			min: a,
			max: s,
			reserve: c,
			edge: l
		};
		return ue(r), () => ue(r);
	}, [
		e,
		t,
		n,
		a,
		s,
		c,
		l
	])), o`<div
    ref=${p}
    class=${q("f-splitter", d)}
    data-fruit-value-text=${u}
    ...${f}
    role="separator"
    tabindex="0"
    aria-orientation="vertical"
    aria-controls=${e}
    data-edge=${l}
  ></div>`;
}
function Yt({ class: e, children: t, ...n }) {
	let r = i();
	return X(r, ge), o`<div ref=${r} class=${q("f-drilldown", e)} ...${n}>${t}</div>`;
}
function Xt({ title: e, optional: t = !1, back: n = null, actions: r = null, id: i, class: a, children: s, ...c }) {
	J("DrilldownColumn", "optional", t, [!0, !1]);
	let l = typeof e == "string" ? e.trim() : "";
	if (l === "") throw Error("FruitUI DrilldownColumn requires a title that names its level.");
	let u = (i ?? "f-level-" + l.normalize("NFKD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "")) + "-title";
	return o`<section
    id=${i}
    class=${q("f-drilldown__column", t && "f-drilldown__column--optional", a)}
    ...${c}
    aria-labelledby=${u}
  >
    <header class="f-drilldown__header">
      ${n}
      <h2 class="f-drilldown__title" id=${u} tabindex="-1">${e}</h2>
      ${r != null && o`<div class="f-drilldown__actions">${r}</div>`}
    </header>
    <div class="f-pane__scroll">${s}</div>
  </section>`;
}
function Zt({ href: e, class: t, children: n, ...r }) {
	if (typeof e != "string" || e === "") throw Error("FruitUI BackLink needs an href.");
	return o`<a href=${e} class=${q("f-button", "f-button--ghost", "f-back", t)} ...${r}
    ><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6" /></svg
    ><span>${n}</span></a
  >`;
}
//#endregion
export { Rt as AccentPicker, et as Alert, Et as Attachment, Vt as Autocomplete, Ze as Avatar, Zt as BackLink, Ne as Badge, Me as Button, ut as Card, Fe as Checkbox, Pe as Chip, jt as Combobox, Ot as Composer, ot as Confirmer, Ye as ContextMenu, lt as CopyButton, Nt as DateField, ht as DescriptionList, it as Dialog, rt as Disclosure, tt as Divider, Yt as Drilldown, Xt as DrilldownColumn, Xe as EmptyState, kt as Field, Ut as FloatingDisclosure, Ft as FormSection, St as History, Re as ItemLink, Le as ItemList, ze as ListHeader, Ve as Menu, Ke as MenuCheckbox, qe as MenuGroup, He as MenuItem, Ue as MenuLink, Ge as MenuRadio, Je as MenuSeparator, wt as Message, Tt as MessageEvent, Q as More, $e as Notification, Qe as NotificationGroup, yt as Pagination, st as RemoteDialog, Wt as Search, pt as Segment, ft as Segmented, At as Select, Be as SelectionBar, bt as Skeleton, nt as Spinner, Jt as Splitter, Kt as Suggestion, It as Switch, mt as Table, xt as Thread, at as Toaster, Ht as TokenField, dt as Tooltip, Dt as Typing, qt as Workspace, s as attach, ye as confirm, F as copyText, G as dialog, je as listen, _e as toast, X as useBehaviour };
