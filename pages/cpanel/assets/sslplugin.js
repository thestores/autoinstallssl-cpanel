/*
 * Live pages: a page that waits for something (validation, an install, an unconfirmed request) carries
 * data-sp-live="<seconds>". It is read again in the background at that pace and its content is swapped in when it
 * changed, until the page no longer waits. Nothing is swapped while the customer is using a form on it, and nothing
 * is read while the tab is hidden. Without this script the page simply stays as it is.
 *
 * Parts marked data-sp-volatile (such as the time of the last look) change on every read: they are updated in
 * place and alone never swap the page, so a section the customer opened stays open. When the page is swapped,
 * the sections that were open are opened again.
 */
(function () {
    'use strict';
    var MAX_RUNS = 30; // stops after about half an hour at the usual pace
    var runs = 0;
    var timer = null;
    var busyForm = false;

    function root(doc) {
        return doc.querySelector('.sp');
    }

    function pace(doc) {
        var mark = doc.querySelector('[data-sp-live]');
        var seconds = mark ? parseInt(mark.getAttribute('data-sp-live'), 10) : 0;
        return seconds >= 15 ? seconds : 0;
    }

    function using() {
        var el = document.activeElement;
        return busyForm || (el && el !== document.body && root(document) && root(document).contains(el) && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
    }

    function schedule(seconds) {
        clearTimeout(timer);
        if (seconds > 0 && runs < MAX_RUNS) {
            timer = setTimeout(look, seconds * 1000);
        }
    }

    function address(doc) {
        var mark = doc.querySelector('[data-sp-live]');
        var url = mark ? mark.getAttribute('data-sp-url') : '';
        return url ? url : window.location.href; // the page's own address: a page shown after a form is read as itself
    }

    function look() {
        var seconds = pace(document);
        if (document.hidden || using()) {
            schedule(seconds);
            return;
        }
        runs++;
        var request = new XMLHttpRequest();
        request.open('GET', address(document), true);
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.onload = function () {
            if (request.status !== 200) {
                schedule(seconds);
                return;
            }
            var fresh = root(new DOMParser().parseFromString(request.responseText, 'text/html'));
            var current = root(document);
            if (fresh && current && !using()) {
                if (calm(fresh) !== calm(current)) {
                    var open = opened(current);
                    current.innerHTML = fresh.innerHTML;
                    reopen(current, open);
                    watchForms();
                } else {
                    refresh(fresh, current);
                }
            }
            schedule(fresh ? pace(fresh.ownerDocument) : 0);
        };
        request.onerror = function () {
            schedule(seconds);
        };
        request.send();
    }

    /** The content without the parts that change on every read or that the customer opened */
    function calm(el) {
        var copy = el.cloneNode(true);
        var parts = copy.querySelectorAll('[data-sp-volatile]');
        for (var i = 0; i < parts.length; i++) {
            parts[i].textContent = '';
        }
        var sections = copy.querySelectorAll('details');
        for (var j = 0; j < sections.length; j++) {
            sections[j].removeAttribute('open'); // what the customer opened is not new content
        }
        return copy.innerHTML;
    }

    function refresh(fresh, current) {
        var from = fresh.querySelectorAll('[data-sp-volatile]');
        var to = current.querySelectorAll('[data-sp-volatile]');
        for (var i = 0; i < from.length && i < to.length; i++) {
            if (to[i].textContent !== from[i].textContent) {
                to[i].textContent = from[i].textContent;
            }
        }
    }

    function label(details) {
        var summary = details.querySelector('summary');
        return summary ? summary.textContent.replace(/\s+/g, ' ') : '';
    }

    function opened(el) {
        var open = [];
        var all = el.querySelectorAll('details[open]');
        for (var i = 0; i < all.length; i++) {
            open.push(label(all[i]));
        }
        return open;
    }

    function reopen(el, open) {
        var all = el.querySelectorAll('details');
        for (var i = 0; i < all.length; i++) {
            if (open.indexOf(label(all[i])) !== -1) {
                all[i].open = true;
            }
        }
    }

    function watchForms() {
        busyForm = false;
        var current = root(document);
        if (!current) {
            return;
        }
        var forms = current.querySelectorAll('form');
        for (var i = 0; i < forms.length; i++) {
            forms[i].addEventListener('input', function () { busyForm = true; });
            forms[i].addEventListener('change', function () { busyForm = true; });
        }
    }

    watchForms();
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && timer === null) {
            schedule(pace(document));
        }
    });
    schedule(pace(document));
}());
