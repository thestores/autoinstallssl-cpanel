/*
 * Live pages: a page that waits for something (validation, an install, an unconfirmed request) carries
 * data-sp-live="<seconds>". It is read again in the background at that pace and its content is swapped in when it
 * changed, until the page no longer waits. Nothing is swapped while the customer is using a form on it, and nothing
 * is read while the tab is hidden. Without this script the page simply stays as it is.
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
            if (fresh && current && !using() && fresh.innerHTML !== current.innerHTML) {
                current.innerHTML = fresh.innerHTML;
                watchForms();
            }
            schedule(fresh ? pace(fresh.ownerDocument) : 0);
        };
        request.onerror = function () {
            schedule(seconds);
        };
        request.send();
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
