<?php

namespace App\Services\Insurance;

use App\Exceptions\DomainException;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads a carrier-issued ACORD 25 certificate (flattened PDF) into insurance settings.
 *
 * The ACORD 25 has a fixed layout, so filled-in values are located by their position on the page
 * (PDF points, origin bottom-left, US Letter). Section labels are part of the form image, not text.
 */
class AcordImporter
{
    /** Limit rows printed on the form, by y position of the value. */
    private const SECTIONS = [
        'general' => ['y' => [400, 512], 'limits' => [476 => 'Each occurrence', 465 => 'Damage to rented premises', 453 => 'Medical expense (any one person)', 441 => 'Personal & advertising injury', 428 => 'General aggregate', 416 => 'Products — completed operations aggregate']],
        'auto' => ['y' => [341, 400], 'limits' => [394 => 'Combined single limit (each accident)', 383 => 'Bodily injury (per person)', 371 => 'Bodily injury (per accident)', 359 => 'Property damage (per accident)']],
        'umbrella' => ['y' => [312, 341], 'limits' => [333 => 'Each occurrence', 321 => 'Aggregate']],
        'workers_comp' => ['y' => [255, 312], 'limits' => [285 => 'E.L. each accident', 274 => 'E.L. disease — each employee', 262 => 'E.L. disease — policy limit']],
    ];

    /** Insurer A–F rows (y of the insurer name). */
    private const INSURER_ROWS = ['A' => 619, 'B' => 606, 'C' => 594, 'D' => 582, 'E' => 570, 'F' => 559];

    /**
     * @return array{settings: array, certificate_date: ?string, producer: ?string, warnings: list<string>}
     */
    public function parse(string $pdfBytes): array
    {
        try {
            $pdf = (new Parser())->parseContent($pdfBytes);
        } catch (Throwable) {
            throw new DomainException('That file couldn’t be read as a PDF.');
        }
        // The certificate is the page with the most filled-in text (carriers often add a cover page).
        $best = [];
        foreach ($pdf->getPages() as $page) {
            try {
                $items = $this->items($page->getDataTm());
            } catch (Throwable) {
                continue;
            }
            if (count($items) > count($best)) $best = $items;
        }
        if (count($best) < 8) throw new DomainException('No filled-in certificate text was found. Scanned images can’t be read — enter the details manually.');

        return $this->fromItems($best);
    }

    /**
     * @param list<array{x: float, y: float, text: string}> $best positioned text fragments of the certificate page
     * @return array{settings: array, certificate_date: ?string, producer: ?string, warnings: list<string>}
     */
    public function fromItems(array $best): array
    {
        // Fragments are selected by region first, then joined into lines, so neighbouring columns never merge.
        $pick = fn (float $x1, float $x2, float $y1, float $y2) => $this->lines(array_filter($best,
            fn ($i) => $i['x'] >= $x1 && $i['x'] < $x2 && $i['y'] >= $y1 && $i['y'] < $y2));
        $text = fn (array $ls) => implode("\n", array_map(fn ($l) => $l['text'], $ls));

        $warnings = [];
        $date = $this->date($text($pick(480, 620, 738, 770)));

        // Producer (left) and contact details (right of the producer box).
        $producer = $pick(0, 240, 622, 675);
        $phoneBox = $pick(330, 480, 646, 660);
        $faxBox = $pick(480, 620, 646, 660);
        $emailBox = $pick(330, 620, 632, 646);
        $contact = $pick(330, 620, 660, 675);

        // Insured.
        $insured = $pick(0, 240, 552, 618);

        // Insurers A–F with NAIC numbers.
        $insurers = [];
        foreach ($pick(330, 545, 552, 626) as $l) {
            $letter = $this->nearest(self::INSURER_ROWS, $l['y'], 6);
            if ($letter) $insurers[$letter]['name'] = trim(($insurers[$letter]['name'] ?? '').' '.$l['text']);
        }
        foreach ($pick(545, 620, 552, 626) as $l) {
            if (($letter = $this->nearest(self::INSURER_ROWS, $l['y'], 6)) && preg_match('/\b(\d{4,6})\b/', $l['text'], $m)) $insurers[$letter]['naic'] = $m[1];
        }
        $insurerFor = fn (?string $letter) => $insurers[$letter ?: 'A'] ?? (count($insurers) === 1 ? reset($insurers) : ['name' => '', 'naic' => '']);

        $policies = [];
        // Standard sections: a policy number in the band means that coverage is present.
        foreach (self::SECTIONS as $type => $sec) {
            [$y1, $y2] = $sec['y'];
            $number = trim($text($pick(240, 330, $y1, $y2)));
            if ($number === '') continue;
            $limits = [];
            foreach ($pick(500, 620, $y1, $y2) as $l) {
                $amount = $this->amounts($l['text'])[0] ?? null;
                if (! $amount) continue;
                $row = $this->nearest($sec['limits'], $l['y'] + 3.5, 6);
                if ($row) $limits[] = ['label' => $row, 'amount' => $amount];
            }
            [$eff, $exp] = $this->dates($text($pick(330, 430, $y1, $y2)));
            $letter = $this->letter($text($pick(0, 36, $y1, $y2)));
            $typeText = $text($pick(36, 205, $y1, $y2));
            $policies[] = $this->policy($type, '', $insurerFor($letter), $number, $eff, $exp, $limits, $typeText,
                $text($pick(205, 222, $y1, $y2)), $text($pick(222, 240, $y1, $y2)));
        }

        // The free-form row below workers' comp (professional liability, cyber, etc.).
        $y1 = 205; $y2 = 255;
        if (($number = trim($text($pick(240, 330, $y1, $y2)))) !== '') {
            $label = trim(preg_replace('/\s+/', ' ', implode(' ', array_map(fn ($l) => $l['text'], $pick(36, 205, $y1, $y2)))));
            $basis = preg_match('/claims[\s-]*made/i', $label) ? 'claims_made' : (preg_match('/occurr/i', $label) ? 'occurrence' : '');
            $label = trim(preg_replace('/[:\-–]?\s*(claims[\s-]*made|occurrence)\s*$/i', '', $label), " :-–");
            $labels = array_values(array_filter(array_map('trim', explode('/', preg_replace('/\s+/', ' ', implode(' ', array_map(fn ($l) => $l['text'], $pick(430, 515, $y1, $y2))))))));
            $amounts = $this->amounts(implode(' ', array_map(fn ($l) => $l['text'], $pick(515, 620, $y1, $y2))));
            $limits = [];
            foreach ($amounts as $i => $a) $limits[] = ['label' => $labels[$i] ?? ($labels[0] ?? 'Limit'), 'amount' => $a];
            [$eff, $exp] = $this->dates($text($pick(330, 430, $y1, $y2)));
            $p = $this->policy($this->typeFor($label), $label, $insurerFor($this->letter($text($pick(0, 36, $y1, $y2)))), $number, $eff, $exp, $limits, '',
                $text($pick(205, 222, $y1, $y2)), $text($pick(222, 240, $y1, $y2)));
            $p['basis'] = $basis;
            $policies[] = $p;
        }

        // Description of operations; carriers often state sub-limits here ("Cyber Liability coverage of $250,000 for policy #…").
        $description = trim(preg_replace('/[ \t]+/', ' ', implode(' ', array_map(fn ($l) => trim($l['text']), $pick(0, 620, 120, 205)))));
        foreach ($this->subLimits($description) as $s) {
            $base = collect($policies)->firstWhere('policy_number', $s['policy_number']);
            $policies[] = $this->policy($this->typeFor($s['label']), $s['label'], ['name' => $base['insurer'] ?? ($insurerFor(null)['name'] ?? ''), 'naic' => $base['naic'] ?? ($insurerFor(null)['naic'] ?? '')],
                $s['policy_number'], $s['effective'], $s['expiration'], [['label' => 'Each claim / aggregate', 'amount' => $s['amount']]], '', '', '');
            $policies[array_key_last($policies)]['basis'] = $base['basis'] ?? '';
            $policies[array_key_last($policies)]['notes'] = 'Sub-limit of policy '.$s['policy_number'];
        }

        if (! $policies) $warnings[] = 'No policies were found on the certificate — add them manually.';
        foreach ($policies as $p) {
            if (! $p['effective'] || ! $p['expiration']) $warnings[] = 'Check the policy dates for '.$p['label'].'.';
            if (! $p['insurer']) $warnings[] = 'Check the insurer for '.$p['label'].'.';
        }

        $producerLines = array_map(fn ($l) => $l['text'], $producer);
        $insuredLines = array_map(fn ($l) => rtrim($l['text'], " -"), $insured);

        return [
            'settings' => array_filter([
                'producer_name' => $producerLines[0] ?? null,
                'producer_address' => implode("\n", array_slice($producerLines, 1)) ?: null,
                'producer_phone' => $this->phone($text($phoneBox)),
                'producer_fax' => $this->phone($text($faxBox)),
                'producer_email' => preg_match('/[\w.+-]+@[\w-]+\.[\w.-]+/', $text($emailBox), $m) ? strtolower($m[0]) : null,
                'producer_contact' => trim($text($contact)) ?: null,
                'insured_name' => $insuredLines[0] ?? null,
                'insured_address' => implode("\n", array_slice($insuredLines, 1)) ?: null,
                'policies' => $policies,
            ], fn ($v) => $v !== null && $v !== []),
            'certificate_date' => $date,
            'producer' => $producerLines[0] ?? null,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /** @return list<array{x: float, y: float, text: string}> */
    private function items(array $dataTm): array
    {
        $out = [];
        foreach ($dataTm as [$tm, $t]) {
            if (trim((string) $t) === '') continue;
            $out[] = ['x' => (float) $tm[4], 'y' => (float) $tm[5], 'text' => (string) $t];
        }

        return $out;
    }

    /** Join fragments that share a baseline into lines (the generator splits words mid-way, e.g. "B" + "IBERK"). */
    private function lines(array $items): array
    {
        $rows = [];
        foreach ($items as $i => $it) {
            $key = null;
            foreach ($rows as $k => $r) {
                if (abs($r['y'] - $it['y']) <= 1.6) { $key = $k; break; }
            }
            $key ??= array_push($rows, ['y' => $it['y'], 'parts' => []]) - 1;
            $rows[$key]['parts'][] = [$it['x'], $i, $it['text']];
        }
        $out = [];
        foreach ($rows as $r) {
            usort($r['parts'], fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $text = ''; $end = null;
            foreach ($r['parts'] as [$x, , $t]) {
                // A visible gap after the estimated end of the previous fragment is a word break.
                if ($end !== null && $x - $end > 8 && ! str_ends_with($text, ' ')) $text .= ' ';
                $text .= $t;
                $end = max($end ?? 0, $x + mb_strlen($t) * 4.4);
            }
            $text = trim(preg_replace('/\s+/', ' ', $text));
            if ($text !== '') $out[] = ['x' => $r['parts'][0][0], 'y' => $r['y'], 'text' => $text];
        }
        usort($out, fn ($a, $b) => [-$a['y'], $a['x']] <=> [-$b['y'], $b['x']]);

        return $out;
    }

    private function nearest(array $rows, float $y, float $tolerance): ?string
    {
        $best = null; $dist = $tolerance;
        foreach ($rows as $label => $ry) {
            // Rows keyed by label => y, or y => label.
            [$name, $pos] = is_string($label) && ! is_numeric($label) ? [$label, (float) $ry] : [(string) $ry, (float) $label];
            if (abs($pos - $y) <= $dist) { $best = $name; $dist = abs($pos - $y); }
        }

        return $best;
    }

    private function policy(string $type, string $label, array $insurer, string $number, ?string $eff, ?string $exp, array $limits, string $typeText, string $addl, string $subr): array
    {
        $basis = preg_match('/claims[\s-]*made/i', $typeText) ? 'claims_made' : (preg_match('/occur/i', $typeText) ? 'occurrence' : '');

        return [
            'type' => $type, 'label' => $label, 'insurer' => trim((string) ($insurer['name'] ?? '')), 'naic' => (string) ($insurer['naic'] ?? ''),
            'policy_number' => preg_replace('/\s+/', '', $number), 'basis' => $basis, 'effective' => $eff, 'expiration' => $exp,
            'limits' => array_slice($limits, 0, 4), 'notes' => '',
            'additional_insured' => (bool) preg_match('/\bY\b/i', $addl), 'subrogation_waived' => (bool) preg_match('/\bY\b/i', $subr),
        ];
    }

    private function typeFor(string $label): string
    {
        return match (true) {
            (bool) preg_match('/cyber|privacy|network security/i', $label) => 'cyber',
            (bool) preg_match('/professional|errors|omissions|\bE\s*&\s*O\b|malpractice/i', $label) => 'professional',
            (bool) preg_match('/general liab/i', $label) => 'general',
            (bool) preg_match('/auto/i', $label) => 'auto',
            (bool) preg_match('/umbrella|excess/i', $label) => 'umbrella',
            (bool) preg_match('/workers|employers/i', $label) => 'workers_comp',
            (bool) preg_match('/property/i', $label) => 'property',
            default => 'other',
        };
    }

    /** @return list<array{label: string, amount: int, policy_number: string, effective: ?string, expiration: ?string}> */
    private function subLimits(string $text): array
    {
        $out = [];
        preg_match_all('/([A-Z][A-Za-z &\/-]{2,60}?)\s+(?:liability\s+)?coverage of \$\s?([\d,]+(?:\.\d{2})?)\s+for policy\s*#?\s*([A-Z0-9-]+)(?:.{0,40}?(\d{1,2}\/\d{1,2}\/\d{4})\s+to\s+(\d{1,2}\/\d{1,2}\/\d{4}))?/i', $text, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            $label = trim($m[1]);
            if (! preg_match('/liab/i', $label)) $label .= ' Liability';
            $out[] = ['label' => $label, 'amount' => (int) round((float) str_replace(',', '', $m[2]) * 100), 'policy_number' => $m[3],
                'effective' => isset($m[4]) ? $this->date($m[4]) : null, 'expiration' => isset($m[5]) ? $this->date($m[5]) : null];
        }

        return $out;
    }

    /** @return list<int> dollar amounts in cents (zero amounts mean "not covered" and are skipped) */
    private function amounts(string $text): array
    {
        preg_match_all('/\$?\s?(\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{2})?/', $text, $m);

        return array_values(array_filter(array_map(fn ($v) => (int) str_replace(',', '', $v) * 100, $m[1])));
    }

    private function dates(string $text): array
    {
        preg_match_all('/\d{1,2}\/\d{1,2}\/\d{4}/', $text, $m);

        return [isset($m[0][0]) ? $this->date($m[0][0]) : null, isset($m[0][1]) ? $this->date($m[0][1]) : null];
    }

    private function date(string $text): ?string
    {
        return preg_match('/(\d{1,2})\/(\d{1,2})\/(\d{4})/', $text, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])
            ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : null;
    }

    private function letter(string $text): ?string
    {
        return preg_match('/\b([A-F])\b/', $text, $m) ? $m[1] : null;
    }

    private function phone(string $text): ?string
    {
        return preg_match('/\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}/', $text, $m) ? $m[0] : null;
    }
}
