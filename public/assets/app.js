const tripPlaces = Array.from(document.getElementById('trip-places')?.options ?? [], (option) => ({
    value: option.value,
    title: option.dataset.title,
    type: option.dataset.type,
    dates: option.dataset.dates.split(' '),
    stays: JSON.parse(option.dataset.stays),
}));

document.querySelectorAll('[data-trip-place]').forEach((field) => {
    const input = field.querySelector('input');
    const mapSearch = field.querySelector('[data-place-search]');
    function updateMapSearch() {
        const query = input.value.trim();
        mapSearch.hidden = !query;
        if (query) {
            mapSearch.href = 'https://www.google.com/maps/search/?' + new URLSearchParams({api: '1', query});
        } else {
            mapSearch.removeAttribute('href');
        }
    }
    input.addEventListener('input', updateMapSearch);
    updateMapSearch();
    if (!tripPlaces.length) return;
    const button = field.querySelector('[data-place-open]');
    const popup = field.querySelector('[data-place-popup]');
    const list = popup.querySelector('[role="listbox"]');
    const noResults = popup.querySelector('[data-place-empty]');
    const date = input.form.elements.start_date;
    const isDrive = input.form.elements.kind?.value === 'drive';
    let active = -1;
    let lastQuery = '';

    input.removeAttribute('list');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.autocomplete = 'off';
    button.hidden = false;

    function setOpen(open) {
        popup.hidden = !open;
        input.setAttribute('aria-expanded', String(open));
        button.setAttribute('aria-expanded', String(open));
        input.removeAttribute('aria-activedescendant');
        active = -1;
    }

    function show(query) {
        lastQuery = query;
        const day = date.value;
        const relevant = (place) => day !== '' && (place.dates.includes(day) || place.stays.some((stay) => stay.from <= day && day <= stay.until));
        const terms = query.toLocaleLowerCase().trim().split(/\s+/);
        const places = tripPlaces.filter((place) => {
            const text = [place.title, place.value, place.type].join(' ').toLocaleLowerCase();
            return terms.every((term) => text.includes(term));
        }).sort((a, b) => Number(relevant(b)) - Number(relevant(a)));

        list.replaceChildren();
        places.forEach((place, i) => {
            const row = document.createElement('li');
            row.id = list.id + '-' + i;
            row.dataset.value = place.value;
            row.setAttribute('role', 'option');
            row.setAttribute('aria-selected', 'false');
            row.className = 'cursor-pointer break-words px-3 py-2 text-sm hover:bg-slate-50 aria-selected:bg-slate-100';
            const name = document.createElement('span');
            name.className = 'block font-medium text-slate-900';
            name.textContent = place.title;
            const detail = document.createElement('span');
            detail.className = 'block text-xs text-slate-600';
            const details = [place.type];
            if (isDrive && day) {
                if (place.stays.some((stay) => stay.until === day)) details.push('Check-out an diesem Tag');
                if (place.stays.some((stay) => stay.from === day)) details.push('Check-in an diesem Tag');
            }
            if (place.title !== place.value) details.push(place.value);
            detail.textContent = details.join(' · ');
            row.append(name, detail);
            list.append(row);
        });
        noResults.hidden = places.length > 0;
        setOpen(true);
        list.scrollTop = 0;
    }

    function choose(row) {
        input.value = row.dataset.value;
        input.focus();
        input.dispatchEvent(new Event('input', {bubbles: true}));
        setOpen(false);
    }

    button.addEventListener('click', () => {
        input.focus();
        show('');
    });
    input.addEventListener('click', () => show(input.value));
    input.addEventListener('input', () => {
        if (document.activeElement === input) show(input.value);
    });
    date.addEventListener('change', () => {
        if (!popup.hidden) show(lastQuery);
    });
    input.addEventListener('keydown', (event) => {
        if (event.isComposing) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (popup.hidden) show(input.value);
            if (!list.children.length) return;
            list.children[active]?.setAttribute('aria-selected', 'false');
            const last = list.children.length - 1;
            active = event.key === 'ArrowDown' ? Math.min(active + 1, last) : (active < 0 ? last : Math.max(active - 1, 0));
            const row = list.children[active];
            row.setAttribute('aria-selected', 'true');
            input.setAttribute('aria-activedescendant', row.id);
            row.scrollIntoView({block: 'nearest'});
        } else if (event.key === 'Enter' && active >= 0) {
            event.preventDefault();
            choose(list.children[active]);
        } else if (event.key === 'Escape' && !popup.hidden) {
            event.preventDefault();
            setOpen(false);
        }
    });
    // Keep focus on the editable combobox while a pointer selects an option.
    list.addEventListener('mousedown', (event) => event.preventDefault());
    list.addEventListener('click', (event) => {
        const row = event.target.closest('[role="option"]');
        if (row) choose(row);
    });
    field.addEventListener('focusout', (event) => {
        if (!field.contains(event.relatedTarget)) setOpen(false);
    });
    document.addEventListener('pointerdown', (event) => {
        if (!field.contains(event.target)) setOpen(false);
    });
    setOpen(false);
});

document.querySelectorAll('fieldset[data-routing-field]').forEach((group) => {
    const input = group.form.elements.namedItem(group.dataset.routingField);
    const measure = group.form.querySelector('input[type="checkbox"][name="measure_drive"]');
    function updateChoices() {
        const edited = input.value !== group.dataset.routingQuery;
        group.hidden = edited || !measure?.checked;
        group.disabled = group.hidden;
        if (edited) {
            const checked = group.querySelector('input:checked');
            if (checked) checked.checked = false;
        }
    }
    input.addEventListener('input', updateChoices);
    measure?.addEventListener('change', updateChoices);
    window.addEventListener('pageshow', updateChoices);
    updateChoices();
});

document.querySelectorAll('[data-drive-suggestions]').forEach((section) => {
    const fields = section.closest('form').elements;
    const days = Array.from(section.querySelectorAll('[data-drive-day]'));
    const links = Array.from(section.querySelectorAll('[data-drive-suggestion]'));
    function refresh() {
        const selectedDay = days.find((group) => group.dataset.driveDay === fields.start_date.value);
        days.forEach((group) => { group.hidden = group !== selectedDay; });
        section.hidden = !selectedDay;
        if (!selectedDay) return;
        const summary = selectedDay.querySelector('[data-drive-confirmation]');
        selectedDay.querySelectorAll('[data-drive-suggestion]').forEach((link) => {
            const matches = fields.start_location.value === link.dataset.from && fields.end_location.value === link.dataset.to;
            link.querySelector('[data-drive-action]').textContent = matches ? 'Übernommen' : 'Übernehmen';
            if (summary) {
                summary.hidden = !matches;
                selectedDay.querySelector('[data-drive-options]').hidden = matches;
            }
        });
    }
    links.forEach((link) => link.addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const previous = links.find((item) => fields.start_location.value === item.dataset.from && fields.end_location.value === item.dataset.to);
        if (!fields.start_timezone.value || fields.start_timezone.value === previous?.dataset.zone) {
            fields.start_timezone.value = link.dataset.zone;
        }
        if (!fields.start_time.value || fields.start_time.value === previous?.dataset.time) {
            fields.start_time.value = link.dataset.time;
        }
        fields.start_location.value = link.dataset.from;
        fields.end_location.value = link.dataset.to;
        fields.start_location.dispatchEvent(new Event('input', {bubbles: true}));
        fields.end_location.dispatchEvent(new Event('input', {bubbles: true}));
        if (link.closest('[data-drive-options]').hidden) {
            link.closest('[data-drive-day]').querySelector('[data-drive-confirmation]').focus({preventScroll: true});
        }
    }));
    fields.start_date.addEventListener('change', refresh);
    fields.start_location.addEventListener('input', refresh);
    fields.end_location.addEventListener('input', refresh);
    refresh();
});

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

document.querySelectorAll('form[data-drive-submit]').forEach((form) => {
    let activeButton;
    let originalLabel;
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        form.setAttribute('aria-busy', 'true');
        activeButton = event.submitter ?? form.querySelector('button[type="submit"]');
        if (!activeButton) return;
        // A named submitter must still be included in the POST.
        activeButton.setAttribute('aria-disabled', 'true');
        if (activeButton.dataset.busyLabel) {
            originalLabel = Array.from(activeButton.childNodes);
            activeButton.textContent = activeButton.dataset.busyLabel;
        }
    });
    window.addEventListener('pageshow', () => {
        form.removeAttribute('aria-busy');
        if (activeButton) {
            activeButton.removeAttribute('aria-disabled');
            if (originalLabel) activeButton.replaceChildren(...originalLabel);
        }
        activeButton = null;
        originalLabel = null;
    });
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

const accountMenu = document.querySelector('.account-menu');
if (accountMenu) {
    document.addEventListener('click', (event) => {
        if (!accountMenu.contains(event.target)) accountMenu.open = false;
    });
    accountMenu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            accountMenu.open = false;
            accountMenu.querySelector('summary').focus();
        }
    });
}

const tripWorkspace = document.querySelector('[data-trip-workspace]');
if (tripWorkspace) {
    const sectionLinks = tripWorkspace.querySelectorAll('[data-trip-link]');
    // Native links also work on the server. With JavaScript, keep unfinished form input when switching sections.
    sectionLinks.forEach((link) => link.setAttribute('href', link.hash));
    const showLocation = () => {
        const target = document.getElementById(window.location.hash.slice(1));
        const pane = target?.closest('[data-trip-pane]') || tripWorkspace.querySelector('[data-default]');
        sectionLinks.forEach((link) => {
            if (link.dataset.tripLink === pane.dataset.tripPane) link.setAttribute('aria-current', 'location');
            else link.removeAttribute('aria-current');
        });
        if (target && pane.contains(target)) {
            let detail = target.closest('details');
            while (detail) {
                detail.open = true;
                detail = detail.parentElement.closest('details');
            }
        }
    };
    showLocation();
    window.addEventListener('hashchange', showLocation);
    window.addEventListener('pageshow', showLocation);
}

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

document.querySelectorAll('[data-planning-form]').forEach((form) => {
    const area = form.elements.namedItem('search_area');
    const day = form.elements.namedItem('day');
    const status = document.getElementById('planner-status');
    form.querySelectorAll('[data-planner-place]').forEach((button) => {
        const showHotel = () => { button.hidden = day.value !== button.dataset.plannerDay; };
        showHotel();
        day.addEventListener('change', showHotel);
        button.addEventListener('click', () => {
            area.value = button.value;
            area.focus();
        });
    });
    const destination = form.elements.namedItem('destination');
    let previousDestination = destination.value;
    destination.addEventListener('input', () => {
        if (area.value === previousDestination) area.value = destination.value;
        previousDestination = destination.value;
    });
    form.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.isComposing || ![area, destination].includes(event.target)) return;
        event.preventDefault();
        const action = event.target === area ? 'button[name="research"][value="1"]' : '.planner-primary[type="submit"]';
        const button = form.querySelector(action);
        if (button && !button.disabled) form.requestSubmit(button);
    });

    form.addEventListener('submit', (event) => {
        if (form.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        if (event.submitter?.name === 'topic') return;
        const search = event.submitter?.name === 'research' && event.submitter.value === '1';
        const reply = form.elements.namedItem('reply');
        const missing = search && !area.value.trim() ? area : (!search && reply && !reply.value.trim() ? reply : null);
        if (missing) {
            event.preventDefault();
            missing.setCustomValidity(missing === area ? 'Gib einen Suchort ein.' : 'Schreibe eine Antwort oder einen Änderungswunsch.');
            missing.reportValidity();
            missing.setCustomValidity('');
            return;
        }

        // Keep the clicked button successful: its value authorises this particular public search.
        form.setAttribute('aria-busy', 'true');
        form.querySelectorAll('[type="submit"]').forEach((button) => button.setAttribute('aria-disabled', 'true'));
        status.textContent = search ? 'Öffentliche Quellen werden gesucht und der Tagesplan wird geprüft …' : 'Deine Wünsche und Buchungen werden abgeglichen …';
    });
    window.addEventListener('pageshow', () => {
        form.removeAttribute('aria-busy');
        form.querySelectorAll('[type="submit"]').forEach((button) => button.removeAttribute('aria-disabled'));
        status.textContent = '';
    });
});
