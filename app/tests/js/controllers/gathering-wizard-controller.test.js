import GatheringWizardController from '../../../assets/js/controllers/gathering-wizard-controller.js';

describe('Gathering creation wizard', () => {
    let controller;

    beforeEach(() => {
        document.body.innerHTML = `
            <form>
                <nav hidden>
                    <button type="button">Basics</button><button type="button">When and where</button>
                    <button type="button">Public page</button><button type="button">Review</button>
                </nav>
                <section id="basics"><h2 tabindex="-1">Basics</h2><input name="name" required></section>
                <section id="when"><h2 tabindex="-1">When and where</h2>
                    <input type="datetime-local" name="start_date" required value="2027-02-10T10:00">
                    <input type="datetime-local" name="end_date">
                </section>
                <section id="public"><h2 tabindex="-1">Public page</h2>
                    <label><input type="radio" name="website_destination" value="kmp" checked>Hosted page</label>
                    <label><input type="radio" name="website_destination" value="external">External</label>
                    <div id="external">
                        <input type="url" name="website_url">
                    </div>
                </section>
                <section id="review" hidden><h2 tabindex="-1">Review</h2>
                    <dd data-field="name"></dd><dd data-field="website_destination"></dd>
                </section>
                <button type="button" id="previous" hidden>Previous step</button>
                <button type="button" id="next" hidden>Continue</button>
                <button type="submit" id="create">Create Gathering</button>
            </form>`;
        controller = new GatheringWizardController();
        controller.element = document.querySelector('form');
        controller.panelTargets = [...document.querySelectorAll('section')];
        controller.navigationTarget = document.querySelector('nav');
        controller.stepButtonTargets = [...document.querySelectorAll('nav button')];
        controller.previousButtonTarget = document.getElementById('previous');
        controller.nextButtonTarget = document.getElementById('next');
        controller.submitButtonTarget = document.getElementById('create');
        controller.externalFieldsTarget = document.getElementById('external');
        controller.reviewTargets = [...document.querySelectorAll('dd')];
        controller.endErrorValue = 'End must be after start.';
        controller.activityTargets = [];
        controller.reviewListTargets = [];
        controller.assignableValue = {};
        controller.templateActivitiesValue = {};
        controller.websitesValue = {};
        controller.editableBranchesValue = [];
        controller.labelsValue = { new: 'new', changed: 'updated', removed: 'will be removed', none: 'None' };
    });

    afterEach(() => {
        controller.disconnect();
        document.body.innerHTML = '';
    });

    test('validates the active step and moves keyboard focus on Continue and Previous', () => {
        controller.connect();
        expect(controller.panelTargets[1].hidden).toBe(true);
        controller.next();
        expect(controller.field('name')).toHaveFocus();
        controller.field('name').value = 'Fighter practice';
        controller.next();
        expect(controller.panelTargets[1].querySelector('h2')).toHaveFocus();
        expect(controller.stepButtonTargets[1]).toHaveAttribute('aria-current', 'step');

        const end = controller.field('end_date');
        end.value = '2027-02-10T09:00';
        controller.next();
        expect(end).toHaveFocus();
        end.value = '2027-02-10T11:00';
        controller.previous();
        expect(controller.field('name')).toHaveValue('Fighter practice');
    });

    test('requires an external URL, shows it on review, and submits the original form fields', () => {
        controller.connect();
        controller.field('name').value = 'Fighter practice';
        controller.next();
        controller.next();
        expect(controller.externalFieldsTarget.hidden).toBe(true);
        controller.element.querySelector('[value="external"]').checked = true;
        controller.updateWebsite();
        const url = controller.field('website_url');
        expect(url.required).toBe(true);
        controller.next();
        expect(url).toHaveFocus();
        url.value = 'https://example.test/practice';
        controller.next();
        expect(controller.reviewTargets[1]).toHaveTextContent(url.value);
        expect(controller.submitButtonTarget.hidden).toBe(false);
        expect(new FormData(controller.element).get('name')).toBe('Fighter practice');
        const event = { preventDefault: jest.fn() };
        controller.submit(event);
        expect(event.preventDefault).not.toHaveBeenCalled();
    });

    test('validates quarter-hour date and time groups through their combined fields', () => {
        controller.panelTargets[1].innerHTML = `
            <h2 tabindex="-1">When and where</h2>
            <fieldset data-datetime-field="start_date">
                <input type="date" data-quarter-hour-datetime-target="date" required value="2027-02-10">
                <select data-quarter-hour-datetime-target="time" required>
                    <option value="10:00" selected>10:00 AM</option>
                </select>
                <input type="hidden" name="start_date" value="2027-02-10T10:00">
            </fieldset>
            <fieldset data-datetime-field="end_date">
                <input type="date" data-quarter-hour-datetime-target="date" value="2027-02-10">
                <select data-quarter-hour-datetime-target="time"><option value="09:00" selected>9:00 AM</option></select>
                <input type="hidden" name="end_date" value="2027-02-10T09:00">
            </fieldset>`;
        controller.reviewTargets[0].insertAdjacentHTML('afterend', '<dd data-field="start_date"></dd>');
        controller.reviewTargets.push(controller.element.querySelector('[data-field="start_date"]'));
        controller.connect();
        controller.field('name').value = 'Fighter practice';
        controller.next();

        expect(controller.field('start_date')).toHaveValue('2027-02-10T10:00');
        const endDate = controller.element.querySelector('[data-datetime-field="end_date"] input[type="date"]');
        controller.next();
        expect(endDate).toHaveFocus();
        expect(endDate.validationMessage).toBe('End must be after start.');

        controller.field('end_date').value = '2027-02-10T11:00';
        controller.next();
        expect(endDate.validationMessage).toBe('');
        controller.next();
        expect(controller.element.querySelector('[data-field="start_date"]')).not.toHaveTextContent('Not supplied');
        expect(controller.element.querySelector('[data-field="start_date"]').textContent).toMatch(/2027/);
    });

    test('opens the server error step and opens an invalid optional section', () => {
        controller.panelTargets[2].insertAdjacentHTML('beforeend',
            '<details><summary>Optional</summary><div class="invalid-feedback">Bad URL</div></details>');
        controller.errorStepValue = 3;
        controller.connect();
        expect(controller.panelTargets[2].querySelector('h2')).toHaveFocus();
        expect(controller.panelTargets[2].querySelector('details').open).toBe(true);
        expect(controller.submitButtonTarget.hidden).toBe(true);
    });

    test('requires a committed hosting group and shows its name on review', () => {
        controller.panelTargets[0].insertAdjacentHTML('beforeend', `
            <fieldset data-gathering-form-target="branchAutocomplete">
                <input type="hidden" name="branch_id">
                <input name="branch_name-Disp" role="combobox" required value="Typed group">
            </fieldset>
        `);
        controller.reviewTargets[0].insertAdjacentHTML('afterend', '<dd data-field="branch_id"></dd>');
        const groupReview = controller.element.querySelector('[data-field="branch_id"]');
        controller.reviewTargets.push(groupReview);
        controller.hostingGroupErrorValue = 'Select a hosting group from the list.';
        controller.connect();
        controller.field('name').value = 'Fighter practice';

        const group = controller.field('branch_id');
        controller.next();
        expect(group).toHaveFocus();
        expect(group.validationMessage).toBe(controller.hostingGroupErrorValue);

        controller.element.querySelector('input[name="branch_id"]').value = '39';
        group.value = 'Selected group';
        group.disabled = true;
        controller.next();
        controller.next();
        controller.next();
        expect(groupReview).toHaveTextContent('Selected group');
        expect(new FormData(controller.element).get('branch_id')).toBe('39');
    });

    test('offers only assignable activities and locks the type\'s required ones', () => {
        controller.panelTargets[0].insertAdjacentHTML('beforeend', `
            <div data-gathering-form-target="branch"><select name="branch_id"><option value="7" selected>Group</option></select></div>
            <select name="gathering_type_id"><option value="3" selected>Tourney</option></select>`);
        controller.panelTargets[2].insertAdjacentHTML('afterend', `
            <section id="activities">${[11, 12, 13].map(id => `
                <div data-gathering-wizard-target="activity" data-activity-id="${id}" data-linked="false" data-server-lock="false">
                    <input type="hidden" name="activities[${id}][selected]" value="0">
                    <div class="form-check"><input type="checkbox" id="a${id}" name="activities[${id}][selected]" value="1"
                        data-wizard-activity-checkbox><label for="a${id}">Activity ${id}</label></div>
                    <p data-wizard-activity-note></p><div data-wizard-activity-details hidden></div>
                </div>`).join('')}
            </section>`);
        controller.activityTargets = [...document.querySelectorAll('[data-gathering-wizard-target="activity"]')];
        controller.assignableValue = { 7: [11, 12] };
        controller.templateActivitiesValue = { 3: [{ id: 11, required: true }] };
        controller.requiredTextValue = 'Required by the gathering type.';
        controller.unavailableTextValue = 'Not available.';

        controller.syncActivities(false);

        const [required, optional, unavailable] = controller.activityTargets;
        expect(required.querySelector('input[type="checkbox"]')).toBeChecked();
        expect(required.querySelector('input[type="checkbox"]')).toBeDisabled();
        expect(required.querySelector('[data-wizard-client-lock]')).toHaveValue('1');
        expect(required).toHaveTextContent('Required by the gathering type.');
        expect(optional.hidden).toBe(false);
        expect(optional.querySelector('input[type="checkbox"]')).not.toBeChecked();
        expect(unavailable.hidden).toBe(true);
        // PHP keeps the last posted value, so the lock's hidden 1 wins over the unchecked default.
        expect(new FormData(controller.element).getAll('activities[11][selected]').at(-1)).toBe('1');
    });

    test('limits schedule activities to the selected ones and keeps Other for editors', () => {
        controller.panelTargets[2].insertAdjacentHTML('afterend', `
            <div data-gathering-wizard-target="activity" data-activity-id="21" data-linked="false" data-server-lock="false">
                <div class="form-check"><input type="checkbox" checked data-wizard-activity-checkbox id="a21"><label for="a21">Archery</label></div>
            </div>
            <div data-gathering-wizard-target="activity" data-activity-id="22" data-linked="false" data-server-lock="false">
                <div class="form-check"><input type="checkbox" data-wizard-activity-checkbox id="a22"><label for="a22">Rapier</label></div>
            </div>
            <select data-wizard-schedule-activity data-selected="22"><option value="">Choose</option></select>
            <template data-gathering-wizard-target="otherOption"><option value="other">Other</option></template>`);
        controller.activityTargets = [...document.querySelectorAll('[data-gathering-wizard-target="activity"]')];
        controller.otherOptionTarget = document.querySelector('[data-gathering-wizard-target="otherOption"]');
        controller.allowOther = true;

        controller.syncScheduleOptions();

        const select = document.querySelector('[data-wizard-schedule-activity]');
        expect([...select.options].map(option => option.value)).toEqual(['', '21', 'other']);
        expect(select.value).toBe('');
        controller.allowOther = false;
        select.value = '21';
        controller.syncScheduleOptions();
        expect([...select.options].map(option => option.value)).toEqual(['', '21']);
        expect(select.value).toBe('21');
    });

    test('lists staff and schedule changes on review', () => {
        controller.panelTargets[2].insertAdjacentHTML('afterend', `
            <section id="staff"><div data-wizard-rows-target="row" data-row-label="Lady Ada" data-row-state="new"></div>
                <div data-wizard-rows-target="row" data-row-label="Lord Bo" data-row-state="removed"></div></section>
            <section id="activities-step"></section>
            <section id="schedule-step"><div data-wizard-rows-target="row" data-row-label="Court" data-row-state="unchanged"></div></section>`);
        controller.panelTargets = [...document.querySelectorAll('section')];
        controller.reviewTargets = [];
        document.getElementById('review').insertAdjacentHTML('beforeend',
            '<ul data-section="staff"></ul><ul data-section="schedule"></ul>');
        controller.reviewListTargets = [...document.querySelectorAll('ul[data-section]')];
        controller.activityTargets = [];
        controller.updateReview();

        expect(controller.reviewListTargets[0]).toHaveTextContent('Lady Ada (new)');
        expect(controller.reviewListTargets[0]).toHaveTextContent('Lord Bo (will be removed)');
        expect(controller.reviewListTargets[1].textContent.trim()).toBe('Court');
    });

    test('offers no activities until a hosting group is chosen, then only that group\'s', () => {
        controller.panelTargets[0].insertAdjacentHTML('beforeend', `
            <div data-gathering-form-target="branch"><select name="branch_id"><option value="" selected>Choose</option>
                <option value="7">Group</option></select></div>`);
        controller.panelTargets[2].insertAdjacentHTML('afterend', `
            <p id="empty" hidden></p>
            ${[31, 32].map(id => `
                <div data-gathering-wizard-target="activity" data-activity-id="${id}" data-linked="false" data-server-lock="false">
                    <div class="form-check"><input type="checkbox" id="b${id}" data-wizard-activity-checkbox>
                        <label for="b${id}">Activity ${id}</label></div>
                    <p data-wizard-activity-note></p><div data-wizard-activity-details hidden></div>
                </div>`).join('')}`);
        controller.activityTargets = [...document.querySelectorAll('[data-gathering-wizard-target="activity"]')];
        Object.defineProperty(controller, 'hasActivityEmptyTarget', { get: () => true });
        Object.defineProperty(controller, 'activityEmptyTarget', { get: () => document.getElementById('empty') });
        controller.assignableValue = { 7: [32] };
        controller.noGroupTextValue = 'Choose a hosting group first.';
        controller.noActivitiesTextValue = 'Nothing to add here.';

        controller.syncActivities(false);
        expect(controller.activityTargets.every(option => option.hidden)).toBe(true);
        expect(document.getElementById('empty').hidden).toBe(false);
        expect(document.getElementById('empty')).toHaveTextContent('Choose a hosting group first.');

        controller.element.querySelector('[name="branch_id"]').value = '7';
        controller.syncActivities(true);
        expect(controller.activityTargets.map(option => option.hidden)).toEqual([true, false]);
        expect(document.getElementById('empty').hidden).toBe(true);
    });

    describe('schedule timing', () => {
        const scheduleRow = (key, existing, start = '', duration = '60') => `
            <div data-wizard-rows-target="row" data-row-existing="${existing}" data-row-key="${key}">
                <div data-controller="quarter-hour-datetime">
                    <input type="date" data-quarter-hour-datetime-target="date" value="${start.slice(0, 10)}">
                    <select data-quarter-hour-datetime-target="time">
                        <option value="">Choose</option>
                        ${['08:45', '09:00', '09:15', '10:00', '15:00', '16:00', '16:45', '17:00', '17:15'].map(time =>
                            `<option value="${time}"${start.slice(11) === time ? ' selected' : ''}>${time}</option>`).join('')}
                    </select>
                    <input type="hidden" name="schedule[${key}][start]" value="${start}" data-wizard-schedule-start>
                </div>
                <select name="schedule[${key}][duration]">
                    ${['15', '60', '120', 'other'].map(value =>
                        `<option value="${value}"${value === duration ? ' selected' : ''}>${value}</option>`).join('')}
                </select>
            </div>`;

        beforeEach(() => {
            controller.panelTargets[1].querySelector('[name="start_date"]').value = '2027-02-10T09:00';
            controller.panelTargets[1].querySelector('[name="end_date"]').value = '2027-02-10T17:00';
            controller.panelTargets[2].insertAdjacentHTML('afterend', `<section id="schedule-step" data-gathering-wizard-target="panel">
                <p id="window" hidden></p>
                ${scheduleRow('7', true, '2027-02-10T15:00', '60')}
                ${scheduleRow('n1', false)}
            </section>`);
            // Compose like the quarter-hour controller: visible choices write the hidden start.
            document.querySelectorAll('#schedule-step [data-quarter-hour-datetime-target="time"]').forEach(time => {
                time.addEventListener('change', () => {
                    const root = time.closest('[data-controller="quarter-hour-datetime"]');
                    const date = root.querySelector('[data-quarter-hour-datetime-target="date"]').value;
                    root.querySelector('[data-wizard-schedule-start]').value = date && time.value ? `${date}T${time.value}` : '';
                });
            });
            Object.defineProperty(controller, 'hasScheduleWindowTarget', { get: () => true });
            Object.defineProperty(controller, 'scheduleWindowTarget', { get: () => document.getElementById('window') });
            controller.scheduleWindowTextValue = 'Runs {0} to {1}.';
            controller.scheduleEndErrorValue = 'Ends after the gathering.';
        });

        test('starts a new entry when the latest entry ends and fits it inside the gathering', () => {
            const row = document.querySelector('[data-row-key="n1"]');
            controller.scheduleRowsChanged({ target: row });

            expect(row.querySelector('[data-wizard-schedule-start]')).toHaveValue('2027-02-10T16:00');
            const date = row.querySelector('input[type="date"]');
            expect(date.min).toBe('2027-02-10');
            expect(date.max).toBe('2027-02-10');
            const hiddenTimes = [...row.querySelectorAll('[data-quarter-hour-datetime-target="time"] option')]
                .filter(option => option.hidden).map(option => option.value);
            expect(hiddenTimes).toEqual(['08:45', '17:15']);
            // 16:00 + 120 minutes would end after 17:00, so the longest allowed duration is chosen.
            const durations = row.querySelector('select[name$="[duration]"]');
            expect(durations.querySelector('option[value="120"]').disabled).toBe(true);
            expect(durations.value).toBe('60');
            expect(document.getElementById('window').hidden).toBe(false);
            expect(document.getElementById('window').textContent).toMatch(/^Runs .*2027.* to .*2027.*\.$/);
        });

        test('keeps a stored entry that no longer fits and explains the conflict', () => {
            controller.panelTargets[1].querySelector('[name="end_date"]').value = '2027-02-10T15:30';
            const stored = document.querySelector('[data-row-key="7"]');

            controller.syncScheduleTiming([stored]);

            const durations = stored.querySelector('select[name$="[duration]"]');
            expect(durations.value).toBe('60');
            expect(durations.validationMessage).toBe('Ends after the gathering.');
            expect(stored.querySelector('[data-wizard-schedule-start]')).toHaveValue('2027-02-10T15:00');
        });

        test('wraps to the gathering start when the day is already full', () => {
            controller.panelTargets[1].querySelector('[name="end_date"]').value = '2027-02-10T16:00';
            const row = document.querySelector('[data-row-key="n1"]');
            controller.scheduleRowsChanged({ target: row });

            expect(row.querySelector('[data-wizard-schedule-start]')).toHaveValue('2027-02-10T09:00');
        });
    });
});
