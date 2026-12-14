<?php
namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class BookingExtraIncome extends Model {
    use HasUlids, BelongsToTenant;
    protected $fillable = ['booking_id', 'earned_on', 'description', 'amount'];
    protected function casts(): array { return ['earned_on'=>'date', 'amount'=>'decimal:2']; }
}
