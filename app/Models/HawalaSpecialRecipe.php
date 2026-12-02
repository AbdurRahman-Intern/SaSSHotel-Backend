<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HawalaSpecialRecipe extends Model {
    protected $fillable = ['menu_id','type','name','unit','formula_type','per_person','fixed_quantity','guest_ranges','default_unit_price'];
    protected function casts(): array { return ['per_person'=>'float','fixed_quantity'=>'float','guest_ranges'=>'array','default_unit_price'=>'float']; }
}
