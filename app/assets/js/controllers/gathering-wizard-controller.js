import WizardControllerBase from '../wizard-controller-base.js';

/**
 * Guided Setup for a gathering: details, staff, activities and schedule, submitted once from Review.
 *
 * Activity choices follow the hosting group's assignable activities and the gathering type's template
 * (required template activities stay selected). Schedule activity choices follow the Activities step.
 * The server rechecks every permission when the form is saved.
 */
class GatheringWizardController extends WizardControllerBase {
    static targets = [
        'externalFields', 'description', 'review', 'reviewList', 'staffIntro', 'staffUnavailable', 'staffList',
        'activity', 'activityStatus', 'activityEmpty', 'otherOption', 'timezoneNotice', 'scheduleWindow',
    ];

    static values = {
        errorStep: Number,
        empty: String,
        endError: String,
        hostingGroupError: String,
        scheduleRangeError: String,
        assignable: Object,
        templateActivities: Object,
        websites: Object,
        editableBranches: Array,
        requiredText: String,
        unavailableText: String,
        noGroupText: String,
        noActivitiesText: String,
        scheduleWindowText: String,
        scheduleEndError: String,
        labels: Object,
    };

    connect() {
        this.element.noValidate = true;
        this.initialTimezone = this.element.querySelector('[name="timezone"]')?.value ?? '';
        this.currentType = this.typeId();
        this.updateWebsite();
        this.syncBranchState(false);
        const recoverError = !this.stepValue && this.errorStepValue > 0;
        this.showStep(this.stepValue || this.errorStepValue || 1, recoverError);
        if (recoverError) {
            const panel = this.panelTargets[this.stepValue - 1];
            panel.querySelectorAll('details').forEach(details => {
                if (details.querySelector('.invalid-feedback, [aria-invalid="true"]')) details.open = true;
            });
            const summary = panel.querySelector('[data-gathering-wizard-error-summary]');
            if (summary) summary.focus();
        }
    }

    disconnect() {
        this.element.noValidate = false;
    }

    submit(event) {
        const review = this.panelTargets.length;
        if (this.stepValue < review) {
            event.preventDefault();
            this.next();
            return;
        }

        for (let step = 1; step < review; step += 1) {
            if (!this.validateStep(step)) {
                event.preventDefault();
                return;
            }
        }
    }

    /** React to hosting group and gathering type changes anywhere in the form. */
    formChanged(event) {
        const name = event.target?.name;
        if (name === 'branch_id' || name === 'branch_name' || event.target?.closest?.('[data-gathering-form-target="branch"]')) {
            this.syncBranchState(true);
        } else if (name === 'gathering_type_id') {
            this.syncActivities(true);
        } else {
            const row = event.target?.closest?.('[data-wizard-rows-target="row"]');
            if (row?.querySelector('[data-wizard-schedule-start]')) this.syncScheduleTiming([row]);
        }
    }

    /** A schedule row was added, removed or restored: give new rows a sensible start and fit them. */
    scheduleRowsChanged(event) {
        const row = event.target?.closest?.('[data-wizard-rows-target="row"]');
        if (!row?.querySelector('[data-wizard-schedule-start]')) return;
        if (row.dataset.rowExisting !== 'true' && !row.querySelector('[data-wizard-schedule-start]').value) {
            this.applyDefaultStart(row);
        }
        this.syncScheduleTiming([row]);
    }

    updateWebsite() {
        const external = this.field('website_destination')?.value === 'external';
        this.externalFieldsTarget.hidden = !external;
        const url = this.field('website_url');
        url.required = external;
        if (external && url.value.trim() === '') {
            const website = this.websitesValue[this.branchId()];
            if (website) url.value = website;
        }
    }

    activityToggled(event) {
        const option = event.target.closest('[data-gathering-wizard-target="activity"]');
        if (option) {
            option.querySelector('[data-wizard-activity-details]').hidden = !event.target.checked;
        }
        this.syncScheduleOptions();
    }

    onStepChange(step, panel, isLast) {
        if (this.hasDescriptionTarget && panel.contains(this.descriptionTarget)) {
            this.descriptionTarget.dataset.controller = 'markdown-editor';
        }
        const scheduleTemplate = [...panel.querySelectorAll('template')]
            .some(template => template.content.querySelector('[data-wizard-schedule-start]'));
        if (scheduleTemplate || panel.querySelector('[data-wizard-schedule-start]')) {
            this.syncScheduleOptions();
            this.syncScheduleTiming();
        }
        if (isLast) this.updateReview();
    }

    validateStep(step) {
        const panel = this.panelTargets[step - 1];
        const start = this.field('start_date');
        const end = this.field('end_date');
        const endControl = this.element.querySelector(
            '[data-datetime-field="end_date"] [data-quarter-hour-datetime-target="date"]',
        ) ?? end;
        endControl.setCustomValidity(start.value && end.value && end.value < start.value ? this.endErrorValue : '');
        const hostingGroup = panel.querySelector('[name="branch_name-Disp"]:enabled');
        if (hostingGroup) {
            const selectedBranch = panel.querySelector('[name="branch_id"]:enabled');
            hostingGroup.setCustomValidity(selectedBranch.value ? '' : this.hostingGroupErrorValue);
        }
        this.validateScheduleRange(panel, start.value, end.value || start.value);
        const invalid = [...panel.querySelectorAll('input, select, textarea')].find(field =>
            field.willValidate && !field.validity.valid
                && (!this.externalFieldsTarget.hidden || !this.externalFieldsTarget.contains(field)),
        );
        if (!invalid) return true;

        this.showStep(step, false);
        const details = invalid.closest('details');
        if (details) details.open = true;
        invalid.reportValidity();
        invalid.focus();
        return false;
    }

    /** Schedule entries must fall inside the gathering's start and end. */
    validateScheduleRange(panel, start, end) {
        panel.querySelectorAll('[data-wizard-schedule-start]').forEach(hidden => {
            const date = hidden.closest('[data-controller~="quarter-hour-datetime"]')
                ?.querySelector('[data-quarter-hour-datetime-target="date"]');
            if (!date || hidden.disabled) return;
            const value = hidden.value;
            const outside = value && start && (value < start || value > end);
            date.setCustomValidity(outside ? this.scheduleRangeErrorValue : '');
        });
    }

    field(name) {
        if (name === 'website_destination') {
            return this.element.querySelector('[name="website_destination"]:checked');
        }
        if (name === 'branch_id') {
            return this.element.querySelector('[data-gathering-form-target="branchAutocomplete"]:enabled [role="combobox"]')
                ?? this.element.querySelector('select[name="branch_id"]');
        }
        if (name === 'start_date' || name === 'end_date') {
            // The quarter-hour date/time controls submit through a hidden combined field.
            return this.element.querySelector(`input[name="${name}"]`);
        }

        return this.element.querySelector(`[name="${name}"]:not([type="hidden"])`);
    }

    branchId() {
        return this.element.querySelector('[data-gathering-form-target="branch"] [name="branch_id"]:enabled')?.value
            ?? this.element.querySelector('input[type="hidden"][name="branch_id"]')?.value
            ?? '';
    }

    typeId() {
        return this.element.querySelector('[name="gathering_type_id"]')?.value ?? '';
    }

    /** Apply the hosting group's staff, Other-schedule and activity availability. */
    syncBranchState(userChange) {
        const branchId = this.branchId();
        const editable = !branchId || this.editableBranchesValue.map(String).includes(String(branchId));
        if (this.hasStaffListTarget) {
            this.staffListTarget.disabled = !editable;
            this.staffListTarget.hidden = !editable;
            this.staffIntroTarget.hidden = !editable;
            this.staffUnavailableTarget.hidden = editable;
        }
        this.allowOther = editable;
        this.syncActivities(userChange);
        if (userChange) this.updateWebsite();
    }

    /** Show assignable activities, select the type's template, and lock its required activities. */
    syncActivities(userChange) {
        const branchId = this.branchId();
        const typeId = this.typeId();
        const assignable = new Set((this.assignableValue[branchId] ?? []).map(String));
        const template = this.templateActivitiesValue[typeId] ?? [];
        const templateIds = new Map(template.map(item => [String(item.id), item.required]));
        const typeChanged = userChange && typeId !== this.currentType;
        this.currentType = typeId;

        this.activityTargets.forEach(option => {
            const id = option.dataset.activityId;
            const checkbox = option.querySelector('[data-wizard-activity-checkbox]');
            const note = option.querySelector('[data-wizard-activity-note]');
            const serverLocked = option.dataset.serverLock === 'true';
            const linked = option.dataset.linked === 'true';
            option.querySelector('[data-wizard-client-lock]')?.remove();
            if (serverLocked) return;

            // Only activities the actor may add for the chosen hosting group are offered.
            const available = assignable.has(id);
            const required = templateIds.get(id) === true;
            option.hidden = !available && !linked;
            if (!available && !linked) checkbox.checked = false;
            if (typeChanged && templateIds.has(id) && available) checkbox.checked = true;
            if (required && available) {
                checkbox.checked = true;
                checkbox.disabled = true;
                const lock = document.createElement('input');
                lock.type = 'hidden';
                lock.name = checkbox.name;
                lock.value = '1';
                lock.dataset.wizardClientLock = '';
                checkbox.closest('.form-check').after(lock);
                note.textContent = this.requiredTextValue;
            } else {
                checkbox.disabled = !available;
                note.textContent = available ? '' : this.unavailableTextValue;
            }
            option.querySelector('[data-wizard-activity-details]').hidden = !checkbox.checked;
        });
        if (this.hasActivityEmptyTarget) {
            const empty = this.activityTargets.every(option => option.hidden);
            this.activityEmptyTarget.hidden = !empty;
            this.activityEmptyTarget.textContent = branchId ? this.noActivitiesTextValue : this.noGroupTextValue;
        }
        this.syncScheduleOptions();
    }

    /** The gathering's start and end as wall-clock `YYYY-MM-DDTHH:MM` strings; a blank end means the start. */
    gatheringWindow() {
        const start = this.field('start_date')?.value ?? '';
        const end = this.field('end_date')?.value || start;
        return { start, end };
    }

    /** Add minutes to a wall-clock `YYYY-MM-DDTHH:MM` value. */
    static addMinutes(value, minutes) {
        const date = new Date(`${value}:00Z`);
        date.setUTCMinutes(date.getUTCMinutes() + minutes);
        return date.toISOString().slice(0, 16);
    }

    /** Round a wall-clock value up to the next quarter hour. */
    static roundUpToQuarter(value) {
        const minutes = Number(value.slice(14, 16));
        const extra = (15 - (minutes % 15)) % 15;
        return extra ? GatheringWizardController.addMinutes(value, extra) : value;
    }

    scheduleRows() {
        const panel = this.element.querySelector('[data-wizard-schedule-start]')
            ?.closest('[data-gathering-wizard-target="panel"]');
        return panel ? [...panel.querySelectorAll('[data-wizard-rows-target="row"]')]
            .filter(row => row.querySelector('[data-wizard-schedule-start]')) : [];
    }

    /** Start a new entry when the latest entry ends, or at the gathering start; stay inside the gathering. */
    applyDefaultStart(row) {
        const { start, end } = this.gatheringWindow();
        if (!start) return;
        let next = start;
        this.scheduleRows().forEach(other => {
            if (other === row || other.dataset.rowRemoved === 'true') return;
            const otherStart = other.querySelector('[data-wizard-schedule-start]')?.value;
            if (!otherStart) return;
            const minutes = Number(other.querySelector('select[name$="[duration]"]')?.value);
            const otherEnd = Number.isFinite(minutes) && minutes > 0
                ? GatheringWizardController.addMinutes(otherStart, minutes) : otherStart;
            if (otherEnd > next) next = otherEnd;
        });
        next = GatheringWizardController.roundUpToQuarter(next);
        if (next >= end) next = GatheringWizardController.roundUpToQuarter(start);
        const date = row.querySelector('[data-quarter-hour-datetime-target="date"]');
        const time = row.querySelector('[data-quarter-hour-datetime-target="time"]');
        if (!date || !time) return;
        date.value = next.slice(0, 10);
        time.value = next.slice(11, 16);
        // A just-added row's date/time controller may not be connected yet, so write the submitted value too.
        const hidden = row.querySelector('[data-wizard-schedule-start]');
        hidden.value = next;
        time.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Keep schedule choices inside the gathering: dates between its first and last day, times within
     * its hours on those days, and durations that end by its end. New rows are moved to a valid choice;
     * stored entries keep their values so validation can explain the conflict.
     */
    syncScheduleTiming(rows = this.scheduleRows()) {
        const { start, end } = this.gatheringWindow();
        if (this.hasScheduleWindowTarget) {
            this.scheduleWindowTarget.hidden = !start;
            if (start) {
                const format = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
                    dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC',
                });
                this.scheduleWindowTarget.textContent = String(this.scheduleWindowTextValue || '{0} to {1}')
                    .replace('{0}', format.format(new Date(`${start}:00Z`)))
                    .replace('{1}', format.format(new Date(`${end}:00Z`)));
            }
        }
        if (!start) return;
        rows.forEach(row => {
            const date = row.querySelector('[data-quarter-hour-datetime-target="date"]');
            const time = row.querySelector('[data-quarter-hour-datetime-target="time"]');
            const duration = row.querySelector('select[name$="[duration]"]');
            if (!date || !time || date.disabled) return;
            const isNew = row.dataset.rowExisting !== 'true';
            date.min = start.slice(0, 10);
            date.max = end.slice(0, 10);
            if (isNew && date.value && (date.value < date.min || date.value > date.max)) {
                date.value = date.value < date.min ? date.min : date.max;
            }
            let firstAllowed = '';
            [...time.options].forEach(option => {
                if (!option.value) return;
                const at = date.value ? `${date.value}T${option.value}` : '';
                const outside = Boolean(at) && (at < start || at > end);
                option.disabled = outside;
                option.hidden = outside;
                if (!outside && !firstAllowed) firstAllowed = option.value;
            });
            if (isNew && time.selectedOptions[0]?.disabled && firstAllowed) {
                time.value = firstAllowed;
                time.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (!duration) return;
            const entryStart = date.value && time.value ? `${date.value}T${time.value}` : '';
            let longest = '';
            [...duration.options].forEach(option => {
                const minutes = Number(option.value);
                if (!Number.isFinite(minutes) || minutes <= 0) return;
                const tooLong = Boolean(entryStart)
                    && GatheringWizardController.addMinutes(entryStart, minutes) > end;
                option.disabled = tooLong;
                option.hidden = tooLong;
                if (!tooLong) longest = option.value;
            });
            const selected = duration.selectedOptions[0];
            if (selected?.disabled) {
                if (isNew) duration.value = longest || 'other';
                duration.setCustomValidity(isNew ? '' : this.scheduleEndErrorValue);
            } else {
                duration.setCustomValidity('');
            }
        });
    }

    /** Schedule entries can use the selected activities, plus Other for gathering editors. */
    selectedActivities() {
        return this.activityTargets
            .filter(option => !option.hidden && option.querySelector('[data-wizard-activity-checkbox]').checked)
            .map(option => ({
                id: option.dataset.activityId,
                name: option.querySelector('label').textContent.trim(),
            }));
    }

    syncScheduleOptions() {
        const activities = this.selectedActivities();
        const selects = [...this.element.querySelectorAll('[data-wizard-schedule-activity]')];
        this.element.querySelectorAll('template').forEach(template => {
            selects.push(...template.content.querySelectorAll('[data-wizard-schedule-activity]'));
        });
        selects.forEach(select => {
            const current = select.value || select.dataset.selected || '';
            const placeholder = select.options[0].cloneNode(true);
            select.replaceChildren(placeholder);
            activities.forEach(activity => select.add(new Option(activity.name, activity.id)));
            if (this.allowOther || current === 'other') {
                select.add(new Option(this.otherOptionTarget.content.textContent.trim(), 'other'));
            }
            select.value = [...select.options].some(option => option.value === current) ? current : '';
            select.dataset.selected = select.value;
        });
    }

    updateReview() {
        const dateTime = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
            dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC',
        });
        this.reviewTargets.forEach(target => {
            const name = target.dataset.field;
            const field = this.field(name);
            if (!field) {
                target.textContent = this.emptyValue;
                return;
            }
            let value = field.selectedOptions?.[0]?.textContent.trim() || field.value.trim();
            if (name === 'website_destination') {
                value = field.value === 'external' ? this.field('website_url').value.trim() : field.labels[0].textContent.trim();
            }
            if (name === 'start_date' || name === 'end_date') {
                value ||= this.field('start_date').value;
                if (value) value = dateTime.format(new Date(value + 'Z'));
            }
            target.textContent = value || this.emptyValue;
        });
        this.reviewListTargets.forEach(list => this.renderReviewList(list, dateTime));
        if (this.hasTimezoneNoticeTarget) {
            const timezone = this.element.querySelector('[name="timezone"]')?.value ?? '';
            this.timezoneNoticeTarget.hidden = !this.element.querySelector('[name="_modified"]')
                || timezone === this.initialTimezone;
        }
    }

    renderReviewList(list, dateTime) {
        const labels = this.labelsValue;
        const items = [];
        const section = list.dataset.section;
        if (section === 'activities') {
            this.activityTargets.forEach(option => {
                const checked = option.querySelector('[data-wizard-activity-checkbox]').checked;
                const linked = option.dataset.linked === 'true';
                const name = option.querySelector('label').textContent.trim();
                if (checked && !option.hidden) items.push(linked ? name : `${name} (${labels.new})`);
                else if (linked && !checked) items.push(`${name} (${labels.removed})`);
            });
        } else {
            const panel = this.panelTargets[section === 'staff' ? 3 : 5];
            if (section === 'staff' && this.hasStaffListTarget && this.staffListTarget.disabled) {
                items.push(labels.staffLater);
            } else {
                panel.querySelectorAll('[data-wizard-rows-target="row"]').forEach(row => {
                    let text = row.dataset.rowLabel || '';
                    if (section === 'schedule') {
                        const start = row.querySelector('[data-wizard-schedule-start]')?.value
                            ?? row.querySelector('input[name$="[start]"]')?.value;
                        if (start) text += ` — ${dateTime.format(new Date(start + 'Z'))}`;
                    }
                    const state = row.dataset.rowState;
                    if (state && state !== 'unchanged') text += ` (${labels[state] ?? state})`;
                    items.push(text);
                });
            }
        }
        list.replaceChildren(...(items.length ? items : [labels.none]).map(text => {
            const item = document.createElement('li');
            item.textContent = text;
            return item;
        }));
    }
}

window.Controllers = window.Controllers || {};
window.Controllers['gathering-wizard'] = GatheringWizardController;

export default GatheringWizardController;
