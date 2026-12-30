<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FoodPlan extends Model
{
    /** @use HasFactory<FoodPlanFactory> */
    use HasFactory;

    protected $fillable = [
        'plan_name',
    ];
}
