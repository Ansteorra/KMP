describe('Gathering coordinate repair', () => {
    let controller;
    let geocode;
    let matchesRounded;

    const location = (lat, lng) => ({ lat: () => lat, lng: () => lng });
    const row = (id, address, latitude, longitude) => `
        <tr data-row data-address="${address}" data-latitude="${latitude}" data-longitude="${longitude}">
            <td data-repair-field="result">Not looked up yet</td>
            <td>
                <input type="hidden" name="repairs[${id}][latitude]" data-repair-field="latitude">
                <input type="hidden" name="repairs[${id}][longitude]" data-repair-field="longitude">
                <input type="checkbox" id="apply-${id}" name="repairs[${id}][apply]" value="1" disabled
                    data-repair-field="apply">
                <label for="apply-${id}">Save</label>
            </td>
        </tr>`;

    beforeEach(() => {
        jest.isolateModules(() => {
            ({ matchesRounded } = require('../../../assets/js/controllers/gathering-coordinate-repair-controller.js'));
        });
        document.body.innerHTML = `
            <div>
                <button type="button" data-lookup>Look up addresses</button>
                <button type="submit" data-save disabled>Save selected locations</button>
                <p role="status" data-status></p>
                <table><tbody>
                    ${row(1, '4500 US-270, McAlester, OK 74501, USA', '35.00000000', '-96.00000000')}
                    ${row(2, '1 Elsewhere Rd, Tulsa, OK', '36.00000000', '-96.00000000')}
                    ${row(3, 'Nowhere', '30.00000000', '-97.00000000')}
                </tbody></table>
            </div>`;
        geocode = jest.fn(({ address }) => {
            if (address.startsWith('4500')) {
                return Promise.resolve({ results: [
                    { formatted_address: '4500 E US Hwy 270, McAlester', geometry: { location: location(35.6, -95.7) } },
                    { formatted_address: '4500 US-270, McAlester', geometry: { location: location(34.94457, -95.82496) } },
                ] });
            }
            if (address.startsWith('1 Elsewhere')) {
                return Promise.resolve({ results: [
                    { formatted_address: 'Elsewhere Rd, Texas', geometry: { location: location(31.2, -97.1) } },
                ] });
            }
            return Promise.reject(Object.assign(new Error('none'), { code: 'ZERO_RESULTS' }));
        });
        function Geocoder() {
            return { geocode };
        }
        window.google = { maps: { importLibrary: jest.fn(() => Promise.resolve({ Geocoder })) } };

        const Controller = window.Controllers['gathering-coordinate-repair'];
        controller = new Controller();
        controller.element = document.body.firstElementChild;
        controller.rowTargets = [...document.querySelectorAll('[data-row]')];
        controller.lookupTarget = document.querySelector('[data-lookup]');
        controller.saveTarget = document.querySelector('[data-save]');
        controller.statusTarget = document.querySelector('[data-status]');
        controller.apiKeyValue = 'test-key';
        controller.connect();
    });

    afterEach(() => {
        controller.disconnect();
        delete window.google;
        document.body.innerHTML = '';
    });

    const field = (rowIndex, name) => controller.rowTargets[rowIndex].querySelector(`[data-repair-field="${name}"]`);

    test('accepts only coordinates inside the rounded area', () => {
        expect(matchesRounded(35, 34.94457)).toBe(true);
        expect(matchesRounded(-96, -95.5)).toBe(true);
        expect(matchesRounded(-96, -95.49)).toBe(false);
    });

    test('selects the result inside the rounded area and leaves others for manual repair', async () => {
        await controller.lookup();

        expect(field(0, 'latitude')).toHaveValue('34.94457000');
        expect(field(0, 'longitude')).toHaveValue('-95.82496000');
        expect(field(0, 'apply')).toBeEnabled();
        expect(field(0, 'apply')).toBeChecked();
        expect(field(0, 'result')).toHaveTextContent('4500 US-270, McAlester');

        expect(field(1, 'apply')).toBeDisabled();
        expect(field(1, 'latitude')).toHaveValue('');
        expect(field(1, 'result')).toHaveTextContent('outside the saved area');

        expect(field(2, 'apply')).toBeDisabled();
        expect(field(2, 'result')).toHaveTextContent('Address not found');

        expect(controller.saveTarget).toBeEnabled();
        expect(controller.lookupTarget).toBeEnabled();
        expect(controller.element).not.toHaveAttribute('aria-busy');
        expect(controller.statusTarget).toHaveTextContent(
            'Lookup finished: 1 matched and selected, 1 found outside the saved area, 1 not found.',
        );
    });

    test('disables saving when every match is deselected', async () => {
        await controller.lookup();
        field(0, 'apply').checked = false;
        controller.selectionChanged();

        expect(controller.saveTarget).toBeDisabled();
    });

    test('reports an unavailable Maps service without changing any row', async () => {
        window.google.maps.importLibrary.mockRejectedValue(new Error('load'));
        await controller.lookup();

        expect(controller.statusTarget).toHaveTextContent('Address lookups are unavailable right now.');
        expect(field(0, 'apply')).toBeDisabled();
        expect(controller.saveTarget).toBeDisabled();
    });

    test('stops after the page disconnects', async () => {
        const lookup = controller.lookup();
        controller.disconnect();
        await lookup;

        expect(geocode.mock.calls.length).toBeLessThanOrEqual(1);
    });
});
