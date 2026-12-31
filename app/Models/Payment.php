<?php

namespace App\Models;

use App\Support\PaymentFee;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $table = 'v2_payment';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'config' => 'array',
        'enable' => 'boolean'
    ];

    protected $hidden = [
        'config',
    ];

    public function handlingFee(int $net): ?int
    {
        return PaymentFee::calculate($net, $this->handling_fee_fixed, $this->handling_fee_percent);
    }

    public function hasValidFees(): bool
    {
        // If even the smallest payable order exceeds the fee column, no order can use this channel.
        return $this->handlingFee(1) !== null;
    }

    /** Some older channels stored a JSON string inside the JSON column. */
    public function configuration(): ?array
    {
        $config = $this->getAttribute('config');
        if (is_string($config)) {
            $config = json_decode($config, true);
        }

        return is_array($config) ? $config : null;
    }
}
