import { createIcon, setIcon } from '../services/icon-service.js';
import { updateUiHistory, visitDocument } from '../services/ui-navigation-service.js';
import { Controller } from "@hotwired/stimulus"

/**
 * Grid View Controller - Simplified Architecture
 * 
 * This controller follows a clean MVC pattern where:
 * - Server generates complete state
 * - Templates display state
 * - Controller captures user actions and navigates
 * 
 * NO state management in JavaScript - server is source of truth.
 * 
 * Supports optional bulk selection when enableBulkSelection is configured.
 */
class GridViewController extends Controller {
    static targets = [
        "gridState",
        "searchInput",
        "searchStatusIndicator",
        "pageSize",
        "rowCheckbox",
        "selectAllCheckbox",
        "bulkActionBtn",
        "selectionCount",
    ]
    static values = {
        stickyQuery: String,
        stickyDefault: Object,
        syncUrl: { type: Boolean, default: true }
    }

    /**
     * Initialize controller
     */
    connect() {
        console.log("GridViewController (simplified) connected")

        // State will be loaded when frame loads
        this.state = null

        // Track active filter tab (for UX persistence)
        this.activeFilterKey = null

        // Initialize bulk selection tracking
        this.selectedIds = []
        this.searchDebounceTimer = null
        this.searchDebounceMs = 900
        this.paginationFocusPending = null
        this.sortFocusPending = null

        // Initialize sticky query parameter support
        this.stickyParams = {}
        if (this.hasStickyDefaultValue && this.stickyDefaultValue) {
            this.stickyParams = { ...this.stickyDefaultValue }
        }
        this.captureStickyParamsFromUrl(window.location.href)

        // Bind handler once for use in addEventListener/removeEventListener
        this.boundHandleFrameLoad = this.handleFrameLoad.bind(this)

        // Listen for Turbo Frame updates
        document.addEventListener('turbo:frame-load', this.boundHandleFrameLoad)
        this.boundHandleFrameRender = this.handleFrameRender.bind(this)
        document.addEventListener('turbo:frame-render', this.boundHandleFrameRender)
        this.boundFrameError = this.handleFrameError.bind(this)
        document.addEventListener('turbo:fetch-request-error', this.boundFrameError)
        document.addEventListener('turbo:frame-missing', this.boundFrameError)

        this.boundPopState = this.handlePopState.bind(this)
        window.addEventListener('popstate', this.boundPopState)
        window.addEventListener('kmp:ui-history-restored', this.boundPopState)
        this.boundPaginationClick = this.handlePaginationClick.bind(this)
        this.element.addEventListener('click', this.boundPaginationClick)
        this.boundViewTabKeydown = this.handleViewTabKeydown.bind(this)
        this.element.addEventListener('keydown', this.boundViewTabKeydown)

        // Check if state is already present (inline rendered content)
        this.loadInlineState()
        this.setSearchBusy(false)
    }

    /**
     * Load state from inline rendered content (when table frame doesn't have src)
     * This handles the case where grid content is pre-rendered on initial page load.
     */
    loadInlineState() {
        // Find the table frame within this controller
        const tableFrame = this.element.querySelector('turbo-frame[id$="-table"]')
        if (!tableFrame) return

        // If the frame has a src attribute and no content yet, it will load via turbo:frame-load
        // Only load inline state if there's no src (content is pre-rendered)
        if (tableFrame.hasAttribute('src')) return

        // Look for the state script tag
        const stateScript = tableFrame.querySelector('script[type="application/json"]')
        if (!stateScript) return

        try {
            const stateJson = stateScript.textContent
            this.state = this.mergeStateWithPrevious(JSON.parse(stateJson))
            console.log('Grid state loaded from inline content:', this.state)

            // Update toolbar UI based on state
            this.updateToolbar()
            this.setSearchBusy(false)

            // Capture sticky parameters for inline-rendered frame content
            this.captureStickyParamsFromFrame(tableFrame)
            this.syncFrameLocation(tableFrame)
        } catch (e) {
            console.error('Failed to parse inline grid state:', e)
        }
    }

    /**
     * Cleanup when controller disconnects
     */
    disconnect() {
        this.paginationFocusPending = null
        this.sortFocusPending = null
        this.subscriptionRequest?.abort()
        this.subscriptionRequest = null
        if (this.searchDebounceTimer) {
            clearTimeout(this.searchDebounceTimer)
            this.searchDebounceTimer = null
        }
        document.removeEventListener('turbo:frame-load', this.boundHandleFrameLoad)
        document.removeEventListener('turbo:frame-render', this.boundHandleFrameRender)
        document.removeEventListener('turbo:fetch-request-error', this.boundFrameError)
        document.removeEventListener('turbo:frame-missing', this.boundFrameError)
        this.element.removeEventListener('click', this.boundPaginationClick)
        this.element.removeEventListener('keydown', this.boundViewTabKeydown)
        if (this.boundPopState) {
            window.removeEventListener('popstate', this.boundPopState)
            window.removeEventListener('kmp:ui-history-restored', this.boundPopState)
            this.boundPopState = null
        }
    }

    /**
     * Browser back/forward: sync table frame to URL without pushing history again.
     */
    handlePopState() {
        if (!this.syncsBrowserUrl) return
        const url = window.location.pathname + window.location.search
        this.navigate(url, false, { updateHistory: false })
        window.dispatchEvent(new CustomEvent('page-context:sync'))
    }

    /** Route pagination through the same browser history and frame navigation as filters. */
    handlePaginationClick(event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
        const link = event.target.closest('.paginator a[href]')
        if (!link || !this.element.contains(link) || link.target === '_blank') return

        const url = new URL(link.href, window.location.origin)
        if (url.origin !== window.location.origin) return
        event.preventDefault()
        this.sortFocusPending = null
        // Keyboard activation has no pointer clicks, even if focus moved before click dispatch.
        this.paginationFocusPending = (document.activeElement === link || event.detail === 0)
            ? { frameId: link.closest('turbo-frame')?.id, source: link }
            : null
        this.navigate(window.location.pathname + url.search)
    }

    /** Keep keyboard users at pagination after the focused page link is replaced. */
    restorePaginationFocus(frame) {
        const pending = this.paginationFocusPending
        if (!pending || pending.frameId !== frame.id) return
        this.paginationFocusPending = null
        // A user who moved to another control while loading keeps that focus.
        if (document.activeElement !== document.body && document.activeElement !== pending.source) return

        const target = frame.querySelector(
            '.paginator [aria-current="page"], .paginator .active a, .paginator .active .page-link, .paginator .active span',
        ) || frame.querySelector('.paginator a[href]') || frame.querySelector('.paginator')
        if (!target) return
        if (!target.matches('a[href], button, input, select, textarea, [tabindex]')) {
            target.setAttribute('tabindex', '-1')
        }
        target.classList.add('focus-ring')
        target.focus()
    }

    /** Return keyboard sorting focus to the replacement header unless the user moved elsewhere. */
    restoreSortFocus(frame) {
        const pending = this.sortFocusPending
        if (!pending || pending.frameId !== frame.id) return
        this.sortFocusPending = null
        if (document.activeElement !== document.body && document.activeElement !== pending.source) return
        const button = [...frame.querySelectorAll('thead button[data-column-key]')]
            .find(node => node.dataset.columnKey === pending.field)
        button?.focus({ preventScroll: true })
    }

    /** An older render must not consume focus intended for a newer frame request. */
    handleFrameRender(event) {
        if (!this.element.contains(event.target)) return
        const renderedUrl = event.detail?.fetchResponse?.response?.url
        if (!renderedUrl) return
        if (this.paginationFocusPending?.navigationUrl === renderedUrl) this.restorePaginationFocus(event.target)
        if (this.sortFocusPending?.navigationUrl === renderedUrl) this.restoreSortFocus(event.target)
    }

    /** Restore the loading state when a frame request fails or returns no matching frame. */
    handleFrameError(event) {
        if (!this.element.contains(event.target)) return
        if (this.paginationFocusPending?.frameId === event.target.id) this.paginationFocusPending = null
        if (this.sortFocusPending?.frameId === event.target.id) this.sortFocusPending = null
        event.target.removeAttribute('aria-busy')
        this.setSearchBusy(false)
    }

    /**
     * Handle Turbo Frame load - update state from table frame
     */
    handleFrameLoad(event) {
        // Only handle frames that belong to THIS grid controller
        // Check if the event target is inside this controller's element
        if (!this.element.contains(event.target)) {
            return
        }

        // Check if this is a table frame load (ends with -table)
        if (event.target.id && event.target.id.endsWith('-table')) {
            // Direct table frame load - get state from its script tag
            const tableFrame = event.target
            const stateScript = tableFrame.querySelector('script[type="application/json"]')

            if (!stateScript) {
                console.warn('No state script found in table frame')
                this.paginationFocusPending = null
                this.sortFocusPending = null
                tableFrame.removeAttribute('aria-busy')
                this.setSearchBusy(false)
                return
            }

            try {
                const stateJson = stateScript.textContent
                this.state = this.mergeStateWithPrevious(JSON.parse(stateJson))
                console.log('Grid state updated from table frame:', this.state)

                // Update toolbar UI based on new state
                this.updateToolbar()
                this.setSearchBusy(false)

                // Clear bulk selection when table data changes (pagination, filter, sort)
                this.clearBulkSelection()

                // Capture sticky parameters based on the loaded frame
                this.captureStickyParamsFromFrame(tableFrame)
                this.syncFrameLocation(tableFrame)
                if (this.state.pagination) {
                    const { currentPage, pageCount, count } = this.state.pagination
                    window.KMP_accessibility?.announce(`Page ${currentPage} of ${pageCount} loaded, showing ${count} records.`)
                }
            } catch (e) {
                console.error('Failed to parse grid state from table frame:', e)
                this.paginationFocusPending = null
                this.setSearchBusy(false)
            } finally {
                tableFrame.removeAttribute('aria-busy')
            }
        } else {
            // Outer grid frame loaded - check if it contains an inline table frame with state
            // This happens when dv_grid_content renders with inline data (no nested src)
            this.loadInlineState()
        }
    }

    /**
     * Preserve static metadata across table-only refreshes.
     *
     * @param {object} nextState
     * @returns {object}
     */
    mergeStateWithPrevious(nextState) {
        if (!this.state || !nextState || typeof nextState !== 'object') {
            return nextState
        }

        const merged = { ...nextState }
        const previousColumns = this.state.columns || {}
        const nextColumns = merged.columns || {}
        const previousVisibleColumns = Array.isArray(previousColumns.visible)
            ? previousColumns.visible
            : Object.values(previousColumns.visible || {})
        const nextVisibleColumns = Array.isArray(nextColumns.visible)
            ? nextColumns.visible
            : Object.values(nextColumns.visible || {})
        if (
            (!nextColumns.all || Object.keys(nextColumns.all).length === 0)
            && previousColumns.all
            && Object.keys(previousColumns.all).length > 0
        ) {
            merged.columns = { ...nextColumns, all: previousColumns.all }
        }
        if (
            nextVisibleColumns.length === 0
            && previousVisibleColumns.length > 0
        ) {
            merged.columns = { ...(merged.columns || nextColumns), visible: previousVisibleColumns }
        }

        const previousView = this.state.view || {}
        const nextView = merged.view || {}
        if (
            (!Array.isArray(nextView.available) || nextView.available.length === 0)
            && Array.isArray(previousView.available)
            && previousView.available.length > 0
        ) {
            merged.view = { ...nextView, available: previousView.available }
        }

        // Table-only refreshes (e.g. applying a filter) omit filterOptionsSource-derived
        // dropdown options because filter metadata is only loaded on full page loads.
        // Forward-merge the previously known available filters so source-based dropdowns
        // (which would otherwise disappear and never return) keep their options; fresh
        // active values and any re-sent definitions still win.
        const previousFilters = this.state.filters || {}
        const nextFilters = merged.filters || {}
        const previousAvailable = previousFilters.available
        if (previousAvailable && typeof previousAvailable === 'object') {
            const nextAvailable =
                nextFilters.available && typeof nextFilters.available === 'object'
                    ? nextFilters.available
                    : {}
            merged.filters = {
                ...nextFilters,
                available: { ...previousAvailable, ...nextAvailable },
            }
        }

        return merged
    }

    /**
     * Update toolbar UI based on current state
     */
    updateToolbar() {
        const focused = document.activeElement
        const pillContainer = this.element.querySelector('[data-filter-pills-container]')
        const pillControls = [...(pillContainer?.querySelectorAll('button.grid-view-filter-badge-control') || [])]
        const focusedPillIndex = pillControls.indexOf(focused)
        const wasInFilterMenu = this.element.contains(focused)
            && Boolean(focused?.closest('.dropdown-menu')?.querySelector('[data-filter-nav-container]'))
        const focusedFilter = this.element.contains(focused)
            && focused?.closest('[data-filter-nav-container], [data-filter-panels-container]')
        const focusedId = focusedFilter ? focused.id : null
        const focusedKey = focusedFilter ? focused.dataset.filterKey : null
        // Update all UI elements from state
        this.updateViewTabs()
        this.updateFilterPills()
        this.updateSearchDisplay()
        this.updateFilterCount()
        this.updateFilterDropdownCheckboxes()
        this.updateFilterNavigation()
        this.updateFilterPanels()
        this.updateClearFiltersFooter()
        this.updateColumnPicker()
        this.updatePageSize()
        if (focusedPillIndex !== -1 && !focused.isConnected && document.activeElement === document.body) {
            const controls = [...pillContainer.querySelectorAll('button.grid-view-filter-badge-control')]
            const replacement = controls.find(control => control.dataset.action === focused.dataset.action
                && control.dataset.filterColumn === focused.dataset.filterColumn
                && control.dataset.filterValue === focused.dataset.filterValue)
                || controls[Math.min(focusedPillIndex, controls.length - 1)]
                || this.element.querySelector('[data-filter-button]')
                || (this.hasSearchInputTarget ? this.searchInputTarget : null)
            replacement?.focus({ preventScroll: true })
        }
        if (focusedFilter && !focused.isConnected && document.activeElement === document.body) {
            const replacement = focusedId ? document.getElementById(focusedId)
                : [...this.element.querySelectorAll('[data-filter-nav-item]')]
                    .find(node => node.dataset.filterKey === focusedKey)
            if (replacement && this.element.contains(replacement)) replacement.focus({ preventScroll: true })
        }
        // Clearing filters can hide the focused footer button without removing its DOM node.
        if (wasInFilterMenu && document.activeElement === document.body
            && this.element.querySelector('[data-filter-button]')?.getAttribute('aria-expanded') === 'true') {
            this.element.querySelector('[data-filter-nav-item]')?.focus({ preventScroll: true })
        }
    }

    /** Keep the persistent toolbar control aligned with the effective saved or live row count. */
    updatePageSize() {
        if (!this.hasPageSizeTarget || !this.state?.config?.pageSize) return

        const value = String(this.state.config.pageSize)
        if (!Array.from(this.pageSizeTarget.options).some(option => option.value === value)) {
            this.pageSizeTarget.add(new Option(value, value))
        }
        this.pageSizeTarget.value = value
    }

    /** Change the row count while retaining the current filters, sort and view. */
    changePageSize(event) {
        const pageSize = Number(event.currentTarget.value)
        if (!Number.isInteger(pageSize) || pageSize < 10 || pageSize > 100) return

        this.navigate(this.buildUrl({ limit: pageSize, page: null }))
    }

    /** Remember the actual page returned by a native frame navigation or an edit refresh. */
    syncFrameLocation(frame) {
        const src = frame.getAttribute('src') || frame.dataset.gridSrc
        if (!src) return

        const frameUrl = new URL(src, window.location.origin)
        const currentPage = this.state?.pagination?.currentPage
        if (currentPage) {
            if (currentPage > 1 || frameUrl.searchParams.has('page')) {
                frameUrl.searchParams.set('page', currentPage)
            }
            frameUrl.searchParams.set('limit', this.state.config.pageSize)
        }
        frame.dataset.gridCurrentSrc = frameUrl.pathname + frameUrl.search
        if (!this.syncsBrowserUrl) return

        const browserUrl = new URL(window.location.href)
        browserUrl.search = frameUrl.search
        const nextUrl = browserUrl.pathname + browserUrl.search + browserUrl.hash
        if (nextUrl !== window.location.pathname + window.location.search + window.location.hash) {
            updateUiHistory(nextUrl, { replace: true })
            window.dispatchEvent(new CustomEvent('grid-view:navigated'))
            window.dispatchEvent(new CustomEvent('page-context:sync'))
        }
    }

    /** The last rendered frame URL includes any server pagination correction. */
    currentFrameUrl(frame = this.element.querySelector('turbo-frame[id$="-table"]')) {
        return frame?.dataset.gridCurrentSrc || frame?.getAttribute('src') || frame?.dataset.gridSrc || ''
    }

    /** Detail tab grids own independent query state within the host page. */
    get syncsBrowserUrl() {
        return this.syncUrlValue !== false && !this.element.closest('[role="tabpanel"]')
    }

    /** Build from this grid's query rather than another embedded grid's browser query. */
    currentGridUrl() {
        const url = new URL(window.location.href)
        const frame = this.element.querySelector('turbo-frame[id$="-table"]')
        const frameUrl = this.currentFrameUrl(frame)
        if (!this.syncsBrowserUrl && frameUrl) {
            const source = new URL(frameUrl, window.location.origin)
            if (source.origin !== window.location.origin) return url
            const tab = url.searchParams.get('tab')
            url.search = source.search
            for (const key of ['frame_id', 'member_id', 'branch_id', 'gathering_id']) url.searchParams.delete(key)
            url.searchParams.delete('tab')
            if (tab) url.searchParams.set('tab', tab)
            url.searchParams.set('grid_context', frame.id.replace(/-table$/, ''))
        }
        return url
    }

    /**
     * Toggle search busy indicator in the filter search input.
     */
    setSearchBusy(isBusy) {
        if (this.hasSearchStatusIndicatorTarget) {
            this.searchStatusIndicatorTarget.classList.toggle('d-none', !isBusy)
        }

        if (this.hasSearchInputTarget) {
            this.searchInputTarget.setAttribute('aria-busy', isBusy ? 'true' : 'false')
        }
    }

    /**
     * Update filter pill display
     */
    updateFilterPills() {
        const container = this.element.querySelector('[data-filter-pills-container]')
        if (!container) return

        // Clear existing pills
        container.innerHTML = ''

        // If no filters, hide container
        if (!this.state.filters.active || Object.keys(this.state.filters.active).length === 0) {
            //container.classList.add('d-none')
            return
        }

        container.classList.remove('d-none')

        // Get OR grouping information from state
        const orGroups = this.state.filters.grouping?.orGroups || []

        // Get locked filters from config
        const lockedFilters = this.state.config?.lockedFilters || []

        // Build map of field -> group index for quick lookup
        const fieldToGroup = new Map()
        orGroups.forEach((group, groupIndex) => {
            group.forEach(field => {
                fieldToGroup.set(field, groupIndex)
            })
        })

        // Organize filters by OR groups and multi-value filters
        const groupedFilters = new Map() // groupIndex -> array of {column, value} objects
        const ungroupedFilters = [] // Filters not in any OR group
        let nextAutoGroupIndex = orGroups.length // Start auto-group indices after explicit OR groups

        Object.entries(this.state.filters.active).forEach(([column, values]) => {
            const valueArray = Array.isArray(values) ? values : [values]

            // Check direct match or date range base field match (e.g., expires_on_end matches expires_on)
            let groupIndex = null
            if (fieldToGroup.has(column)) {
                groupIndex = fieldToGroup.get(column)
            } else {
                // Try matching date range suffixes (_start, _end) to base field
                const baseField = column.replace(/_(start|end)$/, '')
                if (baseField !== column && fieldToGroup.has(baseField)) {
                    groupIndex = fieldToGroup.get(baseField)
                }
            }

            if (groupIndex !== null) {
                // This filter is part of an explicit expression-based OR group
                if (!groupedFilters.has(groupIndex)) {
                    groupedFilters.set(groupIndex, [])
                }
                valueArray.forEach(value => {
                    groupedFilters.get(groupIndex).push({ column, value })
                })
            } else if (valueArray.length > 1) {
                // Multiple values for same field (IN clause) - create implicit OR group
                const autoGroupIndex = `auto-${nextAutoGroupIndex++}`
                groupedFilters.set(autoGroupIndex, [])
                valueArray.forEach(value => {
                    groupedFilters.get(autoGroupIndex).push({ column, value })
                })
            } else {
                // Single value, not part of OR group
                ungroupedFilters.push({ column, value: valueArray[0] })
            }
        })

        // Render ungrouped filters first
        ungroupedFilters.forEach(({ column, value }) => {
            const isLocked = this.isFilterLocked(column, lockedFilters)
            const pill = this.createFilterPill(column, value, isLocked)
            container.appendChild(pill)
        })

        // Render OR groups with visual indicators
        groupedFilters.forEach((filters, groupIndex) => {
            if (filters.length === 0) return

            const sharedColumn = filters.every(filter => filter.column === filters[0].column)
                ? filters[0].column : null
            const groupLabel = sharedColumn ? this.getFilterColumnLabel(sharedColumn) : 'Match any'
            const groupWrapper = document.createElement('div')
            groupWrapper.className = 'grid-view-filter-group'
            groupWrapper.setAttribute('data-or-group', groupIndex)
            groupWrapper.setAttribute('role', 'group')
            groupWrapper.setAttribute('aria-label', sharedColumn
                ? `${groupLabel}: match any selected value` : 'Match any of these filters')

            const label = document.createElement('span')
            label.className = 'grid-view-filter-group-label'
            label.textContent = `${groupLabel}:`
            groupWrapper.appendChild(label)

            const options = document.createElement('div')
            options.className = 'grid-view-filter-group-options'

            filters.forEach((filterData, index) => {
                const option = document.createElement('span')
                option.className = 'grid-view-filter-option'

                // Keep each connector with the following choice when the group wraps.
                if (index > 0) {
                    const orIndicator = document.createElement('span')
                    orIndicator.className = 'grid-view-filter-or'
                    orIndicator.textContent = 'OR'
                    option.appendChild(orIndicator)
                }

                const isLocked = this.isFilterLocked(filterData.column, lockedFilters)
                const pill = this.createFilterPill(filterData.column, filterData.value, isLocked, !sharedColumn)
                option.appendChild(pill)
                options.appendChild(option)
            })

            groupWrapper.appendChild(options)
            container.appendChild(groupWrapper)
        })
    }

    /**
     * Create a filter pill element
     * 
     * @param {string} column - The filter column key
     * @param {string} value - The filter value
     * @param {boolean} isLocked - Whether this filter is locked (cannot be removed)
     * @param {boolean} showColumnLabel - Omit repeated field labels within a named same-field group.
     */
    createFilterPill(column, value, isLocked = false, showColumnLabel = true) {
        const badge = document.createElement('span')
        badge.className = 'badge d-inline-flex align-items-center gap-1 grid-view-filter-badge'
        badge.setAttribute('data-filter-badge', '')

        if (isLocked) {
            badge.setAttribute('data-filter-locked', 'true')
        }

        // Get the label for this value from filters metadata
        const valueLabel = this.getFilterValueLabel(column, value)
        const columnLabel = this.getFilterColumnLabel(column)

        const textSpan = document.createElement('span')
        textSpan.className = 'grid-view-filter-badge-text'
        if (showColumnLabel) textSpan.appendChild(document.createTextNode(`${columnLabel}: `))
        const valueSpan = document.createElement('strong')
        valueSpan.textContent = valueLabel
        textSpan.appendChild(valueSpan)
        badge.appendChild(textSpan)

        // Only add remove button if filter is not locked
        if (!isLocked) {
            const removeBtn = document.createElement('button')
            removeBtn.type = 'button'
            removeBtn.className = 'btn btn-link p-0 m-0 text-decoration-none d-flex align-items-center justify-content-center grid-view-filter-badge-control'
            removeBtn.setAttribute('aria-label', `Remove filter ${columnLabel}: ${valueLabel}`)
            removeBtn.setAttribute('data-action', 'click->grid-view#removeFilter')
            removeBtn.setAttribute('data-filter-column', column)
            removeBtn.setAttribute('data-filter-value', value)

            const icon = createIcon('x', { class: '' })
            icon.setAttribute('aria-hidden', 'true')
            removeBtn.appendChild(icon)

            badge.appendChild(removeBtn)
        } else {
            const lockedDescription = document.createElement('span')
            lockedDescription.className = 'visually-hidden'
            lockedDescription.textContent = '. Locked filter; cannot be removed.'
            badge.appendChild(lockedDescription)

            const lockIndicator = document.createElement('span')
            lockIndicator.className = 'd-flex align-items-center justify-content-center grid-view-filter-badge-control'
            lockIndicator.setAttribute('title', 'This filter cannot be removed')
            lockIndicator.setAttribute('aria-hidden', 'true')

            const lockIcon = createIcon('lock', { class: '' })
            lockIcon.setAttribute('aria-hidden', 'true')
            lockIndicator.appendChild(lockIcon)
            badge.appendChild(lockIndicator)
        }

        return badge
    }

    /**
     * Get filter column label from metadata
     */
    getFilterColumnLabel(column) {
        if (this.state.filters.available && this.state.filters.available[column]) {
            return this.state.filters.available[column].label
        }
        return this.formatColumnName(column)
    }

    /**
     * Get filter value label from metadata
     */
    getFilterValueLabel(column, value) {
        if (this.state.filters.available && this.state.filters.available[column]) {
            const filterMeta = this.state.filters.available[column]

            // For date range filters, just return the value (it's already a formatted date)
            if (filterMeta.type === 'date-range-start' || filterMeta.type === 'date-range-end') {
                return value
            }

            // For dropdown filters, look up the option label
            const options = filterMeta.options
            if (options) {
                const option = options.find(opt => opt.value === value)
                if (option) {
                    return option.label
                }
            }
        }
        return value
    }

    /**
     * Escape HTML for safe insertion
     */
    escapeHtml(text) {
        const div = document.createElement('div')
        div.textContent = text
        return div.innerHTML
    }

    /**
     * Format column name for display
     */
    formatColumnName(column) {
        // Simple title case formatting
        return column.split('_').map(word =>
            word.charAt(0).toUpperCase() + word.slice(1)
        ).join(' ')
    }

    /**
     * Update search display
     */
    updateSearchDisplay() {
        const container = this.element.querySelector('[data-filter-pills-container]')
        if (!container) return

        // Update search input value
        if (this.hasSearchInputTarget) {
            this.searchInputTarget.value = this.state.search || ''
        }

        // Remove existing search badge if present
        const existingSearchBadge = container.querySelector('[data-search-badge]')
        if (existingSearchBadge) {
            existingSearchBadge.remove()
        }

        // If search is active, create and insert search badge as first element
        if (this.state.search) {
            const searchBadge = this.createSearchBadge(this.state.search)
            container.insertBefore(searchBadge, container.firstChild)
        }
    }

    /**
     * Create a search badge element
     */
    createSearchBadge(searchTerm) {
        const badge = document.createElement('span')
        badge.className = 'badge d-inline-flex align-items-center gap-1 grid-view-filter-badge'
        badge.setAttribute('data-search-badge', '')

        const textSpan = document.createElement('span')
        textSpan.className = 'grid-view-filter-badge-text'
        textSpan.appendChild(document.createTextNode('Search: '))
        const valueSpan = document.createElement('strong')
        valueSpan.setAttribute('data-search-text', '')
        valueSpan.textContent = searchTerm
        textSpan.appendChild(valueSpan)
        badge.appendChild(textSpan)

        const removeBtn = document.createElement('button')
        removeBtn.type = 'button'
        removeBtn.className = 'btn btn-link p-0 m-0 text-decoration-none d-flex align-items-center justify-content-center grid-view-filter-badge-control'
        removeBtn.setAttribute('aria-label', 'Remove search')
        removeBtn.setAttribute('data-action', 'click->grid-view#clearSearch')

        const icon = createIcon('x', { class: '' })
        icon.setAttribute('aria-hidden', 'true')
        removeBtn.appendChild(icon)

        badge.appendChild(removeBtn)

        return badge
    }

    /**
     * Update filter count badge
     */
    updateFilterCount() {
        // Find the filter button (it has a Filter icon and text)
        const filterButton = Array.from(this.element.querySelectorAll('button'))
            .find(btn => btn.textContent.includes('Filter') && btn.querySelector('kmp-icon[name="filter"]'))

        if (!filterButton) return

        // Calculate active filter count (matching PHP logic)
        let activeCount = 0

        // Count search as 1 filter if present
        if (this.state.search) {
            activeCount++
        }

        // Count each active filter value
        if (this.state.filters && this.state.filters.active) {
            Object.values(this.state.filters.active).forEach(values => {
                activeCount += Array.isArray(values) ? values.length : 1
            })
        }

        // Find or create badge
        let badge = filterButton.querySelector('.badge')

        if (activeCount > 0) {
            if (!badge) {
                // Create badge if it doesn't exist
                badge = document.createElement('span')
                badge.className = 'badge bg-primary rounded-circle'
                filterButton.appendChild(badge)
            }
            badge.textContent = activeCount
        } else {
            // Remove badge if count is 0
            if (badge) {
                badge.remove()
            }
        }
    }

    /**
     * Update filter dropdown checkboxes to match current state
     * (This is now mostly redundant since we rebuild the panels,
     * but keeping it for any dynamic checkbox updates)
     */
    updateFilterDropdownCheckboxes() {
        if (!this.state.filters || !this.state.filters.active) return

        // Get all filter checkboxes and sync their state
        const checkboxes = this.element.querySelectorAll('[data-filter-column][type="checkbox"]')

        checkboxes.forEach(checkbox => {
            const column = checkbox.dataset.filterColumn
            const value = checkbox.value

            // Check if this filter value is active in the current state
            const activeValues = this.state.filters.active[column]
            let isActive = false

            if (activeValues !== undefined) {
                if (Array.isArray(activeValues)) {
                    isActive = activeValues.some(activeValue => String(activeValue) === String(value))
                } else {
                    isActive = String(activeValues) === String(value)
                }
            }

            checkbox.checked = isActive
        })
    }

    /**
     * Update view tabs from state
     */
    updateViewTabs() {
        const container = this.element.querySelector('[data-view-tabs-container]')
        if (!container) return
        let actions = this.element.querySelector('[data-view-actions-container]')
        if (!actions) {
            actions = document.createElement('div')
            actions.dataset.viewActionsContainer = ''
            actions.className = 'dropdown flex-shrink-0 mb-1'
            container.after(actions)
        }
        const focusedControl = document.activeElement
        const restoreFocus = container.contains(focusedControl) || actions.contains(focusedControl)
        const focusedTab = focusedControl?.closest('li.nav-item')?.querySelector('[role="tab"]')
            || container.querySelector('[role="tab"][aria-selected="true"]')
        const focusedViewId = focusedTab?.dataset.viewId || ''
        const restoreMenuButton = focusedControl?.matches('[data-bs-toggle="dropdown"]')
        actions.querySelectorAll('[data-bs-toggle="dropdown"]').forEach(button => {
            window.bootstrap?.Dropdown?.getInstance(button)?.dispose()
        })
        actions.replaceChildren()
        actions.hidden = true

        // Check if we should show "All" tab (marker present means DON'T show it)
        const showAllTab = !this.element.querySelector('[data-no-all-tab]')

        // Find the marker element to preserve it
        const markerElement = container.querySelector('[data-no-all-tab]')?.closest('li')

        // Clear existing tabs except the configuration marker.
        container.querySelectorAll('li').forEach(li => {
            if (li !== markerElement) {
                li.remove()
            }
        })

        // Add "All" tab if enabled
        if (showAllTab) {
            const allTab = this.createViewTab('All', null, !this.state.view.currentId, false, false)
            container.appendChild(allTab)
        }

        // Add user views
        if (this.state.view.available && Array.isArray(this.state.view.available)) {
            this.state.view.available.forEach(view => {
                const isActive = (this.state.view.currentId == view.id)
                const isPreferred = view.isPreferred || view.isUserDefault || false
                const canManage = view.canManage !== false
                const count = view.count || null
                const viewTab = this.createViewTab(
                    view.name, view.id, isActive, isPreferred, canManage, count, view.countLabel || '',
                )
                container.appendChild(viewTab)
            })
        }

        const tabs = [...container.querySelectorAll('[role="tab"]')]
        const activeTab = tabs.find(tab => tab.getAttribute('aria-selected') === 'true') || tabs[0]
        const dropdown = activeTab?.closest('li')?.querySelector('[data-bs-toggle="dropdown"]')
        const menu = activeTab?.closest('li')?.querySelector('.dropdown-menu')
        if (dropdown && menu) {
            activeTab.classList.remove('split-tab-left')
            dropdown.className = 'btn btn-outline-secondary'
            dropdown.style.removeProperty('padding-left')
            dropdown.style.removeProperty('padding-right')
            dropdown.innerHTML = ''
            dropdown.append(createIcon('settings'))
            actions.append(dropdown, menu)
            actions.hidden = false
        }
        const frame = this.element.querySelector('turbo-frame[id$="-table"]')
        if (frame && activeTab) {
            frame.setAttribute('role', 'tabpanel')
            frame.setAttribute('aria-labelledby', activeTab.id)
            if (!frame.hasAttribute('tabindex')) frame.setAttribute('tabindex', '0')
        }
        if (restoreFocus) {
            const tab = tabs.find(node => (node.dataset.viewId || '') === focusedViewId) || activeTab
            const menuButton = restoreMenuButton && actions.querySelector('[data-bs-toggle="dropdown"]')
            tabs.forEach(node => { node.tabIndex = node === tab ? 0 : -1 })
            const focusTarget = menuButton || tab
            focusTarget?.focus({ preventScroll: true })
        }
    }

    /**
     * Append a view's count badge. When wording is supplied, screen readers hear it
     * instead of the bare number.
     * @param {HTMLElement} tab Tab button
     * @param {number|null} count Count to display
     * @param {string} countLabel Optional screen-reader wording for the count
     */
    appendViewCount(tab, count, countLabel = '') {
        if (count === null || count === undefined) return
        tab.appendChild(document.createTextNode(' '))
        const badge = document.createElement('span')
        badge.className = 'badge bg-secondary ms-1'
        badge.textContent = count
        tab.appendChild(badge)
        if (countLabel) {
            badge.setAttribute('aria-hidden', 'true')
            const label = document.createElement('span')
            label.className = 'visually-hidden'
            label.textContent = ` (${countLabel})`
            tab.appendChild(label)
        }
    }

    /** Move focus between saved tabs; Enter and Space activate the focused native button. */
    handleViewTabKeydown(event) {
        const tab = event.target.closest('[role="tab"]')
        const container = tab?.closest('[data-view-tabs-container]')
        if (!container || !this.element.contains(container) || event.altKey || event.ctrlKey || event.metaKey) return
        const tabs = [...container.querySelectorAll('[role="tab"]')]
        const index = tabs.indexOf(tab)
        let nextIndex
        switch (event.key) {
            case 'ArrowRight': nextIndex = (index + 1) % tabs.length; break
            case 'ArrowLeft': nextIndex = (index - 1 + tabs.length) % tabs.length; break
            case 'Home': nextIndex = 0; break
            case 'End': nextIndex = tabs.length - 1; break
            default: return
        }
        event.preventDefault()
        tabs.forEach((node, i) => { node.tabIndex = i === nextIndex ? 0 : -1 })
        tabs[nextIndex]?.focus()
    }

    /**
     * Create a view tab element
     * @param {string} name Tab name
     * @param {string|null} viewId View ID (null for 'All' tab)
     * @param {boolean} isActive Is this the active tab
     * @param {boolean} isPreferred Is this the preferred (default) view
     * @param {boolean} canManage Can this view be managed
     * @param {number|null} count Optional count for badge display
     * @param {string} countLabel Optional screen-reader wording for the count
     */
    createViewTab(name, viewId, isActive, isPreferred, canManage, count = null, countLabel = '') {
        const li = document.createElement('li')
        li.className = 'nav-item'
        li.setAttribute('role', 'presentation')

        if (isActive && canManage && viewId) {
            // Active tab with dropdown
            const btnGroup = document.createElement('div')
            btnGroup.className = 'btn-group'
            btnGroup.setAttribute('role', 'presentation')
            btnGroup.style.marginBottom = '-1px'

            const mainBtn = document.createElement('button')
            mainBtn.type = 'button'
            mainBtn.className = 'nav-link active split-tab-left'
            mainBtn.setAttribute('role', 'tab')
            mainBtn.setAttribute('aria-selected', 'true')

            if (viewId) {
                mainBtn.setAttribute('data-action', 'click->grid-view#switchView')
                mainBtn.setAttribute('data-view-id', viewId)
            } else {
                mainBtn.setAttribute('data-action', 'click->grid-view#showAll')
            }

            mainBtn.textContent = name
            this.appendViewCount(mainBtn, count, countLabel)
            if (isPreferred) {
                const star = createIcon('star-circle', { class: 'text-warning' })
                star.style.fontSize = '0.75rem'
                mainBtn.appendChild(document.createTextNode(' '))
                mainBtn.appendChild(star)
            }

            const dropdownBtn = document.createElement('button')
            dropdownBtn.type = 'button'
            dropdownBtn.className = 'nav-link active dropdown-toggle dropdown-toggle-split split-tab-right'
            dropdownBtn.setAttribute('data-bs-toggle', 'dropdown')
            dropdownBtn.setAttribute('aria-expanded', 'false')
            dropdownBtn.style.cssText = 'padding-left: 5px; padding-right: 5px;'
            dropdownBtn.innerHTML = '<span class="visually-hidden">Toggle Dropdown</span>'

            const dropdownMenu = document.createElement('ul')
            dropdownMenu.className = 'dropdown-menu'

            if (viewId && canManage) {
                // Update View
                const updateItem = document.createElement('li')
                updateItem.innerHTML = `
                    <button type="button" class="dropdown-item" data-action="click->grid-view#updateView">
                        <kmp-icon name="repeat" class="me-2" aria-hidden="true"></kmp-icon> Update View
                    </button>
                `
                dropdownMenu.appendChild(updateItem)
            }

            // Set/Clear Default
            const defaultItem = document.createElement('li')
            if (isPreferred) {
                defaultItem.innerHTML = `
                    <button type="button" class="dropdown-item" data-action="click->grid-view#clearDefault">
                        <kmp-icon name="star-circle" class="me-2" aria-hidden="true"></kmp-icon> Remove as Default
                    </button>
                `
            } else {
                defaultItem.innerHTML = `
                    <button type="button" class="dropdown-item" data-action="click->grid-view#setDefault">
                        <kmp-icon name="star" class="me-2" aria-hidden="true"></kmp-icon> Set as Default
                    </button>
                `
            }
            dropdownMenu.appendChild(defaultItem)

            if (viewId && canManage) {
                // Divider
                const divider = document.createElement('li')
                divider.innerHTML = '<hr class="dropdown-divider">'
                dropdownMenu.appendChild(divider)

                // Delete View
                const deleteItem = document.createElement('li')
                deleteItem.innerHTML = `
                    <button type="button" class="dropdown-item text-danger" data-action="click->grid-view#deleteView">
                        <kmp-icon name="trash" class="me-2" aria-hidden="true"></kmp-icon> Delete View
                    </button>
                `
                dropdownMenu.appendChild(deleteItem)
            }

            btnGroup.appendChild(mainBtn)
            btnGroup.appendChild(dropdownBtn)
            btnGroup.appendChild(dropdownMenu)
            li.appendChild(btnGroup)
        } else if (isActive && !canManage && viewId) {
            // Active system view with limited dropdown
            const btnGroup = document.createElement('div')
            btnGroup.className = 'btn-group'
            btnGroup.setAttribute('role', 'presentation')
            btnGroup.style.marginBottom = '-1px'

            const mainBtn = document.createElement('button')
            mainBtn.type = 'button'
            mainBtn.className = 'nav-link active split-tab-left'
            mainBtn.setAttribute('role', 'tab')
            mainBtn.setAttribute('aria-selected', 'true')
            mainBtn.textContent = name
            this.appendViewCount(mainBtn, count, countLabel)

            if (isPreferred) {
                const star = createIcon('star-circle', { class: 'text-warning' })
                star.style.fontSize = '0.75rem'
                mainBtn.appendChild(document.createTextNode(' '))
                mainBtn.appendChild(star)
            }

            const dropdownBtn = document.createElement('button')
            dropdownBtn.type = 'button'
            dropdownBtn.className = 'nav-link active dropdown-toggle dropdown-toggle-split split-tab-right'
            dropdownBtn.setAttribute('data-bs-toggle', 'dropdown')
            dropdownBtn.setAttribute('aria-expanded', 'false')
            dropdownBtn.style.cssText = 'padding-left: 5px; padding-right: 5px;'
            dropdownBtn.innerHTML = '<span class="visually-hidden">Toggle Dropdown</span>'

            const dropdownMenu = document.createElement('ul')
            dropdownMenu.className = 'dropdown-menu'

            const defaultItem = document.createElement('li')
            if (isPreferred) {
                defaultItem.innerHTML = `
                    <button type="button" class="dropdown-item" data-action="click->grid-view#clearDefault">
                        <kmp-icon name="star-circle" class="me-2" aria-hidden="true"></kmp-icon> Remove as Default
                    </button>
                `
            } else {
                defaultItem.innerHTML = `
                    <button type="button" class="dropdown-item" data-action="click->grid-view#setDefault">
                        <kmp-icon name="star" class="me-2" aria-hidden="true"></kmp-icon> Set as Default
                    </button>
                `
            }
            dropdownMenu.appendChild(defaultItem)

            btnGroup.appendChild(mainBtn)
            btnGroup.appendChild(dropdownBtn)
            btnGroup.appendChild(dropdownMenu)
            li.appendChild(btnGroup)
        } else {
            // Inactive view or the All tab, which has no saved default to manage.
            const btn = document.createElement('button')
            btn.type = 'button'
            btn.className = isActive ? 'nav-link active' : 'nav-link'
            btn.setAttribute('role', 'tab')
            btn.setAttribute('aria-selected', String(isActive))

            if (viewId) {
                btn.setAttribute('data-action', 'click->grid-view#switchView')
                btn.setAttribute('data-view-id', viewId)
            } else {
                btn.setAttribute('data-action', 'click->grid-view#showAll')
            }

            btn.textContent = name
            this.appendViewCount(btn, count, countLabel)
            if (isPreferred) {
                const star = createIcon('star-circle', { class: 'text-warning' })
                star.style.fontSize = '0.75rem'
                btn.appendChild(document.createTextNode(' '))
                btn.appendChild(star)
            }

            li.appendChild(btn)
        }

        const tab = li.querySelector('[role="tab"]')
        const frame = this.element.querySelector('turbo-frame[id$="-table"]')
        tab.tabIndex = isActive ? 0 : -1
        if (frame) {
            tab.id = `${frame.id}-view-${encodeURIComponent(String(viewId || 'all'))}`
            tab.setAttribute('aria-controls', frame.id)
        }
        if (viewId) {
            tab.dataset.viewId = viewId
            tab.dataset.action = 'click->grid-view#switchView'
        }
        if (isPreferred) {
            const defaultLabel = document.createElement('span')
            defaultLabel.className = 'visually-hidden'
            defaultLabel.textContent = ' (Default view)'
            tab.appendChild(defaultLabel)
        }
        const menuButton = li.querySelector('[data-bs-toggle="dropdown"]')
        if (menuButton) menuButton.setAttribute('aria-label', `View options: ${name}`)

        return li
    }

    /**
     * Build the shared filter-menu items used by navigation and panels.
     */
    buildFilterItems() {
        // Group date range filters by base field
        const filterGroups = new Map()
        const standaloneFilters = []

        Object.entries(this.state.filters.available || {}).forEach(([key, meta]) => {
            if (meta.showInFilterMenu === false) return

            if (meta.type === 'date-range-start' || meta.type === 'date-range-end') {
                const baseField = meta.baseField || key.replace(/_start$|_end$/, '')
                if (!filterGroups.has(baseField)) {
                    filterGroups.set(baseField, {
                        baseField,
                        label: meta.label.replace(' (after)', '').replace(' (before)', ''),
                        filters: []
                    })
                }
                filterGroups.get(baseField).filters.push({ key, meta })
            } else {
                standaloneFilters.push({ key, meta })
            }
        })

        // Build array of all filters (standalone + grouped date ranges)
        return [
            ...standaloneFilters.map(({ key, meta }) => ({ key, label: meta.label, type: 'dropdown', meta })),
            ...Array.from(filterGroups.values()).map(group => ({
                key: group.baseField,
                label: group.label,
                type: 'date-range',
                group
            }))
        ]
    }

    /**
     * Update filter navigation (left side filter tabs)
     */
    updateFilterNavigation() {
        const container = this.element.querySelector('[data-filter-nav-container]')
        if (!container) return
        container.setAttribute('role', 'group')
        container.setAttribute('aria-label', 'Filter fields')

        container.innerHTML = ''

        if (!this.state.filters.available) return

        const allFilterItems = this.buildFilterItems()

        if (allFilterItems.length === 0) return

        // Determine which filter should be active (preserve user's selection or default to first)
        const firstFilterKey = allFilterItems[0].key
        const activeKey = this.activeFilterKey && allFilterItems.some(item => item.key === this.activeFilterKey)
            ? this.activeFilterKey
            : firstFilterKey

        // Update activeFilterKey to the determined value
        this.activeFilterKey = activeKey

        allFilterItems.forEach((item) => {
            let activeCount = 0

            if (item.type === 'date-range') {
                // Count active date range filters
                item.group.filters.forEach(({ key }) => {
                    if (this.state.filters.active[key]) activeCount++
                })
            } else {
                // Count active dropdown filters
                const activeValues = this.state.filters.active?.[item.key] || []
                const activeArray = Array.isArray(activeValues) ? activeValues : [activeValues]
                activeCount = activeArray.filter(v => v !== null && v !== undefined && v !== '').length
            }

            const button = document.createElement('button')
            button.type = 'button'
            button.className = `list-group-item list-group-item-action d-flex justify-content-between align-items-center${item.key === activeKey ? ' active' : ''}`
            button.setAttribute('data-filter-key', item.key)
            button.setAttribute('data-filter-type', item.type)
            button.setAttribute('data-filter-nav-item', '')
            button.setAttribute('aria-pressed', String(item.key === activeKey))
            button.setAttribute('data-action', 'click->grid-view#selectFilter')

            const label = document.createElement('span')
            label.textContent = item.label
            button.appendChild(label)

            if (activeCount > 0) {
                const badge = document.createElement('span')
                badge.className = 'badge bg-primary rounded-pill'
                badge.textContent = activeCount
                button.appendChild(badge)
            }

            container.appendChild(button)
        })
    }

    /**
     * Update filter panels (right side filter options)
     */
    updateFilterPanels() {
        const container = this.element.querySelector('[data-filter-panels-container]')
        if (!container) return

        container.innerHTML = ''

        if (!this.state.filters.available) return

        // Get locked filters from config
        const lockedFilters = this.state.config?.lockedFilters || []

        const allFilterItems = this.buildFilterItems()

        if (allFilterItems.length === 0) return

        // Use the same active key logic as navigation
        const firstFilterKey = allFilterItems[0].key
        const activeKey = this.activeFilterKey && allFilterItems.some(item => item.key === this.activeFilterKey)
            ? this.activeFilterKey
            : firstFilterKey

        allFilterItems.forEach((item) => {
            const panel = document.createElement('div')
            panel.className = item.key === activeKey ? '' : 'd-none'
            panel.setAttribute('data-filter-key', item.key)
            panel.setAttribute('data-filter-panel', '')

            const innerDiv = document.createElement('div')
            innerDiv.className = 'px-3 py-3 border-bottom'

            if (item.type === 'date-range') {
                // Render date range panel with From/To inputs
                const startFilter = item.group.filters.find(f => f.meta.type === 'date-range-start')
                const endFilter = item.group.filters.find(f => f.meta.type === 'date-range-end')
                const startValue = startFilter ? (this.state.filters.active[startFilter.key] || '') : ''
                const endValue = endFilter ? (this.state.filters.active[endFilter.key] || '') : ''
                const activeCount = (startValue ? 1 : 0) + (endValue ? 1 : 0)

                // Check if this date range filter is locked
                const isLocked = this.isFilterLocked(item.key, lockedFilters)

                const headerDiv = document.createElement('div')
                headerDiv.className = 'd-flex justify-content-between align-items-center mb-1'

                const title = document.createElement('strong')
                title.textContent = item.label
                if (isLocked) {
                    const lockIcon = createIcon('lock', { class: 'ms-2' })
                    lockIcon.style.cssText = 'font-size: 0.75rem; opacity: 0.5;'
                    lockIcon.setAttribute('title', 'This filter is locked and cannot be changed')
                    title.appendChild(lockIcon)
                }
                headerDiv.appendChild(title)

                if (activeCount > 0) {
                    const countText = document.createElement('small')
                    countText.className = 'text-muted'
                    countText.textContent = `${activeCount} selected`
                    headerDiv.appendChild(countText)
                }

                innerDiv.appendChild(headerDiv)

                const helpText = document.createElement('div')
                helpText.className = 'text-muted small mb-3'
                helpText.textContent = isLocked ? 'This filter is locked' : 'Select date range'
                innerDiv.appendChild(helpText)

                // Create row for From/To inputs
                const row = document.createElement('div')
                row.className = 'row g-2'

                // From date
                if (startFilter) {
                    const fromCol = document.createElement('div')
                    fromCol.className = 'col-12'

                    const fromLabel = document.createElement('label')
                    fromLabel.className = 'form-label small text-muted'
                    fromLabel.textContent = 'From'
                    fromCol.appendChild(fromLabel)

                    const fromInput = document.createElement('input')
                    fromInput.type = 'date'
                    fromInput.id = `${this.state.config.gridKey || 'grid'}-filter-${startFilter.key}`
                    fromLabel.htmlFor = fromInput.id
                    fromInput.className = 'form-control'
                    fromInput.value = startValue
                    fromInput.setAttribute('data-filter-column', startFilter.key)
                    if (isLocked) {
                        fromInput.disabled = true
                        fromInput.setAttribute('title', 'This filter is locked and cannot be changed')
                    } else {
                        fromInput.setAttribute('data-action', 'change->grid-view#updateDateRangeFilter')
                    }
                    fromCol.appendChild(fromInput)

                    row.appendChild(fromCol)
                }

                // To date
                if (endFilter) {
                    const toCol = document.createElement('div')
                    toCol.className = 'col-12'

                    const toLabel = document.createElement('label')
                    toLabel.className = 'form-label small text-muted'
                    toLabel.textContent = 'To'
                    toCol.appendChild(toLabel)

                    const toInput = document.createElement('input')
                    toInput.type = 'date'
                    toInput.id = `${this.state.config.gridKey || 'grid'}-filter-${endFilter.key}`
                    toLabel.htmlFor = toInput.id
                    toInput.className = 'form-control'
                    toInput.value = endValue
                    toInput.setAttribute('data-filter-column', endFilter.key)
                    if (isLocked) {
                        toInput.disabled = true
                        toInput.setAttribute('title', 'This filter is locked and cannot be changed')
                    } else {
                        toInput.setAttribute('data-action', 'change->grid-view#updateDateRangeFilter')
                    }
                    toCol.appendChild(toInput)

                    row.appendChild(toCol)
                }

                innerDiv.appendChild(row)

            } else {
                // Render dropdown panel with checkboxes
                const activeValues = this.state.filters.active?.[item.key] || []
                const activeArray = Array.isArray(activeValues) ? activeValues : [activeValues]
                const activeFiltered = activeArray.filter(v => v !== null && v !== undefined && v !== '')
                const activeCount = activeFiltered.length

                // Check if this filter is locked
                const isLocked = this.isFilterLocked(item.key, lockedFilters)

                const headerDiv = document.createElement('div')
                headerDiv.className = 'd-flex justify-content-between align-items-center mb-1'

                const title = document.createElement('strong')
                title.textContent = item.label
                if (isLocked) {
                    const lockIcon = createIcon('lock', { class: 'ms-2' })
                    lockIcon.style.cssText = 'font-size: 0.75rem; opacity: 0.5;'
                    lockIcon.setAttribute('title', 'This filter is locked and cannot be changed')
                    title.appendChild(lockIcon)
                }
                headerDiv.appendChild(title)

                if (activeCount > 0) {
                    const countText = document.createElement('small')
                    countText.className = 'text-muted'
                    countText.textContent = `${activeCount} selected`
                    headerDiv.appendChild(countText)
                }

                innerDiv.appendChild(headerDiv)

                const helpText = document.createElement('div')
                helpText.className = 'text-muted small mb-2'
                helpText.textContent = isLocked ? 'This filter is locked' : 'Choose one or more options'
                innerDiv.appendChild(helpText)

                // Add checkboxes for each option
                item.meta.options.forEach(option => {
                    const isChecked = activeFiltered.some(
                        activeValue => String(activeValue) === String(option.value)
                    )

                    const formCheck = document.createElement('div')
                    formCheck.className = 'form-check mb-1'

                    const checkbox = document.createElement('input')
                    checkbox.className = 'form-check-input'
                    checkbox.type = 'checkbox'
                    checkbox.id = `filter_${item.key}_${option.value}`
                    checkbox.value = option.value
                    checkbox.checked = isChecked
                    checkbox.setAttribute('data-filter-column', item.key)
                    if (isLocked) {
                        checkbox.disabled = true
                        checkbox.setAttribute('title', 'This filter is locked and cannot be changed')
                    } else {
                        checkbox.setAttribute('data-action', 'change->grid-view#toggleFilter')
                    }

                    const label = document.createElement('label')
                    label.className = 'form-check-label'
                    if (isLocked) {
                        label.classList.add('text-muted')
                    }
                    label.htmlFor = checkbox.id
                    label.textContent = option.label

                    formCheck.appendChild(checkbox)
                    formCheck.appendChild(label)
                    innerDiv.appendChild(formCheck)
                })
            }

            panel.appendChild(innerDiv)
            container.appendChild(panel)
        })
    }

    /**
     * Update clear filters footer visibility
     */
    updateClearFiltersFooter() {
        const container = this.element.querySelector('[data-clear-filters-container]')
        if (!container) return

        const hasSearch = this.state.search && this.state.search.trim() !== ''
        const hasFilters = this.state.filters.active && Object.keys(this.state.filters.active).length > 0

        if (hasSearch || hasFilters) {
            container.style.display = ''
        } else {
            container.style.display = 'none'
        }
    }

    /**
     * Update column picker modal
     */
    updateColumnPicker() {
        const container = this.element.querySelector('[data-column-list-container]')
        if (!container) return

        container.innerHTML = ''

        if (!this.state.columns || !this.state.columns.all) return

        // Normalize columns.visible to array (handle both array and object formats from PHP)
        const visibleColumns = Array.isArray(this.state.columns.visible)
            ? this.state.columns.visible
            : Object.values(this.state.columns.visible)

        // Build ordered list: visible first, then remaining
        const orderedColumns = []
        const orderedKeys = []

        // Add visible columns first
        visibleColumns.forEach(key => {
            if (this.state.columns.all[key]) {
                orderedColumns.push({ key, ...this.state.columns.all[key] })
                orderedKeys.push(key)
            }
        })

        // Add remaining columns
        Object.entries(this.state.columns.all).forEach(([key, column]) => {
            if (!orderedKeys.includes(key)) {
                orderedColumns.push({ key, ...column })
            }
        })

        // Create list items
        orderedColumns.forEach(column => {
            // Skip columns that are not intended for table display.
            if (column.exportOnly || column.filterOnly) return

            const isVisible = visibleColumns.includes(column.key)
            const isRequired = column.required || false

            const item = document.createElement('div')
            item.className = `list-group-item d-flex align-items-center gap-2${!isVisible ? ' list-group-item-secondary' : ''}`
            item.setAttribute('data-sortable-list-target', 'item')
            item.setAttribute('data-column-key', column.key)
            if (isRequired) {
                item.setAttribute('data-column-required', 'true')
            }
            item.draggable = true
            item.tabIndex = -1
            item.setAttribute('data-action', `dragstart->sortable-list#dragStart
                dragover->sortable-list#dragOver
                dragenter->sortable-list#dragEnter
                dragleave->sortable-list#dragLeave
                drop->sortable-list#drop
                dragend->sortable-list#dragEnd`)

            // Drag handle
            const dragHandle = document.createElement('span')
            dragHandle.className = 'drag-handle me-2'
            dragHandle.style.cursor = 'move'
            dragHandle.setAttribute('aria-hidden', 'true')
            dragHandle.innerHTML = '<kmp-icon name="grip-vertical"  aria-hidden="true"></kmp-icon>'
            item.appendChild(dragHandle)

            // Checkbox
            const checkbox = document.createElement('input')
            checkbox.className = 'form-check-input me-2'
            checkbox.type = 'checkbox'
            checkbox.value = column.key
            checkbox.checked = isVisible
            checkbox.id = `column-picker-${this.state.config.gridKey}-${column.key}`
            if (isRequired) {
                checkbox.disabled = true
            }
            checkbox.setAttribute('data-action', 'change->grid-view#toggleColumn')
            checkbox.setAttribute('data-column-key', column.key)
            checkbox.setAttribute('aria-label', `Show ${column.label || column.key} column`)
            item.appendChild(checkbox)

            // Label content
            const contentDiv = document.createElement('div')
            contentDiv.className = 'flex-grow-1'

            const columnLabel = column.label && column.label.trim() !== '' ? column.label : column.key
            item.setAttribute('data-item-label', columnLabel)
            const strong = document.createElement('label')
            strong.setAttribute('for', checkbox.id)
            strong.className = 'fw-bold'
            strong.textContent = columnLabel
            contentDiv.appendChild(strong)

            if (isRequired) {
                const requiredText = document.createElement('small')
                requiredText.className = 'text-muted ms-1'
                requiredText.textContent = '(Required)'
                contentDiv.appendChild(requiredText)
            }

            if (column.description) {
                contentDiv.appendChild(document.createElement('br'))
                const desc = document.createElement('small')
                desc.className = 'text-muted'
                desc.textContent = column.description
                contentDiv.appendChild(desc)
            }

            item.appendChild(contentDiv)

            const moveControls = document.createElement('div')
            moveControls.className = 'btn-group btn-group-sm'
            moveControls.setAttribute('aria-label', `Reorder ${columnLabel} column`)

            const moveUpButton = document.createElement('button')
            moveUpButton.type = 'button'
            moveUpButton.className = 'btn btn-outline-secondary'
            moveUpButton.setAttribute('data-action', 'click->sortable-list#moveUp')
            moveUpButton.setAttribute('aria-label', `Move ${columnLabel} column up`)
            moveUpButton.innerHTML = '<kmp-icon name="arrow-up"  aria-hidden="true"></kmp-icon>'
            moveControls.appendChild(moveUpButton)

            const moveDownButton = document.createElement('button')
            moveDownButton.type = 'button'
            moveDownButton.className = 'btn btn-outline-secondary'
            moveDownButton.setAttribute('data-action', 'click->sortable-list#moveDown')
            moveDownButton.setAttribute('aria-label', `Move ${columnLabel} column down`)
            moveDownButton.innerHTML = '<kmp-icon name="arrow-down"  aria-hidden="true"></kmp-icon>'
            moveControls.appendChild(moveDownButton)

            item.appendChild(moveControls)
            container.appendChild(item)
        })

        const reorderStatus = document.createElement('div')
        reorderStatus.className = 'visually-hidden'
        reorderStatus.setAttribute('role', 'status')
        reorderStatus.setAttribute('aria-live', 'polite')
        reorderStatus.setAttribute('aria-atomic', 'true')
        reorderStatus.setAttribute('data-sortable-list-target', 'status')
        container.appendChild(reorderStatus)
    }

    // ============================================================================
    // View Actions
    // ============================================================================

    /**
     * Show all records (clear view selection)
     */
    showAll() {
        // When showing all, clear everything except ignore_default
        const url = new URL(window.location.href)
        url.search = '' // Clear all query parameters
        url.searchParams.set('ignore_default', '1')
        this.applyStickyParamsToParams(url.searchParams)

        this.navigate(url.pathname + url.search) // Table frame nav
    }

    /**
     * Switch to a specific view
     */
    switchView(event) {
        const viewId = event.currentTarget.dataset.viewId
        if (!viewId) return

        // When switching to a view, clear everything except the view_id
        const url = new URL(window.location.href)
        url.search = '' // Clear all query parameters
        url.searchParams.set('view_id', viewId)
        this.applyStickyParamsToParams(url.searchParams)

        this.navigate(url.pathname + url.search) // Table frame nav
    }

    /** Default new subscription names to the selected tab and registered page label. */
    prepareSubscription(event) {
        const form = event.currentTarget.closest("details").querySelector("form")
        const name = form.elements.namedItem("subscriptionName")
        if (name.value) return
        const viewName = this.state?.view?.currentName || "My view"
        const pageName = form.dataset.subscriptionPageName
        const suffix = pageName ? ` - ${pageName}` : ""
        name.value = viewName.slice(0, Math.max(0, 150 - suffix.length)) + suffix
    }

    /** Save recurring delivery settings without changing the selected grid view. */
    async subscribeToView(event) {
        event.preventDefault()
        const form = event.currentTarget
        if (!form.reportValidity() || this.subscriptionRequest) return
        const button = event.submitter || form.querySelector('button[type="submit"]')
        if (button.disabled) return
        const restoreFocus = document.activeElement === button
        const sample = button.hasAttribute("data-subscription-sample")
        const endpoint = sample ? button.getAttribute("formaction") : form.action
        const buttons = Array.from(form.querySelectorAll('button[type="submit"]'))
        const disabledStates = buttons.map(item => item.disabled)
        const request = new AbortController()
        this.subscriptionRequest = request
        const status = form.querySelector("[data-subscription-status]")
        buttons.forEach(item => { item.disabled = true })
        form.setAttribute("aria-busy", "true")
        status.textContent = sample ? "Sending sample…" : "Saving subscription…"
        try {
            const url = new URL(this.buildUrl({
                view_id: this.state.view.currentId || "all", page: null
            }), window.location.origin)
            const response = await fetch(endpoint, {
                signal: request.signal,
                method: "POST",
                headers: {
                    "Content-Type": "application/json", "Accept": "application/json",
                    "X-CSRF-Token": this.getCsrfToken(), "X-Requested-With": "XMLHttpRequest"
                },
                credentials: "same-origin",
                body: JSON.stringify({
                    gridKey: this.state.config.gridKey,
                    name: form.elements.namedItem("subscriptionName").value.trim(),
                    intervalDays: Number(form.elements.namedItem("intervalDays").value),
                    query: url.search.slice(1)
                })
            })
            const data = await response.json().catch(() => ({}))
            if (!response.ok || !data.success) {
                throw new Error(typeof data.error === "string" ? data.error : (
                    sample ? "Unable to send a sample. Check your access and try again." :
                        "Unable to subscribe to this view. Check your access and try again."
                ))
            }
            status.textContent = sample ?
                "Sample sent to your account email. No subscription was created or changed." :
                "Subscribed. Manage or cancel this subscription from your profile."
        } catch (error) {
            if (error.name !== "AbortError") {
                status.textContent = error.message || "Unable to complete the request. Please try again."
            }
        } finally {
            buttons.forEach((item, index) => { item.disabled = disabledStates[index] })
            form.setAttribute("aria-busy", "false")
            if (restoreFocus && button.isConnected && document.activeElement === document.body) button.focus()
            if (this.subscriptionRequest === request) this.subscriptionRequest = null
        }
    }

    /**
     * Save current state as new view
     */
    async saveView() {
        const name = await window.KMP_accessibility.prompt("Enter a name for this view:", {
            title: "Save view",
            inputLabel: "View name",
            required: true,
            confirmLabel: "Save view",
        })
        if (!name || name.trim() === "") return

        const config = this.getCurrentConfig()

        try {
            const response = await fetch(`/grid-views/add`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": this.getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest"
                },
                credentials: "same-origin",
                body: JSON.stringify({
                    gridKey: this.state.config.gridKey,
                    name: name.trim(),
                    config: config
                })
            })

            const data = await response.json()

            if (response.ok && data.success) {
                window.KMP_accessibility.announce("View saved successfully")
                // Navigate to the new view
                const url = this.buildUrl({ view_id: data.data.view.id })
                this.navigate(url, true)
            } else {
                throw new Error(data.error || "Failed to save view")
            }
        } catch (error) {
            console.error("Error saving view:", error)
            window.KMP_accessibility.announce("Failed to save view: " + error.message, { assertive: true })
        }
    }

    /**
     * Update existing view with current state
     */
    async updateView() {
        if (!this.state.view.currentId) {
            window.KMP_accessibility.announce("No view selected to update", { assertive: true })
            return
        }

        if (!await window.KMP_accessibility.confirm("Update this view with current settings?", {
            title: "Update view",
            confirmLabel: "Update view",
        })) return

        const config = this.getCurrentConfig()

        try {
            const response = await fetch(`/grid-views/edit/${this.state.view.currentId}`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": this.getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest"
                },
                credentials: "same-origin",
                body: JSON.stringify({ config: config })
            })

            const data = await response.json()

            if (response.ok && data.success) {
                window.KMP_accessibility.announce("View updated successfully")
                this.navigate(this.buildUrl({ view_id: this.state.view.currentId }), false)
            } else {
                throw new Error(data.error || "Failed to update view")
            }
        } catch (error) {
            console.error("Error updating view:", error)
            window.KMP_accessibility.announce("Failed to update view: " + error.message, { assertive: true })
        }
    }

    /**
     * Delete current view
     */
    async deleteView() {
        if (!this.state.view.currentId) {
            window.KMP_accessibility.announce("No view selected to delete", { assertive: true })
            return
        }

        if (!await window.KMP_accessibility.confirm("Are you sure you want to delete this view?", {
            title: "Delete view",
            confirmLabel: "Delete view",
        })) return

        try {
            const response = await fetch(`/grid-views/delete/${this.state.view.currentId}`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": this.getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest"
                },
                credentials: "same-origin",
                body: JSON.stringify({ gridKey: this.state.config.gridKey })
            })

            const data = await response.json()

            if (response.ok && data.success) {
                window.KMP_accessibility.announce("View deleted successfully")
                const url = this.buildUrl({ view_id: null })
                this.navigate(url, true)
            } else {
                throw new Error(data.error || "Failed to delete view")
            }
        } catch (error) {
            console.error("Error deleting view:", error)
            window.KMP_accessibility.announce("Failed to delete view: " + error.message, { assertive: true })
        }
    }

    /**
     * Set current view as user default
     */
    async setDefault() {
        if (!this.state.view.currentId) {
            window.KMP_accessibility.announce("No view selected to set as default", { assertive: true })
            return
        }

        try {
            const response = await fetch(`/grid-views/set-default/${this.state.view.currentId}`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": this.getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest"
                },
                credentials: "same-origin",
                body: JSON.stringify({ gridKey: this.state.config.gridKey })
            })

            const data = await response.json()

            if (response.ok && data.success) {
                window.KMP_accessibility.announce("Default view set successfully")
                this.navigate(this.buildUrl({}), false)
            } else {
                throw new Error(data.error || "Failed to set default")
            }
        } catch (error) {
            console.error("Error setting default:", error)
            window.KMP_accessibility.announce("Failed to set default: " + error.message, { assertive: true })
        }
    }

    /**
     * Clear user default view
     */
    async clearDefault() {
        try {
            const response = await fetch(`/grid-views/clear-default`, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                    "X-CSRF-Token": this.getCsrfToken(),
                    "X-Requested-With": "XMLHttpRequest"
                },
                credentials: "same-origin",
                body: JSON.stringify({ gridKey: this.state.config.gridKey })
            })

            const data = await response.json()

            if (response.ok && data.success) {
                window.KMP_accessibility.announce("Default view cleared successfully")
                this.navigate(this.buildUrl({}), false)
            } else {
                throw new Error(data.error || "Failed to clear default")
            }
        } catch (error) {
            console.error("Error clearing default:", error)
            window.KMP_accessibility.announce("Failed to clear default: " + error.message, { assertive: true })
        }
    }

    // ============================================================================
    // Search Actions
    // ============================================================================

    /**
     * Handle search input keyup with debouncing
     */
    handleSearchKeyup(event) {
        if (event.key === 'Enter') {
            if (this.searchDebounceTimer) {
                clearTimeout(this.searchDebounceTimer)
                this.searchDebounceTimer = null
            }
            return // Handled separately
        }

        // Ignore modifier/navigation keys that don't change input value
        if (
            event.key === 'Shift' ||
            event.key === 'Control' ||
            event.key === 'Alt' ||
            event.key === 'Meta' ||
            event.key === 'ArrowUp' ||
            event.key === 'ArrowDown' ||
            event.key === 'ArrowLeft' ||
            event.key === 'ArrowRight' ||
            event.key === 'Tab' ||
            event.key === 'Escape'
        ) {
            return
        }

        if (this.searchDebounceTimer) {
            clearTimeout(this.searchDebounceTimer)
        }

        this.searchDebounceTimer = setTimeout(() => {
            this.performSearch()
        }, this.searchDebounceMs)
    }

    /**
     * Perform search
     */
    performSearch() {
        if (this.searchDebounceTimer) {
            clearTimeout(this.searchDebounceTimer)
            this.searchDebounceTimer = null
        }

        const searchTerm = this.searchInputTarget.value.trim()
        if ((this.state.search || '') === searchTerm) {
            this.setSearchBusy(false)
            return
        }

        const updates = { search: searchTerm || null }

        // If we're on a view and search differs from view default, mark as dirty
        if (this.state.view.currentId && searchTerm !== (this.state.view.search || '')) {
            updates['dirty[search]'] = '1'
        }

        const url = this.buildUrl(updates)
        this.setSearchBusy(true)
        this.navigate(url)
    }

    /**
     * Clear search
     */
    clearSearch() {
        const updates = { search: '' } // Use empty string instead of null to explicitly clear

        // If we're on a view, mark search as dirty to override the view's potential saved search
        if (this.state.view.currentId) {
            updates['dirty[search]'] = '1'
        }

        const url = this.buildUrl(updates)
        this.setSearchBusy(true)
        this.navigate(url)
    }

    /**
     * Apply date range filter
     */
    applyDateRangeFilter(event) {
        const input = event.currentTarget
        const fieldName = input.dataset.dateRangeField
        const value = input.value

        // Build updates object with the date range parameter
        const updates = {}
        updates[fieldName] = value || null

        // If value is empty, explicitly set to null to clear the filter
        if (!value) {
            updates[fieldName] = null
        }

        // Mark filters as dirty to ensure they're applied
        updates['dirty[filters]'] = '1'

        const url = this.buildUrl(updates)
        this.navigate(url)
    }

    // ============================================================================
    // Filter Actions
    // ============================================================================

    /**
     * Toggle a filter value
     */
    toggleFilter(event) {
        const checkbox = event.currentTarget
        const column = checkbox.dataset.filterColumn
        const value = checkbox.value

        // Check if this filter is locked
        const lockedFilters = this.state.config?.lockedFilters || []
        if (this.isFilterLocked(column, lockedFilters)) {
            console.warn(`Filter '${column}' is locked and cannot be toggled`)
            // Restore checkbox to its previous state
            checkbox.checked = !checkbox.checked
            return
        }

        // Get current filter values for this column
        let currentValues = this.state.filters.active[column] || []
        if (!Array.isArray(currentValues)) {
            currentValues = currentValues ? [currentValues] : []
        }

        // Toggle the value
        const newValues = checkbox.checked
            ? [...currentValues, value]
            : currentValues.filter(v => String(v) !== String(value))

        // Build URL with updated filter
        const filterParams = { ...this.state.filters.active }
        if (newValues.length > 0) {
            filterParams[column] = newValues
        } else {
            delete filterParams[column]
        }

        let url = this.buildUrlWithFilters(filterParams)

        // If we're on a view, mark filters as dirty
        if (this.state.view.currentId) {
            const urlObj = new URL(url, window.location.origin)
            urlObj.searchParams.set('dirty[filters]', '1')
            url = urlObj.pathname + urlObj.search
        }

        this.navigate(url)
    }

    /**
     * Remove a specific filter value
     */
    removeFilter(event) {
        const column = event.currentTarget.dataset.filterColumn
        const value = event.currentTarget.dataset.filterValue

        // Check if this filter is locked
        const lockedFilters = this.state.config?.lockedFilters || []
        if (this.isFilterLocked(column, lockedFilters)) {
            console.warn(`Filter '${column}' is locked and cannot be removed`)
            return
        }

        // Get current filter values for this column (ensure it's an array)
        let currentValues = this.state.filters.active[column] || []
        if (!Array.isArray(currentValues)) {
            currentValues = [currentValues]
        }
        const newValues = currentValues.filter(v => String(v) !== String(value))

        // Build URL with updated filter
        const filterParams = { ...this.state.filters.active }
        if (newValues.length > 0) {
            filterParams[column] = newValues
        } else {
            delete filterParams[column]
        }

        // Build URL and mark filters as dirty (keep view_id)
        let url = this.buildUrlWithFilters(filterParams)
        const urlObj = new URL(url, window.location.origin)

        // If we're on a view, mark filters as dirty
        if (this.state.view.currentId) {
            urlObj.searchParams.set('dirty[filters]', '1')
        }

        url = urlObj.pathname + urlObj.search
        this.navigate(url) // Frame nav - toolbar will update via handleFrameLoad
    }

    /**
     * Clear all filters and search (preserves locked filters)
     */
    clearAllFilters() {
        // The footer disappears after reset; move focus before that happens so Escape remains available.
        const filterToggle = this.element.querySelector('[data-filter-button][aria-expanded="true"]')
        filterToggle?.parentElement.querySelector('[data-filter-nav-item]')?.focus({ preventScroll: true })
        const lockedFilters = this.state.config?.lockedFilters || []

        // Build filter params preserving only locked filters
        const preservedFilters = {}
        if (this.state.filters.active && lockedFilters.length > 0) {
            for (const [column, values] of Object.entries(this.state.filters.active)) {
                if (this.isFilterLocked(column, lockedFilters)) {
                    preservedFilters[column] = values
                }
            }
        }

        // Rebuild the URL even when no filters remain so stale filter params
        // cannot cause the table frame to reload the just-cleared state.
        const urlObj = new URL(this.buildUrlWithFilters(preservedFilters), window.location.origin)
        urlObj.searchParams.delete('search')
        if (this.state.view.currentId) {
            urlObj.searchParams.set('dirty[filters]', '1')
        }

        const url = urlObj.pathname + urlObj.search
        this.navigate(url)
    }

    /**
     * Check if a filter column is locked
     * 
     * @param {string} column - The filter column key
     * @param {string[]} lockedFilters - Array of locked filter keys
     * @returns {boolean} True if the filter is locked
     */
    isFilterLocked(column, lockedFilters) {
        // Check exact match
        if (lockedFilters.includes(column)) {
            return true
        }
        // Check date range variants (e.g., 'expires_on' locks 'expires_on_start' and 'expires_on_end')
        const baseField = column.replace(/_(start|end)$/, '')
        if (baseField !== column && lockedFilters.includes(baseField)) {
            return true
        }
        return false
    }

    /**
     * Show specific filter panel in dropdown
     */
    selectFilter(event) {
        const key = event.currentTarget.dataset.filterKey

        // Remember which filter tab is active
        this.activeFilterKey = key

        // Hide all panels
        this.element.querySelectorAll('[data-filter-panel]').forEach(panel => {
            panel.classList.add('d-none')
        })

        // Show selected panel
        const targetPanel = this.element.querySelector(`[data-filter-panel][data-filter-key="${key}"]`)
        if (targetPanel) {
            targetPanel.classList.remove('d-none')
        }

        // Update nav item active states
        this.element.querySelectorAll('[data-filter-nav-item]').forEach(item => {
            item.classList.remove('active')
            item.setAttribute('aria-pressed', 'false')
        })
        event.currentTarget.classList.add('active')
        event.currentTarget.setAttribute('aria-pressed', 'true')
    }

    /**
     * Update date range filter value
     */
    updateDateRangeFilter(event) {
        const columnKey = event.target.dataset.filterColumn
        const value = event.target.value

        // Check if this filter is locked
        const lockedFilters = this.state.config?.lockedFilters || []
        if (this.isFilterLocked(columnKey, lockedFilters)) {
            console.warn(`Filter '${columnKey}' is locked and cannot be changed`)
            // Restore the input to its previous value
            const activeValue = this.state.filters.active[columnKey] || ''
            event.target.value = activeValue
            return
        }

        // Build URL with updated filter
        const filterParams = { ...this.state.filters.active }
        if (value) {
            filterParams[columnKey] = value
        } else {
            delete filterParams[columnKey]
        }

        // Build URL and mark filters as dirty (keep view_id)
        let url = this.buildUrlWithFilters(filterParams)
        const urlObj = new URL(url, window.location.origin)

        // If we're on a view, mark filters as dirty
        if (this.state.view.currentId) {
            urlObj.searchParams.set('dirty[filters]', '1')
        }

        url = urlObj.pathname + urlObj.search
        this.navigate(url) // Frame nav - toolbar will update via handleFrameLoad
    }

    // ============================================================================
    // Sort Actions
    // ============================================================================

    /**
     * Apply sort to a column
     */
    applySort(event) {
        const field = event.currentTarget.dataset.columnKey
        if (!field) return
        this.paginationFocusPending = null
        this.sortFocusPending = document.activeElement === event.currentTarget
            ? { frameId: event.currentTarget.closest('turbo-frame')?.id, source: event.currentTarget, field }
            : null

        const currentSort = this.state.sort

        // Reverse the active direction, including the grid's initial default sort.
        const direction = currentSort?.field === field && currentSort.direction === 'asc' ? 'desc' : 'asc'

        const updates = {
            sort: field,
            direction: direction
        }

        // If we're on a view, mark sort as dirty
        if (this.state.view.currentId) {
            updates['dirty[sort]'] = '1'
        }

        const url = this.buildUrl(updates)
        this.navigate(url)
    }

    // ============================================================================
    // Column Actions
    // ============================================================================

    /**
     * Toggle column visibility (checkbox in modal)
     */
    toggleColumn(event) {
        const columnKey = event.currentTarget.dataset.columnKey
        const listItem = event.currentTarget.closest('[data-column-key]')

        // Prevent toggling required columns
        if (listItem && listItem.dataset.columnRequired === 'true') {
            event.preventDefault()
            return
        }

        const isVisible = event.currentTarget.checked

        // Update visual state
        if (listItem) {
            console.log(`Toggling column ${columnKey}: ${isVisible ? 'visible' : 'hidden'}`)
            if (isVisible) {
                listItem.classList.remove('list-group-item-secondary')
                console.log(`Removed 'list-group-item-secondary' class from ${columnKey}`)
            } else {
                listItem.classList.add('list-group-item-secondary')
                console.log(`Added 'list-group-item-secondary' class to ${columnKey}`)
            }
            // Force a visual refresh
            listItem.offsetHeight
        }
    }

    /**
     * Handle column reorder from sortable list
     */
    handleColumnReorder(event) {
        console.log("Column reorder detected:", event.detail.order)
    }

    /**
     * Apply column changes (from modal)
     */
    applyColumnChanges() {
        // Get visible columns from checkboxes in modal
        const modal = this.element.querySelector(`#columnPickerModal-${this.state.config.gridKey.replace(/\./g, '\\.')}`)
        if (!modal) return

        const visibleColumns = []

        // Include checked columns
        modal.querySelectorAll('input[type="checkbox"]:checked').forEach(checkbox => {
            const key = checkbox.dataset.columnKey || checkbox.value
            if (key) visibleColumns.push(key)
        })

        // Always include required columns even if disabled
        modal.querySelectorAll('[data-column-required="true"]').forEach(item => {
            const key = item.dataset.columnKey
            if (key && !visibleColumns.includes(key)) {
                visibleColumns.push(key)
            }
        })

        const url = this.buildUrl({ columns: visibleColumns.join(',') })
        this.navigate(url)
    }

    // ============================================================================
    // Helper Methods
    // ============================================================================

    getStickyKeys() {
        if (!this.hasStickyQueryValue || !this.stickyQueryValue) {
            return []
        }

        return this.stickyQueryValue.split(',').map(key => key.trim()).filter(Boolean)
    }

    captureStickyParamsFromUrl(url) {
        const stickyKeys = this.getStickyKeys()
        if (!stickyKeys.length || !url) {
            return
        }

        let parsedUrl
        try {
            parsedUrl = new URL(url, window.location.origin)
        } catch (error) {
            console.warn('Unable to parse URL for sticky parameters:', url, error)
            return
        }

        stickyKeys.forEach(key => {
            if (parsedUrl.searchParams.has(key)) {
                const value = parsedUrl.searchParams.get(key)
                if (value !== undefined && value !== null) {
                    this.stickyParams[key] = value
                }
            }
        })
    }

    captureStickyParamsFromFrame(frame) {
        if (!frame) {
            return
        }

        const src = frame.getAttribute('src') || frame.dataset.gridSrc
        if (src) {
            this.captureStickyParamsFromUrl(src)
        }

        this.updateBrowserUrlWithStickyParams()
    }

    updateBrowserUrlWithStickyParams() {
        if (!this.syncsBrowserUrl) return
        const stickyKeys = this.getStickyKeys()
        if (!stickyKeys.length) {
            return
        }

        const params = new URLSearchParams(window.location.search)
        let changed = false

        stickyKeys.forEach(key => {
            const value = this.stickyParams[key]
            if (value !== undefined && value !== null && value !== '') {
                const stringValue = String(value)
                if (params.get(key) !== stringValue) {
                    params.set(key, stringValue)
                    changed = true
                }
            }
        })

        if (!changed) {
            return
        }

        const queryString = params.toString()
        const newUrl = queryString ? `${window.location.pathname}?${queryString}` : window.location.pathname
        updateUiHistory(newUrl, { replace: true })
    }

    applyStickyParamsToParams(params, updates = null) {
        const stickyKeys = this.getStickyKeys()
        if (!stickyKeys.length) {
            return
        }

        stickyKeys.forEach(key => {
            if (updates && Object.prototype.hasOwnProperty.call(updates, key)) {
                const updateValue = updates[key]

                if (updateValue === null || updateValue === undefined || updateValue === '') {
                    params.delete(key)
                    delete this.stickyParams[key]
                } else {
                    const stringValue = String(updateValue)
                    params.set(key, stringValue)
                    this.stickyParams[key] = stringValue
                }
            } else {
                const storedValue = this.stickyParams[key]
                if (storedValue !== undefined && storedValue !== null && storedValue !== '') {
                    params.set(key, String(storedValue))
                }
            }
        })
    }

    normalizeGridQueryParams(params) {
        const keysToDelete = []
        for (const key of params.keys()) {
            if (/^\[[^\]]+\]$/.test(key)) {
                keysToDelete.push(key)
            }
        }
        keysToDelete.forEach(key => params.delete(key))
    }

    /**
     * Build URL with updated parameters
     */
    buildUrl(updates) {
        const url = this.currentGridUrl()
        const params = url.searchParams
        this.normalizeGridQueryParams(params)

        // Apply updates
        for (const [key, value] of Object.entries(updates)) {
            if (value === null || value === undefined) {
                // Only delete if value is null/undefined
                params.delete(key)
            } else if (value === '') {
                // Empty string means explicitly set to empty (e.g., clearing search on a view)
                params.set(key, '')
            } else {
                params.set(key, value)
            }
        }

        // Ensure sticky parameters persist across navigations
        this.applyStickyParamsToParams(params, updates)
        this.normalizeGridQueryParams(params)

        // Remove filter parameters if not explicitly included
        if (!('filter' in updates)) {
            // Keep existing filters unless we're explicitly clearing them
            // (This is handled by buildUrlWithFilters)
        }

        const queryString = params.toString()
        const path = queryString ? `${url.pathname}?${queryString}` : url.pathname
        return path + (this.syncsBrowserUrl ? '' : url.hash)
    }

    /**
     * Build URL with filter parameters
     */
    buildUrlWithFilters(filterParams) {
        const url = this.currentGridUrl()
        const params = url.searchParams
        this.normalizeGridQueryParams(params)

        // If we're on a saved view and search hasn't been explicitly dirtied,
        // preserve the current search value in the URL
        const hasSearchDirty = params.has('dirty[search]')
        if (this.state.view.currentId && !hasSearchDirty && this.state.search) {
            params.set('search', this.state.search)
        }

        // Remove all existing filter parameters (both filter[] and date range)
        const keysToDelete = []
        for (const key of params.keys()) {
            if (key.startsWith('filter[')) {
                keysToDelete.push(key)
            }
            // Also remove date range parameters (_start and _end suffixes)
            if (key.endsWith('_start') || key.endsWith('_end')) {
                keysToDelete.push(key)
            }
        }
        keysToDelete.forEach(key => params.delete(key))

        // Add new filter parameters
        for (const [column, values] of Object.entries(filterParams)) {
            // Check if this is a date range filter (has _start or _end suffix)
            const isDateRangeFilter = column.endsWith('_start') || column.endsWith('_end')

            if (isDateRangeFilter) {
                // Date range filters use direct query parameters (no filter[] prefix)
                const valueArray = Array.isArray(values) ? values : [values]
                if (valueArray.length > 0) {
                    params.set(column, valueArray[0])
                }
            } else {
                // Regular filters use filter[] prefix
                // Always use array syntax (filter[column][]) for consistency, even with single values
                const valueArray = Array.isArray(values) ? values : [values]
                valueArray.forEach(v => params.append(`filter[${column}][]`, v))
            }
        }

        // Reset to page 1
        params.delete('page')

        // Ensure sticky parameters persist
        this.applyStickyParamsToParams(params)
        this.normalizeGridQueryParams(params)

        const queryString = params.toString()
        const path = queryString ? `${url.pathname}?${queryString}` : url.pathname
        return path + (this.syncsBrowserUrl ? '' : url.hash)
    }

    /**
     * Navigate to URL via Turbo (frame or full page)
     */
    navigate(url, fullPage = false, options = {}) {
        const updateHistory = options.updateHistory !== false
        console.log('Navigating to:', url, 'fullPage:', fullPage)

        if (fullPage) {
            if (!this.syncsBrowserUrl) {
                const currentUrl = this.currentGridUrl()
                updateUiHistory(currentUrl.pathname + currentUrl.search + currentUrl.hash, { replace: true })
            }
            visitDocument(url)
        } else {
            // Frame navigation - find the table frame and update its src
            const tableFrame = this.element.querySelector('turbo-frame[id$="-table"]')
            if (tableFrame) {
                // Get the base grid-data URL from the frame's current src
                // This handles embedded grids with custom endpoints like /members/roles-grid-data/1
                const currentSrc = this.currentFrameUrl(tableFrame)
                if (!currentSrc) {
                    console.warn('Table frame has no src attribute')
                    return
                }

                // Parse current src to extract base URL and context parameters
                const currentSrcUrl = new URL(currentSrc, window.location.origin)
                const baseGridDataUrl = currentSrcUrl.pathname

                // Context parameters that must be preserved (e.g., member_id, branch_id)
                // These identify which entity's data we're viewing
                const contextParams = ['frame_id', 'member_id', 'branch_id', 'gathering_id']

                // Parse the navigation URL to get new query params
                const urlObj = new URL(url, window.location.origin)

                // Build final URL starting with base path
                const finalUrl = new URL(baseGridDataUrl, window.location.origin)
                this.normalizeGridQueryParams(finalUrl.searchParams)

                // Copy all params from the incoming URL
                // Use append() instead of set() to preserve multiple values for the same key (e.g., filter[status][])
                urlObj.searchParams.forEach((value, key) => {
                    finalUrl.searchParams.append(key, value)
                })
                finalUrl.searchParams.delete('grid_context')
                this.normalizeGridQueryParams(finalUrl.searchParams)

                // Ensure sticky parameters are carried over for frame requests
                this.applyStickyParamsToParams(finalUrl.searchParams)
                this.normalizeGridQueryParams(finalUrl.searchParams)

                // Preserve context params from original src if not in new URL
                contextParams.forEach(param => {
                    if (currentSrcUrl.searchParams.has(param) && !finalUrl.searchParams.has(param)) {
                        finalUrl.searchParams.set(param, currentSrcUrl.searchParams.get(param))
                    }
                })

                const gridDataUrl = finalUrl.pathname + finalUrl.search

                if (updateHistory && this.syncsBrowserUrl) {
                    updateUiHistory(url)
                    window.dispatchEvent(new CustomEvent('grid-view:navigated'))
                    window.dispatchEvent(new CustomEvent('page-context:sync'))
                }

                // Persist sticky parameters based on the navigation URL
                this.captureStickyParamsFromUrl(finalUrl.toString())

                // Navigate the frame by setting src to gridData URL
                for (const pending of [this.paginationFocusPending, this.sortFocusPending]) {
                    if (pending?.frameId === tableFrame.id) pending.navigationUrl = finalUrl.href
                }
                tableFrame.dataset.gridCurrentSrc = gridDataUrl
                tableFrame.setAttribute('aria-busy', 'true')
                tableFrame.src = gridDataUrl
            } else {
                console.warn('Table frame not found, falling back to full page navigation')
                visitDocument(url)
            }
        }
    }

    /**
     * Get current configuration for saving
     */
    getCurrentConfig() {
        // Build filters array from active filters
        const filters = []
        const lockedFilters = this.state.config?.lockedFilters || []

        // Add search if present
        if (this.state.search) {
            filters.push({
                field: '_search',
                operator: 'contains',
                value: this.state.search
            })
        }

        // Add regular filters
        // First, collect date range pairs
        const dateRanges = new Map()
        const regularFilters = []

        for (const [field, values] of Object.entries(this.state.filters.active)) {
            const valueArray = Array.isArray(values) ? values : [values]
            if (valueArray.length > 0) {
                // Check if this is a date range filter (field ends with _start or _end)
                if (field.endsWith('_start')) {
                    const baseField = field.slice(0, -6) // Remove '_start' suffix
                    if (!dateRanges.has(baseField)) {
                        dateRanges.set(baseField, [null, null])
                    }
                    dateRanges.get(baseField)[0] = valueArray[0]
                } else if (field.endsWith('_end')) {
                    const baseField = field.slice(0, -4) // Remove '_end' suffix
                    if (!dateRanges.has(baseField)) {
                        dateRanges.set(baseField, [null, null])
                    }
                    dateRanges.get(baseField)[1] = valueArray[0]
                } else {
                    const filter = {
                        field: field,
                        operator: 'in',
                        value: valueArray
                    }
                    if (this.isFilterLocked(field, lockedFilters)) {
                        filter.locked = true
                    }
                    regularFilters.push(filter)
                }
            }
        }

        // Add date range filters with [start, end] array
        for (const [field, range] of dateRanges) {
            const filter = {
                field: field,
                operator: 'dateRange',
                value: range
            }
            if (this.isFilterLocked(field, lockedFilters)) {
                filter.locked = true
            }
            filters.push(filter)
        }

        // Add regular filters
        filters.push(...regularFilters)


        // Build sort array
        const sort = []
        if (this.state.sort && this.state.sort.field) {
            sort.push({
                field: this.state.sort.field,
                direction: this.state.sort.direction
            })
        }

        // Build columns array - normalize visible columns (handle both array and object formats)
        const visibleColumns = Array.isArray(this.state.columns.visible)
            ? this.state.columns.visible
            : Object.values(this.state.columns.visible)

        const columns = visibleColumns.map((key, index) => ({
            key: key,
            visible: true,
            order: index
        }))

        return {
            filters: filters,
            sort: sort,
            columns: columns,
            pageSize: this.state.config.pageSize,
            search: this.state.search
        }

    }

    /**
     * Toggle sub-row expansion for additional details
     * 
     * @param {Event} event - Click event from cell with toggleSubRow action
     */
    toggleSubRow(event) {
        event.preventDefault()

        const toggle = event.currentTarget
        const rowId = toggle.dataset.rowId
        const subRowType = toggle.dataset.subrowType
        const customUrl = toggle.dataset.subrowUrl

        if (!rowId || !subRowType) {
            console.error('Missing rowId or subRowType for toggleSubRow')
            return
        }

        // Find the parent table row
        const mainRow = toggle.closest('tr')
        if (!mainRow) {
            console.error('Could not find parent row for toggleSubRow')
            return
        }

        // Look for existing sub-row immediately after the main row
        const existingSubRow = mainRow.nextElementSibling
        const subRowId = `subrow-${rowId}-${subRowType}`

        if (existingSubRow && existingSubRow.id === subRowId) {
            // Sub-row exists - collapse it
            existingSubRow.remove()
            mainRow.classList.remove('row-expanded')

            // Update icon if present
            toggle.setAttribute('aria-expanded', 'false')
            toggle.removeAttribute('aria-busy')

            const icon = toggle.querySelector('.toggle-icon')
            if (icon) {
                setIcon(icon, 'chevron-right')
            }
        } else {
            // Sub-row doesn't exist - expand it
            const colspan = mainRow.querySelectorAll('td').length
            toggle.setAttribute('aria-busy', 'true')

            // Use custom URL if provided, otherwise fall back to default pattern
            const url = customUrl
                ? customUrl.replace(':id', rowId)
                : `/members/sub-row/${rowId}/${subRowType}`

            fetch(url, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'text/html'
                }
            })
                .then(response => {
                    if (!response.ok) {
                        throw new Error(`HTTP error ${response.status}`)
                    }
                    return response.text()
                })
                .then(html => {
                    // Create sub-row element
                    const subRow = document.createElement('tr')
                    subRow.id = subRowId
                    subRow.className = 'sub-row'
                    subRow.innerHTML = `<td colspan="${colspan}" class="sub-row-content" role="region" aria-live="polite">${html}</td>`

                    // Insert after main row
                    mainRow.insertAdjacentElement('afterend', subRow)
                    mainRow.classList.add('row-expanded')

                    // Update icon if present
                    toggle.setAttribute('aria-expanded', 'true')
                    toggle.removeAttribute('aria-busy')

                    const icon = toggle.querySelector('.toggle-icon')
                    if (icon) {
                        setIcon(icon, 'chevron-down')
                    }
                })
                .catch(error => {
                    console.error('Error loading sub-row:', error)
                    // Show error in a sub-row
                    const subRow = document.createElement('tr')
                    subRow.id = subRowId
                    subRow.className = 'sub-row sub-row-error'
                    subRow.innerHTML = `<td colspan="${colspan}" class="sub-row-content text-danger" role="status" aria-live="assertive">
                    <small>Error loading details. Please try again.</small>
                </td>`
                    mainRow.insertAdjacentElement('afterend', subRow)
                    toggle.setAttribute('aria-expanded', 'true')
                    toggle.removeAttribute('aria-busy')
                })
        }
    }

    // ============================
    // BULK SELECTION METHODS
    // ============================

    /**
     * Toggle individual row selection checkbox
     */
    toggleRowSelection(event) {
        const checkbox = event.target
        if (checkbox.disabled) {
            checkbox.checked = false
            return
        }
        const id = checkbox.value

        if (checkbox.checked) {
            if (!this.selectedIds.includes(id)) {
                this.selectedIds.push(id)
            }
        } else {
            this.selectedIds = this.selectedIds.filter(i => i !== id)
        }

        this.updateBulkSelectionUI()
    }

    /**
     * Toggle all row checkboxes on current page
     */
    toggleAllSelection(event) {
        const selectAll = event.target.checked

        this.rowCheckboxElements().forEach(checkbox => {
            if (checkbox.disabled) {
                checkbox.checked = false
                return
            }
            checkbox.checked = selectAll
            const id = checkbox.value
            if (selectAll) {
                if (!this.selectedIds.includes(id)) {
                    this.selectedIds.push(id)
                }
            } else {
                this.selectedIds = this.selectedIds.filter(i => i !== id)
            }
        })

        this.updateBulkSelectionUI()
    }

    /**
     * Current row checkbox elements in the live grid DOM.
     */
    rowCheckboxElements() {
        return Array.from(this.element.querySelectorAll('[data-grid-view-target~="rowCheckbox"]'))
    }

    /**
     * Row checkboxes that participate in bulk selection (not bestowal-locked).
     */
    selectableRowCheckboxTargets() {
        return this.rowCheckboxElements().filter((checkbox) => !checkbox.disabled)
    }

    /**
     * Clear all bulk selections
     */
    clearBulkSelection() {
        this.selectedIds = []

        // Uncheck all row checkboxes
        this.rowCheckboxElements().forEach(checkbox => {
            checkbox.checked = false
        })

        // Uncheck select all checkbox
        if (this.hasSelectAllCheckboxTarget) {
            this.selectAllCheckboxTarget.checked = false
            this.selectAllCheckboxTarget.indeterminate = false
        }

        this.updateBulkSelectionUI()
    }

    /**
     * Update bulk action button state and selection count display
     */
    updateBulkSelectionUI() {
        const hasSelection = this.selectedIds.length > 0
        const selectedCheckboxes = this.selectedRowCheckboxTargets()

        // Enable/disable bulk action buttons
        if (this.hasBulkActionBtnTarget) {
            this.bulkActionBtnTargets.forEach(btn => {
                const requiredField = btn.dataset.bulkActionRequiresSelectionField || ''
                if (requiredField) {
                    const eligibleRowsOnPage = this.selectableRowCheckboxTargets()
                        .filter((checkbox) => this.isTruthyDatasetValue(checkbox.dataset[requiredField]))
                    const hideButton = eligibleRowsOnPage.length === 0

                    btn.hidden = hideButton
                    btn.classList.toggle('d-none', hideButton)
                    btn.disabled = !hasSelection
                        || selectedCheckboxes.length === 0
                        || selectedCheckboxes.some(
                            (checkbox) => !this.isTruthyDatasetValue(checkbox.dataset[requiredField]),
                        )

                    return
                }

                btn.hidden = false
                btn.classList.remove('d-none')
                btn.disabled = !hasSelection
            })
        }

        // Update selection count badges
        if (this.hasSelectionCountTarget) {
            this.selectionCountTargets.forEach(badge => {
                if (hasSelection) {
                    badge.textContent = this.selectedIds.length
                    badge.style.display = 'inline'
                } else {
                    badge.style.display = 'none'
                }
            })
        }

        // Update select all checkbox indeterminate state
        if (this.hasSelectAllCheckboxTarget && this.hasRowCheckboxTarget) {
            const selectableCheckboxes = this.selectableRowCheckboxTargets()
            const totalRows = selectableCheckboxes.length
            const selectedOnPage = selectableCheckboxes.filter(
                (checkbox) => this.selectedIds.includes(checkbox.value),
            ).length

            if (selectedOnPage === 0 || totalRows === 0) {
                this.selectAllCheckboxTarget.checked = false
                this.selectAllCheckboxTarget.indeterminate = false
            } else if (selectedOnPage === totalRows) {
                this.selectAllCheckboxTarget.checked = true
                this.selectAllCheckboxTarget.indeterminate = false
            } else {
                this.selectAllCheckboxTarget.checked = false
                this.selectAllCheckboxTarget.indeterminate = true
            }
        }

        // Dispatch selection-changed event with checkbox data for downstream validation
        this.element.dispatchEvent(new CustomEvent('grid-view:selection-changed', {
            bubbles: true,
            detail: { ids: [...this.selectedIds], checkboxes: this.getSelectedCheckboxData() }
        }))
    }

    /**
     * Selected row checkboxes on the current page.
     */
    selectedRowCheckboxTargets() {
        return this.rowCheckboxElements().filter((checkbox) => checkbox.checked)
    }

    /**
     * Interpret HTML data attribute values as booleans for conditional bulk actions.
     */
    isTruthyDatasetValue(value) {
        if (typeof value !== 'string') return Boolean(value)

        return value !== '' && value !== '0' && value !== 'false'
    }

    /**
     * Collect data attributes from selected row checkboxes
     */
    getSelectedCheckboxData() {
        return this.rowCheckboxElements()
            .filter(cb => cb.checked)
            .map(cb => ({ id: cb.value, ...cb.dataset }))
    }

    /**
     * Trigger bulk action - dispatches event with selected IDs for modal listeners
     */
    triggerBulkAction(event) {
        if (this.selectedIds.length === 0) {
            return
        }

        const detail = { ids: [...this.selectedIds], checkboxes: this.getSelectedCheckboxData() }
        const serializedDetail = JSON.stringify(detail)
        event.currentTarget.dataset.bulkActionSelection = serializedDetail
        if (event.currentTarget.dataset.bulkActionKey === 'workflow-decision') {
            event.currentTarget.dataset.workflowDecisionSelection = serializedDetail
        }
        
        // Fire event on the button (outlet-btn pattern expects this)
        event.currentTarget.dispatchEvent(new CustomEvent('outlet-btn:notice', {
            bubbles: true,
            detail: detail
        }))

        // Also dispatch a more generic event on the controller element
        this.element.dispatchEvent(new CustomEvent('grid-view:bulk-action', {
            bubbles: true,
            detail: detail
        }))
    }

    /**
     * Export current grid data to CSV
     * 
     * Triggers a CSV export with current filters, search, sort, and column selection.
     * Uses the table frame's src URL as base (handles embedded grids with custom endpoints).
     */
    exportCsv() {
        // Find the table frame to get the correct data endpoint
        const tableFrame = this.element.querySelector('turbo-frame[id$="-table"]')
        if (!tableFrame) {
            console.warn('Table frame not found, cannot export')
            return
        }

        // Get the base grid-data URL from the frame's src
        const currentSrc = this.currentFrameUrl(tableFrame)
        if (!currentSrc) {
            console.warn('Table frame has no src attribute')
            return
        }

        // Parse current src to build export URL
        const srcUrl = new URL(currentSrc, window.location.origin)

        // Add export parameter
        srcUrl.searchParams.set('export', 'csv')

        // Navigate to CSV export URL (will trigger download)
        window.location.href = srcUrl.toString()
    }

    /**
     * Get CSRF token from meta tag
     */
    getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]')
        return meta ? meta.content : ""
    }
}

// Register controller globally
if (!window.Controllers) {
    window.Controllers = {}
}
window.Controllers["grid-view"] = GridViewController

export default GridViewController
