/**
 * Library → Sections / Cards / Templates: the search box filters the cards as you type (title, the elements
 * line, "For … entries" and the description), case-insensitive. Enter still submits the form (?q=), which
 * filters on the server the same way and survives a reload.
 */
(function () {
    'use strict';

    function init() {
        var input = document.querySelector('[data-site7-library-search]');
        var grid = document.querySelector('[data-site7-library-cards]');
        if (!input || !grid) {
            return;
        }
        var empty = document.querySelector('[data-site7-library-nomatch]');
        var items = Array.prototype.slice.call(grid.children).map(function (li) {
            var text = Array.prototype.map.call(li.querySelectorAll('[data-site7-search]'), function (el) {
                return el.textContent;
            }).join(' ');

            return {el: li, text: text.replace(/\s+/g, ' ').toLocaleLowerCase()};
        });

        function filter() {
            var words = input.value.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
            var shown = 0;
            items.forEach(function (item) {
                var match = words.every(function (word) {
                    return item.text.indexOf(word) !== -1;
                });
                item.el.classList.toggle('hidden', !match);
                if (match) {
                    shown++;
                }
            });
            grid.classList.toggle('hidden', shown === 0);
            if (empty) {
                empty.classList.toggle('hidden', shown !== 0);
            }
        }

        input.addEventListener('input', filter);
        // Craft's clear button and the browser's own (type=search) clear the value without typing
        input.addEventListener('search', filter);
        input.addEventListener('change', filter);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
