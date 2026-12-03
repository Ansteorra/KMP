import QuarterHourDatetimeController from '../../../assets/js/controllers/quarter-hour-datetime-controller.js';

describe('QuarterHourDatetimeController', () => {
    let controller;
    let date;
    let time;
    let value;

    const build = ({ required = false, initial = '' } = {}) => {
        const [initialDate = '', initialTime = ''] = initial.split('T');
        document.body.innerHTML = `
            <fieldset>
                <input type="date" value="${initialDate}">
                <select>
                    <option value="">Choose a time</option>
                    <option value="09:00">9:00 AM</option>
                    <option value="09:15">9:15 AM</option>
                    <option value="09:30">9:30 AM</option>
                </select>
                <input type="hidden" name="start_date" value="${initial}">
            </fieldset>`;
        [date, time, value] = document.querySelectorAll('input[type="date"], select, input[type="hidden"]');
        time.value = initialTime;
        controller = new QuarterHourDatetimeController();
        controller.element = document.querySelector('fieldset');
        controller.dateTarget = date;
        controller.timeTarget = time;
        controller.valueTarget = value;
        controller.requiredValue = required;
        controller.connect();
    };

    afterEach(() => {
        controller.disconnect();
        document.body.innerHTML = '';
    });

    test('writes the combined value and notifies listeners on the submitted field', () => {
        build({ required: true });
        const changed = jest.fn();
        value.addEventListener('change', changed);

        date.value = '2027-02-10';
        controller.compose();
        expect(value.value).toBe('');
        expect(changed).not.toHaveBeenCalled();

        time.value = '09:15';
        controller.compose();
        expect(value.value).toBe('2027-02-10T09:15');
        expect(changed).toHaveBeenCalledTimes(1);

        controller.compose();
        expect(changed).toHaveBeenCalledTimes(1);
    });

    test('requires both parts of an optional value once either part is chosen', () => {
        build();
        expect(date.required).toBe(false);
        expect(time.required).toBe(false);

        time.value = '09:30';
        controller.compose();
        expect(date.required).toBe(true);
        expect(time.required).toBe(true);
        expect(date.validity.valueMissing).toBe(true);

        time.value = '';
        controller.compose();
        expect(date.required).toBe(false);
    });

    test('shows values written to the submitted field by other scripts', async () => {
        build({ initial: '2027-02-10T09:00' });
        value.value = '2027-03-01T09:30';
        await Promise.resolve();

        expect(date.value).toBe('2027-03-01');
        expect(time.value).toBe('09:30');
    });

    test('keeps an existing off-quarter time selectable instead of changing it', async () => {
        build();
        value.value = '2027-03-01T09:10';
        await Promise.resolve();

        expect(time.value).toBe('09:10');
        expect(time.selectedOptions[0].textContent).toBe('9:10 AM');
        expect([...time.options].map(option => option.value)).toEqual(['', '09:00', '09:10', '09:15', '09:30']);
    });
});
