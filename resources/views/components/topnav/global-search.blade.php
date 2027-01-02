<!-- Global Search Component -->
<div class="global-search-container topnav-global-search position-relative me-3">
    <div class="d-flex align-items-center position-relative">
        <i class="bi bi-search global-search-icon position-absolute ms-2 text-muted z-index-1"></i>
        <input type="text" id="global-search" class="form-control form-control-sm ps-4" placeholder="Search..." autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="global-search-results" aria-haspopup="listbox" aria-busy="false">
        <span class="global-search-spinner spinner-border spinner-border-sm" hidden role="status">
            <span class="visually-hidden">Searching</span>
        </span>
        <div class="search-shortcut-hint">⌘F</div>
    </div>
    <div class="global-search-panel mt-1" id="global-search-dropdown" hidden>
        <div class="global-search-toolbar">
            <div class="global-search-toolbar-group" role="group" aria-label="Include span states">
                <span class="global-search-toolbar-label">State</span>
                <button type="button" class="global-search-tool is-on" data-search-state="placeholder" aria-pressed="true" title="Include placeholder spans">
                    <i class="bi bi-dash-circle" aria-hidden="true"></i>
                    <span>Placeholder</span>
                </button>
                <button type="button" class="global-search-tool is-on" data-search-state="draft" aria-pressed="true" title="Include draft spans">
                    <i class="bi bi-pencil" aria-hidden="true"></i>
                    <span>Draft</span>
                </button>
                <button type="button" class="global-search-tool is-on" data-search-state="complete" aria-pressed="true" title="Include complete spans">
                    <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                    <span>Complete</span>
                </button>
            </div>
            <div class="global-search-toolbar-group" role="group" aria-label="Include span visibility">
                <span class="global-search-toolbar-label">Visibility</span>
                <button type="button" class="global-search-tool is-on" data-search-access="public" aria-pressed="true" title="Include public spans">
                    <i class="bi bi-globe" aria-hidden="true"></i>
                    <span>Public</span>
                </button>
                <button type="button" class="global-search-tool is-on" data-search-access="shared" aria-pressed="true" title="Include shared spans">
                    <i class="bi bi-share" aria-hidden="true"></i>
                    <span>Shared</span>
                </button>
                <button type="button" class="global-search-tool is-on" data-search-access="private" aria-pressed="true" title="Include private spans">
                    <i class="bi bi-lock" aria-hidden="true"></i>
                    <span>Private</span>
                </button>
            </div>
        </div>
        <div class="global-search-tabs" role="tablist" aria-label="Search result type">
            <button type="button" class="global-search-tab is-on" data-search-tab="spans" role="tab" aria-selected="true" aria-controls="global-search-results">Spans</button>
            <button type="button" class="global-search-tab" data-search-tab="moments" role="tab" aria-selected="false" aria-controls="global-search-results">Moments</button>
        </div>
        <div class="global-search-results" id="global-search-results" role="listbox"></div>
    </div>
</div>
