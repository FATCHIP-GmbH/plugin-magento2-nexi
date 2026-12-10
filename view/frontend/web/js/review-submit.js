define([], function () {
    'use strict';

    /**
     * Prevents the review form from being submitted more than once and shows the waiting indicator
     */
    return function (config, form) {
        var button = document.getElementById('review-button');
        var pleaseWait = document.getElementById('review-please-wait');
        var isSubmitted = false;

        form.addEventListener('submit', function (event) {
            if (isSubmitted === true) {
                event.preventDefault();
                return;
            }
            isSubmitted = true;

            if (button) {
                button.disabled = true;
            }
            if (pleaseWait) {
                pleaseWait.style.display = '';
            }
        });

        // Reset the form when the page is restored from the browser cache via back button
        window.addEventListener('pageshow', function (event) {
            if (event.persisted !== true) {
                return;
            }
            isSubmitted = false;

            if (button) {
                button.disabled = false;
            }
            if (pleaseWait) {
                pleaseWait.style.display = 'none';
            }
        });
    };
});
