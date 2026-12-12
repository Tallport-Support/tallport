/**
 * Runs a FruitUI behaviour (fruitMenu, fruitContextMenu, fruitListSelection…) on an element without
 * Alpine, for markup a script draws, such as the Preact components. The behaviour gets what it uses
 * of Alpine: `$el` and `$nextTick`. State it sets, such as a context menu's `target`, is reported to
 * `onChange(name, value)`; `nextTick` waits until the host has drawn that change (by default the
 * next task, after a Preact render). Returns `destroy()`, which ends it, and `state`, the behaviour
 * itself, whose methods (Show More's toggle, a history's jumpToLatest) the host may call.
 */
export function attach(element, behaviour, { onChange, nextTick = callback => setTimeout(callback, 0) } = {}) {
  if (!(element instanceof Element)) throw new Error('FruitUI attach needs an element.');
  if (typeof behaviour !== 'function') throw new Error('FruitUI attach needs a behaviour, such as fruitMenu.');
  const state = behaviour();
  const scope = new Proxy(state, {
    get(target, name, receiver) {
      if (name === '$el') return element;
      if (name === '$nextTick') return callback => nextTick(callback);
      return Reflect.get(target, name, receiver);
    },
    set(target, name, value, receiver) {
      const changed = target[name] !== value;
      const done = Reflect.set(target, name, value, receiver);
      if (changed) onChange?.(name, value);
      return done;
    },
  });
  scope.init?.();
  let attached = true;
  return {
    state: scope,
    destroy() {
      if (!attached) return;
      attached = false;
      scope.destroy?.();
    },
  };
}
