/* Windowsill settings: the place search answers inside the page (same origin only), and every form says it is
   working and cannot be sent twice. Without this script each form posts the ordinary way. */
(function (window, document) {
    'use strict';

    var BUSY = 'data-windowsill-busy';
    var LABEL = 'data-windowsill-busy-label';
    var IDLE = 'data-windowsill-idle-label';

    // Parse the response in a detached <template>; accept exactly one top-level search section.
    function parseFragment(doc, text) {
        var tpl = doc.createElement('template');
        tpl.innerHTML = text;
        var children = tpl.content.children;
        if (children.length !== 1 || !children[0].matches || !children[0].matches('section[data-windowsill-search]')) {
            return null;
        }
        return children[0];
    }

    function busy(form) {
        var button = form.querySelector('button[type="submit"]');
        form.setAttribute(BUSY, '');
        if (!button) {
            return;
        }
        var label = button.getAttribute(LABEL);
        if (label !== null && button.getAttribute(IDLE) === null) {
            button.setAttribute(IDLE, button.textContent);
            button.textContent = label;
        }
        button.setAttribute('aria-busy', 'true');
    }

    function idle(form) {
        var button = form.querySelector('button[type="submit"]');
        form.removeAttribute(BUSY);
        if (!button) {
            return;
        }
        var label = button.getAttribute(IDLE);
        if (label !== null) {
            button.textContent = label;
            button.removeAttribute(IDLE);
        }
        button.removeAttribute('aria-busy');
        button.disabled = false;
    }

    // A form that posts the ordinary way: the first submit goes through and shows the busy label, later ones are
    // dropped until the page is shown again.
    function bindBusy(form) {
        if (form.hasAttribute('data-windowsill-bound')) {
            return;
        }
        form.setAttribute('data-windowsill-bound', '');
        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            if (form.hasAttribute(BUSY)) {
                event.preventDefault();
                return;
            }
            busy(form);
        });
    }

    // Coming back to the page (the back button restores it as it was left) must not leave a button stuck.
    function release(doc) {
        Array.prototype.slice.call(doc.querySelectorAll('form[' + BUSY + ']')).forEach(idle);
    }

    function describedBy(input, errorId, on) {
        var ids = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (id) {
            return id !== '' && id !== errorId;
        });
        if (on) {
            ids.push(errorId);
        }
        if (ids.length) {
            input.setAttribute('aria-describedby', ids.join(' '));
        } else {
            input.removeAttribute('aria-describedby');
        }
    }

    function showError(input, error, message) {
        error.textContent = message;
        error.removeAttribute('hidden');
        input.setAttribute('aria-invalid', 'true');
        describedBy(input, error.getAttribute('id'), true);
    }

    function clearError(input, error) {
        error.textContent = '';
        error.setAttribute('hidden', '');
        input.removeAttribute('aria-invalid');
        describedBy(input, error.getAttribute('id'), false);
    }

    function bindSearch(doc, section, fetchFn) {
        var form = section.querySelector('form[data-part="body"]');
        var input = form && form.querySelector('input[name="q"]');
        var token = form && form.querySelector('input[name="csrf_token"]');
        var error = form && form.querySelector('[data-part="error"]');
        var button = form && form.querySelector('button[type="submit"]');
        if (!input || !token || !error || !button) {
            return;
        }

        var url;
        try {
            url = new URL(form.getAttribute('action'), doc.location.href);
        } catch (e) {
            return;
        }
        if (url.origin !== doc.location.origin) {
            return;
        }

        // The message goes on the field in the page's own words, not in the browser's bubble.
        form.setAttribute('novalidate', '');
        Array.prototype.slice.call(section.querySelectorAll('[data-windowsill-results] form')).forEach(bindBusy);

        input.addEventListener('input', function () {
            if (input.hasAttribute('aria-invalid')) {
                clearError(input, error);
            }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (form.hasAttribute(BUSY)) {
                return;
            }
            var length = Array.from(String(input.value).trim()).length;
            if (length < 2 || length > 100) {
                showError(input, error, form.getAttribute('data-windowsill-invalid') || '');
                input.focus();
                return;
            }

            busy(form);
            button.disabled = true;
            section.setAttribute('aria-busy', 'true');

            Promise.resolve()
                .then(function () {
                    return fetchFn(url.href, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        body: new URLSearchParams({ csrf_token: token.value, q: input.value })
                    });
                })
                .then(function (response) {
                    // A redirect means the session ended and we landed on the login page.
                    if (!response.ok || response.redirected) {
                        throw new Error('Search failed');
                    }
                    return response.text();
                })
                .then(function (text) {
                    var fresh = parseFragment(doc, text);
                    if (!fresh) {
                        throw new Error('Unexpected search response');
                    }
                    section.parentNode.replaceChild(fresh, section);
                    bindSearch(doc, fresh, fetchFn);
                    var invalid = fresh.querySelector('[aria-invalid="true"]');
                    var target = invalid || fresh.querySelector('[data-windowsill-results] [role="status"]');
                    if (target) {
                        target.focus();
                    }
                })
                .catch(function () {
                    // Anything unexpected: post the form the ordinary way and let the server answer with a page.
                    button.disabled = false;
                    form.submit();
                });
        });
    }

    window.KBWindowsillSettings = { bindSearch: bindSearch, bindBusy: bindBusy, release: release };

    function start() {
        Array.prototype.slice.call(document.querySelectorAll('[data-slot="settings-page"] form')).forEach(function (form) {
            if (form.querySelector('button[' + LABEL + ']') && !form.matches('[data-windowsill-search] form[data-part="body"]')) {
                bindBusy(form);
            }
        });
        if (typeof window.fetch === 'function') {
            Array.prototype.slice.call(document.querySelectorAll('section[data-windowsill-search]')).forEach(function (section) {
                bindSearch(document, section, function (url, options) { return window.fetch(url, options); });
            });
        }
        window.addEventListener('pageshow', function () { release(document); });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}(window, document));
