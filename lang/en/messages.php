<?php

declare(strict_types=1);

return [
    'turns' => [
        'failed' => 'Something went wrong while handling that message.',
    ],

    'approvals' => [
        'required' => 'Approval required',
        'approve' => 'Approve',
        'reject' => 'Reject',
        'tool' => 'Tool',
        'reason' => 'Reason',
        'approved' => 'Approved tool request',
        'rejected' => 'Rejected tool request',
        'resolved' => 'Resolved tool request',
        'reply_hint' => 'Reply `approve` or `reject` to answer.',
        'not_run' => 'That tool request was rejected, so it was not run.',
        'too_large' => 'That tool request is too large to review here, so it was not run.',
        'not_requester' => 'Only the person who asked can answer this approval request.',
        'invalid' => 'This approval request is invalid or has expired.',
        'not_resumable' => 'This agent cannot resume approval requests.',
        'requires_memory' => 'Tool approval requires durable Laravel AI memory.',
    ],

    'accounts' => [
        'title' => 'Connect your account',
        'prompt' => 'Connect your :app account to keep chatting.',
        'button' => 'Connect account',
        'direct_message' => 'Send me a direct message to connect your :app account.',
        'linked' => 'Your account is connected.',
        'expired' => 'That link code is invalid or has expired. Please request a new one.',
        'conflict' => 'This chat account is already connected to a different account. Disconnect it before connecting another.',
    ],

    'cards' => [
        'choose_action' => 'Choose an action',
        'choose_option' => 'Choose an option',
        'image' => 'Card image',
    ],

    'web' => [
        'concurrent_turns' => 'Too many answers are running at once. Try again once one has finished.',
        'rate_limited' => 'Too many messages. Try again in 1 second.',
        'attachment_too_large' => 'The attachment may not be larger than :size.',
        'too_many_attachments' => 'The turn may carry at most :count attachment.|The turn may carry at most :count attachments.',
        'attachment_type' => 'The attachment type is not allowed.',
        'attachment_mismatch' => 'The attachment type does not match the kind of attachment.',
        'attachment_contents' => 'The attachment contents are not an allowed type.',
        'command_attachments' => 'A command may not carry attachments.',
        'unanswered' => 'Nothing on this bot answers that message.',
        'not_accepted' => 'This bot does not accept that message.',
        'duplicate' => 'This message was already sent.',
        'error' => 'An error occurred.',
        'timed_out' => 'The response took too long and was stopped.',
    ],
];
