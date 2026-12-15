<?php

namespace App\Models;

use App\User;
use Eloquent;

class Receipt extends Eloquent
{
    protected $fillable = ['pr_id', 'year', 'balance', 'amt_paid', 'paid_on', 'method', 'reference'];

    // Money: cedis with pesewas
    protected $casts = ['amt_paid' => 'float', 'balance' => 'float', 'paid_on' => 'date'];

    protected static function booted()
    {
        static::creating(function ($r) {
            $r->paid_on = $r->paid_on ?: today();
        });
        // Fees paid in full: a report card held back for fees can go to the parents.
        static::created(function ($r) {
            if ($id = PaymentRecord::where('id', $r->pr_id)->value('student_id')) \App\Support\ReportRelease::afterPayment((int) $id);
        });
    }

    public function pr()
    {
        return $this->belongsTo(PaymentRecord::class, 'pr_id');
    }

}
