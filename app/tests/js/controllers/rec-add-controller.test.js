// Controller registers on window.Controllers (no default export)
import '../../../plugins/Awards/Assets/js/controllers/rec-add-controller.js';
const RecAddController = window.Controllers['awards-rec-add'];

describe('AwardsRecommendationAddForm', () => {
    let controller;

    beforeEach(() => {
        document.body.innerHTML = `
            <form data-controller="awards-rec-add"
                  data-awards-rec-add-public-profile-url-value="/members/public-profile"
                  data-awards-rec-add-award-list-url-value="/awards/list"
                  data-awards-rec-add-gatherings-url-value="/awards/gatherings">
                <div data-awards-rec-add-target="scaMember">
                    <input type="hidden" data-ac-target="hidden" value="">
                    <input type="hidden" data-ac-target="hiddenText" value="">
                </div>
                <input type="checkbox" data-awards-rec-add-target="notFound">
                <input type="hidden" data-awards-rec-add-target="branch" value="">
                <div data-awards-rec-add-target="externalLinks"></div>
                <div data-awards-rec-add-target="awardDescriptions"></div>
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
        controller.awardDescriptionsTarget = document.querySelector('[data-awards-rec-add-target="awardDescriptions"]');
        controller.awardTarget = document.querySelector('[data-awards-rec-add-target="award"]');
        controller.reasonTarget = document.querySelector('[data-awards-rec-add-target="reason"]');
        controller.gatheringsTarget = document.querySelector('[data-awards-rec-add-target="gatherings"]');
        controller.specialtyTarget = document.querySelector('[data-awards-rec-add-target="specialty"]');

        // Wire up values
        controller.publicProfileUrlValue = '/members/public-profile';
        controller.awardListUrlValue = '/awards/list';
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

    test.each([undefined, null, '', '   ', 'Useful guidance'])('award description %p renders without missing-value artifacts', async description => {
        global.fetch = jest.fn().mockResolvedValue({ json: async () => [{
            id: 1, name: 'An <Award>', description, specialties: [],
        }] });
        controller.populateAwardDescriptions({ target: { value: '5' } });
        await new Promise(resolve => setTimeout(resolve, 0));
        const panel = controller.awardDescriptionsTarget.querySelector('[role="tabpanel"]');
        expect(panel.textContent).toBe(description?.trim() ? 'An <Award>: Useful guidance' : 'An <Award>');
        expect(panel.querySelector('award')).toBeNull();
        const button = controller.awardDescriptionsTarget.querySelector('[role="tab"]');
        expect(button.textContent).toBe('An <Award>');
        expect(panel.getAttribute('aria-labelledby')).toBe(button.id);
    });

    test('description markup is displayed as text', async () => {
        global.fetch = jest.fn().mockResolvedValue({ json: async () => [{
            id: 1, name: 'Award', description: '<img src=x onerror=alert(1)>', specialties: [],
        }] });
        controller.populateAwardDescriptions({ target: { value: '5' } });
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(controller.awardDescriptionsTarget.querySelector('img')).toBeNull();
        expect(controller.awardDescriptionsTarget.textContent).toContain('<img src=x onerror=alert(1)>');
    });

    // --- Instantiation ---

    test('instantiates with correct static targets', () => {
        expect(RecAddController.targets).toEqual(
            expect.arrayContaining([
                'scaMember', 'notFound', 'branch', 'externalLinks',
                'awardDescriptions', 'award', 'reason', 'gatherings', 'specialty',
                'searchInput', 'domainFilter', 'hiddenDomainId', 'searchStatus',
            ])
        );
    });

    test('instantiates with correct static values', () => {
        expect(RecAddController.values).toHaveProperty('publicProfileUrl', String);
        expect(RecAddController.values).toHaveProperty('awardListUrl', String);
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

    // --- setAward ---

    test('setAward sets award value and calls populateSpecialties', () => {
        const specSpy = jest.spyOn(controller, 'populateSpecialties').mockImplementation(() => {});
        jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});
        controller.awardTarget.options = [{ value: '5', text: 'Award', data: { specialties: [] } }];

        controller.setAward({ target: { dataset: { awardId: '5' } } });

        expect(controller.awardTarget.value).toBe('5');
        expect(specSpy).toHaveBeenCalled();
    });

    test('setAward calls updateGatherings', () => {
        jest.spyOn(controller, 'populateSpecialties').mockImplementation(() => {});
        const gathSpy = jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});
        controller.awardTarget.options = [{ value: '7', text: 'Award', data: { specialties: [] } }];

        controller.setAward({ target: { dataset: { awardId: '7' } } });
        expect(gathSpy).toHaveBeenCalledWith('7');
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

    // --- populateAwardDescriptions ---

    test('populateAwardDescriptions builds tabbed interface', async () => {
        global.fetch = jest.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve([
                { id: 1, name: 'Award A', description: 'Desc A', specialties: [] },
                { id: 2, name: 'Award B', description: 'Desc B', specialties: ['Sword'] },
            ])
        }));

        controller.populateAwardDescriptions({ target: { value: 'combat' } });
        await new Promise(r => setTimeout(r, 0));

        expect(global.fetch).toHaveBeenCalledWith('/awards/list/combat', expect.any(Object));
        const tabs = controller.awardDescriptionsTarget.querySelectorAll('button.nav-link');
        expect(tabs.length).toBe(2);
        expect(tabs[0].classList.contains('active')).toBe(true);
        expect(controller.awardTarget.disabled).toBe(false);
    });

    test('populateAwardDescriptions disables when empty', async () => {
        global.fetch = jest.fn(() => Promise.resolve({
            ok: true,
            json: () => Promise.resolve([])
        }));

        controller.populateAwardDescriptions({ target: { value: 'empty' } });
        await new Promise(r => setTimeout(r, 0));

        expect(controller.awardTarget.disabled).toBe(true);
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

    test('acConnected initializes award target', () => {
        controller.acConnected({ detail: { awardsRecAddTarget: 'award' } });
        expect(controller.awardTarget.disabled).toBe(true);
        expect(controller.awardTarget.value).toBe('Search for an award above');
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

    // --- award name search ---

    describe('award search', () => {
        const laurel = {
            id: 9,
            name: 'Order of the Laurel',
            description: 'Excellence in the <b>arts</b>.',
            specialties: ['Calligraphy', 'Illumination'],
            domain_id: 4,
            domain_name: 'Peerage',
        };
        const arms = { id: 10, name: 'Award of Arms', description: '', specialties: null, domain_id: 5, domain_name: 'Armigerous' };

        beforeEach(() => {
            controller.element.insertAdjacentHTML('afterbegin', `
                <select data-awards-rec-add-target="domainFilter">
                    <option value="">All Domains</option><option value="4">Peerage</option><option value="5">Armigerous</option>
                </select>
                <input type="text" data-awards-rec-add-target="searchInput">
                <div data-awards-rec-add-target="searchStatus"></div>
            `);
            controller.searchInputTarget = controller.element.querySelector('[data-awards-rec-add-target="searchInput"]');
            controller.domainFilterTarget = controller.element.querySelector('[data-awards-rec-add-target="domainFilter"]');
            controller.searchStatusTarget = controller.element.querySelector('[data-awards-rec-add-target="searchStatus"]');
            controller.hasSearchInputTarget = true;
            controller.hasDomainFilterTarget = true;
            controller.hasSearchStatusTarget = true;
            controller.allAwardsUrlValue = '/awards/awards/all-awards-for-search';
            controller.allAwards = [arms, laurel];
            controller.allAwardsFailed = false;
            jest.spyOn(controller, 'updateGatherings').mockImplementation(() => {});
        });

        const tabs = () => Array.from(controller.awardDescriptionsTarget.querySelectorAll('[role="tab"]'));
        const search = (text, domain = '') => {
            controller.searchInputTarget.value = text;
            controller.domainFilterTarget.value = domain;
            controller.applyAwardFilters({ announce: true });
        };

        test('with no filter, the Award dropdown lists every award and no result tabs appear', () => {
            controller.applyAwardFilters();

            expect(controller.awardTarget.options.map(option => option.value)).toEqual([10, 9]);
            expect(controller.awardTarget.disabled).toBe(false);
            expect(tabs()).toHaveLength(0);
            expect(controller.awardDescriptionsTarget.textContent).toContain('Choose a domain or type part of an award name');
        });

        test('matching awards appear as accessible tabs with none selected', () => {
            search('laur');

            expect(tabs()).toHaveLength(1);
            const [tab] = tabs();
            expect(tab.type).toBe('button');
            expect(tab.getAttribute('aria-selected')).toBe('false');
            expect(tab.classList.contains('active')).toBe(false);
            const pane = document.getElementById(tab.getAttribute('aria-controls'));
            expect(pane.getAttribute('aria-labelledby')).toBe(tab.id);
            expect(pane.classList.contains('active')).toBe(false);
            expect(controller.awardTarget.options.map(option => option.value)).toEqual([9]);
            expect(controller.searchStatusTarget.textContent).toBe('1 award matches.');
        });

        test('search words can match the domain name, and the domain filter narrows results', () => {
            search('peerage');
            expect(tabs().map(tab => tab.textContent)).toEqual(['Order of the Laurel']);

            search('', '5');
            expect(tabs().map(tab => tab.textContent)).toEqual(['Award of Arms']);
            expect(controller.searchStatusTarget.textContent).toBe('1 award matches.');
        });

        test('descriptions render as text, with a placeholder when missing', () => {
            search('o');

            const panes = controller.awardDescriptionsTarget.querySelectorAll('[role="tabpanel"] p');
            expect(panes[0].querySelector('em').textContent).toBe('No description available.');
            expect(panes[1].textContent).toBe('Excellence in the <b>arts</b>.');
            expect(panes[1].querySelector('b')).toBeNull();
        });

        test('selecting a result sets the award, offers its specialties, and leaves the filters alone', () => {
            const hidden = document.createElement('input');
            controller.hiddenDomainIdTarget = hidden;
            controller.hasHiddenDomainIdTarget = true;
            search('laur');

            controller.selectAwardFromSearch({ preventDefault() {}, target: tabs()[0] });

            expect(controller.awardTarget.value).toBe('9');
            expect(hidden.value).toBe('4');
            expect(controller.domainFilterTarget.value).toBe('');
            expect(controller.specialtyTarget.options.map(option => option.value)).toEqual(['Calligraphy', 'Illumination']);
            expect(controller.specialtyTarget.hidden).toBe(false);
            expect(controller.updateGatherings).toHaveBeenCalledTimes(1);
            expect(controller.searchStatusTarget.textContent).toBe('Order of the Laurel selected.');
        });

        test('showing a result tab by click or arrow key selects that award', () => {
            search('o');
            expect(tabs()[0].tabIndex).toBe(0);

            tabs()[1].dispatchEvent(new Event('shown.bs.tab', { bubbles: true }));

            expect(controller.awardTarget.value).toBe('9');
            expect(tabs()[0].tabIndex).toBe(-1);
        });

        test('result tabs get Bootstrap Tab instances for arrow-key navigation', () => {
            const getOrCreateInstance = jest.fn();
            window.bootstrap = { Tab: { getOrCreateInstance } };
            try {
                search('o');
                expect(getOrCreateInstance).toHaveBeenCalledTimes(2);
            } finally {
                delete window.bootstrap;
            }
        });

        test('a selection stays while it still matches and clears when filtered out', () => {
            search('laur');
            controller.selectAwardFromSearch({ preventDefault() {}, target: tabs()[0] });

            search('order');
            expect(controller.awardTarget.value).toBe('9');
            expect(tabs()[0].getAttribute('aria-selected')).toBe('true');
            expect(document.getElementById('award_9').classList.contains('active')).toBe(true);

            search('arms');
            expect(controller.awardTarget.value).toBe('');
            expect(controller.specialtyTarget.hidden).toBe(true);
            expect(controller.specialtyTarget.disabled).toBe(true);
        });

        test('no matches shows a message, disables the Award dropdown, and announces it', () => {
            search('zzz');

            expect(controller.awardDescriptionsTarget.textContent).toBe('No awards match your search.');
            expect(controller.awardTarget.disabled).toBe(true);
            expect(controller.searchStatusTarget.textContent).toBe('No awards match your search.');
        });

        test('typing filters after a short pause', () => {
            jest.useFakeTimers();
            try {
                controller.searchInputTarget.value = 'laur';
                controller.onSearchInput();
                expect(tabs()).toHaveLength(0);
                jest.advanceTimersByTime(200);
                expect(tabs()).toHaveLength(1);
            } finally {
                jest.useRealTimers();
            }
        });

        test('Enter in the search box does not submit the form', () => {
            const event = { preventDefault: jest.fn() };
            controller.preventSubmit(event);
            expect(event.preventDefault).toHaveBeenCalled();
        });

        test('clearing resets both filters and returns focus to the search box', () => {
            search('laur', '4');

            controller.clearSearch({ preventDefault() {} });

            expect(controller.searchInputTarget.value).toBe('');
            expect(controller.domainFilterTarget.value).toBe('');
            expect(document.activeElement).toBe(controller.searchInputTarget);
            expect(tabs()).toHaveLength(0);
            expect(controller.searchStatusTarget.textContent).toBe('Search cleared.');
        });

        test('the award list is fetched once and applied when it arrives', async () => {
            controller.allAwards = null;
            controller.allAwardsRequest = null;
            global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ awards: [laurel] }) });

            controller.loadAllAwards();
            await controller.loadAllAwards();

            expect(global.fetch).toHaveBeenCalledTimes(1);
            expect(controller.awardTarget.options.map(option => option.value)).toEqual([9]);
        });

        test('if the award list fails, a chosen domain loads through the per-domain endpoint', async () => {
            jest.spyOn(console, 'error').mockImplementation(() => {});
            const perDomain = jest.spyOn(controller, 'populateAwardDescriptions').mockImplementation(() => {});
            controller.allAwards = null;
            controller.allAwardsRequest = null;
            global.fetch = jest.fn().mockResolvedValue({ ok: false, status: 500 });

            await controller.loadAllAwards();
            expect(controller.awardDescriptionsTarget.textContent).toContain('Award search is unavailable right now');

            controller.domainFilterTarget.value = '4';
            controller.onDomainFilterChange();
            expect(perDomain).toHaveBeenCalledWith({ target: { value: '4' } });
        });

        test('the Award dropdown is filled if it connects after the list loads', () => {
            controller.acConnected({ detail: { awardsRecAddTarget: 'award' } });

            expect(controller.awardTarget.disabled).toBe(false);
            expect(controller.awardTarget.options).toHaveLength(2);
        });

        test('disconnect cancels a pending search', () => {
            jest.useFakeTimers();
            try {
                const apply = jest.spyOn(controller, 'applyAwardFilters');
                controller.onSearchInput();
                controller.disconnect();
                jest.advanceTimersByTime(200);
                expect(apply).not.toHaveBeenCalled();
            } finally {
                jest.useRealTimers();
            }
        });
    });
});
