<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent finish run, D6 (24 Dec 2026): the CTC a person was HIRED on, kept where HR (and only HR) can read it beside the salary structure.
 *
 *   hrms_employee_ctc   one row per accepted offer that made a NEW employee
 *     employee_id        the new employee (tbluser.id)
 *     sub_institute_id   the organisation
 *     ctc                DECIMAL(14,2) NULL   the offer's salary as ONE plain number, in whole rupees per year, or NULL when the offer's words are not a single plain number (a range, "negotiable", "12 LPA")
 *     ctc_text           VARCHAR(100) NULL    exactly what the offer said (the offer's salary is free text, `talent_offers.salary` varchar(100)); never rewritten
 *     currency           VARCHAR(3) NULL      'INR' when `ctc` was read from a plain number (the offer form asks for rupees per year), else NULL
 *     period             VARCHAR(10) NULL     'year' when `ctc` was read (the offer form asks for a yearly amount), else NULL
 *     effective_from     DATE NULL            the joining date (the offer's start date); NULL when the offer had none, never invented
 *     source_offer_id    the offer that produced the row; UNIQUE, so one accepted offer can never leave two rows
 *
 * WHY A TABLE OF ITS OWN AND NOT A ROW IN employee_salary_structures. That table is payroll's: one row per employee and year holding `{pay head id: monthly amount}` (a text blob keyed by the
 * organisation's own `payroll_types`), with no column for a CTC, a draft, an effective date or a source. A CTC cannot be turned into pay heads without a split that only the organisation can decide
 * (the only split on record, 50 / 25 / 25, was one group's own decision), and ANY row there is a live pay instruction: payroll works the payslip out of it, the Onboarding checklist counts it as
 * "salary structure set up", and MyHr issues a salary certificate from it. So the CTC is kept here, as a fact about the hire, and HR sets the pay heads on Payroll > Salary Structure as before.
 *
 * ADDITIVE: a new table, nothing else is touched. Every column but the key is NULLable (the MariaDB 10.1 rule of this run), every index is named and short, no foreign key, no JSON, no generated column,
 * no soft delete (the row is a record of what was offered). The salary is HR-only: it is never put in an event, a notice, an audit line or a log line, and the only reader is
 * `GET /api/employees-management/{id}/hire-terms` (administrator and HR roles).
 *
 * The table is created only when it is not there (MariaDB: information_schema is asked directly, Schema::hasTable() is doubted on 10.1), so a host that already has it is safe and running the file
 * twice changes nothing. down() drops the table only when it is there: the CTCs of past hires are lost with it, so run it deliberately.
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_140100_create_hrms_employee_ctc_table.php --pretend      (dry run, then on one host at a time)
 */
return new class extends Migration
{
    private const TABLE = 'hrms_employee_ctc';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->decimal('ctc', 14, 2)->nullable();
            $table->string('ctc_text', 100)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('period', 10)->nullable();
            $table->date('effective_from')->nullable();
            $table->unsignedBigInteger('source_offer_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique('source_offer_id', 'hrmsctc_offer_unique');
            $table->index(['sub_institute_id', 'employee_id'], 'hrmsctc_emp_idx');
        });
    }

    public function down(): void
    {
        if ($this->tableExists(self::TABLE)) {
            Schema::drop(self::TABLE);
        }
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there. */
    private function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }
};
