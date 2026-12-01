<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Models\Business;
use App\Models\Client;
use App\Models\InsuranceCertificate;
use App\Models\Invoice;
use App\Models\PrivateDocument;
use App\Models\PublicToken;
use App\Services\Audit;
use App\Services\Documents\DocumentStore;
use App\Services\Insurance\InsuranceService;
use App\Services\PublicAccess\ClientActivity;
use App\Services\PublicAccess\PublicLinkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Client-side certificates of insurance: expiring download links, invoice-page requests, and public verification. */
class PublicInsuranceController extends Controller
{
    public function __construct(private readonly PublicLinkService $links, private readonly InsuranceService $insurance, private readonly DocumentStore $docs) {}

    private function token(string $raw): ?PublicToken
    {
        $t = $this->links->find($raw, 'coi');

        return $t && (! $t->max_uses || $t->use_count < $t->max_uses) ? $t : null;
    }

    private function unavailable(?PublicToken $t = null)
    {
        return response()->view('public.coi-unavailable', ['business' => $t ? Business::find($t->business_id) : null], 404);
    }

    /** Landing page only: link scanners that open the email link never receive the PDF. */
    public function show(string $raw)
    {
        $t = $this->token($raw);
        if (! $t) return $this->unavailable(PublicToken::where('token_hash', hash('sha256', $raw))->where('purpose', 'coi')->first());
        $business = Business::findOrFail($t->business_id);
        $cert = InsuranceCertificate::where('business_id', $business->id)->findOrFail($t->insurance_certificate_id);

        return view('public.coi', ['business' => $business, 'token' => $t, 'raw' => $raw, 'cert' => $cert,
            'remaining' => $t->max_uses ? max(0, $t->max_uses - $t->use_count) : null,
            'logo' => $this->docs->dataUri($business->logo), 'accent' => $business->brand('accent')]);
    }

    public function download(Request $request, string $raw)
    {
        $t = $this->token($raw);
        if (! $t) return $this->unavailable(PublicToken::where('token_hash', hash('sha256', $raw))->first());
        $business = Business::findOrFail($t->business_id);
        $cert = InsuranceCertificate::where('business_id', $business->id)->whereNull('voided_at')->find($t->insurance_certificate_id);
        if (! $cert) return $this->unavailable($t);
        $t->forceFill(['use_count' => $t->use_count + 1, 'first_used_at' => $t->first_used_at ?? now(), 'last_used_at' => now()])->save();
        $this->record($request, $t, $business, $cert);

        return $this->pdfResponse($cert, $business);
    }

    /** "Request certificate" on the invoice page: issues one for the client, emails it and offers it right away. */
    public function requestFromInvoice(Request $request, string $ulid)
    {
        [$invoice, $t, $business] = $this->invoiceContext($request, $ulid);
        $key = 'coi-request:'.$invoice->id;
        if (RateLimiter::tooManyAttempts($key, 3)) throw new DomainException('A certificate was already requested several times today. Please check your email or contact '.$business->name().'.');
        RateLimiter::hit($key, 86400);
        $to = $t->recipient_email ?: ($invoice->deliveryRecipients()[0] ?? null);
        if (! $to) throw new DomainException('We couldn’t find an email address for this invoice. Please contact '.$business->name().'.');
        $client = Client::where('business_id', $business->id)->findOrFail($invoice->client_id);
        $cert = $this->insurance->send($business, $client, [$to], 'client', $invoice);

        return redirect('/i/v/'.$invoice->ulid.'#coi')->with('status', 'We emailed '.$business->name().'’s certificate of insurance to '.$to.'. You can also download it now.')
            ->with('coi_ready', $cert->id);
    }

    public function downloadFromInvoice(Request $request, string $ulid)
    {
        [$invoice, $t, $business] = $this->invoiceContext($request, $ulid);
        $cert = InsuranceCertificate::where('business_id', $business->id)->where('client_id', $invoice->client_id)->whereNull('voided_at')
            ->whereKey((int) $request->input('certificate'))->first() ?? abort(404);
        $this->record($request, $t, $business, $cert, $invoice);

        return $this->pdfResponse($cert, $business);
    }

    /** Public verification: anyone holding the certificate can confirm it is genuine and current. */
    public function verify(string $code)
    {
        $cert = InsuranceCertificate::where('verify_code', strtolower($code))->first();
        if (! $cert) return response()->view('public.coi-verify', ['cert' => null], 404);
        $business = Business::findOrFail($cert->business_id);

        return view('public.coi-verify', ['cert' => $cert, 'business' => $business, 'status' => $this->insurance->status($cert, $business),
            'logo' => $this->docs->dataUri($business->logo), 'accent' => $business->brand('accent')]);
    }

    private function invoiceContext(Request $request, string $ulid): array
    {
        $invoice = Invoice::where('ulid', strtolower($ulid))->first() ?? abort(404);
        $t = $this->links->granted($request, 'invoice_view', fn ($t) => $t->invoice_id === $invoice->id) ?? abort(404);
        $business = Business::findOrFail($invoice->business_id);
        abort_unless($invoice->status === 'issued' && $this->insurance->settings($business)['allow_client_requests'] && $this->insurance->ready($business), 404);

        return [$invoice, $t, $business];
    }

    private function record(Request $request, PublicToken $t, Business $business, InsuranceCertificate $cert, ?Invoice $invoice = null): void
    {
        $e = app(ClientActivity::class)->record($request, [
            'business_id' => $business->id, 'public_token_id' => $t->id, 'invoice_id' => $invoice?->id ?? $t->invoice_id, 'event' => 'coi_downloaded',
        ], $t->recipient_email);
        Audit::log($business, 'insurance_certificate.downloaded', $cert, null, ['number' => $cert->number, 'email' => $t->recipient_email,
            'source' => ClientActivity::source($request->userAgent(), $e->probable_automation, $e->automation_reason)], null, 'client');
    }

    private function pdfResponse(InsuranceCertificate $cert, Business $business)
    {
        $doc = PrivateDocument::where('business_id', $business->id)->findOrFail($cert->document_id);
        $name = 'Certificate of insurance '.preg_replace('/[^A-Za-z0-9 .-]+/', '', $business->name()).' '.$cert->number.'.pdf';

        return response($doc->contents(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
