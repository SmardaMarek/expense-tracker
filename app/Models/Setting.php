<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'value'])]
class Setting extends Model
{
    public const HIDDEN_PAYMENTS_PIN = 'hidden_payments_pin';

    public const DISMISSED_SUGGESTIONS = 'dismissed_recurring_suggestions';

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';
}
