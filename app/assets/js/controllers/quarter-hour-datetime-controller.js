import { Controller } from "@hotwired/stimulus";

/**
 * Combine a date input and quarter-hour time select into one `YYYY-MM-DDTHH:MM` field.
 *
 * The submitted hidden field keeps its name and any other controllers' targets/actions.
 * Choosing a full date and time writes it and dispatches a bubbling `change` there;
 * script writes to the hidden field (such as copying the start into an empty end) are
 * reflected back into the visible controls.
 */
class QuarterHourDatetimeController extends Controller {
    static targets = ["date", "time", "value"];
    static values = { required: Boolean };

    connect() {
        this.written = this.valueTarget.value;
        this.syncRequired();
        this.observer = new MutationObserver(() => this.render());
        this.observer.observe(this.valueTarget, { attributes: true, attributeFilter: ["value"] });
    }

    disconnect() {
        this.observer?.disconnect();
    }

    /** Write the combined value after a visible choice changes. */
    compose() {
        this.syncRequired();
        const date = this.dateTarget.value;
        const time = this.timeTarget.value;
        const value = date && time ? `${date}T${time}` : "";
        if (value === this.valueTarget.value) return;

        this.written = value;
        this.valueTarget.value = value;
        this.valueTarget.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /** Show a value written to the hidden field by another script. */
    render() {
        const value = this.valueTarget.value;
        if (value === this.written) return;

        this.written = value;
        const [date = "", time = ""] = value.split("T");
        this.dateTarget.value = date;
        this.selectTime(time.slice(0, 5));
        this.syncRequired();
    }

    selectTime(time) {
        if (time && ![...this.timeTarget.options].some((option) => option.value === time)) {
            const [hour, minute] = time.split(":").map(Number);
            const label = `${hour % 12 || 12}:${String(minute).padStart(2, "0")} ${hour < 12 ? "AM" : "PM"}`;
            const next = [...this.timeTarget.options].find((option) => option.value > time);
            this.timeTarget.add(new Option(label, time), next ?? null);
        }
        this.timeTarget.value = time;
    }

    /** Optional fields need both parts once either part is chosen. */
    syncRequired() {
        const partial = Boolean(this.dateTarget.value || this.timeTarget.value);
        this.dateTarget.required = this.requiredValue || partial;
        this.timeTarget.required = this.requiredValue || partial;
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["quarter-hour-datetime"] = QuarterHourDatetimeController;

export default QuarterHourDatetimeController;
