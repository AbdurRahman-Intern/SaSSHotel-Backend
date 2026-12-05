<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\Hotel;
use App\Models\ServiceChargeShare;
use App\Support\Tenancy;
use Illuminate\Support\Collection;

/**
 * ServiceChargeService  -  the service charge of an event goes DIRECTLY to the eligible staff.
 *
 *   staff pool   = booking.service_charge x hotel.service_charge_percent / 100     (the hotel keeps the rest)
 *   each person  = pool / number of eligible staff                                 (cents that do not divide go to the first people)
 *
 * Eligible = employee with `service_charge_eligible = true` and status `active`.
 *
 * Nothing is accumulated month by month any more:
 *   - while the event is NOT completed, the shares are only an ESTIMATE (calculated live from today's staff list);
 *   - when the event is marked completed, the shares are SAVED (service_charge_shares), one row per employee.
 *     Re-opening the event deletes them again.
 * The salary page reads the saved shares (salary_payments.service_charge = this month's shares of the employee).
 */
class ServiceChargeService
{
    /** The hotel's staff percentage (Settings). */
    public function percent(): float
    {
        $hotel = Hotel::find(Tenancy::id());

        return (float) ($hotel->service_charge_percent ?? config('hotel.service_charge_percent'));
    }

    /** @return Collection<int, Employee> */
    public function eligibleEmployees(): Collection
    {
        return Employee::where('service_charge_eligible', true)->where('status', 'active')->orderBy('full_name')->get();
    }

    /** The money that is shared among the staff for one booking. */
    public function pool(Booking $booking, ?float $percent = null): float
    {
        return round($booking->service_charge * ($percent ?? $this->percent()) / 100, 2);
    }

    /**
     * Splits an amount equally; the leftover cents go to the first people so the total is exact.
     *
     * @return array<int, float>
     */
    public function split(float $pool, int $people): array
    {
        if ($people <= 0 || $pool <= 0) {
            return [];
        }
        $cents = (int) round($pool * 100);
        $base = intdiv($cents, $people);
        $extra = $cents - $base * $people;

        return array_map(fn (int $i) => ($base + ($i < $extra ? 1 : 0)) / 100, range(0, $people - 1));
    }

    /** Saves the shares of a completed event (replaces older rows). */
    public function distribute(Booking $booking): Collection
    {
        $this->clear($booking);
        $percent = $this->percent();
        $staff = $this->eligibleEmployees();
        $parts = $this->split($this->pool($booking, $percent), $staff->count());

        return $staff->values()->map(fn (Employee $e, int $i) => ServiceChargeShare::create([
            'booking_id' => $booking->id,
            'employee_id' => $e->id,
            'month' => $booking->event_date->format('Y-m'),
            'percent' => $percent,
            'amount' => $parts[$i],
        ]));
    }

    /** Removes the saved shares (event re-opened, cancelled or deleted). */
    public function clear(Booking $booking): void
    {
        ServiceChargeShare::where('booking_id', $booking->id)->delete();
    }

    /**
     * The shares of many bookings. Completed events use the SAVED rows, the others an estimate.
     *
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, array{total: float, final: bool, percent: float, shares: array<int, array{employeeId: string, employee: string, amount: float}>}>
     */
    public function forBookings(Collection $bookings): array
    {
        if ($bookings->isEmpty()) {
            return [];
        }
        $percent = $this->percent();
        $saved = ServiceChargeShare::with('employee')->whereIn('booking_id', $bookings->pluck('id'))->get()->groupBy('booking_id');
        $staff = $this->eligibleEmployees();
        $out = [];

        foreach ($bookings as $b) {
            $rows = $saved->get($b->id);
            if ($b->status === 'completed' && $rows && $rows->isNotEmpty()) {
                $shares = $rows->map(fn ($r) => ['employeeId' => $r->employee_id, 'employee' => $r->employee?->full_name ?? '-', 'amount' => round($r->amount, 2)])->values()->all();
                $out[$b->id] = ['total' => round($rows->sum('amount'), 2), 'final' => true, 'percent' => (float) $rows->first()->percent, 'shares' => $shares];
                continue;
            }
            $parts = $this->split($this->pool($b, $percent), $staff->count());
            $shares = $staff->values()->map(fn (Employee $e, int $i) => ['employeeId' => $e->id, 'employee' => $e->full_name, 'amount' => $parts[$i]])->all();
            $out[$b->id] = ['total' => round(array_sum($parts), 2), 'final' => false, 'percent' => $percent, 'shares' => $shares];
        }

        return $out;
    }

    /** What one employee earned from completed events of a month (used by the salary page). */
    public function monthlyTotal(string $employeeId, string $month): float
    {
        return round((float) ServiceChargeShare::where('employee_id', $employeeId)->where('month', $month)->sum('amount'), 2);
    }
}
