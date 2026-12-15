@props(['span' => null, 'class' => ''])

@php
use Illuminate\Support\Facades\Auth;
@endphp

<!-- Top Navigation Actions -->
<div class="d-flex align-items-center me-3 {{ $class }}">
    <!-- Global Search -->
    <x-topnav.global-search />
    
    <!-- Action Buttons -->
    <x-shared.action-buttons :span="$span" variant="desktop" />
</div>

<script>
$(document).ready(function() {
    // The bundled loader used to open the New overlay. Capture the click first so
    // the New links navigate to the create page even before assets are rebuilt.
    document.addEventListener('click', function (event) {
        const link = event.target.closest('#new-span-btn, #mobile-new-span-btn');
        if (!link || !link.getAttribute('href')) {
            return;
        }
        event.stopImmediatePropagation();
    }, true);

    // Global keyboard shortcuts for action buttons
    $(document).on('keydown', function(e) {
        // Check for Cmd+K (Mac) or Ctrl+K (Windows/Linux) - New Span
        if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
            e.preventDefault(); // Prevent any potential conflicts
            
            // Check if user is authenticated and button exists
            const newSpanBtn = document.getElementById('new-span-btn');
            if (newSpanBtn) {
                newSpanBtn.click();
            }
        }
        
        // Check for Cmd+I (Mac) or Ctrl+I (Windows/Linux) - Improve Span
        if ((e.metaKey || e.ctrlKey) && e.key === 'i') {
            e.preventDefault(); // Prevent any potential conflicts
            
            // Check if user is authenticated and improve link exists
            const improveSpanBtn = document.getElementById('improve-span-btn');
            if (improveSpanBtn && improveSpanBtn.href) {
                window.location.href = improveSpanBtn.href;
            }
        }
    });
    
    // Initialize Bootstrap tooltips for action buttons (using title attribute)
    const actionButtons = document.querySelectorAll('#new-span-btn, #improve-span-btn');
    actionButtons.forEach(function(button) {
        if (button.hasAttribute('title')) {
            new bootstrap.Tooltip(button, {
                placement: 'bottom'
            });
        }
    });
});
</script> 