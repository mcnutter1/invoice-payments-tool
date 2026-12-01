@extends('layouts.public', ['accent' => $accent])
@section('title', 'Certificate of insurance — '.$business->name())
@section('content')
<div class="card card-body text-center">
    @if ($logo)<img src="{{ $logo }}" alt="{{ $business->name() }}" class="mx-auto mb-3 max-h-14">@endif
    <h1>Certificate of insurance from {{ $business->name() }}</h1>
    <p class="mt-2 text-sm text-slate-600">{{ $business->name() }} has shared signed evidence of its insurance coverage with you.</p>
    <dl class="mx-auto mt-4 grid max-w-sm grid-cols-2 gap-x-4 gap-y-1 text-left text-sm">
        <dt class="text-slate-500">Certificate</dt><dd class="font-mono">{{ $cert->number }}</dd>
        <dt class="text-slate-500">Issued</dt><dd>{{ $cert->issued_at->timezone($business->timezone)->format('F j, Y') }}</dd>
        <dt class="text-slate-500">Holder</dt><dd>{{ $cert->holder_name }}</dd>
    </dl>
    <form method="post" action="/coi/{{ $raw }}" class="mt-5">@csrf
        <button class="btn btn-primary btn-lg">Download certificate (PDF)</button>
    </form>
    <p class="mt-3 text-sm"><a href="{{ $cert->verifyUrl() }}">Verify this certificate</a></p>
    <p class="hint mt-4">This link is for {{ $token->recipient_email }} and is available until {{ $token->expires_at->format('F j, Y') }}@if ($remaining !== null) ({{ $remaining }} download{{ $remaining === 1 ? '' : 's' }} left)@endif. The PDF can be printed but not edited.</p>
</div>
@endsection
