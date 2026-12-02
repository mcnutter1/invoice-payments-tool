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
            'producer_name' => 'biBERK', 'producer_address' => "P.O. Box 113247\nStamford, CT 06911", 'producer_phone' => '844-472-0967', 'producer_fax' => '203-654-3613', 'producer_email' => 'customerservice@biberk.com',
            'insured_name' => 'Robert McNutt LLC', 'insured_address' => "32 Weathervane Cir\nCream Ridge, NJ 08514",
            'policies' => [
                ['type' => 'professional', 'insurer' => 'Berkshire Hathaway Direct Insurance Company', 'naic' => '10391', 'policy_number' => 'N8PL063884', 'basis' => 'claims_made',
                    'effective' => '2026-11-30', 'expiration' => '2027-11-30', 'limits' => [['label' => 'Each claim', 'amount' => '1,000,000'], ['label' => 'Aggregate', 'amount' => '$1,000,000']]],
                ['type' => 'cyber', 'insurer' => 'Berkshire Hathaway Direct Insurance Company', 'naic' => '10391', 'policy_number' => 'N8PL063884', 'basis' => 'claims_made',
                    'effective' => '2026-11-30', 'expiration' => '2027-11-30', 'limits' => [['label' => 'Each claim / aggregate', 'amount' => '250000']], 'notes' => 'Sub-limit of policy N8PL063884'],
                ['type' => 'general', 'insurer' => 'Old Carrier', 'policy_number' => 'GL-1', 'effective' => '2025-01-01', 'expiration' => '2026-01-01', 'limits' => []],
            ],
            'description' => 'IT consulting services.', 'signer_name' => 'Robert McNutt', 'signer_title' => 'Managing Member', 'attest' => 1,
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
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $this->settings())->assertRedirect()->assertSessionHas('status', 'Insurance details saved and attested.');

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
        $this->assertSame('Robert McNutt', $cert->data['attestation']['name']);
        $this->assertSame($owner->email, $cert->data['attestation']['email']);
        $this->assertStringContainsString('attest on behalf of Robert McNutt LLC that the insurance policies', $cert->data['attestation']['text']);
        $this->assertSame('203-654-3613', $cert->data['producer']['fax']);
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

    public function test_attestation_is_required_and_must_be_renewed_when_policies_change(): void
    {
        [$owner, $biz] = $this->setupCoi();
        $svc = app(InsuranceService::class);
        $this->assertNotNull($svc->attestation($biz));
        $this->assertTrue(AuditEvent::where('action', 'insurance.attested')->exists());

        // Saving unrelated changes without re-attesting keeps the attestation.
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", array_merge($this->settings(), ['attest' => 0, 'link_ttl_days' => 14]))->assertRedirect();
        $this->assertNotNull($svc->attestation(Business::find($biz->id)));

        // Changing a limit invalidates it until the signer attests again.
        $changed = $this->settings(['attest' => 0]);
        $changed['policies'][0]['limits'][0]['amount'] = '2,000,000';
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $changed)->assertSessionHas('status', fn ($s) => str_contains($s, 'A new attestation'));
        $biz = Business::find($biz->id);
        $this->assertNull($svc->attestation($biz));
        $this->assertFalse($svc->ready($biz));
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance")->assertOk()->assertSee('Needs a new attestation');
        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$this->makeClient($biz, 'X Co')->id}/coi/issue")->assertSessionHas('error', fn ($e) => str_contains($e, 'A new attestation'));

        $changed['attest'] = 1;
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $changed)->assertRedirect();
        $this->assertTrue($svc->ready(Business::find($biz->id)));
    }

    /** Fragments positioned like a carrier-issued ACORD 25 (flattened PDF, words split mid-way). */
    private function acordItems(): array
    {
        $f = fn ($x, $y, $t) => ['x' => $x, 'y' => $y, 'text' => $t];

        return [
            $f(347.8, 618.0, 'Ex'), $f(347.8, 618.0, 'ample Mutual Insurance Company'), $f(553.1, 616.8, '12345'), $f(515.2, 748.5, '03/02/2027'),
            $f(24.0, 598.0, 'Acme Consulting LLC'), $f(24.0, 578.8, '1 Main St'), $f(24.0, 569.1, 'Austin, TX 78701-'),
            $f(25.5, 653.5, 'S'), $f(25.5, 653.5, 'URE AGENCY'), $f(25.5, 643.9, 'P.'), $f(33.2, 643.9, 'O'), $f(39.5, 643.9, '. Box 9'), $f(25.5, 634.3, 'Hartford, CT 06101'),
            $f(515.2, 653.2, '800-555-0101'), $f(354.0, 653.2, '800-555-0100'), $f(354.0, 639.8, 'h'), $f(354.0, 639.8, 'elp@sure.example'),
            // General liability section with a policy and limits.
            $f(24.2, 480.0, 'A'), $f(250.0, 476.0, 'GL-778'), $f(335.7, 476.0, '03/01/2027'), $f(383.7, 476.0, '03/01/2028'), $f(208.0, 476.0, 'Y'),
            $f(521.8, 472.1, '$1,000,000'), $f(521.8, 424.8, '$2,000,000'),
            // The free-form row.
            $f(24.2, 244.0, 'A'), $f(42.4, 243.9, 'Professional Liability (Errors & '), $f(42.4, 234.3, 'O'), $f(42.4, 234.3, 'missions): Claims-Made'),
            $f(244.8, 237.9, 'P'), $f(244.8, 237.9, 'L-5501'), $f(437.6, 243.9, 'Per Occurrence/'), $f(444.9, 234.3, '  Aggregate'),
            $f(335.7, 238.9, '03'), $f(335.7, 238.9, '/01/2027'), $f(383.7, 238.9, '03'), $f(383.7, 238.9, '/01/2028'), $f(515.7, 244.0, '$1,000,000/'), $f(515.7, 234.3, '$3,000,000'),
            $f(24.0, 201.1, 'C'), $f(24.0, 201.1, 'yber Liability coverage of $500'), $f(165.0, 201.1, ','), $f(167.8, 201.1, '000 for policy #'), $f(234.8, 201.1, 'P'),
            $f(242.0, 201.1, 'L-5501 with effective dates 03/01/2027 to 03/01/2028 expiration date.'),
            $f(24.8, 99.8, 'Holder Co'),
        ];
    }

    public function test_acord_importer_reads_carrier_certificate_layout(): void
    {
        $r = app(\App\Services\Insurance\AcordImporter::class)->fromItems($this->acordItems());
        $s = $r['settings'];
        $this->assertSame('2027-03-02', $r['certificate_date']);
        $this->assertSame(['SURE AGENCY', "P.O. Box 9\nHartford, CT 06101", '800-555-0100', '800-555-0101', 'help@sure.example'],
            [$s['producer_name'], $s['producer_address'], $s['producer_phone'], $s['producer_fax'], $s['producer_email']]);
        $this->assertSame(['Acme Consulting LLC', "1 Main St\nAustin, TX 78701"], [$s['insured_name'], $s['insured_address']]);
        $this->assertSame(['general', 'professional', 'cyber'], array_column($s['policies'], 'type'));

        [$gl, $eo, $cyber] = $s['policies'];
        $this->assertSame(['Example Mutual Insurance Company', '12345', 'GL-778', '2027-03-01', '2028-03-01', true], [$gl['insurer'], $gl['naic'], $gl['policy_number'], $gl['effective'], $gl['expiration'], $gl['additional_insured']]);
        $this->assertSame([['label' => 'Each occurrence', 'amount' => 100000000], ['label' => 'General aggregate', 'amount' => 200000000]], $gl['limits']);
        $this->assertSame(['Professional Liability (Errors & Omissions)', 'claims_made', 'PL-5501'], [$eo['label'], $eo['basis'], $eo['policy_number']]);
        $this->assertSame([['label' => 'Per Occurrence', 'amount' => 100000000], ['label' => 'Aggregate', 'amount' => 300000000]], $eo['limits']);
        $this->assertSame(['Cyber Liability', 'PL-5501', 50000000, 'Sub-limit of policy PL-5501'], [$cyber['label'], $cyber['policy_number'], $cyber['limits'][0]['amount'], $cyber['notes']]);
        $this->assertSame([], $r['warnings']);
    }

    public function test_importing_prefills_the_form_and_keeps_the_carrier_certificate_as_evidence(): void
    {
        [$owner, $biz] = $this->setupCoi();
        $parsed = app(\App\Services\Insurance\AcordImporter::class)->fromItems($this->acordItems());
        $this->mock(\App\Services\Insurance\AcordImporter::class)->shouldReceive('parse')->once()->andReturn($parsed);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('acord25.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance/import", ['certificate' => $file])
            ->assertRedirect("/b/{$biz->ulid}/settings/insurance")->assertSessionHas('imported')->assertSessionHasInput('producer_name', 'SURE AGENCY');
        $input = session()->getOldInput();
        $doc = PrivateDocument::where('kind', 'insurance_evidence')->firstOrFail();
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance")->assertOk()->assertSee('Read 3 policies from the SURE AGENCY certificate')->assertSee('GL-778')->assertSee('N8PL063884');
        $this->assertSame('biBERK', app(InsuranceService::class)->settings(Business::find($biz->id))['producer_name']); // nothing saved yet

        // Saving the reviewed form with the attestation stores the evidence reference.
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", array_merge($input, ['attest' => 1]))->assertRedirect()->assertSessionHasNoErrors();
        $s = app(InsuranceService::class)->settings($biz = Business::find($biz->id));
        $this->assertSame('SURE AGENCY', $s['producer_name']);
        $this->assertSame($doc->id, $s['evidence']['document_id']);
        $this->assertSame('2027-03-02', $s['evidence']['date']);
        $this->assertContains('N8PL063884', array_column($s['policies'], 'policy_number')); // other policies are kept
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance/evidence")->assertOk();
    }

    /** Text pages laid out like a carrier policy: welcome page, declarations (2 pages), coverage form, cyber endorsement. */
    private function declarationsPages(): array
    {
        return [
            "Welcome to the policy!\nPolicy Number: PL-555\nYearly: \$600",
            "Issue Dated: 01/10/2027\n\nMISCELLANEOUS PROFESSIONAL LIABILITY\nPolicy Number: PL-555 \tRenewal of: NEW\nCarrier:  Example Mutual Insurance Company ‒ A Stock Company\n\n"
                ."THIS IS A CLAIMS MADE POLICY. CLAIM EXPENSE IS INCLUDED IN THE LIMIT OF INSURANCE AND RETENTION.\n\nDECLARATIONS\n\n"
                ."        [1]   Named Insured and Mailing Address Agency\n   Robert McNutt LLC\n   32 Weathervane Cir\n   Cream Ridge, NJ 08514\n\n\nAdditional Insured Names\n\n\nSAMPLE AGENCY\nPO Box 1\nHartford, CT 06101\n\n"
                ."[2] Policy Period\nFrom 01/15/2027 to 01/15/2028 12:01 AM standard time.\n\n[3] Retroactive Date\n          Jan 15 2025 12:01AM\n\n[4] Schedule of Insured Services\n IT Consulting\n Software Development\n\n"
                ."[5] Limits of Insurance \$2,000,000 Each Wrongful Act\n\n\$3,000,000 Total Limit of Insurance\n\n[6] Retention \$2,500 \tEach Wrongful Act\n"
                ."[7] Net Variable Premium \$150.00\n Net Premium                \$600.00\n",
            "Page 2 of 2\n[8] Short Rate Cancellation Penalty:\n\n 10.0%\n[9] Forms Attached at Issuance\n\nMPL 00 00 12 23 – Miscellaneous Professional Liability Coverage Form\nMPL 00 61 03 18 – Security and Privacy Liability Coverage\n\n____________\nBy acceptance of this policy",
            "3. Sub-Limits\na. Disciplinary Proceedings Claim Ex-\npense\nThe most the Company will pay shall be \$10,000, no matter how many\nc. Subpoena Assistance\nThe Company’s total payment shall not exceed \$15,000 for each Policy Period\nOne Year  = 100%\nUnlimited = 250%",
            "SECURITY AND PRIVACY LIABILITY COVERAGE\nENDORSEMENT RETROACTIVE DATE :\nJan 15 2026 12:00AM\nCyber Liability\nThe most the Company will pay for Cyber Liability shall be\n\$500,000, no matter how many:",
        ];
    }

    public function test_declarations_importer_reads_policy_terms(): void
    {
        $r = app(\App\Services\Insurance\DeclarationsImporter::class)->fromPages($this->declarationsPages());
        [$pl, $cyber] = $r['settings']['policies'];
        $this->assertSame([], $r['warnings']);
        $this->assertSame(['PL-555', '2027-01-10', 'SAMPLE AGENCY'], [$r['policy_number'], $r['certificate_date'], $r['producer']]);
        $this->assertSame(['Robert McNutt LLC', "32 Weathervane Cir\nCream Ridge, NJ 08514"], [$r['settings']['insured_name'], $r['settings']['insured_address']]);
        $this->assertSame(['professional', 'Example Mutual Insurance Company', 'claims_made', '2027-01-15', '2028-01-15'], [$pl['type'], $pl['insurer'], $pl['basis'], $pl['effective'], $pl['expiration']]);
        $this->assertSame([['label' => 'Each wrongful act', 'amount' => 200000000], ['label' => 'Aggregate', 'amount' => 300000000]], $pl['limits']);
        $this->assertSame(['Miscellaneous Professional Liability', '2025-01-15', 'IT Consulting, Software Development', 250000, 60000, true],
            [$pl['coverage_form'], $pl['retroactive_date'], $pl['insured_services'], $pl['retention'], $pl['premium'], $pl['defense_within_limits']]);
        $this->assertSame(['NEW', '10.0%'], [$pl['declarations']['renewal_of'], $pl['declarations']['cancellation_penalty']]);
        $this->assertSame(['MPL 00 00 12 23', 'MPL 00 61 03 18'], array_column($pl['declarations']['forms'], 'code'));
        $this->assertSame([1000000, 1500000], array_column($pl['declarations']['sub_limits'], 'amount'));
        $this->assertSame(['One year', 'Unlimited'], array_column($pl['declarations']['erp'], 'term'));
        $this->assertSame(['cyber', 50000000, '2026-01-15', null], [$cyber['type'], $cyber['limits'][0]['amount'], $cyber['retroactive_date'], $cyber['premium']]);
        $this->assertStringContainsString('Sub-limit of policy PL-555', $cyber['notes']);
        $this->assertStringContainsString('MPL 00 61 03 18', $cyber['notes']);
    }

    public function test_importing_declarations_adds_terms_to_matching_policies(): void
    {
        [$owner, $biz, $client] = $this->setupCoi();
        $pages = $this->declarationsPages();
        foreach ($pages as &$p) $p = str_replace(['PL-555', '01/15/2027 to 01/15/2028', 'Jan 15 2025'], ['N8PL063884', '11/30/2026 to 11/30/2027', 'Nov 30 2026'], $p);
        unset($p);
        $this->mock(\App\Services\Insurance\DeclarationsImporter::class)->makePartial()->shouldReceive('pages')->once()->andReturn($pages);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('policy.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance/import", ['certificate' => $file])->assertRedirect("/b/{$biz->ulid}/settings/insurance")->assertSessionHas('imported');
        $input = session()->getOldInput();
        $this->assertSame('biBERK', $input['producer_name']); // declarations don't overwrite the agency already on file
        $this->assertCount(3, $input['policies']); // merged into the existing E&O and cyber lines, GL kept
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance")->assertOk()->assertSee('Read the declarations page for policy N8PL063884')->assertSee('MPL 00 61 03 18');

        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $input)->assertRedirect()->assertSessionHasNoErrors();
        $svc = app(InsuranceService::class);
        $biz = Business::find($biz->id);
        $this->assertNull($svc->attestation($biz)); // retention and retro date are attested terms
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", array_merge($input, ['attest' => 1]))->assertSessionHasNoErrors();
        $s = $svc->settings($biz = Business::find($biz->id));
        $pl = collect($s['policies'])->firstWhere('type', 'professional');
        $doc = PrivateDocument::where('kind', 'insurance_evidence')->firstOrFail();
        $this->assertSame(['10391', 250000, 60000, '2026-11-30', $doc->id, $doc->sha256], [$pl['naic'], $pl['retention'], $pl['premium'], $pl['retroactive_date'], $pl['declarations']['document_id'], $pl['declarations']['sha256']]);
        $this->assertSame(500000_00, collect($s['policies'])->firstWhere('type', 'cyber')['limits'][0]['amount']);
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance/declarations/{$doc->id}")->assertOk();
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance/declarations/999")->assertNotFound();

        // A forged document id or fingerprint isn't accepted from the form.
        $forged = $input;
        $forged['policies'][0]['declarations'] = json_encode(['document_id' => 999, 'sha256' => str_repeat('a', 64), 'forms' => []]);
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $forged)->assertSessionHasNoErrors();
        $this->assertSame([null, null], array_values(array_intersect_key($svc->settings(Business::find($biz->id))['policies'][0]['declarations'], array_flip(['document_id', 'sha256']))));
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", array_merge($input, ['attest' => 1]))->assertSessionHasNoErrors();

        // Certificates print the terms but never the premium or internal document ids.
        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi/issue", [])->assertOk();
        $p = InsuranceCertificate::firstOrFail()->data['policies'][0];
        $this->assertArrayNotHasKey('premium', $p);
        $this->assertSame(['issued' => '2027-01-10', 'sha256' => $doc->sha256], $p['declarations']);
        $this->assertSame([250000, 'IT Consulting, Software Development'], [$p['retention'], $p['insured_services']]);
    }

    public function test_blank_description_is_built_from_the_policies(): void
    {
        [$owner, $biz, $client] = $this->setupCoi();
        $input = $this->settings(['description' => '']);
        $input['policies'][0] += ['retroactive_date' => '2026-11-30', 'retention' => '1,000', 'insured_services' => 'IT Consulting', 'defense_within_limits' => 1];
        $this->signIn($owner)->post("/b/{$biz->ulid}/settings/insurance", $input)->assertSessionHasNoErrors();
        $this->signIn($owner)->get("/b/{$biz->ulid}/settings/insurance")->assertOk()->assertSee('Operations: IT Consulting services provided by Robert McNutt LLC.');

        $this->signIn($owner)->post("/b/{$biz->ulid}/clients/{$client->id}/coi/issue", ['remarks' => 'Re: MSA'])->assertOk();
        $d = InsuranceCertificate::firstOrFail()->data['description'];
        $this->assertStringContainsString('claims-made basis with a retroactive date of 11/30/2026; defense costs are included within the limits; retention $1,000 each claim.', $d);
        $this->assertStringContainsString('Cyber Liability coverage of $250,000 is a sub-limit of policy N8PL063884', $d);
        $this->assertStringContainsString('not an additional insured', $d);
        $this->assertStringEndsWith('Re: MSA', $d);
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
