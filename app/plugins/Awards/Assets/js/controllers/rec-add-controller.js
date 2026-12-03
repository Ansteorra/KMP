import { Controller } from "@hotwired/stimulus";

/**
 * Awards Recommendation Add Form Controller
 *
 * Handles new recommendation submission with member validation, award search by
 * domain and name, tabbed award descriptions, and dynamic specialty population.
 * Falls back to per-domain award loading when the full award list is unavailable.
 *
 * Targets: scaMember, notFound, branch, externalLinks, awardDescriptions, award,
 *          reason, gatherings, specialty, searchInput, domainFilter, hiddenDomainId,
 *          searchStatus
 * Values: publicProfileUrl (String), awardListUrl (String), gatheringsUrl (String),
 *         allAwardsUrl (String)
 */
class AwardsRecommendationAddForm extends Controller {
    static targets = [
        "scaMember",
        "notFound",
        "branch",
        "externalLinks",
        "awardDescriptions",
        "award",
        "reason",
        "gatherings",
        "specialty",
        "searchInput",
        "domainFilter",
        "hiddenDomainId",
        "searchStatus",
    ];
    static values = {
        publicProfileUrl: String,
        awardListUrl: String,
        gatheringsUrl: String,
        allAwardsUrl: String,
    };

    /** Enable disabled fields before form submission. */
    submit(event) {
        this.notFoundTarget.disabled = false;
        this.scaMemberTarget.disabled = false;
        this.specialtyTarget.disabled = false;
    }

    /** Filter awards shortly after the search text changes. */
    onSearchInput() {
        clearTimeout(this.searchDebounceTimer);
        this.searchDebounceTimer = setTimeout(() => {
            this.searchDebounceTimer = null;
            this.applyAwardFilters({ announce: true });
        }, 200);
    }

    /** Keep Enter in the search box from submitting the recommendation. */
    preventSubmit(event) {
        event.preventDefault();
    }

    /** Clear the search text and domain filter. */
    clearSearch(event) {
        event.preventDefault();
        clearTimeout(this.searchDebounceTimer);
        this.searchInputTarget.value = '';
        if (this.hasDomainFilterTarget) {
            this.domainFilterTarget.value = '';
        }
        this.applyAwardFilters({ announce: true });
        this.searchInputTarget.focus();
    }

    /** Filter awards when the domain changes. */
    onDomainFilterChange() {
        this.applyAwardFilters({ announce: true });
    }

    /**
     * Apply the domain filter and search text to the award list, the result tabs,
     * and the Award dropdown. Results appear only once a filter is set.
     */
    applyAwardFilters({ announce = false } = {}) {
        if (this.allAwardsFailed) {
            this.showDomainFallback();
            return;
        }
        if (!this.allAwards) {
            return;
        }

        const searchTerm = this.hasSearchInputTarget ? this.searchInputTarget.value.trim().toLowerCase() : '';
        const domainId = this.hasDomainFilterTarget ? this.domainFilterTarget.value : '';
        const matches = this.allAwards.filter(award =>
            (!domainId || String(award.domain_id) === domainId)
            && (!searchTerm || this.awardMatchesSearch(award, searchTerm))
        );

        this.setAwardOptions(matches);

        if (!searchTerm && !domainId) {
            this.showSearchMessage('Choose a domain or type part of an award name to see matching awards.');
            if (announce) {
                this.announceToScreenReader('Search cleared.');
            }
            return;
        }

        this.renderSearchResults(matches);
        if (announce) {
            this.announceToScreenReader(matches.length === 0
                ? 'No awards match your search.'
                : `${matches.length} ${matches.length === 1 ? 'award matches' : 'awards match'}.`);
        }
    }

    /** Match when every search word appears in the award or domain name. */
    awardMatchesSearch(award, searchTerm) {
        const haystack = `${award.name} ${award.domain_name}`.toLowerCase();
        return searchTerm.split(/\s+/).filter(Boolean).every(word => haystack.includes(word));
    }

    /** Load every selectable award once per page for client-side filtering. */
    loadAllAwards() {
        if (this.allAwardsRequest) {
            return this.allAwardsRequest;
        }
        this.allAwardsRequest = fetch(this.allAwardsUrlValue, this.optionsForFetch())
            .then(response => {
                if (!response.ok) {
                    throw new Error(`Award list request failed with status ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                if (!Array.isArray(data?.awards)) {
                    throw new Error('Award list response did not include awards');
                }
                this.allAwards = data.awards;
                this.applyAwardFilters();
            })
            .catch(error => {
                console.error('Error loading awards for search:', error);
                this.allAwardsFailed = true;
                this.applyAwardFilters();
            });
        return this.allAwardsRequest;
    }

    /** Without the full list, fall back to loading the chosen domain's awards. */
    showDomainFallback() {
        const domainId = this.hasDomainFilterTarget ? this.domainFilterTarget.value : '';
        if (domainId) {
            this.populateAwardDescriptions({ target: { value: domainId } });
            return;
        }
        this.showSearchMessage('Award search is unavailable right now. Choose a domain to list its awards.', 'alert alert-warning');
    }

    /** Offer the matching awards in the Award dropdown, keeping a selection that still matches. */
    setAwardOptions(awards) {
        const selectedId = String(this.awardTarget.value ?? '');
        const stillMatches = awards.some(award => String(award.id) === selectedId);

        this.awardTarget.options = awards.map(award => ({ value: award.id, text: award.name, data: award }));
        if (stillMatches) {
            this.awardTarget.value = selectedId;
        } else {
            this.awardTarget.value = '';
            this.resetSpecialty();
        }
        this.awardTarget.disabled = awards.length === 0;
    }

    /** Hide the specialty field until an award with specialties is chosen. */
    resetSpecialty() {
        this.specialtyTarget.options = [];
        this.specialtyTarget.value = '';
        this.specialtyTarget.disabled = true;
        this.specialtyTarget.hidden = true;
    }

    /** Replace the result area with a single message. */
    showSearchMessage(message, className = 'form-text mb-0') {
        const note = document.createElement('p');
        note.className = className;
        note.textContent = message;
        this.awardDescriptionsTarget.replaceChildren(note);
    }

    /** Show matching awards as tabs; a description appears once an award is chosen. */
    renderSearchResults(awards) {
        if (awards.length === 0) {
            this.showSearchMessage('No awards match your search.', 'alert alert-info mb-0');
            return;
        }

        const selectedId = String(this.awardTarget.value ?? '');
        const tabList = document.createElement('ul');
        tabList.className = 'nav nav-pills';
        tabList.setAttribute('role', 'tablist');
        tabList.setAttribute('aria-label', 'Matching awards');
        const tabContent = document.createElement('div');
        tabContent.className = 'tab-content';

        awards.forEach(award => {
            const isSelected = String(award.id) === selectedId;
            const paneId = `award_${award.id}`;

            const item = document.createElement('li');
            item.className = 'nav-item';
            item.setAttribute('role', 'presentation');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = isSelected ? 'nav-link active' : 'nav-link';
            button.id = `${paneId}_btn`;
            button.textContent = award.name;
            button.dataset.bsToggle = 'tab';
            button.dataset.bsTarget = `#${paneId}`;
            button.dataset.awardId = award.id;
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-controls', paneId);
            button.setAttribute('aria-selected', String(isSelected));
            item.appendChild(button);
            tabList.appendChild(item);

            const pane = document.createElement('div');
            pane.className = isSelected
                ? 'tab-pane fade show active border border-light-subtle p-2'
                : 'tab-pane fade border border-light-subtle p-2';
            pane.id = paneId;
            pane.setAttribute('role', 'tabpanel');
            pane.setAttribute('aria-labelledby', button.id);

            const description = document.createElement('p');
            description.className = 'mb-0';
            const descriptionText = typeof award.description === 'string' ? award.description.trim() : '';
            if (descriptionText) {
                description.textContent = descriptionText;
            } else {
                const empty = document.createElement('em');
                empty.textContent = 'No description available.';
                description.appendChild(empty);
            }
            const domain = document.createElement('small');
            domain.className = 'text-muted d-block mt-2';
            domain.textContent = `Domain: ${award.domain_name}`;
            pane.append(description, domain);
            tabContent.appendChild(pane);
        });

        this.awardDescriptionsTarget.replaceChildren(tabList, tabContent);
        this.enableResultTabs(tabList);
    }

    /**
     * Wire Bootstrap tabs so clicks and arrow keys both select the shown award, and keep
     * one tab reachable with the Tab key before any award is chosen.
     */
    enableResultTabs(tabList) {
        const tabs = Array.from(tabList.querySelectorAll('[role="tab"]'));
        tabList.addEventListener('shown.bs.tab', event => {
            tabs.forEach(tab => {
                if (tab !== event.target) {
                    tab.tabIndex = -1;
                }
            });
            this.selectAwardFromSearch(event);
        });
        const Tab = window.bootstrap?.Tab;
        if (Tab) {
            tabs.forEach(tab => Tab.getOrCreateInstance(tab));
        }
        if (!tabs.some(tab => tab.classList.contains('active'))) {
            tabs[0].tabIndex = 0;
        }
    }

    /** Select the shown search result as the recommended award. */
    selectAwardFromSearch(event) {
        event.preventDefault();
        const button = event.target.closest('[data-award-id]');
        const award = this.allAwards?.find(candidate => String(candidate.id) === button?.dataset.awardId);
        if (!award) {
            return;
        }

        this.awardTarget.value = award.id;
        this.awardTarget.disabled = false;
        if (this.hasHiddenDomainIdTarget) {
            this.hiddenDomainIdTarget.value = award.domain_id;
        }
        this.populateSpecialties(event);
        this.announceToScreenReader(`${award.name} selected.`);
    }

    /** Announce a short status message to screen readers. */
    announceToScreenReader(message) {
        if (this.hasSearchStatusTarget) {
            this.searchStatusTarget.textContent = message;
        }
    }

    /** Reset form state and start loading awards for search. */
    connect() {
        this.allAwards = null;
        this.allAwardsFailed = false;
        this.allAwardsRequest = null;
        this.searchDebounceTimer = null;

        if (this.hasSearchInputTarget) {
            this.loadAllAwards();
        }

        this.notFoundTarget.checked = false;
        this.notFoundTarget.disabled = true;
        this.reasonTarget.value = "";
        if (this.hasGatheringsTarget) {
            this.gatheringsTarget.querySelectorAll('input[type="checkbox"]').forEach(checkbox => {
                checkbox.checked = false;
                checkbox.disabled = true;
            });
        }
    }

    /** Stop a pending search when the form is removed. */
    disconnect() {
        clearTimeout(this.searchDebounceTimer);
        this.searchDebounceTimer = null;
    }

    /** Handle award tab selection, populate specialties, and update gatherings. */
    setAward(event) {
        let awardId = event.target.dataset.awardId;
        this.awardTarget.value = awardId;
        this.populateSpecialties(event);
        this.updateGatherings(awardId);
    }

    /** Fetch gatherings filtered by award and update checkboxes. */
    updateGatherings(awardId) {
        if (!awardId || !this.hasGatheringsTarget) {
            return;
        }

        // Get member_id if available
        let memberId = this.hasScaMemberTarget ? this.getAutocompleteValue(this.scaMemberTarget) : '';

        // Build URL with query params
        let url = this.gatheringsUrlValue + '/' + awardId;
        if (memberId) {
            url += '?member_id=' + memberId;
        }

        fetch(url, this.optionsForFetch())
            .then(response => response.json())
            .then(data => {
                if (data.gatherings) {
                    // Get the container and find the fieldset/form-group within
                    const container = this.gatheringsTarget;

                    // Find and preserve the label
                    const label = container.querySelector('label.form-label, legend');
                    const labelText = label ? label.textContent : 'Gatherings/Events They May Attend:';

                    // Clear existing content
                    container.innerHTML = '';

                    // Rebuild with new checkboxes
                    if (data.gatherings.length > 0) {
                        // Add the label back
                        const newLabel = document.createElement('label');
                        newLabel.className = 'form-label';
                        newLabel.textContent = labelText;
                        container.appendChild(newLabel);

                        // Add hidden input for empty submission
                        const hiddenInput = document.createElement('input');
                        hiddenInput.type = 'hidden';
                        hiddenInput.name = 'gatherings[_ids]';
                        hiddenInput.value = '';
                        container.appendChild(hiddenInput);

                        // Add checkbox for each gathering
                        data.gatherings.forEach(gathering => {
                            const checkDiv = document.createElement('div');
                            checkDiv.className = 'form-check';

                            const checkbox = document.createElement('input');
                            checkbox.type = 'checkbox';
                            checkbox.className = 'form-check-input';
                            checkbox.name = 'gatherings[_ids][]';
                            checkbox.value = gathering.id;
                            checkbox.id = 'gatherings-ids-' + gathering.id;

                            const checkLabel = document.createElement('label');
                            checkLabel.className = 'form-check-label';
                            checkLabel.htmlFor = 'gatherings-ids-' + gathering.id;
                            checkLabel.textContent = gathering.display;

                            checkDiv.appendChild(checkbox);
                            checkDiv.appendChild(checkLabel);
                            container.appendChild(checkDiv);
                        });
                    } else {
                        // No gatherings available - show message
                        const newLabel = document.createElement('label');
                        newLabel.className = 'form-label';
                        newLabel.textContent = labelText;
                        container.appendChild(newLabel);

                        const noGatherings = document.createElement('p');
                        noGatherings.className = 'text-muted';
                        noGatherings.textContent = 'No gatherings available for this award.';
                        container.appendChild(noGatherings);
                    }
                }
            })
            .catch(error => {
                console.error('Error fetching gatherings:', error);
            });
    }

    /** Get standard fetch options with JSON headers. */
    optionsForFetch() {
        return {
            headers: {
                "X-Requested-With": "XMLHttpRequest",
                "Accept": "application/json"
            }
        }
    }

    /** Read the selected hidden value from an autocomplete wrapper target. */
    getAutocompleteValue(target) {
        const hiddenTarget = target?.querySelector?.('[data-ac-target="hidden"]');
        if (hiddenTarget) {
            return typeof hiddenTarget.value === "string" ? hiddenTarget.value.trim() : "";
        }

        if (typeof target?.value === "string") {
            return target.value.trim();
        }

        return "";
    }

    /** Fetch awards for domain and create tabbed selection interface. */
    populateAwardDescriptions(event) {
        let url = this.awardListUrlValue + "/" + event.target.value;
        fetch(url, this.optionsForFetch())
            .then(response => response.json())
            .then(data => {
                this.awardDescriptionsTarget.innerHTML = "";

                let tabButtons = document.createElement("ul");
                tabButtons.classList.add("nav", "nav-pills");
                tabButtons.setAttribute("role", "tablist");

                let tabContentArea = document.createElement("div");
                tabContentArea.classList.add("tab-content");
                tabContentArea.classList.add("border");
                tabContentArea.classList.add("border-light-subtle");
                tabContentArea.classList.add("p-2");

                tabContentArea.innerHTML = "";
                this.awardTarget.value = "";
                let active = "active";
                let show = "show";
                let selected = "true";
                let awardList = [];
                if (data.length > 0) {
                    data.forEach(function (award) {
                        //create list item
                        awardList.push({ value: award.id, text: award.name, data: award });
                        //create tab info
                        const tabButton = document.createElement("li");
                        tabButton.classList.add("nav-item");
                        tabButton.setAttribute("role", "presentation");
                        const button = document.createElement("button");
                        button.classList.add("nav-link");
                        if (active == "active") {
                            button.classList.add("active");
                        }
                        button.setAttribute("data-action", "click->awards-rec-add#setAward");
                        button.setAttribute("id", "award_" + award.id + "_btn");
                        button.setAttribute("data-bs-toggle", "tab");
                        button.setAttribute("data-bs-target", "#award_" + award.id);
                        button.setAttribute('data-award-id', award.id);
                        button.setAttribute("type", "button");
                        button.setAttribute("role", "tab");
                        button.setAttribute("aria-controls", "award_" + award.id);
                        button.setAttribute("aria-selected", selected);
                        button.textContent = award.name;
                        tabButton.appendChild(button);
                        const tabContent = document.createElement("div");
                        tabContent.classList.add("tab-pane");
                        tabContent.classList.add("fade");
                        if (show == "show") {
                            tabContent.classList.add("show");
                        }
                        if (active == "active") {
                            tabContent.classList.add("active");
                        }
                        tabContent.setAttribute("id", "award_" + award.id);
                        tabContent.setAttribute("role", "tabpanel");
                        tabContent.setAttribute("aria-labelledby", "award_" + award.id + "_btn");
                        const description = typeof award.description === "string" ? award.description.trim() : "";
                        tabContent.textContent = description ? `${award.name}: ${description}` : award.name;
                        active = "";
                        show = "";
                        selected = "false";
                        tabButtons.append(tabButton);
                        tabContentArea.append(tabContent);

                    });
                    this.awardDescriptionsTarget.appendChild(tabButtons);
                    this.awardDescriptionsTarget.appendChild(tabContentArea);
                    this.awardTarget.options = awardList;
                    this.awardTarget.disabled = false;
                } else {
                    this.awardTarget.options = [{ value: "No awards available", text: "No awards available" }];
                    this.awardTarget.value = "No awards available";
                    this.awardTarget.disabled = true;
                }
            });
    }
    /** Update specialty dropdown based on selected award's configuration. */
    populateSpecialties(event) {
        let awardId = this.awardTarget.value;
        let options = this.awardTarget.options;
        let award = this.awardTarget.options.find(award => award.value == awardId);
        let specialtyArray = [];

        // Defensive check: ensure award and award.data exist
        if (!award || !award.data) {
            this.specialtyTarget.options = [{ value: "No specialties available", text: "No specialties available" }];
            this.specialtyTarget.value = "No specialties available";
            this.specialtyTarget.disabled = true;
            this.specialtyTarget.hidden = true;
            this.updateGatherings(awardId);
            return;
        }

        if (award.data.specialties != null && award.data.specialties.length > 0) {
            award.data.specialties.forEach(function (specialty) {
                specialtyArray.push({ value: specialty, text: specialty });
            });
            this.specialtyTarget.options = specialtyArray;
            this.specialtyTarget.value = "";
            this.specialtyTarget.disabled = false;
            this.specialtyTarget.hidden = false;
        } else {
            this.specialtyTarget.options = [{ value: "No specialties available", text: "No specialties available" }];
            this.specialtyTarget.value = "No specialties available";
            this.specialtyTarget.disabled = true;
            this.specialtyTarget.hidden = true;
        }
        // Also update gatherings when award changes via autocomplete selection
        this.updateGatherings(awardId);
    }

    /** Handle member field change, load profile or show branch field if not found. */
    loadScaMemberInfo(event) {
        //reset member metadata area
        this.externalLinksTarget.innerHTML = "";
        // Priority: hidden autocomplete selection, selected event detail, then raw text input fallback.
        const memberPublicId = this.getAutocompleteValue(this.scaMemberTarget)
            || (event?.detail?.selected ? String(event.detail.value ?? "").trim() : "")
            || (event?.detail ? "" : (typeof event?.target?.value === "string" ? event.target.value.trim() : ""));

        if (memberPublicId && memberPublicId.length > 0) {
            this.notFoundTarget.checked = false;
            this.branchTarget.hidden = true;
            this.branchTarget.disabled = true;
            this.loadMember(memberPublicId);
        } else {
            this.notFoundTarget.checked = true;
            this.branchTarget.hidden = false;
            this.branchTarget.disabled = false;
            this.branchTarget.focus();
        }

    }

    /** Fetch and display member profile external links. */
    loadMember(memberPublicId) {
        let url = this.publicProfileUrlValue + "/" + memberPublicId;
        fetch(url, this.optionsForFetch())
            .then(response => response.json())
            .then(data => {
                this.externalLinksTarget.innerHTML = "";
                let keys = Object.keys(data.external_links);
                if (keys.length > 0) {
                    const LinksTitle = document.createElement("div");
                    LinksTitle.innerHTML = "<h5>Public Links</h5>";
                    LinksTitle.classList.add("col-12");
                    this.externalLinksTarget.appendChild(LinksTitle);
                    for (let key in data.external_links) {
                        let div = document.createElement("div");
                        div.classList.add("col-12");
                        let a = document.createElement("a");
                        a.href = data.external_links[key];
                        a.text = key;
                        a.target = "_blank";
                        div.appendChild(a);
                        this.externalLinksTarget.appendChild(div);
                    }
                } else {
                    const noLink = document.createElement("div");
                    noLink.innerHTML = "<h5>No links available</h5>";
                    noLink.classList.add("col-12");
                    this.externalLinksTarget.appendChild(noLink);
                }
            });
    }

    /** Initialize field state when autocomplete connects. */
    acConnected(event) {
        var target = event.detail["awardsRecAddTarget"];
        switch (target) {
            case "branch":
                this.branchTarget.disabled = true;
                this.branchTarget.hidden = true;
                this.branchTarget.value = "";
                break;
            case "award":
                if (this.allAwards) {
                    this.applyAwardFilters();
                    break;
                }
                this.awardTarget.disabled = true;
                this.awardTarget.value = "Search for an award above";
                break;
            case "scaMember":
                const hiddenTarget = this.scaMemberTarget?.querySelector?.('[data-ac-target="hidden"]');
                const hiddenTextTarget = this.scaMemberTarget?.querySelector?.('[data-ac-target="hiddenText"]');
                if (hiddenTarget) {
                    hiddenTarget.value = "";
                }
                if (hiddenTextTarget) {
                    hiddenTextTarget.value = "";
                }
                if (typeof this.scaMemberTarget.value === "string") {
                    this.scaMemberTarget.value = "";
                }
                break;
            case "specialty":
                this.specialtyTarget.value = "Select Award First";
                this.specialtyTarget.disabled = true;
                this.specialtyTarget.hidden = true;
                break;
            default:
                event.target.value = "";
                break;
        }
    }
}
// add to window.Controllers with a name of the controller
if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["awards-rec-add"] = AwardsRecommendationAddForm;
