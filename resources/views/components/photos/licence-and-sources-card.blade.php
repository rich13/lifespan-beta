@props(['photo'])

@php
    $meta = $photo->metadata ?? [];
    $importSource = \App\Support\PhotoImportSource::forSpan($photo);
    $licence = $meta['license'] ?? null;
    $hasLicence = (!empty($licence) && !is_numeric($licence)) || !empty($meta['license_url']);
    $hasAttribution = isset($meta['requires_attribution']) || !empty($meta['author']);
    $hasImportSource = $importSource['label'] || $importSource['url'] || !empty($importSource['extra_links']);
    $isDirectUpload = \App\Support\PhotoImportSource::isDirectUpload($photo);
    $uploaderSpan = $isDirectUpload ? \App\Support\PhotoImportSource::uploaderSpan($photo) : null;
    $uploaderName = $isDirectUpload ? \App\Support\PhotoImportSource::uploaderName($photo) : null;
    $hasUploader = $isDirectUpload && !empty($uploaderName);
    $uploaderAccessible = $uploaderSpan && ($uploaderSpan->isPublic() || (auth()->check() && $uploaderSpan->isAccessibleBy(auth()->user())));
    $showCard = $hasLicence || $hasAttribution || $hasImportSource || $hasUploader;
@endphp

@if($showCard)
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">
                <i class="bi bi-journal-text me-2"></i>Licence &amp; sources
            </h5>
        </div>
        <div class="card-body">
            <dl class="row mb-0">

                @if($hasLicence)
                    <dt class="col-sm-5">Licence</dt>
                    <dd class="col-sm-7">
                        @if(!empty($meta['license_url']))
                            <a href="{{ $meta['license_url'] }}" target="_blank" rel="noopener noreferrer" class="text-break">
                                {{ (!empty($licence) && !is_numeric($licence)) ? $licence : 'View licence' }}
                                <i class="bi bi-box-arrow-up-right ms-1 photo-source-external-icon"></i>
                            </a>
                        @else
                            <span class="text-break">{{ $licence }}</span>
                        @endif
                    </dd>
                @endif

                @if(isset($meta['requires_attribution']))
                    <dt class="col-sm-5">Attribution</dt>
                    <dd class="col-sm-7">
                        <span class="badge bg-{{ $meta['requires_attribution'] ? 'warning' : 'secondary' }}">
                            {{ $meta['requires_attribution'] ? 'Required' : 'Not required' }}
                        </span>
                    </dd>
                @endif

                @if(!empty($meta['author']))
                    <dt class="col-sm-5">Author / creator</dt>
                    <dd class="col-sm-7"><span class="text-break">{{ $meta['author'] }}</span></dd>
                @endif

                @if($hasUploader)
                    <dt class="col-sm-5">Uploaded by</dt>
                    <dd class="col-sm-7">
                        @if($uploaderAccessible)
                            <x-span-link :span="$uploaderSpan" />
                        @else
                            <span class="text-break">{{ $uploaderName }}</span>
                        @endif
                    </dd>
                @endif

                @if($importSource['label'] || $importSource['url'])
                    <dt class="col-sm-5">Imported from</dt>
                    <dd class="col-sm-7">
                        @if($importSource['url'])
                            <a href="{{ $importSource['url'] }}" target="_blank" rel="noopener noreferrer" class="text-break">
                                {{ $importSource['label'] ?: 'Original photo' }}
                                <i class="bi bi-box-arrow-up-right ms-1 photo-source-external-icon"></i>
                            </a>
                        @else
                            <span class="text-break">{{ $importSource['label'] }}</span>
                        @endif
                    </dd>
                @endif

                @if(!empty($importSource['extra_links']))
                    <dt class="col-sm-5">Source links</dt>
                    <dd class="col-sm-7">
                        <ul class="list-unstyled mb-0">
                            @foreach($importSource['extra_links'] as $link)
                                <li class="mb-1">
                                    <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="text-break">
                                        {{ $link['label'] }}
                                        <i class="bi bi-box-arrow-up-right ms-1 photo-source-external-icon"></i>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </dd>
                @endif

            </dl>
        </div>
    </div>
@endif
