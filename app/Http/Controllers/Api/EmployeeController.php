<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use Illuminate\Validation\Rule;

/** EmployeeController  -  /api/employees. Supports ?status=active&department=Kitchen */
class EmployeeController extends TenantCrudController
{
    protected function modelClass(): string { return Employee::class; }
    protected function resourceClass(): string { return EmployeeResource::class; }
    protected function filterable(): array { return ['status', 'department']; }
    protected function orderBy(): array { return ['full_name', 'asc']; }

    protected function rules(?string $id): array
    {
        return [
            'fullName' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'position' => ['required', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'employeeType' => ['required', Rule::in(['Full Time', 'Part Time', 'Contract'])],
            'gender' => ['required', Rule::in(['Male', 'Female'])],
            'salary' => ['required', 'numeric', 'min:0'],
            'joinDate' => ['required', 'date'],
            'status' => ['required', Rule::in(['active', 'on_leave', 'inactive'])],
            'serviceChargeEligible' => ['boolean'],
            'address' => ['nullable', 'string', 'max:255'],
            'idNumber' => ['nullable', 'string', 'max:255'],
            'emergencyContact' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ];
    }

    /** Empty text boxes arrive as null for "nullable" fields, but the text columns do not accept NULL: store '' instead. */
    protected function prepare(array $data, ?\Illuminate\Database\Eloquent\Model $existing = null): array
    {
        foreach (['address', 'id_number', 'emergency_contact', 'notes'] as $column) {
            if (array_key_exists($column, $data) && $data[$column] === null) {
                $data[$column] = '';
            }
        }

        return $data;
    }
}
