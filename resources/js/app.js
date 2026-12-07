/**
 * VIRA CRM — interface behaviour.
 *
 * DELIBERATE CONSTRAINT: this file is loaded with `script-src 'self'` and no
 * `'unsafe-eval'` or `'unsafe-inline'`. Every behaviour below is therefore
 * written as a small, explicit function bound with addEventListener — no inline
 * onclick, no string-to-function evaluation, no templating in markup.
 *
 * THERE IS NO ALPINE, REACT, VUE OR jQuery. This file is the whole client
 * runtime. It used to say "Alpine.js is vendored alongside and used for stateful
 * components", which was false: no layout included Alpine, nothing imported it,
 * and every `x-data` / `x-show` / `x-for` directive in the product was inert
 * markup. A customer form built on those directives rendered ZERO website
 * inputs and still submitted "successfully", and 22 green suites did not notice
 * because none of them read the rendered DOM.
 *
 * The comment is corrected here rather than deleted, because a stale comment that
 * describes a framework is how the framework gets assumed. Anything stateful is
 * a function below, bound with addEventListener, degrading to a working
 * server-rendered form when this file does not load.
 *
 * Everything degrades: if this file fails to load, the pages still render and
 * every form still submits. The only losses are the password reveal toggle,
 * the mobile drawer and the dropdown menus — none of which is a security
 * control.
 */
(function () {
    'use strict';

    // ── Password reveal (login, password change) ──────────────────────────
    function initPasswordToggles() {
        document.querySelectorAll('[data-password-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-password-toggle'));
                if (!input) return;

                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('aria-label', show ? 'پنهان کردن رمز عبور' : 'نمایش رمز عبور');
                input.focus({ preventScroll: true });
            });
        });
    }

    // ── Mobile drawer ─────────────────────────────────────────────────────
    function initDrawer() {
        var drawer = document.querySelector('[data-drawer]');
        if (!drawer) return;

        var lastFocused = null;

        function open() {
            lastFocused = document.activeElement;
            drawer.hidden = false;
            document.body.classList.add('v-app--drawer-open', 'is-locked');
            var trigger = document.querySelector('[data-drawer-open]');
            if (trigger) trigger.setAttribute('aria-expanded', 'true');
            // Scope to the dialog, not the whole drawer: the scrim is a
            // <button> that comes first in the DOM, so querying the drawer put
            // focus on the backdrop behind the panel instead of inside it.
            var first = focusable()[0];
            if (first) first.focus();
        }

        function close() {
            drawer.hidden = true;
            document.body.classList.remove('v-app--drawer-open', 'is-locked');
            var trigger = document.querySelector('[data-drawer-open]');
            if (trigger) trigger.setAttribute('aria-expanded', 'false');
            if (lastFocused) lastFocused.focus();
        }

        document.querySelectorAll('[data-drawer-open]').forEach(function (el) {
            el.addEventListener('click', open);
        });
        document.querySelectorAll('[data-drawer-close]').forEach(function (el) {
            el.addEventListener('click', close);
        });

        // The dialog's own focusable controls. The scrim is excluded on
        // purpose: it is a click target for dismissing, not part of the dialog,
        // and tabbing to it means tabbing to something the user cannot see.
        function focusable() {
            var panel = drawer.querySelector('.v-drawer__panel');
            if (!panel) return [];

            return Array.prototype.filter.call(
                panel.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]'),
                function (el) {
                    return el.tabIndex >= 0 && el.offsetParent !== null;
                }
            );
        }

        // Escape closes, and focus stays inside while open. Without trapping,
        // tabbing moves into the page behind the scrim, which is invisible and
        // confusing on a phone.
        drawer.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { close(); return; }
            if (e.key !== 'Tab') return;

            var items = focusable();
            if (!items.length) return;

            var first = items[0];
            var last = items[items.length - 1];

            // If focus somehow left the dialog, pull it back in.
            if (!drawer.contains(document.activeElement) || document.activeElement === drawer.querySelector('.v-drawer__scrim')) {
                e.preventDefault(); first.focus(); return;
            }

            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault(); last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault(); first.focus();
            }
        });
    }

    // ── Dropdown menus (quick create, profile) ────────────────────────────
    function initMenus() {
        var menus = Array.prototype.slice.call(document.querySelectorAll('[data-menu]'));

        function closeAll(except) {
            menus.forEach(function (menu) {
                if (menu === except) return;
                var panel = menu.querySelector('[data-menu-panel]');
                var trigger = menu.querySelector('[data-menu-trigger]');
                if (panel) panel.hidden = true;
                if (trigger) trigger.setAttribute('aria-expanded', 'false');
            });
        }

        menus.forEach(function (menu) {
            var trigger = menu.querySelector('[data-menu-trigger]');
            var panel = menu.querySelector('[data-menu-panel]');
            if (!trigger || !panel) return;

            trigger.addEventListener('click', function (e) {
                e.stopPropagation();
                var willOpen = panel.hidden;
                closeAll(menu);
                panel.hidden = !willOpen;
                trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            });

            panel.addEventListener('click', function (e) { e.stopPropagation(); });
        });

        document.addEventListener('click', function () { closeAll(null); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeAll(null);
        });
    }

    // ── Sidebar collapse (desktop) ────────────────────────────────────────
    //
    // The state class lives on <body> (`v-app--collapsed`), which is what the
    // stylesheet targets. Putting it on the shell wrapper instead would leave
    // the sidebar at full width — a silent no-op.
    function initShellCollapse() {
        var btn = document.querySelector('[data-shell-collapse]');
        if (!btn) return;

        // Remember the preference: a user who collapsed the sidebar to see more
        // table columns does not want it reopening on every navigation.
        var stored = null;
        try { stored = window.localStorage.getItem('vira.sidebar.collapsed'); } catch (e) {}

        function apply(collapsed) {
            document.body.classList.toggle('v-app--collapsed', collapsed);
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            btn.setAttribute('aria-label', collapsed ? 'باز کردن منو' : 'جمع کردن منو');
            try {
                window.localStorage.setItem('vira.sidebar.collapsed', collapsed ? '1' : '0');
            } catch (e) {}
        }

        apply(stored === '1');

        btn.addEventListener('click', function () {
            apply(!document.body.classList.contains('v-app--collapsed'));
        });
    }

    // ── Sidebar scroll affordance ─────────────────────────────────────────
    // The nav is taller than a laptop viewport; CSS fades the bottom edge so
    // the hidden destinations are discoverable. Once the user reaches the end
    // there is nothing more to hint at, so the fade is removed.
    function initSidebarScrollCue() {
        var nav = document.querySelector('.v-sidebar__nav');
        if (!nav) return;

        function sync() {
            var atEnd = nav.scrollTop + nav.clientHeight >= nav.scrollHeight - 4;
            nav.classList.toggle('is-scrolled-end', atEnd);
        }

        // Only worth doing when the list actually overflows.
        if (nav.scrollHeight > nav.clientHeight + 4) {
            sync();
            nav.addEventListener('scroll', sync, { passive: true });
        }
        window.addEventListener('resize', sync, { passive: true });
    }

    // ── File field ────────────────────────────────────────────────────────
    // The native file control draws its own label in the browser's language,
    // and Chromium does not support a pseudo-element on ::file-selector-button,
    // so the control is hidden behind a styled <label> and the chosen filename
    // is echoed here. Without this the button opens the picker and the reader
    // gets no confirmation that anything was selected.
    function initFileFields() {
        document.querySelectorAll('.v-filefield input[type="file"]').forEach(function (input) {
            var out = input.parentElement.querySelector('[data-file-name]');
            if (!out) return;

            function show() {
                var files = input.files;
                if (!files || !files.length) {
                    out.textContent = '';
                    return;
                }
                out.textContent = files.length === 1
                    ? files[0].name
                    : files.length + ' فایل انتخاب شد';
            }

            input.addEventListener('change', show);
            show();
        });
    }

    // ── Dismissible alerts ────────────────────────────────────────────────
    function initAlerts() {
        document.querySelectorAll('[data-alert]').forEach(function (alert) {
            var close = alert.querySelector('[data-alert-close]');
            if (close) {
                close.addEventListener('click', function () { alert.remove(); });
            }
        });
    }

    // ── Confirm irreversible actions ──────────────────────────────────────
    function initConfirm() {
        document.querySelectorAll('[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                if (!window.confirm(form.getAttribute('data-confirm'))) {
                    e.preventDefault();
                }
            });
        });
    }

    // ── Prevent double submit ─────────────────────────────────────────────
    // REQ-11.05 names "Loading" as one of four required states. Between submit
    // and the next page render there is a real wait, and before this the form
    // looked idle during it: the button was disabled but visually unchanged, so
    // a second click looked reasonable and nothing said "working".
    //
    // The visible ring is pure CSS (`.v-btn.is-loading`). This function is
    // responsible for the two things CSS cannot do: telling assistive tech the
    // form is busy, and refusing the second submit.
    function initSubmitGuard() {
        document.querySelectorAll('form[data-guard]').forEach(function (form) {
            form.addEventListener('submit', function () {
                var btn = form.querySelector('[type="submit"]');
                if (!btn || form.dataset.submitted) return;

                form.dataset.submitted = '1';
                btn.disabled = true;
                btn.classList.add('is-loading');

                // `aria-busy` on the form makes the in-flight state programmatic
                // rather than only visual.
                form.setAttribute('aria-busy', 'true');

                // A live region exists only for the duration of the request; it
                // announces once and is left in the DOM so the message is not
                // cut off mid-utterance.
                var status = document.createElement('span');
                status.className = 'vira-sr-only';
                status.setAttribute('role', 'status');
                status.setAttribute('aria-live', 'polite');
                status.textContent = btn.getAttribute('data-loading-label') || 'در حال ارسال…';
                form.appendChild(status);
            });
        });
    }

    // ── Jalali date mask (contract form) ──────────────────────────────────
    // Accepts Persian or Latin digits and inserts the slashes. This is a
    // convenience only: the server re-parses the value and rejects anything
    // that is not a real Jalali date.
    function initDateMasks() {
        document.querySelectorAll('[data-jalali]').forEach(function (input) {
            input.addEventListener('input', function () {
                var v = input.value
                    .replace(/[۰-۹]/g, function (d) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)); })
                    .replace(/[٠-٩]/g, function (d) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)); })
                    .replace(/[^\d]/g, '')
                    .slice(0, 8);

                var out = v.slice(0, 4);
                if (v.length > 4) out += '/' + v.slice(4, 6);
                if (v.length > 6) out += '/' + v.slice(6, 8);
                input.value = out;
            });
        });
    }

    // ── Project type switch (project form) ────────────────────────────────
    // §5 splits project fields by type: an SEO project asks for a package and a
    // keyword count, a design project asks for a domain and a site type. The
    // form carries both fieldsets; this shows the relevant one.
    //
    // The hidden fieldset is also disabled, so the browser does not submit
    // fields the user cannot see. The server independently ignores the wrong
    // type's fields, so this is a nicety rather than the guarantee — if JS is
    // off, both fieldsets render and the request still does the right thing.
    function initProjectTypeSwitch() {
        var select = document.querySelector('[data-project-type]');
        if (!select) return;

        var sections = document.querySelectorAll('[data-type-section]');

        function apply() {
            sections.forEach(function (section) {
                var match = section.getAttribute('data-type-section') === select.value;
                section.hidden = !match;
                section.querySelectorAll('input, select, textarea').forEach(function (field) {
                    field.disabled = !match;
                });
            });
        }

        select.addEventListener('change', apply);
        apply();
    }


    // ── Customer form: legal vs natural ──────────────────────────────────
    /*
     * This section used to be Alpine (`x-data="{ type: ... }"`, `x-show`,
     * `x-model`). Alpine is NOT LOADED ANYWHERE in this product — grep the
     * layout, there is no <script src="...alpine"> and no import. The result
     * was not a degraded enhancement, it was a broken form:
     *
     *   · `x-show="type === 'legal'"` did nothing, so BOTH the legal-entity
     *     fields and the natural-person fields were visible at once, every
     *     time, for every customer.
     *   · `:required="..."` never applied, so neither set was ever required.
     *   · `x-cloak` did nothing (no [x-cloak] rule), so there was not even the
     *     brief flash the attribute exists to prevent.
     *
     * The markup now carries data attributes and this function does the same
     * job with the same pattern the project form already uses
     * (initProjectTypeSwitch). Disabling the hidden fields matters: a disabled
     * input is not submitted, which is what stops the hidden section's empty
     * `required` fields from blocking the form.
     */
    function initCustomerTypeSwitch() {
        var select = document.querySelector('[data-customer-type]');
        if (!select) return;

        var sections = document.querySelectorAll('[data-customer-type-section]');

        function apply() {
            sections.forEach(function (section) {
                var match = section.getAttribute('data-customer-type-section') === select.value;
                section.hidden = !match;

                section.querySelectorAll('input, select, textarea').forEach(function (field) {
                    // A hidden section must not validate and must not submit.
                    field.disabled = !match;

                    if (field.hasAttribute('data-required-for-type')) {
                        field.required = match;
                    }
                });
            });
        }

        select.addEventListener('change', apply);
        apply();
    }

    // ── Repeatable rows (customer websites, extra phones) ─────────────────
    /*
     * Also used to be Alpine `x-for` over a <template>, which without Alpine
     * means the rows are inside <template> and therefore NEVER RENDERED. The
     * customer website field did not exist in the DOM at all: a user could not
     * add a website, and the server never received one.
     *
     * This is deliberately not a framework. It clones the first row to add,
     * renumbers the name/id/for attributes so labels keep pointing at their
     * inputs, and removes a row on request while always leaving one.
     */
    function initRepeatableRows() {
        document.querySelectorAll('[data-repeat]').forEach(function (root) {
            var list = root.querySelector('[data-repeat-rows]');
            var addBtn = root.querySelector('[data-repeat-add]');
            if (!list || !addBtn) return;

            var template = list.querySelector('[data-repeat-row]');
            if (!template) return;

            function renumber() {
                list.querySelectorAll('[data-repeat-row]').forEach(function (row, i) {
                    row.querySelectorAll('[name], [id], [for]').forEach(function (el) {
                        ['name', 'id', 'for'].forEach(function (attr) {
                            if (!el.hasAttribute(attr)) return;
                            // The server reads `websites[0][url]`, so only the
                            // index inside brackets is rewritten.
                            var v = el.getAttribute(attr);
                            v = v.replace(/\[(\d+)\]/g, '[' + i + ']')
                                 .replace(/-(\d+)$/, '-' + i)
                                 .replace(/^e-\d+$/, 'e-' + i);
                            el.setAttribute(attr, v);
                        });
                    });
                });
            }

            addBtn.addEventListener('click', function () {
                var row = template.cloneNode(true);
                row.querySelectorAll('input').forEach(function (input) {
                    input.value = '';
                });
                list.appendChild(row);
                renumber();
                var first = row.querySelector('input');
                if (first) first.focus();
            });

            list.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-repeat-remove]');
                if (!btn) return;

                var rows = list.querySelectorAll('[data-repeat-row]');
                // Always keep one row: a form with zero rows cannot be filled.
                if (rows.length <= 1) return;

                btn.closest('[data-repeat-row]').remove();
                renumber();
            });

            renumber();
        });
    }

    // ── Error summary focus ───────────────────────────────────────────────
    // After a failed submit the page re-renders with an error summary at the
    // top. A sighted user sees it; a keyboard or screen-reader user is left at
    // the top of a long form with no signal that anything happened. Moving
    // focus to the summary announces it and gives a starting point.
    function initErrorSummary() {
        var summary = document.getElementById('error-summary');
        if (!summary) return;

        // Only when this is a re-render after a submit — not on a fresh GET.
        summary.focus({ preventScroll: false });
    }

    // ── Credential reveal ─────────────────────────────────────────────────
    /*
     * REQ-06.04. The secret is NOT in the page when it loads; the button asks
     * the server for it.
     *
     * WHY A POST AND WHY NO URL PARAMETER: a `GET /credentials/7?show=1` would
     * put the password in the address bar, in browser history, in the
     * `Referer` header of every later request from that page, and in any
     * reverse-proxy access log. This sends a POST to a fixed URL and reads the
     * value out of a JSON body that the server marks `no-store`.
     *
     * The value is written with textContent, never innerHTML: a password
     * containing `<script>` is a legitimate password, and rendering it as
     * markup would be a stored XSS with the attacker choosing the payload.
     *
     * It is hidden again after 30 seconds and on tab blur. Shoulder-surfing is
     * the realistic threat against a shared office PC, and a password that
     * stays on screen all afternoon is the failure mode.
     */
    var REVEAL_TIMEOUT_MS = 30000;

    function initCredentialReveal() {
        var buttons = document.querySelectorAll('[data-reveal]');
        if (!buttons.length) return;

        var csrf = document.querySelector('meta[name="csrf-token"]');
        var token = csrf ? csrf.getAttribute('content') : '';

        buttons.forEach(function (btn) {
            var output = document.getElementById(btn.getAttribute('data-reveal-target'));
            var timer = null;

            function hide() {
                if (timer) { clearTimeout(timer); timer = null; }
                if (output) {
                    output.textContent = '';
                    output.classList.remove('is-visible');
                }
                btn.textContent = 'مشاهدهٔ رمز';
                btn.setAttribute('aria-expanded', 'false');
            }

            btn.addEventListener('click', function () {
                if (output && output.textContent) { hide(); return; }

                btn.disabled = true;
                btn.setAttribute('aria-busy', 'true');

                fetch(btn.getAttribute('data-reveal'), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'X-CSRF-TOKEN': token,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (!data.ok) {
                            if (output) { output.textContent = data.message || 'خطا در دریافت رمز'; }
                            return;
                        }
                        if (output) {
                            output.textContent = data.value;
                            output.classList.add('is-visible');
                        }
                        btn.textContent = 'پنهان کردن';
                        btn.setAttribute('aria-expanded', 'true');
                        timer = setTimeout(hide, REVEAL_TIMEOUT_MS);
                    })
                    .catch(function () {
                        if (output) { output.textContent = 'ارتباط با سرور برقرار نشد.'; }
                    })
                    .finally(function () {
                        btn.disabled = false;
                        btn.removeAttribute('aria-busy');
                    });
            });

            // Leaving the tab is a strong signal the user is done looking.
            document.addEventListener('visibilitychange', function () {
                if (document.hidden) hide();
            });
        });
    }


    // ── Invoice line items (OD-41 §19.6) ──────────────────────────────────
    /*
     * Add / remove invoice rows and keep a running per-row total.
     *
     * WHY THIS IS NOT SERVER-RENDERED ONLY
     * ------------------------------------
     * An invoice with one fixed row is a form that forces the user to merge
     * unrelated services into one line. Adding rows client-side is a usability
     * need, but the SERVER remains the authority: it re-validates every row,
     * re-computes every total, and re-derives the invoice sum from the stored
     * items. Nothing here can alter a saved amount.
     *
     * Index renumbering: when a middle row is deleted, `items[2]` becomes
     * `items[1]`. Without renumbering, PHP receives a sparse array and Laravel's
     * `items.*.description` rules silently skip the gap — a validation hole.
     */
    function initInvoiceItems() {
        var table = document.getElementById('items-table');
        if (!table) return;

        var body = document.getElementById('items-body');
        var addBtn = document.querySelector('[data-add-row]');
        if (!body) return;

        function renumber() {
            body.querySelectorAll('.item-row').forEach(function (row, index) {
                row.querySelectorAll('input').forEach(function (input) {
                    input.name = input.name.replace(/items\[\d+\]/, 'items[' + index + ']');
                });
            });
        }

        function digitsToNumber(text) {
            var fa = '۰۱۲۳۴۵۶۷۸۹';
            var ar = '٠١٢٣٤٥٦٧٨٩';
            var out = '';
            for (var i = 0; i < text.length; i++) {
                var ch = text.charAt(i);
                var faIndex = fa.indexOf(ch);
                var arIndex = ar.indexOf(ch);
                if (faIndex !== -1) out += String(faIndex);
                else if (arIndex !== -1) out += String(arIndex);
                else if (ch !== ',' && ch !== '٬' && ch !== ' ' && ch !== '٫') out += ch;
                else if (ch === '٫') out += '.';
            }
            return parseFloat(out) || 0;
        }

        function recalcRow(row) {
            var qty = digitsToNumber(row.querySelector('input[name$="[quantity]"]').value || '1');
            var price = digitsToNumber(row.querySelector('input[name$="[unit_price]"]').value || '0');
            var cell = row.querySelector('.line-total');
            if (!cell) return;
            var total = Math.round(qty * price);
            cell.textContent = total > 0
                ? total.toLocaleString('fa-IR') + ' ریال'
                : '—';
        }

        function bind(row) {
            row.querySelectorAll('input').forEach(function (input) {
                input.addEventListener('input', function () { recalcRow(row); });
            });
            var remove = row.querySelector('[data-remove-row]');
            if (remove) {
                remove.addEventListener('click', function () {
                    // Never remove the last row: an invoice with zero rows cannot
                    // be submitted, so leaving the user with an empty table and a
                    // dead "add" button is worse than refusing.
                    if (body.querySelectorAll('.item-row').length <= 1) return;
                    row.remove();
                    renumber();
                });
            }
            recalcRow(row);
        }

        body.querySelectorAll('.item-row').forEach(bind);

        if (addBtn) {
            addBtn.addEventListener('click', function () {
                var template = body.querySelector('.item-row');
                if (!template) return;
                var clone = template.cloneNode(true);
                clone.querySelectorAll('input').forEach(function (input) { input.value = ''; });
                clone.querySelector('input[name$="[quantity]"]').value = '1';
                clone.querySelector('.line-total').textContent = '—';
                body.appendChild(clone);
                renumber();
                bind(clone);
                var first = clone.querySelector('input');
                if (first) first.focus();
            });
        }
    }

    function boot() {
        initPasswordToggles();
        initDrawer();
        initMenus();
        initShellCollapse();
        initSidebarScrollCue();
        initFileFields();
        initAlerts();
        initConfirm();
        initSubmitGuard();
        initDateMasks();
        initProjectTypeSwitch();
        initCustomerTypeSwitch();
        initRepeatableRows();
        initErrorSummary();
        initCredentialReveal();
        initInvoiceItems();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
