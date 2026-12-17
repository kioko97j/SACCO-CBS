<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Payslip line (not audited separately: the payslip and the payroll journal are). */
class PayslipLine extends Model
{
    protected $table = 'payslip_lines';

    protected $guarded = ['id'];

    public $timestamps = false;
}
