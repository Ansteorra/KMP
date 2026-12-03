import { Controller } from '@hotwired/stimulus';

/**
 * Repeating rows for a guided form step: add from a `<template>`, remove, and undo removals.
 *
 * Template markup uses `__KEY__` wherever a row key belongs (names, IDs, labels, ARIA references).
 * New rows get keys `n1`, `n2`, ...; stored rows keep their record ID as key. Removing a stored row
 * keeps its hidden identity fields, disables its inputs, and offers Undo; removing a new row deletes it.
 * Each row's `data-row-state` is kept as new, changed, removed or unchanged for the review step.
 */
class WizardRowsController extends Controller {
    static targets = ['list', 'template', 'row', 'addButton', 'empty', 'status'];

    static values = {
        nextKey: { type: Number, default: 1 },
        newLabel: String,
        added: String,
        removed: String,
        restored: String,
    };

    connect() {
        this.snapshots = new WeakMap();
        this.rowTargets.forEach(row => this.prepareRow(row));
        this.refreshState = this.refreshState.bind(this);
        this.element.addEventListener('input', this.refreshState);
        this.element.addEventListener('change', this.refreshState);
    }

    disconnect() {
        window.clearTimeout(this.announceTimer);
        this.element.removeEventListener('input', this.refreshState);
        this.element.removeEventListener('change', this.refreshState);
    }

    /** Add a blank row and move focus to its first field. */
    add() {
        const key = `n${this.nextKeyValue}`;
        this.nextKeyValue += 1;
        const markup = this.templateTarget.innerHTML.replaceAll('__KEY__', key);
        this.listTarget.insertAdjacentHTML('beforeend', markup);
        const row = this.listTarget.lastElementChild;
        this.prepareRow(row);
        this.updateEmpty();
        this.announce(this.addedValue);
        this.firstField(row)?.focus();
        this.dispatchChange(row);
    }

    /** Remove a new row, or mark a stored row for removal with an Undo control. */
    remove(event) {
        const row = event.currentTarget.closest('[data-wizard-rows-target="row"]');
        if (!row) return;
        const label = this.rowLabel(row);
        if (row.dataset.rowExisting !== 'true') {
            const rows = this.visibleRows();
            const index = rows.indexOf(row);
            row.remove();
            this.updateEmpty();
            this.announce(this.format(this.removedValue, label));
            const next = this.visibleRows()[index] ?? this.visibleRows()[index - 1];
            (next ? this.firstField(next) : this.addButtonTarget)?.focus();
            this.dispatchChange(this.element);
            return;
        }
        this.setRemoved(row, true);
        this.announce(this.format(this.removedValue, label));
        row.querySelector('[data-wizard-rows-removal] button')?.focus();
        this.dispatchChange(row);
    }

    /** Keep a stored row that was marked for removal. */
    undo(event) {
        const row = event.currentTarget.closest('[data-wizard-rows-target="row"]');
        if (!row) return;
        this.setRemoved(row, false);
        this.announce(this.format(this.restoredValue, this.rowLabel(row)));
        this.firstField(row)?.focus();
        this.dispatchChange(row);
    }

    /** Keep the row's legend and remove-button name in step with its title or person. */
    relabel(event) {
        const row = event.target.closest('[data-wizard-rows-target="row"]');
        if (!row) return;
        const text = event.detail?.textValue ?? event.target.value ?? '';
        const label = String(text).trim() || this.newLabelValue;
        row.dataset.rowLabel = label;
        row.querySelectorAll('[data-wizard-rows-legend], [data-wizard-rows-name]').forEach(node => {
            node.textContent = label;
        });
    }

    /** Stewards always show on the public page. */
    stewardChanged(event) {
        const row = event.target.closest('[data-wizard-rows-target="row"]');
        this.syncSteward(row);
    }

    prepareRow(row) {
        this.syncSteward(row);
        if (row.dataset.rowExisting === 'true') this.snapshots.set(row, this.serialize(row));
        this.updateRowState(row);
    }

    syncSteward(row) {
        const steward = row?.querySelector('[data-wizard-rows-steward]');
        const publicPage = row?.querySelector('[data-wizard-rows-public]');
        if (!steward || !publicPage) return;
        if (steward.checked) publicPage.checked = true;
        publicPage.disabled = steward.checked;
    }

    setRemoved(row, removed) {
        row.dataset.rowRemoved = removed ? 'true' : 'false';
        row.querySelector('[data-wizard-rows-removed]').value = removed ? '1' : '0';
        const fields = row.querySelector('[data-wizard-rows-fields]');
        fields.disabled = removed;
        fields.hidden = removed;
        row.querySelector('[data-wizard-rows-removal]').hidden = !removed;
        if (!removed) this.syncSteward(row);
        this.updateRowState(row);
    }

    refreshState(event) {
        const row = event.target.closest?.('[data-wizard-rows-target="row"]');
        if (row && this.element.contains(row)) this.updateRowState(row);
    }

    updateRowState(row) {
        let state = 'new';
        if (row.dataset.rowExisting === 'true') {
            if (row.dataset.rowRemoved === 'true') state = 'removed';
            else state = this.serialize(row) === this.snapshots.get(row) ? 'unchanged' : 'changed';
        }
        row.dataset.rowState = state;
    }

    serialize(row) {
        return JSON.stringify([...row.querySelectorAll('[data-wizard-rows-fields] input, [data-wizard-rows-fields] select, [data-wizard-rows-fields] textarea')]
            .map(field => (field.type === 'checkbox' ? field.checked : field.value)));
    }

    visibleRows() {
        return this.rowTargets.filter(row => row.isConnected);
    }

    firstField(row) {
        return row.querySelector('[data-wizard-rows-fields] input:not([type="hidden"]):not([disabled]), '
            + '[data-wizard-rows-fields] select:not([disabled]), [data-wizard-rows-fields] textarea');
    }

    rowLabel(row) {
        return row.dataset.rowLabel || this.newLabelValue;
    }

    updateEmpty() {
        if (this.hasEmptyTarget) this.emptyTarget.hidden = this.visibleRows().length > 0;
    }

    announce(message) {
        if (!this.hasStatusTarget || !message) return;
        this.statusTarget.textContent = '';
        window.clearTimeout(this.announceTimer);
        this.announceTimer = window.setTimeout(() => { this.statusTarget.textContent = message; }, 50);
    }

    format(template, value) {
        return String(template || '').replace('{0}', value);
    }

    dispatchChange(target) {
        target.dispatchEvent(new CustomEvent('wizard-rows:changed', { bubbles: true }));
    }
}

window.Controllers = window.Controllers || {};
window.Controllers['wizard-rows'] = WizardRowsController;

export default WizardRowsController;
