import { Controller } from "@hotwired/stimulus";

/**
 * Awards Recommendation Add Form Controller
 *
 * Handles new recommendation submission with member validation, hierarchical award
 * selection via tabbed interface, and dynamic specialty population.
 * 
 * Enhanced with award name search using smart filtering across all domains.
 *
 * Targets: scaMember, notFound, branch, externalLinks, awardDescriptions, award,
 *          reason, gatherings, specialty, searchInput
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

    /** Handle award search input with debounce for real-time filtering. */
    onSearchInput(event) {
        const searchTerm = event.target.value.trim();

        // Clear existing debounce timer
        if (this.searchDebounceTimer) {
            clearTimeout(this.searchDebounceTimer);
        }

        // Set a new debounce timer (200ms delay for responsive feel)
        this.searchDebounceTimer = setTimeout(() => {
            this.updateAwardListBySearch(searchTerm);
            this.searchDebounceTimer = null;
        }, 200);
    }

    /** Clear search input and restore award list. */
    clearSearch(event) {
        event.preventDefault();
        this.searchInputTarget.value = '';
        this.domainFilterTarget.value = '';
        this.updateAwardListBySearch('');
    }

    /** Handle domain filter change. */
    onDomainFilterChange(event) {
        const searchTerm = this.searchInputTarget.value.trim();
        this.updateAwardListBySearch(searchTerm);
    }

    /** Update award list based on search term and domain filter. */
    updateAwardListBySearch(searchTerm) {
        if (!this.allAwards) {
            this.loadAllAwards();
            return;
        }

        let filtered = this.allAwards;

        // Filter by domain if selected
        const domainFilter = this.hasDomainFilterTarget ? this.domainFilterTarget.value : '';
        if (domainFilter) {
            filtered = filtered.filter(award => award.domain_id == domainFilter);
        }

        // If search term exists, filter by name and domain
        if (searchTerm) {
            const lowerSearch = searchTerm.toLowerCase();
            filtered = filtered.filter(award =>
                this.awardMatchesSearch(award, lowerSearch)
            );
        }

        // Format results for dropdown display
        const awardOptions = filtered.map(award => ({
            value: award.id,
            text: `${award.name} - ${award.domain_name}`,
            award: award
        }));

        this.updateAwardDropdown(awardOptions);
    }

    /** Smart filtering: match partial words, case-insensitive. */
    awardMatchesSearch(award, searchTerm) {
        const name = award.name.toLowerCase();
        const domain = award.domain_name.toLowerCase();

        // Split search into words for phrase matching
        const searchWords = searchTerm.split(/\s+/).filter(w => w.length > 0);

        // All search words must match somewhere in name or domain
        return searchWords.every(word =>
            name.includes(word) || domain.includes(word)
        );
    }

    /** Load all awards from backend and cache in sessionStorage. */
    loadAllAwards() {
        // v2 adds descriptions and specialties; drop v1 entries that lack them.
        const cacheKey = 'kmp_all_awards_cache_v2';
        sessionStorage.removeItem('kmp_all_awards_cache_v1');
        const cached = sessionStorage.getItem(cacheKey);

        if (cached) {
            try {
                this.allAwards = JSON.parse(cached);
                this.updateAwardListBySearch('');
                return;
            } catch (e) {
                console.error('Error parsing cached awards:', e);
                sessionStorage.removeItem(cacheKey);
            }
        }

        // Fetch from backend if not cached
        fetch(this.allAwardsUrlValue, this.optionsForFetch())
            .then(response => response.json())
            .then(data => {
                if (data.awards && Array.isArray(data.awards)) {
                    this.allAwards = data.awards;
                    sessionStorage.setItem(cacheKey, JSON.stringify(this.allAwards));
                    this.updateAwardListBySearch('');
                }
            })
            .catch(error => {
                console.error('Error loading all awards:', error);
                // Fallback: load awards by domain as before
                this.fallbackToAwardsByDomain();
            });
    }

    /** Fallback to domain-based award loading if search fails. */
    fallbackToAwardsByDomain() {
        const domainSelect = document.querySelector('[name="domain_id"]');
        if (domainSelect && domainSelect.value) {
            this.populateAwardDescriptions({ target: domainSelect });
        }
    }

    /** Update the award dropdown with formatted options. */
    updateAwardDropdown(awardOptions) {
        const container = this.awardDescriptionsTarget;
        container.innerHTML = '';

        if (awardOptions.length === 0) {
            const noResults = document.createElement('div');
            noResults.className = 'alert alert-info';
            noResults.textContent = 'No awards match your search.';
            container.appendChild(noResults);
            this.awardTarget.value = '';
            return;
        }

        // Create tab interface for search results
        const tabButtons = document.createElement('ul');
        tabButtons.classList.add('nav', 'nav-pills');
        tabButtons.setAttribute('role', 'tablist');

        const tabContent = document.createElement('div');
        tabContent.classList.add('tab-content', 'border', 'border-light-subtle', 'p-2');

        this.awardTarget.value = '';
        let isFirst = true;

        awardOptions.forEach(option => {
            const award = option.award;

            // Create tab button
            const tabItem = document.createElement('li');
            tabItem.classList.add('nav-item');
            tabItem.setAttribute('role', 'presentation');

            const button = document.createElement('button');
            button.classList.add('nav-link');
            if (isFirst) {
                button.classList.add('active');
            }
            button.setAttribute('data-action', 'click->awards-rec-add#selectAwardFromSearch');
            button.setAttribute('id', `award_${award.id}_btn`);
            button.setAttribute('data-bs-toggle', 'tab');
            button.setAttribute('data-bs-target', `#award_${award.id}`);
            button.setAttribute('data-award-id', award.id);
            button.setAttribute('data-domain-id', award.domain_id);
            button.setAttribute('data-award-data', JSON.stringify(award));
            button.textContent = award.name;

            tabItem.appendChild(button);
            tabButtons.appendChild(tabItem);

            // Create tab content panel
            const tabPane = document.createElement('div');
            tabPane.classList.add('tab-pane', 'fade');
            if (isFirst) {
                tabPane.classList.add('show', 'active');
            }
            tabPane.setAttribute('id', `award_${award.id}`);
            tabPane.setAttribute('role', 'tabpanel');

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

            const category = document.createElement('small');
            category.className = 'text-muted d-block mt-2';
            category.textContent = `Category: ${award.domain_name}`;

            tabPane.appendChild(description);
            tabPane.appendChild(category);
            tabContent.appendChild(tabPane);

            isFirst = false;
        });

        container.appendChild(tabButtons);
        container.appendChild(tabContent);
    }

    /** Handle award selection from search results. */
    selectAwardFromSearch(event) {
        event.preventDefault();
        const awardId = event.target.dataset.awardId;
        const domainId = event.target.dataset.domainId;
        const awardData = JSON.parse(event.target.dataset.awardData);

        // Set award value and populate options with award data for populateSpecialties
        this.awardTarget.value = awardId;
        this.awardTarget.options = [{ value: awardId, text: awardData.name, data: awardData }];
        this.awardTarget.disabled = false;

        // Set hidden domain field for form submission
        if (this.hasHiddenDomainIdTarget) {
            this.hiddenDomainIdTarget.value = domainId;
        }

        // Update domain filter dropdown to match selected award
        if (this.hasDomainFilterTarget) {
            this.domainFilterTarget.value = domainId;
        }

        // Update specialties and gatherings
        this.populateSpecialties(event);
        this.updateGatherings(awardId);

        // Announce to screen readers
        const awardName = event.target.textContent;
        this.announceToScreenReader(`${awardName} selected`);
    }

    /** Announce messages to screen readers via live region. */
    announceToScreenReader(message) {
        const liveRegion = document.getElementById('award-search-results');
        if (liveRegion) {
            liveRegion.textContent = message;
        }
    }

    /** Initialize all awards cache on page load. */
    connect() {
        this.allAwards = null;
        this.searchDebounceTimer = null;

        // Load all awards if search input exists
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
                this.awardTarget.disabled = true;
                this.awardTarget.value = "Select Award Type First";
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
