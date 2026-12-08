document.addEventListener('click', function (event) {
    const target = event.target instanceof Element
        ? event.target.closest('a[data-confirm], .print-action')
        : null;

    if (!target) {
        return;
    }

    if (target.matches('.print-action')) {
        window.print();
        return;
    }

    if (!window.confirm(target.dataset.confirm)) {
        event.preventDefault();
    }
});

document.addEventListener('submit', function (event) {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});
