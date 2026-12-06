document.querySelectorAll('[data-drive-directions]').forEach((link) => {
    const fields = link.closest('form').elements;
    function updateDirections() {
        const origin = fields.start_location.value.trim();
        const destination = fields.end_location.value.trim();
        link.hidden = !origin || !destination;
        if (link.hidden) {
            link.removeAttribute('href');
            return;
        }
        const query = new URLSearchParams({api: '1', origin, destination, travelmode: 'driving'});
        link.href = 'https://www.google.com/maps/dir/?' + query;
    }
    fields.start_location.addEventListener('input', updateDirections);
    fields.end_location.addEventListener('input', updateDirections);
    updateDirections();
});

document.querySelectorAll('[data-copy-to-end-date]').forEach((startDate) => {
    const endDate = startDate.form.elements.namedItem('end_date');
    const feedback = document.createElement('p');
    feedback.id = endDate.id + '-range';
    feedback.className = 'mt-1 text-sm text-red-700';
    feedback.setAttribute('aria-live', 'polite');
    endDate.after(feedback);
    endDate.setAttribute('aria-describedby', [endDate.getAttribute('aria-describedby'), feedback.id].filter(Boolean).join(' '));
    const checkRange = () => {
        endDate.min = startDate.value;
        const invalid = Boolean(endDate.value && startDate.value && endDate.value < startDate.value);
        const message = invalid ? 'Das Ende liegt vor dem Beginn. Bitte prüfe beide Daten.' : '';
        endDate.setCustomValidity(message);
        endDate.setAttribute('aria-invalid', String(invalid));
        feedback.textContent = message;
    };
    startDate.addEventListener('change', () => {
        if (!endDate.value) endDate.value = startDate.value;
        checkRange();
    });
    endDate.addEventListener('input', checkRange);
    checkRange();
});

document.querySelectorAll('[data-mobile-menu-button]').forEach((button) => {
            const menu = document.querySelector('[data-mobile-menu]');

            button.addEventListener('click', () => {
                const isOpen = !menu.classList.contains('hidden');

                menu.classList.toggle('hidden', isOpen);
                button.setAttribute('aria-expanded', String(!isOpen));
            });
        });

document.querySelectorAll('[data-booking-import-form]').forEach((form) => {
    const input = form.querySelector('[data-booking-file-input]');
    const dropzone = form.querySelector('[data-booking-dropzone]');
    const list = form.querySelector('[data-booking-file-name]');
    let selected = [];
    const canCombine = typeof DataTransfer === 'function';

    function sync() {
        if (canCombine) {
            const transfer = new DataTransfer();
            selected.forEach((file) => transfer.items.add(file));
            input.files = transfer.files;
        }
    }

    function show(rejected = []) {
        list.replaceChildren();
        selected.forEach((file) => {
            const row = document.createElement('li');
            row.textContent = file.name + ' · bereit ';
            if (canCombine) {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'underline';
                remove.textContent = 'Entfernen';
                remove.setAttribute('aria-label', file.name + ' entfernen');
                remove.onclick = () => { selected = selected.filter((item) => item !== file); sync(); show(); };
                row.append(remove);
            }
            list.append(row);
        });
        rejected.forEach((message) => {
            const row = document.createElement('li');
            row.className = 'text-red-700';
            row.textContent = message;
            list.append(row);
        });
    }

    function addFiles(files) {
        const errors = [];
        if (!canCombine) selected = [];
        Array.from(files).forEach((file) => {
            if (selected.some((other) => other.name === file.name && other.size === file.size && other.lastModified === file.lastModified)) return;
            if (selected.length >= 3) errors.push(file.name + ' · bitte im nächsten Durchgang hinzufügen (maximal drei).');
            else if (file.size > 10 * 1024 * 1024) errors.push(file.name + ' · grösser als 10 MB.');
            else selected.push(file);
        });
        sync();
        input.setCustomValidity(!canCombine && errors.length ? 'Bitte höchstens drei passende Dateien auswählen.' : '');
        show(errors);
    }

    input.addEventListener('change', () => addFiles(input.files));
    if (canCombine) {
        dropzone.addEventListener('dragover', (event) => event.preventDefault());
        dropzone.addEventListener('drop', (event) => { event.preventDefault(); addFiles(event.dataTransfer.files); });
    }
    form.addEventListener('submit', () => {
        form.querySelector('button:not([type="button"])').disabled = true;
        form.querySelector('[data-upload-progress]').textContent = 'Belege werden eingelesen …';
    });
});

document.querySelectorAll('[data-import-review]').forEach((form) => {
    const fields = form.querySelector('[data-review-fields]');
    const separate = form.querySelector('[data-new-booking]');
    const showMode = () => {
        const mode = form.elements.mode.value;
        fields.hidden = fields.disabled = !['new', 'update'].includes(mode);
        if (separate) separate.hidden = mode !== 'new';
    };
    form.addEventListener('change', showMode);
    showMode();
});

const cancellationFields = document.querySelector('[data-cancellation-fields]');
if (cancellationFields) {
    const status = cancellationFields.form.elements.namedItem('booking_status');
    const showCancellation = () => { cancellationFields.hidden = status.value !== 'cancelled'; };
    status.addEventListener('change', showCancellation);
    showCancellation();
}

const paymentStatus = document.getElementById('payment_status');
if (paymentStatus) {
    const depositField = document.getElementById('deposit-field');
    const depositInput = document.getElementById('deposit_amount');
    const updateDepositField = () => {
        const partiallyPaid = paymentStatus.value === 'partially_paid';
        depositField.hidden = !partiallyPaid;
        depositInput.disabled = !partiallyPaid;
    };

    paymentStatus.addEventListener('change', updateDepositField);
    updateDepositField();
}

document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
});

document.querySelectorAll('[data-flight-import-form]').forEach((form) => {
    form.addEventListener('submit', () => {
        const button = form.querySelector('button');
        button.disabled = true;
        button.textContent = 'Flugstrecken werden gelesen …';
        form.setAttribute('aria-busy', 'true');
    });
});
