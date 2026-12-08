<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Fortune extends Model
{
    protected $table = 'fortune';
    public $timestamps = false;
}
