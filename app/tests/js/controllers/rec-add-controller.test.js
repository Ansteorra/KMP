// Controller registers on window.Controllers (no default export)
import '../../../plugins/Awards/Assets/js/controllers/rec-add-controller.js';
const RecAddController = window.Controllers['awards-rec-add'];

describe('AwardsRecommendationAddForm', () => {
    let controller;

    beforeEach(() => {
        document.body.innerHTML = `
            <form data-controller="awards-rec-add"
                  data-awards-rec-add-public-profile-url-value="/members/public-profile"
                  data-awards-rec-add-gatherings-url-value="/awards/gatherings">
                <div data-awards-rec-add-target="scaMember">
                    <input type="hidden" data-ac-target="hidden" value="">
                    <input type="hidden" data-ac-target="hiddenText" value="">
                </div>
                <input type="checkbox" data-awards-rec-add-target="notFound">
                <input type="hidden" data-awards-rec-add-target="branch" value="">
                <div data-awards-rec-add-target="externalLinks"></div>
                <input type="hidden" data-awards-rec-add-target="award" value="">
                <textarea data-awards-rec-add-target="reason"></textarea>
                <div data-awards-rec-add-target="gatherings">
                    <label class="form-label">Gatherings/Events:</label>
                    <div class="form-check">
                        <input type="checkbox" name="gatherings[_ids][]" value="1" class="form-check-input">
                        <label class="form-check-label">Event 1</label>
                    </div>
                </div>
                <input type="hidden" data-awards-rec-add-target="specialty" value="">
            </form>
        `;

        controller = new RecAddController();
        controller.element = document.querySelector('[data-controller="awards-rec-add"]');

        // Wire up targets
        controller.scaMemberTarget = document.querySelector('[data-awards-rec-add-target="scaMember"]');
        controller.notFoundTarget = document.querySelector('[data-awards-rec-add-target="notFound"]');
        controller.branchTarget = document.querySelector('[data-awards-rec-add-target="branch"]');
        controller.externalLinksTarget = document.querySelector('[data-awards-rec-add-target="externalLinks"]');
        controller.awardTarget = document.querySelector('[data-awards-rec-add-target="award"]');
        controller.reasonTarget = document.querySelector('[data-awards-rec-add-target="reason"]');
        controller.gatheringsTarget = document.querySelector('[data-awards-rec-add-target="gatherings"]');
        controller.specialtyTarget = document.querySelector('[data-awards-rec-add-target="specialty"]');

        // Wire up values
        controller.publicProfileUrlValue = '/members/public-profile';
        controller.gatheringsUrlValue = '/awards/gatherings';

        // Wire up has* flags
        controller.hasScaMemberTarget = true;
        controller.hasGatheringsTarget = true;
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.restoreAllMocks();
        delete global.fetch;
    });

    // --- Instantiation ---

    test('instantiates with correct static targets', () => {
        expect(RecAddController.targets).toEqual(
            expect.arrayContaining([
                'scaMember', 'notFound', 'branch', 'externalLinks',
                'award', 'reason', 'gatherings', 'specialty', 'hiddenDomainId',
                'browse', 'typeChips', 'awardHelp', 'awardLoadError',
                'awardDetail', 'awardBadges', 'awardDescription', 'awardStatus',
            ])
        );
    });

    test('instantiates with correct static values', () => {
        expect(RecAddController.values).toHaveProperty('publicProfileUrl', String);
        expect(RecAddController.values).toHaveProperty('allAwardsUrl', String);
        expect(RecAddController.values).toHaveProperty('gatheringsUrl', String);
    });

    test('registers on window.Controllers', () => {
        expect(window.Controllers['awards-rec-add']).toBe(RecAddController);
    });

    // --- connect ---

    test('connect resets form state', () => {
        controller.notFoundTarget.checked = true;
        controller.reasonTarget.value = 'some text';
        controller.connect();

        expect(controller.notFoundTarget.checked).toBe(false);
        expect(controller.notFoundTarget.disabled).toBe(true);
        expect(controller.reasonTarget.value).toBe('');
    });

    test('connect disables gathering checkboxes', () => {
        controller.connect();
        const checkboxes = controller.gatheringsTarget.querySelectorAll('input[type="checkbox"]');
        checkboxes.forEach(cb => {
            expect(cb.checked).toBe(false);
            expect(cb.disabled).toBe(true);
        });
    });

    // --- submit ---

    test('submit enables disabled fields', () => {
        controller.notFoundTarget.disabled = true;
        controller.scaMemberTarget.disabled = true;
        controller.specialtyTarget.disabled = true;

        controller.submit({});

        expect(controller.notFoundTarget.disabled).toBe(false);
        expect(controller.scaMemberTarget.disabled).toBe(false);
        expect(controller.specialtyTarget.disabled).toBe(false);
    });

    // --- updateGatherings ---

    test('updateGatherings returns early with no awardId', () => {
        global.fetch = jest.fn();
        controller.updateGatherings(null);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('updateGatherings returns early without gatherings target', () => {
        global.fetch = jest.fn();
        controller.hasGatheringsTarget = false;
        controller.updateGatherings('5');
        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('updateGatherings fetches and builds checkboxes', async () => {
        global.fetch = jest.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({
                gatherings: [
                    { id: 10, display: 'Event A' },
                    { id: 20, display: 'Event B' },
                ]
            })
        }));

        controller.scaMemberTarget.querySelector('[data-ac-target="hidden"]').value = '42';
        controller.updateGatherings('5');
        await new Promise(r => setTimeout(r, 0));

        expect(global.fetch).toHaveBeenCalledWith(
            '/awards/gatherings/5?member_id=42',
            expect.any(Object)
        );
        const checkboxes = controller.gatheringsTarget.querySelectorAll('input[type="checkbox"]');
        expect(checkboxes.length).toBe(2);
    });

    test('updateGatherings shows message when no gatherings', async () => {
        global.fetch = jest.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ gatherings: [] })
        }));

        controller.scaMemberTarget.querySelector('[data-ac-target="hidden"]').value = '';
        controller.updateGatherings('5');
        await new Promise(r => setTimeout(r, 0));

        expect(controller.gatheringsTarget.querySelector('.text-muted').textContent)
            .toContain('No gatherings available');
    });

    // --- optionsForFetch ---

    test('optionsForFetch returns correct headers', () => {
        const opts = controller.optionsForFetch();
        expect(opts.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(opts.headers['Accept']).toBe('application/json');
    });

    // --- populateSpecialties ---

    test('populateSpecialties shows specialties when present', () => {
        controller.awardTarget.value = '1';
        controller.awardTarget.options = [
            { value: '1', text: 'Award', data: { specialties: ['Sword', 'Archery'] } }
        ];
        jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});

        controller.populateSpecialties({ target: { value: '1' } });

        expect(controller.specialtyTarget.options.length).toBe(2);
        expect(controller.specialtyTarget.disabled).toBe(false);
        expect(controller.specialtyTarget.hidden).toBe(false);
    });

    test.each([null, '', 'Sword'])('populateSpecialties hides when specialties are %p', specialties => {
        controller.awardTarget.value = '1';
        controller.awardTarget.options = [{ value: '1', text: 'Award', data: { specialties } }];
        jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});

        controller.populateSpecialties({ target: { value: '1' } });

        expect(controller.specialtyTarget.hidden).toBe(true);
    });

    test('populateSpecialties hides when no specialties', () => {
        controller.awardTarget.value = '1';
        controller.awardTarget.options = [
            { value: '1', text: 'Award', data: { specialties: null } }
        ];
        jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});

        controller.populateSpecialties({ target: { value: '1' } });

        expect(controller.specialtyTarget.disabled).toBe(true);
        expect(controller.specialtyTarget.hidden).toBe(true);
    });

    // --- loadScaMemberInfo ---

    test('loadScaMemberInfo loads member for valid ID', () => {
        const spy = jest.spyOn(controller, 'loadMember').mockImplementation(() => {});
        controller.loadScaMemberInfo({ target: { value: '123' } });

        expect(controller.notFoundTarget.checked).toBe(false);
        expect(controller.branchTarget.hidden).toBe(true);
        expect(controller.branchTarget.disabled).toBe(true);
        expect(spy).toHaveBeenCalledWith('123');
    });

    test('loadScaMemberInfo shows branch for empty value', () => {
        jest.spyOn(controller.branchTarget, 'focus').mockImplementation(() => {});
        controller.loadScaMemberInfo({ target: { value: '' } });

        expect(controller.notFoundTarget.checked).toBe(true);
        expect(controller.branchTarget.hidden).toBe(false);
        expect(controller.branchTarget.disabled).toBe(false);
    });

    test('loadScaMemberInfo shows branch when autocomplete has no selected member', () => {
        jest.spyOn(controller.branchTarget, 'focus').mockImplementation(() => {});

        controller.loadScaMemberInfo({
            detail: { value: 'Definitely Not In KMP', textValue: 'Definitely Not In KMP', selected: null },
            target: controller.scaMemberTarget,
        });

        expect(controller.notFoundTarget.checked).toBe(true);
        expect(controller.branchTarget.hidden).toBe(false);
        expect(controller.branchTarget.disabled).toBe(false);
    });

    test('loadScaMemberInfo loads member from autocomplete hidden value', () => {
        const spy = jest.spyOn(controller, 'loadMember').mockImplementation(() => {});
        controller.scaMemberTarget.querySelector('[data-ac-target="hidden"]').value = '123';

        controller.loadScaMemberInfo({
            detail: { value: '123', textValue: 'Known Member', selected: document.createElement('li') },
            target: controller.scaMemberTarget,
        });

        expect(controller.notFoundTarget.checked).toBe(false);
        expect(controller.branchTarget.hidden).toBe(true);
        expect(controller.branchTarget.disabled).toBe(true);
        expect(spy).toHaveBeenCalledWith('123');
    });

    // --- loadMember ---

    test('loadMember displays external links', async () => {
        global.fetch = jest.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({
                external_links: { 'OP Page': 'http://op.example.com' }
            })
        }));

        controller.loadMember('123');
        await new Promise(r => setTimeout(r, 0));

        const links = controller.externalLinksTarget.querySelectorAll('a');
        expect(links.length).toBe(1);
        expect(links[0].text).toBe('OP Page');
    });

    test('loadMember shows no links message when empty', async () => {
        global.fetch = jest.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({ external_links: {} })
        }));

        controller.loadMember('123');
        await new Promise(r => setTimeout(r, 0));

        expect(controller.externalLinksTarget.innerHTML).toContain('No links available');
    });

    // --- acConnected ---

    test('acConnected initializes branch target', () => {
        controller.acConnected({ detail: { awardsRecAddTarget: 'branch' } });
        expect(controller.branchTarget.disabled).toBe(true);
        expect(controller.branchTarget.hidden).toBe(true);
        expect(controller.branchTarget.value).toBe('');
    });

    test('acConnected keeps the award target disabled until awards load', () => {
        controller.acConnected({ detail: { awardsRecAddTarget: 'award' } });
        expect(controller.awardTarget.disabled).toBe(true);
    });

    test('acConnected initializes scaMember target', () => {
        controller.scaMemberTarget.value = 'test';
        controller.scaMemberTarget.querySelector('[data-ac-target="hidden"]').value = '123';
        controller.scaMemberTarget.querySelector('[data-ac-target="hiddenText"]').value = 'Known Member';
        controller.acConnected({ detail: { awardsRecAddTarget: 'scaMember' } });
        expect(controller.scaMemberTarget.value).toBe('');
        expect(controller.scaMemberTarget.querySelector('[data-ac-target="hidden"]').value).toBe('');
        expect(controller.scaMemberTarget.querySelector('[data-ac-target="hiddenText"]').value).toBe('');
    });

    test('acConnected initializes specialty target', () => {
        controller.acConnected({ detail: { awardsRecAddTarget: 'specialty' } });
        expect(controller.specialtyTarget.disabled).toBe(true);
        expect(controller.specialtyTarget.hidden).toBe(true);
        expect(controller.specialtyTarget.value).toBe('Select Award First');
    });

    test('acConnected handles default case', () => {
        const mockTarget = document.createElement('input');
        mockTarget.value = 'test';
        controller.acConnected({ detail: { awardsRecAddTarget: 'unknown' }, target: mockTarget });
        expect(mockTarget.value).toBe('');
    });

    // --- award picker ---

    describe('award picker', () => {
        const sableThistle = {
            id: 6, name: 'Award of the Sable Thistle', description: 'For the <b>arts</b>.',
            specialties: ['Calligraphy', 'Illumination'], domain_id: 1, domain_name: 'Arts & Sciences',
            level_name: 'Armigerous', level_order: 2, branch_name: 'Kingdom of Ansteorra', branch_type: 'Kingdom',
        };
        const sableTalon = {
            id: 14, name: 'Award of the Sable Talon', description: '', specialties: null, domain_id: 2,
            domain_name: 'Chivalric', level_name: 'Armigerous', level_order: 2,
            branch_name: 'Kingdom of Ansteorra', branch_type: 'Kingdom',
        };
        const acorn = {
            id: 145, name: 'Acorn of the Steppes', description: 'For new folk.', specialties: '', domain_id: 3,
            domain_name: 'Baronial', level_name: 'Non-Armigerous', level_order: 0,
            branch_name: 'Barony of the Steppes', branch_type: 'Local Group',
        };
        const coronet = {
            id: 80, name: 'Award of the Coronet', description: null, specialties: [], domain_id: 4,
            domain_name: 'Principality', level_name: 'Non-Armigerous', level_order: 0,
            branch_name: 'Principality of the Mists', branch_type: 'Principality',
        };
        const awards = [acorn, sableTalon, coronet, sableThistle];

        let awardEl;
        beforeEach(() => {
            controller.element.insertAdjacentHTML('beforeend', `
                <div data-awards-rec-add-target="browse" hidden><div data-awards-rec-add-target="typeChips"></div></div>
                <div data-awards-rec-add-target="awardHelp">Search by name, or pick a type to browse.</div>
                <div data-awards-rec-add-target="awardLoadError" hidden></div>
                <div data-awards-rec-add-target="awardDetail" hidden>
                    <div data-awards-rec-add-target="awardBadges"></div>
                    <p data-awards-rec-add-target="awardDescription"></p>
                </div>
                <div data-awards-rec-add-target="awardStatus"></div>
                <input type="hidden" data-awards-rec-add-target="hiddenDomainId" value="">
            `);
            for (const name of ['browse', 'typeChips', 'awardHelp', 'awardLoadError', 'awardDetail', 'awardBadges', 'awardDescription', 'awardStatus', 'hiddenDomainId']) {
                controller[`${name}Target`] = controller.element.querySelector(`[data-awards-rec-add-target="${name}"]`);
                controller[`has${name[0].toUpperCase()}${name.slice(1)}Target`] = true;
            }
            awardEl = controller.awardTarget;
            awardEl.showResults = jest.fn();
            awardEl.focus = jest.fn();
            controller.allAwardsUrlValue = '/awards/awards/all-awards-for-search';
            controller.hasAllAwardsUrlValue = true;
            jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});
        });

        const load = async (list = awards) => {
            global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ awards: list }) });
            controller.connect();
            await controller.allAwardsRequest;
        };
        const chips = () => Array.from(controller.typeChipsTarget.querySelectorAll('button'));
        const choose = award => {
            awardEl.value = String(award.id);
            controller.onAwardChange(new Event('change'));
        };

        test('loads the award list once and offers grouped options, Kingdom first', async () => {
            await load();
            await controller.loadAllAwards();

            expect(global.fetch).toHaveBeenCalledTimes(1);
            expect(global.fetch).toHaveBeenCalledWith('/awards/awards/all-awards-for-search', expect.any(Object));
            expect(awardEl.disabled).toBe(false);
            expect(awardEl.options.map(option => [option.group, option.text, option.secondary])).toEqual([
                ['Kingdom · Arts & Sciences', 'Award of the Sable Thistle', 'Armigerous'],
                ['Kingdom · Chivalric', 'Award of the Sable Talon', 'Armigerous'],
                ['Principality · Principality of the Mists', 'Award of the Coronet', 'Non-Armigerous'],
                ['Barony of the Steppes', 'Acorn of the Steppes', 'Non-Armigerous'],
            ]);
            expect(awardEl.options[3].search).toBe('Barony of the Steppes Baronial');
            expect(awardEl.dataset.acListOnEmptyValue).toBe('false');
        });

        test('shows one chip per type with counts, Kingdom-wide types first', async () => {
            await load();

            expect(controller.browseTarget.hidden).toBe(false);
            expect(chips().map(chip => chip.textContent)).toEqual([
                'Arts & Sciences 1 award', 'Chivalric 1 award', 'Baronial 1 award', 'Principality 1 award',
            ]);
            expect(chips().every(chip => !chip.hasAttribute('aria-label'))).toBe(true);
            expect(chips().every(chip => chip.type === 'button' && chip.getAttribute('aria-pressed') === 'false')).toBe(true);
        });

        test('a type chip filters the combobox and opens it; pressing it again turns it off', async () => {
            await load();
            const baronial = chips().find(chip => chip.dataset.domainId === '3');

            controller.toggleType({ currentTarget: baronial });
            expect(baronial.getAttribute('aria-pressed')).toBe('true');
            expect(awardEl.options.map(option => option.value)).toEqual([145]);
            expect(awardEl.dataset.acListOnEmptyValue).toBe('true');
            expect(awardEl.dataset.acEmptyMessageValue).toContain('turn off the Baronial type');
            expect(awardEl.focus).toHaveBeenCalled();
            expect(awardEl.showResults).toHaveBeenCalled();

            controller.toggleType({ currentTarget: baronial });
            expect(baronial.getAttribute('aria-pressed')).toBe('false');
            expect(awardEl.options).toHaveLength(4);
            expect(awardEl.dataset.acListOnEmptyValue).toBe('false');
        });

        test('choosing an award shows its detail card, sets the domain, and offers specialties', async () => {
            jest.useFakeTimers();
            try {
                await load();
                choose(sableThistle);
                jest.advanceTimersByTime(150);

                expect(controller.hiddenDomainIdTarget.value).toBe('1');
                expect(controller.browseTarget.hidden).toBe(true);
                expect(controller.awardDetailTarget.hidden).toBe(false);
                expect(Array.from(controller.awardBadgesTarget.children).map(badge => badge.textContent))
                    .toEqual(['Arts & Sciences', 'Armigerous']);
                expect(controller.awardDescriptionTarget.textContent).toBe('For the <b>arts</b>.');
                expect(controller.awardDescriptionTarget.querySelector('b')).toBeNull();
                expect(controller.awardHelpTarget.textContent).toContain('use Clear');
                expect(controller.specialtyTarget.hidden).toBe(false);
                expect(controller.specialtyTarget.options.map(option => option.value)).toEqual(['Calligraphy', 'Illumination']);
                expect(controller.updateGatherings).toHaveBeenCalledWith('6');
                expect(controller.awardStatusTarget.textContent).toBe('Award of the Sable Thistle chosen. Choose a specialty next.');
            } finally {
                jest.useRealTimers();
            }
        });

        test('a local award shows its branch badge and a placeholder for a missing description', async () => {
            await load();
            choose(coronet);

            expect(Array.from(controller.awardBadgesTarget.children).map(badge => badge.textContent))
                .toEqual(['Principality', 'Non-Armigerous', 'Principality of the Mists']);
            expect(controller.awardDescriptionTarget.textContent).toBe('This award has no description yet.');
            expect(controller.specialtyTarget.hidden).toBe(true);
        });

        test('clearing the award hides the card, clears the domain, and brings the chips back', async () => {
            await load();
            choose(acorn);
            awardEl.value = '';
            controller.onAwardChange(new Event('change'));

            expect(controller.awardDetailTarget.hidden).toBe(true);
            expect(controller.hiddenDomainIdTarget.value).toBe('');
            expect(controller.browseTarget.hidden).toBe(false);
            expect(controller.awardHelpTarget.textContent).toBe('Search by name, or pick a type to browse.');
            expect(controller.specialtyTarget.hidden).toBe(true);
        });

        test('if the list fails to load, the field stays disabled and Try again reloads it', async () => {
            jest.spyOn(console, 'error').mockImplementation(() => {});
            global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 500 });
            controller.connect();
            await controller.allAwardsRequest;

            expect(awardEl.disabled).toBe(true);
            expect(controller.awardLoadErrorTarget.hidden).toBe(false);
            expect(controller.browseTarget.hidden).toBe(true);

            global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ awards }) });
            await controller.retryAwardList();

            expect(controller.awardLoadErrorTarget.hidden).toBe(true);
            expect(awardEl.disabled).toBe(false);
            expect(awardEl.options).toHaveLength(4);
            expect(awardEl.focus).toHaveBeenCalled();
        });

        test('clicking Try again twice while it loads sends one request', async () => {
            jest.spyOn(console, 'error').mockImplementation(() => {});
            global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 500 });
            controller.connect();
            await controller.allAwardsRequest;

            let respond;
            global.fetch = jest.fn(() => new Promise(resolve => { respond = resolve; }));
            const first = controller.retryAwardList();
            const second = controller.retryAwardList();
            expect(global.fetch).toHaveBeenCalledTimes(1);

            respond({ ok: true, json: async () => ({ awards }) });
            await Promise.all([first, second]);
            expect(awardEl.disabled).toBe(false);
            expect(controller.awardLoadErrorTarget.hidden).toBe(true);
        });

        test('an older request that fails after a newer one loads leaves the picker usable', async () => {
            jest.spyOn(console, 'error').mockImplementation(() => {});
            let failOld;
            global.fetch = jest.fn(() => new Promise((resolve, reject) => { failOld = reject; }));
            controller.connect();
            const oldRequest = controller.allAwardsRequest;

            controller.allAwardsRequest = null;
            global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ awards }) });
            await controller.loadAllAwards();

            failOld(new Error('network'));
            await oldRequest;
            expect(awardEl.disabled).toBe(false);
            expect(awardEl.options).toHaveLength(4);
            expect(controller.awardLoadErrorTarget.hidden).toBe(true);
        });

        test('disconnect aborts a pending award request without showing an error', async () => {
            jest.spyOn(console, 'error').mockImplementation(() => {});
            let fail;
            global.fetch = jest.fn(() => new Promise((resolve, reject) => { fail = reject; }));
            controller.connect();
            const request = controller.allAwardsRequest;
            const { signal } = global.fetch.mock.calls[0][1];

            controller.disconnect();
            expect(signal.aborted).toBe(true);

            console.error.mockClear();
            fail(new DOMException('Aborted', 'AbortError'));
            await request;
            expect(controller.awardLoadErrorTarget.hidden).not.toBe(false);
            expect(console.error).not.toHaveBeenCalled();
        });

        test('the Award field is filled if it connects after the list loads', async () => {
            await load();
            awardEl.options = [];
            awardEl.disabled = true;
            controller.acConnected({ detail: { awardsRecAddTarget: 'award' } });

            expect(awardEl.disabled).toBe(false);
            expect(awardEl.options).toHaveLength(4);
        });

        test('disconnect cancels a pending announcement', async () => {
            jest.useFakeTimers();
            try {
                await load();
                choose(acorn);
                controller.disconnect();
                jest.advanceTimersByTime(200);
                expect(controller.awardStatusTarget.textContent).toBe('');
            } finally {
                jest.useRealTimers();
            }
        });
    });
});
