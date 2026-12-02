<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Loads Robert McNutt LLC's insurance (biBERK E&O policy N8PL063884 with its cyber sub-limit) from the
 * carrier's ACORD 25 certificate and policy declarations, so it doesn't have to be typed in.
 *
 * Only touches businesses whose legal or display name starts with "Robert McNutt" (e.g. "Robert McNutt LLC",
 * "ROBERT MCNUTT CONSULTING"); other businesses are left alone.
 * Saved details are kept: agency/insured fields are only filled when blank and policies are merged by number.
 * The attestation is deliberately not created — the signer confirms it on the insurance settings page.
 */
return new class extends Migration
{
    private const POLICY = 'N8PL063884';

    public function up(): void
    {
        $this->load();
    }

    /** Safe to run more than once: fills blanks and merges the policies by number. */
    public function load(): void
    {
        $norm = fn (?string $s) => preg_replace('/[^a-z0-9]/', '', strtolower((string) $s));
        foreach (DB::table('businesses')->get(['id', 'legal_name', 'display_name', 'insurance_settings']) as $b) {
            if (! str_starts_with($norm($b->legal_name), 'robertmcnutt') && ! str_starts_with($norm($b->display_name), 'robertmcnutt')) continue;
            $s = json_decode((string) $b->insurance_settings, true) ?: [];

            foreach ($this->details() as $k => $v) {
                if (trim((string) ($s[$k] ?? '')) === '') $s[$k] = $v;
            }
            $policies = array_values((array) ($s['policies'] ?? []));
            foreach ($this->policies() as $p) {
                $at = null;
                foreach ($policies as $i => $e) {
                    if (strtoupper((string) ($e['policy_number'] ?? '')) === self::POLICY && ($e['type'] ?? '') === $p['type']) $at = $i;
                }
                if ($at === null) $policies[] = $p;
                else $policies[$at] = array_merge($policies[$at], $p);
            }
            $s['policies'] = $policies;

            DB::table('businesses')->where('id', $b->id)->update(['insurance_settings' => json_encode($s), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Data load only; the insurance details stay as they were edited.
    }

    private function details(): array
    {
        return [
            'insured_name' => 'Robert McNutt LLC',
            'insured_address' => "32 Weathervane Cir\nCream Ridge, NJ 08514",
            'producer_name' => 'BIBERK',
            'producer_address' => "P.O. Box 113247\nStamford, CT 06911",
            'producer_phone' => '844-472-0967',
            'producer_fax' => '203-654-3613',
            'producer_email' => 'customerservice@biberk.com',
            'signer_name' => 'Robert McNutt',
        ];
    }

    private function policies(): array
    {
        $base = [
            'insurer' => 'Berkshire Hathaway Direct Insurance Company', 'naic' => '10391', 'policy_number' => self::POLICY, 'basis' => 'claims_made',
            'effective' => '2026-11-30', 'expiration' => '2027-11-30', 'additional_insured' => false, 'subrogation_waived' => false,
            'retroactive_date' => '2026-11-30', 'insured_services' => 'IT Consulting', 'retention' => 100000, 'defense_within_limits' => true,
        ];
        $forms = [
            ['IL 99 00 08 13', 'Authorization and Attestation'],
            ['IL P 001 01 04', 'Sanctions Exclusion'],
            ['MPL 00 00 12 23', 'Miscellaneous Professional Liability Coverage Form'],
            ['MPL 00 120 11 15', 'Anti-Stacking'],
            ['MPL 00 14 11 15', 'Independent Contractors - Persons Insured Change'],
            ['MPL 00 57 11 15', 'War and Terrorism Exclusion'],
            ['MPL 00 58 12 18', 'Extended Reporting Period Option'],
            ['MPL 00 61 03 18', 'Security and Privacy Liability Coverage'],
            ['MPL 00 90 11 15', 'Exclusion of Owned Property Change'],
            ['MPL 29 01 06 19', 'New Jersey Changes'],
            ['MPL 99 08 03 18', 'Technology Services Change'],
            ['MPL NJ 98 06 19', 'New Jersey Automatic Extended Reporting Period'],
            ['MPL DEC 10 22', 'Miscellaneous Professional Liability Declarations'],
            ['PLWLC 10 22', 'PL Policy Declarations Welcome Page'],
        ];

        return [
            $base + [
                'type' => 'professional', 'label' => 'Professional Liability (Errors & Omissions)', 'notes' => '',
                'limits' => [['label' => 'Each wrongful act', 'amount' => 100000000], ['label' => 'Aggregate', 'amount' => 100000000]],
                'coverage_form' => 'Miscellaneous Professional Liability', 'premium' => 41200,
                'declarations' => [
                    'document_id' => null, 'issued' => '2026-11-29', 'name' => '', 'sha256' => null, 'uploaded_at' => null,
                    'renewal_of' => 'NEW', 'cancellation_penalty' => '10.0%',
                    'forms' => array_map(fn ($f) => ['code' => $f[0], 'title' => $f[1]], $forms),
                    'sub_limits' => [
                        ['label' => 'Disciplinary proceedings claim expense', 'amount' => 1000000, 'note' => 'Per policy period'],
                        ['label' => 'Claim attendance expense', 'amount' => 1000000, 'note' => '$500 per day'],
                        ['label' => 'Subpoena assistance', 'amount' => 1500000, 'note' => 'Per policy period'],
                    ],
                    'erp' => [
                        ['term' => 'One year', 'percent' => 100.0], ['term' => 'Two years', 'percent' => 150.0], ['term' => 'Three years', 'percent' => 200.0],
                        ['term' => 'Four years', 'percent' => 225.0], ['term' => 'Unlimited', 'percent' => 250.0],
                    ],
                ],
            ],
            $base + [
                'type' => 'cyber', 'label' => 'Cyber Liability (Security & Privacy)',
                'notes' => 'Sub-limit of policy N8PL063884, part of and not in addition to its total limit (endorsement MPL 00 61 03 18)',
                'limits' => [['label' => 'Each claim / aggregate', 'amount' => 25000000]],
                'coverage_form' => 'Security and Privacy Liability Coverage endorsement', 'premium' => null, 'declarations' => null,
            ],
        ];
    }
};
