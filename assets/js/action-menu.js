/*
 * Row action menus.
 *
 * Turns the row of action buttons in a table row or list card into one
 * three-dot (kebab) menu. The original links, buttons and forms are moved, not
 * copied, so permissions, confirm prompts, CSRF fields and click handlers keep
 * working. Loaded on every page by includes/accessibility-widget.php.
 *
 * - Any table column headed "Action", "Actions" or "Manage" is picked up, and a
 *   last column with no heading when it holds a known wrapper.
 * - Known wrappers (WRAPPERS below) are picked up in rows and cards.
 * - Add data-action-menu to any other wrapper to opt in.
 * - Add data-action-menu="off" to a wrapper, or data-action-keep to a single
 *   control, to leave it as it is.
 * - Forms with fields the user fills in are never moved into a menu.
 */
(function () {
  'use strict';

  // The menu opens in the browser's top layer so scrolling tables cannot clip
  // it. Without that support the original buttons simply stay visible.
  if (!('popover' in HTMLElement.prototype)) return;

  const ROW_WRAPPERS = [
    '.tbl-actions', '.table-actions', '.action-buttons', '.meal-row-actions', '.loa-table-actions',
    '.rs-row-actions', '.cm-actions', '.mi-actions', '.actions'
  ].map((selector) => 'td ' + selector);
  const CARD_WRAPPERS = [
    '.iv-li-actions', '.folder-card-actions', '.vdl-file-actions', '.doc-row-actions',
    '.match-actions', '.survey-table-actions', '[data-action-menu]'
  ];
  const WRAPPERS = ROW_WRAPPERS.concat(CARD_WRAPPERS).join(',');
  const HEADING = /^(actions?|manage)$/i;
  const ICON_LABELS = [
    [/trash/, 'Delete'], [/unlink/, 'Remove'], [/edit|pen|pencil/, 'Edit'], [/eye/, 'View'],
    [/download/, 'Download'], [/upload/, 'Upload'], [/check/, 'Approve'], [/times|xmark|ban/, 'Reject'],
    [/key/, 'Change password'], [/link/, 'Assignments'], [/users/, 'People'], [/folder/, 'Open folder'],
    [/bell/, 'Send reminder'], [/envelope|paper-plane/, 'Send'], [/copy|clone/, 'Duplicate'],
    [/cog|gear/, 'Settings'], [/list|bars/, 'View records'], [/file/, 'Open file']
  ];
  let count = 0;
  let openMenu = null;

  const clean = (text) => String(text || '').replace(/\s+/g, ' ').trim();

  function labelFor(control) {
    const text = clean(control.textContent);
    const hint = clean(control.getAttribute('title')) || clean(control.getAttribute('aria-label'));
    if (text && !/^[\d,.]+$/.test(text)) return { text: '', full: text };
    let label = hint;
    if (!label) {
      const icon = control.querySelector('i')?.className || '';
      label = (ICON_LABELS.find(([pattern]) => pattern.test(icon)) || [])[1] || '';
    }
    if (!label) {
      const action = control.closest('form')?.querySelector('input[name="action"]')?.value || 'Open';
      label = clean(action.replace(/[_-]+/g, ' '));
      label = label.charAt(0).toUpperCase() + label.slice(1);
    }
    return { text: label, full: label };
  }

  const isDanger = (control) =>
    /(^|[\s-])(danger|delete|remove)\b/.test(control.className) || !!control.querySelector('.fa-trash, .fa-trash-alt, .fa-trash-can');

  function collect(wrapper) {
    const entries = [];
    wrapper.querySelectorAll('form, a[href], button').forEach((node) => {
      if (node.closest('.am-panel, .am-toggle, [data-action-keep]')) return;
      const form = node.closest('form');
      if (node !== form && form && wrapper.contains(form)) return; // handled with its form
      if (node === form) {
        const fields = node.querySelectorAll('input:not([type=hidden]):not([type=submit]), select, textarea');
        const buttons = [...node.querySelectorAll('button, input[type=submit]')];
        if (fields.length || !buttons.length || buttons.some((button) => button.tagName === 'INPUT')) return;
        entries.push({ node, controls: buttons });
      } else {
        entries.push({ node, controls: [node] });
      }
    });
    return entries;
  }

  function rowName(wrapper) {
    const holder = wrapper.closest('tr, li, article, [class*="card"]');
    if (!holder) return '';
    const strong = [...holder.querySelectorAll('strong, h3, h4, .folder-name')].find((el) => !wrapper.contains(el) && clean(el.textContent));
    const cell = strong || [...(holder.cells || [])].find((el) => !el.contains(wrapper) && /[a-z]{2}/i.test(el.textContent));
    return cell ? clean(cell.textContent).slice(0, 60) : '';
  }

  function close(returnFocus) {
    if (!openMenu) return;
    const { toggle, panel } = openMenu;
    openMenu = null;
    toggle.setAttribute('aria-expanded', 'false');
    if (panel.isConnected && panel.matches(':popover-open')) panel.hidePopover();
    if (returnFocus) toggle.focus();
  }

  function place(toggle, panel) {
    panel.style.left = '0px';
    panel.style.top = '0px';
    const button = toggle.getBoundingClientRect();
    const box = panel.getBoundingClientRect();
    // Large screens zoom the document, so convert viewport px back to CSS px.
    const zoom = panel.offsetWidth ? box.width / panel.offsetWidth : 1;
    const gap = 6 * zoom;
    const edge = 8 * zoom;
    let left = button.right - box.width;
    let top_ = button.bottom + gap;
    if (top_ + box.height > window.innerHeight - edge && button.top - gap - box.height > edge) {
      top_ = button.top - gap - box.height;
    }
    left = Math.max(edge, Math.min(left, window.innerWidth - box.width - edge));
    top_ = Math.max(edge, Math.min(top_, window.innerHeight - box.height - edge));
    panel.style.left = (left - box.left) / zoom + 'px';
    panel.style.top = (top_ - box.top) / zoom + 'px';
  }

  const usable = (panel) => [...panel.querySelectorAll('.am-item')].filter((item) => !item.disabled && item.getClientRects().length);

  function open(toggle, panel, focus) {
    close(false);
    panel.showPopover();
    place(toggle, panel);
    toggle.setAttribute('aria-expanded', 'true');
    openMenu = { toggle, panel };
    const items = usable(panel);
    if (focus && items.length) items[focus === 'last' ? items.length - 1 : 0].focus();
  }

  function enhance(wrapper) {
    if (wrapper.dataset.actionMenu === 'off' || wrapper.dataset.actionMenu === 'ready') return;
    if (wrapper.closest('.modal, .modal-overlay, [role="dialog"], [data-action-menu="ready"]')) return;
    const entries = collect(wrapper);
    if (!entries.length) return;
    wrapper.dataset.actionMenu = 'ready';

    const id = 'action-menu-' + (++count);
    const name = rowName(wrapper);
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'am-toggle';
    toggle.title = 'Actions';
    toggle.setAttribute('aria-label', name ? 'Actions for ' + name : 'Actions');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-controls', id);
    toggle.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><g fill="currentColor"><circle cx="12" cy="5" r="1.9"/><circle cx="12" cy="12" r="1.9"/><circle cx="12" cy="19" r="1.9"/></g></svg>';

    const panel = document.createElement('div');
    panel.className = 'am-panel';
    panel.id = id;
    panel.setAttribute('popover', 'manual');
    panel.setAttribute('role', 'group');
    panel.setAttribute('aria-label', toggle.getAttribute('aria-label'));

    // Destructive actions go last, below a divider.
    const danger = (entry) => entry.controls.every(isDanger);
    const ordered = entries.filter((entry) => !danger(entry)).concat(entries.filter(danger));
    ordered.forEach((entry, index) => {
      if (danger(entry) && index > 0 && !danger(ordered[index - 1])) {
        const divider = document.createElement('div');
        divider.className = 'am-divider';
        panel.appendChild(divider);
      }
      entry.controls.forEach((control) => {
        const label = labelFor(control);
        control.classList.add('am-item');
        if (isDanger(control)) control.classList.add('am-item--danger');
        if (label.text) {
          // A bare number beside the icon becomes "View responses (3)"; a number
          // in its own badge element stays as it is, after the label.
          const loose = [...control.childNodes].filter((child) => child.nodeType === 3);
          const number = clean(loose.map((child) => child.textContent).join(' '));
          loose.forEach((child) => child.remove());
          const span = document.createElement('span');
          span.textContent = label.text + (number ? ' (' + number + ')' : '');
          const icon = control.querySelector(':scope > i, :scope > svg');
          if (icon) icon.after(span);
          else control.prepend(span);
        }
        if (!control.querySelector('i, svg, img')) control.classList.add('am-item--plain');
      });
      if (entry.node.tagName === 'FORM') entry.node.classList.add('am-form');
      panel.appendChild(entry.node);
    });

    wrapper.classList.add('am-ready');
    wrapper.append(toggle, panel);

    toggle.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      if (openMenu?.panel === panel) close(false);
      else open(toggle, panel, event.detail === 0 ? 'first' : '');
    });
    toggle.addEventListener('keydown', (event) => {
      if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
      event.preventDefault();
      open(toggle, panel, event.key === 'ArrowUp' ? 'last' : 'first');
    });
    panel.addEventListener('keydown', (event) => {
      const items = usable(panel);
      const at = items.indexOf(document.activeElement);
      const target = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: items.length - 1 }[event.key];
      if (target === undefined || !items.length) return;
      event.preventDefault();
      items[(target + items.length) % items.length].focus();
    });
    // Let the item's own handler run first, then close.
    panel.addEventListener('click', (event) => {
      const item = event.target.closest('.am-item');
      if (item && item.getAttribute('aria-disabled') !== 'true') setTimeout(() => close(false), 0);
    }, true);
    panel.addEventListener('focusout', (event) => {
      if (openMenu?.panel === panel && event.relatedTarget && !panel.contains(event.relatedTarget) && event.relatedTarget !== toggle) close(false);
    });
  }

  function markOverflow() {
    document.querySelectorAll('table.am-table').forEach((table) => {
      const box = table.parentElement;
      table.classList.toggle('am-overflow', !!box && box.scrollWidth > box.clientWidth + 1);
    });
  }

  function scan() {
    document.querySelectorAll('table').forEach((table) => {
      const head = table.tHead?.rows[table.tHead.rows.length - 1];
      if (!head) return;
      const last = head.cells.length - 1;
      let index = [...head.cells].findIndex((cell) => HEADING.test(clean(cell.textContent)));
      const unnamed = index < 0 && last >= 0 && !clean(head.cells[last].textContent);
      if (unnamed) index = last;
      if (index < 0) return;
      const isLast = index === last;
      [...table.tBodies].forEach((body) => [...body.rows].forEach((row) => {
        if (row.cells.length !== head.cells.length) return;
        const cell = row.cells[index];
        const wrapper = cell.querySelector(WRAPPERS) || (unnamed ? null : cell);
        if (!wrapper) return;
        enhance(wrapper);
        if (isLast && cell.querySelector('.am-toggle')) {
          cell.classList.add('am-cell');
          head.cells[index].classList.add('am-head');
          table.classList.add('am-table');
        }
      }));
    });
    document.querySelectorAll(WRAPPERS).forEach(enhance);
    markOverflow();
  }

  document.addEventListener('pointerdown', (event) => {
    if (openMenu && !openMenu.panel.contains(event.target) && !openMenu.toggle.contains(event.target)) close(false);
  }, true);
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && openMenu) {
      event.preventDefault();
      event.stopPropagation();
      close(true);
    }
  }, true);
  document.addEventListener('scroll', (event) => {
    if (!openMenu || openMenu.panel.contains(event.target)) return;
    // Follow the button while the page or table scrolls; close once it is gone.
    const { toggle, panel } = openMenu;
    const button = toggle.getBoundingClientRect();
    const box = event.target.getBoundingClientRect ? event.target.getBoundingClientRect() : null;
    const top = Math.max(0, box ? box.top : 0);
    const bottom = Math.min(window.innerHeight, box ? box.bottom : window.innerHeight);
    if (button.bottom < top || button.top > bottom) close(false);
    else place(toggle, panel);
  }, true);
  window.addEventListener('resize', () => { close(false); markOverflow(); });

  function start() {
    scan();
    // Some tables are rendered or refreshed by script after the page loads.
    let queued = false;
    new MutationObserver((records) => {
      if (queued || !records.some((record) => record.addedNodes.length)) return;
      queued = true;
      requestAnimationFrame(() => { queued = false; scan(); });
    }).observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
}());
