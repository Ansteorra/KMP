import WizardRowsController from '../../../assets/js/controllers/wizard-rows-controller.js';

const rowMarkup = (key, existing) => `
    <div data-wizard-rows-target="row" data-row-key="${key}" data-row-existing="${existing}" data-row-label="Row ${key}">
        <input type="hidden" name="staff[${key}][id]" value="${existing ? key : ''}">
        <input type="hidden" name="staff[${key}][removed]" value="0" data-wizard-rows-removed>
        <fieldset data-wizard-rows-fields>
            <legend data-wizard-rows-legend>Row ${key}</legend>
            <label for="role-${key}">Role</label>
            <input id="role-${key}" name="staff[${key}][role]" value="Gate" aria-describedby="help-${key}">
            <p id="help-${key}">Help</p>
            <input type="checkbox" data-wizard-rows-steward data-action="change->wizard-rows#stewardChanged">
            <input type="checkbox" data-wizard-rows-public>
            <button type="button" data-action="wizard-rows#remove">Remove <span data-wizard-rows-name>Row ${key}</span></button>
        </fieldset>
        <div data-wizard-rows-removal hidden><button type="button" data-action="wizard-rows#undo">Undo</button></div>
    </div>`;

describe('WizardRowsController', () => {
    let controller;

    beforeEach(() => {
        jest.useFakeTimers();
        document.body.innerHTML = `
            <section>
                <div id="list">${rowMarkup('5', true)}</div>
                <p id="empty" hidden>None</p>
                <button type="button" id="add">Add</button>
                <template id="template">${rowMarkup('__KEY__', false)}</template>
                <div id="status" role="status"></div>
            </section>`;
        controller = new WizardRowsController();
        controller.element = document.querySelector('section');
        Object.defineProperty(controller, 'listTarget', { get: () => document.getElementById('list') });
        Object.defineProperty(controller, 'templateTarget', { get: () => document.getElementById('template') });
        Object.defineProperty(controller, 'addButtonTarget', { get: () => document.getElementById('add') });
        Object.defineProperty(controller, 'emptyTarget', { get: () => document.getElementById('empty') });
        Object.defineProperty(controller, 'statusTarget', { get: () => document.getElementById('status') });
        Object.defineProperty(controller, 'hasEmptyTarget', { get: () => true });
        Object.defineProperty(controller, 'hasStatusTarget', { get: () => true });
        Object.defineProperty(controller, 'rowTargets', {
            get: () => [...document.querySelectorAll('#list [data-wizard-rows-target="row"]')],
        });
        controller.nextKeyValue = 1;
        controller.newLabelValue = 'New staff member';
        controller.addedValue = 'Staff member added.';
        controller.removedValue = '{0} will be removed.';
        controller.restoredValue = '{0} will be kept.';
        controller.connect();
    });

    afterEach(() => {
        controller.disconnect();
        jest.useRealTimers();
        document.body.innerHTML = '';
    });

    test('adds a row with unique names, IDs and ARIA references, focuses it, and announces it', () => {
        controller.add();

        const row = document.querySelector('[data-row-key="n1"]');
        expect(row.querySelector('input[name="staff[n1][role]"]')).toHaveAttribute('id', 'role-n1');
        expect(row.querySelector('label')).toHaveAttribute('for', 'role-n1');
        expect(row.querySelector('#role-n1')).toHaveAttribute('aria-describedby', 'help-n1');
        expect(row.querySelector('#role-n1')).toHaveFocus();
        expect(row.dataset.rowState).toBe('new');
        jest.runAllTimers();
        expect(document.getElementById('status')).toHaveTextContent('Staff member added.');
        controller.add();
        expect(document.querySelector('[data-row-key="n2"]')).not.toBeNull();
    });

    test('removing a new row deletes it and moves focus to the add button', () => {
        controller.add();
        const remove = document.querySelector('[data-row-key="n1"] [data-action="wizard-rows#remove"]');
        controller.remove({ currentTarget: remove });

        expect(document.querySelector('[data-row-key="n1"]')).toBeNull();
        expect(document.getElementById('role-5')).toHaveFocus();
    });

    test('removing a stored row keeps its identity, disables its fields, and can be undone', () => {
        const row = document.querySelector('[data-row-key="5"]');
        controller.remove({ currentTarget: row.querySelector('[data-action="wizard-rows#remove"]') });

        expect(row.dataset.rowState).toBe('removed');
        expect(row.querySelector('[data-wizard-rows-removed]')).toHaveValue('1');
        expect(row.querySelector('[data-wizard-rows-fields]')).toBeDisabled();
        const undo = row.querySelector('[data-action="wizard-rows#undo"]');
        expect(undo).toHaveFocus();
        const form = document.createElement('form');
        form.append(document.querySelector('section'));
        document.body.append(form);
        const data = new FormData(form);
        expect(data.get('staff[5][id]')).toBe('5');
        expect(data.get('staff[5][role]')).toBeNull();
        jest.runAllTimers();
        expect(document.getElementById('status')).toHaveTextContent('Row 5 will be removed.');

        controller.undo({ currentTarget: undo });
        expect(row.dataset.rowState).toBe('unchanged');
        expect(row.querySelector('[data-wizard-rows-removed]')).toHaveValue('0');
        expect(row.querySelector('#role-5')).toHaveFocus();
    });

    test('tracks edits to stored rows and keeps stewards public', () => {
        const row = document.querySelector('[data-row-key="5"]');
        const role = row.querySelector('#role-5');
        role.value = 'Gate Captain';
        role.dispatchEvent(new Event('input', { bubbles: true }));
        expect(row.dataset.rowState).toBe('changed');

        const steward = row.querySelector('[data-wizard-rows-steward]');
        steward.checked = true;
        controller.stewardChanged({ target: steward });
        expect(row.querySelector('[data-wizard-rows-public]')).toBeChecked();
        expect(row.querySelector('[data-wizard-rows-public]')).toBeDisabled();
    });

    test('relabels the legend and remove button from the row title', () => {
        const row = document.querySelector('[data-row-key="5"]');
        controller.relabel({ target: row.querySelector('#role-5'), detail: { textValue: 'Lady Ada' } });

        expect(row.querySelector('legend')).toHaveTextContent('Lady Ada');
        expect(row.querySelector('[data-wizard-rows-name]')).toHaveTextContent('Lady Ada');
        expect(row.dataset.rowLabel).toBe('Lady Ada');
    });
});
