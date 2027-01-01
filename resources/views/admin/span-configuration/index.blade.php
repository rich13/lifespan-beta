@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Span Configuration'],
    ]" />
@endsection

@section('content')
@php
    $spanTypes = $span_types ?? [];
    $datedTypes = array_values(array_filter($spanTypes, fn (array $type) => ! $type['timeless']));
    $timelessTypes = array_values(array_filter($spanTypes, fn (array $type) => $type['timeless']));
    $firstTypeId = $datedTypes[0]['id'] ?? $timelessTypes[0]['id'] ?? null;
@endphp
<div class="py-4" id="admin-span-configuration">
    <p class="text-muted mb-4">
        Each card is a span type. Select a card to see its schema, subtypes, and the connections that type can take,
        both as the subject and as the object.
        The original
        <a href="{{ route('admin.span-types.index') }}">span types</a>
        and
        <a href="{{ route('admin.connection-types.index') }}">connection types</a>
        pages are still available for editing.
    </p>

    @if ($spanTypes === [])
        <p class="text-muted mb-0">No span types are defined yet.</p>
    @else
        <div class="span-configuration-layout">
            <div class="span-configuration-card-groups">
                @if ($datedTypes !== [])
                    <section class="span-configuration-group">
                        <h2 class="h6 span-configuration-group-title">Needs dates</h2>
                        <div class="span-configuration-cards">
                            @foreach ($datedTypes as $type)
                                @include('admin.span-configuration.partials.type-card', [
                                    'type' => $type,
                                    'firstTypeId' => $firstTypeId,
                                ])
                            @endforeach
                        </div>
                    </section>
                @endif

                @if ($timelessTypes !== [])
                    <section class="span-configuration-group">
                        <h2 class="h6 span-configuration-group-title">Timeless</h2>
                        <div class="span-configuration-cards">
                            @foreach ($timelessTypes as $type)
                                @include('admin.span-configuration.partials.type-card', [
                                    'type' => $type,
                                    'firstTypeId' => $firstTypeId,
                                ])
                            @endforeach
                        </div>
                    </section>
                @endif
            </div>

            <aside class="span-configuration-panel">
                @foreach ($spanTypes as $type)
                    <div class="span-configuration-connections {{ $type['id'] === $firstTypeId ? '' : 'd-none' }}"
                         data-type-id="{{ $type['id'] }}">
                        @if ($type['subtypes'] !== [])
                            <div class="card span-configuration-subtypes mb-3">
                                <div class="card-body">
                                    <h2 class="h6 mb-2">Subtypes for {{ $type['name'] }}</h2>
                                    <div class="d-flex flex-wrap gap-1">
                                        @foreach ($type['subtypes'] as $subtype)
                                            <span class="badge bg-primary text-white">{{ $subtype }}</span>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        @endif

                        <div class="card span-configuration-schema mb-3">
                            <div class="card-body">
                                <h2 class="h6 mb-2">Schema for {{ $type['name'] }}</h2>
                                @if ($type['schema_fields'] === [])
                                    <p class="text-muted small mb-0">This type has no schema fields.</p>
                                @else
                                    <div class="span-configuration-schema-list">
                                        @foreach ($type['schema_fields'] as $field)
                                            <div class="span-configuration-schema-field">
                                                <div class="d-flex justify-content-between align-items-start gap-2">
                                                    <div>
                                                        <span class="fw-semibold">{{ $field['label'] }}</span>
                                                        <code>{{ $field['name'] }}</code>
                                                    </div>
                                                    @if ($field['required'])
                                                        <span class="badge bg-warning text-dark">Required</span>
                                                    @endif
                                                </div>
                                                <div class="small text-muted">
                                                    {{ $field['type'] }}
                                                    @if ($field['component'] !== '' && $field['component'] !== $field['type'])
                                                        · {{ $field['component'] }}
                                                    @endif
                                                    @if ($field['default'] !== null)
                                                        · default {{ $field['default'] }}
                                                    @endif
                                                </div>
                                                @if ($field['help'] !== '')
                                                    <p class="small mb-1">{{ $field['help'] }}</p>
                                                @endif
                                                @if ($field['options'] !== [] && $field['name'] !== 'subtype')
                                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                                        @foreach ($field['options'] as $option)
                                                            <span class="badge bg-light text-dark">{{ $option }}</span>
                                                        @endforeach
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>

                        <h2 class="h5 mb-1">Connections for {{ $type['name'] }}</h2>
                        <p class="text-muted small mb-3">
                            {{ count($type['as_subject']) }} as subject,
                            {{ count($type['as_object']) }} as object.
                        </p>

                        <h3 class="h6">As subject</h3>
                        @if ($type['as_subject'] === [])
                            <p class="text-muted">This type cannot start a connection as the subject.</p>
                        @else
                            <div class="span-configuration-connection-list mb-4">
                                @foreach ($type['as_subject'] as $connection)
                                    @include('admin.span-configuration.partials.connection', [
                                        'connection' => $connection,
                                        'typeName' => $type['name'],
                                        'typeId' => $type['id'],
                                        'direction' => 'subject',
                                    ])
                                @endforeach
                            </div>
                        @endif

                        <h3 class="h6">As object</h3>
                        @if ($type['as_object'] === [])
                            <p class="text-muted mb-0">This type cannot receive a connection as the object.</p>
                        @else
                            <div class="span-configuration-connection-list">
                                @foreach ($type['as_object'] as $connection)
                                    @include('admin.span-configuration.partials.connection', [
                                        'connection' => $connection,
                                        'typeName' => $type['name'],
                                        'typeId' => $type['id'],
                                        'direction' => 'object',
                                    ])
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </aside>
        </div>
    @endif
</div>
@endsection
