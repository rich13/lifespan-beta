@extends('errors.layout')

@section('error_code', '419')
@section('error_title', 'Time has run out')
@section('error_message', 'Something to do with sessions...')
@section('error_color', 'warning')
@section('error_icon', 'bi-hourglass-split')

@section('error_details')
<div id="sessionStatus" class="alert alert-secondary mb-4" role="status">
    <div class="d-flex align-items-center justify-content-center">
        <div class="spinner-border spinner-border-sm me-2" role="status">
            <span class="visually-hidden">Loading...</span>
        </div>
        <span id="statusText">Fixing your session...</span>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/fix-419.js') }}"></script>
@endpush 