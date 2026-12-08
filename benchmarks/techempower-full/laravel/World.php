<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class World extends Model
{
    protected $table = 'world';
    public $timestamps = false;
    protected $fillable = ['randomnumber'];
}
