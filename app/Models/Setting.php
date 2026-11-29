<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = ['key', 'value', 'previous_value', 'group'];

    // previous_value is only kept for the server's own use. Sending it would
    // leak the old value of a secret setting.
    protected $hidden = ['previous_value'];
}
