<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingExtraIncome;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Booking-specific earned income. This is NOT a booking payment or warehouse issue. */
class BookingExtraIncomeController extends Controller {
    private function booking(string $bookingId): Booking {
        return Booking::findOrFail($bookingId); // Tenant scope
    }
    private function record(Booking $booking, string $incomeId): BookingExtraIncome {
        return BookingExtraIncome::where('booking_id', $booking->id)->findOrFail($incomeId);
    }
    private function data(Request $request): array {
        return $request->validate([
            'date'=>['required', 'date'],
            'description'=>['required','string','max:255'],
            'amount'=>['required','numeric','gt:0','decimal:0,2'],
        ]);
    }
    private function assertEditable(Booking $booking): void {
        if (in_array($booking->status, ['draft', 'cancelled'], true)) {
            throw ValidationException::withMessages(['booking'=>'This booking cannot accept extra income.']);
        }
    }
    private function responseRow(BookingExtraIncome $row): array {
        return ['id'=>$row->id,'bookingId'=>$row->booking_id,'date'=>$row->earned_on->toDateString(),
            'description'=>$row->description,'amount'=>(float)$row->amount];
    }
    public function index(string $bookingId) {
        $booking=$this->booking($bookingId);
        return response()->json(BookingExtraIncome::where('booking_id',$booking->id)
            ->orderBy('earned_on')->orderBy('created_at')->get()->map(fn($r)=>$this->responseRow($r)));
    }
    public function store(Request $request,string $bookingId) {
        $booking=$this->booking($bookingId);$this->assertEditable($booking);
        $data=$this->data($request);
        $r=BookingExtraIncome::create(['booking_id'=>$booking->id,'earned_on'=>$data['date'],
            'description'=>$data['description'],'amount'=>$data['amount']]);
        return response()->json($this->responseRow($r),201);
    }
    public function update(Request $request,string $bookingId,string $incomeId) {
        $booking=$this->booking($bookingId);$this->assertEditable($booking);
        $r=$this->record($booking,$incomeId);$data=$this->data($request);
        $r->update(['earned_on'=>$data['date'],'description'=>$data['description'],'amount'=>$data['amount']]);
        return response()->json($this->responseRow($r->fresh()));
    }
    public function destroy(string $bookingId,string $incomeId) {
        $booking=$this->booking($bookingId);$this->assertEditable($booking);
        $this->record($booking,$incomeId)->delete();
        return response()->noContent();
    }
}
