# Group messaging

On-demand FS PBX agent rules. Read before changing group MMS.

- Off by default. It exists only when `GROUP_SMS_ENABLED=true`, the domain UUID is in `GROUP_SMS_DOMAINS`, the number is in `GROUP_SMS_NUMBERS` (E.164), and that number is an enabled Telnyx SMS destination of that domain. Users also need `messages_view` and `messages_group` (seeded, assigned to no group). Turning the flag off is the rollback; run `php artisan config:cache` if config is cached and restart the queue workers.
- All checks go through `GroupMessagingGate`. Do not add a second path.
- Participants are immutable. A different number set is a different conversation.
- One provider POST per message. Never retry or resend automatically; `unconfirmed` stays unconfirmed. The browser's `request_key` stops a double submit.
- Never log message text, participant numbers or provider responses.
- A gated inbound group message never reaches the 1:1 path, Ringotel or email. An unknown participant set goes to `message_group_unmatched` (last 100 per number); read it in the database.
- Delivery reports are matched by `group_message_id`. Most non-Telnyx handsets report `unknown`.
- Not built: attachments, participant edits, realtime push (the page polls every 15 s), an unmatched-queue screen.
- Before first real use: confirm the number is MMS-enabled on a v2-webhook messaging profile, then send one test group between staff handsets and check the real `cc`, STOP and finalized payloads against the tests. Confirm the send response's `data.id` equals the finalized `group_message_id`; if not, delivery reports are silently ignored.
