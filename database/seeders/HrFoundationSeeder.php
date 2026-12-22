<?php

namespace Database\Seeders;

use App\Domain\Hr\Services\{AttendanceEngineService, FinalSettlementService, FuelManagementService, LeaveEngineService};
use App\Models\{
    Employee,
    HrAttendanceRecord,
    HrDepartment,
    HrDesignation,
    HrEmployeeExperience,
    HrEmployeeQualification,
    HrEmployeeStatusLog,
    HrEmployeeWarning,
    HrEvaluationTemplate,
    HrFinalSettlement,
    HrFuelAllowance,
    HrFuelBill,
    HrFuelRate,
    HrHoliday,
    HrLeaveBalance,
    HrLeaveRequest,
    HrLeaveType,
    HrLocation,
    HrPayrollAdjustment,
    HrPerformanceEvaluation,
    HrRoster,
    HrRosterEnrollment,
    HrSalaryRevision,
    HrShift,
    HrTaxSlab,
    HrTimeAdjustment,
    HrWarningReason,
    User
};
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class HrFoundationSeeder extends Seeder
{
    public function run(): void
    {
        self::seedForActiveCompany();
    }

    public static function seedForActiveCompany(): void
    {
        $departments = [];
        foreach ([
            ['code' => 'HR', 'name' => 'Human Resources', 'cost_center' => 'CC-HR'],
            ['code' => 'FIN', 'name' => 'Finance & Accounts', 'cost_center' => 'CC-FIN'],
            ['code' => 'OPS', 'name' => 'Operations & Warehouse', 'cost_center' => 'CC-OPS'],
            ['code' => 'SALES', 'name' => 'Sales & Marketing', 'cost_center' => 'CC-SALES'],
            ['code' => 'IT', 'name' => 'Information Technology', 'cost_center' => 'CC-IT'],
            ['code' => 'ADMIN', 'name' => 'Administration', 'cost_center' => 'CC-ADMIN'],
        ] as $row) {
            $departments[$row['code']] = HrDepartment::firstOrCreate(
                ['code' => $row['code']],
                ['name' => $row['name'], 'cost_center' => $row['cost_center'], 'is_active' => true]
            );
        }

        foreach ([
            ['title' => 'Managing Director', 'grade' => 'G-10', 'dept' => 'ADMIN'],
            ['title' => 'HR Manager', 'grade' => 'G-08', 'dept' => 'HR'],
            ['title' => 'HR Executive', 'grade' => 'G-05', 'dept' => 'HR'],
            ['title' => 'Finance Manager', 'grade' => 'G-08', 'dept' => 'FIN'],
            ['title' => 'Senior Accountant', 'grade' => 'G-06', 'dept' => 'FIN'],
            ['title' => 'Sales Executive', 'grade' => 'G-05', 'dept' => 'SALES'],
            ['title' => 'Software Engineer', 'grade' => 'G-06', 'dept' => 'IT'],
            ['title' => 'Warehouse Supervisor', 'grade' => 'G-05', 'dept' => 'OPS'],
            ['title' => 'Management Intern', 'grade' => 'G-01', 'dept' => 'OPS'],
        ] as $row) {
            HrDesignation::firstOrCreate(
                ['title' => $row['title']],
                [
                    'grade' => $row['grade'],
                    'department_id' => $departments[$row['dept']]->id ?? null,
                    'is_active' => true,
                ]
            );
        }

        foreach ([
            ['code' => 'HQ', 'name' => 'Head Office', 'city' => 'Lahore', 'address' => 'Main Boulevard, Gulberg III, Lahore'],
            ['code' => 'WH', 'name' => 'Central Warehouse', 'city' => 'Lahore', 'address' => 'Sundar Industrial Estate, Lahore'],
        ] as $row) {
            HrLocation::firstOrCreate(
                ['code' => $row['code']],
                ['name' => $row['name'], 'city' => $row['city'], 'address' => $row['address'], 'is_active' => true]
            );
        }

        foreach ([
            [
                'code' => 'GEN',
                'name' => 'General Day Shift',
                'start_time' => '09:00',
                'end_time' => '18:00',
                'working_minutes' => 540,
                'grace_in_minutes' => 15,
                'grace_out_minutes' => 10,
                'lates_per_deduction_day' => 3,
                'ot_weekday_multiplier' => 1.50,
                'ot_holiday_multiplier' => 2.00,
                'weekly_off_days' => [0], // Sunday
                'is_night_shift' => false,
            ],
            [
                'code' => 'WH-DAY',
                'name' => 'Warehouse Morning Shift',
                'start_time' => '08:00',
                'end_time' => '17:00',
                'working_minutes' => 540,
                'grace_in_minutes' => 10,
                'grace_out_minutes' => 10,
                'lates_per_deduction_day' => 3,
                'ot_weekday_multiplier' => 1.50,
                'ot_holiday_multiplier' => 2.00,
                'weekly_off_days' => [0],
                'is_night_shift' => false,
            ],
        ] as $row) {
            HrShift::firstOrCreate(
                ['code' => $row['code']],
                [...$row, 'is_active' => true]
            );
        }

        foreach ([
            ['code' => 'AL', 'name' => 'Annual Leave', 'annual_quota' => 14, 'is_paid' => true, 'gender_restriction' => null, 'allow_carry_forward' => true, 'max_carry_forward' => 7, 'encashable' => true, 'requires_document' => false],
            ['code' => 'CL', 'name' => 'Casual Leave', 'annual_quota' => 10, 'is_paid' => true, 'gender_restriction' => null, 'allow_carry_forward' => false, 'max_carry_forward' => 0, 'encashable' => false, 'requires_document' => false],
            ['code' => 'SL', 'name' => 'Sick Leave', 'annual_quota' => 8, 'is_paid' => true, 'gender_restriction' => null, 'allow_carry_forward' => false, 'max_carry_forward' => 0, 'encashable' => false, 'requires_document' => true],
            ['code' => 'ML', 'name' => 'Maternity Leave', 'annual_quota' => 90, 'is_paid' => true, 'gender_restriction' => 'FEMALE', 'allow_carry_forward' => false, 'max_carry_forward' => 0, 'encashable' => false, 'requires_document' => true],
            ['code' => 'PL', 'name' => 'Paternity Leave', 'annual_quota' => 5, 'is_paid' => true, 'gender_restriction' => 'MALE', 'allow_carry_forward' => false, 'max_carry_forward' => 0, 'encashable' => false, 'requires_document' => false],
            ['code' => 'CPL', 'name' => 'Compensatory Leave', 'annual_quota' => 0, 'is_paid' => true, 'gender_restriction' => null, 'allow_carry_forward' => false, 'max_carry_forward' => 0, 'encashable' => false, 'requires_document' => false],
            ['code' => 'LWP', 'name' => 'Leave Without Pay', 'annual_quota' => 0, 'is_paid' => false, 'gender_restriction' => null, 'allow_carry_forward' => false, 'max_carry_forward' => 0, 'encashable' => false, 'requires_document' => false],
        ] as $row) {
            HrLeaveType::firstOrCreate(
                ['code' => $row['code']],
                [...$row, 'is_active' => true]
            );
        }

        foreach ([
            ['name' => 'Habitual Late Arrival / Absenteeism', 'severity' => 'MINOR'],
            ['name' => 'Company Policy Violation', 'severity' => 'MODERATE'],
            ['name' => 'Consistent Underperformance', 'severity' => 'MODERATE'],
            ['name' => 'Workplace Misconduct', 'severity' => 'MAJOR'],
            ['name' => 'Insubordination / Refusal of Duty', 'severity' => 'MAJOR'],
        ] as $row) {
            HrWarningReason::firstOrCreate(
                ['name' => $row['name']],
                ['severity' => $row['severity'], 'is_active' => true]
            );
        }

        // Default Weighted KPI Evaluation Templates (sum to 100%)
        foreach ([
            [
                'code' => 'TPL-GEN',
                'name' => 'General Staff Competency & KPI Scorecard',
                'description' => 'Standard 100%-weighted competency & delivery scorecard for operational, finance, and technical staff',
                'criteria_json' => [
                    ['key' => 'kpi_1', 'category' => 'Delivery', 'title' => 'KPI Target Achievement & Timely Output', 'description' => 'Delivers assigned targets on schedule', 'weight' => 30, 'max_score' => 5],
                    ['key' => 'kpi_2', 'category' => 'Quality', 'title' => 'Accuracy, Quality & Process Compliance', 'description' => 'Error-free execution and SOP adherence', 'weight' => 25, 'max_score' => 5],
                    ['key' => 'kpi_3', 'category' => 'Competency', 'title' => 'Domain Knowledge & Problem Solving', 'description' => 'Initiative and independent resolution', 'weight' => 25, 'max_score' => 5],
                    ['key' => 'kpi_4', 'category' => 'Culture', 'title' => 'Punctuality, Teamwork & Conduct', 'description' => 'Attendance discipline and collaboration', 'weight' => 20, 'max_score' => 5],
                ],
            ],
            [
                'code' => 'TPL-MGR',
                'name' => 'Leadership & Department Head Appraisal',
                'description' => 'Executive KPI & people-leadership scorecard for HODs and Managers',
                'criteria_json' => [
                    ['key' => 'kpi_1', 'category' => 'Strategy', 'title' => 'Departmental KPI & Budget Execution', 'description' => 'Financial & operational goal delivery', 'weight' => 35, 'max_score' => 5],
                    ['key' => 'kpi_2', 'category' => 'Leadership', 'title' => 'Team Coaching, Retention & Delegation', 'description' => 'Develops high-performing direct reports', 'weight' => 25, 'max_score' => 5],
                    ['key' => 'kpi_3', 'category' => 'Governance', 'title' => 'Audit Readiness, Risk & Policy Control', 'description' => 'Zero audit findings and strict compliance', 'weight' => 20, 'max_score' => 5],
                    ['key' => 'kpi_4', 'category' => 'Collaboration', 'title' => 'Cross-Department Alignment & Ownership', 'description' => 'Executive communication and stakeholder trust', 'weight' => 20, 'max_score' => 5],
                ],
            ],
        ] as $tplRow) {
            HrEvaluationTemplate::firstOrCreate(
                ['code' => $tplRow['code']],
                [
                    'name' => $tplRow['name'],
                    'description' => $tplRow['description'],
                    'criteria_json' => $tplRow['criteria_json'],
                    'is_active' => true,
                ]
            );
        }

        // Progressive Salaried Income Tax Slabs (FBR FY 2026-2027, values in minor units = PKR * 100)
        if (! HrTaxSlab::where('fiscal_year_label', '2026-2027')->exists()) {
            foreach ([
                ['annual_from_minor' => 0, 'annual_to_minor' => 600_000_00, 'fixed_tax_minor' => 0, 'rate_percent' => 0.00],
                ['annual_from_minor' => 600_000_01, 'annual_to_minor' => 1_200_000_00, 'fixed_tax_minor' => 0, 'rate_percent' => 5.00],
                ['annual_from_minor' => 1_200_000_01, 'annual_to_minor' => 2_200_000_00, 'fixed_tax_minor' => 30_000_00, 'rate_percent' => 15.00],
                ['annual_from_minor' => 2_200_000_01, 'annual_to_minor' => 3_200_000_00, 'fixed_tax_minor' => 180_000_00, 'rate_percent' => 25.00],
                ['annual_from_minor' => 3_200_000_01, 'annual_to_minor' => 4_100_000_00, 'fixed_tax_minor' => 430_000_00, 'rate_percent' => 30.00],
                ['annual_from_minor' => 4_100_000_01, 'annual_to_minor' => null, 'fixed_tax_minor' => 700_000_00, 'rate_percent' => 35.00],
            ] as $slab) {
                HrTaxSlab::create([
                    'fiscal_year_label' => '2026-2027',
                    ...$slab,
                    'is_active' => true,
                ]);
            }
        }

        // Default Market Fuel Rates (Petrol / Diesel / HOBC)
        HrFuelRate::currentForActiveCompany();

        $year = (int) now()->format('Y');
        foreach ([
            ["{$year}-02-05", 'Kashmir Solidarity Day', 'PUBLIC'],
            ["{$year}-03-23", 'Pakistan Day', 'PUBLIC'],
            ["{$year}-05-01", 'Labour Day', 'PUBLIC'],
            ["{$year}-08-14", 'Independence Day', 'PUBLIC'],
            ["{$year}-11-09", 'Iqbal Day', 'PUBLIC'],
            ["{$year}-12-25", 'Quaid-e-Azam Day', 'PUBLIC'],
        ] as [$date, $name, $type]) {
            if (! HrHoliday::whereDate('holiday_date', $date)->exists()) {
                HrHoliday::create([
                    'holiday_date' => $date,
                    'name' => $name,
                    'type' => $type,
                    'is_paid' => true,
                ]);
            }
        }
    }

    public static function seedDemoEmployees(?User $actor = null): void
    {
        self::seedForActiveCompany();

        $departments = HrDepartment::all()->keyBy('code');
        $designations = HrDesignation::all()->keyBy('title');
        $locations = HrLocation::all()->keyBy('code');
        $shifts = HrShift::all()->keyBy('code');

        $rows = [
            [
                'employee_code' => 'EMP-001',
                'name' => 'Kamran Siddiqui',
                'father_or_spouse_name' => 'Abdul Majeed Siddiqui',
                'cnic' => '35202-4411223-1',
                'cnic_expiry_date' => now()->addYears(3)->toDateString(),
                'date_of_birth' => '1984-05-14',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'O+',
                'email' => 'kamran.siddiqui@company.test',
                'phone' => '0300-8411001',
                'emergency_contact_name' => 'Nadia Kamran',
                'emergency_contact_phone' => '0300-8411002',
                'address' => '45-B Model Town, Lahore',
                'dept' => 'FIN',
                'desig' => 'Finance Manager',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1001',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(4)->toDateString(),
                'confirmation_date' => now()->subYears(4)->addMonths(3)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 240_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Kamran Siddiqui',
                'bank_account_number' => '02140104829101',
                'iban' => 'PK36MEZN0002140104829101',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'is_hod' => true,
                'qualifications' => [['degree' => 'MBA Finance', 'institution' => 'LUMS', 'major' => 'Corporate Finance', 'passing_year' => 2009, 'grade_or_cgpa' => '3.7']],
                'experiences' => [['organization' => 'Crescent Textiles Ltd', 'job_title' => 'Assistant Finance Manager', 'from_date' => '2014-01-01', 'to_date' => '2022-03-31', 'reason_for_leaving' => 'Career progression']],
            ],
            [
                'employee_code' => 'EMP-002',
                'name' => 'Ayesha Mahmood',
                'father_or_spouse_name' => 'Tariq Mahmood',
                'cnic' => '35201-7788991-2',
                'cnic_expiry_date' => now()->addDays(22)->toDateString(), // Expiring soon alert!
                'date_of_birth' => '1989-11-22',
                'gender' => 'FEMALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'A+',
                'email' => 'ayesha.mahmood@company.test',
                'phone' => '0321-4455102',
                'emergency_contact_name' => 'Bilal Tariq',
                'emergency_contact_phone' => '0321-4455199',
                'address' => '128-C DHA Phase 3, Lahore',
                'dept' => 'HR',
                'desig' => 'HR Manager',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1002',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(3)->toDateString(),
                'confirmation_date' => now()->subYears(3)->addMonths(3)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 195_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'HBL',
                'bank_account_title' => 'Ayesha Mahmood',
                'bank_account_number' => '14227900512103',
                'iban' => 'PK19HABB0014227900512103',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'is_hod' => true,
                'qualifications' => [['degree' => 'MS Human Resource Management', 'institution' => 'University of the Punjab', 'major' => 'HRM', 'passing_year' => 2013, 'grade_or_cgpa' => '3.8']],
                'experiences' => [['organization' => 'Packages Group', 'job_title' => 'HR Business Partner', 'from_date' => '2016-06-01', 'to_date' => '2023-02-28', 'reason_for_leaving' => 'Leadership role']],
            ],
            [
                'employee_code' => 'EMP-003',
                'name' => 'Zainab Farooq',
                'father_or_spouse_name' => 'Farooq Ahmed',
                'cnic' => '35202-3319874-6',
                'cnic_expiry_date' => now()->addYears(5)->toDateString(),
                'date_of_birth' => '1994-03-08',
                'gender' => 'FEMALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'B+',
                'email' => 'zainab.farooq@company.test',
                'phone' => '0333-4209113',
                'emergency_contact_name' => 'Farooq Ahmed',
                'emergency_contact_phone' => '0300-4209100',
                'address' => '74 Johar Town, Lahore',
                'dept' => 'IT',
                'desig' => 'Software Engineer',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1003',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(2)->toDateString(),
                'confirmation_date' => now()->subYears(2)->addMonths(3)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 175_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Bank Alfalah',
                'bank_account_title' => 'Zainab Farooq',
                'bank_account_number' => '00581007721901',
                'iban' => 'PK74ALFH0058001007721901',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'is_hod' => true,
                'qualifications' => [['degree' => 'BS Computer Science', 'institution' => 'FAST-NUCES', 'major' => 'Software Engineering', 'passing_year' => 2018, 'grade_or_cgpa' => '3.55']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-004',
                'name' => 'Bilal Hassan',
                'father_or_spouse_name' => 'Ghulam Hassan',
                'cnic' => '35202-6620194-3',
                'cnic_expiry_date' => now()->addYears(2)->toDateString(),
                'date_of_birth' => '1992-07-19',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'AB+',
                'email' => 'bilal.hassan@company.test',
                'phone' => '0301-7812344',
                'emergency_contact_name' => 'Sana Bilal',
                'emergency_contact_phone' => '0301-7812345',
                'address' => '19-A Wapda Town, Lahore',
                'dept' => 'OPS',
                'desig' => 'Warehouse Supervisor',
                'loc' => 'WH',
                'shift' => 'WH-DAY',
                'biometric_code' => '1004',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(18)->toDateString(),
                'confirmation_date' => now()->subMonths(15)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 95_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'UBL',
                'bank_account_title' => 'Bilal Hassan',
                'bank_account_number' => '1209223401189',
                'iban' => 'PK51UNIL0109000223401189',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'is_hod' => true,
                'qualifications' => [['degree' => 'BBA Supply Chain', 'institution' => 'UCP', 'major' => 'Logistics', 'passing_year' => 2016, 'grade_or_cgpa' => '3.2']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-005',
                'name' => 'Hassan Raza',
                'father_or_spouse_name' => 'Muhammad Rafique',
                'cnic' => '35202-8891234-5',
                'cnic_expiry_date' => now()->addYears(4)->toDateString(),
                'date_of_birth' => '1996-09-02',
                'gender' => 'MALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'O-',
                'email' => 'hassan.raza@company.test',
                'phone' => '0315-9087123',
                'emergency_contact_name' => 'Muhammad Rafique',
                'emergency_contact_phone' => '0300-9087100',
                'address' => 'House 11, Bahria Town, Lahore',
                'dept' => 'SALES',
                'desig' => 'Sales Executive',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1005',
                'employment_type' => 'PROBATION',
                'joining_date' => now()->subDays(76)->toDateString(),
                'probation_end_date' => now()->addDays(14)->toDateString(), // Probation confirmation alert!
                'status' => 'PROBATION',
                'base_salary_minor' => 85_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Hassan Raza',
                'bank_account_number' => '02180109822104',
                'iban' => 'PK14MEZN0002180109822104',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'is_hod' => false,
                'manager_code' => 'EMP-001',
                'qualifications' => [['degree' => 'B.Com (Hons)', 'institution' => 'Hailey College of Commerce', 'major' => 'Marketing', 'passing_year' => 2020, 'grade_or_cgpa' => '3.4']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-006',
                'name' => 'Usman Ghani',
                'father_or_spouse_name' => 'Abdul Ghani',
                'cnic' => '35202-1190445-7',
                'cnic_expiry_date' => now()->addYears(6)->toDateString(),
                'date_of_birth' => '1997-01-25',
                'gender' => 'MALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'A-',
                'email' => 'usman.ghani@company.test',
                'phone' => '0345-6671234',
                'emergency_contact_name' => 'Abdul Ghani',
                'emergency_contact_phone' => '0345-6671200',
                'address' => '22-D Iqbal Town, Lahore',
                'dept' => 'FIN',
                'desig' => 'Senior Accountant',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1006',
                'employment_type' => 'CONTRACT',
                'joining_date' => now()->subMonths(11)->toDateString(),
                'contract_end_date' => now()->addDays(24)->toDateString(), // Contract renewal alert!
                'status' => 'ACTIVE',
                'base_salary_minor' => 130_000_00,
                'payment_mode' => 'CASH',
                'eobi_enabled' => false,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'is_hod' => false,
                'manager_code' => 'EMP-001',
                'qualifications' => [['degree' => 'ACCA Affiliate', 'institution' => 'SKANS School of Accountancy', 'major' => 'Accounting & Audit', 'passing_year' => 2021, 'grade_or_cgpa' => 'Pass']],
                'experiences' => [],
            ],
        ];

        $created = [];
        foreach ($rows as $row) {
            $dept = $departments[$row['dept']] ?? null;
            $desig = $designations[$row['desig']] ?? null;
            $loc = $locations[$row['loc']] ?? null;
            $shift = $shifts[$row['shift']] ?? null;

            $employee = Employee::firstOrCreate(
                ['employee_code' => $row['employee_code']],
                [
                    'name' => $row['name'],
                    'father_or_spouse_name' => $row['father_or_spouse_name'],
                    'cnic' => $row['cnic'],
                    'cnic_expiry_date' => $row['cnic_expiry_date'],
                    'date_of_birth' => $row['date_of_birth'],
                    'gender' => $row['gender'],
                    'marital_status' => $row['marital_status'],
                    'blood_group' => $row['blood_group'],
                    'email' => $row['email'],
                    'phone' => $row['phone'],
                    'emergency_contact_name' => $row['emergency_contact_name'],
                    'emergency_contact_phone' => $row['emergency_contact_phone'],
                    'address' => $row['address'],
                    'designation' => $desig?->title ?? $row['desig'],
                    'department_id' => $dept?->id,
                    'designation_id' => $desig?->id,
                    'location_id' => $loc?->id,
                    'shift_id' => $shift?->id,
                    'biometric_code' => $row['biometric_code'],
                    'employment_type' => $row['employment_type'],
                    'joining_date' => $row['joining_date'],
                    'probation_end_date' => $row['probation_end_date'] ?? null,
                    'confirmation_date' => $row['confirmation_date'] ?? null,
                    'contract_end_date' => $row['contract_end_date'] ?? null,
                    'status' => $row['status'],
                    'status_changed_at' => $row['joining_date'],
                    'base_salary_minor' => $row['base_salary_minor'],
                    'stipend_minor' => 0,
                    'payment_mode' => $row['payment_mode'],
                    'bank_name' => $row['bank_name'] ?? null,
                    'bank_account_title' => $row['bank_account_title'] ?? null,
                    'bank_account_number' => $row['bank_account_number'] ?? null,
                    'iban' => $row['iban'] ?? null,
                    'eobi_enabled' => $row['eobi_enabled'],
                    'pf_enabled' => $row['pf_enabled'],
                    'pf_employee_percent' => $row['pf_employee_percent'],
                    'pf_employer_percent' => $row['pf_employer_percent'],
                    'is_active' => in_array($row['status'], ['ACTIVE', 'PROBATION'], true),
                ]
            );

            $created[$row['employee_code']] = $employee;

            if (! empty($row['is_hod']) && $dept && ! $dept->hod_employee_id) {
                $dept->update(['hod_employee_id' => $employee->id]);
            }

            if ($employee->wasRecentlyCreated) {
                HrEmployeeStatusLog::create([
                    'employee_id' => $employee->id,
                    'from_status' => null,
                    'to_status' => $employee->status,
                    'effective_date' => $row['joining_date'],
                    'reason' => 'Initial employee onboarding',
                    'changed_by' => $actor?->id,
                ]);

                foreach ($row['qualifications'] ?? [] as $q) {
                    HrEmployeeQualification::create(['employee_id' => $employee->id, ...$q]);
                }

                foreach ($row['experiences'] ?? [] as $e) {
                    HrEmployeeExperience::create(['employee_id' => $employee->id, ...$e]);
                }
            }
        }

        // Link reporting managers in second pass
        foreach ($rows as $row) {
            if (! empty($row['manager_code']) && isset($created[$row['employee_code']], $created[$row['manager_code']])) {
                $emp = $created[$row['employee_code']];
                if (! $emp->reporting_manager_id) {
                    $emp->update(['reporting_manager_id' => $created[$row['manager_code']]->id]);
                }
            }
        }

        // Seed default weekly rosters, enrollments & recent attendance records
        self::seedDemoRostersAndAttendance($created, $actor);
    }

    public static function seedDemoRostersAndAttendance(array $employeesByCode, ?User $actor = null): void
    {
        $genShift = HrShift::where('code', 'GEN')->first();
        $whShift = HrShift::where('code', 'WH-DAY')->first();

        $officeRoster = HrRoster::firstOrCreate(
            ['code' => 'RST-OFFICE'],
            [
                'name' => 'Head Office Standard (Mon–Fri)',
                'default_shift_id' => $genShift?->id,
                'weekly_schedule' => [
                    'mon' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                    'tue' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                    'wed' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                    'thu' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                    'fri' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                    'sat' => ['off' => true, 'start' => null, 'end' => null],
                    'sun' => ['off' => true, 'start' => null, 'end' => null],
                ],
                'grace_in_minutes' => 15,
                'grace_out_minutes' => 10,
                'description' => 'Standard 5-day corporate office roster',
                'is_active' => true,
            ]
        );

        $opsRoster = HrRoster::firstOrCreate(
            ['code' => 'RST-OPS'],
            [
                'name' => 'Operations & Warehouse (Mon–Sat)',
                'default_shift_id' => $whShift?->id ?? $genShift?->id,
                'weekly_schedule' => [
                    'mon' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                    'tue' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                    'wed' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                    'thu' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                    'fri' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                    'sat' => ['off' => false, 'start' => '08:00', 'end' => '14:00'],
                    'sun' => ['off' => true, 'start' => null, 'end' => null],
                ],
                'grace_in_minutes' => 10,
                'grace_out_minutes' => 10,
                'description' => '6-day warehouse & field operations roster',
                'is_active' => true,
            ]
        );

        // Enroll 5 of 6 demo employees so 1 remains in "Pending Roster Enrollment" for testing!
        foreach (['EMP-001', 'EMP-002', 'EMP-003', 'EMP-005'] as $code) {
            if (isset($employeesByCode[$code]) && ! HrRosterEnrollment::where('employee_id', $employeesByCode[$code]->id)->where('is_active', true)->exists()) {
                HrRosterEnrollment::create([
                    'roster_id' => $officeRoster->id,
                    'employee_id' => $employeesByCode[$code]->id,
                    'effective_from' => now()->startOfMonth()->toDateString(),
                    'is_active' => true,
                    'assigned_by' => $actor?->id,
                ]);
            }
        }
        if (isset($employeesByCode['EMP-004']) && ! HrRosterEnrollment::where('employee_id', $employeesByCode['EMP-004']->id)->where('is_active', true)->exists()) {
            HrRosterEnrollment::create([
                'roster_id' => $opsRoster->id,
                'employee_id' => $employeesByCode['EMP-004']->id,
                'effective_from' => now()->startOfMonth()->toDateString(),
                'is_active' => true,
                'assigned_by' => $actor?->id,
            ]);
        }

        // Seed realistic recurring Pay Components (Allowances, Fuel, Welfare, Bonus)
        if (! HrPayrollAdjustment::exists()) {
            // Default Market Fuel Rates (Petrol / Diesel / HOBC)
        HrFuelRate::currentForActiveCompany();

        $year = (int) now()->format('Y');
            $month = (int) now()->format('n');
            $adjRows = [
                ['EMP-001', 'FUEL', 'EARNING', 'Executive Fuel Allowance', 25_000_00, true, false],
                ['EMP-001', 'ALLOWANCE', 'EARNING', 'House Rent Allowance', 20_000_00, true, true],
                ['EMP-002', 'FUEL', 'EARNING', 'Manager Fuel Allowance', 18_000_00, true, false],
                ['EMP-002', 'WELFARE', 'EARNING', 'Medical & Welfare Allowance', 10_000_00, true, false],
                ['EMP-003', 'ALLOWANCE', 'EARNING', 'Tech & Internet Allowance', 12_000_00, true, true],
                ['EMP-004', 'FUEL', 'EARNING', 'Operations Conveyance Fuel', 10_000_00, true, false],
                ['EMP-005', 'BONUS', 'EARNING', 'Sales Target Achievement Bonus', 15_000_00, false, true],
            ];
            foreach ($adjRows as [$code, $cat, $dir, $title, $amountMinor, $recurring, $taxable]) {
                if (! isset($employeesByCode[$code])) {
                    continue;
                }
                HrPayrollAdjustment::create([
                    'employee_id' => $employeesByCode[$code]->id,
                    'period_year' => $year,
                    'period_month' => $month,
                    'category' => $cat,
                    'direction' => $dir,
                    'title' => $title,
                    'amount_minor' => $amountMinor,
                    'is_recurring' => $recurring,
                    'is_taxable' => $taxable,
                    'status' => 'APPROVED',
                    'created_by' => $actor?->id,
                    'approved_by' => $actor?->id,
                ]);
            }
        }

        // Seed sample salary revision & increment history
        if (! HrSalaryRevision::exists()) {
            $revYear = (int) now()->format('Y');
            $sampleRevs = [
                ['EMP-001', 'ANNUAL_INCREMENT', 'PERCENTAGE', 250_000_00, 280_000_00, 12.00, now()->subMonths(4)->startOfMonth()->toDateString(), 'APPLIED', 'Annual FY performance increment'],
                ['EMP-002', 'PROMOTION', 'FIXED_AMOUNT', 185_000_00, 210_000_00, 13.51, now()->subMonths(3)->startOfMonth()->toDateString(), 'APPLIED', 'Promoted to HR Manager'],
                ['EMP-003', 'MERIT', 'PERCENTAGE', 195_000_00, 214_500_00, 10.00, now()->addMonth()->startOfMonth()->toDateString(), 'PENDING', 'Recommended merit increment awaiting approval'],
            ];
            $seq = 1;
            foreach ($sampleRevs as [$code, $type, $mode, $prevMinor, $newMinor, $pct, $effDate, $status, $remarks]) {
                if (! isset($employeesByCode[$code])) {
                    continue;
                }
                $emp = $employeesByCode[$code];
                $incMinor = $newMinor - $prevMinor;
                HrSalaryRevision::create([
                    'employee_id' => $emp->id,
                    'revision_number' => sprintf('INC-%d-%04d', $revYear, $seq++),
                    'revision_type' => $type,
                    'change_mode' => $mode,
                    'previous_base_minor' => $prevMinor,
                    'new_base_minor' => $newMinor,
                    'increment_minor' => $incMinor,
                    'increment_percent' => $pct,
                    'previous_stipend_minor' => 0,
                    'new_stipend_minor' => 0,
                    'per_day_minor' => (int) round($newMinor / 30),
                    'per_hour_minor' => (int) round($newMinor / 240),
                    'effective_date' => $effDate,
                    'status' => $status,
                    'remarks' => $remarks,
                    'created_by' => $actor?->id,
                    'approved_by' => $status === 'APPLIED' ? $actor?->id : null,
                    'approved_at' => $status === 'APPLIED' ? now() : null,
                    'applied_at' => $status === 'APPLIED' ? now() : null,
                ]);
                if ($status === 'APPLIED') {
                    $emp->update([
                        'last_salary_revised_at' => $effDate,
                        'last_increment_minor' => $incMinor,
                    ]);
                }
            }
        }

        // Seed annual leave balances & 2 sample leave applications for demo testing
        $leaveYear = (int) now()->format('Y');
        if (! HrLeaveBalance::where('year', $leaveYear)->exists()) {
            app(LeaveEngineService::class)->allocateAnnualBalances($leaveYear);
        }
        if (! HrLeaveRequest::exists() && isset($employeesByCode['EMP-003'], $employeesByCode['EMP-005'])) {
            $leaveEngine = app(LeaveEngineService::class);
            $al = HrLeaveType::where('code', 'AL')->first();
            $cl = HrLeaveType::where('code', 'CL')->first();
            $nextMonday = now()->next(Carbon::MONDAY);
            if ($al) {
                $leaveEngine->applyLeave($employeesByCode['EMP-003'], $al, [
                    'from_date' => $nextMonday->toDateString(),
                    'to_date' => $nextMonday->copy()->addDay()->toDateString(),
                    'reason' => 'Family travel to Islamabad',
                ], $actor?->id ?? 1);
            }
            if ($cl) {
                $req2 = $leaveEngine->applyLeave($employeesByCode['EMP-005'], $cl, [
                    'from_date' => $nextMonday->copy()->addDays(2)->toDateString(),
                    'to_date' => $nextMonday->copy()->addDays(2)->toDateString(),
                    'reason' => 'Personal bank and documentation work',
                ], $actor?->id ?? 1);
                $leaveEngine->decide($req2, 'HOD', 'APPROVED', 'Approved by department head', $actor?->id ?? 1);
            }
        }

        // Seed sample Disciplinary Warning & Performance Appraisal Scorecards
        if (! HrEmployeeWarning::exists() && isset($employeesByCode['EMP-005'])) {
            $lateReason = HrWarningReason::where('severity', 'MINOR')->first();
            $wYear = (int) now()->format('Y');
            HrEmployeeWarning::create([
                'employee_id' => $employeesByCode['EMP-005']->id,
                'warning_reason_id' => $lateReason?->id,
                'warning_number' => sprintf('WRN-%d-0001', $wYear),
                'warning_level' => 'FIRST',
                'severity' => 'MINOR',
                'subject' => 'Repeated Late Check-Ins Beyond Shift Grace Period',
                'incident_date' => now()->subDays(5)->toDateString(),
                'issue_date' => now()->subDays(4)->toDateString(),
                'description' => 'Biometric attendance logs indicate 4 late arrivals after 09:30 AM within the current month without prior intimation.',
                'corrective_action' => 'Adhere strictly to the 09:00 AM shift start time or submit client-visit time adjustments in advance.',
                'fine_minor' => 0,
                'status' => 'ISSUED',
                'issued_by' => $actor?->id,
            ]);
        }

        if (! HrPerformanceEvaluation::exists() && isset($employeesByCode['EMP-001'], $employeesByCode['EMP-003'])) {
            $genTpl = HrEvaluationTemplate::where('code', 'TPL-GEN')->first();
            $mgrTpl = HrEvaluationTemplate::where('code', 'TPL-MGR')->first();
            $eYear = (int) now()->format('Y');

            HrPerformanceEvaluation::create([
                'employee_id' => $employeesByCode['EMP-001']->id,
                'template_id' => $mgrTpl?->id,
                'reviewer_employee_id' => $employeesByCode['EMP-002']->id ?? null,
                'evaluation_number' => sprintf('APR-%d-0001', $eYear),
                'cycle_label' => "FY {$eYear}-".($eYear + 1).' Annual Review',
                'review_type' => 'ANNUAL',
                'period_from' => now()->subMonths(6)->startOfMonth()->toDateString(),
                'period_to' => now()->toDateString(),
                'evaluation_date' => now()->subDays(10)->toDateString(),
                'scores_json' => [
                    ['key' => 'kpi_1', 'category' => 'Strategy', 'title' => 'Departmental KPI & Budget Execution', 'weight' => 35, 'max_score' => 5, 'score' => 4.7, 'weighted_percent' => 32.9, 'comment' => 'Zero ledger reconciliation drift'],
                    ['key' => 'kpi_2', 'category' => 'Leadership', 'title' => 'Team Coaching, Retention & Delegation', 'weight' => 25, 'max_score' => 5, 'score' => 4.5, 'weighted_percent' => 22.5, 'comment' => 'Strong finance team stability'],
                    ['key' => 'kpi_3', 'category' => 'Governance', 'title' => 'Audit Readiness, Risk & Policy Control', 'weight' => 20, 'max_score' => 5, 'score' => 4.8, 'weighted_percent' => 19.2, 'comment' => 'Clean statutory audit'],
                    ['key' => 'kpi_4', 'category' => 'Collaboration', 'title' => 'Cross-Department Alignment & Ownership', 'weight' => 20, 'max_score' => 5, 'score' => 4.5, 'weighted_percent' => 18.0, 'comment' => 'Proactive payroll & procurement partner'],
                ],
                'overall_score_percent' => 92.60,
                'grade' => 'OUTSTANDING',
                'recommended_action' => 'SALARY_INCREMENT',
                'strengths' => 'Exemplary double-entry GL governance, timely month-end close, and strong team mentorship.',
                'improvements' => 'Expand automated treasury forecasting dashboards in Q3.',
                'reviewer_comments' => 'Top-tier executive performance across all finance KPIs.',
                'status' => 'ACKNOWLEDGED',
                'finalized_at' => now()->subDays(10),
                'acknowledged_at' => now()->subDays(8),
                'employee_comments' => 'Thank you for the feedback and recognition.',
                'created_by' => $actor?->id,
            ]);

            HrPerformanceEvaluation::create([
                'employee_id' => $employeesByCode['EMP-003']->id,
                'template_id' => $genTpl?->id,
                'reviewer_employee_id' => $employeesByCode['EMP-001']->id ?? null,
                'evaluation_number' => sprintf('APR-%d-0002', $eYear),
                'cycle_label' => "FY {$eYear}-".($eYear + 1).' Mid-Year Review',
                'review_type' => 'MID_YEAR',
                'period_from' => now()->subMonths(6)->startOfMonth()->toDateString(),
                'period_to' => now()->toDateString(),
                'evaluation_date' => now()->subDays(3)->toDateString(),
                'scores_json' => [
                    ['key' => 'kpi_1', 'category' => 'Delivery', 'title' => 'KPI Target Achievement & Timely Output', 'weight' => 30, 'max_score' => 5, 'score' => 4.4, 'weighted_percent' => 26.4, 'comment' => 'Consistent sprint velocity'],
                    ['key' => 'kpi_2', 'category' => 'Quality', 'title' => 'Accuracy, Quality & Process Compliance', 'weight' => 25, 'max_score' => 5, 'score' => 4.3, 'weighted_percent' => 21.5, 'comment' => 'Strong automated test coverage'],
                    ['key' => 'kpi_3', 'category' => 'Competency', 'title' => 'Domain Knowledge & Problem Solving', 'weight' => 25, 'max_score' => 5, 'score' => 4.2, 'weighted_percent' => 21.0, 'comment' => 'Resolved BioTime sync bottlenecks'],
                    ['key' => 'kpi_4', 'category' => 'Culture', 'title' => 'Punctuality, Teamwork & Conduct', 'weight' => 20, 'max_score' => 5, 'score' => 4.3, 'weighted_percent' => 17.2, 'comment' => 'Great cross-team support'],
                ],
                'overall_score_percent' => 86.10,
                'grade' => 'EXCEEDS_EXPECTATIONS',
                'recommended_action' => 'SALARY_INCREMENT',
                'strengths' => 'High reliability on ERP automation and clean code delivery.',
                'improvements' => 'Lead architectural design sessions for upcoming reporting modules.',
                'reviewer_comments' => 'Exceeds expectations; recommended for merit increment.',
                'status' => 'FINALIZED',
                'finalized_at' => now()->subDays(3),
                'created_by' => $actor?->id,
            ]);
        }

        // Seed sample Fuel Allowances & Fuel Bills for demo testing
        if (! HrFuelAllowance::exists() && isset($employeesByCode['EMP-001'], $employeesByCode['EMP-002'], $employeesByCode['EMP-004'])) {
            $fuelSvc = app(FuelManagementService::class);
            $fuelSvc->saveAllowance($employeesByCode['EMP-001'], [
                'fuel_type' => 'HOBC',
                'monthly_liters' => 150,
                'settlement_mode' => 'HYBRID',
                'vehicle_number' => 'LED-4410',
                'vehicle_model' => 'Honda Civic RS',
                'fuel_card_number' => 'PSO-880101',
                'status' => 'APPROVED',
            ], $actor?->id);
            $fuelSvc->saveAllowance($employeesByCode['EMP-002'], [
                'fuel_type' => 'PETROL',
                'monthly_liters' => 100,
                'settlement_mode' => 'PAYROLL_ALLOWANCE',
                'vehicle_number' => 'LEA-7721',
                'vehicle_model' => 'Toyota Yaris 1.3',
                'fuel_card_number' => 'PSO-880102',
                'status' => 'APPROVED',
            ], $actor?->id);
            $fuelSvc->saveAllowance($employeesByCode['EMP-004'], [
                'fuel_type' => 'DIESEL',
                'monthly_liters' => 120,
                'settlement_mode' => 'BILL_REIMBURSEMENT',
                'vehicle_number' => 'LES-9930',
                'vehicle_model' => 'Toyota Hilux Revo',
                'fuel_card_number' => 'PSO-880104',
                'status' => 'APPROVED',
            ], $actor?->id);

            if (! HrFuelBill::exists()) {
                $fuelSvc->submitBill($employeesByCode['EMP-001'], [
                    'bill_date' => now()->subDays(3)->toDateString(),
                    'fuel_type' => 'HOBC',
                    'narration' => 'Client & bank visits across Gulberg and DHA',
                    'auto_approve' => true,
                    'items' => [
                        ['receipt_no' => 'PSO-4412', 'station' => 'PSO Gulberg III', 'odometer_km' => 42150, 'liters' => 42, 'description' => 'Full tank refill'],
                    ],
                ], $actor?->id);
                $fuelSvc->submitBill($employeesByCode['EMP-004'], [
                    'bill_date' => now()->subDay()->toDateString(),
                    'fuel_type' => 'DIESEL',
                    'narration' => 'Sundar warehouse & supplier pickup runs',
                    'auto_approve' => false,
                    'items' => [
                        ['receipt_no' => 'SHL-9901', 'station' => 'Shell Raiwind Rd', 'odometer_km' => 88420, 'liters' => 35, 'description' => 'Warehouse logistics'],
                        ['receipt_no' => 'SHL-9945', 'station' => 'Shell Sundar', 'odometer_km' => 88710, 'liters' => 25, 'description' => 'Vendor dispatch run'],
                    ],
                ], $actor?->id);
            }
        }

        if (HrAttendanceRecord::exists()) {
            return;
        }

        $engine = app(AttendanceEngineService::class);
        $today = Carbon::today();
        $scenarios = [
            'EMP-001' => ['08:54', '18:10', null],
            'EMP-002' => ['09:05', '18:02', null],
            'EMP-003' => ['08:58', '19:45', null], // Generates 105 mins overtime!
            'EMP-004' => ['08:02', '18:15', null], // Generates 75 mins overtime!
            'EMP-005' => ['09:50', '18:00', null], // Late arrival -> consumes grace or marks L!
            'EMP-006' => [null, null, 'A'],        // Absent today
        ];

        for ($offset = 3; $offset >= 0; $offset--) {
            $day = $today->copy()->subDays($offset);
            $dateStr = $day->toDateString();
            foreach ($scenarios as $code => [$inTime, $outTime, $forced]) {
                if (! isset($employeesByCode[$code])) {
                    continue;
                }
                $emp = $employeesByCode[$code];
                if ($day->isSunday()) {
                    $engine->recordAttendance($emp, $day, null, null, 'SYSTEM', null, null, $actor?->id);
                    continue;
                }
                if ($forced === 'A' && $offset === 0) {
                    $engine->recordAttendance($emp, $day, null, null, 'SYSTEM', 'A', 'Unmarked absence', $actor?->id);
                } else {
                    $in = Carbon::parse($dateStr.' '.($inTime ?? '09:00'));
                    $out = Carbon::parse($dateStr.' '.($outTime ?? '18:00'));
                    $engine->recordAttendance($emp, $day, $in, $out, 'BIOMETRIC', null, null, $actor?->id);
                }
            }
        }

        // Seed 1 pending Time Adjustment request for demo testing
        if (isset($employeesByCode['EMP-005']) && ! HrTimeAdjustment::exists()) {
            HrTimeAdjustment::create([
                'employee_id' => $employeesByCode['EMP-005']->id,
                'attendance_date' => $today->toDateString(),
                'adjustment_type' => 'CHECK_IN',
                'requested_check_in' => '09:05',
                'requested_check_out' => '18:00',
                'reason' => 'Client morning visit at DHA Lahore before reaching office',
                'manager_status' => 'PENDING',
                'hr_status' => 'PENDING',
                'requested_by' => $actor?->id,
            ]);
        }
    }

    /**
     * Optional demo seeder for an in-progress Exit Clearance & Final Settlement case (EMP-006 Contract End).
     * Leaves EMP-006 ACTIVE until HR/Finance approves the settlement in /hr/final-settlements!
     */
    public static function seedDemoFinalSettlement(?User $actor = null): void
    {
        if (HrFinalSettlement::exists()) {
            return;
        }
        $emp = Employee::where('employee_code', 'EMP-006')->first();
        if (! $emp) {
            return;
        }

        $service = app(FinalSettlementService::class);
        $settlement = $service->saveSettlement($emp, [
            'exit_type' => 'CONTRACT_END',
            'notice_date' => now()->subDays(15)->toDateString(),
            'last_working_date' => ($emp->contract_end_date ?? now()->addDays(15))->toDateString(),
            'notice_period_days' => 30,
            'exit_reason' => 'Fixed-term contract completion & clearance preparation',
        ], $actor?->id);

        foreach ($settlement->clearances->whereIn('department_code', ['HOD', 'IT']) as $clr) {
            $service->updateClearance($clr, [
                'status' => 'CLEARED',
                'remarks' => 'Handover & IT workstation inspection completed',
            ], $actor?->id);
        }
    }

    /**
     * Seeds 16 additional realistic commercial employees (EMP-007 through EMP-022) across all 6 departments
     * with executive leadership, HODs, managers, specialists, probationers, contractors, an intern, and an exited
     * employee for rich pagination, Org Chart hierarchy, compliance alerts, leave quotas, and roster coverage.
     */
    public static function seedExtendedDemoEmployees(?User $actor = null): int
    {
        self::seedForActiveCompany();

        $departments = HrDepartment::all()->keyBy('code');
        $locations = HrLocation::all()->keyBy('code');
        $shifts = HrShift::all()->keyBy('code');

        // Ensure extra realistic designations exist for the expanded organization
        $extraDesignations = [
            ['title' => 'Sales Manager', 'dept' => 'SALES'],
            ['title' => 'Senior Sales Executive', 'dept' => 'SALES'],
            ['title' => 'Accounts Officer', 'dept' => 'FIN'],
            ['title' => 'Payroll Specialist', 'dept' => 'FIN'],
            ['title' => 'Internal Auditor', 'dept' => 'FIN'],
            ['title' => 'Talent Acquisition Specialist', 'dept' => 'HR'],
            ['title' => 'Senior QA Engineer', 'dept' => 'IT'],
            ['title' => 'DevOps & Systems Engineer', 'dept' => 'IT'],
            ['title' => 'Junior Software Developer', 'dept' => 'IT'],
            ['title' => 'Logistics Coordinator', 'dept' => 'OPS'],
            ['title' => 'Store Keeper', 'dept' => 'OPS'],
            ['title' => 'Procurement Officer', 'dept' => 'OPS'],
            ['title' => 'Office Administrator', 'dept' => 'ADMIN'],
        ];
        foreach ($extraDesignations as $ed) {
            $d = $departments[$ed['dept']] ?? null;
            HrDesignation::firstOrCreate(
                ['title' => $ed['title']],
                ['department_id' => $d?->id, 'is_active' => true]
            );
        }
        $designations = HrDesignation::all()->keyBy('title');

        $rows = [
            [
                'employee_code' => 'EMP-007',
                'name' => 'Tariq Javed Qureshi',
                'father_or_spouse_name' => 'Javed Iqbal Qureshi',
                'cnic' => '35202-5102941-1',
                'cnic_expiry_date' => now()->addYears(5)->toDateString(),
                'date_of_birth' => '1978-08-11',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'O+',
                'email' => 'tariq.qureshi@company.test',
                'phone' => '0300-8450007',
                'emergency_contact_name' => 'Rubina Tariq',
                'emergency_contact_phone' => '0300-8450099',
                'address' => '12-A Gulberg III, Lahore',
                'dept' => 'ADMIN',
                'desig' => 'Managing Director',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1007',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(6)->toDateString(),
                'confirmation_date' => now()->subYears(6)->addMonths(3)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 450_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Tariq Javed Qureshi',
                'bank_account_number' => '02140108991007',
                'iban' => 'PK44MEZN0002140108991007',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 8.0,
                'pf_employer_percent' => 8.0,
                'is_hod' => true,
                'qualifications' => [['degree' => 'Executive MBA', 'institution' => 'LUMS', 'major' => 'Strategy & Leadership', 'passing_year' => 2006, 'grade_or_cgpa' => '3.85']],
                'experiences' => [['organization' => 'Engro Commercial', 'job_title' => 'General Manager Operations', 'from_date' => '2012-01-01', 'to_date' => '2020-06-30', 'reason_for_leaving' => 'Executive appointment']],
            ],
            [
                'employee_code' => 'EMP-008',
                'name' => 'Salman Waheed',
                'father_or_spouse_name' => 'Waheed Ahmed',
                'cnic' => '35201-6409821-3',
                'cnic_expiry_date' => now()->addYears(4)->toDateString(),
                'date_of_birth' => '1986-02-19',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'B+',
                'email' => 'salman.waheed@company.test',
                'phone' => '0321-4890008',
                'emergency_contact_name' => 'Hina Salman',
                'emergency_contact_phone' => '0321-4890088',
                'address' => '88-C DHA Phase 5, Lahore',
                'dept' => 'SALES',
                'desig' => 'Sales Manager',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1008',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(3)->subMonths(4)->toDateString(),
                'confirmation_date' => now()->subYears(3)->subMonths(1)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 210_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'HBL',
                'bank_account_title' => 'Salman Waheed',
                'bank_account_number' => '14227900981008',
                'iban' => 'PK29HABB0014227900981008',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'is_hod' => true,
                'manager_code' => 'EMP-007',
                'qualifications' => [['degree' => 'MBA Marketing', 'institution' => 'IBA Karachi', 'major' => 'B2B Sales', 'passing_year' => 2011, 'grade_or_cgpa' => '3.6']],
                'experiences' => [['organization' => 'Nestle Pakistan', 'job_title' => 'Area Sales Manager', 'from_date' => '2016-03-01', 'to_date' => '2023-05-31', 'reason_for_leaving' => 'Regional growth']],
            ],
            [
                'employee_code' => 'EMP-009',
                'name' => 'Fatima Noor',
                'father_or_spouse_name' => 'Noor Muhammad',
                'cnic' => '35202-7190442-8',
                'cnic_expiry_date' => now()->addYears(3)->toDateString(),
                'date_of_birth' => '1995-06-15',
                'gender' => 'FEMALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'A+',
                'email' => 'fatima.noor@company.test',
                'phone' => '0334-4120009',
                'emergency_contact_name' => 'Noor Muhammad',
                'emergency_contact_phone' => '0300-4120000',
                'address' => '52-K Valencia Town, Lahore',
                'dept' => 'HR',
                'desig' => 'HR Executive',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1009',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(20)->toDateString(),
                'confirmation_date' => now()->subMonths(17)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 105_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Fatima Noor',
                'bank_account_number' => '02140107741009',
                'iban' => 'PK61MEZN0002140107741009',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'manager_code' => 'EMP-002',
                'qualifications' => [['degree' => 'BBA (Hons)', 'institution' => 'Kinnaird College', 'major' => 'Human Resources', 'passing_year' => 2019, 'grade_or_cgpa' => '3.72']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-010',
                'name' => 'Hamza Aslam',
                'father_or_spouse_name' => 'Muhammad Aslam',
                'cnic' => '35202-3881904-5',
                'cnic_expiry_date' => now()->addDays(19)->toDateString(), // Expiring soon compliance alert
                'date_of_birth' => '1993-10-04',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'O+',
                'email' => 'hamza.aslam@company.test',
                'phone' => '0302-8810010',
                'emergency_contact_name' => 'Sadia Hamza',
                'emergency_contact_phone' => '0302-8810011',
                'address' => '14-B Faisal Town, Lahore',
                'dept' => 'FIN',
                'desig' => 'Payroll Specialist',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1010',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(26)->toDateString(),
                'confirmation_date' => now()->subMonths(23)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 140_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Bank Alfalah',
                'bank_account_title' => 'Hamza Aslam',
                'bank_account_number' => '00581008811010',
                'iban' => 'PK82ALFH0058001008811010',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'manager_code' => 'EMP-001',
                'qualifications' => [['degree' => 'ACMA Finalist', 'institution' => 'ICMA Pakistan', 'major' => 'Cost & Management Accounting', 'passing_year' => 2018, 'grade_or_cgpa' => 'Pass']],
                'experiences' => [['organization' => 'Abacus Consulting', 'job_title' => 'Payroll Executive', 'from_date' => '2019-07-01', 'to_date' => '2024-09-30', 'reason_for_leaving' => 'Better role']],
            ],
            [
                'employee_code' => 'EMP-011',
                'name' => 'Saad Abdullah',
                'father_or_spouse_name' => 'Abdullah Khan',
                'cnic' => '35202-9012345-7',
                'cnic_expiry_date' => now()->addYears(4)->toDateString(),
                'date_of_birth' => '1994-12-28',
                'gender' => 'MALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'B-',
                'email' => 'saad.abdullah@company.test',
                'phone' => '0311-5510011',
                'emergency_contact_name' => 'Abdullah Khan',
                'emergency_contact_phone' => '0300-5510001',
                'address' => '209-E Johar Town, Lahore',
                'dept' => 'IT',
                'desig' => 'Senior QA Engineer',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1011',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(19)->toDateString(),
                'confirmation_date' => now()->subMonths(16)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 155_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'UBL',
                'bank_account_title' => 'Saad Abdullah',
                'bank_account_number' => '1209223401011',
                'iban' => 'PK55UNIL0109000223401011',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'manager_code' => 'EMP-003',
                'qualifications' => [['degree' => 'BS Software Engineering', 'institution' => 'COMSATS Lahore', 'major' => 'Quality Assurance', 'passing_year' => 2018, 'grade_or_cgpa' => '3.48']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-012',
                'name' => 'Imran Shahzad',
                'father_or_spouse_name' => 'Shahzad Ali',
                'cnic' => '35202-4490812-1',
                'cnic_expiry_date' => now()->addYears(3)->toDateString(),
                'date_of_birth' => '1990-04-09',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'AB+',
                'email' => 'imran.shahzad@company.test',
                'phone' => '0306-7710012',
                'emergency_contact_name' => 'Noreen Imran',
                'emergency_contact_phone' => '0306-7710019',
                'address' => '34 Township Sector C, Lahore',
                'dept' => 'OPS',
                'desig' => 'Logistics Coordinator',
                'loc' => 'WH',
                'shift' => 'WH-DAY',
                'biometric_code' => '1012',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(22)->toDateString(),
                'confirmation_date' => now()->subMonths(19)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 88_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'HBL',
                'bank_account_title' => 'Imran Shahzad',
                'bank_account_number' => '14227900511012',
                'iban' => 'PK31HABB0014227900511012',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-004',
                'qualifications' => [['degree' => 'B.Com', 'institution' => 'University of the Punjab', 'major' => 'Commerce', 'passing_year' => 2014, 'grade_or_cgpa' => 'First Division']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-013',
                'name' => 'Mariam Zubair',
                'father_or_spouse_name' => 'Zubair Ahmed',
                'cnic' => '35201-5521098-4',
                'cnic_expiry_date' => now()->addYears(5)->toDateString(),
                'date_of_birth' => '1993-09-21',
                'gender' => 'FEMALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'A+',
                'email' => 'mariam.zubair@company.test',
                'phone' => '0322-9140013',
                'emergency_contact_name' => 'Zubair Ahmed',
                'emergency_contact_phone' => '0300-9140000',
                'address' => '67-F Askari X, Lahore',
                'dept' => 'SALES',
                'desig' => 'Senior Sales Executive',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1013',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(16)->toDateString(),
                'confirmation_date' => now()->subMonths(13)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 125_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Mariam Zubair',
                'bank_account_number' => '02140105191013',
                'iban' => 'PK77MEZN0002140105191013',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'manager_code' => 'EMP-008',
                'qualifications' => [['degree' => 'MBA Marketing', 'institution' => 'LSE Lahore', 'major' => 'Key Account Management', 'passing_year' => 2018, 'grade_or_cgpa' => '3.65']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-014',
                'name' => 'Kashif Mehmood',
                'father_or_spouse_name' => 'Mehmood-ul-Hassan',
                'cnic' => '35202-2219831-9',
                'cnic_expiry_date' => now()->addYears(2)->toDateString(),
                'date_of_birth' => '1988-01-12',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'O+',
                'email' => 'kashif.mehmood@company.test',
                'phone' => '0305-4410014',
                'emergency_contact_name' => 'Shabana Kashif',
                'emergency_contact_phone' => '0305-4410090',
                'address' => '112 Green Town, Lahore',
                'dept' => 'OPS',
                'desig' => 'Store Keeper',
                'loc' => 'WH',
                'shift' => 'WH-DAY',
                'biometric_code' => '1014',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(2)->subMonths(5)->toDateString(),
                'confirmation_date' => now()->subYears(2)->subMonths(2)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 68_000_00,
                'payment_mode' => 'CASH',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-004',
                'qualifications' => [['degree' => 'FA / I.Com', 'institution' => 'BISE Lahore', 'major' => 'Commerce', 'passing_year' => 2008, 'grade_or_cgpa' => 'B']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-015',
                'name' => 'Danish Iftikhar',
                'father_or_spouse_name' => 'Iftikhar Ahmed',
                'cnic' => '35202-7741209-3',
                'cnic_expiry_date' => now()->addYears(4)->toDateString(),
                'date_of_birth' => '1991-11-03',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'A-',
                'email' => 'danish.iftikhar@company.test',
                'phone' => '0331-6200015',
                'emergency_contact_name' => 'Amina Danish',
                'emergency_contact_phone' => '0331-6200055',
                'address' => '41-G Lake City, Lahore',
                'dept' => 'IT',
                'desig' => 'DevOps & Systems Engineer',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1015',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(15)->toDateString(),
                'confirmation_date' => now()->subMonths(12)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 205_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Bank Alfalah',
                'bank_account_title' => 'Danish Iftikhar',
                'bank_account_number' => '00581009911015',
                'iban' => 'PK90ALFH0058001009911015',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'manager_code' => 'EMP-003',
                'qualifications' => [['degree' => 'BS Information Technology', 'institution' => 'PUCIT', 'major' => 'Systems & Cloud', 'passing_year' => 2015, 'grade_or_cgpa' => '3.45']],
                'experiences' => [['organization' => 'Systems Limited', 'job_title' => 'Cloud Infrastructure Engineer', 'from_date' => '2018-04-01', 'to_date' => '2025-08-31', 'reason_for_leaving' => 'Lead role']],
            ],
            [
                'employee_code' => 'EMP-016',
                'name' => 'Sana Tariq',
                'father_or_spouse_name' => 'Tariq Aziz',
                'cnic' => '35201-8834019-6',
                'cnic_expiry_date' => now()->addYears(5)->toDateString(),
                'date_of_birth' => '1996-03-17',
                'gender' => 'FEMALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'B+',
                'email' => 'sana.tariq@company.test',
                'phone' => '0304-3900016',
                'emergency_contact_name' => 'Tariq Aziz',
                'emergency_contact_phone' => '0300-3900001',
                'address' => '18-C Garden Town, Lahore',
                'dept' => 'FIN',
                'desig' => 'Accounts Officer',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1016',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(14)->toDateString(),
                'confirmation_date' => now()->subMonths(11)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 92_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Sana Tariq',
                'bank_account_number' => '02140106201016',
                'iban' => 'PK12MEZN0002140106201016',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-001',
                'qualifications' => [['degree' => 'BS Accounting & Finance', 'institution' => 'UMT Lahore', 'major' => 'Financial Accounting', 'passing_year' => 2020, 'grade_or_cgpa' => '3.5']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-017',
                'name' => 'Hira Nadeem',
                'father_or_spouse_name' => 'Nadeem Sarwar',
                'cnic' => '35202-6612094-2',
                'cnic_expiry_date' => now()->addYears(3)->toDateString(),
                'date_of_birth' => '1997-08-29',
                'gender' => 'FEMALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'O-',
                'email' => 'hira.nadeem@company.test',
                'phone' => '0324-5100017',
                'emergency_contact_name' => 'Nadeem Sarwar',
                'emergency_contact_phone' => '0321-5100007',
                'address' => '93-B DHA Phase 2, Lahore',
                'dept' => 'HR',
                'desig' => 'Talent Acquisition Specialist',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1017',
                'employment_type' => 'CONTRACT',
                'joining_date' => now()->subMonths(9)->toDateString(),
                'contract_end_date' => now()->addMonths(3)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 112_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'HBL',
                'bank_account_title' => 'Hira Nadeem',
                'bank_account_number' => '14227900511017',
                'iban' => 'PK48HABB0014227900511017',
                'eobi_enabled' => false,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-002',
                'qualifications' => [['degree' => 'BS Psychology', 'institution' => 'GC University Lahore', 'major' => 'Organizational Psychology', 'passing_year' => 2021, 'grade_or_cgpa' => '3.6']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-018',
                'name' => 'Fahad Munir',
                'father_or_spouse_name' => 'Munir Ahmed',
                'cnic' => '35202-1940221-5',
                'cnic_expiry_date' => now()->addYears(4)->toDateString(),
                'date_of_birth' => '1995-05-05',
                'gender' => 'MALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'A+',
                'email' => 'fahad.munir@company.test',
                'phone' => '0313-8800018',
                'emergency_contact_name' => 'Munir Ahmed',
                'emergency_contact_phone' => '0300-8800018',
                'address' => '29-A Shadman Colony, Lahore',
                'dept' => 'SALES',
                'desig' => 'Sales Executive',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1018',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(10)->toDateString(),
                'confirmation_date' => now()->subMonths(7)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 90_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'UBL',
                'bank_account_title' => 'Fahad Munir',
                'bank_account_number' => '1209223401018',
                'iban' => 'PK62UNIL0109000223401018',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-008',
                'qualifications' => [['degree' => 'BBA', 'institution' => 'Superior University', 'major' => 'Sales & Marketing', 'passing_year' => 2019, 'grade_or_cgpa' => '3.3']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-019',
                'name' => 'Areeba Khalid',
                'father_or_spouse_name' => 'Khalid Mehmood',
                'cnic' => '35202-9845120-8',
                'cnic_expiry_date' => now()->addYears(6)->toDateString(),
                'date_of_birth' => '2001-07-14',
                'gender' => 'FEMALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'B+',
                'email' => 'areeba.khalid@company.test',
                'phone' => '0320-4150019',
                'emergency_contact_name' => 'Khalid Mehmood',
                'emergency_contact_phone' => '0300-4150009',
                'address' => '71-D Bahria Orchard, Lahore',
                'dept' => 'OPS',
                'desig' => 'Management Intern',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1019',
                'employment_type' => 'INTERN',
                'joining_date' => now()->subDays(40)->toDateString(),
                'contract_end_date' => now()->addDays(50)->toDateString(),
                'status' => 'PROBATION',
                'base_salary_minor' => 0,
                'stipend_minor' => 35_000_00,
                'payment_mode' => 'CASH',
                'eobi_enabled' => false,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-004',
                'qualifications' => [['degree' => 'BS Supply Chain Management', 'institution' => 'UCP', 'major' => 'Operations', 'passing_year' => 2025, 'grade_or_cgpa' => '3.7']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-020',
                'name' => 'Omar Farooq Malik',
                'father_or_spouse_name' => 'Malik Zahoor',
                'cnic' => '35202-5410987-1',
                'cnic_expiry_date' => now()->addYears(5)->toDateString(),
                'date_of_birth' => '1999-10-30',
                'gender' => 'MALE',
                'marital_status' => 'SINGLE',
                'blood_group' => 'O+',
                'email' => 'omar.malik@company.test',
                'phone' => '0335-7020020',
                'emergency_contact_name' => 'Malik Zahoor',
                'emergency_contact_phone' => '0300-7020000',
                'address' => '15-B PCSIR Staff Colony, Lahore',
                'dept' => 'IT',
                'desig' => 'Junior Software Developer',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1020',
                'employment_type' => 'PROBATION',
                'joining_date' => now()->subDays(52)->toDateString(),
                'probation_end_date' => now()->addDays(38)->toDateString(),
                'status' => 'PROBATION',
                'base_salary_minor' => 110_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'bank_account_title' => 'Omar Farooq Malik',
                'bank_account_number' => '02140107101020',
                'iban' => 'PK39MEZN0002140107101020',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-003',
                'qualifications' => [['degree' => 'BS Computer Science', 'institution' => 'ITU Lahore', 'major' => 'Full-Stack Web', 'passing_year' => 2024, 'grade_or_cgpa' => '3.62']],
                'experiences' => [],
            ],
            [
                'employee_code' => 'EMP-021',
                'name' => 'Noman Ashraf',
                'father_or_spouse_name' => 'Ashraf Ali',
                'cnic' => '35202-3109844-3',
                'cnic_expiry_date' => now()->addYears(3)->toDateString(),
                'date_of_birth' => '1987-06-22',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'AB-',
                'email' => 'noman.ashraf@company.test',
                'phone' => '0300-6620021',
                'emergency_contact_name' => 'Farah Noman',
                'emergency_contact_phone' => '0300-6620091',
                'address' => '104-A Cavalry Ground, Lahore',
                'dept' => 'FIN',
                'desig' => 'Internal Auditor',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1021',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subMonths(30)->toDateString(),
                'confirmation_date' => now()->subMonths(27)->toDateString(),
                'status' => 'ACTIVE',
                'base_salary_minor' => 185_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'HBL',
                'bank_account_title' => 'Noman Ashraf',
                'bank_account_number' => '14227900511021',
                'iban' => 'PK88HABB0014227900511021',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5.0,
                'pf_employer_percent' => 5.0,
                'manager_code' => 'EMP-007',
                'qualifications' => [['degree' => 'CA Finalist / CIA', 'institution' => 'ICAP', 'major' => 'Internal Audit & Risk', 'passing_year' => 2016, 'grade_or_cgpa' => 'Pass']],
                'experiences' => [['organization' => 'EY Ford Rhodes', 'job_title' => 'Senior Audit Associate', 'from_date' => '2017-01-01', 'to_date' => '2024-04-30', 'reason_for_leaving' => 'Industry transition']],
            ],
            [
                'employee_code' => 'EMP-022',
                'name' => 'Waqas Saleem',
                'father_or_spouse_name' => 'Saleem Akhtar',
                'cnic' => '35202-8421005-9',
                'cnic_expiry_date' => now()->addYears(2)->toDateString(),
                'date_of_birth' => '1991-01-30',
                'gender' => 'MALE',
                'marital_status' => 'MARRIED',
                'blood_group' => 'O+',
                'email' => 'waqas.saleem@company.test',
                'phone' => '0308-9410022',
                'emergency_contact_name' => 'Saleem Akhtar',
                'emergency_contact_phone' => '0300-9410002',
                'address' => '55-E Samanabad, Lahore',
                'dept' => 'ADMIN',
                'desig' => 'Office Administrator',
                'loc' => 'HQ',
                'shift' => 'GEN',
                'biometric_code' => '1022',
                'employment_type' => 'PERMANENT',
                'joining_date' => now()->subYears(2)->toDateString(),
                'confirmation_date' => now()->subYears(2)->addMonths(3)->toDateString(),
                'exit_date' => now()->subDays(18)->toDateString(),
                'status' => 'RESIGNED',
                'base_salary_minor' => 82_000_00,
                'payment_mode' => 'BANK',
                'bank_name' => 'Bank Alfalah',
                'bank_account_title' => 'Waqas Saleem',
                'bank_account_number' => '00581007741022',
                'iban' => 'PK15ALFH0058001007741022',
                'eobi_enabled' => true,
                'pf_enabled' => false,
                'pf_employee_percent' => 0,
                'pf_employer_percent' => 0,
                'manager_code' => 'EMP-007',
                'qualifications' => [['degree' => 'BA Administration', 'institution' => 'University of the Punjab', 'major' => 'Public Admin', 'passing_year' => 2015, 'grade_or_cgpa' => 'First Division']],
                'experiences' => [],
            ],
        ];

        $allByCode = Employee::all()->keyBy('employee_code')->all();
        $addedCount = 0;

        foreach ($rows as $row) {
            $dept = $departments[$row['dept']] ?? null;
            $desig = $designations[$row['desig']] ?? null;
            $loc = $locations[$row['loc']] ?? null;
            $shift = $shifts[$row['shift']] ?? null;

            $employee = Employee::firstOrCreate(
                ['employee_code' => $row['employee_code']],
                [
                    'name' => $row['name'],
                    'father_or_spouse_name' => $row['father_or_spouse_name'],
                    'cnic' => $row['cnic'],
                    'cnic_expiry_date' => $row['cnic_expiry_date'],
                    'date_of_birth' => $row['date_of_birth'],
                    'gender' => $row['gender'],
                    'marital_status' => $row['marital_status'],
                    'blood_group' => $row['blood_group'],
                    'email' => $row['email'],
                    'phone' => $row['phone'],
                    'emergency_contact_name' => $row['emergency_contact_name'],
                    'emergency_contact_phone' => $row['emergency_contact_phone'],
                    'address' => $row['address'],
                    'designation' => $desig?->title ?? $row['desig'],
                    'department_id' => $dept?->id,
                    'designation_id' => $desig?->id,
                    'location_id' => $loc?->id,
                    'shift_id' => $shift?->id,
                    'biometric_code' => $row['biometric_code'],
                    'employment_type' => $row['employment_type'],
                    'joining_date' => $row['joining_date'],
                    'probation_end_date' => $row['probation_end_date'] ?? null,
                    'confirmation_date' => $row['confirmation_date'] ?? null,
                    'contract_end_date' => $row['contract_end_date'] ?? null,
                    'exit_date' => $row['exit_date'] ?? null,
                    'status' => $row['status'],
                    'status_changed_at' => $row['exit_date'] ?? $row['joining_date'],
                    'base_salary_minor' => $row['base_salary_minor'],
                    'stipend_minor' => $row['stipend_minor'] ?? 0,
                    'payment_mode' => $row['payment_mode'],
                    'bank_name' => $row['bank_name'] ?? null,
                    'bank_account_title' => $row['bank_account_title'] ?? null,
                    'bank_account_number' => $row['bank_account_number'] ?? null,
                    'iban' => $row['iban'] ?? null,
                    'eobi_enabled' => $row['eobi_enabled'],
                    'pf_enabled' => $row['pf_enabled'],
                    'pf_employee_percent' => $row['pf_employee_percent'],
                    'pf_employer_percent' => $row['pf_employer_percent'],
                    'is_active' => in_array($row['status'], ['ACTIVE', 'PROBATION'], true),
                ]
            );

            $allByCode[$row['employee_code']] = $employee;

            if (! empty($row['is_hod']) && $dept && ! $dept->hod_employee_id) {
                $dept->update(['hod_employee_id' => $employee->id]);
            }

            if ($employee->wasRecentlyCreated) {
                $addedCount++;
                HrEmployeeStatusLog::create([
                    'employee_id' => $employee->id,
                    'from_status' => null,
                    'to_status' => $employee->status,
                    'effective_date' => $row['joining_date'],
                    'reason' => 'Initial employee onboarding',
                    'changed_by' => $actor?->id,
                ]);
                if ($employee->status === 'RESIGNED' && ! empty($row['exit_date'])) {
                    HrEmployeeStatusLog::create([
                        'employee_id' => $employee->id,
                        'from_status' => 'ACTIVE',
                        'to_status' => 'RESIGNED',
                        'effective_date' => $row['exit_date'],
                        'reason' => 'Voluntary resignation completed',
                        'changed_by' => $actor?->id,
                    ]);
                }

                foreach ($row['qualifications'] ?? [] as $q) {
                    HrEmployeeQualification::create(['employee_id' => $employee->id, ...$q]);
                }
                foreach ($row['experiences'] ?? [] as $e) {
                    HrEmployeeExperience::create(['employee_id' => $employee->id, ...$e]);
                }
            }
        }

        // Link reporting hierarchy (and wire top HODs under Managing Director EMP-007 for clean Org Chart!)
        $md = $allByCode['EMP-007'] ?? null;
        if ($md) {
            foreach (['EMP-001', 'EMP-002', 'EMP-003', 'EMP-004'] as $hodCode) {
                if (isset($allByCode[$hodCode]) && ! $allByCode[$hodCode]->reporting_manager_id) {
                    $allByCode[$hodCode]->update(['reporting_manager_id' => $md->id]);
                }
            }
            if (isset($allByCode['EMP-005'], $allByCode['EMP-008'])) {
                $allByCode['EMP-005']->update(['reporting_manager_id' => $allByCode['EMP-008']->id]);
            }
        }
        foreach ($rows as $row) {
            if (! empty($row['manager_code']) && isset($allByCode[$row['employee_code']], $allByCode[$row['manager_code']])) {
                $emp = $allByCode[$row['employee_code']];
                if (! $emp->reporting_manager_id) {
                    $emp->update(['reporting_manager_id' => $allByCode[$row['manager_code']]->id]);
                }
            }
        }

        // Allocate current-year Leave Balances & Roster Enrollments for active extended employees
        $year = (int) now()->format('Y');
        $leaveTypes = HrLeaveType::where('is_active', true)->get();
        $officeRoster = HrRoster::where('code', 'RST-OFFICE')->first();
        $opsRoster = HrRoster::where('code', 'RST-OPS')->first();

        foreach ($rows as $row) {
            $emp = $allByCode[$row['employee_code']] ?? null;
            if (! $emp || ! in_array($emp->status, ['ACTIVE', 'PROBATION'], true)) {
                continue;
            }
            foreach ($leaveTypes as $lt) {
                if ($lt->gender_restriction && $lt->gender_restriction !== 'ALL' && $lt->gender_restriction !== $emp->gender) {
                    continue;
                }
                $quota = (float) ($lt->annual_quota_days ?? 0);
                HrLeaveBalance::firstOrCreate(
                    ['employee_id' => $emp->id, 'leave_type_id' => $lt->id, 'year' => $year],
                    [
                        'allocated_days' => $quota,
                        'carry_forward_days' => 0,
                        'used_days' => 0,
                        'pending_days' => 0,
                        'remaining_days' => $lt->is_paid ? $quota : 0,
                    ]
                );
            }
            $targetRoster = ($row['shift'] === 'WH-DAY' ? $opsRoster : $officeRoster) ?? $officeRoster;
            if ($targetRoster && ! HrRosterEnrollment::where('employee_id', $emp->id)->where('is_active', true)->exists()) {
                HrRosterEnrollment::create([
                    'roster_id' => $targetRoster->id,
                    'employee_id' => $emp->id,
                    'effective_from' => now()->startOfMonth()->toDateString(),
                    'is_active' => true,
                    'assigned_by' => $actor?->id,
                ]);
            }
        }

        return $addedCount;
    }
}
