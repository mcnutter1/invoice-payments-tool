@extends('layouts.public')
@section('title', 'Certificate link not available')
@section('content')
<div class="card card-body text-center">
    <h1>This certificate link is no longer available</h1>
    <p class="mt-2 text-sm text-slate-600">Certificate links expire after a while or a few downloads, and stop working if the certificate is voided.
        @php $contact = $business?->public_email ? ' at '.$business->public_email : ''; @endphp
        Please ask {{ $business?->name() ?? 'the business that sent it' }} for a current certificate{{ $contact }}.</p>
</div>
@endsection
