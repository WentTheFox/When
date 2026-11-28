import type { Directive } from 'vue';

/**
 * `v-when-visible="callback"`: calls the callback once, the first time the element comes into view (a little before,
 * so what is about to scroll in is ready). Used to compute per-row work (icon rules) only for rows that are on screen.
 * Without IntersectionObserver (old browsers, tests) it calls right away.
 */
const MARGIN = '200px';
const callbacks = new WeakMap<Element, () => void>();
let observer: IntersectionObserver | null = null;

function shared(): IntersectionObserver {
  observer ??= new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (!entry.isIntersecting) continue;

      const callback = callbacks.get(entry.target);
      observer?.unobserve(entry.target);
      callbacks.delete(entry.target);
      callback?.();
    }
  }, { rootMargin: MARGIN });

  return observer;
}

export const vWhenVisible: Directive<Element, () => void> = {
  mounted(el, binding) {
    if (typeof IntersectionObserver === 'undefined') {
      binding.value();
      return;
    }

    callbacks.set(el, binding.value);
    shared().observe(el);
  },
  unmounted(el) {
    callbacks.delete(el);
    observer?.unobserve(el);
  },
};
