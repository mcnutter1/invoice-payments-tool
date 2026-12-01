<?php

namespace App\Services\Insurance;

use Illuminate\Support\Carbon;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads a carrier policy declarations page (and the policy pages behind it) into insurance settings.
 *
 * Declarations pages are text documents with numbered items ("[2] Policy Period", "[6] Retention"…), so this
 * works from the extracted text rather than positions. Written against biBERK/Berkshire Hathaway Direct
 * professional liability policies but uses wording common to most carriers' declarations.
 */
class DeclarationsImporter
{
    /** @return list<string>|null page texts when the PDF looks like a policy with a declarations page */
    public function pages(string $pdfBytes): ?array
    {
        try {
            $pages = array_map(fn ($p) => mb_convert_encoding((string) $p->getText(), 'UTF-8', 'UTF-8'), (new Parser())->parseContent($pdfBytes)->getPages());
        } catch (Throwable) {
            return null;
        }
        foreach ($pages as $t) {
            if (preg_match('/\bDECLARATIONS\b/', $t) && preg_match('/Policy\s+Period/i', $t) && preg_match('/Policy\s+(Number|No\.?)\s*:/i', $t)) return $pages;
        }

        return null;
    }

    /**
     * @param list<string> $pages
     * @return array{settings: array, certificate_date: ?string, producer: ?string, warnings: list<string>, policy_number: ?string}
     */
    public function fromPages(array $pages): array
    {
        // The declarations run from the first page headed DECLARATIONS (or its issue/carrier header page) through the forms schedule.
        $start = 0;
        foreach ($pages as $i => $t) {
            if (preg_match('/\bDECLARATIONS\b/', $t) && preg_match('/Policy\s+Period/i', $t)) { $start = $i; break; }
        }
        $dec = '';
        for ($i = $start; $i < min(count($pages), $start + 4); $i++) {
            $dec .= "\n".$pages[$i];
            if (preg_match('/Forms\s+Attached/i', $pages[$i])) break;
        }
        $flat = $this->flat($dec);
        $body = $this->flat(implode("\n", $pages));
        $warnings = [];

        $number = preg_match('/Policy\s+(?:Number|No\.?)\s*:\s*([A-Z0-9][A-Z0-9-]{3,})/i', $flat, $m) ? strtoupper($m[1]) : null;
        $form = preg_match('/\n\s*([A-Z][A-Z&,\' -]{6,}?(?:LIABILITY|POLICY|INSURANCE))\s*\n\s*Policy\s+(?:Number|No)/', $dec, $m) ? $this->title($m[1]) : '';
        $carrier = preg_match('/Carrier\s*:\s*([^\n]+)/i', $dec, $m) ? trim(preg_replace('/[^A-Za-z.)]*\bA\s+(?:Stock|Mutual)\s+Company\b.*$/i', '', $m[1]), " \t-?") : '';
        $issued = preg_match('/Issued?\s+Dated?\s*:\s*(\d{1,2}\/\d{1,2}\/\d{4})/i', $flat, $m) ? $this->date($m[1]) : null;
        [$eff, $exp] = preg_match('/Policy\s+Period\s*(?:From\s*)?(\d{1,2}\/\d{1,2}\/\d{4})\s*(?:to|-|–)\s*(\d{1,2}\/\d{1,2}\/\d{4})/i', $flat, $m) ? [$this->date($m[1]), $this->date($m[2])] : [null, null];
        $retro = preg_match('/\]?\s*Retroactive\s+Date\s*:?\s*([A-Za-z]{3,9}\.?\s+\d{1,2},?\s+\d{4}|\d{1,2}\/\d{1,2}\/\d{4}|None|Full\s+Prior\s+Acts)/i', $flat, $m) ? $this->date($m[1]) : null;
        $services = preg_match('/Schedule\s+of\s+(?:Insured\s+)?(?:Services|Professional\s+Services|Operations)\s*(.+?)\s*(?:\[\d+\]|Limits?\s+of\s+(?:Insurance|Liability))/is', $dec, $m)
            ? trim(preg_replace('/\s*\n\s*/', ', ', trim($m[1])), ', ') : '';
        $renewal = preg_match('/Renewal\s+of\s*:\s*([A-Z0-9-]+)/i', $flat, $m) ? strtoupper($m[1]) : '';

        $limits = [];
        if (preg_match('/Limits?\s+of\s+(?:Insurance|Liability)\s*(\$.+?)(?:\[\d+\]|Retention|Deductible)/is', $flat, $m)) {
            preg_match_all('/\$\s*([\d,]+(?:\.\d{2})?)\s+([A-Za-z][A-Za-z ]+?)(?=\s*(?:\$|$))/', $m[1], $mm, PREG_SET_ORDER);
            foreach ($mm as $l) {
                $label = trim(preg_replace('/\s+of\s+(Insurance|Liability)$/i', '', $l[2]));
                $limits[] = ['label' => preg_match('/^total|aggregate/i', $label) ? 'Aggregate' : ucfirst(strtolower($label)), 'amount' => $this->cents($l[1])];
            }
        }
        $retention = preg_match('/(?:Retention|Deductible)\s*\$\s*([\d,]+(?:\.\d{2})?)/i', $flat, $m) ? $this->cents($m[1]) : null;
        $premium = preg_match('/(?:Net|Total|Annual)\s+Premium\s*\$\s*([\d,]+(?:\.\d{2})?)/i', $flat, $m) ? $this->cents($m[1]) : null;
        $penalty = preg_match('/Cancellation\s+Penalty\s*:?\s*([\d.]+\s*%)/i', $flat, $m) ? str_replace(' ', '', $m[1]) : '';
        $claimsMade = (bool) preg_match('/CLAIMS[\s-]+MADE/i', $flat);
        $defenseWithin = (bool) preg_match('/(?:CLAIM|DEFENSE)\s+(?:EXPENSES?|COSTS?)\s+(?:IS|ARE)\s+INCLUDED\s+(?:IN|WITHIN)\s+THE\s+LIMIT/i', $flat);

        $forms = [];
        if (preg_match('/Forms\s+(?:and\s+Endorsements\s+)?Attached[^\n]*\n(.+?)(?:_{5,}|By\s+acceptance|$)/is', $dec, $m)) {
            foreach (preg_split('/\n/', $m[1]) as $line) {
                if (preg_match('/^\s*([A-Z]{2,6}(?:\s+(?:[A-Z]{1,3}|\d{1,4}))+)\s+[–‒—-]\s+(.+?)\s*$/u', $line, $f)) $forms[] = ['code' => preg_replace('/\s+/', ' ', $f[1]), 'title' => $f[2]];
            }
        }

        // Built-in sub-limits stated in the coverage form.
        $subLimits = [];
        if (preg_match('/Disciplinary\s+Proceedings\s+Claim\s+Expense.{0,400}?\$\s*([\d,]+)/is', $body, $m)) $subLimits[] = ['label' => 'Disciplinary proceedings claim expense', 'amount' => $this->cents($m[1]), 'note' => 'Per policy period'];
        if (preg_match('/Claim\s+Attendance\s+Expense.{0,600}?\$\s*([\d,]+)\s*per\s+day.{0,300}?\$\s*([\d,]+)/is', $body, $m)) $subLimits[] = ['label' => 'Claim attendance expense', 'amount' => $this->cents($m[2]), 'note' => '$'.$m[1].' per day'];
        if (preg_match('/Subpoena\s+Assistance.{0,1200}?\$\s*([\d,]+)\s*for\s+each\s+Policy\s+Period/is', $body, $m)) $subLimits[] = ['label' => 'Subpoena assistance', 'amount' => $this->cents($m[1]), 'note' => 'Per policy period'];

        $erp = [];
        if (preg_match_all('/\b(One\s+Year|Two\s+Years|Three\s+Years|Four\s+Years|Five\s+Years|Unlimited)\s*=\s*(\d+(?:\.\d+)?)\s*%/i', $body, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $e) $erp[preg_replace('/\s+/', ' ', ucfirst(strtolower($e[1])))] = ['term' => preg_replace('/\s+/', ' ', ucfirst(strtolower($e[1]))), 'percent' => (float) $e[2]];
        }

        $base = [
            'insurer' => $carrier, 'naic' => '', 'policy_number' => (string) $number, 'basis' => $claimsMade ? 'claims_made' : ($flat && preg_match('/\boccurrence\b/i', $flat) ? 'occurrence' : ''),
            'effective' => $eff, 'expiration' => $exp, 'additional_insured' => false, 'subrogation_waived' => false,
        ];
        $type = preg_match('/cyber|privacy|network/i', $form) ? 'cyber' : (preg_match('/general\s+liability/i', $form) ? 'general' : 'professional');
        $policies = [array_merge($base, [
            'type' => $type, 'label' => '', 'limits' => $limits, 'notes' => '',
            'coverage_form' => $form, 'retroactive_date' => $retro, 'insured_services' => $services, 'retention' => $retention,
            'defense_within_limits' => $defenseWithin, 'premium' => $premium,
            'declarations' => ['issued' => $issued, 'renewal_of' => $renewal, 'cancellation_penalty' => $penalty, 'forms' => $forms, 'sub_limits' => $subLimits, 'erp' => array_values($erp)],
        ])];

        // Cyber cover added by endorsement is certified as its own line, as a sub-limit of this policy.
        if (preg_match('/SECURITY\s+AND\s+PRIVACY\s+LIABILITY\s+COVERAGE(.{0,6000})/s', $body, $m) && preg_match('/Cyber\s+Liability.{0,400}?\$\s*([\d,]+)\s*,?\s*no\s+matter/is', $m[1], $c)) {
            $code = collect($forms)->first(fn ($f) => preg_match('/security\s+and\s+privacy/i', $f['title']))['code'] ?? null;
            $cyberRetro = preg_match('/ENDORSEMENT\s+RETROACTIVE\s+DATE\s*:?\s*([A-Za-z]{3,9}\.?\s+\d{1,2},?\s+\d{4}|\d{1,2}\/\d{1,2}\/\d{4})/i', $m[1], $r) ? $this->date($r[1]) : $retro;
            $policies[] = array_merge($base, [
                'type' => 'cyber', 'label' => 'Cyber Liability (Security & Privacy)', 'limits' => [['label' => 'Each claim / aggregate', 'amount' => $this->cents($c[1])]],
                'notes' => 'Sub-limit of policy '.$number.', part of and not in addition to its total limit'.($code ? ' (endorsement '.$code.')' : ''),
                'coverage_form' => 'Security and Privacy Liability Coverage endorsement', 'retroactive_date' => $cyberRetro, 'insured_services' => $services,
                'retention' => $retention, 'defense_within_limits' => $defenseWithin, 'premium' => null, 'declarations' => null,
            ]);
        }

        if (! $number) $warnings[] = 'No policy number was found — check the declarations page.';
        if (! $eff || ! $exp) $warnings[] = 'Check the policy period.';
        if (! $carrier) $warnings[] = 'Check the insurance company.';
        if (! $limits) $warnings[] = 'No limits were found — enter them from item “Limits of Insurance”.';

        [$insured, $agency] = $this->parties($dec);

        return [
            'settings' => array_filter([
                'insured_name' => $insured[0] ?? null,
                'insured_address' => implode("\n", array_slice($insured, 1)) ?: null,
                'producer_name' => $agency[0] ?? null,
                'producer_address' => implode("\n", array_slice($agency, 1)) ?: null,
                'policies' => $policies,
            ], fn ($v) => $v !== null && $v !== []),
            'certificate_date' => $issued,
            'producer' => $agency[0] ?? ($carrier ?: null),
            'policy_number' => $number,
            'warnings' => $warnings,
        ];
    }

    /** Named insured block and the agency block that follows it (after "Additional Insured Names", if present). */
    private function parties(string $dec): array
    {
        if (! preg_match('/Named\s+Insured\s+(?:and|&)\s+Mailing\s+Address[^\n]*\n(.+?)(?:\[\d+\]\s*Policy\s+Period|Policy\s+Period)/is', $dec, $m)) return [[], []];
        $blocks = preg_split('/\n\s*\n/', preg_replace('/^[ \t]+|[ \t]+$/m', '', $m[1]));
        $blocks = array_values(array_filter(array_map(fn ($b) => array_values(array_filter(array_map('trim', explode("\n", $b)), fn ($l) => $l !== '')), $blocks)));
        $insured = $blocks[0] ?? [];
        $rest = array_slice($blocks, 1);
        $rest = array_values(array_filter($rest, fn ($b) => ! preg_match('/^Additional\s+Insured/i', $b[0] ?? '')));

        return [$insured, $rest[0] ?? []];
    }

    private function flat(string $t): string
    {
        // Rejoin words hyphenated across lines, then collapse whitespace.
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/(\w)-\s*\n\s*(\w)/u', '$1$2', $t)));
    }

    private function title(string $s): string
    {
        return ucwords(strtolower(trim(preg_replace('/\s+/', ' ', $s))));
    }

    private function cents(string $v): int
    {
        return (int) round((float) str_replace(',', '', $v) * 100);
    }

    private function date(string $v): ?string
    {
        $v = trim(preg_replace('/\s+/', ' ', $v));
        if (preg_match('/^(none|full prior acts)$/i', $v)) return null;
        try {
            return (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $v) ? Carbon::createFromFormat('m/d/Y', $v) : Carbon::parse(str_replace(',', '', $v)))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
