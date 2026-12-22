<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{
    Employee,
    HrBiometricDevice,
    HrConfiguration,
    HrDepartment,
    HrDesignation,
    HrHoliday,
    HrLeaveType,
    HrLocation,
    HrShift,
    HrTaxSlab,
    HrWarningReason
};
use App\Support\TenantRule;
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Crypt;

class HrSettingsController extends Controller
{
    public function overview(): JsonResponse
    {
        $this->ensureSeeded();

        return $this->ok([
            'departments' => HrDepartment::with(['hod:id,employee_code,name', 'parent:id,code,name'])
                ->withCount('employees')
                ->orderBy('name')
                ->get(),
            'designations' => HrDesignation::with('department:id,code,name')
                ->withCount('employees')
                ->orderBy('title')
                ->get(),
            'locations' => HrLocation::withCount('employees')->orderBy('name')->get(),
            'shifts' => HrShift::withCount('employees')->orderBy('name')->get(),
            'holidays' => HrHoliday::orderByDesc('holiday_date')->get(),
            'leave_types' => HrLeaveType::orderBy('code')->get(),
            'warning_reasons' => HrWarningReason::orderBy('name')->get(),
            'tax_slabs' => HrTaxSlab::orderBy('fiscal_year_label')->orderBy('annual_from_minor')->get(),
            'biometric_devices' => HrBiometricDevice::with('location:id,code,name')->orderBy('name')->get(),
            'hr_configuration' => HrConfiguration::forActiveCompany(),
            'employees_min' => Employee::whereIn('status', ['ACTIVE', 'PROBATION'])
                ->orderBy('name')
                ->get(['id', 'employee_code', 'name', 'designation', 'department_id', 'designation_id', 'location_id']),
        ]);
    }

    public function updateConfiguration(Request $request): JsonResponse
    {
        $data = $request->validate([
            'gratuity_start_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'max_loan_salary_multiplier' => ['required', 'numeric', 'min:0', 'max:36'],
            'max_loan_installments' => ['required', 'integer', 'min:0', 'max:120'],
            'minutes_per_deduction' => ['required', 'integer', 'min:1', 'max:1440'],
            'late_days_per_deduction' => ['required', 'integer', 'min:1', 'max:31'],
            'default_annual_leaves' => ['required', 'integer', 'min:0', 'max:90'],
            'default_sick_leaves' => ['required', 'integer', 'min:0', 'max:90'],
            'default_casual_leaves' => ['required', 'integer', 'min:0', 'max:90'],
            'default_deduction_method' => ['required', 'in:ALL,NO,ONLY,EXCEPT'],
        ]);

        $config = HrConfiguration::forActiveCompany();
        $config->update([
            ...$data,
            'updated_by' => $request->user()?->id,
        ]);

        // Sync default annual / sick / casual quotas to standard leave types
        foreach ([
            'AL' => (int) $data['default_annual_leaves'],
            'SL' => (int) $data['default_sick_leaves'],
            'CL' => (int) $data['default_casual_leaves'],
        ] as $code => $quota) {
            HrLeaveType::where('code', $code)->update(['annual_quota' => $quota]);
        }

        return $this->ok($config->fresh(), 'HR organization policies updated and synced to default leave quotas.');
    }

    // --- Departments ---
    public function storeDepartment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_departments', 'code')],
            'name' => ['required', 'string', 'max:120', TenantRule::unique('hr_departments', 'name')],
            'parent_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'hod_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'cost_center' => ['nullable', 'string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $department = HrDepartment::create([
            ...$data,
            'code' => strtoupper(trim($data['code'])),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($department->load(['hod:id,employee_code,name', 'parent:id,code,name']), 'Department created.', 201);
    }

    public function updateDepartment(Request $request, HrDepartment $department): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_departments', 'code')->ignore($department->id)],
            'name' => ['required', 'string', 'max:120', TenantRule::unique('hr_departments', 'name')->ignore($department->id)],
            'parent_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'hod_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'cost_center' => ['nullable', 'string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (($data['parent_id'] ?? null) === $department->id) {
            return response()->json(['success' => false, 'message' => 'A department cannot be its own parent.'], 422);
        }

        $department->update([
            ...$data,
            'code' => strtoupper(trim($data['code'])),
        ]);

        return $this->ok($department->fresh(['hod:id,employee_code,name', 'parent:id,code,name']), 'Department updated.');
    }

    public function destroyDepartment(HrDepartment $department): JsonResponse
    {
        if ($department->employees()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete department while employees are assigned to it.'], 422);
        }
        $department->delete();

        return $this->ok(null, 'Department deleted.');
    }

    // --- Designations ---
    public function storeDesignation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120', TenantRule::unique('hr_designations', 'title')],
            'grade' => ['nullable', 'string', 'max:30'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $designation = HrDesignation::create([...$data, 'is_active' => $data['is_active'] ?? true]);

        return $this->ok($designation->load('department:id,code,name'), 'Designation created.', 201);
    }

    public function updateDesignation(Request $request, HrDesignation $designation): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120', TenantRule::unique('hr_designations', 'title')->ignore($designation->id)],
            'grade' => ['nullable', 'string', 'max:30'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $designation->update($data);

        return $this->ok($designation->fresh('department:id,code,name'), 'Designation updated.');
    }

    public function destroyDesignation(HrDesignation $designation): JsonResponse
    {
        if ($designation->employees()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete designation assigned to active employees.'], 422);
        }
        $designation->delete();

        return $this->ok(null, 'Designation deleted.');
    }

    // --- Locations ---
    public function storeLocation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_locations', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $location = HrLocation::create([
            ...$data,
            'code' => strtoupper(trim($data['code'])),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($location, 'Location created.', 201);
    }

    public function updateLocation(Request $request, HrLocation $location): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_locations', 'code')->ignore($location->id)],
            'name' => ['required', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $location->update([...$data, 'code' => strtoupper(trim($data['code']))]);

        return $this->ok($location->fresh(), 'Location updated.');
    }

    public function destroyLocation(HrLocation $location): JsonResponse
    {
        if ($location->employees()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete location assigned to employees.'], 422);
        }
        $location->delete();

        return $this->ok(null, 'Location deleted.');
    }

    // --- Shifts ---
    public function storeShift(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_shifts', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'working_minutes' => ['required', 'integer', 'min:60', 'max:1440'],
            'grace_in_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'grace_out_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'lates_per_deduction_day' => ['required', 'integer', 'min:1', 'max:31'],
            'ot_weekday_multiplier' => ['required', 'numeric', 'min:1', 'max:5'],
            'ot_holiday_multiplier' => ['required', 'numeric', 'min:1', 'max:5'],
            'weekly_off_days' => ['nullable', 'array'],
            'weekly_off_days.*' => ['integer', 'min:0', 'max:6'],
            'is_night_shift' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $shift = HrShift::create([
            ...$data,
            'code' => strtoupper(trim($data['code'])),
            'weekly_off_days' => $data['weekly_off_days'] ?? [0],
            'is_night_shift' => $data['is_night_shift'] ?? false,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($shift, 'Shift created.', 201);
    }

    public function updateShift(Request $request, HrShift $shift): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_shifts', 'code')->ignore($shift->id)],
            'name' => ['required', 'string', 'max:120'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'working_minutes' => ['required', 'integer', 'min:60', 'max:1440'],
            'grace_in_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'grace_out_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'lates_per_deduction_day' => ['required', 'integer', 'min:1', 'max:31'],
            'ot_weekday_multiplier' => ['required', 'numeric', 'min:1', 'max:5'],
            'ot_holiday_multiplier' => ['required', 'numeric', 'min:1', 'max:5'],
            'weekly_off_days' => ['nullable', 'array'],
            'weekly_off_days.*' => ['integer', 'min:0', 'max:6'],
            'is_night_shift' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $shift->update([...$data, 'code' => strtoupper(trim($data['code']))]);

        return $this->ok($shift->fresh(), 'Shift updated.');
    }

    public function destroyShift(HrShift $shift): JsonResponse
    {
        if ($shift->employees()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete shift assigned to employees.'], 422);
        }
        $shift->delete();

        return $this->ok(null, 'Shift deleted.');
    }

    // --- Holidays ---
    public function storeHoliday(Request $request): JsonResponse
    {
        $data = $request->validate([
            'holiday_date' => ['required', 'date', TenantRule::unique('hr_holidays', 'holiday_date')],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'in:PUBLIC,COMPANY,OPTIONAL'],
            'is_paid' => ['sometimes', 'boolean'],
        ]);

        $holiday = HrHoliday::create([...$data, 'is_paid' => $data['is_paid'] ?? true]);

        return $this->ok($holiday, 'Holiday added.', 201);
    }

    public function destroyHoliday(HrHoliday $holiday): JsonResponse
    {
        $holiday->delete();

        return $this->ok(null, 'Holiday removed.');
    }

    // --- Leave Types ---
    public function storeLeaveType(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', TenantRule::unique('hr_leave_types', 'code')],
            'name' => ['required', 'string', 'max:80'],
            'annual_quota' => ['required', 'numeric', 'min:0', 'max:365'],
            'is_paid' => ['sometimes', 'boolean'],
            'gender_restriction' => ['nullable', 'in:MALE,FEMALE'],
            'allow_carry_forward' => ['sometimes', 'boolean'],
            'max_carry_forward' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'encashable' => ['sometimes', 'boolean'],
            'requires_document' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $leaveType = HrLeaveType::create([
            ...$data,
            'code' => strtoupper(trim($data['code'])),
            'is_paid' => $data['is_paid'] ?? true,
            'allow_carry_forward' => $data['allow_carry_forward'] ?? false,
            'max_carry_forward' => $data['max_carry_forward'] ?? 0,
            'encashable' => $data['encashable'] ?? false,
            'requires_document' => $data['requires_document'] ?? false,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($leaveType, 'Leave type created.', 201);
    }

    public function updateLeaveType(Request $request, HrLeaveType $leaveType): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', TenantRule::unique('hr_leave_types', 'code')->ignore($leaveType->id)],
            'name' => ['required', 'string', 'max:80'],
            'annual_quota' => ['required', 'numeric', 'min:0', 'max:365'],
            'is_paid' => ['sometimes', 'boolean'],
            'gender_restriction' => ['nullable', 'in:MALE,FEMALE'],
            'allow_carry_forward' => ['sometimes', 'boolean'],
            'max_carry_forward' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'encashable' => ['sometimes', 'boolean'],
            'requires_document' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $leaveType->update([...$data, 'code' => strtoupper(trim($data['code']))]);

        return $this->ok($leaveType->fresh(), 'Leave type updated.');
    }

    public function destroyLeaveType(HrLeaveType $leaveType): JsonResponse
    {
        $leaveType->delete();

        return $this->ok(null, 'Leave type removed.');
    }

    // --- Warning Reasons ---
    public function storeWarningReason(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', TenantRule::unique('hr_warning_reasons', 'name')],
            'severity' => ['required', 'in:MINOR,MODERATE,MAJOR'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $reason = HrWarningReason::create([...$data, 'is_active' => $data['is_active'] ?? true]);

        return $this->ok($reason, 'Warning reason added.', 201);
    }

    public function destroyWarningReason(HrWarningReason $warningReason): JsonResponse
    {
        $warningReason->delete();

        return $this->ok(null, 'Warning reason removed.');
    }

    // --- Progressive Tax Slabs ---
    public function storeTaxSlab(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_year_label' => ['required', 'string', 'max:20'],
            'annual_from' => ['required', 'numeric', 'min:0'],
            'annual_to' => ['nullable', 'numeric', 'gt:annual_from'],
            'fixed_tax' => ['required', 'numeric', 'min:0'],
            'rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $slab = HrTaxSlab::create([
            'fiscal_year_label' => trim($data['fiscal_year_label']),
            'annual_from_minor' => (int) round(((float) $data['annual_from']) * 100),
            'annual_to_minor' => isset($data['annual_to']) && $data['annual_to'] !== null ? (int) round(((float) $data['annual_to']) * 100) : null,
            'fixed_tax_minor' => (int) round(((float) $data['fixed_tax']) * 100),
            'rate_percent' => $data['rate_percent'],
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($slab, 'Income tax slab added.', 201);
    }

    public function destroyTaxSlab(HrTaxSlab $taxSlab): JsonResponse
    {
        $taxSlab->delete();

        return $this->ok(null, 'Income tax slab removed.');
    }

    // --- Biometric Devices (ZKTeco BioTime) ---
    public function storeBiometricDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'protocol' => ['required', 'in:ZKTECO_BIOTIME,GENERIC_REST'],
            'base_url' => ['required', 'url', 'max:255', $this->safeBiometricUrlRule()],
            'username' => ['nullable', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'max:200'],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $device = HrBiometricDevice::create([
            'name' => $data['name'],
            'protocol' => $data['protocol'],
            'base_url' => rtrim($data['base_url'], '/'),
            'username' => $data['username'] ?? null,
            'password_encrypted' => ! empty($data['password']) ? $data['password'] : null,
            'location_id' => $data['location_id'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($device->load('location:id,code,name'), 'Biometric device saved.', 201);
    }

    public function updateBiometricDevice(Request $request, HrBiometricDevice $device): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'protocol' => ['required', 'in:ZKTECO_BIOTIME,GENERIC_REST'],
            'base_url' => ['required', 'url', 'max:255', $this->safeBiometricUrlRule()],
            'username' => ['nullable', 'string', 'max:120'],
            'password' => ['nullable', 'string', 'max:200'],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $payload = [
            'name' => $data['name'],
            'protocol' => $data['protocol'],
            'base_url' => rtrim($data['base_url'], '/'),
            'username' => $data['username'] ?? null,
            'location_id' => $data['location_id'] ?? null,
            'is_active' => $data['is_active'] ?? $device->is_active,
        ];
        if (! empty($data['password'])) {
            $payload['password_encrypted'] = $data['password'];
            $payload['api_token_encrypted'] = null;
        }

        $device->update($payload);

        return $this->ok($device->fresh('location:id,code,name'), 'Biometric device updated.');
    }

    private function safeBiometricUrlRule(): \Closure
    {
        return function (string $attr, $value, \Closure $fail): void {
            $parsed = parse_url((string) $value);
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            $host = strtolower((string) ($parsed['host'] ?? ''));

            if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
                $fail('Biometric device URL must use http or https with a valid host.');

                return;
            }
            if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0', '169.254.169.254', 'metadata.google.internal'], true)) {
                $fail('Loopback and cloud metadata endpoints are not allowed for biometric devices.');

                return;
            }
            $allowLan = filter_var(env('BIOTIME_ALLOW_LAN', true), FILTER_VALIDATE_BOOL);
            $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) {
                    $fail('Reserved/link-local IP addresses are not permitted.');

                    return;
                }
                if (! $allowLan && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
                    $fail('Private LAN IP addresses require BIOTIME_ALLOW_LAN=true in server configuration.');

                    return;
                }
            }
        };
    }

    public function destroyBiometricDevice(HrBiometricDevice $device): JsonResponse
    {
        $device->delete();

        return $this->ok(null, 'Biometric device removed.');
    }

    private function ensureSeeded(): void
    {
        if (HrDepartment::doesntExist()) {
            HrFoundationSeeder::seedForActiveCompany();
        }
    }

    private function ok($data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
