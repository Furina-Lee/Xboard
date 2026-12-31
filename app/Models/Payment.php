<?php

namespace App\Models;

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
