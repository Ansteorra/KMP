import { Controller } from "@hotwired/stimulus";

const KINGDOM = "Kingdom";
const PRINCIPALITY = "Principality";

/**
 * Awards Recommendation Add Form Controller
 *
 * Handles new recommendation submission with member validation, the award picker,
 * and dynamic specialty and gathering population.
 *
 * The award picker is one grouped combobox fed by allAwardsUrl: Kingdom awards grouped
 * by domain first, then principality awards, then each local branch. Browse-by-type chips
 * filter it by domain, and a detail card describes the chosen award.
 *
 * Targets: scaMember, notFound, branch, externalLinks, award, reason, gatherings, specialty,
 *          hiddenDomainId, browse, typeChips, awardHelp, awardLoadError, awardDetail,
 *          awardBadges, awardDescription, awardStatus
 * Values: publicProfileUrl (String), gatheringsUrl (String), allAwardsUrl (String)
 */
class AwardsRecommendationAddForm extends Controller {
    static targets = [
        "scaMember",
        "notFound",
        "branch",
        "externalLinks",
        "award",
        "reason",
        "gatherings",
        "specialty",
        "hiddenDomainId",
        "browse",
        "typeChips",
        "awardHelp",
        "awardLoadError",
        "awardDetail",
        "awardBadges",
        "awardDescription",
        "awardStatus",
    ];
    static values = {
        publicProfileUrl: String,
        gatheringsUrl: String,
        allAwardsUrl: String,
    };

    /** Enable disabled fields before form submission. */
    submit(event) {
        this.notFoundTarget.disabled = false;
        this.scaMemberTarget.disabled = false;
        this.specialtyTarget.disabled = false;
    }

    /** Reset form state and start loading awards for the picker. */
    connect() {
        this.allAwards = null;
        this.awardsById = new Map();
        this.allAwardsFailed = false;
        this.allAwardsRequest = null;
        this.allAwardsAbort = null;
        this.activeTypeId = null;
        this.announceTimer = null;
        this.defaultAwardHelp = this.hasAwardHelpTarget ? this.awardHelpTarget.textContent.trim() : "";

        if (this.hasAllAwardsUrlValue && this.allAwardsUrlValue) {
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

    /** Stop a pending announcement and award request when the form is removed. */
    disconnect() {
        clearTimeout(this.announceTimer);
        this.announceTimer = null;
        this.allAwardsAbort?.abort();
        this.allAwardsAbort = null;
        this.allAwardsRequest = null;
    }

    /** Load every selectable award once per page; a pending or loaded request is reused. */
    loadAllAwards() {
        if (this.allAwardsRequest) {
            return this.allAwardsRequest;
        }
        const abort = new AbortController();
        this.allAwardsAbort = abort;
        const request = fetch(this.allAwardsUrlValue, { ...this.optionsForFetch(), signal: abort.signal })
            .then(response => {
                if (!response.ok) {
                    throw new Error(`Award list request failed with status ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                if (this.allAwardsRequest !== request) {
                    return;
                }
                if (!Array.isArray(data?.awards)) {
                    throw new Error('Award list response did not include awards');
                }
                this.allAwards = data.awards;
                this.awardsById = new Map(data.awards.map(award => [String(award.id), award]));
                this.allAwardsFailed = false;
                if (this.hasAwardLoadErrorTarget) {
                    this.awardLoadErrorTarget.hidden = true;
                }
                this.renderTypeChips();
                this.applyAwardOptions();
                this.awardTarget.disabled = false;
                this.showAwardState();
            })
            .catch(error => {
                // Ignore a request that was aborted or replaced, so it cannot undo a newer load.
                if (abort.signal.aborted || this.allAwardsRequest !== request) {
                    return;
                }
                this.allAwardsRequest = null;
                console.error('Error loading awards for search:', error);
                this.allAwardsFailed = true;
                this.showAwardLoadError();
            });
        this.allAwardsRequest = request;
        return request;
    }

    /** Load the award list again after a failure; repeated clicks share one request. */
    retryAwardList() {
        return this.loadAllAwards().then(() => {
            if (this.allAwards) {
                this.awardTarget.focus();
            }
        });
    }

    /** Say the award list could not load and keep the Award field disabled. */
    showAwardLoadError() {
        this.awardTarget.disabled = true;
        if (this.hasBrowseTarget) {
            this.browseTarget.hidden = true;
        }
        if (this.hasAwardLoadErrorTarget) {
            this.awardLoadErrorTarget.hidden = false;
        }
    }

    /**
     * Group label and sort rank for an award: Kingdom awards by domain, then
     * principality awards by principality, then each local branch.
     */
    awardGroup(award) {
        if (award.branch_type === KINGDOM) {
            return { rank: 0, label: `${KINGDOM} · ${award.domain_name}` };
        }
        if (award.branch_type === PRINCIPALITY) {
            return { rank: 1, label: `${PRINCIPALITY} · ${award.branch_name}` };
        }
        return { rank: 2, label: award.branch_name || award.domain_name || "" };
    }

    /** Build grouped, sorted combobox options for the given awards. */
    awardOptions(awards) {
        return awards
            .map(award => ({ award, group: this.awardGroup(award) }))
            .sort((a, b) => a.group.rank - b.group.rank
                || a.group.label.localeCompare(b.group.label)
                || String(a.award.name).localeCompare(String(b.award.name)))
            .map(({ award, group }) => ({
                value: award.id,
                text: award.name,
                group: group.label,
                secondary: award.level_name || "",
                search: `${award.branch_name ?? ""} ${award.domain_name ?? ""}`,
                data: award,
            }));
    }

    /** Offer every award, or only the chosen type's awards, in the Award combobox. */
    applyAwardOptions() {
        if (!this.allAwards) {
            return;
        }
        const type = this.activeTypeId;
        const awards = type ? this.allAwards.filter(award => String(award.domain_id) === type) : this.allAwards;
        this.awardTarget.options = this.awardOptions(awards);

        const dataset = this.awardTarget.dataset;
        dataset.acListOnEmptyValue = type ? "true" : "false";
        const typeName = type ? this.typeName(type) : "";
        dataset.acEmptyMessageValue = typeName
            ? `No ${typeName} awards match. Try fewer letters or turn off the ${typeName} type.`
            : "No awards match. Try fewer letters.";
    }

    /** Domain name for a domain id, from the loaded awards. */
    typeName(domainId) {
        return this.allAwards?.find(award => String(award.domain_id) === domainId)?.domain_name ?? "";
    }

    /** Draw one toggle chip per award type, Kingdom-wide types first. */
    renderTypeChips() {
        if (!this.hasTypeChipsTarget) {
            return;
        }
        const types = new Map();
        this.allAwards.forEach(award => {
            const id = String(award.domain_id);
            const type = types.get(id) ?? { id, name: award.domain_name ?? "", count: 0, local: true };
            type.count += 1;
            type.local = type.local && award.branch_type !== KINGDOM;
            types.set(id, type);
        });
        const ordered = [...types.values()].sort((a, b) => a.local - b.local || a.name.localeCompare(b.name));

        this.typeChipsTarget.replaceChildren(...ordered.map(type => {
            const chip = document.createElement("button");
            chip.type = "button";
            chip.className = "btn btn-sm btn-outline-secondary award-type-chip";
            chip.dataset.domainId = type.id;
            chip.dataset.action = "awards-rec-add#toggleType";
            chip.setAttribute("aria-pressed", "false");
            // Name reads "Service 9 awards", keeping the visible "Service 9" in it.
            const count = document.createElement("span");
            count.className = "award-type-count";
            count.textContent = String(type.count);
            const unit = document.createElement("span");
            unit.className = "visually-hidden";
            unit.textContent = type.count === 1 ? " award" : " awards";
            chip.append(type.name, " ", count, unit);
            return chip;
        }));
    }

    /** Turn a type chip on (listing that type's awards) or off. */
    toggleType(event) {
        const chip = event.currentTarget;
        const id = chip.dataset.domainId;
        this.activeTypeId = this.activeTypeId === id ? null : id;
        this.typeChipsTarget.querySelectorAll("[data-domain-id]").forEach(other => {
            const pressed = other.dataset.domainId === this.activeTypeId;
            other.setAttribute("aria-pressed", String(pressed));
            other.classList.toggle("active", pressed);
        });
        this.applyAwardOptions();

        if (this.activeTypeId) {
            this.awardTarget.focus();
            this.awardTarget.showResults?.();
        } else {
            this.announce(`${this.typeName(id)} type off.`);
        }
    }

    /** React to an award being chosen or cleared in the combobox. */
    onAwardChange(event) {
        this.showAwardState({ announce: true });
        this.populateSpecialties(event);
        // Show the start of a long award name, not its end.
        const input = this.awardTarget.querySelector?.('[data-ac-target="input"]');
        if (input) {
            input.scrollLeft = 0;
        }
    }

    /** Show the chips or the detail card, depending on whether an award is chosen. */
    showAwardState({ announce = false } = {}) {
        const award = this.awardsById.get(String(this.awardTarget.value ?? ""));
        if (this.hasHiddenDomainIdTarget) {
            this.hiddenDomainIdTarget.value = award ? award.domain_id : "";
        }
        if (this.hasBrowseTarget) {
            this.browseTarget.hidden = Boolean(award) || !this.allAwards;
        }
        if (this.hasAwardHelpTarget) {
            this.awardHelpTarget.textContent = award
                ? "To choose a different award, use Clear."
                : this.defaultAwardHelp;
        }
        this.showAwardDetail(award);
        if (announce && award) {
            const specialties = this.specialtiesFor(award);
            this.announce(`${award.name} chosen.${specialties.length ? " Choose a specialty next." : ""}`);
        }
    }

    /** Fill or hide the detail card for the chosen award. */
    showAwardDetail(award) {
        if (!this.hasAwardDetailTarget) {
            return;
        }
        if (!award) {
            this.awardDetailTarget.hidden = true;
            return;
        }
        const badges = [
            [award.domain_name, "bg-primary-subtle text-primary-emphasis"],
            [award.level_name, "bg-secondary-subtle text-secondary-emphasis"],
        ];
        if (award.branch_name && award.branch_type !== KINGDOM) {
            badges.push([award.branch_name, "bg-warning-subtle text-warning-emphasis"]);
        }
        this.awardBadgesTarget.replaceChildren(...badges
            .filter(([text]) => text)
            .map(([text, classes]) => {
                const badge = document.createElement("span");
                badge.className = `badge fw-medium ${classes}`;
                badge.textContent = text;
                return badge;
            }));

        const description = typeof award.description === "string" ? award.description.trim() : "";
        if (description) {
            this.awardDescriptionTarget.className = "mb-0";
            this.awardDescriptionTarget.textContent = description;
        } else {
            this.awardDescriptionTarget.className = "mb-0 fst-italic text-body-secondary";
            this.awardDescriptionTarget.textContent = "This award has no description yet.";
        }
        this.awardDetailTarget.hidden = false;
    }

    /** Specialties configured for an award, or an empty list. */
    specialtiesFor(award) {
        return Array.isArray(award?.specialties) ? award.specialties.filter(Boolean) : [];
    }

    /** Announce a short status message to screen readers. */
    announce(message) {
        if (!this.hasAwardStatusTarget) {
            return;
        }
        clearTimeout(this.announceTimer);
        this.awardStatusTarget.textContent = "";
        this.announceTimer = setTimeout(() => {
            this.announceTimer = null;
            this.awardStatusTarget.textContent = message;
        }, 100);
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

        const specialties = this.specialtiesFor(award.data);
        if (specialties.length > 0) {
            specialties.forEach(function (specialty) {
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
                    this.applyAwardOptions();
                    this.awardTarget.disabled = false;
                    break;
                }
                this.awardTarget.disabled = true;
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
