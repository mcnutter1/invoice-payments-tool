<?php

namespace App\Services\Expenses;

use App\Exceptions\DomainException;
use App\Models\Business;
use App\Models\ChartAccount;
use App\Models\Expense;
use App\Models\MileageRate;
use App\Models\MileageTrip;
use App\Services\Audit;
use App\Support\Context;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Business mileage at the IRS standard rate, each trip posted as an expense. */
class MileageService
{
    public function __construct(private readonly ExpenseService $expenses, private readonly Context $ctx) {}

    /** Expense category for mileage; created on first use. */
    public function account(Business $b): ChartAccount
    {
        return ChartAccount::where('business_id', $b->id)->where('system_key', 'mileage')->first()
            ?? ChartAccount::create(['business_id' => $b->id, 'code' => ChartAccount::where('business_id', $b->id)->where('code', '6955')->exists() ? '6956' : '6955',
                'name' => 'Vehicle Mileage (standard rate)', 'type' => 'expense', 'subtype' => 'operating', 'system_key' => 'mileage', 'is_active' => true]);
    }

    /** Expense category for trip tolls (deductible on top of the standard mileage rate); created on first use. */
    public function tollAccount(Business $b): ChartAccount
    {
        return ChartAccount::where('business_id', $b->id)->where('system_key', 'tolls')->first()
            ?? ChartAccount::create(['business_id' => $b->id, 'code' => ChartAccount::where('business_id', $b->id)->where('code', '6960')->exists() ? '6961' : '6960',
                'name' => 'Vehicle Tolls & Parking', 'type' => 'expense', 'subtype' => 'operating', 'system_key' => 'tolls', 'is_active' => true]);
    }

    /** @return array{rate: ?MileageRate, millis: int, cents: int, miles: float, provisional: bool} */
    public function quote(Carbon|string $date, float $miles, bool $roundTrip): array
    {
        $rate = MileageRate::forDate($date);
        if (! $rate) throw new DomainException('No IRS mileage rate is known for '.Carbon::parse($date)->format('M j, Y').'.');
        $total = round($miles * ($roundTrip ? 2 : 1), 1);
        // tenths of a mile × tenths of a cent → cents, rounded half up
        $cents = (int) round(round($total * 10) * $rate->business_rate_millis / 100);

        return ['rate' => $rate, 'millis' => $rate->business_rate_millis, 'cents' => $cents, 'miles' => $total, 'provisional' => MileageRate::isProvisional($date, $rate)];
    }

    public function create(Business $b, array $data): MileageTrip
    {
        return DB::transaction(function () use ($b, $data) {
            $q = $this->quote($data['trip_date'], (float) $data['miles'], ! empty($data['round_trip']));
            if ($q['cents'] <= 0) throw new DomainException('Enter the miles driven.');
            $expense = $this->expenses->create($b, $this->expenseData($b, $data, $q));
            $trip = new MileageTrip($this->tripAttrs($data, $q) + ['expense_id' => $expense->id, 'created_by' => $this->ctx->user?->id]);
            $trip->business_id = $b->id;
            $trip->save();
            Audit::log($b, 'mileage.recorded', $trip, null, ['miles' => $q['miles'], 'rate_millis' => $q['millis'], 'amount_cents' => $q['cents']]);
            if (($data['tolls_action'] ?? null) === 'set') $this->linkTolls($b, $trip, $data);

            return $trip;
        });
    }

    public function update(MileageTrip $trip, array $data): MileageTrip
    {
        return DB::transaction(function () use ($trip, $data) {
            $b = Business::findOrFail($trip->business_id);
            $q = $this->quote($data['trip_date'], (float) $data['miles'], ! empty($data['round_trip']));
            if ($q['cents'] <= 0) throw new DomainException('Enter the miles driven.');
            if ($trip->expense) $this->expenses->update($trip->expense, $this->expenseData($b, $data, $q));
            $trip->update($this->tripAttrs($data, $q));
            Audit::log($b, 'mileage.updated', $trip, null, ['miles' => $q['miles'], 'rate_millis' => $q['millis'], 'amount_cents' => $q['cents']]);
            match ($data['tolls_action'] ?? null) {
                'set' => $this->linkTolls($b, $trip, $data),
                'remove' => $this->unlinkTolls($trip, 'Tolls removed from mileage trip'),
                default => $this->followTrip($b, $trip, $data),
            };

            return $trip;
        });
    }

    /** Active (non-voided) toll expense linked to the trip. */
    public function tollExpense(MileageTrip $trip): ?Expense
    {
        $e = $trip->toll_expense_id ? Expense::where('business_id', $trip->business_id)->find($trip->toll_expense_id) : null;

        return $e && ! $e->voided_at ? $e : null;
    }

    /**
     * Create or replace the trip's linked toll expense from the chosen toll items
     * (data: tolls[{name, amount}], toll_payment_account_id, toll_route).
     */
    private function linkTolls(Business $b, MileageTrip $trip, array $data): void
    {
        $account = $this->tollAccount($b)->id;
        $lines = [];
        foreach (array_slice($data['tolls'] ?? [], 0, 30) as $t) {
            $cents = (int) round(((float) ($t['amount'] ?? 0)) * 100);
            if ($cents <= 0) continue;
            $lines[] = ['account_id' => $account, 'amount_cents' => $cents, 'description' => mb_substr(trim((string) ($t['name'] ?? '')) ?: 'Toll', 0, 255), 'billable' => ! empty($data['billable'])];
        }
        if (! $lines) {
            $this->unlinkTolls($trip, 'Tolls removed from mileage trip');

            return;
        }
        $existing = $this->tollExpense($trip);
        $route = trim((string) ($data['toll_route'] ?? ''));
        $payload = $this->tollExpenseData($trip, $lines, (int) ($data['toll_payment_account_id'] ?? 0) ?: ($existing?->payment_account_id ?? (int) $data['payment_account_id']),
            trim(($route ? 'Route: '.$route.'. ' : '').'Estimated from the driving route — adjust to match your toll statement.'));

        if ($existing) {
            $this->expenses->update($existing, $payload);
        } else {
            $existing = $this->expenses->create($b, $payload);
            $trip->toll_expense_id = $existing->id;
            $trip->save();
        }
        Audit::log($b, 'mileage.tolls_linked', $trip, null, ['toll_expense_id' => $existing->id, 'amount_cents' => array_sum(array_column($lines, 'amount_cents'))]);
    }

    private function unlinkTolls(MileageTrip $trip, string $reason): void
    {
        if ($e = $this->tollExpense($trip)) $this->expenses->void($e, $reason);
    }

    /** Keep an existing toll expense's date, client, project, purpose and billable flag in step with its trip. */
    private function followTrip(Business $b, MileageTrip $trip, array $data): void
    {
        if (! $e = $this->tollExpense($trip)) return;
        $e->load('lines');
        $billable = ! empty($data['billable']);
        $client = $trip->client_id ?: ($trip->project_id ? \App\Models\Project::whereKey($trip->project_id)->value('client_id') : null);
        $stale = $e->expense_date->toDateString() !== $trip->trip_date->toDateString() || (int) $e->client_id !== (int) $client
            || (int) $e->project_id !== (int) $trip->project_id || $e->description !== 'Tolls: '.$trip->purpose
            || $e->lines->contains(fn ($l) => (bool) $l->billable !== $billable);
        if (! $stale) return;
        $lines = $e->lines->map(fn ($l) => ['account_id' => $l->account_id, 'amount_cents' => $l->amount_cents, 'description' => $l->description, 'billable' => $billable])->all();
        $this->expenses->update($e, $this->tollExpenseData($trip, $lines, (int) $e->payment_account_id, $e->notes));
    }

    private function tollExpenseData(MileageTrip $trip, array $lines, int $paymentAccountId, ?string $notes): array
    {
        return [
            'kind' => 'expense', 'source' => 'toll', 'expense_date' => $trip->trip_date->toDateString(),
            'description' => 'Tolls: '.$trip->purpose, 'client_id' => $trip->client_id, 'project_id' => $trip->project_id,
            'payment_account_id' => $paymentAccountId, 'notes' => $notes, 'lines' => $lines,
        ];
    }

    /** Re-price a trip after the official rate for its date is published. */
    public function reprice(MileageTrip $trip): bool
    {
        $rate = MileageRate::forDate($trip->trip_date);
        if (! $rate || $rate->business_rate_millis === $trip->rate_millis || ! $trip->expense || $trip->expense->voided_at) return false;
        $this->update($trip, $trip->only(['trip_date', 'from_location', 'to_location', 'purpose', 'miles', 'round_trip', 'vehicle', 'client_id', 'project_id', 'notes'])
            + ['payment_account_id' => $trip->expense->payment_account_id, 'billable' => $trip->expense->lines()->where('billable', true)->exists()]);

        return true;
    }

    public function delete(MileageTrip $trip): void
    {
        DB::transaction(function () use ($trip) {
            if ($trip->expense && ! $trip->expense->voided_at) $this->expenses->void($trip->expense, 'Mileage trip deleted');
            $this->unlinkTolls($trip, 'Mileage trip deleted');
            Audit::log($trip->business_id, 'mileage.deleted', $trip, $trip->only(['trip_date', 'miles', 'purpose', 'amount_cents']));
            $trip->delete();
        });
    }

    private function tripAttrs(array $d, array $q): array
    {
        return [
            'trip_date' => Carbon::parse($d['trip_date'])->toDateString(), 'from_location' => $d['from_location'] ?? null, 'to_location' => $d['to_location'] ?? null,
            'purpose' => $d['purpose'], 'miles' => round((float) $d['miles'], 1), 'round_trip' => ! empty($d['round_trip']), 'vehicle' => $d['vehicle'] ?? null,
            'rate_millis' => $q['millis'], 'mileage_rate_id' => $q['rate']->id, 'amount_cents' => $q['cents'],
            'client_id' => ($d['client_id'] ?? null) ?: null, 'project_id' => ($d['project_id'] ?? null) ?: null, 'notes' => $d['notes'] ?? null,
        ];
    }

    private function expenseData(Business $b, array $d, array $q): array
    {
        $route = trim(implode(' → ', array_filter([$d['from_location'] ?? null, $d['to_location'] ?? null])));
        $rate = rtrim(rtrim(number_format($q['millis'] / 10, 1), '0'), '.').'¢/mi';

        return [
            'kind' => 'expense', 'source' => 'mileage', 'expense_date' => $d['trip_date'],
            'description' => 'Mileage: '.$d['purpose'], 'client_id' => ($d['client_id'] ?? null) ?: null, 'project_id' => ($d['project_id'] ?? null) ?: null,
            'payment_account_id' => $d['payment_account_id'] ?? $b->account('owner_contributions')->id,
            'notes' => $d['notes'] ?? null,
            'lines' => [['account_id' => $this->account($b)->id, 'amount_cents' => $q['cents'],
                'description' => trim($q['miles'].' mi'.($route ? ' · '.$route : '').($d['round_trip'] ?? false ? ' (round trip)' : '').' @ '.$rate.' IRS standard rate'), 'billable' => ! empty($d['billable'])]],
        ];
    }
}
