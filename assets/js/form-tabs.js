/*
 * Tabs for long forms.
 *
 * Add data-form-tab="Label" to the first field (or heading) of each group. The
 * fields stay where they are in the page and are only shown or hidden, so
 * names, values, handlers and submitting do not change. Using a label again
 * adds the fields to that tab. Without JavaScript the whole form is shown.
 *
 * - Button rows stay visible under every tab; data-form-tab="*" keeps any
 *   other block visible.
 * - A field that fails validation opens its own tab and marks it.
 * - Loaded on every page by includes/accessibility-widget.php.
 */
(function () {
  'use strict';

  const FIELD = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea';
  const FOOTER = '.modal-footer, .form-actions, .fb-actions, .referral-form-footer';
  const INVALID = '[aria-invalid="true"], .is-invalid, .is-over, [role="alert"]:not([hidden])';
  let count = 0;

  function commonParent(nodes) {
    let parent = nodes[0].parentElement;
    while (parent && !nodes.every((node) => parent.contains(node) && parent !== node)) parent = parent.parentElement;
    return parent;
  }

  function isFooter(node) {
    if (node.matches(FOOTER)) return true;
    const submit = 'button[type="submit"], button:not([type]), input[type="submit"]';
    return (node.matches(submit) || node.querySelector(submit) !== null) && !node.matches(FIELD) && !node.querySelector(FIELD);
  }

  function setup(form) {
    const markers = Array.from(form.querySelectorAll('[data-form-tab]')).filter((node) => node.closest('form') === form);
    const labels = new Set(markers.map((node) => node.dataset.formTab).filter((label) => label && label !== '*'));
    if (labels.size < 2 || form.dataset.formTabsReady) return;
    const box = commonParent(markers);
    if (!box || !form.contains(box)) return;
    form.dataset.formTabsReady = '1';

    const tabs = [];
    let current = null;
    let first = null;
    Array.from(box.children).forEach((child) => {
      const marker = child.matches('[data-form-tab]') ? child : child.querySelector('[data-form-tab]');
      const label = marker ? marker.dataset.formTab : '';
      if (label && label !== '*') {
        first = first || child;
        current = tabs.find((tab) => tab.label === label);
        if (!current) tabs.push(current = { label: label, nodes: [] });
      }
      if (!current || label === '*' || isFooter(child) || child.matches('script, style, input[type="hidden"]')) return;
      current.nodes.push(child);
      if (marker === child && !child.matches(FIELD) && !child.querySelector(FIELD)) child.classList.add('ft-heading');
    });
    if (tabs.length < 2) return;

    const id = 'form-tabs-' + (++count);
    const list = document.createElement('div');
    list.className = 'ft-tabs full';
    list.setAttribute('role', 'tablist');
    list.setAttribute('aria-label', 'Form sections');
    let active = 0;

    function show(index, focus) {
      active = index;
      tabs.forEach((tab, i) => {
        tab.button.setAttribute('aria-selected', String(i === index));
        tab.button.tabIndex = i === index ? 0 : -1;
        tab.nodes.forEach((node) => node.classList.toggle('ft-off', i !== index));
      });
      const button = tabs[index].button;
      list.scrollLeft = button.offsetLeft - (list.clientWidth - button.offsetWidth) / 2;
      if (focus) button.focus({ preventScroll: true });
    }

    function tabOf(node) {
      return tabs.findIndex((tab) => tab.nodes.some((part) => part.contains(node)));
    }

    tabs.forEach((tab, i) => {
      tab.nodes.forEach((node, n) => { if (!node.id) node.id = id + '-' + i + '-' + n; });
      const button = tab.button = document.createElement('button');
      button.type = 'button';
      button.className = 'ft-tab';
      button.setAttribute('role', 'tab');
      button.setAttribute('aria-controls', tab.nodes.map((node) => node.id).join(' '));
      button.textContent = tab.label;
      button.addEventListener('click', () => show(i));
      button.addEventListener('keydown', (event) => {
        const last = tabs.length - 1;
        const next = { ArrowRight: i === last ? 0 : i + 1, ArrowLeft: i === 0 ? last : i - 1, Home: 0, End: last }[event.key];
        if (next === undefined) return;
        event.preventDefault();
        show(next, true);
      });
      list.appendChild(button);
    });
    box.insertBefore(list, first);
    show(0);

    // The browser reports every invalid field in order: open the first one's tab.
    let reported = false;
    form.addEventListener('invalid', (event) => {
      const index = tabOf(event.target);
      if (index < 0) return;
      tabs[index].button.classList.add('has-error');
      if (reported) return;
      reported = true;
      setTimeout(() => { reported = false; }, 0);
      if (index !== active) show(index);
    }, true);

    form.addEventListener('input', (event) => {
      const index = tabOf(event.target);
      if (index < 0 || !tabs[index].button.classList.contains('has-error')) return;
      const broken = tabs[index].nodes.some((node) => node.matches(':invalid') || node.querySelector(':invalid'));
      tabs[index].button.classList.toggle('has-error', broken);
    });

    // Pages with their own checks: runs after their submit handler.
    window.addEventListener('submit', (event) => {
      if (event.target !== form) return;
      if (event.defaultPrevented) {
        const bad = Array.from(form.querySelectorAll(INVALID)).find((node) => tabOf(node) >= 0);
        if (!bad) return;
        const index = tabOf(bad);
        if (index !== active) show(index);
        const field = bad.matches(FIELD) ? bad : bad.querySelector(FIELD);
        if (field) field.focus();
      } else if (form.noValidate && !(event.submitter && event.submitter.formNoValidate) && !form.checkValidity()) {
        event.preventDefault();
        form.reportValidity();
      }
    });

    form.addEventListener('reset', () => show(0));

    // Start at the first tab each time a dialog holding the form is opened.
    if (window.ResizeObserver) {
      let hidden = form.offsetWidth === 0;
      new ResizeObserver(() => {
        const now = form.offsetWidth === 0;
        if (hidden && !now) {
          tabs.forEach((tab) => tab.button.classList.remove('has-error'));
          show(0);
        }
        hidden = now;
      }).observe(form);
    }
  }

  function init() {
    document.querySelectorAll('form').forEach((form) => {
      if (form.querySelector('[data-form-tab]')) setup(form);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
