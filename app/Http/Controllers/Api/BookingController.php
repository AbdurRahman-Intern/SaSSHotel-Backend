<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\Hall;
use App\Services\BookingService;
use App\Services\RequisitionService;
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
 */
class BookingController extends TenantCrudController
{
    public function __construct(private BookingService $bookings, private RequisitionService $requisitions) {}

    protected function modelClass(): string { return Booking::class; }
    protected function resourceClass(): string { return BookingResource::class; }
    protected function with(): array { return ['payments']; }
    protected function filterable(): array { return ['status', 'eventType', 'shift', 'hallName', 'eventDate']; }
    protected function orderBy(): array { return ['event_date', 'desc']; }

   
protected function rules(?string $id): array
{
    // Store requires the essential booking fields.
    // PATCH allows updating selected fields.
    $required = $id === null ? 'required' : 'sometimes';

    return [
        'clientName' => [$required, 'string', 'max:255'],
        'clientPhone' => [$required, 'string', 'max:40'],

        'eventType' => [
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

        'hallName' => [
            $required,
            Rule::exists('halls', 'name')
                ->where('tenant_id', Tenancy::id())
        ],

        'menuId' => [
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

            return $booking;
        });

        // Take the menu items out of the warehouse (all or nothing). `requisition` tells the frontend what happened.
        $requisition = $this->requisitions->sync($booking->fresh());

        // NOTE: ->additional() would wrap the booking in {data: ...}; merge into the flat JSON instead so `id` stays top-level.
        return response()->json(array_merge((new BookingResource($booking->fresh('payments')))->resolve(), ['requisition' => $requisition]), 201);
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

        $resource = parent::update($request, $id);

        // Guests / menu / status may have changed: make the warehouse match again.
        $requisition = $this->requisitions->sync(Booking::findOrFail($id));

        return response()->json(array_merge($resource->resolve(), ['requisition' => $requisition]));
    }

    /** DELETE /api/bookings/{id} - the booking's items go back into the warehouse first. */
    public function destroy(string $id): \Illuminate\Http\JsonResponse|\Illuminate\Http\Response
    {
        $this->requisitions->release(Booking::findOrFail($id));

        return parent::destroy($id);
    }

    /** POST /api/bookings/{id}/payments  { date, amount } -> returns the updated booking */
    public function addPayment(Request $request, string $id)
    {
        $booking = Booking::with('payments')->findOrFail($id);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);
        // TODO: refuse a payment that is larger than $booking->remaining() (ask the client first).

        BookingPayment::create(['booking_id' => $booking->id, 'paid_on' => $data['date'], 'amount' => $data['amount']]);

        return new BookingResource($booking->fresh('payments'));
    }

    /** POST /api/bookings/{id}/cancel - sets status to cancelled (the hall becomes free again). */
    public function cancel(string $id)
    {
        $booking = Booking::with('payments')->findOrFail($id);
        $booking->update(['status' => 'cancelled']);
        $this->requisitions->release($booking); // the food will not be served: put the items back
        // TODO: decide the refund policy for money already received.

        return new BookingResource($booking);
    }
}
