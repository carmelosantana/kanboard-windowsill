/* Windowsill: swaps a pending dashboard weather widget for a freshly fetched one (same origin only)
   and turns the card's hourly, 7-day and almanac panels into tabs. */
(function (window, document) {
    'use strict';

    var UNAVAILABLE = 'Weather is unavailable right now.';
    var FAILED = "Couldn't refresh.";
    // A held-back refresh (data-windowsill-retry-after) is retried at most this many times per page load.
    var MAX_RETRIES = 2;
    var retries = 0;

    // Parse the response in a detached <template>; accept exactly one top-level section.windowsill.
    function parseFragment(doc, text) {
        var tpl = doc.createElement('template');
        tpl.innerHTML = text;
        var children = tpl.content.children;
        if (children.length !== 1 || !children[0].matches || !children[0].matches('section.windowsill')) {
            return null;
        }
        return children[0];
    }

    var TAB_KEY = 'windowsill.tab';

    function storage() {
        try {
            return window.localStorage || null;
        } catch (e) {
            return null;
        }
    }

    function remembered(store, names) {
        try {
            var value = store ? store.getItem(TAB_KEY) : null;
            return names.indexOf(value) >= 0 ? value : null;
        } catch (e) {
            return null;
        }
    }

    function remember(store, name) {
        try {
            if (store) {
                store.setItem(TAB_KEY, name);
            }
        } catch (e) {
            // Storage full or refused: the tab still works, it just isn't remembered.
        }
    }

    // Turn the card's panels into tabs. Without the script every panel shows, so a card that
    // doesn't have exactly one panel per tab is left as it is.
    function bindTabs(section, store) {
        var list = section.querySelector('[role="tablist"]');
        if (!list || section.hasAttribute('data-windowsill-tabs')) {
            return;
        }
        var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
        var names = [];
        var panels = [];
        for (var i = 0; i < tabs.length; i++) {
            var panel = section.querySelector('#' + tabs[i].getAttribute('aria-controls'));
            if (!panel) {
                return;
            }
            names.push(tabs[i].getAttribute('data-windowsill-tab'));
            panels.push(panel);
        }
        if (!tabs.length) {
            return;
        }

        function select(index, focus) {
            for (var j = 0; j < tabs.length; j++) {
                var on = j === index;
                tabs[j].setAttribute('aria-selected', on ? 'true' : 'false');
                tabs[j].setAttribute('tabindex', on ? '0' : '-1');
                if (on) {
                    panels[j].removeAttribute('hidden');
                } else {
                    panels[j].setAttribute('hidden', '');
                }
            }
            if (focus) {
                tabs[index].focus();
            }
        }

        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function () {
                select(index, false);
                remember(store, names[index]);
            });
            tab.addEventListener('keydown', function (event) {
                var last = tabs.length - 1;
                var next = { ArrowRight: index === last ? 0 : index + 1, ArrowLeft: index === 0 ? last : index - 1, Home: 0, End: last }[event.key];
                if (next === undefined) {
                    return;
                }
                event.preventDefault();
                select(next, true);
                remember(store, names[next]);
            });
        });

        var start = names.indexOf(remembered(store, names));
        select(start >= 0 ? start : 0, false);
        section.setAttribute('data-windowsill-tabs', '');
        list.removeAttribute('hidden');
    }

    function fail(doc, el) {
        el.removeAttribute('aria-busy');
        if (el.querySelector('.windowsill-now')) {
            var status = doc.createElement('p');
            status.className = 'windowsill-status';
            status.textContent = FAILED;
            el.appendChild(status);
        } else {
            el.textContent = UNAVAILABLE;
        }
    }

    function refreshOne(doc, el, fetchFn) {
        var url;
        try {
            url = new URL(el.getAttribute('data-windowsill-refresh'), doc.location.href);
        } catch (e) {
            return Promise.resolve();
        }
        if (url.origin !== doc.location.origin) {
            return Promise.resolve();
        }

        return Promise.resolve()
            .then(function () {
                return fetchFn(url.href, {
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
            })
            .then(function (response) {
                // A redirect means the session expired and we landed on the login page.
                if (!response.ok || response.redirected) {
                    throw new Error('Refresh failed');
                }
                return response.text();
            })
            .then(function (text) {
                var fresh = parseFragment(doc, text);
                if (!fresh) {
                    throw new Error('Unexpected refresh response');
                }
                el.parentNode.replaceChild(fresh, el);
                bindTabs(fresh, storage());
                scheduleRetry(doc, fresh, fetchFn);
            })
            .catch(function () {
                fail(doc, el);
            });
    }

    function scheduleRetry(doc, el, fetchFn) {
        var seconds = parseInt(el.getAttribute('data-windowsill-retry-after'), 10);
        if (el.getAttribute('data-windowsill-refresh') === null || !(seconds >= 1 && seconds <= 60) || retries >= MAX_RETRIES) {
            return;
        }
        retries++;
        window.setTimeout(function () { return refreshOne(doc, el, fetchFn); }, seconds * 1000);
    }

    function refreshAll(doc, fetchFn) {
        var els = Array.prototype.slice.call(doc.querySelectorAll('[data-windowsill-refresh]'));
        return Promise.all(els.map(function (el) { return refreshOne(doc, el, fetchFn); }));
    }

    window.KBWindowsill = { refreshAll: refreshAll, bindTabs: bindTabs };

    function start() {
        Array.prototype.slice.call(document.querySelectorAll('section.windowsill')).forEach(function (section) {
            bindTabs(section, storage());
        });
        if (typeof window.fetch !== 'function') {
            return;
        }
        refreshAll(document, function (url, options) { return window.fetch(url, options); });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}(window, document));
