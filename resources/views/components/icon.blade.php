@props([
    'type' => null,           // The type identifier (e.g., 'person', 'family', etc.)
    'category' => 'span',     // The category: 'span', 'connection', 'status', 'action', 'subtype'
    'size' => null,           // Optional size class (e.g., 'fs-4', 'fs-5')
    'class' => '',            // Additional CSS classes
    'span' => null,           // Span object - if provided, automatically determines type/subtype
    'connection' => null,     // Connection object - if provided, automatically determines type
    'parent' => null,         // Parent span from connection - if provided, shows parent span icon
    'child' => null,          // Child span from connection - if provided, shows child span icon
    'preferSubtype' => true,  // For thing spans, prefer subtype icon over type icon
    'spanType' => null,       // Span type for category=subtype lookups
])

@php
    $iconClass = 'bi';
    
    // Add size class if provided
    if ($size) {
        $iconClass .= ' ' . $size;
    }
    
    // Add additional classes
    if ($class) {
        $iconClass .= ' ' . $class;
    }
    
    // Auto-determine type and category if span or connection is provided
    if ($span) {
        $type = $span->type_id;
        $category = 'span';
        
        // For thing spans, check if we should use subtype
        if ($type === 'thing' && $preferSubtype && isset($span->metadata['subtype'])) {
            $spanType = $span->type_id;
            $type = $span->metadata['subtype'];
            $category = 'subtype';
        }
    } elseif ($parent) {
        // Show parent span icon from connection
        $type = $parent->type_id;
        $category = 'span';
        
        // For thing spans, check if we should use subtype
        if ($type === 'thing' && $preferSubtype && isset($parent->metadata['subtype'])) {
            $spanType = $parent->type_id;
            $type = $parent->metadata['subtype'];
            $category = 'subtype';
        }
    } elseif ($child) {
        // Show child span icon from connection
        $type = $child->type_id;
        $category = 'span';
        
        // For thing spans, check if we should use subtype
        if ($type === 'thing' && $preferSubtype && isset($child->metadata['subtype'])) {
            $spanType = $child->type_id;
            $type = $child->metadata['subtype'];
            $category = 'subtype';
        }
    } elseif ($connection) {
        $type = $connection->type_id;
        $category = 'connection';
    }
    
    $iconName = \App\Support\BootstrapIconMap::suffix($category, $type, $spanType);
@endphp

<i class="{{ $iconClass }} bi-{{ $iconName }}"></i>
