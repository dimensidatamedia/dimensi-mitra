'use strict';

document.addEventListener('DOMContentLoaded', () => {
    const printButton = document.getElementById('print-action');
    if (printButton) {
        printButton.addEventListener('click', () => window.print());
    }
});
