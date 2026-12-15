<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Hawala;
use App\Models\HawalaAddition;
use App\Models\HawalaSpecialRecipe;
use App\Models\InventoryItem;
use App\Models\Menu;
use App\Models\MenuFreshRecipe;
use App\Services\StockService;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HawalaController extends Controller
{
    private const TYPES = ['meat','vegetables','godam','labaniyat','extra_expenses'];

    private function recipeQuantity($recipe, int $guests): float {
        $formula = $recipe->formula_type ?? 'per_guest';
        if ($formula === 'per_wedding') return round((float) $recipe->fixed_quantity, 2);
        if ($formula === 'guest_range') {
            foreach (($recipe->guest_ranges ?? []) as $r) {
                if ($guests >= (int) $r['minGuests'] && ($r['maxGuests'] === null || $guests <= (int) $r['maxGuests']))
                    return round($guests * (float) $r['perPerson'], 2);
            }
            throw ValidationException::withMessages(['formula' => 'Missing guest range for '.$recipe->name]);
        }
        return round($guests * (float) $recipe->per_person, 2);
    }

    private function recipeList(string $menuId, ?string $type = null) {
        $fresh = MenuFreshRecipe::where('menu_id',$menuId)->when($type, fn ($q) => $q->where('type',$type))->get();
        $special = HawalaSpecialRecipe::where('menu_id',$menuId)->when($type, fn ($q) => $q->where('type',$type))->get();
        return $fresh->concat($special);
    }

    public function recipes(string $menuId) {
        Menu::findOrFail($menuId);
        return $this->recipeList($menuId)->sortBy(fn ($r) => $r->type.'|'.$r->name)->values()->map(fn ($r) => [
            'id'=>$r->id, 'type'=>$r->type, 'name'=>$r->name, 'unit'=>$r->unit,
            'perPerson'=>(float)$r->per_person, 'unitPrice'=>$r->default_unit_price === null ? null : (float)$r->default_unit_price,
            'formulaType'=>$r->formula_type ?? 'per_guest', 'fixedQuantity'=>$r->fixed_quantity,
            'guestRanges'=>$r->guest_ranges ?? [],
        ]);
    }

    public function saveRecipes(Request $request, string $menuId) {
        Menu::findOrFail($menuId);
        $data = $request->validate([
            'type'=>['required',Rule::in(['meat','vegetables','labaniyat','extra_expenses'])],
            'lines'=>['required','array'],
            'lines.*.name'=>['required','string','max:255'],
            'lines.*.unit'=>['required','string','max:20'],
            'lines.*.formulaType'=>['required',Rule::in(['per_guest','per_wedding','guest_range'])],
            'lines.*.perPerson'=>['nullable','numeric','min:0','decimal:0,4'],
            'lines.*.fixedQuantity'=>['nullable','numeric','min:0','decimal:0,4'],
            'lines.*.guestRanges'=>['sometimes','array'],
            'lines.*.guestRanges.*.minGuests'=>['required','integer','min:1'],
            'lines.*.guestRanges.*.maxGuests'=>['nullable','integer','min:1'],
            'lines.*.guestRanges.*.perPerson'=>['required','numeric','gt:0','decimal:0,4'],
            'lines.*.unitPrice'=>['nullable','numeric','min:0','decimal:0,2'],
        ]);
        $names=[];
        foreach ($data['lines'] as $line) {
            $n=mb_strtolower(trim($line['name']));
            if (isset($names[$n])) throw ValidationException::withMessages(['lines'=>'Duplicate names.']);
            $names[$n]=true;
            if ($line['formulaType']==='per_guest' && (float)($line['perPerson']??0)<=0) throw ValidationException::withMessages(['lines'=>'Per guest rate must be positive.']);
            if ($line['formulaType']==='per_wedding' && (float)($line['fixedQuantity']??0)<=0) throw ValidationException::withMessages(['lines'=>'Fixed quantity must be positive.']);
            if ($line['formulaType']==='guest_range') {
                $ranges=$line['guestRanges']??[]; $next=1;
                if (!$ranges) throw ValidationException::withMessages(['lines'=>'Guest ranges required.']);
                foreach ($ranges as $i=>$range) {
                    if ($range['minGuests']!==$next || ($range['maxGuests']!==null && $range['maxGuests']<$next) || ($range['maxGuests']===null && $i!==count($ranges)-1)) throw ValidationException::withMessages(['lines'=>'Guest ranges must be contiguous, begin at 1, and have an open-ended last range.']);
                    $next=($range['maxGuests']??0)+1;
                }
                if (end($ranges)['maxGuests']!==null) throw ValidationException::withMessages(['lines'=>'Last range must have no maximum.']);
            }
        }
        DB::transaction(function () use ($menuId,$data) {
            $model=in_array($data['type'], ['meat','vegetables'],true) ? MenuFreshRecipe::class : HawalaSpecialRecipe::class;
            $model::where('menu_id',$menuId)->where('type',$data['type'])->delete();
            foreach ($data['lines'] as $line) $model::create([
                'menu_id'=>$menuId,'type'=>$data['type'],'name'=>trim($line['name']),'unit'=>$line['unit'],
                'formula_type'=>$line['formulaType'],'per_person'=>$line['perPerson']??0,
                'fixed_quantity'=>$line['formulaType']==='per_wedding'?($line['fixedQuantity']??null):null,
                'guest_ranges'=>$line['formulaType']==='guest_range'?($line['guestRanges']??[]):null,
                'default_unit_price'=>$line['unitPrice']??null,
            ]);
        });
        return $this->recipes($menuId);
    }

    private function lines(Booking $booking, string $type): array {
        if (! $booking->menu_id) return [];
        $menu = Menu::findOrFail($booking->menu_id);
        $guests = $booking->guest_count;
        if ($type !== 'godam') {
            return $this->recipeList($menu->id, $type)
                ->map(fn ($r) => [
                    'key' => (string)$r->id, 'name' => $r->name, 'unit' => $r->unit,
                    'quantity' => $this->recipeQuantity($r, (int) $guests),
                    'unitPrice' => $r->default_unit_price === null ? null : (float) $r->default_unit_price, 'available' => null,
                ])->filter(fn ($r) => $r['quantity'] > 0)->values()->all();
        }
        $menu->load('ingredients');
        $itemIds = $menu->ingredients->pluck('inventory_item_id');
        $items = InventoryItem::whereIn('id', $itemIds)->get()->keyBy('id');
        return $menu->ingredients->map(function ($recipe) use ($items,$guests) {
            $item = $items->get($recipe->inventory_item_id);
            if (! $item || in_array($item->category, ['Meat','Vegetables'], true)) return null;
            return [
                'key'=>$item->id, 'name'=>$item->name, 'unit'=>$item->unit,
                'quantity'=>$recipe->quantityForGuests((int) $guests),
                'unitPrice'=>(float)$item->unit_cost, 'available'=>(float)$item->quantity,
            ];
        })->filter(fn ($r) => $r !== null && $r['quantity'] > 0)->values()->all();
    }

    public function index(string $bookingId) {
        Booking::findOrFail($bookingId);
        return Hawala::where('booking_id', $bookingId)->orderBy('created_at')->get()
            ->concat(HawalaAddition::where('booking_id',$bookingId)->orderBy('created_at')->get())
            ->sortBy('created_at')->values();
    }

    /** Save unconfirmed, booking-specific ingredient changes. No stock or recipe is changed. */
    public function saveDraft(Request $request, string $bookingId, string $type) {
        $booking = Booking::findOrFail($bookingId);
        abort_unless(in_array($type, self::TYPES, true), 404);
        if (in_array($booking->status, ['draft', 'cancelled'], true)) {
            throw ValidationException::withMessages(['booking' => 'Booking is not active.']);
        }
        $already = in_array($type, ['labaniyat','extra_expenses'], true)
            ? HawalaAddition::where('booking_id',$bookingId)->where('type',$type)->where('kind','standard')->exists()
            : Hawala::where('booking_id',$bookingId)->where('type',$type)->exists();
        if ($already) throw ValidationException::withMessages(['type' => 'Confirmed Hawala cannot be edited.']);
        $data = $request->validate([
            'description' => ['nullable','string','max:2000'],
            'additions' => ['present','array','max:100'],
            'additions.*.inventoryItemId' => ['nullable','string'],
            'additions.*.name' => ['nullable','string','max:255'],
            'additions.*.unit' => ['nullable','string','max:20'],
            'additions.*.quantity' => ['required','numeric','gt:0','decimal:0,2'],
            'additions.*.unitPrice' => ['nullable','numeric','min:0','decimal:0,2'],
            'removedKeys' => ['present','array','max:100'],
            'removedKeys.*' => ['required','string','distinct'],
        ]);
        $validKeys = array_map('strval', array_column($this->lines($booking, $type), 'key'));
        if (array_diff($data['removedKeys'], $validKeys)) {
            throw ValidationException::withMessages(['removedKeys'=>'Unknown ingredient.']);
        }
        // Validate the additions now; confirm() checks live stock and prices again.
        $seen = [];
        foreach ($data['additions'] as $line) {
            $key = $type === 'godam' ? ($line['inventoryItemId'] ?? '') : mb_strtolower(trim($line['name'] ?? ''));
            if (!$key || in_array($key, $seen, true)) throw ValidationException::withMessages(['additions'=>'Missing or duplicate ingredient.']);
            $seen[] = $key;
            if ($type === 'godam') {
                $item = InventoryItem::findOrFail($key);
                if (in_array($item->category,['Meat','Vegetables'],true)) throw ValidationException::withMessages(['additions'=>'Not a Godam item.']);
            } elseif (!trim($line['unit'] ?? '') || !isset($line['unitPrice'])) {
                throw ValidationException::withMessages(['additions'=>'Name, unit and price required.']);
            }
        }
        DB::table('hawala_drafts')->updateOrInsert(
            ['booking_id'=>$bookingId,'type'=>$type],
            ['tenant_id'=>$booking->tenant_id,'additions'=>json_encode($data['additions']),
             'removed_keys'=>json_encode($data['removedKeys']), 'description'=>$data['description'] ?? null, 'updated_at'=>now(), 'created_at'=>now()]
        );
        return response()->json(['additions'=>$data['additions'],'removedKeys'=>$data['removedKeys'],'description'=>$data['description'] ?? null]);
    }

    public function preview(string $bookingId, string $type) {
        $booking = Booking::findOrFail($bookingId);
        abort_unless(in_array($type, self::TYPES, true), 404);
        return response()->json([
            'type'=>$type, 'guestCount'=>$booking->guest_count,
            'lines'=>$this->lines($booking, $type),
            'draft' => (function () use ($bookingId,$type) {
                $row=DB::table('hawala_drafts')->where('booking_id',$bookingId)->where('type',$type)->first();
                return ['additions'=>$row ? json_decode($row->additions,true) : [],
                        'removedKeys'=>$row ? json_decode($row->removed_keys,true) : [],
                        'description'=>$row?->description ?? ''];
            })(),
            'confirmed'=>in_array($type, ['labaniyat','extra_expenses'], true)
                ? HawalaAddition::where('booking_id',$bookingId)->where('type',$type)->where('kind','standard')->first()
                : Hawala::where('booking_id',$bookingId)->where('type',$type)->first(),
            'warehouseOptions' => $type === 'godam'
                ? InventoryItem::all()->filter(fn ($item) => !in_array($item->category, ['Meat', 'Vegetables'], true))
                    ->map(fn ($item) => [
                        'id' => (string) $item->id, 'name' => $item->name, 'unit' => $item->unit,
                        'available' => (float) $item->quantity, 'unitPrice' => (float) $item->unit_cost,
                    ])->values()->all()
                : [],
        ]);
    }

    public function confirm(Request $request, string $bookingId, StockService $stock) {
        $data = $request->validate([
            'type' => ['required',Rule::in(self::TYPES)],
            'description' => ['nullable','string','max:2000'],
            'prices' => ['sometimes','array'],
            'prices.*.key' => ['required','string'],
            'prices.*.unitPrice' => ['required','numeric','min:0','decimal:0,2'],
            'quantities' => ['sometimes', 'array'],
            'quantities.*.key' => ['required', 'string'],
            'quantities.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            // Wedding-only replacements. They do NOT update menu recipes.
            'replacements' => ['sometimes', 'array'],
            'replacements.*.key' => ['required', 'string'],
            'replacements.*.inventoryItemId' => ['nullable', 'string'],
            'replacements.*.name' => ['nullable', 'string', 'max:255'],
            'replacements.*.unit' => ['nullable', 'string', 'max:20'],
            'additions' => ['sometimes', 'array'],
            'additions.*.inventoryItemId' => ['nullable','string'],
            'additions.*.name' => ['nullable','string','max:255'],
            'additions.*.unit' => ['nullable','string','max:20'],
            'additions.*.quantity' => ['required','numeric','gt:0','decimal:0,2'],
            'additions.*.unitPrice' => ['nullable','numeric','min:0','decimal:0,2'],
        ]);
        return DB::transaction(function () use ($request,$bookingId,$data,$stock) {
            $booking = Booking::lockForUpdate()->findOrFail($bookingId);
            if (in_array($booking->status, ['cancelled','draft'], true) || ! $booking->menu_id) {
                throw ValidationException::withMessages(['booking'=>'Booking must be active and have a menu.']);
            }
            if ((in_array($data['type'], ['labaniyat','extra_expenses'], true)
                ? HawalaAddition::where('booking_id',$bookingId)->where('type',$data['type'])->where('kind','standard')
                : Hawala::where('booking_id',$bookingId)->where('type',$data['type']))->exists()) {
                throw ValidationException::withMessages(['type'=>'This Hawala was already confirmed.']);
            }
            $draft = DB::table('hawala_drafts')->where('booking_id',$bookingId)->where('type',$data['type'])->lockForUpdate()->first();
            $description = array_key_exists('description', $data) ? $data['description'] : ($draft?->description);
            $removedKeys = $draft ? (json_decode($draft->removed_keys,true) ?: []) : [];
            $draftAdditions = $draft ? (json_decode($draft->additions,true) ?: []) : [];
            $lines = array_values(array_filter($this->lines($booking,$data['type']),
                fn ($line) => !in_array((string)$line['key'],$removedKeys,true)));
            // Draft rows are authoritative when present, preventing front-end mismatches.
            $data['additions'] = $draft ? $draftAdditions : ($data['additions'] ?? []);
            if (!count($lines) && empty($data['additions'])) {
                throw ValidationException::withMessages(['type'=>'No recipe items configured for this Hawala.']);
            }
            $prices = collect($data['prices'] ?? [])->keyBy('key');
            $overrides = collect($data['quantities'] ?? []);
            $replacements = collect($data['replacements'] ?? []);
            $validKeys = array_map('strval', array_column($lines, 'key'));

            foreach (['quantities' => $overrides, 'replacements' => $replacements] as $field => $entries) {
                $keys = $entries->pluck('key')->map(fn ($key) => (string) $key)->all();
                if (count($keys) !== count(array_unique($keys)) || count(array_diff($keys, $validKeys))) {
                    throw ValidationException::withMessages([$field => 'Unknown or duplicate ingredient key.']);
                }
            }
            $overridesByKey = $overrides->keyBy('key');
            $replacementsByKey = $replacements->keyBy('key');
            $snapshots = [];
            $warehouseItemIds = [];
            $freshNames = [];

            foreach ($lines as $line) {
                $originalKey = (string) $line['key'];
                $originalName = $line['name'];
                $originalQuantity = (float) $line['quantity'];

                // Quantity overrides apply to all Hawala types, without changing the menu standard.
                if ($overridesByKey->has($originalKey)) {
                    $line['quantity'] = (float) $overridesByKey->get($originalKey)['quantity'];
                    if ($line['quantity'] !== $originalQuantity) {
                        $line['standardQuantity'] = $originalQuantity;
                    }
                }

                if ($replacementsByKey->has($originalKey)) {
                    $replacement = $replacementsByKey->get($originalKey);
                    $line['originalName'] = $originalName;
                    $line['originalKey'] = $originalKey;
                    if ($data['type'] === 'godam') {
                        if (empty($replacement['inventoryItemId']) || !empty($replacement['name']) || !empty($replacement['unit'])) {
                            throw ValidationException::withMessages(['replacements' => 'Choose a warehouse item for Godam replacement.']);
                        }
                        $target = InventoryItem::lockForUpdate()->findOrFail($replacement['inventoryItemId']);
                        if (in_array($target->category, ['Meat', 'Vegetables'], true)) {
                            throw ValidationException::withMessages(['replacements' => 'Fresh goods cannot be used for Godam replacement.']);
                        }
                        $line['key'] = (string) $target->id;
                        $line['name'] = $target->name;
                        $line['unit'] = $target->unit;
                    } else {
                        if (!empty($replacement['inventoryItemId']) || empty(trim($replacement['name'] ?? '')) || empty(trim($replacement['unit'] ?? ''))) {
                            throw ValidationException::withMessages(['replacements' => 'Provide a replacement name and unit for meat/vegetables.']);
                        }
                        $line['name'] = trim($replacement['name']);
                        $line['unit'] = trim($replacement['unit']);
                    }
                }

                if ($data['type'] === 'godam') {
                    $item = InventoryItem::lockForUpdate()->findOrFail($line['key']);
                    if (in_array($item->category, ['Meat', 'Vegetables'], true)) {
                        throw ValidationException::withMessages(['type' => 'Fresh items cannot be deducted from Godam.']);
                    }
                    if (in_array((string) $item->id, $warehouseItemIds, true)) {
                        throw ValidationException::withMessages(['replacements' => 'The same warehouse item cannot appear twice in one Hawala.']);
                    }
                    $warehouseItemIds[] = (string) $item->id;
                    $line['unitPrice'] = (float) $item->unit_cost;
                    // StockService locks the inventory row and checks available stock atomically.
                    $stock->stockOut([
                        'itemId' => $item->id, 'quantity' => $line['quantity'], 'unitCost' => $line['unitPrice'],
                        'bookingId' => $booking->id, 'reference' => 'HAWALA-GODAM-'.$booking->reference,
                        'notes' => 'Confirmed Godam Hawala',
                    ]);
                } else {
                    $nameKey = mb_strtolower($line['name']);
                    if (in_array($nameKey, $freshNames, true)) {
                        throw ValidationException::withMessages(['replacements' => 'Duplicate fresh ingredient name in Hawala.']);
                    }
                    $freshNames[] = $nameKey;
                    // Prices are keyed by ORIGINAL recipe line id, even when the item is replaced.
                    $price = $prices->get($originalKey);
                    if (isset($line['originalKey']) && !$price) {
                        throw ValidationException::withMessages(['prices' => 'Enter the replacement ingredient price for this wedding.']);
                    }
                    $chosenPrice = $price['unitPrice'] ?? $line['unitPrice'] ?? null;
                    if ($chosenPrice === null) {
                        throw ValidationException::withMessages(['prices' => 'Set a default recipe price or enter a price for this wedding.']);
                    }
                    $line['unitPrice'] = (float) $chosenPrice;
                }
                $line['cost'] = round($line['quantity'] * $line['unitPrice'], 2);
                unset($line['available']);
                $snapshots[] = $line;
            }
            $this->appendIngredients($data['additions'] ?? [], $data['type'], $booking, $stock, $snapshots, $warehouseItemIds, $freshNames, 'HAWALA-STANDARD-'.$booking->reference);
            $hawala = in_array($data['type'], ['labaniyat','extra_expenses'], true) ? HawalaAddition::create([
                'booking_id'=>$booking->id, 'description'=>$description, 'type'=>$data['type'], 'kind'=>'standard',
                'lines'=>$snapshots, 'total_cost'=>round(array_sum(array_column($snapshots,'cost')),2),
                'request_key'=>'standard-'.$booking->id.'-'.$data['type'],
                'confirmed_by'=>$request->user()->id,'confirmed_at'=>now(),
            ]) : Hawala::create([
                'booking_id'=>$booking->id, 'description'=>$description, 'type'=>$data['type'], 'status'=>'confirmed',
                'lines'=>$snapshots, 'total_cost'=>round(array_sum(array_column($snapshots,'cost')),2),
                'confirmed_by'=>$request->user()->id, 'confirmed_at'=>now(),
            ]);
            DB::table('hawala_drafts')->where('booking_id',$bookingId)->where('type',$data['type'])->delete();
            return response()->json($hawala, 201);
        }, 3);
    }
    private function appendIngredients(array $additions, string $type, Booking $booking, StockService $stock, array &$snapshots, array &$warehouseIds, array &$freshNames, string $reference): void {
        foreach ($additions as $added) {
            $qty=(float) $added['quantity'];
            if ($type==='godam') {
                if (empty($added['inventoryItemId'])) throw ValidationException::withMessages(['additions'=>'Select an inventory item.']);
                $item=InventoryItem::lockForUpdate()->findOrFail($added['inventoryItemId']);
                if (in_array($item->category,['Meat','Vegetables'],true)) throw ValidationException::withMessages(['additions'=>'Godam cannot issue fresh ingredients.']);
                if (in_array((string)$item->id,$warehouseIds,true)) throw ValidationException::withMessages(['additions'=>'Duplicate warehouse item.']);
                $warehouseIds[]=(string)$item->id;
                $line=['key'=>(string)$item->id,'name'=>$item->name,'unit'=>$item->unit,'quantity'=>$qty,'unitPrice'=>(float)$item->unit_cost,'added'=>true];
                $stock->stockOut(['itemId'=>$item->id,'quantity'=>$qty,'unitCost'=>$line['unitPrice'],'bookingId'=>$booking->id,'reference'=>$reference,'notes'=>'Hawala added ingredient']);
            } else {
                if (!empty($added['inventoryItemId']) || !isset($added['name'],$added['unit'],$added['unitPrice']) || !trim($added['name']) || !trim($added['unit'])) throw ValidationException::withMessages(['additions'=>'Name, unit, and unit price are required.']);
                $key=mb_strtolower(trim($added['name']));
                if (in_array($key,$freshNames,true)) throw ValidationException::withMessages(['additions'=>'Duplicate fresh ingredient name.']);
                $freshNames[]=$key;
                $line=['key'=>'added-'.count($snapshots),'name'=>trim($added['name']),'unit'=>trim($added['unit']),'quantity'=>$qty,'unitPrice'=>(float)$added['unitPrice'],'added'=>true];
            }
            $line['cost']=round($qty*$line['unitPrice'],2);
            $snapshots[]=$line;
        }
    }

    public function addExtra(Request $request, string $bookingId, StockService $stock) {
        $data=$request->validate([
            'type'=>['required',Rule::in(self::TYPES)],
            'description'=>['nullable','string','max:2000'],
            'requestKey'=>['required','string','max:100','regex:/^[A-Za-z0-9-]+$/'],
            'lines'=>['required','array','min:1','max:100'],
            'lines.*.inventoryItemId'=>['nullable','string'],
            'lines.*.name'=>['nullable','string','max:255'],
            'lines.*.unit'=>['nullable','string','max:20'],
            'lines.*.quantity'=>['required','numeric','gt:0','decimal:0,2'],
            'lines.*.unitPrice'=>['nullable','numeric','min:0','decimal:0,2'],
        ]);
        return DB::transaction(function () use ($request,$bookingId,$data,$stock) {
            $booking=Booking::lockForUpdate()->findOrFail($bookingId);
            if (in_array($booking->status,['draft','cancelled'],true)) throw ValidationException::withMessages(['booking'=>'Inactive booking.']);
            if (HawalaAddition::where('request_key',$data['requestKey'])->exists()) throw ValidationException::withMessages(['requestKey'=>'This extra issue was already submitted.']);
            $lines=[];$warehouseIds=[];$freshNames=[];
            $this->appendIngredients($data['lines'],$data['type'],$booking,$stock,$lines,$warehouseIds,$freshNames,'HAWALA-EXTRA-'.$data['requestKey']);
            $entry=HawalaAddition::create([
                'booking_id'=>$booking->id,'description'=>$data['description'] ?? null,'type'=>$data['type'],'kind'=>'extra','lines'=>$lines,
                'total_cost'=>round(array_sum(array_column($lines,'cost')),2),
                'request_key'=>$data['requestKey'],'confirmed_by'=>$request->user()->id,'confirmed_at'=>now(),
            ]);
            return response()->json($entry,201);
        }, 3);
    }

    public function report(string $bookingId, \App\Services\BookingCostService $costs) {
        $booking=Booking::with('payments')->findOrFail($bookingId);
        $original=Hawala::where('booking_id',$bookingId)->get();
        $entries=HawalaAddition::where('booking_id',$bookingId)->get();
        // Include extra warehouse issues created by the earlier Extra Wedding Issue page.
        // These are already in the stock ledger and MUST NOT be charged twice.
        $legacy = \App\Models\StockMovement::with('item')
            ->where('booking_id',$bookingId)->where('type','out')
            ->where('reference','like','EXTRA-WEDDING-%')->get()
            ->groupBy('reference')->map(function ($rows,$reference) use ($bookingId) {
                return [
                    'id'=>'legacy-'.$rows->first()->id,'booking_id'=>$bookingId,
                    'type'=>'godam','kind'=>'extra','status'=>'confirmed',
                    'description'=>$rows->first()->notes ?? null,
                    'confirmed_at'=>$rows->first()->moved_on?->format('Y-m-d'),
                    'lines'=>$rows->map(fn ($m) => [
                        'name'=>$m->item?->name ?? 'Unknown inventory item',
                        'unit'=>$m->item?->unit ?? '', 'quantity'=>(float)$m->quantity,
                        'unitPrice'=>(float)$m->unit_cost,
                        'cost'=>round($m->quantity*$m->unit_cost,2),
                        'originalName'=>null,
                    ])->values()->all(),
                    'total_cost'=>round($rows->sum(fn ($m) => $m->quantity*$m->unit_cost),2),
                    'reference'=>$reference,
                ];
            })->values();
        $all=$original->concat($entries)->concat($legacy)->sortBy('confirmed_at')->values();
        $standard=$all->filter(fn ($h) => data_get($h,'kind','standard')==='standard')->sum('total_cost');
        $extra=$all->filter(fn ($h) => data_get($h,'kind','standard')==='extra')->sum('total_cost');
        $foodCost=$costs->forBookings(collect([$booking]))[$booking->id] ?? ['cost'=>0,'items'=>[],'issued'=>false];
        // Cost service also accounts for all warehouse stock-outs. Do not add Hawala totals twice.
        // Hotel retains half of photography and half of flower decoration.
        $revenue=$booking->total() - round((float) $booking->photography_price * (float) (\App\Models\Hotel::find(\App\Support\Tenancy::id())?->vendor_share_percent ?? config('hotel.vendor_share_percent', 50)) / 100, 2) - round((float) $booking->decoration_price * 0.50, 2);
        $extraIncomeRows=\App\Models\BookingExtraIncome::where('booking_id',$booking->id)
            ->orderBy('earned_on')->get()->map(fn ($r) => [
                'id'=>$r->id, 'date'=>$r->earned_on->toDateString(),
                'description'=>$r->description,'amount'=>(float)$r->amount,
            ])->values();
        $extraIncomeTotal=round($extraIncomeRows->sum('amount'),2);
        // GitHub per-event extras (hall rent and other income) are revenue, not expenses.
        $eventExtrasTotal = round((float) $booking->extras()->sum('amount'), 2);
        return response()->json([
            'booking'=>['id'=>$booking->id,'reference'=>$booking->reference,'clientName'=>$booking->client_name,'eventDate'=>$booking->event_date?->format('Y-m-d'),'guestCount'=>$booking->guest_count,'actualGuestCount'=>$booking->actual_guest_count,'revenue'=>$revenue,'clientTotal'=>$booking->total(),'photographyVendorShare'=>round((float)$booking->photography_price*0.50,2),'decorationVendorShare'=>round((float)$booking->decoration_price*0.50,2),'salonTax'=>(float)$booking->salon_tax,'received'=>$booking->received(),'remaining'=>$booking->remaining()],
            'hawalas'=>$all, 'standardHawalaTotal'=>round($standard,2),'extraHawalaTotal'=>round($extra,2),
            'extraIncomes'=>$extraIncomeRows,'extraIncomeTotal'=>$extraIncomeTotal,'eventExtrasTotal'=>$eventExtrasTotal,
            'totalCost'=>(float)$foodCost['cost'],'profit'=>round($revenue+$eventExtrasTotal+$extraIncomeTotal-(float)$foodCost['cost'],2),
            'costItems'=>$foodCost['items'], 'warehouseIssued'=>$foodCost['issued'],
            'note'=>'Profit uses booked revenue less recorded Hawala/warehouse material costs. Other business overhead is not included.',
        ]);
    }

       // Fetch booking with all confirmed Hawalas
    public function bookingHawalas(string $bookingId)
    {
        $booking = Booking::with([
            'hawalas',
            'menu',
            'hall'
        ])->findOrFail($bookingId);

        return response()->json([
            'message' => 'Booking and Hawalas retrieved successfully',
            'booking' => $booking,
            'total_hawala_cost' => $booking->hawalas->sum('total_cost') + HawalaAddition::where('booking_id', $bookingId)->sum('total_cost'),
            'additional_hawalas' => HawalaAddition::where('booking_id', $bookingId)->get(),
        ]);
    }
}
