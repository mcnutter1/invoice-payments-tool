<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Business;
use App\Models\DocumentAccessEvent;
use App\Models\EmailOutbox;
use App\Models\InsuranceCertificate;
use App\Models\PrivateDocument;
use App\Services\Insurance\InsuranceService;
use App\Services\Invoicing\InvoiceService;
use App\Services\Notifications\LogNotificationGateway;
use App\Services\Notifications\OutboxProcessor;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InsuranceCertificateTest extends TestCase
{
    /** Mirrors a typical small-business E&O policy with a cyber sub-limit. */
    private function settings(array $overrides = []): array
    {
        return array_merge([
            'producer_name' => 'biBERK', 'producer_address' => "P.O. Box 113247\nStamford, CT 06911", 'producer_phone' => '844-472-0967', 'producer_email' => 'customerservice@biberk.com',
            'insured_name' => 'Robert McNutt LLC', 'insured_address' => "32 Weathervane Cir\nCream Ridge, NJ 08514",
            'policies' => [
                ['type' => 'professional', 'insurer' => 'Berkshire Hathaway Direct Insurance Company', 'naic' => '10391', 'policy_number' => 'N8PL063884', 'basis' => 'claims_made',
                    'effective' => '2026-11-30', 'expiration' => '2027-11-30', 'limits' => [['label' => 'Each claim', 'amount' => '1,000,000'], ['label' => 'Aggregate', 'amount' => '$1,000,000']]],
                ['type' => 'cyber', 'insurer' => 'Berkshire Hathaway Direct Insurance Company', 'naic' => '10391', 'policy_number' => 'N8PL063884', 'basis' => 'claims_made',
                    'effective' => '2026-11-30', 'expiration' => '2027-11-30', 'limits' => [['label' => 'Each claim / aggregate', 'amount' => '250000']], 'notes' => 'Sub-limit of policy N8PL063884'],
                ['type' => 'general', 'insurer' => 'Old Carrier', 'policy_number' => 'GL-1', 'effective' => '2025-01-01', 'expiration' => '2026-01-01', 'limits' => []],
            ],
            'description' => 'IT consulting services.', 'signer_name' => 'Robert McNutt', 'signer_title' => 'Managing Member',
            'link_ttl_days' => 30, 'max_downloads' => 2, 'allow_client_requests' => 1,
        ], $overrides);
    }

    private function setupCoi(): array
    {
        Carbon::setTestNow('2026-12-01 15:00:00');
        $owner = $this->makeUser();
        $biz = $this->makeBusiness($owner);
        $client = $this->makeClient($biz, 'Mavericks Group');
        $client->update(['legal_name' => 'Mavericks Group Inc.', 'billing_line1' => '500 Broad St', 'billing_city' => 'Newark', 'billing_state' => 'NJ', 'billing_postal_code' => '07102']);
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $this->settings())->assertRedirect()->assertSessionHas('status', 'Insurance details saved.');

        return [$owner, $biz->fresh(), $client->fresh()];
    }

    private function lastLink(): string
    {
        app(OutboxProcessor::class)->run(10, microtime(true) + 10);
        preg_match('#/coi/([A-Za-z0-9_-]{43})#', end(LogNotificationGateway::$sent)->body, $m);

        return $m[1];
    }

    public function test_settings_store_policies_and_only_current_ones_are_certified(): void
    {
        [$owner, $biz] = $this->setupCoi();
        $svc = app(InsuranceService::class);
        $s = $svc->settings($biz);
        $this->assertCount(3, $s['policies']);
        $this->assertSame([100000000, 100000000], array_column(collect($s['policies'])->firstWhere('type', 'professional')['limits'], 'amount'));
        $this->assertSame('general', end($s['policies'])['type']); // expired policies sort last
        $this->assertSame('Professional Liability (Errors & Omissions)', collect($s['policies'])->firstWhere('type', 'professional')['label']);
        $this->assertSame(['professional', 'cyber'], array_column($svc->currentPolicies($biz), 'type')); // the expired GL policy is left off
        $this->assertSame([], $svc->missing($biz));

        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance")->assertOk()->assertSee('Ready to send')->assertSee('N8PL063884')->assertSee('Expired')->assertSee('In force');
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings")->assertOk()->assertSee('Certificate of insurance')->assertSee('2 policies in force');
        $pdf = $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance/preview")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(0, InsuranceCertificate::count()); // previews are never numbered or stored

        $bad = $this->settings();
        $bad['policies'][0]['expiration'] = '2026-01-01';
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $bad)->assertSessionHasErrors('policies.0.expiration');
        $bad = $this->settings();
        $bad['policies'][0]['limits'][0]['amount'] = 'one million';
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $bad)->assertSessionHasErrors('policies.0.limits.0.amount');

        // Once every policy has expired the certificate can't be issued.
        Carbon::setTestNow('2027-12-01');
        $this->assertContains('A policy that is currently in force (check the effective and expiration dates)', $svc->missing(Business::find($biz->id)));
    }

    public function test_issuing_numbers_signs_stores_and_verifies_certificates(): void
    {
        [$owner, $biz, $client] = $this->setupCoi();
        $this->signIn($owner)->get("/b/{$biz->ulid}/clients/{$client->id}")->assertOk()
            ->assertSee('Send documents')->assertSee('Form W-9')->assertSee('Certificate of insurance')->assertSee('Mavericks Group Inc.');

        $res = $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi/issue", ['holder_name' => '', 'remarks' => 'Re: MSA dated Jan 5, 2027'])->assertOk();
        $cert = InsuranceCertificate::firstOrFail();
        $this->assertSame('COI-2026-0001', $cert->number);
        $this->assertSame('Mavericks Group Inc.', $cert->holder_name); // defaults to the client
        $this->assertSame("500 Broad St\nNewark, NJ 07102", $cert->holder_address);
        $this->assertSame(['professional', 'cyber'], array_column($cert->data['policies'], 'type'));
        $this->assertStringContainsString('Re: MSA', $cert->data['description']);
        $this->assertSame('Robert McNutt', $cert->data['signer']['name']);
        $this->assertSame($owner->id, $cert->issued_by);
        $doc = PrivateDocument::findOrFail($cert->document_id);
        $this->assertSame($doc->sha256, $cert->sha256);
        $this->assertSame(hash('sha256', $doc->contents()), $cert->sha256);
        $this->assertStringContainsString('/Encrypt', $doc->contents()); // opens and prints, but can't be edited
        $this->assertStringContainsString('COI-2026-0001', (string) $res->headers->get('Content-Disposition'));
        $this->assertTrue(AuditEvent::where('action', 'insurance_certificate.issued')->exists());

        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi/issue", ['holder_name' => 'Other Holder LLC', 'holder_address' => '1 Elm St'])->assertOk();
        $this->assertSame('COI-2026-0002', InsuranceCertificate::latest('id')->value('number'));

        // Anyone holding the certificate can verify it.
        $this->flushSession();
        $this->get('/verify/coi/'.$cert->verify_code)->assertOk()->assertSee('Genuine')->assertSee('Mavericks Group Inc.')->assertSee('N8PL063884')
            ->assertSee('$1,000,000')->assertSee('$250,000')->assertSee($cert->sha256);
        $this->get('/verify/coi/nope-nope')->assertNotFound()->assertSee('Certificate not found');

        $this->signIn($owner)->post("/b/{$biz->ulid}/insurance-certificates/{$cert->id}/void", ['reason' => 'Issued to wrong entity'])->assertRedirect();
        $this->flushSession();
        $this->get('/verify/coi/'.$cert->verify_code)->assertOk()->assertSee('Voided')->assertSee('Issued to wrong entity');
        Carbon::setTestNow('2028-01-01');
        $this->get('/verify/coi/'.InsuranceCertificate::latest('id')->value('verify_code'))->assertOk()->assertSee('Policy periods ended');
    }

    public function test_staff_send_uses_expiring_limited_links_and_void_revokes_them(): void
    {
        [$owner, $biz, $client] = $this->setupCoi();
        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi", ['_doc' => 'coi', 'recipients' => ''])->assertSessionHasErrors('coi_recipients');
        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi", ['_doc' => 'coi', 'recipient_emails' => ['compliance@client.test'], 'message' => 'For your vendor file'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'COI-2026-0001 sent to 1 recipient'));
        $this->assertSame('coi', EmailOutbox::latest('id')->value('kind'));
        $raw = $this->lastLink();
        $mail = end(LogNotificationGateway::$sent);
        $this->assertStringContainsString('Certificate of insurance from', $mail->subject);
        $this->assertStringContainsString('/verify/coi/', $mail->body);
        $this->flushSession();

        $this->get('/coi/'.$raw)->assertOk()->assertSee('Download certificate (PDF)')->assertSee('COI-2026-0001')->assertSee('2 downloads left');
        $cert = InsuranceCertificate::firstOrFail();
        $body = $this->post('/coi/'.$raw)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertSame($cert->sha256, hash('sha256', $body)); // the exact certificate that was issued
        $this->assertSame(1, DocumentAccessEvent::where('event', 'coi_downloaded')->count());

        $this->signIn($owner)->post("/b/{$biz->ulid}/insurance-certificates/{$cert->id}/void", ['reason' => 'Replaced'])->assertRedirect();
        $this->flushSession();
        $this->post('/coi/'.$raw)->assertNotFound()->assertSee('no longer available');

        $this->signIn($owner)->get("/b/{$biz->ulid}/clients/{$client->id}?coi=1")->assertOk()->assertSee('COI-2026-0001')->assertSee('Voided');
        $this->signIn($owner)->get("/b/{$biz->ulid}/insurance-certificates/{$cert->id}")->assertOk();
    }

    public function test_client_can_request_certificate_from_invoice_page(): void
    {
        [$owner, $biz, $client] = $this->setupCoi();
        $this->actingSystem($owner);
        $svc = app(InvoiceService::class);
        $inv = $svc->issue($svc->saveDraft($biz, null, ['client_id' => $client->id, 'lines' => [['name' => 'Work', 'quantity' => '1', 'unit_price' => '100']]]));
        $this->signIn($owner)->post("/b/{$biz->ulid}/invoices/{$inv->id}/send", ['recipients' => 'client@example.test']);
        app(OutboxProcessor::class)->run(10, microtime(true) + 10);
        preg_match('#/i/([A-Za-z0-9_-]{43})#', end(LogNotificationGateway::$sent)->body, $m);
        $this->flushSession();
        $this->get('/i/'.$m[1]);
        $this->get('/i/v/'.$inv->ulid)->assertOk()->assertSee('Request certificate');

        $this->post('/i/v/'.$inv->ulid.'/coi')->assertRedirect('/i/v/'.$inv->ulid.'#coi');
        $this->get('/i/v/'.$inv->ulid)->assertSee('Download certificate (PDF)');
        $cert = InsuranceCertificate::firstOrFail();
        $this->assertSame('client', $cert->trigger);
        $this->assertNull($cert->issued_by);
        $this->post('/i/v/'.$inv->ulid.'/coi/download', ['certificate' => $cert->id])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('client@example.test', EmailOutbox::where('kind', 'coi')->value('to_email'));
        $this->assertTrue(AuditEvent::where('action', 'insurance_certificate.sent')->where('actor_type', 'client')->exists());

        $biz->update(['insurance_settings' => array_merge($biz->insurance_settings, ['allow_client_requests' => false])]);
        $this->get('/i/v/'.$inv->ulid)->assertDontSee('Request certificate');
        $this->post('/i/v/'.$inv->ulid.'/coi')->assertNotFound();
    }

    public function test_settings_require_manager_and_certificates_stay_in_their_business(): void
    {
        [$owner, $biz, $client] = $this->setupCoi();
        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi/issue")->assertOk();
        $cert = InsuranceCertificate::firstOrFail();

        $other = $this->makeUser('u_other');
        $otherBiz = $this->makeBusiness($other, 'Other Co');
        $this->signIn($other)->get("/b/{$otherBiz->ulid}/insurance-certificates/{$cert->id}")->assertNotFound();
        $this->signIn($other)->post("/b/{$otherBiz->ulid}/insurance-certificates/{$cert->id}/void", ['reason' => 'x'])->assertNotFound();
        $this->signIn($other)->get("/b/{$biz->ulid}/settings/insurance")->assertNotFound(); // other tenants aren't revealed
        $this->assertNull($cert->fresh()->voided_at);
    }
}
