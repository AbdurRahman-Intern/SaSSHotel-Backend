<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\BookingExtra;
use App\Models\Hall;
use App\Services\BookingService;
use App\Services\RequisitionService;
use App\Services\ServiceChargeService;
use App\Services\EventProfitService;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * BookingController  -  /api/bookings (+ payments, cancel).
 *
 * Extra rules compared with the plain CRUD:
 *   - the server generates `reference` (BK-2026-001)
 *   - a hall cannot be double-booked for the same date + shift
 *   - creating/updating a booking takes its menu items out of the warehouse automatically (RequisitionService::sync):
 *     menu recipe x guests. Not enough stock = the booking is still saved and the shortages are returned in `requisition`.
 *   - cancelling or deleting a booking puts its items back into the warehouse
 *   - payments are CASH only and can not be larger than the remaining balance; a cancellation can refund part of the cash
 */
class BookingController extends TenantCrudController
{
    public function __construct(private BookingService $bookings, private RequisitionService $requisitions, private ServiceChargeService $serviceCharges, private EventProfitService $events) {}

    protected function modelClass(): string { return Booking::class; }
    protected function resourceClass(): string { return BookingResource::class; }
    protected function with(): array { return ['payments', 'extras', 'serviceShares.employee']; }
    protected function filterable(): array { return ['status', 'eventType', 'shift', 'hallName', 'eventDate']; }
    protected function orderBy(): array { return ['event_date', 'desc']; }

   
protected function rules(?string $id): array
{
    // Store requires the essential booking fields.
    // PATCH allows updating selected fields.
    $required = $id === null ? 'required' : 'sometimes';

    // On EDIT, a value that did not change is not checked again: an old booking whose hall was renamed/deleted,
    // whose menu was deleted or whose event type is from an older list must still be editable.
    $current = $id === null ? null : Booking::find($id);
    $unchanged = fn (string $input, string $column) => $current !== null
        && request()->has($input) && (string) request()->input($input) === (string) $current->{$column};

    return [
        'clientName' => [$required, 'string', 'max:255'],
        'clientPhone' => [$required, 'string', 'max:40'],

        'eventType' => $unchanged('eventType', 'event_type') ? ['sometimes', 'string', 'max:40'] : [
            $required,
            Rule::in([
                'Wedding',
                'Engagement',
                'Reception',
                'Birthday',
                'Corporate',
                'Other'
            ])
        ],

        'eventDate' => [$required, 'date'],

        'shift' => [
            $required,
            Rule::in(['Day', 'Night'])
        ],

        // Original agreed guest count.
        'guestCount' => [$required, 'integer', 'min:1'],

        // Actual attendance can be recorded later.
       'actualGuestCount' => [
    $id === null ? 'prohibited' : 'sometimes',
    'nullable',
    'integer',
    'min:0',
    ],

        'hallName' => $unchanged('hallName', 'hall_name') ? ['sometimes', 'string', 'max:255'] : [
            $required,
            Rule::exists('halls', 'name')
                ->where('tenant_id', Tenancy::id())
        ],

        'menuId' => $unchanged('menuId', 'menu_id') ? ['sometimes', 'nullable', 'string'] : [
            'sometimes',
            'nullable',
            Tenancy::exists('menus')
        ],

        'foodPricePerPerson' => [
            $required,
            'numeric',
            'min:0'
        ],

        'photographyPrice' => ['sometimes', 'numeric', 'min:0'],
        'decorationPrice' => ['sometimes', 'numeric', 'min:0'],
        'serviceCharge' => ['sometimes', 'numeric', 'min:0'],
        'otherCharges' => ['sometimes', 'numeric', 'min:0'],
        'salonTax' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        'discount' => ['sometimes', 'numeric', 'min:0'],
        'advancePaid' => ['sometimes', 'numeric', 'min:0'],

        'status' => [
            $required,
            Rule::in([
                'draft',
                'pending',
                'confirmed',
                'completed',
                'cancelled'
            ])
        ],

        'notes' => ['sometimes', 'nullable', 'string'],

        // Photographer / videographer who receives his share of the photography money.
        'vendorName' => ['sometimes', 'nullable', 'string', 'max:255'],

        // "Extra exchanges" of the event: hall rent, other miscellaneous charges ... (money in).
        'extras' => ['sometimes', 'array', 'max:20'],
        'extras.*.label' => ['required', 'string', 'max:120'],
        'extras.*.amount' => ['required', 'numeric', 'min:0'],
    ];
}


    /** POST /api/bookings */
    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(null));

        // Transaction: the reference lookup and the insert happen together.
        $booking = $this->bookings->transaction(function () use ($validated) {
            // 1) not in the past, 2) the hall must be free for that date + shift
            $this->bookings->assertDateNotPast($validated['eventDate']);
            $this->bookings->assertHallFree($validated['hallName'], $validated['eventDate'], $validated['shift']);

            $booking = new Booking($this->toColumns($validated));
            $booking->reference = $this->bookings->nextReference(); // not fillable on purpose
            $booking->save();
            $this->syncExtras($booking, $validated['extras'] ?? null);
            if ($booking->status === 'completed') {
                $this->bookings->assertCanComplete($booking);
                $this->completeEffects($booking);
            }

            return $booking;
        });

        // Take the menu items out of the warehouse (all or nothing). `requisition` tells the frontend what happened.
        // Stock is moved only when Godam Hawala is explicitly confirmed.
        $requisition = ['status' => 'none', 'shortages' => []];

        // NOTE: ->additional() would wrap the booking in {data: ...}; merge into the flat JSON instead so `id` stays top-level.
        return response()->json(array_merge((new BookingResource($booking->fresh(['payments', 'extras'])))->resolve(), ['requisition' => $requisition]), 201);
    }

    /** PATCH /api/bookings/{id} - re-checks the hall when date/shift/hall changed. */
    public function update(Request $request, string $id)
    {
        $booking = Booking::findOrFail($id);

        $hall = $request->input('hallName', $booking->hall_name);
        $date = $request->input('eventDate', $booking->event_date->toDateString());
        $shift = $request->input('shift', $booking->shift);

        // A past date is refused only when the date is being CHANGED (an old booking can still be edited).
        if ($date !== $booking->event_date->toDateString()) {
            $this->bookings->assertDateNotPast($date);
        }
        // A cancelled booking does not hold the hall, so it is not checked.
        if (($request->input('status', $booking->status)) !== 'cancelled') {
            $this->bookings->assertHallFree($hall, $date, $shift, $booking->id);
        }

        $wasCompleted = $booking->status === 'completed';
        $becomesCompleted = $request->input('status') === 'completed' && ! $wasCompleted;
        if ($becomesCompleted) {
            $this->bookings->assertCanComplete($booking);
        }

        $resource = parent::update($request, $id);

        // Completion side effects follow the status change (also when it is set from the edit form).
        $fresh = Booking::findOrFail($id);
        if ($becomesCompleted) {
            $this->completeEffects($fresh);
        } elseif ($wasCompleted && $fresh->status !== 'completed') {
            $this->reopenEffects($fresh);
        }

        // Guests / menu / status may have changed: make the warehouse match again.
        // Editing a booking never reissues or deducts warehouse stock.
        $requisition = ['status' => 'none', 'shortages' => []];

        return response()->json(array_merge((new BookingResource(Booking::with(['payments', 'extras'])->findOrFail($id)))->resolve(), ['requisition' => $requisition]));
    }

    /** Writes the "Extra exchanges" rows. null = not sent (new booking: add the default rows, update: leave as they are). */
    protected function saved(\Illuminate\Database\Eloquent\Model $model, array $validated): void
    {
        if (array_key_exists('extras', $validated)) {
            $this->syncExtras($model, $validated['extras']);
        }
    }

    private function syncExtras(Booking $booking, ?array $extras): void
    {
        if ($extras === null) {
            if ($booking->extras()->exists()) {
                return;
            }
            // Every new event starts with the default rows (amount 0): hall rent, other charges.
            $extras = array_map(fn ($label) => ['label' => $label, 'amount' => 0], config('hotel.default_extras', []));
        }
        $booking->extras()->delete();
        foreach (array_values($extras) as $i => $row) {
            BookingExtra::create(['booking_id' => $booking->id, 'label' => $row['label'] ?? 'Extra', 'amount' => $row['amount'] ?? 0, 'position' => $i]);
        }
    }

    /** The event is completed: save the staff shares of the service charge. */
    private function completeEffects(Booking $booking): void
    {
        $booking->forceFill(['completed_at' => now()])->save();
        $this->serviceCharges->distribute($booking);
    }

    /** The event is open again: the saved shares are removed (they are estimated again). */
    private function reopenEffects(Booking $booking): void
    {
        $booking->forceFill(['completed_at' => null])->save();
        $this->serviceCharges->clear($booking);
    }

    /**
     * POST /api/bookings/{id}/complete  { actualGuestCount? }
     * Marks the event as completed: records when, optionally how many guests really came, and pays the staff shares.
     */
    public function complete(Request $request, string $id)
    {
        $booking = Booking::with(['payments', 'extras'])->findOrFail($id);
        $data = $request->validate(['actualGuestCount' => ['sometimes', 'nullable', 'integer', 'min:0']]);

        if ($booking->status !== 'completed') {
            $this->bookings->assertCanComplete($booking);
            $booking->status = 'completed';
        }
        if (array_key_exists('actualGuestCount', $data)) {
            $booking->actual_guest_count = $data['actualGuestCount'];
        }
        $booking->save();
        $this->completeEffects($booking);
        // Do not issue items on completion; only confirmed Godam Hawala deducts stock.

        return new BookingResource($booking->fresh(['payments', 'extras']));
    }

    /** POST /api/bookings/{id}/reopen - a completed event goes back to "confirmed" (the staff shares are removed). */
    public function reopen(string $id)
    {
        $booking = Booking::with(['payments', 'extras'])->findOrFail($id);
        abort_unless($booking->status === 'completed', 422, 'Only a completed event can be re-opened.');
        $booking->update(['status' => 'confirmed']);
        $this->reopenEffects($booking);

        return new BookingResource($booking->fresh(['payments', 'extras']));
    }

    /** GET /api/bookings/{id}/profit-loss - profit or loss of this ONE event, with every line behind it. */
    public function profitLoss(string $id)
    {
        $booking = Booking::with(['payments', 'extras'])->findOrFail($id);

        return response()->json($this->events->forBookings(collect([$booking]))[$booking->id] + [
            'reference' => $booking->reference, 'status' => $booking->status, 'completed' => $booking->isCompleted(),
        ]);
    }

    /** DELETE /api/bookings/{id} - the booking's items go back into the warehouse first. */
    public function destroy(string $id): \Illuminate\Http\JsonResponse|\Illuminate\Http\Response
    {
        // Warehouse movements are never rolled back implicitly by deleting a booking.
        // If issued stock exists, the foreign-key constraints prevent unsafe deletion.

        return parent::destroy($id);
    }

    /**
     * POST /api/bookings/{id}/payments  { date, amount, note? } -> returns the updated booking
     * Payment method is CASH (the only method for now). The user who took the money is saved.
     * A payment larger than what the client still owes is refused (422) - the receptionist must check the amount.
     */
    public function addPayment(Request $request, string $id)
    {
        $booking = Booking::with('payments')->findOrFail($id);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['sometimes', \Illuminate\Validation\Rule::in(config('hotel.payment_methods', ['cash']))],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (in_array($booking->status, ['cancelled', 'draft'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['amount' => 'Payments are not accepted for a ' . $booking->status . ' booking.']);
        }
        if (round((float) $data['amount'], 2) > round($booking->remaining(), 2)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['amount' => 'The payment is larger than the remaining balance (' . number_format($booking->remaining(), 2) . ').']);
        }

        BookingPayment::create([
            'booking_id' => $booking->id, 'paid_on' => $data['date'], 'amount' => $data['amount'],
            'method' => 'cash', 'received_by' => $request->user()->id, 'note' => $data['note'] ?? null,
        ]);

        return new BookingResource($booking->fresh('payments'));
    }

    /**
     * POST /api/bookings/{id}/cancel  { refundAmount?, reason? } - sets status to cancelled (the hall becomes free again).
     *
     * REFUND POLICY (cash): the owner decides how much of the money already received is given back, 0 .. received.
     * The default is 0 = the hotel keeps the deposit. The part that is kept is booked automatically as external income
     * ("Other: Cancelled booking BK-...") so the profit report includes it. Cancelling twice does nothing the second time.
     */
    public function cancel(Request $request, string $id)
    {
        $booking = Booking::with(['payments', 'extras'])->findOrFail($id);
        $data = $request->validate([
            'refundAmount' => ['sometimes', 'numeric', 'min:0'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if ($booking->status === 'cancelled') {
            return new BookingResource($booking);
        }
        $received = round($booking->received(), 2);
        $refund = round((float) ($data['refundAmount'] ?? 0), 2);
        if ($refund > $received) {
            throw \Illuminate\Validation\ValidationException::withMessages(['refundAmount' => 'The refund cannot be more than the money received (' . number_format($received, 2) . ').']);
        }

        $booking->update(['status' => 'cancelled', 'refund_amount' => $refund, 'cancel_reason' => $data['reason'] ?? null]);
        if ($received - $refund > 0) {
            \App\Models\ExternalIncome::create([
                'received_on' => now()->toDateString(), 'source' => 'Other', 'amount' => $received - $refund,
                'description' => "Cancelled booking {$booking->reference} - deposit kept", 'received_by' => $request->user()->name,
            ]);
        }
        // Do not reverse confirmed Godam Hawala stock on cancellation automatically.
        // Record an explicit warehouse return if physical stock is returned.
        $this->serviceCharges->clear($booking);
        $booking->forceFill(['completed_at' => null])->save();

        return new BookingResource($booking);
    }
}
