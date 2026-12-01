import { Controller } from '@hotwired/stimulus'

/** Largest distance in degrees between a true coordinate and its whole-degree rounding. */
export const ROUNDING_TOLERANCE = 0.5
const LOOKUP_DELAY_MS = 120
const RETRY_DELAY_MS = 2000
const MAX_RETRIES = 3
const LOAD_TIMEOUT_MS = 15_000

/** Whether a looked-up coordinate falls inside the area a whole-degree value was rounded from. */
export function matchesRounded(stored, candidate) {
    return Math.abs(candidate - stored) <= ROUNDING_TOLERANCE
}

/** Load the Maps geocoder with the configured key. */
function loadGeocoder(apiKey) {
    const ready = () => window.google.maps.importLibrary('geocoding').then(library => library.Geocoder)
    if (window.google?.maps?.importLibrary) return ready()

    return new Promise((resolve, reject) => {
        const callback = 'initGatheringCoordinateRepair'
        const script = document.createElement('script')
        const timer = window.setTimeout(() => fail(new Error('timeout')), LOAD_TIMEOUT_MS)
        const previousAuthFailure = window.gm_authFailure
        function fail(error) {
            window.clearTimeout(timer)
            delete window[callback]
            reject(error)
        }
        window.gm_authFailure = () => {
            previousAuthFailure?.call(window)
            fail(new Error('auth'))
        }
        window[callback] = () => {
            window.clearTimeout(timer)
            delete window[callback]
            ready().then(resolve, reject)
        }
        const params = new URLSearchParams({ key: apiKey, loading: 'async', callback })
        script.src = 'https://maps.googleapis.com/maps/api/js?' + params.toString()
        script.async = true
        script.onerror = () => fail(new Error('load'))
        document.head.appendChild(script)
    })
}

const wait = ms => new Promise(resolve => window.setTimeout(resolve, ms))

/**
 * Re-geocode rounded gathering addresses and offer only results inside the rounded area.
 * The server repeats the area check before saving.
 */
class GatheringCoordinateRepairController extends Controller {
    static targets = ['row', 'lookup', 'save', 'status']
    static values = { apiKey: String }

    connect() {
        this.running = false
        this.disconnected = false
    }

    disconnect() {
        this.disconnected = true
    }

    async lookup() {
        if (this.running || !this.apiKeyValue) return

        this.running = true
        this.lookupTarget.disabled = true
        this.element.setAttribute('aria-busy', 'true')
        this.announce(`Looking up ${this.rowTargets.length} addresses…`)
        try {
            const Geocoder = await loadGeocoder(this.apiKeyValue)
            const geocoder = new Geocoder()
            const counts = { matched: 0, outside: 0, missing: 0, failed: 0 }
            for (const row of this.rowTargets) {
                if (this.disconnected) return
                counts[await this.lookupRow(geocoder, row)]++
                await wait(LOOKUP_DELAY_MS)
            }
            this.announce(this.summary(counts))
        } catch (error) {
            this.announce(error?.message === 'auth'
                ? 'Google rejected the Maps key for this site. Check the key’s website restrictions.'
                : 'Address lookups are unavailable right now. Try again later.')
        } finally {
            this.running = false
            if (!this.disconnected) {
                this.lookupTarget.disabled = false
                this.element.removeAttribute('aria-busy')
                this.selectionChanged()
            }
        }
    }

    /** Look up one row and return its outcome: matched, outside, missing or failed. */
    async lookupRow(geocoder, row) {
        const storedLatitude = Number(row.dataset.latitude)
        const storedLongitude = Number(row.dataset.longitude)
        let results
        try {
            results = await this.geocode(geocoder, row.dataset.address)
        } catch (error) {
            if (error?.code === 'ZERO_RESULTS') {
                this.showResult(row, 'Address not found. Pick the location on the gathering’s edit page.')
                return 'missing'
            }
            this.showResult(row, 'Lookup failed. Try again later.')
            return 'failed'
        }

        const match = results.find(result => {
            const location = result.geometry.location
            return matchesRounded(storedLatitude, location.lat()) && matchesRounded(storedLongitude, location.lng())
        })
        if (!match) {
            const found = results[0]?.formatted_address ?? 'a different place'
            this.showResult(row, `Found ${found}, outside the saved area. Pick the location on the gathering’s edit page.`)
            return 'outside'
        }

        const latitude = match.geometry.location.lat()
        const longitude = match.geometry.location.lng()
        row.querySelector('[data-repair-field="latitude"]').value = latitude.toFixed(8)
        row.querySelector('[data-repair-field="longitude"]').value = longitude.toFixed(8)
        const apply = row.querySelector('[data-repair-field="apply"]')
        apply.disabled = false
        apply.checked = true
        this.showResult(row, `${latitude.toFixed(5)}, ${longitude.toFixed(5)} — ${match.formatted_address}`)
        return 'matched'
    }

    /** Geocode an address, retrying when Google asks us to slow down. */
    async geocode(geocoder, address) {
        for (let attempt = 0; ; attempt++) {
            try {
                const response = await geocoder.geocode({ address })
                if (!response.results?.length) throw { code: 'ZERO_RESULTS' }
                return response.results
            } catch (error) {
                if (error?.code !== 'OVER_QUERY_LIMIT' || attempt >= MAX_RETRIES) throw error
                await wait(RETRY_DELAY_MS * (attempt + 1))
            }
        }
    }

    showResult(row, text) {
        const cell = row.querySelector('[data-repair-field="result"]')
        cell.textContent = text
    }

    selectionChanged() {
        this.saveTarget.disabled = !this.rowTargets.some(row => row.querySelector('[data-repair-field="apply"]').checked)
    }

    summary({ matched, outside, missing, failed }) {
        const parts = [`${matched} matched and selected`]
        if (outside) parts.push(`${outside} found outside the saved area`)
        if (missing) parts.push(`${missing} not found`)
        if (failed) parts.push(`${failed} failed`)
        return `Lookup finished: ${parts.join(', ')}. Review the selections, then save.`
    }

    announce(message) {
        this.statusTarget.textContent = message
    }
}

window.Controllers = window.Controllers || {}
window.Controllers['gathering-coordinate-repair'] = GatheringCoordinateRepairController

export default GatheringCoordinateRepairController
