<?php

namespace App\Services;

use App\Models\{Hawala, HawalaAddition, Booking, BookingExtra, BookingPayment, Employee, Expense, ExternalIncome, Hall, InventoryItem, Loan, LoanRepayment, Menu, Partner, PartnerTransaction, SalaryPayment, ServiceChargeShare, StockMovement};
use Illuminate\Support\Facades\DB;

/**
 * TenantData  -  reads every business table of ONE hotel, without needing a logged-in user
 * (the nightly backup runs from the console, where the tenant scope would return nothing).
 * Used by BackupService (JSON snapshot) and ExportService (CSV files).
 */
class TenantData
{
    /** dataset name => model class. The names are the CSV file names and the keys of the backup file. */
    public const MODELS = [
        'bookings' => Booking::class,
        'booking_payments' => BookingPayment::class,
        'booking_extras' => BookingExtra::class,
        'service_charge_shares' => ServiceChargeShare::class,
        'halls' => Hall::class,
        'menus' => Menu::class,
        'inventory_items' => InventoryItem::class,
        'stock_movements' => StockMovement::class,
        'employees' => Employee::class,
        'salary_payments' => SalaryPayment::class,
        'partners' => Partner::class,
        'partner_transactions' => PartnerTransaction::class,
        'loans' => Loan::class,
        'loan_repayments' => LoanRepayment::class,
        'hawalas' => Hawala::class,
        'hawala_additions' => HawalaAddition::class,
        'expenses' => Expense::class,
        'external_income' => ExternalIncome::class,
    ];

    /** Rows of one dataset as plain arrays (tenant_id removed). */
    public static function rows(string $tenantId, string $dataset): array
    {
        $class = self::MODELS[$dataset];

        return $class::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->get()
            ->map(fn ($m) => collect($m->attributesToArray())->except(['tenant_id'])->all())->all();
    }

    /** Child tables that have no tenant_id of their own (reached through their menu). */
    public static function menuChildren(string $tenantId): array
    {
        $menuIds = Menu::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->pluck('id');

        return [
            'menu_ingredients' => DB::table('menu_ingredients')->whereIn('menu_id', $menuIds)->get()->map(fn ($r) => (array) $r)->all(),
            'hawala_special_recipes' => DB::table('hawala_special_recipes')->whereIn('menu_id', $menuIds)->get()->map(fn ($r) => (array) $r)->all(),
            'menu_fresh_recipes' => DB::table('menu_fresh_recipes')->whereIn('menu_id', $menuIds)->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }
}
