<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageGroupMessage extends Model
{
    protected $table = 'message_group_messages';

    protected $guarded = [];

    public function deliveries()
    {
        return $this->hasMany(MessageGroupDelivery::class, 'message_id');
    }
}
