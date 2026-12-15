<?php
namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class HawalaAddition extends Model {
    use HasUlids, BelongsToTenant;
    protected $appends = ['status'];
    public function getStatusAttribute(): string { return 'confirmed'; }
    protected $fillable = ['booking_id','description','type','kind','lines','total_cost','request_key','confirmed_by','confirmed_at'];
    protected function casts(): array { return ['lines'=>'array','total_cost'=>'float','confirmed_at'=>'datetime']; }
}
