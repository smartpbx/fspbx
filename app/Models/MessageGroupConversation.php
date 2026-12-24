<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageGroupConversation extends Model
{
    use \App\Models\Traits\TraitUuid;

    protected $table = 'message_group_conversations';

    protected $primaryKey = 'conversation_uuid';

    protected $guarded = [];

    protected $casts = [
        'consent_attested_at' => 'datetime',
        'last_message_at' => 'datetime',
    ];

    public function participants()
    {
        return $this->hasMany(MessageGroupParticipant::class, 'conversation_uuid', 'conversation_uuid');
    }

    public function messages()
    {
        return $this->hasMany(MessageGroupMessage::class, 'conversation_uuid', 'conversation_uuid');
    }

    /** @return string[] */
    public function participantNumbers(): array
    {
        return $this->participants->pluck('phone_number')->sort()->values()->all();
    }
}
