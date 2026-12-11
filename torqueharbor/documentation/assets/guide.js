/* global tqhSimpleBar: false */
/* jshint strict: true, undef: true, unused: true, browser: true */
(function () {
    'use strict';

    /**
     * Enhance the static guide without requesting data or hiding chapter content.
     */
    function tqhGuideInit() {
        var root = document.getElementById('tqh-guide');
        var form = document.getElementById('tqh-guide-search');
        var field = document.getElementById('tqh-guide-query');
        var clear = document.getElementById('tqh-guide-clear');
        var results = document.getElementById('tqh-guide-results');
        var resultTitle = document.getElementById('tqh-guide-results-title');
        var status = document.getElementById('tqh-guide-search-status');
        var resultList = document.getElementById('tqh-guide-result-list');
        var menu = document.getElementById('tqh-guide-menu');
        var nav = document.getElementById('tqh-guide-nav');
        var scrollRegion = document.getElementById('tqh-guide-nav-scroll');
        var chapters = document.querySelectorAll('.tqh-doc-chapter');
        var links;
        var index = [];
        var activeId = '';
        var scrollTimer = null;
        var scrollBar = null;
        var SimpleBarCtor = null;
        var i = 0;

        if (!root || !form || !field || !clear || !results || !resultTitle ||
                !status || !resultList || !menu || !nav || !scrollRegion ||
                root.getAttribute('data-tqh-guide-ready') === 'true') {
            return;
        }
        root.setAttribute('data-tqh-guide-ready', 'true');
        links = nav.querySelectorAll('a[href^="#"]');

        function plainText(value) {
            return value.replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, '');
        }

        function chapterId(target) {
            var n = 0;
            for (n = 0; n < chapters.length; n += 1) {
                if (chapters[n] === target || chapters[n].contains(target)) {
                    return chapters[n].id;
                }
            }
            return '';
        }

        function setActive(id) {
            var n = 0;
            if (!id || id === activeId) {
                return;
            }
            activeId = id;
            for (n = 0; n < links.length; n += 1) {
                if (links[n].getAttribute('href') === '#' + id) {
                    links[n].setAttribute('aria-current', 'location');
                } else {
                    links[n].removeAttribute('aria-current');
                }
            }
        }

        function closeMenu(returnFocus) {
            var wasOpen = root.classList.contains('tqh-doc-menu-open');
            root.classList.remove('tqh-doc-menu-open');
            menu.setAttribute('aria-expanded', 'false');
            if (returnFocus && wasOpen) {
                menu.focus();
            }
        }

        function moveToHash(focus) {
            var id = window.location.hash.substring(1);
            var target = id ? document.getElementById(id) : null;
            var heading = null;
            var owner = '';
            if (target) {
                owner = chapterId(target);
                if (owner) {
                    setActive(owner);
                    if (focus) {
                        heading = target;
                        if (target.classList.contains('tqh-doc-chapter')) {
                            heading = target.querySelector('h2') || target;
                        }
                        heading.setAttribute('tabindex', '-1');
                        heading.focus();
                    }
                }
            } else if (chapters.length) {
                setActive(chapters[0].id);
            }
        }

        function updateFromScroll() {
            var selected = '';
            var n = 0;
            scrollTimer = null;
            for (n = 0; n < chapters.length; n += 1) {
                if (chapters[n].getBoundingClientRect().top <= 140) {
                    selected = chapters[n].id;
                }
            }
            if (!selected && chapters.length) {
                selected = chapters[0].id;
            }
            setActive(selected);
        }

        /**
         * Append highlighted text using DOM nodes so search input is never HTML.
         */
        function appendExcerpt(target, text, tokens) {
            var lower = text.toLowerCase();
            var position = 0;
            var earliest = -1;
            var token = '';
            var candidate = -1;
            var mark = null;
            var n = 0;
            while (position < text.length) {
                earliest = -1;
                token = '';
                for (n = 0; n < tokens.length; n += 1) {
                    candidate = lower.indexOf(tokens[n], position);
                    if (candidate !== -1 && (earliest === -1 || candidate < earliest ||
                            (candidate === earliest && tokens[n].length > token.length))) {
                        earliest = candidate;
                        token = tokens[n];
                    }
                }
                if (earliest === -1) {
                    target.appendChild(document.createTextNode(text.substring(position)));
                    return;
                }
                target.appendChild(document.createTextNode(text.substring(position, earliest)));
                mark = document.createElement('mark');
                mark.textContent = text.substring(earliest, earliest + token.length);
                target.appendChild(mark);
                position = earliest + token.length;
            }
        }

        function matchingHeading(item, tokens) {
            var n = 0;
            var j = 0;
            var text = '';
            for (n = 0; n < item.headings.length; n += 1) {
                text = item.headings[n].textContent.toLowerCase();
                for (j = 0; j < tokens.length; j += 1) {
                    if (text.indexOf(tokens[j]) !== -1 && item.headings[n].id) {
                        return item.headings[n];
                    }
                }
            }
            return item.heading;
        }

        function addResult(item, tokens) {
            var heading = matchingHeading(item, tokens);
            var row = document.createElement('li');
            var title = document.createElement('h3');
            var link = document.createElement('a');
            var excerpt = document.createElement('p');
            var first = item.lower.indexOf(tokens[0]);
            var start = Math.max(0, first - 65);
            var end = Math.min(item.text.length, start + 210);
            var text = item.text.substring(start, end);

            if (start > 0) {
                text = '\u2026' + text;
            }
            if (end < item.text.length) {
                text += '\u2026';
            }
            link.setAttribute('href', '#' + (heading.id || item.id));
            link.textContent = plainText(heading.textContent);
            if (heading !== item.heading) {
                link.textContent = item.title + ' \u2014 ' + link.textContent;
            }
            title.appendChild(link);
            appendExcerpt(excerpt, text, tokens);
            row.appendChild(title);
            row.appendChild(excerpt);
            resultList.appendChild(row);
        }

        function search(focus) {
            var query = plainText(field.value).substring(0, 160);
            var tokens = query.toLowerCase().split(/\s+/);
            var count = 0;
            var matches = true;
            var n = 0;
            var j = 0;
            while (resultList.firstChild) {
                resultList.removeChild(resultList.firstChild);
            }
            clear.hidden = query === '';
            results.hidden = query === '';
            if (!query) {
                status.textContent = '';
                return;
            }
            for (n = 0; n < index.length; n += 1) {
                matches = true;
                for (j = 0; j < tokens.length; j += 1) {
                    if (index[n].lower.indexOf(tokens[j]) === -1) {
                        matches = false;
                        break;
                    }
                }
                if (matches) {
                    addResult(index[n], tokens);
                    count += 1;
                }
            }
            status.textContent = count === 0 ?
                'No chapters found for \u201c' + query + '\u201d. Try a screen name, such as Advanced, rentals, or notifications.' :
                count + (count === 1 ? ' chapter found' : ' chapters found') + ' for \u201c' + query + '\u201d.';
            if (focus) {
                resultTitle.focus();
            }
        }

        function clearSearch() {
            field.value = '';
            search(false);
            field.focus();
        }

        function focusCurrentHash() {
            moveToHash(true);
        }

        function followChapterLink(event) {
            var target = event.target;
            while (target && target !== event.currentTarget) {
                if (target.nodeName === 'A' && target.getAttribute('href') &&
                        target.getAttribute('href').charAt(0) === '#') {
                    closeMenu(false);
                    window.setTimeout(focusCurrentHash, 0);
                    return;
                }
                target = target.parentNode;
            }
        }

        for (i = 0; i < chapters.length; i += 1) {
            if (chapters[i].id && chapters[i].querySelector('h2')) {
                index.push({
                    id: chapters[i].id,
                    heading: chapters[i].querySelector('h2'),
                    headings: chapters[i].querySelectorAll('h2, h3, h4'),
                    title: plainText(chapters[i].querySelector('h2').textContent),
                    text: plainText(chapters[i].textContent),
                    lower: plainText(chapters[i].textContent).toLowerCase()
                });
            }
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            search(true);
        });
        field.addEventListener('input', function () {
            search(false);
        });
        clear.addEventListener('click', clearSearch);
        nav.addEventListener('click', followChapterLink);
        resultList.addEventListener('click', followChapterLink);
        menu.addEventListener('click', function () {
            var open = !root.classList.contains('tqh-doc-menu-open');
            root.classList.toggle('tqh-doc-menu-open', open);
            menu.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open && scrollBar) {
                scrollBar.recalculate();
            }
        });
        document.addEventListener('keydown', function (event) {
            if ((event.ctrlKey || event.metaKey) && !event.altKey &&
                    (event.key === 'k' || event.key === 'K')) {
                event.preventDefault();
                field.focus();
            } else if (event.key === 'Escape') {
                if (root.classList.contains('tqh-doc-menu-open')) {
                    closeMenu(true);
                } else if (event.target === field || results.contains(event.target)) {
                    clearSearch();
                }
            }
        });
        window.addEventListener('hashchange', function () {
            moveToHash(true);
        });
        window.addEventListener('scroll', function () {
            if (scrollTimer === null) {
                scrollTimer = window.setTimeout(updateFromScroll, 80);
            }
        });

        root.classList.add('tqh-docs-ready');
        form.hidden = false;
        if (typeof tqhSimpleBar === 'function') {
            SimpleBarCtor = tqhSimpleBar;
            scrollBar = new SimpleBarCtor(scrollRegion, { autoHide: false });
            scrollBar.getScrollElement().setAttribute('aria-label', 'Guide chapters');
            scrollBar.getScrollElement().setAttribute('tabindex', '0');
        }
        moveToHash(false);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', tqhGuideInit);
    } else {
        tqhGuideInit();
    }
}());
